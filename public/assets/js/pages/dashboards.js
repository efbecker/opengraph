// /dashboards — list, create, import, playlist
import { get, post } from '../lib/api.js';
import { $, $$, esc, html, raw, modal, toast, formData, withLoading, fmtDate } from '../lib/ui.js';
import { initShell } from '../lib/shell.js';

initShell();

let state = { dashboards: [], tenants: [], canEdit: false };
const picked = new Set();

function render() {
  const tenantFilter = $('#filter-tenant').value;
  const q = $('#filter-text').value.trim().toLowerCase();
  const list = state.dashboards.filter((d) => (!tenantFilter || String(d.tenant_id) === tenantFilter)
    && (!q || (d.title + ' ' + (d.description || '') + ' ' + d.tenant_name).toLowerCase().includes(q)));
  const grid = $('#dash-grid');
  if (!list.length) {
    grid.innerHTML = `<div class="empty">${state.dashboards.length ? 'Nenhum dashboard corresponde ao filtro.' : 'Nenhum dashboard ainda.' + (state.canEdit ? ' Crie o primeiro com “+ Novo dashboard”.' : '')}</div>`;
    return;
  }
  grid.innerHTML = list.map((d) => html`<article class="dash-card">
      <label class="pick" title="Adicionar à playlist"><input type="checkbox" data-pick="${d.uid}" ${raw(picked.has(d.uid) ? 'checked' : '')}></label>
      <span class="tenant-tag" style="align-self:flex-start">${d.tenant_name}</span>
      <h3><a class="stretched" href="/d/${d.uid}">${d.title}</a></h3>
      <p class="muted small" style="margin:0">${d.description || ''}</p>
      <div class="meta"><span>${d.widgets} painel(is)</span><span>${fmtDate(d.updated_at)}</span></div>
    </article>`).join('');
  $$('[data-pick]', grid).forEach((c) => c.addEventListener('change', () => {
    c.checked ? picked.add(c.dataset.pick) : picked.delete(c.dataset.pick);
    $('#btn-playlist').disabled = picked.size < 2;
    $('#btn-playlist').textContent = `▶ Playlist TV Wall${picked.size ? ` (${picked.size})` : ''}`;
  }));
}

async function load() {
  const [d, t] = await Promise.all([get('/api/dashboards'), get('/api/tenants')]);
  state = { dashboards: d.dashboards, tenants: t.tenants, canEdit: d.can_edit };
  const sel = $('#filter-tenant');
  sel.innerHTML = '<option value="">Todos os clientes</option>' + state.tenants.map((x) => `<option value="${x.id}">${esc(x.name)}</option>`).join('');
  $$('.editor-only').forEach((b) => { b.hidden = !state.canEdit; });
  render();
}

$('#filter-tenant').addEventListener('change', render);
$('#filter-text').addEventListener('input', render);

