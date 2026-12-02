<?php
declare(strict_types=1);

namespace OpenGraph\Backup;

/** Inserts rows in batches with json_populate_recordset (PostgreSQL does all type conversion). */
final class BatchLoader
{
    private int $cur = -1;
    /** @var list<string> */
    private array $buf = [];
    private int $bytes = 0;

    /** @param array<int,array{name:string,columns:list<string>}|null> $tables */
    public function __construct(private \PDO $pdo, private string $schema, private array $tables, private bool $identity)
    {
    }

    public function add(int $idx, string $json): void
    {
        if ($idx !== $this->cur) {
            $this->flush();
            $this->cur = $idx;
        }
        if (($this->tables[$idx] ?? null) === null) {
            return; // table no longer exists here
        }
        $this->buf[] = $json;
        $this->bytes += strlen($json);
        if (count($this->buf) >= 500 || $this->bytes >= 4194304) {
            $this->flush();
        }
    }

    public function flushTable(int $idx): void
    {
        $this->flush();
    }

    private function flush(): void
    {
        if (!$this->buf || ($t = $this->tables[$this->cur] ?? null) === null) {
            $this->buf = [];
            $this->bytes = 0;
            return;
        }
        $q = BackupService::qi($this->schema) . '.' . BackupService::qi($t['name']);
        $cols = implode(', ', array_map(fn ($c) => BackupService::qi($c), $t['columns']));
        $st = $this->pdo->prepare("INSERT INTO $q ($cols)" . ($this->identity ? ' OVERRIDING SYSTEM VALUE' : '')
            . " SELECT $cols FROM json_populate_recordset(NULL::$q, CAST(:j AS json))");
        $st->execute(['j' => '[' . implode(',', $this->buf) . ']']);
        $this->buf = [];
        $this->bytes = 0;
    }
}
