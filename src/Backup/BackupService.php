<?php
declare(strict_types=1);

namespace OpenGraph\Backup;

use OpenGraph\Core\Database;
use OpenGraph\Core\Env;
use OpenGraph\Security\Crypto;
use OpenGraph\Setup\Migrator;

/**
 * Application backups (Admin → Backup).
 *
 * Every application table is exported inside one REPEATABLE READ snapshot as
 * PostgreSQL's own JSON (row_to_json), so every type (jsonb, inet, bytea, arrays,
 * timestamps) round-trips exactly. File = gzip of lines:
 *
 *   {"format":"opengraph-backup", ..., "tables":[{"name":..,"columns":[..]}, ...]}   header
 *   <table index>\t<row json>                                                     one per row
 *   {"end":true,"tables":{"users":{"rows":N,"sha256":".."}, ...}}                  trailer
 *
 * Verification = (1) file SHA-256, (2) full read with per-table row count + SHA-256
 * against the trailer, (3) test restore into a throw-away schema inside a transaction
 * that is rolled back, re-reading every row from PostgreSQL and comparing hashes.
 */
final class BackupService
{
    /** Never exported/restored: migration bookkeeping, backup history/config, volatile cache. */
    private const SKIP = ['schema_migrations', 'backups', 'backup_settings', 'zabbix_cache'];
    private const BATCH_ROWS = 500;
    private const BATCH_BYTES = 4 * 1024 * 1024;
    private const KEEP_SAFETY = 5;
    private const KEEP_UPLOADED = 5;
    public const PURPOSE = 'backup';

    public function __construct(private Database $db, private string $dir = OG_ROOT . '/storage/backups')
    {
    }

    public static function make(): self
    {
        return new self(Database::get());
    }

