<?php
declare(strict_types=1);

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

$maxBytes = effective_max_bytes($config);
$maxMb    = max(1, (int)floor($maxBytes / (1024 * 1024)));
$maxMin   = (int)round(((int)$config['max_duration_sec']) / 60);
$mode     = (($_GET['mode'] ?? 'file') === 'link') ? 'link' : 'file';
$title    = $mode === 'link' ? 'لينك فيديو' : 'ارفع فيديو';

require __DIR__ . '/../app/views/header.php';
?>

<section class="hero">
  <h1>طلع ستيكر وكليب من أي فيديو</h1>
  <p class="lead">ارفع فيديو من جهازك أو حط لينك مباشر، والموقع بيختار أقوى لقطة فيه ويرجعلك الملفات جاهزة.</p>
</section>

<nav class="tabs" aria-label="طريقة الإدخال">
  <a class="tab <?= $mode === 'file' ? 'active' : '' ?>" href="<?= h(url('index.php?mode=file')) ?>">ارفع فيديو</a>
  <a class="tab <?= $mode === 'link' ? 'active' : '' ?>" href="<?= h(url('index.php?mode=link')) ?>">لينك فيديو</a>
</nav>

<?php if ($mode === 'file'): ?>
<form id="upload-form" class="card upload-card" action="<?= h(url('upload.php')) ?>" method="post" enctype="multipart/form-data" data-max-bytes="<?= (int)$maxBytes ?>">
  <div id="dropzone" class="dropzone">
    <input id="file-input" class="file-input" type="file" name="video"
           accept="video/mp4,video/quicktime,video/x-matroska,video/webm,video/x-m4v,video/3gpp,video/x-msvideo,.mp4,.mov,.mkv,.webm,.m4v,.3gp,.avi">
    <div class="dropzone-inner">
      <span class="drop-icon" aria-hidden="true"><?= icon('upload') ?></span>
      <p class="drop-title">اسحب الفيديو هنا</p>
      <p class="drop-sub">أو اضغط واختار من جهازك</p>
      <button type="button" class="btn btn-ghost" id="pick-btn">اختار فيديو</button>
    </div>
    <div id="file-chosen" class="file-chosen" hidden>
      <span id="file-name"></span>
      <span id="file-size" class="muted"></span>
      <button type="button" class="link-btn" id="clear-btn">تغيير</button>
    </div>
  </div>

  <p class="hint">
    أقصى حجم <b><?= $maxMb ?> ميجا</b> ·
    أقصى طول <b><?= $maxMin ?> دقايق</b> ·
    mp4, mov, mkv, webm, 3gp
  </p>

  <div id="progress-wrap" class="progress-wrap" hidden>
    <div class="progress"><div id="progress-bar" class="progress-bar"></div></div>
    <p id="progress-label" class="progress-label">بجهز الرفع…</p>
  </div>

  <div id="form-error" class="alert" hidden></div>

  <button type="submit" class="btn btn-primary btn-block" id="submit-btn" disabled>ارفع وطلع اللقطة</button>
</form>
<?php else: ?>
<form id="link-form" class="card upload-card" action="<?= h(url('upload.php')) ?>" method="post">
  <label class="field-label" for="url">لينك مباشر لملف فيديو</label>
  <div class="url-row">
    <input id="url" class="text-input url-input" type="url" name="url"
           placeholder="https://example.com/clip.mp4" dir="ltr" required>
    <button class="btn btn-primary" type="submit">هات اللقطة</button>
  </div>
  <p class="hint">
    <?php if (clip_yt_enabled($config)): ?>
      ينفع لينك مباشر لملف فيديو (mp4, mov, webm, mkv)، وينفع لينك <b>يوتيوب</b> أو <b>تيك توك</b>.
      لينك يوتيوب بياخد وقت أطول لأنه بينزل من خلال بروكسي، فاستنى الصفحة لحد ما تخلص.
    <?php else: ?>
      لازم لينك ينتهي بملف فيديو (mp4, mov, webm, mkv) ·
      أقصى حجم <b><?= $maxMb ?> ميجا</b> وأقصى طول <b><?= $maxMin ?> دقايق</b>.
      <br>
      لينك صفحة زي يوتيوب أو تيك توك أو إنستجرام مش هيشتغل — نزّل الفيديو وارفعه من التاب التاني.
    <?php endif; ?>
  </p>
</form>
<?php endif; ?>

<section class="features">
  <div class="feature">
    <span class="feature-icon"><?= icon('sticker') ?></span>
    <h3>ستيكر تليجرام</h3>
    <p>512×512، 3 ثواني، VP9 من غير صوت، أقل من 256 ك.ب.</p>
  </div>
  <div class="feature">
    <span class="feature-icon"><?= icon('phone') ?></span>
    <h3>كليب رأسي بالصوت</h3>
    <p>720×1280 بخلفية مموّهة، جاهز للستوري والريلز.</p>
  </div>
  <div class="feature">
    <span class="feature-icon"><?= icon('chat') ?></span>
    <h3>مربع للواتساب</h3>
    <p>512×512 بالصوت، أقل من 500 ك.ب، لستيكر متحرك.</p>
  </div>
</section>

<?php require __DIR__ . '/../app/views/footer.php'; ?>
