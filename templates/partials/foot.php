<?php use function OpenGraph\Core\asset; ?>
<div id="toast-root" class="toast-root" aria-live="polite"></div>
<?php foreach (($scripts ?? []) as $s): ?>
<script type="module" src="<?= asset($s) ?>"></script>
<?php endforeach; ?>
</body>
</html>
