<?php

namespace App\Services\Agent;

use App\Models\MusicSection;
use App\Models\MusicTrack;
use App\Services\AudioTags;
use App\Services\MusicFiles;
use App\Services\MusicLibrary;
use App\Services\MusicUploads;
use Illuminate\Support\Facades\DB;

/**
 * Songs from the sites and lists an admin names. One item is one song: its
 * page is opened, the file of the wanted quality fetched, its names and
 * picture put in order, a section chosen - and it waits hidden in the library
 * until an admin says yes, or is published at once when the source says so.
 *
 * What a page claims is never trusted over the file: length, format and hash
 * are read from the bytes, and a song whose names are in doubt always waits.
 */
final class MusicAgent
{
    /** Anything shorter is a sample or an advert. */
    private const SHORTEST = 45000;

    /** Files tried for one song. */
    private const TRIES = 3;

    /** Days a wanted name is looked for. */
    private const PATIENCE = 14;

    /** A picture this many singers share belongs to the site, not to a song. */
    private const SITE_PICTURE = 3;

    private static ?array $library = null;

    // ── Looking at a source ────────────────────────────────────────────────

    /** @return array{0: int, 1: array} how many songs are new, and the state to remember */
    public static function look(object $source, array $state): array
    {
        $options = Agent::options(Agent::MUSIC, Agent::unpack($source->options));
        $new = 0;
        if ($source->wanted !== null) $new += self::noteWanted($source);
        if ($source->address === null) return [$new, $state];

        $first = empty($state['mode']);
        $found = SongFinder::look($source->address, $state);
        $state = $found['state'] + $state;
        // The oldest first: among songs added together the newest should end up on top.
        $new += Agent::note($source, array_reverse(array_map([self::class, 'asItem'], $found['songs'])));

        // A site has years of songs. Its newest ones are what a new source is for.
        $keep = $source->per_day ?: 200;
        if (!$options['old']) self::leaveOut($source, $first ? $keep : $keep * 2);
        elseif (empty($state['end'])) {
            $number = $state['page'] ?? 2;
            while ($number < 500 && self::open($source) < $keep) {
                try {
                    $older = SongFinder::older($source->address, $state, $number);
                } catch (WebTrouble $e) {
                    if ($e->passing) break;
                    $older = [];
                }
                $added = $older ? Agent::note($source, array_map([self::class, 'asItem'], $older)) : 0;
                $number++;
                if (!$added) {
                    // The last page, or a site that shows its first page again for any number.
                    $state['end'] = true;
                    break;
                }
                $new += $added;
            }
            $state['page'] = $number;
        }
        return [$new, $state];
    }

    private static function asItem(array $song): array
    {
        return ['url' => $song['url'], 'name' => $song['name'], 'data' => array_filter([
            'files' => $song['sound'] ? [$song['sound']] : null,
            'title' => $song['name'],
            'words' => $song['words'],
            'picture' => $song['picture'],
            'from' => $song['from'] ?? null,
        ])];
    }

    private static function noteWanted(object $source): int
    {
        $found = [];
        foreach (explode("\n", $source->wanted) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            // An address, with or without the song's name beside it.
            if (preg_match('#https?://\S+#i', $line, $m)) {
                $name = trim(str_replace($m[0], '', $line), " \t|-:");
                $found[] = ['url' => WebReader::encoded($m[0]), 'name' => $name, 'data' => $name === '' ? [] : ['wanted' => $name]];
                continue;
            }
            $wanted = SongNames::wanted($line);
            if ($wanted['text'] !== '') $found[] = ['name' => $wanted['text'], 'data' => ['wanted' => $wanted['text']]];
        }
        return Agent::note($source, $found);
    }

    private static function open(object $source): int
    {
        return DB::table('v2_agent_item')->where('source_id', $source->id)->where('state', Agent::FRESH)->count();
    }

    /** Of the songs still to be fetched only the newest [keep] stay. */
    private static function leaveOut(object $source, int $keep): void
    {
        // Wanted names come from the admin and are never too many.
        $ids = DB::table('v2_agent_item')->where('source_id', $source->id)->where('state', Agent::FRESH)->where('tries', 0)->where('next_at', 0)
            ->where('data', 'not like', '%"wanted"%')->orderByDesc('id')->pluck('id')->slice($keep);
        foreach ($ids->chunk(500) as $some) {
            DB::table('v2_agent_item')->whereIn('id', $some)->update(['state' => Agent::OLD, 'note' => 'از قبل در سایت بود یا از سقف روزانه بیشتر بود', 'updated_at' => time()]);
        }
    }

