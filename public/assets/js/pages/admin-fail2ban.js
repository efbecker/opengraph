// Admin → "Fail2Ban" (Super Admin): status dos jails, IPs bloqueados, bloqueio manual,
// desbloqueio e whitelist. As ações viram pedidos que o agente root aplica (bin/fail2ban-agent.php).
import { get, post } from '../lib/api.js';
import { $, $$, html, raw, toast, withLoading, fmtDate, confirmDialog } from '../lib/ui.js';

const DURATIONS = [
  [600, '10 minutos'], [3600, '1 hora (padrão)'], [21600, '6 horas'], [86400, '24 horas'],
  [604800, '7 dias'], [2592000, '30 dias'], [0, 'Permanente'],
];
const JAIL_LABEL = {
  sshd: 'SSH: força bruta',
  opengraph: 'Login do OpenGraph',
  'opengraph-manual': 'Bloqueio manual',
  recidive: 'Reincidente',
};

let refreshTimer = null;

/** Waits until the root agent reports the result of a request (or gives up). */
async function waitFor(id, timeoutMs = 30000) {
  const end = Date.now() + timeoutMs;
  while (Date.now() < end) {
    await new Promise((r) => setTimeout(r, 1200));
    try {
      const s = await get('/api/fail2ban');
      const res = s.status?.results?.find((r) => r.id === id);
      if (res) return { res, s };
    } catch { /* keep trying */ }
  }
  return { res: null };
}

async function act(btn, url, payload, body) {
  return withLoading(btn, async () => {
    try {
      const { request_id: id } = await post(url, payload);
      const { res } = await waitFor(id);
      if (!res) toast('Pedido registrado, mas o serviço do servidor ainda não respondeu. Verifique: systemctl status opengraph-fail2ban.path', 'warn', 8000);
      else toast(res.message, res.ok ? 'ok' : 'err', res.ok ? 4500 : 8000);
      await renderFail2ban(body);
      return res?.ok;
    } catch (e) { toast(e.message, 'err'); return false; }
  });
}

function jailName(j) { return JAIL_LABEL[j] || j; }

function bannedRow(b) {
  const reason = b.manual ? (b.reason || 'Bloqueio manual') : jailName(b.jail);
  const expiry = b.permanent ? '<span class="pill err">permanente</span>'
    : b.expires_at ? html`<span class="f2b-exp">${fmtDate(b.expires_at)}</span>` : '—';
  const tries = b.failures ?? (b.bancount ?? null);
  return html`<tr>
    <td class="mono f2b-ip">${b.ip}</td>
    <td><span class="f2b-tag ${b.manual ? 'manual' : ''}">${reason}</span>
      ${raw(b.manual && b.by ? html`<div class="small muted">por ${b.by}</div>` : '')}</td>
    <td class="mono small">${b.jail}</td>
    <td class="small">${fmtDate(b.banned_at)}</td>
    <td class="small">${raw(expiry)}</td>
    <td class="center">${tries ?? '—'}${raw(b.bancount > 1 ? html` <small class="muted" title="Vezes que este IP já foi bloqueado">(${b.bancount}×)</small>` : '')}</td>
    <td class="actions-cell"><button class="btn ghost sm" data-unban="${b.ip}" data-jail="${b.jail}">🔓 Desbanir</button></td>
  </tr>`;
}

