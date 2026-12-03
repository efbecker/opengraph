// /admin#templates — Modelos de dashboard (Super Admin)
import { get, post, put, del } from '../lib/api.js';
import { $, $$, html, raw, modal, toast, confirmDialog, withLoading, fmtDate } from '../lib/ui.js';

const ICONS = ['📊', '📶', '🛡', '🚨', '🖥', '🌐', '☁', '🔥', '⚡', '📡', '🗄', '🔒', '📈', '🧭', '🏢', '🧪'];
const KIND = { grafana: 'Grafana', opengraph: 'OpenGraph' };

async function readJsonFile(input) {
  const file = input.files[0];
  if (!file) return null;
  if (file.size > 5 * 1024 * 1024) throw new Error('Arquivo muito grande (máx. 5 MB).');
  try { return JSON.parse(await file.text()); } catch { throw new Error('JSON inválido.'); }
}

/** Editable rows (variables / replacements). */
function rowsEditor(root, cols, initial, addLabel) {
  const list = $('[data-rows]', root);
  const add = (vals = {}) => {
    const row = document.createElement('div');
    row.className = 'tpl-var-row';
    row.innerHTML = cols.map((c) => html`<input class="sm ${c.mono ? 'mono' : ''}" data-k="${c.key}" placeholder="${c.ph}" value="${vals[c.key] ?? ''}" maxlength="${c.max || 300}">`).join('')
      + '<button type="button" class="icon-btn" title="Remover">✕</button>';
    row.querySelector('button').onclick = () => row.remove();
    list.appendChild(row);
  };
  initial.forEach(add);
  $('[data-add]', root).textContent = addLabel;
  $('[data-add]', root).onclick = () => add();
  return () => $$('.tpl-var-row', list).map((r) => Object.fromEntries($$('[data-k]', r).map((i) => [i.dataset.k, i.value.trim()])))
    .filter((o) => Object.values(o).some(Boolean));
}

const rowsBox = (title, hint) => `<fieldset class="vars"><legend>${title}</legend><p class="hint">${hint}</p><div data-rows></div>
  <button type="button" class="btn ghost sm" data-add></button></fieldset>`;