    // ── One song ───────────────────────────────────────────────────────────

    public static function take(object $item, object $source): void
    {
        $options = Agent::options(Agent::MUSIC, Agent::unpack($source->options));
        $data = Agent::unpack($item->data);
        $wanted = $data['wanted'] ?? null;
        if ($item->url === null) {
            // Perhaps it came another way: from a site's own list, or from an admin.
            $song = empty($data['anyway']) ? self::called((string)$wanted, self::library()) : null;
            if ($song) {
                self::same($item, $song, 'این آهنگ در موزیک هست');
                return;
            }
            $page = Agent::search(Agent::MUSIC, (string)$wanted)[0] ?? null;
            if (!$page) {
                $given = $item->tries >= self::PATIENCE;
                Agent::change($item, ['state' => $given ? Agent::FAILED : Agent::MISSING, 'next_at' => time() + 86400,
                    'note' => Agent::searchable(Agent::MUSIC) ? 'در سایت‌های معرفی‌شده پیدا نشد' . ($given ? '' : '؛ هر روز دوباره جست‌وجو می‌شود') : 'برای پیدا کردن آهنگ با نام، یک سایت هم معرفی کنید']);
                return;
            }
            // Kept, so that a broken download does not search again.
            Agent::change($item, ['url' => $page['url'], 'data' => $data = ['title' => $page['name']] + $data]);
        }

        $files = $data['files'] ?? [];
        if (!$files) {
            if (preg_match('~^https?://(?:www\.)?archive\.org/(?:details|metadata)/([A-Za-z0-9._-]+)~i', (string)$item->url, $m)) {
                $arch = SongFinder::archive($m[1]);
                if (count($arch['songs']) > 1 && ($wanted === null || ($source->address === null && $item->name !== $wanted))) {
                    Agent::note($source, array_reverse(array_map([self::class, 'asItem'], $arch['songs'])));
                    Agent::change($item, ['state' => Agent::OPENED, 'done_at' => time(), 'note' => count($arch['songs']) . ' آهنگ در این صفحه بود']);
                    return;
                }
                $pick = $arch['songs'][0];
                if ($wanted !== null && count($arch['songs']) > 1) {
                    usort($arch['songs'], fn ($a, $b) => SongNames::answers($wanted, $b['name']) <=> SongNames::answers($wanted, $a['name']));
                    $pick = $arch['songs'][0];
                }
                $files = [$pick['sound']];
                $data['title'] = $pick['name'] ?: ($data['title'] ?? null);
                $data['words'] = array_values(array_unique(array_merge($data['words'] ?? [], $pick['words'])));
                $data['picture'] = $pick['picture'] ?? $data['picture'] ?? null;
                $data['from'] = $pick['from'] ?? $item->url;
            } else {
                // An address an admin typed is opened for the admin, as a browser would.
                $robots = $source->address !== null || $item->name === $wanted;
                $page = WebReader::page($item->url, $robots, 30, $data['from'] ?? $source->address);
                if (!WebPage::isText($page->type)) {
                    if (!SongFinder::isSound($page->type, $page->name)) throw new WebTrouble('این نشانی آهنگ نیست');
                    $files = [$page->url];
                } else {
                    $songs = SongFinder::onPage($page, $options['quality'], true, $robots);
                    if (!$songs) throw new WebTrouble('در این صفحه فایل آهنگ پیدا نشد');
                    if (count($songs) > 1) {
                        if ($wanted === null || $source->address === null && $item->name !== $wanted) {
                            self::split($item, $source, $page, $songs);
                            return;
                        }
                        // The one that was asked for, among several.
                        usort($songs, fn ($a, $b) => SongNames::answers($wanted, $b['name']) <=> SongNames::answers($wanted, $a['name']));
                        if (SongNames::answers($wanted, $songs[0]['name']) < 0.5) throw new WebTrouble('این صفحه چند آهنگ دارد و آهنگ خواسته‌شده میان آن‌ها مشخص نیست');
                    }
                    $music = $page->structuredMusic();
                    $files = $songs[0]['files'];
                    $data['title'] = $page->title() ?? $music['title'] ?? $data['title'] ?? null;
                    $data['words'] = array_values(array_unique(array_merge($data['words'] ?? [], $page->words())));
                    $data['artists'] = array_values(array_unique(array_merge($data['artists'] ?? [], $page->artists())));
                    if ($music['title'] !== null) $data['ld_title'] = $music['title'];
                    if ($music['artist'] !== null) $data['ld_artist'] = $music['artist'];
                    if ($music['album'] !== null) $data['ld_album'] = $music['album'];
                    $data['picture'] = $page->picture() ?? $data['picture'] ?? null;
                    $data['from'] = $page->url;
                }
            }
        }

        $path = MusicFiles::ready(MusicFiles::incoming()) . '/agent-' . $item->id;
        try {
            self::fetch($item, $source, $data, $options, $files, $path);
        } finally {
            WebReader::forget($path);
        }
    }

