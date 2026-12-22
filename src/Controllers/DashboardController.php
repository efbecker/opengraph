<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Auth\Auth;
use OpenGraph\Core\Audit;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Core\Response;
use OpenGraph\Core\Session;
use OpenGraph\Dashboard\DashboardData;
use OpenGraph\Dashboard\DashboardTemplates;
use OpenGraph\Dashboard\GrafanaImporter;
use OpenGraph\Zabbix\ZabbixService;

final class DashboardController extends Controller
{
    private const MAX_CODE = 262144; // 256 KiB per html/css/js block
    private const RANGES = ['15m', '1h', '6h', '24h', '7d', '30d'];
    private const REFRESH = ['5s', '10s', '30s', '1m', '5m', 'off'];

    // -------------------------------------------------------------- pages

    public function listPage(Request $req): void
    {
        $u = Auth::user() ?? Response::redirect('/login?next=/dashboards');
        Response::view('dashboards', ['user' => $u]);
    }

    public function viewPage(Request $req): void
    {
        $uid = $req->param('uid');
        $u = Auth::user() ?? Response::redirect('/login?next=' . rawurlencode('/d/' . $uid));
        if (!preg_match('/^[0-9a-f-]{36}$/', $uid)) {
            throw new HttpException(404, 'Dashboard não encontrado.');
        }
        $d = $this->db()->one('SELECT id, tenant_id, title FROM dashboards WHERE uid = :u', ['u' => $uid]);
        if (!$d) {
            throw new HttpException(404, 'Dashboard não encontrado.');
        }
        Auth::requireTenant($u, (int) $d['tenant_id']);
        // The TV Wall rotation (embed=1) is not "opened by the user": it would flood the recents.
        if (($req->query['embed'] ?? '') !== '1') {
            $this->touchUserState((int) $u['id'], (int) $d['id'], 'last_viewed_at = now()', 'now()', 'false');
        }
        Response::view('dashboard', ['user' => $u, 'dashboard' => $d]);
    }

    // -------------------------------------------------------------- helpers

