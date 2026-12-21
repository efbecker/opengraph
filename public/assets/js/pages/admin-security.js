// Admin → "Segurança e Atualizações" (Super Admin).
import { get, post, put } from '../lib/api.js';
import { $, esc, html, raw, toast, withLoading, fmtDate, modal } from '../lib/ui.js';

const LEVEL = {
  crit: ['err', 'Crítico'],
  warn: ['warn', 'Atenção'],
  info: ['', 'Info'],
  ok: ['ok', 'OK'],
};

function checkRow(c) {
  const [cls, label] = LEVEL[c.level] || ['', c.level];
  return html`<li class="sec-check lvl-${c.level}">
    <span class="pill ${cls}">${label}</span>
    <div><b>${c.title}</b> <small class="muted">· ${c.area}</small>
      ${raw(c.detail ? html`<div class="small muted">${c.detail}</div>` : '')}
      ${raw(c.fix ? html`<div class="small sec-fix">Como resolver: <span class="${/^(sudo|curl|journalctl) /.test(c.fix) ? 'mono' : ''}">${c.fix}</span></div>` : '')}
    </div></li>`;
}

async function loadUpdates(box, refresh = false) {
  box.innerHTML = '<p class="muted">Consultando o GitHub…</p>';
  try {
    const u = await get('/api/security/updates' + (refresh ? '?refresh=1' : ''));
    if (u.error) {
      box.innerHTML = html`<div class="alert warn">Não foi possível verificar: ${u.error}</div>`;
      return;
    }
    const state = u.status === 'identical' || (u.status === 'behind' && !u.behind_by)
      ? '<span class="pill ok">atualizado</span>'
      : u.status === 'unknown'
        ? '<span class="pill warn">versão instalada desconhecida</span>'
        : `<span class="pill warn">${u.behind_by} atualização(ões) disponível(is)</span>`;
    const commits = (u.status === 'unknown' || u.behind_by) ? u.commits : [];
    box.innerHTML = html`
      <p>${raw(state)} <small class="muted">Repositório ${u.repo} · ${u.ref} · verificado ${fmtDate(u.checked_at * 1000)}${u.cached ? ' (cache)' : ''}</small></p>
      ${raw(u.status === 'unknown' ? '<p class="hint">Esta instalação é anterior ao registro de versão. Rode a atualização uma vez (repetindo as opções usadas na instalação, ex.: --domain … --behind-proxy) para o painel passar a comparar com o GitHub. Depois disso as opções ficam salvas.</p>' : '')}
      ${raw(commits.length ? html`<ul class="commit-list">${raw(commits.map((c) => html`<li><a href="${c.url}" target="_blank" rel="noopener noreferrer" class="mono">${c.sha}</a> ${c.message} <small class="muted">${fmtDate(c.date)}</small></li>`).join(''))}</ul>` : '')}`;
  } catch (e) {
    box.innerHTML = html`<div class="alert error">${e.message}</div>`;
  }
}

// ----------------------------------------------------------------- "Atualizar agora"
let pollTimer = null;
const UPD_STATE = {
  idle: ['', 'pronto'],
  pending: ['warn', 'aguardando o serviço'],
  running: ['warn', 'atualizando…'],
  ok: ['ok', 'última atualização concluída'],
  failed: ['err', 'última atualização falhou'],
};

function shortSha(c) { return c ? String(c).slice(0, 7) : '?'; }

function renderSelfUpdate(box, st, cmd) {
  if (!st.available) {
    box.innerHTML = html`<p class="small">A atualização pelo painel ainda não está instalada neste servidor. Rode o comando abaixo no servidor <b>uma última vez</b>; depois disso o botão <b>Atualizar agora</b> aparece aqui.</p>`;
    return;
  }
  const busy = st.state === 'pending' || st.state === 'running';
  const [cls, label] = UPD_STATE[st.state] || ['', st.state];
  const when = st.state === 'running' ? `desde ${fmtDate(st.started_at)}`
    : st.finished_at ? `em ${fmtDate(st.finished_at)}` : st.requested_at ? `pedido em ${fmtDate(st.requested_at)}` : '';
  const change = st.from_commit && st.to_commit && st.state === 'ok'
    ? (st.from_commit === st.to_commit ? ' · já estava na versão mais recente' : ` · ${shortSha(st.from_commit)} → ${shortSha(st.to_commit)}`) : '';
  box.innerHTML = html`
    <div class="upd-row">
      <button class="btn primary" id="upd-run" ${raw(busy || !st.has_2fa ? 'disabled' : '')} ${raw(!st.has_2fa && !busy ? 'title="Exige a verificação em duas etapas (2FA) ativa na sua conta"' : '')}>${busy ? 'Atualizando…' : st.has_2fa ? 'Atualizar agora' : '🔒 Atualizar agora (requer 2FA)'}</button>
      <span><span class="pill ${cls}">${label}</span> <small class="muted">${when}${st.requested_by ? ' · por ' + st.requested_by : ''}${change}</small></span>
    </div>
    ${raw(!st.has_2fa ? '<div class="alert warn">O botão fica bloqueado porque a sua conta ainda não tem a verificação em duas etapas (2FA): a atualização pelo painel pede um código do app autenticador. <a href="/account/security?next=%2Fadmin%23security">Ativar o 2FA agora</a> (menu do usuário → Segurança da conta) e depois volte aqui. Sem 2FA, use o comando do terminal abaixo.</div>' : '')}
    ${raw(st.stuck ? '<div class="alert warn">O pedido foi registrado, mas o serviço do servidor não o executou ainda. Verifique com <span class="mono">systemctl status opengraph-update.path</span> ou rode o comando abaixo no servidor.</div>' : '')}
    ${raw(st.state === 'failed' ? html`<div class="alert error">${st.message || 'A atualização falhou.'} O OpenGraph continua na versão anterior ou parcialmente atualizado: veja o log e, se preciso, rode o comando abaixo no servidor.</div>` : '')}
    ${raw(st.log ? html`<details ${raw(busy || st.state === 'failed' ? 'open' : '')}><summary class="small">Log da ${busy ? 'atualização em andamento' : 'última atualização'}</summary><pre class="console upd-log" id="upd-log">${st.log}</pre></details>` : '')}`;
  const log = $('#upd-log');
  if (log) log.scrollTop = log.scrollHeight;
  const run = $('#upd-run');
  if (run && !run.disabled) run.onclick = () => askCode(box, cmd);
}

