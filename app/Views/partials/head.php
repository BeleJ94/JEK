<?php
/** @var string|null $title  @var string $appName */
?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0231CF">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e(isset($title) ? $title . ' · ' . $appName : $appName) ?></title>
<link rel="icon" type="image/png" href="<?= e(asset('img/favicon.png')) ?>">
<link rel="apple-touch-icon" href="<?= e(asset('img/logo-mark.png')) ?>">
<link rel="stylesheet" href="<?= e(asset('vendor/dataTables.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
