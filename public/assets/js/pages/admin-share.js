// Admin → "Links públicos": links sem senha que abrem dashboards (ou uma playlist do
// TV Wall) em modo TV, só leitura. Para as TVs do NOC e para clientes.
import { get, post, put, del } from '../lib/api.js';
import { $, $$, html, raw, modal, toast, confirmDialog, withLoading, fmtDate } from '../lib/ui.js';

const STATE = {
  active: '<span class="pill ok">Ativo</span>',
  revoked: '<span class="pill err">Revogado</span>',
  expired: '<span class="pill warn">Expirado</span>',
};

const fullUrl = (path) => (path ? location.origin + path : '');

/** ISO date → value of <input type="datetime-local"> in the browser's time zone. */
function localInput(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (isNaN(d)) return '';
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
}

async function copy(text) {
  try {
    await navigator.clipboard.writeText(text);
    toast('Link copiado.', 'ok');
  } catch {
    window.prompt('Copie o link:', text); // HTTP sem TLS: a área de transferência não está disponível
  }
}

function showUrl(title, path, note) {
  const url = fullUrl(path);
  const m = modal({
    title,
    body: html`<p class="muted">${note}</p>
      <div class="input-group"><input class="mono" readonly value="${url}" data-url><button class="btn primary" data-copy>Copiar</button></div>
      <p class="hint">Quem tiver este link vê só estas telas, sem login e somente leitura. Trate-o como uma senha.</p>`,
    footer: html`<a class="btn ghost" href="${url}" target="_blank" rel="noopener">Abrir ↗</a><button class="btn primary" data-x>Fechar</button>`,
  });
  m.el.querySelector('[data-copy]').onclick = () => copy(url);
  m.el.querySelector('[data-x]').onclick = m.close;
  setTimeout(() => m.el.querySelector('[data-url]').select(), 50);
}

