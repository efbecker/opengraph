<?php
declare(strict_types=1);

namespace OpenGraph\Core;

use PDO;
use PDOStatement;

final class Database
{
    private static ?Database $instance = null;

    public function __construct(private PDO $pdo)
    {
    }

    /** @param array{host:string,port:int|string,name:string,user:string,password:string,sslmode?:string} $cfg */
    public static function connect(array $cfg, int $timeout = 5): self
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=%d;application_name=opengraph',
            $cfg['host'],
            (int) $cfg['port'],
            $cfg['name'],
            $cfg['sslmode'] ?? 'prefer',
            $timeout
        );
        $pdo = new PDO($dsn, $cfg['user'], $cfg['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET TIME ZONE 'UTC'");
        return new self($pdo);
    }

    public static function get(): self
    {
        if (self::$instance === null) {
            self::$instance = self::connect([
                'host'     => Env::get('DB_HOST', '127.0.0.1'),
                'port'     => Env::get('DB_PORT', '5432'),
                'name'     => Env::get('DB_NAME', 'opengraph'),
                'user'     => Env::get('DB_USER', 'opengraph_app'),
                'password' => Env::get('DB_PASSWORD', ''),
                'sslmode'  => Env::get('DB_SSLMODE', 'prefer'),
            ]);
        }
        return self::$instance;
    }

    public static function setInstance(?Database $db): void
    {
        self::$instance = $db;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<string|int,mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_bool($v) => PDO::PARAM_BOOL,
                is_int($v)  => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default     => PDO::PARAM_STR,
            };
            $st->bindValue($name, $v, $type);
        }
        $st->execute();
        return $st;
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function scalar(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /**
     * @template T
     * @param callable(self):T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn($this);
            $this->pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
