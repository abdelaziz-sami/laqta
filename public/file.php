<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;

$id = (string)($_GET['id'] ?? '');
$key = (string)($_GET['f'] ?? '');

$map = [
    'sticker' => ['file' => 'sticker.webm', 'type' => 'video/webm'],
    'clip'    => ['file' => 'clip.mp4',    'type' => 'video/mp4'],
    'square'  => ['file' => 'wa.mp4',      'type' => 'video/mp4'],
    'voice'   => ['file' => 'voice.ogg',   'type' => 'audio/ogg'],
];

if (!Jobs::validId($id) || !isset($map[$key])) {
    http_response_code(404);
    exit('Not found');
}

$path = jobs_repo($config)->dir($id) . '/files/' . $map[$key]['file'];
if (!is_file($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('الملف مش موجود. ممكن يكون اتمسح بعد ' . (int)$config['keep_hours'] . ' ساعات.');
}

$size = (int)filesize($path);
$type = $map[$key]['type'];
$download = isset($_GET['download']);
$filename = $map[$key]['file'];

header('Content-Type: ' . $type);
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $filename . '"');

if ($download) {
    header('Content-Length: ' . $size);
    $fp = fopen($path, 'rb');
    if ($fp) {
        fpassthru($fp);
        fclose($fp);
    }
    exit;
}

// Range للفيديو: المتصفح بيطلب أجزاء عشان يعرض ويقدّم/يرجع
$start = 0;
$end = $size - 1;
$range = $_SERVER['HTTP_RANGE'] ?? '';
if ($range !== '' && preg_match('/bytes=(\d*)-(\d*)/', $range, $m)) {
    if ($m[1] === '' && $m[2] !== '') {
        $start = max(0, $size - (int)$m[2]);
    } elseif ($m[1] !== '') {
        $start = (int)$m[1];
    }
    if ($m[2] !== '' && $m[1] !== '') {
        $end = min($size - 1, (int)$m[2]);
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

$length = $end - $start + 1;
header('Content-Length: ' . $length);

$fp = fopen($path, 'rb');
if (!$fp) {
    http_response_code(500);
    exit;
}
fseek($fp, $start);
$left = $length;
while ($left > 0 && !feof($fp)) {
    $chunk = fread($fp, min(65536, $left));
    if ($chunk === false || $chunk === '') {
        break;
    }
    echo $chunk;
    $left -= strlen($chunk);
    if (connection_aborted()) {
        break;
    }
}
fclose($fp);
