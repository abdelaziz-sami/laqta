<?php
declare(strict_types=1);

use Clip\UserError;

/**
 * تنزيل فيديو من لينك مباشر.
 *
 * كل حاجة عن العميل (الـ user agent، المهلة، إعادة التوجيه، حد الحجم، فحص العنوان)
 * هنا في الدالة دي بس. لو الطريقة اتغيرت بعدين — cURL مكانه حاجة تانية،
 * أو yt-dlp — مفيش حاجة برا الملف ده بتتأثر.
 *
 * بترجع: ['path' => مسار الملف، 'ext' => الامتداد، 'bytes' => الحجم، 'name' => الاسم]
 * وبترمي Clip\UserError برسالة عربية لما تفشل.
 */
function clip_download(string $url, string $dir, array $config, ?callable $onProgress = null): array
{
    // ---- إعدادات العميل ----
    $userAgent   = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
                 . '(KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
    $connectTimeout = 15;
    $totalTimeout   = (int)($config['timeouts']['download'] ?? 180);
    $maxBytes       = (int)$config['max_upload_bytes'];
    $maxRedirects   = 3;

    if (!function_exists('curl_init')) {
        throw new UserError('السيرفر مش فيه cURL، فمش قادر أنزّل من لينك.', 500);
    }

    $reason = clip_download_reject_reason($url);
    if ($reason !== null) {
        throw new UserError($reason, 400);
    }

    $current = $url;
    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        $safe = clip_download_check_host($current);

        $target = $dir . '/source.download';
        $fp = @fopen($target, 'wb');
        if (!$fp) {
            throw new UserError('مش قادر أكتب الملف على السيرفر.', 500);
        }

        $written = 0;
        $tooBig = false;
        $headers = [];
        $contentType = '';
        $lastTick = 0.0;

        $ch = curl_init($safe);
        curl_setopt_array($ch, [
            CURLOPT_USERAGENT      => $userAgent,
            CURLOPT_FOLLOWLOCATION => false,          // إحنا اللي بنتبع، عشان نفحص كل خطوة
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT        => $totalTimeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => ['Accept: video/*,*/*;q=0.8'],
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers, &$contentType) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) {
                    $headers['status'] = (int)$m[1];
                    $headers['location'] = '';
                } elseif (stripos($line, 'location:') === 0) {
                    $headers['location'] = trim(substr($line, 9));
                } elseif (stripos($line, 'content-type:') === 0) {
                    $contentType = trim(substr($line, 13));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$written, &$tooBig, $fp, $maxBytes, $onProgress, &$lastTick) {
                $len = strlen($chunk);
                $written += $len;
                if ($written > $maxBytes) {
                    $tooBig = true;
                    return 0; // بيوقف التنزيل
                }
                fwrite($fp, $chunk);
                if ($onProgress) {
                    $total = (float)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
                    $now = microtime(true);
                    if ($now - $lastTick > 0.4) {
                        $lastTick = $now;
                        $onProgress($total > 0 ? min(0.99, $written / $total) : 0.5);
                    }
                }
                return $len;
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($tooBig) {
            @unlink($target);
            throw new UserError('الملف اللي في اللينك أكبر من الحد المسموح (' . fmt_bytes($maxBytes) . ').', 413);
        }

        // إعادة توجيه
        if (in_array($status, [301, 302, 303, 307, 308], true) && !empty($headers['location'])) {
            @unlink($target);
            $current = clip_download_absolute($current, $headers['location']);
            $reason = clip_download_reject_reason($current);
            if ($reason !== null) {
                throw new UserError($reason, 400);
            }
            continue;
        }

        if ($ok === false || $errno !== 0) {
            @unlink($target);
            if ($errno === 28) {
                throw new UserError('التنزيل خد وقت أطول من المسموح. جرب لينك أسرع أو ارفع الملف.', 504);
            }
            throw new UserError('مش قادر أنزّل من اللينك ده. جرب لينك تاني أو ارفع الفيديو.', 502);
        }

        if ($status >= 400 || $status === 0) {
            @unlink($target);
            throw new UserError('اللينك رجّع خطأ (' . $status . '). جرب لينك تاني أو ارفع الفيديو.', 502);
        }

        if ($written === 0) {
            @unlink($target);
            throw new UserError('اللينك رجّع ملف فاضي.', 502);
        }

        // صفحة HTML مش ملف فيديو؟
        if (stripos($contentType, 'text/html') !== false || stripos($contentType, 'application/xhtml') !== false) {
            @unlink($target);
            throw new UserError('اللينك ده صفحة ويب مش ملف فيديو. محتاج لينك مباشر ينتهي بـ mp4 أو mov أو webm.', 415);
        }

        $ext = clip_download_ext($current, $contentType);
        $final = $dir . '/source.' . $ext;
        if (!@rename($target, $final)) {
            @unlink($target);
            throw new UserError('مش قادر أحفظ الملف على السيرفر.', 500);
        }
        @chmod($final, 0640);
        if ($onProgress) {
            $onProgress(1.0);
        }

        $name = basename((string)parse_url($current, PHP_URL_PATH));
        if ($name === '' || strlen($name) < 3) {
            $name = 'video.' . $ext;
        }

        return ['path' => $final, 'ext' => $ext, 'bytes' => $written, 'name' => mb_substr($name, 0, 120)];
    }

    throw new UserError('اللينك بيعمل تحويلات كتير أوي.', 400);
}

