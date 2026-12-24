<?php

namespace Tests\Unit;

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
}
