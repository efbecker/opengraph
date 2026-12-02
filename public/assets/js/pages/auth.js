// /login, /forgot-password, /reset-password
import { post } from '../lib/api.js';
import { $, formData, withLoading, bindPasswordMeter } from '../lib/ui.js';

function showError(form, msg) {
  const box = form.querySelector('.form-error');
  box.textContent = msg;
  box.hidden = !msg;
}

function showSuccess(form, msg) {
  const box = form.querySelector('.form-success');
  if (!box) return;
  box.textContent = msg;
  box.hidden = !msg;
}

const login = $('#login-form');
if (login) {
  login.addEventListener('submit', (e) => {
    e.preventDefault();
    showError(login, '');
    withLoading(login.querySelector('button[type=submit]'), async () => {
      try {
        const r = await post('/api/auth/login', formData(login), { noRedirect: true });
        if (r.mfa_required) return showMfa(r.csrf);
        location.href = r.redirect || '/dashboards';
      } catch (err) {
        showError(login, err.message);
        login.querySelector('[name=password]').value = '';
        login.querySelector('[name=password]').focus();
      }
    });
  });
}

// Second step: TOTP / recovery code. The server rotated the session (and CSRF token).
const mfa = $('#mfa-form');
function showMfa(csrf) {
  if (csrf) document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', csrf);
  login.hidden = true;
  $('#forgot-link').hidden = true;
  mfa.hidden = false;
  mfa.querySelector('[name=code]').focus();
}
if (mfa) {
  mfa.addEventListener('submit', (e) => {
    e.preventDefault();
    showError(mfa, '');
    const input = mfa.querySelector('[name=code]');
    if (!input.value.trim()) return showError(mfa, 'Informe o código.');
    withLoading(mfa.querySelector('button[type=submit]'), async () => {
      try {
        const r = await post('/api/auth/mfa', { code: input.value.trim() }, { noRedirect: true });
        location.href = r.redirect || '/dashboards';
      } catch (err) {
        if (err.body?.restart) {
          showError(login, err.message);
          mfa.hidden = true; login.hidden = false; $('#forgot-link').hidden = false;
          login.querySelector('[name=password]').value = '';
          login.querySelector('[name=password]').focus();
          return;
        }
        showError(mfa, err.message);
        input.value = '';
        input.focus();
      }
    });
  });
  // Auto-submit as soon as 6 digits are typed/pasted.
  mfa.querySelector('[name=code]').addEventListener('input', (e) => {
    if (/^\d{6}$/.test(e.target.value.trim())) mfa.requestSubmit();
  });
}

const forgot = $('#forgot-form');
if (forgot) {
  forgot.addEventListener('submit', (e) => {
    e.preventDefault();
    showError(forgot, '');
    showSuccess(forgot, '');
    withLoading(forgot.querySelector('button[type=submit]'), async () => {
      try {
        const r = await post('/api/auth/forgot', formData(forgot), { noRedirect: true });
        showSuccess(forgot, r.message);
        forgot.querySelector('button[type=submit]').hidden = true;
      } catch (err) {
        showError(forgot, err.message);
      }
    });
  });
}

const reset = $('#reset-form');
if (reset) {
  bindPasswordMeter(reset.querySelector('[name=password]'), reset.querySelector('.pw-meter span'));
  reset.addEventListener('submit', (e) => {
    e.preventDefault();
    showError(reset, '');
    const d = formData(reset);
    if (d.password !== d.password_confirm) return showError(reset, 'As senhas não conferem.');
    withLoading(reset.querySelector('button[type=submit]'), async () => {
      try {
        const r = await post('/api/auth/reset', d, { noRedirect: true });
        showSuccess(reset, r.message);
        setTimeout(() => { location.href = r.redirect || '/login'; }, 1800);
      } catch (err) {
        showError(reset, err.message);
      }
    });
  });
}
