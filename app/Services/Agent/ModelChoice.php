<?php

namespace App\Services\Agent;

use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** An optional local tie-breaker. The only possible output is an index into existing choices. */
final class ModelChoice
{
    private static int $remaining = 0;
    private static float $deadline = 0;

    public static function begin(float $deadline): void
    {
        self::$deadline = $deadline;
        self::$remaining = 3;
    }

    /** Keep eligibility filters, source scores and all publication checks outside the model. */
    public static function rank(string $kind, string $wanted, array $pages): array
    {
        $names = [];
        foreach (array_slice($pages, 0, 4) as $page) {
            if ($pages[0]['score'] - $page['score'] > 0.10) break;
            $names[] = $page['name'];
        }
        if (count(array_unique($names)) < 2) return $pages;
        $task = $kind === Agent::MUSIC ? 'Match the requested artist, song and recording version'
            : 'Match the requested app and edition, prefer an official download over a tutorial';
        $at = self::choose($task, $wanted, $names);
        if ($at !== null && $at > 0) array_unshift($pages, array_splice($pages, $at, 1)[0]);
        return $pages;
    }

    /** Choose among similarly ranked sentences already cleaned by AgentBrain. */
    public static function description(string $name, array $sentences): array
    {
        if ($name === '' || count($sentences) < 2) return $sentences;
        $top = reset($sentences)['score'];
        $close = [];
        foreach (array_slice($sentences, 0, 3) as $sentence) {
            if ($sentence['score'] < max(20, $top - 4)) break;
            $close[] = $sentence['text'];
        }
        if (count($close) < 2) return $sentences;
        $at = self::choose('Select the clearest app description, prefer Persian, avoid advertising', $name, $close);
        if ($at !== null && $at > 0) array_unshift($sentences, array_splice($sentences, $at, 1)[0]);
        return $sentences;
    }

    public static function section(array $sections, string $description): array
    {
        if (!$sections || count($sections) > 9 || trim($description) === '') return [];
        $at = self::choose('Select the music genre or mood only if clearly supported', $description, array_values($sections));
        return $at === null ? [] : [array_keys($sections)[$at]];
    }

    private static function choose(string $task, string $query, array $labels): ?int
    {
        if (self::$deadline <= microtime(true) || !LocalModel::canExecute()) return null;
        $lock = null;
        try {
            $id = LocalModel::active();
            if (!$id || !AgentBrain::enabled()) return null;
            $portable = LocalModel::portable();
            $prompt = self::prompt($task, $query, $labels, $portable);
            $key = 'agent.model.' . hash('sha256', $id . $prompt);
            $answer = Cache::get($key);
            if ($answer === null) {
                if (self::$remaining < 1 || self::$deadline - microtime(true) < 2) return null;
                $lock = @fopen(ModelAssets::dir() . '/worker.lock', 'r');
                if (!$lock || !flock($lock, LOCK_EX | LOCK_NB) || LocalModel::active() !== $id || LocalModel::portable() !== $portable) return null;
                self::$remaining--;
                try {
                    $answer = self::run($id, $prompt, count($labels), min(20, self::$deadline - microtime(true)), $portable);
                } catch (Throwable $e) {
                    Agent::keep('model_last_use', json_encode(['time' => time(), 'ok' => false, 'reason' => $e instanceof RuntimeException ? $e->getMessage() : 'اجرای مدل ناموفق بود']));
                    throw $e;
                }
                Agent::keep('model_last_use', json_encode(['time' => time(), 'ok' => true]));
                Cache::put($key, $answer, 86400);
            }
            return is_int($answer) && $answer > 0 && $answer <= count($labels) ? $answer - 1 : null;
        } catch (Throwable $e) {
            self::$remaining = 0;
            return null;
        } finally {
            if (is_resource($lock)) fclose($lock);
        }
    }

