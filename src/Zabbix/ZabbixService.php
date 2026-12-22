<?php
declare(strict_types=1);

namespace OpenGraph\Zabbix;

use OpenGraph\Core\Database;
use OpenGraph\Core\HttpException;
use OpenGraph\Security\Crypto;

/**
 * Server-side Zabbix proxy: tenant-scoped connections, decrypted secrets,
 * PostgreSQL short-TTL cache and the metric resolver that builds `og.data`.
 * The browser never talks to Zabbix and never sees API credentials.
 */
final class ZabbixService
{
    public const PURPOSE = 'zabbix-secret';

    /** Read-only methods the proxy accepts. */
    public const ALLOWED_METHODS = [
        'apiinfo.version', 'hostgroup.get', 'host.get', 'item.get',
        'history.get', 'trend.get', 'trigger.get', 'problem.get', 'event.get',
    ];

    /** Metric query modes (Grafana Zabbix datasource style). */
    public const QUERY_MODES = ['metrics', 'text', 'problems', 'problems_history'];

    public const RANGES = ['15m' => 900, '1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    private const MAX_POINTS = 360;

    /** @var array<int,ZabbixClient> */
    private array $clients = [];

    /** @var array<int,list<string>|null> allowed host group ids per connection (null = unrestricted) */
    private array $scopes = [];

    /**
     * Longest a web request may spend on Zabbix, all calls together: many panels times
     * timeout_s each could otherwise hold a PHP-FPM process for minutes
     * (max_execution_time doesn't count time spent waiting on the network).
     */
    public const MAX_REQUEST_S = 45;

    private float $deadline;

    public function __construct(private Database $db, private Crypto $crypto)
    {
        $this->deadline = microtime(true) + self::MAX_REQUEST_S;
    }

    /** @return array<string,mixed> */
    public function connection(int $id): array
    {
        $row = $this->db->one('SELECT * FROM zabbix_connections WHERE id = :id', ['id' => $id]);
        if (!$row) {
            throw new HttpException(404, 'Conexão Zabbix não encontrada.');
        }
        return $row;
    }

    public function encryptSecret(string $secret): string
    {
        return $this->crypto->encrypt($secret, self::PURPOSE);
    }

    /** @param array<string,mixed> $conn */
    public function client(array $conn): ZabbixClient
    {
        $id = (int) ($conn['id'] ?? 0);
        if ($id && isset($this->clients[$id])) {
            return $this->clients[$id];
        }
        $secret = isset($conn['secret']) ? (string) $conn['secret'] : $this->crypto->decrypt((string) $conn['secret_enc'], self::PURPOSE);
        $session = null;
        $version = $conn['zabbix_version'] ?? null;
        if ($id && ($conn['auth_type'] ?? '') === 'userpass') {
            $enc = $this->db->scalar(
                "SELECT response->>'s' FROM zabbix_cache WHERE cache_key = :k AND expires_at > now()",
                ['k' => $this->sessionKey($id)]
            );
            if ($enc) {
                try {
                    $session = $this->crypto->decrypt((string) $enc, 'zabbix-session');
                } catch (\Throwable) {
                }
            }
        }
        $c = new ZabbixClient(
            (string) $conn['url'],
            (string) $conn['auth_type'],
            $conn['username'] ?? null,
            $secret,
            (bool) $conn['verify_ssl'],
            (int) ($conn['timeout_s'] ?? 10),
            $version ?: null,
            $session,
            $this->deadline,
        );
        if ($id) {
            $this->clients[$id] = $c;
        }
        return $c;
    }

    private function sessionKey(int $connId): string
    {
        return hash('sha256', "session|$connId");
    }

    private function persistSession(array $conn, ZabbixClient $c): void
    {
        $id = (int) ($conn['id'] ?? 0);
        if (!$id || !$c->sessionChanged || $c->session === null) {
            return;
        }
        $c->sessionChanged = false;
        $this->db->run(
            "INSERT INTO zabbix_cache (cache_key, connection_id, method, response, expires_at)
             VALUES (:k, :c, 'user.login', CAST(:r AS jsonb), now() + interval '30 minutes')
             ON CONFLICT (cache_key) DO UPDATE SET response = EXCLUDED.response, expires_at = EXCLUDED.expires_at, created_at = now()",
            ['k' => $this->sessionKey($id), 'c' => $id, 'r' => json_encode(['s' => $this->crypto->encrypt($c->session, 'zabbix-session')])]
        );
    }

    /**
     * Cached, whitelisted API call.
     *
     * @param array<string,mixed> $conn
     */
    public function query(array $conn, string $method, array $params = [], ?int $ttl = null): mixed
    {
        if (!in_array($method, self::ALLOWED_METHODS, true)) {
            throw new HttpException(422, "Método Zabbix não permitido: $method");
        }
        if (!$conn['is_active']) {
            throw new HttpException(422, 'Conexão Zabbix desativada.');
        }
        $scope = $this->allowedGroupIds($conn);
        if ($scope !== null) {
            $params = $this->applyScope($conn, $method, $params, $scope);
            if ($params === null) {
                return [];
            }
        }
        return $this->cachedCall($conn, $method, $params, $ttl);
    }

    /**
     * Host groups this connection may read, from its optional "allowed_groups"
     * filter (exact name or /regex/). Protects tenants that share one Zabbix
     * API token: every proxied call is confined to these groups.
     *
     * @return list<string>|null null = unrestricted
     */
    public function allowedGroupIds(array $conn): ?array
    {
        $filter = trim((string) ($conn['allowed_groups'] ?? ''));
        if ($filter === '') {
            return null;
        }
        $id = (int) ($conn['id'] ?? 0);
        if ($id && array_key_exists($id, $this->scopes)) {
            return $this->scopes[$id];
        }
        $match = self::filterMatcher($filter);
        $groups = (array) $this->cachedCall($conn, 'hostgroup.get', ['output' => ['groupid', 'name']], max(300, (int) $conn['cache_ttl_s']));
        $ids = [];
        foreach ($groups as $g) {
            if ($match === null || $match((string) $g['name'])) {
                $ids[] = (string) $g['groupid'];
            }
        }
        if ($id) {
            $this->scopes[$id] = $ids;
        }
        return $ids;
    }

    /** @return array<string,mixed>|null null = nothing visible */
    private function applyScope(array $conn, string $method, array $params, array $scope): ?array
    {
        if (!$scope) {
            return $method === 'apiinfo.version' ? $params : null;
        }
        switch ($method) {
            case 'apiinfo.version':
                return $params;
            case 'history.get':
            case 'trend.get':
                $ids = self::ids($params['itemids'] ?? null);
                if (!$ids) {
                    return null;
                }
                $ok = (array) $this->cachedCall($conn, 'item.get', [
                    'itemids' => $ids, 'groupids' => $scope, 'output' => ['itemid'], 'webitems' => true,
                ], null);
                $params['itemids'] = array_values(array_intersect($ids, array_map('strval', array_column($ok, 'itemid'))));
                return $params['itemids'] ? $params : null;
            default:
                $want = self::ids($params['groupids'] ?? null);
                $groups = $want ? array_values(array_intersect($want, $scope)) : $scope;
                if (!$groups) {
                    return null;
                }
                $params['groupids'] = $groups;
                return $params;
        }
    }

    /**
     * Grafana Zabbix style name filter: '' or '*' = everything, '/re/flags' = regex,
     * anything else = exact name.
     *
     * @return (\Closure(string):bool)|null null = matches everything
     */
    public static function filterMatcher(string $filter): ?\Closure
    {
        $f = trim($filter);
        if ($f === '' || $f === '*' || $f === '/.*/') {
            return null;
        }
        if (preg_match('~^/(.+)/([a-z]*)$~s', $f, $m)) {
            if (str_contains($m[1], "\x01")) {
                throw new HttpException(422, "Regex inválida: $f");
            }
            $flags = implode('', array_unique(str_split(preg_replace('/[^imsx]/', '', $m[2]) . 'u')));
            $re = "\x01" . $m[1] . "\x01" . $flags;
            if (@preg_match($re, '') === false) {
                throw new HttpException(422, "Regex inválida: $f");
            }
            return static fn (string $s): bool => preg_match($re, $s) === 1;
        }
        return static fn (string $s): bool => $s === $f;
    }

    /** Cached raw call (no scope checks): callers must already be authorised. */
    private function cachedCall(array $conn, string $method, array $params, ?int $ttl): mixed
    {
        $ttl ??= (int) $conn['cache_ttl_s'];
        $id = (int) $conn['id'];
        $key = hash('sha256', $id . '|' . $method . '|' . json_encode($params));
        if ($ttl > 0) {
            $hit = $this->db->scalar(
                'SELECT response FROM zabbix_cache WHERE cache_key = :k AND expires_at > now()',
                ['k' => $key]
            );
            if ($hit !== null) {
                return json_decode((string) $hit, true)['r'] ?? null;
            }
        }
        $client = $this->client($conn);
        $result = $client->call($method, $params);
        $this->persistSession($conn, $client);
        if ($ttl > 0) {
            $this->db->run(
                'INSERT INTO zabbix_cache (cache_key, connection_id, method, response, expires_at)
                 VALUES (:k, :c, :m, CAST(:r AS jsonb), now() + make_interval(secs => :t))
                 ON CONFLICT (cache_key) DO UPDATE SET response = EXCLUDED.response, expires_at = EXCLUDED.expires_at, created_at = now()',
                ['k' => $key, 'c' => $id, 'm' => $method, 'r' => json_encode(['r' => $result], JSON_UNESCAPED_UNICODE), 't' => $ttl]
            );
            if (random_int(1, 100) === 1) {
                $this->db->run("DELETE FROM zabbix_cache WHERE expires_at < now() - interval '5 minutes'");
            }
        }
        return $result;
    }

    /**
     * "Testar Conexão": apiinfo.version + host.get(limit 1).
     *
     * @param array<string,mixed> $conn
     * @return array<string,mixed>
     */
    public function test(array $conn): array
    {
        $t0 = microtime(true);
        $client = $this->client($conn + ['zabbix_version' => null]);
        $client->version = null;
        $version = $client->apiVersion();
        $tVersion = (microtime(true) - $t0) * 1000;
        $t1 = microtime(true);
        $hosts = $client->call('host.get', ['output' => ['hostid', 'name'], 'limit' => 1]);
        $tHost = (microtime(true) - $t1) * 1000;
        $this->persistSession($conn, $client);
        return [
            'ok' => true,
            'version' => $version,
            'latency_ms' => (int) round($tVersion + $tHost),
            'latency_version_ms' => (int) round($tVersion),
            'latency_host_ms' => (int) round($tHost),
            'sample_host' => $hosts[0]['name'] ?? null,
            'auth' => $conn['auth_type'] === 'token'
                ? (version_compare($version, '6.4', '>=') ? 'API Token (Authorization: Bearer)' : 'API Token (campo auth)')
                : 'Usuário/Senha (user.login)',
        ];
    }

    public static function rangeSeconds(string $range): int
    {
        return self::RANGES[$range] ?? 3600;
    }

    /**
     * Resolves widget metric definitions into the `og.data` structure.
     *
     * @param list<array<string,mixed>> $metrics
     * @param callable(int):array<string,mixed> $connectionLoader returns an authorised connection row
     * @return array<string,mixed>
     */
    public function resolveMetrics(array $metrics, string $range, callable $connectionLoader): array
    {
        $seconds = self::rangeSeconds($range);
        $out = [];
        $byConn = [];
        foreach ($metrics as $m) {
            $alias = (string) ($m['alias'] ?? '');
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $alias)) {
                continue;
            }
            $byConn[(int) ($m['connection_id'] ?? 0)][] = $m;
        }
        foreach ($byConn as $connId => $list) {
            try {
                $conn = $connectionLoader($connId);
            } catch (\Throwable $e) {
                foreach ($list as $m) {
                    $out[$m['alias']] = ['error' => $e->getMessage()];
                }
                continue;
            }
            $ttl = max(0, (int) $conn['cache_ttl_s']);
            $bucket = max(1, $ttl);
            $till = intdiv(time(), $bucket) * $bucket;   // align => shared cache between screens
            $from = $till - $seconds;

            $items = array_values(array_filter($list, fn ($m) => ($m['type'] ?? 'item') === 'item'));
            if ($items) {
                try {
                    $out += $this->resolveItems($conn, $items, $from, $till, $seconds);
                } catch (\Throwable $e) {
                    foreach ($items as $m) {
                        $out[$m['alias']] = ['error' => $e->getMessage()];
                    }
                }
            }
            foreach ($list as $m) {
                $type = $m['type'] ?? 'item';
                try {
                    if ($type === 'triggers') {
                        $out[$m['alias']] = $this->resolveTriggers($conn, $m);
                    } elseif ($type === 'hosts') {
                        $out[$m['alias']] = $this->resolveHosts($conn, $m);
                    } elseif ($type === 'query') {
                        $out[$m['alias']] = $this->resolveQuery($conn, $m, $from, $till, $seconds);
                    }
                } catch (\Throwable $e) {
                    $out[$m['alias']] = ['error' => $e->getMessage()];
                }
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function ids(mixed $v): array
    {
        $v = is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v]);
        return array_values(array_filter(array_map('strval', $v), 'ctype_digit'));
    }

