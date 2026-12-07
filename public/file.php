<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;

$id  = (string)($_GET['id'] ?? '');
$key = (string)($_GET['f'] ?? '');

$map = clip_output_map();
if (!Jobs::validId($id) || !isset($map[$key])) {
    http_response_code(404);
    exit('Not found');
}

$path = clip_output_path($config, $id, $key);
if ($path === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('الملف مش موجود. ممكن يكون اتمسح بعد ' . (int)$config['keep_hours'] . ' ساعات.');
}

clip_stream_file($path, $map[$key]['type'], $map[$key]['file'], isset($_GET['download']));
