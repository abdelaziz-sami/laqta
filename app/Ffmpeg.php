<?php
declare(strict_types=1);

namespace Clip;

/**
 * غلاف رقيق حوالين ffmpeg / ffprobe.
 *
 * - الأوامر بتتبني كمصفوفة (proc_open بالمصفوفة مابيعديش على shell خالص)
 * - التقدم بيقرأ من -progress pipe:1 عشان شريط التقدم يتحرك فعلياً
 * - لكل أمر مهلة، ولو عدّت بيتقتل
 */
class Ffmpeg
{
    private array $cfg;

    public function __construct(array $config)
    {
        $this->cfg = $config;
    }

    public function bin(): string
    {
        return (string)$this->cfg['ffmpeg'];
    }

    public function probeBin(): string
    {
        return (string)$this->cfg['ffprobe'];
    }

    /** المسار الحقيقي للبرنامج (للتحقق في صفحة الفحص) */
    public function resolve(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }
        if (strpos($binary, '/') !== false) {
            return is_executable($binary) ? $binary : null;
        }
        $paths = explode(PATH_SEPARATOR, (string)getenv('PATH'));
        foreach ($paths as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $binary;
            if ($dir !== '' && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * تشغيل ffmpeg على ملف ناتج.
     * $expected = مدة الناتج بالثواني، عشان نحسب النسبة من out_time.
     * $onProgress = fn(float $fraction) — بتتنادى كل ~0.3 ثانية.
     * بيرجع stderr كامل لو فشل.
     */
    public function run(array $args, float $expected = 0.0, ?callable $onProgress = null, int $timeout = 300): void
    {
        $cmd = array_merge([
            $this->bin(), '-hide_banner', '-nostdin', '-nostats', '-loglevel', 'error',
            '-progress', 'pipe:1', '-y',
        ], $args);

        $errFile = tempnam(sys_get_temp_dir(), 'fferr');
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $errFile, 'w'],
        ];
        $proc = @proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            @unlink($errFile);
            throw new \RuntimeException('مش قادر أشغل ffmpeg على السيرفر.');
        }

        stream_set_blocking($pipes[1], false);
        $deadline = microtime(true) + max(10, $timeout);
        $lastReport = 0.0;
        $buffer = '';

        while (true) {
            $now = microtime(true);
            if ($now > $deadline) {
                @proc_terminate($proc, 9);
                fclose($pipes[1]);
                proc_close($proc);
                $err = trim((string)@file_get_contents($errFile));
                @unlink($errFile);
                throw new \RuntimeException('العملية خدت وقت أطول من المسموح.' . ($err !== '' ? ' ' . $err : ''));
            }

            $read = [$pipes[1]];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready > 0) {
                $chunk = fread($pipes[1], 8192);
                if ($chunk !== false && $chunk !== '') {
                    $buffer .= $chunk;
                }
            }

            // ffmpeg بيكتب بلوكات: key=value كل واحد في سطر
            if (strpos($buffer, "\n") !== false) {
                $lines = explode("\n", $buffer);
                $buffer = array_pop($lines);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if (strncmp($line, 'out_time_us=', 12) === 0 || strncmp($line, 'out_time_ms=', 12) === 0) {
                        $us = (float)substr($line, 12);
                        if ($onProgress && $expected > 0 && $us > 0 && $now - $lastReport > 0.25) {
                            $lastReport = $now;
                            $onProgress(max(0.0, min(1.0, ($us / 1000000) / $expected)));
                        }
                    }
                }
            }

            $status = proc_get_status($proc);
            if (!$status['running']) {
                // باقي المخرجات اللي في الأنبوب
                stream_set_blocking($pipes[1], true);
                while (!feof($pipes[1])) {
                    $rest = fread($pipes[1], 8192);
                    if ($rest === false || $rest === '') {
                        break;
                    }
                }
                break;
            }
        }

        fclose($pipes[1]);
        $code = proc_close($proc);
        $stderr = trim((string)@file_get_contents($errFile));
        @unlink($errFile);

        if ($code !== 0) {
            throw new \RuntimeException($stderr !== '' ? $stderr : 'ffmpeg فشل من غير رسالة.');
        }
    }

    /** أمر بيطلع نص على stderr (زي silencedetect) وبيرجع النص */
    public function captureStderr(array $args, int $timeout = 120): string
    {
        $cmd = array_merge([$this->bin(), '-hide_banner', '-nostdin', '-nostats'], $args);
        $errFile = tempnam(sys_get_temp_dir(), 'ffcap');
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', $errFile, 'w'],
        ];
        $proc = @proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            @unlink($errFile);
            return '';
        }
        $deadline = microtime(true) + $timeout;
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                @proc_terminate($proc, 9);
                break;
            }
            usleep(50000);
        }
        proc_close($proc);
        $text = (string)@file_get_contents($errFile);
        @unlink($errFile);
        return $text;
    }

    /**
     * فك الصوت إلى PCM أحادي 8kHz وتمرير كل ثانية للمعالجة.
     * البث على دفعات: عمره ما بيحمّل الفيديو كله في الذاكرة.
     */
    public function eachAudioSecond(string $path, callable $onSecond, int $timeout = 600): int
    {
        $rate = 8000;
        $need = $rate * 2; // s16le أحادي = بايتين لكل عينة

        $cmd = [
            $this->bin(), '-hide_banner', '-nostdin', '-nostats', '-loglevel', 'error',
            '-i', $path, '-vn', '-ac', '1', '-ar', (string)$rate, '-f', 's16le', '-',
        ];
        $errFile = tempnam(sys_get_temp_dir(), 'ffpcm');
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $errFile, 'w'],
        ];
        $proc = @proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            @unlink($errFile);
            return 0;
        }
        stream_set_blocking($pipes[1], false);
        $buffer = '';
        $seconds = 0;
        $deadline = microtime(true) + $timeout;

        while (true) {
            if (microtime(true) > $deadline) {
                @proc_terminate($proc, 9);
                break;
            }
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            $chunk = '';
            if ($ready > 0) {
                $chunk = (string)fread($pipes[1], 65536);
            }

            if ($chunk !== '') {
                $buffer .= $chunk;
                while (strlen($buffer) >= $need) {
                    $block = substr($buffer, 0, $need);
                    $buffer = substr($buffer, $need);
                    $samples = unpack('s*', $block) ?: [];
                    $sum = 0.0;
                    foreach ($samples as $s) {
                        $sum += $s * $s;
                    }
                    $onSecond($sum / $rate);
                    $seconds++;
                    if ($seconds > 6 * 3600) {
                        @proc_terminate($proc, 9);
                        break 2;
                    }
                }
            } else {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(20000);
            }
        }

        fclose($pipes[1]);
        proc_close($proc);
        @unlink($errFile);
        return $seconds;
    }
}
