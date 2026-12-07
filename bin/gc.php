#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * تنظيف يدوي/من cron: بيمسح المهام القديمة وملفاتها.
 *   php bin/gc.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

$jobs = jobs_repo($config);
$removed = $jobs->purge((int)$config['keep_hours'] * 3600, (int)$config['source_keep_hours'] * 3600);

// ملفات الحدود القديمة
$limits = rtrim((string)$config['storage'], '/') . '/limits';
foreach (@scandir($limits) ?: [] as $name) {
    if ($name === '.' || $name === '..') {
        continue;
    }
    $path = $limits . '/' . $name;
    if (is_file($path) && @filemtime($path) < time() - 7200) {
        @unlink($path);
    }
}

echo 'تمسح ' . $removed . " مهمة قديمة.\n";
