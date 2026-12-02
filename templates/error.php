<?php
use function OpenGraph\Core\e;
$title = 'Erro ' . $status;
$bodyClass = 'auth-page';
include __DIR__ . '/partials/head.php';
?>
<main class="auth-card">
  <div class="auth-brand"><span class="logo-dot"></span> OpenGraph</div>
  <h1 class="error-code"><?= (int) $status ?></h1>
  <p class="muted"><?= e($message) ?></p>
  <p><a class="btn primary" href="/">Voltar ao início</a></p>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
