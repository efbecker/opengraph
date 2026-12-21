// /tv — TV Wall player. Stays on one page (fullscreen survives the rotation) and
// shows each dashboard in an iframe (/d/{uid}?kiosk=1&embed=1), preloading the next
// one behind the current so the switch is instant.
//   /tv?playlist={uid}                 saved playlist
//   /tv?d=uid1,uid2&interval=60        ad-hoc rotation
//   /share/{token}                     public link (no login): starts by itself, has no "exit",
//                                      checks the link every minute and waits while it is revoked
import { get } from '../lib/api.js';
import { $, esc, toast } from '../lib/ui.js';

const params = new URLSearchParams(location.search);
const UID_RE = /^[0-9a-f-]{36}$/;
const frames = [$('#tv-a'), $('#tv-b')];
const SHARE = $('#tv-stage').dataset.shareToken || null;
const SHARE_API = SHARE ? `/api/share/${encodeURIComponent(SHARE)}` : null;
let shareSig = '';
let front = 0;
let items = [];
let idx = -1;
let paused = false;
let started = false;
let timer = null;
let endsAt = 0;
let remaining = 0;
let hideTimer = null;
let defaultInterval = 60;

/** GET that gives up after 20 s: a request hanging forever must not freeze a TV. */
async function getT(url) {
  const ctl = new AbortController();
  const t = setTimeout(() => ctl.abort(), 20000);
  try {
    return await get(url, { signal: ctl.signal });
  } catch (e) {
    if (e.name === 'AbortError') throw Object.assign(new Error('O servidor não respondeu.'), { status: 0 });
    throw e;
  } finally {
    clearTimeout(t);
  }
}

/** Did the dashboard in this frame really load? (not a browser error page, nor a failed boot) */
function healthy(f) {
  try {
    const d = f.contentDocument;
    return !!d && !!d.getElementById('grid') && !d.querySelector('.dash-main > .alert.error');
  } catch {
    return false;
  }
}

const sigOf = (r) => JSON.stringify(r.items.map((it) => [it.index, it.title, it.interval]));

async function load() {
  if (SHARE) {
    const r = await getT(SHARE_API);
    shareSig = sigOf(r);
    $('#tv-name').textContent = r.name;
    document.title = r.name;
    return r.items.map((it) => ({ uid: `s${it.index}`, index: it.index, title: it.title, tenant: r.tenant_name, interval: it.interval }));
  }
  const pl = params.get('playlist');
  if (pl && UID_RE.test(pl)) {
    const r = await get('/api/playlists');
    const p = r.playlists.find((x) => x.uid === pl);
    if (!p) throw new Error('Playlist não encontrada ou sem acesso.');
    defaultInterval = p.default_interval;
    $('#tv-name').textContent = p.name;
    document.title = `${p.name} · TV Wall`;
    return p.items.map((it) => ({ uid: it.dashboard_uid, title: it.title, tenant: it.tenant_name, interval: it.interval || p.default_interval }));
  }
  defaultInterval = Math.max(10, Math.min(3600, Number(params.get('interval')) || 60));
  const uids = (params.get('d') || '').split(',').filter((x) => UID_RE.test(x));
  const r = await get('/api/dashboards');
  const byUid = Object.fromEntries(r.dashboards.map((d) => [d.uid, d]));
  $('#tv-name').textContent = 'Rotação de dashboards';
  return uids.filter((u) => byUid[u]).map((u) => ({ uid: u, title: byUid[u].title, tenant: byUid[u].tenant_name, interval: defaultInterval }));
}

const src = (it) => (SHARE ? `/share/${encodeURIComponent(SHARE)}/d/${it.index}?embed=1` : `/d/${it.uid}?kiosk=1&embed=1`);

let seq = 0;
let preloadTimer = null;
function show(i) {
  const it = items[i];
  const back = frames[1 - front];
  const my = ++seq;
  clearTimeout(preloadTimer);
  const swap = () => {
    if (my !== seq) return; // superseded by a later next/prev
    back.classList.add('on');
    frames[front].classList.remove('on');
    front = 1 - front;
    idx = i;
    updateLabels();
    arm(it.interval);
    // preload the following dashboard behind the visible one
    if (items.length > 1) preloadTimer = setTimeout(() => preload((idx + 1) % items.length), 1500);
  };
  if (back.dataset.uid === it.uid && back.dataset.ready === '1' && healthy(back)) { swap(); return; }
  if (back.dataset.uid === it.uid && back.dataset.ready !== '1') { back.onload = () => { back.dataset.ready = '1'; setTimeout(swap, 800); }; return; }
  back.dataset.uid = it.uid;
  back.dataset.ready = '0';
  back.onload = () => { back.dataset.ready = '1'; setTimeout(swap, 800); };
  back.src = src(it);
}

