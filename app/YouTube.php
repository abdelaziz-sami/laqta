<?php
declare(strict_types=1);

use Clip\UserError;

/**
 * يوتيوب (وتيك توك) عن طريق yt-dlp + بروكسي.
 *
 * من سيرفر في الداتا سنتر، يوتيوب بيرد "Sign in to confirm you're not a bot"
 * على أي طلب مباشر. الحل اللي اتجرب ونجح: yt-dlp بيعدي من بروكسي HTTP عام،
 * والتنزيل كله (مش بس نداء الـ player) لازم يعدي من نفس البروكسي.
 *
 * كل حاجة هنا متوقفة على مفتاح الإعدادات CLIP_YOUTUBE (افتراضيًا مقفول).
 */

/* ======================= مجلد مؤقت آمن ======================= */
/*
 * yt-dlp اللي في الصورة نسخة PyInstaller (ملف واحد). كل تشغيل بيفك نفسه
 * في مجلد مؤقت جوّه TMPDIR حجمه حوالي 85 ميجا، وبينضفه لو خرج طبيعي.
 * لو العملية اتقتلت (مهلة، أو دفعة اتلغت) المجلد بيفضل مكانه للأبد.
 * على استضافة بقرص 2 جيجا، 25 عملية مقفولة في دفعة واحدة = 2 جيجا
 * ووقتها الحاوية بتموت. عشان كده:
 *   1. كل عملية ليها مجلد مؤقت خاص جوّه storage/tmp (مش /tmp العام).
 *   2. بنمسح المجلد بعد كل عملية، سواء خرجت طبيعية أو اتقتلت.
 *   3. في كنّاس بيمسح أي بقايا قديمة في storage/tmp وفي /tmp (_MEI*).
 *   4. مفيش دفعة بتشتغل لو المساحة الحرة أقل من الحد.
 */

/** جذر المجلدات المؤقتة */
function clip_yt_tmp_root(array $config): string
{
    $root = rtrim((string)$config['storage'], '/') . '/tmp';
    if (!is_dir($root)) {
        @mkdir($root, 0775, true);
    }
    return $root;
}

/** مجلد مؤقت جديد لعملية واحدة */
function clip_yt_tmp_new(array $config): string
{
    $dir = clip_yt_tmp_root($config) . '/ytdlp-' . getmypid() . '-' . bin2hex(random_bytes(4));
    @mkdir($dir, 0775, true);
    return $dir;
}

