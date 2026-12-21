// /dashboards — list, create, import, TV Wall playlists
import { get, post, put, del } from '../lib/api.js';
import { $, $$, esc, html, raw, modal, toast, formData, withLoading, fmtDate, confirmDialog } from '../lib/ui.js';
import { initShell } from '../lib/shell.js';

initShell();

let state = { dashboards: [], tenants: [], canEdit: false, playlists: [], canSavePlaylists: false, canMixPlaylists: false };
// Client users only see their own client: no client filter or client tags for them.
const multi = () => state.tenants.length > 1;
// Any user saves playlists of their own client's dashboards; mixed-client ones are Super Admin only.
const canManage = (p) => state.canSavePlaylists && (p.tenant_id !== null || state.canMixPlaylists);
const tag = (name, style = '') => (multi() ? html`<span class="tenant-tag" style="${style}">${name}</span>` : '');

// ------------------------------------------------------------------ list (search, grid/list, favorites, recents)
const PREFS_KEY = 'og-dash-list';
const prefs = (() => {
  try { return { view: 'grid', sort: 'name', ...JSON.parse(localStorage.getItem(PREFS_KEY) || '{}') }; } catch { return { view: 'grid', sort: 'name' }; }
})();
if (!['grid', 'list'].includes(prefs.view)) prefs.view = 'grid';
const savePrefs = () => { try { localStorage.setItem(PREFS_KEY, JSON.stringify(prefs)); } catch { /* private mode */ } };
const PAGE = { grid: 48, list: 100 };
const RECENT_MAX = 6;
let shown = PAGE[prefs.view];
const resetPaging = () => { shown = PAGE[prefs.view]; };

// Accent- and case-insensitive ("SÃO" finds "sao").
const norm = (s) => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
const cmpText = (a, b) => String(a).localeCompare(String(b), 'pt-BR', { sensitivity: 'base', numeric: true });
const SORTS = {
  name: (a, b) => cmpText(a.title, b.title) || cmpText(a.tenant_name, b.tenant_name),
  tenant: (a, b) => cmpText(a.tenant_name, b.tenant_name) || cmpText(a.title, b.title),
  updated: (a, b) => String(b.updated_at).localeCompare(String(a.updated_at)),
};

const filters = () => ({ tenant: $('#filter-tenant').value, tag: $('#filter-tag').value, q: norm($('#filter-text').value.trim()) });
const filtering = (f) => !!(f.tenant || f.tag || f.q);

function matches(d, f) {
  if (f.tenant && String(d.tenant_id) !== f.tenant) return false;
  if (f.tag && !d.tags.some((t) => norm(t) === norm(f.tag))) return false;
  if (!f.q) return true;
  const hay = norm(`${d.title} ${d.description || ''} ${d.tenant_name} ${d.tags.join(' ')}`);
  return f.q.split(/\s+/).every((w) => hay.includes(w));
}

const star = (d) => html`<button type="button" class="dash-star ${d.favorite ? 'on' : ''}" data-fav="${d.id}"
  title="${d.favorite ? 'Remover dos favoritos' : 'Adicionar aos favoritos'}" aria-pressed="${d.favorite ? 'true' : 'false'}">${d.favorite ? '★' : '☆'}</button>`;
const tagChips = (d) => d.tags.map((t) => html`<button type="button" class="dash-tag" data-tag="${t}" title="Filtrar pela tag ${t}">${t}</button>`).join('');

function cardsHtml(list) {
  return `<div class="dash-cards">${list.map((d) => html`<article class="dash-card">
      <div class="dash-card-top">${raw(tag(d.tenant_name))}${raw(star(d))}</div>
      <h3><a class="stretched" href="/d/${d.uid}">${d.title}</a></h3>
      ${raw(d.description ? html`<p class="muted small dash-desc">${d.description}</p>` : '')}
      ${raw(d.tags.length ? `<div class="dash-tags">${tagChips(d)}</div>` : '')}
      <div class="meta"><span>${d.widgets} painel(is)</span><span>${fmtDate(d.updated_at)}</span></div>
    </article>`).join('')}</div>`;
}