/** Create / edit a template. `t` = full template (with content) when editing. */
export function openTemplateEditor(t, onSaved) {
  const grafanaVars = t ? t.variables.filter((v) => v.kind === 'grafana') : [];
  const m = modal({
    title: t ? `Editar modelo · ${t.title}` : 'Novo modelo de dashboard',
    body: html`<form class="form tpl-editor">
      <div class="row gap wrap">
        <label style="flex:3">Nome do modelo <input name="title" maxlength="190" value="${t?.title || ''}" placeholder="Ex.: Servidores {host_group}"></label>
        <label style="flex:1;min-width:110px">Ícone <input name="icon" maxlength="8" value="${t?.icon || '📊'}" class="tpl-icon-input"></label>
      </div>
      <div class="tpl-icons">${raw(ICONS.map((i) => `<button type="button" data-icon="${i}">${i}</button>`).join(''))}</div>
      <label>Descrição <textarea name="description" rows="2">${t?.description || ''}</textarea></label>
      <label>${t ? 'Substituir conteúdo (opcional)' : 'Arquivo JSON do dashboard'}
        <input type="file" name="file" accept=".json,application/json">
        <span class="hint">JSON exportado do Grafana (HTML Graphics + Zabbix) ou pelo OpenGraph (⇩ JSON). Para usar um dashboard já montado aqui, abra-o e use “Salvar como modelo”.</span></label>
      ${raw(grafanaVars.length ? html`<p class="hint">Variáveis do Grafana neste modelo (pedidas ao criar o dashboard): ${raw(grafanaVars.map((v) => html`<code>{${v.name}}</code>`).join(' '))}</p>` : '')}
      <div data-vars>${raw(rowsBox('Variáveis de texto', 'Escreva <code>{nome}</code> em qualquer lugar do modelo (títulos, código dos painéis, filtros do Zabbix). O valor é pedido ao criar o dashboard. <code>{cliente}</code> é sempre o nome do cliente, automático.'))}</div>
      <div data-repl>${raw(rowsBox('Trocar textos fixos por variáveis', 'Ex.: <code>VDC_POLLUX</code> → <code>host_group</code> troca esse nome em todo o modelo por <code>{host_group}</code>. Variáveis novas entram na lista acima.'))}</div>
      ${raw(t && t.dashboards ? html`<p class="alert">Usado por ${t.dashboards} dashboard(s). Mudanças no conteúdo ou nas variáveis criam a versão ${t.version + 1}; cada dashboard só é atualizado quando um administrador aplicar a atualização nele.</p>` : '')}
    </form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar modelo</button>',
  });
  const f = $('form', m.el);
  $$('[data-icon]', f).forEach((b) => { b.onclick = () => { f.icon.value = b.dataset.icon; }; });
  const readVars = rowsEditor($('[data-vars]', f), [
    { key: 'name', ph: 'nome (ex.: host_group)', mono: true, max: 40 }, { key: 'label', ph: 'Rótulo no formulário' }, { key: 'default', ph: 'Valor padrão (opcional)' },
  ], t ? t.text_variables : [], '+ Variável');
  const readRepl = rowsEditor($('[data-repl]', f), [
    { key: 'text', ph: 'Texto fixo (ex.: VDC_POLLUX)' }, { key: 'var', ph: 'variável (ex.: host_group)', mono: true, max: 40 },
  ], [], '+ Troca');
  $('[data-x]', m.el).onclick = m.close;
  $('[data-save]', m.el).onclick = (ev) => withLoading(ev.currentTarget, async () => {
    try {
      const content = await readJsonFile(f.file);
      if (!t && !content) return toast('Selecione o arquivo JSON do dashboard.', 'warn');
      const body = { title: f.title.value.trim(), description: f.description.value.trim(), icon: f.icon.value.trim(), variables: readVars(), replacements: readRepl() };
      if (content) body.content = content;
      const r = t ? await put(`/api/admin/dashboard-templates/${t.id}`, body) : await post('/api/admin/dashboard-templates', body);
      toast(t && r.new_version ? `Modelo salvo (versão ${t.version + 1}). Os dashboards poderão aplicar a atualização.` : 'Modelo salvo.', 'ok', 6000);
      m.close();
      onSaved?.();
    } catch (e) { toast(e.message, 'err'); }
  });
}

export async function renderTemplates(body) {
  const r = await get('/api/dashboard-templates');
  const list = r.templates;
  body.innerHTML = html`
    <div class="tab-toolbar"><p class="muted">Modelos aparecem em <b>+ Novo dashboard</b>. Use <code>{cliente}</code> e outras variáveis para que cada cliente veja só os próprios nomes.</p>
      <div class="row gap"><button class="btn ghost" id="tpl-restore" title="Traz de volta os modelos que vieram com o OpenGraph e foram excluídos">Restaurar modelos padrão</button>
      <button class="btn primary" id="tpl-new">+ Importar JSON como modelo</button></div></div>
    <div class="tpl-admin-list">${raw(list.length ? list.map((t, i) => html`<div class="tpl-admin-row" data-id="${t.id}">
        <div class="tpl-order"><button class="icon-btn" data-up title="Subir" ${i === 0 ? 'disabled' : ''}>↑</button><button class="icon-btn" data-down title="Descer" ${i === list.length - 1 ? 'disabled' : ''}>↓</button></div>
        <span class="tpl-admin-ico">${t.icon}</span>
        <div class="tpl-admin-info">
          <b>${t.title}</b>
          <span class="muted small">${t.description}</span>
          <span class="tpl-badges"><span class="badge">${KIND[t.kind]}</span><span class="badge">v${t.version}</span><span class="badge">${t.panels} painel(is)</span>
            ${raw(t.variables.length ? html`<span class="badge" title="${t.variables.map((v) => v.label).join(', ')}">${t.variables.length} variável(is)</span>` : '')}
            <span class="badge">${t.dashboards} dashboard(s)</span>${raw(t.builtin ? '<span class="badge">padrão</span>' : '')}
            <span class="muted small">atualizado ${fmtDate(t.updated_at)}</span></span>
        </div>
        <div class="tpl-admin-actions">
          <button class="btn ghost sm" data-edit>✎ Editar</button>
          <button class="btn ghost sm" data-dup title="Duplicar">⧉ Duplicar</button>
          <a class="btn ghost sm" href="/api/admin/dashboard-templates/${t.id}?download=1" title="Baixar JSON">⇩ JSON</a>
          <button class="btn ghost sm danger-text" data-del title="Excluir">🗑</button>
        </div></div>`).join('') : '<div class="empty">Nenhum modelo. Importe um JSON ou salve um dashboard como modelo.</div>')}</div>`;
  const reload = () => renderTemplates(body);
  $('#tpl-new').onclick = () => openTemplateEditor(null, reload);
  $('#tpl-restore').onclick = async () => {
    try { const x = await post('/api/admin/dashboard-templates-restore', {}); toast(x.restored ? `${x.restored} modelo(s) padrão restaurado(s).` : 'Os modelos padrão já estão todos na lista.', 'ok'); reload(); } catch (e) { toast(e.message, 'err'); }
  };
  const ids = list.map((t) => t.id);
  $$('.tpl-admin-row', body).forEach((row) => {
    const id = Number(row.dataset.id);
    const t = list.find((x) => x.id === id);
    const i = ids.indexOf(id);
    const move = async (to) => {
      const o = [...ids]; o.splice(i, 1); o.splice(to, 0, id);
      try { await put('/api/admin/dashboard-templates-order', { ids: o }); reload(); } catch (e) { toast(e.message, 'err'); }
    };
    $('[data-up]', row).onclick = () => move(i - 1);
    $('[data-down]', row).onclick = () => move(i + 1);
    $('[data-edit]', row).onclick = async () => {
      try { openTemplateEditor((await get(`/api/admin/dashboard-templates/${id}`)).template, reload); } catch (e) { toast(e.message, 'err'); }
    };
    $('[data-dup]', row).onclick = async () => {
      try { await post(`/api/admin/dashboard-templates/${id}/duplicate`, {}); toast('Modelo duplicado.', 'ok'); reload(); } catch (e) { toast(e.message, 'err'); }
    };
    $('[data-del]', row).onclick = async () => {
      const used = t.dashboards ? ` Os ${t.dashboards} dashboard(s) criados com ele continuam funcionando, mas deixam de receber atualizações.` : '';
      if (!(await confirmDialog(`Excluir o modelo “${t.title}”?${used}`, { okText: 'Excluir' }))) return;
      try { await del(`/api/admin/dashboard-templates/${id}`); toast('Modelo excluído.', 'ok'); reload(); } catch (e) { toast(e.message, 'err'); }
    };
  });
}

/** "Salvar como modelo" from a dashboard (Super Admin). */
export async function openSaveAsTemplate(dash) {
  let templates = [];
  try { templates = (await get('/api/dashboard-templates')).templates; } catch { /* list optional */ }
  const m = modal({
    title: 'Salvar dashboard como modelo',
    body: html`<form class="form tpl-editor">
      <label>Salvar em <select name="template_id"><option value="">Novo modelo</option>
        ${raw(templates.map((t) => html`<option value="${t.id}">Nova versão de: ${t.icon} ${t.title}</option>`).join(''))}</select></label>
      <div class="row gap wrap">
        <label style="flex:3">Nome do modelo <input name="title" maxlength="190" value="${dash.title.replaceAll(dash.tenant_name, '{cliente}')}"></label>
        <label style="flex:1;min-width:110px">Ícone <input name="icon" maxlength="8" value="📊" class="tpl-icon-input"></label>
      </div>
      <div class="tpl-icons">${raw(ICONS.map((i) => `<button type="button" data-icon="${i}">${i}</button>`).join(''))}</div>
      <label>Descrição <textarea name="description" rows="2">${(dash.description || '').replaceAll(dash.tenant_name, '{cliente}')}</textarea></label>
      <div data-repl>${raw(rowsBox('Trocar nomes deste cliente por variáveis', 'Tudo que for específico deste cliente (nome, host group, hosts, links) deve virar variável, para que outro cliente nunca veja esses nomes. <code>{cliente}</code> é preenchido automaticamente.'))}</div>
      <div data-vars>${raw(rowsBox('Rótulos das variáveis (opcional)', 'Como cada variável aparece no formulário de novo dashboard, e um valor padrão.'))}</div>
      <p class="hint" data-hint></p>
    </form>`,
    footer: '<button class="btn ghost" data-x>Cancelar</button><button class="btn primary" data-save>Salvar modelo</button>',
  });
  const f = $('form', m.el);
  $$('[data-icon]', f).forEach((b) => { b.onclick = () => { f.icon.value = b.dataset.icon; }; });
  const readRepl = rowsEditor($('[data-repl]', f), [
    { key: 'text', ph: 'Texto deste cliente (ex.: VDC_POLLUX)' }, { key: 'var', ph: 'variável (ex.: host_group)', mono: true, max: 40 },
  ], [{ text: dash.tenant_name, var: 'cliente' }, {}], '+ Troca');
  const readVars = rowsEditor($('[data-vars]', f), [
    { key: 'name', ph: 'nome', mono: true, max: 40 }, { key: 'label', ph: 'Rótulo' }, { key: 'default', ph: 'Valor padrão' },
  ], [], '+ Rótulo');
  f.template_id.onchange = () => {
    const t = templates.find((x) => String(x.id) === f.template_id.value);
    $('[data-hint]', f).textContent = t ? `Substitui o conteúdo de “${t.title}” (versão ${t.version + 1}). ${t.dashboards} dashboard(s) receberão o aviso de atualização, aplicada só quando um administrador decidir.` : '';
    if (t) { f.title.value = t.title; f.icon.value = t.icon; f.description.value = t.description; }
  };
  $('[data-x]', m.el).onclick = m.close;
  $('[data-save]', m.el).onclick = (ev) => withLoading(ev.currentTarget, async () => {
    try {
      const r = await post(`/api/dashboards/${dash.id}/save-as-template`, {
        template_id: Number(f.template_id.value) || 0, title: f.title.value.trim(), description: f.description.value.trim(), icon: f.icon.value.trim(),
        replacements: readRepl(), variables: readVars(),
      });
      m.close();
      toast('Modelo salvo. Ele já aparece em “+ Novo dashboard”.', 'ok', 6000);
      return r;
    } catch (e) { toast(e.message, 'err'); }
  });
}