    private function resolveItems(array $conn, array $metrics, int $from, int $till, int $seconds): array
    {
        $itemIds = [];
        foreach ($metrics as $m) {
            foreach (self::ids($m['itemid'] ?? null) as $id) {
                $itemIds[$id] = true;
            }
        }
        $itemIds = array_map('strval', array_keys($itemIds)); // numeric keys become ints
        if (!$itemIds) {
            return [];
        }
        $rows = $this->query($conn, 'item.get', [
            'itemids' => $itemIds,
            'output' => ['itemid', 'name', 'key_', 'units', 'lastvalue', 'lastclock', 'prevvalue', 'value_type', 'hostid', 'status', 'state', 'error'],
            'selectHosts' => ['hostid', 'host', 'name'],
            'webitems' => true,
        ]);
        $byId = [];
        foreach ((array) $rows as $r) {
            $byId[(string) $r['itemid']] = $r;
        }

        // History for numeric items (float=0, unsigned=3). Trends for long ranges.
        $numeric = array_values(array_filter($byId, fn ($r) => in_array((int) $r['value_type'], [0, 3], true)));
        $wantHistory = array_filter($metrics, fn ($m) => ($m['history'] ?? true) !== false);
        $series = $numeric && $wantHistory ? $this->fetchSeries($conn, $numeric, $from, $till, $seconds, self::MAX_POINTS) : [];

        $out = [];
        foreach ($metrics as $m) {
            $ids = self::ids($m['itemid'] ?? null);
            $build = function (string $id) use ($byId, $series): array {
                $r = $byId[$id] ?? null;
                if (!$r) {
                    return ['error' => "Item $id não encontrado ou sem permissão no Zabbix."];
                }
                $isNum = in_array((int) $r['value_type'], [0, 3], true);
                return [
                    'value' => $isNum ? (is_numeric($r['lastvalue']) ? $r['lastvalue'] + 0 : null) : $r['lastvalue'],
                    'prev' => $isNum && is_numeric($r['prevvalue'] ?? null) ? $r['prevvalue'] + 0 : null,
                    'units' => $r['units'],
                    'clock' => (int) $r['lastclock'],
                    'name' => $r['name'],
                    'key' => $r['key_'],
                    'itemid' => $r['itemid'],
                    'host' => $r['hosts'][0]['name'] ?? null,
                    'hostid' => $r['hostid'],
                    'state' => (int) $r['state'] === 1 ? 'unsupported' : 'normal',
                    'history' => $series[$id] ?? [],
                ];
            };
            if (count($ids) === 1) {
                $out[$m['alias']] = $build($ids[0]) + ['type' => 'item'];
            } else {
                $list = array_map($build, $ids);
                $out[$m['alias']] = ['type' => 'items', 'items' => $list, 'value' => $list[0]['value'] ?? null, 'units' => $list[0]['units'] ?? ''];
            }
        }
        return $out;
    }

