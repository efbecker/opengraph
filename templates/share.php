<?php
/** Public link player (/share/{token}): same TV Wall player, fed by the link instead of a login. */
use function OpenGraph\Core\e;
$title = 'TV';
$scripts = ['js/pages/tv.js'];
$bodyClass = 'tv-page share-page';
$headExtra = '<meta http-equiv="refresh" content="90">';
include __DIR__ . '/partials/head.php';
?>
<div class="tv-stage" id="tv-stage" data-share-token="<?= e($token) ?>">
  <iframe class="tv-frame" id="tv-a" title="Dashboard" referrerpolicy="no-referrer"></iframe>
  <iframe class="tv-frame" id="tv-b" title="Dashboard" referrerpolicy="no-referrer"></iframe>
</div>
<div class="tv-progress"><i id="tv-progress"></i></div>

<div class="tv-start" id="tv-start">
  <div class="tv-start-card">
    <span class="muted small">Link público</span>
    <h1 id="tv-name">Carregando…</h1>
    <ol class="tv-list" id="tv-list"></ol>
    <p class="muted small" id="tv-countdown"></p>
  </div>
</div>

<div class="tv-fs-hint" id="tv-fs-hint" hidden>Clique na tela ou aperte qualquer tecla para entrar em tela cheia</div>

<div class="tv-controls" id="tv-controls" hidden>
  <div class="tv-now"><span class="tv-pos" id="tv-pos"></span><b id="tv-title"></b><span class="tenant-tag" id="tv-tenant"></span></div>
  <div class="row gap">
    <button class="btn ghost sm" id="tv-prev" title="Anterior (←)">⏮</button>
    <button class="btn ghost sm" id="tv-pause" title="Pausar / continuar (espaço)">⏸</button>
    <button class="btn ghost sm" id="tv-next" title="Próximo (→)">⏭</button>
    <button class="btn ghost sm" id="tv-fs" title="Tela cheia (F11)">⛶ Tela cheia</button>
  </div>
</div>
<?php include __DIR__ . '/partials/foot.php'; ?>
