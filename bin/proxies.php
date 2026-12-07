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

$result = clip_proxy_pool_refresh($config, null, static function (string $m): void {
    echo '  ' . $m . "\n";
});

echo 'مرشحين: ' . $result['candidates'] . "\n";
echo 'بيوصلوا ليوتيوب: ' . $result['reachable'] . "\n";
echo 'شغالين فعلاً: ' . $result['good'] . "\n";
echo 'الوقت: ' . $result['seconds'] . " ثانية\n";
