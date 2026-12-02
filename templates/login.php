<?php
use function OpenGraph\Core\e;
$title = 'Entrar';
$bodyClass = 'auth-page';
$scripts = ['js/pages/auth.js'];
include __DIR__ . '/partials/head.php';
?>
<main class="auth-card">
  <?php include __DIR__ . '/partials/auth-brand.php'; ?>
  <?php if (\OpenGraph\Branding\Branding::get()['tagline'] !== ''): ?><p class="muted center"><?= e(\OpenGraph\Branding\Branding::get()['tagline']) ?></p><?php endif; ?>
  <form id="login-form" class="form" novalidate>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <label>E-mail
      <input type="email" name="email" autocomplete="username" required autofocus>
    </label>
    <label>Senha
      <input type="password" name="password" autocomplete="current-password" required>
    </label>
    <div class="form-error" role="alert" hidden></div>
    <button class="btn primary block" type="submit">Entrar</button>
  </form>
  <p class="center small"><a href="/forgot-password">Esqueci minha senha</a></p>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