    private static function prompt(string $task, string $query, array $labels, bool $portable): string
    {
        $clean = static fn ($value, $limit) => mb_substr(trim(preg_replace('/[<>\x00-\x1f]+/u', ' ', $value) ?? ''), 0, $limit);
        $data = 'Query: ' . $clean($query, 160);
        foreach ($labels as $i => $name) $data .= "\n" . chr(65 + $i) . ': ' . $clean($name, 80);
        // llamafile formats chat messages. The legacy CLI expects raw ChatML.
        if ($portable) return "$task. Choose the best match to the query. Answer with the letter only.\n$data";
        return "<|im_start|>system\n$task. Choose the best match to the query. Answer with the letter only.<|im_end|>\n"
            . "<|im_start|>user\n$data\n/no_think<|im_end|>\n<|im_start|>assistant\n<think>\n\n</think>\n\n";
    }

    /** Verify the runtime before spending bandwidth on weights. */
    public static function checkEngine(): void
    {
        $version = self::execute([ModelAssets::executable(), '--version'], 15, true);
        if (strpos($version, 'llamafile v0.10.7') === false) {
            throw new RuntimeException('نسخهٔ موتور محلی قابل تشخیص نیست. دسترسی اجرا و سازگاری CPU را بررسی کنید');
        }
    }

    public static function probe(string $id): void
    {
        self::run($id, self::prompt('Match the app', 'Telegram', ['WhatsApp', 'Telegram'], true), 2, 60, true);
    }

    private static function run(string $id, string $prompt, int $count, float $timeout, bool $portable): int
    {
        $resources = LocalModel::resources();
        if (!LocalModel::fits($id, $resources)) throw new RuntimeException(LocalModel::memoryNotice($id, $resources));
        $dir = ModelAssets::dir();
        $model = "$dir/$id.gguf";
        if (is_link($model) || @filesize($model) !== ModelAssets::MODELS[$id][0]) {
            throw new RuntimeException('فایل مدل موجود نیست یا اندازهٔ آن نادرست است. دوباره بررسی و فعال‌سازی را بزنید');
        }
        // Keep working b7050 installs usable until the next install or repair.
        $engine = $portable ? [ModelAssets::executable(), '--cli', '--gpu', 'disable', '--nologo', '--nothink']
            : ["$dir/b7050/llama-cli", '--no-display-prompt', '--no-conversation', '-ngl', '0'];
        $threads = (string)$resources['threads'];
        $input = @tempnam($dir, 'prompt-');
        if (!$input || realpath(dirname($input)) !== realpath($dir)) {
            if ($input) @unlink($input);
            throw new RuntimeException('پوشهٔ خصوصی مدل برای نوشتن ورودی قابل استفاده نیست');
        }
        try {
            if (file_put_contents($input, $prompt) !== strlen($prompt)) throw new RuntimeException('نوشتن ورودی مدل ممکن نشد');
            $cmd = array_merge($engine, ['-m', $model, '-f', $input, '--no-escape', '--no-warmup', '--no-repack',
                '-c', '1024', '-b', '128', '-t', $threads, '-tb', $threads, '--temp', '0', '-n', '1',
                '--grammar', 'root ::= [0A-' . chr(64 + $count) . ']']);
            $answer = self::execute($cmd, $timeout, $portable, $threads);
        } finally {
            @unlink($input);
        }
        if (!preg_match('/^[0A-I]$/D', $answer) || ord($answer) > 64 + $count) {
            throw new RuntimeException('موتور اجرا شد اما پاسخ معتبر نداد. بررسی و فعال‌سازی را تکرار کنید');
        }
        return $answer === '0' ? 0 : ord($answer) - 64;
    }

