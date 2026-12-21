// /admin — Central do Administrador
import { get, post, put, del } from '../lib/api.js';
import { $, $$, esc, html, raw, modal, toast, confirmDialog, formData, withLoading, fmtDate, generatePassword, bindPasswordMeter } from '../lib/ui.js';
import { initShell } from '../lib/shell.js';
import { renderBranding } from './admin-branding.js';
import { renderSecurity } from './admin-security.js';
import { renderBackup } from './admin-backup.js';
import { renderFail2ban } from './admin-fail2ban.js';
import { renderTemplates } from './admin-templates.js';
import { renderLdap } from './admin-ldap.js';
import { renderCertificate } from './admin-certificate.js';
import { renderMaintenance } from './admin-maintenance.js';
import { renderShareLinks } from './admin-share.js';

initShell();

const body = $('#tab-body');
const ROLES = { super_admin: 'Super Admin', client_admin: 'Client Admin', noc_viewer: 'NOC Viewer' };
let me = null;
let tenants = [];

async function loadTenants() {
  tenants = (await get('/api/tenants')).tenants;
  return tenants;
}
const tenantName = (id) => tenants.find((t) => Number(t.id) === Number(id))?.name || `#${id}`;
const tenantOptions = (selected = []) => tenants.map((t) => `<option value="${t.id}" ${selected.map(Number).includes(Number(t.id)) ? 'selected' : ''}>${esc(t.name)}</option>`).join('');

// ------------------------------------------------------------------ tenants
async function renderTenants() {
  await loadTenants();
  body.innerHTML = html`
    <div class="tab-toolbar"><p class="muted">Clientes isolam dashboards, usuários e integrações Zabbix (multi-tenant).</p>
      <button class="btn primary" id="new-tenant">+ Novo cliente</button></div>
    <div class="card"><div class="table-wrap"><table class="table">
      <thead><tr><th>Nome</th><th>Slug</th><th>Usuários</th><th>Dashboards</th><th>Conexões Zabbix</th><th>Status</th><th></th></tr></thead>
      <tbody>${tenants.length ? raw(tenants.map((t) => html`<tr>
        <td><b>${t.name}</b>${raw(t.allow_share_links ? ' <span class="pill ok" title="Os Client Admins deste cliente podem criar links públicos">links públicos</span>' : '')}<br><small class="muted">${t.description || ''}</small></td><td class="mono">${t.slug}</td>
        <td>${t.users}</td><td>${t.dashboards}</td><td>${t.connections}</td>
        <td>${raw(t.is_active ? '<span class="pill ok">ativo</span>' : '<span class="pill err">inativo</span>')}</td>
        <td class="actions-cell"><button class="btn ghost sm" data-edit="${t.id}">Editar</button> <button class="btn danger sm" data-del="${t.id}">Excluir</button></td>
      </tr>`).join('')) : raw('<tr><td colspan="7" class="muted center">Nenhum cliente.</td></tr>')}</tbody></table></div></div>`;
  $('#new-tenant').onclick = () => tenantForm();
  $$('[data-edit]', body).forEach((b) => { b.onclick = () => tenantForm(tenants.find((t) => String(t.id) === b.dataset.edit)); });
  $$('[data-del]', body).forEach((b) => {
    b.onclick = async () => {
      const t = tenants.find((x) => String(x.id) === b.dataset.del);
      if (!(await confirmDialog(`Excluir o cliente "${t.name}"? Todos os dashboards e conexões Zabbix dele serão removidos.`, { okText: 'Excluir' }))) return;
      try { await del(`/api/tenants/${t.id}`); toast('Cliente excluído.', 'ok'); renderTenants(); } catch (e) { toast(e.message, 'err'); }
    };
  });
}