/** رسالة رفض سريعة (قبل أي اتصال) — أو null لو اللينك مقبول */
function clip_download_reject_reason(string $url): ?string
{
    $url = trim($url);
    if ($url === '' || !preg_match('~^https?://~i', $url)) {
        return 'اللينك لازم يبدأ بـ http:// أو https://';
    }
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '') {
        return 'اللينك مش مفهوم.';
    }
    $pages = [
        'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be',
        'tiktok.com', 'www.tiktok.com', 'instagram.com', 'www.instagram.com',
        'facebook.com', 'www.facebook.com', 'x.com', 'twitter.com',
    ];
    foreach ($pages as $page) {
        if ($host === $page) {
            return 'لينك زي ده صفحة مش ملف فيديو، والسيرفر مش بينزّل منه. نزّل الفيديو وارفعه هنا.';
        }
    }
    if (strlen($url) > 2000) {
        return 'اللينك طويل أوي.';
    }
    return null;
}

/** فحص العنوان: ممنوع يروح لعنوان داخلي (SSRF) */
function clip_download_check_host(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        throw new UserError('اللينك مش مفهوم.', 400);
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new UserError('اللينك لازم يكون http أو https.', 400);
    }
    $host = strtolower(trim($parts['host'], '[]'));
    if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -10) === '.internal') {
        throw new UserError('اللينك ده عنوان داخلي، مش مسموح.', 400);
    }

    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            $ips = $resolved;
        }
        if (!$ips && function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
    }
    if (!$ips) {
        throw new UserError('مش قادر أوصل للسيرفر اللي في اللينك.', 502);
    }
    foreach ($ips as $ip) {
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($public === false) {
            throw new UserError('اللينك ده عنوان داخلي، مش مسموح.', 400);
        }
    }
    return $url;
}

/** تحويل مسار نسبي في Location إلى لينك كامل */
function clip_download_absolute(string $base, string $location): string
{
    if (preg_match('~^https?://~i', $location)) {
        return $location;
    }
    $parts = parse_url($base);
    $root = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
    if (isset($parts['port'])) {
        $root .= ':' . $parts['port'];
    }
    if (substr($location, 0, 2) === '//') {
        return ($parts['scheme'] ?? 'https') . ':' . $location;
    }
    if (substr($location, 0, 1) === '/') {
        return $root . $location;
    }
    $dir = rtrim(dirname((string)($parts['path'] ?? '/')), '/');
    return $root . $dir . '/' . $location;
}

/** الامتداد من نوع المحتوى أو من اللينك */
function clip_download_ext(string $url, string $contentType): string
{
    $map = [
        'video/mp4'          => 'mp4',
        'video/webm'         => 'webm',
        'video/quicktime'    => 'mov',
        'video/x-matroska'   => 'mkv',
        'video/x-msvideo'    => 'avi',
        'video/3gpp'         => '3gp',
        'video/mpeg'         => 'mpg',
        'video/x-m4v'        => 'm4v',
    ];
    foreach ($map as $type => $ext) {
        if (stripos($contentType, $type) === 0) {
            return $ext;
        }
    }
    $path = (string)parse_url($url, PHP_URL_PATH);
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $allowed = ['mp4', 'mov', 'm4v', 'mkv', 'webm', 'avi', '3gp', 'mpg', 'mpeg', 'ts'];
    return in_array($ext, $allowed, true) ? $ext : 'mp4';
}
