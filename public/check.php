<?php
declare(strict_types=1);

/**
 * صفحة فحص السيرفر: بتقول بسرعة لو الاستضافة فيها كل المطلوب.
 * افتحها بعد النشر: /check.php
 */

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Ffmpeg;

$ff = new Ffmpeg($config);
$rows = [];

$add = static function (string $label, bool $ok, string $value, string $fix = '') use (&$rows): void {
    $rows[] = ['label' => $label, 'ok' => $ok, 'value' => $value, 'fix' => $fix];
};

// PHP
$phpOk = version_compare(PHP_VERSION, '8.0.0', '>=');
$add('نسخة PHP', $phpOk, PHP_VERSION, 'محتاج PHP 8.0 أو أحدث.');

// الدوال المطلوبة
foreach (['proc_open', 'exec', 'shell_exec'] as $fn) {
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    $ok = function_exists($fn) && !in_array($fn, $disabled, true);
    $add('الدالة ' . $fn, $ok, $ok ? 'متاحة' : 'مقفولة', 'الموقع محتاج proc_open لتشغيل ffmpeg، و exec لتشغيل العامل في الخلفية.');
}

// ffmpeg
$ffmpegPath = $ff->resolve((string)$config['ffmpeg']);
$add('ffmpeg', $ffmpegPath !== null, $ffmpegPath ?? 'مش موجود في PATH', 'ثبّت ffmpeg أو حدد المسار في FFMPEG_BIN.');

$ffprobePath = $ff->resolve((string)$config['ffprobe']);
$add('ffprobe', $ffprobePath !== null, $ffprobePath ?? 'مش موجود في PATH', 'ثبّت ffprobe (بييجي مع ffmpeg) أو حدد المسار في FFPROBE_BIN.');

// المشفّرات المطلوبة
if ($ffmpegPath !== null) {
    $out = [];
    @exec(escapeshellarg($ffmpegPath) . ' -hide_banner -encoders 2>/dev/null', $out);
    $encoders = implode("\n", $out);
    foreach ([
        'libx264'    => 'H.264 للكليب والمربع',
        'libvpx-vp9' => 'VP9 للستيكر',
        'aac'        => 'صوت AAC',
        'libopus'    => 'صوت Opus',
    ] as $encoder => $why) {
        $add('المشفّر ' . $encoder, strpos($encoders, $encoder) !== false, $why, 'نسخة ffmpeg دي مش فيها ' . $encoder . '.');
    }
}

// cURL (لتحميل اللينكات)
$add('إضافة cURL', function_exists('curl_init'), function_exists('curl_init') ? 'متاحة' : 'مش موجودة', 'الطلب من لينك محتاج cURL؛ الرفع شغال من غيره.');

// يوتيوب (اختياري، بيتشغّل بمفتاح CLIP_YOUTUBE)
if (clip_yt_enabled($config)) {
    $ytBin = clip_yt_bin($config);
    $add('yt-dlp', $ytBin !== null, $ytBin ?? 'مش موجود', 'ثبّت yt-dlp أو حدد مساره في CLIP_YTDLP.');
    $stats = clip_proxy_pool_stats($config);
    $poolValue = $stats['fresh'] . ' بروكسي شغال من ' . $stats['total'];
    if ($stats['age_min'] !== null) {
        $poolValue .= ' · آخر تحديث قبل ' . $stats['age_min'] . ' دقيقة';
    }
    $add(
        'بروكسيهات يوتيوب',
        $stats['fresh'] >= 10,
        $poolValue,
        'العامل بيحدّث المخزن لوحده كل ' . (int)$config['proxy_refresh_minutes'] . ' دقيقة. لو فضل فاضي، القوائم العامة مش نافعة دلوقتي — جرّب تاني بعد شوية.'
    );
    $free = clip_yt_free_bytes($config);
    $add(
        'مساحة فاضية',
        $free > (int)$config['youtube_min_free_bytes'],
        round($free / 1048576) . ' ميجا',
        'الكنّاس بيمسح مخلفات yt-dlp المؤقتة تلقائيًا. لو فضلت المساحة قليلة، التنزيل بيتوقف بأمان والموقع بيفضل شغال.'
    );
    $leftovers = count(@glob(rtrim((string)$config['storage'], '/') . '/tmp/ytdlp-*') ?: [])
        + count(@glob(rtrim(sys_get_temp_dir(), '/') . '/_MEI*') ?: []);
    $add('مخلفات مؤقتة', $leftovers === 0, $leftovers . ' مجلد', 'بتتمسح تلقائيًا بعد ' . round((int)$config['yt_tmp_max_age'] / 60) . ' دقايق.');
} else {
    $add('لينكات يوتيوب', true, 'مقفولة (CLIP_YOUTUBE مش متظبط)', 'شغّلها بمتغير البيئة CLIP_YOUTUBE=true.');
}

