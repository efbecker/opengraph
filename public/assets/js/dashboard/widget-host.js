// Hosts a widget inside a sandboxed iframe and talks to it via postMessage.
//
// Isolation model: sandbox="allow-scripts" WITHOUT allow-same-origin gives the
// panel an opaque origin, so panel code (written by dashboard editors) cannot
// read cookies, call the OpenGraph API, or touch the parent DOM. CSS is fully
// encapsulated per panel (stronger than Shadow DOM / scoped prefixes).

const listeners = new Map(); // contentWindow -> host

window.addEventListener('message', (e) => {
  const host = listeners.get(e.source);
  if (!host) return;
  const msg = e.data || {};
  if (msg.type === 'og:ready') host._onReady();
  else if (msg.type === 'og:error') host.onError?.(msg.message);
  else if (msg.type === 'og:key' && ['Escape', 'F11', 'ArrowLeft', 'ArrowRight', ' '].includes(msg.key)) window.dispatchEvent(new CustomEvent('og:panel-key', { detail: msg.key }));
  else if (msg.type === 'og:activity') window.dispatchEvent(new Event('og:panel-activity'));
  else if (msg.type === 'og:click') window.dispatchEvent(new Event('og:panel-click'));
});

export class WidgetHost {
  constructor(container, { onError } = {}) {
    this.container = container;
    this.onError = onError;
    this.ready = false;
    this.pending = null;
    this.code = { html: '', css: '', js: '' };
    this.data = null;
    this.meta = {};
    this.iframe = document.createElement('iframe');
    this.iframe.setAttribute('sandbox', 'allow-scripts');
    this.iframe.setAttribute('referrerpolicy', 'no-referrer');
    this.iframe.setAttribute('loading', 'eager');
    this.iframe.setAttribute('title', 'Painel');
    this.iframe.src = '/sandbox/widget';
    container.appendChild(this.iframe);
    listeners.set(this.iframe.contentWindow, this);
  }

  _post(msg) {
    if (!this.ready) { this.pending = msg.type === 'og:init' ? msg : (this.pending || msg); return; }
    this.iframe.contentWindow?.postMessage(msg, '*');
  }

  _onReady() {
    this.ready = true;
    // (Re)send full state: covers first load and iframe reloads.
    this.iframe.contentWindow.postMessage({ type: 'og:init', code: this.code, data: this.data, meta: this.meta }, '*');
    this.pending = null;
  }

  /** Sets code (and optionally data) — re-executes the panel. */
  setCode(code, data = this.data, meta = this.meta) {
    this.code = { html: code?.html || '', css: code?.css || '', js: code?.js || '', init: code?.init || '', codeData: code?.codeData || '' };
    this.data = data;
    this.meta = meta;
    this._post({ type: 'og:init', code: this.code, data: this.data, meta: this.meta });
  }

  /** Pushes fresh data — triggers og.onUpdate callbacks only. */
  update(data, meta = this.meta) {
    this.data = data;
    this.meta = meta;
    if (!this.ready) return;
    this._post({ type: 'og:data', data, meta });
  }

  destroy() {
    listeners.delete(this.iframe.contentWindow);
    this.iframe.remove();
  }
}
