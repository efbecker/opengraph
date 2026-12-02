// "HTML Graphics" panel editor: 3 tabs (Métricas Zabbix, Código, SDK og) + live preview.
import { get, post } from '../lib/api.js';
import { $, $$, esc, html, raw, modal, toast, withLoading } from '../lib/ui.js';
import { WidgetHost } from './widget-host.js';
import { TEMPLATES, BLANK } from './templates.js';

let cmModule = null;
async function loadCodeMirror() {
  if (cmModule !== null) return cmModule;
  try {
    cmModule = await import('/assets/vendor/codemirror/codemirror.bundle.mjs');
  } catch (e) {
    console.warn('CodeMirror indisponível, usando textarea', e);
    cmModule = false;
  }
  return cmModule;
}

/** Template picker → resolves with a template object or null. */
export function pickTemplate() {
  return new Promise((resolve) => {
    let chosen = null;
    const all = [...TEMPLATES, BLANK];
    const m = modal({
      title: 'Novo painel — escolha um template',
      body: `<div class="tpl-grid">${all.map((t) => html`<button class="tpl-card" data-id="${t.id}">
        <span class="ico">${t.icon}</span><b>${t.name}</b><small>${t.description}</small></button>`).join('')}</div>`,
      onClose: () => resolve(chosen),
    });
    $$('.tpl-card', m.el).forEach((b) => {
      b.onclick = () => { chosen = all.find((t) => t.id === b.dataset.id); m.close(); };
    });
  });
}

const SDK_DOC = `
<div class="sdk-doc">
<p>O script de cada painel recebe o objeto <code>og</code> (e <code>echarts</code>, <code>root</code>). Ele roda isolado em um
<b>iframe sandbox</b> sem acesso a cookies, à API ou à rede: os dados chegam somente pelo proxy seguro do OpenGraph.</p>
<table class="table">
<tr><td><code>og.data[alias]</code></td><td>Itens: <code>{ value, prev, units, clock, name, host, key, history: [[ms, v], …] }</code><br>
Triggers: <code>{ value: total, by_severity: [6], items: [{description, host, priority, lastchange}] }</code><br>
Hosts: <code>{ value: up, total, down, hosts: [{name, status: 'up'|'down'|'unknown', problems, max_severity}] }</code><br>
Erro: <code>{ error: 'mensagem' }</code></td></tr>
<tr><td><code>og.onUpdate(cb)</code></td><td>Executa <code>cb(data, og)</code> a cada ciclo de refresh, sem recarregar o painel.</td></tr>
<tr><td><code>og.echarts</code></td><td>Instância do ECharts vinculada a <code>#chart</code>/<code>[data-og-chart]</code> (ou ao container do painel).</td></tr>
<tr><td><code>og.chart(el)</code></td><td>Cria instâncias adicionais do ECharts (redimensionadas automaticamente).</td></tr>
<tr><td><code>og.$ / og.$$</code></td><td><code>querySelector</code> / <code>querySelectorAll</code> no container do painel.</td></tr>
<tr><td><code>og.formatBytes(v)</code></td><td>1536 → "1.50 KB"</td></tr>
<tr><td><code>og.formatBits(v)</code></td><td>742000000 → "742 Mbps"</td></tr>
<tr><td><code>og.formatUptime(s)</code></td><td>93784 → "1d 2h 3m"</td></tr>
<tr><td><code>og.formatValue(v, units)</code></td><td>Formata pela unidade do Zabbix (B, bps, %, s, uptime…)</td></tr>
<tr><td><code>og.getSeverityColor(p)</code></td><td>Cor padrão Zabbix da severidade 0–5 (também <code>og.getSeverityName</code>)</td></tr>
<tr><td><code>og.sparkline(hist, w, h)</code></td><td>Gera o atributo <code>d</code> de um path SVG.</td></tr>
<tr><td><code>og.timeAgo(unix)</code></td><td>Duração desde o timestamp.</td></tr>
<tr><td><code>og.meta</code></td><td><code>{ range, title, widgetId }</code></td></tr>
<tr><td><code>og.series(data)</code></td><td>Todas as séries numéricas das métricas: <code>[{ name, unit, points: [[ms, v]], last, labels }]</code></td></tr>
<tr><td><code>og.frames(data)</code></td><td>Data frames no formato do Grafana (<code>{ refId, name, fields: [{ name, type, values, labels, config }] }</code>)</td></tr>
</table>
<h4>Consulta por filtro (estilo Grafana)</h4>
<p>Tipo de métrica que replica o datasource Zabbix do Grafana: filtros de <b>grupo</b>, <b>host</b> e <b>item</b> por nome exato
ou <code>/regex/</code> (ex.: <code>/NetFlow - Velocidade/</code>, <code>/^Interface /</code>). Modos: métricas numéricas, texto,
problemas ativos e histórico de problemas. Entrega <code>og.data[alias] = { type: 'frames', frames: [...] }</code>.</p>
<h4>Runtime "HTML Graphics (Grafana)"</h4>
<p>Executa código escrito para o plugin <i>gapit-htmlgraphics-panel</i> sem alterações. O HTML/CSS fica em um shadow root e o
<b>onRender</b> (aba JavaScript) roda a cada refresh; o <b>onInit</b> roda uma vez. Variáveis disponíveis:
<code>htmlNode</code>, <code>data</code> (<code>data.series</code>, <code>data.timeRange</code>), <code>codeData</code> /
<code>customProperties</code>, <code>theme</code>, <code>getTemplateSrv()</code>, <code>options</code>, além de <code>og</code> e <code>echarts</code>.</p>
<pre>og.onUpdate((data) => {
  const cpu = data.cpu_load;
  og.$('#valor').textContent = og.formatValue(cpu?.value, cpu?.units);
  og.echarts.setOption({ xAxis: { type: 'time' }, yAxis: {},
    series: [{ type: 'line', data: cpu?.history || [] }] });
});</pre></div>`;