    /**
     * History (or trends above 24 h) for numeric items, downsampled.
     *
     * @param list<array<string,mixed>> $rows item.get rows (itemid, value_type)
     * @return array<string,list<array{0:int,1:float}>> itemid => [[ms, value], ...]
     */
    private function fetchSeries(array $conn, array $rows, int $from, int $till, int $seconds, int $maxPoints): array
    {
        $series = [];
        $useTrends = $seconds > 86400;
        foreach ([0, 3] as $vt) {
            $ids = array_values(array_map('strval', array_column(array_filter($rows, fn ($r) => (int) $r['value_type'] === $vt), 'itemid')));
            foreach (array_chunk($ids, 200) as $chunk) {
                if ($useTrends) {
                    $data = $this->query($conn, 'trend.get', [
                        'itemids' => $chunk, 'time_from' => $from, 'time_till' => $till,
                        'output' => ['itemid', 'clock', 'value_avg', 'value_min', 'value_max'],
                        'limit' => 100000,
                    ]);
                    foreach ((array) $data as $p) {
                        $series[(string) $p['itemid']][] = [(int) $p['clock'] * 1000, (float) $p['value_avg']];
                    }
                } else {
                    $data = $this->query($conn, 'history.get', [
                        'history' => $vt, 'itemids' => $chunk, 'time_from' => $from, 'time_till' => $till,
                        'output' => ['itemid', 'clock', 'value'], 'sortfield' => 'clock', 'sortorder' => 'ASC',
                        'limit' => 100000,
                    ]);
                    foreach ((array) $data as $p) {
                        $series[(string) $p['itemid']][] = [(int) $p['clock'] * 1000, (float) $p['value']];
                    }
                }
            }
        }
        foreach ($series as $id => $pts) {
            usort($pts, fn ($a, $b) => $a[0] <=> $b[0]);
            $series[$id] = self::downsample($pts, $maxPoints);
        }
        return $series;
    }

