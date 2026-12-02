// Admin → Backup (Super Admin).
import { get, put, post, del } from '../lib/api.js';
import { $, $$, html, raw, toast, withLoading, fmtDate, confirmDialog, modal } from '../lib/ui.js';

const KIND = { manual: 'Manual', scheduled: 'Agendado', safety: 'Segurança (pré-restauração)', uploaded: 'Enviado' };
const DAYS = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

function size(n) {
  if (n == null) return '—';
  const u = ['B', 'KB', 'MB', 'GB'];
  let i = 0; let f = Number(n);
  while (f >= 1024 && i < 3) { f /= 1024; i++; }
  return `${f.toFixed(i ? 1 : 0)} ${u[i]}`;
}

function statusPill(b) {
  if (b.status === 'running') return '<span class="pill">em andamento</span>';
  if (b.status === 'failed') return '<span class="pill err">falhou</span>';
  return '<span class="pill ok">OK</span>';
}

function verifyPill(v) {
  if (v === 'ok') return '<span class="pill ok" title="Integridade e restauração de teste conferidas">verificado</span>';
  if (v === 'failed') return '<span class="pill err">falhou</span>';
  if (v === 'skipped') return '<span class="pill">não verificado</span>';
  return '<span class="muted small">—</span>';
}

/** Asks for the RESTAURAR confirmation (+ password if needed). Resolves to {password} or null. */
function restoreDialog(b, needPassword) {
  return new Promise((resolve) => {
    const m = modal({
      title: 'Restaurar backup',
      body: html`<div class="alert warn"><b>Isto substitui TODOS os dados atuais do OpenGraph</b> (clientes, usuários, dashboards,
        integrações, branding, auditoria) pelo conteúdo do backup${b ? html` de ${fmtDate(b.created_at)}` : ''}.
        Um backup de segurança dos dados atuais é feito antes, e a restauração é tudo-ou-nada: se algo falhar, nada muda.</div>
        <form class="form" autocomplete="off">
          ${raw(needPassword ? '<label>Senha do backup <input type="password" name="password" autocomplete="off"></label>' : '')}
          <label>Digite <b>RESTAURAR</b> para confirmar <input name="confirm" autocomplete="off" required></label>
          <p class="hint">Depois da restauração, as sessões podem ser encerradas e será preciso entrar de novo com os usuários do backup.</p>
        </form>`,
      footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn danger" data-ok>Restaurar</button>',
      onClose: () => resolve(null),
    });
    const f = m.el.querySelector('form');
    m.el.querySelector('[data-x]').onclick = () => { m.close(); resolve(null); };
    m.el.querySelector('[data-ok]').onclick = () => {
      if (f.confirm.value.trim() !== 'RESTAURAR') { toast('Digite RESTAURAR para confirmar.', 'err'); return; }
      resolve({ confirm: 'RESTAURAR', password: f.password?.value || '' });
      m.close();
    };
  });
}

function askPassword(title) {
  return new Promise((resolve) => {
    const m = modal({
      title,
      body: '<form class="form"><label>Senha do backup <input type="password" name="password" autocomplete="off" required></label></form>',
      footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-ok>Continuar</button>',
      onClose: () => resolve(null),
    });
    m.el.querySelector('[data-x]').onclick = () => { m.close(); resolve(null); };
    m.el.querySelector('[data-ok]').onclick = () => { resolve(m.el.querySelector('[name=password]').value); m.close(); };
  });
}

function afterRestore(r) {
  const res = r.result;
  const m = modal({
    title: 'Restauração concluída',
    body: html`<p>✔ ${res.tables} tabelas e ${res.rows} registros restaurados do backup de ${fmtDate(res.backup_created_at)}.</p>
      <p class="small muted">Os dados atuais anteriores foram guardados no backup de segurança #${res.safety_id}.</p>
      ${raw(res.app_key_mismatch ? '<div class="alert warn">Este backup foi gerado em outra instalação (APP_KEY diferente): senhas das integrações Zabbix e do SMTP e o 2FA dos usuários precisarão ser cadastrados de novo.</div>' : '')}`,
    footer: '<button class="btn primary" data-reload>Recarregar</button>',
    onClose: () => location.reload(),
  });
  m.el.querySelector('[data-reload]').onclick = () => location.reload();
}

