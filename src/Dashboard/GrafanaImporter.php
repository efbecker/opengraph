<?php
declare(strict_types=1);

namespace OpenGraph\Dashboard;

use OpenGraph\Core\HttpException;

/**
 * Converts a Grafana dashboard JSON (alexanderzobnin Zabbix datasource) into the
 * OpenGraph import structure.
 *
 *  - gapit-htmlgraphics-panel → widget with the "htmlgraphics" runtime: html/css/onRender/
 *    onInit/codeData are kept verbatim and run against a compatibility shim
 *    (htmlNode, data.series, codeData, theme, getTemplateSrv…).
 *  - timeseries / graph / stat / gauge / text → equivalent OpenGraph panels.
 *  - Zabbix targets → "query" metrics (group/host/item filters by name or /regex/,
 *    problems and problem history), resolved server-side into Grafana data frames.
 *  - Dashboard variables are substituted with their current value (or the value
 *    chosen at import time); "All" becomes /.*\/.
 */
final class GrafanaImporter
{
    private const ZABBIX_DS = 'alexanderzobnin-zabbix-datasource';
    private const RANGES = ['15m' => 900, '1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];
    private const REFRESH = ['5s' => 5, '10s' => 10, '30s' => 30, '1m' => 60, '5m' => 300];
    /** Grafana row = 30 px + 8 px gap; the imported dashboard keeps Grafana's rows. */
    public const CELL_HEIGHT = 38;

    /** @var array<string,array{filter:string,display:string}> */
    private array $vars = [];
    /** @var list<string> */
    public array $warnings = [];

    public static function isGrafana(mixed $data): bool
    {
        return is_array($data) && !isset($data['format'])
            && (is_array($data['panels'] ?? null) || is_array($data['dashboard']['panels'] ?? null));
    }

    /** Variables a user may set at import time (for the import form). */
    public static function variables(array $g): array
    {
        $g = self::unwrap($g);
        $out = [];
        foreach ((array) ($g['templating']['list'] ?? []) as $v) {
            if (!is_array($v) || !self::isValueVariable($v)) {
                continue;
            }
            [, $display] = self::currentValue($v);
            $out[] = ['name' => (string) $v['name'], 'label' => (string) ($v['label'] ?? '') ?: (string) $v['name'], 'value' => $display, 'type' => (string) ($v['type'] ?? '')];
        }
        return $out;
    }

    /**
     * @param array<string,string> $overrides variable name => value (literal or /regex/)
     * @return array{dashboard:array<string,mixed>,widgets:list<array<string,mixed>>}
     */
    public function convert(array $g, int $connectionId, array $overrides = []): array
    {
        $g = self::unwrap($g);
        $this->warnings = [];
        $this->loadVariables($g, $overrides);

        $panels = [];
        foreach ((array) ($g['panels'] ?? []) as $p) {
            if (!is_array($p)) {
                continue;
            }
            if (($p['type'] ?? '') === 'row') {
                foreach ((array) ($p['panels'] ?? []) as $child) {
                    if (is_array($child)) {
                        $panels[] = $child;
                    }
                }
                continue;
            }
            $panels[] = $p;
        }
        if (!$panels) {
            throw new HttpException(422, 'O JSON do Grafana não contém painéis.');
        }
        if (count($panels) > 200) {
            $this->warnings[] = 'Apenas os 200 primeiros painéis foram importados.';
            $panels = array_slice($panels, 0, 200);
        }

        $widgets = [];
        foreach ($panels as $p) {
            $w = $this->panel($p, $connectionId);
            if ($w) {
                $widgets[] = $w;
            }
        }

        return [
            'dashboard' => [
                'title' => mb_substr(trim((string) ($g['title'] ?? 'Dashboard Grafana')), 0, 190) ?: 'Dashboard Grafana',
                'description' => mb_substr((string) ($g['description'] ?? ''), 0, 2000),
                'tags' => is_array($g['tags'] ?? null) ? array_values(array_filter($g['tags'], 'is_string')) : [],
                'settings' => [
                    'timeRange' => self::nearest(self::seconds((string) ($g['time']['from'] ?? 'now-1h'), 3600), self::RANGES),
                    'refresh' => ($g['refresh'] ?? '') ? self::nearest(self::seconds('now-' . $g['refresh'], 30), self::REFRESH) : 'off',
                    'cellHeight' => self::CELL_HEIGHT,
                ],
            ],
            'widgets' => $widgets,
        ];
    }

    // ------------------------------------------------------------------ panels

    private function panel(array $p, int $connectionId): ?array
    {
        $type = (string) ($p['type'] ?? '');
        $title = trim((string) ($p['title'] ?? ''));
        $label = $title !== '' ? "\"$title\"" : "#" . ($p['id'] ?? '?') . " ($type)";
        $metrics = $this->targets($p, $connectionId, $label);
        $gp = is_array($p['gridPos'] ?? null) ? $p['gridPos'] : [];
        $x = max(0, min(23, (int) ($gp['x'] ?? 0)));
        $w = max(1, min(24, (int) ($gp['w'] ?? 12)));
        $x2 = intdiv($x, 2);
        $grid = ['x' => $x2, 'y' => max(0, (int) ($gp['y'] ?? 0)), 'w' => max(1, min(12 - $x2, (int) ceil(($x + $w) / 2) - $x2)), 'h' => max(1, min(100, (int) ($gp['h'] ?? 8)))];
        $options = [
            'template' => 'grafana-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($type)),
            'showTitle' => $title !== '',
            'transparent' => (bool) ($p['transparent'] ?? false),
            'runtime' => 'og',
        ];
        $o = is_array($p['options'] ?? null) ? $p['options'] : [];
        $fc = is_array($p['fieldConfig']['defaults'] ?? null) ? $p['fieldConfig']['defaults'] : [];

        switch ($type) {
            case 'gapit-htmlgraphics-panel':
                $options['runtime'] = 'htmlgraphics';
                $vars = [];
                foreach ($this->vars as $name => $v) {
                    $vars[$name] = $v['display'];
                }
                if ($vars) {
                    $options['vars'] = $vars;
                }
                $code = [
                    'html' => (string) ($o['html'] ?? ''),
                    'css' => trim((string) ($o['rootCSS'] ?? '') . "\n" . (string) ($o['css'] ?? '')),
                    'js' => (string) ($o['onRender'] ?? ''),
                    'init' => (string) ($o['onInit'] ?? ''),
                    'codeData' => is_string($o['codeData'] ?? null) ? $o['codeData'] : json_encode($o['codeData'] ?? new \stdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                ];
                break;
            case 'timeseries':
            case 'graph':
                $code = PanelCode::timeseries([
                    'unit' => (string) ($fc['unit'] ?? ''),
                    'fill' => (float) ($fc['custom']['fillOpacity'] ?? ($p['fill'] ?? 1) * 10) / 100,
                    'stack' => ($fc['custom']['stacking']['mode'] ?? 'none') !== 'none' || !empty($p['stack']),
                    'legend' => ($o['legend']['showLegend'] ?? ($p['legend']['show'] ?? true)) !== false,
                    'bars' => ($fc['custom']['drawStyle'] ?? '') === 'bars' || !empty($p['bars']),
                    'min' => $fc['min'] ?? null,
                    'max' => $fc['max'] ?? null,
                ]);
                break;
            case 'stat':
            case 'singlestat':
            case 'gauge':
            case 'bargauge':
                $steps = [];
                foreach ((array) ($fc['thresholds']['steps'] ?? []) as $s) {
                    if (is_array($s)) {
                        $steps[] = ['value' => $s['value'] ?? null, 'color' => (string) ($s['color'] ?? 'green')];
                    }
                }
                $code = PanelCode::stat([
                    'unit' => (string) ($fc['unit'] ?? ''),
                    'decimals' => $fc['decimals'] ?? null,
                    'min' => $fc['min'] ?? 0,
                    'max' => $fc['max'] ?? 100,
                    'gauge' => $type === 'gauge' || $type === 'bargauge',
                    'calc' => (string) (($o['reduceOptions']['calcs'][0] ?? 'lastNotNull')),
                    'thresholds' => $steps,
                ]);
                break;
            case 'text':
                $content = (string) ($o['content'] ?? ($p['content'] ?? ''));
                $isHtml = ($o['mode'] ?? ($p['mode'] ?? 'markdown')) === 'html';
                $code = PanelCode::text($content, $isHtml);
                break;
            default:
                $this->warnings[] = "Painel $label: tipo \"$type\" não tem equivalente; importado como painel HTML vazio (métricas mantidas).";
                $code = PanelCode::unsupported($type);
        }

        return [
            'title' => mb_substr($title, 0, 200) ?: 'Painel',
            'grid' => $grid,
            'metrics' => $metrics,
            'code' => $code,
            'options' => $options,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function targets(array $p, int $connectionId, string $label): array
    {
        $panelDs = is_array($p['datasource'] ?? null) ? (string) ($p['datasource']['type'] ?? '') : '';
        $out = [];
        $aliases = [];
        foreach ((array) ($p['targets'] ?? []) as $i => $t) {
            if (!is_array($t) || !empty($t['hide'])) {
                continue;
            }
            $ds = is_array($t['datasource'] ?? null) ? (string) ($t['datasource']['type'] ?? '') : $panelDs;
            if ($ds !== '' && $ds !== self::ZABBIX_DS && !str_starts_with($ds, '-- ')) {
                $this->warnings[] = "Painel $label: datasource \"$ds\" ignorado (somente Zabbix é suportado).";
                continue;
            }
            $qt = (string) ($t['queryType'] ?? '0');
            $mode = match ($qt) {
                '0', 'Metrics', 'metrics' => 'metrics',
                '2', 'Text', 'text' => 'text',
                '5', 'Problems', 'problems' => ($t['showProblems'] ?? 'problems') === 'history' ? 'problems_history' : 'problems',
                default => null,
            };
            $ref = (string) ($t['refId'] ?? chr(65 + (int) $i));
            if ($mode === null) {
                $this->warnings[] = "Painel $label, query $ref: tipo de consulta $qt (serviços/triggers/IT services) não suportado.";
                continue;
            }
            if (!empty($t['functions'])) {
                $this->warnings[] = "Painel $label, query $ref: funções do Grafana (" . implode(', ', array_map(fn ($f) => (string) ($f['def']['name'] ?? '?'), (array) $t['functions'])) . ') foram ignoradas.';
            }
            if (trim((string) ($t['itemTag']['filter'] ?? '')) !== '' || trim((string) ($t['application']['filter'] ?? '')) !== '') {
                $this->warnings[] = "Painel $label, query $ref: filtro de tag/aplicação ignorado.";
            }
            $alias = preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $ref) ? $ref : 'q_' . preg_replace('/[^A-Za-z0-9_]/', '_', $ref);
            while (isset($aliases[$alias])) {
                $alias .= '_';
            }
            $aliases[$alias] = true;
            $opt = is_array($t['options'] ?? null) ? $t['options'] : [];
            $out[] = array_filter([
                'alias' => substr($alias, 0, 64),
                'type' => 'query',
                'connection_id' => $connectionId,
                'mode' => $mode,
                'ref_id' => $ref,
                'group_filter' => $this->subst((string) ($t['group']['filter'] ?? '')),
                'host_filter' => $this->subst((string) ($t['host']['filter'] ?? '')),
                'item_filter' => $mode === 'metrics' || $mode === 'text' ? $this->subst((string) ($t['item']['filter'] ?? '')) : '',
                'min_severity' => isset($opt['minSeverity']) ? (int) $opt['minSeverity'] : null,
                'acknowledged' => isset($opt['acknowledged']) ? (int) $opt['acknowledged'] : null,
                'limit' => isset($opt['limit']) ? (int) $opt['limit'] : null,
                'show_disabled' => !empty($opt['showDisabledItems']) ? true : null,
                'hosts_in_maintenance' => !empty($opt['hostsInMaintenance']) ? true : null,
            ], fn ($v) => $v !== null && $v !== '');
        }
        return $out;
    }

    // ------------------------------------------------------------------ variables

    private static function unwrap(array $g): array
    {
        return is_array($g['dashboard'] ?? null) && isset($g['dashboard']['panels']) ? $g['dashboard'] : $g;
    }

    private static function isValueVariable(array $v): bool
    {
        return isset($v['name']) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', (string) $v['name'])
            && in_array($v['type'] ?? '', ['query', 'custom', 'textbox', 'constant'], true);
    }

    /** @return array{0:string,1:string} [filter, display] */
    private static function currentValue(array $v): array
    {
        $cur = $v['current']['value'] ?? ($v['query'] ?? '');
        if (in_array($v['type'] ?? '', ['textbox', 'constant'], true) && ($cur === '' || $cur === null)) {
            $cur = is_string($v['query'] ?? null) ? $v['query'] : '';
        }
        $vals = is_array($cur) ? array_values(array_map('strval', $cur)) : [(string) $cur];
        if (in_array('$__all', $vals, true) || $vals === ['All']) {
            return ['/.*/', 'All'];
        }
        $vals = array_values(array_filter($vals, fn ($x) => $x !== ''));
        if (count($vals) > 1) {
            return ['/^(' . implode('|', array_map(fn ($x) => preg_quote($x, '/'), $vals)) . ')$/', implode(',', $vals)];
        }
        return [$vals[0] ?? '', $vals[0] ?? ''];
    }

    private function loadVariables(array $g, array $overrides): void
    {
        $this->vars = [];
        foreach ((array) ($g['templating']['list'] ?? []) as $v) {
            if (!is_array($v) || !self::isValueVariable($v)) {
                continue;
            }
            $name = (string) $v['name'];
            if (isset($overrides[$name]) && is_scalar($overrides[$name])) {
                $val = trim((string) $overrides[$name]);
                $this->vars[$name] = ['filter' => $val, 'display' => $val === '/.*/' ? 'All' : $val];
                continue;
            }
            [$filter, $display] = self::currentValue($v);
            $this->vars[$name] = ['filter' => $filter, 'display' => $display];
        }
    }

    /** Replaces $var, ${var}, ${var:fmt} and [[var]] in a query filter. */
    public function subst(string $s): string
    {
        if ($s === '' || !str_contains($s, '$') && !str_contains($s, '[[')) {
            return trim($s);
        }
        $names = array_keys($this->vars);
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($names as $n) {
            $val = $this->vars[$n]['filter'];
            // A whole-filter variable keeps regex semantics (/.*/, /^(a|b)$/).
            $s = preg_replace('/\$\{' . $n . '(:[^}]*)?\}|\[\[' . $n . '\]\]|\$' . $n . '\b/', str_replace(['\\', '$'], ['\\\\', '\\$'], $val), $s);
        }
        // Grafana datasource variable leftovers ($datasource…) and unknown vars → match all.
        if (preg_match('/^\$\{?[A-Za-z_]\w*\}?$/', trim($s))) {
            $this->warnings[] = "Variável \"$s\" não definida: usando todos (/.*/).";
            return '/.*/';
        }
        return trim($s);
    }

    // ------------------------------------------------------------------ time

    private static function seconds(string $grafana, int $default): int
    {
        if (preg_match('/^now-(\d+)([smhdwMy])/', trim($grafana), $m)) {
            $mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800, 'M' => 2592000, 'y' => 31536000][$m[2]];
            return (int) $m[1] * $mult;
        }
        return $default;
    }

    private static function nearest(int $seconds, array $choices): string
    {
        $best = array_key_first($choices);
        foreach ($choices as $k => $v) {
            if (abs($v - $seconds) < abs($choices[$best] - $seconds)) {
                $best = $k;
            }
        }
        return (string) $best;
    }
}
