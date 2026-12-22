// /d/{uid} — dashboard viewer/editor, auto-refresh, NOC kiosk & playlist.
// Also /share/{token}/d/{n}: one dashboard of a public link, read-only and always in TV mode.
import { get, post, put, del } from '../lib/api.js';
import { $, $$, esc, el, modal, toast, confirmDialog, withLoading, formData, html, raw } from '../lib/ui.js';
import { initShell } from '../lib/shell.js';
import { WidgetHost } from '../dashboard/widget-host.js';
import { openWidgetEditor, pickTemplate } from '../dashboard/widget-editor.js';
import { openSaveAsTemplate } from './admin-templates.js';

initShell();

// Company name from the server-rendered <title> ("Dashboard · Empresa"), so branding applies here too.
const BRAND = document.title.includes(' · ') ? document.title.split(' · ').pop() : 'OpenGraph';
const REFRESH_MS = { '5s': 5e3, '10s': 1e4, '30s': 3e4, '1m': 6e4, '5m': 3e5, off: 0 };
const params = new URLSearchParams(location.search);
const gridEl = $('#grid');
const dashboardId = Number(gridEl.dataset.dashboardId);
const SHARE = gridEl.dataset.shareToken ? { token: gridEl.dataset.shareToken, index: Number(gridEl.dataset.shareIndex) } : null;
const API = SHARE ? `/api/share/${encodeURIComponent(SHARE.token)}/d/${SHARE.index}` : `/api/dashboards/${dashboardId}`;

let dash = null;
let widgets = [];
let canEdit = false;
let editing = false;
let grid = null;
const hosts = new Map(); // widgetId -> {host, item}
let range = '1h';
let refresh = '30s';
let timer = null;
let inflight = null;
let failures = 0;
let busyRetries = 0;

// ------------------------------------------------------------------ grid
function GridStackLib() {
  const g = window.GridStack;
  return g && g.GridStack ? g.GridStack : g;
}

async function loadGridStack() {
  if (GridStackLib()) return;
  await new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = '/assets/vendor/gridstack/gridstack-all.js';
    s.onload = resolve;
    s.onerror = () => reject(new Error('Falha ao carregar GridStack'));
    document.head.appendChild(s);
  });
}

function panelElement(w) {
  const item = el(html`<div class="grid-stack-item" gs-id="${w.id}" gs-x="${w.grid.x}" gs-y="${w.grid.y}" gs-w="${w.grid.w}" gs-h="${w.grid.h}">
    <div class="grid-stack-item-content og-panel ${w.options?.transparent ? 'transparent' : ''}">
      <div class="og-panel-head" ${raw(w.options?.showTitle === false ? 'data-notitle' : '')}>
        <span class="title">${w.title}</span><span class="err-badge" hidden title="">⚠</span>
        <span class="tools"><button data-act="edit" title="Editar">✎</button><button data-act="dup" title="Duplicar">⧉</button><button data-act="del" title="Excluir">🗑</button></span>
      </div>
      <div class="og-panel-body"></div>
    </div></div>`);
  const head = item.querySelector('.og-panel-head');
  if (w.options?.showTitle === false) head.hidden = !editing;
  item.querySelector('[data-act=edit]').onclick = () => editWidget(w.id);
  item.querySelector('[data-act=dup]').onclick = () => duplicateWidget(w.id);
  item.querySelector('[data-act=del]').onclick = () => deleteWidget(w.id);
  return item;
}

function widgetMeta(w) {
  return { range, title: w.title, widgetId: w.id, runtime: w.options?.runtime || 'og', vars: w.options?.vars || {} };
}

function mountWidget(w) {
  const item = panelElement(w);
  gridEl.appendChild(item);
  grid.makeWidget(item);
  const badge = item.querySelector('.err-badge');
  const host = new WidgetHost(item.querySelector('.og-panel-body'), {
    onError: (msg) => { badge.hidden = false; badge.title = msg; },
  });
  host.setCode(w.code, null, widgetMeta(w));
  hosts.set(w.id, { host, item, badge });
}

