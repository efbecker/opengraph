// Fetch wrapper: JSON, CSRF header, consistent errors.
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

export class ApiError extends Error {
  constructor(message, status, body) {
    super(message);
    this.status = status;
    this.body = body;
  }
}

export async function api(method, url, body, opts = {}) {
  const headers = { Accept: 'application/json', 'X-CSRF-Token': csrf() };
  const init = { method, headers, credentials: 'same-origin', signal: opts.signal };
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    init.body = JSON.stringify(body);
  }
  let res;
  try {
    res = await fetch(url, init);
  } catch (e) {
    if (e.name === 'AbortError') throw e;
    throw new ApiError('Falha de rede: servidor indisponível.', 0, null);
  }
  const ct = res.headers.get('content-type') || '';
  const data = ct.includes('application/json') ? await res.json().catch(() => null) : null;
  if (res.status === 401 && !opts.noRedirect) {
    location.href = '/login?next=' + encodeURIComponent(location.pathname + location.search);
    throw new ApiError('Sessão expirada.', 401, data);
  }
  if (!res.ok || (data && data.ok === false && !opts.allowNotOk)) {
    throw new ApiError((data && data.error) || `Erro HTTP ${res.status}`, res.status, data);
  }
  return data;
}

export const get = (url, opts) => api('GET', url, undefined, opts);
export const post = (url, body, opts) => api('POST', url, body ?? {}, opts);
export const put = (url, body, opts) => api('PUT', url, body ?? {}, opts);
export const del = (url, opts) => api('DELETE', url, undefined, opts);

/** POST that streams NDJSON lines; calls onLine(obj) for each. */
export async function streamNdjson(url, body, onLine) {
  const res = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/x-ndjson', 'X-CSRF-Token': csrf() },
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    const data = await res.json().catch(() => null);
    throw new ApiError((data && data.error) || `Erro HTTP ${res.status}`, res.status, data);
  }
  const reader = res.body.getReader();
  const dec = new TextDecoder();
  let buf = '';
  for (;;) {
    const { value, done } = await reader.read();
    if (done) break;
    buf += dec.decode(value, { stream: true });
    let i;
    while ((i = buf.indexOf('\n')) >= 0) {
      const line = buf.slice(0, i).trim();
      buf = buf.slice(i + 1);
      if (!line) continue;
      try { onLine(JSON.parse(line)); } catch { /* padding / partial */ }
    }
  }
  if (buf.trim()) { try { onLine(JSON.parse(buf)); } catch { /* ignore */ } }
}
