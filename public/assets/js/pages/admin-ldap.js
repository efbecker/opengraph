// /admin#ldap — Active Directory (LDAP) login (Super Admin)
import { get, post, put } from '../lib/api.js';
import { $, esc, html, raw, toast, formData, withLoading } from '../lib/ui.js';

export async function renderLdap(body) {
  const s = (await get('/api/ldap')).ldap;
  body.innerHTML = html`<div class="card" style="max-width:860px">
    <h3>Login pelo Active Directory ${raw(s.enabled ? '<span class="pill ok">ativo</span>' : '<span class="pill">desativado</span>')}</h3>
    <p class="muted">Usuários marcados como <b>Active Directory</b> em Usuários entram com o login e a senha do Windows.
      A senha é conferida no controlador de domínio a cada login e nunca é guardada pelo OpenGraph. Perfil, clientes e 2FA continuam
      definidos aqui no OpenGraph. ${s.ad_users ? `Usuários do AD cadastrados: ${s.ad_users}.` : ''}</p>
    ${raw(s.extension ? '' : '<div class="alert error">A extensão <span class="mono">php-ldap</span> não está instalada neste servidor. Rode o comando de atualização do OpenGraph (o install.sh instala o pacote).</div>')}
    <form class="form grid-2" id="ldap-form" autocomplete="off">
      <label class="span-2 inline"><input type="checkbox" name="enabled" ${raw(s.enabled ? 'checked' : '')}> Ativar login pelo Active Directory</label>
      <label class="span-2">Controladores de domínio <input name="hosts" value="${s.hosts}" placeholder="dc01.empresa.local dc02.empresa.local">
        <span class="hint">Nome DNS ou IP, separados por espaço. O segundo é usado se o primeiro não responder.</span></label>
      <label>Criptografia <select name="encryption">
        ${raw([['ldaps', 'LDAPS (636), recomendado'], ['starttls', 'STARTTLS (389)'], ['none', 'Nenhuma (389), só em rede isolada']].map(([k, v]) => `<option value="${k}" ${s.encryption === k ? 'selected' : ''}>${v}</option>`).join(''))}</select></label>
      <label>Porta <input name="port" type="number" min="1" max="65535" value="${s.port}"></label>
      <label class="inline span-2"><input type="checkbox" name="verify_tls" ${raw(s.verify_tls ? 'checked' : '')}> Validar o certificado do controlador de domínio (desmarque só se a CA interna do AD não estiver instalada neste servidor)</label>
      <label>Domínio (sufixo UPN) <input name="domain" value="${s.domain}" placeholder="empresa.local"></label>
      <label>Base DN de busca <input name="base_dn" value="${s.base_dn}" placeholder="DC=empresa,DC=local"></label>
      <label>Conta de serviço (Bind DN) <input name="bind_dn" value="${s.bind_dn || ''}" placeholder="CN=svc-opengraph,OU=Servicos,DC=empresa,DC=local">
        <span class="hint">Conta só leitura. Vazio: cada usuário faz bind com o próprio usuario@domínio.</span></label>
      <label>Senha da conta de serviço <input name="bind_password" type="password" autocomplete="new-password" placeholder="${s.has_bind_password ? '•••••• (mantida — preencha para trocar)' : ''}"></label>
      <label class="span-2">Grupo obrigatório (opcional) <input name="required_group" value="${s.required_group || ''}" placeholder="CN=OpenGraph-Usuarios,OU=Grupos,DC=empresa,DC=local">
        <span class="hint">DN do grupo. Só membros (inclusive por grupos aninhados) conseguem entrar.</span></label>
      <label>Timeout (s) <input name="timeout_s" type="number" min="1" max="60" value="${s.timeout_s}"></label>
      <span></span>
      <div class="span-2 row gap"><button type="button" class="btn primary" id="ldap-save">Salvar</button></div>
    </form>
    <hr style="border-color:var(--line);margin:1.4rem 0">
    <h3>Testar conexão</h3>
    <p class="hint">Usa os valores do formulário (mesmo sem salvar). Informe um usuário do AD para testar a busca e, com a senha, o login completo.</p>
    <div class="form grid-2" style="max-width:620px">
      <label>Usuário de teste <input id="ldap-test-user" placeholder="joao.silva" autocomplete="off"></label>
      <label>Senha de teste (opcional) <input id="ldap-test-pw" type="password" autocomplete="new-password"></label>
    </div>
    <button class="btn ghost" id="ldap-test">Testar conexão</button>
    <ul class="sec-checks" id="ldap-result" hidden></ul>
  </div>`;

  const f = $('#ldap-form');
  f.encryption.onchange = () => { f.port.value = f.encryption.value === 'ldaps' ? 636 : 389; };
  const payload = () => {
    const d = formData(f);
    if (d.bind_password === '') delete d.bind_password;
    return d;
  };
  $('#ldap-save').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    try { await put('/api/ldap', payload()); toast('Configuração do Active Directory salva.', 'ok'); renderLdap(body); } catch (e) { toast(e.message, 'err'); }
  });
  $('#ldap-test').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    const out = $('#ldap-result');
    out.hidden = false;
    out.innerHTML = '<li class="muted">Testando…</li>';
    try {
      const r = await post('/api/ldap/test', { ...payload(), test_username: $('#ldap-test-user').value, test_password: $('#ldap-test-pw').value }, { allowNotOk: true });
      out.innerHTML = r.steps.map((st) => html`<li class="sec-check"><span class="pill ${st.ok ? 'ok' : 'err'}">${st.ok ? 'OK' : 'falhou'}</span><div class="small">${st.msg}</div></li>`).join('')
        + `<li class="muted small" style="padding-top:.4rem">${r.elapsed_ms} ms</li>`;
      toast(r.ok ? 'Active Directory respondeu corretamente.' : 'O teste encontrou problemas.', r.ok ? 'ok' : 'err');
    } catch (e) { out.innerHTML = `<li class="sec-check"><span class="pill err">erro</span><div class="small">${esc(e.message)}</div></li>`; toast(e.message, 'err'); }
  });
}
