<?php
declare(strict_types=1);

/**
 * واجهة API للبوت (محمية بمفتاح مشترك).
 *
 *   POST /api.php        multipart/form-data: video=<file>   +  X-Api-Token: <token>
 *        بيرجع: {"id": "...", "status": "queued", "status_url": "..."}
 *
 *   GET  /api.php?id=<job id>   +  X-Api-Token: <token>
 *        بيرجع حالة المهمة، ولما تخلص بيرجع روابط التحميل الأربعة.
 *
 * المفتاح بيتقرا من متغير البيئة CLIP_API_TOKEN ومش موجود في الكود ولا في الريبو.
 * المهمة بتدخل نفس الطابور ونفس العامل ونفس خط الإنتاج اللي الصفحات بتستخدمه.
 */

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;

/** رابط مطلق (البوت مش هيعرف يكمّل مسار نسبي) */
function api_abs_url(string $path): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir  = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    if ($dir === '.' || $dir === '\\') {
        $dir = '';
    }
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/' . ltrim($path, '/');
}

/** المفتاح المشترك من متغير البيئة */
$expected = trim((string)($config['api_token'] ?? ''));
if ($expected === '') {
    json_out(['error' => 'api_disabled', 'detail' => 'CLIP_API_TOKEN is not configured on this server'], 503);
}

$given = (string)($_SERVER['HTTP_X_API_TOKEN'] ?? $_SERVER['HTTP_X_CLIP_TOKEN'] ?? '');
if ($given === '' && isset($_POST['token']) && is_string($_POST['token'])) {
    $given = $_POST['token'];
}
if ($given === '' && isset($_GET['token']) && is_string($_GET['token'])) {
    $given = $_GET['token'];
}
if ($given === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $auth = (string)$_SERVER['HTTP_AUTHORIZATION'];
    if (stripos($auth, 'Bearer ') === 0) {
        $given = trim(substr($auth, 7));
    }
}
if ($given === '' || !hash_equals($expected, $given)) {
    header('WWW-Authenticate: Bearer');
    json_out(['error' => 'unauthorized', 'detail' => 'missing or wrong token'], 401);
}