function askCode(box, cmd) {
  const m = modal({
    title: 'Atualizar o OpenGraph',
    body: html`<form class="form" id="upd-form">
      <p>O servidor vai baixar a versão mais recente do GitHub e reinstalar com as mesmas opções (o banco é migrado automaticamente).
        O site pode ficar indisponível por alguns segundos enquanto o PHP e o Apache reiniciam. Um backup antes é recomendado.</p>
      <label>Código do app autenticador (2FA)
        <input name="code" class="mono otp-input" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="000000" required></label>
    </form>`,
    footer: '<button class="btn ghost" data-act="no">Cancelar</button><button class="btn primary" data-act="yes">Atualizar</button>',
  });
  const form = m.el.querySelector('#upd-form');
  const send = (btn) => withLoading(btn, async () => {
    try {
      const st = await post('/api/security/self-update', { code: form.code.value.trim() });
      m.close();
      toast('Atualização solicitada. Acompanhe o log abaixo.', 'ok');
      renderSelfUpdate(box, { ...st, has_2fa: true }, cmd);
      startPolling(box, cmd);
    } catch (e) { toast(e.message, 'err'); form.code.select(); }
  });
  const yes = m.el.querySelector('[data-act=yes]');
  m.el.querySelector('[data-act=no]').onclick = () => m.close();
  yes.onclick = () => send(yes);
  form.onsubmit = (e) => { e.preventDefault(); send(yes); };
}

function startPolling(box, cmd) {
  clearTimeout(pollTimer);
  let wasBusy = true;
  let misses = 0;
  const tick = async () => {
    if (!document.body.contains(box)) return;
    try {
      const st = await get('/api/security/self-update');
      misses = 0;
      renderSelfUpdate(box, st, cmd);
      const busy = st.state === 'pending' || st.state === 'running';
      if (wasBusy && !busy) {
        toast(st.state === 'ok' ? 'OpenGraph atualizado. Recarregando…' : 'A atualização falhou. Veja o log.', st.state === 'ok' ? 'ok' : 'err', 6000);
        // New JS/CSS were deployed: reload to use them.
        if (st.state === 'ok') setTimeout(() => location.reload(), 2500);
        return;
      }
      wasBusy = busy;
    } catch {
      misses++; // PHP-FPM/Apache restart during the update: keep trying.
    }
    if (misses < 120) pollTimer = setTimeout(tick, 3000);
  };
  pollTimer = setTimeout(tick, 2000);
}

async function loadSelfUpdate(box, cmd) {
  try {
    const st = await get('/api/security/self-update');
    renderSelfUpdate(box, st, cmd);
    if (st.state === 'pending' || st.state === 'running') startPolling(box, cmd);
  } catch (e) {
    box.innerHTML = html`<div class="alert warn">${e.message}</div>`;
  }
}

