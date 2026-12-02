<?php
$title = 'TV Wall';
$scripts = ['js/pages/tv.js'];
$bodyClass = 'tv-page';
include __DIR__ . '/partials/head.php';
?>
<div class="tv-stage" id="tv-stage">
  <iframe class="tv-frame" id="tv-a" title="Dashboard" referrerpolicy="same-origin"></iframe>
  <iframe class="tv-frame" id="tv-b" title="Dashboard" referrerpolicy="same-origin"></iframe>
</div>
<div class="tv-progress"><i id="tv-progress"></i></div>

<div class="tv-start" id="tv-start">
  <div class="tv-start-card">
    <span class="muted small">Playlist TV Wall</span>
    <h1 id="tv-name">Carregando…</h1>
    <ol class="tv-list" id="tv-list"></ol>
    <div class="row gap wrap" style="justify-content:center">
      <button class="btn primary" id="tv-go-fs">⛶ Iniciar em tela cheia</button>
      <button class="btn ghost" id="tv-go">Iniciar sem tela cheia</button>
      <a class="btn ghost" href="/dashboards">Voltar</a>
    </div>
    <p class="muted small" id="tv-countdown"></p>
  </div>
</div>

<div class="tv-controls" id="tv-controls" hidden>
  <div class="tv-now"><span class="tv-pos" id="tv-pos"></span><b id="tv-title"></b><span class="tenant-tag" id="tv-tenant"></span></div>
  <div class="row gap">
    <button class="btn ghost sm" id="tv-prev" title="Anterior (←)">⏮</button>
    <button class="btn ghost sm" id="tv-pause" title="Pausar / continuar (espaço)">⏸</button>
    <button class="btn ghost sm" id="tv-next" title="Próximo (→)">⏭</button>
    <button class="btn ghost sm" id="tv-fs" title="Tela cheia">⛶</button>
    <button class="btn ghost sm" id="tv-exit" title="Sair (Esc)">✕ Sair</button>
  </div>
</div>
<?php include __DIR__ . '/partials/foot.php'; ?>
