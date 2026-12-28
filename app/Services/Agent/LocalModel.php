<?php

namespace App\Services\Agent;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** The web panel requests a change. Only the unprivileged CLI worker installs or runs binaries. */
final class LocalModel
{
    private const KEY = 'local_model';
    private const BUSY = ['queued', 'downloading', 'testing', 'removing'];

    private static function read(): array
    {
        return Agent::unpack(Agent::setting(self::KEY)) + ['state' => 'off', 'id' => null, 'bytes' => 0];
    }

    public static function pending(): bool
    {
        return Agent::ready() && in_array(self::read()['state'], self::BUSY, true);
    }

    /** Respect the container limit even when /proc/meminfo describes the host. */
    public static function resources(): array
    {
        $info = (string)@file_get_contents('/proc/meminfo');
        preg_match('/MemTotal:\s+(\d+)/', $info, $total);
        preg_match('/MemAvailable:\s+(\d+)/', $info, $free);
        $ram = (int)($total[1] ?? 0) * 1024;
        $available = (int)($free[1] ?? 0) * 1024;
        $cg = '/sys/fs/cgroup';
        foreach ([['memory.max', 'memory.current'], ['memory/memory.limit_in_bytes', 'memory/memory.usage_in_bytes']] as [$cap, $usage]) {
            $limit = (int)@file_get_contents("$cg/$cap");
            if ($limit > 0) {
                $ram = min($ram, $limit);
                // Recently downloaded model pages are reclaimable file cache.
                $stats = (string)@file_get_contents($cg . '/' . dirname($usage) . '/memory.stat');
                preg_match('/^(?:file|total_cache) (\d+)/m', $stats, $file);
                preg_match('/^(?:shmem|total_shmem) (\d+)/m', $stats, $shared);
                $reclaimable = max(0, (int)($file[1] ?? 0) - (int)($shared[1] ?? 0));
                $used = max(0, (int)@file_get_contents("$cg/$usage") - $reclaimable);
                $available = min($available, max(0, $limit - $used));
            }
        }
        $cpu = substr_count((string)@file_get_contents('/proc/cpuinfo'), 'processor');
        $quota = explode(' ', trim((string)@file_get_contents("$cg/cpu.max")));
        if (empty($quota[0])) {
            $quota = [@file_get_contents("$cg/cpu/cpu.cfs_quota_us"), @file_get_contents("$cg/cpu/cpu.cfs_period_us")];
        }
        if ((int)$quota[0] > 0 && (int)($quota[1] ?? 0) > 0) $cpu = min($cpu, (int)ceil($quota[0] / $quota[1]));
        $dir = ModelAssets::dir();
        $disk = (int)@disk_free_space(is_dir($dir) ? $dir : dirname($dir));
        return ['ram' => $ram, 'available' => $available, 'disk' => $disk, 'threads' => $cpu >= 3 ? 2 : 1];
    }

    public static function fits(string $id, array $resources): bool
    {
        [, $ram, $available] = ModelAssets::MODELS[$id];
        return $resources['ram'] >= $ram * 1048576 && $resources['available'] >= $available * 1048576;
    }

    public static function status(): array
    {
        $job = self::read();
        $resources = self::resources();
        $models = [];
        $recommended = null;
        $supported = PHP_OS_FAMILY === 'Linux' && PHP_INT_SIZE === 8 && function_exists('php_uname') && in_array(php_uname('m'), ['x86_64', 'amd64'], true);
        $dir = ModelAssets::dir();
        clearstatcache();
        foreach (ModelAssets::MODELS as $id => [$size, , $min]) {
            $stored = (int)@filesize("$dir/$id.gguf") === $size;
            $remaining = $stored ? 0 : max(0, $size - (int)@filesize("$dir/$id.gguf.part"));
            $fits = $supported && self::fits($id, $resources) && $resources['disk'] >= $remaining + 268435456;
            $models[] = ['id' => $id, 'size' => $size, 'stored' => $stored, 'fits' => $fits, 'min_free' => $min * 1048576];
            if ($fits) $recommended = $id;
        }
        $id = $job['id'];
        return [
            'state' => $job['state'], 'id' => $id, 'bytes' => $job['bytes'],
            'total' => isset(ModelAssets::MODELS[$id]) ? ModelAssets::ENGINE_BYTES + ModelAssets::MODELS[$id][0] : 0,
            'busy' => in_array($job['state'], self::BUSY, true),
            'message' => $job['message'] ?? '', 'updated' => $job['updated'] ?? 0,
            'supported' => $supported, 'models' => $models, 'recommended' => $recommended,
            'resources' => $resources, 'ai' => AgentBrain::enabled(),
            'inference' => $job['state'] === 'ready' ? Agent::unpack(Agent::setting('model_last_use')) : [],
        ];
    }

