#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * العامل: بياخد مهمة من الطابور وينفذها كاملة.
 *
 *   php bin/worker.php            # حلقة مستمرة (VPS + systemd/supervisor)
 *   php bin/worker.php --once     # مهمة واحدة وبعدين خروج (cron / تشغيل من الطلب)
 *   php bin/worker.php --job=ID   # مهمة محددة (للاختبار)
 *
 * عامل واحد بس بيشتغل في نفس الوقت (قفل على الملف): ذروة ffmpeg حوالي 130 ميجا.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('CLIPWEB', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use Clip\Jobs;
use Clip\Pipeline;
use Clip\UserError;

$args = $argv ?? [];
$once = in_array('--once', $args, true);
$jobArg = null;
foreach ($args as $arg) {
    if (strncmp($arg, '--job=', 6) === 0) {
        $jobArg = substr($arg, 6);
    }
}

$jobs = jobs_repo($config);

// ننضف مخلفات yt-dlp من أول ما نصحى (مهم بعد إعادة تشغيل الحاوية)
clip_yt_tmp_sweep($config);

// قفل العامل الواحد
$lockPath = rtrim((string)$config['storage'], '/') . '/worker.lock';
$lock = @fopen($lockPath, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    // فيه عامل شغال خلاص؛ خروج هادي
    exit(0);
}

$stages = [
    'download' => [0, 6,   'بنزّل الفيديو من اللينك'],
    'probe'    => [6, 9,   'بقرا الفيديو'],
    'analyze'  => [9, 22,  'بدور على أقوى لقطة'],
    'cut'      => [22, 40, 'بقص اللقطة'],
    'sticker'  => [40, 56, 'بعمل الستيكر'],
    'clip'     => [56, 80, 'بعمل الكليب'],
    'square'   => [80, 94, 'بعمل نسخة الواتساب'],
    'voice'    => [94, 99, 'بجهز الصوت'],
];

/**
 * تنفيذ مهمة واحدة. أي استثناء بيتحول لرسالة مفهومة للمستخدم.
 */
function run_job(Jobs $jobs, array $config, string $id, array $stages): void
{
    $job = $jobs->get($id);
    if ($job === null) {
        return;
    }
    $dir   = $jobs->dir($id);
    $files = $dir . '/files';

    $stageState = ['stage' => 'probe', 'last' => 0.0];
    $progress = static function (string $stage, float $fraction, ?string $message = null) use ($jobs, $id, $stages, &$stageState): void {
        [$from, $to, $label] = $stages[$stage] ?? [0, 100, ''];
        $pct = (int)round($from + ($to - $from) * max(0.0, min(1.0, $fraction)));
        $now = microtime(true);
        $stageChanged = $stageState['stage'] !== $stage;
        if (!$stageChanged && $pct - $stageState['last'] < 2 && $now - ($stageState['t'] ?? 0) < 1.0) {
            return;
        }
        $stageState['stage'] = $stage;
        $stageState['last']  = $pct;
        $stageState['t']     = $now;
        $jobs->update($id, [
            'status'   => 'running',
            'stage'    => $stage,
            'progress' => min(99, $pct),
            'message'  => $message ?? $label,
        ]);
    };

    $jobs->update($id, [
        'status'   => 'running',
        'stage'    => 'probe',
        'progress' => 1,
        'message'  => 'بقرا الفيديو',
        'started'  => time(),
        'error'    => '',
    ]);

    try {
        // 1) نجيب الملف: مرفوع خلاص، أو بيتنزّل من لينك
        $kind = (string)($job['source']['kind'] ?? 'upload');
        // الفيديو اللي اتنزّل قبل كده لسه موجود؟ (لقطة تانية) — مش بنعيد التنزيل
        $kept = [];
        foreach (glob($dir . '/source.*') ?: [] as $candidateFile) {
            if (!preg_match('/\.(part|ytdl|title|download)$/', $candidateFile)) {
                $kept[] = $candidateFile;
            }
        }
        if (($kind === 'url' || $kind === 'youtube') && $kept) {
            $source = $kept[0];
            $jobs->log($id, 'source', 'الفيديو موجود من الأول، مش بنعيد التنزيل');
            $progress('probe', 0.0);
            $kind = 'kept';
        }
        if ($kind === 'url' || $kind === 'youtube') {
            $progress('download', 0.0);
            if ($kind === 'youtube') {
                // يوتيوب: yt-dlp من خلال بروكسي من المخزن (شوف app/YouTube.php)
                $got = clip_yt_download(
                    (string)($job['source']['url'] ?? ''),
                    $dir,
                    $config,
                    static function (float $f) use ($progress): void {
                        $progress('download', $f, 'بنزّل من يوتيوب (بيمر من بروكسي، ممكن ياخد وقت)');
                    }
                );
            } else {
                $got = clip_download(
                    (string)($job['source']['url'] ?? ''),
                    $dir,
                    $config,
                    static function (float $f) use ($progress): void {
                        $progress('download', $f);
                    }
                );
            }
            $source = $got['path'];
            $jobs->update($id, ['source' => array_merge((array)($job['source'] ?? []), [
                'name'  => $got['name'],
                'bytes' => $got['bytes'],
                'ext'   => $got['ext'],
            ])]);
            $job = $jobs->get($id) ?? $job;
        } else {
            $sources = $kept ?: (glob($dir . '/source.*') ?: []);
            if (!$sources) {
                throw new UserError('الفيديو الأصلي مش موجود على السيرفر.', 410);
            }
            $source = $sources[0];
        }

        $progress('probe', 0.0);
        $pipeline = new Pipeline($config);
        $info = $pipeline->probe($source);
        $jobs->update($id, ['source' => array_merge((array)($job['source'] ?? []), [
            'duration' => round($info['duration'], 2),
            'width'    => $info['width'],
            'height'   => $info['height'],
            'vcodec'   => $info['vcodec'],
            'audio'    => $info['audio'],
        ])]);

        $duration = (float)$info['duration'];
        if ($duration < (float)$config['min_duration_sec']) {
            throw new UserError('الفيديو قصير أوي، مش قادر أطلع منه لقطة.', 400);
        }
        if ($duration > (float)$config['max_duration_sec']) {
            $maxMin = (int)round(((int)$config['max_duration_sec']) / 60);
            throw new UserError('الفيديو طويل أوي. الحد ' . $maxMin . ' دقايق (' . fmt_clock($duration) . ' ده).', 413);
        }

        $clipLength = min((float)$config['clip_length'], max(1.0, $duration));
        $progress('analyze', 0.0);

        // اللقطة: من القائمة المخزنة لو دي "لقطة تانية"، وإلا نحللها مرة
        $windows = is_array($job['windows'] ?? null) ? $job['windows'] : [];
        $candidate = (int)($job['candidate'] ?? 0);
        $override = $job['start_override'] ?? null;

        if ($override !== null && $override !== '') {
            $start = max(0.0, (float)$override);
            $windows = [['start' => $start, 'end' => min($duration, $start + $clipLength), 'reason' => 'البداية اللي اخترتها']];
            $candidate = 0;
        } elseif (!$windows) {
            $windows = $pipeline->loudestWindows(
                $source,
                $duration,
                (int)$config['candidates'],
                $clipLength,
                static function (float $f) use ($progress): void {
                    $progress('analyze', $f);
                }
            );
            $jobs->update($id, ['windows' => $windows]);
        }

        $index = min(max(0, $candidate), max(0, count($windows) - 1));
        $chosen = $windows[$index];
        $start = (float)$chosen['start'];
        $end   = (float)$chosen['end'];

        // تزحليق على السكوت
        $snapped = $pipeline->snapToSilence($source, $start, $end);
        $start = max(0.0, (float)$snapped['start']);
        $end   = min($duration, (float)$snapped['end']);
        if ($end - $start < 1.0) {
            $end = min($duration, $start + 1.0);
        }

        $jobs->update($id, [
            'candidate' => $index,
            'window'    => [
                'start'      => round($start, 2),
                'end'        => round($end, 2),
                'reason'     => $chosen['reason'] ?? '',
                'snapped'    => (bool)$snapped['snapped'],
                'candidates' => count($windows),
            ],
        ]);

        // 1) قص اللقطة
        $progress('cut', 0.0);
        $sectionPath = $files . '/clip_src.mp4';
        $pipeline->section($source, $start, $end, $sectionPath, static function (float $f) use ($progress): void {
            $progress('cut', $f);
        });

        $outputs = [];
        $clipSeconds = max(0.5, $end - $start);

        // 2) الستيكر
        $progress('sticker', 0.0);
        $stickerPath = $files . '/sticker.webm';
        $sticker = $pipeline->sticker($sectionPath, $stickerPath, static function (float $f) use ($progress): void {
            $progress('sticker', $f);
        });
        $outputs['sticker'] = [
            'file'    => 'sticker.webm',
            'bytes'   => $sticker['bytes'],
            'seconds' => min((float)$config['sticker_seconds'], $clipSeconds),
            'width'   => 512,
            'height'  => 512,
            'note'    => 'ستيكر متحرك (VP9)',
        ];

        // 3) الكليب الرأسي بالصوت
        $progress('clip', 0.0);
        $clipPath = $files . '/clip.mp4';
        $clip = $pipeline->vertical($sectionPath, $clipPath, static function (float $f) use ($progress): void {
            $progress('clip', $f);
        });
        $outputs['clip'] = [
            'file'    => 'clip.mp4',
            'bytes'   => $clip['bytes'],
            'seconds' => round($clipSeconds, 2),
            'width'   => (int)$config['clip_width'],
            'height'  => (int)$config['clip_height'],
            'note'    => 'كليب رأسي بالصوت',
        ];

        // 4) المربع للواتساب
        $progress('square', 0.0);
        $squarePath = $files . '/wa.mp4';
        $square = $pipeline->square($sectionPath, $squarePath, static function (float $f) use ($progress): void {
            $progress('square', $f);
        });
        $outputs['square'] = [
            'file'    => 'wa.mp4',
            'bytes'   => $square['bytes'],
            'seconds' => min((float)$config['square_seconds'], $clipSeconds),
            'width'   => 512,
            'height'  => 512,
            'note'    => 'مربع للواتساب',
            'over_limit' => (bool)($square['over_limit'] ?? false),
        ];

        // 5) الصوت لوحده
        $progress('voice', 0.0);
        $voicePath = $files . '/voice.ogg';
        $voice = $pipeline->voice($sectionPath, $voicePath, static function (float $f) use ($progress): void {
            $progress('voice', $f);
        });
        $outputs['voice'] = [
            'file'    => 'voice.ogg',
            'bytes'   => $voice['bytes'],
            'seconds' => round(min($clipSeconds, 30.0), 2),
            'note'    => 'الصوت لوحده (OGG)',
        ];

        @unlink($sectionPath);

        $jobs->update($id, [
            'status'   => 'done',
            'stage'    => 'done',
            'progress' => 100,
            'message'  => 'جاهز',
            'outputs'  => $outputs,
            'finished' => time(),
            'elapsed'  => time() - (int)($job['started'] ?? time()),
        ]);
        $jobs->log($id, 'done', 'خلصت في ' . (time() - (int)($job['started'] ?? time())) . ' ثانية');
    } catch (\Throwable $e) {
        if ($e instanceof UserError) {
            $message = $e->getMessage();
        } elseif (stripos($e->getMessage(), 'وقت أطول') !== false) {
            $message = 'الفيديو تقيل والسيرفر خد وقت أطول من المسموح. جرب فيديو أقصر.';
        } else {
            $message = 'حصلت مشكلة وأنا بجهز اللقطة. جرب تاني بعد شوية.';
        }
        $jobs->update($id, [
            'status'       => 'failed',
            'stage'        => 'failed',
            'message'      => $message,
            'error'        => mb_substr($e->getMessage(), 0, 800),
            'finished'     => time(),
        ]);
        $jobs->log($id, 'failed', mb_substr($e->getMessage(), 0, 300));
    } finally {
        $jobs->release($id);
    }
}

if ($jobArg !== null) {
    if (Jobs::validId($jobArg)) {
        // لو المهمة لسه في الطابور بنشيل علامتها عشان ما تتكررش
        foreach (@scandir(rtrim((string)$config['storage'], '/') . '/queue') ?: [] as $name) {
            if (substr($name, -32) === $jobArg) {
                @unlink(rtrim((string)$config['storage'], '/') . '/queue/' . $name);
            }
        }
        run_job($jobs, $config, $jobArg, $stages);
    }
    exit(0);
}

$idleSince = time();
while (true) {
    $id = $jobs->claimNext();
    if ($id === null) {
        $jobs->purge((int)$config['keep_hours'] * 3600, (int)$config['source_keep_hours'] * 3600);
        // يوتيوب شغال؟ نحدّث مخزن البروكسيهات في وقت الفراغ (بيوقف لو دخل شغل)
        clip_yt_tmp_sweep($config);
        if (clip_yt_enabled($config)) {
            clip_yt_maybe_refresh($config, $jobs);
        }
        if ($once) {
            break;
        }
        // حلقة مستمرة: ننام شوية، ونخرج لو مفيش شغل بقالنا ساعة (cron هيشغّلنا تاني)
        if (time() - $idleSince > 3600) {
            break;
        }
        sleep(3);
        continue;
    }
    $idleSince = time();
    run_job($jobs, $config, $id, $stages);
    if ($once) {
        break;
    }
}

flock($lock, LOCK_UN);
fclose($lock);
exit(0);
