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
            $prompt = self::prompt($task, $query, $labels);
            $key = 'agent.model.' . hash('sha256', $id . $prompt);
            $answer = Cache::get($key);
            if ($answer === null) {
                if (self::$remaining < 1 || self::$deadline - microtime(true) < 2) return null;
                $lock = @fopen(ModelAssets::dir() . '/worker.lock', 'r');
                if (!$lock || !flock($lock, LOCK_EX | LOCK_NB) || LocalModel::active() !== $id) return null;
                self::$remaining--;
                try {
                    $answer = self::run($id, $prompt, count($labels), min(20, self::$deadline - microtime(true)));
                } catch (Throwable $e) {
                    Agent::keep('model_last_use', json_encode(['time' => time(), 'ok' => false]));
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

    private static function prompt(string $task, string $query, array $labels): string
    {
        $clean = static fn ($value, $limit) => mb_substr(trim(preg_replace('/[<>\x00-\x1f]+/u', ' ', $value) ?? ''), 0, $limit);
        $data = 'Query: ' . $clean($query, 160);
        foreach ($labels as $i => $name) $data .= "\n" . chr(65 + $i) . ': ' . $clean($name, 80);
        return "<|im_start|>system\n$task. Choose the best match to the query. Answer with the letter only.<|im_end|>\n"
            . "<|im_start|>user\n$data\n/no_think<|im_end|>\n<|im_start|>assistant\n<think>\n\n</think>\n\n";
    }

    public static function probe(string $id): void
    {
        self::run($id, self::prompt('Match the app', 'Telegram', ['WhatsApp', 'Telegram']), 2, 60);
    }

    /** One noninteractive process, no listening socket, no inherited application secrets. */
    private static function run(string $id, string $prompt, int $count, float $timeout): int
    {
        $resources = LocalModel::resources();
        if (!LocalModel::canExecute() || !LocalModel::fits($id, $resources)) throw new RuntimeException('رم آزاد یا مجوز اجرای مدل کافی نیست');
        $dir = ModelAssets::dir();
        $bin = "$dir/b7050";
        $model = "$dir/$id.gguf";
        if (!is_executable("$bin/llama-cli") || is_link($model) || @filesize($model) !== ModelAssets::MODELS[$id][0]) {
            throw new RuntimeException('فایل‌های مدل یا مجوز اجرا را بررسی کنید');
        }
        $threads = (string)$resources['threads'];
        $cmd = ["$bin/llama-cli", '-m', $model, '-f', '/dev/stdin', '--no-display-prompt', '--no-conversation',
            '--no-escape', '--no-warmup', '--no-repack', '-ngl', '0', '-c', '1024', '-b', '128', '-t', $threads, '-tb', $threads,
            '--temp', '0', '-n', '1', '--grammar', 'root ::= [0A-' . chr(64 + $count) . ']'];
        $pipes = [];
        $input = tmpfile();
        if (!$input) throw new RuntimeException('فایل موقت ساخته نشد');
        fwrite($input, $prompt);
        rewind($input);
        $proc = proc_open($cmd, [$input, ['pipe', 'w'], ['file', '/dev/null', 'a']], $pipes, $bin,
            ['LD_LIBRARY_PATH' => $bin, 'OMP_NUM_THREADS' => $threads, 'LANG' => 'C.UTF-8']);
        fclose($input);
        if (!$proc) throw new RuntimeException('فرایند مدل شروع نشد');
        $until = microtime(true) + $timeout;
        try {
            do {
                $status = proc_get_status($proc);
                if (!$status['running']) break;
                if (microtime(true) >= $until) {
                    proc_terminate($proc, 9);
                    throw new RuntimeException('زمان اجرای مدل به پایان رسید. مدل کوچک‌تری انتخاب کنید');
                }
                usleep(50000);
            } while (true);
            $answer = trim(stream_get_contents($pipes[1], 32));
            if ($status['exitcode'] !== 0 || !preg_match('/^[0A-I]$/D', $answer) || ord($answer) > 64 + $count) {
                throw new RuntimeException('آزمون llama.cpp ناموفق بود. سازگاری لینوکس، libcurl، libgomp و دسترسی اجرا را بررسی کنید');
            }
            return $answer === '0' ? 0 : ord($answer) - 64;
        } finally {
            fclose($pipes[1]);
            proc_close($proc);
        }
    }
}