    public static function request(string $action, string $choice): array
    {
        $status = self::status();
        $id = $status['id'];
        if ($action === 'install') {
            if ($status['busy']) abort(409, 'ابتدا عملیات فعلی را متوقف کنید');
            $id = $choice === 'auto' ? $status['recommended'] : $choice;
            if (!$id || empty(array_column($status['models'], 'fits', 'id')[$id])) {
                abort(422, 'مدل انتخاب‌شده با منابع یا معماری سرور سازگار نیست');
            }
            $state = 'queued';
        } elseif ($action === 'disable') {
            $state = 'off';
        } elseif ($action === 'remove') {
            $state = 'removing';
        } else {
            abort(422, 'عملیات مدل معتبر نیست');
        }
        Agent::keep(self::KEY, json_encode(['id' => $id, 'state' => $state, 'updated' => time(), 'token' => bin2hex(random_bytes(12))]));
        return self::status();
    }

    /** Never let a delayed worker overwrite a newer disable, removal or install request. */
    private static function save(string &$previous, array $job): void
    {
        $next = json_encode(['updated' => time()] + $job, JSON_UNESCAPED_UNICODE);
        if ($previous === $next) return;
        if (!DB::table('v2_agent_setting')->where('name', self::KEY)->where('value', $previous)->update(['value' => $next])) {
            throw new RuntimeException('عملیات لغو شد');
        }
        $previous = $next;
    }

    public static function canExecute(): bool
    {
        return PHP_SAPI === 'cli' && function_exists('posix_geteuid') && posix_geteuid() !== 0
            && function_exists('proc_open') && function_exists('proc_get_status') && function_exists('proc_terminate')
            && function_exists('proc_close');
    }

    public static function work(): void
    {
        $previous = (string)Agent::setting(self::KEY);
        $job = Agent::unpack($previous);
        if (!in_array($job['state'] ?? '', self::BUSY, true)) return;
        $lock = null;
        try {
            if (!function_exists('posix_geteuid') || posix_geteuid() === 0 || ($job['state'] !== 'removing' && !self::canExecute())) throw new RuntimeException('اجرای مدل نیازمند کاربر غیر root و توابع posix و proc_open در PHP CLI است');
            ModelAssets::prepare();
            $lock = fopen(ModelAssets::dir() . '/worker.lock', 'c');
            if (!$lock) throw new RuntimeException('دسترسی به قفل مدل ممکن نیست');
            if (!flock($lock, LOCK_EX | LOCK_NB)) return;
            if (Agent::setting(self::KEY) !== $previous) return;
            if ($job['state'] === 'removing') {
                ModelAssets::remove();
                Agent::keep('model_last_use', null);
                self::save($previous, ['state' => 'off']);
                return;
            }
            if (!extension_loaded('curl') || !class_exists(\ZipArchive::class)) throw new RuntimeException('افزونه‌های curl و zip در PHP CLI لازم است');
            $id = $job['id'];
            if (!isset(ModelAssets::MODELS[$id]) || !array_column(self::status()['models'], 'fits', 'id')[$id]) {
                throw new RuntimeException('حافظه یا فضای خالی کافی برای مدل موجود نیست');
            }
            $progress = function ($bytes) use (&$previous, &$job) {
                $job['state'] = 'downloading';
                $job['bytes'] = $bytes;
                self::save($previous, $job);
            };
            ModelAssets::install($id, $progress);
            $job['state'] = 'testing';
            self::save($previous, $job);
            ModelChoice::probe($id);
            Agent::keep('model_last_use', null);
            $job['state'] = 'ready';
            self::save($previous, $job);
        } catch (Throwable $e) {
            if (Agent::setting(self::KEY) !== $previous) return;
            $job['state'] = 'error';
            $job['message'] = $e instanceof RuntimeException ? $e->getMessage() : 'نصب مدل ناموفق بود. دسترسی storage و نیازمندی‌های PHP CLI را بررسی کنید';
            self::save($previous, $job);
        } finally {
            if (is_resource($lock)) fclose($lock);
        }
    }

    public static function active(): ?string
    {
        $job = self::read();
        return $job['state'] === 'ready' && isset(ModelAssets::MODELS[$job['id']]) ? $job['id'] : null;
    }
}