$('#btn-playlist').addEventListener('click', () => {
  const m = modal({
    title: 'Playlist TV Wall',
    body: `<form class="form"><p class="muted">${picked.size} dashboards serão exibidos em rotação no modo NOC (tela cheia).</p>
      <label>Intervalo de rotação <select name="interval"><option value="30">30 s</option><option value="60" selected>1 min</option><option value="120">2 min</option><option value="300">5 min</option></select></label></form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-go>Iniciar</button>',
  });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-go]').onclick = () => {
    const list = [...picked];
    const interval = m.el.querySelector('[name=interval]').value;
    location.href = `/d/${list[0]}?kiosk=1&playlist=${list.join(',')}&interval=${interval}`;
  };
});

// ------------------------------------------------------------------ helpers (templates / Grafana import)
let templatesCache = null;
async function loadTemplates() {
  if (!templatesCache) templatesCache = (await get('/api/dashboard-templates')).templates;
  return templatesCache;
}

async function tenantConnections(tenantId) {
  const r = await get(`/api/zabbix/connections?tenant_id=${tenantId}`);
  return r.connections.filter((c) => c.is_active !== false);
}

/** Fills the connection <select> and the host group / host suggestions for the tenant. */
async function wireZabbixFields(form) {
  const connSel = form.connection_id;
  const refresh = async () => {
    connSel.innerHTML = '<option value="">carregando…</option>';
    try {
      const conns = await tenantConnections(form.tenant_id.value);
      connSel.innerHTML = conns.length
        ? conns.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join('')
        : '<option value="">— nenhuma conexão Zabbix neste cliente —</option>';
    } catch (e) { connSel.innerHTML = '<option value="">—</option>'; toast(e.message, 'err'); }
    await suggest();
  };
  const zbx = async (method, params) => (await post('/api/zabbix/query', { connection_id: Number(connSel.value), method, params })).result || [];
  const suggest = async () => {
    const groups = $('#dl-groups', form);
    const hosts = $('#dl-hosts', form);
    if (!connSel.value || !groups) return;
    try {
      const g = await zbx('hostgroup.get', { output: ['groupid', 'name'], with_monitored_hosts: true, sortfield: 'name' });
      groups.innerHTML = g.map((x) => `<option value="${esc(x.name)}"></option>`).join('');
      const grupo = form.querySelector('[data-var="grupo"]')?.value.trim();
      const match = g.find((x) => x.name === grupo);
      const h = await zbx('host.get', { output: ['hostid', 'name'], monitored_hosts: true, sortfield: 'name', limit: 500, ...(match ? { groupids: [match.groupid] } : {}) });
      hosts.innerHTML = h.map((x) => `<option value="${esc(x.name)}"></option>`).join('');
    } catch { /* suggestions are optional */ }
  };
  form.tenant_id.addEventListener('change', refresh);
  connSel.addEventListener('change', suggest);
  form.addEventListener('change', (e) => { if (e.target.dataset.var === 'grupo') suggest(); });
  await refresh();
}

function variableInputs(vars) {
  if (!vars.length) return '';
  return `<fieldset class="vars"><legend>Variáveis do dashboard</legend>${vars.map((v) => {
    const list = /grupo|group/i.test(v.name + v.label) ? 'dl-groups' : /host/i.test(v.name + v.label) ? 'dl-hosts' : '';
    return html`<label>${v.label} <input class="mono" data-var="${v.name}" value="${v.value === 'All' ? '/.*/' : v.value}"
      ${raw(list ? `list="${list}"` : '')} placeholder="nome exato ou /regex/" autocomplete="off"></label>`;
  }).join('')}<p class="hint">Use o nome exato do host group/host no Zabbix ou uma <code>/regex/</code>. <code>/.*/</code> = todos.</p></fieldset>
  <datalist id="dl-groups"></datalist><datalist id="dl-hosts"></datalist>`;
}

const readVariables = (form) => Object.fromEntries($$('[data-var]', form).map((i) => [i.dataset.var, i.value.trim()]));

async function runImport(payload) {
  const r = await post('/api/dashboards/import', payload);
  const warns = r.warnings || [];
  if (warns.length) {
    try { sessionStorage.setItem('og-import-warnings', JSON.stringify(warns)); } catch { /* ignore */ }
  }
  location.href = `/d/${r.uid}`;
}

$('#btn-new').addEventListener('click', async () => {
  let templates = [];
  try { templates = await loadTemplates(); } catch (e) { toast(e.message, 'err'); }
  const m = modal({
    title: 'Novo dashboard',
    wide: false,
    body: html`<form class="form">
      <div class="tpl-grid tpl-pick">
        <button type="button" class="tpl-card active" data-tpl=""><span class="ico">＋</span><b>Em branco</b><small>Comece do zero e adicione painéis.</small></button>
        ${raw(templates.map((t) => html`<button type="button" class="tpl-card" data-tpl="${t.id}"><span class="ico">${t.icon}</span><b>${t.title}</b><small>${t.description}</small></button>`).join(''))}
      </div>
      <label>Cliente <select name="tenant_id" required>${raw(state.tenants.map((t) => `<option value="${t.id}">${esc(t.name)}</option>`).join(''))}</select></label>
      <label>Título <input name="title" required maxlength="200" placeholder="NOC — Core Network"></label>
      <label class="blank-only">Descrição <textarea name="description" rows="2"></textarea></label>
      <div class="tpl-only" hidden>
        <label>Conexão Zabbix <select name="connection_id"></select></label>
        <div class="tpl-vars"></div>
      </div></form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Criar</button>',
  });
  const f = m.el.querySelector('form');
  let chosen = '';
  let wired = false;
  $$('[data-tpl]', f).forEach((b) => {
    b.onclick = async () => {
      chosen = b.dataset.tpl;
      $$('[data-tpl]', f).forEach((x) => x.classList.toggle('active', x === b));
      const t = templates.find((x) => x.id === chosen);
      $('.tpl-only', f).hidden = !t;
      $('.blank-only', f).hidden = !!t;
      if (t) {
        if (!f.title.value || templates.some((x) => x.title === f.title.value)) f.title.value = t.title;
        $('.tpl-vars', f).innerHTML = variableInputs(t.variables.map((v) => ({ ...v, value: v.value === '/.*/' ? '/.*/' : '' })));
        if (!wired) { wired = true; await wireZabbixFields(f); } else { f.connection_id.dispatchEvent(new Event('change')); }
      }
    };
  });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    try {
      if (chosen) {
        const variables = readVariables(f);
        const empty = $$('[data-var]', f).find((i) => !i.value.trim());
        if (empty) { empty.focus(); return toast('Preencha as variáveis do modelo (ex.: grupo Zabbix do cliente).', 'warn'); }
        await runImport({ tenant_id: Number(f.tenant_id.value), template: chosen, connection_id: Number(f.connection_id.value) || 0, title: f.title.value, variables });
        return;
      }
      const d = formData(f);
      const r = await post('/api/dashboards', { tenant_id: d.tenant_id, title: d.title, description: d.description, settings: { timeRange: '1h', refresh: '30s' } });
      location.href = `/d/${r.uid}?edit=1`;
    } catch (e) { toast(e.message, 'err'); }
  });
});