function unmountWidget(id) {
  const h = hosts.get(id);
  if (!h) return;
  h.host.destroy();
  grid.removeWidget(h.item);
  hosts.delete(id);
}

function renderAll() {
  for (const id of [...hosts.keys()]) unmountWidget(id);
  widgets.forEach(mountWidget);
  $('#empty-state').hidden = widgets.length > 0;
}

// ------------------------------------------------------------------ data
/**
 * Loads the panels' data. While a request is pending the automatic refresh doesn't start
 * another (aborting it here would not stop it on the server, and they would pile up there);
 * force = the user changed something, so the pending answer is no longer wanted.
 */
async function fetchData(force = false) {
  if (!widgets.length || document.hidden) return;
  if (inflight && !force) return;
  inflight?.abort();
  const ctl = new AbortController();
  inflight = ctl;
  let timedOut = false;
  const giveUp = setTimeout(() => { timedOut = true; ctl.abort(); }, 90000);
  const dot = $('#live-dot');
  try {
    const r = SHARE
      ? await get(`${API}/data?range=${encodeURIComponent(range)}`, { signal: ctl.signal })
      : await post(`${API}/data`, { range }, { signal: ctl.signal });
    failures = 0;
    busyRetries = 0;
    shareStatus(null);
    for (const [id, h] of hosts) {
      const data = r.widgets[id] || {};
      const errs = Object.entries(data).flatMap(([k, v]) => (v && v.error ? [`${k}: ${v.error}`] : (v?.warnings || []).map((w) => `${k}: ${w}`)));
      h.badge.hidden = !errs.length;
      h.badge.title = errs.join('\n');
      h.host.update(data, widgetMeta(widgets.find((w) => w.id === id) || { id }));
    }
    dot.className = 'live-dot' + (REFRESH_MS[refresh] ? ' on' : '');
    $('#last-update').textContent = 'atualizado ' + new Date().toLocaleTimeString('pt-BR');
  } catch (e) {
    if (e.name === 'AbortError' && !timedOut) return;
    if (timedOut) e = new Error('O servidor não respondeu.');
    if (e.body?.code === 'busy' && busyRetries < 20) {
      // First load of this dashboard, being computed for someone else: ask again shortly.
      busyRetries += 1;
      $('#last-update').textContent = e.message;
      setTimeout(() => fetchData(), 3000);
      return;
    }
    failures += 1;
    dot.className = 'live-dot err';
    $('#last-update').textContent = '⚠ ' + e.message;
    if (SHARE && [403, 404, 410].includes(e.status)) shareStatus(e.message);
  } finally {
    clearTimeout(giveUp);
    if (inflight === ctl) inflight = null;
  }
}

/** Public link opened directly (no player around it): says why the data stopped (revoked, expired, IP). */
function shareStatus(msg) {
  const box = $('#share-status');
  if (!box || EMBED) return;
  box.hidden = !msg;
  box.textContent = msg || '';
}

/** Next refresh. After failures it waits longer (up to 2 min), to let the server recover. */
function schedule() {
  clearTimeout(timer);
  const ms = REFRESH_MS[refresh];
  if (!ms) return;
  const wait = Math.max(ms, Math.min(120000, ms * 2 ** Math.min(failures, 6)));
  timer = setTimeout(() => { fetchData(); schedule(); }, wait);
}

function setRange(r) {
  range = r;
  $$('#range-picker button').forEach((b) => b.classList.toggle('active', b.dataset.range === r));
  syncUrl();
  fetchData(true);
}

function syncUrl() {
  const p = new URLSearchParams(location.search);
  p.set('range', range);
  p.set('refresh', refresh);
  p.delete('edit');
  history.replaceState(null, '', `${location.pathname}?${p}`);
}

document.addEventListener('visibilitychange', () => { if (!document.hidden) fetchData(); });