    private static function split(object $item, object $source, WebPage $page, array $songs): void
    {
        $words = $page->words();
        $artists = $page->artists();
        $title = $page->title();
        Agent::note($source, array_map(fn ($song) => ['url' => $song['url'], 'name' => $song['name'], 'data' => array_filter([
            'files' => $song['files'], 'words' => $words, 'artists' => $artists, 'picture' => $page->picture(), 'from' => $page->url, 'album' => $title,
        ])], array_reverse($songs)));
        Agent::change($item, ['state' => Agent::OPENED, 'done_at' => time(), 'note' => count($songs) . ' آهنگ در این صفحه بود']);
    }

    private static function fetch(object $item, object $source, array $data, array $options, array $files, string $path): void
    {
        $tags = null;
        $trouble = null;
        $got = [];
        foreach (array_slice($files, 0, self::TRIES) as $url) {
            $room = MusicFiles::room();
            if ($room !== null && $room < 50 * 1048576) throw new WebTrouble('فضای خالی سرور کافی نیست', true);
            try {
                $got = WebReader::file($url, $path, MusicUploads::MAX_BYTES, false, $data['from'] ?? null, 900);
            } catch (WebTrouble $e) {
                // The better reason to give: one that may pass.
                if (!$trouble || $e->passing) $trouble = $e;
                continue;
            }
            $tags = AudioTags::read($path);
            if ($tags && $tags['duration'] >= self::SHORTEST) break;
            $trouble = new WebTrouble($tags ? 'فایل فقط نمونهٔ کوتاهی از آهنگ است' : 'فایل این نشانی آهنگ نیست');
            $tags = null;
            WebReader::forget($path);
        }
        if (!$tags) throw $trouble ?? new WebTrouble('فایل آهنگ دریافت نشد', true);

        $hash = hash_file('sha256', $path);
        $twin = MusicTrack::where('hash', $hash)->first();
        if ($twin) {
            self::same($item, $twin, 'همین فایل در موزیک هست');
            return;
        }

        [$known, $doubt] = self::names($tags, $data, $got['name']);
        if (empty($data['anyway'])) {
            foreach (self::library() as $song) {
                if (SongNames::same($known['artist'] ?? null, $known['title'] ?? null, $tags['duration'], $song->artist, $song->title, $song->duration)) {
                    self::same($item, $song, 'این آهنگ در موزیک هست');
                    return;
                }
            }
        }
        $wanted = $data['wanted'] ?? null;
        $called = trim(($known['artist'] ?? '') . ' - ' . ($known['title'] ?? ''), ' -');
        if ($wanted !== null && SongNames::answers($wanted, $called . ' ' . ($data['title'] ?? '')) < 0.6) $doubt = 'نام فایل با چیزی که خواستید یکی نیست';

        $picture = self::picture($tags, $data);
        if ($picture !== null) $known['picture'] = $picture;
        $sections = self::sections($options, $tags, $data, $known['artist'] ?? null, Agent::unpack($source->state)['title'] ?? null);
        $show = $source->auto && $doubt === null;
        $track = MusicLibrary::addTrack($path, $hash, $got['name'], $sections, (bool)$show, array_filter($known));
        self::$library = null;
        Agent::change($item, [
            'state' => $show ? Agent::ADDED : Agent::WAITS,
            'name' => $called !== '' ? $called : $track->title,
            'track_id' => $track->id,
            'done_at' => time(),
            'note' => $doubt,
            'data' => array_filter(['from' => $data['from'] ?? $item->url, 'title' => $data['title'] ?? null, 'wanted' => $wanted, 'file' => array_filter(['title' => $tags['title'], 'artist' => $tags['artist']])]),
        ]);
        // Nobody has to look for it any more.
        foreach (DB::table('v2_agent_item')->where('kind', Agent::MUSIC)->where('state', Agent::MISSING)->get()->all() as $missing) {
            if (self::called((string)(Agent::unpack($missing->data)['wanted'] ?? ''), [$track])) self::same($missing, $track, 'این آهنگ در موزیک هست');
        }
    }

