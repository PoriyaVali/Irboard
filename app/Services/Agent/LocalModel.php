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

    public static function resources(): array
    {
        return ModelHost::resources();
    }

    public static function memoryNotice(string $id, array $resources): string
    {
        $free = (int)($resources['available'] / 1048576);
        [, $ram, $minimum] = ModelAssets::MODELS[$id];
        return "مدل $id به حداقل $ram مگابایت رم کل و $minimum مگابایت رم آزاد نیاز دارد. اکنون $free مگابایت آزاد است";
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
        $supported = $resources['supported'];
        $dir = ModelAssets::dir();
        clearstatcache();
        $engine = ModelAssets::executable();
        $engineRemaining = @filesize($engine) === ModelAssets::ENGINE_BYTES ? 0
            : max(0, ModelAssets::ENGINE_BYTES - (int)@filesize("$engine.part"));
        foreach (ModelAssets::MODELS as $id => [$size, $ram, $min]) {
            $stored = (int)@filesize("$dir/$id.gguf") === $size;
            $remaining = $stored ? 0 : max(0, $size - (int)@filesize("$dir/$id.gguf.part"));
            $fits = $supported && self::fits($id, $resources) && $resources['disk'] >= $engineRemaining + $remaining + 268435456;
            $models[] = [
                'id' => $id, 'size' => $size, 'stored' => $stored, 'fits' => $fits,
                'min_free' => $min * 1048576, 'min_ram' => $ram * 1048576,
            ];
            if ($fits) $recommended = $id;
        }
        $id = $job['id'];
        return [
            'state' => $job['state'], 'id' => $id, 'bytes' => $job['bytes'],
            'runtime' => $job['runtime'] ?? null,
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
            if (isset(ModelAssets::MODELS[$id]) && !self::fits($id, $status['resources'])) abort(422, self::memoryNotice($id, $status['resources']));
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
        $job = ['id' => $id, 'state' => $state, 'updated' => time(), 'token' => bin2hex(random_bytes(12))];
        if ($action === 'install') $job['runtime'] = ModelAssets::RUNTIME;
        Agent::keep(self::KEY, json_encode($job));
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
        return PHP_SAPI === 'cli' && ModelHost::unprivileged()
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
            if (!ModelHost::unprivileged() || ($job['state'] !== 'removing' && !self::canExecute())) throw new RuntimeException('مدل باید با کاربر عادی و دسترسی به توابع اجرای فرایند در PHP CLI اجرا شود');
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
            if (!extension_loaded('curl')) throw new RuntimeException('افزونهٔ curl در PHP CLI لازم است');
            $id = $job['id'];
            $status = self::status();
            if (!$status['supported'] || !isset(ModelAssets::MODELS[$id])) {
                throw new RuntimeException('مدل یا معماری سرور پشتیبانی نمی‌شود');
            }
            if (!self::fits($id, $status['resources'])) throw new RuntimeException(self::memoryNotice($id, $status['resources']));
            if (!array_column($status['models'], 'fits', 'id')[$id]) {
                throw new RuntimeException('فضای دیسک برای موتور و مدل کافی نیست');
            }
            $job['runtime'] = ModelAssets::RUNTIME;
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

    public static function portable(): bool
    {
        return (self::read()['runtime'] ?? null) === ModelAssets::RUNTIME;
    }

    public static function active(): ?string
    {
        $job = self::read();
        return $job['state'] === 'ready' && isset(ModelAssets::MODELS[$job['id']]) ? $job['id'] : null;
    }
}