// ------------------------------------------------------------------ editing
function setEditing(on) {
  editing = on;
  document.body.classList.toggle('editing', on);
  grid.setStatic(!on);
  $('#btn-edit').textContent = on ? '✕ Sair da edição' : '✎ Editar';
  $('#btn-add-widget').hidden = !on;
  $('#btn-save-layout').hidden = !on;
  $$('.og-panel-head[data-notitle]').forEach((h) => { h.hidden = !on; });
}

function currentLayout() {
  return grid.getGridItems().map((item) => {
    const n = item.gridstackNode;
    return { id: Number(item.getAttribute('gs-id')), grid: { x: n.x, y: n.y, w: n.w, h: n.h } };
  });
}

async function saveLayout(silent = false) {
  await put(`/api/dashboards/${dashboardId}`, {
    title: dash.title, description: dash.description, tags: dash.tags || [], settings: dash.settings, layout: currentLayout(),
  });
  for (const l of currentLayout()) {
    const w = widgets.find((x) => x.id === l.id);
    if (w) w.grid = l.grid;
  }
  if (!silent) toast('Layout salvo.', 'ok');
}

function nextFreeY() {
  return widgets.reduce((m, w) => Math.max(m, w.grid.y + w.grid.h), 0);
}

async function addWidget() {
  const tpl = await pickTemplate();
  if (!tpl) return;
  const draft = {
    title: tpl.id === 'blank' ? 'Novo painel' : tpl.name,
    grid: { x: 0, y: nextFreeY(), ...tpl.grid },
    metrics: tpl.metrics.map((m) => ({ ...m })),
    code: { ...tpl.code },
    options: { template: tpl.id, showTitle: true, transparent: false },
  };
  await openWidgetEditor({
    dashboard: dash, widget: draft, range,
    onSave: async (payload) => {
      if (editing) await saveLayout(true);
      const r = await post(`/api/dashboards/${dashboardId}/widgets`, payload);
      widgets.push(r.widget);
      mountWidget(r.widget);
      $('#empty-state').hidden = true;
      toast('Painel criado.', 'ok');
      fetchData(true);
    },
  });
}

async function editWidget(id) {
  const w = widgets.find((x) => x.id === id);
  if (!w) return;
  await openWidgetEditor({
    dashboard: dash, widget: w, range,
    onSave: async (payload) => {
      const layout = currentLayout().find((l) => l.id === id);
      const r = await put(`/api/widgets/${id}`, { ...payload, grid: layout ? layout.grid : w.grid });
      Object.assign(w, r.widget);
      const h = hosts.get(id);
      h.item.querySelector('.title').textContent = w.title;
      h.item.querySelector('.og-panel').classList.toggle('transparent', !!w.options.transparent);
      const head = h.item.querySelector('.og-panel-head');
      head.toggleAttribute('data-notitle', w.options.showTitle === false);
      head.hidden = w.options.showTitle === false && !editing;
      h.host.setCode(w.code, null, widgetMeta(w));
      toast('Painel salvo.', 'ok');
      fetchData(true);
    },
  });
}

async function duplicateWidget(id) {
  const w = widgets.find((x) => x.id === id);
  if (!w) return;
  try {
    const r = await post(`/api/dashboards/${dashboardId}/widgets`, {
      title: w.title + ' (cópia)', grid: { ...w.grid, y: nextFreeY() }, metrics: w.metrics, code: w.code, options: w.options,
    });
    widgets.push(r.widget);
    mountWidget(r.widget);
    fetchData(true);
  } catch (e) { toast(e.message, 'err'); }
}

async function deleteWidget(id) {
  const w = widgets.find((x) => x.id === id);
  if (!w || !(await confirmDialog(`Excluir o painel "${w.title}"?`, { okText: 'Excluir' }))) return;
  try {
    await del(`/api/widgets/${id}`);
    unmountWidget(id);
    widgets = widgets.filter((x) => x.id !== id);
    $('#empty-state').hidden = widgets.length > 0;
  } catch (e) { toast(e.message, 'err'); }
}