function tenantForm(t = null) {
  const m = modal({
    title: t ? 'Editar cliente' : 'Novo cliente',
    body: html`<form class="form">
      <label>Nome <input name="name" value="${t?.name || ''}" required maxlength="150"></label>
      <label>Slug <input name="slug" value="${t?.slug || ''}" pattern="[a-z0-9][a-z0-9-]*" placeholder="gerado automaticamente"></label>
      <label>Descrição <textarea name="description" rows="2">${t?.description || ''}</textarea></label>
      <label class="inline"><input type="checkbox" name="is_active" ${raw(!t || t.is_active ? 'checked' : '')}> Ativo</label>
      <label class="inline"><input type="checkbox" name="allow_share_links" ${raw(t?.allow_share_links ? 'checked' : '')}> Permitir que os Client Admins deste cliente criem links públicos (sem senha) dos próprios dashboards</label></form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar</button>',
  });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    const f = m.el.querySelector('form');
    if (!f.reportValidity()) return;
    try {
      await (t ? put(`/api/tenants/${t.id}`, formData(f)) : post('/api/tenants', formData(f)));
      toast('Cliente salvo.', 'ok'); m.close(); renderTenants();
    } catch (e) { toast(e.message, 'err'); }
  });
}

// -------------------------------------------------------------------- users
async function renderUsers() {
  await loadTenants();
  const users = (await get('/api/users')).users;
  body.innerHTML = html`
    <div class="tab-toolbar"><input type="search" class="sm" id="u-filter" placeholder="Filtrar por nome/e-mail/usuário…" style="max-width:280px">
      <button class="btn primary" id="new-user">+ Novo usuário</button></div>
    <div class="card"><div class="table-wrap"><table class="table" id="u-table">
      <thead><tr><th>Usuário</th><th>Perfil</th><th>Clientes</th><th>Último login</th><th>2FA</th><th>Status</th><th></th></tr></thead>
      <tbody>${raw(users.map((u) => html`<tr data-q="${(u.name + ' ' + u.email + ' ' + (u.username || '')).toLowerCase()}">
        <td><b>${u.name}</b> ${raw(u.auth_source === 'ldap' ? '<span class="badge" title="Senha validada no Active Directory">AD</span>' : '')}<br><small class="muted">${u.email}${u.username ? ' · ' + u.username : ''}</small></td>
        <td><span class="badge role-${u.role}">${ROLES[u.role]}</span></td>
        <td>${u.role === 'super_admin' ? raw('<span class="muted">todos</span>') : u.tenant_ids.map(tenantName).join(', ')}</td>
        <td>${fmtDate(u.last_login_at)}<br><small class="muted mono">${u.last_login_ip || ''}</small></td>
        <td>${raw(u.mfa_enabled ? '<span class="pill ok">ativo</span>' : (u.require_2fa ? '<span class="pill warn" title="Configura no próximo login">obrigatório · pendente</span>' : (u.role !== 'noc_viewer' ? '<span class="pill warn">sem 2FA</span>' : '<span class="muted small">—</span>')))}${raw(u.mfa_enabled && u.require_2fa ? '<br><small class="muted">obrigatório</small>' : '')}</td>
        <td>${raw(!u.is_active ? '<span class="pill err">bloqueado</span>' : u.locked ? '<span class="pill warn">travado (brute-force)</span>' : '<span class="pill ok">ativo</span>')}</td>
        <td class="actions-cell">${raw(u.editable ? html`
          ${raw(u.locked ? `<button class="btn ghost sm" data-unlock="${u.id}">Destravar</button>` : '')}
          ${raw(u.mfa_enabled && Number(u.id) !== Number(me.id) ? `<button class="btn ghost sm" data-reset2fa="${u.id}" title="Remove o 2FA (celular perdido). O usuário configura de novo no próximo login.">Resetar 2FA</button>` : '')}
          <button class="btn ghost sm" data-edit="${u.id}">Editar</button>
          ${raw(Number(u.id) !== Number(me.id) ? `<button class="btn danger sm" data-del="${u.id}">Excluir</button>` : '')}` : '')}</td>
      </tr>`).join(''))}</tbody></table></div></div>`;
  $('#u-filter').oninput = (e) => {
    const q = e.target.value.toLowerCase();
    $$('#u-table tbody tr').forEach((tr) => { tr.hidden = !tr.dataset.q.includes(q); });
  };
  $('#new-user').onclick = () => userForm();
  $$('[data-edit]', body).forEach((b) => { b.onclick = () => userForm(users.find((u) => String(u.id) === b.dataset.edit)); });
  $$('[data-unlock]', body).forEach((b) => { b.onclick = async () => { try { await post(`/api/users/${b.dataset.unlock}/unlock`); toast('Conta destravada.', 'ok'); renderUsers(); } catch (e) { toast(e.message, 'err'); } }; });
  $$('[data-reset2fa]', body).forEach((b) => {
    b.onclick = async () => {
      const u = users.find((x) => String(x.id) === b.dataset.reset2fa);
      if (!(await confirmDialog(`Remover a verificação em duas etapas de ${u.email}? As sessões abertas desse usuário serão encerradas e ele precisará configurar o 2FA de novo.`, { okText: 'Resetar 2FA' }))) return;
      try { await post(`/api/users/${u.id}/reset-2fa`); toast('2FA removido. O usuário fará a configuração no próximo login.', 'ok'); renderUsers(); } catch (e) { toast(e.message, 'err'); }
    };
  });
  $$('[data-del]', body).forEach((b) => {
    b.onclick = async () => {
      const u = users.find((x) => String(x.id) === b.dataset.del);
      if (!(await confirmDialog(`Excluir o usuário ${u.email}?`, { okText: 'Excluir' }))) return;
      try { await del(`/api/users/${u.id}`); toast('Usuário excluído.', 'ok'); renderUsers(); } catch (e) { toast(e.message, 'err'); }
    };
  });
}

function userForm(u = null) {
  const isSuper = me.role === 'super_admin';
  const roles = isSuper ? Object.entries(ROLES) : [['noc_viewer', ROLES.noc_viewer]];
  const m = modal({
    title: u ? 'Editar usuário' : 'Novo usuário',
    body: html`<form class="form grid-2" autocomplete="off">
      <label>Nome <input name="name" value="${u?.name || ''}" required></label>
      <label>E-mail <input type="email" name="email" value="${u?.email || ''}" required></label>
      <label>Perfil <select name="role">${raw(roles.map(([k, v]) => `<option value="${k}" ${u?.role === k ? 'selected' : ''}>${v}</option>`).join(''))}</select></label>
      <label class="inline" style="align-self:center"><input type="checkbox" name="is_active" ${raw(!u || u.is_active ? 'checked' : '')}> Conta ativa</label>
      <label class="span-2 tenants-field">Clientes vinculados <select name="tenant_ids" multiple size="5">${raw(tenantOptions(u?.tenant_ids || []))}</select>
        <small class="hint">Ctrl/Cmd + clique para selecionar vários.</small></label>
      <label>Autenticação <select name="auth_source">
        <option value="local" ${raw(u?.auth_source !== 'ldap' ? 'selected' : '')}>Senha local do OpenGraph</option>
        <option value="ldap" ${raw(u?.auth_source === 'ldap' ? 'selected' : '')}>Active Directory (senha do Windows)</option></select></label>
      <label>Usuário de login <span class="username-req muted small"></span>
        <input name="username" value="${u?.username || ''}" autocomplete="off" maxlength="64" placeholder="joao.silva"></label>
      <p class="span-2 hint ldap-hint">O usuário entra com o login do AD (ex.: <span class="mono">joao.silva</span>, <span class="mono">EMPRESA&#92;joao.silva</span> ou o e-mail) e a senha do Windows. O OpenGraph não guarda essa senha.</p>
      <label class="span-2 local-pw">${u && u.auth_source !== 'ldap' ? 'Nova senha (deixe vazio para manter)' : 'Senha inicial'}
        <div class="input-group"><input name="password" type="text" class="mono" autocomplete="new-password">
        <button type="button" class="btn ghost" data-gen>Gerar</button></div></label>
      <div class="span-2 pw-meter local-pw"><span></span></div>
      <label class="span-2 inline"><input type="checkbox" name="require_2fa" ${raw(u?.require_2fa ? 'checked' : '')}> Exigir verificação em duas etapas (2FA) deste usuário. Se ainda não tiver, ele configura no próximo login.</label>
      </form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar</button>',
  });
  const f = m.el.querySelector('form');
  const roleSel = f.querySelector('[name=role]');
  const syncRole = () => { f.querySelector('.tenants-field').hidden = roleSel.value === 'super_admin'; };
  roleSel.onchange = syncRole; syncRole();
  const srcSel = f.querySelector('[name=auth_source]');
  const syncSrc = () => {
    const ad = srcSel.value === 'ldap';
    f.querySelectorAll('.local-pw').forEach((el) => { el.hidden = ad; });
    f.querySelector('.ldap-hint').hidden = !ad;
    f.username.required = ad;
    f.querySelector('.username-req').textContent = ad ? '(sAMAccountName no AD)' : '(opcional, além do e-mail)';
    f.password.required = !ad && (!u || u.auth_source === 'ldap');
  };
  srcSel.onchange = syncSrc; syncSrc();
  bindPasswordMeter(f.querySelector('[name=password]'), f.querySelector('.pw-meter span'));
  f.querySelector('[data-gen]').onclick = () => { const p = f.querySelector('[name=password]'); p.value = generatePassword(20); p.dispatchEvent(new Event('input')); };
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    const d = formData(f);
    d.tenant_ids = (d.tenant_ids || []).map(Number);
    try {
      await (u ? put(`/api/users/${u.id}`, d) : post('/api/users', d));
      toast('Usuário salvo.', 'ok'); m.close(); renderUsers();
    } catch (e) { toast(e.message, 'err'); }
  });
}