export async function renderShareLinks(body, me) {
  const data = await get('/api/share-links');
  const { links, tenants, dashboards, playlists } = data;
  const isSuper = me.role === 'super_admin';
  let editing = null; // link being edited (null = new)
  let selected = []; // [{uid, interval}] in display order

  if (!tenants.length) {
    body.innerHTML = '<div class="alert">Nenhum cliente disponível para links públicos.</div>';
    return;
  }

  body.innerHTML = html`
    <div class="card share-form-card">
      <div class="card-head"><h3 id="sl-form-title">🔗 Novo link sem senha</h3></div>
      <p class="muted small">Abre os dashboards escolhidos em tela cheia, sem login e sem logout por inatividade, para as TVs do NOC e para clientes.
        Quem tem o link vê só aquelas telas, apenas para leitura. Os dados do Zabbix continuam passando pelo servidor.</p>
      <form class="form grid-2" id="sl-form" autocomplete="off">
        <label>Nome <input name="name" required maxlength="150" placeholder="Ex.: TV do NOC · Tela 5"></label>
        <label>Cliente <select name="tenant_id" required>${raw(tenants.map((t) => html`<option value="${t.id}">${t.name}${t.is_active ? '' : ' (inativo)'}</option>`).join(''))}</select></label>
        <div class="span-2">
          <span class="label-text">Telas</span>
          <div class="row gap wrap sl-kind">
            <label class="inline"><input type="radio" name="kind" value="dashboards" checked> Dashboards escolhidos</label>
            <label class="inline"><input type="radio" name="kind" value="playlist"> Uma playlist do TV Wall</label>
          </div>
          <div id="sl-dash-box">
            <input type="search" class="sm" id="sl-dash-filter" placeholder="Filtrar dashboards…" style="max-width:320px;margin:.4rem 0">
            <div class="sl-dash-list" id="sl-dash-list"></div>
            <p class="hint">Com mais de um dashboard, o link alterna entre eles, cada um pelo seu tempo na tela (10 a 3600 s). A ordem é a ordem em que foram marcados.</p>
          </div>
          <div id="sl-pl-box" hidden>
            <select name="playlist_id" id="sl-playlist"></select>
            <p class="hint">O link acompanha a playlist: mudanças nela aparecem na TV em até um minuto. Só entram dashboards deste cliente.</p>
          </div>
        </div>
        <label>Validade
          <div class="row gap"><label class="inline"><input type="checkbox" id="sl-noexp" checked> Sem validade</label>
          <input type="datetime-local" name="expires_at" id="sl-exp" disabled></div>
          <span class="hint">Sem validade: funciona até alguém revogar.</span></label>
        <label>IPs ou redes permitidos (opcional)
          <textarea name="allowed_ips" rows="2" class="mono" placeholder="Ex.: 10.20.0.0/24, 10.20.0.27"></textarea>
          <span class="hint">Vazio: abre de qualquer lugar. Preenchido: só destes IPs/redes.</span></label>
        <div class="span-2 row gap" style="justify-content:flex-end">
          <button type="button" class="btn ghost" id="sl-cancel" hidden>Cancelar edição</button>
          <button type="button" class="btn primary" id="sl-save">＋ Criar link</button>
        </div>
      </form>
    </div>
    <div class="card" style="margin-top:1.2rem">
      <h3>Links criados</h3>
      <div class="table-wrap"><table class="table sl-table">
        <thead><tr><th>Nome</th><th>Telas</th><th>Validade</th><th>IPs permitidos</th><th>Último acesso</th><th>Estado</th><th></th></tr></thead>
        <tbody>${links.length ? raw(links.map(linkRow).join('')) : raw('<tr><td colspan="7" class="muted center">Nenhum link criado.</td></tr>')}</tbody>
      </table></div>
      ${raw(isSuper ? '<p class="hint">Para deixar os Client Admins de um cliente criarem links dos próprios dashboards, edite o cliente em Organização → Clientes.</p>' : '')}
    </div>`;

  const f = $('#sl-form');
  const tenantSel = f.tenant_id;
  const nameInput = f.querySelector('[name=name]');

  function linkRow(l) {
    const short = l.url ? l.url.slice(0, 16) + '…' : '(regenere o link)';
    const screens = l.screens.length
      ? l.screens.map((s) => html`<div>${s.title}${raw(l.screens.length > 1 ? html` <span class="muted small">· ${s.interval}s</span>` : '')}</div>`).join('')
      : '<span class="pill warn">sem telas</span>';
    return html`<tr>
      <td><b>${l.name}</b>${raw(tenants.length > 1 ? html` <span class="tenant-tag">${l.tenant_name}</span>` : '')}
        <div class="mono small muted">${short} · por ${l.created_by || '—'} em ${fmtDate(l.created_at)}</div></td>
      <td class="small">${raw(l.kind === 'playlist' ? '<span class="muted small">▶ playlist</span>' : '')}${raw(screens)}</td>
      <td class="small">${l.expires_at ? fmtDate(l.expires_at) : 'Sem validade'}</td>
      <td class="mono small">${l.allowed_ips.length ? l.allowed_ips.join(', ') : raw('<span class="muted">Qualquer</span>')}</td>
      <td class="small">${fmtDate(l.last_access_at)}<div class="mono small muted">${l.last_access_ip || ''}${l.access_count ? ` · ${l.access_count} acesso(s)` : ''}</div></td>
      <td>${raw(STATE[l.state])}</td>
      <td class="actions-cell nowrap">
        ${raw(l.url ? html`<button class="btn ghost sm" data-copy="${l.id}" title="Copiar link">⧉</button> <a class="btn ghost sm" href="${l.url}" target="_blank" rel="noopener" title="Abrir">↗</a>` : '')}
        <button class="btn ghost sm" data-edit="${l.id}" title="Editar">✎</button>
        <button class="btn ghost sm" data-regen="${l.id}" title="Regenerar (o link atual para de funcionar)">⟳</button>
        <button class="btn ghost sm" data-revoke="${l.id}" title="${l.state === 'revoked' ? 'Reativar' : 'Revogar'}">${l.state === 'revoked' ? '↺' : '⊘'}</button>
        <button class="btn danger sm" data-del="${l.id}" title="Excluir">🗑</button></td>
    </tr>`;
  }

  // ---------------------------------------------------------------- form
  function tenantDashboards() {
    return dashboards.filter((d) => d.tenant_id === Number(tenantSel.value));
  }

  function renderDashList() {
    const q = $('#sl-dash-filter').value.trim().toLowerCase();
    const list = tenantDashboards();
    const byUid = Object.fromEntries(list.map((d) => [d.uid, d]));
    selected = selected.filter((s) => byUid[s.uid]);
    const order = [...selected.map((s) => byUid[s.uid]), ...list.filter((d) => !selected.some((s) => s.uid === d.uid))];
    $('#sl-dash-list').innerHTML = order.length ? order.map((d) => {
      const pos = selected.findIndex((s) => s.uid === d.uid);
      const sel = pos >= 0 ? selected[pos] : null;
      const hide = q && !d.title.toLowerCase().includes(q) && !sel;
      return html`<div class="sl-dash ${sel ? 'on' : ''}" ${raw(hide ? 'hidden' : '')}>
        <label class="inline"><input type="checkbox" data-uid="${d.uid}" ${raw(sel ? 'checked' : '')}>
          ${raw(sel ? html`<span class="sl-pos">${pos + 1}</span>` : '')}${d.title}</label>
        <span class="row gap"><input type="number" min="10" max="3600" class="sm" data-iv="${d.uid}" value="${sel?.interval || 60}" ${raw(sel ? '' : 'disabled')}><span class="muted small">s na tela</span></span>
      </div>`;
    }).join('') : '<p class="muted">Este cliente ainda não tem dashboards.</p>';
    $$('#sl-dash-list [data-uid]').forEach((c) => {
      c.onchange = () => {
        if (c.checked) selected.push({ uid: c.dataset.uid, interval: 60 });
        else selected = selected.filter((s) => s.uid !== c.dataset.uid);
        renderDashList();
      };
    });
    $$('#sl-dash-list [data-iv]').forEach((i) => {
      i.oninput = () => { const s = selected.find((x) => x.uid === i.dataset.iv); if (s) s.interval = Number(i.value) || 60; };
    });
  }

  function renderPlaylists(value = null) {
    const list = playlists.filter((p) => p.tenant_id === Number(tenantSel.value));
    $('#sl-playlist').innerHTML = list.length
      ? list.map((p) => html`<option value="${p.id}" ${raw(Number(value) === p.id ? 'selected' : '')}>${p.name} (${p.items} dashboard${p.items === 1 ? '' : 's'})</option>`).join('')
      : '<option value="">Nenhuma playlist deste cliente que você possa usar</option>';
  }

  function syncKind() {
    const pl = f.querySelector('[name=kind]:checked').value === 'playlist';
    $('#sl-dash-box').hidden = pl;
    $('#sl-pl-box').hidden = !pl;
  }

  function fill(l) {
    editing = l;
    nameInput.value = l?.name || '';
    tenantSel.value = String(l?.tenant_id || tenants[0].id);
    f.querySelector(`[name=kind][value=${l?.kind === 'playlist' ? 'playlist' : 'dashboards'}]`).checked = true;
    selected = l && l.kind === 'dashboards' ? l.items.map((it) => ({ uid: it.dashboard_uid, interval: it.interval || l.default_interval })) : [];
    $('#sl-noexp').checked = !l?.expires_at;
    $('#sl-exp').disabled = !l?.expires_at;
    $('#sl-exp').value = localInput(l?.expires_at);
    f.allowed_ips.value = (l?.allowed_ips || []).join(', ');
    $('#sl-form-title').textContent = l ? `✎ Editar link: ${l.name}` : '🔗 Novo link sem senha';
    $('#sl-save').textContent = l ? 'Salvar alterações' : '＋ Criar link';
    $('#sl-cancel').hidden = !l;
    renderDashList();
    renderPlaylists(l?.playlist_id);
    syncKind();
  }

  tenantSel.onchange = () => { selected = []; renderDashList(); renderPlaylists(); };
  $$('[name=kind]', f).forEach((r) => { r.onchange = syncKind; });
  $('#sl-dash-filter').oninput = renderDashList;
  $('#sl-noexp').onchange = (e) => { $('#sl-exp').disabled = e.target.checked; if (!e.target.checked) $('#sl-exp').focus(); };
  $('#sl-cancel').onclick = () => fill(null);
  $('#sl-save').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    const kind = f.querySelector('[name=kind]:checked').value;
    let expires = null;
    if (!$('#sl-noexp').checked) {
      if (!$('#sl-exp').value) { toast('Informe a data de validade ou marque "Sem validade".', 'err'); return; }
      expires = new Date($('#sl-exp').value).toISOString();
    }
    const payload = {
      name: nameInput.value, tenant_id: Number(tenantSel.value), kind,
      items: selected.map((s) => ({ dashboard_uid: s.uid, interval: Math.max(10, Math.min(3600, Number(s.interval) || 60)) })),
      playlist_id: kind === 'playlist' ? Number(f.playlist_id.value) || null : null,
      expires_at: expires, allowed_ips: f.allowed_ips.value,
    };
    try {
      if (editing) {
        await put(`/api/share-links/${editing.id}`, payload);
        toast('Link salvo. As TVs abertas recebem a mudança em até um minuto.', 'ok');
        renderShareLinks(body, me);
      } else {
        const r = await post('/api/share-links', payload);
        await renderShareLinks(body, me);
        showUrl('Link criado', r.url, 'Cole este endereço no navegador da TV. Ele abre em modo TV e começa sozinho.');
      }
    } catch (e) { toast(e.message, 'err'); }
  });

  // ---------------------------------------------------------------- table actions
  const byId = (id) => links.find((l) => String(l.id) === String(id));
  $$('[data-copy]', body).forEach((b) => { b.onclick = () => copy(fullUrl(byId(b.dataset.copy).url)); });
  $$('[data-edit]', body).forEach((b) => {
    b.onclick = () => { fill(byId(b.dataset.edit)); body.querySelector('.share-form-card').scrollIntoView({ behavior: 'smooth' }); };
  });
  $$('[data-regen]', body).forEach((b) => {
    b.onclick = async () => {
      const l = byId(b.dataset.regen);
      if (!(await confirmDialog(`Gerar um endereço novo para "${l.name}"? O endereço atual para de funcionar na hora e as TVs que o usam precisam receber o novo.`, { okText: 'Regenerar' }))) return;
      try {
        const r = await post(`/api/share-links/${l.id}/regenerate`);
        await renderShareLinks(body, me);
        showUrl('Endereço novo', r.url, 'O endereço anterior não abre mais. Atualize as TVs com este.');
      } catch (e) { toast(e.message, 'err'); }
    };
  });
  $$('[data-revoke]', body).forEach((b) => {
    b.onclick = async () => {
      const l = byId(b.dataset.revoke);
      const revoke = l.state !== 'revoked';
      if (revoke && !(await confirmDialog(`Revogar "${l.name}"? As TVs com este link mostram "Link indisponível" em até um minuto. Dá para reativar depois.`, { okText: 'Revogar' }))) return;
      try {
        await post(`/api/share-links/${l.id}/revoke`, { revoked: revoke });
        toast(revoke ? 'Link revogado.' : 'Link reativado. As TVs voltam sozinhas em até um minuto.', 'ok');
        renderShareLinks(body, me);
      } catch (e) { toast(e.message, 'err'); }
    };
  });
  $$('[data-del]', body).forEach((b) => {
    b.onclick = async () => {
      const l = byId(b.dataset.del);
      if (!(await confirmDialog(`Excluir "${l.name}"? O endereço para de funcionar e não pode ser recuperado.`, { okText: 'Excluir' }))) return;
      try { await del(`/api/share-links/${l.id}`); toast('Link excluído.', 'ok'); renderShareLinks(body, me); } catch (e) { toast(e.message, 'err'); }
    };
  });

  fill(null);
}
