<?php
/** One dashboard of a public link (/share/{token}/d/{n}), read-only, always in TV mode. */
use function OpenGraph\Core\e;
$title = $dashboard['title'];
$scripts = ['js/pages/dashboard.js'];
$styles = ['vendor/gridstack/gridstack.min.css'];
$bodyClass = 'dashboard-page kiosk share-page';
include __DIR__ . '/partials/head.php';
?>
<div class="dash-toolbar" id="dash-toolbar" hidden>
  <div class="dash-title"><span class="tenant-tag" id="dash-tenant"></span><h1 id="dash-title"><?= e($dashboard['title']) ?></h1>
    <span class="live-dot" id="live-dot"></span><span class="muted small" id="last-update"></span></div>
  <div class="seg" id="range-picker" hidden></div>
  <select id="refresh-picker" hidden><?php foreach (['5s', '10s', '30s', '1m', '5m', 'off'] as $r): ?><option value="<?= $r ?>"><?= $r ?></option><?php endforeach; ?></select>
</div>
<main class="dash-main">
  <div class="grid-stack" id="grid" data-share-token="<?= e($token) ?>" data-share-index="<?= (int) $index ?>"></div>
  <div class="empty-state" id="empty-state" hidden><p>Este dashboard ainda não tem painéis.</p></div>
</main>
<div class="share-status" id="share-status" hidden></div>
<?php include __DIR__ . '/partials/foot.php'; ?>