// ------------------------------------------------------------------- zabbix
async function renderZabbix() {
  await loadTenants();
  const conns = (await get('/api/zabbix/connections')).connections;
  body.innerHTML = html`
    <div class="tab-toolbar"><p class="muted">Tokens e senhas são criptografados com AES-256-GCM e nunca chegam ao navegador.</p>
      <button class="btn primary" id="new-conn">+ Nova integração</button></div>
    <div class="card"><div class="table-wrap"><table class="table">
      <thead><tr><th>Nome</th><th>Cliente</th><th>URL</th><th>Auth</th><th>Versão</th><th>Cache</th><th>Último teste</th><th></th></tr></thead>
      <tbody>${conns.length ? raw(conns.map((c) => html`<tr>
        <td><b>${c.name}</b> ${raw(c.is_active ? '' : '<span class="pill err">inativa</span>')}</td><td>${c.tenant_name}${raw(c.allowed_groups ? `<br><small class="muted mono" title="Restrito aos host groups">⛉ ${esc(c.allowed_groups)}</small>` : '')}</td>
        <td class="mono small">${c.url}${raw(c.verify_ssl ? '' : ' <span class="pill warn">SSL ignorado</span>')}</td>
        <td>${c.auth_type === 'token' ? 'API Token' : 'Usuário/Senha'}</td><td>${c.zabbix_version || '—'}</td><td>${c.cache_ttl_s}s</td>
        <td>${raw(c.last_test_at ? `<span class="pill ${c.last_test_ok ? 'ok' : 'err'}">${c.last_test_ok ? 'OK' : 'falhou'}</span>` : '—')}<br><small class="muted">${fmtDate(c.last_test_at)}</small></td>
        <td class="actions-cell"><button class="btn ghost sm" data-test="${c.id}">Testar</button> <button class="btn ghost sm" data-edit="${c.id}">Editar</button> <button class="btn danger sm" data-del="${c.id}">Excluir</button></td>
      </tr>`).join('')) : raw('<tr><td colspan="8" class="muted center">Nenhuma integração cadastrada.</td></tr>')}</tbody></table></div></div>`;
  $('#new-conn').onclick = () => connForm();
  $$('[data-edit]', body).forEach((b) => { b.onclick = () => connForm(conns.find((c) => String(c.id) === b.dataset.edit)); });
  $$('[data-test]', body).forEach((b) => { b.onclick = (ev) => withLoading(ev.currentTarget, async () => { await runTest({ id: Number(b.dataset.test) }); renderZabbix(); }); });
  $$('[data-del]', body).forEach((b) => {
    b.onclick = async () => {
      const c = conns.find((x) => String(x.id) === b.dataset.del);
      if (!(await confirmDialog(`Excluir a integração "${c.name}"? Painéis que a usam ficarão sem dados.`, { okText: 'Excluir' }))) return;
      try { await del(`/api/zabbix/connections/${c.id}`); toast('Integração excluída.', 'ok'); renderZabbix(); } catch (e) { toast(e.message, 'err'); }
    };
  });
}

