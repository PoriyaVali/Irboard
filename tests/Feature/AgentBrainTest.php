<?php

namespace Tests\Feature;

use App\Services\Agent\Agent;
use App\Services\Agent\AgentBrain;
use App\Services\Agent\AppAgent;
use App\Services\Agent\MusicAgent;
use App\Services\AuthService;
use App\Services\MusicLibrary;
use App\Services\StoreCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Concerns\LittleSite;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * End-to-end tests for the lightweight local AI engine (AgentBrain) and the
 * expanded smart parameters of both the music and apps agents.
 */
class AgentBrainTest extends TestCase
{
    use PanelFixtures;
    use LittleSite;

    private const PANEL = 'https://panel.example';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables([
            'v2_music_section', 'v2_music_track', 'v2_music_section_track', 'v2_music_download',
            'v2_music_like', 'v2_music_day', 'v2_music_setting', 'v2_agent_source', 'v2_agent_item', 'v2_agent_setting', 'v2_log',
        ]);
        DB::statement('CREATE UNIQUE INDEX m_track ON v2_music_track (hash)');
        DB::statement('CREATE UNIQUE INDEX m_link ON v2_music_section_track (section_id, track_id)');
        DB::statement('CREATE UNIQUE INDEX m_setting ON v2_music_setting (name)');
        DB::statement('CREATE UNIQUE INDEX a_mark ON v2_agent_item (source_id, mark)');
        DB::statement('CREATE UNIQUE INDEX a_setting ON v2_agent_setting (name)');
        $this->dir = sys_get_temp_dir() . '/agent-brain-' . bin2hex(random_bytes(6));
        config([
            'music.dir' => $this->dir . '/public',
            'music.incoming' => $this->dir . '/incoming',
            'agent.files_dir' => $this->dir . '/app-files',
            'agent.store_file' => $this->dir . '/store/apps.json',
            'v2board.app_url' => self::PANEL,
            'mirror.sync_secret' => 'between us',
        ]);
        $this->openSite();
        Agent::keep('tidied_at', time());
        AgentBrain::forget();
    }

    protected function tearDown(): void
    {
        AgentBrain::forget();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /** Generates a real MP3 byte stream with configurable bitrate (32/128/320) and duration. */
    private function song(?string $title, ?string $artist, int $seconds = 120, int $bitrate = 128, string $salt = '', ?string $picture = null): string
    {
        $frame = fn ($id, $body) => $id . pack('N', strlen($body)) . "\x00\x00" . $body;
        $body = ($title === null ? '' : $frame('TIT2', "\x03" . $title))
            . ($artist === null ? '' : $frame('TPE1', "\x03" . $artist))
            . $frame('TXXX', "\x03salt\x00" . $salt);
        if ($picture !== null) $body .= $frame('APIC', "\x00image/png\x00\x03\x00" . $picture);
        $n = strlen($body);
        $headerByte = match ($bitrate) {
            320 => "\xE0",
            128 => "\x90",
            default => "\x10",
        };
        $frameBytes = match ($bitrate) {
            320 => 1044,
            128 => 417,
            default => 104,
        };
        $mpegFrame = "\xFF\xFB" . $headerByte . "\x00" . str_repeat("\x00", $frameBytes - 4);
        return "ID3\x03\x00\x00" . chr(($n >> 21) & 127) . chr(($n >> 14) & 127) . chr(($n >> 7) & 127) . chr($n & 127) . $body
            . str_repeat($mpegFrame, (int)ceil($seconds * 38.28));
    }

    private function png(int $r, int $g, int $b, int $side = 80): string
    {
        $image = imagecreatetruecolor($side, $side);
        imagefill($image, 0, 0, imagecolorallocate($image, $r, $g, $b));
        ob_start();
        imagepng($image);
        return ob_get_clean();
    }

    private function songPage(string $path, string $title, string $slug, string $bytes128, ?string $bytes320 = null, array $words = ['پاپ']): string
    {
        $this->serveFile("/files/{$slug}-128.mp3", $bytes128, 'audio/mpeg');
        $links = "<a href=\"/files/{$slug}-128.mp3\">دانلود با کیفیت 128</a>";
        if ($bytes320 !== null) {
            $this->serveFile("/files/{$slug}-320.mp3", $bytes320, 'audio/mpeg');
            $links = "<a href=\"/files/{$slug}-320.mp3\">دانلود با کیفیت 320</a> " . $links;
        }
        $tags = implode('', array_map(fn ($w) => "<a rel=\"tag\" href=\"/tag/" . rawurlencode($w) . "\">$w</a>", $words));
        return $this->serve($path, $this->html($title, "<article><h1>$title</h1>$links$tags</article>"));
    }

    private function installer(string $name): string
    {
        return file_get_contents(base_path("tests/fixtures/agent/$name"));
    }

    private function offerFile(string $uri, string $name): string
    {
        return $this->serveFile($uri, $this->installer($name), str_ends_with($name, '.apk') ? 'application/vnd.android.package-archive' : 'application/x-msdownload');
    }

    private function section(string $name): int
    {
        return (int)MusicLibrary::saveSection(['name' => $name])->id;
    }

    private function musicSource(array $input): object
    {
        return DB::table('v2_agent_source')->find(Agent::saveSource(['kind' => 'music'] + $input));
    }

    private function appSource(array $input): object
    {
        return DB::table('v2_agent_source')->find(Agent::saveSource(['kind' => 'app'] + $input));
    }

    private function items(string ...$fields): array
    {
        return DB::table('v2_agent_item')->orderBy('id')->get($fields ?: ['name', 'state'])->map(fn ($row) => array_values((array)$row))->all();
    }

    // ── Music AI: Taste Learning & Auto-Publish Gate ───────────────────────

    public function testMusicAiLearnsAdminTasteAndHoldsDislikedArtistsOnAutoSources()
    {
        $pop = $this->section('پاپ');
        $cover = $this->png(40, 80, 160);

        // 1. Train the local AI purely through real admin accept/refuse actions.
        $goodTitles = ['بغض باران', 'شب تنهایی', 'خیابان خیس'];
        $badTitles = ['تبلیغ صبحگاهی', 'آگهی فروش', 'صدای بازرگانی'];
        $links = '';
        for ($i = 0; $i < 3; $i++) {
            $gt = $goodTitles[$i];
            $bt = $badTitles[$i];
            $good = $this->songPage("/train-g$i/", "محسن چاوشی – $gt", "tg$i", $this->song($gt, 'محسن چاوشی', 120, 128, "g$i", $cover));
            $bad = $this->songPage("/train-b$i/", "خواننده تبلیغاتی – $bt", "tb$i", $this->song($bt, 'خواننده تبلیغاتی', 120, 128, "b$i", $cover));
            $links .= "<article><h2><a href=\"$good\">محسن چاوشی – $gt</a></h2></article>"
                . "<article><h2><a href=\"$bad\">خواننده تبلیغاتی – $bt</a></h2></article>";
        }
        $trainList = $this->serve('/train-songs/', $this->html('آهنگ‌های جدید', $links));
        $this->musicSource(['address' => $trainList, 'auto' => false, 'per_day' => 10]);
        Agent::work(60);

        $waiting = DB::table('v2_agent_item')->where('state', Agent::WAITS)->get();
        $this->assertCount(6, $waiting);
        $goodIds = $waiting->filter(fn ($r) => str_contains($r->name, 'محسن چاوشی'))->pluck('id')->all();
        $badIds = $waiting->filter(fn ($r) => str_contains($r->name, 'خواننده تبلیغاتی'))->pluck('id')->all();
        Agent::accept($goodIds, ['sections' => [$pop]]);
        Agent::refuse($badIds);

        $summary = AgentBrain::summary(Agent::MUSIC);
        $this->assertSame(6, $summary['samples']);
        $this->assertSame(3, $summary['accepted']);
        $this->assertSame(3, $summary['refused']);
        $this->assertContains('محسن چاوشی', $summary['favorites']);
        $this->assertContains('خواننده تبلیغاتی', $summary['avoided']);

        // 2. Now an auto-publish source delivers fresh songs by both singers (with cover & section!).
        $freshGood = $this->songPage('/fresh-good/', 'محسن چاوشی – باران شب', 'fg', $this->song('باران شب', 'محسن چاوشی', 120, 128, 'fg', $cover));
        $freshBad = $this->songPage('/fresh-bad/', 'خواننده تبلیغاتی – تبلیغ تازه', 'fb', $this->song('تبلیغ تازه', 'خواننده تبلیغاتی', 120, 128, 'fb', $cover));
        $autoList = $this->serve('/auto-songs/', $this->html('جدیدترین‌ها',
            "<article><h2><a href=\"$freshGood\">محسن چاوشی – باران شب</a></h2></article>"
            . "<article><h2><a href=\"$freshBad\">خواننده تبلیغاتی – تبلیغ تازه</a></h2></article>"
        ));
        $this->musicSource(['address' => $autoList, 'auto' => true, 'per_day' => 10]);
        Agent::work(60);

        $goodRow = DB::table('v2_agent_item')->where('url', $freshGood)->first();
        $badRow = DB::table('v2_agent_item')->where('url', $freshBad)->first();
        $this->assertSame(Agent::ADDED, $goodRow->state, 'favorite artist auto-publishes');
        $this->assertSame(Agent::WAITS, $badRow->state, 'disliked artist is held in waiting despite auto=true');
        $this->assertStringContainsString('امتیاز هوش مصنوعی', (string)$badRow->note);

        $goodDesc = MusicAgent::describe([$goodRow])[0];
        $badDesc = MusicAgent::describe([$badRow])[0];
        $this->assertGreaterThan($badDesc['brain']['score'], $goodDesc['brain']['score']);
        $this->assertGreaterThanOrEqual(75, $goodDesc['brain']['score']);
        $this->assertLessThan(65, $badDesc['brain']['score']);
        $this->assertTrue(
            collect($badDesc['brain']['reasons'])->contains(fn ($r) => str_contains($r, 'مغایر با سلیقهٔ قبلی')),
            'AI explains why the disliked singer was held back'
        );

        // 3. Resetting brain clears learned preferences cleanly.
        Agent::saveSettings(['reset_brain' => 'music']);
        $afterReset = AgentBrain::summary(Agent::MUSIC);
        $this->assertSame(0, $afterReset['samples']);
        $this->assertSame([], $afterReset['favorites']);
        $this->assertSame([], $afterReset['avoided']);
    }

    // ── Music AI: Custom Section Prediction ────────────────────────────────

    public function testMusicAiPredictsCustomSectionsFromAdminChoices()
    {
        // Custom section name unknown to SongPlaces::KINDS.
        $custom = $this->section('پلی‌لیست شبانه');

        // Accept 2 tracks with keyword "لالایی" and singer "همایون" into the custom section.
        $s1 = $this->songPage('/cs1/', 'همایون – لالایی اول', 'cs1', $this->song('لالایی اول', 'همایون', 90, 128, 'cs1'), null, ['ویژه']);
        $s2 = $this->songPage('/cs2/', 'همایون – لالایی دوم', 'cs2', $this->song('لالایی دوم', 'همایون', 90, 128, 'cs2'), null, ['ویژه']);
        $list = $this->serve('/cs-list/', $this->html('فهرست', "<article><h2><a href=\"$s1\">همایون – لالایی اول</a></h2></article><article><h2><a href=\"$s2\">همایون – لالایی دوم</a></h2></article>"));
        $this->musicSource(['address' => $list, 'auto' => false]);
        Agent::work(60);

        $ids = DB::table('v2_agent_item')->where('state', Agent::WAITS)->pluck('id')->all();
        Agent::accept($ids, ['sections' => [$custom]]);

        // New track by a BRAND-NEW artist carrying the learned keyword "لالایی" (no static genre match!).
        $s3 = $this->songPage('/cs3/', 'خواننده جدید – لالایی پاییز', 'cs3', $this->song('لالایی پاییز', 'خواننده جدید', 90, 128, 'cs3'), null, ['ویژه']);
        $list2 = $this->serve('/cs-list-2/', $this->html('فهرست جدید', "<article><h2><a href=\"$s3\">خواننده جدید – لالایی پاییز</a></h2></article>"));
        $this->musicSource(['address' => $list2, 'auto' => true]);
        Agent::work(60);

        $row3 = DB::table('v2_agent_item')->where('url', $s3)->first();
        $assigned = DB::table('v2_music_section_track')->where('track_id', $row3->track_id)->pluck('section_id')->all();
        $this->assertSame([$custom], $assigned, 'AI predicted the admin custom section from learned keywords');
    }

    // ── Music Improved Parameters ──────────────────────────────────────────

    public function testMusicImprovedParametersEnforceQualityDurationBitrateLangRemixAndKeywords()
    {
        // 1. quality=0 (auto-best) picks 320 kbps over 128 kbps.
        $bestPage = $this->songPage(
            '/best-q/',
            'محسن چاوشی – بهترین کیفیت',
            'bestq',
            $this->song('بهترین کیفیت', 'محسن چاوشی', 90, 128, 'q128'),
            $this->song('بهترین کیفیت', 'محسن چاوشی', 90, 320, 'q320')
        );
        $this->musicSource(['address' => $bestPage, 'auto' => true, 'options' => ['quality' => 0]]);
        Agent::work(60);
        $track = DB::table('v2_music_track')->first();
        $this->assertSame(320, (int)$track->bitrate, 'quality=0 automatically selects the highest bitrate');

        // 2. skip_remix + exclude + lang=fa + cross-script include ("Mohsen Chavoshi" -> "محسن چاوشی").
        $faClean = $this->songPage('/f-fa/', 'محسن چاوشی – دلبر', 'ffa', $this->song('دلبر', 'محسن چاوشی', 90, 128, 'ffa'));
        $faRemix = $this->songPage('/f-rmx/', 'محسن چاوشی – دلبر ریمیکس', 'frmx', $this->song('دلبر ریمیکس', 'محسن چاوشی', 90, 128, 'frmx'));
        $faExcluded = $this->songPage('/f-exc/', 'محسن چاوشی – مداحی خاص', 'fexc', $this->song('مداحی خاص', 'محسن چاوشی', 90, 128, 'fexc'));
        $enSong = $this->songPage('/f-en/', 'Adele – Hello', 'fen', $this->song('Hello', 'Adele', 90, 128, 'fen'));

        $mixList = $this->serve('/mix-list/', $this->html('میکس', implode('', [
            "<article><h2><a href=\"$faClean\">محسن چاوشی – دلبر</a></h2></article>",
            "<article><h2><a href=\"$faRemix\">محسن چاوشی – دلبر ریمیکس</a></h2></article>",
            "<article><h2><a href=\"$faExcluded\">محسن چاوشی – مداحی خاص</a></h2></article>",
            "<article><h2><a href=\"$enSong\">Adele – Hello</a></h2></article>",
        ])));

        // Preview test() honors filters too!
        $preview = MusicAgent::test($mixList, ['include' => 'Mohsen Chavoshi', 'exclude' => 'مداحی', 'skip_remix' => true, 'lang' => 'fa']);
        $this->assertSame(1, $preview['found']);

        $this->musicSource([
            'address' => $mixList,
            'auto' => true,
            'options' => ['include' => 'Mohsen Chavoshi', 'exclude' => 'مداحی', 'skip_remix' => true, 'lang' => 'fa'],
        ]);
        Agent::work(60);

        $this->assertSame(Agent::ADDED, DB::table('v2_agent_item')->where('url', $faClean)->value('state'));
        $this->assertSame(Agent::OLD, DB::table('v2_agent_item')->where('url', $faRemix)->value('state'));
        $this->assertSame(Agent::OLD, DB::table('v2_agent_item')->where('url', $faExcluded)->value('state'));
        $this->assertSame(Agent::OLD, DB::table('v2_agent_item')->where('url', $enSong)->value('state'));

        // 3. lang=foreign keeps English and skips Persian.
        $enOnly = $this->songPage('/en-only/', 'Coldplay – Yellow', 'enonly', $this->song('Yellow', 'Coldplay', 90, 128, 'enonly'));
        $faSkip = $this->songPage('/fa-skip/', 'رضا بهرام – آتش', 'faskip', $this->song('آتش', 'رضا بهرام', 90, 128, 'faskip'));
        $langList = $this->serve('/lang-list/', $this->html('زبان',
            "<article><h2><a href=\"$enOnly\">Coldplay – Yellow</a></h2></article>"
            . "<article><h2><a href=\"$faSkip\">رضا بهرام – آتش</a></h2></article>"
        ));
        $this->musicSource(['address' => $langList, 'auto' => true, 'options' => ['lang' => 'foreign']]);
        Agent::work(60);
        $this->assertSame(Agent::ADDED, DB::table('v2_agent_item')->where('url', $enOnly)->value('state'));
        $this->assertSame(Agent::OLD, DB::table('v2_agent_item')->where('url', $faSkip)->value('state'));

        // 4. min_duration, max_duration, and min_bitrate gates.
        $tooShort = $this->songPage('/d-short/', 'سارا – کوتاه', 'dshort', $this->song('کوتاه', 'سارا', 60, 320, 'ds'));
        $tooLong = $this->songPage('/d-long/', 'سارا – طولانی', 'dlong', $this->song('طولانی', 'سارا', 200, 320, 'dl'));
        $lowBit = $this->songPage('/d-low/', 'سارا – کیفیت کم', 'dlow', $this->song('کیفیت کم', 'سارا', 120, 128, 'db'));
        $justRight = $this->songPage('/d-ok/', 'سارا – اندازه مناسب', 'dok', $this->song('اندازه مناسب', 'سارا', 120, 320, 'dok'));
        $durList = $this->serve('/dur-list/', $this->html('کیفیت', implode('', [
            "<article><h2><a href=\"$tooShort\">سارا – کوتاه</a></h2></article>",
            "<article><h2><a href=\"$tooLong\">سارا – طولانی</a></h2></article>",
            "<article><h2><a href=\"$lowBit\">سارا – کیفیت کم</a></h2></article>",
            "<article><h2><a href=\"$justRight\">سارا – اندازه مناسب</a></h2></article>",
        ])));
        $this->musicSource([
            'address' => $durList,
            'auto' => true,
            'options' => ['min_duration' => 90, 'max_duration' => 150, 'min_bitrate' => 192, 'quality' => 320],
        ]);
        Agent::work(60);

        $this->assertSame(Agent::ADDED, DB::table('v2_agent_item')->where('url', $justRight)->value('state'));
        $this->assertSame(Agent::FAILED, DB::table('v2_agent_item')->where('url', $tooShort)->value('state'));
        $this->assertSame(Agent::FAILED, DB::table('v2_agent_item')->where('url', $tooLong)->value('state'));
        $this->assertSame(Agent::FAILED, DB::table('v2_agent_item')->where('url', $lowBit)->value('state'));
    }

    // ── App AI: Offer Scoring, Chart Ranking & Expanded App Parameters ─────

    public function testAppAiScoresOffersPrioritizesAutoChartsAndEnforcesParameters()
    {
        // 1. Train App AI: admin prefers messengers/tools, dislikes games.
        for ($i = 0; $i < 3; $i++) {
            AgentBrain::learn(Agent::APPS, AgentBrain::appFeatures("پیام‌رسان $i", 'android', 'org.msg.app', 1, 'apps.example', true, 'چت و پیام‌رسان سریع'), true);
            AgentBrain::learn(Agent::APPS, AgentBrain::appFeatures("بازی جنگی $i", 'android', 'com.game.war', 1, 'apps.example', true, 'بازی اکشن و تفنگی'), false);
        }

        // Ranked chart with #1 game, #2 utility, #3 messenger.
        $apkGame = $this->offerFile('/dl/game-1.0.apk', 'clock-1.2.0.apk');
        $apkUtil = $this->offerFile('/dl/util-1.0.apk', 'clock-1.2.0.apk');
        $apkMsg = $this->offerFile('/dl/msg-1.3.apk', 'clock-1.3.0.apk');
        $pGame = $this->serve('/app-game/', $this->html('دانلود بازی جنگی ۱.۰ برای اندروید', "<article><h1>بازی جنگی</h1><a href=\"$apkGame\">دانلود APK</a></article>"));
        $pUtil = $this->serve('/app-util/', $this->html('دانلود ابزار ساده ۱.۰ برای اندروید', "<article><h1>ابزار ساده</h1><a href=\"$apkUtil\">دانلود APK</a></article>"));
        $pMsg = $this->serve('/app-msg/', $this->html('دانلود پیام‌رسان سریع ۱.۳ برای اندروید', "<article><h1>پیام‌رسان سریع</h1><a href=\"$apkMsg\">دانلود APK</a></article>"));

        $chart = $this->serve('/top-apps/', $this->html('برترین برنامه‌های ماه', implode('', [
            "<article class=\"post-item\"><h2><a href=\"$pGame\">۱- بازی جنگی ۱.۰ – بازی اکشن</a></h2></article>",
            "<article class=\"post-item\"><h2><a href=\"$pUtil\">۲- ابزار ساده ۱.۰ – ابزار کاربردی</a></h2></article>",
            "<article class=\"post-item\"><h2><a href=\"$pMsg\">۳- پیام‌رسان سریع ۱.۳ – چت و پیام‌رسان</a></h2></article>",
        ])));

        // Manual source preserves chart order, excludes "ابزار" via exclude filter, and attaches AI scores.
        $manual = $this->appSource(['address' => $chart, 'auto' => false, 'options' => ['exclude' => 'ابزار']]);
        Agent::work(60);

        $offered = DB::table('v2_agent_item')->where('source_id', $manual->id)->orderBy('id')->get()->all();
        $this->assertCount(2, $offered, 'exclude filter skipped ابزار ساده');
        $described = AppAgent::describe($offered);
        $byUrl = collect($described)->keyBy('url');
        $this->assertNotNull($byUrl[$pMsg]['brain']);
        $this->assertNotNull($byUrl[$pGame]['brain']);
        $this->assertGreaterThan(
            $byUrl[$pGame]['brain']['score'],
            $byUrl[$pMsg]['brain']['score'],
            'AI scores preferred messenger above refused game even though game was #1 on chart'
        );

        // Auto source with per_day=1 sorts chart by AI score and fetches پیام‌رسان سریع FIRST!
        $auto = $this->appSource(['address' => $chart, 'auto' => true, 'per_day' => 1]);
        Agent::work(60);
        $fetched = DB::table('v2_agent_item')->where('source_id', $auto->id)->whereIn('state', [Agent::ADDED, Agent::WAITS])->first();
        $this->assertNotNull($fetched);
        $this->assertSame($pMsg, $fetched->url, 'auto chart prioritizes AI-preferred messenger over #1 game');
    }

    public function testAppImprovedParametersEnforceSignedBetaAndKeepBuilds()
    {
        // 1. require_signed=true rejects unsigned Windows EXE.
        $unsignedExe = $this->offerFile('/dl/unsigned.exe', 'messenger-5.9.0-unsigned.exe');
        $unsignedPage = $this->serve('/unsigned-app/', $this->html('Test Messenger 5.9', "<article><a href=\"$unsignedExe\">Download Windows</a></article>"));
        $signedSrc = $this->appSource(['address' => $unsignedPage, 'auto' => true, 'options' => ['platforms' => ['windows'], 'require_signed' => true]]);
        Agent::work(60);
        $this->assertSame(Agent::FAILED, DB::table('v2_agent_item')->where('source_id', $signedSrc->id)->value('state'));

        // 2. allow_beta=true picks newer beta APK over older stable APK.
        $stableApk = $this->offerFile('/dl/clock-1.2.0.apk', 'clock-1.2.0.apk');
        $betaApk = $this->offerFile('/dl/clock-1.3.0-beta1.apk', 'clock-1.3.0.apk');
        $betaPage = $this->serve('/beta-app/', $this->html('ساعت همراه', "<article><a href=\"$stableApk\">نسخه پایدار 1.2.0</a> <a href=\"$betaApk\">نسخه بتا 1.3.0-beta1</a></article>"));
        $betaSrc = $this->appSource(['address' => $betaPage, 'auto' => false, 'options' => ['allow_beta' => true]]);
        Agent::work(60);
        $betaItem = DB::table('v2_agent_item')->where('source_id', $betaSrc->id)->first();
        $this->assertSame('1.3.0', AppAgent::describe([$betaItem])[0]['app']['version'], 'allow_beta=true selects newer beta build');
        Agent::dropSource($betaSrc->id);

        // 3. keep_builds=false skips per-ABI extra downloads on GitHub.
        config(['agent.github_api' => self::$site . '/api']);
        $asset = fn ($name, $file) => ['name' => $name, 'browser_download_url' => $this->offerFile("/gh-nb/$name", $file)];
        $this->serve('/api/repos/someone/nobuilds', ['type' => 'application/json', 'body' => json_encode(['name' => 'nobuilds', 'description' => 'Clean app'])]);
        $this->serve('/api/repos/someone/nobuilds/releases/latest', ['type' => 'application/json', 'body' => json_encode([
            'tag_name' => 'v1.3.0',
            'html_url' => 'https://github.com/someone/nobuilds/releases/tag/v1.3.0',
            'assets' => [
                $asset('clock-1.3.0-armeabi-v7a.apk', 'clock-1.3.0-armeabi-v7a.apk'),
                $asset('clock-1.3.0-arm64-v8a.apk', 'clock-1.3.0-arm64-v8a.apk'),
                $asset('clock-1.3.0-universal.apk', 'clock-1.3.0-universal.apk'),
            ],
        ])]);
        $nbSrc = $this->appSource(['address' => 'https://github.com/someone/nobuilds', 'auto' => false, 'options' => ['keep_builds' => false]]);
        Agent::work(60);
        $nbItem = DB::table('v2_agent_item')->where('source_id', $nbSrc->id)->first();
        $this->assertSame([], AppAgent::describe([$nbItem])[0]['app']['builds'], 'keep_builds=false skips per-ABI downloads');

        // 4. max_mb option is stored clamped (5..1024).
        $opts = Agent::options(Agent::APPS, ['max_mb' => 25, 'require_signed' => true, 'allow_beta' => true, 'keep_builds' => false, 'min_score' => 80]);
        $this->assertSame([25, true, true, false, 80], [$opts['max_mb'], $opts['require_signed'], $opts['allow_beta'], $opts['keep_builds'], $opts['min_score']]);
    }

    // ── Adaptive Polling & Search Source Ranking ───────────────────────────

    public function testAdaptivePollingIntervalAndSearchSourceRanking()
    {
        $state = [];
        // First 2 quiet runs keep base interval (60 min = 3600s).
        $this->assertSame(3600, AgentBrain::nextInterval(60, $state, 0, false));
        $this->assertSame(3600, AgentBrain::nextInterval(60, $state, 0, false));
        // 3rd quiet run backs off 1.5x -> 5400s, 4th -> 2.0x -> 7200s.
        $this->assertSame(5400, AgentBrain::nextInterval(60, $state, 0, false));
        $this->assertSame(7200, AgentBrain::nextInterval(60, $state, 0, false));
        $this->assertSame(4, $state['brain']['quiet']);
        // Finding 1 new item resets quiet streak and returns immediately to base interval!
        $this->assertSame(3600, AgentBrain::nextInterval(60, $state, 1, false));
        $this->assertSame(0, $state['brain']['quiet']);

        // Search source ranking orders high hit-rate site ahead of low hit-rate site.
        $weakState = [];
        AgentBrain::recordSearch($weakState, false);
        AgentBrain::recordSearch($weakState, false);
        AgentBrain::recordSearch($weakState, false);
        $strongState = [];
        AgentBrain::recordSearch($strongState, true);
        AgentBrain::recordSearch($strongState, true);
        AgentBrain::recordSearch($strongState, true);

        $ranked = AgentBrain::rankSources([
            (object)['id' => 1, 'state' => json_encode($weakState)],
            (object)['id' => 2, 'state' => json_encode($strongState)],
        ]);
        $this->assertSame([2, 1], array_map(fn ($s) => $s->id, $ranked));
    }

    // ── Admin HTTP API Integration ─────────────────────────────────────────

    private function adminHeaders(): array
    {
        $user = $this->makeUser(['is_admin' => 1]);
        $token = 'agent-brain-' . bin2hex(random_bytes(16));
        Cache::put(AuthService::authCacheKey($token), $user->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
        return ['authorization' => $token];
    }

    private function agentRoute(string $action): string
    {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->getActionName() === 'App\\Http\\Controllers\\V1\\Admin\\AgentController@' . $action) {
                return '/' . $route->uri();
            }
        }
        $this->fail('Missing admin agent route ' . $action);
    }

    public function testAdminApiExposesBrainSummarySettingsAndNewOptions()
    {
        $admin = $this->adminHeaders();

        // Update global AI settings via API.
        $res = $this->withHeaders($admin)->postJson($this->agentRoute('settings'), [
            'ai' => true,
            'ai_learn' => true,
            'ai_min_score' => 72,
        ]);
        $res->assertOk()->assertJsonPath('data', true);

        // Save a source with expanded smart options.
        $saved = $this->withHeaders($admin)->postJson($this->agentRoute('sourceSave'), [
            'kind' => 'music',
            'address' => self::$site . '/songs',
            'options' => [
                'quality' => 0,
                'include' => 'محسن چاوشی',
                'exclude' => 'مداحی',
                'min_duration' => 60,
                'max_duration' => 360,
                'min_bitrate' => 128,
                'lang' => 'fa',
                'skip_remix' => true,
                'min_score' => 75,
            ],
        ]);
        $saved->assertOk();

        // Fetch returns settings, brain summary, and saved options + health.
        $fetch = $this->withHeaders($admin)->getJson($this->agentRoute('fetch') . '?kind=music');
        $fetch->assertOk();
        $this->assertTrue($fetch->json('data.settings.ai'));
        $this->assertTrue($fetch->json('data.settings.ai_learn'));
        $this->assertSame(72, $fetch->json('data.settings.ai_min_score'));
        $this->assertSame(72, $fetch->json('data.brain.min_score'));
        $this->assertSame(0, $fetch->json('data.sources.0.options.quality'));
        $this->assertSame('fa', $fetch->json('data.sources.0.options.lang'));
        $this->assertTrue($fetch->json('data.sources.0.options.skip_remix'));
        $this->assertSame(75, $fetch->json('data.sources.0.options.min_score'));
        $this->assertNull($fetch->json('data.sources.0.health'));
    }
}
