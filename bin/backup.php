<?php
declare(strict_types=1);

/**
 * Daily PostgreSQL backup (pg_dump custom format) + copy of config/.env.
 *
 * Runs as ROOT from opengraph-backup.timer (install.sh --backup). Files go to
 * /var/backups/opengraph (0700 root) and the status to /var/lib/opengraph/backup-status.json
 * which the Admin "Segurança e Atualizações" tab shows.
 *
 *   sudo php /var/www/opengraph/bin/backup.php [--dir /var/backups/opengraph] [--keep 14]
 *
 * Restore:  pg_restore --clean --if-exists --no-owner -h HOST -U USER -d DB opengraph-AAAAMMDD-HHMMSS.dump
 * The .env copy holds APP_KEY: without it the encrypted Zabbix/SMTP secrets and 2FA seeds are unreadable.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "Execute como root.\n");
    exit(1);
}
define('OG_ROOT', dirname(__DIR__));
require OG_ROOT . '/src/Core/Env.php';

use OpenGraph\Core\Env;

$opt = getopt('', ['dir:', 'keep:', 'env:']);
$dir = rtrim((string) ($opt['dir'] ?? '/var/backups/opengraph'), '/');
$keep = max(1, min(365, (int) ($opt['keep'] ?? 14)));
$envFile = (string) ($opt['env'] ?? OG_ROOT . '/config/.env');
$stateDir = getenv('OPENGRAPH_STATE_DIR') ?: '/var/lib/opengraph';
$statusFile = "$stateDir/backup-status.json";

$status = is_file($statusFile) ? (json_decode((string) file_get_contents($statusFile), true) ?: []) : [];
$status = array_merge($status, ['enabled' => true, 'dir' => $dir, 'keep_days' => $keep, 'last_run_at' => gmdate('c')]);

function save_status(string $file, array $s): void
{
    @mkdir(dirname($file), 0755, true);
    $tmp = tempnam(dirname($file), '.backup-status.');
    file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    chmod($tmp, 0644);
    rename($tmp, $file);
}

function fail(string $file, array $s, string $msg): never
{
    $s['last_error'] = $msg;
    save_status($file, $s);
    fwrite(STDERR, "backup: ERRO: $msg\n");
    exit(1);
}

umask(077);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    fail($statusFile, $status, "não foi possível criar $dir");
}
chmod($dir, 0700);
// config/ is writable by www-data: never follow a planted symlink as root.
if (is_link($envFile) || !is_file($envFile)) {
    fail($statusFile, $status, "$envFile ausente ou inválido");
}
Env::load($envFile);
if (!Env::isInstalled()) {
    fail($statusFile, $status, 'OpenGraph ainda não foi configurado (/setup).');
}

$stamp = date('Ymd-His');
$dump = "$dir/opengraph-$stamp.dump";
$pgpass = tempnam($dir, '.pgpass.');
$esc = fn (string $v) => str_replace([':', '\\'], ['\\:', '\\\\'], $v);
$host = (string) Env::get('DB_HOST', 'localhost');
$port = (string) Env::get('DB_PORT', '5432');
$db = (string) Env::get('DB_NAME', 'opengraph');
$user = (string) Env::get('DB_USER', '');
file_put_contents($pgpass, implode(':', [$esc($host), $esc($port), $esc($db), $esc($user), $esc((string) Env::get('DB_PASSWORD', ''))]) . "\n");
chmod($pgpass, 0600);

$cmd = ['pg_dump', '--format=custom', '--compress=6', '--no-owner', '--no-privileges', '-h', $host, '-p', $port, '-U', $user, '-d', $db, '-f', "$dump.part"];
$env = ['PGPASSFILE' => $pgpass, 'PGSSLMODE' => (string) Env::get('DB_SSLMODE', 'prefer'), 'PGCONNECT_TIMEOUT' => '15', 'PATH' => '/usr/bin:/bin', 'LC_ALL' => 'C'];
$p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
if (!is_resource($p)) {
    @unlink($pgpass);
    fail($statusFile, $status, 'pg_dump não encontrado (apt install postgresql-client).');
}
stream_get_contents($pipes[1]);
$err = trim((string) stream_get_contents($pipes[2]));
$code = proc_close($p);
@unlink($pgpass);
if ($code !== 0 || !is_file("$dump.part") || filesize("$dump.part") === 0) {
    @unlink("$dump.part");
    fail($statusFile, $status, 'pg_dump falhou (código ' . $code . '): ' . mb_substr($err, 0, 500));
}
rename("$dump.part", $dump);
copy($envFile, "$dir/env-$stamp.env");
chmod("$dir/env-$stamp.env", 0600);

// Retention
$removed = 0;
foreach (array_merge(glob("$dir/opengraph-*.dump") ?: [], glob("$dir/env-*.env") ?: []) as $f) {
    if (filemtime($f) < time() - $keep * 86400) {
        $removed += (int) @unlink($f);
    }
}

$status['last_success_at'] = gmdate('c');
$status['last_file'] = basename($dump);
$status['last_size'] = filesize($dump);
$status['last_error'] = null;
$status['count'] = count(glob("$dir/opengraph-*.dump") ?: []);
save_status($statusFile, $status);
printf("backup: %s (%d bytes), %d arquivo(s) antigo(s) removido(s).\n", $dump, filesize($dump), $removed);