$('#btn-import').addEventListener('click', () => {
  const m = modal({
    title: 'Importar dashboard (JSON)',
    body: html`<form class="form">
      <label>Cliente de destino <select name="tenant_id">${raw(state.tenants.map((t) => `<option value="${t.id}">${esc(t.name)}</option>`).join(''))}</select></label>
      <label>Arquivo .json (exportado pelo OpenGraph ou pelo Grafana) <input type="file" name="file" accept="application/json,.json" required></label>
      <div class="grafana-only" hidden>
        <div class="alert">Dashboard do <b>Grafana</b> detectado: painéis HTML Graphics, Time series, Stat/Gauge e Text são convertidos;
          consultas do datasource Zabbix (filtros de grupo/host/item e /regex/, problemas) são mantidas.</div>
        <label>Conexão Zabbix <select name="connection_id"></select></label>
        <div class="gf-vars"></div>
      </div>
      <p class="hint og-only">Conexões Zabbix são associadas pelo nome; se não existir, a primeira conexão do cliente é usada.</p></form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-go>Importar</button>',
  });
  const f = m.el.querySelector('form');
  let data = null;
  let grafana = false;
  let wired = false;
  f.file.addEventListener('change', async () => {
    data = null;
    const file = f.file.files[0];
    if (!file) return;
    if (file.size > 5 * 1024 * 1024) { toast('Arquivo muito grande (máx. 5 MB).', 'err'); return; }
    try { data = JSON.parse(await file.text()); } catch { toast('JSON inválido.', 'err'); return; }
    try {
      const r = await post('/api/dashboards/grafana-variables', { data });
      grafana = r.grafana;
      $('.grafana-only', f).hidden = !grafana;
      $('.og-only', f).hidden = grafana;
      if (grafana) {
        $('.gf-vars', f).innerHTML = variableInputs(r.variables);
        if (!wired) { wired = true; await wireZabbixFields(f); }
      }
    } catch (e) { toast(e.message, 'err'); }
  });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-go]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!data) return toast('Selecione um arquivo .json válido.', 'warn');
    try {
      await runImport(grafana
        ? { tenant_id: Number(f.tenant_id.value), data, connection_id: Number(f.connection_id.value) || 0, variables: readVariables(f) }
        : { tenant_id: Number(f.tenant_id.value), data });
    } catch (e) { toast(e.message, 'err'); }
  });
});

load().catch((e) => { $('#dash-grid').innerHTML = `<div class="alert error">${esc(e.message)}</div>`; });