    /** Bucket-average downsampling to keep payloads small for TV walls. */
    public static function downsample(array $pts, int $max): array
    {
        $n = count($pts);
        if ($n <= $max) {
            return $pts;
        }
        $size = $n / $max;
        $out = [];
        for ($i = 0; $i < $max; $i++) {
            $slice = array_slice($pts, (int) floor($i * $size), max(1, (int) floor(($i + 1) * $size) - (int) floor($i * $size)));
            $avg = array_sum(array_column($slice, 1)) / count($slice);
            $out[] = [$slice[intdiv(count($slice), 2)][0], round($avg, 6)];
        }
        return $out;
    }

    private function scopeParams(array $m): array
    {
        $p = [];
        if ($g = self::ids($m['groupids'] ?? ($m['groupid'] ?? null))) {
            $p['groupids'] = $g;
        }
        if ($h = self::ids($m['hostids'] ?? ($m['hostid'] ?? null))) {
            $p['hostids'] = $h;
        }
        if ($t = self::ids($m['triggerids'] ?? null)) {
            $p['triggerids'] = $t;
        }
        return $p;
    }

    /**
     * Grafana-style query (alexanderzobnin Zabbix datasource semantics): group / host / item
     * filters by exact name or /regex/, returned as Grafana data frames so that HTML Graphics
     * panels written for Grafana (data.series[].fields[]) run unchanged.
     *
     * @return array<string,mixed>
     */
    private function resolveQuery(array $conn, array $m, int $from, int $till, int $seconds): array
    {
        $mode = in_array($m['mode'] ?? '', self::QUERY_MODES, true) ? $m['mode'] : 'metrics';
        $ref = (string) ($m['ref_id'] ?? $m['alias']);
        $warnings = [];
        $discoveryTtl = max(300, (int) $conn['cache_ttl_s']);

        $gm = self::filterMatcher((string) ($m['group_filter'] ?? ''));
        $hm = self::filterMatcher((string) ($m['host_filter'] ?? ''));

        // Groups (always listed: cheap, cached, and names are needed for problems).
        $groups = (array) $this->query($conn, 'hostgroup.get', ['output' => ['groupid', 'name']], $discoveryTtl);
        if ($gm !== null) {
            $groups = array_values(array_filter($groups, fn ($g) => $gm((string) $g['name'])));
            if (!$groups) {
                return $this->frames($ref, [], ['Nenhum host group corresponde a "' . ($m['group_filter'] ?? '') . '".']);
            }
        }
        $scope = [];
        if ($gm !== null) {
            $scope['groupids'] = array_values(array_map('strval', array_column($groups, 'groupid')));
        }
        if ($hm !== null) {
            $hosts = (array) $this->query($conn, 'host.get', $scope + [
                'output' => ['hostid', 'host', 'name'], 'sortfield' => 'name',
            ], $discoveryTtl);
            $hosts = array_values(array_filter($hosts, fn ($h) => $hm((string) $h['name']) || $hm((string) $h['host'])));
            if (!$hosts) {
                return $this->frames($ref, [], ['Nenhum host corresponde a "' . ($m['host_filter'] ?? '') . '".']);
            }
            $scope = ['hostids' => array_values(array_map('strval', array_column($hosts, 'hostid')))];
        }

        if ($mode === 'problems' || $mode === 'problems_history') {
            $groupRefs = count($groups) === 1 ? [['groupid' => (string) $groups[0]['groupid'], 'name' => $groups[0]['name']]] : [];
            $list = $mode === 'problems'
                ? $this->activeProblems($conn, $m, $scope, $groupRefs)
                : $this->problemHistory($conn, $m, $scope, $groupRefs, $from, $till);
            return $this->frames($ref, [[
                'refId' => $ref, 'name' => 'problems',
                'fields' => [['name' => 'Problems', 'type' => 'other', 'values' => $list, 'config' => new \stdClass()]],
            ]], $warnings, count($list));
        }

        // ------------------------------------------------------------ items
        if (!$scope) {
            throw new HttpException(422, 'Defina um filtro de grupo ou de host (consultas sem filtro varreriam o Zabbix inteiro).');
        }
        if (trim((string) ($m['item_filter'] ?? '')) === '') {
            return $this->frames($ref, [], ['Filtro de item vazio.']);
        }
        $im = self::filterMatcher((string) $m['item_filter']);
        $text = $mode === 'text';
        $params = $scope + [
            'output' => ['itemid', 'name', 'key_', 'units', 'value_type', 'hostid', 'lastvalue', 'lastclock', 'state'],
            'selectHosts' => ['hostid', 'name', 'host'],
            'webitems' => true,
            'filter' => ['value_type' => $text ? [1, 2, 4] : [0, 3]],
            'sortfield' => 'name',
        ];
        if (empty($m['show_disabled'])) {
            $params['monitored'] = true;
        }
        $items = (array) $this->query($conn, 'item.get', $params, max(120, (int) $conn['cache_ttl_s']));
        if ($im !== null) {
            $items = array_values(array_filter($items, fn ($i) => $im((string) $i['name'])));
        }
        if (count($items) > 1000) {
            $warnings[] = count($items) . ' itens correspondem ao filtro; apenas os 1000 primeiros foram consultados.';
            $items = array_slice($items, 0, 1000);
        }
        if (!$items) {
            return $this->frames($ref, [], ['Nenhum item corresponde a "' . $m['item_filter'] . '".']);
        }

        $maxPoints = max(60, min(self::MAX_POINTS, intdiv(60000, count($items))));
        $series = $text ? [] : $this->fetchSeries($conn, $items, $from, $till, $seconds, $maxPoints);
        $hostIds = array_unique(array_map(fn ($i) => (string) $i['hostid'], $items));
        $frames = [];
        foreach ($items as $it) {
            $host = (string) ($it['hosts'][0]['name'] ?? '');
            $display = count($hostIds) > 1 ? "$host: {$it['name']}" : (string) $it['name'];
            if ($text) {
                $times = (int) $it['lastclock'] > 0 ? [(int) $it['lastclock'] * 1000] : [];
                $values = $times ? [(string) $it['lastvalue']] : [];
            } else {
                $pts = $series[(string) $it['itemid']] ?? [];
                $times = array_column($pts, 0);
                $values = array_column($pts, 1);
            }
            $frames[] = [
                'refId' => $ref,
                'name' => $display,
                'fields' => [
                    ['name' => 'time', 'type' => 'time', 'values' => $times, 'config' => new \stdClass()],
                    [
                        'name' => (string) $it['name'], 'type' => $text ? 'string' : 'number', 'values' => $values,
                        'labels' => ['host' => $host, 'item' => (string) $it['name'], 'item_key' => (string) $it['key_']],
                        'config' => ['displayNameFromDS' => $display, 'unit' => (string) $it['units']],
                    ],
                ],
                'meta' => ['itemid' => (string) $it['itemid'], 'hostid' => (string) $it['hostid'], 'units' => (string) $it['units'],
                    'unsupported' => (int) ($it['state'] ?? 0) === 1],
            ];
        }
        return $this->frames($ref, $frames, $warnings, count($frames));
    }

