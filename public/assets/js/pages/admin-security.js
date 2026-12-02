// Admin → "Segurança e Atualizações" (Super Admin).
import { get, put } from '../lib/api.js';
import { $, esc, html, raw, toast, withLoading, fmtDate } from '../lib/ui.js';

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
      <p class="small">Para atualizar, rode no servidor (as opções da instalação anterior são lembradas; o banco é migrado automaticamente):</p>
      <div class="input-group"><input class="mono" readonly value="${s.update_command}" id="upd-cmd"><button class="btn ghost" id="copy-upd">Copiar</button>
        <button class="btn ghost" id="check-upd">Verificar agora</button></div>
    </div>

    <div class="card"><h3>Verificação de segurança</h3>
      ${raw(Object.entries(groups).map(([area, list]) => html`<h4 class="sec-area">${area}</h4><ul class="sec-checks">${raw(list.map(checkRow).join(''))}</ul>`).join(''))}
    </div>

    <div class="card"><h3>Política de verificação em duas etapas (2FA)</h3>
      <form class="form" id="sec-policy">
        <label class="inline"><input type="checkbox" name="require_2fa_admins" ${raw(s.settings.require_2fa_admins ? 'checked' : '')}> Exigir 2FA para administradores (Super Admin e Client Admin)</label>
        <label class="inline"><input type="checkbox" name="require_2fa_viewers" ${raw(s.settings.require_2fa_viewers ? 'checked' : '')}> Exigir 2FA também para NOC Viewers</label>
        <p class="hint">Quem ainda não configurou é levado para a tela de configuração no próximo acesso. TVs em modo kiosk costumam usar contas NOC Viewer: exigir 2FA delas obriga digitar um código a cada login.</p>
        <div><button class="btn primary" type="submit">Salvar política</button></div>
      </form>
    </div>

    <div class="card"><h3>Pacotes do Debian com atualização</h3>
      ${raw(s.host ? html`<p class="small muted">Coletado em ${fmtDate(s.host.generated_at)}${s.host.apt_checked_at ? ' · listas do apt de ' + fmtDate(s.host.apt_checked_at) : ''}.</p>
        ${raw(updates.length ? html`<table class="table"><thead><tr><th>Pacote</th><th>Instalado</th><th>Disponível</th><th>Origem</th></tr></thead><tbody>
          ${raw(updates.map((p) => html`<tr><td class="mono">${p.name}</td><td class="mono small">${p.current || ''}</td><td class="mono small">${p.candidate}</td>
            <td>${raw(p.security ? '<span class="pill err">segurança</span>' : `<span class="small muted">${esc(p.suite || '')}</span>`)}</td></tr>`).join(''))}</tbody></table>`
          : '<p class="muted">Tudo atualizado.</p>')}` : '<p class="muted">O agente de status do servidor ainda não está instalado. Rode o install.sh atualizado.</p>')}
    </div>

    <div class="card"><h3>Versões</h3>
      <table class="table"><tbody>${raw(s.versions.map((v) => html`<tr><td>${v.name}</td><td class="mono small">${v.version}</td><td class="small muted">${v.note || ''}</td></tr>`).join(''))}</tbody></table>
      ${raw(s.host?.listening?.length ? html`<h4>Portas abertas no servidor</h4><p class="small">${raw(s.host.listening.map((l) => html`<span class="badge ${l.public ? '' : 'muted'}">${l.process || '?'} ${l.public ? '' : 'local '}:${l.port}</span>`).join(' '))}</p>` : '')}
    </div>`;

  loadUpdates($('#sec-updates'));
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
