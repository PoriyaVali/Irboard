<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Replaces a file as a whole.
 *
 * The settings the admin saves live in files under config/. Writing one in
 * place empties it first: on a full disk that lost every setting of the panel,
 * and whoever started at that moment (a webman worker, one of the commands
 * cron starts every minute) got no settings, or half of them. A file replaced
 * by renaming is either the old one or the new one.
 */
final class AtomicFile
{
    /** A PHP file that returns the array, the way the files in config/ do. */
    public static function putConfig(string $file, array $config): bool
    {
        return self::put($file, "<?php\n return " . var_export($config, true) . ' ;');
    }

    /** @return bool false when the new content could not be stored; the old file is still there */
    public static function put(string $file, string $content): bool
    {
        // Through a link, to the file it stands for.
        $file = realpath($file) ?: $file;
        clearstatcache(true, $file);
        $old = @stat($file) ?: null;
        // Laravel loads everything in config/ that ends in .php: this must not.
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        error_clear_last();
        // Closed to others until it has the old file's owner and mode: the
        // settings hold passwords.
        $stored = @touch($temporary) && @chmod($temporary, 0600)
            && @file_put_contents($temporary, $content) === strlen($content)
            && self::sameAccess($temporary, $old)
            && @rename($temporary, $file);
        if (!$stored) {
            $reason = error_get_last()['message'] ?? 'unknown';
            @unlink($temporary);
            // The folder may be closed to this user while the file is not, or
            // the file may belong to someone else. Written in place, as long as
            // the disk has room: that is what losing the old one takes.
            $free = @disk_free_space(dirname($file));
            $stored = $old !== null && is_writable($file) && ($free === false || $free > 2 * strlen($content) + 65536)
                && @file_put_contents($file, $content, LOCK_EX) === strlen($content);
            if (!$stored) {
                Log::error('File not saved', ['file' => $file, 'reason' => $reason]);
            }
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        return $stored;
    }

    /**
     * webman runs as root and php-fpm as www: a file saved by the one must
     * stay readable for the other. What root owned may become ours, though:
     * root reads it all the same, and the agents, which work as www, have to
     * save the store's list after an admin has saved it as root.
     */
    private static function sameAccess(string $temporary, ?array $old): bool
    {
        if ($old === null) {
            return @chmod($temporary, 0666 & ~umask());
        }
        clearstatcache(true, $temporary);
        $new = @stat($temporary);
        return $new !== false
            && ($new['uid'] === $old['uid'] || self::give('chown', $temporary, $old['uid']) || $old['uid'] === 0)
            && ($new['gid'] === $old['gid'] || self::give('chgrp', $temporary, $old['gid']) || $old['gid'] === 0)
            && @chmod($temporary, $old['mode'] & 0777);
    }

    /**
     * aaPanel switches chown and chgrp off, and calling a function that is
     * switched off is an error, not a warning. It leaves lchown and lchgrp,
     * which do the same to a file that is not a link.
     */
    private static function give(string $how, string $file, int $id): bool
    {
        foreach (["l$how", $how] as $function) {
            if (function_exists($function)) {
                return @$function($file, $id);
            }
        }
        return false;
    }
}
