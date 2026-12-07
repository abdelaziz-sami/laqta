<?php
declare(strict_types=1);

/**
 * العمليات المشتركة بين صفحات الموقع والـ API:
 * إنشاء طلب من ملف مرفوع، ولقطة تانية، ولقطة من وقت معين.
 *
 * أي مشكلة متوقعة بترمي Clip\UserError برسالة عربية وكود HTTP.
 */

use Clip\Jobs;
use Clip\UserError;

/** فحص رفع PHP وتحويله لرسالة مفهومة */
function clip_upload_error(int $code): string
{
    $map = [
        UPLOAD_ERR_INI_SIZE   => 'الملف أكبر من الحد المسموح على السيرفر.',
        UPLOAD_ERR_FORM_SIZE  => 'الملف أكبر من الحد المسموح.',
        UPLOAD_ERR_PARTIAL    => 'الرفع اتقطع في النص. جرب تاني.',
        UPLOAD_ERR_NO_FILE    => 'مفيش ملف مختار.',
        UPLOAD_ERR_NO_TMP_DIR => 'السيرفر مش لاقي مكان مؤقت للرفع.',
        UPLOAD_ERR_CANT_WRITE => 'السيرفر مش قادر يكتب الملف.',
        UPLOAD_ERR_EXTENSION  => 'الرفع اتوقف بسبب إضافة على السيرفر.',
    ];
    return $map[$code] ?? 'الرفع فشل.';
}

/**
 * إنشاء طلب جديد من ملف مرفوع.
 * بيرجع صف المهمة بعد ما اتحطت في الطابور واتشغّل العامل.
 */
function clip_create_job(array $config, array $file): array
{
    $size = (int)($file['size'] ?? 0);
    $maxBytes = effective_max_bytes($config);
    if ($size <= 0) {
        throw new UserError('الملف فاضي.', 400);
    }
    if ($size > $maxBytes) {
        throw new UserError('الملف كبير أوي. الحد ' . fmt_bytes($maxBytes) . '.', 413);
    }

    $allowed = ['mp4', 'mov', 'm4v', 'mkv', 'webm', 'avi', '3gp', 'mpg', 'mpeg', 'ts', 'mts'];
    $originalName = (string)($file['name'] ?? 'video');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        throw new UserError('الملف ده مش فيديو مدعوم. جرّب mp4 أو mov أو mkv أو webm.', 415);
    }

    if (!rate_limit_hit($config, client_ip(), (int)$config['max_jobs_per_hour'])) {
        throw new UserError('عملت طلبات كتير في وقت قصير. استنى شوية وجرب تاني.', 429);
    }

    $jobs = jobs_repo($config);
    if ($jobs->queuedCount() >= (int)$config['max_queued']) {
        throw new UserError('في طلبات كتير في الطابور دلوقتي. جرب بعد دقيقة.', 503);
    }

    $job = $jobs->create([
        'ip'     => substr(sha1(client_ip()), 0, 12),
        'source' => [
            'name'  => mb_substr(basename($originalName), 0, 120),
            'bytes' => $size,
            'ext'   => $ext,
        ],
    ]);
    $id = $job['id'];
    $dir = $jobs->dir($id);
    $destination = $dir . '/source.' . $ext;

    if (!move_uploaded_file((string)$file['tmp_name'], $destination)) {
        $jobs->update($id, ['status' => 'failed', 'message' => 'مش قادر أحفظ الملف على السيرفر.', 'error' => 'move failed']);
        throw new UserError('مش قادر أحفظ الملف على السيرفر. جرب تاني.', 500);
    }
    @chmod($destination, 0640);

    try {
        $info = probe_upload($config, $destination);
    } catch (\Throwable $e) {
        $jobs->update($id, ['status' => 'failed', 'message' => 'الملف مش فيديو مقروء.', 'error' => $e->getMessage()]);
        throw new UserError('الملف ده مش فيديو مقروء.', 415);
    }

    $duration = (float)$info['duration'];
    if ($duration <= 0) {
        $jobs->update($id, ['status' => 'failed', 'message' => 'مش قادر أقرا طول الفيديو.', 'error' => 'no duration']);
        throw new UserError('مش قادر أقرا الفيديو. جرب ملف تاني.', 415);
    }
    if ($duration > (float)$config['max_duration_sec']) {
        $maxMin = (int)round(((int)$config['max_duration_sec']) / 60);
        $jobs->update($id, ['status' => 'failed', 'message' => 'الفيديو طويل أوي.', 'error' => 'duration ' . $duration]);
        throw new UserError('الفيديو طويل أوي. الحد ' . $maxMin . ' دقايق (' . fmt_clock($duration) . ' ده).', 413);
    }
    if ($duration < (float)$config['min_duration_sec']) {
        $jobs->update($id, ['status' => 'failed', 'message' => 'الفيديو قصير أوي.', 'error' => 'duration ' . $duration]);
        throw new UserError('الفيديو قصير أوي، لازم ثانية على الأقل.', 400);
    }

    $jobs->update($id, [
        'source' => array_merge((array)$job['source'], [
            'duration' => round($duration, 2),
            'width'    => $info['width'],
            'height'   => $info['height'],
            'vcodec'   => $info['vcodec'],
            'audio'    => $info['audio'],
        ]),
        'message' => 'في الطابور',
    ]);
    $jobs->log($id, 'queued', 'اترفع ' . fmt_bytes($size) . ' · ' . fmt_clock($duration));

    $jobs->enqueue($id);
    spawn_worker($config);

    return $jobs->get($id) ?? $job;
}

