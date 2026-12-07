<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;

$isXhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

function fail(string $message, string $detail = '', int $code = 400, bool $isXhr = false): void
{
    if ($isXhr) {
        json_out(['error' => $message, 'detail' => $detail], $code);
    }
    global $config;
    $title = 'مشكلة في الرفع';
    require dirname(__DIR__) . '/app/views/error.php';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect(url('index.php'));
}

// 1) الرفع نفسه فشل على مستوى PHP (الحجم غالبًا)
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
$postMax = ini_bytes((string)ini_get('post_max_size'));
if ($contentLength > 0 && $postMax > 0 && $contentLength > $postMax) {
    fail(
        'الملف أكبر من الحد المسموح على السيرفر (' . fmt_bytes($postMax) . ').',
        'post_max_size=' . ini_get('post_max_size'),
        413,
        $isXhr
    );
}

if (!isset($_FILES['video']) || !is_array($_FILES['video'])) {
    fail('مفيش فيديو وصل للسيرفر. جرب تاني.', 'no file in request', 400, $isXhr);
}

$file = $_FILES['video'];
$errorCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($errorCode !== UPLOAD_ERR_OK) {
    $map = [
        UPLOAD_ERR_INI_SIZE   => 'الملف أكبر من الحد المسموح على السيرفر.',
        UPLOAD_ERR_FORM_SIZE  => 'الملف أكبر من الحد المسموح.',
        UPLOAD_ERR_PARTIAL    => 'الرفع اتقطع في النص. جرب تاني.',
        UPLOAD_ERR_NO_FILE    => 'مفيش ملف مختار.',
        UPLOAD_ERR_NO_TMP_DIR => 'السيرفر مش لاقي مكان مؤقت للرفع.',
        UPLOAD_ERR_CANT_WRITE => 'السيرفر مش قادر يكتب الملف.',
        UPLOAD_ERR_EXTENSION  => 'الرفع اتوقف بسبب إضافة على السيرفر.',
    ];
    fail($map[$errorCode] ?? 'الرفع فشل.', 'upload error ' . $errorCode, 400, $isXhr);
}

$size = (int)($file['size'] ?? 0);
$maxBytes = effective_max_bytes($config);
if ($size <= 0) {
    fail('الملف فاضي.', 'zero size', 400, $isXhr);
}
if ($size > $maxBytes) {
    fail('الملف كبير أوي. الحد ' . fmt_bytes($maxBytes) . '.', 'size ' . $size, 413, $isXhr);
}
if (!is_uploaded_file((string)$file['tmp_name'])) {
    fail('الملف مش مرفوع بشكل سليم.', 'not an uploaded file', 400, $isXhr);
}

// 2) الامتداد (بس للاسم المخزن، مش ثقة في المحتوى)
$allowed = ['mp4', 'mov', 'm4v', 'mkv', 'webm', 'avi', '3gp', 'mpg', 'mpeg', 'ts', 'mts'];
$originalName = (string)($file['name'] ?? 'video');
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
if (!in_array($ext, $allowed, true)) {
    fail('الملف ده مش فيديو مدعوم. جرّب mp4 أو mov أو mkv أو webm.', 'ext=' . $ext, 415, $isXhr);
}

// 3) الحدود والطابور
if (!rate_limit_hit($config, client_ip(), (int)$config['max_jobs_per_hour'])) {
    fail('عملت طلبات كتير في وقت قصير. استنى شوية وجرب تاني.', 'rate limited', 429, $isXhr);
}

$jobs = jobs_repo($config);
if ($jobs->queuedCount() >= (int)$config['max_queued']) {
    fail('في طلبات كتير في الطابور دلوقتي. جرب بعد دقيقة.', 'queue full', 503, $isXhr);
}

// 4) إنشاء المهمة ونقل الملف
$job = $jobs->create([
    'ip'   => substr(sha1(client_ip()), 0, 12),
    'source' => [
        'name'   => mb_substr(basename($originalName), 0, 120),
        'bytes'  => $size,
        'ext'    => $ext,
    ],
]);
$id  = $job['id'];
$dir = $jobs->dir($id);
$destination = $dir . '/source.' . $ext;

if (!move_uploaded_file((string)$file['tmp_name'], $destination)) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'مش قادر أحفظ الملف على السيرفر.', 'error' => 'move failed']);
    fail('مش قادر أحفظ الملف على السيرفر. جرب تاني.', 'move_uploaded_file failed', 500, $isXhr);
}
@chmod($destination, 0640);

// 5) التأكد إنه فيديو فعلاً + المدة
try {
    $info = probe_upload($config, $destination);
} catch (\Throwable $e) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'الملف مش فيديو مقروء.', 'error' => $e->getMessage()]);
    fail('الملف ده مش فيديو مقروء.', $e->getMessage(), 415, $isXhr);
}

$duration = (float)$info['duration'];
if ($duration <= 0) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'مش قادر أقرا طول الفيديو.', 'error' => 'no duration']);
    fail('مش قادر أقرا الفيديو. جرب ملف تاني.', 'no duration', 415, $isXhr);
}
if ($duration > (float)$config['max_duration_sec']) {
    $maxMin = (int)round(((int)$config['max_duration_sec']) / 60);
    $jobs->update($id, ['status' => 'failed', 'message' => 'الفيديو طويل أوي.', 'error' => 'duration ' . $duration]);
    fail('الفيديو طويل أوي. الحد ' . $maxMin . ' دقايق (' . fmt_clock($duration) . ' ده).', 'duration', 413, $isXhr);
}
if ($duration < (float)$config['min_duration_sec']) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'الفيديو قصير أوي.', 'error' => 'duration ' . $duration]);
    fail('الفيديو قصير أوي، لازم ثانية على الأقل.', 'too short', 400, $isXhr);
}

$jobs->update($id, [
    'source' => array_merge((array)$job['source'], [
        'duration' => round($duration, 2),
        'width'    => $info['width'],
        'height'   => $info['height'],
        'vcodec'   => $info['vcodec'],
        'audio'    => $info['audio'],
    ]),
    'message' => 'في الطابور',
]);
$jobs->log($id, 'queued', 'اترفع ' . fmt_bytes($size) . ' · ' . fmt_clock($duration));

// 6) الطابور + تشغيل العامل
$jobs->enqueue($id);
spawn_worker($config);

if ($isXhr) {
    json_out(['id' => $id, 'url' => url('job.php?id=' . $id)]);
}
redirect(url('job.php?id=' . $id));