    private function frames(string $ref, array $frames, array $warnings = [], int $count = 0): array
    {
        return array_filter([
            'type' => 'frames', 'ref_id' => $ref, 'value' => $count, 'units' => '', 'clock' => time(),
            'frames' => $frames, 'warnings' => $warnings,
        ], fn ($v) => $v !== []) + ['frames' => []];
    }

    /** Problem filters shared by problem.get / event.get. */
    private static function problemFilters(array $m): array
    {
        $p = [];
        $min = max(0, min(5, (int) ($m['min_severity'] ?? 0)));
        if ($min > 0) {
            $p['severities'] = range($min, 5);
        }
        $ack = (int) ($m['acknowledged'] ?? 2);
        if ($ack === 0 || $ack === 1) {
            $p['acknowledged'] = $ack === 1;
        }
        return $p;
    }

    /** Active problems in the Grafana Zabbix "ProblemDTO" shape. */
    private function activeProblems(array $conn, array $m, array $scope, array $groupRefs): array
    {
        $limit = max(1, min(2000, (int) ($m['limit'] ?? 1000)));
        $problems = (array) $this->query($conn, 'problem.get', $scope + self::problemFilters($m) + [
            'output' => 'extend', 'source' => 0, 'object' => 0, 'recent' => false,
            'selectAcknowledges' => ['clock', 'message', 'action'], 'selectTags' => 'extend',
            'sortfield' => ['eventid'], 'sortorder' => 'DESC', 'limit' => $limit,
        ]);
        if (!$problems) {
            return [];
        }
        $triggerIds = array_values(array_unique(array_map(fn ($p) => (string) $p['objectid'], $problems)));
        $triggers = [];
        foreach (array_chunk($triggerIds, 500) as $chunk) {
            foreach ((array) $this->query($conn, 'trigger.get', $scope + [
                'triggerids' => $chunk, 'monitored' => true, 'expandDescription' => true,
                'output' => ['triggerid', 'description', 'priority', 'url', 'comments', 'value', 'manual_close'],
                'selectHosts' => ['hostid', 'name', 'host', 'maintenance_status'],
            ]) as $t) {
                $triggers[(string) $t['triggerid']] = $t;
            }
        }
        $out = [];
        foreach ($problems as $p) {
            $t = $triggers[(string) $p['objectid']] ?? null;
            if (!$t) {
                continue; // disabled / unmonitored trigger or host
            }
            $hosts = array_map(fn ($h) => $h + ['maintenance_status' => '0'], (array) ($t['hosts'] ?? []));
            if (empty($m['hosts_in_maintenance']) && array_filter($hosts, fn ($h) => (string) $h['maintenance_status'] === '1')) {
                continue;
            }
            $out[] = self::problemDto($p, $t, $hosts, $groupRefs, '1');
        }
        return $out;
    }

