<?php

namespace App\Services;

use App\Models\MusicSection;
use App\Models\MusicTrack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The music page of the app: sections the admin makes, the songs in them, and
 * its few settings. See docs/music.md.
 *
 * The app keeps the whole list and asks for it with the revision it has. Any
 * change an admin makes gives the list a new revision, so a new song is there
 * the next time the app looks, and an app that is up to date costs a few
 * hundred bytes.
 *
 * Files are MusicFiles', what people play and download is MusicUsage's.
 */
final class MusicLibrary
{
    public const DEFAULTS = [
        'enabled' => 1,
        // Songs one account may download in a day; 0 turns downloading off.
        'daily_limit' => 10,
        // Downloading needs a live subscription; playing never does.
        'active_only' => 0,
        // Other addresses that serve the same files, asked before the panel's
        // own: the songs can move without a new version of the app.
        'hosts' => '',
    ];

    public const MAX_LIMIT = 1000;

    /** Section icons the app draws. It shows a note for a name it does not know. */
    public const ICONS = [
        'music', 'mic', 'headphones', 'guitar', 'piano', 'radio', 'podcast', 'album', 'star', 'fire', 'heart',
        'sad', 'party', 'dance', 'sport', 'car', 'night', 'sun', 'rain', 'coffee', 'study', 'kids', 'film',
        'globe', 'classic', 'calm', 'bolt', 'flower', 'gift', 'flag',
    ];

    private const TOP_DAYS = 30;
    private const TOP_SONGS = 50;

    /** Whether database/update.sql has made the tables. */
    public static function ready(): bool
    {
        static $ready = null;
        $ready = $ready ?? new \WeakMap();
        $connection = DB::connection();
        if (isset($ready[$connection])) return true;
        foreach (['section', 'track', 'section_track', 'download', 'like', 'day', 'setting'] as $table) {
            if (!Schema::hasTable('v2_music_' . $table)) return false;
        }
        $ready[$connection] = true;
        return true;
    }

    // ── Settings ───────────────────────────────────────────────────────────

    /** @return array{enabled: bool, daily_limit: int, active_only: bool, hosts: string[], rev: string} */
    public static function settings(): array
    {
        $stored = DB::table('v2_music_setting')->pluck('value', 'name')->all() + self::DEFAULTS;
        return [
            'enabled' => (int)$stored['enabled'] === 1,
            'daily_limit' => min(self::MAX_LIMIT, max(0, (int)$stored['daily_limit'])),
            'active_only' => (int)$stored['active_only'] === 1,
            'hosts' => self::hosts((string)$stored['hosts']),
            'rev' => (string)($stored['rev'] ?? '0'),
        ];
    }

    /** The https addresses in [text], one per line or separated by commas. */
    private static function hosts(string $text): array
    {
        $hosts = [];
        foreach (preg_split('/[\s,،]+/u', $text) ?: [] as $host) {
            if (preg_match('#^https://[a-z0-9.-]+(?::\d{1,5})?(?:/[A-Za-z0-9/_.~-]*)?$#i', $host)) $hosts[] = rtrim($host, '/');
        }
        return array_values(array_unique(array_slice($hosts, 0, 5)));
    }

