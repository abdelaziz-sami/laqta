<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\UserError;

$isXhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect(url('index.php'));
}

function upload_failed(string $message, int $status, bool $isXhr): void
{
    global $config;
    if ($isXhr) {
        json_out(['error' => $message], $status);
    }
    $title = 'مشكلة في الرفع';
    $detail = '';
    require dirname(__DIR__) . '/app/views/error.php';
    exit;
}

$url = trim((string)($_POST['url'] ?? ''));
$hasFile = isset($_FILES['video']) && is_array($_FILES['video'])
    && (int)($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

try {
    if (!$hasFile && $url !== '') {
        // طلب من لينك: التنزيل بيحصل في العامل، مش هنا
        $job = clip_create_url_job($config, $url);
        $id = (string)$job['id'];
        if ($isXhr) {
            json_out(['id' => $id, 'url' => url('job.php?id=' . $id)], 201);
        }
        redirect(url('job.php?id=' . $id));
    }

    // الحجم الكلي للطلب أكبر من post_max_size؟ (PHP بيقطع الرفع قبل السكربت)
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postMax = ini_bytes((string)ini_get('post_max_size'));
    if ($contentLength > 0 && $postMax > 0 && $contentLength > $postMax) {
        throw new UserError('الملف أكبر من الحد المسموح على السيرفر (' . fmt_bytes($postMax) . ').', 413);
    }

    if (!isset($_FILES['video']) || !is_array($_FILES['video'])) {
        throw new UserError('مفيش فيديو وصل للسيرفر. جرب تاني.', 400);
    }
    $code = (int)($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($code !== UPLOAD_ERR_OK) {
        throw new UserError(clip_upload_error($code), $code === UPLOAD_ERR_INI_SIZE ? 413 : 400);
    }
    if (!is_uploaded_file((string)$_FILES['video']['tmp_name'])) {
        throw new UserError('الملف مش مرفوع بشكل سليم.', 400);
    }

    $job = clip_create_job($config, $_FILES['video']);
} catch (UserError $e) {
    upload_failed($e->getMessage(), $e->status, $isXhr);
} catch (\Throwable $e) {
    error_log('upload: ' . $e->getMessage());
    upload_failed('حصلت مشكلة وأنا بستلم الملف. جرب تاني.', 500, $isXhr);
}

$id = (string)$job['id'];
if ($isXhr) {
    json_out([
        'id'         => $id,
        'url'        => url('job.php?id=' . $id),
        'status_url' => url('api.php?action=status&id=' . $id),
        'result_url' => url('result.php?id=' . $id),
    ], 201);
}
redirect(url('job.php?id=' . $id));
