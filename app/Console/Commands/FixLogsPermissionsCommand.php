<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class FixLogsPermissionsCommand extends Command
{
    protected $signature = 'system:fix-logs-permissions';
    protected $description = 'Fix storage/logs directory permissions';

    private const OWNER = 'www';
    private const MODE = 0775;

    public function handle(): int
    {
        $directory = base_path('storage/logs');

        // Runs every minute, and on almost every run there is nothing to fix:
        // the two sudo calls below each start a process, go through PAM and
        // write a line to the auth log. Looking first costs one lstat() per log
        // file, so they only run once something is owned by someone else or
        // has other permissions (a log first written by root, a new day's file).
        if (!self::needsFixing($directory)) {
            return self::SUCCESS;
        }

        exec("sudo chown -R www:www " . escapeshellarg($directory), $output, $code1);
        exec("sudo chmod -R 775 " . escapeshellarg($directory), $output, $code2);

        if ($code1 !== 0 || $code2 !== 0) {
            Log::error('✗ Fix logs permissions failed');
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Whether anything under $directory is not owned by www:www with mode 775,
     * which is what the chown and chmod above set. Unsure - no posix
     * extension, no such user, a path that cannot be read - counts as yes, so
     * the command does what it always did.
     */
    public static function needsFixing(string $directory, ?int $uid = null, ?int $gid = null): bool
    {
        if ($uid === null || $gid === null) {
            if (!function_exists('posix_getpwnam') || !function_exists('posix_getgrnam')) {
                return true;
            }
            $user = posix_getpwnam(self::OWNER);
            $group = posix_getgrnam(self::OWNER);
            if (!$user || !$group) {
                return true;
            }
            $uid = $user['uid'];
            $gid = $group['gid'];
        }
        if (!is_dir($directory)) {
            return true;
        }
        clearstatcache();
        $paths = [$directory];
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($entries as $entry) {
                $paths[] = $entry->getPathname();
            }
        } catch (\Throwable $e) {
            return true;
        }
        foreach ($paths as $path) {
            $stat = @lstat($path);
            if ($stat === false) {
                return true;
            }
            // A link's own mode is not something chmod changes; what it points
            // at is outside this check, as it is for chown -R and chmod -R.
            if (is_link($path)) {
                continue;
            }
            if ($stat['uid'] !== $uid || $stat['gid'] !== $gid || ($stat['mode'] & 07777) !== self::MODE) {
                return true;
            }
        }
        return false;
    }
}
