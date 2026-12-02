<?php
/** @var array $user */
use function OpenGraph\Core\{e, asset};
$roles = ['super_admin' => 'Super Admin', 'client_admin' => 'Client Admin', 'noc_viewer' => 'NOC Viewer'];
$active = $active ?? '';
?>
<header class="topbar" id="topbar">
  <a class="brand" href="/dashboards"><img src="<?= asset('img/logo.svg') ?>" alt="" width="26" height="26"><span>OpenGraph</span></a>
  <nav class="nav">
    <a href="/dashboards" class="<?= $active === 'dashboards' ? 'active' : '' ?>">Dashboards</a>
    <?php if (in_array($user['role'], ['super_admin', 'client_admin'], true)): ?>
    <a href="/admin" class="<?= $active === 'admin' ? 'active' : '' ?>">Administração</a>
    <?php endif; ?>
  </nav>
  <div class="topbar-slot" id="topbar-slot"></div>
  <div class="user-menu">
    <button class="btn ghost sm" id="btn-user" aria-haspopup="true" title="<?= e($user['email']) ?>">
      <span class="avatar"><?= e(mb_strtoupper(mb_substr($user['name'], 0, 1))) ?></span>
      <span class="hide-sm"><?= e($user['name']) ?></span>
      <span class="badge role-<?= e($user['role']) ?>"><?= e($roles[$user['role']] ?? $user['role']) ?></span>
    </button>
    <div class="dropdown" id="user-dropdown" hidden>
      <button class="dropdown-item" id="btn-change-password">Alterar senha</button>
      <button class="dropdown-item danger" id="btn-logout">Sair</button>
    </div>
  </div>
</header>
