<?php
declare(strict_types=1);

namespace OpenGraph\Dashboard;

use OpenGraph\Core\Database;
use OpenGraph\Core\HttpException;

/**
 * Dashboard templates ("modelos"), stored in dashboard_templates and managed in
 * Administração → Modelos. A template holds either a Grafana dashboard JSON (kind
 * "grafana", converted by GrafanaImporter) or an OpenGraph export (kind "opengraph",
 * e.g. a dashboard saved as template).
 *
 * Text variables are written as {name} anywhere in the template (titles, panel code,
 * Zabbix filters…) and filled in when a dashboard is created for a client, so a client
 * never sees another client's names. {cliente} is always the client's name, and the
 * Grafana dashboard variables can be used as {name} too.
 *
 * The built-in templates (resources/dashboard-templates/) are copied into the table on
 * first use and are editable like any other; deleting one only hides it.
 */
final class DashboardTemplates
{
    private const DIR = OG_ROOT . '/resources/dashboard-templates';
    public const NAME_RE = '/^[a-z_][a-z0-9_]{0,39}$/';
    public const AUTO_VARS = ['cliente'];

    /** builtin key => [file, icon] */
    private const BUILTIN = [
        'noc-netflow' => ['noc-netflow.json', '📶'],
        'fortinet-kpi' => ['fortinet-kpi.json', '🛡'],
        'alertas' => ['alertas.json', '🚨'],
    ];

    private static bool $seeded = false;

    private static function db(): Database
    {
        return Database::get();
    }

