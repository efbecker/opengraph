// /setup — installation wizard with live provisioning log.
import { post, get, streamNdjson } from '../lib/api.js';
import { $, $$, esc, formData, toast, withLoading } from '../lib/ui.js';

const wizard = $('#wizard');
let step = 1;

function show(n) {
  step = n;
  $$('.step', wizard).forEach((s) => { s.hidden = Number(s.dataset.step) !== n; });
  $$('#stepper li').forEach((li) => {
    const k = Number(li.dataset.step);
    li.classList.toggle('active', k === n);
    li.classList.toggle('done', k < n);
  });
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

const token = () => $('#setup_token')?.value || '';
const mode = () => $('input[name=mode]:checked').value;

$$('input[name=mode]').forEach((r) => r.addEventListener('change', () => {
  $('#form-existing').hidden = mode() !== 'existing';
  $('#form-provision').hidden = mode() !== 'provision';
  if ($('#form-local')) $('#form-local').hidden = mode() !== 'local';
}));

const authSel = $('#form-provision [name=auth_method]');
authSel.addEventListener('change', () => {
  const key = authSel.value === 'key';
  $$('.auth-key').forEach((x) => { x.hidden = !key; });
  $$('.auth-password').forEach((x) => { x.hidden = key; });
});

$('#btn-gen-pw').addEventListener('click', async () => {
  try {
    const r = await get('/setup/api/generate-password');
    $('#form-provision [name=db_password]').value = r.password;
  } catch (e) { toast(e.message, 'err'); }
});

$('#btn-test-db').addEventListener('click', (ev) => withLoading(ev.currentTarget, async () => {
  const out = $('#test-db-result');
  out.textContent = 'Testando…';
  out.className = 'muted';
  try {
    const r = await post('/setup/api/test-db', { setup_token: token(), db: formData($('#form-existing')) }, { allowNotOk: true });
    if (r.ok) { out.textContent = `✔ PostgreSQL ${r.version} — ${r.latency_ms} ms`; out.className = 'pill ok'; }
    else { out.textContent = '✖ ' + r.error; out.className = 'pill err'; }
  } catch (e) { out.textContent = '✖ ' + e.message; out.className = 'pill err'; }
}));

function validateStep(n) {
  if (n === 1 && $('#setup_token') && !token()) { toast('Informe o token de instalação.', 'warn'); return false; }
  if (n === 2) {
    if (mode() === 'local') return true;
    const f = mode() === 'existing' ? $('#form-existing') : $('#form-provision');
    if (!f.reportValidity()) return false;
    if (mode() === 'provision') {
      const d = formData(f);
      if (d.auth_method === 'password' && !d.ssh_password) { toast('Informe a senha SSH.', 'warn'); return false; }
      if (d.auth_method === 'key' && !d.private_key.trim()) { toast('Cole a chave privada SSH.', 'warn'); return false; }
      if ((d.db_password || '').length < 16) { toast('Senha do banco: mínimo 16 caracteres (use "Gerar senha segura").', 'warn'); return false; }
    }
  }
  return true;
}

$$('[data-next]', wizard).forEach((b) => b.addEventListener('click', () => { if (validateStep(step)) show(step + 1); }));
$$('[data-prev]', wizard).forEach((b) => b.addEventListener('click', () => show(Math.max(1, step === 4 ? 2 : step - 1))));

function logLine(level, msg, t) {
  const c = $('#install-log');
  const ts = t !== undefined ? `<span class="t">[${String(t).padStart(5, ' ')}s]</span> ` : '';
  const prefix = { step: '▶ ', ok: '✔ ', warn: '⚠ ', error: '✖ ', done: '★ ', out: '  ', info: '· ' }[level] || '';
  c.insertAdjacentHTML('beforeend', `<div class="l-${esc(level)}">${ts}${esc(prefix + msg)}</div>`);
  c.scrollTop = c.scrollHeight;
}

$('#btn-install').addEventListener('click', async () => {
  const fa = $('#form-admin');
  const admin = formData(fa);
  const installed = wizard.dataset.installed === '1';
  if (!installed || admin.email) {
    if (!fa.reportValidity()) return;
    if (admin.password !== admin.password_confirm) return toast('As senhas do administrador não conferem.', 'err');
  }
  const body = {
    setup_token: token(),
    mode: mode(),
    app_url: admin.app_url,
    timezone: admin.timezone,
    admin: admin.email ? { name: admin.name, email: admin.email, password: admin.password } : {},
  };
  if (mode() === 'existing') body.db = formData($('#form-existing'));
  else if (mode() === 'provision') body.ssh = formData($('#form-provision'));

  show(4);
  $('#install-log').innerHTML = '';
  $('#btn-back-after-error').hidden = true;
  $('#btn-go-login').hidden = true;
  const bar = $('#install-bar');
  bar.classList.remove('err');
  bar.style.width = '3%';
  const totalSteps = { provision: 12, local: 9 }[mode()] || 4;
  let steps = 0;
  let finished = false;
  try {
    await streamNdjson('/setup/api/run', body, (l) => {
      logLine(l.level, l.msg, l.t);
      if (l.level === 'step') { steps++; bar.style.width = `${Math.min(95, (steps / totalSteps) * 100)}%`; }
      if (l.level === 'done') {
        finished = true;
        bar.style.width = '100%';
        $('#btn-go-login').hidden = false;
        $$('#stepper li').forEach((li) => li.classList.add('done'));
      }
      if (l.level === 'error') {
        finished = true;
        bar.classList.add('err');
        $('#btn-back-after-error').hidden = false;
      }
    });
    if (!finished) {
      logLine('error', 'Conexão encerrada antes do fim. Verifique o log do Apache/PHP.');
      $('#btn-back-after-error').hidden = false;
    }
  } catch (e) {
    logLine('error', e.message);
    bar.classList.add('err');
    $('#btn-back-after-error').hidden = false;
  }
});

// Installed mode (Super Admin maintenance)
$('#btn-migrate')?.addEventListener('click', (ev) => withLoading(ev.currentTarget, async () => {
  const pre = $('#migrate-log');
  pre.hidden = false;
  try {
    const r = await post('/setup/api/migrate');
    pre.textContent = r.log.join('\n') + `\n\n${r.applied.length} migration(s) aplicada(s).`;
    toast('Migrations verificadas.', 'ok');
  } catch (e) { pre.textContent = e.message; toast(e.message, 'err'); }
}));
$('#btn-reconfigure')?.addEventListener('click', () => { wizard.hidden = false; show(2); });
