<?php

namespace Tests\Feature;

use App\Services\Agent\Agent;
use App\Services\Agent\AgentBrain;
use App\Services\Agent\AppAgent;
use App\Services\Agent\LocalModel;
use App\Services\Agent\ModelAssets;
use App\Services\Agent\ModelChoice;
use App\Services\Agent\ModelHost;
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

    public function testSearchRankingLearnsFromUsableResultsAndAdaptsToRecovery()
    {
        $sources = [(object)['id' => 1, 'state' => '{}'], (object)['id' => 2, 'state' => '{}']];
        $first = fn ($kind) => AgentBrain::rankSources($sources, $kind)[0]->id;
        AgentBrain::recordResults(Agent::MUSIC, [1 => false, 2 => true]);
        AgentBrain::forget();
        $this->assertSame(2, $first(Agent::MUSIC));
        $this->assertSame(1, $first(Agent::APPS), 'app and music reliability are independent');

        Agent::keep('ai_learn', '0');
        AgentBrain::recordResults(Agent::MUSIC, [1 => true, 2 => false]);
        $this->assertSame(2, $first(Agent::MUSIC));
        Agent::keep('ai_learn', '1');
        AgentBrain::recordResults(Agent::MUSIC, [1 => true, 2 => false]);
        $this->assertSame(1, $first(Agent::MUSIC), 'recent results have more weight');
        AgentBrain::reset(Agent::MUSIC);
        $this->assertSame([], AgentBrain::load(Agent::MUSIC)['results']);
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

    private function modelDirectory(): string
    {
        $dir = $this->dir . '/models';
        File::ensureDirectoryExists($dir);
        config(['agent.model_dir' => $dir]);
        return $dir;
    }

    public function testLocalModelControlIsAdminOnlyAndUsesOnlyCatalogIds()
    {
        $dir = $this->modelDirectory();
        $route = $this->agentRoute('modelUpdate');
        $user = $this->makeUser(['is_admin' => 0]);
        Cache::put(AuthService::authCacheKey('ordinary-user'), $user->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
        $this->withHeaders(['authorization' => 'ordinary-user'])->postJson($route, ['action' => 'install'])->assertStatus(403);
        $this->withHeaders($this->adminHeaders());
        $this->getJson($route)->assertOk()->assertJsonPath('data.state', 'off')->assertJsonCount(4, 'data.models');
        $this->postJson($route, ['action' => 'install', 'model' => 'https://example.test/other.gguf'])->assertStatus(422);
        $this->assertFalse(LocalModel::pending());
        $status = LocalModel::status();
        if ($status['recommended']) {
            $this->postJson($route, ['action' => 'install', 'model' => 'auto'])->assertOk()
                ->assertJsonPath('data.state', 'queued')->assertJsonPath('data.id', $status['recommended'])
                ->assertJsonPath('data.runtime', ModelAssets::RUNTIME);
            $this->assertTrue(LocalModel::pending());
            $this->postJson($route, ['action' => 'install'])->assertStatus(409);
            $this->assertSame([], glob("$dir/*"), 'the HTTP request never downloads or starts a process');
        }
        $this->postJson($route, ['action' => 'disable'])->assertOk()->assertJsonPath('data.state', 'off');
        $this->assertFalse(LocalModel::pending());
        $this->assertNull(LocalModel::active());
        $this->postJson($route, ['action' => 'remove'])->assertOk()->assertJsonPath('data.state', 'removing');
    }

    public function testPortableModelHostAndMemoryBudget()
    {
        foreach (['Linux', 'FreeBSD', 'Darwin'] as $system) {
            $this->assertTrue(ModelHost::platform($system, 'x86_64'));
            $this->assertTrue(ModelHost::platform($system, 'aarch64'));
        }
        $this->assertTrue(ModelHost::platform('Windows NT', 'AMD64'));
        $this->assertFalse(ModelHost::platform('Windows NT', 'arm64'));
        $this->assertFalse(ModelHost::platform('Linux', 'i386'));
        $this->assertFalse(ModelHost::platform('Unknown', 'amd64'));
        $this->assertSame(748, ModelHost::headroom(2048, 1500, 200));
        $this->assertSame(0, ModelHost::headroom(2048, 2400, 100));
        $this->assertSame(2048, ModelHost::headroom(2048, 200, 300));
        $this->assertFalse(LocalModel::fits('0.6B', ['ram' => 4096 * 1048576, 'available' => 0]));
        $this->assertStringContainsString('1152', LocalModel::memoryNotice('0.6B', ['available' => 0]));
    }

    public function testNestedCgroupLimitsAndReclaimableMemory()
    {
        $root = $this->modelDirectory();
        File::ensureDirectoryExists("$root/system.slice/panel");
        file_put_contents("$root/system.slice/memory.max", '2048');
        file_put_contents("$root/system.slice/memory.current", '1500');
        file_put_contents("$root/system.slice/memory.stat", "inactive_file 200\n");
        file_put_contents("$root/system.slice/panel/memory.max", 'max');
        $this->assertSame([2048, 748], ModelHost::memoryLimits(8192, 4096, $root, '0::/system.slice/panel'));
        $this->assertSame([2048, 128], ModelHost::memoryLimits(8192, 128, $root, '0::/system.slice/panel'));

        File::ensureDirectoryExists("$root/memory");
        file_put_contents("$root/memory/memory.limit_in_bytes", '1024');
        $this->assertSame([1024, 0], ModelHost::memoryLimits(8192, 4096, $root, '3:memory:/'));
        file_put_contents("$root/memory/memory.usage_in_bytes", '900');
        file_put_contents("$root/memory/memory.stat", "inactive_file 10\ntotal_inactive_file 100\n");
        $this->assertSame([1024, 224], ModelHost::memoryLimits(8192, 4096, $root, '3:memory:/'));
    }

    public function testModelFailureExplainsTheCauseWithoutPrintingRawLogs()
    {
        $message = ModelChoice::diagnosis(127, 0, "private file path: version 'GLIBC_2.34' not found");
        $this->assertStringContainsString('GLIBC_2.34', $message);
        $this->assertStringNotContainsString('private', $message);
        $this->assertStringContainsString('libcurl.so.4', ModelChoice::diagnosis(127, 0, 'libcurl.so.4: cannot open shared object file'));
        $this->assertStringContainsString('AVX', ModelChoice::diagnosis(-1, 4, ''));
        $this->assertStringContainsString('رم', ModelChoice::diagnosis(-1, 9, ''));
        $this->assertStringContainsString('noexec', ModelChoice::diagnosis(126, 0, ''));
        $this->assertStringContainsString('exit 12', ModelChoice::diagnosis(12, 0, 'unexpected'));
    }

    public function testLocalModelRequiresEnoughTotalAndCurrentlyFreeMemory()
    {
        $mib = 1048576;
        $small = ['ram' => 2048 * $mib, 'available' => 1400 * $mib];
        $this->assertTrue(LocalModel::fits('0.6B', $small));
        $this->assertFalse(LocalModel::fits('1.7B', $small));
        $this->assertFalse(LocalModel::fits('0.6B', ['available' => 512 * $mib] + $small));
        $this->assertFalse(LocalModel::fits('4B', ['ram' => 4096 * $mib, 'available' => 4000 * $mib]));
        $this->assertTrue(LocalModel::fits('4B', ['ram' => 8192 * $mib, 'available' => 5000 * $mib]));
    }

    public function testLocalWorkerRejectsInvalidEngineAndCleansOnlyModelAssets()
    {
        $dir = $this->modelDirectory();
        $engine = ModelAssets::executable();
        $file = fopen("$engine.part", 'wb');
        ftruncate($file, ModelAssets::ENGINE_BYTES);
        fclose($file);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SHA-256');
        try {
            ModelAssets::install('0.6B', static function () {});
        } finally {
            $this->assertFileDoesNotExist("$engine.part");
            $this->assertFileDoesNotExist($engine);
            touch($engine);
            touch("$dir/b7050.zip");
            touch("$dir/keep.txt");
            touch("$dir/1.7B.gguf.part");
            touch("$dir/0.6B.gguf");
            ModelAssets::remove();
            $this->assertFileExists("$dir/keep.txt");
            $this->assertFileDoesNotExist($engine);
            $this->assertFileDoesNotExist("$dir/b7050.zip");
            $this->assertFileDoesNotExist("$dir/0.6B.gguf");
            $this->assertFileDoesNotExist("$dir/1.7B.gguf.part");
        }
    }

    public function testLocalModelNeverReordersDistantResultsOrRequiresTheRuntime()
    {
        $this->modelDirectory();
        Agent::keep('local_model', json_encode(['id' => '0.6B', 'state' => 'ready']));
        $pages = [['name' => 'One', 'score' => 1.0], ['name' => 'Two', 'score' => 0.96]];
        ModelChoice::begin(microtime(true) + 10);
        $this->assertSame($pages, ModelChoice::rank(Agent::APPS, 'Example', $pages));
        $this->assertSame([], ModelChoice::section([4 => 'Rock', 7 => 'Pop'], 'An unknown recording'));
        $pages[1]['score'] = 0.6;
        $this->assertSame($pages, ModelChoice::rank(Agent::MUSIC, 'Example', $pages));
        Agent::keep('ai', '0');
        $this->assertSame([], ModelChoice::section([4 => 'Rock', 7 => 'Pop'], 'Example'));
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

    // ── Visual Intelligence: Perceptual dHash Site-Logo Blocking & Quality ─

    /** Generates a distinct textured image (PNG or JPEG) with resolution-independent gradients/shapes for real dHash testing. */
    private function texturedImage(int $w, int $h, int $seed, bool $jpeg = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        $grid = 8;
        for ($gy = 0; $gy < $grid; $gy++) {
            for ($gx = 0; $gx < $grid; $gx++) {
                $v = (($gx * 29 * ($seed + 1) + $gy * 43 * ($seed + 3)) ^ ($seed * 53)) & 0xFF;
                $c = imagecolorallocate($im, $v, ($v * 3 + $seed * 41) & 0xFF, (255 - $v));
                $x1 = (int)floor($gx * $w / $grid);
                $y1 = (int)floor($gy * $h / $grid);
                $x2 = (int)ceil(($gx + 1) * $w / $grid) - 1;
                $y2 = (int)ceil(($gy + 1) * $h / $grid) - 1;
                imagefilledrectangle($im, $x1, $y1, min($w - 1, $x2), min($h - 1, $y2), $c);
            }
        }
        ob_start();
        if ($jpeg) imagejpeg($im, null, 82);
        else imagepng($im);
        imagedestroy($im);
        return (string)ob_get_clean();
    }

    public function testVisualAiBlocksCrossUrlPerceptualSiteLogosAndPicksCrispSquareCover()
    {
        // Same site logo rendered at two different sizes & formats (PNG 200x200 vs JPEG 240x240) -> different SHA-256, near-identical dHash!
        $logoPng = $this->texturedImage(200, 200, 7, false);
        $logoJpg = $this->texturedImage(240, 240, 7, true);
        $realCover = $this->texturedImage(400, 400, 99, false);
        $wideBanner = $this->texturedImage(600, 200, 31, true);
        $blankWhite = $this->png(255, 255, 255, 200);

        $infoLogoA = AgentBrain::analyzeImage($logoPng, true);
        $infoLogoB = AgentBrain::analyzeImage($logoJpg, true);
        $infoCover = AgentBrain::analyzeImage($realCover, true);
        $infoBanner = AgentBrain::analyzeImage($wideBanner, true);
        $infoBlank = AgentBrain::analyzeImage($blankWhite, true);

        $this->assertNotNull($infoLogoA);
        $this->assertNotNull($infoLogoB);
        $this->assertLessThanOrEqual(6, AgentBrain::hamming($infoLogoA['dhash'], $infoLogoB['dhash']), 'resized/recompressed logo shares perceptual dHash');
        $this->assertTrue($infoBlank['blank'], 'pure white placeholder is flagged blank');
        $this->assertGreaterThan($infoBanner['score'], $infoCover['score'], 'crisp square cover beats wide banner');

        // Teach the brain that 3 distinct artists on this host shared the same visual site logo.
        $host = parse_url(self::$site, PHP_URL_HOST);
        AgentBrain::rememberImage(Agent::MUSIC, $host, $infoLogoA['dhash'], 'خواننده اول');
        AgentBrain::rememberImage(Agent::MUSIC, $host, $infoLogoB['dhash'], 'خواننده دوم');
        AgentBrain::rememberImage(Agent::MUSIC, $host, $infoLogoA['dhash'], 'خواننده سوم');
        $this->assertTrue(AgentBrain::isSiteLogo(Agent::MUSIC, $host, $infoLogoB['dhash']), 'perceptual logo blocked across different size/format');
        $this->assertSame(1, AgentBrain::summary(Agent::MUSIC)['logos_blocked']);

        // 4th song: MP3 embeds the site logo; page has blank og:image, wide banner, and a real square artwork inside <article>!
        $uBlank = $this->serveFile('/img/blank.png', $blankWhite, 'image/png');
        $uBanner = $this->serveFile('/img/banner-promo.jpg', $wideBanner, 'image/jpeg');
        $uCover = $this->serveFile('/img/real-artwork.png', $realCover, 'image/png');
        $mp3Url = $this->serveFile('/files/visual-test.mp3', $this->song('ماه و پلنگ', 'خواننده چهارم', 120, 128, 'vt', $logoJpg), 'audio/mpeg');
        $page = $this->serve('/visual-song/', $this->html(
            'خواننده چهارم – ماه و پلنگ',
            "<article><h1>خواننده چهارم – ماه و پلنگ</h1>"
            . "<img class=\"banner\" src=\"$uBanner\" width=\"600\" height=\"200\">"
            . "<img class=\"artwork\" alt=\"ماه و پلنگ\" src=\"$uCover\" width=\"400\" height=\"400\">"
            . "<a href=\"$mp3Url\">دانلود 128</a></article>",
            "<meta property=\"og:image\" content=\"$uBlank\">"
        ));
        $this->musicSource(['address' => $page, 'auto' => true]);
        Agent::work(60);

        $track = DB::table('v2_music_track')->first();
        $this->assertNotNull($track->cover, 'real artwork replaced the blocked site logo and blank og:image');
        $expectedCover = \App\Services\MusicFiles::keepPicture($realCover, false)['name'];
        $this->assertSame($expectedCover, $track->cover, 'AI picked the crisp square artwork over site logo, blank og:image, and wide banner');
    }

    // ── Text Intelligence: Lyrics, Credits, Watermarks & Mood Inference ────

    public function testMusicTextAiExtractsLyricsCreditsStripsDirtyId3AndInfersMoodSection()
    {
        $sad = $this->section('غمگین');

        // MP3 has NO embedded lyrics and dirty spam ID3 tags ("Track 1", "@SpamMusicChannel").
        $mp3 = $this->song('Track 1', '@SpamMusicChannel', 120, 128, 'lyr1');
        $mp3Url = $this->serveFile('/files/dirty-id3.mp3', $mp3, 'audio/mpeg');
        $page = $this->serve('/sad-lyrics-song/', $this->html(
            'دانلود آهنگ جدید',
            '<article>'
            . '<h1>دانلود آهنگ جدید</h1>'
            . '<p>خواننده: محسن چاوشی</p>'
            . '<p>نام آهنگ: باران دلتنگی</p>'
            . '<p>آلبوم: امیر بی‌گزند</p>'
            . "<a href=\"$mp3Url\">دانلود با کیفیت 128</a>"
            . '<h2>متن آهنگ</h2>'
            . '<p>تنظیم: فردین خلعتبری<br>'
            . 'با دلتنگی و اشک شبانه در تنهایی ماندم<br>'
            . 'بغض جدایی در گلویم شکست و رفتی<br>'
            . 'افسوس و حسرت این زخم کهنه با من است<br>'
            . 'در این شب تاریک جز غم چیزی نمانده<br>'
            . 'کانال تلگرام @SpamMusicChannel</p>'
            . '</article>'
        ));

        $this->musicSource(['address' => $page, 'auto' => true]);
        Agent::work(60);

        $track = DB::table('v2_music_track')->first();
        $this->assertSame('محسن چاوشی', $track->artist, 'clean inline credit beat dirty @channel ID3');
        $this->assertSame('باران دلتنگی', $track->title, 'clean inline credit beat generic Track 1 ID3');
        $this->assertSame('امیر بی‌گزند', $track->album);
        $this->assertNotNull($track->lyrics, 'lyrics extracted automatically from web page');
        $this->assertStringContainsString('دلتنگی و اشک', $track->lyrics);
        $this->assertStringNotContainsString('@SpamMusicChannel', $track->lyrics, 'telegram channel spam stripped from lyrics');
        $this->assertStringNotContainsString('تنظیم:', $track->lyrics, 'production credits stripped from lyrics');

        $assigned = DB::table('v2_music_section_track')->where('track_id', $track->id)->pluck('section_id')->all();
        $this->assertSame([$sad], $assigned, 'mood AI inferred غمگین section from extracted lyrics without genre tags');
    }

    // ── App Text & Image Intelligence: Clean Description & Crisp Icon ──────

    public function testAppTextAndImageAiCleansSeoDescriptionAndPicksSquareIcon()
    {
        $exeUrl = $this->offerFile('/dl/messenger-5.8.3.exe', 'messenger-5.8.3.exe');
        $bannerUrl = $this->serveFile('/img/app-banner.jpg', $this->texturedImage(640, 220, 19, true), 'image/jpeg');
        $iconBytes = $this->texturedImage(256, 256, 42, false);
        $iconUrl = $this->serveFile('/img/messenger-icon.png', $iconBytes, 'image/png');

        $page = $this->serve('/clean-app/', $this->html(
            'دانلود پیام‌رسان تست 5.8.3 برای ویندوز – فارسروید',
            '<article><h1>پیام‌رسان تست</h1>'
            . "<img class=\"app-icon\" alt=\"پیام‌رسان تست\" src=\"$iconUrl\" width=\"256\" height=\"256\">"
            . '<p>پیام‌رسانی سریع و امن با پشتیبانی از تماس صوتی، کانال‌ها و رمزنگاری سراسری است.</p>'
            . '<p>همین حالا نسخه مود شده را از سایت فارسروید با لینک مستقیم دانلود کنید!</p>'
            . "<a href=\"$exeUrl\">دانلود نسخه ویندوز</a></article>",
            '<meta name="description" content="دانلود رایگان برنامه پیام‌رسان تست 5.8.3 برای ویندوز با لینک مستقیم از سایت فارسروید!">'
            . "<meta property=\"og:image\" content=\"$bannerUrl\">"
        ));

        $this->appSource(['address' => $page, 'auto' => false, 'options' => ['platforms' => ['windows']]]);
        Agent::work(60);

        $item = DB::table('v2_agent_item')->first();
        $shown = AppAgent::describe([$item])[0];
        $this->assertStringContainsString('پیام‌رسانی سریع و امن', (string)$shown['about'], 'extractive summarizer picked informative sentence');
        $this->assertStringNotContainsString('لینک مستقیم', (string)$shown['about'], 'SEO download fluff removed');
        $this->assertStringNotContainsString('فارسروید', (string)$shown['about'], 'site watermark removed');
        $this->assertNotNull($shown['picture'], 'square app icon chosen over wide og:image banner');
    }

    // ── Discovery & Fuzzy Search Intelligence ──────────────────────────────

    public function testDiscoverySkipsNonItemArticlesAndFuzzySearchHandlesTypos()
    {
        // Mixed homepage with tutorial, music video, news, and 2 real songs in the same card list.
        $s1 = $this->songPage('/p/chavoshi-baran/', 'محسن چاوشی – باران', 'cb1', $this->song('باران', 'محسن چاوشی', 120, 128, 'cb1'));
        $s2 = $this->songPage('/p/shadmehr-taghdir/', 'شادمهر عقیلی – تقدیر', 'st2', $this->song('تقدیر', 'شادمهر عقیلی', 120, 128, 'st2'));
        $tut = $this->serve('/p/how-to-install/', $this->html('آموزش نصب آهنگ روی آیفون', '<article><p>راهنمای کامل</p></article>'));
        $vid = $this->serve('/p/shadmehr-video/', $this->html('موزیک ویدیو شادمهر عقیلی – تقدیر', '<article><p>تماشای ویدیو</p></article>'));
        $news = $this->serve('/p/music-news/', $this->html('اخبار موسیقی و بیوگرافی خوانندگان', '<article><p>خبر تازه</p></article>'));

        $home = $this->serve('/mixed-home/', $this->html('سایت موزیک', implode('', [
            "<article><h2><a href=\"$tut\">آموزش نصب آهنگ روی آیفون</a></h2></article>",
            "<article><h2><a href=\"$vid\">موزیک ویدیو شادمهر عقیلی – تقدیر</a></h2></article>",
            "<article><h2><a href=\"$news\">اخبار موسیقی و بیوگرافی خوانندگان</a></h2></article>",
            "<article><h2><a href=\"$s1\">دانلود آهنگ محسن چاوشی – باران</a></h2></article>",
            "<article><h2><a href=\"$s2\">دانلود آهنگ شادمهر عقیلی – تقدیر</a></h2></article>",
        ])));

        $found = \App\Services\Agent\SongFinder::look($home, []);
        $urls = array_column($found['songs'], 'url');
        $this->assertContains($s1, $urls);
        $this->assertContains($s2, $urls);
        $this->assertNotContains($tut, $urls, 'tutorial filtered out by link classifier');
        $this->assertNotContains($news, $urls, 'news/biography filtered out by link classifier');
        $this->assertNotContains($vid, $urls, 'music video filtered out by link classifier');

        // Typo-tolerant fuzzy search: "شادمه عقیلی تقدیر" (missing 'ر' in شادمهر) matches the real song ABOVE the music video!
        $this->serve('/?s=' . rawurlencode('شادمه عقیلی تقدیر') . '&feed=rss2', [
            'type' => 'application/rss+xml',
            'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>Search</title>'
                . '<item><title>موزیک ویدیو شادمهر عقیلی – تقدیر</title><link>' . $vid . '</link></item>'
                . '<item><title>دانلود آهنگ شادمهر عقیلی – تقدیر</title><link>' . $s2 . '</link></item>'
                . '</channel></rss>',
        ]);
        $state = [];
        $hits = \App\Services\Agent\SitePages::search(self::$site . '/', 'شادمه عقیلی تقدیر', $state, Agent::MUSIC);
        $this->assertNotEmpty($hits, 'typo-tolerant fuzzy search found the song despite typo');
        $this->assertSame($s2, $hits[0]['url'], 'real audio song ranked above music video');
    }

    public function testLinkOnlyBrainScoringAndExpandedOptions()
    {
        $musicScore = AgentBrain::scoreMusic([
            'title' => 'باران',
            'artist' => 'محسن چاوشی',
            'bitrate' => 128,
            'duration' => 180000,
            'has_cover' => true,
            'has_lyrics' => true,
            'source_id' => 1,
            'host' => 'music.example',
            'link_only' => true,
        ]);
        $this->assertGreaterThanOrEqual(70, $musicScore['score']);
        $this->assertStringContainsString('پخش آنلاین', implode(' ', $musicScore['reasons']));

        $appScore = AgentBrain::scoreApp([
            'name' => 'تلگرام',
            'platform' => 'android',
            'package' => 'org.telegram.messenger',
            'version' => '11.4.0',
            'signer' => 'abcdef0123456789',
            'size' => 25 * 1048576,
            'has_icon' => true,
            'source_id' => 1,
            'host' => 'apps.example',
            'official_host' => false,
            'link_only' => true,
            'about' => 'پیام‌رسان سریع و امن برای ارتباط روزانه',
        ]);
        $this->assertGreaterThanOrEqual(70, $appScore['score']);
        $this->assertStringContainsString('لینک مستقیم', implode(' ', $appScore['reasons']));

        $musicOpts = Agent::options(Agent::MUSIC, ['link_only' => true, 'fetch_lyrics' => false, 'prefer_persian' => false, 'max_age_days' => 21]);
        $this->assertSame([true, false, false, 21], [$musicOpts['link_only'], $musicOpts['fetch_lyrics'], $musicOpts['prefer_persian'], $musicOpts['max_age_days']]);

        $appOpts = Agent::options(Agent::APPS, ['link_only' => true, 'prefer_arch' => 'arm64-v8a', 'max_age_days' => 90]);
        $this->assertSame([true, 'arm64-v8a', 90], [$appOpts['link_only'], $appOpts['prefer_arch'], $appOpts['max_age_days']]);
    }
}