export async function renderFail2ban(body) {
  clearTimeout(refreshTimer);
  const d = await get('/api/fail2ban');
  const st = d.status;

  if (!d.available || !st) {
    body.innerHTML = html`<div class="card"><h3>Fail2Ban</h3>
      <p>O gerenciamento do fail2ban pelo painel ainda não está instalado neste servidor.</p>
      <p class="small">Rode a atualização no servidor com a opção <span class="mono">--fail2ban</span> (ou <span class="mono">--harden</span>), por exemplo:</p>
      <div class="input-group"><input class="mono" readonly value="curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh | sudo bash -s -- --fail2ban"></div>
      <p class="hint">O instalador configura o fail2ban (SSH e login do OpenGraph), cria o jail de bloqueio manual e o serviço que aplica as ações deste painel.
        ${d.available && !st ? 'O serviço já está instalado, mas ainda não gerou o primeiro status: aguarde um minuto.' : ''}</p></div>`;
    return;
  }

  const jails = Object.entries(st.jails || {});
  const banned = st.banned || [];
  const totalFailed = jails.reduce((n, [, j]) => n + (j.total_failed || 0), 0);
  const totalBanned = jails.reduce((n, [, j]) => n + (j.total_banned || 0), 0);
  const manualCount = banned.filter((b) => b.manual).length;
  const wl = st.whitelist || [];

  body.innerHTML = html`
    <div class="card f2b-hero">
      <div class="f2b-hero-text">
        <h3>🛡️ Fail2Ban
          ${raw(st.active ? '<span class="pill ok">ativo</span>' : '<span class="pill err">parado</span>')}
          ${raw(st.fail2ban_version ? html`<span class="pill">v${st.fail2ban_version}</span>` : '')}</h3>
        <p class="small muted">Bloqueio automático de força bruta (SSH e login do OpenGraph) e bloqueio manual de IPs no firewall do servidor.
          Status de ${fmtDate(st.generated_at)}${d.pending.length ? ` · ${d.pending.length} pedido(s) aguardando o serviço` : ''}.</p>
      </div>
      <button class="btn ghost sm" id="f2b-refresh">🔄 Atualizar</button>
    </div>

    ${raw(d.stale ? '<div class="alert warn">O status não é atualizado há mais de 5 minutos. Verifique o serviço no servidor: <span class="mono">systemctl status opengraph-fail2ban.timer opengraph-fail2ban.path</span></div>' : '')}
    ${raw(!st.active ? '<div class="alert error">O fail2ban não está em execução. Verifique com <span class="mono">sudo systemctl status fail2ban</span> e <span class="mono">sudo fail2ban-client -t</span>.</div>' : '')}
    ${raw(d.behind_proxy ? '<div class="alert warn">Este servidor está atrás de um proxy (Cloudflare). Para HTTP/HTTPS o servidor só enxerga os IPs do proxy, então bloquear o IP real de um visitante aqui protege o SSH e as demais portas, mas não o site. Para o site, use as regras de WAF/IP Access da Cloudflare.</div>' : '')}

    <div class="f2b-cards">
      <div class="f2b-card ${st.active ? 'good' : 'bad'}"><span>Serviço</span><b>${st.active ? 'Ativo' : 'Parado'}</b><small>${jails.length} jail(s) configurado(s)</small></div>
      <div class="f2b-card info"><span>Jails</span><b class="f2b-jails">${raw(jails.length ? jails.map(([n]) => html`<i>${n}</i>`).join(' ') : '—')}</b><small>${raw(st.manual_jail_active ? 'bloqueio manual disponível' : '<span class="warn-text">jail de bloqueio manual ausente</span>')}</small></div>
      <div class="f2b-card bad"><span>IPs bloqueados</span><b>${banned.length}</b><small>${manualCount} manual(is) · ${totalBanned} desde o início</small></div>
      <div class="f2b-card warnish"><span>Tentativas com falha</span><b>${totalFailed}</b><small>registradas pelos jails</small></div>
    </div>

    <div class="card f2b-myip">
      <span class="dot ${d.my_ip_whitelisted ? 'ok' : 'warn'}"></span>
      <span>Seu endereço IP detectado: <b class="mono">${d.my_ip}</b></span>
      ${raw(d.my_ip_whitelisted ? html`<span class="pill ok">na whitelist (${d.my_ip_whitelisted})</span>` : '<span class="pill warn">fora da whitelist</span>')}
      ${raw(d.my_ip_whitelisted ? '' : '<button class="btn primary sm" id="f2b-wl-me">+ Adicionar meu IP à whitelist</button>')}
    </div>

    <div class="card"><h3>🔒 Bloquear IP manualmente</h3>
      <form class="form f2b-ban-form" id="f2b-ban">
        <label>Endereço IP <input name="ip" class="mono" placeholder="Ex.: 198.51.100.2" required maxlength="64"></label>
        <label>Motivo do bloqueio <input name="reason" value="Bloqueio administrativo manual" maxlength="120"></label>
        <label>Duração <select name="duration">${raw(DURATIONS.map(([v, l]) => `<option value="${v}" ${v === 3600 ? 'selected' : ''}>${l}</option>`).join(''))}</select></label>
        <button class="btn danger" type="submit" ${raw(st.manual_jail_active && st.active ? '' : 'disabled')}>Aplicar bloqueio</button>
      </form>
      <p class="hint">O IP é bloqueado em todas as portas do servidor (jail <span class="mono">${st.manual_jail}</span>) e liberado automaticamente quando a duração termina.
        ${raw(st.manual_jail_active ? '' : '<br><b class="warn-text">O jail de bloqueio manual não está ativo: rode o install.sh atualizado com --fail2ban.</b>')}</p>
    </div>

    <div class="card"><div class="card-head"><h3>Lista de IPs bloqueados (${banned.length})</h3>
      <input type="search" class="sm" id="f2b-filter" placeholder="Filtrar por IP, motivo ou jail…" style="max-width:260px"></div>
      <div class="table-wrap"><table class="table f2b-table" id="f2b-table">
        <thead><tr><th>IP</th><th>Motivo / evento</th><th>Jail</th><th>Data do ban</th><th>Expiração</th><th class="center">Tentativas</th><th class="right">Ação</th></tr></thead>
        <tbody>${raw(banned.length ? banned.map(bannedRow).join('') : '<tr><td colspan="7" class="muted center">Nenhum IP bloqueado no momento.</td></tr>')}</tbody>
      </table></div>
      ${raw(st.truncated ? '<p class="hint">Lista limitada aos primeiros 2000 IPs.</p>' : '')}
    </div>

    <div class="card"><h3>Whitelist (nunca bloquear)</h3>
      <p class="small muted">Endereços e redes ignorados por todos os jails (<span class="mono">ignoreip</span>). Adicionar um IP aqui também o desbloqueia.</p>
      <div class="table-wrap"><table class="table"><thead><tr><th>IP / rede</th><th>Observação</th><th>Adicionado</th><th></th></tr></thead><tbody>
        ${raw((st.default_ignore || []).map((ip) => html`<tr><td class="mono">${ip}</td><td class="small muted">padrão (localhost)</td><td></td><td></td></tr>`).join(''))}
        ${raw(wl.map((w) => html`<tr><td class="mono">${w.ip}</td><td class="small">${w.note || ''}</td><td class="small muted">${fmtDate(w.at)}${w.by ? ' · ' + w.by : ''}</td>
          <td class="actions-cell"><button class="btn ghost sm" data-wl-del="${w.ip}">Remover</button></td></tr>`).join(''))}
      </tbody></table></div>
      <form class="form f2b-wl-form" id="f2b-wl">
        <label>IP ou rede (CIDR) <input name="ip" class="mono" placeholder="Ex.: 203.0.113.10 ou 192.168.0.0/24" required maxlength="64"></label>
        <label>Observação <input name="note" maxlength="120" placeholder="Ex.: rede do escritório"></label>
        <button class="btn" type="submit">+ Adicionar à whitelist</button>
      </form>
    </div>`;

  $('#f2b-refresh').onclick = (ev) => act(ev.currentTarget, '/api/fail2ban/refresh', {}, body);
  const me = $('#f2b-wl-me');
  if (me) me.onclick = (ev) => act(ev.currentTarget, '/api/fail2ban/whitelist', {}, body);

  const banForm = $('#f2b-ban');
  banForm.onsubmit = async (e) => {
    e.preventDefault();
    const ip = banForm.ip.value.trim();
    const dur = Number(banForm.duration.value);
    const label = DURATIONS.find(([v]) => v === dur)?.[1] || '';
    if (!(await confirmDialog(`Bloquear ${ip} em todas as portas do servidor (${label.replace(' (padrão)', '')})?`, { okText: 'Bloquear' }))) return;
    act(banForm.querySelector('button'), '/api/fail2ban/ban', { ip, reason: banForm.reason.value.trim(), duration: dur }, body);
  };

  $$('[data-unban]', body).forEach((b) => {
    b.onclick = () => act(b, '/api/fail2ban/unban', { ip: b.dataset.unban, jail: b.dataset.jail }, body);
  });

  const wlForm = $('#f2b-wl');
  wlForm.onsubmit = (e) => {
    e.preventDefault();
    act(wlForm.querySelector('button'), '/api/fail2ban/whitelist', { ip: wlForm.ip.value.trim(), note: wlForm.note.value.trim() }, body);
  };
  $$('[data-wl-del]', body).forEach((b) => {
    b.onclick = async () => {
      if (!(await confirmDialog(`Remover ${b.dataset.wlDel} da whitelist? Ele voltará a poder ser bloqueado.`, { okText: 'Remover' }))) return;
      act(b, '/api/fail2ban/whitelist/remove', { ip: b.dataset.wlDel }, body);
    };
  });

  const filter = $('#f2b-filter');
  filter.oninput = () => {
    const q = filter.value.trim().toLowerCase();
    $$('#f2b-table tbody tr', body).forEach((tr) => { tr.hidden = q !== '' && !tr.textContent.toLowerCase().includes(q); });
  };

  // Live view: re-read the status the agent writes every minute while the tab is open.
  refreshTimer = setTimeout(async function tick() {
    if (!document.body.contains(banForm)) return;
    if (document.activeElement && body.contains(document.activeElement) && document.activeElement.matches('input,select')) {
      refreshTimer = setTimeout(tick, 30000); // don't wipe what the admin is typing
      return;
    }
    try { await renderFail2ban(body); } catch { refreshTimer = setTimeout(tick, 60000); }
  }, 60000);
}
