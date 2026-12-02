// /admin#branding — Branding & Identidade Visual (Super Admin)
import { get, put, del, ApiError } from '../lib/api.js';
import { $, $$, html, raw, toast, confirmDialog, formData, withLoading, fmtDate } from '../lib/ui.js';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

const INFO = {
  logo: { hint: 'Aparece no cabeçalho, na tela de login e na aba do navegador (se não houver favicon). Prefira fundo transparente.', accept: '.png,.svg,.jpg,.jpeg,.webp,image/png,image/svg+xml,image/jpeg,image/webp', cls: '', btn: 'Enviar logo' },
  favicon: { hint: 'Ícone da aba do navegador. Quadrado, de 32×32 a 512×512.', accept: '.ico,.png,.svg,image/x-icon,image/vnd.microsoft.icon,image/png,image/svg+xml', cls: 'square', btn: 'Enviar favicon' },
  login_banner: { hint: 'Imagem de fundo da tela de login. Paisagem, 1920×1080 ou maior.', accept: '.png,.svg,.webp,.jpg,.jpeg,image/png,image/svg+xml,image/webp,image/jpeg', cls: 'banner', btn: 'Enviar banner de login' },
};

const fmtSize = (b) => (b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);

async function upload(kind, file) {
  const fd = new FormData();
  fd.append('file', file);
  const res = await fetch(`/api/branding/${kind}`, {
    method: 'POST', credentials: 'same-origin', body: fd,
    headers: { Accept: 'application/json', 'X-CSRF-Token': csrf() },
  }).catch(() => { throw new ApiError('Falha de rede: servidor indisponível.', 0, null); });
  const data = (res.headers.get('content-type') || '').includes('application/json') ? await res.json().catch(() => null) : null;
  if (res.status === 413 && !data) throw new ApiError('Arquivo maior que o limite aceito pelo servidor.', 413, null);
  if (!res.ok) throw new ApiError((data && data.error) || `Erro HTTP ${res.status}`, res.status, data);
  return data;
}

/** Reflect the new identity in the current page without a reload. */
function applyLive(state) {
  const s = state.settings;
  const logo = state.assets.logo;
  const brand = $('#topbar .brand');
  if (brand) {
    const img = brand.querySelector('img');
    img.src = logo ? logo.url : '/assets/img/logo.svg';
    img.alt = s.company_name;
    brand.classList.toggle('custom-logo', !!logo);
    if (logo) { img.removeAttribute('width'); img.removeAttribute('height'); } else { img.width = 26; img.height = 26; }
    let span = brand.querySelector('span');
    const showName = !logo || s.show_name_with_logo;
    if (showName && !span) { span = document.createElement('span'); brand.appendChild(span); }
    if (span) { span.textContent = s.company_name; span.hidden = !showName; }
  }
  const fav = state.assets.favicon || logo;
  const link = document.querySelector('link[rel="icon"]');
  if (link) { link.href = fav ? fav.url : '/assets/img/logo.svg'; link.type = fav ? fav.mime : 'image/svg+xml'; }
  document.title = `${document.title.split(' · ')[0]} · ${s.company_name}`;
  const root = document.documentElement.style;
  const c1 = s.accent_color || state.defaults.accent_color;
  const c2 = s.accent_color_2 || s.accent_color || state.defaults.accent_color_2;
  root.setProperty('--accent', c1);
  root.setProperty('--accent-2', c2);
}

function assetCard(kind, st) {
  const k = st.kinds[kind];
  const a = st.assets[kind];
  const info = INFO[kind];
  return html`<div class="branding-card" data-kind="${kind}">
    <div><h3>${k.label}</h3><p class="muted small" style="margin:0">${info.hint}</p>
      <p class="muted small" style="margin:.15rem 0 0">${k.formats} — até ${fmtSize(k.max)}</p></div>
    <div class="branding-preview ${info.cls}">${raw(a
      ? html`<img src="${a.url}" alt="${k.label}">`
      : '<span class="empty">Nenhum (padrão)</span>')}</div>
    <p class="meta muted small" style="margin:0">${raw(a
      ? html`Atual: <code>${a.filename}</code> (${fmtSize(a.size)}${a.width ? `, ${a.width}×${a.height}` : ''}) • enviado por ${a.uploaded_by || '—'} em ${fmtDate(a.uploaded_at)}`
      : 'Usando o padrão do OpenGraph.')}</p>
    <div class="upload-row">
      <input type="file" accept="${info.accept}" data-file>
      <button class="btn primary" data-upload disabled>${info.btn}</button>
      <button class="btn ghost" data-remove ${a ? '' : 'disabled'}>Remover</button>
    </div>
  </div>`;
}

export async function renderBranding(body) {
  const st = await get('/api/branding');
  draw(body, st);
}