/**
 * طلب جديد من لينك مباشر. التنزيل نفسه بيحصل في العامل (مش في الطلب)،
 * فالـ API بيرجع فورًا والعميل بيتابع الحالة.
 */
function clip_create_url_job(array $config, string $url): array
{
    $url = trim($url);

    // لينك يوتيوب/تيك توك: بيشتغل بس لما المفتاح CLIP_YOUTUBE يكون شغال.
    // وهو مقفول، بيمشي على نفس الرفض القديم بالظبط (رسالة عربية من غير تنزيل).
    $page = clip_yt_enabled($config) && clip_yt_is_page_url($url);
    if ($page) {
        if (!preg_match('~^https?://~i', $url)) {
            throw new UserError('اللينك لازم يبدأ بـ http:// أو https://', 400);
        }
        if (strlen($url) > 2000) {
            throw new UserError('اللينك طويل أوي.', 400);
        }
    } else {
        $reason = clip_download_reject_reason($url);
        if ($reason !== null) {
            throw new UserError($reason, 400);
        }
        // فحص العنوان بدري عشان الخطأ يظهر فورًا بدل ما يستنى العامل
        clip_download_check_host($url);
    }
    if (!rate_limit_hit($config, client_ip(), (int)$config['max_jobs_per_hour'])) {
        throw new UserError('عملت طلبات كتير في وقت قصير. استنى شوية وجرب تاني.', 429);
    }

    $jobs = jobs_repo($config);
    if ($jobs->queuedCount() >= (int)$config['max_queued']) {
        throw new UserError('في طلبات كتير في الطابور دلوقتي. جرب بعد دقيقة.', 503);
    }

    $host = (string)parse_url($url, PHP_URL_HOST);
    $job = $jobs->create([
        'ip'     => substr(sha1(client_ip()), 0, 12),
        'source' => [
            'kind'  => $page ? 'youtube' : 'url',
            'url'   => $url,
            'name'  => $page ? 'يوتيوب' : mb_substr($host, 0, 120),
            'bytes' => 0,
            'ext'   => '',
        ],
        'message' => 'في الطابور',
    ]);
    $jobs->log($job['id'], 'queued', 'لينك: ' . mb_substr($url, 0, 200));
    $jobs->enqueue($job['id']);
    spawn_worker($config);

    return $jobs->get($job['id']) ?? $job;
}

/** لقطة تانية من نفس الفيديو: بتعيد استخدام الملف المرفوع واللقطات المخزنة */
function clip_job_another(array $config, string $id): array
{
    $jobs = jobs_repo($config);
    $job = Jobs::validId($id) ? $jobs->get($id) : null;
    if ($job === null) {
        throw new UserError('الطلب ده مش موجود.', 404);
    }
    $status = (string)($job['status'] ?? '');
    if (!in_array($status, ['done', 'failed'], true)) {
        throw new UserError('الطلب لسه شغال. استنى يخلص الأول.', 409);
    }
    if (!clip_source_exists($config, $id)) {
        throw new UserError(
            'الفيديو الأصلي اتمسح من السيرفر بعد ' . (int)$config['source_keep_hours'] . ' ساعات. ارفعه تاني عشان تقدر تجيب لقطة تانية.',
            410
        );
    }
    $windows = is_array($job['windows'] ?? null) ? $job['windows'] : [];
    if (!$windows) {
        throw new UserError('مفيش لقطات مخزنة للطلب ده. ارفع الفيديو تاني.', 410);
    }
    $next = (int)($job['candidate'] ?? 0) + 1;
    if ($next >= count($windows)) {
        throw new UserError('مفيش لقطات تانية في الفيديو ده.', 409);
    }

    $jobs->update($id, [
        'status'         => 'queued',
        'stage'          => 'queued',
        'progress'       => 0,
        'message'        => 'في الطابور',
        'error'          => '',
        'outputs'        => [],
        'candidate'      => $next,
        'start_override' => null,
    ]);
    $jobs->log($id, 'queued', 'لقطة تانية');
    $jobs->enqueue($id);
    spawn_worker($config);

    return $jobs->get($id) ?? $job;
}

