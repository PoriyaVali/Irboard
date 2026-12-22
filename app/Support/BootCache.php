<?php

namespace App\Support;

/**
 * Compiled configuration and routes for php-fpm that cannot go stale.
 *
 * nginx sends every /api/ request to php-fpm, and php-fpm starts Laravel from
 * nothing each time: parse .env, load twenty config files, register almost
 * four hundred routes. That was two thirds of the cost of a small request.
 * Laravel's own answer, config:cache and route:cache, was never in place on a
 * live panel, because it has to be rebuilt by hand after every change: saving
 * the settings and updating the panel both clear it.
 *
 * This keeps the same two caches, but ties them to the files they were built
 * from. A request first compares the times and sizes of those files with the
 * recorded ones; a single difference and the cache is not used. The first
 * request after a change runs as before and writes the new cache once its
 * response has been sent. Nothing has to be cleared: a setting saved in the
 * admin, an edited .env and an update all take effect on the next request.
 *
 * Only php-fpm uses it. webman and Horizon load the application once and stay
 * up, artisan runs without an opcode cache, and config/horizon.php gives a
 * different answer on the command line.
 *
 * BOOT_CACHE=false in .env turns it off.
 *
 * Loaded before Composer's autoloader by public/index.php, so this file must
 * not use any other class.
 */
final class BootCache
{
    /** Raise it when the format of the files written here changes. */
    private const VERSION = 1;

    /**
     * Sources that count even when a request did not load them: a new file
     * changes its directory, a new dependency changes Composer's list.
     */
    private const ALWAYS = [
        '.env', 'config', 'config/theme', 'routes', 'app/Http/Routes/V1', 'app/Http/Routes/V2',
        'bootstrap/app.php', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php',
        'vendor/composer/installed.php',
    ];

    /** Loaded by every request without having a say in config or routes. */
    private const IGNORED = '#^(?:vendor|storage|bootstrap/cache|public|tests|app/(?:Models|Exceptions|Http/(?:Controllers|Middleware)))/#';

    /** Named when there is no cache. Laravel looks whether the file exists. */
    private const NONE = 'boot-none';

    /** @var self|false|null */
    private static $shared = null;

    private string $base;
    private string $dir;
    private int $now;

    /** What was recorded, when it still describes the files on disk. */
    private ?array $meta = null;
    /** The recorded sources match, but there is no cache to be had from them. */
    private bool $refused = false;
    /** @var string[] the files in use until now, valid or not */
    private array $previous = [];

    /** @var resource|null held while this request builds the cache */
    private $lock = null;
    private array $environment = [];
    private ?array $config = null;
    /** @var string[] project files this request had loaded once it was booted */
    private array $loaded = [];

    /**
     * The cache of this request, or null where it does not apply.
     */
    public static function open(string $base): ?self
    {
        if (self::$shared === null) {
            self::$shared = self::applies() ? new self($base) : false;
        }
        return self::$shared ?: null;
    }

