<?php
declare(strict_types=1);

namespace Clip;

/**
 * قلب الموقع: اختيار اللقطة وإنتاج الملفات التلاتة.
 *
 * منطق البوت نفسه، بس من غير يوتيوب: الفيديو بييجي مرفوع من المتصفح،
 * فمفيش heatmap، والاختيار بيبقى على أعلى صوت في الفيديو.
 *
 * حاجات اتعلمناها بالعافية وبقت شرط هنا:
 *  - كل إنكود لازم يبدأ بـ setpts=PTS-STARTPTS، وإلا القص بياخد تايم شتامبس
 *    المصدر و "-t 3" بيكتب ملف فاضي.
 *  - الستيكر VP9 بيتعاد إنكوده ببتريت أقل لحد ما ينزل تحت 256 ك.ب.
 *  - ذروة الذاكرة حوالي 130 ميجا، فالعامل بيشتغل على مهمة واحدة في المرة.
 */
class Pipeline
{
    private array $cfg;
    private Ffmpeg $ff;

    public function __construct(array $config)
    {
        $this->cfg = $config;
        $this->ff  = new Ffmpeg($config);
    }

    /** بيانات الفيديو: المدة، الأبعاد، وجود صوت */
    public function probe(string $path): array
    {
        $cmd = [
            $this->ff->probeBin(), '-v', 'error', '-print_format', 'json',
            '-show_format', '-show_streams', $path,
        ];
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('ffprobe مش متاح على السيرفر.');
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $data = json_decode((string)$out, true);
        if ($code !== 0 || !is_array($data)) {
            throw new \RuntimeException('الملف مش فيديو مقروء.');
        }

        $video = null;
        $audio = false;
        foreach ($data['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? '') === 'video' && $video === null) {
                // أغلفة كتير فيها صورة غلاف؛ بنتجاهل الصور الثابتة
                if (isset($stream['disposition']['attached_pic']) && $stream['disposition']['attached_pic']) {
                    continue;
                }
                $video = $stream;
            }
            if (($stream['codec_type'] ?? '') === 'audio') {
                $audio = true;
            }
        }
        if ($video === null) {
            throw new \RuntimeException('الملف مافيهوش فيديو.');
        }

        $duration = (float)($data['format']['duration'] ?? 0);
        if ($duration <= 0 && isset($video['duration'])) {
            $duration = (float)$video['duration'];
        }

        return [
            'duration' => $duration,
            'width'    => (int)($video['width'] ?? 0),
            'height'   => (int)($video['height'] ?? 0),
            'vcodec'   => (string)($video['codec_name'] ?? ''),
            'audio'    => $audio,
            'size'     => (int)($data['format']['size'] ?? 0),
        ];
    }

    /**
     * ترتيب اللقطات بأعلى صوت.
     * بنفك الصوت أحادي 8kHz وبنحسب RMS لكل ثانية، بعدين بنقي نوافذ بطول اللقطة
     * وبنفصل بينها نافذة كاملة عشان "لقطة تانية" تبقى مكان تاني فعلاً.
     */
    public function loudestWindows(string $path, float $duration, int $count = 5, ?float $length = null, ?callable $onProgress = null): array
    {
        $length = $length ?? (float)$this->cfg['clip_length'];
        $length = max(1.0, min($length, max(1.0, $duration)));
        $win = (int)max(2, round($length));

        $perSecond = [];
        $this->ff->eachAudioSecond(
            $path,
            function (float $power) use (&$perSecond, $duration, $onProgress): void {
                $perSecond[] = $power;
                if ($onProgress && count($perSecond) % 25 === 0 && $duration > 0) {
                    $onProgress(min(1.0, count($perSecond) / $duration));
                }
            },
            (int)$this->cfg['timeouts']['analyze']
        );

        $windows = [];
        $total = count($perSecond);
        if ($total >= $win) {
            $scored = [];
            $running = 0.0;
            // مجموع متحرك بدل جمع كل نافذة من الأول (الفيديو الطويل كان هيتقل)
            for ($i = 0; $i < $total; $i++) {
                $running += $perSecond[$i];
                if ($i >= $win) {
                    $running -= $perSecond[$i - $win];
                }
                if ($i >= $win - 1) {
                    $scored[] = [$running / $win, (float)($i - $win + 1)];
                }
            }
            usort($scored, static fn($a, $b) => $b[0] <=> $a[0]);
            foreach ($scored as [$score, $start]) {
                if ($score <= 0) {
                    break;
                }
                $clash = false;
                foreach ($windows as $w) {
                    if (abs($start - $w['start']) < $length) {
                        $clash = true;
                        break;
                    }
                }
                if ($clash) {
                    continue;
                }
                $windows[] = [
                    'start'  => $start,
                    'end'    => min($duration, $start + $length),
                    'reason' => 'أعلى صوت',
                ];
                if (count($windows) >= $count) {
                    break;
                }
            }
        }

        // لو الفيديو ساكت أو قصير: لقطات من أماكن متفرقة بدل ما نقف
        if (count($windows) < 2) {
            foreach ([0.35, 0.15, 0.6, 0.05] as $frac) {
                $start = max(0.0, min($duration * $frac, max(0.0, $duration - $length)));
                $clash = false;
                foreach ($windows as $w) {
                    if (abs($start - $w['start']) < $length * 0.6) {
                        $clash = true;
                        break;
                    }
                }
                if (!$clash) {
                    $windows[] = [
                        'start'  => $start,
                        'end'    => min($duration, $start + $length),
                        'reason' => 'لقطة بديلة',
                    ];
                }
                if (count($windows) >= $count) {
                    break;
                }
            }
        }

        if (!$windows) {
            $windows[] = ['start' => 0.0, 'end' => min($duration, $length), 'reason' => 'أول الفيديو'];
        }
        if ($onProgress) {
            $onProgress(1.0);
        }
        return $windows;
    }