export async function renderSecurity(body) {
  const s = await get('/api/security/status');
  const sum = s.summary;
  const groups = {};
  s.checks.forEach((c) => { (groups[c.area] ||= []).push(c); });
  const updates = s.host?.updates || [];

  body.innerHTML = html`
    <div class="sec-summary">
      <div class="stat ${sum.crit ? 'bad' : ''}"><b>${sum.crit}</b><span>crítico(s)</span></div>
      <div class="stat ${sum.warn ? 'warnish' : ''}"><b>${sum.warn}</b><span>atenção</span></div>
      <div class="stat good"><b>${sum.ok}</b><span>ok</span></div>
      <button class="btn ghost sm" id="sec-reload">Reverificar</button>
    </div>

    <div class="card"><h3>Atualizações do OpenGraph</h3>
      <div id="sec-updates"></div>
      <div id="sec-selfupdate"></div>
      <details class="upd-manual" ${raw(s.release?.web_update ? '' : 'open')}><summary class="small">Atualizar pelo terminal do servidor</summary>
        <p class="small">As opções da instalação anterior são lembradas; o banco é migrado automaticamente.</p>
        <div class="input-group"><input class="mono" readonly value="${s.update_command}" id="upd-cmd"><button class="btn ghost" id="copy-upd">Copiar</button></div>
      </details>
      <div style="margin-top:.6rem"><button class="btn ghost sm" id="check-upd">Verificar novas versões</button></div>
    </div>

    <div class="card"><h3>Verificação de segurança</h3>
      ${raw(Object.entries(groups).map(([area, list]) => html`<h4 class="sec-area">${area}</h4><ul class="sec-checks">${raw(list.map(checkRow).join(''))}</ul>`).join(''))}
    </div>

    <div class="card"><h3>Política de verificação em duas etapas (2FA)</h3>
      <form class="form" id="sec-policy">
        <label class="inline"><input type="checkbox" name="require_2fa_admins" ${raw(s.settings.require_2fa_admins ? 'checked' : '')}> Exigir 2FA para administradores (Super Admin e Client Admin)</label>
        <label class="inline"><input type="checkbox" name="require_2fa_viewers" ${raw(s.settings.require_2fa_viewers ? 'checked' : '')}> Exigir 2FA também para NOC Viewers</label>
        <p class="hint">Por padrão o 2FA é opcional: ninguém é obrigado a configurar no primeiro acesso. Para exigir de um usuário específico (por exemplo, um usuário de cliente), marque "Exigir verificação em duas etapas" no cadastro dele em Usuários. As opções acima exigem de um perfil inteiro.
          Quem ainda não configurou é levado para a tela de configuração no próximo acesso. TVs em modo kiosk costumam usar contas NOC Viewer: exigir 2FA delas obriga digitar um código a cada login.</p>
        <div><button class="btn primary" type="submit">Salvar política</button></div>
      </form>
    </div>

    <div class="card"><h3>Pacotes do Debian com atualização</h3>
      ${raw(s.host ? html`<p class="small muted">Coletado em ${fmtDate(s.host.generated_at)}${s.host.apt_checked_at ? ' · listas do apt de ' + fmtDate(s.host.apt_checked_at) : ''}.</p>
        ${raw(updates.length ? html`<div class="table-wrap"><table class="table"><thead><tr><th>Pacote</th><th>Instalado</th><th>Disponível</th><th>Origem</th></tr></thead><tbody>
          ${raw(updates.map((p) => html`<tr><td class="mono">${p.name}</td><td class="mono small">${p.current || ''}</td><td class="mono small">${p.candidate}</td>
            <td>${raw(p.security ? '<span class="pill err">segurança</span>' : `<span class="small muted">${esc(p.suite || '')}</span>`)}</td></tr>`).join(''))}</tbody></table></div>`
          : '<p class="muted">Tudo atualizado.</p>')}` : '<p class="muted">O agente de status do servidor ainda não está instalado. Rode o install.sh atualizado.</p>')}
    </div>

    <div class="card"><h3>Versões</h3>
      <table class="table"><tbody>${raw(s.versions.map((v) => html`<tr><td>${v.name}</td><td class="mono small">${v.version}</td><td class="small muted">${v.note || ''}</td></tr>`).join(''))}</tbody></table>
      ${raw(s.host?.listening?.length ? html`<h4>Portas abertas no servidor</h4><p class="small">${raw(s.host.listening.map((l) => html`<span class="badge ${l.public ? '' : 'muted'}">${l.process || '?'} ${l.public ? '' : 'local '}:${l.port}</span>`).join(' '))}</p>` : '')}
    </div>`;

  loadUpdates($('#sec-updates'));
  loadSelfUpdate($('#sec-selfupdate'), s.update_command);
  $('#check-upd').onclick = (ev) => withLoading(ev.currentTarget, () => loadUpdates($('#sec-updates'), true));
  $('#copy-upd').onclick = async () => {
    try { await navigator.clipboard.writeText(s.update_command); toast('Comando copiado.', 'ok'); } catch { $('#upd-cmd').select(); }
  };
  $('#sec-reload').onclick = () => renderSecurity(body);
  const f = $('#sec-policy');
  f.onsubmit = (e) => {
    e.preventDefault();
    withLoading(f.querySelector('button'), async () => {
      try {
        await put('/api/security/settings', {
          require_2fa_admins: f.require_2fa_admins.checked,
          require_2fa_viewers: f.require_2fa_viewers.checked,
        });
        toast('Política salva.', 'ok');
        renderSecurity(body);
      } catch (err) { toast(err.message, 'err'); }
    });
  };
}
