// Admin → "Certificado/HTTPS" (Super Admin): envio do certificado do domínio e da chave
// privada. O PHP valida e guarda no banco; o agente root (bin/tls-agent.php) aplica no Apache.
import { get, ApiError } from '../lib/api.js';
import { $, html, raw, toast, withLoading, confirmDialog } from '../lib/ui.js';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
const ACCEPT = '.pem,.crt,.cer,.key,.der,application/x-pem-file,application/x-x509-ca-cert';
const fmtDay = (iso) => (iso ? new Date(iso).toLocaleDateString('pt-BR') : '—');

/** POST multipart or empty body with CSRF; same errors as lib/api.js. */
async function send(url, form) {
  const res = await fetch(url, {
    method: 'POST', credentials: 'same-origin', body: form || new FormData(),
    headers: { Accept: 'application/json', 'X-CSRF-Token': csrf() },
  }).catch(() => { throw new ApiError('Falha de rede: servidor indisponível.', 0, null); });
  const data = (res.headers.get('content-type') || '').includes('application/json') ? await res.json().catch(() => null) : null;
  if (res.status === 413 && !data) throw new ApiError('Arquivo maior que o limite aceito pelo servidor.', 413, null);
  if (!res.ok) throw new ApiError((data && data.error) || `Erro HTTP ${res.status}`, res.status, data);
  return data;
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/**
 * Status poll that survives the Apache reload. redirect: 'manual' so that, once HTTP
 * starts redirecting to the domain, we get an "opaqueredirect" answer instead of a
 * cross-origin network error. Returns {data} | {redirected: true} | {down: true}.
 */
async function poll() {
  try {
    const res = await fetch('/api/tls', { credentials: 'same-origin', redirect: 'manual', cache: 'no-store', headers: { Accept: 'application/json' } });
    if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400)) return { redirected: true };
    if (!res.ok) return { down: true };
    return { data: await res.json() };
  } catch { return { down: true }; }
}

/**
 * Waits until the root agent reports the result of a request. Applying a certificate
 * reloads Apache and can take this address away from the page: HTTP starts redirecting
 * to the domain, and over HTTPS by IP the browser drops the connection because the
 * certificate changed. The CSP (connect-src 'self') forbids checking the domain from
 * here, so the page then opens https://<domain>, whose tab shows the real state.
 */
async function waitFor(id, domain, timeoutMs = 60000) {
  const end = Date.now() + timeoutMs;
  let lost = 0;
  while (Date.now() < end) {
    await sleep(1500);
    const r = await poll();
    if (r.data) {
      lost = 0;
      const res = r.data.agent?.results?.find((x) => x.id === id);
      if (res) return res;
      continue;
    }
    lost += 1;
    if (domain && r.redirected) {
      return { ok: true, moved: true, message: `HTTPS ativo para ${domain}. O HTTP já redireciona para o domínio.` };
    }
    if (domain && lost >= 4) {
      return { ok: true, moved: true, message: `O Apache recarregou com o certificado novo. Abrindo https://${domain} para confirmar.` };
    }
  }
  return null;
}

async function act(url, form, okText, domainHint) {
  const sent = await send(url, form);
  const domain = sent.domain || domainHint;
  const res = await waitFor(sent.request_id, domain);
  if (!res) {
    toast('O pedido foi registrado, mas a confirmação demorou. Recarregue a página em alguns segundos para ver o estado atual.', 'warn', 10000);
    return null;
  }
  toast(res.ok ? (okText || res.message) : res.message, res.ok ? 'ok' : 'err', res.ok ? 6000 : 12000);
  return res.ok ? { domain, moved: !!res.moved } : null;
}

/** Re-renders, but a page that lost this address (Apache just reloaded) is not an error. */
async function refresh(body) {
  for (let i = 0; i < 5; i += 1) {
    try { await renderCertificate(body); return; } catch { await sleep(1500); }
  }
  toast('Não foi possível recarregar o estado. Recarregue a página.', 'warn', 8000);
}