    public static function saveSettings(array $input): void
    {
        $changes = [];
        if (array_key_exists('enabled', $input)) $changes['enabled'] = filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        if (array_key_exists('active_only', $input)) $changes['active_only'] = filter_var($input['active_only'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        if (array_key_exists('daily_limit', $input)) {
            $limit = $input['daily_limit'];
            if (!is_numeric($limit) || (int)$limit != $limit || $limit < 0 || $limit > self::MAX_LIMIT) abort(422, 'سقف دانلود روزانه باید عددی از ۰ تا ' . self::MAX_LIMIT . ' باشد');
            $changes['daily_limit'] = (int)$limit;
        }
        if (array_key_exists('hosts', $input)) {
            $text = is_array($input['hosts']) ? implode("\n", $input['hosts']) : trim((string)$input['hosts']);
            $hosts = self::hosts($text);
            if ($text !== '' && !$hosts) abort(422, 'نشانی فایل‌ها باید با https شروع شود');
            $changes['hosts'] = implode("\n", $hosts);
        }
        foreach ($changes as $name => $value) DB::table('v2_music_setting')->updateOrInsert(['name' => $name], ['value' => (string)$value]);
        if ($changes) self::changed();
    }

    /** Something an app shows is different: the list gets a new revision. */
    public static function changed(): void
    {
        DB::table('v2_music_setting')->updateOrInsert(['name' => 'rev'], ['value' => bin2hex(random_bytes(6))]);
    }

    // ── What the app shows ─────────────────────────────────────────────────

    /** Sections and songs people may see, as the app keeps them. */
    public static function catalogue(string $rev): array
    {
        return Cache::remember('music_catalogue_' . $rev, 3600, function () {
            $songs = MusicTrack::where('show', 1)->orderByDesc('created_at')->orderByDesc('id')
                ->get(['id', 'title', 'artist', 'album', 'hash', 'format', 'size', 'duration', 'cover', 'color', 'created_at', DB::raw("lyrics is not null as sung")]);
            $shown = array_flip($songs->pluck('id')->all());
            $inside = [];
            foreach (DB::table('v2_music_section_track')->orderBy('sort')->orderBy('track_id')->get(['section_id', 'track_id']) as $link) {
                if (isset($shown[$link->track_id])) $inside[$link->section_id][] = (int)$link->track_id;
            }
            $sections = MusicSection::where('show', 1)->orderBy('sort')->orderBy('id')->get()
                // One with nothing to play would open an empty page.
                ->filter(fn ($section) => isset($inside[$section->id]))
                ->map(fn ($section) => [
                    'id' => (int)$section->id,
                    'name' => $section->name,
                    'icon' => $section->icon,
                    'image' => $section->image,
                    'color' => $section->color,
                    'tracks' => $inside[$section->id],
                ])->values()->all();
            $streams = MusicFiles::allStreams();
            return [
                'sections' => $sections,
                'tracks' => $songs->map(function ($song) use ($streams) {
                    $row = [
                        'id' => (int)$song->id,
                        'title' => $song->title,
                        'artist' => $song->artist,
                        'album' => $song->album,
                        'file' => MusicFiles::songName($song->hash, $song->format),
                        'size' => $song->size,
                        'duration' => $song->duration,
                        'cover' => $song->cover,
                        'color' => $song->color,
                        'lyrics' => (bool)$song->sung,
                        'added' => (int)$song->created_at,
                    ];
                    if (isset($streams[$song->hash])) {
                        $row['stream_url'] = $streams[$song->hash];
                    }
                    return $row;
                })->all(),
            ];
        });
    }

    /** The songs played most in the last month, most played first. */
    public static function top(string $rev): array
    {
        return Cache::remember('music_top_' . $rev, 600, function () {
            return DB::table('v2_music_day')->join('v2_music_track', 'v2_music_track.id', '=', 'v2_music_day.track_id')
                ->where('v2_music_track.show', 1)->where('v2_music_day.day', '>', MusicUsage::day(time() - self::TOP_DAYS * 86400))
                ->groupBy('v2_music_day.track_id')->havingRaw('sum(v2_music_day.plays) > 0')
                ->orderByRaw('sum(v2_music_day.plays) desc')->orderByDesc('v2_music_day.track_id')
                ->limit(self::TOP_SONGS)->pluck('v2_music_day.track_id')->map(fn ($id) => (int)$id)->all();
        });
    }

    public static function lyrics(int $id): ?string
    {
        return MusicTrack::where('id', $id)->where('show', 1)->value('lyrics');
    }

    /** Every local file an app may ask for, with its size, for the copy kept in Iran. */
    public static function files(): array
    {
        $files = [];
        $streams = MusicFiles::allStreams();
        foreach (MusicTrack::where('show', 1)->orderByDesc('id')->get(['hash', 'format', 'size']) as $song) {
            $name = MusicFiles::songName($song->hash, $song->format);
            // Online-only streaming tracks have no local MP3/M4A file to mirror.
            if (isset($streams[$song->hash]) && !is_file(MusicFiles::root() . '/' . $name)) continue;
            $files[$name] = $song->size;
        }
        $pictures = MusicTrack::where('show', 1)->whereNotNull('cover')->distinct()->pluck('cover')
            ->merge(MusicSection::where('show', 1)->whereNotNull('image')->pluck('image'))->unique();
        foreach ($pictures as $name) {
            foreach ([$name, MusicFiles::small($name)] as $file) {
                $size = @filesize(MusicFiles::root() . '/' . $file);
                if ($size) $files[$file] = $size;
            }
        }
        return $files;
    }

    // ── Sections ───────────────────────────────────────────────────────────

    public static function saveSection(array $input): MusicSection
    {
        $id = (int)($input['id'] ?? 0);
        $section = $id ? MusicSection::find($id) : new MusicSection();
        if (!$section) abort(404, 'این بخش یافت نشد');
        $name = trim((string)($input['name'] ?? $section->name ?? ''));
        if ($name === '') abort(422, 'نام بخش را وارد کنید');
        $section->name = mb_substr($name, 0, 80);
        if (array_key_exists('icon', $input)) $section->icon = in_array($input['icon'], self::ICONS, true) ? $input['icon'] : null;
        if (array_key_exists('show', $input)) $section->show = filter_var($input['show'], FILTER_VALIDATE_BOOLEAN);
        if (!$id) $section->sort = (int)MusicSection::max('sort') + 1;
        $old = $section->image;
        self::picture($section, 'image', $input['image'] ?? null, filter_var($input['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $section->save();
        self::forget($old, $section->image);
        self::changed();
        return $section;
    }

    public static function dropSection(int $id): void
    {
        $section = MusicSection::find($id);
        if (!$section) abort(404, 'این بخش یافت نشد');
        DB::transaction(function () use ($section) {
            DB::table('v2_music_section_track')->where('section_id', $section->id)->delete();
            $section->delete();
        });
        self::forget($section->image);
        self::changed();
    }

    public static function sortSections(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            foreach (self::ids($ids) as $sort => $id) MusicSection::where('id', $id)->update(['sort' => $sort + 1]);
        });
        self::changed();
    }

    /**
     * The songs of a section, all of them, in this order. [was] is what it held
     * when somebody began to arrange it: what an upload or the agent has put
     * there since stays, in front, where new songs go.
     *
     * @return int[] the songs it holds now
     */
    public static function setSectionTracks(int $sectionId, array $ids, ?array $was = null): array
    {
        if (!MusicSection::where('id', $sectionId)->exists()) abort(404, 'این بخش یافت نشد');
        $known = MusicTrack::pluck('id')->map(fn ($id) => (int)$id)->all();
        $ids = array_values(array_intersect(self::ids($ids), $known));
        DB::transaction(function () use ($sectionId, $was, &$ids) {
            $inside = DB::table('v2_music_section_track')->where('section_id', $sectionId);
            if ($was !== null) {
                $now = (clone $inside)->orderBy('sort')->orderBy('track_id')->lockForUpdate()->pluck('track_id')->map(fn ($id) => (int)$id)->all();
                $ids = array_merge(array_values(array_diff($now, self::ids($was), $ids)), $ids);
            }
            $inside->delete();
            $rows = array_map(fn ($id, $sort) => ['section_id' => $sectionId, 'track_id' => $id, 'sort' => $sort], $ids, array_keys($ids));
            foreach (array_chunk($rows, 200) as $some) DB::table('v2_music_section_track')->insert($some);
        });
        self::changed();
        return $ids;
    }

    // ── Songs ──────────────────────────────────────────────────────────────

    /** The sections a song is in: it keeps its place in those it was in, and comes first in new ones. */
    private static function putInSections(int $trackId, array $sectionIds): void
    {
        $wanted = MusicSection::whereIn('id', self::ids($sectionIds))->pluck('id')->map(fn ($id) => (int)$id)->all();
        $current = DB::table('v2_music_section_track')->where('track_id', $trackId)->pluck('section_id')->map(fn ($id) => (int)$id)->all();
        DB::table('v2_music_section_track')->where('track_id', $trackId)->whereNotIn('section_id', $wanted ?: [0])->delete();
        foreach (array_diff($wanted, $current) as $sectionId) {
            $first = DB::table('v2_music_section_track')->where('section_id', $sectionId)->min('sort');
            DB::table('v2_music_section_track')->insert(['section_id' => $sectionId, 'track_id' => $trackId, 'sort' => $first === null ? 0 : (int)$first - 1]);
        }
    }

    /**
     * A new song out of the finished file [path], described by its own tags,
     * then by its file name [name]. What [known] holds (title, artist, album,
     * and picture as bytes) is certain and comes before both.
     */
    public static function addTrack(string $path, string $hash, string $name, array $sectionIds, bool $show, array $known = []): MusicTrack
    {
        $found = AudioTags::read($path);
        if (!$found) abort(422, 'این فایل آهنگ MP3 یا M4A نیست');
        $named = AudioTags::fromName($name);
        // A tag may hold the artist inside the title, where the artist is empty.
        $title = $known['title'] ?? $found['title'] ?? $named['title'];
        $artist = $known['artist'] ?? $found['artist'] ?? ($found['title'] === null || $named['title'] === $found['title'] ? $named['artist'] : null);
        $found['album'] = $known['album'] ?? $found['album'];
        $picture = isset($known['picture']) ? MusicFiles::keepPicture($known['picture'], false) : null;
        if ($picture === null && empty($known['drop_picture']) && $found['picture'] !== null) $picture = MusicFiles::keepPicture($found['picture'], false);
        MusicFiles::keepSong($path, $hash, $found['format']);
        $track = new MusicTrack([
            'title' => $title ?? 'آهنگ بی‌نام',
            'artist' => $artist,
            'album' => $found['album'],
            'hash' => $hash,
            'format' => $found['format'],
            'size' => (int)filesize(MusicFiles::root() . '/' . MusicFiles::songName($hash, $found['format'])),
            'duration' => $found['duration'],
            'bitrate' => $found['bitrate'],
            'cover' => $picture['name'] ?? null,
            'color' => $picture['color'] ?? null,
            'lyrics' => $found['lyrics'] ?? (isset($known['lyrics']) ? mb_substr((string)$known['lyrics'], 0, 60000) : null),
            'show' => $show,
        ]);
        DB::transaction(function () use ($track, $sectionIds) {
            $track->save();
            self::putInSections($track->id, $sectionIds);
        });
        self::changed();
        return $track;
    }

    /**
     * Probes an external MP3/M4A URL or a song webpage without saving audio to
     * our server; returns detected direct stream URL and metadata for admin preview.
     */
    public static function probeStream(string $rawUrl): array
    {
        $url = trim($rawUrl);
        if ($url === '') abort(422, 'نشانی پخش آنلاین آهنگ را وارد کنید');
        if (!preg_match('#^https?://#i', $url)) $url = 'https://' . ltrim($url, '/');
        try {
            $url = \App\Services\Agent\WebReader::validatePublicSyntax($url);
            $about = \App\Services\Agent\WebReader::about($url, false);
        } catch (\App\Services\Agent\WebTrouble $e) {
            abort(422, $e->getMessage());
        }

        $pageMeta = ['title' => null, 'artist' => null, 'album' => null, 'lyrics' => null, 'cover_url' => null, 'from' => null];
        $audioUrl = $about['url'] ?: $url;
        if (\App\Services\Agent\WebPage::isText($about['type'])) {
            try {
                $page = \App\Services\Agent\WebReader::page($audioUrl, false);
                $songs = \App\Services\Agent\SongFinder::onPage($page, 0, true, false);
                if (!$songs) abort(422, 'در این صفحه فایل صوتی مستقیمی پیدا نشد');
                $audioUrl = $songs[0]['files'][0];
                $music = $page->structuredMusic();
                $credits = $page->musicCredits();
                $parsed = \App\Services\Agent\SongNames::fromTitle((string)($page->title() ?? ''), array_filter([$music['artist'], $credits['artist']]));
                $pageMeta['title'] = $parsed['title'] ?? $credits['title'] ?? $music['title'] ?? $page->title();
                $pageMeta['artist'] = $parsed['artist'] ?? $credits['artist'] ?? $music['artist'];
                $pageMeta['album'] = $credits['album'] ?? $music['album'];
                $pageMeta['lyrics'] = $page->lyrics();
                $pageMeta['cover_url'] = $page->picture();
                $pageMeta['from'] = $page->url;
            } catch (\App\Services\Agent\WebTrouble $e) {
                abort(422, $e->getMessage());
            }
        }

        try {
            $inspected = \App\Services\Agent\WebReader::inspectAudio($audioUrl, MusicUploads::MAX_BYTES, false, $pageMeta['from']);
        } catch (\App\Services\Agent\WebTrouble $e) {
            abort(422, $e->getMessage());
        }
        $tags = $inspected['tags'];
        $named = AudioTags::fromName($inspected['name']);
        $title = $tags['title'] ?? $pageMeta['title'] ?? $named['title'] ?? '';
        $artist = $tags['artist'] ?? $pageMeta['artist'] ?? $named['artist'] ?? '';
        $album = $tags['album'] ?? $pageMeta['album'] ?? '';
        $lyrics = $tags['lyrics'] ?? $pageMeta['lyrics'] ?? '';
        $coverData = null;
        if ($tags['picture'] !== null) {
            $info = @getimagesizefromstring($tags['picture']);
            $mime = $info['mime'] ?? 'image/jpeg';
            $coverData = 'data:' . $mime . ';base64,' . base64_encode($tags['picture']);
        }

        return [
            'url' => $inspected['url'],
            'hash' => $inspected['hash'],
            'format' => $tags['format'],
            'size' => $inspected['size'],
            'duration' => (int)$tags['duration'],
            'bitrate' => (int)$tags['bitrate'],
            'title' => (string)$title,
            'artist' => (string)$artist,
            'album' => (string)$album,
            'lyrics' => (string)$lyrics,
            'cover_url' => $pageMeta['cover_url'],
            'cover_preview' => $coverData,
            'https_ok' => stripos($inspected['url'], 'https://') === 0,
        ];
    }

    /**
     * Adds a track that streams online from an external URL without storing the
     * audio file on our server disk. Compatible with existing DrMobile clients
     * via the `/music/t/<hash>.<format>` 302 redirect route.
     */
    public static function addStream(array $input, ?array $preInspected = null): MusicTrack
    {
        $rawUrl = trim((string)($input['url'] ?? ''));
        if ($rawUrl === '') abort(422, 'نشانی پخش آنلاین آهنگ را وارد کنید');
        if (!preg_match('#^https?://#i', $rawUrl)) $rawUrl = 'https://' . ltrim($rawUrl, '/');
        try {
            $url = \App\Services\Agent\WebReader::validatePublicSyntax($rawUrl);
        } catch (\App\Services\Agent\WebTrouble $e) {
            abort(422, $e->getMessage());
        }

        $probe = array_key_exists('probe', $input) ? filter_var($input['probe'], FILTER_VALIDATE_BOOLEAN) : true;
        $inspected = $preInspected;
        $pageCoverUrl = trim((string)($input['cover_url'] ?? ''));
        $pageLyrics = null;
        $pageTitle = null;
        $pageArtist = null;
        $pageAlbum = null;

        if ($inspected === null && $probe) {
            try {
                $about = \App\Services\Agent\WebReader::about($url, false);
                $audioUrl = $about['url'] ?: $url;
                $from = null;
                if (\App\Services\Agent\WebPage::isText($about['type'])) {
                    $page = \App\Services\Agent\WebReader::page($audioUrl, false);
                    $songs = \App\Services\Agent\SongFinder::onPage($page, 0, true, false);
                    if (!$songs) abort(422, 'در این صفحه فایل صوتی مستقیمی پیدا نشد');
                    $audioUrl = $songs[0]['files'][0];
                    $from = $page->url;
                    $music = $page->structuredMusic();
                    $credits = $page->musicCredits();
                    $parsed = \App\Services\Agent\SongNames::fromTitle((string)($page->title() ?? ''), array_filter([$music['artist'], $credits['artist']]));
                    $pageTitle = $parsed['title'] ?? $credits['title'] ?? $music['title'] ?? $page->title();
                    $pageArtist = $parsed['artist'] ?? $credits['artist'] ?? $music['artist'];
                    $pageAlbum = $credits['album'] ?? $music['album'];
                    $pageLyrics = $page->lyrics();
                    if ($pageCoverUrl === '' && $page->picture() !== null) $pageCoverUrl = (string)$page->picture();
                }
                $inspected = \App\Services\Agent\WebReader::inspectAudio($audioUrl, MusicUploads::MAX_BYTES, false, $from);
            } catch (\App\Services\Agent\WebTrouble $e) {
                abort(422, $e->getMessage());
            }
        }

        if ($inspected !== null) {
            $finalUrl = (string)$inspected['url'];
            $hash = (string)$inspected['hash'];
            $size = (int)$inspected['size'];
            $tags = (array)$inspected['tags'];
            $format = in_array($tags['format'] ?? '', [AudioTags::MP3, AudioTags::M4A], true) ? $tags['format'] : AudioTags::MP3;
            $duration = (int)($tags['duration'] ?? 0);
            $bitrate = (int)($tags['bitrate'] ?? 0);
            $named = AudioTags::fromName((string)($inspected['name'] ?? basename((string)parse_url($finalUrl, PHP_URL_PATH))));
            $embeddedPic = $tags['picture'] ?? null;
        } else {
            $finalUrl = $url;
            $hash = hash('sha256', 'stream:' . $finalUrl);
            $pathExt = strtolower(pathinfo((string)parse_url($finalUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
            $reqFmt = strtolower(trim((string)($input['format'] ?? '')));
            $format = in_array($reqFmt, [AudioTags::MP3, AudioTags::M4A], true)
                ? $reqFmt
                : ($pathExt === AudioTags::M4A ? AudioTags::M4A : AudioTags::MP3);
            // size=0 tells DrMobile Android ExoPlayer not to fail on Content-Length mismatch.
            $size = 0;
            $duration = is_numeric($input['duration'] ?? null) ? max(0, (int)$input['duration']) : 0;
            $bitrate = is_numeric($input['bitrate'] ?? null) ? min(1000, max(0, (int)$input['bitrate'])) : 0;
            $named = AudioTags::fromName(rawurldecode(basename((string)parse_url($finalUrl, PHP_URL_PATH))));
            $tags = ['title' => null, 'artist' => null, 'album' => null, 'lyrics' => null, 'picture' => null];
            $embeddedPic = null;
        }

        $sectionIds = is_array($input['sections'] ?? null) ? $input['sections'] : [];
        $show = array_key_exists('show', $input) ? filter_var($input['show'], FILTER_VALIDATE_BOOLEAN) : true;

        $existing = MusicTrack::where('hash', $hash)->first();
        if ($existing) {
            if (!is_file(MusicFiles::root() . '/' . MusicFiles::songName($existing->hash, $existing->format))) {
                MusicFiles::keepStream($existing->hash, $finalUrl);
            }
            if ($sectionIds) {
                $now = DB::table('v2_music_section_track')->where('track_id', $existing->id)->pluck('section_id')->all();
                self::putInSections($existing->id, array_merge($now, $sectionIds));
                self::changed();
            }
            return $existing;
        }

        $givenTitle = trim((string)($input['title'] ?? ''));
        $givenArtist = trim((string)($input['artist'] ?? ''));
        $givenAlbum = trim((string)($input['album'] ?? ''));
        $givenLyrics = trim(str_replace("\r\n", "\n", (string)($input['lyrics'] ?? '')));

        $title = $givenTitle !== '' ? $givenTitle : ($tags['title'] ?? $pageTitle ?? $named['title'] ?? '');
        if ($title === '' && !$probe) abort(422, 'نام آهنگ را وارد کنید');
        $artist = $givenArtist !== '' ? $givenArtist : ($tags['artist'] ?? $pageArtist ?? $named['artist']);
        $album = $givenAlbum !== '' ? $givenAlbum : ($tags['album'] ?? $pageAlbum);
        $lyrics = $givenLyrics !== '' ? $givenLyrics : ($tags['lyrics'] ?? $pageLyrics);

        $picture = null;
        $coverBytes = isset($input['picture_bytes']) && is_string($input['picture_bytes'])
            ? $input['picture_bytes']
            : MusicFiles::decode($input['cover'] ?? null);
        if ($coverBytes !== null) {
            $picture = MusicFiles::keepPicture($coverBytes, false);
        } elseif ($pageCoverUrl !== '' && preg_match('#^https?://#i', $pageCoverUrl)) {
            $tmpPic = rtrim(sys_get_temp_dir(), '/') . '/irboard-cov-' . bin2hex(random_bytes(6));
            try {
                \App\Services\Agent\WebReader::file($pageCoverUrl, $tmpPic, 8 * 1048576, false, null, 25);
                $picture = MusicFiles::keepPicture((string)@file_get_contents($tmpPic), false);
            } catch (\App\Services\Agent\WebTrouble $e) {
                // Optional cover; song still saves cleanly.
            } finally {
                \App\Services\Agent\WebReader::forget($tmpPic);
            }
        }
        if ($picture === null && empty($input['drop_picture']) && $embeddedPic !== null) {
            $picture = MusicFiles::keepPicture($embeddedPic, false);
        }

        MusicFiles::keepStream($hash, $finalUrl);
        $track = new MusicTrack([
            'title' => mb_substr($title !== '' ? $title : 'آهنگ بی‌نام', 0, 160),
            'artist' => $artist !== null && trim((string)$artist) !== '' ? mb_substr(trim((string)$artist), 0, 160) : null,
            'album' => $album !== null && trim((string)$album) !== '' ? mb_substr(trim((string)$album), 0, 160) : null,
            'hash' => $hash,
            'format' => $format,
            'size' => $size,
            'duration' => $duration,
            'bitrate' => $bitrate,
            'cover' => $picture['name'] ?? null,
            'color' => $picture['color'] ?? null,
            'lyrics' => $lyrics !== null && trim((string)$lyrics) !== '' ? mb_substr(trim((string)$lyrics), 0, 60000) : null,
            'show' => $show,
        ]);
        DB::transaction(function () use ($track, $sectionIds) {
            $track->save();
            self::putInSections($track->id, $sectionIds);
        });
        self::changed();
        return $track;
    }

    public static function saveTrack(array $input): MusicTrack
    {
        $track = MusicTrack::find((int)($input['id'] ?? 0));
        if (!$track) abort(404, 'این آهنگ یافت نشد');
        if (array_key_exists('title', $input)) {
            $title = trim((string)$input['title']);
            if ($title === '') abort(422, 'نام آهنگ را وارد کنید');
            $track->title = mb_substr($title, 0, 160);
        }
        foreach (['artist', 'album'] as $key) {
            if (array_key_exists($key, $input)) $track->$key = mb_substr(trim((string)$input[$key]), 0, 160) ?: null;
        }
        if (array_key_exists('lyrics', $input)) $track->lyrics = mb_substr(trim(str_replace("\r\n", "\n", (string)$input['lyrics'])), 0, 60000) ?: null;
        if (array_key_exists('show', $input)) $track->show = filter_var($input['show'], FILTER_VALIDATE_BOOLEAN);
        if (array_key_exists('stream_url', $input)) {
            $streamUrl = trim((string)$input['stream_url']);
            if ($streamUrl !== '') {
                try {
                    $streamUrl = \App\Services\Agent\WebReader::validatePublicSyntax($streamUrl);
                } catch (\App\Services\Agent\WebTrouble $e) {
                    abort(422, $e->getMessage());
                }
                MusicFiles::keepStream($track->hash, $streamUrl);
            } elseif (MusicFiles::streamUrl($track->hash) !== null && is_file(MusicFiles::root() . '/' . MusicFiles::songName($track->hash, $track->format))) {
                MusicFiles::dropStream($track->hash);
            }
        }
        $old = $track->cover;
        self::picture($track, 'cover', $input['cover'] ?? null, filter_var($input['remove_cover'] ?? false, FILTER_VALIDATE_BOOLEAN));
        DB::transaction(function () use ($track, $input) {
            $track->save();
            if (is_array($input['sections'] ?? null)) self::putInSections($track->id, $input['sections']);
        });
        self::forget($old, $track->cover);
        self::changed();
        return $track;
    }

    /** Songs that waited for an admin's word become visible, as new ones. */
    public static function publish(array $ids): int
    {
        $ids = MusicTrack::whereIn('id', self::ids($ids))->where('show', 0)->orderBy('id')->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $some) MusicTrack::whereIn('id', $some)->update(['show' => 1, 'created_at' => time()]);
        if ($ids) self::changed();
        return count($ids);
    }

    /** What an admin did to several songs at once; returns how many there were. */
    public static function changeTracks(array $ids, array $input): int
    {
        $ids = MusicTrack::whereIn('id', self::ids($ids))->pluck('id')->all();
        DB::transaction(function () use ($ids, $input) {
            if (array_key_exists('show', $input)) {
                foreach (array_chunk($ids, 500) as $some) MusicTrack::whereIn('id', $some)->update(['show' => filter_var($input['show'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0]);
            }
            foreach (['add_section' => true, 'remove_section' => false] as $key => $in) {
                $sectionId = (int)($input[$key] ?? 0);
                if (!$sectionId) continue;
                if (!MusicSection::where('id', $sectionId)->exists()) abort(404, 'این بخش یافت نشد');
                foreach ($ids as $id) {
                    if (!$in) {
                        DB::table('v2_music_section_track')->where('section_id', $sectionId)->where('track_id', $id)->delete();
                        continue;
                    }
                    $now = DB::table('v2_music_section_track')->where('track_id', $id)->pluck('section_id')->all();
                    self::putInSections((int)$id, array_merge($now, [$sectionId]));
                }
            }
        });
        if ($ids) self::changed();
        return count($ids);
    }

    public static function dropTracks(array $ids): int
    {
        $tracks = MusicTrack::whereIn('id', self::ids($ids))->get();
        foreach ($tracks as $track) {
            DB::transaction(function () use ($track) {
                foreach (['section_track', 'like', 'day', 'download'] as $table) DB::table('v2_music_' . $table)->where('track_id', $track->id)->delete();
                $track->delete();
            });
            MusicFiles::delete(MusicFiles::songName($track->hash, $track->format));
            self::forget($track->cover);
        }
        if (count($tracks)) self::changed();
        return count($tracks);
    }

    // ── What the admin sees ────────────────────────────────────────────────

    public static function forAdmin(): array
    {
        $inside = [];
        $sections = [];
        foreach (DB::table('v2_music_section_track')->orderBy('sort')->orderBy('track_id')->get(['section_id', 'track_id']) as $link) {
            $inside[$link->section_id][] = (int)$link->track_id;
            $sections[$link->track_id][] = (int)$link->section_id;
        }
        $settings = self::settings();
        return [
            'settings' => [
                'enabled' => $settings['enabled'],
                'daily_limit' => $settings['daily_limit'],
                'active_only' => $settings['active_only'],
                'hosts' => $settings['hosts'],
            ],
            'icons' => self::ICONS,
            'sections' => MusicSection::orderBy('sort')->orderBy('id')->get()->map(fn ($section) => [
                'id' => (int)$section->id,
                'name' => $section->name,
                'icon' => $section->icon,
                'image' => $section->image,
                'color' => $section->color,
                'show' => $section->show,
                'tracks' => $inside[$section->id] ?? [],
            ])->all(),
            'tracks' => MusicTrack::orderByDesc('created_at')->orderByDesc('id')->get()->map(fn ($track) => self::trackForAdmin($track, $sections[$track->id] ?? []))->all(),
            'storage' => [
                'used' => MusicFiles::used(),
                'room' => MusicFiles::room(),
                'max_file' => MusicUploads::MAX_BYTES,
                'piece' => MusicUploads::PIECE_BYTES,
            ],
        ];
    }

    public static function trackForAdmin(MusicTrack $track, ?array $sections = null): array
    {
        $streamUrl = MusicFiles::streamUrl($track->hash);
        return [
            'id' => (int)$track->id,
            'title' => $track->title,
            'artist' => $track->artist,
            'album' => $track->album,
            'file' => MusicFiles::songName($track->hash, $track->format),
            'stream_url' => $streamUrl,
            'external' => $streamUrl !== null,
            'size' => $track->size,
            'duration' => $track->duration,
            'bitrate' => $track->bitrate,
            'cover' => $track->cover,
            'color' => $track->color,
            'lyrics' => $track->lyrics,
            'show' => (bool)$track->show,
            'plays' => (int)$track->plays,
            'downloads' => (int)$track->downloads,
            'added' => (int)$track->created_at,
            'sections' => $sections ?? DB::table('v2_music_section_track')->where('track_id', $track->id)->pluck('section_id')->map(fn ($id) => (int)$id)->all(),
        ];
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /** @return int[] distinct positive ids, in the order given */
    public static function ids($ids): array
    {
        if (!is_array($ids)) return [];
        return array_values(array_unique(array_filter(array_map(fn ($id) => is_scalar($id) ? (int)$id : 0, $ids), fn ($id) => $id > 0)));
    }

    private static function picture($row, string $field, $data, bool $remove): void
    {
        $bytes = MusicFiles::decode($data);
        if ($bytes !== null) {
            $picture = MusicFiles::keepPicture($bytes);
            $row->$field = $picture['name'];
            $row->color = $picture['color'];
        } elseif ($remove) {
            $row->$field = null;
            $row->color = null;
        }
    }

    /** Deletes the picture [name] unless something still shows it; songs of one album share theirs. */
    private static function forget(?string $name, ?string $now = null): void
    {
        if ($name === null || $name === $now) return;
        if (MusicTrack::where('cover', $name)->exists() || MusicSection::where('image', $name)->exists()) return;
        MusicFiles::delete($name);
    }
}
