<?php
/** @var array $user */
use OpenGraph\Branding\Branding;
use function OpenGraph\Core\{e, asset};
$roles = ['super_admin' => 'Super Admin', 'client_admin' => 'Client Admin', 'noc_viewer' => 'NOC Viewer'];
$active = $active ?? '';
?>
<header class="topbar" id="topbar">
  <a class="brand<?= Branding::hasCustomLogo() ? ' custom-logo' : '' ?>" href="/dashboards" title="<?= e(Branding::name()) ?>">
    <img src="<?= e(Branding::logoUrl()) ?>" alt="<?= e(Branding::name()) ?>"<?= Branding::hasCustomLogo() ? '' : ' width="26" height="26"' ?>>
    <?php if (!Branding::hasCustomLogo() || Branding::get()['show_name_with_logo']): ?><span><?= e(Branding::name()) ?></span><?php endif; ?>
  </a>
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
      <a class="dropdown-item" href="/account/security">Segurança da conta (2FA)</a>
      <button class="dropdown-item" id="btn-change-password">Alterar senha</button>
      <button class="dropdown-item danger" id="btn-logout">Sair</button>
    </div>
  </div>
</header>
