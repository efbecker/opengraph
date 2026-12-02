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

$('#btn-new').addEventListener('click', () => {
  const m = modal({
    title: 'Novo dashboard',
    body: html`<form class="form">
      <label>Cliente <select name="tenant_id" required>${raw(state.tenants.map((t) => `<option value="${t.id}">${esc(t.name)}</option>`).join(''))}</select></label>
      <label>Título <input name="title" required maxlength="200" placeholder="NOC — Core Network"></label>
      <label>Descrição <textarea name="description" rows="2"></textarea></label></form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Criar</button>',
  });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    const f = m.el.querySelector('form');
    if (!f.reportValidity()) return;
    try {
      const r = await post('/api/dashboards', { ...formData(f), settings: { timeRange: '1h', refresh: '30s' } });
      location.href = `/d/${r.uid}?edit=1`;
    } catch (e) { toast(e.message, 'err'); }
  });
});

$('#btn-import').addEventListener('click', () => {
  const m = modal({
    title: 'Importar dashboard (JSON)',
    body: html`<form class="form">
      <label>Cliente de destino <select name="tenant_id">${raw(state.tenants.map((t) => `<option value="${t.id}">${esc(t.name)}</option>`).join(''))}</select></label>
      <label>Arquivo .json exportado pelo OpenGraph <input type="file" name="file" accept="application/json,.json" required></label>
      <p class="hint">Conexões Zabbix são associadas pelo nome; se não existir, a primeira conexão do cliente é usada.</p></form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-go>Importar</button>',
  });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-go]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    const f = m.el.querySelector('form');
    const file = f.file.files[0];
    if (!file) return toast('Selecione um arquivo.', 'warn');
    if (file.size > 5 * 1024 * 1024) return toast('Arquivo muito grande (máx. 5 MB).', 'err');
    let data;
    try { data = JSON.parse(await file.text()); } catch { return toast('JSON inválido.', 'err'); }
    try {
      const r = await post('/api/dashboards/import', { tenant_id: Number(f.tenant_id.value), data });
      (r.warnings || []).forEach((w) => toast(w, 'warn', 8000));
      location.href = `/d/${r.uid}`;
    } catch (e) { toast(e.message, 'err'); }
  });
});

load().catch((e) => { $('#dash-grid').innerHTML = `<div class="alert error">${esc(e.message)}</div>`; });