function preload(i) {
  const back = frames[1 - front];
  if (back.dataset.uid === items[i].uid && (back.dataset.ready !== '1' || healthy(back))) return;
  back.dataset.uid = items[i].uid;
  back.dataset.ready = '0';
  back.onload = () => { back.dataset.ready = '1'; };
  back.src = src(items[i]);
}

function arm(seconds) {
  clearTimeout(timer);
  if (items.length < 2) { setProgress(0, 0); return; }
  remaining = seconds * 1000;
  if (paused) { setProgress(1 - remaining / (seconds * 1000), 0); return; }
  endsAt = Date.now() + remaining;
  setProgress(0, 0);
  // Commit the reset to 0 before animating: otherwise the browser merges "0" and "100%"
  // into one style change and the bar, already full from the previous screen, stays still.
  void $('#tv-progress').offsetWidth;
  setProgress(1, remaining);
  timer = setTimeout(next, remaining);
}

function setProgress(frac, ms) {
  const bar = $('#tv-progress');
  bar.style.transition = ms ? `width ${ms}ms linear` : 'none';
  bar.style.width = `${frac * 100}%`;
}

const next = () => show((idx + 1) % items.length);
const prev = () => show((idx - 1 + items.length) % items.length);

function togglePause() {
  if (items.length < 2) return;
  paused = !paused;
  $('#tv-pause').textContent = paused ? '▶' : '⏸';
  const total = items[idx].interval * 1000;
  if (paused) {
    clearTimeout(timer);
    remaining = Math.max(0, endsAt - Date.now());
    setProgress(1 - remaining / total, 0);
  } else {
    endsAt = Date.now() + remaining;
    requestAnimationFrame(() => setProgress(1, remaining));
    timer = setTimeout(next, remaining);
  }
  activity();
}

function updateLabels() {
  const it = items[idx];
  $('#tv-pos').textContent = `${idx + 1}/${items.length}`;
  $('#tv-title').textContent = it.title;
  $('#tv-tenant').textContent = it.tenant || '';
}

function activity() {
  if (!started) return;
  $('#tv-controls').hidden = false;
  document.body.classList.add('show-cursor');
  clearTimeout(hideTimer);
  hideTimer = setTimeout(() => { $('#tv-controls').hidden = true; document.body.classList.remove('show-cursor'); }, 3000);
}

function exit() {
  if (SHARE) { if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {}); return; }
  clearTimeout(timer);
  if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
  const cur = items[idx];
  location.href = cur ? `/d/${cur.uid}` : '/dashboards';
}

function fullscreen() {
  if (!document.fullscreenElement) document.documentElement.requestFullscreen?.().catch(() => {});
}

function start(fs) {
  if (started) return;
  started = true;
  clearInterval(countdown);
  if (fs) fullscreen();
  $('#tv-start').hidden = true;
  document.body.classList.add('tv-running');
  show(0);
}

/**
 * Public link: browsers only allow fullscreen after a click or key press, so the first
 * one anywhere (player, dashboard or panel) enters fullscreen. A browser started with
 * --kiosk / --start-fullscreen is already fullscreen and needs nothing.
 */
function shareFullscreen() {
  if (SHARE && started && !document.fullscreenElement) fullscreen();
}

function onKey(key) {
  shareFullscreen();
  if (!started) return;
  if (key === 'Escape') exit();
  else if (key === 'ArrowRight') next();
  else if (key === 'ArrowLeft') prev();
  else if (key === ' ') togglePause();
  else if (key === 'F11') { document.fullscreenElement ? document.exitFullscreen() : fullscreen(); }
  activity();
}

document.addEventListener('keydown', (e) => {
  if (['Escape', 'ArrowRight', 'ArrowLeft', ' ', 'F11'].includes(e.key)) { e.preventDefault(); onKey(e.key); }
});
document.addEventListener('mousemove', activity);
// Keys and mouse movement inside the dashboard iframe (and its panels) arrive here.
window.addEventListener('message', (e) => {
  if (e.origin !== location.origin || !frames.some((f) => f.contentWindow === e.source)) return;
  const m = e.data || {};
  if (m.type === 'og:tv-key') onKey(m.key);
  else if (m.type === 'og:tv-click') shareFullscreen();
  else if (m.type === 'og:tv-activity') activity();
});
// In fullscreen the browser consumes Esc itself: leaving fullscreen while running = leave TV mode.
let fsAtStart = false;
document.addEventListener('fullscreenchange', () => {
  if (document.fullscreenElement) fsAtStart = true;
  else if (started && fsAtStart && !SHARE) exit();
});

