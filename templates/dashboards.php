<?php
$title = 'Dashboards';
$scripts = ['js/pages/dashboards.js'];
$active = 'dashboards';
include __DIR__ . '/partials/head.php';
include __DIR__ . '/partials/topbar.php';
?>
<main class="page">
  <div class="page-head">
    <div>
      <h1>Dashboards</h1>
      <p class="muted">Selecione um painel ou monte uma playlist para o TV Wall.</p>
    </div>
    <div class="row gap wrap">
      <select id="filter-tenant" class="sm"><option value="">Todos os clientes</option></select>
      <input id="filter-text" class="sm" type="search" placeholder="Buscar…">
      <button class="btn ghost" id="btn-playlist" disabled title="Selecione 2+ dashboards">▶ Playlist TV Wall</button>
      <button class="btn ghost editor-only" id="btn-import" hidden>Importar JSON</button>
      <button class="btn primary editor-only" id="btn-new" hidden>+ Novo dashboard</button>
    </div>
  </div>
  <div id="dash-grid" class="dash-cards"><div class="skeleton"></div><div class="skeleton"></div><div class="skeleton"></div></div>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