function draw(body, st) {
  const s = st.settings;
  const status = Object.keys(st.kinds).map((k) => `${st.kinds[k].label}: ${st.assets[k] ? 'enviado' : 'nenhum'}`).join(' • ');
  body.innerHTML = html`
    <div class="card">
      <h2 style="margin-bottom:.2rem">Branding &amp; Identidade Visual</h2>
      <p class="muted" style="margin:0">Personalize o nome, as cores, o logo, o favicon e a imagem de fundo da tela de login. As imagens ficam gravadas no banco da aplicação.</p>
      <p class="muted small" style="margin:.2rem 0 1rem">${status}</p>

      <form class="form grid-2" id="brand-form" autocomplete="off">
        <label>Nome da empresa <input name="company_name" value="${s.company_name}" maxlength="80" required></label>
        <label>Subtítulo da tela de login <input name="tagline" value="${s.tagline}" maxlength="160" placeholder="(vazio = sem subtítulo)"></label>
        <label>Cor primária
          <span class="color-field"><input type="color" data-for="accent_color" value="${s.accent_color || st.defaults.accent_color}">
          <input name="accent_color" value="${s.accent_color || ''}" placeholder="${st.defaults.accent_color} (padrão)" maxlength="7" pattern="#[0-9a-fA-F]{6}"></span></label>
        <label>Cor secundária (gradientes)
          <span class="color-field"><input type="color" data-for="accent_color_2" value="${s.accent_color_2 || st.defaults.accent_color_2}">
          <input name="accent_color_2" value="${s.accent_color_2 || ''}" placeholder="${st.defaults.accent_color_2} (padrão)" maxlength="7" pattern="#[0-9a-fA-F]{6}"></span></label>
        <label class="span-2 inline"><input type="checkbox" name="show_name_with_logo" ${s.show_name_with_logo ? 'checked' : ''}> Exibir o nome da empresa ao lado do logo personalizado (desmarque se o logo já contém o nome)</label>
        <div class="span-2 row gap"><button type="button" class="btn primary" id="brand-save">Salvar identidade</button>
          <button type="button" class="btn ghost" id="brand-reset-colors">Restaurar cores padrão</button></div>
      </form>

      ${raw(['logo', 'favicon', 'login_banner'].map((k) => assetCard(k, st)).join(''))}
    </div>`;

  const f = $('#brand-form', body);
  $$('input[type=color]', f).forEach((c) => {
    const txt = f.elements[c.dataset.for];
    c.oninput = () => { txt.value = c.value; };
    txt.oninput = () => { if (/^#[0-9a-f]{6}$/i.test(txt.value)) c.value = txt.value; };
  });
  $('#brand-reset-colors', body).onclick = () => {
    f.elements.accent_color.value = '';
    f.elements.accent_color_2.value = '';
    $$('input[type=color]', f).forEach((c) => { c.value = st.defaults[c.dataset.for]; });
  };
  $('#brand-save', body).onclick = (ev) => withLoading(ev.currentTarget, async () => {
    if (!f.reportValidity()) return;
    try {
      const r = await put('/api/branding', formData(f));
      toast('Identidade visual salva.', 'ok');
      applyLive(r); draw(body, r);
    } catch (e) { toast(e.message, 'err'); }
  });

  $$('.branding-card', body).forEach((card) => {
    const kind = card.dataset.kind;
    const k = st.kinds[kind];
    const input = $('[data-file]', card);
    const btn = $('[data-upload]', card);
    const preview = $('.branding-preview', card);
    const original = preview.innerHTML;
    input.onchange = () => {
      const file = input.files[0];
      btn.disabled = !file;
      preview.innerHTML = original;
      if (!file) return;
      if (file.size > k.max) {
        toast(`Arquivo muito grande (${fmtSize(file.size)}). Limite: ${fmtSize(k.max)}.`, 'err');
        input.value = ''; btn.disabled = true; return;
      }
      const img = document.createElement('img');
      img.alt = 'Pré-visualização';
      img.src = URL.createObjectURL(file);
      img.onload = () => URL.revokeObjectURL(img.src);
      preview.replaceChildren(img);
    };
    btn.onclick = (ev) => withLoading(ev.currentTarget, async () => {
      const file = input.files[0];
      if (!file) return;
      try {
        const r = await upload(kind, file);
        toast(`${k.label} atualizado.`, 'ok');
        applyLive(r); draw(body, r);
      } catch (e) { toast(e.message, 'err'); }
    });
    $('[data-remove]', card).onclick = async () => {
      if (!(await confirmDialog(`Remover ${k.label.toLowerCase()} e voltar ao padrão?`, { okText: 'Remover' }))) return;
      try {
        const r = await del(`/api/branding/${kind}`);
        toast(`${k.label} removido.`, 'ok');
        applyLive(r); draw(body, r);
      } catch (e) { toast(e.message, 'err'); }
    };
  });
}

