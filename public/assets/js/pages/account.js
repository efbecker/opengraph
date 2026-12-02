// /account/security — two-factor authentication (TOTP) self-service.
import { get, post } from '../lib/api.js';
import { $, esc, html, raw, toast, withLoading, fmtDate } from '../lib/ui.js';
import { initShell } from '../lib/shell.js';
import qrcode from '../../vendor/qrcode/qrcode.mjs';

initShell();
const body = $('#account-body');
const params = new URLSearchParams(location.search);

function qrSvg(text) {
  const qr = qrcode(0, 'M');
  qr.addData(text);
  qr.make();
  return qr.createSvgTag({ cellSize: 5, margin: 3, scalable: true });
}

function codesBlock(codes) {
  return html`<div class="recovery-codes">
    <p><b>Códigos de recuperação</b>. Guarde em local seguro (cofre de senhas ou papel). Cada código funciona <b>uma única vez</b>
      e serve para entrar se você perder o celular. Eles não serão exibidos novamente.</p>
    <pre class="console recovery-list" id="codes">${codes.join('\n')}</pre>
    <div class="row-actions"><button class="btn ghost sm" id="copy-codes">Copiar</button>
      <button class="btn ghost sm" id="dl-codes">Baixar .txt</button></div></div>`;
}

function bindCodes(codes) {
  $('#copy-codes').onclick = async () => {
    try { await navigator.clipboard.writeText(codes.join('\n')); toast('Códigos copiados.', 'ok'); } catch { toast('Copie manualmente os códigos.', 'err'); }
  };
  $('#dl-codes').onclick = () => {
    const blob = new Blob([`OpenGraph - códigos de recuperação (${location.host})\n\n${codes.join('\n')}\n`], { type: 'text/plain' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `opengraph-recovery-codes-${location.host}.txt`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  };
}

async function render() {
  const s = await get('/api/me/2fa');
  if (!s.enabled) return renderDisabled(s);
  const low = s.recovery_left <= 3;
  body.innerHTML = html`
    <h3>Verificação em duas etapas <span class="pill ok">ativa</span></h3>
    <p class="muted">Ativada em ${fmtDate(s.enabled_at)}. Códigos de recuperação restantes: <b>${s.recovery_left}</b>.</p>
    ${raw(low ? '<div class="alert warn">Restam poucos códigos de recuperação. Gere novos códigos.</div>' : '')}
    <hr class="sep">
    <h4>Gerar novos códigos de recuperação</h4>
    <p class="hint">Os códigos antigos deixam de funcionar.</p>
    <div class="input-group" style="max-width:420px"><input id="regen-code" class="mono" inputmode="numeric" autocomplete="one-time-code" placeholder="Código atual do app">
      <button class="btn ghost" id="regen">Gerar novos códigos</button></div>
    <div id="regen-out"></div>
    ${raw(s.required ? '<p class="hint" style="margin-top:1.2rem">A política de segurança exige 2FA para o seu perfil, por isso ele não pode ser desativado. Trocou de celular? Peça a outro administrador para "Resetar 2FA" em Administração → Usuários e configure de novo.</p>' : html`
    <hr class="sep">
    <h4>Desativar</h4>
    <form class="form" id="disable-form" style="max-width:420px">
      <label>Senha atual <input type="password" name="password" autocomplete="current-password" required></label>
      <label>Código do app (ou de recuperação) <input name="code" class="mono" autocomplete="one-time-code" required></label>
      <button class="btn danger" type="submit">Desativar 2FA</button></form>`)}`;
  $('#regen').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    try {
      const r = await post('/api/me/2fa/recovery-codes', { code: $('#regen-code').value.trim() });
      $('#regen-out').innerHTML = codesBlock(r.recovery_codes);
      bindCodes(r.recovery_codes);
      toast('Novos códigos gerados.', 'ok');
    } catch (e) { toast(e.message, 'err'); }
  });
  const df = $('#disable-form');
  if (df) {
    df.onsubmit = (e) => {
      e.preventDefault();
      if (!df.reportValidity()) return;
      withLoading(df.querySelector('button'), async () => {
        try {
          await post('/api/me/2fa/disable', { password: df.password.value, code: df.code.value.trim() });
          toast('Verificação em duas etapas desativada.', 'ok');
          render();
        } catch (err) { toast(err.message, 'err'); }
      });
    };
  }
}

