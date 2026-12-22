<?php
declare(strict_types=1);

namespace OpenGraph\Dashboard;

use OpenGraph\Core\Database;
use OpenGraph\Core\HttpException;
use OpenGraph\Zabbix\ZabbixService;

/**
 * Resolved data of a dashboard, shared by everybody looking at it (users and TVs).
 *
 * Without this, N screens on the same dashboard meant N times the same Zabbix calls,
 * each holding a PHP-FPM process. Now, per dashboard and range:
 *  - fresh result stored: served as is, no Zabbix call and no JSON decoding;
 *  - expired: one request refreshes it, the others get the previous result meanwhile;
 *  - nothing stored yet: one request computes, the others wait briefly and are then told
 *    to ask again (503 "busy"), so they don't sit on PHP-FPM processes.
 * Also, at most OG_DATA_SLOTS requests (set by install.sh in the FPM pool) wait for Zabbix
 * at once: a slow Zabbix never takes the processes that login and pages need.
 *
 * Coordination uses PostgreSQL advisory locks, which vanish with the connection: a
 * process that dies never leaves a dashboard locked.
 */
final class DashboardData
{
    private const LOCK_SLOT = 727100;
    private const LOCK_KEY = 727101;
    private const MIN_TTL = 3;
    private const MAX_TTL = 300;
    private const WAIT_S = 1.0;

    public function __construct(private Database $db, private ZabbixService $zabbix)
    {
    }

    /**
     * @param list<array{id:int|string,metrics:list<array<string,mixed>>}> $widgets
     * @param callable(int):array<string,mixed> $loader authorised connection row, or throws
     * @return string JSON {"widgets":{…},"range":"…","generated_at":…}
     */
    public function json(int $dashboardId, array $widgets, string $range, callable $loader): string
    {
        // Every connection is authorised for this request before a shared result is used.
        $conns = [];
        $shareable = true;
        foreach ($widgets as $w) {
            foreach ($w['metrics'] as $m) {
                $id = (int) ($m['connection_id'] ?? 0);
                if (isset($conns[$id])) {
                    continue;
                }
                try {
                    $conns[$id] = $loader($id);
                } catch (\Throwable) {
                    $shareable = false;
                }
            }
        }
        if (!$conns) {
            return $this->compute($widgets, $range, $loader); // nothing to ask Zabbix
        }
        if (!$shareable) {
            $slot = $this->slot() ?? throw $this->busy();
            try {
                return $this->compute($widgets, $range, $loader);
            } finally {
                $this->unlock(self::LOCK_SLOT, $slot);
            }
        }
        ksort($conns);
        $key = hash('sha256', 'dashboard|' . json_encode([
            $dashboardId, $range, $widgets, array_map(fn ($c) => [$c['id'], $c['updated_at'] ?? null], array_values($conns)),
        ]));
        $ttl = max(self::MIN_TTL, min(self::MAX_TTL, ...array_map(fn ($c) => (int) $c['cache_ttl_s'], array_values($conns))));

        $hit = $this->read($key);
        if ($hit && $hit['fresh']) {
            return $hit['json'];
        }
        $lock = (int) $this->db->scalar('SELECT hashtext(:k)', ['k' => $key]);
        $deadline = microtime(true) + self::WAIT_S;
        while (true) {
            if ($this->lock(self::LOCK_KEY, $lock)) {
                try {
                    // Another request may have finished between the read and the lock.
                    $again = $this->read($key);
                    if ($again && $again['fresh']) {
                        return $again['json'];
                    }
                    $slot = $this->slot();
                    if ($slot !== null) {
                        try {
                            $t0 = microtime(true);
                            $json = $this->compute($widgets, $range, $loader);
                            // A dashboard that takes long to resolve is refreshed less often.
                            $took = (int) ceil((microtime(true) - $t0) * 2);
                            $this->write($key, (int) array_key_first($conns), $json, min(self::MAX_TTL, max($ttl, $took)));
                            return $json;
                        } finally {
                            $this->unlock(self::LOCK_SLOT, $slot);
                        }
                    }
                } finally {
                    $this->unlock(self::LOCK_KEY, $lock);
                }
            }
            if ($hit) {
                return $hit['json']; // previous result, while someone else refreshes it
            }
            if (microtime(true) >= $deadline) {
                throw $this->busy();
            }
            usleep(200000);
            $hit = $this->read($key);
            if ($hit) {
                return $hit['json'];
            }
        }
    }

    private function busy(): HttpException
    {
        return new HttpException(503, 'Consultando o Zabbix…', ['code' => 'busy']);
    }

    private function compute(array $widgets, string $range, callable $loader): string
    {
        $out = [];
        foreach ($widgets as $w) {
            $out[(string) $w['id']] = $w['metrics'] ? $this->zabbix->resolveMetrics($w['metrics'], $range, $loader) : new \stdClass();
        }
        return json_encode(
            ['widgets' => (object) $out, 'range' => $range, 'generated_at' => time()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * Stored in zabbix_cache (as a string, to keep the order of the keys) under one of the
     * dashboard's connections: editing or deleting that connection also drops it.
     * @return array{json:string,fresh:bool}|null
     */
    private function read(string $key): ?array
    {
        $r = $this->db->one(
            "SELECT response->>'j' AS json, expires_at > now() AS fresh FROM zabbix_cache
              WHERE cache_key = :k AND expires_at > now() - interval '5 minutes'",
            ['k' => $key]
        );
        return $r ? ['json' => (string) $r['json'], 'fresh' => (bool) $r['fresh']] : null;
    }

    private function write(string $key, int $connId, string $json, int $ttl): void
    {
        $this->db->run(
            "INSERT INTO zabbix_cache (cache_key, connection_id, method, response, expires_at)
             VALUES (:k, :c, 'dashboard.data', CAST(:r AS jsonb), now() + make_interval(secs => :t))
             ON CONFLICT (cache_key) DO UPDATE SET response = EXCLUDED.response, expires_at = EXCLUDED.expires_at, created_at = now()",
            ['k' => $key, 'c' => $connId, 'r' => json_encode(['j' => $json], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 't' => $ttl]
        );
    }

    private function slot(): ?int
    {
        $n = max(1, (int) (getenv('OG_DATA_SLOTS') ?: 4));
        $first = random_int(0, $n - 1);
        for ($i = 0; $i < $n; $i++) {
            $slot = ($first + $i) % $n;
            if ($this->lock(self::LOCK_SLOT, $slot)) {
                return $slot;
            }
        }
        return null;
    }

    private function lock(int $space, int $id): bool
    {
        return (bool) $this->db->scalar('SELECT pg_try_advisory_lock(:s, :i)', ['s' => $space, 'i' => $id]);
    }

    private function unlock(int $space, int $id): void
    {
        $this->db->scalar('SELECT pg_advisory_unlock(:s, :i)', ['s' => $space, 'i' => $id]);
    }
}