    /** The one of [songs] whose singer and title are what [wanted] says, a line of an admin's list. */
    private static function called(string $wanted, array $songs): ?object
    {
        $titles = [];
        foreach ($songs as $song) {
            $singer = (string)$song->artist;
            if ($wanted === '' || $singer === '') continue;
            if (!isset($titles[$singer])) {
                $named = SongNames::fromTitle($wanted, [$singer]);
                // Of all the others not a single song has to be compared.
                $titles[$singer] = $named['sure'] && SongNames::same($named['artist'], '-x-', 0, $singer, '-x-', 0) ? (string)$named['title'] : '';
            }
            if ($titles[$singer] !== '' && SongNames::same($singer, $titles[$singer], 0, $singer, $song->title, 0)) return $song;
        }
        return null;
    }

    private static function same(object $item, object $song, string $why): void
    {
        Agent::change($item, ['state' => Agent::SAME, 'track_id' => $song->id, 'done_at' => time(), 'note' => $why . ': ' . trim("$song->artist - $song->title", ' -')]);
    }

    /** Every run reads the library anew. */
    public static function forget(): void
    {
        self::$library = null;
    }

    /** The library's songs, to compare names with. */
    private static function library(): array
    {
        return self::$library = self::$library ?? MusicTrack::get(['id', 'title', 'artist', 'duration'])->all();
    }

    /**
     * Title, artist and album of the song, and what is doubtful about them.
     *
     * The file's own words come first. Song sites in Iran write them in Latin
     * letters, though, and the Persian names on the page: where the page names
     * both singer and song in Persian, that is how people look for the song.
     */
    private static function names(array $tags, array $data, string $file): array
    {
        $singers = array_values(array_unique(array_filter(array_merge(
            array_map(fn ($s) => $s->artist, self::library()),
            $data['artists'] ?? [],
            $data['words'] ?? [],
            [$data['ld_artist'] ?? null, $tags['artist'], $tags['album']]
        ))));
        $page = SongNames::fromTitle((string)($data['title'] ?? ''), $singers);
        $named = AudioTags::fromName($file);
        $ldTitle = isset($data['ld_title']) ? AudioTags::name((string)$data['ld_title']) : null;
        $ldArtist = isset($data['ld_artist']) ? AudioTags::name((string)$data['ld_artist']) : null;
        $album = $tags['album'] ?? (isset($data['ld_album']) ? AudioTags::name((string)$data['ld_album']) : null);
        $persian = fn (?string $s) => $s !== null && preg_match('/\p{Arabic}/u', $s);
        $whole = $tags['title'] !== null && $tags['artist'] !== null;
        if ($page['sure'] && (!$whole || ($persian($page['title']) && !$persian($tags['title']) && !$persian($tags['artist'])))) {
            return [['title' => $page['title'], 'artist' => $page['artist'], 'album' => $album], null];
        }
        if ($ldTitle !== null && $ldArtist !== null && (!$whole || ($persian($ldTitle) && !$persian($tags['title']) && !$persian($tags['artist'])))) {
            return [['title' => $ldTitle, 'artist' => $ldArtist, 'album' => $album], null];
        }
        // "Singer - Song" in the title field, with nothing in the singer's.
        $inside = $tags['title'] !== null && $tags['artist'] === null ? AudioTags::fromName($tags['title']) : ['title' => null, 'artist' => null];
        $title = $inside['artist'] !== null ? $inside['title'] : ($tags['title'] ?? $ldTitle ?? $page['title'] ?? $named['title']);
        $artist = $tags['artist'] ?? $inside['artist'] ?? $ldArtist ?? ($tags['title'] === null || $page['sure'] ? ($page['artist'] ?? $named['artist']) : $named['artist']);
        $doubt = $title === null ? 'نام آهنگ پیدا نشد' : ($artist === null ? 'نام خواننده پیدا نشد' : null);
        return [['title' => $title, 'artist' => $artist, 'album' => $album], $doubt];
    }

    /** The page's picture, when the file has none or only the site's own. */
    private static function picture(array $tags, array $data): ?string
    {
        $site = function (string $bytes): bool {
            $kept = MusicFiles::keepPicture($bytes, false);
            return $kept === null || MusicTrack::where('cover', $kept['name'])->whereNotNull('artist')->distinct()->count('artist') >= self::SITE_PICTURE;
        };
        if ($tags['picture'] !== null && !$site($tags['picture'])) return null;
        if (empty($data['picture'])) return null;
        $path = MusicFiles::incoming() . '/agent-picture-' . getmypid();
        try {
            WebReader::file($data['picture'], $path, 8 * 1048576, false, $data['from'] ?? null, 40);
            $bytes = (string)file_get_contents($path);
            return $site($bytes) ? null : $bytes;
        } catch (WebTrouble $e) {
            return null;
        } finally {
            WebReader::forget($path);
        }
    }

