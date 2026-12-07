<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;

$id = (string)($_GET['id'] ?? '');
$jobs = jobs_repo($config);
$job = Jobs::validId($id) ? $jobs->get($id) : null;

if ($job === null) {
    json_out(['error' => 'not found'], 404);
}

$status = (string)($job['status'] ?? 'queued');
$outputs = [];
foreach ((array)($job['outputs'] ?? []) as $key => $info) {
    $outputs[$key] = [
        'url'    => url('file.php?id=' . $id . '&f=' . $key),
        'bytes'  => (int)($info['bytes'] ?? 0),
        'label'  => (string)($info['note'] ?? ''),
    ];
}

json_out([
    'id'       => $id,
    'status'   => $status,
    'stage'    => (string)($job['stage'] ?? ''),
    'progress' => (int)($job['progress'] ?? 0),
    'message'  => (string)($job['message'] ?? ''),
    'error'    => $status === 'failed' ? (string)($job['message'] ?? 'فشل') : '',
    'window'   => $job['window'] ?? null,
    'outputs'  => $outputs,
    'result'   => url('result.php?id=' . $id),
    'can_another' => clip_can_another($config, $job),
    'elapsed'  => isset($job['started']) ? max(0, time() - (int)$job['started']) : 0,
]);
