<?php

namespace Tests\Feature;

use App\Models\MusicTrack;
use App\Services\Agent\Agent;
use App\Services\Agent\AgentBrain;
use App\Services\Agent\SitePages;
use App\Services\MusicFiles;
use App\Services\MusicLibrary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Concerns\LittleSite;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * The music agent against a real little web site: it finds the songs, fetches
 * them, puts their names in order, knows what the library has, and publishes
 * nothing an admin has not agreed to.
 */
class MusicAgentTest extends TestCase
{
    use PanelFixtures;
    use LittleSite;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_music_section', 'v2_music_track', 'v2_music_section_track', 'v2_music_download',
            'v2_music_like', 'v2_music_day', 'v2_music_setting', 'v2_agent_source', 'v2_agent_item', 'v2_agent_setting', 'v2_log']);
        DB::statement('CREATE UNIQUE INDEX m_track ON v2_music_track (hash)');
        DB::statement('CREATE UNIQUE INDEX m_link ON v2_music_section_track (section_id, track_id)');
        DB::statement('CREATE UNIQUE INDEX m_setting ON v2_music_setting (name)');
        DB::statement('CREATE UNIQUE INDEX a_mark ON v2_agent_item (source_id, mark)');
        DB::statement('CREATE UNIQUE INDEX a_setting ON v2_agent_setting (name)');
        $this->dir = sys_get_temp_dir() . '/agent-' . bin2hex(random_bytes(6));
        config(['music.dir' => $this->dir . '/public', 'music.incoming' => $this->dir . '/incoming', 'agent.files_dir' => $this->dir . '/app-files']);
        $this->openSite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /** A song file with names in it; [seconds] decides its size and length, [salt] its content. */
    private function song(?string $title, ?string $artist, int $seconds = 60, string $salt = '', ?string $picture = null): string
    {
        $frame = fn ($id, $body) => $id . pack('N', strlen($body)) . "\x00\x00" . $body;
        $body = ($title === null ? '' : $frame('TIT2', "\x03" . $title)) . ($artist === null ? '' : $frame('TPE1', "\x03" . $artist)) . $frame('TXXX', "\x03salt\x00" . $salt);
        if ($picture !== null) $body .= $frame('APIC', "\x00image/png\x00\x03\x00" . $picture);
        $n = strlen($body);
        return "ID3\x03\x00\x00" . chr(($n >> 21) & 127) . chr(($n >> 14) & 127) . chr(($n >> 7) & 127) . chr($n & 127) . $body
            . str_repeat("\xFF\xFB\x10\x00" . str_repeat("\x00", 100), (int)ceil($seconds * 38.28));
    }

    private function png(int $r, int $g, int $b, int $side = 80): string
    {
        $image = imagecreatetruecolor($side, $side);
        imagefill($image, 0, 0, imagecolorallocate($image, $r, $g, $b));
        ob_start();
        imagepng($image);
        return ob_get_clean();
    }

    /** The page of a song as the usual site has it, with files in two qualities; returns its address. */
    private function songPage(string $path, string $title, string $file, ?string $bytes = null, array $words = ['پاپ'], ?string $picture = null): string
    {
        if ($bytes !== null) {
            $this->serveFile("/files/$file 128.mp3", $bytes, 'audio/mpeg');
            $this->serveFile("/files/$file 320.mp3", $bytes . 'better', 'audio/mpeg');
        }
        $tags = implode('', array_map(fn ($word) => "<a rel=\"tag\" href=\"/tag/$word\">$word</a>", $words));
        $head = $picture === null ? '' : "<meta property=\"og:image\" content=\"$picture\">";
        return $this->serve($path, $this->html($title, "<article><h1>$title</h1><a href=\"/files/" . rawurlencode($file) . '%20320.mp3">دانلود آهنگ با کیفیت 320</a> <a href="/files/' . rawurlencode($file) . "%20128.mp3\">دانلود آهنگ با کیفیت 128</a>$tags</article>", $head));
    }

    private function feed(array $entries): string
    {
        $items = '';
        foreach ($entries as [$path, $title]) $items .= '<item><title>' . htmlspecialchars($title) . '</title><link>' . self::$site . $path . '</link><category>آهنگ جدید</category><description>متن کوتاه</description></item>';
        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>سایت موزیک</title>' . $items . '</channel></rss>';
    }

    private function section(string $name): int
    {
        return (int)MusicLibrary::saveSection(['name' => $name])->id;
    }

    private function source(array $input): object
    {
        return DB::table('v2_agent_source')->find(Agent::saveSource(['kind' => 'music'] + $input));
    }

    /** What the agent knows, in the order it found it: [name, state] or more [fields]. */
    private function items(string ...$fields): array
    {
        $fields = $fields ?: ['name', 'state'];
        return DB::table('v2_agent_item')->orderBy('id')->get($fields)->map(fn ($row) => array_values((array)$row))->all();
    }

    /** The songs people see, newest first. */
    private function heard(): array
    {
        return array_column(MusicLibrary::catalogue(MusicLibrary::settings()['rev'])['tracks'], 'title');
    }

    private function later(int $seconds): void
    {
        DB::table('v2_agent_source')->update(['next_at' => DB::raw("next_at - $seconds")]);
        DB::table('v2_agent_item')->where('next_at', '>', 1)->update(['next_at' => DB::raw("case when next_at - $seconds > 2 then next_at - $seconds else 2 end")]);
        DB::table('v2_agent_item')->update(['done_at' => DB::raw("done_at - $seconds")]);
    }

    // ── A site ─────────────────────────────────────────────────────────────

    public function testTheNewestSongsOfASiteWaitForAnAdmin()
    {
        $pop = $this->section('پاپ');
        $this->section('سنتی');
        $entries = [];
        foreach (['نسیم' => 'مهراد', 'باران' => 'سارا', 'دریا' => 'کامران'] as $title => $artist) {
            $path = '/' . rawurlencode("$artist-$title") . '/';
            $this->songPage($path, "دانلود آهنگ جدید $artist به نام $title با کیفیت 320 + متن", "$artist - $title", $this->song($title, $artist));
            $entries[] = [$path, "دانلود آهنگ جدید $artist به نام $title"];
        }
        $this->serve('/feed/', ['body' => $this->feed($entries), 'type' => 'application/rss+xml']);
        $address = $this->serve('/', $this->html('سایت موزیک', '<p>خوش آمدید</p>', '<link rel="alternate" type="application/rss+xml" href="/feed/">'));

        $found = Agent::test(['kind' => 'music', 'address' => $address]);
        $this->assertSame([3, 'feed'], [$found['found'], $found['how']]);
        $this->assertSame([], $this->items(), 'the check adds nothing');

        $source = $this->source(['address' => $address, 'per_day' => 2]);
        $this->assertSame(['looked' => 1, 'done' => 2], Agent::work(60));
        // Two a day: the two newest, the older of them first, so that the newest ends up on top.
        $this->assertSame([['کامران - دریا', 'old'], ['سارا - باران', 'waiting'], ['مهراد - نسیم', 'waiting']], array_map(fn ($i) => [str_replace('دانلود آهنگ جدید کامران به نام دریا', 'کامران - دریا', $i[0]), $i[1]], $this->items()));
        $tracks = MusicTrack::orderBy('id')->get();
        $this->assertSame([['باران', 'سارا', 0], ['نسیم', 'مهراد', 0]], $tracks->map(fn ($t) => [$t->title, $t->artist, (int)$t->show])->all());
        // The quality for a phone's network, not the largest.
        $this->assertStringNotContainsString('better', file_get_contents(MusicFiles::root() . '/' . MusicFiles::songName($tracks[0]->hash, $tracks[0]->format)));
        $this->assertSame([$pop], DB::table('v2_music_section_track')->where('track_id', $tracks[0]->id)->pluck('section_id')->map(fn ($id) => (int)$id)->all(), 'the page said which section');
        $this->assertSame([], $this->heard(), 'nobody hears it yet');

        $ids = DB::table('v2_agent_item')->where('state', 'waiting')->pluck('id')->all();
        $this->assertSame(1, Agent::accept([$ids[0]]));
        $this->assertSame(1, Agent::refuse([$ids[1]]));
        $this->assertSame([['باران', 1]], MusicTrack::get()->map(fn ($t) => [$t->title, (int)$t->show])->all(), 'the refused one is gone, file and all');
        $this->assertCount(1, glob(MusicFiles::root() . '/t/*'));

        // The next looks bring nothing back, and nothing twice.
        $this->asked();
        $this->later(86400);
        $this->assertSame(['looked' => 1, 'done' => 0], Agent::work(60));
        $this->assertSame(['/feed/'], array_column($this->asked(), 'uri'), 'one request for a site without news');
        // An older one can be asked for by hand.
        $this->assertSame(1, Agent::again(DB::table('v2_agent_item')->where('state', 'old')->pluck('id')->all()));
        Agent::work(60);
        $this->assertSame(2, MusicTrack::count());
        $this->assertSame((int)$source->id, (int)DB::table('v2_agent_item')->min('source_id'));
    }

    public function testASourceThatPublishesByItselfDoesSoUnlessSomethingIsInDoubt()
    {
        $this->songPage('/a-1/', 'دانلود آهنگ سارا به نام باران', 'a', $this->song('باران', 'سارا'));
        $this->songPage('/a-2/', 'صفحه', 'b', $this->song(null, null, 60, 'b'));
        $this->songPage('/a-3/', 'دانلود آهنگ کامران به نام دریا', 'c', $this->song('دریا', 'کامران', 60, 'c'));
        $address = $this->serve('/new/', $this->html('آهنگ‌های جدید', '<ul><li><a href="/a-3/">آهنگ دریا از کامران</a></li><li><a href="/a-2/">آهنگ تازه</a></li><li><a href="/a-1/">آهنگ باران از سارا</a></li></ul>'));
        $this->source(['address' => $address, 'auto' => true, 'per_day' => 0]);
        Agent::work(60);
        $this->assertSame([['سارا - باران', 'added', null], ['کامران - دریا', 'added', null]], array_values(array_filter($this->items('name', 'state', 'note'), fn ($i) => $i[1] === 'added')));
        $waits = array_values(array_filter($this->items('state', 'note'), fn ($i) => $i[0] === 'waiting'));
        $this->assertSame([['waiting', 'نام خواننده پیدا نشد']], $waits);
        $this->assertSame(['دریا', 'باران'], $this->heard());
    }

    public function testASongTheLibraryHasIsNotAddedAgain()
    {
        $bytes = $this->song('باران', 'سارا', 60, 'one');
        $this->serveFile('/x/first.mp3', $bytes, 'audio/mpeg');
        // The same file elsewhere; the same song from another encoder; a live one, which is another song.
        $this->serveFile('/x/copy.mp3', $bytes, 'audio/mpeg');
        $this->serveFile('/x/other.mp3', $this->song('باران', 'سارا', 61, 'two'), 'audio/mpeg');
        $this->serveFile('/x/live.mp3', $this->song('باران (اجرای زنده)', 'سارا', 60, 'three'), 'audio/mpeg');
        $lines = implode("\n", array_map(fn ($name) => self::$site . "/x/$name.mp3", ['first', 'copy', 'other', 'live']));
        $this->source(['wanted' => $lines, 'auto' => true]);
        Agent::work(60);
        $this->assertSame(['added', 'duplicate', 'duplicate', 'added'], array_column($this->items('state'), 0));
        $this->assertSame(2, MusicTrack::count());
        // An admin who knows better gets the second recording.
        Agent::again([3]);
        Agent::work(60);
        $this->assertSame(3, MusicTrack::count());
    }

    public function testPersianNamesOfThePageWinOverLatinOnesInTheFile()
    {
        $picture = $this->png(200, 30, 30);
        $this->serveFile('/cover.png', $picture, 'image/png');
        $url = $this->songPage('/baran/', 'دانلود آهنگ سارا به نام باران با متن و کیفیت 320', 'Sara - Baran', $this->song('Baran', 'Sara'), ['پاپ'], self::$site . '/cover.png');
        $this->source(['wanted' => $url]);
        Agent::work(60);
        $track = MusicTrack::first();
        $this->assertSame(['باران', 'سارا'], [$track->title, $track->artist]);
        $this->assertNotNull($track->cover, 'the page had a picture, the file none');
        $this->assertStringStartsWith('#', (string)$track->color);
        $this->assertSame('waiting', $this->items('state')[0][0]);
    }

    public function testAnAlbumsPageBecomesItsSongs()
    {
        $body = '';
        foreach (['یک', 'دو', 'سه'] as $i => $title) {
            $this->serveFile("/album/0$i-$title.mp3", $this->song($title, 'کامران', 60 + 10 * $i, $title), 'audio/mpeg');
            $body .= '<a href="/album/0' . $i . '-' . rawurlencode($title) . '.mp3">دانلود</a> ';
        }
        $this->source(['wanted' => $this->serve('/album-page/', $this->html('آلبوم کامران', $body)), 'auto' => true, 'per_day' => 2]);
        Agent::work(60);
        $this->assertSame(['opened', 'added', 'added', 'new'], array_column($this->items('state'), 0), 'the third is for tomorrow');
        $this->later(86400);
        Agent::work(60);
        $this->assertSame(['یک', 'دو', 'سه'], $this->heard(), 'the first song of the album on top');
    }

    // ── Wanted names ───────────────────────────────────────────────────────

    public function testAWantedNameIsLookedForOnTheSitesAndAgainTheNextDay()
    {
        $this->source(['wanted' => "1. سارا - باران\nکامران - دریا"]);
        Agent::work(60);
        $this->assertSame([['missing', 'برای پیدا کردن آهنگ با نام، یک سایت هم معرفی کنید'], ['missing', 'برای پیدا کردن آهنگ با نام، یک سایت هم معرفی کنید']], $this->items('state', 'note'));

        // A site that answers searches with a feed, as WordPress does.
        $this->songPage('/sara-baran/', 'دانلود آهنگ سارا به نام باران', 'sara', $this->song('باران', 'سارا'));
        $this->songPage('/sara-barf/', 'دانلود آهنگ سارا به نام برف', 'barf', $this->song('برف', 'سارا', 60, 'x'));
        $this->serve('/', ['body' => $this->feed([['/sara-barf/', 'دانلود آهنگ سارا به نام برف'], ['/sara-baran/', 'دانلود آهنگ سارا به نام باران']]), 'type' => 'application/rss+xml']);
        $site = $this->source(['address' => $this->serve('/list/', $this->html('آهنگ‌ها', '<a href="/files/none.mp3">x</a>')), 'per_day' => 0]);
        Agent::work(60);
        $this->assertSame('missing', $this->items('state')[0][0], 'not before its time');
        $this->later(86401);
        Agent::work(60);
        $items = DB::table('v2_agent_item')->where('source_id', '<>', $site->id)->orderBy('id')->get();
        $this->assertSame([['waiting', 'سارا - باران'], ['missing', 'کامران - دریا']], $items->map(fn ($i) => [$i->state, $i->name])->all());
        $this->assertSame('در سایت‌های معرفی‌شده پیدا نشد؛ هر روز دوباره جست‌وجو می‌شود', $items[1]->note);
        $this->assertStringEndsWith('/sara-baran/', $items[0]->url);
        $this->assertSame('feed', Agent::unpack(DB::table('v2_agent_source')->find($site->id)->state)['search'], 'the way that worked is kept');
    }

    public function testAWantedNameThatCameAnotherWayIsFound()
    {
        $this->source(['wanted' => "سارا - باران\nکامران دریا\nمهراد - شب"]);
        Agent::work(60);
        $this->assertSame(['missing', 'missing', 'missing'], array_column($this->items('state'), 0));
        // From a site's own list, which has no search; another song of the same singer is not it.
        foreach ([['sara', 'سارا', 'باران'], ['kamran', 'کامران', 'دریا'], ['mehrad', 'مهراد', 'شب‌های تهران']] as [$file, $singer, $title]) {
            $this->songPage("/new/$file/", "دانلود آهنگ $singer به نام $title", $file, $this->song($title, $singer));
        }
        $this->serve('/new/', $this->html('آهنگ‌ها', implode('', array_map(fn ($file) => "<h2><a href=\"/new/$file/\">دانلود آهنگ $file</a></h2>", ['sara', 'kamran', 'mehrad']))));
        $this->source(['address' => self::$site . '/new/']);
        Agent::work(60);
        $items = array_slice($this->items('state', 'note'), 0, 3);
        $this->assertSame([['duplicate', 'این آهنگ در موزیک هست: سارا - باران'], ['duplicate', 'این آهنگ در موزیک هست: کامران - دریا']], array_slice($items, 0, 2));
        $this->assertSame('missing', $items[2][0], 'that is another song');
        // Which is no trouble, unlike the one that is not to be found.
        $this->assertSame(['کامران دریا', 'سارا - باران'], array_column(Agent::items(Agent::MUSIC, ['state' => 'left'])['items'], 'name'));
        $this->assertSame(['مهراد - شب'], array_column(Agent::items(Agent::MUSIC, ['state' => 'trouble'])['items'], 'name'));
        // Wanted once it is there: it is not even looked for.
        $this->asked();
        $this->source(['wanted' => 'سارا - باران']);
        Agent::work(60);
        $this->assertSame(['duplicate'], array_column(array_slice($this->items('state'), -1), 0));
        $this->assertSame([], $this->asked());
    }

    // ── Trouble ────────────────────────────────────────────────────────────

    public function testWhatFailsIsTriedAgainLaterAndHoldsNothingUp()
    {
        $good = $this->song('باران', 'سارا');
        $this->serve('/busy.mp3', ['status' => 503, 'body' => 'busy']);
        $this->serveFile('/short.mp3', $this->song('نمونه', 'سارا', 20), 'audio/mpeg');
        $this->serve('/words.mp3', ['body' => str_repeat('no song', 100), 'type' => 'audio/mpeg']);
        $this->serveFile('/good.mp3', $good, 'audio/mpeg', ['cut' => 100000]);
        $this->source(['auto' => true, 'wanted' => implode("\n", array_map(fn ($n) => self::$site . $n, ['/busy.mp3', '/none.mp3', '/short.mp3', '/words.mp3', '/good.mp3']))]);
        Agent::work(60);
        $this->assertSame([
            ['new', 'سایت خطا داد (503)'], ['failed', 'این صفحه یا فایل دیگر در سایت نیست'], ['failed', 'فایل فقط نمونهٔ کوتاهی از آهنگ است'],
            ['failed', 'فایل این نشانی آهنگ نیست'], ['added', null],
        ], $this->items('state', 'note'));
        // The good one broke off on the way and was gone on with, not begun again.
        $ranges = array_column(array_filter($this->asked(), fn ($one) => $one['uri'] === '/good.mp3'), 'range');
        $this->assertSame([null, null, 'bytes=100000-'], array_values($ranges));
        $this->assertSame(hash('sha256', $good), MusicTrack::first()->hash);
        $this->assertSame([], glob($this->dir . '/incoming/agent-*'), 'nothing is left lying about');

        Agent::work(60);
        $this->assertSame([], $this->asked(), 'not again at once');
        $this->serveFile('/busy.mp3', $this->song('دریا', 'کامران', 60, 'y'), 'audio/mpeg');
        $this->later(901);
        Agent::work(60);
        $this->assertSame('added', $this->items('state')[0][0]);
    }

    public function testAFileThatWasWholeWhenTheWorkBrokeOffIsNoTrouble()
    {
        $song = $this->song('باران', 'سارا');
        $this->serveFile('/one.mp3', $song, 'audio/mpeg');
        $this->source(['wanted' => self::$site . '/one.mp3']);
        // The process died between the last byte and the file's own name.
        mkdir($this->dir . '/incoming', 0755, true);
        file_put_contents($this->dir . '/incoming/agent-1.part', $song);
        file_put_contents($this->dir . '/incoming/agent-1.about', '"' . md5($song) . '"');
        Agent::work(60);
        $this->assertSame([['waiting', null]], $this->items('state', 'note'));
        $this->assertSame(hash('sha256', $song), MusicTrack::first()->hash);
        $this->assertContains('bytes=' . strlen($song) . '-', array_column($this->asked(), 'range'));
    }

    public function testAFileThatKillsTheProcessEachTimeIsGivenUp()
    {
        $this->serveFile('/one.mp3', $this->song('باران', 'سارا'), 'audio/mpeg');
        $this->source(['wanted' => self::$site . '/one.mp3']);
        Agent::work(60);
        $this->assertNotEmpty($this->asked());
        // Taken five times, and never came to an end of any kind.
        DB::table('v2_agent_item')->update(['state' => 'new', 'tries' => 5, 'next_at' => time() - 1, 'note' => null, 'done_at' => null]);
        Agent::work(60);
        [[$state, $note]] = $this->items('state', 'note');
        $this->assertSame('failed', $state);
        $this->assertStringContainsString('نیمه‌تمام', $note);
        $this->assertSame([], $this->asked());
        $this->assertFalse(Agent::due());
    }

    public function testNoAddressLeadsIntoTheServersOwnNetwork()
    {
        $this->serve('/in.mp3', ['to' => 'http://10.0.0.5/secret.mp3']);
        $this->serve('/port.mp3', ['to' => 'http://127.0.0.1:6379/a.mp3']);
        $this->serve('/meta.mp3', ['to' => 'http://169.254.169.254/latest/meta-data/']);
        $this->source(['wanted' => implode("\n", [self::$site . '/in.mp3', self::$site . '/port.mp3', self::$site . '/meta.mp3', 'http://localhost/x.mp3', 'http://[::1]/x.mp3'])]);
        Agent::work(60);
        $this->assertSame(['failed', 'failed', 'failed', 'failed', 'failed'], array_column($this->items('state'), 0));
        foreach ($this->items('note') as [$note]) $this->assertMatchesRegularExpression('/شبکهٔ داخلی|درگاه این نشانی/u', $note);
    }

    public function testASiteThatClosesItsPagesToReadersLikeThisIsLeftAlone()
    {
        $this->serve('/robots.txt', ['body' => "User-agent: *\nDisallow: /songs/\nAllow: /songs/open", 'type' => 'text/plain']);
        $this->songPage('/songs/closed/', 'دانلود آهنگ سارا به نام باران', 'closed', $this->song('باران', 'سارا'));
        $this->source(['address' => self::$site . '/songs/closed/']);
        Agent::work(30);
        $this->assertSame([], $this->asked());
        $last = Agent::forAdmin('music')['sources'][0]['last'];
        $this->assertSame('این سایت خواندن خودکار این صفحه را بسته است (robots.txt)', $last['trouble']);
        // A page an admin names one by one is opened for the admin, not by a robot.
        $this->source(['wanted' => self::$site . '/songs/closed/']);
        Agent::work(30);
        $this->assertSame('waiting', $this->items('state')[0][0]);
    }

    public function testASourceThatIsDroppedTakesWhatWaitedAlong()
    {
        $this->serveFile('/one.mp3', $this->song('یک', 'سارا', 60, '1'), 'audio/mpeg');
        $this->serveFile('/two.mp3', $this->song('دو', 'سارا', 60, '2'), 'audio/mpeg');
        $source = $this->source(['wanted' => self::$site . "/one.mp3\n" . self::$site . '/two.mp3']);
        Agent::work(60);
        Agent::accept([1]);
        Agent::dropSource((int)$source->id);
        $this->assertSame([['یک', 1]], MusicTrack::get()->map(fn ($t) => [$t->title, (int)$t->show])->all());
        $this->assertSame(0, DB::table('v2_agent_item')->count());
    }

    public function testAWaitingSongThatIsShownOrDeletedOnTheMusicPageHasItsAnswer()
    {
        foreach (['one' => 'یک', 'two' => 'دو', 'three' => 'سه', 'four' => 'چهار'] as $file => $title) $this->serveFile("/$file.mp3", $this->song($title, 'سارا', 60, $file), 'audio/mpeg');
        $source = $this->source(['wanted' => implode("\n", array_map(fn ($f) => self::$site . "/$f.mp3", ['one', 'two', 'three', 'four'])), 'per_day' => 0]);
        Agent::work(60);
        $this->assertSame(['waiting' => 4], (array)Agent::forAdmin('music')['counts']);
        $ids = MusicTrack::pluck('id', 'title');
        MusicLibrary::changeTracks([$ids['یک']], ['show' => true]);
        MusicLibrary::dropTracks([$ids['دو']]);
        $this->assertSame(2, Agent::items('music', ['state' => 'waiting'])['total']);
        $this->assertSame(['یک'], array_column(array_column(Agent::items('music', ['state' => 'done'])['items'], 'track'), 'title'));
        $this->assertEquals(['added' => 1, 'rejected' => 1, 'waiting' => 2], (array)Agent::forAdmin('music')['counts']);
        // The source goes: what waits goes along, what was just shown does not.
        MusicLibrary::changeTracks([$ids['سه']], ['show' => true]);
        Agent::dropSource((int)$source->id);
        $this->assertSame(['سه', 'یک'], MusicTrack::orderBy('title')->pluck('title')->all());
    }

    // ── The panel's side ───────────────────────────────────────────────────

    public function testItCanWriteWhereAWebServerThatRunsAsRootMadeTheFolders()
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) $this->markTestSkipped('only root can take on another user');
        $panel = $this->dir . '/panel';
        mkdir("$panel/storage", 0755, true);
        mkdir("$panel/storage/app/music-uploads", 0750, true);
        mkdir("$panel/storage/app/card-receipts", 0750);
        mkdir("$panel/storage/appstore");
        mkdir("$panel/public/music/t", 0755, true);
        touch("$panel/storage/appstore/.lock");
        chown("$panel/storage", 65534);
        // In a process of its own: who gives these rights up does not get them back.
        $run = <<<'PHP'
            [, $repo, $panel] = $argv;
            require "$repo/vendor/autoload.php";
            $app = require "$repo/bootstrap/app.php";
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $app->setBasePath($panel);
            $down = new ReflectionMethod(App\Console\Commands\AgentRun::class, 'stepDown');
            $down->setAccessible(true);
            $down->invoke(new App\Console\Commands\AgentRun());
            $places = ['storage', 'storage/app/music-uploads', 'storage/appstore', 'storage/appstore/.lock', 'public/music/t', 'public/music/c', 'public/app-files/f', 'public/app-files/i'];
            echo json_encode([posix_geteuid(), array_values(array_filter($places, fn ($place) => !is_writable("$panel/$place")))]);
            PHP;
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-r', $run, '--', base_path(), $panel])) . ' 2>&1', $said, $status);
        $this->assertSame([0, '[65534,[]]'], [$status, implode("\n", $said)]);
        // What is none of its business stays as it was.
        $this->assertSame([0, 0], [fileowner("$panel/public"), fileowner("$panel/storage/app/card-receipts")]);
    }

    public function testTheSchedulerStartsItOnlyWhenThereIsSomethingToDo()
    {
        Agent::keep('tidied_at', time());
        $this->assertFalse(Agent::due());
        $this->assertGreaterThan(time() - 5, (int)Agent::setting('last_run'), 'an admin sees that the scheduler runs');
        $this->serveFile('/one.mp3', $this->song('یک', 'سارا'), 'audio/mpeg');
        $source = $this->source(['wanted' => self::$site . '/one.mp3']);
        $this->assertTrue(Agent::due());
        $this->artisan('agent:run', ['--seconds' => 30])->expectsOutput('looked at 1 sources, did 1 items')->assertExitCode(0);
        $this->assertFalse(Agent::due(), 'and it has told the admins');
        Agent::runSource((int)$source->id);
        $this->assertTrue(Agent::due());
        DB::table('v2_agent_source')->update(['enabled' => 0]);
        $this->assertFalse(Agent::due());
        // What an admin asks for by hand is fetched even so.
        DB::table('v2_agent_item')->update(['state' => 'failed']);
        Agent::again([1]);
        $this->assertTrue(Agent::due());
    }

    public function testOnlyAdminsReachTheAgentAndWhatTheyEnterIsChecked()
    {
        $call = function (string $method, string $path, array $data, bool $admin = true) {
            $user = $this->makeUser(['is_admin' => $admin ? 1 : 0]);
            $token = 'agent-' . bin2hex(random_bytes(16));
            Cache::put(\App\Services\AuthService::authCacheKey($token), $user->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
            foreach (app('router')->getRoutes() as $route) {
                if (str_ends_with($route->uri(), "/agent/$path")) return $this->withHeaders(['authorization' => $token])->json($method, '/' . $route->uri(), $data);
            }
            $this->fail("no route agent/$path");
        };
        $call('GET', 'fetch', ['kind' => 'music'], false)->assertStatus(403);
        $call('POST', 'source/save', ['kind' => 'music'])->assertStatus(422);
        $call('POST', 'source/save', ['kind' => 'music', 'address' => 'http://'])->assertStatus(422);
        $id = $call('POST', 'source/save', ['kind' => 'music', 'address' => 'example.com/music', 'every' => 1, 'per_day' => 9999, 'options' => ['quality' => 320, 'sections' => ['7']]])->assertOk()->json('data');
        $shown = $call('GET', 'fetch', ['kind' => 'music'])->assertOk()->json('data');
        $this->assertSame(['https://example.com/music', 'example.com', 30, 500, 320, [], false], [$shown['sources'][0]['address'], $shown['sources'][0]['name'], $shown['sources'][0]['every'], $shown['sources'][0]['per_day'],
            $shown['sources'][0]['options']['quality'], $shown['sources'][0]['options']['sections'], $shown['sources'][0]['auto']]);
        // Changing one thing leaves the others.
        $call('POST', 'source/save', ['id' => $id, 'auto' => 1])->assertOk();
        $kept = $call('GET', 'fetch', ['kind' => 'music'])->json('data.sources.0');
        $this->assertSame([true, 320, 500], [$kept['auto'], $kept['options']['quality'], $kept['per_day']]);
        $this->songPage('/s/', 'دانلود آهنگ سارا به نام باران', 's', $this->song('باران', 'سارا'));
        $found = $call('POST', 'source/test', ['kind' => 'music', 'address' => self::$site . '/s/'])->assertOk()->json('data');
        $this->assertSame([1, 'files', ['دانلود آهنگ سارا به نام باران']], [$found['found'], $found['how'], $found['names']]);
        $call('POST', 'source/test', ['kind' => 'music', 'address' => self::$site . '/nothing/'])->assertStatus(422);
        $call('POST', 'settings', ['notify' => 0])->assertOk();
        $this->assertFalse($call('GET', 'fetch', ['kind' => 'music'])->json('data.settings.notify'));
        // Pressed again in the same second there is nothing left to change.
        foreach ([1, 2, 3] as $press) $call('POST', 'source/run', ['id' => $id])->assertOk();
        $call('POST', 'source/drop', ['id' => $id])->assertOk();
        $call('POST', 'source/run', ['id' => $id])->assertStatus(404);
    }

    // ── Smart Iranian & foreign music sites ────────────────────────────────

    public function testIranianElementorSiteWithStickyPlayerJsTokensJsonLdAndPaginationWorks()
    {
        $pop = $this->section('پاپ');
        $cover = $this->png(40, 120, 210);
        $this->serveFile('/cover-ld.png', $cover, 'image/png');
        $this->serveFile('/bg/jingle.mp3', $this->song('جینگل', 'سایت', 60, 'jingle'), 'audio/mpeg');
        $this->serveFile('/files/Sara - Baran 128.mp3', $this->song(null, null, 60, 'baran-128'), 'audio/mpeg');
        $this->serveFile('/files/Sara - Baran 320.mp3', $this->song(null, null, 60, 'baran-320') . 'hq', 'audio/mpeg');
        $this->serveFile('/files/Kamran - Darya 128.mp3', $this->song('دریا', 'کامران', 60, 'darya-128'), 'audio/mpeg');

        $ld = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'MusicRecording',
            'name' => 'باران',
            'byArtist' => ['@type' => 'Person', 'name' => 'سارا'],
            'inAlbum' => ['@type' => 'MusicAlbum', 'name' => 'فصل بهار'],
            'genre' => 'پاپ',
            'image' => self::$site . '/cover-ld.png',
        ], JSON_UNESCAPED_UNICODE);
        $this->serve('/song/baran/', $this->html(
            'موزیک فا | پخش آنلاین',
            '<article><header class="entry-header"><h1>باران</h1></header><script>var tracks = ["' . self::$site . '/files/Sara - Baran 320.mp3?token=t320", "' . self::$site . '/files/Sara - Baran 128.mp3?token=t128"];</script></article>',
            '<script type="application/ld+json">' . $ld . '</script>'
        ));
        $this->serve('/song/darya/', $this->html(
            'دانلود آهنگ جدید کامران به‌نام دریا با کیفیت ۱۲۸',
            '<article><a href="/files/Kamran%20-%20Darya%20128.mp3">دانلود با کیفیت ۱۲۸</a></article>'
        ));

        $page1 = $this->serve('/iran-music/', $this->html(
            'سایت موزیک ایرانی',
            '<div class="elementor-widget-container">
                <article><header class="entry-header"><h2><a href="/song/baran/">دانلود آهنگ سارا به نام باران</a></h2></header></article>
                <article><header class="entry-header"><h2><a href="/song/darya/">دانلود آهنگ کامران به نام دریا</a></h2></header></article>
             </div>
             <div class="sticky-player"><audio src="/bg/jingle.mp3"></audio></div>',
            '<link rel="next" href="/iran-music/more?p=2">'
        ));
        $this->serveFile('/files/Mehrad - Shab 128.mp3', $this->song('شب', 'مهراد', 60, 'shab'), 'audio/mpeg');
        $this->serve('/song/shab/', $this->html('دانلود آهنگ مهراد به نام شب', '<article><a href="/files/Mehrad%20-%20Shab%20128.mp3">دانلود</a></article>'));
        $this->serve('/iran-music/more?p=2', $this->html(
            'صفحه دوم',
            '<div class="elementor-widget-container"><article><header class="entry-header"><h2><a href="/song/shab/">دانلود آهنگ مهراد به نام شب</a></h2></header></article></div>'
        ));

        $this->source(['address' => $page1, 'auto' => true, 'per_day' => 0, 'options' => ['old' => true]]);
        Agent::work(60);

        $tracks = MusicTrack::orderBy('id')->get();
        $this->assertCount(3, $tracks, 'sticky player did not mask song links, and rel=next fetched page 2');
        $baran = $tracks->firstWhere('title', 'باران');
        $this->assertNotNull($baran);
        $this->assertSame(['سارا', 'فصل بهار'], [$baran->artist, $baran->album]);
        $this->assertNotNull($baran->cover);
        $this->assertSame([$pop], DB::table('v2_music_section_track')->where('track_id', $baran->id)->pluck('section_id')->map(fn ($id) => (int)$id)->all());
        $this->assertContains('شب', $tracks->pluck('title')->all());
    }

    public function testIndirectAudioButtonWafBrowserRetryAndRedirectCookiesWork()
    {
        $song = $this->song('ساحل', 'سارا', 60, 'sahel');
        $this->serve('/robots.txt', ['body' => "User-agent: *\nDisallow: /blocked-by-robots/", 'type' => 'text/plain']);
        $this->serve('/blocked-by-robots/', ['body' => $this->html('بسته', '<a href="/x.mp3">دانلود</a>'), 'need_browser' => true]);
        $this->serveFile('/stream/sahel.mp3', $song, 'audio/mpeg', ['need_cookie' => 'audio_gate=ok']);
        $this->serve('/dl-gate/1', ['to' => self::$site . '/stream/sahel.mp3', 'headers' => ['Set-Cookie: audio_gate=ok; Path=/']]);
        $wafPage = $this->serve('/waf-song/', [
            'need_browser' => true,
            'body' => $this->html('دانلود آهنگ جدید سارا به نام ساحل', '<article><button data-url="/dl-gate/1?q=320">دانلود با کیفیت ۳۲۰</button></article>'),
        ]);

        // robots.txt Disallow is still obeyed even when WAF fallback is enabled.
        $this->source(['address' => self::$site . '/blocked-by-robots/']);
        $this->source(['address' => $wafPage, 'auto' => true]);
        Agent::work(60);

        $this->assertSame(['ساحل'], $this->heard());
        $blockedSource = Agent::forAdmin('music')['sources'][0]['last'];
        $this->assertStringContainsString('robots.txt', (string)$blockedSource['trouble']);
    }

    public function testPlaylistsBandcampInternetArchiveAndCrossScriptSearchWork()
    {
        // 1. M3U playlist
        $this->serveFile('/pl/a.mp3', $this->song('آسمان', 'سارا', 60, 'pl-a'), 'audio/mpeg');
        $this->serveFile('/pl/b.mp3', $this->song('ستاره', 'کامران', 60, 'pl-b'), 'audio/mpeg');
        $m3u = $this->serve('/mix.m3u', ['type' => 'audio/x-mpegurl', 'body' => "#EXTM3U\n#EXTINF:60,سارا - آسمان\n/pl/a.mp3\n#EXTINF:60,کامران - ستاره\n/pl/b.mp3\n"]);
        $this->source(['address' => $m3u, 'auto' => true]);

        // 2. Bandcamp data-tralbum
        $bcCover = $this->png(180, 90, 20);
        $this->serveFile('/bc/cover.png', $bcCover, 'image/png');
        $this->serveFile('/bc/track1.mp3', $this->song(null, null, 60, 'bc-1'), 'audio/mpeg');
        $tralbum = htmlspecialchars(json_encode([
            'artist' => 'Kiosk',
            'current' => ['title' => 'Tehran'],
            'trackinfo' => [['title' => 'Yarom Bia', 'file' => ['mp3-128' => self::$site . '/bc/track1.mp3?tok=1']]],
        ]), ENT_QUOTES, 'UTF-8');
        $bcPage = $this->serve('/bc/album', $this->html('Tehran | Kiosk', "<script data-tralbum=\"$tralbum\"></script>", '<meta property="og:image" content="' . self::$site . '/bc/cover.png">'));
        $this->source(['address' => $bcPage, 'auto' => true]);

        // 3. Internet Archive adapter (archive.org/details/...)
        config(['agent.archive_api' => self::$site . '/ia']);
        $this->serveFile('/ia/download/persian-set/01.mp3', $this->song('کویر', 'مهراد', 60, 'ia-1'), 'audio/mpeg');
        $this->serve('/ia/metadata/persian-set', ['type' => 'application/json', 'body' => json_encode([
            'metadata' => ['title' => 'Persian Set', 'creator' => 'مهراد', 'subject' => ['سنتی']],
            'files' => [
                ['name' => '01.mp3', 'title' => 'کویر', 'creator' => 'مهراد', 'bitrate' => '128'],
            ],
        ])]);
        $this->source(['address' => 'https://archive.org/details/persian-set', 'auto' => true]);

        Agent::work(60);
        $titles = MusicTrack::orderBy('id')->pluck('title')->all();
        $this->assertContains('آسمان', $titles);
        $this->assertContains('ستاره', $titles);
        $this->assertContains('Yarom Bia', $titles);
        $this->assertContains('کویر', $titles);

        // 4. Cross-script search fallback (Persian query -> Finglish/English WP HTML search)
        $this->serveFile('/en/sara-baran.mp3', $this->song('Baran', 'Sara', 60, 'en-sb'), 'audio/mpeg');
        $this->serve('/track/sara-baran/', $this->html('Sara - Baran (Official Audio)', '<article><a href="/en/sara-baran.mp3">Download MP3</a></article>'));
        $this->serve('/?s=sara baran', $this->html('Search', '<article><h2><a href="/track/sara-baran/">Sara - Baran (Official Audio)</a></h2></article>'));
        $this->serve('/en-catalog/', $this->html('Catalog', '<a href="/en/none.mp3">x</a>'));
        $this->source(['address' => self::$site . '/en-catalog/', 'per_day' => 0]);
        $this->source(['wanted' => 'سارا - باران']);
        Agent::work(60);

        $foundItem = DB::table('v2_agent_item')->where('url', self::$site . '/track/sara-baran/')->first();
        $this->assertNotNull($foundItem, 'cross-script search fallback found the English track page');
        $this->assertSame('waiting', $foundItem->state);
    }

    public function testManualOverrideLinkOnlyStreamingSitemapAndNewOptionsWork()
    {
        // 1. Quota overflow -> second song becomes state='old' ("از قبل در سایت بود یا از سقف روزانه بیشتر بود").
        $p1 = $this->songPage('/q/one/', 'سارا – اول', 'q1', $this->song('اول', 'سارا', 60, 'q1'));
        $p2 = $this->songPage('/q/two/', 'سارا – دوم', 'q2', $this->song('دوم', 'سارا', 60, 'q2'));
        $list = $this->serve('/q-list/', $this->html('آهنگ‌ها', "<article><h2><a href=\"$p1\">سارا – اول</a></h2></article><article><h2><a href=\"$p2\">سارا – دوم</a></h2></article>"));
        $this->source(['address' => $list, 'per_day' => 1, 'auto' => false]);
        Agent::work(60);

        $skipped = DB::table('v2_agent_item')->where('url', $p2)->first();
        $this->assertNotNull($skipped);
        $this->assertSame(Agent::OLD, $skipped->state);

        // Admin filters 'old' items with search query 'q' and manually adds + publishes immediately bypassing per_day!
        $found = Agent::items(Agent::MUSIC, ['state' => 'old', 'q' => 'دوم']);
        $this->assertSame(1, $found['total']);
        $this->assertSame($skipped->id, $found['items'][0]['id']);

        $this->assertSame(1, Agent::again([$skipped->id], true));
        Agent::work(60);
        $this->assertSame(Agent::ADDED, DB::table('v2_agent_item')->where('id', $skipped->id)->value('state'));
        $this->assertContains('دوم', $this->heard(), 'manual override with publish=true bypassed per_day and published immediately');

        // 2. XML Sitemap + max_age_days + link_only (zero local audio) + fetch_lyrics=false + prefer_persian=false.
        $freshMp3Bytes = $this->song('English Title', 'English Artist', 60, 'sm-fresh');
        $freshMp3Url = $this->serveFile('/sm/fresh-128.mp3', $freshMp3Bytes, 'audio/mpeg');
        $freshPage = $this->serve('/sm/fresh-song/', $this->html(
            'خواننده فارسی – عنوان فارسی',
            '<article><h1>خواننده فارسی – عنوان فارسی</h1>'
            . "<a href=\"$freshMp3Url\">دانلود 128</a>"
            . '<h2>متن آهنگ</h2><p>سطر اول شعر زیبا<br>سطر دوم شعر زیبا<br>سطر سوم شعر زیبا<br>سطر چهارم شعر زیبا</p></article>'
        ));
        $stalePage = $this->songPage('/sm/stale-song/', 'قدیمی – آهنگ قدیمی', 'sm-stale', $this->song('آهنگ قدیمی', 'قدیمی', 60, 'sm-stale'));
        $recentDate = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
        $sitemapUrl = $this->serve('/music-sitemap.xml', [
            'type' => 'application/xml',
            'body' => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                . "<url><loc>$freshPage</loc><lastmod>$recentDate</lastmod></url>"
                . "<url><loc>$stalePage</loc><lastmod>2020-01-01T00:00:00Z</lastmod></url>"
                . '</urlset>',
        ]);
        $audioBefore = glob($this->dir . '/public/t/*') ?: [];
        $this->source([
            'address' => $sitemapUrl,
            'auto' => true,
            'options' => ['link_only' => true, 'fetch_lyrics' => false, 'prefer_persian' => false, 'max_age_days' => 14],
        ]);
        Agent::work(60);

        $this->assertNull(DB::table('v2_agent_item')->where('url', $stalePage)->first(), 'max_age_days skipped stale sitemap URL');
        $freshTrack = MusicTrack::where('hash', hash('sha256', $freshMp3Bytes))->first();
        $this->assertNotNull($freshTrack, 'fresh sitemap song imported in link_only mode with exact SHA-256');
        $this->assertSame($audioBefore, glob($this->dir . '/public/t/*') ?: [], 'link_only wrote zero local audio files');
        $this->assertSame($freshMp3Url, MusicFiles::streamUrl($freshTrack->hash));
        $this->assertNull($freshTrack->lyrics, 'fetch_lyrics=false skipped page lyrics extraction');
        $this->assertSame('English Title', $freshTrack->title, 'prefer_persian=false preserved English ID3 title');
        $this->assertSame('English Artist', $freshTrack->artist, 'prefer_persian=false preserved English ID3 artist');
        $this->get('/music/t/' . $freshTrack->hash . '.mp3')->assertStatus(302)->assertHeader('Location', $freshMp3Url);

        // 3. WordPress wp-playlist-script page discovery in link_only mode.
        $wpBytes = $this->song('نغمه', 'سهراب', 60, 'wp-pl');
        $wpMp3 = $this->serveFile('/wp/naghmeh.mp3', $wpBytes, 'audio/mpeg');
        $wpPage = $this->serve('/wp-playlist/', $this->html(
            'پلی‌لیست وردپرس',
            '<script type="application/json" class="wp-playlist-script">'
            . json_encode(['tracks' => [['src' => $wpMp3, 'title' => 'نغمه', 'meta' => ['artist' => 'سهراب']]]], JSON_UNESCAPED_UNICODE)
            . '</script>'
        ));
        $this->source(['address' => $wpPage, 'auto' => true, 'options' => ['link_only' => true]]);
        Agent::work(60);
        $wpTrack = MusicTrack::where('hash', hash('sha256', $wpBytes))->first();
        $this->assertNotNull($wpTrack, 'wp-playlist-script track discovered and imported');
        $this->assertSame($wpMp3, MusicFiles::streamUrl($wpTrack->hash));
    }

    public function testFourPersianMusicPortalsEndToEndCompatibility()
    {
        $loveSec = \App\Models\MusicSection::create(['name' => 'عاشقانه', 'sort' => 1]);

        // 1. musicdel.ir: /single-tracks/{n}/ with metadata table, Arabic Presentation Forms lyrics, 320/128/64 MP3s, plus a coming-soon card skipped on probe.
        $mdBytes = $this->song('Shahre Koor', 'Vahid Mousavi', 60, 'md-674101');
        $md320 = $this->serveFile('/md/Vahid-Mousavi-Shahre-Koor-320.mp3', $mdBytes, 'audio/mpeg');
        $md128 = $this->serveFile('/md/Vahid-Mousavi-Shahre-Koor-128.mp3', $this->song('Shahre Koor', 'Vahid Mousavi', 60, 'md-128'), 'audio/mpeg');
        $this->serve('/single-tracks/999001/', $this->html('دانلود آهنگ جدید به زودی', '<article><p>به‌زودی منتشر می‌شود</p></article>'));
        $this->serve('/single-tracks/674101/', $this->html(
            'دانلود آهنگ شهر کور از وحید موسوی با متن | Vahid Mousavi - موزیکدل',
            '<article><h1>دانلود آهنگ شهر کور از وحید موسوی</h1>'
            . '<table><tr><th>خواننده</th><th>آهنگ</th><th>مدت</th></tr><tr><td>وحید موسوی</td><td>شهر کور</td><td>3:28</td></tr></table>'
            . '<a href="/singer/vahid-mousavi/">دانلود آهنگ های وحید موسوی۲۰ آهنگ</a>'
            . "<a href=\"$md320\">دانلود آهنگ با کیفیت عالی (320)</a><a href=\"$md128\">دانلود آهنگ با کیفیت خوب (128)</a>"
            . '<div class="lyrics">دﻧﻴﺎی ﺑﻌﺪ ﺧﻨﺪﻫﺎت دﻧﻴﺎی ﻣﻦ ﻧﻴﺴﺖ<br>ﺟﺰ ﻳﺎد ﺗﻮ ﺗﺼﻮﻳﺮی ﺗﻮ ﻓﺮدای ﻣﻦ ﻧﻴﺴﺖ<br>ﭼﻪ ﻛﻨﻢ ﺑﻰ ﺗﻮ ﻛﻮه ﻏﻤﺖ روی دوﺷﻢ<br>ﺑﻮی ﺗﻨﺖ رو ﺗﻨﭙﻮﺷﻢ</div>'
            . '</article>'
        ));
        $mdHome = $this->serve('/musicdel/', $this->html(
            'موزیکدل',
            '<main>'
            . '<article><h2><a href="/single-tracks/999001/">دانلود آهنگ جدید بزودی منتشر میشود</a></h2></article>'
            . '<article><h2><a href="/single-tracks/674101/">دانلود آهنگ شهر کور از وحید موسوی</a></h2></article>'
            . '</main>'
        ));
        $this->source(['address' => $mdHome, 'auto' => true, 'options' => ['quality' => 320]]);

        // 2. mybia2music.com: Next.js App Router Flight payload + /_next/image cover unwrap + glued genre/mood -> auto-places into عاشقانه section!
        $biaCover = $this->png(40, 140, 210);
        $biaCoverUrl = $this->serveFile('/sv2/Arta-Cover.jpg', $biaCover, 'image/jpeg');
        $biaBytes = $this->song('Cheshmaye Iruni', 'Arta', 60, 'bia-arta');
        $bia320 = $this->serveFile('/sv2/Arta-Cheshmaye-Iruni-320.mp3', $biaBytes, 'audio/mpeg');
        $flight = json_encode('1:["$","div",null,{"track":{"title":"چشمای ایرونی","artist":"آرتا","link320":"' . $bia320 . '"}}]', JSON_UNESCAPED_UNICODE);
        $biaSong = $this->serve('/114819041/arta-cheshmaye-iruni', $this->html(
            'دانلود آهنگ آرتا چشمای ایرونی | Arta Cheshmaye Iruni - بیاتوموزیک',
            '<main><img src="/_next/image?url=' . rawurlencode($biaCoverUrl) . '&amp;w=1080&amp;q=75" alt="کاور آهنگ چشمای ایرونی از آرتا – Arta Cheshmaye Iruni">'
            . '<div>تاریخ انتشار: 1405/10/05ژانر: آر اند بیحس و حال: عاشقانه</div>'
            . "<script>self.__next_f.push([1,$flight])</script></main>"
        ));
        $biaMembers = $this->serve('/114818963/baran-almas-album', $this->html('آلبوم باران الماس', '<main><p>این آلبوم فقط برای کاربران عضو است</p></main>'));
        $this->source(['address' => $biaSong, 'auto' => true, 'options' => ['quality' => 320]]);
        $membersSrc = $this->source(['wanted' => $biaMembers]);

        // 3. musics-fa.com: /download-song/{n}/ with شناسنامهٔ قطعه, walkman random player ignored, original chosen over bonus remix when skip_remix=true!
        $mfaOrigBytes = $this->song('Setare', 'Hamid Askari', 60, 'mfa-orig');
        $mfaOrig = $this->serveFile('/mfa/Hamid-Askari-Setare-320.mp3', $mfaOrigBytes, 'audio/mpeg');
        $mfaRemix = $this->serveFile('/mfa/Hamid-Askari-Setare-Remix-320.mp3', $this->song('Setare Remix', 'Hamid Askari', 60, 'mfa-rmx'), 'audio/mpeg');
        $mfaWalkman = $this->serveFile('/mfa/walkman-random.mp3', $this->song('Random', 'Other', 60, 'mfa-wk'), 'audio/mpeg');
        $mfaSong = $this->serve('/download-song/6384/', $this->html(
            'دانلود آهنگ حمید عسکری ستاره | با دو کیفیت 320 و 128 • موزیکفا',
            '<article><p>شناسنامهٔ قطعه: نام آهنگ: ستاره | خواننده: حمید عسکری | تنظیم طبق متن پست: نیما وارسته</p>'
            . '<a href="/artists/hamid-askari/">آهنگ های حمید عسکری</a>'
            . "<a href=\"$mfaOrig\">دانلود آهنگ با کیفیت 320</a>"
            . "<a href=\"$mfaRemix\">دانلود ریمیکس این آهنگ</a>"
            . "<div class=\"walkman\"><audio src=\"$mfaWalkman\"></audio></div>"
            . '<h2>متن آهنگ ستاره حمید عسکری</h2><p>───┤ ♩♬♫♪♭ ├───<br>یه روز تو زندگیم بودی…●♪♫<br>همین جا رو به روم بودی…●♪♫<br>ملودی : حمید عسکری<br>فکر می کردم از آسمون باید بیاد●♪♫<br>تا آرزوم بشه تموم…●♪♫</p>'
            . '</article>'
        ));
        $this->source(['address' => $mfaSong, 'auto' => true, 'options' => ['quality' => 320, 'skip_remix' => true]]);

        // 4. nicmusic.net: mega-playlist golchin page splits into clean Persian tracks at chosen quality (320).
        $nic1Bytes = $this->song(null, null, 60, 'nic-1');
        $nic2Bytes = $this->song(null, null, 60, 'nic-2');
        $nic1_128 = $this->serveFile('/nic/Siavash-GhamePaeez-128.mp3', $this->song(null, null, 60, 'nic-1-128'), 'audio/mpeg');
        $nic1_320 = $this->serveFile('/nic/Siavash-GhamePaeez-320.mp3', $nic1Bytes, 'audio/mpeg');
        $nic2_128 = $this->serveFile('/nic/Armin-MisheNari-128.mp3', $this->song(null, null, 60, 'nic-2-128'), 'audio/mpeg');
        $nic2_320 = $this->serveFile('/nic/Armin-MisheNari-320.mp3', $nic2Bytes, 'audio/mpeg');
        $nicGolchin = $this->serve('/nic-golchin/', $this->html(
            'گلچین آهنگ دی 1405 - نیک موزیک',
            '<article><h1>گلچین آهنگ دی 1405</h1>'
            . "<p>سیاوش قمیشی - غم پاییز</p><div class=\"dl\"><a href=\"$nic1_128\">کیفیت 128</a> <a href=\"$nic1_320\">کیفیت 320</a></div>"
            . "<p>آرمین زارعی - میشه نری</p><div class=\"dl\"><a href=\"$nic2_128\">کیفیت 128</a> <a href=\"$nic2_320\">کیفیت 320</a></div>"
            . '</article>'
        ));
        $this->source(['address' => $nicGolchin, 'auto' => true, 'options' => ['quality' => 320]]);

        Agent::work(60);

        // Verify musicdel.ir track: Persian names from table/title + normalized Unicode lyrics!
        $mdTrack = MusicTrack::where('hash', hash('sha256', $mdBytes))->first();
        $this->assertNotNull($mdTrack, 'musicdel.ir track imported from homepage listing despite coming-soon #1');
        $this->assertSame(['وحید موسوی', 'شهر کور'], [$mdTrack->artist, $mdTrack->title]);
        $this->assertStringContainsString('دنیای بعد خندهات دنیای من نیست', (string)$mdTrack->lyrics);

        // Verify mybia2music.com track: Next.js Flight MP3 + unwrapped cover + عاشقانه section!
        $biaTrack = MusicTrack::where('hash', hash('sha256', $biaBytes))->first();
        $this->assertNotNull($biaTrack, 'mybia2music.com track extracted from Next.js Flight payload');
        $this->assertSame(['آرتا', 'چشمای ایرونی'], [$biaTrack->artist, $biaTrack->title]);
        $this->assertNotNull($biaTrack->cover, 'mybia2music.com /_next/image cover unwrapped and saved');
        $this->assertSame([$loveSec->id], DB::table('v2_music_section_track')->where('track_id', $biaTrack->id)->pluck('section_id')->all());
        $membersRow = DB::table('v2_agent_item')->where('source_id', $membersSrc->id)->first();
        $this->assertSame(Agent::FAILED, $membersRow->state);
        $this->assertStringContainsString('کاربران عضو', (string)$membersRow->note);

        // Verify musics-fa.com track: original picked over bonus remix, walkman ignored, clean lyrics!
        $mfaTrack = MusicTrack::where('hash', hash('sha256', $mfaOrigBytes))->first();
        $this->assertNotNull($mfaTrack, 'musics-fa.com original track imported (remix & walkman skipped)');
        $this->assertSame(['حمید عسکری', 'ستاره'], [$mfaTrack->artist, $mfaTrack->title]);
        $this->assertStringNotContainsString('●', (string)$mfaTrack->lyrics);
        $this->assertStringNotContainsString('ملودی :', (string)$mfaTrack->lyrics);

        // Verify nicmusic.net golchin tracks: both 320 MP3s imported with clean Persian names!
        $nic1 = MusicTrack::where('hash', hash('sha256', $nic1Bytes))->first();
        $nic2 = MusicTrack::where('hash', hash('sha256', $nic2Bytes))->first();
        $this->assertNotNull($nic1, 'nicmusic.net golchin track 1 (320) imported');
        $this->assertNotNull($nic2, 'nicmusic.net golchin track 2 (320) imported');
        $this->assertSame(['سیاوش قمیشی', 'غم پاییز'], [$nic1->artist, $nic1->title]);
        $this->assertSame(['آرمین زارعی', 'میشه نری'], [$nic2->artist, $nic2->title]);

        // 5. Multi-candidate wanted search skips a "به‌زودی" hit and picks the next candidate that actually has MP3!
        $liveBytes = $this->song('Bargard', 'Shayan Yo', 60, 'live-bargard');
        $liveMp3 = $this->serveFile('/live/shayan-bargard.mp3', $liveBytes, 'audio/mpeg');
        $soonPage = $this->serve('/soon-bargard/', $this->html('دانلود آهنگ شایان یو برنگرد', '<article><p>به‌زودی منتشر می‌شود</p></article>'));
        $realPage = $this->serve('/real-bargard/', $this->html('دانلود آهنگ شایان یو به نام برنگرد', "<article><a href=\"$liveMp3\">دانلود 320</a></article>"));
        $this->serve('/?s=%D8%B4%D8%A7%DB%8C%D8%A7%D9%86%20%DB%8C%D9%88%20%D8%A8%D8%B1%D9%86%DA%AF%D8%B1%D8%AF&feed=rss2', [
            'type' => 'application/rss+xml',
            'body' => '<?xml version="1.0"?><rss version="2.0"><channel><title>Search</title>'
                . "<item><title>دانلود آهنگ شایان یو برنگرد</title><link>$soonPage</link></item>"
                . "<item><title>دانلود آهنگ شایان یو به نام برنگرد</title><link>$realPage</link></item>"
                . '</channel></rss>',
        ]);
        $this->source(['wanted' => 'شایان یو - برنگرد', 'auto' => true]);
        Agent::work(60);
        $this->assertNotNull(MusicTrack::where('hash', hash('sha256', $liveBytes))->first(), 'wanted music search skipped coming-soon hit #1 and fetched real MP3 from hit #2');
    }

    public function testWantedSearchPassesBusyPagesAndPreviewsAndCommitsOnlyTheFullSong()
    {
        $name = 'سارا - باران';
        $this->serve('/busy/', ['status' => 503]);
        $this->songPage('/sample/', $name, 'preview', $this->song('باران', 'سارا', 16));
        $full = $this->songPage('/full/', $name, 'sara', $this->song('باران', 'سارا'));
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => $this->feed([
            ['/busy/', $name], ['/sample/', $name], ['/full/', $name],
        ])]);
        $site = $this->source(['address' => self::$site . '/list/']);
        $wanted = $this->source(['wanted' => $name]);
        Agent::work(30);
        $row = DB::table('v2_agent_item')->where('source_id', $wanted->id)->first();
        $this->assertSame(Agent::WAITS, $row->state, (string)$row->note);
        $this->assertSame($full, $row->url);
        $this->assertSame(1, MusicTrack::count());
        $this->assertGreaterThan(45000, MusicTrack::first()->duration);
        $this->assertContains('/sample/', array_column($this->asked(), 'uri'));
        $this->assertGreaterThan(0, AgentBrain::load(Agent::MUSIC)['results'][$site->id]);
    }

    public function testTemporaryMusicFailureSurvivesLaterDeadHitsAndRecoversOnRetry()
    {
        $name = 'سارا - باران';
        $this->serve('/limited/', ['status' => 429]);
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => $this->feed([
            ['/limited/', $name], ['/gone/', $name],
        ])]);
        $this->source(['address' => self::$site . '/list/']);
        $wanted = $this->source(['wanted' => $name]);
        Agent::work(30);
        $row = DB::table('v2_agent_item')->where('source_id', $wanted->id)->first();
        $this->assertSame(Agent::FRESH, $row->state);
        $this->assertNull($row->url);
        $this->assertStringContainsString('429', $row->note);
        $this->assertGreaterThan(time(), $row->next_at);
        $url = $this->songPage('/new/', $name, 'sara', $this->song('باران', 'سارا'));
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => $this->feed([['/new/', $name]])]);
        $this->later(901);
        Agent::work(30);
        $this->assertSame($url, DB::table('v2_agent_item')->find($row->id)->url);
        $this->assertSame(1, MusicTrack::count());
    }

    public function testSearchMethodIsRecheckedAfterCooldown()
    {
        $name = 'سارا - باران';
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => $this->feed([['/new/', $name]])]);
        $state = ['dead_search' => ['feed' => 2], 'retry_search_at' => time() - 1];
        $found = SitePages::search(self::$site, $name, $state, Agent::MUSIC);
        $this->assertSame(self::$site . '/new/', $found[0]['url']);
        $this->assertSame('feed', $state['search']);
        $this->assertArrayNotHasKey('dead_search', $state);
    }

    public function testSearchRanksOriginalAndRemixAccordingToTheRequest()
    {
        $name = 'سارا - باران';
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => $this->feed([
            ['/alternate/', "$name ریمیکس"], ['/original/', $name],
        ])]);
        $state = [];
        foreach ([$name => '/original/', "$name ریمیکس" => '/alternate/'] as $query => $path) {
            $found = SitePages::search(self::$site, $query, $state, Agent::MUSIC);
            $this->assertSame(self::$site . $path, $found[0]['url']);
        }
    }

    public function testLinkOnlySearchCanRecoverFromInvalidAudioWithoutKeepingAFile()
    {
        $name = 'سارا - باران';
        $this->serveFile('/missing.mp3', 'invalid audio', 'audio/mpeg');
        $url = $this->serveFile('/complete.mp3', $this->song('باران', 'سارا'), 'audio/mpeg');
        $this->serve('/', ['type' => 'application/rss+xml', 'body' => $this->feed([
            ['/missing.mp3', $name], ['/complete.mp3', $name],
        ])]);
        $this->source(['address' => self::$site . '/list/']);
        $wanted = $this->source(['wanted' => $name, 'options' => ['link_only' => true]]);
        Agent::work(30);
        $row = DB::table('v2_agent_item')->where('source_id', $wanted->id)->first();
        $this->assertSame(Agent::WAITS, $row->state, (string)$row->note);
        $this->assertSame($url, $row->url);
        $this->assertSame($url, Agent::unpack($row->data)['stream_url']);
        $this->assertSame([], glob(MusicFiles::incoming() . '/agent-*') ?: []);
    }
}
