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
        $maxAge = (int)($options['max_age_days'] ?? 0);
        $found = SongFinder::look($source->address, $state, (int)$options['quality'], $maxAge, !empty($options['skip_remix']));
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
                    $older = SongFinder::older($source->address, $state, $number, (int)$options['quality'], $maxAge);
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
        $extra = is_array($song['extra'] ?? null) ? $song['extra'] : [];
        return ['url' => $song['url'], 'name' => $song['name'], 'data' => array_filter([
            'files' => !empty($extra['files']) ? $extra['files'] : ($song['sound'] ? [$song['sound']] : null),
            'title' => $song['name'],
            'words' => $song['words'],
            'picture' => $song['picture'],
            'from' => $song['from'] ?? null,
        ] + $extra)];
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
        if ($item->url !== null) {
            self::takeAt($item, $source, $data, $options, $item->url);
            return;
        }

        $song = empty($data['anyway']) ? self::called((string)$wanted, self::library()) : null;
        if ($song) {
            self::same($item, $song, 'این آهنگ در موزیک هست');
            return;
        }
        $retry = null;
        $firstError = null;
        $outcomes = [];
        $candidates = Agent::search(Agent::MUSIC, (string)$wanted, null, $retry);
        foreach (array_slice($candidates, 0, 4) as $page) {
            try {
                // A promising page may lead only to a preview, a dead CDN, or an unrelated album.
                self::takeAt($item, $source, ['title' => $page['name']] + $data, $options, $page['url']);
            } catch (WebTrouble $e) {
                // Once the file has been validated the item is committed to this URL.
                if ($item->url !== null) throw $e;
                if ($e->passing) $retry = $e;
                else $outcomes[$page['source_id']] = false;
                $firstError = $firstError ?? $e;
                continue;
            }
            $outcomes[$page['source_id']] = true;
            AgentBrain::recordResults(Agent::MUSIC, $outcomes);
            return;
        }
        AgentBrain::recordResults(Agent::MUSIC, $outcomes);
        if ($retry || $firstError) throw $retry ?? $firstError;

        $given = $item->tries >= self::PATIENCE;
        Agent::change($item, ['state' => $given ? Agent::FAILED : Agent::MISSING, 'next_at' => time() + 86400,
            'note' => Agent::searchable(Agent::MUSIC) ? 'در سایت‌های معرفی‌شده پیدا نشد' . ($given ? '' : '؛ هر روز دوباره جست‌وجو می‌شود') : 'برای پیدا کردن آهنگ با نام، یک سایت هم معرفی کنید']);
    }

    private static function takeAt(object $item, object $source, array $data, array $options, string $url): void
    {
        $wanted = $data['wanted'] ?? null;
        $files = $data['files'] ?? [];
        if (!$files) {
            if (preg_match('~^https?://(?:www\.)?archive\.org/(?:details|metadata)/([A-Za-z0-9._-]+)~i', (string)$url, $m)) {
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
                $data['from'] = $pick['from'] ?? $url;
            } else {
                // An address an admin typed is opened for the admin, as a browser would.
                $robots = $item->url === null || $source->address !== null || $item->name === $wanted;
                $page = WebReader::page($url, $robots, 30, $data['from'] ?? $source->address);
                if (!WebPage::isText($page->type)) {
                    if (!SongFinder::isSound($page->type, $page->name)) throw new WebTrouble('این نشانی آهنگ نیست');
                    $files = [$page->url];
                } else {
                    $songs = SongFinder::onPage($page, $options['quality'], true, $robots);
                    if (!$songs) throw new WebTrouble($page->musicRestriction() ?? 'در این صفحه فایل آهنگ پیدا نشد');
                    if (count($songs) > 1) {
                        $wantsRemix = $wanted !== null && SongFinder::isRemix($wanted);
                        $originals = array_values(array_filter($songs, fn ($s) => empty($s['remix'])));
                        // Single song page with 1 original + bonus remix (e.g. musics-fa, musicdel): skip bonus remix when skip_remix is on or wanted didn't ask for remix.
                        if (count($originals) === 1 && count($songs) === 2 && (!$wantsRemix && ($wanted !== null || !empty($options['skip_remix'])))) {
                            $songs = $originals;
                        } elseif ($wanted === null || $source->address === null && $item->name !== $wanted) {
                            self::split($item, $source, $page, $songs);
                            return;
                        } else {
                            // The one that was asked for, among several (prefer non-remix unless wanted asks for remix).
                            $requestedVersion = fn ($song) => (bool)($song['remix'] ?? false) === $wantsRemix;
                            usort($songs, fn ($a, $b) => (SongNames::answers($wanted, $b['name']) <=> SongNames::answers($wanted, $a['name']))
                                ?: ($requestedVersion($b) <=> $requestedVersion($a)));
                            if (SongNames::answers($wanted, $songs[0]['name']) < 0.5) throw new WebTrouble('این صفحه چند آهنگ دارد و آهنگ خواسته‌شده میان آن‌ها مشخص نیست');
                        }
                    }
                    $music = $page->structuredMusic();
                    $credits = $page->musicCredits();
                    $files = $songs[0]['files'];
                    $data['title'] = $page->title() ?? $music['title'] ?? $data['title'] ?? null;
                    $data['words'] = array_values(array_unique(array_merge($data['words'] ?? [], $page->words(), array_filter([$credits['genre'], $credits['mood'] ?? null]))));
                    $data['artists'] = array_values(array_unique(array_merge($data['artists'] ?? [], $page->artists(), array_filter([$credits['artist']]))));
                    if ($music['title'] !== null) $data['ld_title'] = $music['title'];
                    if ($music['artist'] !== null) $data['ld_artist'] = $music['artist'];
                    if ($music['album'] !== null) $data['ld_album'] = $music['album'];
                    if (array_filter($credits)) $data['credits'] = array_filter($credits);
                    if (!empty($options['fetch_lyrics'])) {
                        $lyrics = $page->lyrics();
                        if ($lyrics !== null) $data['lyrics'] = $lyrics;
                    }
                    $pictures = $page->pictures((string)($data['title'] ?? ''), true);
                    if (!empty($data['picture']) && !in_array($data['picture'], $pictures, true)) $pictures[] = $data['picture'];
                    if ($pictures) {
                        $data['pictures'] = array_slice($pictures, 0, 5);
                        $data['picture'] = $pictures[0];
                    }
                    $data['from'] = $page->url;
                }
            }
        }

        if (!empty($options['link_only'])) {
            self::fetch($item, $source, $data, $options, $files, null, $url);
            return;
        }
        $path = MusicFiles::ready(MusicFiles::incoming()) . '/agent-' . $item->id;
        try {
            self::fetch($item, $source, $data, $options, $files, $path, $url);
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

    private static function fetch(object $item, object $source, array $data, array $options, array $files, ?string $path, string $pageUrl): void
    {
        $linkOnly = !empty($options['link_only']) || $path === null;
        $minDuration = max(15, (int)($options['min_duration'] ?? 45)) * 1000;
        $maxDuration = (int)($options['max_duration'] ?? 0) * 1000;
        $minBitrate = (int)($options['min_bitrate'] ?? 0);
        $tags = null;
        $trouble = null;
        $retry = null;
        $got = [];
        $inspected = null;
        foreach (array_slice($files, 0, self::TRIES) as $url) {
            if ($linkOnly) {
                try {
                    $inspected = WebReader::inspectAudio($url, MusicUploads::MAX_BYTES, false, $data['from'] ?? null, 180);
                    $tags = $inspected['tags'];
                    $got = ['name' => $inspected['name'], 'url' => $inspected['url']];
                } catch (WebTrouble $e) {
                    if ($e->passing) $retry = $e;
                    $trouble = $trouble ?? $e;
                    continue;
                }
            } else {
                $room = MusicFiles::room();
                if ($room !== null && $room < 50 * 1048576) throw new WebTrouble('فضای خالی سرور کافی نیست', true);
                try {
                    $got = WebReader::file($url, $path, MusicUploads::MAX_BYTES, false, $data['from'] ?? null, 900);
                } catch (WebTrouble $e) {
                    WebReader::forget($path); // Never resume partial bytes against a different quality.
                    if ($e->passing) $retry = $e;
                    $trouble = $trouble ?? $e;
                    continue;
                }
                $tags = AudioTags::read($path);
            }
            if ($tags && $tags['duration'] >= $minDuration) {
                if ($maxDuration > 0 && $tags['duration'] > $maxDuration) {
                    $trouble = new WebTrouble('مدت این آهنگ بیشتر از حد مجاز منبع است');
                } elseif ($minBitrate > 0 && ($tags['bitrate'] ?? 0) > 0 && $tags['bitrate'] < $minBitrate) {
                    $trouble = new WebTrouble("کیفیت این فایل ({$tags['bitrate']} kbps) کمتر از حد مجاز منبع است");
                } else {
                    break;
                }
            } else {
                $trouble = new WebTrouble($tags ? 'فایل فقط نمونهٔ کوتاهی از آهنگ است' : 'فایل این نشانی آهنگ نیست');
            }
            $tags = null;
            $inspected = null;
            if ($path !== null) WebReader::forget($path);
        }
        if (!$tags) throw $retry ?? $trouble ?? new WebTrouble('فایل آهنگ دریافت نشد', true);
        if ($item->url === null) Agent::change($item, ['url' => $pageUrl]);

        $hash = $linkOnly ? (string)$inspected['hash'] : hash_file('sha256', $path);
        $twin = MusicTrack::where('hash', $hash)->first();
        if ($twin) {
            self::same($item, $twin, 'همین فایل در موزیک هست');
            return;
        }

        [$known, $doubt] = self::names($tags, $data, $got['name'], !empty($options['prefer_persian']));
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

        // Apply smart source filters only to automatic site discovery (never block explicit admin requests).
        if ($wanted === null && empty($item->asked) && empty($data['anyway']) && empty($data['manual'])) {
            $filterText = trim($called . ' ' . ($data['title'] ?? '') . ' ' . implode(' ', $data['words'] ?? []));
            if (!AgentBrain::allowedByKeywords($filterText, $options)) {
                Agent::change($item, ['state' => Agent::OLD, 'name' => $called !== '' ? $called : $item->name, 'done_at' => time(), 'note' => 'با فیلتر کلمات منبع مطابقت نداشت']);
                return;
            }
            if (!empty($options['skip_remix']) && AgentBrain::isRemixOrLive($filterText)) {
                Agent::change($item, ['state' => Agent::OLD, 'name' => $called !== '' ? $called : $item->name, 'done_at' => time(), 'note' => 'ریمیکس یا اجرای زنده بود و طبق تنظیم منبع کنار گذاشته شد']);
                return;
            }
            $lang = (string)($options['lang'] ?? 'any');
            $sampleName = trim(($known['artist'] ?? '') . ' ' . ($known['title'] ?? '') . ' ' . ($data['title'] ?? ''));
            if ($lang === 'fa' && !AgentBrain::isPersian($sampleName)) {
                Agent::change($item, ['state' => Agent::OLD, 'name' => $called !== '' ? $called : $item->name, 'done_at' => time(), 'note' => 'زبان این آهنگ فارسی نیست (طبق تنظیم منبع)']);
                return;
            }
            if ($lang === 'foreign' && AgentBrain::isPersian($called !== '' ? $called : $sampleName)) {
                Agent::change($item, ['state' => Agent::OLD, 'name' => $called !== '' ? $called : $item->name, 'done_at' => time(), 'note' => 'این آهنگ فارسی است و منبع روی آهنگ خارجی تنظیم شده']);
                return;
            }
        }

        $wantedScore = $wanted === null ? 1.0 : (AgentBrain::enabled()
            ? AgentBrain::fuzzyScore($wanted, $called . ' ' . ($data['title'] ?? ''), Agent::MUSIC)
            : SongNames::answers($wanted, $called . ' ' . ($data['title'] ?? '')));
        if ($wanted !== null && $wantedScore < 0.6) $doubt = 'نام فایل با چیزی که خواستید یکی نیست';

        $host = ($data['from'] ?? $source->address ?? $item->url) ? WebReader::site((string)($data['from'] ?? $source->address ?? $item->url)) : null;
        [$picture, $dropPicture] = self::picture($tags, $data, $known['artist'] ?? null, $host);
        if ($picture !== null) $known['picture'] = $picture;
        elseif ($dropPicture) $known['drop_picture'] = true;
        if (!empty($options['fetch_lyrics']) && $tags['lyrics'] === null && !empty($data['lyrics'])) $known['lyrics'] = (string)$data['lyrics'];
        $lyrics = $tags['lyrics'] ?? ($known['lyrics'] ?? null);

        $allSections = MusicSection::orderBy('sort')->pluck('name', 'id')->all();
        $sections = self::sections($options, $tags, $data, $known['artist'] ?? null, Agent::unpack($source->state)['title'] ?? null, $allSections, $known['title'] ?? null, $lyrics);
        $minScore = AgentBrain::minScore($options);
        $brain = AgentBrain::enabled() ? AgentBrain::scoreMusic([
            'title' => $known['title'] ?? null,
            'artist' => $known['artist'] ?? null,
            'album' => $known['album'] ?? null,
            'duration' => (int)($tags['duration'] ?? 0),
            'bitrate' => (int)($tags['bitrate'] ?? 0),
            'quality' => (int)($options['quality'] ?? 128),
            'has_cover' => $picture !== null || (!$dropPicture && $tags['picture'] !== null),
            'sections' => $sections,
            'has_sections' => !empty($allSections),
            'words' => array_merge($data['words'] ?? [], array_filter([$tags['genre'] ?? null])),
            'source_id' => (int)$source->id,
            'host' => $host,
            'doubt' => $doubt,
            'wanted' => $wanted,
            'link_only' => $linkOnly,
            'min_score' => $minScore,
        ]) : null;
        $publishNow = !empty($data['publish_now']);
        $show = ($source->auto || $publishNow) && $doubt === null;
        if ($show && !$publishNow && $brain !== null && $brain['score'] < $minScore) {
            $show = false;
            $doubt = "امتیاز هوش مصنوعی ({$brain['score']}٪) کمتر از حد مجاز ({$minScore}٪) است";
        }
        if ($linkOnly) {
            $track = MusicLibrary::addStream([
                'url' => $inspected['url'],
                'title' => $known['title'] ?? null,
                'artist' => $known['artist'] ?? null,
                'album' => $known['album'] ?? null,
                'lyrics' => $known['lyrics'] ?? null,
                'picture_bytes' => $known['picture'] ?? null,
                'drop_picture' => !empty($known['drop_picture']),
                'sections' => $sections,
                'show' => (bool)$show,
                'probe' => false,
            ], $inspected);
        } else {
            $track = MusicLibrary::addTrack($path, $hash, $got['name'], $sections, (bool)$show, array_filter($known, fn ($v) => $v !== null && $v !== ''));
        }
        self::$library = null;
        Agent::change($item, [
            'state' => $show ? Agent::ADDED : Agent::WAITS,
            'name' => $called !== '' ? $called : $track->title,
            'track_id' => $track->id,
            'done_at' => time(),
            'note' => $doubt,
            'data' => array_filter([
                'from' => $data['from'] ?? $item->url,
                'title' => $data['title'] ?? null,
                'wanted' => $wanted,
                'words' => array_slice($data['words'] ?? [], 0, 12),
                'file' => array_filter(['title' => $tags['title'], 'artist' => $tags['artist']]),
                'brain' => $brain,
                'link_only' => $linkOnly ? true : null,
                'stream_url' => $linkOnly ? $inspected['url'] : null,
            ]),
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
    private static function names(array $tags, array $data, string $file, bool $preferPersian = true): array
    {
        $credits = is_array($data['credits'] ?? null) ? $data['credits'] : [];
        $tagTitle = AudioTags::name(AgentBrain::cleanWatermark($tags['title']));
        $tagArtist = AudioTags::name(AgentBrain::cleanWatermark($tags['artist']));
        $tagAlbum = AudioTags::name(AgentBrain::cleanWatermark($tags['album']));
        $credTitle = isset($credits['title']) ? AudioTags::name(AgentBrain::cleanWatermark((string)$credits['title'])) : null;
        $credArtist = isset($credits['artist']) ? AudioTags::name(AgentBrain::cleanWatermark((string)$credits['artist'])) : null;
        $credAlbum = isset($credits['album']) ? AudioTags::name(AgentBrain::cleanWatermark((string)$credits['album'])) : null;

        $singers = array_values(array_unique(array_filter(array_merge(
            array_map(fn ($s) => $s->artist, self::library()),
            $data['artists'] ?? [],
            $data['words'] ?? [],
            [$data['ld_artist'] ?? null, $credArtist, $tagArtist, $tagAlbum]
        ))));
        $page = SongNames::fromTitle((string)($data['title'] ?? ''), $singers);
        $named = AudioTags::fromName($file);
        $ldTitle = isset($data['ld_title']) ? AudioTags::name(AgentBrain::cleanWatermark((string)$data['ld_title'])) : null;
        $ldArtist = isset($data['ld_artist']) ? AudioTags::name(AgentBrain::cleanWatermark((string)$data['ld_artist'])) : null;
        $album = $tagAlbum ?? $credAlbum ?? (isset($data['ld_album']) ? AudioTags::name(AgentBrain::cleanWatermark((string)$data['ld_album'])) : null);
        $persian = fn (?string $s) => $s !== null && preg_match('/\p{Arabic}/u', $s);
        $whole = $tagTitle !== null && $tagArtist !== null;
        if ($page['sure'] && (!$whole || ($preferPersian && $persian($page['title']) && !$persian($tagTitle) && !$persian($tagArtist)))) {
            return [['title' => $page['title'], 'artist' => $page['artist'], 'album' => $album], null];
        }
        if ($credTitle !== null && $credArtist !== null && (!$whole || ($preferPersian && $persian($credTitle) && !$persian($tagTitle) && !$persian($tagArtist)))) {
            return [['title' => $credTitle, 'artist' => $credArtist, 'album' => $album], null];
        }
        if ($ldTitle !== null && $ldArtist !== null && (!$whole || ($preferPersian && $persian($ldTitle) && !$persian($tagTitle) && !$persian($tagArtist)))) {
            return [['title' => $ldTitle, 'artist' => $ldArtist, 'album' => $album], null];
        }
        // "Singer - Song" in the title field, with nothing in the singer's.
        $inside = $tagTitle !== null && $tagArtist === null ? AudioTags::fromName($tagTitle) : ['title' => null, 'artist' => null];
        $title = $inside['artist'] !== null ? $inside['title'] : ($tagTitle ?? $credTitle ?? $ldTitle ?? $page['title'] ?? $named['title']);
        $artist = $tagArtist ?? $inside['artist'] ?? $credArtist ?? $ldArtist ?? ($tagTitle === null || $page['sure'] ? ($page['artist'] ?? $named['artist']) : $named['artist']);
        $doubt = $title === null ? 'نام آهنگ پیدا نشد' : ($artist === null ? 'نام خواننده پیدا نشد' : null);
        return [['title' => $title, 'artist' => $artist, 'album' => $album], $doubt];
    }

    /**
     * Picks the highest-quality non-logo cover: checks embedded ID3 art first
     * (zero HTTP overhead when crisp & unique), otherwise evaluates up to 3
     * ranked page candidates with perceptual dHash site-logo detection.
     *
     * @return array{0: ?string, 1: bool} [replacement bytes or null, whether to drop embedded art]
     */
    private static function picture(array $tags, array $data, ?string $artist = null, ?string $host = null): array
    {
        $exactSite = function (string $bytes): bool {
            $kept = MusicFiles::keepPicture($bytes, false);
            return $kept === null || MusicTrack::where('cover', $kept['name'])->whereNotNull('artist')->distinct()->count('artist') >= self::SITE_PICTURE;
        };
        $useAi = AgentBrain::enabled();
        $dropEmbedded = false;
        if ($tags['picture'] !== null) {
            $info = $useAi ? AgentBrain::analyzeImage($tags['picture'], true) : null;
            $isLogo = $exactSite($tags['picture']) || ($info !== null && ($info['blank'] || AgentBrain::isSiteLogo(Agent::MUSIC, $host, $info['dhash'])));
            if (!$isLogo) {
                if ($info !== null && $artist !== null) AgentBrain::rememberImage(Agent::MUSIC, $host, $info['dhash'], $artist);
                return [null, false];
            }
            $dropEmbedded = true;
        }
        $candidates = array_values(array_unique(array_filter(array_merge(
            is_array($data['pictures'] ?? null) ? $data['pictures'] : [],
            !empty($data['picture']) ? [(string)$data['picture']] : []
        ))));
        if (!$candidates) return [null, $dropEmbedded];

        $path = MusicFiles::incoming() . '/agent-picture-' . getmypid();
        $bestBytes = null;
        $bestScore = -1;
        $bestHash = '';
        foreach (array_slice($candidates, 0, 3) as $url) {
            try {
                WebReader::file($url, $path, 8 * 1048576, false, $data['from'] ?? null, 40);
                $bytes = (string)file_get_contents($path);
            } catch (WebTrouble $e) {
                continue;
            } finally {
                WebReader::forget($path);
            }
            $info = $useAi ? AgentBrain::analyzeImage($bytes, true) : null;
            if ($useAi && ($info === null || $info['blank'] || AgentBrain::isSiteLogo(Agent::MUSIC, $host, $info['dhash']))) {
                continue;
            }
            if ($exactSite($bytes)) continue;
            $score = $info !== null ? $info['score'] : 50;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestBytes = $bytes;
                $bestHash = $info['dhash'] ?? '';
            }
            // Stop early on weak hardware once we have a crisp high-resolution square cover.
            if ($bestScore >= 85) break;
        }
        if ($bestBytes !== null && $bestHash !== '' && $artist !== null) {
            AgentBrain::rememberImage(Agent::MUSIC, $host, $bestHash, $artist);
        }
        return [$bestBytes, $bestBytes === null && $dropEmbedded];
    }

    private static function sections(array $options, array $tags, array $data, ?string $artist, ?string $about, ?array $sections = null, ?string $title = null, ?string $lyrics = null): array
    {
        if ($options['sections']) return $options['sections'];
        $sections = $sections ?? MusicSection::orderBy('sort')->pluck('name', 'id')->all();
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
        $words = array_merge($data['words'] ?? [], array_filter([$tags['genre'], $about]));
        $picked = SongPlaces::choose($sections, $words, $singers, $songs);
        if ($picked) return $picked;
        $predicted = AgentBrain::predictSections($sections, $artist, array_merge($words, array_filter([$title])));
        if ($predicted) return $predicted;
        if (AgentBrain::enabled()) {
            $mood = AgentBrain::inferMoodWords((string)($title ?? ''), $lyrics, $words);
            $picked = $mood ? SongPlaces::choose($sections, $mood) : [];
            if ($picked) return $picked;
            return ModelChoice::section($sections, trim("$artist $title " . implode(' ', $words)));
        }
        return [];
    }

    // ── What Agent asks of a worker ────────────────────────────────────────

    /** Trains the lightweight AI brain from an admin's approval, refusal, or section edit. */
    public static function feedback(object $item, bool $positive, ?array $sections = null): void
    {
        if (!AgentBrain::learning()) return;
        $data = Agent::unpack($item->data);
        $track = $item->track_id !== null ? MusicTrack::find($item->track_id) : null;
        $artist = $track ? $track->artist : null;
        $title = $track ? $track->title : (string)$item->name;
        if ($artist === null && $item->name) {
            $parsed = SongNames::fromTitle((string)$item->name);
            $artist = $parsed['artist'];
            $title = $parsed['title'] ?? $title;
        }
        $secIds = $sections;
        if ($secIds === null && $track) {
            $secIds = DB::table('v2_music_section_track')->where('track_id', $track->id)->pluck('section_id')->map(fn ($id) => (int)$id)->all();
        }
        $host = ($data['from'] ?? $item->url) ? WebReader::site((string)($data['from'] ?? $item->url)) : null;
        $features = AgentBrain::musicFeatures($artist, $title, (array)($data['words'] ?? []), (int)$item->source_id, $host, $track ? (int)$track->bitrate : null);
        AgentBrain::learn(Agent::MUSIC, $features, $positive, $secIds ?? []);
    }

    /** An admin said yes, perhaps to other sections or names than the agent's. */
    public static function publish(object $item, ?array $options): void
    {
        if ($item->track_id === null) return;
        // Deleted meanwhile on the music page: then there is nothing left to publish.
        if (!MusicTrack::where('id', $item->track_id)->exists()) return;
        $chosenSections = isset($options['sections']) ? MusicLibrary::ids((array)$options['sections']) : null;
        if ($chosenSections !== null) MusicLibrary::saveTrack(['id' => $item->track_id, 'sections' => $chosenSections]);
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
            if (!array_key_exists($item->track_id, $show)) {
                self::feedback($item, false);
                Agent::change($item, ['state' => Agent::REFUSED, 'note' => null]);
            } elseif ($show[$item->track_id]) {
                self::feedback($item, true);
                Agent::change($item, ['state' => Agent::ADDED, 'note' => null]);
            }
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
                'brain' => is_array($data['brain'] ?? null) ? $data['brain'] : null,
                'track' => $track ? MusicLibrary::trackForAdmin($track, $inside[$track->id] ?? []) : null,
            ];
        }, $items);
    }

    public static function test(string $address, array $input): array
    {
        $options = Agent::options(Agent::MUSIC, $input);
        $found = SongFinder::look(WebReader::encoded($address), [], (int)$options['quality'], (int)($options['max_age_days'] ?? 0), !empty($options['skip_remix']));
        $songs = $found['songs'];
        if ($options['include'] !== '' || $options['exclude'] !== '' || $options['skip_remix'] || $options['lang'] !== 'any') {
            $songs = array_values(array_filter($songs, function ($s) use ($options) {
                $text = trim((string)($s['name'] ?? '') . ' ' . implode(' ', $s['words'] ?? []));
                if ($text === '') return $options['include'] === '' && $options['lang'] === 'any';
                if (!AgentBrain::allowedByKeywords($text, $options)) return false;
                if ($options['skip_remix'] && AgentBrain::isRemixOrLive($text)) return false;
                if ($options['lang'] === 'fa' && !AgentBrain::isPersian($text)) return false;
                if ($options['lang'] === 'foreign' && AgentBrain::isPersian($text)) return false;
                return true;
            }));
        }
        return [
            'title' => $found['state']['title'] ?? null,
            'found' => count($songs),
            'how' => $found['state']['mode'],
            'names' => array_slice(array_values(array_filter(array_map(fn ($s) => $s['name'], $songs))), 0, 8),
        ];
    }
}