/** مسح مجلد بكل اللي جوّه (من غير shell) */
function clip_yt_rmtree(string $dir): void
{
    if ($dir === '' || !is_dir($dir) || is_link($dir)) {
        return;
    }
    foreach (@scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            clip_yt_rmtree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/** بنلف أمر yt-dlp بمجلد مؤقت خاص. بيرجع [الأمر, المجلد] */
function clip_yt_wrap(array $config, array $cmd): array
{
    $tmp = clip_yt_tmp_new($config);
    $wrapped = array_merge([
        'env',
        'TMPDIR=' . $tmp,
        'HOME=' . $tmp,
        'PYTHONPYCACHEPREFIX=' . $tmp,
    ], $cmd);
    return [$wrapped, $tmp];
}

/** قتل عملية: بلطف الأول، وبعدين بالقوة */
function clip_yt_kill($proc): void
{
    if (!is_resource($proc)) {
        return;
    }
    @proc_terminate($proc, 15);   // SIGTERM: PyInstaller بينضف وراه
    for ($i = 0; $i < 6; $i++) {
        usleep(50000);
        $st = @proc_get_status($proc);
        if ($st === false || empty($st['running'])) {
            return;
        }
    }
    @proc_terminate($proc, 9);
}

/** المساحة الحرة على قرص التخزين */
function clip_yt_free_bytes(array $config): int
{
    $free = @disk_free_space(rtrim((string)$config['storage'], '/'));
    return $free === false ? PHP_INT_MAX : (int)$free;
}

/** حجم مجلد (بالتقدير السريع) */
function clip_yt_dir_size(string $dir): int
{
    $total = 0;
    foreach (@scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            $total += clip_yt_dir_size($path);
        } else {
            $total += (int)@filesize($path);
        }
    }
    return $total;
}

/**
 * الكنّاس: بيمسح مخلفات yt-dlp القديمة.
 * آمن إنه يتنادى كتير: عمليتين scandir بس.
 */
function clip_yt_tmp_sweep(array $config, ?int $maxAge = null): array
{
    $age = $maxAge ?? (int)($config['yt_tmp_max_age'] ?? 600);
    $cut = time() - max(60, $age);
    $removed = 0;
    $freed = 0;

    // 1) مجلداتنا المؤقتة
    $root = clip_yt_tmp_root($config);
    foreach (@glob($root . '/ytdlp-*') ?: [] as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        if (@filemtime($dir) > $cut) {
            continue;   // ممكن تكون عملية شغالة دلوقتي
        }
        $freed += clip_yt_dir_size($dir);
        clip_yt_rmtree($dir);
        $removed++;
    }

    // 2) مخلفات PyInstaller في /tmp العام (_MEIxxxx)
    $sys = rtrim(sys_get_temp_dir(), '/');
    if ($sys !== '' && is_dir($sys)) {
        foreach (@glob($sys . '/_MEI*') ?: [] as $dir) {
            if (!is_dir($dir) || is_link($dir)) {
                continue;
            }
            if (@filemtime($dir) > $cut) {
                continue;
            }
            $freed += clip_yt_dir_size($dir);
            clip_yt_rmtree($dir);
            $removed++;
        }
    }

    return ['removed' => $removed, 'freed' => $freed, 'free' => clip_yt_free_bytes($config)];
}

/** في مكان كفاية للشغل؟ لو لأ، بننضف بسرعة ونسأل تاني */
function clip_yt_disk_ok(array $config): bool
{
    $min = (int)($config['youtube_min_free_bytes'] ?? 600 * 1024 * 1024);
    if (clip_yt_free_bytes($config) > $min) {
        return true;
    }
    clip_yt_tmp_sweep($config, 60);
    return clip_yt_free_bytes($config) > $min;
}

/** المفتاح شغال؟ */
function clip_yt_enabled(array $config): bool
{
    return !empty($config['youtube']);
}

/** مسار yt-dlp أو null */
function clip_yt_bin(array $config): ?string
{
    $configured = trim((string)($config['ytdlp'] ?? ''));
    if ($configured !== '') {
        if (strpos($configured, '/') !== false) {
            return is_executable($configured) ? $configured : null;
        }
        $ff = new Clip\Ffmpeg($config);
        return $ff->resolve($configured);
    }
    $ff = new Clip\Ffmpeg($config);
    return $ff->resolve('yt-dlp');
}

/** اللينك ده صفحة يوتيوب/تيك توك؟ */
function clip_yt_is_page_url(string $url): bool
{
    $host = strtolower((string)parse_url(trim($url), PHP_URL_HOST));
    if ($host === '') {
        return false;
    }
    foreach (['youtube.com', 'youtu.be', 'youtube-nocookie.com', 'tiktok.com', 'vt.tiktok.com'] as $page) {
        if ($host === $page || substr($host, -strlen('.' . $page)) === '.' . $page) {
            return true;
        }
    }
    return false;
}

/* ======================= مخزن البروكسيهات ======================= */

function clip_proxy_pool_path(array $config): string
{
    return rtrim((string)$config['storage'], '/') . '/proxies.json';
}

function clip_proxy_pool_load(array $config): array
{
    $file = clip_proxy_pool_path($config);
    if (!is_file($file)) {
        return ['updated' => 0, 'proxies' => []];
    }
    $data = json_decode((string)@file_get_contents($file), true);
    if (!is_array($data) || !isset($data['proxies']) || !is_array($data['proxies'])) {
        return ['updated' => 0, 'proxies' => []];
    }
    return $data;
}

function clip_proxy_pool_save(array $config, array $pool): void
{
    $file = clip_proxy_pool_path($config);
    $tmp = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($pool, JSON_UNESCAPED_SLASHES)) !== false) {
        @rename($tmp, $file);
    }
}

/** إحصائيات سريعة للعرض في صفحة الفحص */
function clip_proxy_pool_stats(array $config): array
{
    $pool = clip_proxy_pool_load($config);
    $fresh = 0;
    $cutoff = time() - (int)$config['proxy_max_age_minutes'] * 60;
    foreach ($pool['proxies'] as $p) {
        if ((int)($p['proven'] ?? 0) >= $cutoff) {
            $fresh++;
        }
    }
    return [
        'total'    => count($pool['proxies']),
        'fresh'    => $fresh,
        'updated'  => (int)($pool['updated'] ?? 0),
        'age_min'  => $pool['updated'] ? (int)round((time() - (int)$pool['updated']) / 60) : null,
    ];
}