    /** Upserts the per-user favorite / last-opened row. Ignored while migration 0010 is pending. */
    private function touchUserState(int $userId, int $dashId, string $set, string $viewed, string $favorite): void
    {
        try {
            $this->db()->run(
                "INSERT INTO dashboard_user_state (user_id, dashboard_id, favorite, last_viewed_at)
                 VALUES (:u, :d, $favorite, $viewed)
                 ON CONFLICT (user_id, dashboard_id) DO UPDATE SET $set",
                ['u' => $userId, 'd' => $dashId]
            );
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42P01', '42703'], true)) {
                throw $e;
            }
        }
    }

    /**
     * Tags typed by the user: trimmed, at most 10 of 40 characters, duplicates
     * (ignoring case) dropped.
     * @return list<string>
     */
    public static function sanitizeTags(mixed $tags): array
    {
        if (is_string($tags)) {
            $tags = explode(',', $tags);
        }
        $out = [];
        foreach (is_array($tags) ? $tags : [] as $t) {
            if (!is_scalar($t)) {
                continue;
            }
            $t = mb_substr(trim(preg_replace('/[\s,{}"\\\\]+/u', ' ', (string) $t) ?? ''), 0, 40);
            if ($t !== '' && !isset($out[mb_strtolower($t)])) {
                $out[mb_strtolower($t)] = $t;
            }
        }
        return array_slice(array_values($out), 0, 10);
    }

    /** @return list<string> tags of a dashboard row loaded with SELECT * (text[] arrives as "{a,b}"). */
    private static function tagsOf(array $d): array
    {
        if (!isset($d['tags'])) {
            return [];
        }
        // sanitizeTags() never stores commas, quotes or backslashes, so a plain split is exact.
        $inner = trim((string) $d['tags'], '{}');
        return $inner === '' ? [] : array_map(fn ($t) => trim($t, '"'), explode(',', $inner));
    }

    /** Replaces the tags when the request sent them (null = keep). Ignored while migration 0010 is pending. */
    private function saveTags(int $dashId, mixed $tags, ?\OpenGraph\Core\Database $db = null): void
    {
        if ($tags === null) {
            return;
        }
        $db ??= $this->db();
        $exists = (bool) $db->scalar(
            "SELECT 1 FROM information_schema.columns WHERE table_name = 'dashboards' AND column_name = 'tags' AND table_schema = current_schema()"
        );
        if ($exists) {
            $db->run('UPDATE dashboards SET tags = CAST(:t AS text[]) WHERE id = :id', ['t' => self::pgArray(self::sanitizeTags($tags)), 'id' => $dashId]);
        }
    }

    /** list<string> → Postgres text[] literal. */
    private static function pgArray(array $tags): string
    {
        return '{' . implode(',', array_map(fn ($t) => '"' . $t . '"', $tags)) . '}';
    }

    /** @return array<string,mixed> */
    private function load(array $u, int $id, bool $edit = false): array
    {
        $d = $this->db()->one('SELECT * FROM dashboards WHERE id = :id', ['id' => $id]);
        if (!$d) {
            throw new HttpException(404, 'Dashboard não encontrado.');
        }
        $edit ? Auth::requireTenantEditor($u, (int) $d['tenant_id']) : Auth::requireTenant($u, (int) $d['tenant_id']);
        $d['settings'] = self::jsonCol($d['settings']);
        return $d;
    }

    private function settings(mixed $s): array
    {
        $s = is_array($s) ? $s : [];
        return [
            'timeRange' => in_array($s['timeRange'] ?? '', self::RANGES, true) ? $s['timeRange'] : '1h',
            'refresh' => in_array($s['refresh'] ?? '', self::REFRESH, true) ? $s['refresh'] : '30s',
            'cellHeight' => max(20, min(200, (int) ($s['cellHeight'] ?? 60))),
            'columns' => 12,
            'background' => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) ($s['background'] ?? '')) ? $s['background'] : null,
        ];
    }

    private static function grid(mixed $g): array
    {
        $g = is_array($g) ? $g : [];
        return [
            'x' => max(0, min(11, (int) ($g['x'] ?? 0))),
            'y' => max(0, min(1000, (int) ($g['y'] ?? 0))),
            'w' => max(1, min(12, (int) ($g['w'] ?? 4))),
            'h' => max(1, min(100, (int) ($g['h'] ?? 4))),
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function sanitizeMetrics(array $metrics): array
    {
        $out = [];
        $seen = [];
        $ids = static function (mixed $v): array {
            $v = is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v]);
            return array_values(array_slice(array_filter(array_map('strval', $v), 'ctype_digit'), 0, 500));
        };
        $text = static fn (mixed $v, int $n = 255) => mb_substr(is_scalar($v) ? (string) $v : '', 0, $n);
        foreach (array_slice($metrics, 0, 100) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $alias = (string) ($m['alias'] ?? '');
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $alias)) {
                throw new HttpException(422, "Alias inválido: \"$alias\" (use letras, números e _; ex: cpu_load).");
            }
            if (isset($seen[$alias])) {
                throw new HttpException(422, "Alias duplicado: $alias.");
            }
            $seen[$alias] = true;
            $type = in_array($m['type'] ?? 'item', ['item', 'triggers', 'hosts', 'query'], true) ? ($m['type'] ?? 'item') : 'item';
            if ($type === 'query') {
                $mode = in_array($m['mode'] ?? '', ZabbixService::QUERY_MODES, true) ? $m['mode'] : 'metrics';
                foreach (['group_filter', 'host_filter', 'item_filter'] as $f) {
                    ZabbixService::filterMatcher($text($m[$f] ?? '', 500)); // validates regexes
                }
                $ref = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($m['ref_id'] ?? '')) ?: $alias;
                $out[] = array_filter([
                    'alias' => $alias,
                    'type' => 'query',
                    'connection_id' => (int) ($m['connection_id'] ?? 0),
                    'mode' => $mode,
                    'ref_id' => mb_substr($ref, 0, 32),
                    'group_filter' => $text($m['group_filter'] ?? '', 500),
                    'host_filter' => $text($m['host_filter'] ?? '', 500),
                    'item_filter' => $text($m['item_filter'] ?? '', 500),
                    'min_severity' => isset($m['min_severity']) ? max(0, min(5, (int) $m['min_severity'])) : null,
                    'acknowledged' => isset($m['acknowledged']) ? max(0, min(2, (int) $m['acknowledged'])) : null,
                    'limit' => isset($m['limit']) ? max(1, min(5000, (int) $m['limit'])) : null,
                    'show_disabled' => !empty($m['show_disabled']) ? true : null,
                    'hosts_in_maintenance' => !empty($m['hosts_in_maintenance']) ? true : null,
                    'label' => $text($m['label'] ?? ''),
                ], fn ($v) => $v !== null && $v !== '' && $v !== []);
                continue;
            }
            $out[] = array_filter([
                'alias' => $alias,
                'type' => $type,
                'connection_id' => (int) ($m['connection_id'] ?? 0),
                'groupids' => $ids($m['groupids'] ?? null),
                'hostids' => $ids($m['hostids'] ?? null),
                'itemid' => $type === 'item' ? $ids($m['itemid'] ?? null) : [],
                'triggerids' => $type === 'triggers' ? $ids($m['triggerids'] ?? null) : [],
                'min_severity' => isset($m['min_severity']) ? max(0, min(5, (int) $m['min_severity'])) : null,
                'limit' => isset($m['limit']) ? max(1, min(1000, (int) $m['limit'])) : null,
                'history' => isset($m['history']) ? (bool) $m['history'] : null,
                'label' => $text($m['label'] ?? ''),
                'group_name' => $text($m['group_name'] ?? ''),
                'host_name' => $text($m['host_name'] ?? ''),
                'item_name' => $text($m['item_name'] ?? '', 1000),
            ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        }
        return $out;
    }

    private function assertMetricConnections(array $metrics, int $tenantId): void
    {
        $ids = array_unique(array_map(fn ($m) => (int) ($m['connection_id'] ?? 0), $metrics));
        foreach ($ids as $id) {
            $t = $this->db()->scalar('SELECT tenant_id FROM zabbix_connections WHERE id = :id', ['id' => $id]);
            if ($t === null || (int) $t !== $tenantId) {
                throw new HttpException(422, 'Métrica referencia conexão Zabbix inexistente ou de outro cliente.');
            }
        }
    }

    private function code(mixed $c): array
    {
        $c = is_array($c) ? $c : [];
        $out = [];
        // html/css/js for every panel; init (onInit) and codeData only for the HTML Graphics runtime.
        foreach (['html', 'css', 'js', 'init', 'codeData'] as $k) {
            $v = is_string($c[$k] ?? null) ? $c[$k] : '';
            if (strlen($v) > self::MAX_CODE) {
                throw new HttpException(413, "Código $k excede 256 KiB.");
            }
            if ($v !== '' || in_array($k, ['html', 'css', 'js'], true)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private static function options(mixed $o): array
    {
        $o = is_array($o) ? $o : [];
        $vars = [];
        foreach (array_slice(is_array($o['vars'] ?? null) ? $o['vars'] : [], 0, 30, true) as $k => $v) {
            if (is_string($k) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $k) && is_scalar($v)) {
                $vars[$k] = mb_substr((string) $v, 0, 500);
            }
        }
        return array_filter([
            'template' => preg_replace('/[^a-z0-9\-]/', '', (string) ($o['template'] ?? '')),
            'showTitle' => (bool) ($o['showTitle'] ?? true),
            'transparent' => (bool) ($o['transparent'] ?? false),
            // 'og' (default SDK) or 'htmlgraphics' (Grafana HTML Graphics compatible: htmlNode, data.series, codeData)
            'runtime' => ($o['runtime'] ?? '') === 'htmlgraphics' ? 'htmlgraphics' : 'og',
            'vars' => $vars ?: null,
        ], fn ($v) => $v !== null);
    }

    private function widgetRow(array $w): array
    {
        return [
            'id' => (int) $w['id'],
            'uid' => $w['uid'],
            'title' => $w['title'],
            'grid' => self::jsonCol($w['grid']),
            'metrics' => self::jsonCol($w['metrics']),
            'code' => self::jsonCol($w['code']),
            'options' => self::jsonCol($w['options']),
        ];
    }

    // -------------------------------------------------------------- dashboards

    public function index(Request $req): void
    {
        $u = Auth::require($req);
        $ids = '{' . implode(',', $u['tenant_ids'] ?: [0]) . '}';
        $base = "SELECT d.id, d.uid, d.title, d.description, d.tenant_id, t.name AS tenant_name, d.updated_at,
                        (SELECT count(*) FROM widgets w WHERE w.dashboard_id = d.id) AS widgets%s
                   FROM dashboards d JOIN tenants t ON t.id = d.tenant_id%s
                  WHERE d.tenant_id = ANY(CAST(:ids AS bigint[])) AND t.is_active
                  ORDER BY t.name, d.title";
        try {
            $rows = $this->db()->all(sprintf(
                $base,
                ', array_to_json(d.tags) AS tags, coalesce(s.favorite, false) AS favorite, s.last_viewed_at',
                ' LEFT JOIN dashboard_user_state s ON s.dashboard_id = d.id AND s.user_id = :u'
            ), ['ids' => $ids, 'u' => (int) $u['id']]);
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42P01', '42703'], true)) {
                throw $e;
            }
            // migration 0010 pending: list without tags, favorites and recents
            $rows = $this->db()->all(sprintf($base, '', ''), ['ids' => $ids]);
        }
        foreach ($rows as &$r) {
            $r['tags'] = isset($r['tags']) ? (json_decode((string) $r['tags'], true) ?: []) : [];
            $r['favorite'] = !empty($r['favorite']);
            $r['last_viewed_at'] ??= null;
        }
        unset($r);
        Response::json(['dashboards' => $rows, 'can_edit' => Auth::canEdit($u)]);
    }

    /** PUT /api/dashboards/{id}/favorite {favorite: bool}: stars a dashboard for the current user. */
    public function favorite(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $d = $this->load($u, $req->intParam('id'));
        $fav = $this->bool($req, 'favorite') ? 'true' : 'false';
        $this->touchUserState((int) $u['id'], (int) $d['id'], "favorite = $fav", 'NULL', $fav);
        Response::json(['ok' => true, 'favorite' => $fav === 'true']);
    }

    public function show(Request $req): void
    {
        $u = Auth::require($req);
        $d = $this->load($u, $req->intParam('id'));
        $widgets = array_map([$this, 'widgetRow'], $this->db()->all(
            'SELECT * FROM widgets WHERE dashboard_id = :d ORDER BY (grid->>\'y\')::int, (grid->>\'x\')::int, id',
            ['d' => $d['id']]
        ));
        $tenant = $this->db()->scalar('SELECT name FROM tenants WHERE id = :id', ['id' => $d['tenant_id']]);
        Response::json([
            'dashboard' => [
                'id' => (int) $d['id'], 'uid' => $d['uid'], 'title' => $d['title'], 'description' => $d['description'],
                'tags' => self::tagsOf($d),
                'tenant_id' => (int) $d['tenant_id'], 'tenant_name' => $tenant, 'settings' => $this->settings($d['settings']),
                'updated_at' => $d['updated_at'],
                'template' => $this->templateInfo($d, $u),
            ],
            'widgets' => $widgets,
            'can_manage_templates' => TemplateController::canManage($u),
            'can_edit' => Auth::canEdit($u) && Auth::hasTenant($u, (int) $d['tenant_id']),
        ]);
    }

    public function create(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $tenantId = $this->int($req, 'tenant_id');
        Auth::requireTenantEditor($u, $tenantId);
        $row = $this->db()->one(
            'INSERT INTO dashboards (tenant_id, title, description, settings, created_by, updated_by)
             VALUES (:t, :ti, :de, CAST(:s AS jsonb), :u, :u) RETURNING id, uid',
            [
                't' => $tenantId, 'ti' => $this->str($req, 'title', 200, true, 'Título'),
                'de' => $this->str($req, 'description', 2000, false),
                's' => json_encode($this->settings($req->input('settings'))), 'u' => (int) $u['id'],
            ]
        );
        $this->saveTags((int) $row['id'], $req->input('tags'));
        Audit::log($req, (int) $u['id'], 'dashboard.create', 'dashboard', $row['id'], [], $tenantId);
        Response::json(['ok' => true, 'id' => (int) $row['id'], 'uid' => $row['uid']]);
    }

    /** PUT /api/dashboards/{id}: title/description/settings and grid layout of all widgets. */
    public function update(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $d = $this->load($u, $req->intParam('id'), true);
        $layout = $req->input('layout');
        $this->db()->transaction(function ($db) use ($req, $d, $u, $layout) {
            $db->run(
                'UPDATE dashboards SET title = :t, description = :de, settings = CAST(:s AS jsonb), updated_by = :u WHERE id = :id',
                [
                    't' => $this->str($req, 'title', 200, true, 'Título'),
                    'de' => $this->str($req, 'description', 2000, false),
                    's' => json_encode($this->settings($req->input('settings', $d['settings']))),
                    'u' => (int) $u['id'], 'id' => $d['id'],
                ]
            );
            $this->saveTags((int) $d['id'], $req->input('tags'), $db);
            if (is_array($layout)) {
                foreach ($layout as $item) {
                    if (!is_array($item) || !isset($item['id'])) {
                        continue;
                    }
                    $db->run(
                        'UPDATE widgets SET grid = CAST(:g AS jsonb) WHERE id = :id AND dashboard_id = :d',
                        ['g' => json_encode(self::grid($item['grid'] ?? $item)), 'id' => (int) $item['id'], 'd' => $d['id']]
                    );
                }
            }
        });
        Audit::log($req, (int) $u['id'], 'dashboard.update', 'dashboard', $d['id'], [], (int) $d['tenant_id']);
        Response::json(['ok' => true]);
    }

    public function destroy(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $d = $this->load($u, $req->intParam('id'), true);
        $this->db()->run('DELETE FROM dashboards WHERE id = :id', ['id' => $d['id']]);
        Audit::log($req, (int) $u['id'], 'dashboard.delete', 'dashboard', $d['id'], ['title' => $d['title']], (int) $d['tenant_id']);
        Response::json(['ok' => true]);
    }

    // -------------------------------------------------------------- widgets

    public function createWidget(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $d = $this->load($u, $req->intParam('id'), true);
        $metrics = self::sanitizeMetrics((array) $req->input('metrics', []));
        $this->assertMetricConnections($metrics, (int) $d['tenant_id']);
        $row = $this->db()->one(
            'INSERT INTO widgets (dashboard_id, title, grid, metrics, code, options)
             VALUES (:d, :t, CAST(:g AS jsonb), CAST(:m AS jsonb), CAST(:c AS jsonb), CAST(:o AS jsonb)) RETURNING *',
            [
                'd' => $d['id'], 't' => $this->str($req, 'title', 200, false) ?: 'Painel',
                'g' => json_encode(self::grid($req->input('grid'))), 'm' => json_encode($metrics),
                'c' => json_encode($this->code($req->input('code'))), 'o' => json_encode(self::options($req->input('options'))),
            ]
        );
        $this->db()->run('UPDATE dashboards SET updated_by = :u WHERE id = :id', ['u' => $u['id'], 'id' => $d['id']]);
        Audit::log($req, (int) $u['id'], 'widget.create', 'widget', $row['id'], ['dashboard' => (int) $d['id']], (int) $d['tenant_id']);
        Response::json(['ok' => true, 'widget' => $this->widgetRow($row)]);
    }

    /** @return array{0:array,1:array} [widget, dashboard] */
    private function loadWidget(array $u, int $id): array
    {
        $w = $this->db()->one('SELECT * FROM widgets WHERE id = :id', ['id' => $id]);
        if (!$w) {
            throw new HttpException(404, 'Painel não encontrado.');
        }
        return [$w, $this->load($u, (int) $w['dashboard_id'], true)];
    }

    public function updateWidget(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        [$w, $d] = $this->loadWidget($u, $req->intParam('id'));
        $metrics = self::sanitizeMetrics((array) $req->input('metrics', []));
        $this->assertMetricConnections($metrics, (int) $d['tenant_id']);
        $row = $this->db()->one(
            'UPDATE widgets SET title = :t, grid = CAST(:g AS jsonb), metrics = CAST(:m AS jsonb), code = CAST(:c AS jsonb), options = CAST(:o AS jsonb)
              WHERE id = :id RETURNING *',
            [
                't' => $this->str($req, 'title', 200, false) ?: 'Painel',
                'g' => json_encode(self::grid($req->input('grid', self::jsonCol($w['grid'])))),
                'm' => json_encode($metrics), 'c' => json_encode($this->code($req->input('code'))),
                'o' => json_encode(self::options($req->input('options'))), 'id' => $w['id'],
            ]
        );
        Audit::log($req, (int) $u['id'], 'widget.update', 'widget', $w['id'], ['dashboard' => (int) $d['id']], (int) $d['tenant_id']);
        Response::json(['ok' => true, 'widget' => $this->widgetRow($row)]);
    }

    public function deleteWidget(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        [$w, $d] = $this->loadWidget($u, $req->intParam('id'));
        $this->db()->run('DELETE FROM widgets WHERE id = :id', ['id' => $w['id']]);
        Audit::log($req, (int) $u['id'], 'widget.delete', 'widget', $w['id'], ['dashboard' => (int) $d['id']], (int) $d['tenant_id']);
        Response::json(['ok' => true]);
    }

    // -------------------------------------------------------------- data

    /**
     * POST /api/dashboards/{id}/data {range}
     * One round-trip per refresh for the whole dashboard; the server only
     * queries what the saved widgets declare (viewers cannot craft queries).
     */
    public function data(Request $req): void
    {
        $u = Auth::require($req);
        Session::verifyCsrf($req);
        $d = $this->load($u, $req->intParam('id'));
        Session::close(); // don't hold the session lock while waiting for Zabbix
        $range = (string) $req->input('range', $d['settings']['timeRange'] ?? '1h');
        $range = isset(ZabbixService::RANGES[$range]) ? $range : '1h';
        $only = $this->intList($req->input('widget_ids', []));
        $widgets = $this->db()->all('SELECT id, metrics FROM widgets WHERE dashboard_id = :d ORDER BY id', ['d' => $d['id']]);
        $svc = new ZabbixService($this->db(), $this->crypto());
        $zc = new ZabbixController();
        $connCache = [];
        $loader = function (int $id) use (&$connCache, $zc, $u, $d) {
            return $connCache[$id] ??= $zc->authorisedConnection($u, $id, (int) $d['tenant_id']);
        };
        $out = [];
        foreach ($widgets as $w) {
            if ($only && !in_array((int) $w['id'], $only, true)) {
                continue;
            }
            $out[] = ['id' => (int) $w['id'], 'metrics' => self::jsonCol($w['metrics']) ?: []];
        }
        Response::rawJson((new DashboardData($this->db(), $svc))->json((int) $d['id'], $out, $range, $loader));
    }

    // -------------------------------------------------------------- import / export

    public function export(Request $req): void
    {
        $u = Auth::require($req);
        $d = $this->load($u, $req->intParam('id'));
        $payload = $this->exportPayload($d);
        $file = preg_replace('/[^A-Za-z0-9_-]+/', '-', $d['title']) . '.opengraph.json';
        header('Content-Disposition: attachment; filename="' . $file . '"');
        Audit::log($req, (int) $u['id'], 'dashboard.export', 'dashboard', $d['id'], [], (int) $d['tenant_id']);
        Response::json($payload);
    }

    public function import(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $tenantId = $this->int($req, 'tenant_id');
        Auth::requireTenantEditor($u, $tenantId);
        $template = (string) $req->input('template', '');
        $conns = $this->tenantConnections($tenantId);
        $warnings = [];
        $tpl = null;
        $params = null;

        if ($template !== '') {
            $tpl = DashboardTemplates::find($template);
            if ($tpl['tenant_id'] !== null && (int) $tpl['tenant_id'] !== $tenantId) {
                throw new HttpException(404, 'Modelo de dashboard não encontrado.');
            }
            $connId = $this->pickConnection($req, $conns);
            $vars = $req->input('variables', []);
            $vars = is_array($vars) ? array_filter($vars, 'is_scalar') : [];
            $tenantName = (string) $this->db()->scalar('SELECT name FROM tenants WHERE id = :id', ['id' => $tenantId]);
            $r = DashboardTemplates::instantiate($tpl, $connId, $vars, $tenantName);
            $data = $r['data'];
            $warnings = $r['warnings'];
            $title = trim((string) $req->input('title', ''));
            if ($title !== '') {
                $data['dashboard']['title'] = DashboardTemplates::fill(['t' => $title], ['cliente' => $tenantName] + $vars)['t'];
            }
            $params = ['connection_id' => $connId, 'variables' => (object) $vars];
            $source = 'template:' . $tpl['id'];
            $suffix = '';
        } else {
            $data = $req->input('data');
            if (GrafanaImporter::isGrafana($data)) {
                $connId = $this->pickConnection($req, $conns);
                $vars = $req->input('variables', []);
                $importer = new GrafanaImporter();
                $data = $importer->convert($data, $connId, is_array($vars) ? $vars : []);
                $warnings = $importer->warnings;
                $source = 'grafana';
                $suffix = '';
            } elseif (!is_array($data) || ($data['format'] ?? '') !== 'opengraph-dashboard' || !is_array($data['dashboard'] ?? null)) {
                throw new HttpException(422, 'Arquivo inválido: esperado JSON exportado pelo OpenGraph ou um dashboard do Grafana.');
            } else {
                $source = 'opengraph';
                $suffix = ' (importado)';
            }
        }

        $result = $this->db()->transaction(function ($db) use ($data, $tenantId, $u, $conns, $suffix, $tpl, $params, &$warnings) {
            $title = mb_substr(trim((string) ($data['dashboard']['title'] ?? 'Importado')), 0, 190) ?: 'Importado';
            $row = $db->one(
                'INSERT INTO dashboards (tenant_id, title, description, settings, created_by, updated_by, template_id, template_version, template_params)
                 VALUES (:t, :ti, :de, CAST(:s AS jsonb), :u, :u, :tid, :tv, CAST(:tp AS jsonb)) RETURNING id, uid',
                [
                    't' => $tenantId, 'ti' => $title . $suffix, 'de' => mb_substr((string) ($data['dashboard']['description'] ?? ''), 0, 2000),
                    's' => json_encode($this->settings($data['dashboard']['settings'] ?? [])), 'u' => (int) $u['id'],
                    'tid' => $tpl ? (int) $tpl['id'] : null, 'tv' => $tpl ? (int) $tpl['version'] : null,
                    'tp' => $params ? json_encode($params) : null,
                ]
            );
            $this->saveTags((int) $row['id'], $data['dashboard']['tags'] ?? null, $db);
            $this->insertWidgets($db, (int) $row['id'], (array) ($data['widgets'] ?? []), $conns, $warnings);
            return $row;
        });
        Audit::log($req, (int) $u['id'], 'dashboard.import', 'dashboard', $result['id'], ['source' => $source, 'warnings' => count($warnings)], $tenantId);
        Response::json(['ok' => true, 'id' => (int) $result['id'], 'uid' => $result['uid'], 'warnings' => array_values(array_unique($warnings))]);
    }

    /** @return array<string,int> lower-case name => id */
    private function tenantConnections(int $tenantId): array
    {
        $conns = [];
        foreach ($this->db()->all('SELECT id, name FROM zabbix_connections WHERE tenant_id = :t ORDER BY id', ['t' => $tenantId]) as $c) {
            $conns[mb_strtolower($c['name'])] = (int) $c['id'];
        }
        return $conns;
    }

    private function pickConnection(Request $req, array $conns): int
    {
        $connId = (int) $req->input('connection_id', 0) ?: (reset($conns) ?: 0);
        if (!$connId || !in_array($connId, $conns, true)) {
            throw new HttpException(422, 'Selecione uma conexão Zabbix deste cliente (cadastre uma em Administração → Integrações Zabbix).');
        }
        return $connId;
    }

    /** Inserts imported widgets, mapping each metric to a connection of the client. */
    private function insertWidgets($db, int $dashboardId, array $widgets, array $conns, array &$warnings): void
    {
        foreach (array_slice($widgets, 0, 200) as $w) {
            if (!is_array($w)) {
                continue;
            }
            $metrics = [];
            foreach ((array) ($w['metrics'] ?? []) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $name = mb_strtolower((string) ($m['connection_name'] ?? ''));
                if ($name !== '' && isset($conns[$name])) {
                    $m['connection_id'] = $conns[$name];
                } elseif (!in_array((int) ($m['connection_id'] ?? 0), $conns, true)) {
                    if (!$conns) {
                        $warnings[] = "Alias {$m['alias']}: nenhuma conexão Zabbix neste cliente.";
                        continue;
                    }
                    $m['connection_id'] = reset($conns);
                    $warnings[] = "Alias {$m['alias']}: conexão \"" . ($m['connection_name'] ?? '?') . '" não encontrada; usando a primeira conexão do cliente.';
                }
                $metrics[] = $m;
            }
            $db->run(
                'INSERT INTO widgets (dashboard_id, title, grid, metrics, code, options)
                 VALUES (:d, :t, CAST(:g AS jsonb), CAST(:m AS jsonb), CAST(:c AS jsonb), CAST(:o AS jsonb))',
                [
                    'd' => $dashboardId, 't' => mb_substr((string) ($w['title'] ?? 'Painel'), 0, 200),
                    'g' => json_encode(self::grid($w['grid'] ?? [])), 'm' => json_encode(self::sanitizeMetrics($metrics)),
                    'c' => json_encode($this->code($w['code'] ?? [])), 'o' => json_encode(self::options($w['options'] ?? [])),
                ]
            );
        }
    }

    // -------------------------------------------------------------- templates

    /** GET /api/dashboard-templates: templates the user can create dashboards from. */
    public function templates(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        Response::json([
            'templates' => array_map(fn ($t) => DashboardTemplates::row($t), DashboardTemplates::visible($u)),
            'can_manage' => TemplateController::canManage($u),
        ]);
    }

    /** Template status of a dashboard (for the "update available" banner). */
    private function templateInfo(array $d, array $u): ?array
    {
        if (empty($d['template_id'])) {
            return null;
        }
        $t = $this->db()->one('SELECT id, title, version, deleted_at FROM dashboard_templates WHERE id = :id', ['id' => $d['template_id']]);
        if (!$t) {
            return null;
        }
        $current = (int) $t['version'];
        $mine = (int) ($d['template_version'] ?? 0);
        return [
            'id' => (int) $t['id'], 'title' => $t['title'], 'version' => $mine, 'latest' => $current,
            'update_available' => $t['deleted_at'] === null && $current > $mine && Auth::canEdit($u),
        ];
    }

    /**
     * POST /api/dashboards/{id}/template-update {action: apply|dismiss}
     * apply: rebuilds the panels from the latest template version with the values used at
     * creation (the title is kept); dismiss: stays as is and stops offering this version.
     */
    public function templateUpdate(Request $req): void
    {
        $u = Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $d = $this->load($u, $req->intParam('id'), true);
        if (empty($d['template_id'])) {
            throw new HttpException(422, 'Este dashboard não foi criado a partir de um modelo.');
        }
        $tpl = DashboardTemplates::find((int) $d['template_id']);
        $action = (string) $req->input('action', 'apply');
        if ($action === 'dismiss') {
            $this->db()->run('UPDATE dashboards SET template_version = :v WHERE id = :id', ['v' => $tpl['version'], 'id' => $d['id']]);
            Audit::log($req, (int) $u['id'], 'dashboard.template_dismiss', 'dashboard', $d['id'], ['template' => $tpl['id'], 'version' => (int) $tpl['version']], (int) $d['tenant_id']);
            Response::json(['ok' => true]);
        }
        $tenantId = (int) $d['tenant_id'];
        $conns = $this->tenantConnections($tenantId);
        $params = self::jsonCol($d['template_params']) ?: [];
        $vars = is_array($params['variables'] ?? null) ? $params['variables'] : [];
        $override = $req->input('variables');
        if (is_array($override)) {
            $vars = array_filter($override, 'is_scalar') + $vars;
        }
        $connId = (int) ($params['connection_id'] ?? 0);
        if (!in_array($connId, $conns, true)) {
            $connId = (int) (reset($conns) ?: 0);
        }
        if (!$connId) {
            throw new HttpException(422, 'Este cliente não tem conexão Zabbix cadastrada.');
        }
        $tenantName = (string) $this->db()->scalar('SELECT name FROM tenants WHERE id = :id', ['id' => $tenantId]);
        $r = DashboardTemplates::instantiate($tpl, $connId, $vars, $tenantName);
        $warnings = $r['warnings'];
        $data = $r['data'];
        $this->db()->transaction(function ($db) use ($d, $data, $conns, $tpl, $connId, $vars, $u, &$warnings) {
            $db->run('DELETE FROM widgets WHERE dashboard_id = :d', ['d' => $d['id']]);
            $this->insertWidgets($db, (int) $d['id'], (array) ($data['widgets'] ?? []), $conns, $warnings);
            $db->run(
                'UPDATE dashboards SET settings = CAST(:s AS jsonb), template_version = :v, template_params = CAST(:p AS jsonb), updated_by = :u WHERE id = :id',
                ['s' => json_encode($this->settings($data['dashboard']['settings'] ?? [])), 'v' => $tpl['version'],
                 'p' => json_encode(['connection_id' => $connId, 'variables' => (object) $vars]), 'u' => (int) $u['id'], 'id' => $d['id']]
            );
        });
        Audit::log($req, (int) $u['id'], 'dashboard.template_apply', 'dashboard', $d['id'], ['template' => $tpl['id'], 'version' => (int) $tpl['version']], $tenantId);
        Response::json(['ok' => true, 'warnings' => array_values(array_unique($warnings))]);
    }

    /** Dashboard in the OpenGraph export format (used by export and "save as template"). */
    public function exportPayload(array $d): array
    {
        $connNames = [];
        foreach ($this->db()->all('SELECT id, name FROM zabbix_connections WHERE tenant_id = :t', ['t' => $d['tenant_id']]) as $c) {
            $connNames[(int) $c['id']] = $c['name'];
        }
        $widgets = [];
        foreach ($this->db()->all('SELECT * FROM widgets WHERE dashboard_id = :d ORDER BY id', ['d' => $d['id']]) as $w) {
            $row = $this->widgetRow($w);
            foreach ($row['metrics'] as &$m) {
                $m['connection_name'] = $connNames[(int) ($m['connection_id'] ?? 0)] ?? null;
            }
            unset($m, $row['id'], $row['uid']);
            $widgets[] = $row;
        }
        return [
            'format' => 'opengraph-dashboard',
            'version' => 1,
            'exported_at' => gmdate('c'),
            'dashboard' => ['title' => $d['title'], 'description' => $d['description'], 'tags' => self::tagsOf($d), 'settings' => $this->settings($d['settings'])],
            'widgets' => $widgets,
        ];
    }

    /** Loads a dashboard for another controller (permission checked). */
    public function loadFor(array $u, int $id): array
    {
        return $this->load($u, $id);
    }

    /** POST /api/dashboards/grafana-variables {data}: variables of an uploaded Grafana JSON (import form). */
    public function grafanaVariables(Request $req): void
    {
        Auth::requireRole($req, 'super_admin', 'client_admin');
        Session::verifyCsrf($req);
        $data = $req->input('data');
        if (!GrafanaImporter::isGrafana($data)) {
            Response::json(['grafana' => false, 'variables' => []]);
        }
        Response::json(['grafana' => true, 'variables' => GrafanaImporter::variables($data)]);
    }
}