/** شكل المهمة في الرد */
function api_job_payload(array $job, array $config): array
{
    $id     = (string)$job['id'];
    $status = (string)($job['status'] ?? 'queued');
    $labels = [
        'clip'    => 'كليب 720x1280 مع الصوت',
        'sticker' => 'ستيكر تليجرام webm',
        'square'  => 'نسخة مربعة للواتساب',
        'voice'   => 'الصوت لوحده ogg',
    ];
    $outputs = [];
    foreach ((array)($job['outputs'] ?? []) as $key => $info) {
        if (!isset($labels[$key])) {
            continue;
        }
        $outputs[$key] = [
            'label'        => $labels[$key],
            'url'          => api_abs_url('file.php?id=' . $id . '&f=' . $key),
            'download_url' => api_abs_url('file.php?id=' . $id . '&f=' . $key . '&download=1'),
            'bytes'        => (int)($info['bytes'] ?? 0),
        ];
    }

    $source = (array)($job['source'] ?? []);
    $window = $job['window'] ?? null;
    if (is_array($window) && isset($window['start'], $window['end'])) {
        $window = ['start' => (float)$window['start'], 'end' => (float)$window['end']];
    } else {
        $window = null;
    }

    // روابط مسطّحة بأسماء البوت (sticker / video / wa / voice) + تفصيل في outputs
    $sticker = $outputs['sticker']['url'] ?? null;
    $video   = $outputs['clip']['url'] ?? null;
    $wa      = $outputs['square']['url'] ?? null;
    $voice   = $outputs['voice']['url'] ?? null;

    return [
        'id'       => $id,
        'status'   => $status,
        'stage'    => (string)($job['stage'] ?? ''),
        'progress' => (int)($job['progress'] ?? 0),
        'message'  => (string)($job['message'] ?? ''),
        'error'    => $status === 'failed' ? (string)($job['message'] ?? 'فشل') : '',
        'duration' => isset($source['duration']) ? (float)$source['duration'] : null,
        'window'   => $window,
        'candidates' => (int)($config['candidates'] ?? 1),
        'sticker_url' => $sticker,
        'video_url'   => $video,
        'wa_url'      => $wa,
        'voice_url'   => $voice,
        'files'    => ['sticker' => $sticker, 'video' => $video, 'wa' => $wa, 'voice' => $voice],
        'outputs'  => $outputs,
        'page'     => api_abs_url('result.php?id=' . $id),
        'status_url' => api_abs_url('api.php?id=' . $id),
        'elapsed'  => isset($job['started']) ? max(0, time() - (int)$job['started']) : 0,
    ];
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$jobs   = jobs_repo($config);

// ---------------------------------------------------------------- GET: الحالة
if ($method === 'GET') {
    $id  = (string)($_GET['id'] ?? $_GET['job'] ?? '');
    $job = Jobs::validId($id) ? $jobs->get($id) : null;
    if ($job === null) {
        json_out(['error' => 'not_found', 'detail' => 'no job with this id'], 404);
    }
    json_out(api_job_payload($job, $config));
}

if ($method !== 'POST') {
    json_out(['error' => 'method_not_allowed'], 405);
}

// ---------------------------------------------------------------- POST: مهمة جديدة
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
$postMax = ini_bytes((string)ini_get('post_max_size'));
if ($contentLength > 0 && $postMax > 0 && $contentLength > $postMax) {
    json_out(['error' => 'too_large', 'detail' => 'bigger than post_max_size (' . ini_get('post_max_size') . ')'], 413);
}

$file = null;
foreach (['video', 'file', 'document'] as $field) {
    if (isset($_FILES[$field]) && is_array($_FILES[$field])) {
        $file = $_FILES[$field];
        break;
    }
}
if ($file === null) {
    json_out(['error' => 'no_file', 'detail' => 'send the video as multipart field "video"'], 400);
}

$errorCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($errorCode !== UPLOAD_ERR_OK) {
    json_out(['error' => 'upload_failed', 'detail' => 'php upload error ' . $errorCode], 400);
}

$size = (int)($file['size'] ?? 0);
$maxBytes = effective_max_bytes($config);
if ($size <= 0) {
    json_out(['error' => 'empty_file'], 400);
}
if ($size > $maxBytes) {
    json_out(['error' => 'too_large', 'detail' => 'max ' . $maxBytes . ' bytes'], 413);
}
if (!is_uploaded_file((string)$file['tmp_name'])) {
    json_out(['error' => 'bad_upload'], 400);
}

$allowed = ['mp4', 'mov', 'm4v', 'mkv', 'webm', 'avi', '3gp', 'mpg', 'mpeg', 'ts', 'mts'];
$originalName = (string)($file['name'] ?? 'video.mp4');
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
if ($ext === '') {
    $ext = 'mp4';
}
if (!in_array($ext, $allowed, true)) {
    json_out(['error' => 'unsupported_type', 'detail' => 'ext=' . $ext], 415);
}

$limit = (int)($config['api_jobs_per_hour'] ?? $config['max_jobs_per_hour']);
if (!rate_limit_hit($config, client_ip(), $limit)) {
    json_out(['error' => 'rate_limited', 'detail' => 'max ' . $limit . ' jobs per hour'], 429);
}

if ($jobs->queuedCount() >= (int)$config['max_queued']) {
    json_out(['error' => 'queue_full', 'detail' => 'try again in a minute'], 503);
}

$job = $jobs->create([
    'ip'     => substr(sha1(client_ip()), 0, 12),
    'source' => [
        'name'  => mb_substr(basename($originalName), 0, 120),
        'bytes' => $size,
        'ext'   => $ext,
        'via'   => 'api',
    ],
]);
$id  = $job['id'];
$dir = $jobs->dir($id);
$destination = $dir . '/source.' . $ext;

if (!move_uploaded_file((string)$file['tmp_name'], $destination)) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'مش قادر أحفظ الملف على السيرفر.', 'error' => 'move failed']);
    json_out(['error' => 'storage_failed'], 500);
}
@chmod($destination, 0640);

try {
    $info = probe_upload($config, $destination);
} catch (\Throwable $e) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'الملف مش فيديو مقروء.', 'error' => $e->getMessage()]);
    json_out(['error' => 'not_video', 'detail' => $e->getMessage()], 415);
}

$duration = (float)($info['duration'] ?? 0);
if ($duration <= 0) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'مش قادر أقرا طول الفيديو.', 'error' => 'no duration']);
    json_out(['error' => 'not_video', 'detail' => 'no duration'], 415);
}
if ($duration > (float)$config['max_duration_sec']) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'الفيديو طويل أوي.', 'error' => 'duration ' . $duration]);
    json_out(['error' => 'too_long', 'detail' => 'max ' . (int)$config['max_duration_sec'] . ' seconds'], 413);
}
if ($duration < (float)$config['min_duration_sec']) {
    $jobs->update($id, ['status' => 'failed', 'message' => 'الفيديو قصير أوي.', 'error' => 'duration ' . $duration]);
    json_out(['error' => 'too_short'], 400);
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
$jobs->log($id, 'queued', 'اترفع من الـ API · ' . fmt_bytes($size) . ' · ' . fmt_clock($duration));

$jobs->enqueue($id);
spawn_worker($config);

json_out([
    'id'         => $id,
    'status'     => 'queued',
    'status_url' => api_abs_url('api.php?id=' . $id),
    'message'    => 'في الطابور',
], 202);