    /** Problem events (resolved or not) that started inside the time range. */
    private function problemHistory(array $conn, array $m, array $scope, array $groupRefs, int $from, int $till): array
    {
        $limit = max(1, min(5000, (int) ($m['limit'] ?? 1000)));
        $events = (array) $this->query($conn, 'event.get', $scope + self::problemFilters($m) + [
            'output' => ['eventid', 'clock', 'name', 'severity', 'r_eventid', 'acknowledged', 'objectid', 'opdata', 'suppressed'],
            'source' => 0, 'object' => 0, 'value' => 1, 'time_from' => $from, 'time_till' => $till,
            'selectHosts' => ['hostid', 'name', 'host', 'maintenance_status'], 'selectTags' => 'extend',
            'sortfield' => ['clock', 'eventid'], 'sortorder' => 'DESC', 'limit' => $limit,
        ]);
        $out = [];
        foreach ($events as $e) {
            $hosts = array_map(fn ($h) => $h + ['maintenance_status' => '0'], (array) ($e['hosts'] ?? []));
            $out[] = self::problemDto($e, ['priority' => $e['severity'] ?? 0], $hosts, $groupRefs, (string) ($e['r_eventid'] ?? '0') !== '0' ? '0' : '1');
        }
        return $out;
    }

    private static function problemDto(array $p, array $t, array $hosts, array $groupRefs, string $value): array
    {
        return [
            'eventid' => (string) $p['eventid'],
            'triggerid' => (string) ($p['objectid'] ?? ''),
            'name' => (string) ($p['name'] ?? ($t['description'] ?? '')),
            'description' => (string) ($t['description'] ?? ($p['name'] ?? '')),
            'severity' => (string) ($p['severity'] ?? ($t['priority'] ?? '0')),
            'priority' => (string) ($t['priority'] ?? ($p['severity'] ?? '0')),
            'timestamp' => (string) ($p['clock'] ?? ''),
            'acknowledged' => (string) ($p['acknowledged'] ?? '0'),
            'acknowledges' => is_array($p['acknowledges'] ?? null) ? $p['acknowledges'] : [],
            'suppressed' => (string) ($p['suppressed'] ?? '0'),
            'opdata' => (string) ($p['opdata'] ?? ''),
            'tags' => is_array($p['tags'] ?? null) ? array_values($p['tags']) : [],
            'hosts' => array_values($hosts),
            'host' => (string) ($hosts[0]['name'] ?? ''),
            'hostTechName' => (string) ($hosts[0]['host'] ?? ''),
            'groups' => $groupRefs,
            'url' => (string) ($t['url'] ?? ''),
            'comments' => (string) ($t['comments'] ?? ''),
            'r_eventid' => (string) ($p['r_eventid'] ?? '0'),
            'value' => $value,
        ];
    }

