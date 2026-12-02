// Small DOM/UI helpers (no framework).

export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];

export function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** Tagged template that escapes interpolations unless wrapped in raw(). */
export function html(strings, ...vals) {
  return strings.reduce((acc, s, i) => {
    if (i === 0) return s;
    const v = vals[i - 1];
    const out = v && v.__raw !== undefined ? v.__raw
      : Array.isArray(v) ? v.map((x) => (x && x.__raw !== undefined ? x.__raw : esc(x))).join('')
      : esc(v);
    return acc + out + s;
  }, '');
}
export const raw = (s) => ({ __raw: String(s) });

export function el(markup) {
  const t = document.createElement('template');
  t.innerHTML = markup.trim();
  return t.content.firstElementChild;
}

export function toast(msg, type = 'info', ms = 4500) {
  const root = document.getElementById('toast-root') || document.body.appendChild(el('<div id="toast-root" class="toast-root"></div>'));
  const t = el(`<div class="toast ${esc(type)}" role="status">${esc(msg)}</div>`);
  root.appendChild(t);
  setTimeout(() => { t.style.opacity = '0'; t.style.transition = 'opacity .3s'; setTimeout(() => t.remove(), 300); }, ms);
}

/**
 * Opens a modal. `body` may be a string (HTML) or Node. Returns {el, close, body}.
 */
export function modal({ title, body, footer = '', wide = false, onClose } = {}) {
  const back = el(`<div class="modal-backdrop"><div class="modal ${wide ? 'wide' : ''}" role="dialog" aria-modal="true">
    <div class="modal-head"><h2>${esc(title)}</h2><button class="modal-close" aria-label="Fechar">×</button></div>
    <div class="modal-body"></div>
    ${footer ? `<div class="modal-foot">${footer}</div>` : ''}
  </div></div>`);
  const bodyEl = back.querySelector('.modal-body');
  if (typeof body === 'string') bodyEl.innerHTML = body; else if (body) bodyEl.appendChild(body);
  const close = () => { back.remove(); document.removeEventListener('keydown', onKey); onClose && onClose(); };
  const onKey = (e) => { if (e.key === 'Escape') close(); };
  back.querySelector('.modal-close').addEventListener('click', close);
  back.addEventListener('mousedown', (e) => { if (e.target === back) close(); });
  document.addEventListener('keydown', onKey);
  document.body.appendChild(back);
  setTimeout(() => back.querySelector('input:not([type=hidden]),select,textarea')?.focus(), 30);
  return { el: back, body: bodyEl, close };
}

export function confirmDialog(message, { okText = 'Confirmar', danger = true } = {}) {
  return new Promise((resolve) => {
    let done = false;
    const m = modal({
      title: 'Confirmação',
      body: `<p>${esc(message)}</p>`,
      footer: `<button class="btn ghost" data-act="no">Cancelar</button><button class="btn ${danger ? 'danger' : 'primary'}" data-act="yes">${esc(okText)}</button>`,
      onClose: () => { if (!done) resolve(false); },
    });
    m.el.querySelector('[data-act=no]').onclick = () => m.close();
    m.el.querySelector('[data-act=yes]').onclick = () => { done = true; m.close(); resolve(true); };
  });
}

export function formData(form) {
  const o = {};
  for (const elx of form.elements) {
    if (!elx.name || elx.disabled) continue;
    if (elx.type === 'checkbox') o[elx.name] = elx.checked;
    else if (elx.type === 'radio') { if (elx.checked) o[elx.name] = elx.value; }
    else if (elx.multiple) o[elx.name] = [...elx.selectedOptions].map((x) => x.value);
    else o[elx.name] = elx.value;
  }
  return o;
}

export async function withLoading(btn, fn) {
  btn?.classList.add('loading');
  if (btn) btn.disabled = true;
  try { return await fn(); } finally { btn?.classList.remove('loading'); if (btn) btn.disabled = false; }
}

export function fmtDate(v) {
  if (!v) return '—';
  const d = new Date(v);
  return isNaN(d) ? String(v) : d.toLocaleString('pt-BR');
}

export function passwordScore(pw) {
  let s = 0;
  if (pw.length >= 12) s++;
  if (pw.length >= 16) s++;
  if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) s++;
  if (/\d/.test(pw)) s++;
  if (/[^A-Za-z0-9]/.test(pw)) s++;
  return Math.min(4, s);
}

export function bindPasswordMeter(input, meter) {
  const colors = ['#ef4444', '#f97316', '#f59e0b', '#84cc16', '#22c55e'];
  input.addEventListener('input', () => {
    const s = passwordScore(input.value);
    meter.style.width = `${(s + 1) * 20}%`;
    meter.style.background = colors[s];
  });
}

export function generatePassword(len = 24) {
  const a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%*-_=+';
  const buf = new Uint32Array(len);
  crypto.getRandomValues(buf);
  return [...buf].map((n) => a[n % a.length]).join('');
}
