<?php
declare(strict_types=1);

use Clip\Jobs;

/** هروب آمن لأي نص خارجي قبل طباعته */
function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_bytes(int $bytes): string
{
    if ($bytes >= 1024 * 1024) {
        return rtrim(rtrim(number_format($bytes / (1024 * 1024), 1, '.', ''), '0'), '.') . ' ميجا';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024) . ' ك.ب';
    }
    return $bytes . ' بايت';
}

/** ثواني -> 1:23 */
function fmt_clock(float $sec): string
{
    $sec = max(0, (int)round($sec));
    $m = intdiv($sec, 60);
    $s = $sec % 60;
    return $m . ':' . str_pad((string)$s, 2, '0', STR_PAD_LEFT);
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function redirect(string $to): void
{
    header('Location: ' . $to, true, 302);
    exit;
}

/** رابط داخل الموقع، شغال سواء الموقع في الجذر أو في مجلد فرعي */
function url(string $path = ''): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if ($dir === '.' || $dir === '') {
        $dir = '';
    }
    return $dir . '/' . ltrim($path, '/');
}

function jobs_repo(array $config): Jobs
{
    return new Jobs(rtrim((string)$config['storage'], '/') . '/jobs');
}

function client_ip(): string
{
    // وراء بروكسي (Cloudflare / Nginx) ممكن تكون في هيدر
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
        $v = $_SERVER[$key] ?? '';
        if ($v !== '') {
            $first = trim(explode(',', (string)$v)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
    }
    return '0.0.0.0';
}

/**
 * تشغيل العامل في الخلفية من غير ما الطلب يستنى.
 * بنستخدم exec + & لأن proc_open بيمنع الطلب لحد ما العملية تخلص.
 * لو الدالة مقفولة على الاستضافة، بيرجع false والطلب بيستنى cron.
 */
function spawn_worker(array $config): bool
{
    if (empty($config['spawn'])) {
        return false;
    }
    if (!function_exists('exec')) {
        return false;
    }
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (in_array('exec', $disabled, true)) {
        return false;
    }

    $php    = (string)$config['php_bin'];
    $worker = (string)$config['root'] . '/bin/worker.php';
    if (!is_file($worker)) {
        return false;
    }

    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' --once';
    // nohup لو موجود، وكل المخرجات على /dev/null عشان الـ shell يقفل فورًا
    $cmd = 'nohup ' . $cmd . ' > /dev/null 2>&1 &';
    @exec($cmd);
    return true;
}

/** حد استخدام بسيط لكل IP: عدد الطلبات في آخر ساعة */
function rate_limit_hit(array $config, string $ip, int $limit): bool
{
    $dir  = rtrim((string)$config['storage'], '/') . '/limits';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = $dir . '/' . sha1($ip) . '.json';
    $now  = time();
    $stamps = [];
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $data = $raw ? json_decode($raw, true) : [];
        if (is_array($data)) {
            $stamps = array_values(array_filter($data, static fn($t) => is_int($t) && $t > $now - 3600));
        }
    }
    if (count($stamps) >= $limit) {
        return false;
    }
    $stamps[] = $now;
    @file_put_contents($file, json_encode($stamps), LOCK_EX);
    return true;
}

/** تأكيد إن الفيديو فيديو فعلاً، بالـ ffprobe مش بالاسم بس */
function probe_upload(array $config, string $path): array
{
    $pipeline = new Clip\Pipeline($config);
    return $pipeline->probe($path);
}

/** "128M" -> بايت */
function ini_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '' || $value === '-1') {
        return $value === '-1' ? PHP_INT_MAX : 0;
    }
    $unit = strtolower(substr($value, -1));
    $number = (float)$value;
    switch ($unit) {
        case 'g':
            $number *= 1024 * 1024 * 1024;
            break;
        case 'm':
            $number *= 1024 * 1024;
            break;
        case 'k':
            $number *= 1024;
            break;
    }
    return (int)$number;
}

/** أقصى حجم مقبول فعلاً: الأقل بين إعداد الموقع وحدود php.ini */
function effective_max_bytes(array $config): int
{
    $limits = [(int)$config['max_upload_bytes']];
    $upload = ini_bytes((string)ini_get('upload_max_filesize'));
    $post   = ini_bytes((string)ini_get('post_max_size'));
    if ($upload > 0) {
        $limits[] = $upload;
    }
    if ($post > 0) {
        $limits[] = max(1, $post - 1024 * 1024); // هامش للفورم
    }
    return min($limits);
}

/** حماية بسيطة: ملفات مش المفروض تتفتح من المتصفح مباشرة */
function guard_direct_access(): void
{
    if (!defined('CLIPWEB')) {
        http_response_code(403);
        exit('Forbidden');
    }
}

/** أيقونات SVG صغيرة بدل الإيموجي (الإيموجي مش مضمون يظهر على كل جهاز) */
function icon(string $name, string $class = 'icon'): string
{
    $paths = [
        'scissors' => '<circle cx="6" cy="6" r="2.6"/><circle cx="6" cy="18" r="2.6"/>'
            . '<path d="M20 4 8.6 15.4"/><path d="M14.6 14.6 20 20"/><path d="M8.6 8.6 12 12"/>',
        'upload'   => '<path d="M12 19V5"/><path d="M5 12l7-7 7 7"/>',
        'sticker'  => '<rect x="3" y="3" width="18" height="18" rx="5"/>'
            . '<circle cx="9" cy="10" r="1"/><circle cx="15" cy="10" r="1"/>'
            . '<path d="M8.5 14.5c1 1.3 2.2 2 3.5 2s2.5-.7 3.5-2"/>',
        'phone'    => '<rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18.5h2"/>',
        'chat'     => '<path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H8l-5 3 1.6-5.4A8.5 8.5 0 1 1 21 11.5z"/>',
        'audio'    => '<path d="M4 14v-2a8 8 0 0 1 16 0v2"/>'
            . '<rect x="2.5" y="14" width="4" height="6.5" rx="2"/>'
            . '<rect x="17.5" y="14" width="4" height="6.5" rx="2"/>',
        'refresh'  => '<path d="M20.5 12a8.5 8.5 0 1 1-2.8-6.3"/><path d="M20.5 3.5v6h-6"/>',
        'check'    => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.5 2.5L16 9.5"/>',
        'sad'      => '<circle cx="12" cy="12" r="9"/><circle cx="9" cy="10" r="1"/>'
            . '<circle cx="15" cy="10" r="1"/><path d="M8.5 16c1-1.2 2.2-1.8 3.5-1.8s2.5.6 3.5 1.8"/>',
        'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5V12l3 2"/>',
    ];
    $body = $paths[$name] ?? '';
    return '<svg class="' . h($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . $body . '</svg>';
}