    private function resolveTriggers(array $conn, array $m): array
    {
        $params = $this->scopeParams($m) + [
            'output' => ['triggerid', 'description', 'priority', 'lastchange', 'value', 'comments', 'url'],
            'filter' => ['value' => 1],
            'monitored' => true,
            'active' => true,
            'skipDependent' => true,
            'expandDescription' => true,
            'selectHosts' => ['hostid', 'name'],
            'min_severity' => max(0, min(5, (int) ($m['min_severity'] ?? 0))),
            'sortfield' => ['priority', 'lastchange'],
            'sortorder' => 'DESC',
            'limit' => max(1, min(500, (int) ($m['limit'] ?? 100))),
        ];
        if (!empty($m['triggerids'])) {
            unset($params['filter']); // explicit triggers: show state OK/PROBLEM
        }
        $rows = (array) $this->query($conn, 'trigger.get', $params);
        $bySev = array_fill(0, 6, 0);
        $items = [];
        foreach ($rows as $r) {
            $p = (int) $r['priority'];
            if ((int) $r['value'] === 1) {
                $bySev[$p]++;
            }
            $items[] = [
                'triggerid' => $r['triggerid'],
                'description' => $r['description'],
                'priority' => $p,
                'value' => (int) $r['value'],
                'lastchange' => (int) $r['lastchange'],
                'host' => $r['hosts'][0]['name'] ?? '',
                'hostid' => $r['hosts'][0]['hostid'] ?? null,
            ];
        }
        return [
            'type' => 'triggers',
            'value' => array_sum($bySev),
            'by_severity' => $bySev,
            'items' => $items,
            'units' => '',
            'clock' => time(),
        ];
    }