if ($('#tv-go-fs')) $('#tv-go-fs').onclick = () => start(true);
if ($('#tv-go')) $('#tv-go').onclick = () => start(false);
$('#tv-prev').onclick = prev;
$('#tv-next').onclick = next;
$('#tv-pause').onclick = togglePause;
$('#tv-fs').onclick = () => (document.fullscreenElement ? document.exitFullscreen() : fullscreen());
if ($('#tv-exit')) $('#tv-exit').onclick = exit;
if (SHARE) {
  document.addEventListener('pointerdown', (e) => { if (!e.target.closest('#tv-controls')) shareFullscreen(); }, true);
  document.addEventListener('keydown', shareFullscreen, true);
}

let countdown = null;
load().then((list) => {
  items = list;
  if (!items.length) {
    $('#tv-list').innerHTML = `<li>Nenhum dashboard disponível ${SHARE ? 'neste link' : 'nesta playlist'}.</li>`;
    if (SHARE) { watchShare(); return; }
    $('#tv-go-fs').disabled = true;
    $('#tv-go').disabled = true;
    return;
  }
  $('#tv-list').innerHTML = items.map((it) => `<li><b>${esc(it.title)}</b> <span class="muted small">${esc(it.tenant || '')} · ${it.interval}s</span></li>`).join('');
  if (SHARE) {
    watchShare();
    // Up and running: cancel the page's fallback reload (meta refresh in share.php, there for when
    // this script never runs or the first request hangs). window.stop() would also abort loads in
    // progress, so it runs before the dashboards start, once the fonts are in.
    Promise.race([document.fonts?.ready, new Promise((r) => setTimeout(r, 3000))]).finally(() => {
      window.stop();
      start(false);
      fullscreen(); // allowed only where the browser permits it without a click (kiosk policies)
      setTimeout(() => {
        const hint = $('#tv-fs-hint');
        if (!hint || document.fullscreenElement) return;
        hint.hidden = false;
        setTimeout(() => { hint.hidden = true; }, 8000);
        document.addEventListener('fullscreenchange', () => { hint.hidden = true; }, { once: true });
      }, 600);
    });
    return;
  }
  preload(0);
  // TVs that open this URL on boot have nobody to click: start by itself.
  let n = 10;
  const cd = $('#tv-countdown');
  cd.textContent = `Iniciando automaticamente em ${n}s…`;
  countdown = setInterval(() => {
    n -= 1;
    cd.textContent = `Iniciando automaticamente em ${n}s…`;
    if (n <= 0) start(false);
  }, 1000);
}).catch((e) => {
  if (SHARE) {
    if ([403, 404, 410].includes(e.status)) { shareBlocked(e.message); watchShare(); return; }
    shareOffline(); // server down, restarting or updating: try again shortly
    return;
  }
  $('#tv-name').textContent = 'Não foi possível abrir a playlist';
  $('#tv-list').innerHTML = `<li>${esc(e.message)}</li>`;
  toast(e.message, 'err');
});

// ------------------------------------------------------------------ public link
// The TV has nobody in front of it: every minute it checks the link. Revoked, expired
// or blocked → a full-screen notice (and it keeps checking, so reactivating brings it
// back by itself); screens changed by the admin → reload with the new list.
function shareBlocked(msg) {
  clearTimeout(timer);
  frames.forEach((f) => { f.classList.remove('on'); f.removeAttribute('src'); f.dataset.uid = ''; });
  $('#tv-start').hidden = false;
  $('#tv-name').textContent = 'Link indisponível';
  $('#tv-list').innerHTML = `<li>${esc(msg)}</li>`;
  $('#tv-countdown').textContent = 'Verificando de novo a cada minuto…';
  document.body.dataset.blocked = '1';
}

function shareOffline() {
  $('#tv-start').hidden = false;
  $('#tv-name').textContent = 'Sem conexão com o servidor';
  $('#tv-list').innerHTML = '<li>A TV volta sozinha assim que o servidor responder.</li>';
  $('#tv-countdown').textContent = 'Tentando de novo em 30 s…';
  setTimeout(() => location.reload(), 30000);
}

let watching = false;
function watchShare() {
  if (watching) return;
  watching = true;
  setInterval(async () => {
    try {
      const r = await getT(SHARE_API);
      if (document.body.dataset.blocked === '1' || sigOf(r) !== shareSig) { location.reload(); return; }
      // A dashboard that failed to load (server down when its turn came) is loaded again.
      frames.forEach((f) => {
        if (f.dataset.uid && f.dataset.ready === '1' && !healthy(f)) { f.dataset.ready = '0'; f.onload = () => { f.dataset.ready = '1'; }; f.src = f.src; }
      });
    } catch (e) {
      if ([403, 404, 410].includes(e.status)) shareBlocked(e.message);
      // network errors: keep showing what is on screen and try again
    }
  }, 60000);
}