function tableHtml(list) {
  return `<div class="table-wrap"><table class="table dash-table">
    <thead><tr><th class="col-star"></th><th>Nome</th>${multi() ? '<th class="col-tenant">Cliente</th>' : ''}<th class="col-tags">Tags</th><th class="right col-num">Painéis</th><th class="right col-date">Alterado</th></tr></thead>
    <tbody>${list.map((d) => html`<tr data-href="/d/${d.uid}">
      <td class="col-star">${raw(star(d))}</td>
      <td class="col-name"><a href="/d/${d.uid}">${d.title}</a>${raw(d.description ? html`<span class="muted small">${d.description}</span>` : '')}</td>
      ${raw(multi() ? html`<td class="nowrap">${d.tenant_name}</td>` : '')}
      <td><div class="dash-tags">${raw(tagChips(d))}</div></td>
      <td class="right">${d.widgets}</td>
      <td class="right nowrap muted small">${fmtDate(d.updated_at)}</td>
    </tr>`).join('')}</tbody></table></div>`;
}

const listHtml = (list) => (prefs.view === 'list' ? tableHtml(list) : cardsHtml(list));

const recentsHtml = (list) => `<div class="dash-recents">${list.map((d) => html`<a class="dash-recent" href="/d/${d.uid}" title="Aberto em ${fmtDate(d.last_viewed_at)}">
    <b>${d.title}</b>${raw(multi() ? html`<span class="muted small">${d.tenant_name}</span>` : '')}</a>`).join('')}</div>`;

const section = (title, count, body) => `<section class="dash-section">
  <h2 class="pl-heading">${esc(title)}${count !== null ? ` <span class="dash-count">${count}</span>` : ''}</h2>${body}</section>`;

function render() {
  const f = filters();
  const box = $('#dash-sections');
  $$('#view-mode [data-view]').forEach((b) => b.classList.toggle('active', b.dataset.view === prefs.view));
  if (!state.dashboards.length) {
    box.innerHTML = `<div class="empty">Nenhum dashboard ainda.${state.canEdit ? ' Crie o primeiro com “+ Novo dashboard”.' : ''}</div>`;
    return;
  }
  const all = state.dashboards.filter((d) => matches(d, f)).sort(SORTS[prefs.sort] || SORTS.name);
  let out = '';
  // Favorites and recents sit on top only while browsing; a search shows just the results.
  if (!filtering(f)) {
    const favs = all.filter((d) => d.favorite);
    const recents = state.dashboards.filter((d) => d.last_viewed_at)
      .sort((a, b) => String(b.last_viewed_at).localeCompare(String(a.last_viewed_at))).slice(0, RECENT_MAX);
    if (favs.length) out += section('★ Favoritos', favs.length, listHtml(favs));
    if (recents.length) out += section('Abertos recentemente', null, recentsHtml(recents));
  }
  const page = all.slice(0, shown);
  const more = all.length - page.length;
  const body = all.length ? listHtml(page)
    : '<div class="empty">Nenhum dashboard corresponde à busca. <button type="button" class="btn ghost sm" data-clear>Limpar filtros</button></div>';
  out += section(filtering(f) ? 'Resultados' : 'Todos os dashboards', all.length, body);
  if (more > 0) out += `<div class="dash-more"><button type="button" class="btn ghost" data-more>Mostrar mais ${Math.min(more, PAGE[prefs.view])} (${more} restantes)</button></div>`;
  box.innerHTML = out;
}

function fillTagFilter() {
  const sel = $('#filter-tag');
  const cur = sel.value;
  const tags = [...new Map(state.dashboards.flatMap((d) => d.tags).map((t) => [norm(t), t])).values()].sort(cmpText);
  sel.innerHTML = '<option value="">Todas as tags</option>' + tags.map((t) => html`<option value="${t}">${t}</option>`).join('');
  sel.value = tags.includes(cur) ? cur : '';
  sel.hidden = !tags.length;
}

