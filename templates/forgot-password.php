<?php
$title = 'Recuperar senha';
$bodyClass = 'auth-page';
$scripts = ['js/pages/auth.js'];
include __DIR__ . '/partials/head.php';
?>
<main class="auth-card">
  <?php include __DIR__ . '/partials/auth-brand.php'; ?>
  <h2>Recuperar senha</h2>
  <p class="muted">Informe seu e-mail. Se ele estiver cadastrado, enviaremos um link válido por 30 minutos.</p>
  <form id="forgot-form" class="form" novalidate>
    <label>E-mail
      <input type="email" name="email" autocomplete="email" required autofocus>
    </label>
    <div class="form-error" role="alert" hidden></div>
    <div class="form-success" role="status" hidden></div>
    <button class="btn primary block" type="submit">Enviar link</button>
  </form>
  <p class="center small"><a href="/login">Voltar ao login</a></p>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