async function runTest(payload, target = null) {
  try {
    const r = await post('/api/zabbix/connections/test', payload, { allowNotOk: true });
    const msg = r.ok
      ? `✔ Conectado — Zabbix ${r.version} · ${r.latency_ms} ms (apiinfo ${r.latency_version_ms} ms + host.get ${r.latency_host_ms} ms) · ${r.auth}${r.sample_host ? ` · host: ${r.sample_host}` : ''}`
      : `✖ ${r.error}`;
    if (target) { target.textContent = msg; target.className = `alert ${r.ok ? '' : 'error'}`; target.hidden = false; }
    toast(msg, r.ok ? 'ok' : 'err', 7000);
  } catch (e) {
    if (target) { target.textContent = '✖ ' + e.message; target.className = 'alert error'; target.hidden = false; }
    toast(e.message, 'err');
  }
}

function connForm(c = null) {
  const m = modal({
    title: c ? 'Editar integração Zabbix' : 'Nova integração Zabbix',
    body: html`<form class="form grid-2" autocomplete="off">
      <label>Nome amigável <input name="name" value="${c?.name || ''}" required placeholder="Zabbix Produção"></label>
      <label>Cliente <select name="tenant_id" required>${raw(tenantOptions(c ? [c.tenant_id] : []))}</select></label>
      <label class="span-2">URL da API <input name="url" value="${c?.url || ''}" required placeholder="https://zabbix.exemplo.com/api_jsonrpc.php"></label>
      <label>Autenticação <select name="auth_type">
        <option value="token" ${raw(c?.auth_type !== 'userpass' ? 'selected' : '')}>API Token (Bearer — Zabbix 6.4/7.x/8.x)</option>
        <option value="userpass" ${raw(c?.auth_type === 'userpass' ? 'selected' : '')}>Usuário / Senha</option></select></label>
      <label class="userpass">Usuário <input name="username" value="${c?.username || ''}"></label>
      <label class="span-2"><span class="secret-label">API Token</span>
        <input name="secret" type="password" autocomplete="new-password" placeholder="${c ? '•••••• (mantido — preencha para trocar)' : ''}"></label>
      <label>Timeout (s) <input name="timeout_s" type="number" min="1" max="120" value="${c?.timeout_s ?? 10}"></label>
      <label>Cache TTL (s) <input name="cache_ttl_s" type="number" min="0" max="3600" value="${c?.cache_ttl_s ?? 30}"></label>
      <label class="span-2">Restringir a host groups (opcional) <input name="allowed_groups" class="mono" value="${c?.allowed_groups || ''}" maxlength="500" placeholder="VDC_CLIENTE  ou  /^VDC_CLIENTE(_.*)?$/">
        <span class="hint">Nome exato ou /regex/. Quando o mesmo token Zabbix atende vários clientes, todos os painéis deste cliente ficam limitados a estes grupos.</span></label>
      <label class="inline"><input type="checkbox" name="ignore_ssl" ${raw(c && !c.verify_ssl ? 'checked' : '')}> Ignorar validação SSL (certificado interno)</label>
      <label class="inline"><input type="checkbox" name="is_active" ${raw(!c || c.is_active ? 'checked' : '')}> Ativa</label>
      <div class="span-2" data-result hidden></div></form>`,
    footer: '<button class="btn ghost" data-test>Testar Conexão</button><span style="flex:1"></span><button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar</button>',
  });
  const f = m.el.querySelector('form');
  const sync = () => {
    const up = f.auth_type.value === 'userpass';
    f.querySelector('.userpass').hidden = !up;
    f.querySelector('.secret-label').textContent = up ? 'Senha' : 'API Token';
  };
  f.auth_type.onchange = sync; sync();
  const payload = () => ({ ...formData(f), id: c?.id || 0 });
  m.el.querySelector('[data-x]').onclick = m.close;
  m.el.querySelector('[data-test]').onclick = (ev) => withLoading(ev.currentTarget, () => runTest(payload(), f.querySelector('[data-result]')));
  m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    try {
      await (c ? put(`/api/zabbix/connections/${c.id}`, payload()) : post('/api/zabbix/connections', payload()));
      toast('Integração salva.', 'ok'); m.close(); renderZabbix();
    } catch (e) { toast(e.message, 'err'); }
  });
}