async function toggleFavorite(id) {
  const d = state.dashboards.find((x) => x.id === id);
  if (!d) return;
  d.favorite = !d.favorite;
  render();
  try {
    await put(`/api/dashboards/${id}/favorite`, { favorite: d.favorite });
  } catch (e) {
    d.favorite = !d.favorite;
    render();
    toast(e.message, 'err');
  }
}

$('#dash-sections').addEventListener('click', (e) => {
  const fav = e.target.closest('[data-fav]');
  if (fav) { e.preventDefault(); toggleFavorite(Number(fav.dataset.fav)); return; }
  const tg = e.target.closest('[data-tag]');
  if (tg) {
    e.preventDefault();
    $('#filter-tag').value = tg.dataset.tag;
    resetPaging();
    render();
    window.scrollTo({ top: 0, behavior: 'smooth' });
    return;
  }
  if (e.target.closest('[data-more]')) { shown += PAGE[prefs.view]; render(); return; }
  if (e.target.closest('[data-clear]')) {
    ['#filter-text', '#filter-tenant', '#filter-tag'].forEach((sel) => { $(sel).value = ''; });
    resetPaging();
    render();
    return;
  }
  // List mode: the whole row opens the dashboard (the title stays a real link for ctrl/middle click).
  const tr = e.target.closest('tr[data-href]');
  if (tr && !e.target.closest('a, button')) location.href = tr.dataset.href;
});

// ------------------------------------------------------------------ saved playlists
const fmtSecs = (s) => (s % 60 === 0 ? `${s / 60} min` : `${s} s`);
const tvLink = (p) => `${location.origin}/tv?playlist=${p.uid}`;

function renderPlaylists() {
  const box = $('#playlists');
  const pls = state.playlists;
  box.hidden = !pls.length;
  if (!pls.length) return;
  $('#pl-list').innerHTML = pls.map((p) => html`<div class="pl-row" data-id="${p.id}">
      <button class="btn primary sm" data-play title="Abrir no TV Wall">▶</button>
      <div class="pl-info">
        <b>${p.name}</b>
        <span class="muted small">${p.items.length} dashboard(s) · ${fmtSecs(p.default_interval)} cada${multi() ? ` · ${p.tenant_name || 'Vários clientes'}` : ''}${p.personal ? ' · só você vê' : ''}</span>
      </div>
      <div class="pl-actions">
        <button class="btn ghost sm" data-copy title="Copiar o link para abrir direto na TV">🔗 Link da TV</button>
        ${raw(canManage(p) ? html`<button class="btn ghost sm" data-edit>✎ Editar</button><button class="btn ghost sm danger-text" data-del title="Excluir">🗑</button>` : '')}
      </div>
    </div>`).join('');
  $$('.pl-row', box).forEach((row) => {
    const p = pls.find((x) => x.id === Number(row.dataset.id));
    row.querySelector('[data-play]').onclick = () => { location.href = `/tv?playlist=${p.uid}`; };
    row.querySelector('[data-copy]').onclick = async () => {
      try { await navigator.clipboard.writeText(tvLink(p)); toast('Link copiado. Abra-o no navegador da TV.', 'ok'); } catch { prompt('Link da TV:', tvLink(p)); }
    };
    row.querySelector('[data-edit]')?.addEventListener('click', () => openBuilder(p));
    row.querySelector('[data-del]')?.addEventListener('click', async () => {
      if (!(await confirmDialog(`Excluir a playlist “${p.name}”?`, { okText: 'Excluir' }))) return;
      try { await del(`/api/playlists/${p.id}`); toast('Playlist excluída.', 'ok'); await loadPlaylists(); } catch (e) { toast(e.message, 'err'); }
    });
  });
}

async function loadPlaylists() {
  const r = await get('/api/playlists');
  state.playlists = r.playlists;
  state.canSavePlaylists = r.can_save;
  state.canMixPlaylists = r.can_mix;
  renderPlaylists();
}