/** أحسن البروكسيهات المتاحة، الأحدث نجاحًا الأول */
function clip_proxy_pool_pick(array $config, int $limit = 6): array
{
    $pool = clip_proxy_pool_load($config);
    $cutoff = time() - (int)$config['proxy_max_age_minutes'] * 60;
    $alive = [];
    foreach ($pool['proxies'] as $p) {
        if ((int)($p['proven'] ?? 0) < $cutoff) {
            continue;
        }
        $alive[] = $p;
    }
    usort($alive, static function ($a, $b) {
        $byFail = ((int)($a['fails'] ?? 0)) <=> ((int)($b['fails'] ?? 0));
        if ($byFail !== 0) {
            return $byFail;
        }
        return ((int)($b['proven'] ?? 0)) <=> ((int)($a['proven'] ?? 0));
    });
    $alive = array_slice($alive, 0, max(1, $limit));
    return array_map(static fn($p) => (string)$p['url'], $alive);
}

/** تسجيل نتيجة استخدام بروكسي */
function clip_proxy_note(array $config, string $url, bool $ok): void
{
    $pool = clip_proxy_pool_load($config);
    foreach ($pool['proxies'] as $i => $p) {
        if (($p['url'] ?? '') !== $url) {
            continue;
        }
        if ($ok) {
            $pool['proxies'][$i]['proven'] = time();
            $pool['proxies'][$i]['ok'] = (int)($p['ok'] ?? 0) + 1;
            $pool['proxies'][$i]['fails'] = 0;
        } else {
            $pool['proxies'][$i]['fails'] = (int)($p['fails'] ?? 0) + 1;
            // اللي بيفشل كتير بيتشال
            if ($pool['proxies'][$i]['fails'] >= 3) {
                unset($pool['proxies'][$i]);
            }
        }
        break;
    }
    $pool['proxies'] = array_values($pool['proxies']);
    clip_proxy_pool_save($config, $pool);
}

/** الحالة الكاملة للمخزن (مع مؤشر الدفعات وقائمة المرشحين) */
function clip_proxy_pool_state(array $config): array
{
    $pool = clip_proxy_pool_load($config);
    return $pool + [
        'updated'       => 0,
        'proxies'       => [],
        'cursor'        => 0,
        'candidates'    => [],
        'candidates_at' => 0,
    ];
}

/** طلب HTTP بسيط (cURL لو موجود) */
function clip_http_get(string $url, int $timeout): ?string
{
    if (!function_exists('curl_init')) {
        $body = @file_get_contents($url, false, stream_context_create([
            'http' => ['timeout' => $timeout, 'user_agent' => 'laqta/1.0 (+clip site)'],
        ]));
        return is_string($body) && $body !== '' ? $body : null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 2,
        CURLOPT_USERAGENT      => 'laqta/1.0 (+clip site)',
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($body) || $body === '' || $code >= 400) {
        return null;
    }
    return $body;
}

/** بنجيب القوائم العامة ونطلع منها ip:port */
function clip_proxy_fetch_lists(array $config, ?callable $log = null): array
{
    $candidates = [];
    foreach ((array)$config['proxy_sources'] as $source) {
        $body = clip_http_get((string)$source, 15);
        if ($body === null) {
            if ($log) {
                $log('المصدر فشل: ' . $source);
            }
            continue;
        }
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || strlen($line) > 80) {
                continue;
            }
            if (preg_match('~^(?:socks5h?|http)://(\d{1,3}(?:\.\d{1,3}){3}):(\d{1,5})$~i', $line, $m)) {
                $candidates[] = strtolower($m[0]);
            } elseif (preg_match('~^(\d{1,3}(?:\.\d{1,3}){3}):(\d{1,5})$~', $line, $m)) {
                $candidates[] = 'http://' . $m[1] . ':' . $m[2];
            }
        }
    }
    $candidates = array_values(array_unique($candidates));
    shuffle($candidates);
    return $candidates;
}

/**
 * دفعة واحدة من التحديث: بناخد جزء من المرشحين، بنفلترهم، وبنثبت الشغال منهم.
 *
 * الدفعات مهمة على الاستضافة المجانية: العامل بيشتغل شوية ويرجع، ومفيش عملية
 * واحدة طويلة بتتقفل في النص. كل نجاح بيتحفظ فورًا، والمؤشر بيتحفظ كمان،
 * فالمرة الجاية بتكمل من حيث وقفت.
 */
