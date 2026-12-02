<?php
declare(strict_types=1);

namespace OpenGraph\Dashboard;

/**
 * og-SDK code for Grafana panel types converted by GrafanaImporter.
 * Each panel reads every series of its metrics through og.series(data).
 */
final class PanelCode
{
    private static function cfg(array $cfg): string
    {
        return 'const CFG = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ";\n";
    }

    /** @return array{html:string,css:string,js:string} */
    public static function timeseries(array $cfg): array
    {
        return [
            'html' => '<div id="chart" class="ts"></div>',
            'css' => '.ts { position: absolute; inset: 4px 6px 2px 2px; }',
            'js' => self::cfg($cfg) . <<<'JS'
// Convertido de um painel "Time series" do Grafana. Cada série das métricas vira uma linha.
const fmt = (v) => og.formatValue(v, CFG.unit === 'bps' ? 'bps' : CFG.unit === 'bytes' || CFG.unit === 'decbytes' ? 'B' : CFG.unit === 'percent' ? '%' : (CFG.unit || ''));
og.onUpdate((data) => {
  let list = og.series(data);
  if (!list.length && !Object.keys(data).length) {
    list = [{ name: 'demo IN', points: og.demoSeries(90, 4e8, 2e8, 3), unit: 'bps' }, { name: 'demo OUT', points: og.demoSeries(90, 1.5e8, 8e7, 9), unit: 'bps' }];
  }
  const unit = CFG.unit || (list[0] && list[0].unit) || '';
  const f = (v) => CFG.unit ? fmt(v) : og.formatValue(v, unit);
  og.echarts.setOption({
    backgroundColor: 'transparent', animation: false,
    grid: { left: 8, right: 14, top: 12, bottom: CFG.legend ? 40 : 8, containLabel: true },
    tooltip: { trigger: 'axis', valueFormatter: f },
    legend: CFG.legend ? { bottom: 0, type: 'scroll', textStyle: { color: '#9fb0cc' } } : undefined,
    xAxis: { type: 'time', axisLabel: { color: '#8a99ad' }, splitLine: { show: false } },
    yAxis: { type: 'value', min: CFG.min ?? undefined, max: CFG.max ?? undefined, axisLabel: { color: '#8a99ad', formatter: f },
      splitLine: { lineStyle: { color: 'rgba(255,255,255,.06)' } } },
    series: list.map((s) => ({
      name: s.name, type: CFG.bars ? 'bar' : 'line', data: s.points, showSymbol: false, smooth: false,
      stack: CFG.stack ? 'total' : undefined, lineStyle: { width: 1.6 },
      areaStyle: CFG.fill > 0 ? { opacity: Math.min(1, CFG.fill) } : undefined,
    })),
  }, true);
});
JS,
        ];
    }

    /** @return array{html:string,css:string,js:string} */
    public static function stat(array $cfg): array
    {
        return [
            'html' => '<div class="stat" id="stat"></div>',
            'css' => <<<'CSS'
.stat { position: absolute; inset: 6px; display: grid; gap: 8px; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); }
.st { border-radius: 10px; padding: 10px 14px; display: flex; flex-direction: column; justify-content: center; background: rgba(255,255,255,.03); border: 1px solid rgba(255,255,255,.06); min-width: 0; }
.st b { font-size: clamp(22px, 5vw, 46px); font-weight: 800; letter-spacing: -.02em; font-variant-numeric: tabular-nums; }
.st small { color: #8a99ad; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.st .bar { height: 6px; border-radius: 4px; background: rgba(255,255,255,.08); margin-top: 8px; overflow: hidden; }
.st .bar i { display: block; height: 100%; border-radius: 4px; }
CSS,
            'js' => self::cfg($cfg) . <<<'JS'
// Convertido de um painel "Stat/Gauge" do Grafana.
const COLORS = { green: '#22c55e', red: '#ef4444', yellow: '#eab308', orange: '#f97316', blue: '#3b82f6', purple: '#a855f7', 'dark-red': '#b91c1c', 'semi-dark-red': '#dc2626', 'dark-green': '#15803d' };
const color = (v) => {
  let c = 'green';
  for (const s of CFG.thresholds || []) if (s.value === null || v >= s.value) c = s.color;
  return COLORS[c] || c;
};
const unitOf = (u) => ({ bps: 'bps', bytes: 'B', decbytes: 'B', percent: '%', s: 's' }[u] ?? u);
const calc = (pts) => {
  const v = pts.map((p) => p[1]).filter((x) => x !== null && isFinite(x));
  if (!v.length) return null;
  switch (CFG.calc) {
    case 'mean': return v.reduce((a, b) => a + b, 0) / v.length;
    case 'max': return Math.max(...v);
    case 'min': return Math.min(...v);
    case 'sum': return v.reduce((a, b) => a + b, 0);
    case 'first': case 'firstNotNull': return v[0];
    default: return v[v.length - 1];
  }
};
og.onUpdate((data) => {
  let list = og.series(data);
  if (!list.length && !Object.keys(data).length) list = [{ name: 'demo', points: og.demoSeries(30, 62, 20, 4), unit: '%' }];
  og.$('#stat').innerHTML = list.slice(0, 24).map((s) => {
    const v = calc(s.points);
    const u = CFG.unit ? unitOf(CFG.unit) : s.unit;
    const txt = v === null ? '—' : (CFG.decimals != null && !['bps', 'B', '%'].includes(u) ? Number(v).toFixed(CFG.decimals) + (u ? ' ' + u : '') : og.formatValue(v, u));
    const pct = CFG.gauge && v !== null ? Math.max(0, Math.min(100, (v - CFG.min) / ((CFG.max - CFG.min) || 1) * 100)) : null;
    const name = s.name.replace(/[&<>"']/g, (c) => '&#' + c.charCodeAt(0) + ';');
    return `<div class="st"><small title="${name}">${name}</small><b style="color:${v === null ? '#8a99ad' : color(v)}">${txt}</b>` +
      (pct !== null ? `<div class="bar"><i style="width:${pct}%;background:${color(v)}"></i></div>` : '') + '</div>';
  }).join('') || '<div class="st"><small>Sem dados</small><b>—</b></div>';
});
JS,
        ];
    }

    /** @return array{html:string,css:string,js:string} */
    public static function text(string $content, bool $isHtml): array
    {
        return [
            'html' => $isHtml ? $content : '<div class="md">' . htmlspecialchars($content, ENT_QUOTES) . '</div>',
            'css' => '.md { white-space: pre-wrap; padding: 10px 14px; color: #c9d4e5; }',
            'js' => '',
        ];
    }

    /** @return array{html:string,css:string,js:string} */
    public static function unsupported(string $type): array
    {
        return [
            'html' => '<div class="na">Painel do Grafana do tipo <b>' . htmlspecialchars($type, ENT_QUOTES) . '</b> sem equivalente automático.<br><small>As métricas foram importadas: edite o painel e escreva o HTML/JS (veja <code>og.series(data)</code>).</small></div>',
            'css' => '.na { position: absolute; inset: 0; display: grid; place-content: center; text-align: center; color: #8a99ad; padding: 12px; } .na small { opacity: .8 }',
            'js' => '',
        ];
    }
}