    private static function applies(): bool
    {
        // An explicit path means someone manages these caches on their own:
        // the test suite does.
        foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE'] as $name) {
            if (isset($_SERVER[$name]) || isset($_ENV[$name]) || getenv($name) !== false) {
                return false;
            }
        }
        // Without an opcode cache the compiled files would themselves be
        // compiled again on every request.
        return !in_array(PHP_SAPI, ['cli', 'phpdbg', 'embed'], true)
            && function_exists('opcache_invalidate')
            && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
    }

    public function __construct(string $base, ?int $now = null)
    {
        $this->base = rtrim($base, '/');
        $this->dir = $this->base . '/bootstrap/cache';
        $this->now = $now ?? time();
        $file = $this->dir . '/boot.php';
        $meta = is_file($file) ? @include $file : null;
        if (!is_array($meta) || ($meta['version'] ?? null) !== self::VERSION) {
            return;
        }
        $this->previous = array_filter([$meta['config'], $meta['routes']]);
        if ($meta['php'] === PHP_VERSION && $this->unchanged($meta['files'])) {
            if ($meta['config'] === null || $this->setOutsideEnv($meta['env'])) {
                $this->refused = true;
            } elseif (is_file($this->dir . '/' . $meta['config'])) {
                $this->meta = $meta;
            }
        }
    }

    /** Names the exact settings and code the cache was built from; null without a valid cache. */
    public function id(): ?string
    {
        return $this->meta['id'] ?? null;
    }

    /** The whole configuration as Laravel would load it; null without a valid cache. */
    public function config(): ?array
    {
        $config = $this->meta === null ? null : @include $this->configPath();
        return is_array($config) ? $config : null;
    }

    /** For Application::getCachedConfigPath(): a file that does not exist means "not cached". */
    public function configPath(): string
    {
        return $this->dir . '/' . ($this->meta['config'] ?? self::NONE . '.config.php');
    }

    public function routesPath(): string
    {
        return $this->dir . '/' . ($this->meta['routes'] ?? self::NONE . '.routes.php');
    }

    /**
     * Claims the build for this request, which has not loaded any
     * configuration yet. False when there is nothing to build, when another
     * request is at it, or when a source changed a moment ago: a second change
     * in the same second would be invisible in the file times.
     */
    public function begin(): bool
    {
        if ($this->meta !== null || $this->refused) {
            return false;
        }
        $sources = $this->fixedSources();
        if (!$this->settled($sources)) {
            return false;
        }
        $lock = @fopen($this->dir . '/boot.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return false;
        }
        $this->lock = $lock;
        $this->environment = $_ENV + $_SERVER;
        // What this request is about to load must be what is on disk now, not
        // a copy the opcode cache has yet to check.
        foreach ($sources as $path) {
            if (substr($path, -4) === '.php' && function_exists('opcache_invalidate')) {
                @opcache_invalidate($this->base . '/' . $path, true);
            }
        }
        return true;
    }

    /**
     * Keeps the configuration as it is once every provider has booted, before
     * the request itself can change any of it.
     */
    public function capture(array $config): void
    {
        $this->config = $config;
        foreach (get_included_files() as $file) {
            if (strncmp($file, $this->base . '/', strlen($this->base) + 1) === 0) {
                $this->loaded[] = substr($file, strlen($this->base) + 1);
            }
        }
    }

    /**
     * Writes the cache. Called after the response has been sent: the routes
     * are of no use to this request afterwards.
     *
     * @param \Illuminate\Routing\RouteCollection|mixed $routes
     */
    public function store($routes): void
    {
        if ($this->lock === null || $this->config === null) {
            return;
        }
        try {
            $this->write($routes);
        } catch (\Throwable $e) {
            error_log('Boot cache not written: ' . $e->getMessage());
        } finally {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /** Stops the use of the cache; the next request writes a new one. */
    public static function forget(string $base): void
    {
        $dir = $base . '/bootstrap/cache/';
        if (is_file($dir . 'boot.php')) {
            @unlink($dir . 'boot.php');
        }
        // Only sweep() removes these: a request that began a moment ago may be
        // about to load them.
        self::retire(glob($dir . 'boot-*.php') ?: []);
    }

    private function write($routes): void
    {
        $sources = $this->sources();
        if (!$this->settled($sources)) {
            return;
        }
        $files = [];
        foreach ($sources as $path) {
            $files[$path] = self::stamp($this->base . '/' . $path);
        }
        $names = $this->environmentNames();
        $wanted = filter_var($this->environment['BOOT_CACHE'] ?? $_ENV['BOOT_CACHE'] ?? $_SERVER['BOOT_CACHE'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $overridden = array_intersect_key($this->environment, array_flip($names)) !== [];
        $code = $wanted && !$overridden ? $this->export($this->config) : null;
        $id = sha1(serialize([self::VERSION, PHP_VERSION, $files, $code]));
        // Recorded without a cache when there is none to be had: the next
        // request must not try the same again.
        $meta = ['version' => self::VERSION, 'php' => PHP_VERSION, 'id' => $id, 'files' => $files, 'env' => $names, 'config' => null, 'routes' => null];
        if ($code !== null) {
            $meta['config'] = $this->keep('config', "<?php return {$code};\n");
            $code = $meta['config'] === null ? null : $this->routes($routes);
            if ($code !== null) {
                $meta['routes'] = $this->keep('routes', "<?php App\\Support\\CompiledRoutes::install(app('router'), {$code});\n");
            }
        }
        $this->put('boot.php', '<?php return ' . var_export($meta, true) . ";\n", 0644);
        $used = array_filter([$meta['config'], $meta['routes']]);
        self::retire(array_map(function ($name) { return $this->dir . '/' . $name; }, array_diff($this->previous, $used)));
        $this->sweep($used);
    }

    /**
     * Writes one of the two files under a name that says what is in it, and
     * returns that name. Saving a setting leaves the routes as they are, so
     * their half megabyte stays where it is, on disk and in the opcode cache.
     */
    private function keep(string $kind, string $content): ?string
    {
        $name = 'boot-' . substr(sha1($content), 0, 16) . ".{$kind}.php";
        // Never easier to read than .env, whose secrets it repeats.
        $mode = is_file($this->base . '/.env') ? fileperms($this->base . '/.env') & 0666 : 0640;
        $file = $this->dir . '/' . $name;
        if (@filesize($file) === strlen($content) && (fileperms($file) & 0777) === $mode) {
            return $name;
        }
        return $this->put($name, $content, $mode) ? $name : null;
    }

    /** The routes the way route:cache compiles them, or null when they cannot be written. */
    private function routes($routes): ?string
    {
        if (!$routes instanceof \Illuminate\Routing\RouteCollection || count($routes) === 0) {
            return null;
        }
        try {
            $routes->refreshNameLookups();
            $routes->refreshActionLookups();
            foreach ($routes as $route) {
                $route->prepareForSerialization();
                // Laravel gives a route without a name a random one, and the
                // same routes would be a different file every time.
                if ($route->getName() === null) {
                    $route->name('generated::' . substr(sha1(implode('|', $route->methods()) . ' ' . $route->getDomain() . '/' . $route->uri()), 0, 16));
                }
            }
            return $this->export($routes->compile());
        } catch (\Throwable $e) {
            error_log('Routes are not cached: ' . $e->getMessage());
            return null;
        }
    }

    /** PHP code for a value, or null when reading it back would not give the same value. */
    private function export(array $value): ?string
    {
        $code = @var_export($value, true);
        $check = $this->dir . '/boot-' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            return @touch($check) && @chmod($check, 0600) && @file_put_contents($check, "<?php return {$code};")
                && (include $check) === $value ? $code : null;
        } catch (\Throwable $e) {
            return null;
        } finally {
            @unlink($check);
        }
    }

    private function put(string $name, string $content, int $mode): bool
    {
        $file = $this->dir . '/' . $name;
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        // Dated a minute back: the opcode cache does not keep a file written in
        // the last seconds, in case it is incomplete, which a renamed one is not.
        if (!@touch($temporary) || !@chmod($temporary, 0600) || @file_put_contents($temporary, $content) !== strlen($content)
            || !@chmod($temporary, $mode) || !@touch($temporary, time() - 60) || !@rename($temporary, $file)) {
            @unlink($temporary);
            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
            @opcache_compile_file($file);
        }
        return true;
    }

    /** Notes on the files themselves when they went out of use, for sweep(). */
    private static function retire(array $files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                @touch($file, time() - 60);
            }
        }
    }

    /** Removes files that went out of use ten minutes ago, and with them their share of the opcode cache. */
    private function sweep(array $keep): void
    {
        foreach (glob($this->dir . '/boot-*') ?: [] as $file) {
            if (!in_array(basename($file), $keep, true) && (int)@filectime($file) < time() - 600) {
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($file, true);
                }
                @unlink($file);
            }
        }
    }

    /** @return string[] paths below the project, known before anything is loaded */
    private function fixedSources(): array
    {
        $paths = self::ALWAYS;
        foreach (['config/*.php', 'config/theme/*.php', 'routes/*.php', 'app/Http/Routes/V*/*.php'] as $pattern) {
            foreach (glob($this->base . '/' . $pattern) ?: [] as $file) {
                $paths[] = substr($file, strlen($this->base) + 1);
            }
        }
        return array_values(array_unique($paths));
    }

    /** @return string[] fixedSources() and whatever else of the project this request loaded to boot */
    private function sources(): array
    {
        $paths = array_merge($this->fixedSources(), array_filter($this->loaded, static function ($path) {
            return !preg_match(self::IGNORED, $path);
        }));
        $paths = array_values(array_unique($paths));
        sort($paths);
        return $paths;
    }

    /**
     * Whether nothing here changed since shortly before this request began,
     * so that what it loaded is what the recorded times describe.
     */
    private function settled(array $paths): bool
    {
        $margin = 3 + max(0, (int)ini_get('opcache.revalidate_freq'));
        $before = $this->now - $margin;
        if (PHP_SAPI !== 'cli' && !filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN)) {
            // The opcode cache never looks at the disk again: only a source
            // older than the cache itself is certain to be the one in use.
            $statistics = (@opcache_get_status(false) ?: [])['opcache_statistics'] ?? [];
            $before = min($before, max((int)($statistics['start_time'] ?? 0), (int)($statistics['last_restart_time'] ?? 0)) - 1);
        }
        foreach ($paths as $path) {
            $stamp = self::stamp($this->base . '/' . $path);
            // A time in the future is a wrong clock, not a change just made.
            if ($stamp !== null && (($stamp[0] > $before && $stamp[0] <= $this->now + $margin) || ($stamp[1] > $before && $stamp[1] <= $this->now + $margin))) {
                return false;
            }
        }
        return true;
    }

    private function unchanged(array $files): bool
    {
        foreach ($files as $path => $stamp) {
            if (self::stamp($this->base . '/' . $path) !== $stamp) {
                return false;
            }
        }
        return true;
    }

    /** @return int[]|null [modified, changed, size]; null for a file that is not there */
    private static function stamp(string $file): ?array
    {
        $modified = @filemtime($file);
        return $modified === false ? null : [$modified, filectime($file), filesize($file)];
    }

    /**
     * The variables the configuration reads with env(). One that is set for
     * the process itself wins over .env, and no file time would show it.
     *
     * @return string[]
     */
    private function environmentNames(): array
    {
        $names = [];
        foreach ($this->loaded as $path) {
            if (preg_match('#(?:^|/)config/#', $path) && preg_match_all('/\benv\(\s*[\'"]([A-Za-z0-9_.]+)[\'"]/', (string)@file_get_contents($this->base . '/' . $path), $found)) {
                $names = array_merge($names, $found[1]);
            }
        }
        $names[] = 'APP_ENV';
        $names = array_values(array_unique($names));
        sort($names);
        return $names;
    }

    private function setOutsideEnv(array $names): bool
    {
        foreach ($names as $name) {
            if (isset($_SERVER[$name]) || isset($_ENV[$name]) || getenv($name) !== false) {
                return true;
            }
        }
        return false;
    }
}
