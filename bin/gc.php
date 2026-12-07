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

// مخلفات yt-dlp المؤقتة (بتتراكم لو العملية اتقتلت)
$sweep = clip_yt_tmp_sweep($config, 300);

echo 'تمسح ' . $removed . " مهمة قديمة.\n";
echo 'تمسح ' . $sweep['removed'] . ' مجلد مؤقت (' . round($sweep['freed'] / 1048576) . " ميجا).\n";
