<?php guard_direct_access(); ?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title ?? 'لقطة') ?> · <?= h($config['app_name']) ?></title>
<link rel="stylesheet" href="<?= h(url('assets/style.css')) ?>">
</head>
<body>
<header class="top">
  <a class="brand" href="<?= h(url('index.php')) ?>">
    <span class="logo" aria-hidden="true"><?= icon('scissors') ?></span>
    <span class="brand-text">
      <b><?= h($config['app_name']) ?></b>
      <small>ستيكر + كليب + مربع واتساب</small>
    </span>
  </a>
</header>
<main class="wrap">
