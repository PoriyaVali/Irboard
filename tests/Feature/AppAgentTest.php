<?php

namespace Tests\Feature;

use App\Services\Agent\Agent;
use App\Services\Agent\AppAgent;
use App\Services\MusicFiles;
use App\Services\StoreCatalog;
use App\Services\StoreFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Concerns\LittleSite;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * The apps agent against a real little web site, with real installers
 * (tests/fixtures/agent): what gets into the store, what replaces what is
 * there, and what never does without an admin.
 */
class AppAgentTest extends TestCase
{
    use PanelFixtures;
    use LittleSite;

    private const PANEL = 'https://panel.example';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_music_section', 'v2_music_track', 'v2_music_section_track', 'v2_music_download',
            'v2_music_like', 'v2_music_day', 'v2_music_setting', 'v2_agent_source', 'v2_agent_item', 'v2_agent_setting', 'v2_log']);
        DB::statement('CREATE UNIQUE INDEX a_mark ON v2_agent_item (source_id, mark)');
        DB::statement('CREATE UNIQUE INDEX a_setting ON v2_agent_setting (name)');
        $this->dir = sys_get_temp_dir() . '/agent-' . bin2hex(random_bytes(6));
        config(['music.dir' => $this->dir . '/public', 'music.incoming' => $this->dir . '/incoming', 'agent.files_dir' => $this->dir . '/app-files',
            'agent.store_file' => $this->dir . '/store/apps.json', 'v2board.app_url' => self::PANEL, 'mirror.sync_secret' => 'between us']);
        $this->openSite();
        Agent::keep('tidied_at', time());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function installer(string $name): string
    {
        return file_get_contents(base_path("tests/fixtures/agent/$name"));
    }

    /** Puts one of the sample installers at [uri], under the name the site gives it. */
    private function offer(string $uri, string $name, array $more = []): string
    {
        return $this->serveFile($uri, $this->installer($name), str_ends_with($name, '.apk') ? 'application/vnd.android.package-archive' : 'application/x-msdownload', $more);
    }

    private function source(array $input): object
    {
        return DB::table('v2_agent_source')->find(Agent::saveSource(['kind' => 'app'] + $input));
    }

    private function items(string ...$fields): array
    {
        return DB::table('v2_agent_item')->orderBy('id')->get($fields ?: ['name', 'state'])->map(fn ($row) => array_values((array)$row))->all();
    }

    /** One item as an admin sees it. */
    private function shown(int $id): array
    {
        return AppAgent::describe([DB::table('v2_agent_item')->find($id)])[0];
    }

    /** The store's apps as [platform, name, version]. */
    private function store(): array
    {
        return array_map(fn ($one) => [$one[0], $one[1]['name'], $one[1]['version']], StoreCatalog::apps(StoreCatalog::load()));
    }

    private function kept(): array
    {
        $files = array_map(fn ($path) => basename($path), glob($this->dir . '/app-files/f/*/*') ?: []);
        sort($files);
        return $files;
    }

    /** A day later the source is looked at again. */
    private function nextDay(): void
    {
        DB::table('v2_agent_source')->update(['next_at' => 0]);
        DB::table('v2_agent_item')->update(['done_at' => DB::raw('done_at - 86400')]);
        Agent::work(60);
    }

    private function appPage(string $apk, ?string $exe = null, string $version = '1.2.0'): string
    {
        return $this->html("دانلود ساعت همراه $version – ساعت و زنگ برای اندروید",
            "<article><h1>ساعت همراه</h1><p>توضیح</p><a href=\"$apk\">دانلود نسخهٔ اندروید</a>" . ($exe ? " <a href=\"$exe\">دانلود نسخهٔ ویندوز</a>" : '') . '</article>',
            '<meta name="description" content="ساعتی ساده با زنگ و زمان‌سنج.">');
    }

    // ── One app ────────────────────────────────────────────────────────────

    public function testAnAppsPageGivesItsInstallersAndAnAdminSaysYes()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->offer('/dl/messenger-setup-5.8.3.exe', 'messenger-5.8.3.exe');
        $address = $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk', '/dl/messenger-setup-5.8.3.exe'));
        $this->assertSame([2, 'app', ['ساعت همراه (اندروید)', 'ساعت همراه (ویندوز)']], array_values(array_intersect_key($this->appTest($address), ['found' => 1, 'how' => 1, 'names' => 1])));

        $this->source(['address' => $address]);
        Agent::work(60);
        $this->assertSame([['ساعت همراه', 'waiting'], ['Test Messenger', 'waiting']], $this->items());
        $this->assertSame([], $this->store(), 'nothing without an admin');
        $clock = $this->shown(1);
        $this->assertSame(['ir.example.clock', '1.2.0', 12914, 24, null], [$clock['app']['package'], $clock['app']['version'], $clock['app']['size'], $clock['app']['needs'], $clock['replaces']]);
        $this->assertSame(hash('sha256', $this->installer('clock-1.2.0.apk')), $clock['app']['hash']);
        $this->assertSame('Test Company Ltd', $this->shown(2)['app']['signer']);

        $this->assertSame(2, Agent::accept([1, 2]));
        $this->assertSame([['android', 'ساعت همراه', '1.2.0'], ['windows', 'Test Messenger', '5.8.3']], $this->store());
        [[, $app], [, $program]] = StoreCatalog::apps(StoreCatalog::load());
        $this->assertSame('ساعتی ساده با زنگ و زمان‌سنج.', $app['description']);
        $this->assertSame(['clock-android', '13 KB'], [$app['id'], $app['size']]);
        // What people download is the very file that was checked, from the panel, under a name that tells what it is.
        $this->assertMatchesRegularExpression('#^' . self::PANEL . '/app-files/f/[0-9a-f]{40}/clock-1\.2\.0\.apk$#', $app['downloadUrl']);
        $this->assertSame($this->installer('clock-1.2.0.apk'), file_get_contents(StoreFiles::root() . '/' . StoreFiles::named($app['downloadUrl'])));
        $this->assertSame([144, 144], array_slice(getimagesize(StoreFiles::root() . '/' . StoreFiles::named($app['icon'])), 0, 2));
        $this->assertSame([48, 48], array_slice(getimagesize(StoreFiles::root() . '/' . StoreFiles::named($program['icon'])), 0, 2));
        $given = StoreCatalog::forApp()['apps'];
        $this->assertSame([['android'], ['windows']], array_column($given, 'platforms'));
        $this->assertSame([], glob($this->dir . '/incoming/agent-app-*'));
    }

    private function appTest(string $address): array
    {
        return Agent::test(['kind' => 'app', 'address' => $address]);
    }

    public function testANewVersionOfTheSamePeopleReplacesTheOldOneByItself()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $address = $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk'));
        $this->source(['address' => $address]);
        Agent::work(60);
        Agent::accept([1]);
        // An admin's own words about it stay.
        $data = StoreCatalog::load();
        $data['categories'][0]['apps'][0] = ['name' => 'ساعت من', 'description' => 'توضیح من', 'order' => 7] + $data['categories'][0]['apps'][0];
        StoreCatalog::save($data);

        $this->asked();
        $this->nextDay();
        $this->assertSame(['/clock/', '/dl/clock-1.2.0.apk'], array_column($this->asked(), 'uri'), 'the page once, and the file only asked about');
        $this->assertSame([['added']], $this->items('state'));

        $this->offer('/dl/clock-1.3.0.apk', 'clock-1.3.0.apk');
        $this->serve('/clock/', $this->appPage('/dl/clock-1.3.0.apk', null, '1.3.0'));
        $this->nextDay();
        $this->assertSame([['android', 'ساعت من', '1.3.0']], $this->store());
        $app = StoreCatalog::apps(StoreCatalog::load())[0][1];
        $this->assertSame(['توضیح من', 7], [$app['description'], $app['order']]);
        $this->assertStringEndsWith('/clock-1.3.0.apk', $app['downloadUrl']);
        $this->assertSame('added', $this->items('state')[0][0]);

        // The old file stays for whoever is downloading it, and goes after a while.
        $this->assertSame(['clock-1.2.0.apk', 'clock-1.3.0.apk'], $this->kept());
        foreach (glob($this->dir . '/app-files/f/*/*') as $file) touch($file, time() - 3 * 86400);
        StoreFiles::clean(AppAgent::waiting());
        $this->assertSame(['clock-1.3.0.apk'], $this->kept());

        // A site that goes back to the old version changes nothing.
        $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk'));
        $this->nextDay();
        $this->assertSame([['android', 'ساعت من', '1.3.0']], $this->store());
        $this->assertSame(['clock-1.3.0.apk'], $this->kept());
    }

    public function testAFileSignedByOthersNeverReplacesAnAppByItself()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->source(['address' => $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk')), 'auto' => true]);
        Agent::work(60);
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store(), 'this source publishes by itself');

        $this->offer('/dl/clock-1.3.0.apk', 'clock-1.3.0-other-signer.apk');
        $this->serve('/clock/', $this->appPage('/dl/clock-1.3.0.apk'));
        $this->nextDay();
        $this->assertSame([['waiting', 'امضای این نسخه با نسخهٔ قبلی فرق دارد؛ شاید دست‌کاری شده باشد']], $this->items('state', 'note'));
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store());
        $this->assertSame('1.2.0', $this->shown(1)['replaces']);

        // Refused: the store keeps its version, the file goes, and the same one is not offered again.
        Agent::refuse([1]);
        $this->assertSame([['added', null]], $this->items('state', 'note'));
        $this->assertSame(['clock-1.2.0.apk'], $this->kept());
        $this->nextDay();
        $this->assertSame([['added', null]], $this->items('state', 'note'));
        // The right one, once it is there, is taken at once.
        $this->offer('/dl/clock-1.3.0.apk', 'clock-1.3.0.apk');
        $this->nextDay();
        $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store());
    }

    public function testANewVersionOfAWindowsProgramWaits()
    {
        $this->offer('/dl/setup.exe', 'messenger-5.8.3.exe');
        $this->source(['address' => $this->serve('/m/', $this->html('Test Messenger', '<a href="/dl/setup.exe">Download for Windows</a>')), 'options' => ['platforms' => ['windows']]]);
        Agent::work(60);
        Agent::accept([1]);
        $this->offer('/dl/setup.exe', 'messenger-5.9.0.exe');
        $this->nextDay();
        $this->assertSame(['waiting', null], $this->items('state', 'note')[0]);
        $this->assertSame([['windows', 'Test Messenger', '5.8.3']], $this->store());
        Agent::accept([1]);
        $this->assertSame([['windows', 'Test Messenger', '5.9']], $this->store());
        // The unsigned build of the same version is no news.
        $this->offer('/dl/setup.exe', 'messenger-5.9.0-unsigned.exe');
        $this->nextDay();
        $this->assertSame('added', $this->items('state')[0][0]);
    }

    public function testAProjectOnGitHubGivesEachPhoneItsOwnFile()
    {
        config(['agent.github_api' => self::$site . '/api']);
        $asset = fn ($name, $file) => ['name' => $name, 'browser_download_url' => $this->offer("/release/$name", $file)];
        $this->serveFile('/face.png', $this->picture(300, 300), 'image/png');
        $this->serve('/api/repos/someone/clock', ['body' => json_encode(['name' => 'clock', 'description' => 'A clock', 'owner' => ['avatar_url' => self::$site . '/face.png']]), 'type' => 'application/json']);
        $this->serve('/api/repos/someone/clock/releases/latest', ['type' => 'application/json', 'body' => json_encode(['tag_name' => 'v1.3.0', 'html_url' => 'https://github.com/someone/clock/releases/tag/v1.3.0', 'assets' => [
            ['name' => 'checksums.txt', 'browser_download_url' => self::$site . '/release/checksums.txt'],
            $asset('clock-1.3.0-armeabi-v7a.apk', 'clock-1.3.0-armeabi-v7a.apk'),
            $asset('clock-1.3.0-arm64-v8a.apk', 'clock-1.3.0-arm64-v8a.apk'),
            $asset('clock-1.3.0-universal.apk', 'clock-1.3.0-universal.apk'),
        ]])]);
        $this->source(['address' => 'https://github.com/someone/clock', 'auto' => true]);
        Agent::work(60);
        $this->assertSame([['ساعت همراه', 'added']], $this->items());
        $app = StoreCatalog::forApp()['apps'][0];
        $this->assertStringEndsWith('/clock-1.3.0.apk', $app['url']);
        $this->assertSame(['arm64-v8a', 'armeabi-v7a'], array_keys($app['urls']));
        $this->assertStringEndsWith('/clock-1.3.0-arm64-v8a.apk', $app['urls']['arm64-v8a']);
        $this->assertCount(4, StoreFiles::used(), 'three installers and a picture');
        $this->assertSame(['clock-1.3.0-arm64-v8a.apk', 'clock-1.3.0-armeabi-v7a.apk', 'clock-1.3.0.apk'], $this->kept());

        // An admin who edits the entry does not lose them; one who gives another download does.
        $admin = $this->admin();
        $entry = StoreCatalog::apps(StoreCatalog::load())[0][1];
        $save = ['category' => 'android', 'name' => 'ساعت'] + array_diff_key($entry, ['urls' => 1]);
        $this->withHeaders($admin)->postJson($this->storeRoute('saveApp'), $save)->assertOk();
        $this->assertCount(2, StoreCatalog::forApp()['apps'][0]['urls']);
        $this->withHeaders($admin)->postJson($this->storeRoute('saveApp'), ['downloadUrl' => 'https://example.com/other.apk'] + $save)->assertOk();
        $this->assertArrayNotHasKey('urls', StoreCatalog::forApp()['apps'][0]);
    }

    private function picture(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        return ob_get_clean();
    }

    private function admin(): array
    {
        $user = $this->makeUser(['is_admin' => 1]);
        $token = 'apps-' . bin2hex(random_bytes(16));
        Cache::put(\App\Services\AuthService::authCacheKey($token), $user->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
        return ['authorization' => $token];
    }

    private function storeRoute(string $action): string
    {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->getActionName() === 'App\\Http\\Controllers\\V1\\Admin\\AppStoreController@' . $action) return '/' . $route->uri();
        }
        $this->fail("no store route $action");
    }

    // ── Many apps ──────────────────────────────────────────────────────────

    public function testAListIsShownToTheAdminWhoChoosesFromIt()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->serve('/app/clock-120/', $this->appPage('/dl/clock-1.2.0.apk'));
        $this->serve('/app/radio-55/', $this->html('رادیو', '<p>هنوز نیامده</p>'));
        $address = $this->serve('/apps/', $this->html('برنامه‌های اندروید', '<div class="list">
            <a href="/app/clock-120/"><img data-src="/pictures/clock.png" src="data:image/gif;base64,R0lGOD"><h2>دانلود ساعت همراه 1.2.0 – زنگ</h2></a>
            <a href="/app/radio-55/"><h2>دانلود رادیو 5.5 – رادیو</h2></a></div>'));
        $source = $this->source(['address' => $address]);
        Agent::work(60);
        $this->assertSame([['ساعت همراه', 'offered'], ['رادیو', 'offered']], $this->items());
        $this->assertSame([], $this->kept(), 'nothing is downloaded that nobody asked for');
        $this->assertSame(['links', 2], [Agent::unpack(DB::table('v2_agent_source')->find($source->id)->state)['mode'], Agent::items('app', ['state' => 'waiting'])['total']]);

        // Chosen: that was the admin's word, and it goes straight into the store.
        Agent::accept([1]);
        Agent::work(60);
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store());
        $this->assertSame(['opened', 'offered', 'added'], array_column($this->items('state'), 0));
        Agent::accept([2]);
        Agent::work(60);
        $this->assertSame(['failed', 'در این صفحه فایل نصبی برنامه پیدا نشد'], $this->items('state', 'note')[1]);
    }

    public function testTheSiteIsSearchedForAWantedApp()
    {
        $this->offer('/get/clock', 'clock-1.2.0.apk', ['headers' => ['Content-Disposition: attachment; filename="Clock_1.2.0.apk"']]);
        // The page has no file by name, only a button.
        $this->serve('/clock/', $this->html('دانلود ساعت همراه', '<a href="/get/clock">دانلود رایگان</a> <a href="/other/">دانلود رادیو</a>'));
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>x</title><item><title>دانلود ساعت همراه</title><link>' . self::$site . '/clock/</link></item></channel></rss>']);
        $this->source(['address' => self::$site . '/apps/', 'enabled' => true]);
        $this->source(['wanted' => "ساعت همراه\nبرنامه‌ای که نیست"]);
        Agent::work(60);
        $this->assertSame([['ساعت همراه', 'opened'], ['برنامه‌ای که نیست', 'missing'], ['ساعت همراه', 'waiting']], $this->items());
        $this->assertSame([], $this->store(), 'a name found by searching is looked at first');
    }

    public function testTheSameAppFromTwoPlacesIsInTheStoreOnce()
    {
        $this->offer('/a/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->offer('/b/clock-1.3.0.apk', 'clock-1.3.0.apk');
        $this->source(['wanted' => $this->serve('/one/', $this->appPage('/a/clock-1.2.0.apk')), 'auto' => true]);
        $this->source(['wanted' => $this->serve('/two/', $this->appPage('/b/clock-1.3.0.apk')), 'auto' => true]);
        Agent::work(60);
        $this->assertSame(['opened', 'opened', 'added', 'duplicate'], array_column($this->items('state'), 0));
        $this->assertCount(1, $this->store());
    }

    public function testAnEntryAnAdminMadeByHandIsTakenOverOnlyWithTheAdminsWord()
    {
        $data = StoreCatalog::place(StoreCatalog::load(), 'android', '🤖 اندروید', ['id' => 'clock', 'name' => 'ساعت همراه', 'description' => 'خودم نوشتم', 'icon' => 'https://example.com/i.png',
            'version' => '1.0', 'size' => '3 MB', 'downloadUrl' => 'https://example.com/clock.apk', 'order' => 2]);
        StoreCatalog::save($data);
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->source(['address' => $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk')), 'auto' => true]);
        Agent::work(60);
        $this->assertSame(['waiting', '«ساعت همراه» در فروشگاه هست؛ با تأیید شما لینک و نسخهٔ آن عوض می‌شود'], $this->items('state', 'note')[0]);
        Agent::accept([1]);
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store());
        $app = StoreCatalog::apps(StoreCatalog::load())[0][1];
        $this->assertSame(['clock', 'خودم نوشتم', 'https://example.com/i.png', 2], [$app['id'], $app['description'], $app['icon'], $app['order']]);
        $this->assertSame('android/clock', $this->items('app_id')[0][0]);
    }

    public function testAnAppWhoseSourceIsAddedAgainIsNotInTheStoreTwice()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $input = ['address' => $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk'))];
        $first = $this->source($input);
        Agent::work(60);
        Agent::accept([1], ['name' => 'زمان من', 'description' => 'توضیح من']);
        Agent::dropSource((int)$first->id);
        // The same file: it only is looked after again, without a question.
        // The one in the store stays as it is, its folder may be somebody else's.
        $there = fn () => fileinode(StoreFiles::root() . '/' . array_key_first(StoreFiles::used()));
        $before = $there();
        $second = $this->source($input);
        Agent::work(60);
        clearstatcache();
        $this->assertSame($before, $there());
        $this->assertSame([], glob(MusicFiles::incoming() . '/*') ?: [], 'nothing is left of the download');
        $this->assertSame([['زمان من', 'added', null, 'android/clock-android']], $this->items('name', 'state', 'note', 'app_id'));
        $this->assertSame([['android', 'زمان من', '1.2.0']], $this->store());
        $this->assertSame('توضیح من', StoreCatalog::apps(StoreCatalog::load())[0][1]['description']);
        $this->assertSame(['clock-1.2.0.apk'], $this->kept());

        // With a newer one meanwhile the admin is asked, and told when others signed it.
        Agent::dropSource((int)$second->id);
        $this->offer('/dl/clock-1.3.0.apk', 'clock-1.3.0-other-signer.apk');
        $this->serve('/clock/', $this->appPage('/dl/clock-1.3.0.apk', null, '1.3.0'));
        $this->source($input + ['auto' => true]);
        Agent::work(60);
        [[$state, $note]] = $this->items('state', 'note');
        $this->assertSame('waiting', $state);
        $this->assertStringStartsWith('«زمان من» در فروشگاه هست؛ با تأیید شما', $note);
        $this->assertStringContainsString('امضای این نسخه با نسخهٔ قبلی فرق دارد', $note);
        $this->assertSame([['android', 'زمان من', '1.2.0']], $this->store());
        $this->offer('/dl/clock-1.3.0.apk', 'clock-1.3.0.apk');
        Agent::refuse([DB::table('v2_agent_item')->value('id')]);
        Agent::again([DB::table('v2_agent_item')->value('id')]);
        Agent::work(60);
        $this->assertStringNotContainsString('امضا', $this->items('note')[0][0]);
        Agent::accept([DB::table('v2_agent_item')->value('id')]);
        $this->assertSame([['android', 'زمان من', '1.3.0']], $this->store());
    }

    public function testAnInstallerThatDoesNotSayWhatItIsIsNobodysTwin()
    {
        $msi = fn (string $what) => "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat($what, 500);
        $page = fn (string $path, string $title, string $file) => $this->serve($path, $this->html($title, "<a href=\"$file\">Download for Windows</a>"));
        $this->serveFile('/dl/one.msi', $msi('one'), 'application/x-msi');
        $this->serveFile('/dl/two.msi', $msi('two'), 'application/x-msi');
        $this->serveFile('/dl/copy.msi', $msi('one'), 'application/x-msi');
        $this->offer('/dl/setup.exe', 'messenger-5.8.3.exe');
        foreach ([$page('/one/', 'First Tool', '/dl/one.msi'), $page('/m/', 'Test Messenger', '/dl/setup.exe'), $page('/two/', 'Second Tool', '/dl/two.msi'), $page('/copy/', 'Third Tool', '/dl/copy.msi')] as $address) {
            $this->source(['address' => $address, 'options' => ['platforms' => ['windows']]]);
        }
        Agent::work(60);
        $this->assertSame([['First Tool', 'waiting'], ['Test Messenger', 'waiting'], ['Second Tool', 'waiting'], ['Third Tool', 'duplicate']], $this->items());
    }

    public function testAnAppDeletedFromTheStoreStaysAway()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->source(['address' => $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk')), 'auto' => true]);
        Agent::work(60);
        $this->withHeaders($this->admin())->postJson($this->storeRoute('deleteApp'), ['category' => 'android', 'app_id' => StoreCatalog::apps(StoreCatalog::load())[0][1]['id']])->assertOk();
        $this->nextDay();
        $this->nextDay();
        $this->assertSame([['rejected', 'از فروشگاه حذف شده است و دیگر دنبال نمی‌شود']], $this->items('state', 'note'));
        $this->assertSame([], $this->store());
        // Unless an admin asks for it once more.
        Agent::again([1]);
        Agent::work(60);
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store());
    }

    // ── Trouble ────────────────────────────────────────────────────────────

    public function testWhatIsNoInstallerNeverGetsIn()
    {
        $this->serve('/dl/clock.apk', ['body' => '<html>please wait</html>', 'type' => 'application/vnd.android.package-archive']);
        $this->offer('/dl/page.apk', 'messenger-5.8.3.exe');
        $this->serve('/dl/web.apk', ['body' => $this->html('خرید', 'باید بخرید'), 'type' => 'text/html']);
        $this->source(['wanted' => implode("\n", [self::$site . '/dl/clock.apk', self::$site . '/dl/page.apk', self::$site . '/dl/web.apk']), 'auto' => true, 'options' => ['platforms' => ['android']]]);
        Agent::work(60);
        $this->assertSame([], $this->store());
        $failed = array_filter($this->items('state'), fn ($i) => $i[0] === 'failed');
        $this->assertCount(3, $failed);
        $this->assertSame([], $this->kept());
    }

    public function testALargeFileThatBreaksOffIsGoneOnWithAndTheStoreKeepsItsVersionMeanwhile()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->source(['address' => $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk'))]);
        Agent::work(60);
        Agent::accept([1]);
        $this->serve('/dl/clock-1.3.0.apk', ['status' => 502]);
        $this->serve('/clock/', $this->appPage('/dl/clock-1.3.0.apk'));
        $this->nextDay();
        $this->assertSame([['added', 'سایت خطا داد (502)']], $this->items('state', 'note'));
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store());
        $this->offer('/dl/clock-1.3.0.apk', 'clock-1.3.0.apk', ['cut' => 6000]);
        $this->asked();
        DB::table('v2_agent_item')->update(['next_at' => time() - 1]);
        Agent::work(60);
        $this->assertContains('bytes=6000-', array_column($this->asked(), 'range'));
        $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store());
        $this->assertSame([['added', null]], $this->items('state', 'note'));
    }

    // ── The server in Iran ─────────────────────────────────────────────────

    public function testTheServerInIranHandsTheFilesOutOnceItSaysSo()
    {
        $this->offer('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->source(['address' => $this->serve('/clock/', $this->appPage('/dl/clock-1.2.0.apk')), 'auto' => true]);
        Agent::work(60);
        $ask = fn (array $headers, string $rev = '') => $this->withHeaders($headers + ['x-mirror-secret' => 'between us'])->getJson("/api/v1/mirror/apps?rev=$rev");
        $this->getJson('/api/v1/mirror/apps')->assertStatus(403);
        $list = $ask([])->assertOk()->json('data');
        $this->assertCount(2, $list['files']);
        foreach ($list['files'] as $name => $size) {
            $this->assertSame(filesize(StoreFiles::root() . "/$name"), $size);
            $this->assertStringContainsString(substr(hash_file('sha256', StoreFiles::root() . "/$name"), 0, 40), $name, 'a copy can be checked by its name');
        }
        $this->assertSame(['rev' => $list['rev']], $ask([], $list['rev'])->json('data'));
        $link = fn () => StoreCatalog::apps(StoreCatalog::load())[0][1]['downloadUrl'];
        $this->assertStringStartsWith(self::PANEL . '/app-files/f/', $link());

        $ask(['x-mirror-address' => 'https://iran.example'])->assertOk();
        $this->assertStringStartsWith('https://iran.example/app-files/f/', $link());
        $this->assertStringStartsWith('https://iran.example/app-files/i/', StoreCatalog::apps(StoreCatalog::load())[0][1]['icon']);
        $this->assertCount(2, StoreFiles::used());
        // Not heard of for days: the panel does it itself again.
        Agent::keep('relay_at', time() - 4 * 86400);
        Agent::keep('tidied_at', 0);
        Agent::work(5);
        $this->assertStringStartsWith(self::PANEL . '/app-files/f/', $link());
        $ask(['x-mirror-address' => 'http://not-safe.example'])->assertOk();
        $this->assertStringStartsWith(self::PANEL, $link());
    }

    // ── Smart Iranian & foreign app sites ──────────────────────────────────

    public function testIranianMultiCategorySiteModFilteringActionButtonsAndRefreshCookiesWork()
    {
        $this->offer('/dl/clock-mod-1.3.0.apk', 'clock-1.3.0-other-signer.apk');
        $this->offer('/real/clock-1.2.0.apk', 'clock-1.2.0.apk', ['need_cookie' => 'dl_ok=1']);
        $this->serve('/ticket/clock', [
            'body' => 'redirecting...',
            'headers' => ['Set-Cookie: dl_ok=1; Path=/', 'Refresh: 0; url=' . self::$site . '/real/clock-1.2.0.apk'],
        ]);
        $this->serve('/gate/clock', $this->html('در حال آماده سازی لینک', '<p>لطفا صبر کنید</p>', '<meta http-equiv="refresh" content="0;url=/ticket/clock">'));
        $this->serve('/mobile/clock-app/', $this->html(
            'سافت۹۸ | دانلود ساعت همراه ۱.۲.۰ برای اندروید',
            '<article><h1>ساعت همراه</h1>
                <a href="/dl/clock-mod-1.3.0.apk">دانلود نسخه مود شده</a>
                <a href="/dl/clock-obb.zip">دانلود فایل دیتا OBB</a>
                <button data-url="/gate/clock">دانلود با لینک مستقیم (سرور ایران)</button>
            </article>'
        ));

        $this->offer('/dl/messenger-crack.exe', 'messenger-5.9.0-unsigned.exe');
        $this->offer('/dl/messenger-5.8.3.exe', 'messenger-5.8.3.exe');
        $this->serve('/windows/messenger-pc/', $this->html(
            'دانلود Test Messenger 5.8.3 برای ویندوز',
            '<article><h1>Test Messenger</h1>
                <a href="/dl/messenger-crack.exe">دانلود کرک و فعالساز</a>
                <a href="/dl/messenger-5.8.3.exe">دانلود نسخه سالم ویندوز</a>
            </article>'
        ));

        $home = $this->serve('/iran-apps/', $this->html('مرجع دانلود ایرانی', '
            <article class="post"><h2><a href="/mobile/clock-app/">دانلود ساعت همراه ۱.۲.۰ برای اندروید</a></h2></article>
            <article class="post"><h2><a href="/windows/messenger-pc/">دانلود Test Messenger 5.8.3 برای ویندوز</a></h2></article>
        '));

        $this->source(['address' => $home]);
        Agent::work(60);
        $this->assertSame([['ساعت همراه', 'offered'], ['Test Messenger', 'offered']], $this->items());

        Agent::accept([1, 2]);
        Agent::work(60);
        $this->assertSame([['android', 'ساعت همراه', '1.2.0'], ['windows', 'Test Messenger', '5.8.3']], $this->store());
    }

    public function testGitHubRateLimitFallsBackToHtmlExpandedAssetsAndExternalReleaseLinksWork()
    {
        config(['agent.github_api' => self::$site . '/gh-api', 'agent.github_web' => self::$site . '/gh-web']);
        $this->serve('/gh-api/repos/someone/clock', ['status' => 403, 'body' => '{"message":"API rate limit exceeded"}', 'type' => 'application/json', 'headers' => ['X-RateLimit-Remaining: 0']]);
        $this->offer('/gh-web/someone/clock/releases/download/v1.3.0/clock-1.3.0.apk', 'clock-1.3.0.apk');
        $this->serve('/gh-web/someone/clock/releases/latest', ['to' => self::$site . '/gh-web/someone/clock/releases/tag/v1.3.0']);
        $this->serve('/gh-web/someone/clock/releases/tag/v1.3.0', $this->html('Release v1.3.0', '<p>Assets loading...</p>'));
        $this->serve('/gh-web/someone/clock/releases/expanded_assets/v1.3.0', '<ul><li><a href="/gh-web/someone/clock/releases/download/v1.3.0/clock-1.3.0.apk">clock-1.3.0.apk</a></li></ul>');

        // Official landing page links out to GitHub releases; GitHub API 403 triggers HTML expanded_assets fallback.
        $landing = $this->serve('/official-clock/', $this->html(
            'Clock Official Site',
            '<article><h1>Clock</h1><a href="https://github.com/someone/clock/releases">Download from GitHub</a></article>'
        ));
        $this->source(['address' => $landing, 'auto' => true]);
        Agent::work(60);

        $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store());
    }

    public function testGitLabCodebergFDroidSourceForgeAndRssFeedsWork()
    {
        config([
            'agent.gitlab_api' => self::$site . '/gl',
            'agent.codeberg_api' => self::$site . '/cb',
            'agent.fdroid_api' => self::$site . '/fd',
            'agent.sourceforge_web' => self::$site . '/sf',
        ]);

        // GitLab
        $glExe = $this->offer('/gl-files/messenger-5.8.3.exe', 'messenger-5.8.3.exe');
        $this->serve('/gl/projects/team/messenger', ['type' => 'application/json', 'body' => json_encode(['name' => 'Messenger', 'description' => 'Fast chat'])]);
        $this->serve('/gl/projects/team/messenger/releases', ['type' => 'application/json', 'body' => json_encode([
            ['tag_name' => 'v5.8.3', 'assets' => ['links' => [['name' => 'Windows installer', 'direct_asset_url' => $glExe]]]],
        ])]);

        // F-Droid
        $this->offer('/fd/repo/ir.example.clock_13.apk', 'clock-1.3.0.apk');
        $this->serve('/fd/api/v1/packages/ir.example.clock', ['type' => 'application/json', 'body' => json_encode([
            'packageName' => 'ir.example.clock',
            'suggestedVersionCode' => 13,
            'packages' => [['versionName' => '1.3.0', 'versionCode' => 13], ['versionName' => '1.2.0', 'versionCode' => 12]],
        ])]);

        // Codeberg
        $cbApk = $this->offer('/cb-files/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->serve('/cb/repos/dev/clock', ['type' => 'application/json', 'body' => json_encode(['name' => 'Clock', 'description' => 'Open clock'])]);
        $this->serve('/cb/repos/dev/clock/releases', ['type' => 'application/json', 'body' => json_encode([
            ['tag_name' => 'v1.2.0', 'assets' => [['name' => 'clock-1.2.0.apk', 'browser_download_url' => $cbApk]]],
        ])]);

        // SourceForge
        $sfExe = $this->offer('/sf-files/messenger-5.9.0.exe', 'messenger-5.9.0.exe');
        $this->serve('/sf/projects/testmsg/best_release.json', ['type' => 'application/json', 'body' => json_encode([
            'platform_releases' => ['windows' => ['filename' => '/v5.9.0/messenger-5.9.0.exe', 'url' => $sfExe]],
        ])]);

        $this->assertSame(1, $this->appTest('https://codeberg.org/dev/clock')['found']);
        $this->assertSame(1, $this->appTest('https://sourceforge.net/projects/testmsg/')['found']);

        $this->source(['address' => 'https://gitlab.com/team/messenger', 'auto' => true]);
        $this->source(['address' => 'https://f-droid.org/en/packages/ir.example.clock/', 'auto' => true]);
        Agent::work(60);
        $this->assertSame([['windows', 'Test Messenger', '5.8.3'], ['android', 'ساعت همراه', '1.3.0']], $this->store());

        // RSS feed of app pages
        $feedUrl = $this->serve('/apps-feed.xml', [
            'type' => 'application/rss+xml',
            'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>Apps</title>'
                . '<item><title>دانلود تلگرام ۱۱.۲.۰ برای اندروید</title><link>' . self::$site . '/p/tg/</link></item>'
                . '<item><title>دانلود وین رر ۷.۰۱ برای ویندوز</title><link>' . self::$site . '/p/rar/</link></item>'
                . '</channel></rss>',
        ]);
        $feedCheck = $this->appTest($feedUrl);
        $this->assertSame([2, 'feed', ['تلگرام', 'وین رر']], [$feedCheck['found'], $feedCheck['how'], $feedCheck['names']]);
    }

    public function testFarsroidStyleMostDownloadedChartWithSecureJsonAndAjaxDownloadBoxWorks()
    {
        // #1 on chart: Mod-only app (no clean APK) -> multi-probe must NOT abort the chart!
        $this->offer('/ap/ModOnly-1.0-Mod(www.Farsroid.com).apk', 'clock-1.3.0-other-signer.apk');
        $this->serve('/mod-only-game/', $this->html('دانلود ModOnly 1.0 – بازی مود شده', '<article><a href="/ap/ModOnly-1.0-Mod(www.Farsroid.com).apk">دانلود نسخه مود شده</a></article>'));

        // #2 on chart: Farsroid 2026 chunked Base64 #secure-json [data-j] with Mod + Universal ("بدون مود") + arm64 + older version.
        $modUrl = $this->offer('/ap/Clock-1.3.0-Mod(www.Farsroid.com).apk', 'clock-1.3.0-other-signer.apk');
        $uniUrl = $this->offer('/ap/Clock-1.3.0-Universal(www.Farsroid.com).apk', 'clock-1.3.0-universal.apk');
        $arm64Url = $this->offer('/ap/Clock-1.3.0-arm64-v8a(www.Farsroid.com).apk', 'clock-1.3.0-arm64-v8a.apk');
        $oldUrl = $this->offer('/ap/Clock-1.2.0(www.Farsroid.com).apk', 'clock-1.2.0.apk');
        $securePayload = base64_encode(json_encode([
            ['url' => $modUrl, 'title' => 'دانلود فایل نصبی نسخه مود شده'],
            ['url' => $uniUrl, 'title' => 'دانلود فایل نصبی اصلی (بدون مود) نسخه Universal'],
            ['url' => $arm64Url, 'title' => 'دانلود فایل نصبی اصلی (بدون مود) نسخه Arm64-v8a'],
            ['url' => $oldUrl, 'title' => 'دانلود نسخه قدیمی 1.2.0'],
        ], JSON_UNESCAPED_UNICODE));
        $chunks = implode('', array_map(fn ($p) => '<span data-j="' . $p . '"></span>', str_split($securePayload, 45)));
        $this->serve('/clock-app/', $this->html(
            'Clock 1.3.0 -برنامه ساعت همراه مخصوص اندروید',
            '<article><h1>ساعت همراه</h1><section class="downloadbox"><div id="secure-json">' . $chunks . '</div></section></article>'
        ));

        // #3 on chart: single-word root slug using WordPress AJAX download box (/api/download-box/?post_id=...).
        $exeUrl = $this->offer('/win/Messenger-5.8.3(www.Farsroid.com).exe', 'messenger-5.8.3.exe');
        $this->serve('/api/download-box/', [
            'type' => 'application/json',
            'body' => json_encode(['data' => ['content' => '<ul class="download-links"><li><a class="download-btn" href="' . $exeUrl . '">دانلود نسخه اصلی ویندوز</a></li></ul>']]),
        ]);
        $this->serve('/messenger/', $this->html(
            'دانلود Test Messenger 5.8.3؛ پیام‌رسان سریع',
            '<article><h1>Test Messenger</h1><ul class="download-links" data-post-id="7788" data-post-version="5.8.3"></ul></article>'
        ));

        // Period tabs share root /{s} shape and appear BEFORE the ranked cards; sidebar & related <article> also share /{s}.
        $this->serve('/most-downloaded-apps-of-day/', $this->html('برنامه پردانلود امروز', '<p>لیست روزانه</p>'));
        $this->serve('/most-downloaded-apps-of-week/', $this->html('برنامه پردانلود هفته', '<p>لیست هفتگی</p>'));
        $chartUrl = $this->serve('/most-downloaded-apps-of-month/', $this->html(
            'برنامه‌های پردانلود ماه - فارسروید',
            '<div class="period-tabs">
                <a href="/most-downloaded-apps-of-day/">برنامه پردانلود امروز</a>
                <a href="/most-downloaded-apps-of-week/">برنامه پردانلود هفته</a>
             </div>
             <div class="posts-list">
                <div class="post-item-wide"><img data-src="/img/1.webp" alt="ModOnly"><h2><a href="/mod-only-game/">1. دانلود ModOnly 1.0 – بازی</a></h2></div>
                <div class="post-item-wide"><img data-src="/img/2.webp" alt="Clock"><h2><a href="/clock-app/">2. Clock 1.3.0 -برنامه ساعت همراه</a></h2></div>
                <div class="post-item-wide"><img data-src="/img/3.webp" alt="Messenger"><h2><a href="/messenger/">3. دانلود Test Messenger 5.8.3؛ پیام‌رسان</a></h2></div>
             </div>
             <section class="related-posts"><article><h2><a href="/related-ad/">برنامه مرتبط تبلیغاتی</a></h2></article></section>
             <aside class="sidebar-single"><article><h2><a href="/sidebar-promo/">بازی پیشنهادی سایدبار</a></h2></article></aside>'
        ));

        $check = $this->appTest($chartUrl);
        $this->assertSame([3, 'links', ['ModOnly', 'Clock', 'Test Messenger']], [$check['found'], $check['how'], $check['names']]);

        $this->source(['address' => $chartUrl]);
        Agent::work(60);
        $this->assertSame([['ModOnly', 'offered'], ['Clock', 'offered'], ['Test Messenger', 'offered']], $this->items());

        // Accept #2 (#secure-json) and #3 (AJAX download-box): clean Universal + arm64 build and Windows EXE enter the store.
        Agent::accept([2, 3]);
        Agent::work(60);
        $this->assertSame([['android', 'ساعت همراه', '1.3.0'], ['windows', 'Test Messenger', '5.8.3']], $this->store());
        $androidEntry = StoreCatalog::forApp()['apps'][0];
        $this->assertArrayHasKey('arm64-v8a', $androidEntry['urls'], 'arm64-v8a ABI build decoded from #secure-json is kept alongside Universal');

        // Compact ranked chart without <h2>/<h3> tags (only <li> with <img> + <a>) + period tabs sharing /{s}.
        $compact = $this->serve('/top-apps-compact/', $this->html(
            'پربازدیدترین برنامه‌ها',
            '<div class="nav-tabs"><a href="/most-downloaded-apps-of-day/">امروز</a><a href="/most-downloaded-apps-of-week/">هفته</a></div>
             <ul class="top-apps">
               <li><span class="num">1</span><a href="/clock-app/"><img data-src="/img/2.webp" alt="Clock"><span>۱- ساعت همراه</span></a></li>
               <li><span class="num">2</span><a href="/messenger/"><img data-src="/img/3.webp" alt="Messenger"><span>۲- Test Messenger</span></a></li>
             </ul>'
        ));
        $compactCheck = $this->appTest($compact);
        $this->assertSame([2, 'links', ['ساعت همراه', 'Test Messenger']], [$compactCheck['found'], $compactCheck['how'], $compactCheck['names']]);
    }

    public function testManualOverrideLinkOnlyDirectAppsPreferArchSitemapAndVersionUpdatesWork()
    {
        // 1. Over-quota app becomes state='old', admin overrides manually with publish=true bypassing per_day.
        $apk12 = $this->offer('/ov/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $exe58 = $this->offer('/ov/messenger-5.8.3.exe', 'messenger-5.8.3.exe');
        $p1 = $this->serve('/ov/clock/', $this->appPage($apk12, null, '1.2.0'));
        $p2 = $this->serve('/ov/msg/', $this->html('دانلود Test Messenger 5.8.3', "<article><h1>Test Messenger</h1><a href=\"$exe58\">دانلود ویندوز</a></article>"));
        $ovList = $this->serve('/ov-list/', $this->html('برنامه‌ها', "<article><h2><a href=\"$p1\">ساعت همراه 1.2.0</a></h2></article><article><h2><a href=\"$p2\">Test Messenger 5.8.3</a></h2></article>"));
        $this->source(['address' => $ovList, 'auto' => true, 'per_day' => 1]);
        Agent::work(60);

        $oldItem = DB::table('v2_agent_item')->where('url', $p2)->first();
        $this->assertNotNull($oldItem);
        $this->assertSame(Agent::OFFERED, $oldItem->state);
        // Simulate aged-out / skipped state ('old') and verify admin manual override with publish=true brings & publishes it!
        DB::table('v2_agent_item')->where('id', $oldItem->id)->update(['state' => Agent::OLD, 'note' => 'از قبل در سایت بود یا از سقف روزانه بیشتر بود']);
        $this->assertSame(1, Agent::again([$oldItem->id], true));
        Agent::work(60);
        $this->assertContains(['windows', 'Test Messenger', '5.8.3'], $this->store(), 'manual override with publish=true bypassed per_day and published app');

        // Clear catalog & source 1 before testing link_only auto-install on clock package.
        StoreCatalog::save(['banners' => [], 'categories' => []]);
        DB::table('v2_agent_item')->delete();
        DB::table('v2_agent_source')->delete();

        // 2. link_only=true + XML sitemap + max_age_days + automatic version update with ZERO installer files stored on server!
        $beforeKept = $this->kept();
        $u12 = $this->offer('/lo/clock-1.2.0-universal.apk', 'clock-1.2.0.apk');
        $u13Uni = $this->offer('/lo/clock-1.3.0-universal.apk', 'clock-1.3.0-universal.apk');
        $u13Arm = $this->offer('/lo/clock-1.3.0-arm64-v8a.apk', 'clock-1.3.0-arm64-v8a.apk');
        $loPage = $this->serve('/lo/clock/', $this->appPage($u12, null, '1.2.0'));
        $staleApp = $this->serve('/lo/old-app/', $this->appPage($u12, null, '1.0.0'));
        $recentDate = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
        $smUrl = $this->serve('/apps-sitemap.xml', [
            'type' => 'application/xml',
            'body' => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                . "<url><loc>$loPage</loc><lastmod>$recentDate</lastmod></url>"
                . "<url><loc>$staleApp</loc><lastmod>2021-01-01T00:00:00Z</lastmod></url>"
                . '</urlset>',
        ]);
        $loSrc = $this->source([
            'address' => $smUrl,
            'auto' => true,
            'options' => ['platforms' => ['android'], 'link_only' => true, 'max_age_days' => 30],
        ]);
        Agent::work(60);
        $this->assertNull(DB::table('v2_agent_item')->where('url', $staleApp)->first(), 'max_age_days skipped stale app in sitemap');

        // LittleSite serves http:// (not https://), so link_only holds for admin notice rather than auto-publishing plain http.
        $loItem = DB::table('v2_agent_item')->where('source_id', $loSrc->id)->where('state', Agent::WAITS)->first();
        $this->assertNotNull($loItem, 'link_only item fetched cleanly from XML sitemap');
        $this->assertStringContainsString('https', (string)$loItem->note);
        $this->assertTrue($this->shown($loItem->id)['app']['external']);
        $this->assertSame($beforeKept, $this->kept(), 'link_only wrote zero installer files to StoreFiles');

        Agent::accept([$loItem->id]);
        $loEntry = collect(StoreCatalog::apps(StoreCatalog::load()))->first(fn ($pair) => ($pair[1]['external'] ?? false) === true);
        $this->assertNotNull($loEntry, 'link_only app added to StoreCatalog with external=true');
        $this->assertSame('1.2.0', $loEntry[1]['version']);
        $this->assertSame($u12, $loEntry[1]['downloadUrl']);
        $this->assertSame($beforeKept, $this->kept(), 'publishing link_only app still keeps zero installer files on server');

        // Release v1.3.0 (Universal + arm64-v8a) on same page -> nextDay detects 1.3.0 and accept updates BOTH downloadUrl & version with 0 local files!
        $this->serve('/lo/clock/', $this->html(
            'دانلود ساعت همراه 1.3.0 برای اندروید',
            "<article><h1>ساعت همراه</h1><a href=\"$u13Uni\">دانلود نسخه Universal 1.3.0</a> <a href=\"$u13Arm\">دانلود نسخه arm64-v8a 1.3.0</a></article>"
        ));
        $this->nextDay();
        if (DB::table('v2_agent_item')->where('id', $loItem->id)->value('state') === Agent::WAITS) {
            Agent::accept([$loItem->id]);
        }
        $updatedEntry = collect(StoreCatalog::apps(StoreCatalog::load()))->first(fn ($pair) => ($pair[1]['id'] ?? null) === $loEntry[1]['id']);
        $this->assertSame('1.3.0', $updatedEntry[1]['version'], 'link_only updated version to 1.3.0 on new release');
        $this->assertSame($u13Uni, $updatedEntry[1]['downloadUrl']);
        $this->assertSame($u13Arm, $updatedEntry[1]['urls']['arm64-v8a'] ?? null, 'per-ABI remote URL verified via HEAD and saved');
        $this->assertSame($beforeKept, $this->kept(), 'version update in link_only mode still keeps zero installer files on server');

        // 3. prefer_arch=arm64-v8a picks arm64-v8a as primary APK + admin version override on accept().
        StoreCatalog::save(['banners' => [], 'categories' => []]);
        DB::table('v2_agent_item')->delete();
        DB::table('v2_agent_source')->delete();
        $archPage = $this->serve('/arch-clock/', $this->html(
            'دانلود ساعت همراه 1.3.0',
            "<article><h1>ساعت ویژه</h1><a href=\"$u13Uni\">دانلود نسخه Universal</a> <a href=\"$u13Arm\">دانلود نسخه arm64-v8a</a></article>"
        ));
        $archSrc = $this->source([
            'address' => $archPage,
            'auto' => false,
            'options' => ['platforms' => ['android'], 'link_only' => true, 'prefer_arch' => 'arm64-v8a'],
        ]);
        Agent::work(60);
        $archItem = DB::table('v2_agent_item')->where('source_id', $archSrc->id)->where('state', Agent::WAITS)->first();
        $this->assertNotNull($archItem);
        $this->assertSame($u13Arm, $this->shown($archItem->id)['app']['address'], 'prefer_arch=arm64-v8a picked arm64-v8a as primary URL');
        Agent::accept([$archItem->id], ['name' => 'ساعت ویژه', 'version' => '1.3.5']);
        $accepted = collect(StoreCatalog::apps(StoreCatalog::load()))->first(fn ($pair) => ($pair[1]['name'] ?? null) === 'ساعت ویژه');
        $this->assertSame('1.3.5', $accepted[1]['version'], 'admin version override applied on accept');
        $this->assertNotNull($loSrc);
    }
}