    private function resolveHosts(array $conn, array $m): array
    {
        $scope = $this->scopeParams($m);
        unset($scope['triggerids']);
        $hosts = (array) $this->query($conn, 'host.get', $scope + [
            'output' => 'extend',
            'selectInterfaces' => ['type', 'ip', 'dns', 'available', 'error'],
            'monitored_hosts' => true,
            'sortfield' => 'name',
            'limit' => max(1, min(1000, (int) ($m['limit'] ?? 300))),
        ]);
        $problems = (array) $this->query($conn, 'trigger.get', $scope + [
            'output' => ['triggerid', 'priority'],
            'filter' => ['value' => 1],
            'monitored' => true,
            'skipDependent' => true,
            'selectHosts' => ['hostid'],
            'min_severity' => max(0, min(5, (int) ($m['min_severity'] ?? 2))),
        ]);
        $probByHost = [];
        foreach ($problems as $t) {
            foreach ($t['hosts'] ?? [] as $h) {
                $id = (string) $h['hostid'];
                $probByHost[$id]['count'] = ($probByHost[$id]['count'] ?? 0) + 1;
                $probByHost[$id]['max'] = max($probByHost[$id]['max'] ?? 0, (int) $t['priority']);
            }
        }
        $list = [];
        $up = 0;
        foreach ($hosts as $h) {
            $avail = [];
            foreach ($h['interfaces'] ?? [] as $if) {
                if (isset($if['available'])) {
                    $avail[] = (int) $if['available'];
                }
            }
            if (!$avail && isset($h['available'])) {
                $avail[] = (int) $h['available']; // Zabbix <= 5.2
            }
            $status = in_array(2, $avail, true) ? 'down' : (in_array(1, $avail, true) ? 'up' : 'unknown');
            if ($status === 'up') {
                $up++;
            }
            $id = (string) $h['hostid'];
            $list[] = [
                'hostid' => $id,
                'name' => $h['name'] ?? $h['host'],
                'status' => $status,
                'maintenance' => (int) ($h['maintenance_status'] ?? 0) === 1,
                'problems' => $probByHost[$id]['count'] ?? 0,
                'max_severity' => $probByHost[$id]['max'] ?? -1,
                'ip' => $h['interfaces'][0]['ip'] ?? '',
            ];
        }
        return [
            'type' => 'hosts',
            'value' => $up,
            'total' => count($list),
            'down' => count(array_filter($list, fn ($h) => $h['status'] === 'down')),
            'hosts' => $list,
            'units' => '',
            'clock' => time(),
        ];
    }
}
