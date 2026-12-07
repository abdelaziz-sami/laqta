<?php
declare(strict_types=1);

/**
 * API بسيط (JSON) لنفس الموقع — عشان أي عميل تاني يقدر يستخدمه
 * من غير ما يعدي على الصفحات.
 *
 *   POST api.php?action=create            ملف الفيديو في الحقل video (multipart)
 *   GET  api.php?action=status&id=...     حالة الطلب والمخرجات
 *   POST api.php?action=another&id=...    لقطة تانية (من غير رفع تاني)
 *   POST api.php?action=start&id=...&start=1:23   لقطة من وقت معين
 *   GET  api.php?action=file&id=...&f=clip        الملف نفسه (بيدعم Range)
 *
 * نفس المسارات متاحة كمان بالشكل /api/jobs/<id>/another على Apache
 * (شوف .htaccess)، وكل الردود JSON.
 *
 * المصادقة: لو CLIP_API_KEY متظبط، لازم هيدر X-Api-Key في كل طلب.
 * الطلب نفسه بيتعرف بالـ id (32 حرف عشوائي) — ده المفتاح الفعلي للطلب.
 */

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;
use Clip\UserError;

// ---------- المصادقة ----------
$apiKey = trim((string)($config['api_key'] ?? ''));
if ($apiKey !== '') {
    $given = (string)($_SERVER['HTTP_X_API_KEY'] ?? ($_GET['key'] ?? ''));
    if (!hash_equals($apiKey, $given)) {
        header('WWW-Authenticate: X-Api-Key');
        json_out(['error' => 'مفتاح الـ API غلط أو ناقص.', 'code' => 'unauthorized'], 401);
    }
}

// ---------- التوجيه ----------
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = strtolower(trim((string)($_GET['action'] ?? '')));
$path = trim((string)($_SERVER['PATH_INFO'] ?? ''), '/');
$segments = $path !== '' ? explode('/', $path) : [];

if ($action === '' && $segments) {
    if ($segments[0] === 'health') {
        $action = 'health';
    } elseif ($segments[0] === 'jobs') {
        if (count($segments) === 1) {
            $action = 'create';
        } else {
            $_GET['id'] = $segments[1];
            $action = $segments[2] ?? 'status';
            if ($action === 'files' && isset($segments[3])) {
                $_GET['f'] = $segments[3];
                $action = 'file';
            }
        }
    }
}
if ($action === '') {
    $action = 'help';
}

$jobs = jobs_repo($config);
$id = (string)($_GET['id'] ?? ($_POST['id'] ?? ''));

function api_job(array $config, string $id): array
{
    $jobs = jobs_repo($config);
    $job = Jobs::validId($id) ? $jobs->get($id) : null;
    if ($job === null) {
        throw new UserError('الطلب ده مش موجود أو اتمسح.', 404);
    }
    return $job;
}

try {
    switch ($action) {
        case 'help':
            json_out([
                'name' => 'لقطة API',
                'endpoints' => [
                    'POST api.php?action=create' => 'ارفع فيديو (multipart, field: video)',
                    'GET api.php?action=status&id={id}' => 'حالة الطلب',
                    'POST api.php?action=another&id={id}' => 'لقطة تانية من نفس الفيديو',
                    'POST api.php?action=start&id={id}&start=1:23' => 'لقطة من وقت معين',
                    'GET api.php?action=file&id={id}&f={clip|sticker|square|voice}' => 'تحميل الملف',
                    'GET api.php?action=health' => 'فحص سريع',
                ],
                'auth' => $config['api_key'] !== '' ? 'X-Api-Key مطلوب' : 'مفتوح (CLIP_API_KEY مش متظبط)',
                'limits' => [
                    'max_upload_bytes' => (int)$config['max_upload_bytes'],
                    'max_duration_sec' => (int)$config['max_duration_sec'],
                ],
                'retention' => [
                    'source_hours'  => (int)$config['source_keep_hours'],
                    'outputs_hours' => (int)$config['keep_hours'],
                ],
                'youtube' => [
                    'enabled' => clip_yt_enabled($config),
                    'note'    => clip_yt_enabled($config)
                        ? 'نفس POST api.php?action=create بحقل url مع لينك يوتيوب/تيك توك. التنزيل بيمر من بروكسي، فالمهمة بتاخد وقت أطول.'
                        : 'مقفول (CLIP_YOUTUBE مش متظبط)؛ لينكات الصفحات بترجع 400.',
                ],
            ]);
            break;

        case 'health':
            json_out(['ok' => true, 'time' => date('c')]);
            break;

        case 'create':
            if ($method !== 'POST') {
                throw new UserError('استخدم POST لرفع فيديو.', 405);
            }
            $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
            $postMax = ini_bytes((string)ini_get('post_max_size'));
            if ($contentLength > 0 && $postMax > 0 && $contentLength > $postMax) {
                throw new UserError('الملف أكبر من الحد المسموح على السيرفر (' . fmt_bytes($postMax) . ').', 413);
            }
            $url = trim((string)($_POST['url'] ?? ''));
            $hasFile = isset($_FILES['video']) && is_array($_FILES['video'])
                && (int)($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if (!$hasFile && $url !== '') {
                $job = clip_create_url_job($config, $url);
                json_out(clip_job_payload($config, $job), 201);
            }
            if (!$hasFile) {
                throw new UserError('مفيش فيديو في الحقل video ولا لينك في الحقل url.', 400);
            }
            $code = (int)($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($code !== UPLOAD_ERR_OK) {
                throw new UserError(clip_upload_error($code), $code === UPLOAD_ERR_INI_SIZE ? 413 : 400);
            }
            if (!is_uploaded_file((string)$_FILES['video']['tmp_name'])) {
                throw new UserError('الملف مش مرفوع بشكل سليم.', 400);
            }
            $job = clip_create_job($config, $_FILES['video']);
            json_out(clip_job_payload($config, $job), 201);
            break;

        case 'status':
            if ($method !== 'GET') {
                throw new UserError('استخدم GET.', 405);
            }
            json_out(clip_job_payload($config, api_job($config, $id)));
            break;

        case 'another':
            if ($method !== 'POST') {
                throw new UserError('استخدم POST.', 405);
            }
            $job = clip_job_another($config, $id);
            json_out(clip_job_payload($config, $job), 202);
            break;

        case 'start':
            if ($method !== 'POST') {
                throw new UserError('استخدم POST.', 405);
            }
            $raw = (string)($_POST['start'] ?? ($_GET['start'] ?? ''));
            $job = clip_job_start($config, $id, $raw);
            json_out(clip_job_payload($config, $job), 202);
            break;

        case 'file':
            $key = (string)($_GET['f'] ?? '');
            $path = clip_output_path($config, $id, $key);
            if ($path === null) {
                throw new UserError('الملف مش موجود أو اتمسح.', 404);
            }
            $map = clip_output_map();
            clip_stream_file($path, $map[$key]['type'], $map[$key]['file'], isset($_GET['download']));
            exit;

        default:
            throw new UserError('عملية غير معروفة: ' . $action, 404);
    }
} catch (UserError $e) {
    json_out(['error' => $e->getMessage(), 'id' => $id !== '' ? $id : null], $e->status);
} catch (\Throwable $e) {
    error_log('api: ' . $e->getMessage());
    json_out(['error' => 'حصلت مشكلة في السيرفر.', 'detail' => $e->getMessage()], 500);
}
