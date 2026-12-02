<?php
/** @var string $title */
use OpenGraph\Core\Session;
use function OpenGraph\Core\{e, asset};
?><!doctype html>
<html lang="pt-BR" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(Session::csrfToken()) ?>">
<meta name="color-scheme" content="dark">
<title><?= e($title ?? 'OpenGraph') ?> · OpenGraph</title>
<link rel="icon" href="<?= asset('img/logo.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
<?php foreach (($styles ?? []) as $s): ?>
<link rel="stylesheet" href="<?= asset($s) ?>">
<?php endforeach; ?>
</head>
<body class="<?= e($bodyClass ?? '') ?>">