function openSettings() {
  const s = dash.settings;
  const m = modal({
    title: 'Configurações do dashboard',
    body: html`<form class="form">
      <label>Título <input name="title" value="${dash.title}" required maxlength="200"></label>
      <label>Descrição <textarea name="description" rows="2">${dash.description || ''}</textarea></label>
      <label>Tags <input name="tags" value="${(dash.tags || []).join(', ')}" maxlength="400" placeholder="Ex.: Rede, Firewall, NOC">
        <span class="hint">Separe por vírgula. Servem para filtrar a lista de dashboards.</span></label>
      <div class="form grid-2">
        <label>Intervalo padrão <select name="timeRange">${raw(['15m', '1h', '6h', '24h', '7d', '30d'].map((r) => `<option ${s.timeRange === r ? 'selected' : ''}>${r}</option>`).join(''))}</select></label>
        <label>Auto-refresh padrão <select name="refresh">${raw(['5s', '10s', '30s', '1m', '5m', 'off'].map((r) => `<option ${s.refresh === r ? 'selected' : ''}>${r}</option>`).join(''))}</select></label>
        <label>Altura da célula (px) <input type="number" name="cellHeight" min="20" max="200" value="${s.cellHeight || 60}"></label>
      </div>
      <hr style="border-color:var(--line)"><button type="button" class="btn danger" data-delete>Excluir dashboard</button></form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar</button>',
  });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-delete]').onclick = async () => {
    if (!(await confirmDialog(`Excluir definitivamente "${dash.title}" e todos os seus painéis?`, { okText: 'Excluir' }))) return;
    try { await del(`/api/dashboards/${dashboardId}`); location.href = '/dashboards'; } catch (e) { toast(e.message, 'err'); }
  };
  m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    const f = m.el.querySelector('form');
    if (!f.reportValidity()) return;
    const d = formData(f);
    dash.title = d.title;
    dash.description = d.description;
    dash.tags = d.tags.split(',').map((t) => t.trim()).filter(Boolean);
    dash.settings = { ...dash.settings, timeRange: d.timeRange, refresh: d.refresh, cellHeight: Number(d.cellHeight) };
    try {
      await saveLayout(true);
      $('#dash-title').textContent = dash.title;
      document.title = `${dash.title} · ${BRAND}`;
      grid.cellHeight(dash.settings.cellHeight);
      toast('Configurações salvas.', 'ok');
      m.close();
    } catch (e) { toast(e.message, 'err'); }
  });
}

// ------------------------------------------------------------------ kiosk / TV
// embed=1: shown inside the /tv player, which owns rotation, fullscreen and keys.
const EMBED = params.get('embed') === '1' && window.parent !== window;
const toTv = (msg) => window.parent.postMessage(msg, location.origin);
if (EMBED) document.body.classList.add('kiosk', 'embed');
let cursorTimer = null;
function enterKiosk(requestFs = true) {
  document.body.classList.add('kiosk');
  if (EMBED) document.body.classList.add('embed');
  else if (!SHARE) {
    const hint = $('#kiosk-hint');
    hint.hidden = false;
    hint.classList.remove('fade');
    setTimeout(() => hint.classList.add('fade'), 3000);
    if (requestFs && !document.fullscreenElement) document.documentElement.requestFullscreen?.().catch(() => {});
  }
  if (editing) setEditing(false);
  setTimeout(() => window.dispatchEvent(new Event('resize')), 300);
}
function exitKiosk() {
  if (EMBED) { toTv({ type: 'og:tv-key', key: 'Escape' }); return; }
  if (SHARE) return; // a public link has nowhere to go back to: it stays in TV mode
  document.body.classList.remove('kiosk');
  $('#kiosk-hint').hidden = true;
  if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
  const p = new URLSearchParams(location.search);
  if (p.has('kiosk')) {
    p.delete('kiosk');
    history.replaceState(null, '', `${location.pathname}?${p}`);
  }
  setTimeout(() => window.dispatchEvent(new Event('resize')), 300);
}
const TV_KEYS = ['Escape', 'F11', 'ArrowLeft', 'ArrowRight', ' '];
function toggleFullscreen() {
  if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
  else document.documentElement.requestFullscreen?.().catch(() => {});
}
if (SHARE && !EMBED) document.addEventListener('dblclick', toggleFullscreen);
function handleKey(key, ev) {
  if (EMBED) {
    if (TV_KEYS.includes(key)) { ev?.preventDefault(); toTv({ type: 'og:tv-key', key }); }
    return;
  }
  if (SHARE) {
    if (key === 'F11') { ev?.preventDefault(); toggleFullscreen(); }
    return;
  }
  if (key === 'F11') { ev?.preventDefault(); document.body.classList.contains('kiosk') ? exitKiosk() : enterKiosk(); }
  else if (key === 'Escape' && document.body.classList.contains('kiosk') && !document.querySelector('.modal-backdrop')) exitKiosk();
}
document.addEventListener('keydown', (e) => handleKey(e.key, e));
// Esc/F11 pressed while a panel (iframe) has focus.
window.addEventListener('og:panel-key', (e) => handleKey(e.detail));
// In fullscreen the browser consumes Esc itself (only "fullscreenchange" fires).
document.addEventListener('fullscreenchange', () => {
  if (!EMBED && !document.fullscreenElement && document.body.classList.contains('kiosk')) exitKiosk();
});
let lastActivity = 0;
function showCursor() {
  if (EMBED) {
    const now = Date.now();
    if (now - lastActivity > 300) { lastActivity = now; toTv({ type: 'og:tv-activity' }); }
  }
  if (!document.body.classList.contains('kiosk')) return;
  document.body.classList.add('show-cursor');
  clearTimeout(cursorTimer);
  cursorTimer = setTimeout(() => document.body.classList.remove('show-cursor'), 2500);
}
document.addEventListener('mousemove', showCursor);
window.addEventListener('og:panel-activity', showCursor);
// Clicks inside the TV player's frame: the player uses them to enter fullscreen.
if (EMBED) {
  const tvClick = () => toTv({ type: 'og:tv-click' });
  document.addEventListener('pointerdown', tvClick, true);
  window.addEventListener('og:panel-click', tvClick);
}

// Old links (/d/{uid}?kiosk=1&playlist=a,b,c&interval=N) open the TV Wall player.
if (!EMBED && !SHARE && params.get('playlist')) {
  const list = params.get('playlist').split(',').filter((x) => /^[0-9a-f-]{36}$/.test(x));
  if (list.length) location.replace(`/tv?d=${list.join(',')}&interval=${Number(params.get('interval')) || 60}`);
}

// ------------------------------------------------------------------ template updates
/** A newer version of the template this dashboard came from: the admin decides whether to apply it. */
function templateBanner() {
  const t = dash.template;
  $('.tpl-update')?.remove();
  if (!t || !t.update_available || EMBED) return;
  const bar = el(html`<div class="tpl-update"><span>📦 O modelo <b>${t.title}</b> tem uma versão nova (v${t.latest}; este dashboard está na v${t.version}).</span>
    <button class="btn primary sm" data-apply>Aplicar atualização</button><button class="btn ghost sm" data-dismiss>Manter como está</button></div>`);
  $('.dash-main').prepend(bar);
  bar.querySelector('[data-dismiss]').onclick = async () => {
    try { await post(`/api/dashboards/${dashboardId}/template-update`, { action: 'dismiss' }); bar.remove(); toast('Ok, este dashboard fica como está. Você será avisado de novas versões.', 'ok'); } catch (e) { toast(e.message, 'err'); }
  };
  bar.querySelector('[data-apply]').onclick = async () => {
    if (!(await confirmDialog(`Aplicar a versão ${t.latest} do modelo? Os painéis deste dashboard serão substituídos pelos do modelo (com os mesmos valores de variáveis e conexão usados na criação). Alterações feitas nos painéis deste dashboard serão perdidas; o título é mantido.`, { okText: 'Aplicar atualização', danger: false }))) return;
    try {
      const x = await post(`/api/dashboards/${dashboardId}/template-update`, { action: 'apply' });
      try { sessionStorage.setItem('og-import-warnings', JSON.stringify(x.warnings || [])); } catch { /* ignore */ }
      location.reload();
    } catch (e) { toast(e.message, 'err'); }
  };
}

// ------------------------------------------------------------------ boot
async function boot() {
  await loadGridStack();
  const r = await get(API);
  dash = r.dashboard;
  widgets = r.widgets;
  canEdit = r.can_edit;
  $('#dash-title').textContent = dash.title;
  $('#dash-tenant').textContent = dash.tenant_name;
  range = ['15m', '1h', '6h', '24h', '7d', '30d'].includes(params.get('range')) ? params.get('range') : dash.settings.timeRange;
  refresh = REFRESH_MS[params.get('refresh')] !== undefined ? params.get('refresh') : dash.settings.refresh;
  if (SHARE && !REFRESH_MS[refresh]) refresh = '30s'; // a TV never stops refreshing
  $$('#range-picker button').forEach((b) => b.classList.toggle('active', b.dataset.range === range));
  $('#refresh-picker').value = refresh;

  const GS = GridStackLib();
  grid = GS.init({
    column: 12, cellHeight: dash.settings.cellHeight || 60, margin: 0, float: false, animate: true,
    staticGrid: true, handle: '.og-panel-head', columnOpts: { breakpoints: [{ w: 768, c: 1 }] },
  }, gridEl);

  renderAll();
  $$('.edit-controls').forEach((x) => { x.hidden = !canEdit; });
  $$('.editor-only').forEach((x) => { x.hidden = !canEdit; });

  if (!SHARE) {
    $$('#range-picker button').forEach((b) => { b.onclick = () => setRange(b.dataset.range); });
    $('#refresh-picker').onchange = (e) => { refresh = e.target.value; syncUrl(); schedule(); $('#live-dot').className = 'live-dot' + (REFRESH_MS[refresh] ? ' on' : ''); };
    $('#btn-refresh').onclick = () => fetchData(true);
    $('#btn-kiosk').onclick = () => enterKiosk(true);
    $('#btn-kiosk-exit').onclick = exitKiosk;
  }
  if (canEdit && !SHARE) {
    $('#btn-edit').onclick = () => setEditing(!editing);
    $('#btn-add-widget').onclick = addWidget;
    $('#btn-add-first').onclick = () => { if (!editing) setEditing(true); addWidget(); };
    $('#btn-save-layout').onclick = (ev) => withLoading(ev.currentTarget, () => saveLayout().catch((e) => toast(e.message, 'err')));
    $('#btn-settings').onclick = openSettings;
    $('#btn-export').onclick = () => { location.href = `/api/dashboards/${dashboardId}/export`; };
    if (params.get('edit') === '1') setEditing(true);
    if (r.can_manage_templates) {
      $('#btn-save-tpl').hidden = false;
      $('#btn-save-tpl').onclick = () => openSaveAsTemplate(dash);
    }
    templateBanner();
  }

  syncUrl();
  try {
    const warns = JSON.parse(sessionStorage.getItem('og-import-warnings') || '[]');
    sessionStorage.removeItem('og-import-warnings');
    warns.slice(0, 6).forEach((w) => toast(w, 'warn', 10000));
  } catch { /* ignore */ }
  await fetchData();
  schedule();
  if (params.get('kiosk') === '1' || EMBED || SHARE) enterKiosk(false);
}

boot().catch((e) => {
  console.error(e);
  $('.dash-main').innerHTML = `<div class="alert error" style="margin:2rem">${esc(e.message)}</div>`;
  // On a TV (TV Wall or public link) nobody presses F5: try again by itself.
  if (EMBED || SHARE) setTimeout(() => location.reload(), 30000);
});
