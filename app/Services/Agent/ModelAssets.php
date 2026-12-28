<?php

namespace App\Services\Agent;

use RuntimeException;

/** Fixed CPU builds and GGUF revisions only. No caller-supplied executables or URLs. */
final class ModelAssets
{
    // The thin build embeds llama.cpp and Cosmopolitan for x86-64 and ARM64.
    public const RUNTIME = 'llamafile-0.10.7';
    private const ENGINE = 'https://github.com/mozilla-ai/llamafile/releases/download/0.10.7/llamafile-0.10.7-thin';
    private const ENGINE_HASH = 'ee84f603ad131458cb4c9be6c272286660ddff0b5dde09b19c132cd0f95a1e47';
    public const ENGINE_BYTES = 47128540;

    public static function executable(): string
    {
        return self::dir() . '/' . self::RUNTIME . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    }

    // Model size, minimum total and available MiB, publisher, revision, SHA-256.
    public const MODELS = [
        '0.6B' => [396705472, 1750, 1152, 'unsloth', '50968a4468ef4233ed78cd7c3de230dd1d61a56b', 'ac2d97712095a558e31573f62f466a3f9d93990898b0ec79d7c974c1780d524a'],
        '1.7B' => [1107409472, 3500, 2048, 'unsloth', 'd7f544eead698dbd1f15126ef60b45a1e1933222', 'b139949c5bd74937ad8ed8c8cf3d9ffb1e99c866c823204dc42c0d91fa181897'],
        '4B' => [2497280256, 7000, 3840, 'Qwen', 'bc640142c66e1fdd12af0bd68f40445458f3869b', '7485fe6f11af29433bc51cab58009521f205840f5b4ae3a32fa7f92e8534fdf5'],
        '8B' => [5027783488, 14000, 7168, 'Qwen', '7c41481f57cb95916b40956ab2f0b139b296d974', 'd98cdcbd03e17ce47681435b5150e34c1417f50b5c0019dd560e4882c5745785'],
    ];

    public static function dir(): string
    {
        return config('agent.model_dir') ?: storage_path('agent-models');
    }

    public static function prepare(): void
    {
        $dir = self::dir();
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700)) || !is_writable($dir)) {
            throw new RuntimeException('پوشهٔ خصوصی مدل در storage قابل نوشتن نیست');
        }
        @chmod($dir, 0700);
    }

    public static function remove(): void
    {
        $dir = self::dir();
        $paths = [self::executable(), "$dir/.ape-1.10", "$dir/b7050.zip"];
        foreach (array_keys(self::MODELS) as $id) $paths[] = "$dir/$id.gguf";
        foreach ($paths as $path) {
            foreach ([$path, "$path.part"] as $file) {
                if (is_file($file) && !@unlink($file)) throw new RuntimeException('حذف فایل مدل ممکن نشد');
            }
        }
        $bin = "$dir/b7050";
        if (is_dir($bin) && !is_link($bin)) {
            foreach (glob("$bin/*") ?: [] as $file) @unlink($file);
            if (!@rmdir($bin)) throw new RuntimeException('حذف موتور مدل ممکن نشد');
        }
    }

    public static function install(string $id, callable $progress): void
    {
        $dir = self::dir();
        [$size, , , $publisher, $revision, $hash] = self::MODELS[$id];
        $engine = self::executable();
        self::download(self::ENGINE, $engine, self::ENGINE_BYTES, self::ENGINE_HASH, $progress);
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($engine, 0700)) {
            throw new RuntimeException('اجازهٔ اجرای موتور مدل در storage داده نشد');
        }
        ModelChoice::checkEngine();
        $url = "https://huggingface.co/$publisher/Qwen3-$id-GGUF/resolve/$revision/Qwen3-$id-Q4_K_M.gguf";
        self::download($url, "$dir/$id.gguf", $size, $hash, fn ($bytes) => $progress(self::ENGINE_BYTES + $bytes));
    }

    /** Resume only at an acknowledged range. A server ignoring Range starts a fresh file. */
    private static function download(string $url, string $dest, int $size, string $hash, callable $progress): void
    {
        $part = "$dest.part";
        if (is_link($part) || is_link($dest)) throw new RuntimeException('مسیر ذخیرهٔ مدل معتبر نیست');
        if (is_file($dest)) {
            if (filesize($dest) === $size && hash_file('sha256', $dest) === $hash) {
                $progress($size);
                return;
            }
            unlink($dest);
        }
        $out = fopen($part, 'c+b');
        if (!$out) throw new RuntimeException('فایل دانلود قابل نوشتن نیست');
        $offset = fstat($out)['size'];
        if ($offset > $size) {
            ftruncate($out, 0);
            $offset = 0;
        }
        try {
            $progress($offset);
            if ($offset < $size) {
                $ch = curl_init($url);
                $started = false;
                $status = $range = 0;
                $last = time();
                curl_setopt_array($ch, [
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6, CURLOPT_FAILONERROR => true,
                    CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 3600, CURLOPT_LOW_SPEED_TIME => 60,
                    CURLOPT_LOW_SPEED_LIMIT => 1024, CURLOPT_USERAGENT => 'Irboard-Agent/1.0',
                    CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$status, &$range) {
                        if (preg_match('~^HTTP/\S+ (\d+)~', $line, $m)) {
                            $status = (int)$m[1];
                            $range = -1;
                        }
                        if (preg_match('/^Content-Range: bytes (\d+)-/i', $line, $m)) $range = (int)$m[1];
                        return strlen($line);
                    },
                    CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use ($out, $offset, $size, &$started, &$status, &$range, &$last, $progress) {
                        if ($status >= 300 && $status < 400) return strlen($chunk);
                        if (!$started) {
                            if ($status === 200) {
                                if (!ftruncate($out, 0) || !rewind($out)) return 0;
                            } elseif ($status !== 206 || $range !== $offset || fseek($out, $offset) !== 0) return 0;
                            $started = true;
                        }
                        if (ftell($out) + strlen($chunk) > $size) return 0;
                        if (time() - $last >= 2) {
                            $progress(ftell($out));
                            $last = time();
                        }
                        return fwrite($out, $chunk);
                    },
                ]);
                if ($offset) curl_setopt($ch, CURLOPT_RANGE, "$offset-");
                if (!curl_exec($ch) || !$started || ftell($out) !== $size) {
                    throw new RuntimeException('دانلود کامل نشد. اتصال به GitHub و Hugging Face و فضای دیسک را بررسی و دوباره تلاش کنید (HTTP ' . $status . '، cURL ' . curl_errno($ch) . ')');
                }
            }
        } finally {
            fclose($out);
        }
        $progress($size);
        if (hash_file('sha256', $part) !== $hash) {
            @unlink($part);
            throw new RuntimeException('هش SHA-256 فایل دانلودشده مطابقت ندارد. فایل رد شد');
        }
        if (!rename($part, $dest)) throw new RuntimeException('ذخیرهٔ فایل تأییدشده ممکن نشد');
    }
}