// ------------------------------------------------------------------ playlist builder
const INTERVALS = [15, 30, 60, 120, 300, 600];
const intervalOptions = (sel, withDefault) => (withDefault ? `<option value="">Padrão</option>` : '')
  + [...new Set([...INTERVALS, ...(sel ? [Number(sel)] : [])])].sort((a, b) => a - b)
    .map((s) => `<option value="${s}" ${Number(sel) === s ? 'selected' : ''}>${fmtSecs(s)}</option>`).join('');

function openBuilder(existing = null) {
  const byUid = Object.fromEntries(state.dashboards.map((d) => [d.uid, d]));
  let items = existing ? existing.items.filter((it) => byUid[it.dashboard_uid]).map((it) => ({ uid: it.dashboard_uid, interval: it.interval })) : [];
  const m = modal({
    title: existing ? `Editar playlist · ${existing.name}` : 'Playlist TV Wall',
    wide: true,
    body: `<div class="plb">
      <section class="plb-col">
        <div class="plb-head"><b>Dashboards disponíveis</b></div>
        <div class="row gap">
          <select class="sm" data-f-tenant ${multi() ? '' : 'hidden'}><option value="">Todos os clientes</option>${state.tenants.map((t) => `<option value="${t.id}">${esc(t.name)}</option>`).join('')}</select>
          <input class="sm" type="search" placeholder="Buscar…" data-f-text style="flex:1">
        </div>
        <div class="plb-avail" data-avail></div>
      </section>
      <section class="plb-col">
        <div class="plb-head"><b>Ordem de exibição</b> <span class="muted small" data-count></span></div>
        <ol class="plb-sel" data-sel></ol>
        <form class="form plb-form" data-form>
          <div class="row gap wrap">
            <label style="flex:2">Nome da playlist <input name="name" maxlength="150" placeholder="Ex.: NOC — Telão principal" value="${esc(existing?.name || '')}"></label>
            <label style="flex:1">Tempo padrão por dashboard <select name="default_interval">${intervalOptions(existing?.default_interval || 60, false)}</select></label>
          </div>
        </form>
      </section>
    </div>`,
    footer: `<span class="muted small plb-tip">Arraste para reordenar. A playlist recomeça do primeiro ao terminar.</span>
      <button class="btn ghost" data-x>Cancelar</button>
      ${state.canSavePlaylists ? `<button class="btn ghost" data-save>💾 Salvar playlist</button>` : ''}
      <button class="btn primary" data-go>▶ Iniciar agora</button>`,
  });
  const $m = (s) => m.el.querySelector(s);
  const f = $m('[data-form]');

  const renderAvail = () => {
    const t = $m('[data-f-tenant]').value;
    const q = $m('[data-f-text]').value.trim().toLowerCase();
    const inList = new Set(items.map((it) => it.uid));
    const list = state.dashboards.filter((d) => (!t || String(d.tenant_id) === t) && (!q || `${d.title} ${d.tenant_name}`.toLowerCase().includes(q)));
    $m('[data-avail]').innerHTML = list.length ? list.map((d) => html`<button type="button" class="plb-item ${inList.has(d.uid) ? 'added' : ''}" data-add="${d.uid}">
        <span class="plb-title">${d.title}</span>${raw(tag(d.tenant_name))}
        <span class="plb-plus">${inList.has(d.uid) ? '✓' : '+'}</span></button>`).join('')
      : '<p class="muted small">Nenhum dashboard.</p>';
    $$('[data-add]', $m('[data-avail]')).forEach((b) => { b.onclick = () => { items.push({ uid: b.dataset.add, interval: null }); renderAll(); }; });
  };

  let dragFrom = -1;
  const renderSel = () => {
    const ol = $m('[data-sel]');
    $m('[data-count]').textContent = items.length ? `(${items.length})` : '';
    if (!items.length) {
      ol.innerHTML = '<li class="plb-empty">Clique nos dashboards à esquerda para adicioná-los.</li>';
      return;
    }
    ol.innerHTML = items.map((it, i) => {
      const d = byUid[it.uid];
      return html`<li class="plb-row" draggable="true" data-i="${i}">
        <span class="plb-grip" title="Arraste para reordenar">⋮⋮</span>
        <span class="plb-num">${i + 1}</span>
        <span class="plb-name"><b>${d.title}</b>${raw(multi() ? html`<span class="muted small">${d.tenant_name}</span>` : '')}</span>
        <select class="sm" data-iv title="Tempo na tela">${raw(intervalOptions(it.interval, true))}</select>
        <button type="button" class="icon-btn" data-up title="Subir" ${i === 0 ? 'disabled' : ''}>↑</button>
        <button type="button" class="icon-btn" data-down title="Descer" ${i === items.length - 1 ? 'disabled' : ''}>↓</button>
        <button type="button" class="icon-btn" data-rm title="Remover">✕</button>
      </li>`;
    }).join('');
    $$('.plb-row', ol).forEach((li) => {
      const i = Number(li.dataset.i);
      const move = (to) => { const [x] = items.splice(i, 1); items.splice(to, 0, x); renderAll(); };
      li.querySelector('[data-up]').onclick = () => move(i - 1);
      li.querySelector('[data-down]').onclick = () => move(i + 1);
      li.querySelector('[data-rm]').onclick = () => { items.splice(i, 1); renderAll(); };
      li.querySelector('[data-iv]').onchange = (e) => { items[i].interval = e.target.value ? Number(e.target.value) : null; };
      li.addEventListener('dragstart', (e) => { dragFrom = i; li.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', String(i)); });
      li.addEventListener('dragend', () => li.classList.remove('dragging'));
      li.addEventListener('dragover', (e) => { e.preventDefault(); li.classList.add('over'); });
      li.addEventListener('dragleave', () => li.classList.remove('over'));
      li.addEventListener('drop', (e) => { e.preventDefault(); li.classList.remove('over'); if (dragFrom >= 0 && dragFrom !== i) { const [x] = items.splice(dragFrom, 1); items.splice(i, 0, x); dragFrom = -1; renderAll(); } });
    });
  };
  const renderAll = () => { renderAvail(); renderSel(); };
  $m('[data-f-tenant]').onchange = renderAvail;
  $m('[data-f-text]').oninput = renderAvail;
  renderAll();

  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-go]').onclick = () => {
    if (!items.length) return toast('Adicione ao menos um dashboard.', 'warn');
    const fd = formData(f);
    const sameAsSaved = existing && JSON.stringify(existing.items.map((x) => [x.dashboard_uid, x.interval ?? null])) === JSON.stringify(items.map((x) => [x.uid, x.interval]))
      && Number(fd.default_interval) === existing.default_interval;
    if (sameAsSaved) { location.href = `/tv?playlist=${existing.uid}`; return; }
    if (items.some((x) => x.interval)) {
      toast('Tempos individuais só valem em playlists salvas; iniciando com o tempo padrão.', 'warn', 4000);
    }
    location.href = `/tv?d=${items.map((x) => x.uid).join(',')}&interval=${fd.default_interval}`;
  };
  m.el.querySelector('[data-save]')?.addEventListener('click', (ev) => withLoading(ev.currentTarget, async () => {
    const fd = formData(f);
    if (!fd.name.trim()) { f.name.focus(); return toast('Dê um nome à playlist para salvá-la.', 'warn'); }
    if (!items.length) return toast('Adicione ao menos um dashboard.', 'warn');
    const body = { name: fd.name.trim(), default_interval: Number(fd.default_interval), items: items.map((x) => ({ dashboard_uid: x.uid, interval: x.interval })) };
    try {
      if (existing) await put(`/api/playlists/${existing.id}`, body); else await post('/api/playlists', body);
      toast('Playlist salva.', 'ok');
      m.close();
      await loadPlaylists();
    } catch (e) { toast(e.message, 'err'); }
  }));
}

