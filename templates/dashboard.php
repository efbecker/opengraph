<?php
use function OpenGraph\Core\e;
$title = $dashboard['title'];
$scripts = ['js/pages/dashboard.js'];
$styles = ['vendor/gridstack/gridstack.min.css'];
$bodyClass = 'dashboard-page';
include __DIR__ . '/partials/head.php';
include __DIR__ . '/partials/topbar.php';
?>
<div class="dash-toolbar" id="dash-toolbar">
  <div class="dash-title">
    <span class="tenant-tag" id="dash-tenant"></span>
    <h1 id="dash-title"><?= e($dashboard['title']) ?></h1>
    <span class="live-dot" id="live-dot" title="Atualização automática"></span>
    <span class="muted small" id="last-update"></span>
  </div>
  <div class="row gap wrap">
    <div class="seg" id="range-picker" role="group" aria-label="Intervalo de tempo">
      <?php foreach (['15m', '1h', '6h', '24h', '7d', '30d'] as $r): ?><button data-range="<?= $r ?>"><?= $r ?></button><?php endforeach; ?>
    </div>
    <select id="refresh-picker" class="sm" title="Auto-refresh">
      <?php foreach (['5s', '10s', '30s', '1m', '5m', 'off'] as $r): ?><option value="<?= $r ?>">⟳ <?= $r ?></option><?php endforeach; ?>
    </select>
    <button class="btn ghost sm" id="btn-refresh" title="Atualizar agora">⟳</button>
    <button class="btn ghost sm" id="btn-kiosk" title="Modo NOC / TV Wall (F11)">⛶ TV</button>
    <span class="edit-controls" hidden>
      <button class="btn ghost sm" id="btn-export" title="Exportar JSON">⇩ JSON</button>
      <button class="btn ghost sm" id="btn-save-tpl" hidden title="Salvar este dashboard como modelo (Administração → Modelos)">⧉ Salvar como modelo</button>
      <button class="btn ghost sm" id="btn-settings">⚙</button>
      <button class="btn ghost sm" id="btn-edit">✎ Editar</button>
      <button class="btn primary sm" id="btn-add-widget" hidden>+ Painel</button>
      <button class="btn primary sm" id="btn-save-layout" hidden>Salvar layout</button>
    </span>
  </div>
</div>
<main class="dash-main">
  <div class="grid-stack" id="grid" data-dashboard-id="<?= (int) $dashboard['id'] ?>"></div>
  <div class="empty-state" id="empty-state" hidden>
    <p>Este dashboard ainda não tem painéis.</p>
    <button class="btn primary editor-only" id="btn-add-first" hidden>+ Adicionar painel a partir de um template</button>
  </div>
</main>
<div class="kiosk-hint" id="kiosk-hint" hidden>Pressione <kbd>Esc</kbd> para sair do modo TV</div>
<button class="btn ghost sm kiosk-exit" id="btn-kiosk-exit" title="Sair do modo TV (Esc)">✕ Sair do modo TV</button>
<?php include __DIR__ . '/partials/foot.php'; ?>
