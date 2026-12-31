<?php

namespace Tests\Unit;

use App\Services\Agent\ApkSources;
use App\Services\Agent\AppFinder;
use App\Services\Agent\AppPackage;
use App\Services\Agent\SitePages;
use App\Services\Agent\SongFinder;
use App\Services\Agent\SongNames;
use App\Services\Agent\SongPlaces;
use App\Services\Agent\WebPage;
use App\Services\Agent\WebReader;
use Tests\TestCase;

/** What the agents make of names, pages and files as strangers write them. */
class AgentReadingTest extends TestCase
{
    // ── Songs ──────────────────────────────────────────────────────────────

    public function testSingerAndSongAreTakenFromThePagesTitle()
    {
        foreach ([
            'دانلود آهنگ جدید محسن چاوشی به نام بهت قول میدم' => ['محسن چاوشی', 'بهت قول میدم'],
            'دانلود آهنگ محسن چاوشی بنام بهت قول میدم با کیفیت 320 + متن' => ['محسن چاوشی', 'بهت قول میدم'],
            'دانلود آهنگ دلبر با صدای سارا' => ['سارا', 'دلبر'],
            'سارا - دلبر' => ['سارا', 'دلبر'],
            'دانلود آهنگ سارا دلبر' => ['سارا', 'دلبر'],
            'دانلود ریمیکس آهنگ سارا به نام دلبر' => ['سارا', 'دلبر (ریمیکس)'],
            'Download New Song By Sara Called Delbar' => ['Sara', 'Delbar'],
            'پخش آنلاین و دانلود آهنگ «دلبر» با صدای سارا | سایت موزیک' => ['سارا', 'دلبر'],
        ] as $title => [$artist, $song]) {
            $read = SongNames::fromTitle($title, ['سارا', 'محسن چاوشی']);
            $this->assertSame([$artist, $song, true], [$read['artist'], $read['title'], $read['sure']], $title);
        }
        $this->assertFalse(SongNames::fromTitle('دانلود آهنگ تو از کجا اومدی')['sure'], 'a song with "از" in it has no singer');
    }

    public function testTheSameSongIsKnownInAnotherSpellingAndAnotherOneIsNot()
    {
        $this->assertTrue(SongNames::same('محسن چاوشي', 'بهت قول مي‌دم', 240000, 'محسن چاوشی', 'بهت قول میدم', 241500));
        $this->assertTrue(SongNames::same('Sara ft. Ali', 'Delbar', 200000, 'Sara', 'Delbar', 200500));
        $this->assertFalse(SongNames::same('سارا', 'دلبر', 200000, 'سارا', 'دلبر (ریمیکس)', 200000));
        $this->assertFalse(SongNames::same('سارا', 'دلبر', 200000, 'کامران', 'دلبر', 200000));
        $this->assertFalse(SongNames::same('سارا', 'دلبر', 200000, 'سارا', 'دلبر', 320000), 'another recording');
        $this->assertFalse(SongNames::same(null, null, 200000, null, null, 200000));
    }