async function load() {
  const [d, t] = await Promise.all([get('/api/dashboards'), get('/api/tenants')]);
  state = { ...state, dashboards: d.dashboards, tenants: t.tenants, canEdit: d.can_edit };
  const sel = $('#filter-tenant');
  sel.hidden = !multi();
  sel.innerHTML = '<option value="">Todos os clientes</option>' + state.tenants.map((x) => `<option value="${x.id}">${esc(x.name)}</option>`).join('');
  $$('.editor-only').forEach((b) => { b.hidden = !state.canEdit; });
  $('#btn-playlist').disabled = !state.dashboards.length;
  fillTagFilter();
  render();
  loadPlaylists().catch((e) => toast(e.message, 'err'));
}

$('#sort').value = SORTS[prefs.sort] ? prefs.sort : 'name';
['#filter-tenant', '#filter-tag'].forEach((sel) => $(sel).addEventListener('change', () => { resetPaging(); render(); }));
$('#filter-text').addEventListener('input', () => { resetPaging(); render(); });
$('#sort').addEventListener('change', (e) => { prefs.sort = e.target.value; savePrefs(); render(); });
$$('#view-mode [data-view]').forEach((b) => b.addEventListener('click', () => {
  prefs.view = b.dataset.view;
  savePrefs();
  resetPaging();
  render();
}));
// "/" jumps to the search box, Esc clears it.
document.addEventListener('keydown', (e) => {
  if (e.key !== '/' || e.target.closest('input, textarea, select, [contenteditable]') || document.querySelector('.modal-backdrop')) return;
  e.preventDefault();
  $('#filter-text').focus();
});
$('#filter-text').addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && e.target.value) { e.target.value = ''; resetPaging(); render(); }
});
$('#btn-playlist').addEventListener('click', () => openBuilder());

