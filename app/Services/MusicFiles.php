<?php

namespace App\Services;

/**
 * The files of the app's music page: songs in public/music/t, pictures in
 * public/music/c, and songs still arriving in storage/app/music-uploads.
 *
 * The web server hands songs and pictures out by itself, with ranges, so a
 * listener costs no PHP worker. A file is named after its own content: the
 * address of a song never changes meaning, the app and the server in Iran may
 * keep a copy for good, and the copy can be checked. The names are long and
 * reach only signed-in accounts.
 */
final class MusicFiles
{
    public const SONGS = 't';
    public const PICTURES = 'c';

    /** Side of a picture on the player page, and of the one in lists. */
    private const LARGE = 800;
    private const SMALL = 320;

    /** What a picture may measure and weigh before it is made smaller here. */
    private const MAX_SIDE = 5000;
    private const MAX_PICTURE = 12 * 1024 * 1024;

    /** Kept free on the disk, which the database and the logs share. */
    public const KEEP_FREE = 1024 * 1024 * 1024;

    public static function root(): string
    {
        return rtrim((string)config('music.dir', public_path('music')), '/');
    }

    public static function incoming(): string
    {
        return rtrim((string)config('music.incoming', storage_path('app/music-uploads')), '/');
    }

    /** [dir], made if need be; the error names it, because the cure is its owner. */
    public static function ready(string $dir): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            abort(500, 'پوشهٔ ' . self::shown($dir) . ' ساخته نشد؛ دسترسی نوشتن به وب‌سرور بدهید');
        }
        if (!is_writable($dir)) abort(500, 'در پوشهٔ ' . self::shown($dir) . ' نمی‌توان نوشت؛ دسترسی نوشتن به وب‌سرور بدهید');
        return $dir;
    }

    private static function shown(string $dir): string
    {
        $base = base_path() . '/';
        return strncmp($dir, $base, strlen($base)) === 0 ? substr($dir, strlen($base)) : $dir;
    }

    /** Bytes that may still be written, or null when the disk does not say. */
    public static function room(): ?int
    {
        $dir = self::root();
        while (!is_dir($dir) && dirname($dir) !== $dir) $dir = dirname($dir);
        $free = @disk_free_space($dir);
        return $free === false ? null : max(0, (int)$free - self::KEEP_FREE);
    }

    /** What the songs and pictures take on the disk. */
    public static function used(): int
    {
        $total = 0;
        foreach ([self::SONGS, self::PICTURES] as $kind) {
            foreach (glob(self::root() . "/$kind/*") ?: [] as $file) $total += (int)@filesize($file);
        }
        return $total;
    }

    public static function songName(string $hash, string $format): string
    {
        return self::SONGS . "/$hash.$format";
    }

    /** The picture of list size that belongs to [name]. */
    public static function small(string $name): string
    {
        return preg_replace('/\.jpg$/', '-s.jpg', $name);
    }

    /** Puts the finished upload [from] where songs are served; returns its name. */
    public static function keepSong(string $from, string $hash, string $format): string
    {
        $name = self::songName($hash, $format);
        self::ready(self::root() . '/' . self::SONGS);
        $to = self::root() . '/' . $name;
        // storage/ and public/ can be on two disks: then this is a copy, so it
        // gets its final name only once it is whole.
        if (!@rename($from, "$to.part") || !@rename("$to.part", $to)) {
            @unlink("$to.part");
            abort(500, 'ذخیرهٔ آهنگ ممکن نشد');
        }
        @chmod($to, 0644);
        return $name;
    }

    /** Where external online-streaming audio URLs (no local MP3/M4A stored on disk) are kept. */
    public static function streamsFile(): string
    {
        $configured = (string)config('music.streams', '');
        return $configured !== '' ? $configured : dirname(self::incoming()) . '/music-streams.json';
    }

    /** @var array{file: string, mtime: int, size: int, map: array<string, string>}|null */
    private static ?array $streamsCache = null;

    /** All external stream URLs keyed by 64-char hex song hash. */
    public static function allStreams(): array
    {
        $file = self::streamsFile();
        if (!is_file($file)) {
            self::$streamsCache = null;
            return [];
        }
        clearstatcache(true, $file);
        $mtime = (int)@filemtime($file);
        $size = (int)@filesize($file);
        if (self::$streamsCache !== null
            && self::$streamsCache['file'] === $file
            && self::$streamsCache['mtime'] === $mtime
            && self::$streamsCache['size'] === $size) {
            return self::$streamsCache['map'];
        }
        $decoded = json_decode((string)@file_get_contents($file), true);
        $map = [];
        if (is_array($decoded)) {
            foreach ($decoded as $hash => $url) {
                if (is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) && is_string($url) && preg_match('#^https?://\S+$#i', $url)) {
                    $map[$hash] = $url;
                }
            }
        }
        self::$streamsCache = ['file' => $file, 'mtime' => $mtime, 'size' => $size, 'map' => $map];
        return $map;
    }

    /** External streaming URL for [hash], or null for locally hosted files. */
    public static function streamUrl(string $hash): ?string
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) return null;
        return self::allStreams()[$hash] ?? null;
    }

    /** Registers or updates an external streaming URL for [hash] atomically (zero audio bytes on disk). */
    public static function keepStream(string $hash, string $url): void
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $hash) || !preg_match('#^https?://\S+$#i', $url)) {
            abort(422, 'نشانی پخش آنلاین معتبر نیست');
        }
        self::mutateStreams(function (array $map) use ($hash, $url): array {
            $map[$hash] = $url;
            return $map;
        });
    }

    /** Removes [hash] from the external streaming registry. */
    public static function dropStream(string $hash): void
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) return;
        if (self::streamUrl($hash) === null) return;
        self::mutateStreams(function (array $map) use ($hash): array {
            unset($map[$hash]);
            return $map;
        });
    }

    private static function mutateStreams(callable $edit): void
    {
        $file = self::streamsFile();
        $dir = dirname($file);
        self::ready($dir);
        $lock = @fopen("$dir/.music-streams.lock", 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            self::$streamsCache = null;
            $map = $edit(self::allStreams());
            $json = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $part = "$file.part";
            if (@file_put_contents($part, $json) !== strlen($json) || !@rename($part, $file)) {
                @unlink($part);
                if (@file_put_contents($file, $json, LOCK_EX) !== strlen($json)) {
                    abort(500, 'ذخیرهٔ لینک پخش آنلاین ممکن نشد');
                }
            }
            @chmod($file, 0644);
            self::$streamsCache = null;
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public static function delete(?string $name): void
    {
        if ($name === null || !preg_match('#^[' . self::SONGS . self::PICTURES . ']/[0-9a-f]{24,64}\.(?:mp3|m4a|jpg)$#', $name)) return;
        if (preg_match('#^' . self::SONGS . '/([0-9a-f]{64})\.(?:mp3|m4a)$#', $name, $m)) {
            self::dropStream($m[1]);
        }
        @unlink(self::root() . '/' . $name);
        if (str_starts_with($name, self::PICTURES . '/')) @unlink(self::root() . '/' . self::small($name));
    }

    /**
     * A picture sent by an admin (base64, with or without a data: prefix) or
     * found in a song, cut square and stored in two sizes.
     *
     * @return array{name: string, color: string}
     */
    public static function keepPicture(string $bytes, bool $strict = true): ?array
    {
        $refuse = function (string $why) use ($strict) {
            // A strange picture inside a song is no reason to refuse the song.
            if ($strict) abort(422, $why);
            return null;
        };
        if ($bytes === '' || strlen($bytes) > self::MAX_PICTURE) return $refuse('حجم تصویر بیش از حد مجاز است');
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return $refuse('فقط تصویر JPG، PNG یا WebP پذیرفته می‌شود');
        [$width, $height] = $info;
        if ($width < 16 || $height < 16 || $width > self::MAX_SIDE || $height > self::MAX_SIDE) return $refuse('ابعاد تصویر باید بین ۱۶ تا ۵۰۰۰ پیکسل باشد');
        if (!function_exists('imagecreatefromstring')) abort(500, 'افزونهٔ GD در PHP فعال نیست؛ برای تصویرها لازم است');
        self::memoryFor($width * $height);
        $image = @imagecreatefromstring($bytes);
        if (!$image) return $refuse('تصویر خوانا نیست');

        $side = min($width, $height);
        $large = self::square($image, $width, $height, $side, min(self::LARGE, $side));
        $small = self::square($image, $width, $height, $side, min(self::SMALL, $side));
        imagedestroy($image);
        $color = self::color($small);
        $jpeg = self::jpeg($large, 85);
        $jpegSmall = self::jpeg($small, 82);
        imagedestroy($large);
        imagedestroy($small);

        $dir = self::ready(self::root() . '/' . self::PICTURES);
        $name = self::PICTURES . '/' . substr(hash('sha256', $jpeg), 0, 40) . '.jpg';
        foreach ([$name => $jpeg, self::small($name) => $jpegSmall] as $file => $data) {
            $to = $dir . '/' . basename($file);
            if (is_file($to) && filesize($to) === strlen($data)) continue;
            if (file_put_contents("$to.part", $data, LOCK_EX) !== strlen($data) || !@rename("$to.part", $to)) {
                @unlink("$to.part");
                abort(500, 'ذخیرهٔ تصویر ممکن نشد');
            }
            @chmod($to, 0644);
        }
        return ['name' => $name, 'color' => $color];
    }

    /** The picture an admin sent as text, or null for an empty one. */
    public static function decode($data): ?string
    {
        if (!is_string($data) || trim($data) === '') return null;
        if (preg_match('/^data:image\/[a-z0-9.+-]+;base64,/i', $data, $m)) $data = substr($data, strlen($m[0]));
        if (strlen($data) > (int)ceil(self::MAX_PICTURE / 3) * 4 + 1024) abort(422, 'حجم تصویر بیش از حد مجاز است');
        $bytes = base64_decode(preg_replace('/\s+/', '', $data), true);
        if ($bytes === false || $bytes === '') abort(422, 'تصویر خوانا نیست');
        return $bytes;
    }

    /** The middle of the picture as a square of [to] pixels, on white where it was transparent. */
    private static function square($image, int $width, int $height, int $side, int $to)
    {
        $square = imagecreatetruecolor($to, $to);
        imagefill($square, 0, 0, imagecolorallocate($square, 255, 255, 255));
        imagecopyresampled($square, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $to, $to, $side, $side);
        return $square;
    }

    private static function jpeg($image, int $quality): string
    {
        imageinterlace($image, true);
        ob_start();
        try {
            imagejpeg($image, null, $quality);
        } finally {
            $data = (string)ob_get_clean();
        }
        if ($data === '') abort(500, 'ذخیرهٔ تصویر ممکن نشد');
        return $data;
    }

    /**
     * The colour the player page takes from a picture: the most lively one
     * that covers a fair part of it, not the grey all colours average to.
     */
    private static function color($image): string
    {
        $tiny = imagecreatetruecolor(24, 24);
        imagecopyresampled($tiny, $image, 0, 0, 0, 0, 24, 24, imagesx($image), imagesy($image));
        $groups = [];
        for ($y = 0; $y < 24; $y++) {
            for ($x = 0; $x < 24; $x++) {
                $rgb = imagecolorat($tiny, $x, $y);
                $r = ($rgb >> 16) & 255;
                $g = ($rgb >> 8) & 255;
                $b = $rgb & 255;
                $max = max($r, $g, $b);
                $min = min($r, $g, $b);
                $lively = $max === 0 ? 0.0 : ($max - $min) / $max;
                $weight = 0.06 + $lively * ($max / 255);
                $key = ($r >> 6) . ($g >> 6) . ($b >> 6);
                $groups[$key] = $groups[$key] ?? [0.0, 0.0, 0.0, 0.0];
                $groups[$key][0] += $weight;
                $groups[$key][1] += $weight * $r;
                $groups[$key][2] += $weight * $g;
                $groups[$key][3] += $weight * $b;
            }
        }
        imagedestroy($tiny);
        usort($groups, fn ($a, $b) => $b[0] <=> $a[0]);
        [$weight, $r, $g, $b] = $groups[0];
        return sprintf('#%02x%02x%02x', (int)round($r / $weight), (int)round($g / $weight), (int)round($b / $weight));
    }

    /** GD keeps a picture unpacked: a large one needs more than a worker's usual share. */
    private static function memoryFor(int $pixels): void
    {
        $limit = (string)ini_get('memory_limit');
        if ($limit === '-1' || $limit === '') return;
        $bytes = (int)$limit * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($limit, -1))] ?? 1);
        $need = memory_get_usage(true) + $pixels * 5 + 32 * 1048576;
        if ($bytes > 0 && $need > $bytes) @ini_set('memory_limit', (string)$need);
    }
}