/**
 * Opens the editor.
 * @param {object} opts { dashboard, widget (existing or draft), range, onSave(payload) }
 */
export async function openWidgetEditor({ dashboard, widget, range, onSave }) {
  const draft = JSON.parse(JSON.stringify(widget));
  draft.metrics = draft.metrics || [];
  draft.code = draft.code || { html: '', css: '', js: '' };
  draft.options = draft.options || {};

  let connections = [];
  try {
    connections = (await get(`/api/zabbix/connections?tenant_id=${dashboard.tenant_id}`)).connections.filter((c) => c.is_active !== false);
  } catch (e) { toast(e.message, 'err'); }

  const m = modal({
    title: widget.id ? `Editar painel — ${widget.title}` : 'Novo painel',
    wide: true,
    body: `<div class="wed">
      <div class="wed-left">
        <div class="row gap" style="margin-bottom:.6rem">
          <label style="flex:1">Título <input id="w-title" maxlength="200"></label>
          <label class="inline" style="margin-top:1.2rem"><input type="checkbox" id="w-showtitle"> Mostrar título</label>
          <label class="inline" style="margin-top:1.2rem"><input type="checkbox" id="w-transparent"> Fundo transparente</label>
          <label>Runtime <select id="w-runtime" class="sm">
            <option value="og">SDK og</option><option value="htmlgraphics">HTML Graphics (Grafana)</option></select></label>
        </div>
        <nav class="tabs" id="w-tabs">
          <button data-t="metrics" class="active">1 · Métricas Zabbix</button>
          <button data-t="code">2 · Código HTML/CSS/JS</button>
          <button data-t="sdk">3 · SDK og</button>
        </nav>
        <div class="wed-pane" data-pane="metrics">
          ${connections.length ? '' : '<div class="alert error">Nenhuma conexão Zabbix ativa para este cliente. Um Super Admin deve cadastrá-la em Administração → Integrações Zabbix.</div>'}
          <div class="metric-list" id="w-metrics"></div>
          <div class="row gap" style="margin-top:.8rem">
            <button class="btn ghost sm" id="w-add-metric">+ Adicionar métrica</button>
            <button class="btn ghost sm" id="w-load-data">⟳ Carregar dados no preview</button>
          </div>
        </div>
        <div class="wed-pane" data-pane="code" hidden>
          <div class="code-tabs"><button data-l="html" class="active">HTML</button><button data-l="css">CSS</button><button data-l="js">JavaScript</button>
            <button data-l="init" class="hg-only">onInit</button><button data-l="codeData" class="hg-only">codeData</button>
            <span style="flex:1"></span><button class="btn ghost sm" id="w-apply">▶ Aplicar (Ctrl+Enter)</button></div>
          <div class="code-host" id="w-code"></div>
        </div>
        <div class="wed-pane" data-pane="sdk" hidden>${SDK_DOC}</div>
      </div>
      <div class="wed-right">
        <div class="row gap"><b>Preview em tempo real</b><span class="muted small" id="w-preview-status"></span></div>
        <div class="wed-preview" id="w-preview"></div>
        <details><summary class="muted small">og.data (dados recebidos)</summary><pre class="console wed-data" id="w-data"></pre></details>
      </div>
    </div>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar painel</button>',
  });

  const titleIn = $('#w-title', m.el);
  titleIn.value = draft.title || '';
  $('#w-showtitle', m.el).checked = draft.options.showTitle !== false;
  $('#w-transparent', m.el).checked = !!draft.options.transparent;
  const runtimeSel = $('#w-runtime', m.el);
  runtimeSel.value = draft.options.runtime === 'htmlgraphics' ? 'htmlgraphics' : 'og';
  const syncRuntime = () => {
    const hg = runtimeSel.value === 'htmlgraphics';
    $$('.hg-only', m.el).forEach((b) => { b.hidden = !hg; });
    $('.code-tabs button[data-l="js"]', m.el).textContent = hg ? 'onRender' : 'JavaScript';
  };
  syncRuntime();

  // ---------------- tabs
  $$('#w-tabs button', m.el).forEach((b) => {
    b.onclick = () => {
      $$('#w-tabs button', m.el).forEach((x) => x.classList.toggle('active', x === b));
      $$('.wed-pane', m.el).forEach((p) => { p.hidden = p.dataset.pane !== b.dataset.t; });
      if (b.dataset.t === 'code') editors.focus();
    };
  });

  // ---------------- preview
  let previewData = null;
  const host = new WidgetHost($('#w-preview', m.el), {
    onError: (msg) => { $('#w-preview-status', m.el).textContent = '⚠ ' + msg; },
  });
  const meta = () => ({ range, title: titleIn.value, widgetId: widget.id || null, runtime: runtimeSel.value, vars: draft.options.vars || {} });
  const applyCode = () => {
    $('#w-preview-status', m.el).textContent = '';
    host.setCode(draft.code, previewData || {}, meta()); // {} => templates render demo data
  };

  async function loadData() {
    const metrics = draft.metrics.filter((x) => x.alias && x.connection_id);
    if (!metrics.length) { previewData = null; applyCode(); return; }
    $('#w-preview-status', m.el).textContent = 'consultando Zabbix…';
    try {
      const r = await post('/api/zabbix/preview', { dashboard_id: dashboard.id, metrics, range });
      previewData = r.data;
      $('#w-data', m.el).textContent = JSON.stringify(previewData, null, 2);
      $('#w-preview-status', m.el).textContent = 'dados atualizados ' + new Date().toLocaleTimeString('pt-BR');
      host.update(previewData, meta());
      if (!host.ready) applyCode();
    } catch (e) {
      $('#w-preview-status', m.el).textContent = '⚠ ' + e.message;
    }
  }

  // ---------------- code editors
  const editors = await createEditors($('#w-code', m.el), draft.code, () => {
    clearTimeout(editors._t);
    editors._t = setTimeout(applyCode, 700);
  }, applyCode);
  $$('.code-tabs button[data-l]', m.el).forEach((b) => {
    b.onclick = () => {
      $$('.code-tabs button[data-l]', m.el).forEach((x) => x.classList.toggle('active', x === b));
      editors.show(b.dataset.l);
    };
  });
  $('#w-apply', m.el).onclick = applyCode;
  runtimeSel.onchange = () => {
    draft.options.runtime = runtimeSel.value;
    syncRuntime();
    if (!['html', 'css', 'js'].includes(editors.current()) && runtimeSel.value !== 'htmlgraphics') $('.code-tabs button[data-l="html"]', m.el).click();
    applyCode();
  };

  // ---------------- metrics
  const list = $('#w-metrics', m.el);
  const renderMetrics = () => {
    list.innerHTML = '';
    if (!draft.metrics.length) list.innerHTML = '<p class="muted">Nenhuma métrica. O painel exibirá dados de demonstração.</p>';
    draft.metrics.forEach((metric, idx) => list.appendChild(metricRow(metric, idx)));
  };

  function metricRow(metric, idx) {
    const row = document.createElement('div');
    row.className = 'metric-row';
    metric.type = metric.type || 'item';
    if (!metric.connection_id && connections.length) metric.connection_id = connections[0].id;
    row.innerHTML = html`
      <label>Alias <input data-f="alias" value="${metric.alias || ''}" placeholder="cpu_load" pattern="[A-Za-z_][A-Za-z0-9_]*" class="mono"></label>
      <label>Tipo <select data-f="type">
        <option value="item">Item(ns)</option><option value="triggers">Triggers</option><option value="hosts">Hosts (disponibilidade)</option>
        <option value="query">Consulta por filtro / regex (Grafana)</option></select></label>
      <label>Conexão Zabbix <select data-f="connection_id">${raw(connections.map((c) => `<option value="${c.id}">${esc(c.name)}${c.zabbix_version ? ' (' + esc(c.zabbix_version) + ')' : ''}</option>`).join(''))}</select></label>
      <button class="btn danger sm" data-rm title="Remover">✕</button>
      <div class="full cascade">
        <label>Host Group <select data-f="group"><option value="">— todos —</option></select></label>
        <label>Host <select data-f="host"><option value="">— todos —</option></select></label>
        <label class="sev-field">Severidade mínima <select data-f="min_severity">
          ${raw(['Not classified', 'Information', 'Warning', 'Average', 'High', 'Disaster'].map((n, i) => `<option value="${i}">${i} · ${n}</option>`).join(''))}</select></label>
      </div>
      <div class="full items-field">
        <label>Item(ns) <input data-f="item-filter" placeholder="filtrar por nome ou chave…" class="sm" style="width:100%">
          <select data-f="items" multiple size="6"></select></label>
      </div>
      <div class="full query-field">
        <div class="cascade">
          <label>Modo <select data-f="mode"><option value="metrics">Métricas numéricas</option><option value="text">Itens de texto</option>
            <option value="problems">Problemas ativos</option><option value="problems_history">Histórico de problemas (período)</option></select></label>
          <label>Grupo <input data-f="group_filter" class="mono" placeholder="VDC_CLIENTE ou /regex/"></label>
          <label>Host <input data-f="host_filter" class="mono" placeholder="/.*/"></label>
        </div>
        <label class="qi-item">Item <input data-f="item_filter" class="mono" placeholder="/NetFlow - Velocidade/" style="width:100%"></label>
        <p class="hint">Nome exato ou <code>/regex/</code>; vazio ou <code>*</code> = todos. Retorna data frames do Grafana em <code>og.data[alias].frames</code>.</p>
      </div>
      <div class="full triggers-field"><label>Trigger(s) específicas (opcional) <select data-f="triggers" multiple size="5"></select></label></div>
      <div class="full summary"></div>`;
    const q = (f) => row.querySelector(`[data-f="${f}"]`);
    q('type').value = metric.type;
    if (metric.connection_id) q('connection_id').value = String(metric.connection_id);
    q('min_severity').value = String(metric.min_severity ?? (metric.type === 'hosts' ? 2 : 0));

    const syncType = () => {
      const t = metric.type;
      const problems = t === 'query' && String(metric.mode || '').startsWith('problems');
      row.querySelector('.items-field').hidden = t !== 'item';
      row.querySelector('.triggers-field').hidden = t !== 'triggers';
      row.querySelector('.query-field').hidden = t !== 'query';
      row.querySelector('.qi-item').hidden = problems;
      q('group').closest('label').hidden = t === 'query';
      row.querySelector('.sev-field').hidden = t === 'item' || (t === 'query' && !problems);
      q('host').closest('label').hidden = t === 'hosts' || t === 'query';
    };
    const summary = () => {
      const s = row.querySelector('.summary');
      const parts = [metric.group_name && `grupo: ${metric.group_name}`, metric.host_name && `host: ${metric.host_name}`, metric.item_name && `itens: ${metric.item_name}`].filter(Boolean);
      s.textContent = parts.join(' · ');
    };

    const zbx = async (method, params) => (await post('/api/zabbix/query', { connection_id: Number(metric.connection_id), method, params })).result || [];
    const fill = (sel, rows, valueKey, label, selected, emptyLabel) => {
      sel.innerHTML = (emptyLabel !== null ? `<option value="">${esc(emptyLabel)}</option>` : '')
        + rows.map((r) => `<option value="${esc(r[valueKey])}" ${selected.includes(String(r[valueKey])) ? 'selected' : ''}>${esc(label(r))}</option>`).join('');
    };

    async function loadGroups() {
      if (!metric.connection_id) return;
      try {
        const groups = await zbx('hostgroup.get', { output: ['groupid', 'name'], with_monitored_hosts: true, sortfield: 'name' });
        fill(q('group'), groups, 'groupid', (g) => g.name, (metric.groupids || []).map(String), '— todos —');
      } catch (e) { toast(e.message, 'err'); }
    }
    async function loadHosts() {
      const groupids = metric.groupids || [];
      try {
        const hosts = await zbx('host.get', { output: ['hostid', 'name'], monitored_hosts: true, sortfield: 'name', ...(groupids.length ? { groupids } : {}) });
        fill(q('host'), hosts, 'hostid', (h) => h.name, (metric.hostids || []).map(String), '— todos —');
      } catch (e) { toast(e.message, 'err'); }
    }
    let itemCache = [];
    async function loadItems() {
      const hostids = metric.hostids || [];
      if (!hostids.length) { q('items').innerHTML = '<option disabled>Selecione um host</option>'; return; }
      try {
        itemCache = await zbx('item.get', { output: ['itemid', 'name', 'key_', 'units', 'lastvalue', 'value_type'], hostids, monitored: true, sortfield: 'name' });
        renderItems();
      } catch (e) { toast(e.message, 'err'); }
    }
    function renderItems() {
      const f = q('item-filter').value.toLowerCase();
      const sel = (metric.itemid || []).map(String);
      const rows = itemCache.filter((i) => !f || (i.name + ' ' + i.key_).toLowerCase().includes(f) || sel.includes(String(i.itemid)));
      fill(q('items'), rows, 'itemid', (i) => `${i.name}  [${i.key_}]  = ${i.lastvalue ?? ''} ${i.units || ''}`, sel, null);
    }
    async function loadTriggers() {
      const hostids = metric.hostids || [];
      if (!hostids.length) { q('triggers').innerHTML = '<option disabled>Selecione um host para listar triggers</option>'; return; }
      try {
        const trg = await zbx('trigger.get', { output: ['triggerid', 'description', 'priority'], hostids, expandDescription: true, monitored: true, sortfield: 'priority', sortorder: 'DESC' });
        fill(q('triggers'), trg, 'triggerid', (t) => `[${t.priority}] ${t.description}`, (metric.triggerids || []).map(String), null);
      } catch (e) { toast(e.message, 'err'); }
    }
    const refreshCascade = async () => {
      if (metric.type === 'query') return;
      await loadGroups();
      if (metric.type !== 'hosts') await loadHosts();
      if (metric.type === 'item') await loadItems();
      if (metric.type === 'triggers') await loadTriggers();
    };

    q('alias').oninput = (e) => { metric.alias = e.target.value.trim(); };
    q('type').onchange = (e) => { metric.type = e.target.value; metric.itemid = []; metric.triggerids = []; syncType(); refreshCascade(); };
    q('connection_id').onchange = (e) => {
      metric.connection_id = Number(e.target.value);
      metric.groupids = []; metric.hostids = []; metric.itemid = []; metric.triggerids = [];
      refreshCascade();
    };
    q('group').onchange = (e) => {
      metric.groupids = e.target.value ? [e.target.value] : [];
      metric.group_name = e.target.value ? e.target.selectedOptions[0].textContent : '';
      metric.hostids = []; metric.host_name = '';
      summary();
      if (metric.type !== 'hosts') loadHosts();
    };
    q('host').onchange = (e) => {
      metric.hostids = e.target.value ? [e.target.value] : [];
      metric.host_name = e.target.value ? e.target.selectedOptions[0].textContent : '';
      summary();
      if (metric.type === 'item') loadItems();
      if (metric.type === 'triggers') loadTriggers();
    };
    q('min_severity').onchange = (e) => { metric.min_severity = Number(e.target.value); };
    metric.mode = metric.mode || 'metrics';
    q('mode').value = metric.mode;
    ['group_filter', 'host_filter', 'item_filter'].forEach((f) => {
      q(f).value = metric[f] || '';
      q(f).oninput = (e) => { metric[f] = e.target.value.trim(); };
    });
    q('mode').onchange = (e) => { metric.mode = e.target.value; syncType(); };
    q('item-filter').oninput = renderItems;
    q('items').onchange = (e) => {
      metric.itemid = [...e.target.selectedOptions].map((o) => o.value);
      metric.item_name = [...e.target.selectedOptions].map((o) => o.textContent.split('  [')[0]).join(', ');
      summary();
    };
    q('triggers').onchange = (e) => { metric.triggerids = [...e.target.selectedOptions].map((o) => o.value); };
    row.querySelector('[data-rm]').onclick = () => { draft.metrics.splice(idx, 1); renderMetrics(); };

    syncType();
    summary();
    if (connections.length) refreshCascade();
    return row;
  }

  $('#w-add-metric', m.el).onclick = () => {
    draft.metrics.push({ alias: `metric_${draft.metrics.length + 1}`, type: 'item', connection_id: connections[0]?.id });
    renderMetrics();
  };
  $('#w-load-data', m.el).onclick = (ev) => withLoading(ev.currentTarget, loadData);
  renderMetrics();

  // initial preview
  applyCode();
  if (draft.metrics.some((x) => x.connection_id && ((x.itemid && x.itemid.length) || x.type !== 'item'))) loadData();

  // ---------------- save
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    const aliases = new Set();
    for (const mt of draft.metrics) {
      if (!/^[A-Za-z_][A-Za-z0-9_]{0,63}$/.test(mt.alias || '')) return toast(`Alias inválido: "${mt.alias}"`, 'err');
      if (aliases.has(mt.alias)) return toast(`Alias duplicado: ${mt.alias}`, 'err');
      aliases.add(mt.alias);
      if (!mt.connection_id) return toast(`Selecione a conexão Zabbix de "${mt.alias}"`, 'err');
      if (mt.type === 'item' && !(mt.itemid || []).length) return toast(`Selecione ao menos um item para "${mt.alias}"`, 'err');
      if (mt.type === 'hosts' && !(mt.groupids || []).length && !(mt.hostids || []).length) return toast(`Selecione um Host Group para "${mt.alias}"`, 'err');
      if (mt.type === 'query' && !mt.group_filter && !mt.host_filter) return toast(`Informe o filtro de grupo ou de host de "${mt.alias}"`, 'err');
      if (mt.type === 'query' && ['metrics', 'text'].includes(mt.mode || 'metrics') && !mt.item_filter) return toast(`Informe o filtro de item de "${mt.alias}"`, 'err');
    }
    draft.title = titleIn.value.trim() || 'Painel';
    draft.options.showTitle = $('#w-showtitle', m.el).checked;
    draft.options.transparent = $('#w-transparent', m.el).checked;
    draft.options.runtime = runtimeSel.value;
    draft.code = editors.values();
    try {
      await onSave(draft);
      host.destroy();
      m.close();
    } catch (e) { toast(e.message, 'err'); }
  });

  // Keep the editor's code object live for the preview
  editors.onChange((lang, value) => { draft.code[lang] = value; });
}

/** Creates 3 editors (HTML/CSS/JS) — CodeMirror 6 when available, textarea fallback. */
async function createEditors(hostEl, code, onChange, onRun) {
  const cm = await loadCodeMirror();
  const langs = ['html', 'css', 'js', 'init', 'codeData'];
  const panes = {};
  const views = {};
  const changeHandlers = [];
  const values = { ...code };
  const emit = (lang, v) => { values[lang] = v; changeHandlers.forEach((h) => h(lang, v)); onChange(); };

  for (const lang of langs) {
    const pane = document.createElement('div');
    pane.style.height = '100%';
    pane.hidden = lang !== 'html';
    hostEl.appendChild(pane);
    panes[lang] = pane;
    if (cm) {
      const language = lang === 'html' ? cm.html() : lang === 'css' ? cm.css() : cm.javascript();
      views[lang] = new cm.EditorView({
        parent: pane,
        state: cm.EditorState.create({
          doc: code[lang] || '',
          extensions: [
            cm.basicSetup, language, cm.oneDark,
            cm.keymap.of([cm.indentWithTab, { key: 'Mod-Enter', run: () => { onRun(); return true; } }]),
            cm.EditorView.updateListener.of((u) => { if (u.docChanged) emit(lang, u.state.doc.toString()); }),
          ],
        }),
      });
    } else {
      const ta = document.createElement('textarea');
      ta.className = 'fallback';
      ta.spellcheck = false;
      ta.value = code[lang] || '';
      ta.addEventListener('input', () => emit(lang, ta.value));
      ta.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); onRun(); }
        if (e.key === 'Tab') { e.preventDefault(); ta.setRangeText('  ', ta.selectionStart, ta.selectionEnd, 'end'); emit(lang, ta.value); }
      });
      pane.appendChild(ta);
      views[lang] = { focus: () => ta.focus() };
    }
  }
  let current = 'html';
  return {
    show(lang) { current = lang; langs.forEach((l) => { panes[l].hidden = l !== lang; }); views[lang].focus?.(); },
    focus() { views[current].focus?.(); },
    current: () => current,
    values: () => ({ ...values }),
    onChange: (h) => changeHandlers.push(h),
  };
}