    private static function sections(array $options, array $tags, array $data, ?string $artist, ?string $about): array
    {
        if ($options['sections']) return $options['sections'];
        $sections = MusicSection::orderBy('sort')->pluck('name', 'id')->all();
        if (!$sections) return [];
        $singers = [];
        $songs = 0;
        if ($artist !== null) {
            $ids = array_column(array_filter(self::library(), fn ($s) => $s->artist !== null && SongNames::key($s->artist) === SongNames::key($artist)), 'id');
            $songs = count($ids);
            foreach (array_chunk($ids, 500) as $some) {
                foreach (DB::table('v2_music_section_track')->whereIn('track_id', $some)->groupBy('section_id')->selectRaw('section_id, count(*) as n')->pluck('n', 'section_id') as $id => $n) $singers[$id] = ($singers[$id] ?? 0) + $n;
            }
        }
        return SongPlaces::choose($sections, array_merge($data['words'] ?? [], array_filter([$tags['genre'], $about])), $singers, $songs);
    }

    // ── What Agent asks of a worker ────────────────────────────────────────

    /** An admin said yes, perhaps to other sections or names than the agent's. */
    public static function publish(object $item, ?array $options): void
    {
        if ($item->track_id === null) return;
        // Deleted meanwhile on the music page: then there is nothing left to publish.
        if (!MusicTrack::where('id', $item->track_id)->exists()) return;
        if (isset($options['sections'])) MusicLibrary::saveTrack(['id' => $item->track_id, 'sections' => (array)$options['sections']]);
        MusicLibrary::publish([$item->track_id]);
    }

    /** Songs that nobody wanted go, unless an admin has shown them meanwhile. */
    public static function discard(array $items): void
    {
        $ids = array_filter(array_map(fn ($i) => $i->track_id, $items));
        // A twin's song is the library's, not the agent's.
        if ($ids) MusicLibrary::dropTracks(MusicTrack::whereIn('id', $ids)->where('show', 0)->pluck('id')->all());
        foreach ($items as $item) WebReader::forget(MusicFiles::incoming() . '/agent-' . $item->id);
    }

    /** A waiting song that an admin has shown, or deleted, on the music page itself has its answer. */
    public static function settle(): void
    {
        $waiting = DB::table('v2_agent_item')->where('kind', Agent::MUSIC)->where('state', Agent::WAITS)->whereNotNull('track_id')->get()->all();
        if (!$waiting) return;
        $show = MusicTrack::whereIn('id', array_map(fn ($i) => $i->track_id, $waiting))->pluck('show', 'id')->all();
        foreach ($waiting as $item) {
            if (!array_key_exists($item->track_id, $show)) Agent::change($item, ['state' => Agent::REFUSED, 'note' => null]);
            elseif ($show[$item->track_id]) Agent::change($item, ['state' => Agent::ADDED, 'note' => null]);
        }
    }

    public static function describe(array $items): array
    {
        $tracks = MusicTrack::whereIn('id', array_filter(array_map(fn ($i) => $i->track_id, $items)))->get()->keyBy('id');
        $inside = [];
        foreach (DB::table('v2_music_section_track')->whereIn('track_id', $tracks->keys())->get() as $link) $inside[$link->track_id][] = (int)$link->section_id;
        return array_map(function ($item) use ($tracks, $inside) {
            $data = Agent::unpack($item->data);
            $track = $tracks[$item->track_id] ?? null;
            return [
                'id' => (int)$item->id,
                'source_id' => (int)$item->source_id,
                'state' => $item->state,
                'name' => $item->name,
                'note' => $item->note,
                'url' => $data['from'] ?? $item->url,
                'at' => (int)($item->done_at ?? $item->created_at),
                'track' => $track ? MusicLibrary::trackForAdmin($track, $inside[$track->id] ?? []) : null,
            ];
        }, $items);
    }

    public static function test(string $address, array $input): array
    {
        $found = SongFinder::look(WebReader::encoded($address), []);
        return [
            'title' => $found['state']['title'] ?? null,
            'found' => count($found['songs']),
            'how' => $found['state']['mode'],
            'names' => array_slice(array_values(array_filter(array_map(fn ($s) => $s['name'], $found['songs']))), 0, 8),
        ];
    }
}
