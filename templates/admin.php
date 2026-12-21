<?php
$title = 'Administração';
$scripts = ['js/pages/admin.js'];
$active = 'admin';
include __DIR__ . '/partials/head.php';
include __DIR__ . '/partials/topbar.php';
$super = $user['role'] === 'super_admin';
?>
<main class="page">
  <div class="page-head"><div><h1>Central do Administrador</h1><p class="muted">Clientes, usuários, integrações Zabbix, modelos de dashboard, e-mail, Active Directory, identidade visual e segurança.</p></div></div>
  <nav class="tabs" role="tablist" id="admin-tabs">
    <?php if ($super): ?><button role="tab" data-tab="tenants">Clientes</button><?php endif; ?>
    <button role="tab" data-tab="users">Usuários</button>
    <?php if ($super): ?><button role="tab" data-tab="zabbix">Integrações Zabbix</button>
    <button role="tab" data-tab="templates">Modelos</button>
    <button role="tab" data-tab="smtp">Servidor de E-mail</button>
    <button role="tab" data-tab="ldap">Active Directory</button>
    <button role="tab" data-tab="branding">Branding</button>
    <button role="tab" data-tab="backup">Backup</button>
    <button role="tab" data-tab="security">Segurança e Atualizações</button>
    <button role="tab" data-tab="fail2ban">Fail2Ban</button><?php endif; ?>
    <button role="tab" data-tab="audit">Auditoria</button>
    <?php if ($super): ?><a class="tab-link" href="/setup">Manutenção /setup ↗</a><?php endif; ?>
  </nav>
  <section id="tab-body" class="tab-body"></section>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