function clip_proxy_pool_refresh(array $config, ?callable $stop = null, ?callable $log = null): array
{
    $started = microtime(true);
    $log = $log ?? static function (string $m): void {};
    $target = (int)$config['proxy_pool_target'];

    // قبل أي حاجة: ننضف مخلفات yt-dlp ونتأكد إن في مساحة
    $sweep = clip_yt_tmp_sweep($config);
    if ($sweep['removed'] > 0) {
        $log('اتمسح ' . $sweep['removed'] . ' مجلد مؤقت (' . round($sweep['freed'] / 1048576) . ' ميجا)');
    }
    if (!clip_yt_disk_ok($config)) {
        $log('مساحة القرص قليلة (' . round($sweep['free'] / 1048576) . ' ميجا) — الدفعة اتأجلت');
        return ['candidates' => 0, 'reachable' => 0, 'good' => count(clip_proxy_pool_state($config)['proxies']), 'seconds' => 0, 'done' => true, 'low_disk' => true];
    }

    $pool = clip_proxy_pool_state($config);
    $cutoff = time() - (int)$config['proxy_max_age_minutes'] * 60;

    // 1) القوائم: بنجيبها مرة وبنستخدمها على دفعات (القوائم بتتغير كل ساعة)
    $listAge = time() - (int)$pool['candidates_at'];
    if (!$pool['candidates'] || $listAge > (int)$config['proxy_list_hours'] * 3600) {
        $fresh = clip_proxy_fetch_lists($config, $log);
        if ($fresh) {
            $pool['candidates'] = $fresh;
            $pool['candidates_at'] = time();
            $pool['cursor'] = 0;
            $log('قوائم جديدة: ' . count($fresh));
        } elseif (!$pool['candidates']) {
            $pool['updated'] = time();
            clip_proxy_pool_save($config, $pool);
            return ['candidates' => 0, 'reachable' => 0, 'good' => count($pool['proxies']), 'seconds' => 0, 'done' => true];
        }
    }

    // البروكسيهات الشغالة دلوقتي
    $good = [];
    foreach ($pool['proxies'] as $p) {
        if ((int)($p['proven'] ?? 0) >= $cutoff) {
            $good[(string)$p['url']] = $p;
        }
    }

    // دفعة صيانة: لو المخزن قريب من الهدف، مندوّرش على جديد — بنعيد إثبات
    // أقدم الشغالين عشان ما يقدمش ويسقط من المخزن وهو لسه شغال.
    $maintenance = count($good) >= max(3, (int)ceil($target * 0.7));
    $wrapped = false;

    if ($maintenance) {
        $ordered = array_values($good);
        usort($ordered, static fn($a, $b) => ((int)($a['proven'] ?? 0)) <=> ((int)($b['proven'] ?? 0)));
        $queue = array_map(
            static fn($p) => (string)$p['url'],
            array_slice($ordered, 0, max(1, (int)$config['proxy_reproof_count']))
        );
        $log('دفعة صيانة: ' . count($queue) . ' بروكسي');
        $slice = [];
        $reachable = $queue;
    } else {
        // 2) دفعة المرشحين
        $all = (array)$pool['candidates'];
        $sliceSize = max(5, (int)$config['proxy_slice_candidates']);
        $slice = array_slice($all, (int)$pool['cursor'], $sliceSize);
        $pool['cursor'] = (int)$pool['cursor'] + count($slice);
        $wrapped = $pool['cursor'] >= count($all);
        if ($wrapped) {
            $pool['cursor'] = 0;
        }
        clip_proxy_pool_save($config, $pool);   // نحفظ المؤشر بدري

        if (!$slice) {
            $pool['updated'] = time();
            clip_proxy_pool_save($config, $pool);
            return ['candidates' => 0, 'reachable' => 0, 'good' => count($pool['proxies']), 'seconds' => 0, 'done' => true];
        }

        // 3) فلتر سريع: البروكسي بيوصل ليوتيوب؟
        $reachable = clip_proxy_probe_many(
            $slice,
            (int)($config['proxy_probe_concurrency'] ?? 24),
            (int)$config['proxy_tcp_timeout']
        );
        $log('دفعة ' . count($slice) . ' · بيوصلوا: ' . count($reachable));
        $queue = array_values(array_filter($reachable, static fn($px) => !isset($good[$px])));
    }

    // 4) فلتر حقيقي: yt-dlp بيجيب لينك ستريم من خلاله؟
    $saveGood = static function (array $entry) use ($config): void {
        $current = clip_proxy_pool_state($config);
        $map = [];
        foreach ($current['proxies'] as $p) {
            $map[(string)$p['url']] = $p;
        }
        $map[(string)$entry['url']] = $entry;
        $current['proxies'] = array_values($map);
        clip_proxy_pool_save($config, $current);
    };

    clip_ytdlp_probe_pool(
        $config,
        $queue,
        (int)$config['proxy_concurrency'],
        (int)$config['proxy_ytdlp_timeout'],
        $maintenance ? count($queue) : $target,
        $started + (float)$config['proxy_slice_budget'],
        $stop,
        static function (string $proxy) use (&$good, $saveGood, $log): void {
            $entry = ['url' => $proxy, 'proven' => time(), 'ok' => 1, 'fails' => 0];
            $good[$proxy] = $entry;
            $saveGood($entry);
            $log('شغال: ' . $proxy);
        },
        $maintenance ? 0 : count($good),
        static function (string $proxy) use ($config): void {
            clip_proxy_note($config, $proxy, false);
        }
    );

    // 5) نحفظ الحالة: نشيل اللي عدّى عليه الوقت، ونحدّث وقت آخر دفعة
    $current = clip_proxy_pool_state($config);
    $kept = [];
    foreach ($current['proxies'] as $p) {
        if ((int)($p['proven'] ?? 0) >= $cutoff) {
            $kept[] = $p;
        }
    }
    $current['proxies'] = $kept;
    $current['updated'] = time();
    $current['cursor'] = $pool['cursor'];
    $current['candidates'] = $pool['candidates'];
    $current['candidates_at'] = $pool['candidates_at'];
    clip_proxy_pool_save($config, $current);

    return [
        'candidates' => count($slice),
        'reachable'  => count($reachable),
        'good'       => count($kept),
        'seconds'    => (int)round(microtime(true) - $started),
        'done'       => $wrapped,
    ];
}

