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

$status = (string)($job['status'] ?? '');
if ($status === 'queued' || $status === 'running') {
    redirect(url('job.php?id=' . $id));
}
if ($status === 'failed') {
    $title = 'مشكلة في التجهيز';
    $message = (string)($job['message'] ?? 'حصلت مشكلة وأنا بجهز اللقطة.');
    $detail = (string)($job['error'] ?? '');
    require __DIR__ . '/../app/views/error.php';
    exit;
}

$title = 'اللقطة جاهزة';
$outputs = (array)($job['outputs'] ?? []);
$window  = (array)($job['window'] ?? []);
$source  = (array)($job['source'] ?? []);

$cards = [
    'clip' => [
        'title' => 'الكليب الرأسي',
        'desc'  => '720×1280 بالصوت، بخلفية مموّهة. جاهز للستوري والريلز والتيك توك.',
        'type'  => 'video',
        'file'  => 'clip.mp4',
    ],
    'sticker' => [
        'title' => 'الستيكر',
        'desc'  => '512×512، 3 ثواني، من غير صوت. ابعته لـ @Stickers على تليجرام أو استخدمه في أي تطبيق بيقرا webm.',
        'type'  => 'video',
        'file'  => 'sticker.webm',
    ],
    'square' => [
        'title' => 'نسخة الواتساب',
        'desc'  => '512×512 بالصوت. ابعتها لنفسك على واتساب واستخدمها كستيكر متحرك.',
        'type'  => 'video',
        'file'  => 'wa.mp4',
    ],
    'voice' => [
        'title' => 'الصوت لوحده',
        'desc'  => 'نفس اللقطة من غير صورة (OGG/Opus).',
        'type'  => 'audio',
        'file'  => 'voice.ogg',
    ],
];

require __DIR__ . '/../app/views/header.php';
?>
<section class="result-head">
  <h1 class="with-icon"><?= icon('check') ?> اللقطة جاهزة</h1>
  <p class="lead">
    <?php if (!empty($window['start'])): ?>
      من <b><?= h(fmt_clock((float)$window['start'])) ?></b>
      لـ <b><?= h(fmt_clock((float)$window['end'])) ?></b>
      <?php if (!empty($window['reason'])): ?>· <?= h((string)$window['reason']) ?><?php endif; ?>
      <?php if (!empty($window['candidates'])): ?>· لقطة <?= (int)($job['candidate'] ?? 0) + 1 ?> من <?= (int)$window['candidates'] ?><?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($source['duration'])): ?>
      <br><span class="muted small">الفيديو: <?= h((string)($source['name'] ?? '')) ?> · <?= h(fmt_clock((float)$source['duration'])) ?></span>
    <?php endif; ?>
  </p>
</section>

<div class="results">
  <?php foreach ($cards as $key => $card): ?>
    <?php if (empty($outputs[$key])) { continue; } ?>
    <?php $info = $outputs[$key]; ?>
    <article class="card result-card<?= $key === 'clip' ? ' primary' : '' ?><?= $key === 'voice' ? ' voice' : '' ?>">
      <div class="preview <?= $card['type'] === 'audio' ? 'preview-audio' : '' ?>">
        <?php if ($card['type'] === 'video'): ?>
          <video
            src="<?= h(url('file.php?id=' . $id . '&f=' . $key)) ?>"
            <?= $key === 'sticker' ? 'autoplay muted loop playsinline' : 'controls preload="metadata" playsinline' ?>
          ></video>
        <?php else: ?>
          <span class="audio-icon" aria-hidden="true"><?= icon('audio') ?></span>
          <audio src="<?= h(url('file.php?id=' . $id . '&f=' . $key)) ?>" controls preload="metadata"></audio>
        <?php endif; ?>
      </div>
      <div class="result-body">
        <h2><?= h($card['title']) ?></h2>
        <p class="muted small"><?= h($card['desc']) ?></p>
        <p class="meta">
          <?php if (!empty($info['width'])): ?><span dir="ltr"><?= (int)$info['width'] ?>×<?= (int)($info['height'] ?? 0) ?></span> · <?php endif; ?>
          <?= h(fmt_bytes((int)($info['bytes'] ?? 0))) ?>
          <?php if (!empty($info['seconds'])): ?>· <?= h(fmt_clock((float)$info['seconds'])) ?><?php endif; ?>
          <?php if (!empty($info['over_limit'])): ?>
            <span class="warn">· أكبر من 500 ك.ب شوية</span>
          <?php endif; ?>
        </p>
        <a class="btn btn-primary btn-block" download="<?= h($card['file']) ?>"
           href="<?= h(url('file.php?id=' . $id . '&f=' . $key . '&download=1')) ?>">
          تحميل <?= h($card['file']) ?>
        </a>
      </div>
    </article>
  <?php endforeach; ?>
</div>

<?php
  $candidates  = (int)($window['candidates'] ?? 1);
  $sourceAlive = clip_source_exists($config, $id);
  $canAnother  = clip_can_another($config, $job);
?>
<section class="card actions-card">
<?php if ($sourceAlive): ?>
  <div class="action-row">
    <form method="post" action="<?= h(url('again.php')) ?>">
      <input type="hidden" name="id" value="<?= h($id) ?>">
      <input type="hidden" name="mode" value="another">
      <button class="btn btn-ghost" type="submit" <?= $canAnother ? '' : 'disabled' ?>>
        <?= icon('refresh') ?> لقطة تانية
      </button>
    </form>
    <span class="muted small">
      <?php if ($canAnother): ?>
        <?= $candidates ?> لقطات متاحة من الفيديو ده، دي رقم <?= (int)($job['candidate'] ?? 0) + 1 ?>.
      <?php else: ?>
        دي آخر لقطة في الفيديو.
      <?php endif; ?>
    </span>
  </div>

  <form class="time-form" method="post" action="<?= h(url('again.php')) ?>">
    <input type="hidden" name="id" value="<?= h($id) ?>">
    <input type="hidden" name="mode" value="start">
    <label for="start">أو ابدأ من وقت معين:</label>
    <input id="start" class="text-input" type="text" name="start" placeholder="1:23" inputmode="numeric" required>
    <button class="btn btn-ghost" type="submit">قص من هنا</button>
  </form>
<?php else: ?>
  <p class="muted small">
    <?= icon('clock') ?>
    الفيديو الأصلي اتمسح من السيرفر بعد <?= (int)$config['source_keep_hours'] ?> ساعة،
    فمش ممكن أعمل لقطة تانية من الطلب ده. الملفات اللي فوق شغالة عادي.
    <a href="<?= h(url('index.php')) ?>">ارفع الفيديو تاني</a> لو محتاج لقطة غيرها.
  </p>
<?php endif; ?>
</section>

<p class="center muted small">
  الملفات موجودة على السيرفر لحد <?= (int)$config['keep_hours'] ?> ساعات، بعدها بتتمسح تلقائي.
  <br>
  <a href="<?= h(url('index.php')) ?>">ارفع فيديو تاني</a>
</p>

<?php require __DIR__ . '/../app/views/footer.php'; ?>
