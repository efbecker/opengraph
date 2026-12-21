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
      <button class="btn ghost" id="btn-playlist" disabled title="Montar uma playlist para o TV Wall">▶ Playlist TV Wall</button>
      <button class="btn ghost editor-only" id="btn-import" hidden>Importar JSON</button>
      <button class="btn primary editor-only" id="btn-new" hidden>+ Novo dashboard</button>
    </div>
  </div>
  <div class="dash-toolbar">
    <div class="dash-search">
      <span class="dash-search-ico" aria-hidden="true">⌕</span>
      <input id="filter-text" type="search" placeholder="Buscar por nome, descrição, cliente ou tag (atalho: /)" autocomplete="off" aria-label="Buscar dashboards">
    </div>
    <select id="filter-tenant" class="sm" aria-label="Cliente" hidden><option value="">Todos os clientes</option></select>
    <select id="filter-tag" class="sm" aria-label="Tag" hidden><option value="">Todas as tags</option></select>
    <select id="sort" class="sm" aria-label="Ordenar">
      <option value="name">Ordenar por nome</option>
      <option value="tenant">Ordenar por cliente</option>
      <option value="updated">Alterados recentemente</option>
    </select>
    <div class="seg" id="view-mode" role="group" aria-label="Modo de exibição">
      <button type="button" data-view="grid" title="Grade">▦ Grade</button>
      <button type="button" data-view="list" title="Lista">☰ Lista</button>
    </div>
  </div>
  <section id="playlists" class="pl-box" hidden>
    <h2 class="pl-heading">Playlists do TV Wall</h2>
    <div id="pl-list"></div>
  </section>
  <div id="dash-sections"><div class="dash-cards"><div class="skeleton"></div><div class="skeleton"></div><div class="skeleton"></div></div></div>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
