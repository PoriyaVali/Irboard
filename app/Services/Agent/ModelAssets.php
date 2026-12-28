<?php

namespace App\Services\Agent;

use RuntimeException;
use ZipArchive;

/** Fixed CPU builds and GGUF revisions only. No caller-supplied executables or URLs. */
final class ModelAssets
{
    private const ENGINE = 'https://github.com/ggml-org/llama.cpp/releases/download/b7050/llama-b7050-bin-ubuntu-x64.zip';
    private const ENGINE_HASH = '74e60ee220569b25fc598641964872e1a3035ec8b216c5df4ed0dc2fc14e183a';
    public const ENGINE_BYTES = 17013714;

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
        $paths = ["$dir/b7050.zip"];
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
        $zip = "$dir/b7050.zip";
        self::download(self::ENGINE, $zip, self::ENGINE_BYTES, self::ENGINE_HASH, $progress);
        self::unpack($zip, "$dir/b7050");
        $url = "https://huggingface.co/$publisher/Qwen3-$id-GGUF/resolve/$revision/Qwen3-$id-Q4_K_M.gguf";
        self::download($url, "$dir/$id.gguf", $size, $hash, fn ($bytes) => $progress(self::ENGINE_BYTES + $bytes));
    }

    private static function unpack(string $archive, string $bin): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archive) !== true || is_link($bin) || (!is_dir($bin) && !@mkdir($bin, 0700))) {
            throw new RuntimeException('باز کردن بستهٔ llama.cpp ممکن نشد');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = basename($zip->getNameIndex($i));
                if (!preg_match('/^(llama-cli|lib(llama|ggml|ggml-base)\.so\.0|libggml-cpu-[a-z0-9]+\.so|LICENSE[-a-z]*)$/D', $name)) continue;
                $tmp = tempnam($bin, 'part');
                $bytes = $zip->getFromIndex($i);
                if (!$tmp || !$bytes || file_put_contents($tmp, $bytes) !== strlen($bytes)
                    || !chmod($tmp, $name === 'llama-cli' ? 0700 : 0600) || !rename($tmp, "$bin/$name")) {
                    throw new RuntimeException('نصب فایل‌های llama.cpp کامل نشد');
                }
            }
        } finally {
            $zip->close();
        }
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
        $progress($offset);
        try {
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
