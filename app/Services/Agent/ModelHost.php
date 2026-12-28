<?php

namespace App\Services\Agent;

use Symfony\Component\Process\Process;
use Throwable;

/** Conservative CPU and memory estimates. Unknown memory never qualifies for installation. */
final class ModelHost
{
    public static function platform(string $os, string $arch): bool
    {
        $arch = strtolower($arch);
        if (in_array($arch, ['amd64', 'x86_64', 'x64'], true)) {
            return in_array($os, ['Linux', 'Darwin', 'Windows', 'Windows NT', 'FreeBSD', 'NetBSD', 'OpenBSD'], true);
        }
        return in_array($arch, ['aarch64', 'arm64'], true) && in_array($os, ['Linux', 'Darwin', 'FreeBSD'], true);
    }

    private static function read(array $args): string
    {
        try {
            $process = new Process($args);
            $process->setTimeout(4);
            return $process->run() === 0 ? trim($process->getOutput()) : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    private static function windows(string $script): string
    {
        $exe = getenv('SystemRoot') . '/System32/WindowsPowerShell/v1.0/powershell.exe';
        return self::read([$exe, '-NoProfile', '-NonInteractive', '-Command', $script]);
    }

    public static function unprivileged(): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') return function_exists('posix_geteuid') && posix_geteuid() !== 0;
        static $safe;
        return $safe ??= self::windows('$p = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent()); $p.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)') === 'False';
    }

    public static function resources(): array
    {
        $os = function_exists('php_uname') ? php_uname('s') : PHP_OS_FAMILY;
        $arch = function_exists('php_uname') ? php_uname('m') : '';
        $ram = $available = $cpu = 0;
        if ($os === 'Linux') {
            [$ram, $available, $cpu] = self::linux();
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $text = self::windows('$m = Get-CimInstance Win32_OperatingSystem; $m.TotalVisibleMemorySize; $m.FreePhysicalMemory; [Environment]::ProcessorCount');
            if (preg_match('/^(\d+)\s+(\d+)\s+(\d+)$/', $text, $m)) {
                [$ram, $available, $cpu] = [$m[1] * 1024, $m[2] * 1024, (int)$m[3]];
            }
        } elseif ($os === 'Darwin' || PHP_OS_FAMILY === 'BSD') {
            [$ram, $available, $cpu] = self::bsd($os);
        }
        // A per-process address-space limit also applies to the spawned model.
        if (function_exists('posix_getrlimit')) {
            $limit = posix_getrlimit()['soft totalmem'] ?? null;
            if (is_numeric($limit) && $limit > 0) $ram = min($ram, (int)$limit);
        }
        $dir = ModelAssets::dir();
        $disk = function_exists('disk_free_space') ? (int)@disk_free_space(is_dir($dir) ? $dir : dirname($dir)) : 0;
        return [
            'os' => $os, 'arch' => $arch, 'supported' => PHP_INT_SIZE === 8 && self::platform($os, $arch),
            'ram' => $ram, 'available' => max(0, min($ram, $available)), 'disk' => $disk, 'threads' => $cpu >= 3 ? 2 : 1,
        ];
    }

    private static function bsd(string $os): array
    {
        $sys = static fn ($field) => (int)self::read(['/sbin/sysctl', '-n', $field]);
        $cpu = $sys('hw.ncpu');
        if ($os === 'Darwin') {
            $stats = self::read(['/usr/bin/vm_stat']);
            preg_match('/page size of (\d+) bytes/', $stats, $page);
            preg_match_all('/^Pages (?:free|inactive):\s+(\d+)/m', $stats, $pages);
            return [$sys('hw.memsize'), (int)($page[1] ?? 0) * array_sum($pages[1]), $cpu];
        }
        if ($os === 'FreeBSD') {
            $pages = $sys('vm.stats.vm.v_free_count') + $sys('vm.stats.vm.v_inactive_count');
            return [$sys('hw.physmem'), $pages * $sys('hw.pagesize'), $cpu];
        }
        $stats = self::read(['/usr/bin/vmstat', '-s']);
        preg_match('/^\s*(\d+) (?:pages free|free pages)/mi', $stats, $free);
        return [$sys('hw.physmem64') ?: $sys('hw.physmem'), (int)($free[1] ?? 0) * $sys('hw.pagesize'), $cpu];
    }

    private static function linux(): array
    {
        $info = (string)@file_get_contents('/proc/meminfo');
        preg_match('/MemTotal:\s+(\d+)/', $info, $total);
        preg_match('/MemAvailable:\s+(\d+)/', $info, $free);
        $ram = (int)($total[1] ?? 0) * 1024;
        $available = (int)($free[1] ?? 0) * 1024;
        if (!$ram || !$available) {
            $memory = self::read(['/usr/bin/free', '-b']);
            if (preg_match('/^Mem:\s+(\d+)(?:\s+\d+){4}\s+(\d+)/m', $memory, $m)) {
                $ram = (int)$m[1];
                $available = (int)$m[2];
            }
        }
        $cg = '/sys/fs/cgroup';
        [$ram, $available] = self::memoryLimits($ram, $available, $cg, (string)@file_get_contents('/proc/self/cgroup'));
        $cpu = substr_count((string)@file_get_contents('/proc/cpuinfo'), 'processor');
        $quota = explode(' ', trim((string)@file_get_contents("$cg/cpu.max")));
        if (empty($quota[0])) {
            $quota = [@file_get_contents("$cg/cpu/cpu.cfs_quota_us"), @file_get_contents("$cg/cpu/cpu.cfs_period_us")];
        }
        if ((int)$quota[0] > 0 && (int)($quota[1] ?? 0) > 0) $cpu = min($cpu, (int)ceil($quota[0] / $quota[1]));
        return [$ram, $available, $cpu];
    }

    /** Include parent slice limits on systemd hosts and the visible mount root in containers. */
    public static function memoryLimits(int $ram, int $available, string $root, string $groups): array
    {
        $root = rtrim($root, '/');
        $mounts = [
            [$root, '/^0::([^\n]+)/m', 'memory.max', 'memory.current'],
            ["$root/memory", '/^\d+:[^:\n]*\bmemory\b[^:\n]*:([^\n]+)/m', 'memory.limit_in_bytes', 'memory.usage_in_bytes'],
        ];
        foreach ($mounts as [$mount, $pattern, $cap, $usage]) {
            preg_match($pattern, $groups, $match);
            $path = $match[1] ?? '/';
            if (in_array('..', explode('/', $path), true)) $path = '/';
            $dir = rtrim($mount . '/' . ltrim($path, '/'), '/');
            while (true) {
                $limit = (int)@file_get_contents("$dir/$cap");
                if ($limit > 0) {
                    $ram = min($ram, $limit);
                    $current = @file_get_contents("$dir/$usage");
                    if (!is_numeric(trim((string)$current))) return [$ram, 0];
                    // Inactive file pages (including downloaded weights) are reclaimable.
                    $stats = (string)@file_get_contents("$dir/memory.stat");
                    preg_match('/^total_inactive_file (\d+)/m', $stats, $file)
                        || preg_match('/^inactive_file (\d+)/m', $stats, $file);
                    $available = min($available, self::headroom($limit, (int)$current, (int)($file[1] ?? 0)));
                }
                if ($dir === $mount || $dir === dirname($dir)) break;
                $dir = dirname($dir);
            }
        }
        return [$ram, $available];
    }

    public static function headroom(int $limit, int $used, int $inactive): int
    {
        return max(0, $limit - max(0, $used - $inactive));
    }
}