export async function renderBackup(body) {
  const d = await get('/api/backups');
  const s = d.settings;
  const sd = d.server_dump;
  const totalRows = Object.values(d.live_counts).reduce((a, b) => a + b, 0);

  body.innerHTML = html`
    <div class="card"><h3>Backup e agendamento automático</h3>
      <p class="muted small">Copia todos os dados da aplicação (clientes, usuários, 2FA, integrações Zabbix, dashboards e painéis, SMTP, branding e auditoria)
        para arquivos neste servidor em <span class="mono">${d.dir}</span>, com criptografia AES-256 opcional. Cada backup é
        <b>verificado automaticamente</b>: o arquivo é relido e restaurado num esquema temporário do PostgreSQL, comparando registro por registro.</p>
      <form class="form backup-form" id="bk-form" autocomplete="off">
        <label class="inline"><input type="checkbox" name="enabled" ${raw(s.enabled ? 'checked' : '')}> Backup automático ativado</label>
        <label>Frequência <select name="frequency">
          ${raw([['hourly', 'A cada hora'], ['daily', 'Diário'], ['weekly', 'Semanal']].map(([k, v]) => `<option value="${k}" ${s.frequency === k ? 'selected' : ''}>${v}</option>`).join(''))}</select></label>
        <label class="bk-weekday">Dia da semana <select name="weekday">${raw(DAYS.map((n, i) => `<option value="${i}" ${Number(s.weekday) === i ? 'selected' : ''}>${n}</option>`).join(''))}</select></label>
        <label>Horário (${d.timezone}) <input type="time" name="run_at" value="${s.run_at}" required></label>
        <label>Reter últimos (nº de backups) <input type="number" name="keep_count" min="1" max="365" value="${s.keep_count}" required></label>
        <label>Senha do backup (opcional)
          <input type="password" name="password" placeholder="${s.has_password ? '•••••••• (definida; deixe vazio para manter)' : 'Proteção AES-256'}" autocomplete="new-password"></label>
        ${raw(s.has_password ? '<label class="inline"><input type="checkbox" name="clear_password"> Remover a senha (próximos backups sem criptografia)</label>' : '')}
        <label class="inline"><input type="checkbox" name="verify_restore" ${raw(s.verify_restore ? 'checked' : '')}> Verificar cada backup com restauração de teste</label>
      </form>
      <div class="row-actions">
        <button class="btn primary" id="bk-save">Salvar agendamento</button>
        <button class="btn ghost" id="bk-run">▶ Rodar backup agora</button>
        <span class="small muted">${s.enabled && s.next_run ? `Próximo backup automático: ${fmtDate(s.next_run)}.` : 'Backup automático desligado.'}</span>
      </div>
      ${raw(s.has_password ? '<p class="hint">Guarde a senha em local seguro: sem ela, os backups criptografados não podem ser restaurados em outra instalação.</p>' : '')}
    </div>

    <div class="card"><h3>Restaurar de um arquivo enviado</h3>
      <p class="small">Útil para repovoar uma instalação nova a partir de um backup baixado (.ogbak).
        <b class="warn-text">Isso substitui TODOS os dados atuais da aplicação. Um backup de segurança dos dados atuais é feito antes.</b></p>
      <form class="form grid-3" id="up-form" autocomplete="off">
        <label>Arquivo de backup (.ogbak) <input type="file" name="file" accept=".ogbak,application/octet-stream" required></label>
        <label>Senha do backup (se houver) <input type="password" name="password" autocomplete="off" placeholder="Senha usada na criação"></label>
        <div><button class="btn danger" type="submit" id="up-btn">Restaurar backup enviado</button></div>
      </form>
      <p class="hint">Limite de upload: ${d.max_upload}. Para arquivos maiores: copie para o servidor e rode <span class="mono">sudo -u www-data php /var/www/opengraph/bin/app-backup.php restore ARQUIVO.ogbak</span>.</p>
    </div>

    <div class="card"><div class="card-head"><h3>Histórico de backups</h3><button class="btn ghost sm" id="bk-reload">↻ Atualizar lista</button></div>
      <div class="table-wrap"><table class="table bk-table">
        <thead><tr><th>Data/hora</th><th>Tipo</th><th>Status</th><th>Verificação</th><th>Tamanho</th><th>Mensagem</th><th class="right">Ações</th></tr></thead>
        <tbody>${raw(d.history.length ? d.history.map((b) => html`<tr>
          <td class="mono small">${fmtDate(b.created_at)}</td>
          <td>${KIND[b.kind] || b.kind}${raw(b.encrypted ? ' <span title="Criptografado (AES-256)">🔒</span>' : '')}</td>
          <td>${raw(statusPill(b))}</td>
          <td>${raw(verifyPill(b.verify_status))}</td>
          <td class="small">${size(b.size_bytes)}</td>
          <td class="small bk-msg">${b.verify_message || b.message || ''}<br><span class="muted">${b.created_by || ''}${b.duration_ms ? ` · ${(b.duration_ms / 1000).toFixed(1)} s` : ''}</span></td>
          <td class="actions-cell">${raw(b.status === 'ok' && b.filename ? html`
            <a class="btn ghost sm" href="/api/backups/${b.id}/download">Baixar</a>
            <button class="btn ghost sm" data-verify="${b.id}">Verificar</button>
            <button class="btn ghost sm" data-restore="${b.id}">Restaurar</button>` : '')}
            <button class="btn ghost sm" data-del="${b.id}" title="Excluir">✕</button></td></tr>`).join('')
          : '<tr><td colspan="7" class="muted center">Nenhum backup ainda. Clique em "Rodar backup agora".</td></tr>')}</tbody></table></div>
    </div>

    <div class="card"><h3>Backup completo do banco (pg_dump, servidor)</h3>
      ${raw(sd && sd.enabled ? html`<p class="small">Cópia completa do PostgreSQL feita pelo próprio servidor (root), diariamente às 02:30, com o <span class="mono">config/.env</span> (APP_KEY).
        Arquivos em <span class="mono">${sd.dir}</span>, retenção de ${sd.keep_days} dias. Para baixar, copie por SSH/SCP. Restauração: <span class="mono">pg_restore --clean --if-exists --no-owner</span>.</p>
        <div class="table-wrap"><table class="table"><thead><tr><th>Data/hora</th><th>Status</th><th>Verificação</th><th>Tamanho</th><th>Arquivo</th></tr></thead><tbody>
        ${raw((d.server_dumps.length ? d.server_dumps : []).map((h) => html`<tr><td class="mono small">${fmtDate(h.at)}</td>
          <td>${raw(h.status === 'ok' ? '<span class="pill ok">OK</span>' : '<span class="pill err">falhou</span>')}</td>
          <td>${raw(verifyPill(h.verify_status))} <span class="small muted">${h.verify_message || ''}</span></td>
          <td class="small">${size(h.size)}</td><td class="mono small">${h.file || h.message || ''}</td></tr>`).join('') || '<tr><td colspan="5" class="muted center">Ainda sem execuções registradas.</td></tr>')}
        </tbody></table></div>`
      : '<p class="small muted">Não configurado. Para ter também uma cópia completa do PostgreSQL (com a APP_KEY), rode o instalador com <span class="mono">--backup</span> (ou <span class="mono">--harden</span>).</p>')}
    </div>

    <div class="card"><h3>Dados atuais no banco</h3>
      <p class="small muted">${Object.keys(d.live_counts).length} tabelas, ${totalRows} registros agora. Compare com a coluna "Mensagem" do último backup verificado.</p>
      <div class="bk-counts">${raw(Object.entries(d.live_counts).map(([t, n]) => html`<span class="badge">${t}: <b>${n}</b></span>`).join(' '))}</div>
    </div>`;

  const f = $('#bk-form');
  const syncFreq = () => { $('.bk-weekday', f).hidden = f.frequency.value !== 'weekly'; };
  f.frequency.onchange = syncFreq; syncFreq();
  $('#bk-reload').onclick = () => renderBackup(body);

  $('#bk-save').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    try {
      await put('/api/backups/settings', {
        enabled: f.enabled.checked, frequency: f.frequency.value, weekday: Number(f.weekday.value), run_at: f.run_at.value,
        keep_count: Number(f.keep_count.value), password: f.password.value, clear_password: f.clear_password?.checked || false,
        verify_restore: f.verify_restore.checked,
      });
      toast('Agendamento salvo.', 'ok');
      renderBackup(body);
    } catch (e) { toast(e.message, 'err'); }
  });

  $('#bk-run').onclick = (ev) => withLoading(ev.currentTarget, async () => {
    toast('Backup em andamento… (inclui a verificação)', 'info');
    try {
      const r = await post('/api/backups/run');
      const b = r.backup;
      toast(b.verify_status === 'failed' ? `Backup criado, mas a verificação falhou: ${b.verify_message}` : `Backup concluído e ${b.verify_status === 'ok' ? 'verificado' : 'salvo'}.`, b.verify_status === 'failed' ? 'err' : 'ok', 7000);
      renderBackup(body);
    } catch (e) { toast(e.message, 'err'); renderBackup(body); }
  });

  $$('[data-verify]', body).forEach((btn) => {
    btn.onclick = () => withLoading(btn, async () => {
      const id = btn.dataset.verify;
      let r;
      try { r = await post(`/api/backups/${id}/verify`); } catch (e) {
        if (!e.body?.password_required) { toast(e.message, 'err'); return; }
        const pw = await askPassword('Senha do backup');
        if (pw === null) return;
        try { r = await post(`/api/backups/${id}/verify`, { password: pw }); } catch (e2) { toast(e2.message, 'err'); return; }
      }
      const b = r.backup;
      toast(b.verify_status === 'ok' ? b.verify_message : `Falhou: ${b.verify_message}`, b.verify_status === 'ok' ? 'ok' : 'err', 8000);
      renderBackup(body);
    });
  });

  $$('[data-restore]', body).forEach((btn) => {
    btn.onclick = async () => {
      const b = d.history.find((x) => String(x.id) === btn.dataset.restore);
      const c = await restoreDialog(b, b.encrypted && !s.has_password);
      if (!c) return;
      await withLoading(btn, async () => {
        try { afterRestore(await post(`/api/backups/${b.id}/restore`, c)); } catch (e) {
          if (e.body?.password_required) {
            const pw = await askPassword('Senha do backup');
            if (pw === null) return;
            try { afterRestore(await post(`/api/backups/${b.id}/restore`, { ...c, password: pw })); } catch (e2) { toast(e2.message, 'err', 8000); }
            return;
          }
          toast(e.message, 'err', 8000);
        }
      });
    };
  });

  $$('[data-del]', body).forEach((btn) => {
    btn.onclick = async () => {
      if (!(await confirmDialog('Excluir este backup? O arquivo é apagado do servidor.', { okText: 'Excluir' }))) return;
      try { await del(`/api/backups/${btn.dataset.del}`); toast('Backup excluído.', 'ok'); renderBackup(body); } catch (e) { toast(e.message, 'err'); }
    };
  });

  const up = $('#up-form');
  up.onsubmit = async (ev) => {
    ev.preventDefault();
    if (!up.reportValidity()) return;
    const c = await restoreDialog(null, false);
    if (!c) return;
    const fd = new FormData();
    fd.append('file', up.file.files[0]);
    fd.append('password', up.password.value);
    fd.append('confirm', c.confirm);
    await withLoading($('#up-btn'), async () => {
      try {
        const res = await fetch('/api/backups/upload', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf(), Accept: 'application/json' } });
        const data = await res.json().catch(() => null);
        if (!res.ok) throw new Error(data?.error || (res.status === 413 ? 'Arquivo grande demais para envio pelo navegador.' : `Erro HTTP ${res.status}`));
        afterRestore(data);
      } catch (e) { toast(e.message, 'err', 9000); renderBackup(body); }
    });
  };
}
