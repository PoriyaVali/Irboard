<?php

namespace Tests\Unit;

use App\Support\BootCache;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use PHPUnit\Framework\TestCase;

/**
 * The php-fpm copy of the configuration and routes, on a throw-away project:
 * used only while every file it came from is the one it was built from.
 */
class BootCacheTest extends TestCase
{
    private const NOW = 4000000000;

    private string $base;
    private array $environment;
    private int $clock = 1700000000;

    protected function setUp(): void
    {
        parent::setUp();
        // phpunit.xml sets APP_ENV, which counts as set outside .env.
        $this->environment = [$_SERVER, $_ENV];
        unset($_SERVER['APP_ENV'], $_ENV['APP_ENV']);
        $this->base = sys_get_temp_dir() . '/irboard-boot-' . bin2hex(random_bytes(6));
        foreach (['config/theme', 'routes', 'app/Http/Routes/V1', 'app/Http/Routes/V2', 'app/Models', 'bootstrap/cache', 'vendor/composer'] as $dir) {
            mkdir($this->base . '/' . $dir, 0777, true);
        }
        $this->write('.env', "APP_NAME=Lab\nBOOT_TEST_COLOR=blue\n");
        $this->write('config/app.php', "<?php return ['name' => env('BOOT_TEST_COLOR', 'none')];");
        $this->write('routes/web.php', '<?php // routes');
        $this->write('bootstrap/app.php', '<?php // app');
        $this->write('vendor/composer/installed.php', '<?php return [];');
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_ENV] = $this->environment;
        $this->remove($this->base);
        parent::tearDown();
    }

    private function remove(string $dir): void
    {
        foreach (scandir($dir) as $name) {
            if ($name === '.' || $name === '..') continue;
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $this->remove($path) : unlink($path);
        }
        rmdir($dir);
    }

    /** Writes a file as if a second or more had passed since the last one. */
    private function write(string $path, string $content): void
    {
        $file = $this->base . '/' . $path;
        $new = !is_file($file);
        file_put_contents($file, $content);
        $this->clock += 10;
        touch($file, $this->clock);
        if ($new) touch(dirname($file), $this->clock);
        clearstatcache();
    }

    private function open(int $later = 0): BootCache
    {
        clearstatcache();
        // Years after the files were written, so that they count as settled.
        return new BootCache($this->base, self::NOW + $later);
    }

    private function routes(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add(new Route(['GET', 'HEAD'], 'first/{id}', ['uses' => 'App\\First@show', 'controller' => 'App\\First@show']));
        return $routes;
    }

    /** One request that found no valid cache: loads the configuration and builds the cache. */
    private function build(array $config, int $later = 0): bool
    {
        $cache = $this->open($later);
        if (!$cache->begin()) return false;
        $env = $_ENV['BOOT_TEST_COLOR'] ?? null;
        $_ENV['BOOT_TEST_COLOR'] = 'blue'; // as Dotenv leaves it
        include $this->base . '/config/app.php';
        $cache->capture($config);
        $cache->store($this->routes());
        if ($env === null) unset($_ENV['BOOT_TEST_COLOR']);
        return true;
    }

    public function testItGivesBackExactlyTheConfigurationAndRoutesItWasBuiltFrom(): void
    {
        $config = ['app' => ['name' => 'blue', 'rate' => 0.1, 'none' => null, 'list' => [1, '2', true]], 'v2board' => ['server_token' => "quote ' and \\ slash"]];
        $this->assertNull($this->open()->config());
        $this->assertFalse(is_file($this->open()->configPath()), 'without a cache Laravel must load the files');
        $this->assertTrue($this->build($config));
        $cache = $this->open();
        $this->assertSame($config, $cache->config());
        $this->assertNotNull($cache->id());
        $this->assertSame($config, include $cache->configPath());
        $this->assertStringContainsString("CompiledRoutes::install(app('router'), ", file_get_contents($cache->routesPath()));
        $this->assertStringContainsString('App\\\\First@show', file_get_contents($cache->routesPath()));
        $this->assertFalse($cache->begin(), 'a valid cache is not built again');
        // The secrets of .env are repeated in it.
        $this->write('.env', "APP_NAME=Lab\n");
        chmod($this->base . '/.env', 0600);
        $this->assertTrue($this->build($config));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->open()->configPath())), -4));
    }

    public function changes(): array
    {
        return [
            'a setting edited' => ['config/app.php', "<?php return ['name' => 'red'];"],
            'the same length' => ['config/app.php', "<?php return ['name' => env('BOOT_TEST_COLOR', 'null')];"],
            '.env edited' => ['.env', "APP_NAME=Lab\nBOOT_TEST_COLOR=red\n"],
            'a new config file' => ['config/v2board.php', '<?php return [];'],
            'a new theme' => ['config/theme/other.php', '<?php return [];'],
            'a route file edited' => ['routes/web.php', '<?php // other routes'],
            'a new route class' => ['app/Http/Routes/V1/NewRoute.php', '<?php'],
            'dependencies installed' => ['vendor/composer/installed.php', '<?php return [1];'],
            'packages discovered' => ['bootstrap/cache/packages.php', '<?php return [];'],
        ];
    }

    /** @dataProvider changes */
    public function testAnyChangedSourceTurnsItOffAtOnce(string $path, string $content): void
    {
        $this->assertTrue($this->build(['app' => ['name' => 'blue']]));
        $this->assertNotNull($this->open()->id());
        $this->write($path, $content);
        $cache = $this->open();
        $this->assertNull($cache->id());
        $this->assertNull($cache->config());
        $this->assertFalse(is_file($cache->configPath()));
        $this->assertFalse(is_file($cache->routesPath()));
        $this->assertTrue($this->build(['app' => ['name' => 'after']]));
        $this->assertSame(['app' => ['name' => 'after']], $this->open()->config());
    }

    public function testItIsNotBuiltFromFilesThatChangedAMomentAgo(): void
    {
        // Two changes within one second leave the same file times. Built in
        // between, the cache would keep the first of them for good.
        clearstatcache();
        $changed = filectime($this->base . '/config/app.php');
        $justNow = new BootCache($this->base, $changed + 1);
        $this->assertFalse($justNow->begin());
        $later = new BootCache($this->base, $changed + 60);
        $this->assertTrue($later->begin());
    }

    public function testOnlyOneRequestBuildsIt(): void
    {
        $first = $this->open();
        $this->assertTrue($first->begin());
        $this->assertFalse($this->open()->begin());
        $first->capture(['app' => []]);
        $first->store($this->routes());
        $this->assertNotNull($this->open()->id());
    }

    public function testAVariableOfTheProcessItselfWinsOverTheFile(): void
    {
        $this->assertTrue($this->build(['app' => ['name' => 'blue']]));
        $this->assertNotNull($this->open()->id());
        // env() prefers it to .env, and no file shows that it changed.
        $_SERVER['BOOT_TEST_COLOR'] = 'green';
        $this->assertNull($this->open()->id());
        $this->assertFalse($this->open()->begin(), 'nor is it built over and over');
        unset($_SERVER['BOOT_TEST_COLOR']);
        $this->assertNotNull($this->open()->id());
    }

    public function testItCanBeTurnedOff(): void
    {
        $cache = $this->open();
        $this->assertTrue($cache->begin());
        $_ENV['BOOT_CACHE'] = 'false'; // read from .env after begin()
        $cache->capture(['app' => []]);
        $cache->store($this->routes());
        unset($_ENV['BOOT_CACHE']);
        $this->assertNull($this->open()->id());
        $this->assertFalse($this->open()->begin(), 'not tried again until something changes');
        $this->write('.env', "APP_NAME=Lab\n");
        $this->assertTrue($this->build(['app' => []]));
        $this->assertNotNull($this->open()->id());
    }

    public function testAConfigurationThatCannotBeWrittenDownIsLeftToLaravel(): void
    {
        $this->assertTrue($this->build(['app' => ['callback' => function () { return 1; }]]));
        $this->assertNull($this->open()->id());
        $this->assertFalse($this->open()->begin());
    }

    public function testARequestThatDiedWhileBuildingLeavesNothingBehind(): void
    {
        $cache = $this->open();
        $this->assertTrue($cache->begin());
        unset($cache); // exit() before the response was finished
        $this->assertNull($this->open()->id());
        $this->assertTrue($this->build(['app' => []]));
        $this->assertNotNull($this->open()->id());
    }

    public function testClearingStopsItsUseWithoutPullingFilesFromUnderARunningRequest(): void
    {
        $this->assertTrue($this->build(['app' => ['name' => 'blue']]));
        $running = $this->open();
        BootCache::forget($this->base);
        $this->assertNull($this->open()->id());
        $this->assertTrue(is_file($running->configPath()), 'a request that began before the clearing loads its configuration after it');
        $this->assertSame(['app' => ['name' => 'blue']], $running->config());
        $this->assertTrue($this->build(['app' => ['name' => 'blue']]));
        $this->assertNotNull($this->open()->id());
    }

    public function testASavedSettingReplacesTheConfigurationAndKeepsTheRoutes(): void
    {
        $this->assertTrue($this->build(['app' => ['name' => 'blue']]));
        $first = $this->open();
        $inode = fileinode($first->routesPath());
        $this->write('config/v2board.php', '<?php return [];');
        $this->assertTrue($this->build(['app' => ['name' => 'blue'], 'v2board' => []]));
        $second = $this->open();
        $this->assertNotSame($first->id(), $second->id());
        $this->assertNotSame($first->configPath(), $second->configPath());
        $this->assertSame($first->routesPath(), $second->routesPath());
        clearstatcache();
        $this->assertSame($inode, fileinode($second->routesPath()), 'half a megabyte is not written and compiled again for it');
        $this->assertTrue(is_file($first->configPath()), 'the old one stays for requests that began before');
    }

    public function testADeletedCacheFileIsWrittenAgain(): void
    {
        $this->assertTrue($this->build(['app' => []]));
        unlink($this->open()->configPath());
        clearstatcache();
        $this->assertNull($this->open()->id());
        $this->assertTrue($this->build(['app' => []]));
        $this->assertSame(['app' => []], $this->open()->config());
    }
}