    /** File streams avoid blocked stderr pipes. Never expose raw logs or prompt data in the panel. */
    private static function execute(array $cmd, float $timeout, bool $portable, string $threads = '1'): string
    {
        if (!LocalModel::canExecute()) throw new RuntimeException('اجازهٔ اجرای فرایند مدل در PHP CLI وجود ندارد');
        if (is_link($cmd[0]) || !is_executable($cmd[0])) {
            throw new RuntimeException('فایل موتور قابل اجرا نیست. مجوز اجرا و گزینهٔ noexec روی پارتیشن storage را بررسی کنید');
        }
        $dir = ModelAssets::dir();
        $windows = PHP_OS_FAMILY === 'Windows';
        $env = ['HOME' => $dir, 'TMPDIR' => $dir, 'OMP_NUM_THREADS' => $threads, 'LANG' => 'C.UTF-8'];
        if ($windows) {
            $env += ['SystemRoot' => getenv('SystemRoot'), 'USERPROFILE' => $dir, 'TEMP' => $dir, 'TMP' => $dir];
        } else {
            $env['PATH'] = '/usr/bin:/bin:/usr/sbin:/sbin';
            // APE provides its own POSIX launcher. musl execvp does not handle ENOEXEC.
            if ($portable) array_unshift($cmd, '/bin/sh');
            if (!$portable) $env['LD_LIBRARY_PATH'] = "$dir/b7050";
        }
        $out = tmpfile();
        $err = tmpfile();
        if (!$out || !$err) throw new RuntimeException('ساخت فایل موقت برای آزمون موتور ممکن نشد');
        $proc = null;
        try {
            $proc = @proc_open($cmd, [['file', $windows ? 'NUL' : '/dev/null', 'r'], $out, $err], $pipes,
                $portable ? $dir : "$dir/b7050", $env, ['bypass_shell' => true]);
            if (!$proc) throw new RuntimeException('فرایند مدل شروع نشد. مجوز اجرا در storage را بررسی کنید');
            $until = microtime(true) + $timeout;
            while (($status = proc_get_status($proc))['running']) {
                if (microtime(true) >= $until) {
                    proc_terminate($proc, 9);
                    throw new RuntimeException('زمان اجرای مدل به پایان رسید. مدل کوچک‌تری انتخاب کنید');
                }
                usleep(50000);
            }
            if ($status['exitcode'] !== 0 || !empty($status['signaled'])) {
                rewind($err);
                throw new RuntimeException(self::diagnosis($status['exitcode'], (int)($status['termsig'] ?? 0), (string)fread($err, 8192)));
            }
            rewind($out);
            return trim((string)fread($out, 128));
        } finally {
            if (is_resource($proc)) proc_close($proc);
            fclose($out);
            fclose($err);
        }
    }

    public static function diagnosis(int $exit, int $signal, string $log): string
    {
        $code = $signal > 0 ? "signal $signal" : "exit $exit";
        if ($signal === 4 || preg_match('/illegal instruction|requires .*AVX|unsupported CPU/i', $log)) {
            $reason = 'پردازندهٔ مجازی با موتور مدل سازگار نیست. دسترسی به AVX را در تنظیمات VPS بررسی کنید';
        } elseif ($signal === 9 || preg_match('/out of memory|failed to allocate|cannot allocate memory/i', $log)) {
            $reason = 'فرایند متوقف شد. رم آزاد و محدودیت حافظهٔ VPS را بررسی کنید';
        } elseif ($exit === 126 || preg_match('/permission denied|operation not permitted/i', $log)) {
            $reason = 'اجرای موتور مجاز نیست. مجوز پوشهٔ مدل و noexec را بررسی کنید';
        } elseif (preg_match('/(GLIBC(?:XX)?_[0-9.]+|lib[\w.+-]+\.so(?:\.\d+)*)/i', $log, $match)) {
            $reason = 'کتابخانهٔ ' . $match[1] . ' در دسترس یا سازگار نیست. برای نصب موتور قابل‌حمل دوباره فعال‌سازی را بزنید';
        } elseif (preg_match('/(gzip|dd|chmod|mv|uname): (?:command )?not found/i', $log, $match)) {
            $reason = 'ابزار ' . $match[1] . ' برای راه‌اندازی موتور محلی نصب نیست';
        } elseif (preg_match('/failed to load model|error loading model|invalid model/i', $log)) {
            $reason = 'بارگذاری فایل مدل شکست خورد. بررسی و فعال‌سازی را تکرار کنید';
        } else {
            $reason = 'اجرای موتور مدل ناموفق بود. معماری پردازنده و مجوز اجرای فایل‌ها در storage را بررسی کنید';
        }
        return "$reason ($code)";
    }
}
