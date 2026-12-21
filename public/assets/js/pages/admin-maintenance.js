// Admin → "Manutenção" (Super Admin): migrations do banco e requisitos do servidor.
// Substitui o modo manutenção da página /setup dentro da Central do Administrador.
import { get, post } from '../lib/api.js';
import { $, html, raw, toast, withLoading } from '../lib/ui.js';

export async function renderMaintenance(body, onPending = () => {}) {
  const s = await get('/setup/api/status');
  onPending(s.pending);

  body.innerHTML = html`
    <div class="card"><h3>Migrations do banco</h3>
      <p class="muted small">As atualizações aplicam as migrations sozinhas. Use o botão abaixo se alguma ficar pendente.</p>
      ${raw(s.error ? html`<div class="alert error">Não foi possível ler as migrations: ${s.error}</div>` : '')}
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Arquivo</th><th>Status</th></tr></thead>
        <tbody>${raw(s.migrations.length ? s.migrations.map((m) => html`<tr><td class="mono small">${m.file}</td>
          <td>${raw(m.applied ? '<span class="pill ok">aplicada</span>' : '<span class="pill warn">pendente</span>')}</td></tr>`).join('')
          : '<tr><td colspan="2" class="muted center">Nenhuma migration encontrada.</td></tr>')}</tbody>
      </table></div>
      <div class="row gap" style="margin-top:.8rem">
        <button class="btn primary" id="mt-migrate">${s.pending ? `Aplicar ${s.pending} migration(s) pendente(s)` : 'Verificar e aplicar migrations'}</button>
      </div>
      <pre class="console" id="mt-log" hidden style="height:auto;max-height:260px;margin-top:.8rem"></pre>
    </div>

    <div class="card"><h3>Requisitos do servidor</h3>
      <ul class="checklist">${raw(s.requirements.map((r) => html`<li class="${r.ok ? 'ok' : 'fail'}"><span class="ic">${r.ok ? '✔' : '✖'}</span>${r.label} <small class="muted">${r.detail}</small></li>`).join(''))}</ul>
    </div>

    <div class="card"><h3>Conexão com o banco de dados</h3>
      <p class="muted small">Trocar o servidor, o usuário ou a senha do PostgreSQL usa o assistente de instalação, que regrava o <span class="mono">config/.env</span>.</p>
      <a class="btn ghost" href="/setup">Abrir assistente de reconfiguração ↗</a>
    </div>`;

  $('#mt-migrate').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    const pre = $('#mt-log');
    pre.hidden = false; pre.textContent = 'Aplicando…';
    try {
      const r = await post('/setup/api/migrate');
      toast(`${r.applied.length} migration(s) aplicada(s).`, 'ok');
      await renderMaintenance(body, onPending);
      const log = $('#mt-log');
      log.hidden = false;
      log.textContent = (r.log.length ? r.log.join('\n') + '\n\n' : '') + `${r.applied.length} migration(s) aplicada(s).`;
    } catch (e) { pre.textContent = e.message; toast(e.message, 'err'); }
  });
}