function goToDomain(body, domain) {
  if (location.protocol === 'https:' && location.hostname === domain) return false;
  body.innerHTML = html`<div class="card"><h3>🔒 HTTPS ativo</h3>
    <p>O certificado foi aplicado e o acesso agora é por <b class="mono">https://${domain}</b>. Abrindo o endereço novo… (talvez seja preciso entrar de novo)</p>
    <p><a class="btn primary" href="https://${domain}/admin#certificate">Abrir https://${domain}</a></p></div>`;
  setTimeout(() => { location.href = `https://${domain}/admin#certificate`; }, 2500);
  return true;
}

function fileField(name, label, hint) {
  return html`<label>${label}
    <input type="file" name="${name}" accept="${ACCEPT}">
    <span class="hint">${hint}</span></label>`;
}

export async function renderCertificate(body) {
  const d = await get('/api/tls');
  const c = d.certificate;
  const agent = d.agent;
  const listening = !!agent?.https_listening;
  const expiring = c && c.days_left < 30;
  const canAct = d.available && agent?.supported !== false;
  const suggested = c?.domain || (/[a-z]/i.test(d.current_host) && d.current_host.includes('.') ? d.current_host : '');

  let current;
  if (c) {
    const state = c.removing ? '<span class="pill warn">removendo…</span>'
      : !d.in_sync ? '<span class="pill warn">não aplicado neste servidor</span>'
        : listening ? '<span class="pill ok">HTTPS ativo</span>' : '<span class="pill warn">Apache sem a porta 443</span>';
    current = html`
      <div class="tls-head">
        <span class="tls-shield ${raw(d.in_sync && listening && !expiring ? 'ok' : 'warn')}">${raw(d.in_sync && listening && !expiring ? '🛡️' : '⚠️')}</span>
        <a class="mono tls-url" href="https://${c.domain}/admin#certificate">https://${c.domain}</a> ${raw(state)}
      </div>
      <div class="tls-grid">
        <div>Emitido por: <b>${c.issuer}</b></div>
        <div>Validade: <b>${fmtDay(c.not_before)} a ${fmtDay(c.not_after)}</b>
          <span class="${raw(expiring ? 'warn-text' : 'muted')}">(${c.days_left >= 0 ? `${c.days_left} dias restantes` : `vencido há ${-c.days_left} dias`})</span></div>
        <div>Nomes cobertos: <b class="mono">${c.names.join(', ')}</b></div>
        <div>Enviado por ${c.uploaded_by || '—'} em ${fmtDay(c.uploaded_at)}</div>
        <div>Cadeia: <b>${c.chain_length} certificado(s)</b></div>
        <div class="tls-fp mono">SHA-256 ${c.fingerprint_sha256}</div>
      </div>
      ${raw(!d.in_sync && !c.removing ? '<p class="warn-text small">O certificado salvo no banco não é o que está no Apache deste servidor (reinstalação, troca de servidor ou falha anterior). Use “Aplicar novamente”.</p>' : '')}
      ${raw(expiring ? '<p class="warn-text small">O certificado vence em menos de 30 dias: envie o novo abaixo.</p>' : '')}
      <div class="tls-actions">
        <button class="btn" id="tls-apply" ${raw(canAct ? '' : 'disabled')}>🔄 Aplicar novamente</button>
        <button class="btn ghost" id="tls-remove" ${raw(canAct ? '' : 'disabled')}>🗑️ Remover certificado</button>
      </div>`;
  } else {
    current = html`<div class="tls-head"><span class="tls-shield warn">⚠️</span>
      Nenhum certificado enviado. O servidor usa a configuração da instalação${d.current_https ? ' (certificado autoassinado ou o informado no install.sh)' : ''}.</div>`;
  }

  body.innerHTML = html`
    <div class="card">
      <h3>🔒 Domínio & HTTPS</h3>
      <p class="small muted">Envie o certificado do domínio e a chave privada. O OpenGraph valida os arquivos, ativa HTTPS na porta 443 e redireciona
        todo acesso HTTP para o domínio. O certificado fica gravado no banco da aplicação e volta sozinho numa reinstalação que use o mesmo banco.</p>

      ${raw(!d.available ? html`<div class="alert warn">O envio de certificado pelo painel ainda não está instalado neste servidor. Rode a atualização
        (Administração → Segurança e Atualizações → “Atualizar agora”) ou, no servidor:
        <div class="input-group"><input class="mono" readonly value="curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh | sudo bash"></div></div>` : '')}
      ${raw(d.available && !agent ? '<div class="alert warn">O serviço do servidor ainda não respondeu nenhuma vez. Verifique: <span class="mono">systemctl status opengraph-tls.path</span></div>' : '')}
      ${raw(agent && agent.supported === false ? html`<div class="alert warn">${agent.unsupported_reason}</div>` : '')}
      ${raw(d.behind_proxy ? '<div class="alert warn">Este servidor foi instalado atrás de um proxy (Cloudflare/NAT). Ao ativar o certificado, o Apache passa a atender direto em HTTPS na porta 443 (com HTTP na 80 redirecionando). Se a Cloudflare acessa o servidor por outra porta em HTTP, mude o SSL dela para “Full (strict)”.</div>' : '')}
      ${raw(d.pending ? html`<div class="alert">Aplicando o certificado de <b class="mono">${d.pending.domain}</b>…</div>` : '')}

      <div class="tls-current">${raw(current)}</div>

      <h3 class="tls-sub">${c ? 'Trocar certificado' : 'Ativar HTTPS'}</h3>
      <form class="form" id="tls-form">
        <label>Domínio <input name="domain" class="mono" required maxlength="253" placeholder="noc.empresa.com" value="${suggested}">
          <span class="hint">O DNS do domínio precisa apontar para este servidor e a porta 443 precisa estar liberada.</span></label>
        <div class="tls-files">
          ${raw(fileField('certificate', 'Certificado', 'PEM ou CRT. Pode ser o fullchain (certificado + intermediários).'))}
          ${raw(fileField('private_key', 'Chave privada', 'PEM/KEY sem senha.'))}
          ${raw(fileField('chain', 'Cadeia intermediária (opcional)', 'Só se o certificado acima não incluir os intermediários.'))}
        </div>
        <div><button class="btn primary" type="submit" id="tls-send" disabled>⬆️ Validar e ativar HTTPS</button></div>
      </form>
    </div>`;

  const form = $('#tls-form', body);
  const sendBtn = $('#tls-send', body);
  const ready = () => { sendBtn.disabled = !canAct || !form.domain.value.trim() || !form.certificate.files.length || !form.private_key.files.length; };
  form.addEventListener('input', ready);
  form.addEventListener('change', ready);
  ready();

  form.onsubmit = (ev) => {
    ev.preventDefault();
    withLoading(sendBtn, async () => {
      const fd = new FormData();
      fd.append('domain', form.domain.value.trim());
      fd.append('certificate', form.certificate.files[0]);
      fd.append('private_key', form.private_key.files[0]);
      if (form.chain.files.length) fd.append('chain', form.chain.files[0]);
      let ok = null;
      try { ok = await act('/api/tls', fd, null, form.domain.value.trim().toLowerCase()); } catch (e) { toast(e.message, 'err', 9000); }
      if (ok && goToDomain(body, ok.domain)) return;
      await refresh(body);
    });
  };

  const applyBtn = $('#tls-apply', body);
  if (applyBtn) {
    applyBtn.onclick = () => withLoading(applyBtn, async () => {
      let ok = null;
      try { ok = await act('/api/tls/apply', null, 'Certificado aplicado novamente no Apache.', c.domain); } catch (e) { toast(e.message, 'err', 9000); }
      if (ok && ok.moved && goToDomain(body, ok.domain)) return;
      await refresh(body);
    });
  }
  const removeBtn = $('#tls-remove', body);
  if (removeBtn) {
    removeBtn.onclick = async () => {
      if (!(await confirmDialog(`Remover o certificado de ${c.domain}? O Apache volta à configuração da instalação (o certificado autoassinado ou o informado no install.sh), e o navegador vai mostrar o aviso de site não seguro.`, { okText: 'Remover certificado' }))) return;
      withLoading(removeBtn, async () => {
        try { await act('/api/tls/remove'); } catch (e) { toast(e.message, 'err', 9000); }
        await refresh(body);
      });
    };
  }
}