/** لقطة من وقت معين: "1:23" أو "83" */
function clip_job_start(array $config, string $id, string $raw): array
{
    $jobs = jobs_repo($config);
    $job = Jobs::validId($id) ? $jobs->get($id) : null;
    if ($job === null) {
        throw new UserError('الطلب ده مش موجود.', 404);
    }
    $status = (string)($job['status'] ?? '');
    if (!in_array($status, ['done', 'failed'], true)) {
        throw new UserError('الطلب لسه شغال. استنى يخلص الأول.', 409);
    }
    if (!clip_source_exists($config, $id)) {
        throw new UserError(
            'الفيديو الأصلي اتمسح من السيرفر بعد ' . (int)$config['source_keep_hours'] . ' ساعات. ارفعه تاني.',
            410
        );
    }

    $raw = trim($raw);
    $seconds = null;
    if (preg_match('/^(\d{1,3}):([0-5]?\d)$/', $raw, $m)) {
        $seconds = (int)$m[1] * 60 + (int)$m[2];
    } elseif (preg_match('/^\d{1,5}(\.\d+)?$/', $raw)) {
        $seconds = (float)$raw;
    }
    if ($seconds === null) {
        throw new UserError('مش فاهم الوقت ده. اكتبه زي 1:23 أو 83.', 400);
    }
    $duration = (float)($job['source']['duration'] ?? 0);
    if ($duration > 0 && $seconds > $duration - 1) {
        throw new UserError('الوقت ده بعد نهاية الفيديو (' . fmt_clock($duration) . ').', 400);
    }

    $jobs->update($id, [
        'status'         => 'queued',
        'stage'          => 'queued',
        'progress'       => 0,
        'message'        => 'في الطابور',
        'error'          => '',
        'outputs'        => [],
        'candidate'      => 0,
        'windows'        => [],
        'start_override' => (float)$seconds,
    ]);
    $jobs->log($id, 'queued', 'لقطة من وقت محدد');
    $jobs->enqueue($id);
    spawn_worker($config);

    return $jobs->get($id) ?? $job;
}

/** الفيديو الأصلي لسه موجود؟ (بيتمسح بعد source_keep_hours) */
function clip_source_exists(array $config, string $id): bool
{
    if (!Jobs::validId($id)) {
        return false;
    }
    $dir = jobs_repo($config)->dir($id);
    return (bool)(glob($dir . '/source.*') ?: []);
}

/** اللقطة الجاية متاحة؟ */
function clip_can_another(array $config, array $job): bool
{
    if (!in_array((string)($job['status'] ?? ''), ['done', 'failed'], true)) {
        return false;
    }
    $windows = is_array($job['windows'] ?? null) ? $job['windows'] : [];
    if (!$windows) {
        return false;
    }
    if ((int)($job['candidate'] ?? 0) + 1 >= count($windows)) {
        return false;
    }
    return clip_source_exists($config, (string)$job['id']);
}

/** رابط مطلق (شغال وراء بروكسي زي Render) */
function abs_url(string $path): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https://' : 'http://') . $host . url($path);
}

/** خريطة المخرجات: المفتاح => اسم الملف ونوعه */
function clip_output_map(): array
{
    return [
        'clip'    => ['file' => 'clip.mp4',    'type' => 'video/mp4'],
        'sticker' => ['file' => 'sticker.webm', 'type' => 'video/webm'],
        'square'  => ['file' => 'wa.mp4',      'type' => 'video/mp4'],
        'voice'   => ['file' => 'voice.ogg',   'type' => 'audio/ogg'],
    ];
}

