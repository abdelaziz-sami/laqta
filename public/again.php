<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\UserError;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect(url('index.php'));
}

$id   = (string)($_POST['id'] ?? '');
$mode = (string)($_POST['mode'] ?? 'another');

try {
    if ($mode === 'start') {
        clip_job_start($config, $id, (string)($_POST['start'] ?? ''));
    } else {
        clip_job_another($config, $id);
    }
} catch (UserError $e) {
    $title = 'مش قادر أعمل لقطة تانية';
    $message = $e->getMessage();
    $detail = '';
    require dirname(__DIR__) . '/app/views/error.php';
    exit;
}

redirect(url('job.php?id=' . $id));
