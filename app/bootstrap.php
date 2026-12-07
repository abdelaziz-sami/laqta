<?php
declare(strict_types=1);

/**
 * نقطة التحميل المشتركة لكل الصفحات والعامل.
 * بتحمّل الإعدادات، تسجّل autoload، وتظبط معالجة الأخطاء والتوقيت.
 */

if (!defined('CLIPWEB')) {
    define('CLIPWEB', true);
}

$root = dirname(__DIR__);
$config = require __DIR__ . '/config.php';

// متغيرات البيئة تغلب الملف (أنسب للاستضافات اللي بتدي لوحة متغيرات)
$envMap = [
    'storage' => 'CLIP_STORAGE',
    'ffmpeg'  => 'FFMPEG_BIN',
    'ffprobe' => 'FFPROBE_BIN',
    'php_bin' => 'PHP_BIN',
];
foreach ($envMap as $key => $envName) {
    $v = getenv($envName);
    if ($v !== false && $v !== '') {
        $config[$key] = $v;
    }
}
foreach ([
    'CLIP_MAX_UPLOAD_MB' => ['max_upload_bytes', 1024 * 1024],
    'CLIP_MAX_DURATION'  => ['max_duration_sec', 1],
    'CLIP_KEEP_HOURS'    => ['keep_hours', 1],
] as $envName => [$key, $mult]) {
    $v = getenv($envName);
    if ($v !== false && $v !== '') {
        $config[$key] = (int)$v * $mult;
    }
}

// إعدادات مخزن البروكسيهات (يوتيوب) من البيئة
foreach ([
    'CLIP_PROXY_TARGET'      => 'proxy_pool_target',
    'CLIP_PROXY_TRIES'       => 'proxy_tries',
    'CLIP_PROXY_BUDGET'      => 'proxy_refresh_budget',
    'CLIP_PROXY_REFRESH'     => 'proxy_refresh_minutes',
    'CLIP_PROXY_PROBE_LIMIT' => 'proxy_probe_limit',
    'CLIP_PROXY_CONCURRENCY' => 'proxy_concurrency',
    'CLIP_PROXY_SLICE_BUDGET' => 'proxy_slice_budget',
    'CLIP_PROXY_SLICE_SIZE'   => 'proxy_slice_candidates',
    'CLIP_PROXY_SLICE_MINUTES' => 'proxy_slice_minutes',
] as $envName => $key) {
    $v = getenv($envName);
    if ($v !== false && $v !== '' && (int)$v > 0) {
        $config[$key] = (int)$v;
    }
}

$config['root']   = $root;
$config['is_cli'] = PHP_SAPI === 'cli';

date_default_timezone_set($config['timezone']);

spl_autoload_register(static function (string $class) use ($root): void {
    if (strncmp($class, 'Clip\\', 5) === 0) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 5)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require __DIR__ . '/helpers.php';
require __DIR__ . '/Downloader.php';
require __DIR__ . '/YouTube.php';
require __DIR__ . '/actions.php';

// مجلدات التخزين
$storage = rtrim((string)$config['storage'], '/');
foreach (['jobs', 'queue', 'running', 'logs', 'limits', 'tmp'] as $dir) {
    $path = $storage . '/' . $dir;
    if (!is_dir($path)) {
        @mkdir($path, 0775, true);
    }
}

if ($config['is_cli']) {
    // العامل بيشتغل من غير حد زمني
    @set_time_limit(0);
} else {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', $storage . '/logs/php.log');
    // الرفع نفسه بس هو اللي بيستهلك وقت الطلب؛ التجهيز بيحصل في الخلفية
    @set_time_limit(120);
    ini_set('memory_limit', '256M');
}
