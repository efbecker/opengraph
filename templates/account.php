<?php
$title = 'Segurança da conta';
$scripts = ['js/pages/account.js'];
$active = 'account';
include __DIR__ . '/partials/head.php';
include __DIR__ . '/partials/topbar.php';
?>
<main class="page narrow">
  <div class="page-head"><div><h1>Segurança da conta</h1><p class="muted">Verificação em duas etapas (2FA) com aplicativo autenticador.</p></div></div>
  <?php if ($mustEnroll): ?>
  <div class="alert warn">A política de segurança exige verificação em duas etapas para o seu perfil. Configure abaixo para continuar usando o OpenGraph.</div>
  <?php endif; ?>
  <section id="account-body" class="card"><div class="skeleton"></div></section>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
