<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;

function back_with_error(string $id, string $message, string $detail = ''): void
{
    global $config;
    $title = 'مش قادر أعمل لقطة تانية';
    require dirname(__DIR__) . '/app/views/error.php';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect(url('index.php'));
}

$id   = (string)($_POST['id'] ?? '');
$mode = (string)($_POST['mode'] ?? 'another');
$jobs = jobs_repo($config);
$job  = Jobs::validId($id) ? $jobs->get($id) : null;

if ($job === null) {
    redirect(url('index.php'));
}
if (!in_array((string)($job['status'] ?? ''), ['done', 'failed'], true)) {
    redirect(url('job.php?id=' . $id));
}

$windows = is_array($job['windows'] ?? null) ? $job['windows'] : [];
$patch = [
    'status'   => 'queued',
    'stage'    => 'queued',
    'progress' => 0,
    'message'  => 'في الطابور',
    'error'    => '',
    'outputs'  => [],
];

if ($mode === 'start') {
    $raw = trim((string)($_POST['start'] ?? ''));
    $seconds = null;
    if (preg_match('/^(\d{1,3}):([0-5]?\d)$/', $raw, $m)) {
        $seconds = (int)$m[1] * 60 + (int)$m[2];
    } elseif (preg_match('/^\d{1,5}(\.\d+)?$/', $raw)) {
        $seconds = (float)$raw;
    }
    $duration = (float)($job['source']['duration'] ?? 0);
    if ($seconds === null) {
        back_with_error($id, 'مش فاهم الوقت ده. اكتبه زي 1:23 أو 83.');
    }
    if ($duration > 0 && $seconds > $duration - 1) {
        back_with_error($id, 'الوقت ده بعد نهاية الفيديو (' . fmt_clock($duration) . ').');
    }
    $patch['start_override'] = (float)$seconds;
    $patch['candidate'] = 0;
    $patch['windows'] = [];
} else {
    $next = (int)($job['candidate'] ?? 0) + 1;
    if ($windows && $next >= count($windows)) {
        back_with_error($id, 'مفيش لقطات تانية في الفيديو ده.');
    }
    if (!$windows) {
        back_with_error($id, 'مفيش لقطات مخزنة للطلب ده. ارفع الفيديو تاني.');
    }
    $patch['candidate'] = $next;
    $patch['start_override'] = null;
}

$jobs->update($id, $patch);
$jobs->log($id, 'queued', $mode === 'start' ? 'لقطة من وقت محدد' : 'لقطة تانية');
$jobs->enqueue($id);
spawn_worker($config);

redirect(url('job.php?id=' . $id));
