<?php
use OpenGraph\Branding\Branding;
use function OpenGraph\Core\e;
$custom = Branding::hasCustomLogo();
?>
<div class="auth-brand<?= $custom ? ' custom-logo' : '' ?>">
  <img src="<?= e(Branding::logoUrl()) ?>" alt="<?= e(Branding::name()) ?>"<?= $custom ? '' : ' width="34" height="34"' ?>>
  <?php if (!$custom || Branding::get()['show_name_with_logo']): ?><span><?= e(Branding::name()) ?></span><?php endif; ?>
</div>