// --------------------------------------------------------------------- SMTP
async function renderSmtp() {
  const s = (await get('/api/smtp')).smtp;
  body.innerHTML = html`<div class="card" style="max-width:820px">
    <form class="form grid-2" id="smtp-form" autocomplete="off">
      <label>Host SMTP <input name="host" value="${s.host}" required placeholder="smtp.exemplo.com"></label>
      <label>Porta <select name="port">${raw([25, 465, 587, 2525].map((p) => `<option ${Number(s.port) === p ? 'selected' : ''}>${p}</option>`).join(''))}</select></label>
      <label>Segurança <select name="security">
        ${raw([['none', 'Nenhuma'], ['ssl', 'SSL/TLS (465)'], ['starttls', 'STARTTLS (587)']].map(([k, v]) => `<option value="${k}" ${s.security === k ? 'selected' : ''}>${v}</option>`).join(''))}</select></label>
      <label>Timeout (s) <input name="timeout_s" type="number" min="1" max="120" value="${s.timeout_s}"></label>
      <label>Usuário <input name="username" value="${s.username || ''}" autocomplete="off"></label>
      <label>Senha <input name="password" type="password" autocomplete="new-password" placeholder="${s.has_password ? '•••••• (mantida — preencha para trocar)' : ''}"></label>
      <label>E-mail do remetente (From) <input name="from_email" type="email" value="${s.from_email}" required></label>
      <label>Nome do remetente <input name="from_name" value="${s.from_name}"></label>
      <label class="inline"><input type="checkbox" name="verify_ssl" ${raw(s.verify_ssl ? 'checked' : '')}> Validar certificado TLS</label>
      ${raw(s.has_password ? '<label class="inline"><input type="checkbox" name="clear_password"> Remover senha salva</label>' : '<span></span>')}
      <div class="span-2 row gap"><button type="button" class="btn primary" id="smtp-save">Salvar</button></div>
    </form>
    <hr style="border-color:var(--line);margin:1.4rem 0">
    <h3>Enviar e-mail de teste</h3>
    <div class="input-group" style="max-width:520px"><input type="email" id="smtp-to" placeholder="destinatario@exemplo.com" value="${me.email}">
      <button class="btn ghost" id="smtp-test">Enviar e-mail de teste</button></div>
    <p class="hint">O teste usa os valores do formulário (mesmo sem salvar). Em caso de falha, o handshake SMTP completo é exibido.</p>
    <pre class="console" id="smtp-log" hidden style="height:260px"></pre></div>`;
  const f = $('#smtp-form');
  $('#smtp-save').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    try { await put('/api/smtp', formData(f)); toast('Configuração SMTP salva.', 'ok'); renderSmtp(); } catch (e) { toast(e.message, 'err'); }
  });
  $('#smtp-test').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    const log = $('#smtp-log');
    log.hidden = false; log.textContent = 'Enviando…';
    try {
      const r = await post('/api/smtp/test', { ...formData(f), to: $('#smtp-to').value }, { allowNotOk: true });
      log.textContent = (r.transcript || []).join('\n') + (r.ok ? `\n\n✔ Enviado em ${r.elapsed_ms} ms.` : `\n\n✖ ${r.error}`);
      toast(r.ok ? 'E-mail de teste enviado.' : r.error, r.ok ? 'ok' : 'err');
    } catch (e) { log.textContent = (e.body?.transcript || []).join('\n') + '\n\n✖ ' + e.message; toast(e.message, 'err'); }
  });
}

