<?php

namespace Tests\Feature;

use App\Models\MusicSection;
use App\Models\MusicTrack;
use App\Services\MusicFiles;
use App\Services\MusicLibrary;
use App\Services\MusicUsage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Concerns\LittleSite;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * The app's music page: songs arrive in pieces and describe themselves, the
 * app gets a list it can keep, and the daily download limit is the account's.
 */
class MusicTest extends TestCase
{
    use PanelFixtures;
    use LittleSite;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_music_section', 'v2_music_track', 'v2_music_section_track', 'v2_music_download',
            'v2_music_like', 'v2_music_day', 'v2_music_setting', 'v2_log']);
        // InstallSchema leaves the keys out; these are the ones the code leans on.
        DB::statement('CREATE UNIQUE INDEX m_track ON v2_music_track (hash)');
        DB::statement('CREATE UNIQUE INDEX m_link ON v2_music_section_track (section_id, track_id)');
        DB::statement('CREATE UNIQUE INDEX m_download ON v2_music_download (user_id, day, track_id)');
        DB::statement('CREATE UNIQUE INDEX m_like ON v2_music_like (user_id, track_id)');
        DB::statement('CREATE UNIQUE INDEX m_day ON v2_music_day (track_id, day)');
        DB::statement('CREATE UNIQUE INDEX m_setting ON v2_music_setting (name)');
        $this->dir = sys_get_temp_dir() . '/music-' . bin2hex(random_bytes(6));
        config(['music.dir' => $this->dir . '/public', 'music.incoming' => $this->dir . '/incoming']);
        $this->openSite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function auth($user): array
    {
        $token = 'music-' . bin2hex(random_bytes(16));
        Cache::put(\App\Services\AuthService::authCacheKey($token), $user->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
        return ['authorization' => $token];
    }

    private function admin(string $method, string $path, array $data = [])
    {
        static $admin = [];
        $key = spl_object_id($this);
        $admin[$key] = $admin[$key] ?? $this->auth($this->makeUser(['is_admin' => 1]));
        [$path, $query] = explode('?', $path . '?');
        foreach (app('router')->getRoutes() as $route) {
            if (str_ends_with($route->uri(), "/music/$path") && str_contains($route->getActionName(), 'V1\\Admin\\MusicController')) {
                return $this->withHeaders($admin[$key])->json($method, '/' . $route->uri() . '?' . $query, $data);
            }
        }
        $this->fail('Missing admin music route ' . $path);
    }

    private function song(string $title, int $frames = 60, ?string $picture = null): string
    {
        $frame = fn ($id, $body) => $id . pack('N', strlen($body)) . "\x00\x00" . $body;
        $body = $frame('TIT2', "\x03" . $title) . $frame('TPE1', "\x03Band");
        if ($picture !== null) $body .= $frame('APIC', "\x00image/png\x00\x03\x00" . $picture);
        $n = strlen($body);
        return "ID3\x03\x00\x00" . chr(($n >> 21) & 127) . chr(($n >> 14) & 127) . chr(($n >> 7) & 127) . chr($n & 127) . $body
            . str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x00", 413), $frames);
    }

    private function png(int $r, int $g, int $b, int $w = 60, int $h = 40): string
    {
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, imagecolorallocate($image, $r, $g, $b));
        ob_start();
        imagepng($image);
        return ob_get_clean();
    }

    /** Sends a whole song the way the app does; returns the answer to "finish". */
    private function upload(string $bytes, array $extra = [], int $piece = 9000, string $name = 'song.mp3')
    {
        $hash = hash('sha256', $bytes);
        $begin = $this->admin('POST', 'upload/begin', ['hash' => $hash, 'size' => strlen($bytes), 'name' => $name])->assertOk()->json('data');
        if (isset($begin['track'])) return $begin;
        $offset = $begin['offset'];
        while ($offset < strlen($bytes)) {
            $offset = $this->admin('POST', 'upload/piece', ['id' => $begin['id'], 'offset' => $offset, 'data' => base64_encode(substr($bytes, $offset, $piece))])
                ->assertOk()->json('data.offset');
        }
        return $this->admin('POST', 'upload/finish', ['id' => $begin['id']] + $extra);
    }

    private function add(string $title, array $extra = []): array
    {
        return $this->upload($this->song($title), $extra)->assertOk()->json('data');
    }

    private function section(string $name, array $extra = []): int
    {
        return $this->admin('POST', 'section/save', ['name' => $name] + $extra)->assertOk()->json('data');
    }

    private function fetch(array $auth, string $rev = ''): array
    {
        return $this->withHeaders($auth)->getJson('/api/v1/user/music/fetch?rev=' . $rev)->assertOk()->json('data');
    }

    private function ask(array $auth, int $id): array
    {
        return $this->withHeaders($auth)->postJson('/api/v1/user/music/download', ['id' => $id])->assertOk()->json('data');
    }

    // ── Uploading ──────────────────────────────────────────────────────────

    public function testASongArrivesInPiecesAndDescribesItself()
    {
        $section = $this->section('پاپ', ['icon' => 'mic']);
        $bytes = $this->song('نسیم شب', 60, $this->png(40, 20, 200));
        $track = $this->upload($bytes, ['sections' => [$section]])->assertOk()->json('data');
        $this->assertSame(['نسیم شب', 'Band', 1567, 128, [$section], true], [$track['title'], $track['artist'], $track['duration'], $track['bitrate'], $track['sections'], $track['show']]);
        $hash = hash('sha256', $bytes);
        $this->assertSame("t/$hash.mp3", $track['file']);
        $this->assertSame($hash, hash_file('sha256', $this->dir . '/public/' . $track['file']));
        // Both sizes of the cover, square, and its colour.
        $this->assertSame([40, 40], array_slice(getimagesize($this->dir . '/public/' . $track['cover']), 0, 2));
        $this->assertFileExists($this->dir . '/public/' . MusicFiles::small($track['cover']));
        $this->assertMatchesRegularExpression('/^#[0-3][0-9a-f][0-3][0-9a-f][b-d][0-9a-f]$/', $track['color']);
        $this->assertSame([], glob($this->dir . '/incoming/*'), 'nothing of the upload is left');
    }

    public function testAnUploadGoesOnWhereItStopped()
    {
        $bytes = $this->song('Song', 80);
        $hash = hash('sha256', $bytes);
        $start = ['hash' => $hash, 'size' => strlen($bytes), 'name' => 'a.mp3'];
        $this->assertSame(['id' => $hash, 'offset' => 0], $this->admin('POST', 'upload/begin', $start)->json('data'));
        $piece = fn (int $at, int $n) => $this->admin('POST', 'upload/piece', ['id' => $hash, 'offset' => $at, 'data' => base64_encode(substr($bytes, $at, $n))]);
        $this->assertSame(1000, $piece(0, 1000)->json('data.offset'));
        // The answer was lost and the piece came again; one came too early.
        $this->assertSame(1000, $piece(0, 1000)->json('data.offset'));
        $this->assertSame(1000, $piece(5000, 1000)->json('data.offset'));
        $this->admin('POST', 'upload/finish', ['id' => $hash])->assertStatus(409);
        // The next day, from another device.
        $this->assertSame(['id' => $hash, 'offset' => 1000], $this->admin('POST', 'upload/begin', $start)->json('data'));
        $this->assertSame(strlen($bytes), $piece(1000, 999999)->json('data.offset'));
        $first = $this->admin('POST', 'upload/finish', ['id' => $hash])->assertOk()->json('data.id');
        $this->assertSame($first, $this->admin('POST', 'upload/finish', ['id' => $hash])->assertOk()->json('data.id'), 'asked twice, added once');
        // The same file again is known before anything is sent.
        $this->assertSame($first, $this->admin('POST', 'upload/begin', $start)->json('data.track.id'));
        $this->assertSame(1, MusicTrack::count());
    }

    public function testWhatIsNotASongIsRefusedAndNotKept()
    {
        $this->upload(str_repeat('not a song ', 500))->assertStatus(422);
        // A file that changed on its way.
        $bytes = $this->song('Song');
        $hash = hash('sha256', $bytes);
        $this->admin('POST', 'upload/begin', ['hash' => $hash, 'size' => strlen($bytes), 'name' => 'a.mp3'])->assertOk();
        $this->admin('POST', 'upload/piece', ['id' => $hash, 'offset' => 0, 'data' => base64_encode(strrev($bytes))])->assertOk();
        $this->admin('POST', 'upload/finish', ['id' => $hash])->assertStatus(422);
        // More than was announced, too much, or no upload at all.
        $this->admin('POST', 'upload/begin', ['hash' => $hash, 'size' => 2000, 'name' => 'a.mp3'])->assertOk();
        $this->admin('POST', 'upload/piece', ['id' => $hash, 'offset' => 0, 'data' => base64_encode(str_repeat('x', 3000))])->assertStatus(422);
        $this->admin('POST', 'upload/cancel', ['id' => $hash])->assertOk();
        $this->admin('POST', 'upload/piece', ['id' => $hash, 'offset' => 0, 'data' => 'eA=='])->assertStatus(410);
        $this->admin('POST', 'upload/piece', ['id' => '../../../etc/passwd', 'offset' => 0, 'data' => 'eA=='])->assertStatus(410);
        $this->admin('POST', 'upload/begin', ['hash' => $hash, 'size' => 200 * 1048576, 'name' => 'a.mp3'])->assertStatus(422);
        $this->admin('POST', 'upload/begin', ['hash' => '../x', 'size' => 5000, 'name' => 'a.mp3'])->assertStatus(422);
        $this->assertSame(0, MusicTrack::count());
        $this->assertSame([], glob($this->dir . '/{incoming,public/*}/*', GLOB_BRACE));
    }

    public function testASongWithoutTagsIsNamedAfterItsFile()
    {
        $bytes = str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x00", 413), 60);
        $track = $this->upload($bytes, ['show' => false], 9000, '03 - Mr. Big - To Be With You (www.site.ir).mp3')->json('data');
        $this->assertSame(['To Be With You', 'Mr. Big', false, null], [$track['title'], $track['artist'], $track['show'], $track['cover']]);
    }

    // ── What the app gets ──────────────────────────────────────────────────

    public function testTheListTheAppKeeps()
    {
        $user = $this->auth($this->makeUser());
        $pop = $this->section('پاپ', ['icon' => 'mic']);
        $empty = $this->section('خالی');
        $hidden = $this->section('پنهان', ['show' => false]);
        $a = $this->add('A', ['sections' => [$pop, $hidden]]);
        $b = $this->add('B', ['sections' => [$pop]]);
        $c = $this->add('C', ['sections' => [$pop], 'show' => false]);

        $list = $this->fetch($user);
        $this->assertTrue($list['enabled']);
        $this->assertSame([['id' => $pop, 'name' => 'پاپ', 'icon' => 'mic', 'image' => null, 'color' => null, 'tracks' => [$b['id'], $a['id']]]], $list['sections'], 'the newest first, nothing hidden or empty');
        $this->assertSame([$b['id'], $a['id']], array_column($list['tracks'], 'id'));
        $this->assertSame(['id', 'title', 'artist', 'album', 'file', 'size', 'duration', 'cover', 'color', 'lyrics', 'added'], array_keys($list['tracks'][0]));
        $this->assertSame(['limit' => 10, 'used' => 0, 'left' => 10, 'tracks' => [], 'allowed' => true, 'reason' => null], array_diff_key($list['quota'], ['resets_at' => 0]));

        // Up to date: no list. Changed: a new one.
        $same = $this->fetch($user, $list['rev']);
        $this->assertArrayNotHasKey('tracks', $same);
        $this->assertSame($list['rev'], $same['rev']);
        $this->admin('POST', 'track/save', ['id' => $c['id'], 'show' => true])->assertOk();
        $new = $this->fetch($user, $list['rev']);
        $this->assertNotSame($list['rev'], $new['rev']);
        $this->assertCount(3, $new['tracks']);
        $this->assertStringNotContainsString('خالی', json_encode($new, JSON_UNESCAPED_UNICODE));
        $this->assertGreaterThan(0, $empty);
    }

    public function testNothingIsShownWhenSwitchedOffOrNotYetMade()
    {
        $user = $this->auth($this->makeUser());
        $song = $this->add('A');
        $this->admin('POST', 'settings', ['enabled' => false])->assertOk();
        $this->assertSame(['enabled' => false], $this->fetch($user));
        $this->withHeaders($user)->postJson('/api/v1/user/music/download', ['id' => $song['id']])->assertStatus(404);
        // Before the panel's update has made the tables, on a connection of its own.
        $this->admin('POST', 'settings', ['enabled' => true])->assertOk();
        config(['database.connections.empty' => ['database' => ':memory:'] + config('database.connections.sqlite'), 'database.default' => 'empty']);
        $this->assertSame(['enabled' => false], $this->fetch($user));
        $this->admin('GET', 'fetch')->assertStatus(503);
    }

    public function testMusicNeedsAnAccountAndManagingItAnAdmin()
    {
        $this->getJson('/api/v1/user/music/fetch')->assertStatus(403);
        $prefix = explode('/music/', collect(app('router')->getRoutes())->first(fn ($r) => str_ends_with($r->uri(), '/music/upload/begin'))->uri())[0];
        $user = $this->auth($this->makeUser());
        foreach (['settings', 'section/save', 'track/drop', 'upload/begin', 'upload/piece', 'upload/finish'] as $path) {
            $this->withHeaders($user)->postJson("/$prefix/music/$path")->assertStatus(403);
        }
    }

    // ── Downloads ──────────────────────────────────────────────────────────

    public function testTenDownloadsADay()
    {
        $account = $this->makeUser();
        $user = $this->auth($account);
        $ids = [];
        for ($i = 0; $i < 12; $i++) $ids[] = $this->add('Song ' . $i)['id'];
        for ($i = 0; $i < 10; $i++) {
            $answer = $this->ask($user, $ids[$i]);
            $this->assertTrue($answer['granted']);
            $this->assertSame(9 - $i, $answer['left']);
        }
        $answer = $this->ask($this->auth($account), $ids[10]);
        $this->assertSame([false, 'limit', 10, 0], [$answer['granted'], $answer['reason'], $answer['used'], $answer['left']], 'the limit is the account\'s, on any phone');
        // One of today's again costs nothing, and does not count twice.
        $this->assertTrue($this->ask($user, $ids[3])['granted']);
        $this->assertSame(1, MusicTrack::find($ids[3])->downloads);
        // Another account has its own ten.
        $this->assertTrue($this->ask($this->auth($this->makeUser()), $ids[10])['granted']);
        // Midnight in Iran.
        $this->assertSame(10, $this->fetch($user)['quota']['used']);
        DB::table('v2_music_download')->update(['day' => MusicUsage::day(time() - 86400)]);
        $answer = $this->ask($user, $ids[11]);
        $this->assertSame([true, 1, 9], [$answer['granted'], $answer['used'], $answer['left']]);
    }

    public function testTheDayInIran()
    {
        $this->assertSame(20261224, MusicUsage::day(gmmktime(20, 29, 59, 12, 24, 2026)));
        $this->assertSame(20261225, MusicUsage::day(gmmktime(20, 30, 0, 12, 24, 2026)));
        $this->assertSame(gmmktime(20, 30, 0, 12, 24, 2026), MusicUsage::dayEnds(gmmktime(3, 0, 0, 12, 24, 2026)));
        $this->assertSame(gmmktime(20, 30, 0, 12, 25, 2026), MusicUsage::dayEnds(gmmktime(20, 30, 0, 12, 24, 2026)));
    }

    public function testDownloadingOnlyWithASubscriptionOrNotAtAll()
    {
        $id = $this->add('A')['id'];
        $none = $this->auth($this->makeUser());
        $active = $this->auth($this->makeActiveUser($this->makePlan()));
        $this->admin('POST', 'settings', ['active_only' => true, 'daily_limit' => 3])->assertOk();
        $answer = $this->ask($none, $id);
        $this->assertSame([false, 'subscription', 0, 3], [$answer['granted'], $answer['reason'], $answer['left'], $answer['limit']]);
        $this->assertNotEmpty($this->fetch($none)['tracks'], 'listening needs no subscription');
        $this->assertSame([true, 2], [($answer = $this->ask($active, $id))['granted'], $answer['left']]);
        $this->admin('POST', 'settings', ['daily_limit' => 0])->assertOk();
        $this->assertSame([false, 'off'], [($answer = $this->ask($active, $id))['granted'], $answer['reason']]);
        $this->admin('POST', 'settings', ['daily_limit' => -1])->assertStatus(422);
        $this->admin('POST', 'settings', ['daily_limit' => 'ten'])->assertStatus(422);
        $this->withHeaders($active)->postJson('/api/v1/user/music/download', ['id' => 999])->assertStatus(404);
    }

    // ── Listening and liking ───────────────────────────────────────────────

    public function testPlaysMakeTheListOfTheMostPlayed()
    {
        [$a, $b, $c, $gone] = [$this->add('A')['id'], $this->add('B')['id'], $this->add('C')['id'], $this->add('D', ['show' => false])['id']];
        $one = $this->auth($this->makeUser());
        $two = $this->auth($this->makeUser());
        $play = fn ($who, $ids) => $this->withHeaders($who)->postJson('/api/v1/user/music/played', ['ids' => $ids])->assertOk()->json('data');
        $this->assertSame(2, $play($one, [$a, $b, $a, 999, 'x', $gone]));
        $this->assertSame(0, $play($one, [$b]), 'once in half an hour');
        $this->assertSame(1, $play($two, [$b]));
        $this->admin('POST', 'section/save', ['name' => 'x'])->assertOk(); // a new revision, so the ranking is made again
        $this->assertSame([$b, $a], $this->fetch($one)['top']);
        $this->ask($one, $c);
        $stats = $this->admin('GET', 'stats?days=7')->assertOk()->json('data');
        $this->assertCount(7, $stats['days']);
        $this->assertSame(['day' => MusicUsage::day(), 'plays' => 3, 'downloads' => 1], $stats['days'][6]);
        $this->assertSame([3, 1, 1], [$stats['plays'], $stats['downloads'], $stats['downloaders']]);
        $this->assertSame(['id' => $b, 'plays' => 2, 'downloads' => 0], $stats['tracks'][0]);
    }

    public function testLikesFollowTheAccount()
    {
        $account = $this->makeUser();
        [$a, $b] = [$this->add('A')['id'], $this->add('B')['id']];
        $like = fn ($id, $on) => $this->withHeaders($this->auth($account))->postJson('/api/v1/user/music/like', ['id' => $id, 'on' => $on])->assertOk();
        $like($a, true);
        $like($a, true);
        $like($b, true);
        $like(999, true);
        $this->assertEqualsCanonicalizing([$a, $b], $this->fetch($this->auth($account))['liked']);
        $like($a, false);
        $this->assertSame([$b], $this->fetch($this->auth($account))['liked']);
        $this->assertSame([], $this->fetch($this->auth($this->makeUser()))['liked']);
    }

    public function testLyricsComeOnTheirOwn()
    {
        $id = $this->add('A')['id'];
        $user = $this->auth($this->makeUser());
        $this->assertFalse($this->fetch($user)['tracks'][0]['lyrics']);
        $this->admin('POST', 'track/save', ['id' => $id, 'lyrics' => "یک\r\nدو"])->assertOk();
        $this->assertTrue($this->fetch($user)['tracks'][0]['lyrics']);
        $this->assertSame("یک\nدو", $this->withHeaders($user)->getJson('/api/v1/user/music/lyrics?id=' . $id)->assertOk()->json('data'));
    }

    // ── Managing ───────────────────────────────────────────────────────────

    public function testSectionsAreMadeSortedFilledAndRemoved()
    {
        $user = $this->auth($this->makeUser());
        $picture = 'data:image/png;base64,' . base64_encode($this->png(200, 30, 30, 900, 1200));
        [$one, $two] = [$this->section('یک', ['image' => $picture]), $this->section('دو', ['icon' => 'no-such-icon'])];
        [$a, $b, $c] = [$this->add('A', ['sections' => [$one, $two]])['id'], $this->add('B', ['sections' => [$one]])['id'], $this->add('C')['id']];

        $this->admin('POST', 'section/sort', ['ids' => [$two, $one]])->assertOk();
        $this->admin('POST', 'section/tracks', ['id' => $one, 'ids' => [$c, $a, 999, $c, $b]])->assertOk();
        $sections = $this->fetch($user)['sections'];
        $this->assertSame([[$two, [$a]], [$one, [$c, $a, $b]]], array_map(fn ($s) => [$s['id'], $s['tracks']], $sections));
        $this->assertNull($sections[0]['icon']);
        $image = $sections[1]['image'];
        $this->assertSame([800, 800], array_slice(getimagesize($this->dir . '/public/' . $image), 0, 2));
        $this->assertSame([320, 320], array_slice(getimagesize($this->dir . '/public/' . MusicFiles::small($image)), 0, 2));

        // A new name keeps the picture; taking the picture away deletes it.
        $this->admin('POST', 'section/save', ['id' => $one, 'name' => 'تازه', 'icon' => 'star'])->assertOk();
        $this->assertSame(['تازه', $image, 'star'], array_values(MusicSection::find($one)->only(['name', 'image', 'icon'])));
        $this->admin('POST', 'section/save', ['id' => $one, 'remove_image' => true])->assertOk();
        $this->assertFileDoesNotExist($this->dir . '/public/' . $image);
        $this->assertFileDoesNotExist($this->dir . '/public/' . MusicFiles::small($image));

        // A section can go; its songs stay.
        $this->admin('POST', 'section/drop', ['id' => $one])->assertOk();
        $this->assertSame([$two], array_column($this->fetch($user)['sections'], 'id'));
        $this->assertCount(3, $this->fetch($user)['tracks']);
        $this->admin('POST', 'section/drop', ['id' => $one])->assertStatus(404);
        $this->admin('POST', 'section/save', ['name' => '  '])->assertStatus(422);
        $this->admin('POST', 'section/save', ['name' => 'x', 'image' => base64_encode('GIF89a....')])->assertStatus(422);
    }

    public function testSongsThatComeWhileASectionIsArrangedStayInIt()
    {
        $one = $this->section('یک');
        [$a, $b, $c] = array_map(fn ($name) => $this->add($name, ['sections' => [$one]])['id'], ['A', 'B', 'C']);
        $was = $this->admin('GET', 'fetch')->json('data.sections.0.tracks');
        $this->assertSame([$c, $b, $a], $was);
        // While they are put in order an upload brings two more, and one is deleted.
        [$d, $e] = array_map(fn ($name) => $this->add($name, ['sections' => [$one]])['id'], ['D', 'E']);
        $this->admin('POST', 'track/drop', ['ids' => [$b]])->assertOk();
        $this->assertSame([$e, $d, $a, $c], $this->admin('POST', 'section/tracks', ['id' => $one, 'ids' => [$a, $b, $c], 'was' => $was])->assertOk()->json('data'));
        $this->assertSame([$e, $d, $a, $c], $this->admin('GET', 'fetch')->json('data.sections.0.tracks'));
        // What is taken out on purpose goes, and whoever says nothing means exactly these.
        $this->assertSame([$c, $d], $this->admin('POST', 'section/tracks', ['id' => $one, 'ids' => [$c, $d], 'was' => [$e, $d, $a, $c]])->json('data'));
        $this->assertSame([$a], $this->admin('POST', 'section/tracks', ['id' => $one, 'ids' => [$a]])->json('data'));
        $this->assertSame([], $this->admin('POST', 'section/tracks', ['id' => $one, 'ids' => [], 'was' => [$a]])->json('data'));
        $this->assertSame([], $this->admin('GET', 'fetch')->json('data.sections.0.tracks'));
    }

    public function testSongsAreChangedAndRemoved()
    {
        [$one, $two] = [$this->section('یک'), $this->section('دو')];
        [$a, $b] = [$this->add('A', ['sections' => [$one]])['id'], $this->add('B', ['sections' => [$one]])['id']];
        $track = $this->admin('POST', 'track/save', ['id' => $a, 'title' => ' نام تازه ', 'artist' => '', 'sections' => [$two], 'cover' => base64_encode($this->png(10, 200, 30))])->assertOk()->json('data');
        $this->assertSame(['نام تازه', null, [$two]], [$track['title'], $track['artist'], $track['sections']]);
        $this->admin('POST', 'track/save', ['id' => $a, 'title' => ''])->assertStatus(422);

        $this->assertSame(2, $this->admin('POST', 'track/change', ['ids' => [$a, $b, 999], 'add_section' => $one, 'show' => false])->assertOk()->json('data'));
        $this->assertSame([0, 0], MusicTrack::orderBy('id')->pluck('show')->map(fn ($v) => (int)$v)->all());
        $all = $this->admin('GET', 'fetch')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$a, $b], $all['sections'][0]['tracks']);
        $this->admin('POST', 'track/change', ['ids' => [$a], 'remove_section' => $one])->assertOk();
        $this->assertSame([$b], $this->admin('GET', 'fetch')->json('data.sections.0.tracks'));

        // Two songs of one album have one cover file; it goes with the last of them.
        $this->admin('POST', 'track/save', ['id' => $b, 'cover' => base64_encode($this->png(10, 200, 30))])->assertOk();
        $this->assertSame($track['cover'], MusicTrack::find($b)->cover);
        $this->assertSame(1, $this->admin('POST', 'track/drop', ['ids' => [$a]])->json('data'));
        $this->assertFileDoesNotExist($this->dir . '/public/' . $track['file']);
        $this->assertFileExists($this->dir . '/public/' . $track['cover']);
        $this->admin('POST', 'track/drop', ['ids' => [$b]])->assertOk();
        $this->assertSame([], glob($this->dir . '/public/*/*'));
        $this->assertSame(0, DB::table('v2_music_section_track')->count());
    }

    public function testTheSettingsOfTheAdminPage()
    {
        $this->admin('POST', 'settings', ['daily_limit' => 25, 'hosts' => "https://cdn.example.com/files/\nhttps://two.example.com"])->assertOk();
        $this->admin('POST', 'settings', ['hosts' => 'http://not-safe.example.com'])->assertStatus(422);
        $data = $this->admin('GET', 'fetch')->assertOk()->json('data');
        $this->assertSame(['enabled' => true, 'daily_limit' => 25, 'active_only' => false, 'hosts' => ['https://cdn.example.com/files', 'https://two.example.com']], $data['settings']);
        $this->assertSame(MusicLibrary::ICONS, $data['icons']);
        $this->assertSame(0, $data['storage']['used']);
        $this->assertSame(['https://cdn.example.com/files', 'https://two.example.com'], $this->fetch($this->auth($this->makeUser()))['hosts']);
    }

    public function testThePanelsLogHoldsNeitherSongsNorPictures()
    {
        $noise = imagecreatetruecolor(200, 200);
        for ($i = 0; $i < 40000; $i++) imagesetpixel($noise, $i % 200, intdiv($i, 200), random_int(0, 0xFFFFFF));
        ob_start();
        imagepng($noise);
        $picture = base64_encode(ob_get_clean());
        $this->assertGreaterThan(65535, strlen($picture));
        $this->upload($this->song('نسیم شب'))->assertOk();
        $this->section('پاپ', ['image' => $picture]);
        $rows = DB::table('v2_log')->where('title', 'like', 'POST %')->orderBy('id')->get();
        // One line for a song, not one for each of its dozens of pieces.
        $this->assertSame(['upload/begin', 'upload/finish', 'section/save'], $rows->map(fn ($row) => explode('/music/', $row->title)[1])->all());
        $sent = json_decode($rows[2]->data, true);
        $this->assertSame('پاپ', $sent['name'], 'what else was sent is there');
        $this->assertLessThan(300, strlen($sent['image']));
        $this->assertStringEndsWith('… (' . strlen($picture) . ' bytes)', $sent['image']);
    }

    // ── The copy in Iran, and cleaning up ──────────────────────────────────

    public function testTheRelayIsToldWhatToKeep()
    {
        config(['mirror.sync_secret' => 'secret']);
        $song = $this->upload($this->song('A', 60, $this->png(1, 2, 200)))->json('data');
        $this->add('Hidden', ['show' => false]);
        $this->getJson('/api/v1/mirror/music')->assertStatus(403);
        $ask = fn ($rev = '') => $this->withHeaders(['X-Mirror-Secret' => 'secret'])->getJson('/api/v1/mirror/music?rev=' . $rev)->assertOk()->json('data');
        $list = $ask();
        $this->assertEqualsCanonicalizing([$song['file'], $song['cover'], MusicFiles::small($song['cover'])], array_keys($list['files']));
        $this->assertSame($song['size'], $list['files'][$song['file']]);
        $this->assertSame(['rev' => $list['rev']], $ask($list['rev']));
    }

    public function testNightlyCleaningTakesOnlyWhatBelongsToNothing()
    {
        $song = $this->upload($this->song('A', 60, $this->png(1, 2, 200)))->json('data');
        $bytes = $this->song('Unfinished');
        $this->admin('POST', 'upload/begin', ['hash' => hash('sha256', $bytes), 'size' => strlen($bytes), 'name' => 'a.mp3'])->assertOk();
        $old = $this->dir . '/public/t/' . str_repeat('ab', 32) . '.mp3';
        $young = $this->dir . '/public/t/' . str_repeat('cd', 32) . '.mp3';
        $foreign = $this->dir . '/public/t/readme.txt';
        foreach ([$old, $young, $foreign] as $file) file_put_contents($file, 'x');
        foreach (array_merge([$old, $foreign], glob($this->dir . '/public/c/*')) as $file) touch($file, time() - 3 * 86400);
        $this->artisan('music:clean')->assertExitCode(0);
        $this->assertFileDoesNotExist($old);
        foreach ([$young, $foreign, $this->dir . '/public/' . $song['cover'], $this->dir . '/public/' . MusicFiles::small($song['cover']), $this->dir . '/public/' . $song['file']] as $file) $this->assertFileExists($file);
        $this->assertCount(2, glob($this->dir . '/incoming/*'), 'an upload of today may still go on');
        foreach (glob($this->dir . '/incoming/*') as $file) touch($file, time() - 4 * 86400);
        $this->artisan('music:clean')->assertExitCode(0);
        $this->assertSame([], glob($this->dir . '/incoming/*'));
    }

    public function testExternalStreamLinksProbeRedirectWithoutLocalAudioAndCleanup()
    {
        $bytes = $this->song('شب بارانی', 60, $this->png(10, 40, 200));
        $mp3Url = $this->serveFile('/ext/shab-barani-128.mp3', $bytes, 'audio/mpeg');
        $altUrl = $this->serveFile('/ext/shab-barani-alt.mp3', $bytes, 'audio/mpeg');
        $songPage = $this->serve('/song/shab/', $this->html(
            'همایون – شب بارانی',
            "<article><h1>همایون – شب بارانی</h1><a href=\"$mp3Url\">دانلود 128</a></article>"
        ));

        // 1. Probe both a direct MP3 URL and a song webpage without storing audio bytes locally.
        $probedDirect = $this->admin('POST', 'track/probe', ['url' => $mp3Url])->assertOk()->json('data');
        $this->assertSame($mp3Url, $probedDirect['url']);
        $this->assertSame('شب بارانی', $probedDirect['title']);
        $this->assertSame('Band', $probedDirect['artist']);
        $this->assertSame(strlen($bytes), $probedDirect['size']);

        $probedPage = $this->admin('POST', 'track/probe', ['url' => $songPage])->assertOk()->json('data');
        $this->assertSame($mp3Url, $probedPage['url']);
        $this->assertSame([], glob($this->dir . '/public/t/*') ?: [], 'probe stores zero audio files on disk');

        // 2. Add external stream track (probed): exact SHA-256 & size, zero local audio file, 302 redirect works.
        $sec = $this->admin('POST', 'section/save', ['name' => 'پاپ'])->assertOk()->json('data');
        $streamTrack = $this->admin('POST', 'track/stream', [
            'url' => $mp3Url,
            'sections' => [$sec],
            'show' => true,
        ])->assertOk()->json('data');
        $this->assertTrue($streamTrack['external']);
        $this->assertSame($mp3Url, $streamTrack['stream_url']);
        $this->assertSame(strlen($bytes), $streamTrack['size']);
        $this->assertSame([], glob($this->dir . '/public/t/*') ?: [], 'addStream keeps zero audio bytes on server disk');

        $hash = MusicTrack::find($streamTrack['id'])->hash;
        $this->assertSame(hash('sha256', $bytes), $hash, 'exact SHA-256 preserves Windows client verification');

        // GET and HEAD on /music/t/{hash}.mp3 return 302 Found to external URL!
        $redir = $this->get('/music/t/' . $hash . '.mp3');
        $redir->assertStatus(302);
        $this->assertSame($mp3Url, $redir->headers->get('Location'));
        $head = $this->call('HEAD', '/music/t/' . $hash . '.mp3');
        $head->assertStatus(302);
        $this->assertSame($mp3Url, $head->headers->get('Location'));

        // Public catalogue includes stream_url for external track, while Iran mirror file list omits t/{hash}.mp3.
        $cat = MusicLibrary::catalogue(MusicLibrary::settings()['rev'])['tracks'];
        $this->assertSame($mp3Url, $cat[0]['stream_url']);
        $this->assertArrayNotHasKey($streamTrack['file'], MusicLibrary::files(), 'external-only audio is excluded from Iran mirror sync');

        // 3. Add unprobed stream link (probe=false, for geo-blocked CDN URLs): size=0, redirects cleanly.
        $unprobed = $this->admin('POST', 'track/stream', [
            'url' => 'https://cdn.example/geo/direct.mp3',
            'title' => 'پخش مستقیم',
            'artist' => 'هنرمند',
            'probe' => false,
            'show' => true,
        ])->assertOk()->json('data');
        $this->assertSame(0, $unprobed['size']);
        $this->assertSame('https://cdn.example/geo/direct.mp3', $unprobed['stream_url']);
        $uHash = MusicTrack::find($unprobed['id'])->hash;
        $this->get('/music/t/' . $uHash . '.mp3')->assertStatus(302)->assertHeader('Location', 'https://cdn.example/geo/direct.mp3');

        // 4. Editing stream_url updates the redirect target, and dropping removes it from stream registry.
        $this->admin('POST', 'track/save', [
            'id' => $streamTrack['id'],
            'title' => 'شب بارانی (ویرایش)',
            'artist' => 'همایون',
            'stream_url' => $altUrl,
        ])->assertOk();
        $this->get('/music/t/' . $hash . '.mp3')->assertStatus(302)->assertHeader('Location', $altUrl);

        $this->admin('POST', 'track/drop', ['ids' => [$streamTrack['id']]])->assertOk();
        $this->assertNull(MusicFiles::streamUrl($hash));
        $this->get('/music/t/' . $hash . '.mp3')->assertStatus(404);
    }
}
