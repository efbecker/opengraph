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
    <label>Usuário ou e-mail
      <input type="text" name="login" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
    </label>
    <label>Senha
      <input type="password" name="password" autocomplete="current-password" required>
    </label>
    <div class="form-error" role="alert" hidden></div>
    <button class="btn primary block" type="submit">Entrar</button>
  </form>
  <form id="mfa-form" class="form" novalidate hidden>
    <p class="muted center">Verificação em duas etapas</p>
    <label>Código do aplicativo autenticador
      <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="11" pattern="[0-9 ]{6,7}|[A-Za-z2-7]{5}-?[A-Za-z2-7]{5}" required class="mono otp-input" placeholder="000000">
    </label>
    <p class="hint">Sem acesso ao celular? Digite um dos seus códigos de recuperação (formato <span class="mono">xxxxx-xxxxx</span>).</p>
    <div class="form-error" role="alert" hidden></div>
    <button class="btn primary block" type="submit">Verificar</button>
    <p class="center small"><a href="/login" id="mfa-cancel">Voltar</a></p>
  </form>
  <p class="center small" id="forgot-link"><a href="/forgot-password">Esqueci minha senha</a></p>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
