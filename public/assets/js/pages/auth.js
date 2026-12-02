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
        location.href = r.redirect || '/dashboards';
      } catch (err) {
        showError(login, err.message);
        login.querySelector('[name=password]').value = '';
        login.querySelector('[name=password]').focus();
      }
    });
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
