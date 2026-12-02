<?php
use function OpenGraph\Core\e;
$title = 'Redefinir senha';
$bodyClass = 'auth-page';
$scripts = ['js/pages/auth.js'];
include __DIR__ . '/partials/head.php';
?>
<main class="auth-card">
  <div class="auth-brand"><img src="/assets/img/logo.svg" alt="" width="34" height="34"> OpenGraph</div>
  <h2>Definir nova senha</h2>
  <?php if (!$valid): ?>
    <div class="alert error">Este link é inválido, já foi usado ou expirou.</div>
    <p class="center"><a class="btn primary" href="/forgot-password">Solicitar novo link</a></p>
  <?php else: ?>
  <form id="reset-form" class="form" novalidate>
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <label>Nova senha
      <input type="password" name="password" autocomplete="new-password" minlength="12" required autofocus>
    </label>
    <div class="pw-meter"><span></span></div>
    <label>Confirmar senha
      <input type="password" name="password_confirm" autocomplete="new-password" minlength="12" required>
    </label>
    <p class="hint">Mínimo 12 caracteres, combinando ao menos 3 tipos: minúsculas, maiúsculas, números e símbolos.</p>
    <div class="form-error" role="alert" hidden></div>
    <div class="form-success" role="status" hidden></div>
    <button class="btn primary block" type="submit">Salvar nova senha</button>
  </form>
  <?php endif; ?>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