    /** Copies the built-in templates into the table (once per key; deleted ones stay hidden). */
    public static function seed(): void
    {
        if (self::$seeded) {
            return;
        }
        self::$seeded = true;
        $have = array_column(self::db()->all('SELECT builtin_key FROM dashboard_templates WHERE builtin_key IS NOT NULL'), 'builtin_key');
        $order = (int) self::db()->scalar('SELECT COALESCE(max(sort_order), 0) FROM dashboard_templates');
        foreach (self::BUILTIN as $key => [$file, $icon]) {
            if (in_array($key, $have, true)) {
                continue;
            }
            $g = json_decode((string) @file_get_contents(self::DIR . '/' . $file), true);
            if (!is_array($g)) {
                continue;
            }
            self::db()->run(
                "INSERT INTO dashboard_templates (builtin_key, title, description, icon, sort_order, kind, content)
                 VALUES (:k, :t, :d, :i, :o, 'grafana', CAST(:c AS jsonb)) ON CONFLICT (builtin_key) DO NOTHING",
                ['k' => $key, 't' => mb_substr((string) ($g['title'] ?? $key), 0, 190), 'd' => (string) ($g['description'] ?? ''),
                 'i' => $icon, 'o' => ++$order, 'c' => json_encode($g, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
            );
        }
    }

    /** Templates a user can pick (global ones and, in the future, their clients' own). @return list<array<string,mixed>> */
    public static function visible(array $u): array
    {
        self::seed();
        $ids = $u['tenant_ids'] ?: [0];
        return self::db()->all(
            "SELECT t.*, (SELECT count(*) FROM dashboards d WHERE d.template_id = t.id) AS dashboards
               FROM dashboard_templates t
              WHERE t.deleted_at IS NULL AND (t.tenant_id IS NULL OR t.tenant_id = ANY(CAST(:ids AS bigint[])))
              ORDER BY t.sort_order, t.title",
            ['ids' => '{' . implode(',', $ids) . '}']
        );
    }

    /** @return array<string,mixed> */
    public static function find(int|string $id): array
    {
        self::seed();
        $t = is_int($id) || ctype_digit($id)
            ? self::db()->one('SELECT * FROM dashboard_templates WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $id])
            : self::db()->one('SELECT * FROM dashboard_templates WHERE builtin_key = :k AND deleted_at IS NULL', ['k' => $id]);
        if (!$t) {
            throw new HttpException(404, 'Modelo de dashboard não encontrado.');
        }
        $t['content'] = self::json($t['content']);
        $t['variables'] = self::json($t['variables']);
        return $t;
    }

    private static function json(mixed $v): array
    {
        $d = is_string($v) ? json_decode($v, true) : $v;
        return is_array($d) ? $d : [];
    }

    /**
     * Everything the creation form asks for: the Grafana variables and the text variables.
     * @return list<array{name:string,label:string,value:string,type:string,kind:string}>
     */
    public static function formVariables(array $t): array
    {
        $out = [];
        $seen = [];
        if ($t['kind'] === 'grafana') {
            foreach (GrafanaImporter::variables($t['content']) as $v) {
                $out[] = $v + ['kind' => 'grafana'];
                $seen[$v['name']] = true;
            }
        }
        foreach (self::json($t['variables']) as $v) {
            $n = (string) ($v['name'] ?? '');
            if ($n === '' || isset($seen[$n]) || in_array($n, self::AUTO_VARS, true)) {
                continue;
            }
            $seen[$n] = true;
            $out[] = ['name' => $n, 'label' => (string) ($v['label'] ?? '') ?: $n, 'value' => (string) ($v['default'] ?? ''), 'type' => 'text', 'kind' => 'text'];
        }
        return $out;
    }

    /** Public representation. @return array<string,mixed> */
    public static function row(array $t, bool $full = false): array
    {
        $t['content'] = self::json($t['content']);
        $out = [
            'id' => (int) $t['id'], 'uid' => $t['uid'], 'title' => $t['title'], 'description' => $t['description'],
            'icon' => $t['icon'], 'sort_order' => (int) $t['sort_order'], 'kind' => $t['kind'], 'version' => (int) $t['version'],
            'builtin' => $t['builtin_key'] !== null, 'tenant_id' => $t['tenant_id'] === null ? null : (int) $t['tenant_id'],
            'variables' => self::formVariables($t), 'text_variables' => self::json($t['variables']),
            'dashboards' => (int) ($t['dashboards'] ?? 0), 'panels' => self::panelCount($t), 'updated_at' => $t['updated_at'],
        ];
        if ($full) {
            $out['content'] = $t['content'];
        }
        return $out;
    }

    private static function panelCount(array $t): int
    {
        $c = $t['content'];
        if ($t['kind'] === 'opengraph') {
            return count((array) ($c['widgets'] ?? []));
        }
        $c = is_array($c['dashboard'] ?? null) && !isset($c['panels']) ? $c['dashboard'] : $c;
        $n = 0;
        foreach ((array) ($c['panels'] ?? []) as $p) {
            $n += ($p['type'] ?? '') === 'row' ? count((array) ($p['panels'] ?? [])) : 1;
        }
        return $n;
    }

    /** Detects and validates uploaded template content. @return array{0:string,1:array<string,mixed>} [kind, content] */
    public static function detect(mixed $content): array
    {
        if (GrafanaImporter::isGrafana($content)) {
            return ['grafana', $content];
        }
        if (is_array($content) && ($content['format'] ?? '') === 'opengraph-dashboard' && is_array($content['dashboard'] ?? null)) {
            $content['widgets'] = array_values(array_filter((array) ($content['widgets'] ?? []), 'is_array'));
            foreach ($content['widgets'] as &$w) {
                foreach ((array) ($w['metrics'] ?? []) as $i => $m) {
                    // a template is not tied to any client's connection
                    unset($w['metrics'][$i]['connection_id'], $w['metrics'][$i]['connection_name']);
                }
                unset($w['id'], $w['uid']);
            }
            unset($w);
            return ['opengraph', $content];
        }
        throw new HttpException(422, 'Conteúdo inválido: envie um JSON de dashboard do Grafana ou exportado pelo OpenGraph.');
    }

    /**
     * Normalizes the text variable definitions. @return list<array{name:string,label:string,default:string}>
     */
    public static function cleanVariables(mixed $vars): array
    {
        $out = [];
        foreach (is_array($vars) ? array_slice($vars, 0, 40) : [] as $v) {
            if (!is_array($v)) {
                continue;
            }
            $n = strtolower(trim((string) ($v['name'] ?? ''), " \t{}"));
            if ($n === '') {
                continue;
            }
            if (!preg_match(self::NAME_RE, $n)) {
                throw new HttpException(422, "Nome de variável inválido: \"$n\" (use letras minúsculas, números e _).");
            }
            if (in_array($n, self::AUTO_VARS, true) || isset($out[$n])) {
                continue;
            }
            $out[$n] = ['name' => $n, 'label' => mb_substr(trim((string) ($v['label'] ?? '')), 0, 80) ?: $n, 'default' => mb_substr(trim((string) ($v['default'] ?? '')), 0, 300)];
        }
        return array_values($out);
    }

    /**
     * Replaces fixed texts by {variable} in every string of the content (e.g. "VDC_POLLUX" → "{host_group}").
     * @param list<array{text?:mixed,var?:mixed}> $replacements
     */
    public static function replaceTexts(array $content, mixed $replacements): array
    {
        $map = [];
        foreach (is_array($replacements) ? $replacements : [] as $r) {
            $text = is_array($r) ? (string) ($r['text'] ?? '') : '';
            $var = is_array($r) ? strtolower(trim((string) ($r['var'] ?? ''), " \t{}")) : '';
            if ($text === '' || $var === '') {
                continue;
            }
            if (!preg_match(self::NAME_RE, $var)) {
                throw new HttpException(422, "Nome de variável inválido: \"$var\".");
            }
            if (mb_strlen($text) < 2) {
                throw new HttpException(422, 'Texto a substituir muito curto: "' . $text . '".');
            }
            $map[$text] = '{' . $var . '}';
        }
        if (!$map) {
            return $content;
        }
        uksort($map, fn ($a, $b) => strlen($b) <=> strlen($a));
        array_walk_recursive($content, function (&$v) use ($map) {
            if (is_string($v)) {
                $v = strtr($v, $map);
            }
        });
        return $content;
    }

    /**
     * Variables used by the replacements that are not defined yet are added (to be filled at creation).
     * @return list<array{name:string,label:string,default:string}>
     */
    public static function withReplacementVars(array $vars, mixed $replacements, string $kind, array $content): array
    {
        $known = array_column($vars, 'name');
        if ($kind === 'grafana') {
            $known = array_merge($known, array_column(GrafanaImporter::variables($content), 'name'));
        }
        foreach (is_array($replacements) ? $replacements : [] as $r) {
            $n = is_array($r) ? strtolower(trim((string) ($r['var'] ?? ''), " \t{}")) : '';
            if ($n !== '' && trim((string) ($r['text'] ?? '')) !== '' && !in_array($n, $known, true) && !in_array($n, self::AUTO_VARS, true) && preg_match(self::NAME_RE, $n)) {
                $vars[] = ['name' => $n, 'label' => $n, 'default' => ''];
                $known[] = $n;
            }
        }
        return $vars;
    }

    /** Built-in templates that were deleted come back. */
    public static function restoreBuiltins(): int
    {
        return self::db()->run('UPDATE dashboard_templates SET deleted_at = NULL WHERE builtin_key IS NOT NULL AND deleted_at IS NOT NULL')->rowCount();
    }

    /** Replaces {name} placeholders in every string (keys untouched). */
    public static function fill(array $data, array $values): array
    {
        $map = [];
        foreach ($values as $k => $v) {
            if (is_string($k) && preg_match(self::NAME_RE, $k) && is_scalar($v)) {
                $map['{' . $k . '}'] = (string) $v;
            }
        }
        if (!$map) {
            return $data;
        }
        array_walk_recursive($data, function (&$v) use ($map) {
            if (is_string($v) && str_contains($v, '{')) {
                $v = strtr($v, $map);
            }
        });
        return $data;
    }

    /**
     * Builds the OpenGraph import structure of a template for a client.
     * @param array<string,string> $vars values typed in the creation form (Grafana + text variables)
     * @return array{data:array<string,mixed>,warnings:list<string>}
     */
    public static function instantiate(array $t, int $connectionId, array $vars, string $tenantName): array
    {
        foreach (self::formVariables($t) as $v) {
            if (trim((string) ($vars[$v['name']] ?? '')) === '') {
                throw new HttpException(422, 'Preencha: ' . $v['label'] . '.', ['field' => $v['name']]);
            }
        }
        $values = ['cliente' => $tenantName];
        foreach ($vars as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $values[$k] = trim((string) $v);
            }
        }
        $content = self::fill($t['content'], $values);
        $warnings = [];
        if ($t['kind'] === 'grafana') {
            $importer = new GrafanaImporter();
            $data = $importer->convert($content, $connectionId, $values);
            $warnings = $importer->warnings;
        } else {
            $data = ['dashboard' => $content['dashboard'], 'widgets' => []];
            foreach ((array) ($content['widgets'] ?? []) as $w) {
                if (!is_array($w)) {
                    continue;
                }
                foreach ((array) ($w['metrics'] ?? []) as $i => $m) {
                    if (is_array($m)) {
                        $w['metrics'][$i]['connection_id'] = $connectionId;
                    }
                }
                $data['widgets'][] = $w;
            }
        }
        return ['data' => $data, 'warnings' => $warnings];
    }
}