/**
 * فحص بروكسيهات بـ yt-dlp على التوازي: كل واحد بيشوف يقدر يجيب لينك ستريم ولا لأ.
 * بيفضل يشتغل لحد ما نوصل للهدف أو نخلص المهلة أو حد يقول نقف.
 */
function clip_ytdlp_probe_pool(
    array $config,
    array $proxies,
    int $concurrency,
    int $timeout,
    int $target,
    float $deadline,
    ?callable $stop,
    callable $onGood,
    int $alreadyGood = 0,
    ?callable $onFail = null
): void {
    $bin = clip_yt_bin($config);
    if ($bin === null) {
        return;
    }
    $url = (string)($config['proxy_probe_url'] ?? 'https://www.youtube.com/watch?v=aqz-KE-bpKQ');
    $concurrency = max(1, $concurrency);
    $queue = array_values($proxies);
    $running = [];
    $seq = 0;
    $goodCount = $alreadyGood;

    $spawn = static function (string $proxy) use (&$running, &$seq, $bin, $url, $config): void {
        $cmd = [
            $bin, '--proxy', $proxy, '--no-warnings', '--no-playlist',
            '--socket-timeout', '12', '--retries', '0', '--no-cache-dir',
            '--simulate', '--get-url', '-f', (string)$config['youtube_format'], $url,
        ];
        [$wrapped, $tmp] = clip_yt_wrap($config, $cmd);
        $proc = @proc_open($wrapped, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            clip_yt_rmtree($tmp);
            return;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[$seq++] = [
            'proc'  => $proc,
            'pipes' => $pipes,
            'proxy' => $proxy,
            'start' => microtime(true),
            'out'   => '',
            'tmp'   => $tmp,
        ];
    };

    $fill = static function () use (&$queue, &$running, $concurrency, $goodCount, $target, $deadline, $spawn): void {
        while ($queue && count($running) < $concurrency && $goodCount < $target && microtime(true) <= $deadline) {
            $spawn(array_shift($queue));
        }
    };

    $fill();

    while ($running) {
        if ($goodCount >= $target || microtime(true) > $deadline || ($stop && $stop())) {
            break;
        }
        usleep(200000);

        foreach (array_keys($running) as $key) {
            if (!isset($running[$key])) {
                continue;
            }
            $item = $running[$key];
            if (is_resource($item['pipes'][1])) {
                $chunk = (string)@fread($item['pipes'][1], 8192);
                if ($chunk !== '') {
                    $item['out'] .= $chunk;
                }
            }
            $status = @proc_get_status($item['proc']);
            $expired = (microtime(true) - $item['start']) > $timeout;
            if ($status !== false && !empty($status['running']) && !$expired) {
                $running[$key] = $item;
                continue;
            }
            if ($status !== false && !empty($status['running'])) {
                clip_yt_kill($item['proc']);
            }
            foreach ([1, 2] as $fd) {
                if (is_resource($item['pipes'][$fd])) {
                    @fclose($item['pipes'][$fd]);
                }
            }
            $code = $expired ? -1 : (int)($status['exitcode'] ?? -1);
            @proc_close($item['proc']);
            // المجلد المؤقت بتاع العملية دي بيتمسح دايمًا
            clip_yt_rmtree((string)($item['tmp'] ?? ''));
            unset($running[$key]);

            if ($code === 0 && trim($item['out']) !== '') {
                $goodCount++;
                $onGood($item['proxy']);
            } elseif ($onFail) {
                $onFail($item['proxy']);
            }

            $fill();
        }
    }

    // قفل أي عملية لسه شغالة
    foreach ($running as $item) {
        clip_yt_kill($item['proc']);
        foreach ([1, 2] as $fd) {
            if (is_resource($item['pipes'][$fd])) {
                @fclose($item['pipes'][$fd]);
            }
        }
        @proc_close($item['proc']);
        clip_yt_rmtree((string)($item['tmp'] ?? ''));
    }
}

/**
 * تحديث المخزن لو عدّى وقته — بتتنادى من العامل وهو فاضي.
 * قفل على الملف عشان عملية واحدة بس تحدّث.
 */
function clip_yt_maybe_refresh(array $config, $jobs): void
{
    $pool = clip_proxy_pool_state($config);
    $age = $pool['updated'] ? time() - (int)$pool['updated'] : PHP_INT_MAX;
    $cutoff = time() - (int)$config['proxy_max_age_minutes'] * 60;
    $fresh = 0;
    foreach ($pool['proxies'] as $p) {
        if ((int)($p['proven'] ?? 0) >= $cutoff) {
            $fresh++;
        }
    }
    // لسه محتاجين بروكسيهات؟ نشتغل كل شوية. وإلا نكتفي بالتحديث الدوري.
    if ($fresh === 0) {
        // المخزن فاضي (أول تشغيل، أو الحاوية اتعملت من جديد والقرص مؤقت):
        // دفعات ورا بعض من غير استنى، عشان نلحق نملأه بسرعة.
        $interval = 0;
    } elseif ($fresh < (int)$config['proxy_pool_target']) {
        $interval = (int)$config['proxy_slice_minutes'] * 60;
    } else {
        $interval = (int)$config['proxy_refresh_minutes'] * 60;
    }
    if ($age < $interval) {
        return;
    }
    $storage = rtrim((string)$config['storage'], '/');
    $lock = @fopen($storage . '/proxies.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return;
    }
    $log = static function (string $m) use ($storage): void {
        @file_put_contents($storage . '/logs/proxies.log', date('c') . ' ' . $m . "\n", FILE_APPEND);
    };
    try {
        clip_proxy_pool_refresh(
            $config,
            static function () use ($jobs): bool {
                return $jobs->queuedCount() > 0;
            },
            $log
        );
    } catch (\Throwable $e) {
        $log('فشل التحديث: ' . $e->getMessage());
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** فحص مجموعة بروكسيهات بالتوازي: يوصل لـ generate_204 على يوتيوب؟ */
function clip_proxy_probe_many(array $proxies, int $concurrency, int $timeout): array
{
    if (!function_exists('curl_multi_init') || !$proxies) {
        return [];
    }
    $ok = [];
    $queue = $proxies;
    $mh = curl_multi_init();
    $active = [];
    $add = static function (string $proxy) use ($mh, &$active, $timeout): void {
        $ch = curl_init('https://www.youtube.com/generate_204');
        curl_setopt_array($ch, [
            CURLOPT_PROXY          => $proxy,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT        => $timeout + 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => ['Accept: */*'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $active[(int)$ch] = ['ch' => $ch, 'proxy' => $proxy];
    };

    for ($i = 0; $i < $concurrency && $queue; $i++) {
        $add(array_shift($queue));
    }

    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $errno = (int)$info['result'];
            $key = (int)$ch;
            if ($errno === 0 && in_array($code, [200, 204], true)) {
                $ok[] = $active[$key]['proxy'];
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($active[$key]);
            if ($queue) {
                $add(array_shift($queue));
            }
        }
    } while ($running || $queue);

    curl_multi_close($mh);
    return array_values(array_unique($ok));
}

/** البروكسي بيقدر يجيب لينك ستريم حقيقي من يوتيوب؟ */
function clip_proxy_ytdlp_probe(array $config, string $proxy, int $timeout): bool
{
    $bin = clip_yt_bin($config);
    if ($bin === null) {
        return false;
    }
    $url = (string)($config['proxy_probe_url'] ?? 'https://www.youtube.com/watch?v=aqz-KE-bpKQ');
    $cmd = [
        $bin, '--proxy', $proxy, '--no-warnings', '--no-playlist',
        '--socket-timeout', '12', '--retries', '0', '--no-cache-dir',
        '--simulate', '--get-url',
        '-f', 'b[height<=480]/b',
        $url,
    ];
    $result = clip_run_process($cmd, $timeout, null);
    return $result['code'] === 0 && trim($result['stdout']) !== '';
}

/* ======================= التنزيل ======================= */

/**
 * تنزيل فيديو يوتيوب/تيك توك من خلال البروكسي، وتسليم الملف لنفس الـ pipeline.
 * بيرجع ['path'=>..., 'ext'=>..., 'bytes'=>..., 'name'=>..., 'proxy'=>...]
 */
function clip_yt_download(string $url, string $dir, array $config, ?callable $onProgress = null): array
{
    $bin = clip_yt_bin($config);
    if ($bin === null) {
        throw new UserError('أداة تنزيل يوتيوب مش موجودة على السيرفر.', 500);
    }

    // مساحة: ننضف الأول، ولو لسه قليلة مننزّلش خالص
    clip_yt_tmp_sweep($config);
    if (!clip_yt_disk_ok($config)) {
        throw new UserError('السيرفر مش فاضي مكان كفاية دلوقتي. جرب تاني بعد شوية أو ارفع الفيديو.', 503);
    }

    $proxies = clip_proxy_pool_pick($config, (int)$config['proxy_tries']);
    if (!$proxies) {
        // مخزن فاضي أو قديم: نحدّثه مرة واحدة قبل ما نستسلم
        if ($onProgress) {
            $onProgress(0.02);
        }
        clip_proxy_pool_refresh($config);
        $proxies = clip_proxy_pool_pick($config, (int)$config['proxy_tries']);
    }
    if (!$proxies) {
        throw new UserError('مفيش بروكسي شغال دلوقتي، مش قادر أنزّل من يوتيوب. جرب تاني بعد شوية أو ارفع الفيديو.', 503);
    }

    $lastError = '';
    foreach ($proxies as $index => $proxy) {
        if ($onProgress) {
            $onProgress(0.05 + 0.05 * $index);
        }
        try {
            $file = clip_yt_attempt($bin, $url, $dir, $config, $proxy, $onProgress);
            clip_proxy_note($config, $proxy, true);
            $file['proxy'] = $proxy;
            return $file;
        } catch (UserError $e) {
            // رفض واضح (طويل/كبير): مفيش فايدة نجرب بروكسي تاني
            foreach (glob($dir . '/source.*') ?: [] as $junk) {
                @unlink($junk);
            }
            throw $e;
        } catch (\Throwable $e) {
            $lastError = $e->getMessage();
            clip_proxy_note($config, $proxy, false);
            // نمسح أي بقايا محاولة فاشلة
            foreach (glob($dir . '/source.*') ?: [] as $junk) {
                @unlink($junk);
            }
        }
    }

    throw new UserError(
        'يوتيوب مش راضي يديني الفيديو ده دلوقتي. جرب تاني بعد شوية أو ارفع الفيديو.'
        . ($lastError !== '' ? '' : ''),
        502
    );
}

/** محاولة واحدة ببروكسي واحد */
function clip_yt_attempt(string $bin, string $url, string $dir, array $config, string $proxy, ?callable $onProgress): array
{
    $template = $dir . '/source.%(ext)s';
    $cmd = [
        $bin,
        '--proxy', $proxy,
        '--no-playlist',
        '--no-warnings',
        '--newline',
        '--no-cache-dir',
        '--socket-timeout', '20',
        '--retries', '1',
        '--fragment-retries', '1',
        '--merge-output-format', 'mp4',
        '--max-filesize', (string)(int)($config['youtube_max_bytes'] ?? 60 * 1024 * 1024),
        // نرفض الطويل قبل ما ننزّله خالص (توفير للبروكسي البطيء)
        '--match-filter', 'duration <= ' . (int)$config['max_duration_sec'],
        '-f', (string)$config['youtube_format'],
        '-o', $template,
        '--print', 'after_move:filepath',
        '--print-to-file', '%(title)s', $dir . '/source.title',
        $url,
    ];

    $timeout = (int)($config['timeouts']['youtube'] ?? 240);
    $lastPercent = -1.0;
    [$cmd, $tmp] = clip_yt_wrap($config, $cmd);
    try {
        $result = clip_run_process($cmd, $timeout, static function (string $line) use ($onProgress, &$lastPercent): void {
        if ($onProgress && preg_match('/\[download\]\s+(\d+(?:\.\d+)?)%/', $line, $m)) {
            $pct = (float)$m[1] / 100;
            if ($pct - $lastPercent >= 0.01) {
                $lastPercent = $pct;
                $onProgress(0.1 + 0.85 * min(1.0, $pct));
            }
        }
        });
    } finally {
        // مجلد yt-dlp المؤقت بيتمسح مهما حصل
        clip_yt_rmtree($tmp);
    }

    if ($result['code'] !== 0) {
        $tail = trim(mb_substr($result['stderr'] !== '' ? $result['stderr'] : $result['stdout'], -300));
        $all = $result['stderr'] . "\n" . $result['stdout'];

        // رفض بسبب الطول أو الحجم: مش مشكلة بروكسي، فمفيش فايدة نعيد على غيره
        if (stripos($all, 'does not pass filter') !== false) {
            $maxMin = (int)round(((int)$config['max_duration_sec']) / 60);
            throw new UserError('الفيديو ده أطول من الحد (' . $maxMin . ' دقايق). جرب فيديو أقصر.', 413);
        }
        if (stripos($all, 'File is larger than max-filesize') !== false) {
            throw new UserError('الفيديو كبير أوي على السيرفر. جرب فيديو أقصر.', 413);
        }
        throw new \RuntimeException($tail !== '' ? $tail : 'yt-dlp failed');
    }

    // الملف اللي yt-dlp طلعه (ممكن يكون source.mp4 بعد الدمج)
    $files = [];
    foreach (glob($dir . '/source.*') ?: [] as $path) {
        if (substr($path, -5) === '.part' || substr($path, -5) === '.ytdl') {
            continue;
        }
        $files[] = $path;
    }
    if (!$files) {
        throw new \RuntimeException('yt-dlp finished without a file');
    }
    // لو في أكتر من ملف (فيديو وصوت منفصلين) ناخد الأكبر
    usort($files, static fn($a, $b) => filesize($b) <=> filesize($a));
    $path = $files[0];

    clearstatcache(true, $path);
    $bytes = (int)@filesize($path);
    if ($bytes < 1024) {
        throw new \RuntimeException('downloaded file too small');
    }

    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'mp4';

    // اسم الفيديو زي ما هو على يوتيوب (لو عرفناه)
    $title = '';
    $titleFile = $dir . '/source.title';
    if (is_file($titleFile)) {
        $title = trim((string)@file_get_contents($titleFile));
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        @unlink($titleFile);
    }
    if ($title !== '') {
        $title = mb_substr($title, 0, 110);
    }
    $name = 'يوتيوب · ' . ($title !== '' ? $title : basename($path));
    if ($onProgress) {
        $onProgress(1.0);
    }
    return ['path' => $path, 'ext' => $ext, 'bytes' => $bytes, 'name' => $name];
}

/**
 * تشغيل عملية خارجية مع مهلة وقراءة سطر بسطر.
 * بيقتل العملية وأولادها لو عدّت المهلة (yt-dlp بيشغّل ffmpeg).
 */
function clip_run_process(array $cmd, int $timeout, ?callable $onLine): array
{
    $spec = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) {
        throw new \RuntimeException('مش قادر أشغل العملية.');
    }
    $status = proc_get_status($proc);
    $pid = (int)($status['pid'] ?? 0);

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + max(10, $timeout);
    $timedOut = false;

    while (true) {
        $read = [$pipes[1], $pipes[2]];
        $write = null;
        $except = null;
        @stream_select($read, $write, $except, 0, 300000);

        foreach ([1, 2] as $fd) {
            $chunk = (string)fread($pipes[$fd], 8192);
            if ($chunk === '') {
                continue;
            }
            if ($fd === 1) {
                $stdout .= $chunk;
                if ($onLine && strpos($chunk, "\n") !== false) {
                    foreach (explode("\n", $chunk) as $line) {
                        if (trim($line) !== '') {
                            $onLine($line);
                        }
                    }
                }
            } else {
                $stderr .= $chunk;
            }
        }

        $status = proc_get_status($proc);
        if (!$status['running']) {
            break;
        }
        if (microtime(true) > $deadline) {
            $timedOut = true;
            if ($pid > 0 && function_exists('posix_kill')) {
                @posix_kill(-$pid, 15); // بلطف الأول عشان ينضف وراه
            }
            @proc_terminate($proc, 15);
            for ($grace = 0; $grace < 10; $grace++) {
                usleep(50000);
                $check = @proc_get_status($proc);
                if ($check === false || empty($check['running'])) {
                    break;
                }
            }
            if ($pid > 0 && function_exists('posix_kill')) {
                @posix_kill(-$pid, 9);
                @posix_kill($pid, 9);
            }
            @proc_terminate($proc, 9);
            break;
        }
    }

    foreach ($pipes as $pipe) {
        @fclose($pipe);
    }
    $code = proc_close($proc);

    if ($timedOut) {
        return ['code' => -1, 'stdout' => $stdout, 'stderr' => 'timeout after ' . $timeout . 's', 'timed_out' => true];
    }
    return ['code' => (int)$code, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false];
}
