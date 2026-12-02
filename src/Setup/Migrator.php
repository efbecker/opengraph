<?php
declare(strict_types=1);

namespace OpenGraph\Setup;

use OpenGraph\Core\Database;

/**
 * Applies migrations/schema.sql followed by migrations/NNNN_*.sql in order,
 * recording each file in schema_migrations.
 */
final class Migrator
{
    public function __construct(private Database $db, private string $dir = OG_ROOT . '/migrations')
    {
    }

    /** @return list<string> */
    public function files(): array
    {
        $files = glob($this->dir . '/[0-9]*.sql') ?: [];
        sort($files, SORT_STRING);
        array_unshift($files, $this->dir . '/schema.sql');
        return $files;
    }

    /** @return list<array{file:string,applied:bool}> */
    public function status(): array
    {
        $applied = [];
        try {
            foreach ($this->db->all('SELECT filename FROM schema_migrations') as $r) {
                $applied[$r['filename']] = true;
            }
        } catch (\PDOException) {
            // table does not exist yet
        }
        return array_map(fn ($f) => ['file' => basename($f), 'applied' => isset($applied[basename($f)])], $this->files());
    }

    /**
     * @param (callable(string):void)|null $log
     * @return list<string> applied files
     */
    public function migrate(?callable $log = null): array
    {
        $log ??= static fn () => null;
        $done = [];
        $pdo = $this->db->pdo();
        // Serialise concurrent migration runs.
        $pdo->exec('SELECT pg_advisory_lock(727001)');
        try {
            foreach ($this->files() as $file) {
                $name = basename($file);
                $sql = (string) file_get_contents($file);
                $sum = hash('sha256', $sql);
                $exists = false;
                try {
                    $exists = (bool) $this->db->scalar('SELECT 1 FROM schema_migrations WHERE filename = :f', ['f' => $name]);
                } catch (\PDOException) {
                }
                if ($exists) {
                    $log("· $name já aplicado");
                    continue;
                }
                $log("→ aplicando $name");
                $pdo->beginTransaction();
                try {
                    $pdo->exec($sql);
                    $this->db->run('INSERT INTO schema_migrations (filename, checksum) VALUES (:f, :c)', ['f' => $name, 'c' => $sum]);
                    $pdo->commit();
                } catch (\Throwable $e) {
                    $pdo->rollBack();
                    throw new \RuntimeException("Falha na migration $name: " . $e->getMessage(), 0, $e);
                }
                $done[] = $name;
            }
        } finally {
            $pdo->exec('SELECT pg_advisory_unlock(727001)');
        }
        return $done;
    }
}
