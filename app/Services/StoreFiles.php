<?php

namespace App\Services;

use App\Services\Agent\Agent;

/**
 * Installers and pictures of store apps that the panel hands out itself, in
 * public/app-files. The apps agent brings them.
 *
 * f/<hash>/<name>.apk and i/<hash>.png, the hash being that of the content: a
 * name never comes to mean another file, and the server in Iran, which keeps
 * copies, can check what it got. Which files are in use is read from the
 * store's list and noted nowhere else, so an app that is deleted there takes
 * its file with it.
 */
final class StoreFiles
{
    private const PATH = 'app-files';

    /** Side of a picture in the store. */
    private const SIDE = 192;

    /** Seconds a file stays that is no longer used: somebody may be downloading it. */
    private const LINGER = 2 * 86400;

    /** Seconds the server in Iran is counted on after it was last heard of. */
    private const HEARD = 3 * 86400;

    private const NAME = 'f/[0-9a-f]{40}/[A-Za-z0-9][A-Za-z0-9._-]*\.(?:apk|exe|msi)|i/[0-9a-f]{40}\.png';

    public static function root(): string
    {
        return rtrim((string)config('agent.files_dir', public_path(self::PATH)), '/');
    }

    /** Puts the file [from] where it is served, under the [name] people will see; returns what it is called here. */
    public static function keep(string $from, string $hash, string $name): string
    {
        $hash = substr($hash, 0, 40);
        $name = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-._');
        $dir = self::root() . "/f/$hash";
        $to = "$dir/$name";
        // The hash says what is in it: a file that is here already stays, also
        // where root made its folder and nothing could be written into it now.
        clearstatcache(true, $from);
        if (is_file($to) && filesize($to) === @filesize($from)) {
            @touch($to);
            @unlink($from);
            return "f/$hash/$name";
        }
        MusicFiles::ready($dir);
        // storage/ and public/ can be on two disks: it gets its name once it is whole.
        if (!@rename($from, "$to.part") || !@rename("$to.part", $to)) {
            @unlink("$to.part");
            abort(500, 'ذخیرهٔ فایل برنامه ممکن نشد');
        }
        @chmod($to, 0644);
        return "f/$hash/$name";
    }

    /** Keeps an app's picture, square and small; null for one that is none, or a banner. */
    public static function picture(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) return null;
        [$width, $height] = $info;
        if (min($width, $height) < 32 || max($width, $height) > 3000 || max($width, $height) > 1.3 * min($width, $height)) return null;
        $image = @imagecreatefromstring($bytes);
        if (!$image) return null;
        $side = min($width, $height);
        $to = min($side, self::SIDE);
        $small = imagecreatetruecolor($to, $to);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $to, $to, $side, $side);
        ob_start();
        imagepng($small, null, 9);
        $png = (string)ob_get_clean();
        imagedestroy($image);
        imagedestroy($small);
        $name = 'i/' . substr(hash('sha256', $png), 0, 40) . '.png';
        MusicFiles::ready(self::root() . '/i');
        $file = self::root() . "/$name";
        if (!is_file($file) && (file_put_contents("$file.part", $png) !== strlen($png) || !rename("$file.part", $file))) return null;
        return $name;
    }

    // ── Where people get them ──────────────────────────────────────────────

    /** The server in Iran says that it hands these files out at [address]. */
    public static function heard(?string $address): void
    {
        $address = rtrim(trim((string)$address), '/');
        if (!preg_match('#^https://[a-z0-9.-]+(?::\d+)?$#i', $address)) return;
        $before = self::base();
        Agent::keep('relay', $address);
        Agent::keep('relay_at', time());
        if (self::base() !== $before) self::follow();
    }

    /** From the server in Iran as long as it is there: it works without a VPN. From the panel otherwise. */
    public static function base(): string
    {
        $relay = (string)Agent::setting('relay');
        if ($relay !== '' && (int)Agent::setting('relay_at') > time() - self::HEARD) return $relay;
        return rtrim((string)(config('v2board.app_url') ?: config('app.url')), '/');
    }

    public static function address(string $name): string
    {
        return self::base() . '/' . self::PATH . '/' . $name;
    }

    /** What an address in the store's list is called here, and null for files of others. */
    public static function named($address): ?string
    {
        return is_string($address) && preg_match('#/' . self::PATH . '/(' . self::NAME . ')$#', $address, $m) ? $m[1] : null;
    }

    /** The files the store hands out now, with their sizes. */
    public static function used(): array
    {
        $files = [];
        foreach (StoreCatalog::apps(StoreCatalog::load()) as [, $app]) {
            foreach (array_merge([$app['downloadUrl'] ?? null, $app['icon'] ?? null], array_values((array)($app['urls'] ?? []))) as $address) {
                $name = self::named($address);
                $size = $name === null ? false : @filesize(self::root() . "/$name");
                if ($size) $files[$name] = $size;
            }
        }
        return $files;
    }

    /** Points the store's apps at the present address, after the server in Iran came or went. */
    public static function follow(): void
    {
        $moved = function (array $data): ?array {
            $before = $data;
            $here = function ($address) {
                $name = self::named($address);
                return $name !== null && is_file(self::root() . "/$name") ? self::address($name) : $address;
            };
            foreach ($data['categories'] as $i => $cat) {
                foreach ($cat['apps'] ?? [] as $j => $app) {
                    foreach (['downloadUrl', 'icon'] as $field) if (isset($app[$field])) $app[$field] = $here($app[$field]);
                    if (isset($app['urls'])) $app['urls'] = array_map($here, (array)$app['urls']);
                    $data['categories'][$i]['apps'][$j] = $app;
                }
            }
            return $data === $before ? null : $data;
        };
        // Nearly always there is nothing to do: that takes no lock.
        if ($moved(StoreCatalog::load()) === null) return;
        $hold = StoreCatalog::hold();
        $data = $moved(StoreCatalog::load());
        if ($data !== null) StoreCatalog::save($data);
    }

    /** Marks [name] as just gone out of use. */
    public static function leave(?string $name): void
    {
        if ($name !== null && preg_match('#^(?:' . self::NAME . ')$#', $name)) @touch(self::root() . "/$name");
    }

    /** Deletes [name] unless the store still hands it out. */
    public static function drop(?string $name): void
    {
        if ($name === null || !preg_match('#^(?:' . self::NAME . ')$#', $name) || isset(self::used()[$name])) return;
        @unlink(self::root() . "/$name");
        if ($name[0] === 'f') @rmdir(dirname(self::root() . "/$name"));
    }

    /** Deletes what is neither in the store nor among [waiting] and has not been for a while. */
    public static function clean(array $waiting): int
    {
        $keep = self::used() + array_flip(array_filter($waiting));
        $count = 0;
        foreach (array_merge(glob(self::root() . '/f/*/*') ?: [], glob(self::root() . '/i/*') ?: []) as $path) {
            $name = substr($path, strlen(self::root()) + 1);
            if (isset($keep[$name]) || !preg_match('#^(?:' . self::NAME . ')(?:\.part)?$#', $name) || @filemtime($path) > time() - self::LINGER) continue;
            if (@unlink($path)) $count++;
            if ($name[0] === 'f') @rmdir(dirname($path));
        }
        return $count;
    }
}
