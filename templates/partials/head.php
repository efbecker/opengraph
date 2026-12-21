<?php
/** @var string $title */
use OpenGraph\Branding\Branding;
use OpenGraph\Core\Session;
use function OpenGraph\Core\{e, asset};
?><!doctype html>
<html lang="pt-BR" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(Session::csrfToken()) ?>">
<meta name="color-scheme" content="dark">
<?= $headExtra ?? '' /* fixed markup from the template, never user input */ ?>
<?php $brandName = Branding::name(); $favicon = Branding::favicon(); $brandCss = Branding::css(); ?>
<title><?= e($title ?? $brandName) ?> · <?= e($brandName) ?></title>
<link rel="icon" href="<?= e($favicon['url']) ?>" type="<?= e($favicon['type']) ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
<?php if ($brandCss !== ''): ?><style id="branding-css"><?= $brandCss ?></style><?php endif; ?>
<?php foreach (($styles ?? []) as $s): ?>
<link rel="stylesheet" href="<?= asset($s) ?>">
<?php endforeach; ?>
</head>
<body class="<?= e($bodyClass ?? '') ?>">
