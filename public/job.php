<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;

$id = (string)($_GET['id'] ?? '');
$jobs = jobs_repo($config);
$job = Jobs::validId($id) ? $jobs->get($id) : null;

if ($job === null) {
    $title = 'مش لاقي الطلب';
    $message = 'الطلب ده مش موجود. ممكن يكون اتمسح بعد ' . (int)$config['keep_hours'] . ' ساعات.';
    $detail = '';
    require __DIR__ . '/../app/views/error.php';
    exit;
}

if (($job['status'] ?? '') === 'done') {
    redirect(url('result.php?id=' . $id));
}

$title = 'بجهز اللقطة';
$stage = (string)($job['stage'] ?? 'queued');
$progress = (int)($job['progress'] ?? 0);
$status = (string)($job['status'] ?? 'queued');
$link = url('job.php?id=' . $id);

$stageOrder = [
    'download' => 'بنزّل الفيديو من اللينك',
    'analyze'  => 'بختار أقوى لقطة',
    'cut'      => 'بقص اللقطة',
    'sticker'  => 'بعمل الستيكر',
    'clip'     => 'بعمل الكليب الرأسي',
    'square'   => 'بعمل نسخة الواتساب',
    'voice'    => 'بجهز الصوت',
];
$stageIndex = array_search($stage, array_keys($stageOrder), true);
if ($stageIndex === false) {
    $stageIndex = -1;
}

require __DIR__ . '/../app/views/header.php';
?>
<section class="card center-card" id="job-card"
         data-status-url="<?= h(url('status.php?id=' . $id)) ?>"
         data-result-url="<?= h(url('result.php?id=' . $id)) ?>"
         data-status="<?= h($status) ?>">
  <div class="spinner" aria-hidden="true"></div>
  <h1>بجهز اللقطة…</h1>
  <p class="muted" id="job-message"><?= h((string)($job['message'] ?? 'في الطابور')) ?></p>

  <div class="progress progress-lg">
    <div class="progress-bar" id="job-bar" style="width: <?= max(2, $progress) ?>%"></div>
  </div>
  <p class="progress-label"><span id="job-percent"><?= $progress ?></span>%</p>

  <ul class="stages" id="stages">
    <?php foreach ($stageOrder as $key => $label): ?>
      <?php
        $i = array_search($key, array_keys($stageOrder), true);
        $class = $i < $stageIndex ? 'done' : ($i === $stageIndex ? 'active' : '');
      ?>
      <li class="<?= $class ?>" data-stage="<?= h($key) ?>"><?= h($label) ?></li>
    <?php endforeach; ?>
  </ul>

  <p class="hint">
    التجهيز بيكمل على السيرفر حتى لو قفلت الصفحة.
    افتح نفس اللينك تاني في أي وقت:
  </p>
  <p class="link-row">
    <input class="copy-input" id="job-link" type="text" value="<?= h('//' . ($_SERVER['HTTP_HOST'] ?? '') . $link) ?>" readonly>
    <button class="btn btn-ghost" type="button" id="copy-btn">نسخ</button>
  </p>
</section>

<?php if (!empty($job['source']['name'])): ?>
  <p class="muted small center">
    <?= h((string)$job['source']['name']) ?>
    <?php if (!empty($job['source']['duration'])): ?>· <?= h(fmt_clock((float)$job['source']['duration'])) ?><?php endif; ?>
  </p>
<?php endif; ?>

<?php require __DIR__ . '/../app/views/footer.php'; ?>