// ------------------------------------------------------------------ helpers (templates / Grafana import)
let templatesCache = null;
async function loadTemplates() {
  if (!templatesCache) templatesCache = await get('/api/dashboard-templates');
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
      ${raw(list ? `list="${list}"` : '')} placeholder="${v.kind === 'text' && !list ? 'valor' : 'nome exato ou /regex/'}" autocomplete="off"></label>`;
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
  let canManage = false;
  try { ({ templates, can_manage: canManage } = await loadTemplates()); } catch (e) { toast(e.message, 'err'); }
  const m = modal({
    title: 'Novo dashboard',
    wide: false,
    body: html`<form class="form">
      <div class="tpl-pick-head"><span class="muted small">Escolha um modelo</span>${raw(canManage ? '<a class="small" href="/admin#templates">Gerenciar modelos ↗</a>' : '')}</div>
      <div class="tpl-grid tpl-pick">
        <button type="button" class="tpl-card active" data-tpl=""><span class="ico">＋</span><b>Em branco</b><small>Comece do zero e adicione painéis.</small></button>
        ${raw(templates.map((t) => html`<button type="button" class="tpl-card" data-tpl="${t.id}"><span class="ico">${t.icon}</span><b>${t.title}</b><small>${t.description}</small></button>`).join(''))}
      </div>
      <label>Cliente <select name="tenant_id" required>${raw(state.tenants.map((t) => `<option value="${t.id}">${esc(t.name)}</option>`).join(''))}</select></label>
      <label>Título <input name="title" required maxlength="200" placeholder="NOC — Core Network"></label>
      <label class="blank-only">Descrição <textarea name="description" rows="2"></textarea></label>
      <div class="tpl-only" hidden>
        <p class="hint" style="margin-top:-.4rem">No título, <code>{cliente}</code> e as variáveis abaixo (ex.: <code>{host_group}</code>) são preenchidos automaticamente.</p>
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
      const t = templates.find((x) => String(x.id) === chosen);
      $('.tpl-only', f).hidden = !t;
      $('.blank-only', f).hidden = !!t;
      if (t) {
        if (!f.title.value || templates.some((x) => x.title === f.title.value)) f.title.value = t.title;
        // Grafana variables keep only "all" (/.*/): their stored value belongs to the client the dashboard was built for.
        $('.tpl-vars', f).innerHTML = variableInputs(t.variables.map((v) => ({ ...v, value: v.kind === 'text' || v.value === '/.*/' ? v.value : '' })));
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

load().catch((e) => { $('#dash-sections').innerHTML = `<div class="alert error">${esc(e.message)}</div>`; });
