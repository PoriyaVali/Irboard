<?php

namespace Tests\Feature;

use App\Services\Agent\Agent;
use App\Services\Agent\AgentBrain;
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

    // ── APKPure & APKMirror first-class compatibility ──────────────────────

    public function testApkPureApiHtmlFallbackListingsSearchXapkAndLinkOnlyWork()
    {
        config([
            'agent.apkpure_web' => self::$site . '/apkpure',
            'agent.apkpure_cdn' => self::$site . '/apkpure-cdn',
            'agent.apkpure_api' => self::$site . '/apkpure-api',
        ]);
        try {
            $uniApk = $this->offer('/apkpure-cdn/b/APK/ir.example.clock?versionCode=130', 'clock-1.3.0-universal.apk');
            $armApk = $this->offer('/apkpure-cdn/b/APK/ir.example.clock?versionCode=131', 'clock-1.3.0-arm64-v8a.apk');
            $oldApk = $this->offer('/apkpure-cdn/b/APK/ir.example.clock?versionCode=120', 'clock-1.2.0.apk');

            // 1. APKPure JSON version API: newest entry is XAPK (skip!), next is beta (skip!), then 1.3.0 universal + arm64-v8a APK.
            $this->serve('/apkpure-api/v3/get_app_his_version?package_name=ir.example.clock&hl=en', [
                'type' => 'application/json',
                'body' => json_encode([
                    'version_list' => [
                        [
                            'title' => 'Clock', 'version_name' => '1.5.0', 'version_code' => 150,
                            'native_code' => ['arm64-v8a'], 'asset' => ['type' => 'XAPK', 'url' => self::$site . '/apkpure-cdn/b/XAPK/ir.example.clock?versionCode=150'],
                        ],
                        [
                            'title' => 'Clock', 'version_name' => '1.4.0-beta1', 'version_code' => 140,
                            'native_code' => ['universal'], 'asset' => ['type' => 'APK', 'url' => $uniApk],
                        ],
                        [
                            'title' => 'Clock', 'version_name' => '1.3.0', 'version_code' => 130, 'whatsnew' => 'بهبود سرعت ساعت',
                            'native_code' => ['arm64-v8a', 'armeabi-v7a'], 'asset' => ['type' => 'APK', 'url' => $uniApk],
                        ],
                        [
                            'title' => 'Clock', 'version_name' => '1.3.0', 'version_code' => 131,
                            'native_code' => ['arm64-v8a'], 'asset' => ['type' => 'APK', 'url' => $armApk],
                        ],
                        [
                            'title' => 'Clock', 'version_name' => '1.2.0', 'version_code' => 120,
                            'native_code' => ['universal'], 'asset' => ['type' => 'APK', 'url' => $oldApk],
                        ],
                    ],
                ], JSON_UNESCAPED_UNICODE),
            ]);

            // Localized /fa/ + /versions URL resolves cleanly via JSON API even if HTML page isn't served!
            $localizedAppUrl = self::$site . '/apkpure/fa/clock/ir.example.clock/versions';
            $check = $this->appTest($localizedAppUrl);
            $this->assertSame([1, 'app'], [$check['found'], $check['how']]);

            $this->source(['address' => $localizedAppUrl, 'auto' => true, 'options' => ['platforms' => ['android']]]);
            Agent::work(60);
            $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store(), 'APKPure API skipped XAPK & beta and installed standalone 1.3.0 APK');
            $storedApp = StoreCatalog::forApp()['apps'][0];
            $this->assertArrayHasKey('arm64-v8a', $storedApp['urls'], 'APKPure arm64-v8a build kept alongside universal APK');

            // 2. XAPK-only app reports a clear Persian error instead of downloading a broken XAPK bundle.
            $this->serve('/apkpure-api/v3/get_app_his_version?package_name=com.example.xapkonly&hl=en', [
                'type' => 'application/json',
                'body' => json_encode([
                    'version_list' => [[
                        'title' => 'Big Game', 'version_name' => '2.0.0', 'version_code' => 20,
                        'asset' => ['type' => 'XAPK', 'url' => self::$site . '/apkpure-cdn/b/XAPK/com.example.xapkonly?versionCode=20'],
                    ]],
                ]),
            ]);
            try {
                \App\Services\Agent\AppFinder::forget();
                \App\Services\Agent\AppFinder::at(self::$site . '/apkpure/big-game/com.example.xapkonly', ['android']);
                $this->fail('Expected XAPK-only app to fail with WebTrouble');
            } catch (\App\Services\Agent\WebTrouble $e) {
                $this->assertStringContainsString('XAPK', $e->getMessage());
            }

            // 3. HTML fallback when JSON API returns 503 (app /download page with XAPK + direct /b/APK/ link).
            StoreCatalog::save(['banners' => [], 'categories' => []]);
            DB::table('v2_agent_item')->delete();
            DB::table('v2_agent_source')->delete();
            $fallbackApk = $this->offer('/apkpure-cdn/b/APK/ir.example.fallback?version=latest', 'clock-1.2.0.apk');
            $this->serve('/apkpure-api/v3/get_app_his_version?package_name=ir.example.fallback&hl=en', ['status' => 503, 'body' => 'down']);
            $this->serve('/apkpure/clock-lite/ir.example.fallback/download', $this->html(
                'Download Clock Lite 1.2.0 Android APK File - APKPure',
                "<article>
                    <a href=\"/apkpure-cdn/b/XAPK/ir.example.fallback?version=latest\">Download XAPK</a>
                    <a href=\"$fallbackApk\">Download APK 1.2.0</a>
                 </article>"
            ));
            $this->source(['address' => self::$site . '/apkpure/clock-lite/ir.example.fallback', 'auto' => true, 'options' => ['platforms' => ['android']]]);
            Agent::work(60);
            $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store(), 'APKPure HTML fallback worked when JSON API returned 503');

            // 4. Listing page (/apkpure/app): skips header com.apkpure.aegon self-promo & /how-to/, keeps canonical app offers.
            $listUrl = $this->serve('/apkpure/app', $this->html(
                'Top Android Apps - APKPure',
                '<div class="promo"><a href="/apkpure/apkpure/com.apkpure.aegon">APKPure App</a><a href="/apkpure/how-to/install-apk">How to install</a></div>
                 <ul class="apk-list">
                   <li><article><h2><a href="/apkpure/fa/clock/ir.example.clock/download">Clock APK 1.3.0</a></h2></article></li>
                   <li><article><h2><a href="/apkpure/clock-lite/ir.example.fallback">Clock Lite 1.2.0</a></h2></article></li>
                 </ul>'
            ));
            $listCheck = $this->appTest($listUrl);
            $this->assertSame([2, 'apkpure_list', ['Clock', 'Clock Lite']], [$listCheck['found'], $listCheck['how'], $listCheck['names']]);

            // 5. Search via APKPure JSON search API (skips ad:true, resolves canonical URL) + link_only=true keeps 0 local files!
            StoreCatalog::save(['banners' => [], 'categories' => []]);
            DB::table('v2_agent_item')->delete();
            DB::table('v2_agent_source')->delete();
            $this->serve('/apkpure-api/v3/search_query_new?key=clock', [
                'type' => 'application/json',
                'body' => json_encode([
                    'data' => ['data' => [[
                        'data' => [
                            ['ad' => true, 'app_info' => ['package_name' => 'com.spam.ad', 'title' => 'Clock Ad']],
                            ['ad' => false, 'app_info' => ['package_name' => 'ir.example.clock', 'title' => 'Clock']],
                        ],
                    ]]],
                ]),
            ]);
            $beforeKept = $this->kept();
            $searchSite = $this->source(['address' => $listUrl, 'per_day' => 0, 'options' => ['platforms' => ['android'], 'search' => true]]);
            $wantedSrc = $this->source(['wanted' => 'Clock', 'auto' => true, 'options' => ['platforms' => ['android'], 'link_only' => true]]);
            Agent::work(60);
            $waits = DB::table('v2_agent_item')->where('source_id', $wantedSrc->id)->where('state', Agent::WAITS)->first();
            $this->assertNotNull($waits, 'APKPure search found Clock and fetched it in link_only mode');
            $this->assertSame($beforeKept, $this->kept(), 'APKPure link_only wrote zero installer files to StoreFiles');
            $shown = $this->shown($waits->id);
            $this->assertTrue($shown['app']['external']);
            $this->assertSame($uniApk, $shown['app']['address']);
            $this->assertFalse(\App\Services\Agent\ApkSources::isEphemeralDownload($uniApk));
            $this->assertNotNull($searchSite);

            // 6. Direct CDN URL (/b/APK/{pkg}) & HTML /search?q= fallback when search API is down + Store probeUrl (ephemeral=false).
            $cdnCheck = $this->appTest(self::$site . '/apkpure-cdn/b/APK/ir.example.clock?version=latest');
            $this->assertSame([1, 'app'], [$cdnCheck['found'], $cdnCheck['how']], 'Direct APKPure CDN URL resolved cleanly');

            $this->serve('/apkpure-api/v3/search_query_new?key=clocklite', ['status' => 503, 'body' => 'down']);
            $this->serve('/apkpure/search?q=clocklite', $this->html(
                'Search clocklite - APKPure',
                '<ul class="search-res"><li><article><h2><a href="/apkpure/clock-lite/ir.example.fallback">Clock Lite APK</a></h2></article></li></ul>'
            ));
            $htmlSearch = \App\Services\Agent\ApkSources::searchApkPure($listUrl, 'clocklite');
            $this->assertSame([[self::$site . '/apkpure/clock-lite/ir.example.fallback', 'Clock Lite']], $htmlSearch, 'APKPure HTML /search?q= fallback worked');

            $probeReq = \Illuminate\Http\Request::create('/probe-url', 'POST', ['url' => $localizedAppUrl, 'category' => 'android']);
            $probeData = app(\App\Http\Controllers\V1\Admin\AppStoreController::class)->probeUrl($probeReq)->getData(true)['data'];
            $this->assertSame('1.3.0', $probeData['version'], 'Store probeUrl resolved APKPure via JSON API without HTML');
            $this->assertSame($uniApk, $probeData['downloadUrl']);
            $this->assertFalse($probeData['ephemeral']);
        } finally {
            config(['agent.apkpure_web' => '', 'agent.apkpure_cdn' => '', 'agent.apkpure_api' => 'https://tapi.pureapk.com']);
        }
    }

    public function testApkMirrorFourHopFlowSemanticSortingBundleSkipFeedsListingsSearchEphemeralAndCloudflareWork()
    {
        config(['agent.apkmirror_web' => self::$site . '/apkmirror']);
        try {
            $base = self::$site . '/apkmirror';
            $dl12 = $this->offer('/apkmirror/wp-content/themes/APKMirror/download.php?id=120&key=k120', 'clock-1.2.0.apk');
            $dl13Uni = $this->offer('/apkmirror/wp-content/themes/APKMirror/download.php?id=130&key=k130', 'clock-1.3.0-universal.apk');
            $dl13Arm = $this->offer('/apkmirror/wp-content/themes/APKMirror/download.php?id=131&key=k131', 'clock-1.3.0-arm64-v8a.apk');
            $dl13Dpi = $this->offer('/apkmirror/wp-content/themes/APKMirror/download.php?id=132&key=k132', 'clock-1.3.0-arm64-v8a.apk');

            // Hop 4 (/download/ interstitials) -> download.php?id=...&key=...
            $this->serve('/apkmirror/apk/dev/clock/clock-1-2-0-release/clock-1-2-0-android-apk-download/download/', $this->html('Downloading Clock 1.2.0', "<p>Your download is starting. <a href=\"$dl12\">here</a></p>"));
            $this->serve('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-uni-android-apk-download/download/', $this->html('Downloading Clock 1.3.0', "<p>Your download is starting. <a href=\"$dl13Uni\">here</a></p>"));
            $this->serve('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-arm64-android-apk-download/download/', $this->html('Downloading Clock 1.3.0 arm64', "<p>Your download is starting. <a href=\"$dl13Arm\">here</a></p>"));
            $this->serve('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-dpi-android-apk-download/download/', $this->html('Downloading Clock 1.3.0 dpi', "<p>Your download is starting. <a href=\"$dl13Dpi\">here</a></p>"));

            // Hop 3 (variant pages): include a sidebar APKMirror Installer downloadButton that MUST be ignored!
            $variantBody = fn (string $dlPath, string $label) =>
                '<div id="primary"><a class="btn downloadButton" href="' . $dlPath . '">' . $label . '</a></div>'
                . '<aside id="secondary"><a class="btn downloadButton" href="/apkmirror/apk/apkmirror/apkmirror-installer-official/">Download APKMirror Installer</a></aside>';
            $this->serve('/apkmirror/apk/dev/clock/clock-1-2-0-release/clock-1-2-0-android-apk-download/', $this->html('Clock 1.2.0 APK Download by Dev - APKMirror', $variantBody('/apkmirror/apk/dev/clock/clock-1-2-0-release/clock-1-2-0-android-apk-download/download/?key=12', 'Download APK 1.2 MB')));
            $this->serve('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-uni-android-apk-download/', $this->html('Clock 1.3.0 APK Download by Dev - APKMirror', $variantBody('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-uni-android-apk-download/download/?key=13u', 'Download APK 1.5 MB')));
            $this->serve('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-arm64-android-apk-download/', $this->html('Clock 1.3.0 (arm64-v8a) APK Download by Dev - APKMirror', $variantBody('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-arm64-android-apk-download/download/?key=13a', 'Download APK 1.1 MB')));
            $this->serve('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-dpi-android-apk-download/', $this->html('Clock 1.3.0 (480dpi) APK Download by Dev - APKMirror', $variantBody('/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-dpi-android-apk-download/download/?key=13d', 'Download APK 1.0 MB')));

            // Hop 2 (release pages):
            // - 1.4.0 is BUNDLE-only (APKM) -> MUST be skipped automatically!
            $this->serve('/apkmirror/apk/dev/clock/clock-1-4-0-release/', $this->html(
                'Clock 1.4.0 APK Download by Dev - APKMirror',
                '<div id="primary"><div class="variants-table">
                    <div class="table-row"><div>Variant</div><div>Architecture</div><div>Minimum Version</div><div>Screen DPI</div></div>
                    <div class="table-row"><span class="apkm-badge">BUNDLE</span><a href="/apkmirror/apk/dev/clock/clock-1-4-0-release/clock-1-4-0-bundle-android-apk-download/">140</a><div>arm64-v8a</div><div>Android 9.0+</div><div>nodpi</div></div>
                 </div></div>'
            ));
            // - 1.3.0 has BUNDLE + Android TV + 480dpi arm64 + nodpi arm64 + nodpi universal!
            $this->serve('/apkmirror/apk/dev/clock/clock-1-3-0-release/', $this->html(
                'Clock 1.3.0 APK Download by Dev - APKMirror',
                '<div id="primary"><div class="variants-table">
                    <div class="table-row"><div>Variant</div><div>Architecture</div><div>Minimum Version</div><div>Screen DPI</div></div>
                    <div class="table-row"><span class="apkm-badge">BUNDLE</span><a href="/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-bundle-android-apk-download/">1300</a><div>universal</div><div>Android 8.0+</div><div>nodpi</div></div>
                    <div class="table-row"><span class="apkm-badge">APK</span><a href="/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-tv-android-apk-download/">1301 Android TV</a><div>universal</div><div>Android 8.0+</div><div>nodpi</div></div>
                    <div class="table-row"><span class="apkm-badge">APK</span><a href="/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-dpi-android-apk-download/">1302</a><div>arm64-v8a</div><div>Android 8.0+</div><div>480dpi</div></div>
                    <div class="table-row"><span class="apkm-badge">APK</span><a href="/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-arm64-android-apk-download/">1303</a><div>arm64-v8a</div><div>Android 8.0+</div><div>nodpi</div></div>
                    <div class="table-row"><span class="apkm-badge">APK</span><a href="/apkmirror/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-uni-android-apk-download/">1304</a><div>universal</div><div>Android 7.0+</div><div>nodpi</div></div>
                 </div></div>'
            ));
            // - 1.2.0 older backport release
            $this->serve('/apkmirror/apk/dev/clock/clock-1-2-0-release/', $this->html(
                'Clock 1.2.0 APK Download by Dev - APKMirror',
                '<div id="primary"><div class="variants-table">
                    <div class="table-row"><span class="apkm-badge">APK</span><a href="/apkmirror/apk/dev/clock/clock-1-2-0-release/clock-1-2-0-android-apk-download/">1200</a><div>universal</div><div>Android 7.0+</div><div>nodpi</div></div>
                 </div></div>'
            ));

            // Hop 1 (app page): sidebar Popular widget (must ignore!), backport 1.2.0 listed FIRST, beta 1.5.0, BUNDLE-only 1.4.0, standalone 1.3.0!
            $appUrl = $this->serve('/apkmirror/apk/dev/clock/', $this->html(
                'Download Clock APKs for Android - APKMirror',
                '<div id="primary">
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-2-0-release/">Clock 1.2.0</a></h5></div>
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-5-0-beta-release/">Clock 1.5.0 beta</a></h5></div>
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-4-0-release/">Clock 1.4.0</a></h5></div>
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-3-0-release/">Clock 1.3.0</a></h5></div>
                 </div>
                 <aside id="secondary" class="widget-area">
                    <div class="widget_apkmirror_popular_apps"><div class="appRow"><h5 class="appRowTitle"><a href="/apkmirror/apk/other/popular/popular-9-9-9-release/">Popular Other 9.9.9</a></h5></div></div>
                 </aside>'
            ));

            // Full 4-hop auto install: skips sidebar, beta 1.5.0, BUNDLE-only 1.4.0, TV, 480dpi -> installs 1.3.0 universal + arm64 build!
            $this->source(['address' => $appUrl, 'auto' => true, 'options' => ['platforms' => ['android']]]);
            Agent::work(60);
            $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store(), 'APKMirror 4-hop flow skipped BUNDLE/beta/backport/TV and installed 1.3.0');
            $entry = StoreCatalog::forApp()['apps'][0];
            $this->assertArrayHasKey('arm64-v8a', $entry['urls'], 'APKMirror kept arm64-v8a nodpi build alongside universal');

            // Verify prefer_arch=arm64-v8a chooses nodpi arm64-v8a over universal & over 480dpi arm64!
            \App\Services\Agent\AppFinder::forget();
            $armPick = \App\Services\Agent\AppFinder::newest($appUrl, 'android', 'clock', true, false, 'arm64-v8a');
            $this->assertSame($dl13Arm, $armPick['url'], 'prefer_arch=arm64-v8a chose nodpi arm64-v8a over universal and 480dpi');

            // Verify direct release, variant, and interstitial URLs all resolve directly too!
            foreach ([
                "$base/apk/dev/clock/clock-1-3-0-release/",
                "$base/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-uni-android-apk-download/",
                "$base/apk/dev/clock/clock-1-3-0-release/clock-1-3-0-uni-android-apk-download/download/?key=13u",
            ] as $directHop) {
                \App\Services\Agent\AppFinder::forget();
                $picked = \App\Services\Agent\AppFinder::newest($directHop, 'android', 'clock');
                $this->assertSame($dl13Uni, $picked['url'], "direct hop resolved: $directHop");
            }
            // BUNDLE-only release fails with clear Persian message mentioning BUNDLE/APKM.
            try {
                \App\Services\Agent\AppFinder::forget();
                \App\Services\Agent\AppFinder::at("$base/apk/dev/clock/clock-1-4-0-release/", ['android']);
                $this->fail('Expected BUNDLE-only release to fail with WebTrouble');
            } catch (\App\Services\Agent\WebTrouble $e) {
                $this->assertStringContainsString('BUNDLE', $e->getMessage());
            }

            // 2. App RSS feed fallback when HTML app page returns 500 + listing RSS feed (/uploads/feed/) + developer page (/apk/dev/).
            $this->serve('/apkmirror/apk/dev/clock/', ['status' => 500, 'body' => 'err']);
            $this->serve('/apkmirror/apk/dev/clock/feed/', [
                'type' => 'application/rss+xml',
                'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>Clock</title>'
                    . "<item><title>Clock 1.3.0 by Dev</title><link>$base/apk/dev/clock/clock-1-3-0-release/</link></item>"
                    . '</channel></rss>',
            ]);
            \App\Services\Agent\AppFinder::forget();
            $fromFeed = \App\Services\Agent\AppFinder::newest($appUrl, 'android', 'clock');
            $this->assertSame($dl13Uni, $fromFeed['url'], 'APKMirror fell back cleanly to /feed/ RSS when app HTML failed');

            $uploadsFeedUrl = $this->serve('/apkmirror/uploads/feed/', [
                'type' => 'application/rss+xml',
                'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>Uploads</title>'
                    . "<item><title>Clock 1.3.0 by Dev</title><link>$base/apk/dev/clock/clock-1-3-0-release/</link></item>"
                    . '</channel></rss>',
            ]);
            $ufCheck = $this->appTest($uploadsFeedUrl);
            $this->assertSame([1, 'apkmirror_list', ['Clock']], [$ufCheck['found'], $ufCheck['how'], $ufCheck['names']]);

            $devPageUrl = $this->serve('/apkmirror/apk/dev/', $this->html(
                'Dev APKs - APKMirror',
                '<div id="primary"><div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/">Clock</a></h5></div></div>'
            ));
            $devCheck = $this->appTest($devPageUrl);
            $this->assertSame([1, 'apkmirror_list', ['Clock']], [$devCheck['found'], $devCheck['how'], $devCheck['names']]);

            // 3. Listing page (/uploads/) canonicalizes every -release/ link to /apk/{dev}/{app}/ so future updates work!
            // Restore app page starting at v1.2.0 only, discover via /uploads/, then release v1.3.0 and verify nextDay() auto-updates!
            StoreCatalog::save(['banners' => [], 'categories' => []]);
            DB::table('v2_agent_item')->delete();
            DB::table('v2_agent_source')->delete();
            $this->serve('/apkmirror/apk/dev/clock/', $this->html(
                'Download Clock APKs for Android - APKMirror',
                '<div id="primary"><div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-2-0-release/">Clock 1.2.0</a></h5></div></div>'
            ));
            $uploadsUrl = $this->serve('/apkmirror/uploads/', $this->html(
                'Latest Uploads - APKMirror',
                '<div id="primary">
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-2-0-release/">Clock 1.2.0</a></h5></div>
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-2-0-beta-release/">Clock 1.2.0 beta</a></h5></div>
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/tvapp/tvapp-1-0-release/">Clock Android TV 1.0</a></h5></div>
                 </div>
                 <aside id="secondary"><div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/other/side/side-1-0-release/">Sidebar App 1.0</a></h5></div></aside>'
            ));
            $listCheck = $this->appTest($uploadsUrl);
            $this->assertSame([1, 'apkmirror_list', ['Clock']], [$listCheck['found'], $listCheck['how'], $listCheck['names']]);

            $this->source(['address' => $uploadsUrl, 'auto' => true, 'options' => ['platforms' => ['android']]]);
            Agent::work(60);
            $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store());
            $trackedUrl = DB::table('v2_agent_item')->where('state', Agent::ADDED)->value('url');
            $this->assertSame("$base/apk/dev/clock/", $trackedUrl, 'uploads listing canonicalized -release/ link to /apk/dev/clock/');

            // Publish 1.3.0 on canonical app page -> nextDay() automatically updates 1.2.0 -> 1.3.0!
            $this->serve('/apkmirror/apk/dev/clock/', $this->html(
                'Download Clock APKs for Android - APKMirror',
                '<div id="primary">
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-3-0-release/">Clock 1.3.0</a></h5></div>
                    <div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-2-0-release/">Clock 1.2.0</a></h5></div>
                 </div>'
            ));
            $this->nextDay();
            $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store(), 'canonicalized APKMirror app auto-updated to 1.3.0');

            // 4. Search via APKMirror search endpoint + link_only=true warns clearly that download.php links are ephemeral!
            StoreCatalog::save(['banners' => [], 'categories' => []]);
            DB::table('v2_agent_item')->delete();
            DB::table('v2_agent_source')->delete();
            $this->serve('/apkmirror/?post_type=app_release&searchtype=app&s=clock', $this->html(
                'Search Results - APKMirror',
                '<div id="primary"><div class="appRow"><h5 class="appRowTitle"><a class="fontBlack" href="/apkmirror/apk/dev/clock/clock-1-3-0-release/">Clock 1.3.0</a></h5></div></div>'
            ));
            $this->source(['address' => $uploadsUrl, 'per_day' => 0, 'options' => ['platforms' => ['android'], 'search' => true]]);
            $ephemeralSrc = $this->source(['wanted' => 'Clock', 'auto' => true, 'options' => ['platforms' => ['android'], 'link_only' => true]]);
            Agent::work(60);
            $waitItem = DB::table('v2_agent_item')->where('source_id', $ephemeralSrc->id)->where('state', Agent::WAITS)->first();
            $this->assertNotNull($waitItem, 'APKMirror link_only held item in waiting because download.php tokens expire');
            $this->assertStringContainsString('موقتی', (string)$waitItem->note);

            // Store probeUrl flags APKMirror download.php as ephemeral=true.
            $probeReq = \Illuminate\Http\Request::create('/probe-url', 'POST', ['url' => $appUrl, 'category' => 'android']);
            $probeData = app(\App\Http\Controllers\V1\Admin\AppStoreController::class)->probeUrl($probeReq)->getData(true)['data'];
            $this->assertSame('1.3.0', $probeData['version']);
            $this->assertSame($dl13Uni, $probeData['downloadUrl']);
            $this->assertTrue($probeData['ephemeral'], 'Store probeUrl flagged APKMirror download.php as ephemeral');

            // 5. Cloudflare cf-mitigated: challenge stops on the first request without retrying or spoofing UA.
            $cfUrl = $this->serve('/apkmirror/cf-blocked', [
                'status' => 403,
                'headers' => ['cf-mitigated: challenge'],
                'body' => '<html>Just a moment...</html>',
            ]);
            $this->asked();
            try {
                \App\Services\Agent\WebReader::page($cfUrl, false);
                $this->fail('Expected Cloudflare challenge to throw WebTrouble');
            } catch (\App\Services\Agent\WebTrouble $e) {
                $this->assertTrue($e->passing);
                $this->assertStringContainsString('Cloudflare', $e->getMessage());
            }
            $this->assertCount(1, $this->asked(), 'Cloudflare challenge stopped immediately without browser-UA retry');
        } finally {
            config(['agent.apkmirror_web' => '']);
        }
    }

    public function testSingleAppDisambiguationFarsroidButtonsFallbackSearchAndAllowModWork()
    {
        // 1. Single-app page with helper APKs (MicroG, CPU-Z, SAI) + vendor/underscore-ABI variants must NOT fail with "در این صفحه چند برنامه هست"!
        $this->offer('/ap/OpenAI-ChatGPT-1.3.0-arm64_v8a.apk', 'clock-1.3.0-arm64-v8a.apk');
        $this->offer('/ap/ChatGPT-1.3.0-universal.apk', 'clock-1.3.0-universal.apk');
        $this->offer('/ap/MicroG-0.3.1.apk', 'clock-1.2.0.apk');
        $this->offer('/ap/CPU-Z-1.45.apk', 'clock-1.2.0.apk');
        $this->offer('/ap/SAI-Split-APKs-Installer-4.5.apk', 'clock-1.2.0.apk');
        $chatgptPage = $this->serve('/chatgpt-app-android/', $this->html(
            'دانلود چت جی پی تی 1.3.0 – برنامه ChatGPT اندروید',
            '<article><h1>ChatGPT</h1><div class="downloadbox">'
            . '<a href="/ap/OpenAI-ChatGPT-1.3.0-arm64_v8a.apk">دانلود فایل نصبی اصلی arm64_v8a</a>'
            . '<a href="/ap/ChatGPT-1.3.0-universal.apk">دانلود فایل نصبی اصلی همه‌پردازنده‌ها</a>'
            . '<a href="/ap/MicroG-0.3.1.apk">دانلود MicroG کمکی</a>'
            . '<a href="/ap/CPU-Z-1.45.apk">دانلود CPU-Z برای تشخیص پردازنده</a>'
            . '<a href="/ap/SAI-Split-APKs-Installer-4.5.apk">دانلود برنامه SAI</a>'
            . '</div></article>'
        ));
        $this->source(['wanted' => $chatgptPage, 'auto' => true, 'options' => ['platforms' => ['android']]]);
        Agent::work(60);
        $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store(), 'single-app page with helpers + variant filenames installed cleanly');

        // 2. Farsroid 2026 Persian download button ("همه‌پردازنده‌ها") + #secure-json non-extension redirect token.
        StoreCatalog::save(['banners' => [], 'categories' => []]);
        DB::table('v2_agent_item')->delete();
        DB::table('v2_agent_source')->delete();
        $this->offer('/real/Claude-1.2.0.apk', 'clock-1.2.0.apk');
        $this->serve('/dl/claude-78551e', ['to' => self::$site . '/real/Claude-1.2.0.apk']);
        $claudePayload = base64_encode(json_encode([
            ['url' => self::$site . '/dl/claude-78551e', 'title' => 'دانلود فایل اصلی برنامه با لینک مستقیم - 85 مگابایت همه‌پردازنده‌ها', 'description' => 'نسخه مود شده ای وجود ندارد'],
        ], JSON_UNESCAPED_UNICODE));
        $claudeChunks = implode('', array_map(fn ($p) => '<span data-j="' . $p . '"></span>', str_split($claudePayload, 36)));
        $claudePage = $this->serve('/claude/', $this->html(
            'دانلود برنامه کلود Claude 1.2.0 برای اندروید - فارسروید',
            "<article><h1>Claude</h1><div class=\"downloadbox\"><div id=\"secure-json\">$claudeChunks</div></div></article>"
        ));
        $this->source(['wanted' => $claudePage, 'auto' => true, 'options' => ['platforms' => ['android']]]);
        Agent::work(60);
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store(), 'Farsroid #secure-json non-extension redirect resolved cleanly');

        // 3. Farsroid XAPK-only page: clear Persian XAPK message alone, then automatic cross-source recovery via APKPure!
        StoreCatalog::save(['banners' => [], 'categories' => []]);
        DB::table('v2_agent_item')->delete();
        DB::table('v2_agent_source')->delete();
        $xapkPage = $this->serve('/farsroid-chatgpt-xapk/', $this->html(
            'دانلود ChatGPT 1.3.0 برای اندروید',
            '<article><h1>ChatGPT</h1><div class="downloadbox"><a href="/ap/ChatGPT-1.3.0.xapk">دانلود فایل نصبی XAPK</a></div></article>'
        ));
        $xapkSrc = $this->source(['wanted' => "ChatGPT $xapkPage", 'auto' => true, 'options' => ['platforms' => ['android']]]);
        Agent::work(60);
        $failedRow = DB::table('v2_agent_item')->where('source_id', $xapkSrc->id)->first();
        $this->assertSame(Agent::FAILED, $failedRow->state);
        $this->assertStringContainsString('XAPK/APKS', (string)$failedRow->note);

        // Now add APKPure as a searchable source and retry the XAPK-only item -> automatic fallback_search recovers standalone APK!
        config([
            'agent.apkpure_web' => self::$site . '/apkpure',
            'agent.apkpure_cdn' => self::$site . '/apkpure-cdn',
            'agent.apkpure_api' => self::$site . '/apkpure-api',
        ]);
        try {
            $pureApk = $this->offer('/apkpure-cdn/b/APK/com.openai.chatgpt?version=latest', 'clock-1.3.0.apk', [
                'headers' => ['Content-Disposition: attachment; filename="ChatGPT_1.3.0_APKPure.apk"'],
            ]);
            $this->serve('/apkpure-api/v3/search_query_new?key=chatgpt', [
                'type' => 'application/json',
                'body' => json_encode([
                    'data' => ['data' => [[
                        'data' => [
                            ['ad' => false, 'app_info' => ['package_name' => 'com.openai.chatgpt', 'title' => 'ChatGPT']],
                        ],
                    ]]],
                ]),
            ]);
            $this->serve('/apkpure-api/v3/get_app_his_version?package_name=com.openai.chatgpt&hl=en', [
                'type' => 'application/json',
                'body' => json_encode([
                    'version_list' => [
                        ['title' => 'ChatGPT', 'version_name' => '1.3.0', 'version_code' => 130, 'native_code' => ['universal'], 'asset' => ['type' => 'APK', 'url' => $pureApk]],
                    ],
                ], JSON_UNESCAPED_UNICODE),
            ]);
            $this->serve('/apkpure/chatgpt/com.openai.chatgpt', $this->html(
                'Download ChatGPT 1.3.0 Android APK File - APKPure',
                '<main><div class="version-info">1.3.0</div><a href="' . $pureApk . '">Download APK</a></main>'
            ));
            $this->serve('/apkpure/app', $this->html('Top Apps - APKPure', '<ul class="apk-list"><li><article><h2><a href="/apkpure/chatgpt/com.openai.chatgpt">ChatGPT</a></h2></article></li></ul>'));
            $this->source(['address' => 'https://apkpure.com/app', 'per_day' => 0, 'options' => ['platforms' => ['android'], 'search' => true]]);

            Agent::again([$failedRow->id]);
            Agent::work(60);
            $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store(), 'XAPK-only Farsroid page automatically fell back to APKPure standalone APK');

            // 4. Multi-source wanted search: Farsroid returns tutorial (demoted) + XAPK-only (score=1.0), Agent::search does NOT stop early and falls through to APKPure!
            StoreCatalog::save(['banners' => [], 'categories' => []]);
            DB::table('v2_agent_item')->delete();
            DB::table('v2_agent_source')->delete();
            $this->serve('/farsroid-home/', $this->html('فارسروید', "<article><h2><a href=\"$xapkPage\">دانلود ChatGPT 1.3.0</a></h2></article><article><h2><a href=\"$claudePage\">دانلود Claude 1.2.0</a></h2></article>"));
            $this->serve('/?s=chatgpt&feed=rss2', [
                'type' => 'application/rss+xml',
                'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>Search</title>'
                    . '<item><title>آموزش کامل ChatGPT</title><link>' . self::$site . '/tutorial-chatgpt/</link></item>'
                    . '<item><title>دانلود ChatGPT اندروید</title><link>' . $xapkPage . '</link></item>'
                    . '</channel></rss>',
            ]);
            $this->source(['address' => self::$site . '/farsroid-home/', 'per_day' => 0, 'options' => ['platforms' => ['android'], 'search' => true]]);
            $this->source(['address' => 'https://apkpure.com/app', 'per_day' => 0, 'options' => ['platforms' => ['android'], 'search' => true]]);
            $this->source(['wanted' => 'ChatGPT', 'auto' => true, 'options' => ['platforms' => ['android']]]);
            Agent::work(60);
            $this->assertSame([['android', 'ساعت همراه', '1.3.0']], $this->store(), 'multi-source search skipped Farsroid tutorial/XAPK-only and installed from APKPure');
        } finally {
            config(['agent.apkpure_web' => '', 'agent.apkpure_cdn' => '', 'agent.apkpure_api' => '']);
        }

        // 5. Mod-only page with Persian diacritic ("پَچ شده"): blocked by default, accepted ONLY to waiting with warning when allow_mod=true!
        StoreCatalog::save(['banners' => [], 'categories' => []]);
        DB::table('v2_agent_item')->delete();
        DB::table('v2_agent_source')->delete();
        $this->offer('/ap/Tool-1.2.0-Patched.apk', 'clock-1.2.0.apk');
        $modPage = $this->serve('/mod-tool/', $this->html(
            'دانلود Tool 1.2.0 اندروید',
            '<article><h1>Tool</h1><a href="/ap/Tool-1.2.0-Patched.apk">دانلود فایل پَچ شده</a></article>'
        ));
        $strictSrc = $this->source(['wanted' => $modPage, 'auto' => true, 'options' => ['platforms' => ['android'], 'fallback_search' => false]]);
        Agent::work(60);
        $strictRow = DB::table('v2_agent_item')->where('source_id', $strictSrc->id)->first();
        $this->assertSame(Agent::FAILED, $strictRow->state);
        $this->assertStringContainsString('مود/پچ‌شده', (string)$strictRow->note);

        $modSrc = $this->source(['wanted' => $modPage, 'auto' => true, 'options' => ['platforms' => ['android'], 'allow_mod' => true, 'fallback_search' => false]]);
        Agent::work(60);
        $modRow = DB::table('v2_agent_item')->where('source_id', $modSrc->id)->where('state', Agent::WAITS)->first();
        $this->assertNotNull($modRow, 'allow_mod=true fetched patched APK but held it in waiting for admin approval');
        $this->assertStringContainsString('مود/پچ‌شده', (string)$modRow->note);
        $this->assertSame([], $this->store(), 'modded APK never auto-published even with auto=true');

        // 6. Listing page pasted into "wanted" gives clear guidance to move it to "نشانی سایت".
        $listSrc = $this->source(['wanted' => self::$site . '/farsroid-home/', 'options' => ['platforms' => ['android'], 'fallback_search' => false]]);
        Agent::work(60);
        $listRow = DB::table('v2_agent_item')->where('source_id', $listSrc->id)->first();
        $this->assertSame(Agent::FAILED, $listRow->state);
        $this->assertStringContainsString('فیلد «نشانی سایت»', (string)$listRow->note);
    }

    public function testDirectModNeedsOptInAndReviewEvenWithAutomaticPublishing()
    {
        $url = $this->offer('/ap/clock-mod-1.3.0.apk', 'clock-1.3.0.apk');
        $this->source(['wanted' => $url, 'auto' => true]);
        Agent::work(30);
        $this->assertSame(Agent::FAILED, $this->items('state')[0][0]);
        $this->assertStringContainsString('مود/پچ‌شده', $this->items('note')[0][0]);
        $this->assertSame([], $this->store());

        $this->source(['wanted' => $url, 'auto' => true, 'options' => ['allow_mod' => true]]);
        Agent::work(30);
        $row = DB::table('v2_agent_item')->where('state', Agent::WAITS)->first();
        $this->assertNotNull($row);
        $this->assertStringContainsString('مود/پچ‌شده', $row->note);
        $this->assertSame([], $this->store());
    }

    public function testInstallerChecksFinalUrlHeaderAndQueryEvenWhenOtherNamesAreClean()
    {
        $clean = ['headers' => ['Content-Disposition: attachment; filename="clock.apk"']];
        $this->offer('/cdn/clock-Patched.apk', 'clock-1.3.0.apk', $clean);
        $redirect = $this->serve('/download/clock.apk', ['to' => '/cdn/clock-Patched.apk']);
        $query = $this->offer('/file?filename=clock%2Dmod.apk', 'clock-1.3.0.apk', $clean);
        $this->offer('/ap/clock-1.3.0.apk', 'clock-1.3.0.apk', ['headers' => ['Content-Disposition: attachment; filename="Clock-modded.apk"']]);
        $page = $this->serve('/tool/', $this->appPage('/ap/clock-1.3.0.apk'));
        $this->source(['wanted' => implode("\n", [$redirect, $query, $page]), 'auto' => true, 'options' => ['link_only' => true]]);
        Agent::work(30);
        $failed = DB::table('v2_agent_item')->where('state', Agent::FAILED)->pluck('note');
        $this->assertCount(3, $failed);
        foreach ($failed as $note) $this->assertStringContainsString('مود/پچ‌شده', $note);
        $this->assertSame([], $this->store());
    }

    public function testDiscardRemovesOnlyThisAppsDownloadsAndTheirPartialFiles()
    {
        $dir = MusicFiles::ready(MusicFiles::incoming());
        $path = "$dir/agent-app-23";
        $suffixes = ['', '.part', '.about', '-arm64-v8a', '-arm64-v8a.part', '-armeabi-v7a.about'];
        foreach ($suffixes as $suffix) file_put_contents($path . $suffix, 'x');
        file_put_contents($path . '4.part', 'other');
        AppAgent::discard([(object)['id' => 23, 'data' => '{}']]);
        foreach ($suffixes as $suffix) $this->assertFileDoesNotExist($path . $suffix);
        $this->assertFileExists($path . '4.part');
    }

    public function testTemporarilyUnavailableAppIsRetriedInsteadOfReportedMissing()
    {
        $this->serve('/busy/', ['status' => 503]);
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => '<rss version="2.0"><channel><title>x</title><item><title>ساعت همراه</title><link>' . self::$site . '/busy/</link></item></channel></rss>']);
        $this->source(['address' => self::$site . '/apps/']);
        $wanted = $this->source(['wanted' => 'ساعت همراه']);
        Agent::work(30);
        $row = DB::table('v2_agent_item')->where('source_id', $wanted->id)->first();
        $this->assertSame(Agent::FRESH, $row->state);
        $this->assertStringContainsString('503', $row->note);
        $this->assertSame([], AgentBrain::load(Agent::APPS)['results']);
        $this->assertNull($row->url);
        $this->assertGreaterThan(time(), $row->next_at);
    }

    public function testUnsignedWindowsUpdateCannotSilentlyReplaceSignedRelease()
    {
        $this->offer('/dl/setup.exe', 'messenger-5.8.3.exe');
        $url = $this->serve('/messenger/', $this->html('Test Messenger', '<a href="/dl/setup.exe">Download for Windows</a>'));
        $this->source(['address' => $url, 'auto' => true, 'options' => ['platforms' => ['windows']]]);
        Agent::work(30);
        $this->assertSame([['windows', 'Test Messenger', '5.8.3']], $this->store());
        $this->offer('/dl/setup.exe', 'messenger-5.9.0-unsigned.exe');
        $this->nextDay();
        $this->assertSame(Agent::WAITS, $this->items('state')[0][0]);
        $this->assertStringContainsString('امضا', $this->items('note')[0][0]);
        $this->assertSame([['windows', 'Test Messenger', '5.8.3']], $this->store());
    }

    public function testSearchPrefersCleanResultEvenIfModIsAllowedAndRanksFirst()
    {
        $this->offer('/ap/clock-mod-1.3.0.apk', 'clock-1.3.0.apk');
        $this->offer('/ap/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $this->serve('/one/', $this->appPage('/ap/clock-mod-1.3.0.apk'));
        $this->serve('/two/', $this->appPage('/ap/clock-1.2.0.apk'));
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => '<rss version="2.0"><channel><title>x</title>'
            . '<item><title>ساعت همراه</title><link>' . self::$site . '/one/</link></item>'
            . '<item><title>ساعت همراه</title><link>' . self::$site . '/two/</link></item></channel></rss>']);
        $this->source(['address' => self::$site . '/apps/']);
        $this->source(['wanted' => 'ساعت همراه', 'auto' => true, 'options' => ['allow_mod' => true]]);
        Agent::work(30);
        $this->assertSame([['android', 'ساعت همراه', '1.2.0']], $this->store());
    }

    public function testModLabelOnIntermediateButtonIsRetainedForAdminReview()
    {
        $this->offer('/ap/clock-1.3.0.apk', 'clock-1.3.0.apk');
        $this->serve('/download/clock/', $this->appPage('/ap/clock-1.3.0.apk'));
        $page = $this->serve('/clock/', $this->html('Clock', '<div class="downloadbox"><a href="/download/clock/">دانلود نسخه مود شده</a></div>'));
        $this->source(['wanted' => $page, 'auto' => true, 'options' => ['allow_mod' => true]]);
        Agent::work(30);
        $this->assertSame([], $this->store());
        $note = DB::table('v2_agent_item')->where('state', Agent::WAITS)->value('note');
        $this->assertStringContainsString('مود/پچ‌شده', (string)$note);
    }
}