    public function dir(): string
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true)) {
            throw new \RuntimeException("Não foi possível criar {$this->dir}.");
        }
        return $this->dir;
    }

    // ------------------------------------------------------------------ settings

    /** @return array<string,mixed> */
    public function settings(): array
    {
        $s = $this->db->one('SELECT enabled, frequency, to_char(run_at, \'HH24:MI\') AS run_at, weekday, keep_count,
                                    password_enc IS NOT NULL AS has_password, verify_restore, updated_by, updated_at
                               FROM backup_settings WHERE id = 1') ?? [];
        $s['next_run'] = !empty($s['enabled']) ? $this->nextSlot($s, time())?->format(DATE_ATOM) : null;
        return $s;
    }

    public function password(): ?string
    {
        $enc = $this->db->scalar('SELECT password_enc FROM backup_settings WHERE id = 1');
        return $enc ? Crypto::fromEnv()->decrypt((string) $enc, self::PURPOSE) : null;
    }

    /** Most recent scheduled slot <= $now. */
    public function lastSlot(array $s, int $now): \DateTimeImmutable
    {
        [$h, $m] = array_map('intval', explode(':', (string) $s['run_at']));
        $t = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        switch ($s['frequency']) {
            case 'hourly':
                $slot = $t->setTime((int) $t->format('H'), $m);
                return $slot->getTimestamp() > $now ? $slot->modify('-1 hour') : $slot;
            case 'weekly':
                $slot = $t->setTime($h, $m);
                $back = ((int) $slot->format('w') - (int) $s['weekday'] + 7) % 7;
                $slot = $slot->modify("-$back days");
                return $slot->getTimestamp() > $now ? $slot->modify('-7 days') : $slot;
            default:
                $slot = $t->setTime($h, $m);
                return $slot->getTimestamp() > $now ? $slot->modify('-1 day') : $slot;
        }
    }

    public function nextSlot(array $s, int $now): ?\DateTimeImmutable
    {
        $last = $this->lastSlot($s, $now);
        return $last->modify(match ($s['frequency']) { 'hourly' => '+1 hour', 'weekly' => '+7 days', default => '+1 day' });
    }

    /** True when a scheduled backup is due (used by bin/app-backup.php from the systemd timer). */
    public function isDue(int $now): bool
    {
        $s = $this->db->one("SELECT enabled, frequency, to_char(run_at, 'HH24:MI') AS run_at, weekday, extract(epoch FROM updated_at)::bigint AS upd FROM backup_settings WHERE id = 1");
        if (!$s || !$s['enabled']) {
            return false;
        }
        $slot = $this->lastSlot($s, $now)->getTimestamp();
        $last = (int) $this->db->scalar("SELECT COALESCE(extract(epoch FROM max(created_at))::bigint, 0) FROM backups WHERE kind = 'scheduled'");
        return $slot > max($last, (int) $s['upd']);
    }

    // ------------------------------------------------------------------ create

    /**
     * @return array<string,mixed> the history row
     */
    public function create(string $kind, ?string $actor, ?string $password = null, ?bool $verify = null): array
    {
        $password ??= $this->password();
        $verify ??= (bool) $this->db->scalar('SELECT verify_restore FROM backup_settings WHERE id = 1');
        $t0 = microtime(true);
        $id = (int) $this->db->scalar(
            "INSERT INTO backups (kind, status, encrypted, created_by) VALUES (:k, 'running', :e, :u) RETURNING id",
            ['k' => $kind, 'e' => $password !== null && $password !== '', 'u' => $actor]
        );
        $dir = $this->dir();
        $name = sprintf('opengraph-%s-%s-%d.ogbak', date('Ymd-His'), $kind, $id);
        $tmpGz = "$dir/.tmp-$id.gz";
        try {
            [$tables, $rows] = $this->export($tmpGz);
            if ($password !== null && $password !== '') {
                BackupFile::encrypt($tmpGz, "$dir/$name.part", $password);
                @unlink($tmpGz);
            } else {
                rename($tmpGz, "$dir/$name.part");
            }
            rename("$dir/$name.part", "$dir/$name");
            @chmod("$dir/$name", 0600);
            $sha = hash_file('sha256', "$dir/$name");
            $this->db->run(
                "UPDATE backups SET status = 'ok', filename = :f, size_bytes = :s, sha256 = :h, tables_count = :t,
                        rows_count = :r, duration_ms = :d, message = :m WHERE id = :id",
                ['f' => $name, 's' => filesize("$dir/$name"), 'h' => $sha, 't' => $tables, 'r' => $rows,
                 'd' => (int) ((microtime(true) - $t0) * 1000), 'm' => "Backup concluído: $tables tabelas, $rows registros.", 'id' => $id]
            );
        } catch (\Throwable $e) {
            @unlink($tmpGz);
            @unlink("$dir/$name.part");
            $this->db->run("UPDATE backups SET status = 'failed', message = :m, duration_ms = :d WHERE id = :id",
                ['m' => mb_substr($e->getMessage(), 0, 1000), 'd' => (int) ((microtime(true) - $t0) * 1000), 'id' => $id]);
            throw $e;
        }
        if ($verify) {
            $this->verify($id, $password);
        } else {
            $this->db->run("UPDATE backups SET verify_status = 'skipped', verify_message = 'Verificação desativada nas configurações.' WHERE id = :id", ['id' => $id]);
        }
        $this->applyRetention();
        return $this->get($id);
    }

    /** @return array{0:int,1:int} tables, rows */
    private function export(string $gzFile): array
    {
        $pdo = $this->db->pdo();
        $gz = gzopen($gzFile, 'wb6');
        if (!$gz) {
            throw new \RuntimeException("Não foi possível gravar $gzFile.");
        }
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $tables = $this->tables();
            $mig = array_values(array_map(fn ($m) => $m['file'], array_filter((new Migrator($this->db))->status(), fn ($m) => $m['applied'])));
            gzwrite($gz, json_encode([
                'format' => 'opengraph-backup', 'version' => 1, 'created_at' => gmdate('c'),
                'og_version' => defined('OG_VERSION') ? OG_VERSION : null,
                'app_key_fp' => self::appKeyFingerprint(),
                'migrations' => $mig,
                'tables' => array_map(fn ($t) => ['name' => $t['name'], 'columns' => $t['columns']], $tables),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            $trailer = [];
            $total = 0;
            foreach ($tables as $i => $t) {
                $ctx = hash_init('sha256');
                $n = 0;
                $pdo->exec('DECLARE og_bk NO SCROLL CURSOR FOR ' . $this->selectSql('public', $t['name'], $t['columns'], $t['order']));
                do {
                    $batch = $pdo->query('FETCH 1000 FROM og_bk')->fetchAll(\PDO::FETCH_COLUMN);
                    foreach ($batch as $json) {
                        hash_update($ctx, $json . "\n");
                        gzwrite($gz, $i . "\t" . $json . "\n");
                        $n++;
                    }
                } while (count($batch) === 1000);
                $pdo->exec('CLOSE og_bk');
                $trailer[$t['name']] = ['rows' => $n, 'sha256' => hash_final($ctx)];
                $total += $n;
            }
            gzwrite($gz, json_encode(['end' => true, 'tables' => $trailer], JSON_THROW_ON_ERROR) . "\n");
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            gzclose($gz);
            throw $e;
        }
        gzclose($gz);
        return [count($tables), $total];
    }

    /**
     * Application tables in foreign-key order (parents first).
     *
     * @return list<array{name:string,columns:list<string>,order:list<string>}>
     */
    public function tables(string $schema = 'public'): array
    {
        $names = array_column($this->db->all(
            "SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = :s AND c.relkind = 'r' ORDER BY c.relname", ['s' => $schema]
        ), 'relname');
        $names = array_values(array_diff($names, self::SKIP));
        $deps = [];
        foreach ($this->db->all(
            "SELECT c.relname AS child, p.relname AS parent FROM pg_constraint k
               JOIN pg_class c ON c.oid = k.conrelid JOIN pg_class p ON p.oid = k.confrelid
               JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE k.contype = 'f' AND n.nspname = :s AND c.oid <> p.oid", ['s' => $schema]
        ) as $r) {
            $deps[$r['child']][] = $r['parent'];
        }
        $sorted = [];
        $visit = function (string $t, array $stack) use (&$visit, &$sorted, $deps, $names) {
            if (in_array($t, $sorted, true) || in_array($t, $stack, true) || !in_array($t, $names, true)) {
                return;
            }
            foreach ($deps[$t] ?? [] as $p) {
                $visit($p, [...$stack, $t]);
            }
            $sorted[] = $t;
        };
        foreach ($names as $t) {
            $visit($t, []);
        }
        $out = [];
        foreach ($sorted as $t) {
            $cols = array_column($this->db->all(
                'SELECT a.attname FROM pg_attribute a WHERE a.attrelid = to_regclass(:t) AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum',
                ['t' => self::qi($schema) . '.' . self::qi($t)]
            ), 'attname');
            $pk = array_column($this->db->all(
                "SELECT a.attname FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
                  WHERE i.indrelid = to_regclass(:t) AND i.indisprimary ORDER BY array_position(i.indkey, a.attnum)",
                ['t' => self::qi($schema) . '.' . self::qi($t)]
            ), 'attname');
            $out[] = ['name' => $t, 'columns' => $cols, 'order' => $pk];
        }
        return $out;
    }

    /** Deterministic JSON per row, restricted to $columns. */
    private function selectSql(string $schema, string $table, array $columns, array $order): string
    {
        $cols = implode(', ', array_map(fn ($c) => self::qi($c), $columns));
        $ord = $order ? implode(', ', array_map(fn ($c) => 'x.' . self::qi($c), $order)) : 'x::text';
        return "SELECT row_to_json(x)::text FROM (SELECT $cols FROM " . self::qi($schema) . '.' . self::qi($table) . ") x ORDER BY $ord";
    }

    public static function qi(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }

    public static function appKeyFingerprint(): string
    {
        return substr(hash('sha256', 'og-backup-fp|' . (string) Env::get('APP_KEY', '')), 0, 16);
    }

    // ------------------------------------------------------------------ reading

    /** Opens a backup (decrypting to a temp file if needed). Returns the gzip path to read and whether it is temporary. */
    private function openPlain(string $file, ?string $password): array
    {
        if (!BackupFile::isEncrypted($file)) {
            return [$file, false];
        }
        if ($password === null || $password === '') {
            throw new BackupPasswordRequired('Este backup é criptografado: informe a senha.');
        }
        $tmp = $this->dir() . '/.dec-' . bin2hex(random_bytes(6)) . '.gz';
        try {
            BackupFile::decrypt($file, $tmp, $password);
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
        return [$tmp, true];
    }

    /**
     * Streams a backup. $onRow(int $tableIdx, string $json) for each row.
     *
     * @return array{header:array<string,mixed>,trailer:array<string,mixed>}
     */
    private function read(string $gzFile, callable $onRow, ?callable $onTableEnd = null): array
    {
        $gz = gzopen($gzFile, 'rb');
        if (!$gz) {
            throw new \RuntimeException('Não foi possível abrir o backup.');
        }
        try {
            $header = json_decode((string) gzgets($gz), true);
            if (!is_array($header) || ($header['format'] ?? '') !== 'opengraph-backup') {
                throw new \RuntimeException('Arquivo não é um backup do OpenGraph.');
            }
            $trailer = null;
            $cur = -1;
            $counts = [];
            $hashes = [];
            while (($line = gzgets($gz)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    throw new \RuntimeException('Backup incompleto: o arquivo termina no meio de um registro (truncado).');
                }
                $line = rtrim($line, "\n");
                if ($line === '') {
                    continue;
                }
                if ($line[0] === '{') {
                    $trailer = json_decode($line, true);
                    break;
                }
                $tab = strpos($line, "\t");
                $idx = (int) substr($line, 0, (int) $tab);
                $json = substr($line, (int) $tab + 1);
                if ($tab === false || !isset($header['tables'][$idx])) {
                    throw new \RuntimeException('Backup corrompido (linha inválida).');
                }
                if ($idx !== $cur) {
                    if ($cur >= 0 && $onTableEnd) {
                        $onTableEnd($cur);
                    }
                    $cur = $idx;
                    $hashes[$idx] = hash_init('sha256');
                    $counts[$idx] = 0;
                }
                hash_update($hashes[$idx], $json . "\n");
                $counts[$idx]++;
                $onRow($idx, $json);
            }
            if ($cur >= 0 && $onTableEnd) {
                $onTableEnd($cur);
            }
            if (!is_array($trailer) || empty($trailer['end'])) {
                throw new \RuntimeException('Backup incompleto: o final do arquivo está faltando (truncado).');
            }
            foreach ($header['tables'] as $i => $t) {
                $exp = $trailer['tables'][$t['name']] ?? null;
                $n = $counts[$i] ?? 0;
                $h = isset($hashes[$i]) ? hash_final($hashes[$i]) : hash('sha256', '');
                if (!$exp || (int) $exp['rows'] !== $n || !hash_equals((string) $exp['sha256'], $h)) {
                    throw new \RuntimeException("Tabela {$t['name']}: conteúdo não confere com o registrado no backup (corrompido).");
                }
            }
            return ['header' => $header, 'trailer' => $trailer];
        } finally {
            gzclose($gz);
        }
    }

    // ------------------------------------------------------------------ verify

    /**
     * Full verification. Updates the history row and returns its new state.
     *
     * @return array<string,mixed>
     */
    public function verify(int $id, ?string $password = null): array
    {
        $b = $this->get($id);
        try {
            if (!$b['filename'] || !is_file($this->path($b))) {
                throw new \RuntimeException('Arquivo não encontrado no servidor.');
            }
            $msg = $this->verifyFile($this->path($b), $password ?? ($b['encrypted'] ? $this->password() : null), $b['sha256']);
            $this->db->run("UPDATE backups SET verify_status = 'ok', verify_message = :m, verified_at = now() WHERE id = :id", ['m' => $msg, 'id' => $id]);
        } catch (BackupPasswordRequired $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->db->run("UPDATE backups SET verify_status = 'failed', verify_message = :m, verified_at = now() WHERE id = :id",
                ['m' => mb_substr($e->getMessage(), 0, 1000), 'id' => $id]);
        }
        return $this->get($id);
    }

    /** @return string human summary; throws on any problem */
    public function verifyFile(string $file, ?string $password, ?string $sha256 = null): string
    {
        if ($sha256 !== null && !hash_equals($sha256, (string) hash_file('sha256', $file))) {
            throw new \RuntimeException('SHA-256 do arquivo mudou desde a criação (arquivo alterado ou corrompido).');
        }
        [$plain, $tmp] = $this->openPlain($file, $password);
        $pdo = $this->db->pdo();
        $schema = 'og_verify_' . bin2hex(random_bytes(4));
        $pdo->beginTransaction();
        try {
            $pdo->exec('CREATE SCHEMA ' . self::qi($schema));
            $header = $this->peekHeader($plain);
            $current = array_column($this->tables(), null, 'name');
            // Throw-away copies with the same column types as the live tables.
            $targets = [];
            foreach ($header['tables'] as $i => $t) {
                if (!isset($current[$t['name']])) {
                    $targets[$i] = null; // table no longer exists in this version: integrity-checked only
                    continue;
                }
                $pdo->exec('CREATE TABLE ' . self::qi($schema) . '.' . self::qi($t['name']) . ' (LIKE public.' . self::qi($t['name']) . ' INCLUDING DEFAULTS)');
                $targets[$i] = ['name' => $t['name'], 'columns' => array_values(array_intersect($t['columns'], $current[$t['name']]['columns']))];
            }
            $loader = new BatchLoader($pdo, $schema, $targets, false);
            $read = $this->read($plain, [$loader, 'add'], [$loader, 'flushTable']);
            // Re-read every row from PostgreSQL and compare with the backup.
            $rows = 0;
            foreach ($header['tables'] as $i => $t) {
                if ($targets[$i] === null || $targets[$i]['columns'] !== $t['columns']) {
                    continue; // schema changed since the backup: compared by integrity only
                }
                $order = $current[$t['name']]['order'] ?? [];
                $ctx = hash_init('sha256');
                $n = 0;
                foreach ($pdo->query($this->selectSql($schema, $t['name'], $t['columns'], $order))->fetchAll(\PDO::FETCH_COLUMN) as $json) {
                    hash_update($ctx, $json . "\n");
                    $n++;
                }
                $exp = $read['trailer']['tables'][$t['name']];
                if ($n !== (int) $exp['rows'] || !hash_equals((string) $exp['sha256'], hash_final($ctx))) {
                    throw new \RuntimeException("Restauração de teste: tabela {$t['name']} não ficou idêntica ao backup.");
                }
                $rows += $n;
            }
            $warn = ($header['app_key_fp'] ?? '') !== self::appKeyFingerprint()
                ? ' Atenção: gerado com outra APP_KEY (senhas do Zabbix/SMTP e 2FA precisariam ser recadastrados).' : '';
            return sprintf('Integridade OK e restauração de teste idêntica: %d tabelas, %d registros.%s', count($header['tables']), $rows, $warn);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack(); // throw-away schema disappears with the rollback
            }
            if ($tmp) {
                @unlink($plain);
            }
        }
    }

    /** @return array<string,mixed> */
    private function peekHeader(string $gzFile): array
    {
        $gz = gzopen($gzFile, 'rb');
        $h = $gz ? json_decode((string) gzgets($gz), true) : null;
        if ($gz) {
            gzclose($gz);
        }
        if (!is_array($h) || ($h['format'] ?? '') !== 'opengraph-backup' || !is_array($h['tables'] ?? null)) {
            throw new \RuntimeException('Arquivo não é um backup do OpenGraph.');
        }
        foreach ($h['tables'] as $t) {
            if (!is_string($t['name'] ?? null) || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $t['name']) || !is_array($t['columns'] ?? null)) {
                throw new \RuntimeException('Cabeçalho do backup inválido.');
            }
            foreach ($t['columns'] as $c) {
                if (!is_string($c) || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $c)) {
                    throw new \RuntimeException('Cabeçalho do backup inválido.');
                }
            }
        }
        return $h;
    }

    // ------------------------------------------------------------------ restore

    /**
     * Replaces ALL application data with the backup. A safety backup of the current
     * data is taken first; the restore runs in one transaction (all or nothing).
     *
     * @return array<string,mixed> summary
     */
    public function restore(string $file, ?string $password, ?string $actor): array
    {
        // 1. Integrity of the file before touching anything.
        [$plain, $tmp] = $this->openPlain($file, $password);
        try {
            $header = $this->peekHeader($plain);
            $this->read($plain, static fn () => null);
            $applied = array_values(array_map(fn ($m) => $m['file'], array_filter((new Migrator($this->db))->status(), fn ($m) => $m['applied'])));
            $newer = array_diff($header['migrations'] ?? [], $applied);
            if ($newer) {
                throw new \RuntimeException('O backup é de uma versão mais nova do OpenGraph (' . implode(', ', $newer) . '). Atualize esta instalação antes de restaurar.');
            }

            // 2. Safety backup of what is there now.
            $safety = $this->create('safety', $actor, $this->password(), null);

            // 3. Replace everything in one transaction.
            $pdo = $this->db->pdo();
            $current = $this->tables();
            $currentNames = array_column($current, 'name');
            $pdo->beginTransaction();
            try {
                $truncate = array_merge($currentNames, ['zabbix_cache']);
                $pdo->exec('TRUNCATE ' . implode(', ', array_map(fn ($t) => 'public.' . self::qi($t), $truncate)) . ' RESTART IDENTITY CASCADE');
                $targets = [];
                foreach ($header['tables'] as $i => $t) {
                    $cur = array_values(array_filter($current, fn ($c) => $c['name'] === $t['name']))[0] ?? null;
                    $targets[$i] = $cur ? ['name' => $t['name'], 'columns' => array_values(array_intersect($t['columns'], $cur['columns']))] : null;
                }
                $loader = new BatchLoader($pdo, 'public', $targets, true);
                $this->read($plain, [$loader, 'add'], [$loader, 'flushTable']);
                // Identity sequences continue after the restored ids.
                foreach ($this->db->all(
                    "SELECT c.relname AS t, a.attname AS col FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid
                       JOIN pg_namespace n ON n.oid = c.relnamespace
                      WHERE n.nspname = 'public' AND a.attidentity <> '' AND c.relkind = 'r'"
                ) as $r) {
                    $q = 'public.' . self::qi($r['t']);
                    $pdo->exec("SELECT setval(pg_get_serial_sequence('$q', " . $pdo->quote($r['col']) . "),
                                 COALESCE((SELECT max(" . self::qi($r['col']) . ") FROM $q), 0) + 1, false)");
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw new \RuntimeException('Restauração cancelada, nada foi alterado: ' . $e->getMessage(), 0, $e);
            }
            $rows = array_sum(array_map(fn ($t) => (int) $t['rows'], $this->peekTrailerCounts($plain)));
            $warn = ($header['app_key_fp'] ?? '') !== self::appKeyFingerprint();
            return [
                'tables' => count($header['tables']), 'rows' => $rows, 'safety_id' => $safety['id'],
                'backup_created_at' => $header['created_at'] ?? null, 'app_key_mismatch' => $warn,
            ];
        } finally {
            if ($tmp) {
                @unlink($plain);
            }
        }
    }

    /** @return array<string,array{rows:int}> */
    private function peekTrailerCounts(string $gzFile): array
    {
        $r = $this->read($gzFile, static fn () => null);
        return $r['trailer']['tables'] ?? [];
    }

    /** Registers an uploaded file in the history (kind "uploaded"). */
    public function adoptUpload(string $tmpFile, string $originalName, ?string $actor): array
    {
        $enc = BackupFile::isEncrypted($tmpFile);
        $id = (int) $this->db->scalar(
            "INSERT INTO backups (kind, status, encrypted, created_by, message) VALUES ('uploaded', 'ok', :e, :u, :m) RETURNING id",
            ['e' => $enc, 'u' => $actor, 'm' => 'Enviado: ' . mb_substr(preg_replace('/[^\w.\- ]+/u', '_', $originalName) ?? '', 0, 120)]
        );
        $name = sprintf('opengraph-%s-uploaded-%d.ogbak', date('Ymd-His'), $id);
        $dest = $this->dir() . "/$name";
        if (!move_uploaded_file($tmpFile, $dest) && !rename($tmpFile, $dest)) {
            $this->db->run('DELETE FROM backups WHERE id = :id', ['id' => $id]);
            throw new \RuntimeException('Falha ao salvar o arquivo enviado.');
        }
        @chmod($dest, 0600);
        $this->db->run('UPDATE backups SET filename = :f, size_bytes = :s, sha256 = :h WHERE id = :id',
            ['f' => $name, 's' => filesize($dest), 'h' => hash_file('sha256', $dest), 'id' => $id]);
        return $this->get($id);
    }

    // ------------------------------------------------------------------ history

    /** @return array<string,mixed> */
    public function get(int $id): array
    {
        $b = $this->db->one('SELECT * FROM backups WHERE id = :id', ['id' => $id]);
        if (!$b) {
            throw new \OutOfBoundsException('Backup não encontrado.');
        }
        return $b;
    }

    public function path(array $b): string
    {
        $f = basename((string) $b['filename']);
        return $this->dir . '/' . $f;
    }

    /** @return list<array<string,mixed>> */
    public function history(int $limit = 100): array
    {
        return $this->db->all('SELECT id, kind, status, filename, size_bytes, sha256, encrypted, tables_count, rows_count, duration_ms,
                                      message, verify_status, verify_message, verified_at, created_by, created_at
                                 FROM backups WHERE status <> \'deleted\' ORDER BY id DESC LIMIT :l', ['l' => $limit]);
    }

    public function delete(int $id): void
    {
        $b = $this->get($id);
        if ($b['filename']) {
            @unlink($this->path($b));
        }
        $this->db->run("UPDATE backups SET status = 'deleted' WHERE id = :id", ['id' => $id]);
    }

    public function applyRetention(): int
    {
        $keep = (int) ($this->db->scalar('SELECT keep_count FROM backup_settings WHERE id = 1') ?? 14);
        $removed = 0;
        foreach ([["kind IN ('manual', 'scheduled')", $keep], ["kind = 'safety'", self::KEEP_SAFETY], ["kind = 'uploaded'", self::KEEP_UPLOADED]] as [$where, $n]) {
            foreach ($this->db->all("SELECT id FROM backups WHERE $where AND status IN ('ok', 'failed') ORDER BY id DESC OFFSET :n", ['n' => $n]) as $r) {
                $this->delete((int) $r['id']);
                $removed++;
            }
        }
        // Rows stuck in "running" (process killed) become failures after 6 h.
        $this->db->run("UPDATE backups SET status = 'failed', message = 'Interrompido.' WHERE status = 'running' AND created_at < now() - interval '6 hours'");
        return $removed;
    }

    /** Live row counts, for the "dados no banco" box. @return array<string,int> */
    public function liveCounts(): array
    {
        $out = [];
        foreach ($this->tables() as $t) {
            $out[$t['name']] = (int) $this->db->scalar('SELECT count(*) FROM public.' . self::qi($t['name']));
        }
        return $out;
    }
}