/** مسار ملف ناتج، أو null لو مش موجود */
function clip_output_path(array $config, string $id, string $key): ?string
{
    $map = clip_output_map();
    if (!Jobs::validId($id) || !isset($map[$key])) {
        return null;
    }
    $path = jobs_repo($config)->dir($id) . '/files/' . $map[$key]['file'];
    return is_file($path) ? $path : null;
}

/** تقديم الملف مع دعم Range (المتصفح بيحتاجه للعرض والتقديم) */
function clip_stream_file(string $path, string $type, string $filename, bool $download): void
{
    $size = (int)filesize($path);
    header('Content-Type: ' . $type);
    header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $filename . '"');

    if ($download) {
        header('Content-Length: ' . $size);
        $fp = fopen($path, 'rb');
        if ($fp) {
            fpassthru($fp);
            fclose($fp);
        }
        return;
    }

    $start = 0;
    $end = $size - 1;
    $range = (string)($_SERVER['HTTP_RANGE'] ?? '');
    if ($range !== '' && preg_match('/bytes=(\d*)-(\d*)/', $range, $m)) {
        if ($m[1] === '' && $m[2] !== '') {
            $start = max(0, $size - (int)$m[2]);
        } elseif ($m[1] !== '') {
            $start = (int)$m[1];
        }
        if ($m[2] !== '' && $m[1] !== '') {
            $end = min($size - 1, (int)$m[2]);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            return;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }

    $length = $end - $start + 1;
    header('Content-Length: ' . $length);
    $fp = fopen($path, 'rb');
    if (!$fp) {
        http_response_code(500);
        return;
    }
    fseek($fp, $start);
    $left = $length;
    while ($left > 0 && !feof($fp)) {
        $chunk = fread($fp, min(65536, $left));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
        if (connection_aborted()) {
            break;
        }
    }
    fclose($fp);
}

/** الطلب في شكل JSON كامل (بيستخدمه الـ API) */
function clip_job_payload(array $config, array $job): array
{
    $id = (string)($job['id'] ?? '');
    $status = (string)($job['status'] ?? 'queued');
    $source = (array)($job['source'] ?? []);
    $window = (array)($job['window'] ?? []);
    $created = (int)($job['created'] ?? time());

    $outputs = [];
    foreach ((array)($job['outputs'] ?? []) as $key => $info) {
        $outputs[$key] = [
            'url'      => abs_url('api.php?action=file&id=' . $id . '&f=' . $key),
            'download' => abs_url('api.php?action=file&id=' . $id . '&f=' . $key . '&download=1'),
            'bytes'    => (int)($info['bytes'] ?? 0),
            'seconds'  => $info['seconds'] ?? null,
            'width'    => $info['width'] ?? null,
            'height'   => $info['height'] ?? null,
            'label'    => (string)($info['note'] ?? ''),
        ];
    }

    return [
        'id'       => $id,
        'status'   => $status,
        'stage'    => (string)($job['stage'] ?? ''),
        'progress' => (int)($job['progress'] ?? 0),
        'message'  => (string)($job['message'] ?? ''),
        'error'    => $status === 'failed' ? (string)($job['message'] ?? '') : '',
        'created_at' => date('c', $created),
        'source'   => [
            'kind'       => (string)($source['kind'] ?? 'upload'),
            'url'        => (string)($source['url'] ?? ''),
            'name'       => (string)($source['name'] ?? ''),
            'duration'   => $source['duration'] ?? null,
            'bytes'      => (int)($source['bytes'] ?? 0),
            'available'  => clip_source_exists($config, $id),
            'kept_until' => date('c', $created + (int)$config['source_keep_hours'] * 3600),
        ],
        'window'   => $window ? [
            'start'      => $window['start'] ?? null,
            'end'        => $window['end'] ?? null,
            'reason'     => (string)($window['reason'] ?? ''),
            'index'      => (int)($job['candidate'] ?? 0),
            'candidates' => (int)($window['candidates'] ?? 0),
        ] : null,
        'outputs'  => $outputs,
        'can_another' => clip_can_another($config, $job),
        'result_url'  => abs_url('result.php?id=' . $id),
        'links'    => [
            'self'    => abs_url('api.php?action=status&id=' . $id),
            'another' => abs_url('api.php?action=another&id=' . $id),
            'start'   => abs_url('api.php?action=start&id=' . $id),
        ],
        'retention' => [
            'source_hours' => (int)$config['source_keep_hours'],
            'outputs_hours' => (int)$config['keep_hours'],
            'job_expires_at' => date('c', $created + (int)$config['keep_hours'] * 3600),
        ],
    ];
}
