<?php
declare(strict_types=1);

namespace Clip;

/**
 * طابور المهام على الملفات: من غير قاعدة بيانات، ومن غير إعدادات إضافية.
 *
 * job.json لكل مهمة + علامة في queue/ بتتحرك بـ rename (عملية ذرية على نفس القرص)
 * عشان عاملين ما ياخدوش نفس المهمة.
 */
class Jobs
{
    private string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
        foreach (['', '/queue', '/running'] as $sub) {
            $path = $this->root . $sub;
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }
        }
    }

    public static function validId(string $id): bool
    {
        return (bool)preg_match('/^[a-f0-9]{32}$/', $id);
    }

    public function dir(string $id): string
    {
        return $this->root . '/' . $id;
    }

    public function create(array $meta = []): array
    {
        $id  = bin2hex(random_bytes(16));
        $dir = $this->dir($id);
        if (!is_dir($dir . '/files')) {
            @mkdir($dir . '/files', 0775, true);
        }
        $now = time();
        $job = array_merge([
            'id'        => $id,
            'created'   => $now,
            'updated'   => $now,
            'status'    => 'queued',
            'stage'     => 'queued',
            'progress'  => 0,
            'message'   => 'في الطابور',
            'error'     => '',
            'candidate' => 0,
            'start_override' => null,
            'source'    => null,
            'window'    => null,
            'outputs'   => [],
            'log'       => [],
        ], $meta);
        $this->write($id, $job);
        return $job;
    }

    public function get(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $file = $this->dir($id) . '/job.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $job = json_decode($raw, true);
        return is_array($job) ? $job : null;
    }

    /** تعديل ذري: قراءة + دمج + كتابة لملف مؤقت + rename، تحت قفل */
    public function update(string $id, array $patch): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $dir = $this->dir($id);
        if (!is_dir($dir)) {
            return null;
        }
        $lockFile = $dir . '/job.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock) {
            @flock($lock, LOCK_EX);
        }
        $job = $this->get($id);
        if ($job === null) {
            if ($lock) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
            return null;
        }
        foreach ($patch as $k => $v) {
            $job[$k] = $v;
        }
        $job['updated'] = time();
        $this->write($id, $job);
        if ($lock) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
        return $job;
    }

    public function log(string $id, string $stage, string $message): void
    {
        $job = $this->get($id);
        if ($job === null) {
            return;
        }
        $log = is_array($job['log'] ?? null) ? $job['log'] : [];
        $log[] = ['t' => time(), 's' => $stage, 'm' => $message];
        if (count($log) > 40) {
            $log = array_slice($log, -40);
        }
        $this->update($id, ['log' => $log]);
    }

    private function write(string $id, array $job): void
    {
        $file = $this->dir($id) . '/job.json';
        $tmp  = $file . '.' . getmypid() . '.tmp';
        $json = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return;
        }
        if (@file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $file);
        }
    }

    /** إضافة المهمة للطابور. الاسم بيبدأ بالوقت عشان الترتيب يبقى FIFO */
    public function enqueue(string $id): void
    {
        $job = $this->get($id);
        if ($job === null) {
            return;
        }
        $stamp = sprintf('%013d', (int)($job['created'] ?? time())) . '.' . $id;
        @touch($this->root . '/queue/' . $stamp);
    }

    /** خد المهمة الأقدم. rename ذري: عامل واحد بس بينجح */
    public function claimNext(): ?string
    {
        $files = @scandir($this->root . '/queue');
        if (!$files) {
            return null;
        }
        sort($files, SORT_STRING);
        foreach ($files as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $parts = explode('.', $name);
            $id = end($parts);
            if (!self::validId($id)) {
                @unlink($this->root . '/queue/' . $name);
                continue;
            }
            $from = $this->root . '/queue/' . $name;
            $to   = $this->root . '/running/' . $id;
            if (@rename($from, $to)) {
                return $id;
            }
        }
        return null;
    }

    public function release(string $id): void
    {
        @unlink($this->root . '/running/' . $id);
    }

    public function queuedCount(): int
    {
        $files = @scandir($this->root . '/queue');
        if (!$files) {
            return 0;
        }
        return max(0, count($files) - 2);
    }

    public function runningCount(): int
    {
        $files = @scandir($this->root . '/running');
        if (!$files) {
            return 0;
        }
        return max(0, count($files) - 2);
    }

    /**
     * مسح القديم: الفيديو الأصلي بعد sourceSeconds، والمهمة كلها بعد keepSeconds.
     */
    public function purge(int $keepSeconds, ?int $sourceSeconds = null): int
    {
        $removed = 0;
        $now = time();
        $dirs = @scandir($this->root);
        if (!$dirs) {
            return 0;
        }
        foreach ($dirs as $name) {
            if ($name === '.' || $name === '..' || !self::validId($name)) {
                continue;
            }
            $dir = $this->root . '/' . $name;
            if (!is_dir($dir)) {
                continue;
            }
            $job = $this->get($name);
            $updated = (int)($job['updated'] ?? 0);
            if ($updated <= 0) {
                $updated = (int)@filemtime($dir);
            }
            if ($updated <= 0) {
                $updated = $now;
            }
            $age = $now - $updated;
            $stuck = ($job['status'] ?? '') === 'running' && $age > 3600;
            if ($age > $keepSeconds || $stuck) {
                $this->removeDir($dir);
                @unlink($this->root . '/running/' . $name);
                $removed++;
                continue;
            }
            // الفيديو الأصلي بيتشال قبل المخرجات
            if ($sourceSeconds !== null && $age > $sourceSeconds) {
                foreach (glob($dir . '/source.*') ?: [] as $source) {
                    @unlink($source);
                }
            }
        }
        // علامات طابور بلا مهمة
        foreach (@scandir($this->root . '/queue') ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $parts = explode('.', $name);
            $id = end($parts);
            if (!self::validId($id) || !is_dir($this->root . '/' . $id)) {
                @unlink($this->root . '/queue/' . $name);
            }
        }
        return $removed;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
