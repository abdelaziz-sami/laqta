#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * إدارة مخزن البروكسيهات (لينكات يوتيوب).
 *
 *   php bin/proxies.php            # تحديث المخزن الآن + طباعة النتيجة
 *   php bin/proxies.php --stats    # حالة المخزن بس (من غير تحديث)
 *
 * العامل بيحدّث المخزن لوحده كل CLIP_PROXY_REFRESH دقيقة، والأداة دي للفحص اليدوي.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

if (!clip_yt_enabled($config)) {
    fwrite(STDERR, "المفتاح CLIP_YOUTUBE مقفول، فمفيش بروكسيهات. شغّله الأول.\n");
    exit(1);
}

if (in_array('--stats', $argv ?? [], true)) {
    $stats = clip_proxy_pool_stats($config);
    echo 'الإجمالي: ' . $stats['total'] . "\n";
    echo 'الشغال: ' . $stats['fresh'] . "\n";
    echo 'آخر تحديث: ' . ($stats['age_min'] === null ? 'ولا مرة' : 'قبل ' . $stats['age_min'] . ' دقيقة') . "\n";
    foreach (clip_proxy_pool_pick($config, 30) as $proxy) {
        echo '  ' . $proxy . "\n";
    }
    exit(0);
}

$bin = clip_yt_bin($config);
echo 'yt-dlp: ' . ($bin ?? 'مش موجود') . "\n";

// بنلف دفعات لحد ما نوصل للهدف أو نخلص عدد الدفعات المسموح
$rounds = 0;
do {
    $result = clip_proxy_pool_refresh($config, null, static function (string $m): void {
        echo '  ' . $m . "\n";
    });
    $rounds++;
    echo 'دفعة ' . $rounds . ': مرشحين ' . $result['candidates'] . ' · بيوصلوا ' . $result['reachable']
        . ' · شغالين ' . $result['good'] . ' · ' . $result['seconds'] . " ثانية\n";
} while (!$result['done'] && $result['good'] < (int)$config['proxy_pool_target'] && $rounds < 8);

echo 'الإجمالي الشغال: ' . $result['good'] . "\n";
