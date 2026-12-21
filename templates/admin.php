<?php
$title = 'Administração';
$scripts = ['js/pages/admin.js'];
$active = 'admin';
include __DIR__ . '/partials/head.php';
include __DIR__ . '/partials/topbar.php';
$super = $user['role'] === 'super_admin';

// Menu lateral agrupado por seção. Cada item: [aba, rótulo] ou [null, rótulo, link].
$groups = [
    'org' => ['Organização', array_filter([
        $super ? ['tenants', 'Clientes'] : null,
        ['users', 'Usuários'],
        !empty($shareLinks) ? ['share', 'Links públicos'] : null,
    ])],
    'integrations' => ['Integrações', $super ? [
        ['zabbix', 'Zabbix'],
        ['templates', 'Modelos'],
        ['smtp', 'Servidor de E-mail'],
        ['ldap', 'Active Directory'],
    ] : []],
    'appearance' => ['Aparência', $super ? [
        ['branding', 'Branding'],
    ] : []],
    'system' => ['Sistema', array_filter([
        $super ? ['backup', 'Backup'] : null,
        $super ? ['security', 'Segurança e Atualizações'] : null,
        $super ? ['fail2ban', 'Fail2Ban'] : null,
        $super ? ['certificate', 'Certificado/HTTPS'] : null,
        ['audit', 'Auditoria'],
        $super ? ['maintenance', 'Manutenção'] : null,
    ])],
];
?>
<main class="page">
  <div class="page-head"><div><h1>Central do Administrador</h1><p class="muted">Clientes, usuários, integrações Zabbix, modelos de dashboard, e-mail, Active Directory, identidade visual e segurança.</p></div></div>
  <div class="admin-layout">
    <button class="btn ghost admin-menu-toggle" id="admin-menu-toggle" aria-expanded="false" aria-controls="admin-tabs">☰ <span id="admin-menu-current">Menu</span></button>
    <nav class="admin-side" role="tablist" aria-orientation="vertical" id="admin-tabs">
      <?php foreach ($groups as $gid => [$gLabel, $items]): if (!$items) continue; ?>
      <div class="side-group" data-group="<?= $gid ?>">
        <div class="side-group-title"><?= htmlspecialchars($gLabel) ?> <span class="side-count" hidden></span></div>
        <?php foreach ($items as $it): ?>
          <?php if ($it[0] === null): ?>
          <a class="side-item side-link" href="<?= htmlspecialchars($it[2]) ?>"><?= htmlspecialchars($it[1]) ?> <span class="muted">↗</span></a>
          <?php else: ?>
          <button class="side-item" role="tab" data-tab="<?= $it[0] ?>"><span><?= htmlspecialchars($it[1]) ?></span><span class="side-count" hidden></span></button>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </nav>
    <section id="tab-body" class="tab-body"></section>
  </div>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