    /**
     * تزحليق حدود اللقطة على أقرب سكوت (في حدود 1.5 ثانية) عشان
     * القص ما يقطعش كلمة في نصها.
     */
    public function snapToSilence(string $src, float $start, float $end, float $pad = 1.5): array
    {
        $a = max(0.0, $start - $pad);
        $span = ($end - $start) + 2 * $pad;
        $log = $this->ff->captureStderr([
            '-ss', sprintf('%.3f', $a), '-t', sprintf('%.3f', $span), '-i', $src,
            '-af', 'silencedetect=noise=-32dB:d=0.25', '-f', 'null', '-',
        ], 120);

        $silences = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $log) ?: [] as $line) {
            if (preg_match('/silence_start: ([\d.]+)/', $line, $m)) {
                $current = $a + (float)$m[1];
            }
            if ($current !== null && preg_match('/silence_end: ([\d.]+)/', $line, $m)) {
                $silences[] = [$current, $a + (float)$m[1]];
                $current = null;
            }
        }
        if (!$silences) {
            return ['start' => $start, 'end' => $end, 'snapped' => false];
        }

        $bestStart = $start;
        $bestEnd = $end;
        $nearestStart = null;
        $nearestEnd = null;
        $minStart = 99.0;
        $minEnd = 99.0;
        foreach ($silences as [$s, $e]) {
            if (abs($s - $start) < $minStart) {
                $minStart = abs($s - $start);
                $nearestStart = $s;
            }
            if (abs($e - $end) < $minEnd) {
                $minEnd = abs($e - $end);
                $nearestEnd = $e;
            }
        }
        if ($nearestStart !== null && $minStart <= $pad) {
            $bestStart = $nearestStart;
        }
        if ($nearestEnd !== null && $minEnd <= $pad) {
            $bestEnd = $nearestEnd;
        }
        if ($bestEnd - $bestStart < 1.0) {
            return ['start' => $start, 'end' => $end, 'snapped' => false];
        }
        return ['start' => $bestStart, 'end' => $bestEnd, 'snapped' => true];
    }

    /** قص اللقطة من الفيديو المرفوع وتوحيدها لملف وسيط صغير */
    public function section(string $path, float $start, float $end, string $out, ?callable $onProgress = null): string
    {
        $duration = max(0.5, $end - $start);
        $width = (int)$this->cfg['clip_width'];
        $this->ff->run([
            '-ss', sprintf('%.3f', $start), '-t', sprintf('%.3f', $duration), '-i', $path,
            '-vf', "scale='min({$width},iw)':-2,fps=30,setpts=PTS-STARTPTS",
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '24', '-threads', (string)$this->cfg['threads'],
            '-c:a', 'aac', '-b:a', '96k', '-ac', '2',
            '-movflags', '+faststart', $out,
        ], $duration, $onProgress, (int)$this->cfg['timeouts']['section']);
        return $out;
    }

    /** ستيكر تليجرام: 512x512، VP9، بدون صوت، 3 ثواني، أقل من 256 ك.ب */
    public function sticker(string $src, string $out, ?callable $onProgress = null): array
    {
        $maxBytes = (int)$this->cfg['sticker_max_bytes'];
        $seconds  = (float)$this->cfg['sticker_seconds'];
        $fps      = (int)$this->cfg['sticker_fps'];
        $bitrate  = 520;
        $size = 0;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->ff->run([
                '-i', $src,
                '-vf', "setpts=PTS-STARTPTS,scale=512:512:force_original_aspect_ratio=increase,crop=512:512,fps={$fps}",
                '-an', '-t', sprintf('%.2f', $seconds),
                '-c:v', 'libvpx-vp9', '-b:v', $bitrate . 'k', '-maxrate', (int)($bitrate * 1.15) . 'k',
                '-deadline', 'good', '-cpu-used', '5', '-threads', '1',
                '-pix_fmt', 'yuv420p', $out,
            ], $seconds, $onProgress, (int)$this->cfg['timeouts']['sticker']);
            clearstatcache(true, $out);
            $size = (int)@filesize($out);
            if ($size > 0 && $size <= $maxBytes) {
                return ['bytes' => $size, 'attempts' => $attempt + 1, 'bitrate' => $bitrate];
            }
            $bitrate = (int)($bitrate * 0.75);
        }
        throw new \RuntimeException('الستيكر فضل أكبر من 256 ك.ب (' . $size . ' بايت).');
    }

    /** الكليب الرأسي 720x1280: خلفية مموّهة + الفيديو الأصلي في النص، بالصوت */
    public function vertical(string $src, string $out, ?callable $onProgress = null): array
    {
        $w = (int)$this->cfg['clip_width'];
        $h = (int)$this->cfg['clip_height'];
        $filter = "[0:v]scale={$w}:{$h}:force_original_aspect_ratio=increase,crop={$w}:{$h},gblur=sigma=24[bg];"
                . "[0:v]scale={$w}:-2[fg];"
                . "[bg][fg]overlay=(W-w)/2:(H-h)/2,setpts=PTS-STARTPTS[v]";
        $expected = $this->ffDuration($src);
        $this->ff->run([
            '-i', $src,
            '-filter_complex', $filter,
            '-map', '[v]', '-map', '0:a?',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26', '-threads', (string)$this->cfg['threads'],
            '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '96k', '-af', 'asetpts=PTS-STARTPTS',
            '-movflags', '+faststart', $out,
        ], $expected, $onProgress, (int)$this->cfg['timeouts']['clip']);
        return ['bytes' => (int)@filesize($out)];
    }

    /** مربع 512x512 للواتساب: بالصوت، أقل من 500 ك.ب وأقل من 10 ثواني */
    public function square(string $src, string $out, ?callable $onProgress = null): array
    {
        $maxBytes = (int)$this->cfg['square_max_bytes'];
        $seconds  = min((float)$this->cfg['square_seconds'], 10.0);
        $crf = 28;
        $size = 0;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->ff->run([
                '-i', $src,
                '-vf', 'setpts=PTS-STARTPTS,scale=512:512:force_original_aspect_ratio=increase,crop=512:512,fps=30',
                '-t', sprintf('%.2f', $seconds),
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', (string)$crf, '-threads', (string)$this->cfg['threads'],
                '-pix_fmt', 'yuv420p',
                '-c:a', 'aac', '-b:a', '96k', '-af', 'asetpts=PTS-STARTPTS',
                '-movflags', '+faststart', $out,
            ], $seconds, $onProgress, (int)$this->cfg['timeouts']['square']);
            clearstatcache(true, $out);
            $size = (int)@filesize($out);
            if ($size > 0 && $size <= $maxBytes) {
                return ['bytes' => $size, 'attempts' => $attempt + 1, 'crf' => $crf];
            }
            $crf += 4;
        }
        // مقبول حتى لو فوق الحد شوية: أفضل من مفيش ملف، والرسالة بتوضح
        return ['bytes' => $size, 'attempts' => 4, 'crf' => $crf, 'over_limit' => true];
    }

    /** صوت بس: OGG/Opus */
    public function voice(string $src, string $out, ?callable $onProgress = null): array
    {
        $seconds = min((float)$this->cfg['clip_length'], 30.0);
        $this->ff->run([
            '-i', $src, '-t', sprintf('%.2f', $seconds), '-vn',
            '-c:a', 'libopus', '-b:a', '48k', '-af', 'asetpts=PTS-STARTPTS', $out,
        ], $seconds, $onProgress, (int)$this->cfg['timeouts']['voice']);
        return ['bytes' => (int)@filesize($out)];
    }

    private function ffDuration(string $path): float
    {
        try {
            return (float)($this->probe($path)['duration'] ?? 0);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }
}
