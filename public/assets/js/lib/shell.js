// Shared behaviour for authenticated pages: user menu, logout, change password.
import { post } from './api.js';
import { $, modal, toast, formData, withLoading, bindPasswordMeter } from './ui.js';

export function initShell() {
  const btn = $('#btn-user');
  const dd = $('#user-dropdown');
  if (!btn || !dd) return;
  btn.addEventListener('click', (e) => { e.stopPropagation(); dd.hidden = !dd.hidden; });
  document.addEventListener('click', () => { dd.hidden = true; });

  $('#btn-logout').addEventListener('click', async () => {
    try { await post('/api/auth/logout'); } finally { location.href = '/login'; }
  });

  $('#btn-change-password').addEventListener('click', () => {
    const m = modal({
      title: 'Alterar senha',
      body: `<form class="form" id="f-chpw">
        <label>Senha atual <input type="password" name="current_password" autocomplete="current-password" required></label>
        <label>Nova senha <input type="password" name="password" autocomplete="new-password" minlength="12" required></label>
        <div class="pw-meter"><span></span></div>
        <label>Confirmar nova senha <input type="password" name="confirm" autocomplete="new-password" required></label>
        <p class="hint">Outras sessões abertas serão encerradas.</p></form>`,
      footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar</button>',
    });
    bindPasswordMeter(m.el.querySelector('[name=password]'), m.el.querySelector('.pw-meter span'));
    m.el.querySelector('[data-x]').onclick = m.close;
    m.el.querySelector('[data-save]').onclick = (ev) => withLoading(ev.currentTarget, async () => {
      const d = formData(m.el.querySelector('form'));
      if (d.password !== d.confirm) return toast('As senhas não conferem.', 'err');
      try {
        const r = await post('/api/me/password', d);
        toast(r.message, 'ok');
        m.close();
        setTimeout(() => location.reload(), 600);
      } catch (e) { toast(e.message, 'err'); }
    });
  });
}