// التخزين
$storage = rtrim((string)$config['storage'], '/');
$add('مجلد التخزين', is_dir($storage) && is_writable($storage), $storage, 'اعمل المجلد وخليه قابل للكتابة للمستخدم اللي بيشغل الموقع.');

// إعدادات الرفع
$uploadMax = ini_bytes((string)ini_get('upload_max_filesize'));
$postMax   = ini_bytes((string)ini_get('post_max_size'));
$effective = effective_max_bytes($config);
$add('upload_max_filesize', $uploadMax >= $effective, ini_get('upload_max_filesize'), 'لازم يكون أكبر من أو يساوي حد الموقع (' . fmt_bytes((int)$config['max_upload_bytes']) . ').');
$add('post_max_size', $postMax > $effective, ini_get('post_max_size'), 'لازم يكون أكبر من upload_max_filesize شوية.');
$add('أقصى حجم مقبول فعلياً', $effective > 0, fmt_bytes($effective), '');
$add('max_execution_time', true, (string)ini_get('max_execution_time'), 'الرفع بس هو اللي في الطلب؛ التجهيز بيحصل في عامل منفصل.');
$add('memory_limit', ini_bytes((string)ini_get('memory_limit')) >= 128 * 1024 * 1024, (string)ini_get('memory_limit'), '128 ميجا على الأقل، 256 أنسب.');

// العامل
$lock = $storage . '/worker.lock';
$add('ملف قفل العامل', is_dir($storage) && is_writable($storage), $lock, '');
$queued = jobs_repo($config)->queuedCount();
$add('طلبات في الطابور', true, (string)$queued, '');
$add('العامل التلقائي', is_file($config['root'] . '/bin/worker.php'), 'bin/worker.php', 'لو الاستضافة مش بتسمح بتشغيل عامل، ظبط cron كل دقيقة على: php bin/worker.php --once');

$allOk = true;
foreach ($rows as $row) {
    if (!$row['ok']) {
        $allOk = false;
    }
}

$title = 'فحص السيرفر';
require __DIR__ . '/../app/views/header.php';
?>
<section class="card">
  <h1>فحص السيرفر</h1>
  <p class="lead <?= $allOk ? 'ok' : 'bad' ?>">
    <?= $allOk ? 'كل حاجة تمام، الموقع جاهز يشتغل.' : 'في حاجات ناقصة — شوف السطور الحمرا تحت.' ?>
  </p>
  <table class="check-table">
    <tbody>
    <?php foreach ($rows as $row): ?>
      <tr class="<?= $row['ok'] ? 'ok' : 'bad' ?>">
        <td class="mark"><?= $row['ok'] ? '✓' : '✕' ?></td>
        <td><?= h($row['label']) ?></td>
        <td class="value"><?= h($row['value']) ?></td>
        <td class="fix"><?= $row['ok'] ? '' : h($row['fix']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small">
    الحد الحالي: <?= h(fmt_bytes((int)$config['max_upload_bytes'])) ?> ·
    أقصى طول <?= (int)round(((int)$config['max_duration_sec']) / 60) ?> دقايق ·
    الملفات بتتمسح بعد <?= (int)$config['keep_hours'] ?> ساعات.
  </p>
</section>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