function renderDisabled(s) {
  if (!s.available) {
    body.innerHTML = '<div class="alert error">O banco de dados ainda não recebeu a atualização de segurança (migration 0004). Um Super Admin deve aplicá-la em /setup.</div>';
    return;
  }
  body.innerHTML = html`
    <h3>Verificação em duas etapas <span class="pill ${s.required ? 'warn' : ''}">${s.required ? 'obrigatória' : 'opcional · não configurada'}</span></h3>
    <p>Além da senha, o login pede um código de 6 dígitos gerado no celular (Google Authenticator, Microsoft Authenticator,
      Authy, 1Password, Bitwarden…). Mesmo que a senha vaze, ninguém entra sem o celular.</p>
    ${raw(s.required ? '' : '<p class="hint">A política de segurança <b>não exige</b> 2FA para o seu perfil. Ative só se quiser essa proteção extra: depois disso, todo login (inclusive em TVs) vai pedir o código do celular.</p>')}
    <div class="row-actions" style="display:flex;gap:.5rem;flex-wrap:wrap">
      <button class="btn primary" id="start">Configurar agora</button>
      ${raw(s.required ? '' : '<a class="btn ghost" href="/dashboards">Voltar aos dashboards</a>')}
    </div>
    <div id="enroll"></div>`;
  $('#start').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    try {
      const r = await post('/api/me/2fa/setup');
      ev.target.closest('.row-actions').hidden = true;
      $('#enroll').innerHTML = html`
        <ol class="steps-list">
          <li>Abra o aplicativo autenticador e escaneie o QR code:
            <div class="qr-box">${raw(qrSvg(r.uri))}</div>
            <details><summary class="small">Não consegue escanear? Digite a chave manualmente</summary>
              <p class="mono secret-key">${r.secret.replace(/(.{4})/g, '$1 ').trim()}</p>
              <p class="hint">Tipo: baseado em tempo (TOTP), 6 dígitos, 30 segundos.</p></details></li>
          <li>Digite o código de 6 dígitos mostrado pelo aplicativo:
            <div class="input-group" style="max-width:360px;margin-top:.4rem">
              <input id="confirm-code" class="mono otp-input" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="000000">
              <button class="btn primary" id="confirm">Ativar</button></div></li>
        </ol>`;
      const input = $('#confirm-code');
      input.focus();
      const confirm = (btn) => withLoading(btn, async () => {
        try {
          const res = await post('/api/me/2fa/enable', { code: input.value.trim() });
          body.innerHTML = html`<h3>Verificação em duas etapas <span class="pill ok">ativa</span></h3>
            ${raw(codesBlock(res.recovery_codes))}
            <button class="btn primary" id="done">Já guardei os códigos</button>`;
          bindCodes(res.recovery_codes);
          $('#done').onclick = () => { location.href = params.get('next') || '/dashboards'; };
        } catch (e) { toast(e.message, 'err'); input.select(); }
      });
      $('#confirm').onclick = (e) => confirm(e.currentTarget);
      input.addEventListener('keydown', (e) => { if (e.key === 'Enter') confirm($('#confirm')); });
    } catch (e) { toast(e.message, 'err'); }
  });
}

if (params.get('low_codes')) toast('Você usou um código de recuperação. Gere novos códigos se restarem poucos.', 'info', 8000);
render().catch((e) => { body.innerHTML = `<div class="alert error">${esc(e.message)}</div>`; });