// -------------------------------------------------------------------- audit
// Detalhes em até 2 linhas, quebrando o JSON; o texto completo fica no title.
function auditDetails(d) {
  const txt = d && Object.keys(d).length ? JSON.stringify(d) : '';
  return html`<td class="mono small audit-details" title="${txt}"><div>${txt}</div></td>`;
}
async function renderAudit() {
  const logs = (await get('/api/audit?limit=200')).logs;
  body.innerHTML = html`<div class="card"><div class="table-wrap"><table class="table audit-table">
    <thead><tr><th>Data</th><th>Usuário</th><th>Ação</th><th>Entidade</th><th>Cliente</th><th>IP</th><th>Detalhes</th></tr></thead>
    <tbody>${logs.length ? raw(logs.map((l) => html`<tr><td class="small">${fmtDate(l.created_at)}</td><td>${l.user_email || '—'}</td>
      <td><span class="badge">${l.action}</span></td><td class="small">${l.entity || ''} ${l.entity_id ? '#' + l.entity_id : ''}</td>
      <td class="small">${l.tenant_name || ''}</td><td class="mono small">${l.ip || ''}</td>
      ${raw(auditDetails(l.details))}</tr>`).join(''))
      : raw('<tr><td colspan="7" class="muted center">Sem registros.</td></tr>')}</tbody></table></div></div>`;
}