    public function testFilesOfOneSongAreOneSongInTheQualityAskedFor()
    {
        $page = new WebPage('https://music.example/s/', 'text/html; charset=utf-8', '<main>
            <a href="/f/Sara%20-%20Delbar%20[320].mp3">دانلود با کیفیت 320</a><a href="/f/Sara%20-%20Delbar%20[128].mp3">دانلود با کیفیت 128</a>
            <a href="/f/Sara%20-%20Delbar%20(Demo).mp3">پیش نمایش</a><audio src="/f/Sara - Delbar [128].mp3"></audio></main>');
        $songs = SongFinder::onPage($page);
        $this->assertCount(1, $songs);
        $this->assertStringContainsString('128', $songs[0]['files'][0]);
        $this->assertStringContainsString('320', SongFinder::onPage($page, 320)[0]['files'][0]);
    }

    public function testASectionIsChosenByWhatThePageAndTheFileSay()
    {
        $sections = [1 => 'پاپ', 2 => 'رپ', 3 => 'سنتی', 4 => 'شاد'];
        $this->assertSame([2], SongPlaces::choose($sections, ['آهنگ رپ', 'Hip-Hop'], [], 0));
        $this->assertSame([], SongPlaces::choose($sections, ['خبر'], [], 0));
        $this->assertSame([3], SongPlaces::choose($sections, [], [3 => 5], 5), 'where the singer\'s other songs are');
    }

    // ── Apps ───────────────────────────────────────────────────────────────

    public function testFilesOfOneAppShareAKeyWhateverTheirVersion()
    {
        foreach ([
            'Telegram-v11.2.0(Farsroid.Com).apk' => ['telegram', '11.2.0'],
            'Telegram.Desktop.5.8.3.x64_Soft98.iR.exe' => ['telegram', '5.8.3'],
            'v2rayNG_1.9.1_arm64-v8a.apk' => ['v2rayng', '1.9.1'],
            'v2rayN-windows-64.exe' => ['v2rayn', null],
            'app-arm64-v8a-release.apk' => ['', null],
            'Telegram-X-0.27.5.apk' => ['telegram x', '0.27.5'],
            'WhatsApp Messenger 2.24.25.78 beta.apk' => ['whatsapp messenger', '2.24.25.78'],
            'Rubika v12.apk' => ['rubika', '12'],
            'Notepad++.8.7.4.Installer.x64.exe' => ['notepad plus plus', '8.7.4'],
        ] as $name => [$key, $version]) {
            $this->assertSame([$key, $version], [AppFinder::key($name), AppFinder::version($name)], $name);
        }
    }

    public function testAnAppsNameIsReadFromThePagesTitle()
    {
        foreach ([
            'دانلود Telegram 11.2.1 – برنامه رسمی تلگرام اندروید' => 'Telegram',
            'دانلود برنامه اینستاگرام Instagram 350.0.0 برای اندروید' => 'اینستاگرام Instagram',
            'دانلود نرم‌افزار WinRAR 7.01 Final – فشرده سازی' => 'WinRAR',
            'دانلود رایگان بازی کلش آف کلنز | Clash of Clans' => 'کلش آف کلنز',
            'تلگرام' => 'تلگرام',
        ] as $title => $name) $this->assertSame($name, AppFinder::named($title), $title);
    }

    public function testAnInstallerSaysWhatItIs()
    {
        $read = fn (string $name) => AppPackage::read(base_path("tests/fixtures/agent/$name"));
        $one = $read('clock-1.2.0.apk');
        $this->assertSame(['apk', 'ir.example.clock', 'ساعت همراه', '1.2.0', 12, 24, []], [$one['type'], $one['id'], $one['name'], $one['version'], $one['build'], $one['needs'], $one['runs']]);
        $this->assertSame([144, 144], array_slice(getimagesizefromstring($one['icon']), 0, 2));
        $two = $read('clock-1.3.0.apk');
        $this->assertSame([13, $one['signer']], [$two['build'], $two['signer']]);
        $this->assertNotSame($one['signer'], $read('clock-1.3.0-other-signer.apk')['signer']);
        // Signed in the old way, by the same people.
        $this->assertSame([$one['signer'], ['arm64-v8a', 'armeabi-v7a']], [$read('clock-1.3.0-universal.apk')['signer'], $read('clock-1.3.0-universal.apk')['runs']]);
        $this->assertSame(['arm64-v8a'], $read('clock-1.3.0-arm64-v8a.apk')['runs']);

        $program = $read('messenger-5.8.3.exe');
        $this->assertSame(['exe', 'Test Messenger', '5.8.3', 'Test Company Ltd', ['x64']], [$program['type'], $program['name'], $program['version'], $program['signer'], $program['runs']]);
        // Blue above, half-transparent red below: neither upside down nor with colours mixed up.
        $icon = imagecreatefromstring($program['icon']);
        $this->assertSame([48, ['red' => 20, 'green' => 90, 'blue' => 220, 'alpha' => 0]], [imagesx($icon), imagecolorsforindex($icon, imagecolorat($icon, 5, 5))]);
        $this->assertSame(['red' => 240, 'green' => 60, 'blue' => 30, 'alpha' => 63], imagecolorsforindex($icon, imagecolorat($icon, 5, 40)));
        $this->assertSame([256, 256], array_slice(getimagesizefromstring($read('messenger-5.9.0.exe')['icon']), 0, 2));
        $this->assertNull($read('messenger-5.9.0-unsigned.exe')['signer']);
    }

    public function testABrokenInstallerIsNoneAndBreaksNothing()
    {
        $path = tempnam(sys_get_temp_dir(), 'app');
        mt_srand(7);
        foreach (['clock-1.3.0.apk', 'messenger-5.8.3.exe'] as $name) {
            $bytes = file_get_contents(base_path("tests/fixtures/agent/$name"));
            for ($i = 0; $i < 60; $i++) {
                $broken = $i % 2 ? substr($bytes, 0, mt_rand(1, strlen($bytes) - 1)) : $bytes;
                for ($k = 0; $k < 40; $k++) $broken[mt_rand(0, strlen($broken) - 1)] = chr(mt_rand(0, 255));
                file_put_contents($path, $broken);
                $read = AppPackage::read($path);
                $this->assertTrue($read === null || is_array($read));
            }
        }
        unlink($path);
    }

    // ── Sites ──────────────────────────────────────────────────────────────

    public function testAddressesOfOneKindHaveOneShape()
    {
        $this->assertSame('/song/{s}', SitePages::shape('https://a.example/song/sara-delbar/'));
        $this->assertSame(SitePages::shape('https://a.example/12345/'), SitePages::shape('https://a.example/99/'));
        $this->assertNotSame(SitePages::shape('https://a.example/singer/sara-m/'), SitePages::shape('https://a.example/song/sara-m/'));
        $this->assertTrue(SitePages::near('https://dl.a.example/x.apk', 'https://www.a.example/'));
        $this->assertFalse(SitePages::near('https://nota.example/x', 'https://a.example/'));
    }

    public function testOnlyThePublicInternetIsPublic()
    {
        foreach (['8.8.8.8', '185.143.232.1', '2606:4700::1111'] as $address) $this->assertTrue(WebReader::isPublic($address), $address);
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '172.31.255.255', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '255.255.255.255',
            '::1', '::', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', 'words'] as $address) $this->assertFalse(WebReader::isPublic($address), $address);
        $this->assertTrue(WebReader::isPublic('172.32.0.1'), 'the network ends before it');
    }

    public function testRobotsRulesAreReadAsTheyAreMeant()
    {
        $rules = WebReader::rules("User-agent: googlebot\nDisallow: /\n\nUser-agent: *\nDisallow: /wp-admin/\nDisallow: /*.zip$\nAllow: /wp-admin/open\n");
        $this->assertTrue(WebReader::permits($rules, '/song/one'));
        $this->assertFalse(WebReader::permits($rules, '/wp-admin/x'));
        $this->assertTrue(WebReader::permits($rules, '/wp-admin/open'));
        $this->assertFalse(WebReader::permits($rules, '/a/b.zip'));
        $this->assertTrue(WebReader::permits($rules, '/a/b.zip?x=1'));
        $this->assertFalse(WebReader::permits(WebReader::rules("User-agent: DrMobileAgent\nDisallow: /\nUser-agent: *\nAllow: /"), '/'), 'a rule for this very reader');
    }

    public function testLinksBecomeWholeAddresses()
    {
        $join = fn (string $link) => WebReader::join('https://a.example/music/list.html?p=2', $link);
        $this->assertSame('https://a.example/f/%D8%B3%20x.mp3', $join('/f/س x.mp3'));
        $this->assertSame('https://a.example/music/b.mp3', $join('b.mp3#t=3'));
        $this->assertSame('https://b.example/c?x=1&y=2', $join('//b.example/c?x=1&amp;y=2'));
        foreach (['#top', 'javascript:void(0)', 'mailto:a@b.example', 'data:text/html,x', 'file:///etc/passwd', ''] as $link) $this->assertNull($join($link), $link);
    }

    // ── Smart Iranian & foreign compatibility ──────────────────────────────

    public function testPersianZwnjLeadingSiteNamesAndForeignSongTitlesAreParsed()
    {
        foreach ([
            'دانلود تک‌آهنگ جدید محسن چاوشی به‌نام بهت قول میدم (1404)' => ['محسن چاوشی', 'بهت قول میدم'],
            'موزیک فا | دانلود آهنگ جدید سارا به نام باران با کیفیت ۳۲۰' => ['سارا', 'باران'],
            'Delbar | Sara' => ['Sara', 'Delbar'],
            'Blinding Lights - Single by The Weeknd (2020)' => ['The Weeknd', 'Blinding Lights'],
            'The Weeknd - Blinding Lights (Official Audio)' => ['The Weeknd', 'Blinding Lights'],
            'The Weeknd - Save Your Tears (Lyric Video)' => ['The Weeknd', 'Save Your Tears'],
        ] as $title => [$artist, $song]) {
            $read = SongNames::fromTitle($title, ['سارا', 'Sara', 'محسن چاوشی']);
            $this->assertSame([$artist, $song, true], [$read['artist'], $read['title'], $read['sure']], $title);
        }
        $sections = [1 => 'لوفای', 2 => 'راک', 3 => 'فولکلور'];
        $this->assertSame([1], SongPlaces::choose($sections, ['Lo-Fi Beats', 'Chill'], [], 0));
    }

    public function testCrossScriptPersianAndLatinNamesMatchAndBuildSearchFallbacks()
    {
        $this->assertSame(1.0, SongNames::answers('تلگرام', 'Download Telegram Messenger'));
        $this->assertSame(1.0, SongNames::answers('WhatsApp', 'دانلود برنامه واتساپ برای اندروید'));
        $this->assertSame(1.0, SongNames::answers('دیجی کالا', 'Download Digikala APK'));
        $this->assertSame(1.0, SongNames::answers('محسن چاوشی', 'Mohsen Chavoshi - Behet Ghol Midam'));
        $this->assertSame(0.0, SongNames::answers('باران', 'برف'));
        $this->assertSame(0.0, SongNames::answers('سارا', 'Kamran'));

        $this->assertSame('telegram', SongNames::searchFallback('تلگرام'));
        $this->assertSame('telegram', SongNames::searchFallback('دانلود تلگرام Telegram'));
        $this->assertNotNull(SongNames::searchFallback('سارا باران'));
        $this->assertNull(SongNames::searchFallback('Telegram'));
    }

    public function testElementorHeadersJsonLdPlaylistsBandcampAndActionsAreRead()
    {
        $html = <<<'HTML'
<!doctype html><html><head>
<meta property="og:site_name" content="موزیک‌فا">
<link rel="next" href="/songs/page/2/">
<script type="application/ld+json">
{"@context":"https://schema.org","@graph":[
  {"@type":"MusicRecording","name":"باران","byArtist":{"@type":"MusicGroup","name":"سارا"},"inAlbum":{"@type":"MusicAlbum","name":"فصل‌ها"},"genre":["پاپ","Pop"],"image":"https://music.example/ld-cover.jpg","audio":{"@type":"AudioObject","contentUrl":"https://dl.music.example/ld-baran.mp3"}},
  {"@type":"SoftwareApplication","name":"Clock Pro","softwareVersion":"2.1.0","description":"Smart alarm","image":"https://app.example/icon.png","downloadUrl":"https://app.example/dl/clock.apk"}
]}
</script>
</head><body>
<div class="elementor-widget-container">
  <article class="post-card">
    <header class="entry-header"><h2><a href="/song/baran/">دانلود آهنگ سارا به نام باران</a></h2></header>
    <button data-url="/dl/baran?q=320">دانلود با کیفیت ۳۲۰</button>
  </article>
</div>
<div class="sticky-player"><audio src="/bg/sticky.mp3"></audio></div>
<form action="/find" method="get"><input type="search" name="q" placeholder="جستجو در آهنگ‌ها"></form>
<script>var track = "https://dl.music.example/Sara - Baran 320.mp3?token=abc&sig=1";</script>
</body></html>
HTML;
        $page = new WebPage('https://music.example/songs/', 'text/html; charset=utf-8', $html);

        $songLinks = array_values(array_filter($page->links(), fn ($l) => str_ends_with($l['url'], '/song/baran/')));
        $this->assertCount(1, $songLinks);
        $this->assertFalse($songLinks[0]['frame'], 'Elementor widget + <article><header> is content, not site chrome');

        $files = $page->files(['mp3']);
        $byUrl = [];
        foreach ($files as $f) $byUrl[$f['url']] = $f;
        $this->assertArrayHasKey('https://dl.music.example/Sara%20-%20Baran%20320.mp3?token=abc&sig=1', $byUrl);
        $this->assertArrayHasKey('https://dl.music.example/ld-baran.mp3', $byUrl);
        $this->assertTrue($byUrl['https://music.example/bg/sticky.mp3']['frame'], 'sticky player audio is marked as frame');

        $ldMusic = $page->structuredMusic();
        $this->assertSame(['باران', 'سارا', 'فصل‌ها', 'https://music.example/ld-cover.jpg'], [$ldMusic['title'], $ldMusic['artist'], $ldMusic['album'], $ldMusic['picture']]);
        $ldApp = $page->structuredApp();
        $this->assertSame(['Clock Pro', '2.1.0', 'Smart alarm', 'https://app.example/icon.png'], [$ldApp['name'], $ldApp['version'], $ldApp['about'], $ldApp['picture']]);
        $this->assertSame(['https://app.example/dl/clock.apk'], $ldApp['files']);

        $this->assertSame('https://music.example/songs/page/2/', $page->nextPage(2));
        $this->assertSame(['https://music.example/find', 'q', []], $page->searchForm());
        $this->assertNotEmpty(array_filter($page->actions(), fn ($a) => $a['url'] === 'https://music.example/dl/baran?q=320'));

        // M3U, HLS exclusion, and PLS playlists.
        $m3u = new WebPage('https://radio.example/list.m3u', 'audio/x-mpegurl', "#EXTM3U\n#EXTINF:180,Sara - Baran\n/audio/baran.mp3\n");
        $this->assertTrue($m3u->isPlaylist());
        $this->assertSame([['url' => 'https://radio.example/audio/baran.mp3', 'name' => 'Sara - Baran']], $m3u->playlistEntries());

        $hls = new WebPage('https://radio.example/stream.m3u8', 'application/vnd.apple.mpegurl', "#EXTM3U\n#EXT-X-TARGETDURATION:10\nseg1.ts\n");
        $this->assertSame([], $hls->playlistEntries(), 'HLS segment playlists are skipped');

        $pls = new WebPage('https://radio.example/list.pls', 'audio/x-scpls', "[playlist]\nFile1=https://radio.example/a.mp3\nTitle1=Kamran - Darya\nNumberOfEntries=1\n");
        $this->assertTrue($pls->isPlaylist());
        $this->assertSame([['url' => 'https://radio.example/a.mp3', 'name' => 'Kamran - Darya']], $pls->playlistEntries());

        // Bandcamp data-tralbum metadata.
        $tralbum = htmlspecialchars(json_encode([
            'artist' => 'Kiosk',
            'current' => ['title' => 'Album One'],
            'trackinfo' => [
                ['title' => 'Track A', 'file' => ['mp3-128' => 'https://t4.bcbits.com/stream/a.mp3?t=1']],
                ['title' => 'Track B', 'file' => ['mp3-128' => 'https://t4.bcbits.com/stream/b.mp3?t=2']],
            ],
        ]), ENT_QUOTES, 'UTF-8');
        $bc = new WebPage('https://kiosk.bandcamp.com/album/one', 'text/html', "<head><meta property=\"og:image\" content=\"https://f4.bcbits.com/img/cover.jpg\"></head><script data-tralbum=\"$tralbum\"></script>");
        $bcData = $bc->bandcampTracks();
        $this->assertNotNull($bcData);
        $this->assertCount(2, $bcData['tracks']);
        $this->assertSame('Kiosk - Track A', $bcData['tracks'][0]['name']);
        $this->assertSame('https://f4.bcbits.com/img/cover.jpg', $bcData['picture']);
    }

    public function testMultiCategoryHomepagesAndDottedPackageIdsGroupCleanly()
    {
        $this->assertSame('/en/packages/{s}', SitePages::shape('https://f-droid.org/en/packages/ir.example.clock/'));

        $nested = new WebPage('https://soft.example/', 'text/html', '<main>
            <a href="/software/internet/firefox-130.html">دانلود فایرفاکس</a>
            <a href="/software/media/vlc-player.html">دانلود وی ال سی</a>
            <a href="/software/tools/winrar-7.html">دانلود وین رر</a>
        </main>');
        $groups = SitePages::groups($nested);
        $this->assertArrayHasKey('/software/{s}/{s}.html', $groups);
        $this->assertCount(3, $groups['/software/{s}/{s}.html']);

        $mixed = new WebPage('https://dl.example/', 'text/html', '<main>
            <article class="post"><h2><a href="/mobile/telegram-11/">دانلود تلگرام 11</a></h2></article>
            <article class="post"><h2><a href="/windows/winrar-7/">دانلود وین رر 7</a></h2></article>
        </main>');
        $mixedGroups = SitePages::groups($mixed);
        $this->assertArrayHasKey('@cards', $mixedGroups);
        $this->assertCount(2, $mixedGroups['@cards']);
    }

    public function testAppNameKeysSiteStampsAndPersianTitlesAreNormalized()
    {
        $this->assertSame(['winrar', '7.01'], [AppFinder::key('Soft98.iR-WinRAR-7.01.exe'), AppFinder::version('Soft98.iR-WinRAR-7.01.exe')]);
        $this->assertSame('واتساپ', AppFinder::named('سافت۹۸ | دانلود برنامه واتساپ ۲.۲۴.۲۵ برای اندروید'));
        $this->assertSame('تلگرام', AppFinder::named('دانلود تلگرام برای اندروید'));
        $this->assertSame('2.24.25', AppFinder::version('WhatsApp-۲.۲۴.۲۵.apk'));

        foreach ([
            'To-Do List -لیست وظایف+ردیاب جلوگیری از فراموشی' => 'To-Do List',
            'HTML Viewer -برنامه نمایش سورس و کد اچ تی ام ال' => 'HTML Viewer',
            'دانلود HTML to APK Builder؛ ابزار ساخت اپلیکیشن اندروید' => 'HTML to APK Builder',
            '1. دانلود تلگرام ۱۱.۲.۰ – پیام رسان' => 'تلگرام',
            '#2 WhatsApp Messenger + نسخه مود شده' => 'WhatsApp Messenger',
            'Phases of the Moon Pro 7.2.1 – اپلیکیشن فاز های ماه مخصوص اندروید' => 'Phases of the Moon Pro',
            '7-Zip 24.08' => '7-Zip',
            '1Password 8.10' => '1Password',
        ] as $title => $expected) {
            $this->assertSame($expected, AppFinder::named($title), $title);
        }
    }

    public function testChunkedSecureJsonAtobDownloadBoxesAndRankedChartCardsAreParsed()
    {
        $payload = json_encode([
            ['url' => 'https://www.dl.farsroid.com/ap/Telegram-11.2.0(www.Farsroid.com).apk', 'title' => 'دانلود فایل نصبی اصلی (بدون مود)'],
            ['url' => 'https://www.dl.farsroid.com/ap/Telegram-11.2.0-Mod(www.Farsroid.com).apk', 'title' => 'دانلود نسخه مود شده'],
        ], JSON_UNESCAPED_UNICODE);
        $b64 = base64_encode($payload);
        $parts = str_split($b64, 30);
        $spans = implode('', array_map(fn ($p) => '<span data-j="' . $p . '"></span>', $parts));
        $atobUrl = base64_encode('https://cdn.example/files/tool-2.0.exe');
        $atobParts = str_split($atobUrl, 12);

        $appHtml = '<!doctype html><html><body><main>'
            . '<div id="secure-json">' . $spans . '</div>'
            . '<ul class="download-links" data-post-id="4455" data-post-version="11.2.0"></ul>'
            . '<script>var u = atob("' . implode('" + "', $atobParts) . '");</script>'
            . '</main></body></html>';
        $appPage = new WebPage('https://www.farsroid.com/telegram-messenger/', 'text/html; charset=utf-8', $appHtml);

        $files = $appPage->files(['apk', 'exe']);
        $byUrl = [];
        foreach ($files as $f) $byUrl[$f['url']] = $f;
        $this->assertArrayHasKey('https://www.dl.farsroid.com/ap/Telegram-11.2.0(www.Farsroid.com).apk', $byUrl);
        $this->assertStringContainsString('بدون مود', $byUrl['https://www.dl.farsroid.com/ap/Telegram-11.2.0(www.Farsroid.com).apk']['text']);
        $this->assertArrayHasKey('https://cdn.example/files/tool-2.0.exe', $byUrl);
        $this->assertSame(['https://www.farsroid.com/api/download-box/?post_id=4455&post_version=11.2.0'], $appPage->downloadBoxUrls());

        // Compact ranked chart (no <h2>/<h3>) with period-switcher tabs, sidebar <article>, and related-posts <article>.
        $chartHtml = <<<'HTML'
<!doctype html><html><body>
<main>
  <div class="period-tabs">
    <a href="/most-downloaded-apps-of-day/">برنامه پردانلود امروز</a>
    <a href="/most-downloaded-apps-of-week/">برنامه پردانلود هفته</a>
    <a href="/most-downloaded-apps-of-year/">برنامه پردانلود سال</a>
  </div>
  <ul class="most-downloaded">
    <li><span class="rank">1</span><a href="/telegram-messenger/"><img data-src="/wp-content/uploads/tg.webp" src="data:image/gif;base64,R0lGOD" alt="Telegram"><span>۱- دانلود تلگرام ۱۱.۲.۰</span></a></li>
    <li><span class="rank">2</span><a href="/rubika/"><img data-src="/wp-content/uploads/rubika.webp" alt="Rubika"><span>۲- دانلود روبیکا</span></a></li>
  </ul>
  <section class="related-posts">
    <article><h2><a href="/related-game/">بازی مرتبط</a></h2></article>
  </section>
</main>
<aside class="sidebar-single">
  <article><h2><a href="/sidebar-promo/">بازی تبلیغاتی</a></h2></article>
</aside>
</body></html>
HTML;
        $chart = new WebPage('https://www.farsroid.com/most-downloaded-apps-of-month/', 'text/html; charset=utf-8', $chartHtml);
        $groups = SitePages::groups($chart);
        $this->assertArrayHasKey('@cards', $groups);
        $this->assertSame([
            'https://www.farsroid.com/telegram-messenger/',
            'https://www.farsroid.com/rubika/',
        ], array_column($groups['@cards'], 'url'), 'only ranked app cards are kept; tabs, sidebar, and related posts are excluded');
        $this->assertSame('@cards', SitePages::likely($groups, '/دانلود|برنامه|app/iu')[0]);
    }

    public function testSitemapsPlaylistsHydrationMicrodataAndAppVersionsAreParsed()
    {
        // 1. XML sitemap (<urlset>) sorted newest-first by <lastmod> + <sitemapindex>.
        $sitemapXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<url><loc>https://site.example/app/older-app/</loc><lastmod>2025-01-01T10:00:00Z</lastmod></url>'
            . '<url><loc>https://site.example/app/newer-app/</loc><lastmod>2026-12-20T12:00:00Z</lastmod></url>'
            . '</urlset>';
        $sitemap = new WebPage('https://site.example/sitemap.xml', 'application/xml', $sitemapXml);
        $this->assertTrue($sitemap->isSitemap());
        $sm = $sitemap->sitemapEntries();
        $this->assertCount(2, $sm['entries']);
        $this->assertSame('https://site.example/app/newer-app/', $sm['entries'][0]['url'], 'newest lastmod comes first');
        $this->assertSame('https://site.example/app/older-app/', $sm['entries'][1]['url']);

        $indexXml = '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<sitemap><loc>https://site.example/post-sitemap.xml</loc><lastmod>2026-12-25</lastmod></sitemap>'
            . '</sitemapindex>';
        $index = new WebPage('https://site.example/sitemap_index.xml', 'text/xml', $indexXml);
        $this->assertTrue($index->isSitemap());
        $this->assertSame(['https://site.example/post-sitemap.xml'], $index->sitemapEntries()['sitemaps']);

        // 2. WordPress wp-playlist-script + APlayer JS audio lists.
        $wpPlaylist = '<script type="application/json" class="wp-playlist-script">'
            . json_encode([
                'tracks' => [
                    ['src' => 'https://cdn.example/wp/s1.mp3', 'title' => 'شب بارانی', 'meta' => ['artist' => 'همایون شجریان'], 'thumb' => ['src' => 'https://cdn.example/wp/c1.jpg']],
                ],
            ], JSON_UNESCAPED_UNICODE)
            . '</script>';
        $wpPage = new WebPage('https://music.example/playlist', 'text/html', "<html><body>$wpPlaylist</body></html>");
        $wpTracks = $wpPage->playerTracks();
        $this->assertCount(1, $wpTracks);
        $this->assertSame('https://cdn.example/wp/s1.mp3', $wpTracks[0]['url']);
        $this->assertSame('همایون شجریان - شب بارانی', $wpTracks[0]['name']);

        $apPage = new WebPage('https://music.example/ap', 'text/html', '<html><body><script>new APlayer({audio:[{name:"پاییز",artist:"چاوشی",url:"https://cdn.example/ap/s2.mp3",cover:"https://cdn.example/ap/c2.jpg"}]});</script></body></html>');
        $apTracks = $apPage->playerTracks();
        $this->assertCount(1, $apTracks);
        $this->assertSame('https://cdn.example/ap/s2.mp3', $apTracks[0]['url']);
        $this->assertSame('چاوشی - پاییز', $apTracks[0]['name']);

        // 3. SPA hydration (__NEXT_DATA__ & window.__INITIAL_STATE__) + og:audio + HTML5 Microdata.
        $nextJson = json_encode([
            'props' => [
                'pageProps' => [
                    'track' => ['title' => 'آسمان آبی', 'artist' => 'سارا', 'audioUrl' => 'https://cdn.example/next/sky.mp3', 'cover' => 'https://cdn.example/next/sky.jpg'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $spaHtml = '<html><head>'
            . '<meta property="og:title" content="آسمان آبی">'
            . '<meta property="og:audio" content="https://cdn.example/og/sky.mp3">'
            . '<meta property="music:musician" content="سارا">'
            . '</head><body>'
            . '<script id="__NEXT_DATA__" type="application/json">' . $nextJson . '</script>'
            . '<script>window.__INITIAL_STATE__ = {"app":{"name":"SkyApp","softwareVersion":"4.2.1","downloadUrl":"https://cdn.example/sky-4.2.1.apk"}};</script>'
            . '</body></html>';
        $spa = new WebPage('https://spa.example/sky', 'text/html', $spaHtml);
        $hydrated = $spa->hydrationData();
        $this->assertSame(['https://cdn.example/next/sky.mp3'], $hydrated['audio']);
        $this->assertSame(['https://cdn.example/sky-4.2.1.apk'], $hydrated['installers']);
        $this->assertSame('4.2.1', $hydrated['version']);
        $musicMeta = $spa->structuredMusic();
        $this->assertNotNull($musicMeta);
        $this->assertContains('https://cdn.example/og/sky.mp3', $musicMeta['files']);
        $this->assertContains('https://cdn.example/next/sky.mp3', $musicMeta['files']);
        $this->assertSame('سارا', $musicMeta['artist']);

        $appMeta = $spa->structuredApp();
        $this->assertNotNull($appMeta);
        $this->assertSame('4.2.1', $appMeta['version']);
        $this->assertContains('https://cdn.example/sky-4.2.1.apk', $appMeta['files']);

        // 4. HTML5 Microdata & Persian/English spec table appVersion() + AppFinder::cleanVersion().
        $tableHtml = '<html><body><main><article itemscope itemtype="https://schema.org/SoftwareApplication">'
            . '<h1 itemprop="name">تلگرام</h1>'
            . '<table class="info"><tr><th>آخرین نسخه</th><td>۱۱.۵.۲</td></tr></table>'
            . '<span itemprop="softwareVersion">11.5.2</span>'
            . '<a itemprop="downloadUrl" href="https://dl.example/tg.apk">دانلود</a>'
            . '</article></main></body></html>';
        $tablePage = new WebPage('https://soft.example/tg', 'text/html', $tableHtml);
        $this->assertSame('11.5.2', $tablePage->appVersion());
        $this->assertSame('11.5.2', $tablePage->structuredApp()['version']);

        $persianOnly = new WebPage('https://soft.example/p', 'text/html', '<html><body><main><ul><li>نسخه برنامه: ۲.۳۱.۵</li></ul></main></body></html>');
        $this->assertSame('2.31.5', $persianOnly->appVersion());
        $this->assertSame('2.31.5', AppFinder::version('نسخه ۲.۳۱.۵'));
        $this->assertSame('2.31.5', AppFinder::cleanVersion('v۲.۳۱.۵ (جدید)'));
    }

    public function testApkPureAndApkMirrorUrlClassificationTitleCleaningAndBundleRejection()
    {
        // APKPure URL classification across desktop, mobile, .net, localized, 2-letter slug, /p/, CDN, and listing pages.
        $pureCases = [
            'https://apkpure.com/telegram/org.telegram.messenger' => ['app', 'org.telegram.messenger', 'https://apkpure.com/telegram/org.telegram.messenger', false],
            'https://apkpure.net/fa/telegram/org.telegram.messenger/download/5211-APK' => ['app', 'org.telegram.messenger', 'https://apkpure.net/telegram/org.telegram.messenger', false],
            'https://m.apkpure.com/whatsapp-messenger/com.whatsapp/versions' => ['app', 'com.whatsapp', 'https://apkpure.com/whatsapp-messenger/com.whatsapp', false],
            'https://apkpure.com/vk/com.vkontakte.android' => ['app', 'com.vkontakte.android', 'https://apkpure.com/vk/com.vkontakte.android', false],
            'https://apkpure.com/fa/vk/com.vkontakte.android' => ['app', 'com.vkontakte.android', 'https://apkpure.com/vk/com.vkontakte.android', false],
            'https://apkpure.com/p/com.whatsapp' => ['app', 'com.whatsapp', 'https://apkpure.com/p/com.whatsapp', false],
            'https://d.apkpure.com/b/APK/com.whatsapp?version=latest' => ['cdn', 'com.whatsapp', 'https://apkpure.com/p/com.whatsapp', false],
            'https://d.cdnpure.com/b/XAPK/com.example.game?version=latest' => ['cdn', 'com.example.game', 'https://apkpure.com/p/com.example.game', true],
            'https://apkpure.com/' => ['list', null, 'https://apkpure.com/', false],
            'https://apkpure.com/app' => ['list', null, 'https://apkpure.com/app', false],
            'https://apkpure.com/communication' => ['list', null, 'https://apkpure.com/communication', false],
            'https://apkpure.com/developer/Telegram%20FZ-LLC' => ['list', null, 'https://apkpure.com/developer/Telegram%20FZ-LLC', false],
            'https://apkpure.com/search?q=telegram' => ['list', null, 'https://apkpure.com/search?q=telegram', false],
            'https://apkpure.com/how-to/install-xapk' => ['list', null, 'https://apkpure.com/how-to/install-xapk', false],
        ];
        foreach ($pureCases as $url => [$kind, $pkg, $canonical, $xapk]) {
            $this->assertTrue(ApkSources::isApkPure($url), $url);
            $p = ApkSources::parseApkPureUrl($url);
            $this->assertSame([$kind, $pkg, $canonical, $xapk], [$p['kind'], $p['package'], $p['canonical'], $p['xapk']], $url);
        }

        // APKMirror URL classification across all 8 page kinds.
        $mirrorCases = [
            'https://www.apkmirror.com/apk/imranr98/obtainium/' => ['app', 'imranr98', 'obtainium', 'https://www.apkmirror.com/apk/imranr98/obtainium/'],
            'https://www.apkmirror.com/apk/imranr98/obtainium/feed/' => ['app_feed', 'imranr98', 'obtainium', 'https://www.apkmirror.com/apk/imranr98/obtainium/'],
            'https://www.apkmirror.com/apk/imranr98/obtainium/obtainium-1-2-2-2-release/' => ['release', 'imranr98', 'obtainium', 'https://www.apkmirror.com/apk/imranr98/obtainium/'],
            'https://www.apkmirror.com/apk/imranr98/obtainium/obtainium-1-2-2-2-release/obtainium-1-2-2-2-android-apk-download/' => ['variant', 'imranr98', 'obtainium', 'https://www.apkmirror.com/apk/imranr98/obtainium/'],
            'https://www.apkmirror.com/apk/imranr98/obtainium/obtainium-1-2-2-2-release/obtainium-1-2-2-2-android-apk-download/download/?key=xyz' => ['download_interstitial', 'imranr98', 'obtainium', 'https://www.apkmirror.com/apk/imranr98/obtainium/'],
            'https://www.apkmirror.com/wp-content/themes/APKMirror/download.php?id=99&key=xyz' => ['download_php', null, null, 'https://www.apkmirror.com/wp-content/themes/APKMirror/download.php?id=99&key=xyz'],
            'https://www.apkmirror.com/apk/google-inc/' => ['list', 'google-inc', null, 'https://www.apkmirror.com/apk/google-inc/'],
            'https://www.apkmirror.com/apk/google-inc/page/2/' => ['list', 'google-inc', null, 'https://www.apkmirror.com/apk/google-inc/page/2/'],
            'https://www.apkmirror.com/apk/google-inc/feed/' => ['list_feed', 'google-inc', null, 'https://www.apkmirror.com/apk/google-inc/feed/'],
            'https://www.apkmirror.com/uploads/feed/' => ['list_feed', null, null, 'https://www.apkmirror.com/uploads/feed/'],
            'https://www.apkmirror.com/categories/tools/' => ['list', null, null, 'https://www.apkmirror.com/categories/tools/'],
            'https://www.apkmirror.com/popular-apps/' => ['list', null, null, 'https://www.apkmirror.com/popular-apps/'],
            'https://www.apkmirror.com/?post_type=app_release&searchtype=app&s=obtainium' => ['list', null, null, 'https://www.apkmirror.com/?post_type=app_release&searchtype=app&s=obtainium'],
        ];
        foreach ($mirrorCases as $url => [$kind, $dev, $app, $canonical]) {
            $this->assertTrue(ApkSources::isApkMirror($url), $url);
            $p = ApkSources::parseApkMirrorUrl($url);
            $this->assertSame([$kind, $dev, $app, $canonical], [$p['kind'], $p['dev'], $p['app'], $p['canonical']], $url);
        }

        // Title and version cleaning (must never mistake "Android 8.0+" for the app version).
        $this->assertSame('Telegram', ApkSources::cleanApkPureTitle('Download Telegram 11.2.0 Android APK File - APKPure'));
        $this->assertSame('WhatsApp Messenger', ApkSources::cleanApkPureTitle('WhatsApp Messenger APK for Android Download'));
        $this->assertSame('Obtainium', ApkSources::cleanApkMirrorTitle('Obtainium 1.2.2.2 (Android 8.0+) APK Download by ImranR98 - APKMirror'));
        $this->assertSame('1.2.2.2', ApkSources::apkMirrorVersionFromTitle('Obtainium 1.2.2.2 (Android 8.0+) APK Download by ImranR98'));
        $this->assertSame('30.1.50', ApkSources::apkMirrorVersionFromTitle('Emacs 30.1.50 Android 8.0+ APK Download'));
        $this->assertSame('Telegram', AppFinder::named('Download Telegram APK for Android - APKPure'));
        $this->assertSame('Obtainium', AppFinder::named('Obtainium 1.2.2.2 APK Download by ImranR98 - APKMirror'));

        // Critical platform() check: .xapk and .apkm must NEVER fall through to Android APK MIME type.
        $this->assertNull(AppFinder::platform('application/vnd.android.package-archive', 'game-1.0.xapk'));
        $this->assertNull(AppFinder::platform('application/vnd.android.package-archive', 'app-2.0.apkm'));
        $this->assertNull(AppFinder::platform('application/vnd.android.package-archive', 'split.apks'));
        $this->assertSame('android', AppFinder::platform('application/vnd.android.package-archive', 'download.php'));
        $this->assertSame('android', AppFinder::platform('', 'clock-1.3.0.apk'));

        // Ephemeral link detection: APKMirror download.php expires, APKPure CDN does not.
        $this->assertTrue(ApkSources::isEphemeralDownload('https://www.apkmirror.com/wp-content/themes/APKMirror/download.php?id=123&key=abc'));
        $this->assertFalse(ApkSources::isEphemeralDownload('https://d.apkpure.com/b/APK/com.whatsapp?version=latest'));
    }

    public function testFarsroidDisambiguationAliasesModNegationAndEncodedActions()
    {
        // Underscore/compact ABI and Android API tokens collapse into one app key, while Telegram X stays distinct.
        $this->assertSame('chatgpt', AppFinder::key('ChatGPT_1.2026.10_arm64_v8a_Farsroid.apk'));
        $this->assertSame('chatgpt', AppFinder::key('ChatGPT-1.2026.10-universal.apk'));
        $this->assertSame('claude', AppFinder::key('Claude_Android14_v8a_noabi.apk'));
        $this->assertSame('telegram x', AppFinder::key('Telegram-X-0.27.5.apk'));

        // Negated Persian mod notes must NOT trigger false blocking; Persian diacritics ("پَچ") MUST be detected.
        $this->assertFalse(AppFinder::isBlocked('چت جی پی تی مود شده ای وجود ندارد - دانلود فایل اصلی'));
        $this->assertFalse(AppFinder::isBlocked('دانلود نسخه اصلی بدون نیاز به کرک و پچ'));
        $this->assertFalse(AppFinder::isBlocked('Unmodded clean APK without crack'));
        $this->assertTrue(AppFinder::isBlocked('دانلود فایل پَچ شده نسخه 2.1'));
        $this->assertTrue(AppFinder::isBlocked('دانلود نسخه آنلاک شده اندروید'));

        // Modern AI & app Persian-to-English aliases work in both directions.
        $this->assertSame(1.0, SongNames::answers('chatgpt', 'دانلود چت جی پی تی اندروید'));
        $this->assertSame(1.0, SongNames::answers('claude', 'دانلود برنامه کلود هوش مصنوعی'));
        $this->assertSame('chatgpt', SongNames::searchFallback('چت جی پی تی'));
        $this->assertSame('claude', SongNames::searchFallback('کلود'));
        $this->assertSame('grok', SongNames::searchFallback('گروک'));

        // #secure-json with non-extension redirect action + description note + XAPK bundle + query-string APK.
        $payload = base64_encode(json_encode([
            ['url' => 'https://dl.farsroid.com/go/78551e', 'title' => 'دانلود فایل اصلی برنامه با لینک مستقیم - 85 مگابایت همه‌پردازنده‌ها', 'description' => 'چت جی پی تی مود شده ای وجود ندارد'],
            ['url' => 'https://dl.farsroid.com/ap/ChatGPT-1.2026.xapk', 'title' => 'دانلود فایل XAPK'],
        ], JSON_UNESCAPED_UNICODE));
        $chunks = implode('', array_map(fn ($p) => '<span data-j="' . $p . '"></span>', str_split($payload, 40)));
        $page = new WebPage('https://www.farsroid.com/chatgpt-app-android/', 'text/html; charset=utf-8', "<html><head><link rel=\"shortlink\" href=\"https://www.farsroid.com/?p=99812\"></head><body><article><div id=\"secure-json\">$chunks</div><a href=\"/download.php?file=ChatGPT-1.2026.apk\">دانلود مستقیم</a></article></body></html>");

        $files = $page->files(['apk']);
        $this->assertCount(1, $files);
        $this->assertStringContainsString('file=ChatGPT-1.2026.apk', $files[0]['url']);
        $this->assertCount(1, $page->bundleFiles());
        $actions = array_column($page->actions(), 'text', 'url');
        $this->assertArrayHasKey('https://dl.farsroid.com/go/78551e', $actions);
        $this->assertStringNotContainsString('وجود ندارد', $actions['https://dl.farsroid.com/go/78551e']);
        $this->assertContains('https://www.farsroid.com/api/download-box/?post_id=99812', $page->downloadBoxUrls());
    }

    public function testFourPersianMusicPortalsParsingCreditsLyricsAndNextJsHydration()
    {
        // 1. musicdel.ir: metadata table, artist link prefix stripping, hook-in-parens title, Arabic Presentation Forms lyrics.
        $musicdelHtml = '<html><head><meta property="og:site_name" content="موزیکدل"></head><body><article>'
            . '<h1>دانلود آهنگ تب دار از شایان یو (سردی دستامو نبین این من تب دارو نبین)</h1>'
            . '<table><tr><th>خواننده</th><th>آهنگ</th><th>مدت</th></tr><tr><td>وحید موسوی</td><td>شهر کور</td><td>3:28</td></tr></table>'
            . '<a href="/singer/shayan-yo/">دانلود آهنگ های شایان یو۲۰ آهنگ</a>'
            . '<div class="lyrics">دﻧﻴﺎی ﺑﻌﺪ ﺧﻨﺪﻫﺎت دﻧﻴﺎی ﻣﻦ ﻧﻴﺴﺖ<br>ﺟﺰ ﻳﺎد ﺗﻮ ﺗﺼﻮﻳﺮی ﺗﻮ ﻓﺮدای ﻣﻦ ﻧﻴﺴﺖ<br>ﭼﻪ ﻛﻨﻢ ﺑﻰ ﺗﻮ ﻛﻮه ﻏﻤﺖ روی دوﺷﻢ<br>ﺑﻮی ﺗﻨﺖ رو ﺗﻨﭙﻮﺷﻢ<br>نمایش کامل متن · ۴ بند دیگر</div>'
            . '</article></body></html>';
        $mdPage = new WebPage('https://musicdel.ir/single-tracks/674101/', 'text/html; charset=utf-8', $musicdelHtml);
        $this->assertSame(['شایان یو'], $mdPage->artists());
        $this->assertSame(['وحید موسوی', 'شهر کور'], [$mdPage->musicCredits()['artist'], $mdPage->musicCredits()['title']]);
        $mdLyrics = $mdPage->lyrics();
        $this->assertNotNull($mdLyrics);
        $this->assertStringContainsString('دنیای بعد خندهات دنیای من نیست', $mdLyrics);
        $this->assertStringNotContainsString('نمایش کامل متن', $mdLyrics);
        $t1 = SongNames::fromTitle('دانلود آهنگ تب دار از شایان یو (سردی دستامو نبین این من تب دارو نبین)', ['شایان یو']);
        $this->assertSame(['شایان یو', 'تب دار', true], [$t1['artist'], $t1['title'], $t1['sure']]);
        $t2 = SongNames::fromTitle('دانلود آهنگ نشد که نشد از فرهاد (هوش مصنوعی) MP3 - موزیکدل', ['فرهاد']);
        $this->assertSame(['فرهاد', 'نشد که نشد (هوش مصنوعی)', true], [$t2['artist'], $t2['title'], $t2['sure']]);

        // 2. mybia2music.com: Next.js /_next/image unwrap, self.__next_f.push Flight MP3s, glued genre+mood, cover alt, members-only notice.
        $flightPayload = json_encode('1:["$","div",null,{"track":{"title":"چشمای ایرونی","artist":"آرتا","link320":"https://sv2.mybia2music.com/s2/Music/Arta-320.mp3","link128":"https://sv2.mybia2music.com/s2/Music/Arta-128.mp3"}}]', JSON_UNESCAPED_UNICODE);
        $biaHtml = '<html><head><title>دانلود آهنگ آرتا چشمای ایرونی | Arta Cheshmaye Iruni - بیاتوموزیک</title></head><body><main>'
            . '<img src="/_next/image?url=https%3A%2F%2Fsv2.mybia2music.com%2Fs2%2FMusic%2FArta-Cover.jpg&amp;w=1080&amp;q=75" alt="کاور آهنگ چشمای ایرونی از آرتا – Arta Cheshmaye Iruni">'
            . '<div>تاریخ انتشار: 1405/10/05ژانر: آر اند بیحس و حال: عاشقانه</div>'
            . "<script>self.__next_f.push([1,$flightPayload])</script>"
            . '</main></body></html>';
        $biaPage = new WebPage('https://www.mybia2music.com/114819041/arta-cheshmaye-iruni', 'text/html; charset=utf-8', $biaHtml);
        $this->assertSame('https://sv2.mybia2music.com/s2/Music/Arta-Cover.jpg', $biaPage->picture());
        $biaCredits = $biaPage->musicCredits();
        $this->assertSame(['آرتا', 'چشمای ایرونی', 'آر اند بی', 'عاشقانه'], [$biaCredits['artist'], $biaCredits['title'], $biaCredits['genre'], $biaCredits['mood']]);
        $biaSongs = SongFinder::onPage($biaPage, 320);
        $this->assertCount(1, $biaSongs);
        $this->assertStringContainsString('Arta-320.mp3', $biaSongs[0]['url']);
        $membersOnly = new WebPage('https://www.mybia2music.com/114818963/baran-almas-album', 'text/html; charset=utf-8', '<main><p>این آلبوم فقط برای کاربران عضو است</p></main>');
        $this->assertStringContainsString('کاربران عضو', (string)$membersOnly->musicRestriction());

        // 3. musics-fa.com: pipe-separated شناسنامهٔ قطعه, walkman ignored, decorative lyrics markers cleaned.
        $mfaHtml = '<html><body><article>'
            . '<p>شناسنامهٔ قطعه: نام آهنگ: ستاره | خواننده: حمید عسکری | تنظیم طبق متن پست: نیما وارسته</p>'
            . '<a href="/artists/hamid-askari/">آهنگ های حمید عسکری</a>'
            . '<a href="https://dls.musics-fa.com/tagdl/Hamid-Askari-Setare-320.mp3">دانلود آهنگ با کیفیت 320</a>'
            . '<div class="walkman"><audio src="https://dls.musics-fa.com/random-walkman.mp3"></audio></div>'
            . '<h2>متن آهنگ ستاره حمید عسکری</h2>'
            . '<p>───┤ ♩♬♫♪♭ ├───<br>یه روز تو زندگیم بودی…●♪♫<br>همین جا رو به روم بودی…●♪♫<br>ملودی : حمید عسکری<br>فکر می کردم از آسمون باید بیاد●♪♫<br>تا آرزوم بشه تموم…●♪♫<br>───┤ ♩♬♫♪♭ ├───</p>'
            . '</article></body></html>';
        $mfaPage = new WebPage('https://musics-fa.com/download-song/6384/', 'text/html; charset=utf-8', $mfaHtml);
        $this->assertSame(['حمید عسکری', 'ستاره'], [$mfaPage->musicCredits()['artist'], $mfaPage->musicCredits()['title']]);
        $this->assertSame(['حمید عسکری'], $mfaPage->artists());
        $mfaSongs = SongFinder::onPage($mfaPage, 320);
        $this->assertCount(1, $mfaSongs, 'walkman random player audio was excluded as frame');
        $this->assertStringContainsString('Hamid-Askari-Setare-320.mp3', $mfaSongs[0]['url']);
        $mfaLyrics = (string)$mfaPage->lyrics();
        $this->assertStringContainsString('یه روز تو زندگیم بودی', $mfaLyrics);
        $this->assertStringNotContainsString('●', $mfaLyrics);
        $this->assertStringNotContainsString('ملودی :', $mfaLyrics);

        // 4. nicmusic.net: mega-playlist golchin pairs Persian sibling titles with generic quality buttons.
        $nicHtml = '<html><body><article><h1>گلچین آهنگ دی 1405</h1>'
            . '<p>سیاوش قمیشی - غم پاییز</p>'
            . '<div class="dl"><a href="https://dl.nicmusic.net/Siavash-GhamePaeez-128.mp3">کیفیت 128</a> <a href="https://dl.nicmusic.net/Siavash-GhamePaeez-320.mp3">کیفیت 320</a></div>'
            . '<p>آرمین زارعی - میشه نری</p>'
            . '<div class="dl"><a href="https://dl.nicmusic.net/Armin-MisheNari-128.mp3">کیفیت 128</a> <a href="https://dl.nicmusic.net/Armin-MisheNari-320.mp3">کیفیت 320</a></div>'
            . '</article></body></html>';
        $nicPage = new WebPage('https://nicmusic.net/golchin/', 'text/html; charset=utf-8', $nicHtml);
        $nicSongs = SongFinder::onPage($nicPage, 320);
        $this->assertCount(2, $nicSongs);
        $this->assertSame('سیاوش قمیشی - غم پاییز', $nicSongs[0]['name']);
        $this->assertStringContainsString('-320.mp3', $nicSongs[0]['url']);
        $this->assertSame('آرمین زارعی - میشه نری', $nicSongs[1]['name']);
    }
}


