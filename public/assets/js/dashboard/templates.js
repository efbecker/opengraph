// Built-in one-click panel templates (HTML/CSS/JS + suggested metric aliases).
// Every template renders demo data until its aliases are bound to Zabbix metrics.

export const TEMPLATES = [
  // ---------------------------------------------------------------- 1
  {
    id: 'kpi-card',
    icon: '◈',
    name: 'KPI Card Glassmorphism',
    description: 'Valor atual com variação e sparkline SVG.',
    grid: { w: 3, h: 4 },
    metrics: [{ alias: 'value', type: 'item', label: 'Métrica principal' }],
    code: {
      html: `<div class="kpi">
  <div class="kpi-head">
    <span class="kpi-label" id="label">CPU Load</span>
    <span class="kpi-delta" id="delta"></span>
  </div>
  <div class="kpi-value"><span id="val">—</span><small id="unit"></small></div>
  <div class="kpi-host" id="host"></div>
  <svg class="kpi-spark" viewBox="0 0 300 70" preserveAspectRatio="none">
    <defs>
      <linearGradient id="fill" x1="0" y1="0" x2="0" y2="1">
        <stop offset="0" stop-color="#4fd1c5" stop-opacity=".45"/>
        <stop offset="1" stop-color="#4fd1c5" stop-opacity="0"/>
      </linearGradient>
    </defs>
    <path id="area" fill="url(#fill)"/>
    <path id="line" fill="none" stroke="#4fd1c5" stroke-width="2.2" vector-effect="non-scaling-stroke"/>
  </svg>
</div>`,
      css: `.kpi {
  position: absolute; inset: 8px; padding: 14px 16px; border-radius: 16px;
  background: linear-gradient(135deg, rgba(255,255,255,.09), rgba(255,255,255,.02));
  border: 1px solid rgba(255,255,255,.12); backdrop-filter: blur(14px);
  box-shadow: inset 0 1px 0 rgba(255,255,255,.08), 0 8px 30px rgba(0,0,0,.25);
  display: flex; flex-direction: column; overflow: hidden;
}
.kpi::before { content: ""; position: absolute; width: 180px; height: 180px; right: -60px; top: -70px;
  background: radial-gradient(circle, rgba(79,209,197,.35), transparent 70%); pointer-events: none; }
.kpi-head { display: flex; justify-content: space-between; align-items: center; }
.kpi-label { font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: #9fb0cc; }
.kpi-delta { font-size: 12px; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
.kpi-delta.up { color: #86efac; background: rgba(34,197,94,.15); }
.kpi-delta.down { color: #fca5a5; background: rgba(239,68,68,.15); }
.kpi-value { font-size: clamp(28px, 9vw, 64px); font-weight: 800; letter-spacing: -.03em; line-height: 1.1; margin-top: 6px;
  background: linear-gradient(180deg, #fff, #b9c6dd); -webkit-background-clip: text; background-clip: text; color: transparent;
  font-variant-numeric: tabular-nums; }
.kpi-value small { font-size: .38em; margin-left: 6px; color: #9fb0cc; -webkit-text-fill-color: #9fb0cc; }
.kpi-host { font-size: 12px; color: #6f81a3; }
.kpi-spark { margin-top: auto; width: 100%; height: 38%; min-height: 30px; }
#line, #area { transition: d .6s ease; }`,
      js: `// Alias esperado: "value" (item numérico com histórico)
const W = 300, H = 70;
const el = (id) => og.$('#' + id);

og.onUpdate((data) => {
  const m = data.value || { value: 61.4, units: '%', name: 'CPU Load (demo)', history: og.demoSeries(60, 55, 30, 7) };
  if (m.error) { el('val').textContent = '!'; el('host').textContent = m.error; return; }

  el('label').textContent = m.name || 'Métrica';
  el('host').textContent = m.host || '';
  const formatted = og.formatValue(m.value, m.units).split(' ');
  el('val').textContent = formatted[0];
  el('unit').textContent = formatted.slice(1).join(' ');

  const hist = m.history || [];
  if (hist.length > 1) {
    const first = hist[0][1], last = hist[hist.length - 1][1];
    const pct = first ? ((last - first) / Math.abs(first)) * 100 : 0;
    const d = el('delta');
    d.textContent = (pct >= 0 ? '▲ ' : '▼ ') + Math.abs(pct).toFixed(1) + '%';
    d.className = 'kpi-delta ' + (pct >= 0 ? 'up' : 'down');
  }
  const line = og.sparkline(hist, W, H, 4);
  el('line').setAttribute('d', line);
  el('area').setAttribute('d', line ? line + ' L' + (W - 4) + ' ' + H + ' L4 ' + H + ' Z' : '');
});`,
    },
  },

  // ---------------------------------------------------------------- 2
  {
    id: 'gauges',
    icon: '◔',
    name: 'Gauge Circular Animado',
    description: 'CPU / Memória / Disco em gauges SVG com limiares.',
    grid: { w: 6, h: 4 },
    metrics: [
      { alias: 'cpu', type: 'item', label: 'CPU (%)' },
      { alias: 'mem', type: 'item', label: 'Memória (%)' },
      { alias: 'disk', type: 'item', label: 'Disco (%)' },
    ],
    code: {
      html: `<div class="gauges">
  <div class="g" data-alias="cpu" data-label="CPU"></div>
  <div class="g" data-alias="mem" data-label="Memória"></div>
  <div class="g" data-alias="disk" data-label="Disco"></div>
</div>`,
      css: `.gauges { position: absolute; inset: 0; display: grid; grid-template-columns: repeat(3, 1fr); align-items: center; padding: 8px; gap: 8px; }
.g { position: relative; display: flex; flex-direction: column; align-items: center; }
.g svg { width: 100%; max-height: 100%; aspect-ratio: 1; overflow: visible; }
.track { stroke: rgba(255,255,255,.07); }
.arc { transition: stroke-dashoffset 1s cubic-bezier(.2,.8,.2,1), stroke .6s; filter: drop-shadow(0 0 6px currentColor); }
.pct { font: 800 22px Inter, system-ui, sans-serif; fill: #fff; font-variant-numeric: tabular-nums; }
.lbl { font: 600 9px Inter, system-ui, sans-serif; fill: #8ea0c2; letter-spacing: .12em; text-transform: uppercase; }`,
      js: `// Aliases esperados: "cpu", "mem", "disk" (itens em %)
const R = 42, C = 2 * Math.PI * R * 0.75; // 270° arc
const color = (v) => v >= 90 ? '#ef4444' : v >= 75 ? '#f59e0b' : '#22c55e';
const demo = { cpu: 37, mem: 68, disk: 91 };

og.$$('.g').forEach((g) => {
  g.innerHTML = \`<svg viewBox="0 0 100 100">
    <circle class="track" cx="50" cy="50" r="\${R}" fill="none" stroke-width="9" stroke-linecap="round"
      stroke-dasharray="\${C} 999" transform="rotate(135 50 50)"/>
    <circle class="arc" cx="50" cy="50" r="\${R}" fill="none" stroke-width="9" stroke-linecap="round"
      stroke-dasharray="\${C} 999" stroke-dashoffset="\${C}" transform="rotate(135 50 50)"/>
    <text class="pct" x="50" y="54" text-anchor="middle">—</text>
    <text class="lbl" x="50" y="70" text-anchor="middle">\${g.dataset.label}</text>
  </svg>\`;
});

og.onUpdate((data) => {
  og.$$('.g').forEach((g) => {
    const m = data[g.dataset.alias];
    const v = Math.max(0, Math.min(100, Number(m ? m.value : demo[g.dataset.alias]) || 0));
    const arc = g.querySelector('.arc');
    arc.style.strokeDashoffset = C - (C * v) / 100;
    arc.style.stroke = color(v);
    arc.style.color = color(v);
    g.querySelector('.pct').textContent = v.toFixed(0) + '%';
    g.title = m && m.name ? m.name + ' — ' + (m.host || '') : 'demo';
  });
});`,
    },
  },

  // ---------------------------------------------------------------- 3
  {
    id: 'traffic',
    icon: '⇅',
    name: 'Monitor de Tráfego de Interface',
    description: 'Download/Upload em bps/Mbps/Gbps com ECharts.',
    grid: { w: 6, h: 5 },
    metrics: [
      { alias: 'wan_in', type: 'item', label: 'Bits recebidos (net.if.in)' },
      { alias: 'wan_out', type: 'item', label: 'Bits enviados (net.if.out)' },
    ],
    code: {
      html: `<div class="traffic">
  <div class="stats">
    <div class="stat in"><span>▼ Download</span><b id="in-now">—</b><small id="in-max"></small></div>
    <div class="stat out"><span>▲ Upload</span><b id="out-now">—</b><small id="out-max"></small></div>
    <div class="iface" id="iface"></div>
  </div>
  <div id="chart"></div>
</div>`,
      css: `.traffic { position: absolute; inset: 0; display: flex; flex-direction: column; padding: 10px 12px 4px; }
.stats { display: flex; gap: 22px; align-items: flex-end; }
.stat { display: flex; flex-direction: column; }
.stat span { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: #8ea0c2; }
.stat b { font-size: clamp(18px, 4vw, 30px); font-weight: 800; font-variant-numeric: tabular-nums; }
.stat small { font-size: 11px; color: #6f81a3; }
.stat.in b { color: #38bdf8; } .stat.out b { color: #a78bfa; }
.iface { margin-left: auto; font-size: 12px; color: #6f81a3; text-align: right; }
#chart { flex: 1; min-height: 80px; }`,
      js: `// Aliases esperados: "wan_in" e "wan_out" (itens em bps, ex: net.if.in[eth0])
const chart = og.echarts; // instância já vinculada ao #chart
const series = (name, color) => ({
  name, type: 'line', smooth: true, showSymbol: false, sampling: 'lttb',
  lineStyle: { width: 2, color },
  areaStyle: { color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
    { offset: 0, color: color + '88' }, { offset: 1, color: color + '00' }]) },
  data: [],
});
chart.setOption({
  backgroundColor: 'transparent',
  animationDuration: 400,
  grid: { left: 60, right: 12, top: 14, bottom: 22 },
  tooltip: { trigger: 'axis', valueFormatter: (v) => og.formatBits(v) },
  legend: { show: false },
  xAxis: { type: 'time', axisLine: { lineStyle: { color: '#2a3d62' } }, splitLine: { show: false } },
  yAxis: { type: 'value', axisLabel: { formatter: (v) => og.formatBits(v, 0) }, splitLine: { lineStyle: { color: 'rgba(255,255,255,.05)' } } },
  series: [series('Download', '#38bdf8'), series('Upload', '#a78bfa')],
});

og.onUpdate((data) => {
  const inn = data.wan_in || { value: 742e6, history: og.demoSeries(90, 650e6, 300e6, 3), host: 'demo' };
  const out = data.wan_out || { value: 188e6, history: og.demoSeries(90, 180e6, 90e6, 11) };
  const max = (h) => h && h.length ? Math.max(...h.map((p) => p[1])) : 0;
  og.$('#in-now').textContent = og.formatBits(inn.value);
  og.$('#out-now').textContent = og.formatBits(out.value);
  og.$('#in-max').textContent = 'pico ' + og.formatBits(max(inn.history));
  og.$('#out-max').textContent = 'pico ' + og.formatBits(max(out.history));
  og.$('#iface').textContent = [inn.host, inn.name].filter(Boolean).join(' · ');
  chart.setOption({ series: [{ data: inn.history || [] }, { data: out.history || [] }] });
});`,
    },
  },

  // ---------------------------------------------------------------- 4
  {
    id: 'host-matrix',
    icon: '▦',
    name: 'Matriz de Disponibilidade de Hosts',
    description: 'Grade UP/DOWN estilo NOC por grupo de hosts.',
    grid: { w: 6, h: 6 },
    metrics: [{ alias: 'hosts', type: 'hosts', label: 'Grupo de hosts' }],
    code: {
      html: `<div class="matrix">
  <div class="summary">
    <span class="up"><b id="n-up">0</b> UP</span>
    <span class="down"><b id="n-down">0</b> DOWN</span>
    <span class="unk"><b id="n-unk">0</b> N/D</span>
    <span class="total" id="n-total"></span>
  </div>
  <div class="tiles" id="tiles"></div>
</div>`,
      css: `.matrix { position: absolute; inset: 0; display: flex; flex-direction: column; padding: 10px; gap: 8px; }
.summary { display: flex; gap: 14px; font-size: 12px; letter-spacing: .06em; text-transform: uppercase; color: #8ea0c2; align-items: baseline; }
.summary b { font-size: 20px; margin-right: 4px; font-variant-numeric: tabular-nums; }
.summary .up b { color: #22c55e; } .summary .down b { color: #ef4444; } .summary .unk b { color: #64748b; }
.summary .total { margin-left: auto; }
.tiles { flex: 1; display: grid; grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); grid-auto-rows: minmax(54px, auto); gap: 6px; overflow: auto; align-content: start; }
.tile { border-radius: 8px; padding: 6px 8px; display: flex; flex-direction: column; justify-content: center; min-width: 0;
  border: 1px solid rgba(255,255,255,.06); transition: background .4s; }
.tile .n { font-weight: 700; font-size: 12.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tile .s { font-size: 10.5px; opacity: .8; display: flex; gap: 6px; }
.tile.up { background: linear-gradient(135deg, rgba(34,197,94,.28), rgba(34,197,94,.10)); }
.tile.down { background: linear-gradient(135deg, rgba(239,68,68,.6), rgba(239,68,68,.25)); animation: blink 1.2s infinite; }
.tile.unknown { background: rgba(100,116,139,.2); }
.tile.maint { outline: 2px dashed rgba(96,165,250,.6); outline-offset: -3px; }
.dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; margin-top: 3px; }
@keyframes blink { 50% { box-shadow: 0 0 18px rgba(239,68,68,.7); } }`,
      js: `// Alias esperado: "hosts" (tipo Hosts — selecione um grupo)
const demo = () => ({
  hosts: ['core-sw-01','core-sw-02','fw-edge-01','dc1-esx-01','dc1-esx-02','dc1-esx-03','db-pg-01','web-01','web-02','mail-01','dns-01','vpn-01']
    .map((n, i) => ({ name: n, status: i === 4 ? 'down' : i === 9 ? 'unknown' : 'up', problems: i % 5 === 0 ? 1 : 0, max_severity: i % 5 === 0 ? 3 : -1, ip: '10.0.0.' + (i + 10) })),
});
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

og.onUpdate((data) => {
  const d = data.hosts && !data.hosts.error ? data.hosts : demo();
  const hosts = [...d.hosts].sort((a, b) => (a.status === 'down' ? -1 : 0) - (b.status === 'down' ? -1 : 0) || a.name.localeCompare(b.name));
  const count = (s) => hosts.filter((h) => h.status === s).length;
  og.$('#n-up').textContent = count('up');
  og.$('#n-down').textContent = count('down');
  og.$('#n-unk').textContent = count('unknown');
  og.$('#n-total').textContent = hosts.length + ' hosts';
  og.$('#tiles').innerHTML = hosts.map((h) => \`
    <div class="tile \${h.status} \${h.maintenance ? 'maint' : ''}" title="\${esc(h.name)} \${esc(h.ip || '')}">
      <span class="n">\${esc(h.name)}</span>
      <span class="s">\${h.status.toUpperCase()}
        \${h.problems ? \`<span><i class="dot" style="background:\${og.getSeverityColor(h.max_severity)}"></i> \${h.problems}</span>\` : ''}</span>
    </div>\`).join('');
});`,
    },
  },

  // ---------------------------------------------------------------- 5
  {
    id: 'triggers',
    icon: '⚠',
    name: 'Triggers / Incidentes Ativos',
    description: 'Problemas do Zabbix por severidade com duração.',
    grid: { w: 6, h: 6 },
    metrics: [{ alias: 'problems', type: 'triggers', label: 'Triggers em problema', min_severity: 2 }],
    code: {
      html: `<div class="inc">
  <div class="sev" id="sev"></div>
  <div class="list" id="list"></div>
</div>`,
      css: `.inc { position: absolute; inset: 0; display: flex; flex-direction: column; padding: 10px; gap: 8px; }
.sev { display: grid; grid-template-columns: repeat(6, 1fr); gap: 6px; }
.sev div { border-radius: 8px; padding: 4px 6px; text-align: center; background: rgba(255,255,255,.04); border-top: 3px solid; }
.sev b { display: block; font-size: 22px; font-variant-numeric: tabular-nums; }
.sev span { font-size: 9.5px; letter-spacing: .06em; text-transform: uppercase; color: #8ea0c2; }
.sev div.zero { opacity: .35; }
.list { flex: 1; overflow: auto; display: flex; flex-direction: column; gap: 4px; }
.row { display: grid; grid-template-columns: 6px 1fr auto; gap: 10px; align-items: center; padding: 6px 8px;
  background: rgba(255,255,255,.03); border-radius: 6px; animation: in .4s ease; }
.row .bar { align-self: stretch; border-radius: 3px; }
.row .d { font-size: 13px; font-weight: 600; }
.row .h { font-size: 11px; color: #8ea0c2; }
.row .age { font-size: 12px; color: #cbd5e1; font-variant-numeric: tabular-nums; white-space: nowrap; }
.row.sev-5 { background: rgba(228,89,89,.18); }
.ok { margin: auto; color: #22c55e; font-size: 18px; font-weight: 700; }
@keyframes in { from { opacity: 0; transform: translateY(-4px); } }`,
      js: `// Alias esperado: "problems" (tipo Triggers — filtre por grupo/host e severidade mínima)
const names = ['N/C', 'Info', 'Warning', 'Average', 'High', 'Disaster'];
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const now = Math.floor(Date.now() / 1000);
const demo = {
  by_severity: [0, 0, 3, 2, 1, 1],
  items: [
    { description: 'Link WAN principal indisponível', host: 'fw-edge-01', priority: 5, lastchange: now - 420 },
    { description: 'Uso de CPU > 90% por 5m', host: 'dc1-esx-02', priority: 4, lastchange: now - 1900 },
    { description: 'Espaço livre em /var < 10%', host: 'db-pg-01', priority: 3, lastchange: now - 7200 },
    { description: 'Latência ICMP alta', host: 'core-sw-02', priority: 3, lastchange: now - 9800 },
    { description: 'Certificado expira em 7 dias', host: 'web-01', priority: 2, lastchange: now - 86400 },
  ],
};

og.onUpdate((data) => {
  const d = data.problems && !data.problems.error ? data.problems : demo;
  og.$('#sev').innerHTML = [5, 4, 3, 2, 1, 0].map((p) => \`
    <div class="\${d.by_severity[p] ? '' : 'zero'}" style="border-top-color:\${og.getSeverityColor(p)}">
      <b style="color:\${d.by_severity[p] ? og.getSeverityColor(p) : 'inherit'}">\${d.by_severity[p] || 0}</b><span>\${names[p]}</span></div>\`).join('');
  const items = [...d.items].sort((a, b) => b.priority - a.priority || b.lastchange - a.lastchange);
  og.$('#list').innerHTML = items.length ? items.map((t) => \`
    <div class="row sev-\${t.priority}">
      <span class="bar" style="background:\${og.getSeverityColor(t.priority)}"></span>
      <div><div class="d">\${esc(t.description)}</div><div class="h">\${esc(t.host)} · \${og.getSeverityName(t.priority)}</div></div>
      <span class="age">\${og.timeAgo(t.lastchange)}</span>
    </div>\`).join('') : '<div class="ok">✔ Nenhum incidente ativo</div>';
});`,
    },
  },
];

export const BLANK = {
  id: 'blank',
  icon: '＋',
  name: 'Em branco',
  description: 'Comece do zero com HTML/CSS/JS livres.',
  grid: { w: 4, h: 4 },
  metrics: [],
  code: {
    html: '<div class="box">\n  <h2 id="v">—</h2>\n</div>',
    css: '.box { position: absolute; inset: 0; display: grid; place-items: center; }\nh2 { font-size: 48px; margin: 0; }',
    js: "// og.data[alias] contém { value, units, history, ... }\nog.onUpdate((data) => {\n  const m = data.value;\n  og.$('#v').textContent = m ? og.formatValue(m.value, m.units) : 'sem dados';\n});",
  },
};

export function findTemplate(id) {
  return TEMPLATES.find((t) => t.id === id) || (id === 'blank' ? BLANK : null);
}