// --------------------------------------------------------------------- tabs
const renderers = { tenants: renderTenants, users: renderUsers, zabbix: renderZabbix, templates: () => renderTemplates(body), smtp: renderSmtp, ldap: () => renderLdap(body), branding: () => renderBranding(body), backup: () => renderBackup(body), security: () => renderSecurity(body), fail2ban: () => renderFail2ban(body), certificate: () => renderCertificate(body), audit: renderAudit, share: () => renderShareLinks(body, me), maintenance: () => renderMaintenance(body, setMaintenanceCount) };

const menu = $('#admin-tabs');
const menuToggle = $('#admin-menu-toggle');
function setMenuOpen(on) { menu.classList.toggle('open', on); menuToggle.setAttribute('aria-expanded', String(on)); }
menuToggle.onclick = () => setMenuOpen(!menu.classList.contains('open'));

async function open(tab) {
  $$('#admin-tabs button[data-tab]').forEach((b) => {
    const on = b.dataset.tab === tab;
    b.classList.toggle('active', on);
    b.setAttribute('aria-selected', String(on));
    if (on) $('#admin-menu-current').textContent = b.firstElementChild.textContent;
  });
  setMenuOpen(false);
  history.replaceState(null, '', `#${tab}`);
  body.innerHTML = '<div class="skeleton"></div>';
  try { await renderers[tab](); } catch (e) { body.innerHTML = `<div class="alert error">${esc(e.message)}</div>`; }
}

// Contadores de pendências no menu: por item e somados no título da seção.
function setCount(tab, n, title) {
  const el = $(`#admin-tabs button[data-tab="${tab}"] .side-count`);
  if (!el) return;
  el.hidden = !n; el.textContent = n || ''; el.title = title || '';
  $$('#admin-tabs .side-group').forEach((g) => {
    const total = [...g.querySelectorAll('button .side-count')].reduce((a, c) => a + (Number(c.textContent) || 0), 0);
    const gc = g.querySelector('.side-group-title .side-count');
    gc.hidden = !total; gc.textContent = total || '';
  });
}
function setMaintenanceCount(n) { setCount('maintenance', n, n ? `${n} migration(s) pendente(s)` : ''); }
function loadCounts() {
  if (me.role !== 'super_admin') return;
  get('/setup/api/status').then((s) => setMaintenanceCount(s.pending)).catch(() => {});
  get('/api/security/status').then((s) => setCount('security', s.summary?.crit || 0, 'Alertas críticos de segurança')).catch(() => {});
  get('/api/backups').then((d) => {
    const last = d.history?.[0];
    const bad = last && (last.status === 'failed' || last.verify_status === 'failed') ? 1 : 0;
    setCount('backup', bad, 'O último backup falhou');
  }).catch(() => {});
  get('/api/tls').then((t) => {
    const c = t.certificate;
    setCount('certificate', c && c.days_left < 30 ? 1 : 0, c ? `O certificado vence em ${c.days_left} dias` : '');
  }).catch(() => {});
}

(async () => {
  me = (await get('/api/me')).user;
  const tabs = $$('#admin-tabs button[data-tab]').map((b) => b.dataset.tab);
  $$('#admin-tabs button[data-tab]').forEach((b) => { b.onclick = () => open(b.dataset.tab); });
  const wanted = location.hash.slice(1);
  open(tabs.includes(wanted) ? wanted : tabs[0]);
  loadCounts();
})();
