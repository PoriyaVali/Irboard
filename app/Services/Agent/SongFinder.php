<?php

namespace App\Services\Agent;

/**
 * Finds songs behind an address an admin gives, whatever it is: a song file,
 * the page of one song or album, a folder listing, a feed, a playlist (M3U/PLS),
 * Bandcamp, Internet Archive, or the page of a singer, a category or a whole site.
 *
 * How a site is read is worked out once, by trying, and remembered in the
 * source's state: its feed, REST API, or the shape its song pages' addresses share.
 * When that stops giving songs it is worked out again.
 */
final class SongFinder
{
    public const ENDINGS = ['mp3', 'm4a'];

    /** Songs taken from one page. */
    private const MOST = 80;

    /** Pages opened to learn which links lead to songs. */
    private const PROBES = 5;

    /** Indirect audio buttons tried on one song page. */
    private const BUTTONS = 6;

    /**
     * What the address offers now, newest first.
     *
     * @return array{songs: array<int, array{url: string, name: string, sound: ?string, words: string[], picture: ?string}>, state: array}
     */
    public static function look(string $address, array $state, int $quality = 128, int $maxAgeDays = 0, bool $skipRemix = false): array
    {
        if (preg_match('~^https?://(?:www\.)?archive\.org/(?:details|metadata)/([A-Za-z0-9._-]+)~i', $address, $m)) {
            return self::archive($m[1], $quality);
        }
        if (($state['mode'] ?? '') === 'feed' && !empty($state['feed'])) {
            try {
                $songs = self::fromFeed(WebReader::page($state['feed']), $quality, $maxAgeDays);
                if ($songs) return ['songs' => $songs, 'state' => $state];
            } catch (WebTrouble $e) {
                if ($e->passing) throw $e;
            }
        }
        if (($state['mode'] ?? '') === 'sitemap' && !empty($state['sitemap'])) {
            try {
                $songs = self::fromSitemap(WebReader::page($state['sitemap']), $maxAgeDays);
                if ($songs) return ['songs' => $songs, 'state' => $state];
            } catch (WebTrouble $e) {
                if ($e->passing) throw $e;
            }
        }
        if (($state['mode'] ?? '') === 'wp_api' && !empty($state['api'])) {
            try {
                $songs = self::fromWpApi(WebReader::page($state['api']), $quality, $maxAgeDays);
                if ($songs) return ['songs' => $songs, 'state' => $state];
            } catch (WebTrouble $e) {
                if ($e->passing) throw $e;
            }
        }
        $page = WebReader::page($address);
        if (!WebPage::isText($page->type)) {
            if (!self::isSound($page->type, $page->name)) throw new WebTrouble('این نشانی نه صفحه است و نه آهنگ');
            return ['songs' => [self::song($page->url, $page->name, $page->url)], 'state' => ['mode' => 'file']];
        }
        if ($page->isFeed()) return ['songs' => self::fromFeed($page, $quality, $maxAgeDays), 'state' => ['mode' => 'feed', 'feed' => $page->url]];
        if ($page->isSitemap()) {
            $songs = self::fromSitemap($page, $maxAgeDays);
            if ($songs) return ['songs' => $songs, 'state' => ['mode' => 'sitemap', 'sitemap' => $page->url]];
        }
        if ($page->isPlaylist()) {
            $songs = self::fromPlaylist($page);
            if ($songs) return ['songs' => $songs, 'state' => ['mode' => 'playlist', 'title' => $page->name ?: basename((string)parse_url($page->url, PHP_URL_PATH))]];
        }

        $bandcamp = $page->bandcampTracks();
        if ($bandcamp) {
            return [
                'songs' => array_map(fn ($t) => self::song($t['url'], $t['name'], $t['url'], $page->words(), $bandcamp['picture'], $page->url), array_slice($bandcamp['tracks'], 0, self::MOST)),
                'state' => ['mode' => 'files', 'title' => $page->title() ?? $bandcamp['album']],
            ];
        }

        $player = $page->playerTracks();
        if (count($player) >= 2) {
            return [
                'songs' => array_map(fn ($t) => self::song($t['url'], $t['name'], $t['url'], $page->words(), $t['picture'] ?? $page->picture(), $page->url), array_slice($player, 0, self::MOST)),
                'state' => ['mode' => 'files', 'title' => $page->title()],
            ];
        }

        [$here, $onlyFrame] = self::onPageDetailed($page, $quality, false);
        $feed = self::feedOf($page, $quality, $maxAgeDays);
        if ($feed && count($feed['songs']) >= max(2, $onlyFrame ? 0 : count($here))) {
            return ['songs' => $feed['songs'], 'state' => ['mode' => 'feed', 'feed' => $feed['url'], 'title' => $page->title()]];
        }
        if ($here && !$onlyFrame) {
            return [
                'songs' => self::fromPageFiles($page, $here, $skipRemix),
                'state' => array_filter(['mode' => 'files', 'title' => $page->title(), 'next' => $page->nextPage(2)], fn ($v) => $v !== null),
            ];
        }
        $links = self::songLinks($page, $state['shape'] ?? null);
        if ($links) {
            return [
                'songs' => $links['songs'],
                'state' => array_filter(['mode' => 'links', 'shape' => $links['shape'], 'title' => $page->title(), 'next' => $page->nextPage(2)], fn ($v) => $v !== null),
            ];
        }
        $ldTracks = $page->structuredMusic()['tracks'];
        if ($ldTracks) {
            return [
                'songs' => array_map(fn ($t) => self::song($t['url'], $t['name'], $t['sound'], $page->words(), $t['picture'], $page->url), array_slice($ldTracks, 0, self::MOST)),
                'state' => ['mode' => 'links', 'title' => $page->title()],
            ];
        }
        // Single song page whose download button hides the .mp3 URL behind a redirect or interstitial.
        $behind = self::behind($page, $quality, true);
        if ($behind) {
            return [
                'songs' => self::fromPageFiles($page, $behind, $skipRemix),
                'state' => ['mode' => 'files', 'title' => $page->title()],
            ];
        }
        if ($here) {
            return [
                'songs' => self::fromPageFiles($page, $here, $skipRemix),
                'state' => ['mode' => 'files', 'title' => $page->title()],
            ];
        }
        if ($feed && $feed['songs']) return ['songs' => $feed['songs'], 'state' => ['mode' => 'feed', 'feed' => $feed['url'], 'title' => $page->title()]];
        $wpApi = self::wpApiOf($page, $quality, $maxAgeDays);
        if ($wpApi) return ['songs' => $wpApi['songs'], 'state' => ['mode' => 'wp_api', 'api' => $wpApi['url'], 'title' => $page->title()]];
        throw new WebTrouble($page->musicRestriction() ?? 'در این صفحه آهنگی پیدا نشد');
    }

    /** Packs direct audio files on a song/album page together with ranked pictures, credits, JSON-LD, and lyrics. */
    private static function fromPageFiles(WebPage $page, array $list, bool $skipRemix = false): array
    {
        $originals = array_values(array_filter($list, fn ($s) => empty($s['remix'])));
        $singleWithBonusRemix = count($originals) === 1 && count($list) === 2;
        if ($singleWithBonusRemix && $skipRemix) {
            $list = $originals;
            $singleWithBonusRemix = false;
        }
        $alone = count($list) === 1;
        $title = (string)$page->title();
        $words = $page->words();
        $artists = $page->artists();
        $pictures = $page->pictures($title, true);
        $extra = array_filter([
            'pictures' => array_slice($pictures, 0, 5),
            'artists' => $artists,
        ]);
        $singleExtra = $extra;
        if ($alone || $singleWithBonusRemix) {
            $music = $page->structuredMusic();
            $credits = array_filter($page->musicCredits());
            foreach (['genre', 'mood'] as $ck) {
                if (!empty($credits[$ck])) $words = array_values(array_unique(array_merge($words, [$credits[$ck]])));
            }
            if (!empty($credits['artist'])) $singleExtra['artists'] = array_values(array_unique(array_merge($artists, [$credits['artist']])));
            if ($credits) $singleExtra['credits'] = $credits;
            if ($music['title'] !== null) $singleExtra['ld_title'] = $music['title'];
            if ($music['artist'] !== null) $singleExtra['ld_artist'] = $music['artist'];
            if ($music['album'] !== null) $singleExtra['ld_album'] = $music['album'];
            if (($lyrics = $page->lyrics()) !== null) $singleExtra['lyrics'] = $lyrics;
        }
        return array_map(function ($s) use ($alone, $singleWithBonusRemix, $title, $words, $pictures, $page, $extra, $singleExtra) {
            $isPrimary = $alone || ($singleWithBonusRemix && empty($s['remix']));
            $itemName = $isPrimary ? ($title !== '' ? $title : $s['name']) : $s['name'];
            $itemExtra = $isPrimary ? $singleExtra : $extra;
            if (!empty($s['files']) && count($s['files']) > 1) $itemExtra['files'] = $s['files'];
            return self::song($s['url'], $itemName, $s['url'], $words, $pictures[0] ?? null, $page->url, $itemExtra);
        }, $list);
    }

    /**
     * The page before the ones read so far, for a source that should give its
     * older songs too; no songs means there is none.
     */
    public static function older(string $address, array &$state, int $number, int $quality = 128, int $maxAgeDays = 0): array
    {
        $mode = $state['mode'] ?? '';
        if ($mode === 'feed') {
            $feed = (string)$state['feed'];
            return self::fromFeed(WebReader::page($feed . (strpos($feed, '?') === false ? '?' : '&') . "paged=$number"), $quality, $maxAgeDays);
        }
        if ($mode === 'wp_api' && !empty($state['api'])) {
            $api = (string)$state['api'];
            return self::fromWpApi(WebReader::page($api . (strpos($api, '?') === false ? '?' : '&') . "page=$number"), $quality, $maxAgeDays);
        }
        if ($mode !== 'links' && $mode !== 'files') return [];
        $candidates = [];
        if (!empty($state['next'])) $candidates[] = (string)$state['next'];
        $base = preg_replace('#/+$#', '', explode('?', $address)[0]);
        $candidates[] = "$base/page/$number/";
        $candidates[] = $address . (strpos($address, '?') === false ? '?' : '&') . "page=$number";
        $page = null;
        foreach (array_unique($candidates) as $candidate) {
            try {
                $page = WebReader::page($candidate, true, 30, $address);
                break;
            } catch (WebTrouble $e) {
                if ($e->passing) throw $e;
            }
        }
        if ($page === null) return [];
        $state['next'] = $page->nextPage($number + 1);
        if ($mode === 'files') return array_map(fn ($s) => self::song($s['url'], $s['name'], $s['url'], $page->words(), $page->picture(), $page->url), self::onPage($page, $quality));
        return self::songLinks($page, $state['shape'] ?? null)['songs'] ?? [];
    }

    private static function song(string $url, string $name, ?string $sound = null, array $words = [], ?string $picture = null, ?string $from = null, array $extra = []): array
    {
        return ['url' => $url, 'name' => mb_substr($name, 0, 250), 'sound' => $sound, 'words' => $words, 'picture' => $picture, 'from' => $from, 'extra' => $extra];
    }

    public static function isSound(string $type, string $name): bool
    {
        $type = strtolower(explode(';', $type)[0]);
        return (strncmp($type, 'audio/', 6) === 0 && !in_array($type, ['audio/mpegurl', 'audio/x-mpegurl', 'audio/x-scpls'], true))
            || (bool)preg_match('/\.(?:' . implode('|', self::ENDINGS) . ')$/i', $name);
    }

    // ── Songs on a page ────────────────────────────────────────────────────

    /**
     * The songs whose files the page offers, each once, with all its files in
     * the order they should be tried.
     *
     * @return array<int, array{url: string, name: string, files: string[], remix?: bool}>
     */
    public static function onPage(WebPage $page, int $quality = 128, bool $probe = false, bool $robots = true): array
    {
        $bandcamp = $page->bandcampTracks();
        if ($bandcamp) return array_slice($bandcamp['tracks'], 0, self::MOST);
        $player = $page->playerTracks();
        if (count($player) >= 2) return array_slice($player, 0, self::MOST);
        [$songs] = self::onPageDetailed($page, $quality, $probe, $robots);
        return $songs;
    }

    /**
     * @return array{0: array<int, array{url: string, name: string, files: string[], remix?: bool}>, 1: bool}
     */
    private static function onPageDetailed(WebPage $page, int $quality = 128, bool $probe = false, bool $robots = true): array
    {
        $all = $page->files(self::ENDINGS);
        $body = array_values(array_filter($all, fn ($f) => !$f['frame']));
        $onlyFrame = !$body && !empty($all);
        $chosen = $body ?: $all;
        $songs = self::groupFiles($chosen, $quality);
        if (!$songs && $probe) {
            $songs = self::behind($page, $quality, $robots);
            $onlyFrame = false;
        }
        return [$songs, $onlyFrame];
    }

    public static function isRemix(string $text): bool
    {
        return (bool)preg_match('/(?<![a-z])remix(?:ed)?(?![a-z])|ری[\x{200C} ]?میکس/iu', $text);
    }

    /** @return array<int, array{url: string, name: string, files: string[], remix: bool}> */
    private static function groupFiles(array $rawFiles, int $quality): array
    {
        $groups = [];
        foreach ($rawFiles as $file) {
            $path = rawurldecode((string)parse_url($file['url'], PHP_URL_PATH));
            $label = SongNames::digits($file['text'] . ' ' . $path);
            $sample = (bool)preg_match('/(?:^|[^a-z])(?:demo|preview|sample|teaser|intro|ringtone|snippet|clip|promo)(?:[^a-z]|$)|پیش[\x{200C} ]?نمایش|پخش\s*دمو|دمو|تیزر|تیکه|زنگ[\x{200C} ]?خور|رینگتون|پخش\s*ب[هه‌]?زودی/iu', $label);
            $remix = self::isRemix($label);
            $rate = preg_match('/(?<!\d)(320|256|192|160|128|96|64)(?!\d)/', SongNames::digits(basename($path)), $m)
                || preg_match('/(?<!\d)(320|256|192|160|128|96|64)(?!\d)/', $label, $m)
                ? (int)$m[1]
                : (preg_match('/(?<![a-z])(?:hq|high)(?![a-z])|کیفیت\s*(?:بالا|عالی|اصلی)/iu', $label) ? 320
                    : (preg_match('/(?<![a-z])(?:lq|low)(?![a-z])|کیفیت\s*(?:پایین|متوسط)/iu', $label) ? 128 : 0));
            $groups[self::alike($path)][] = ['url' => $file['url'], 'rate' => $rate, 'sample' => $sample, 'remix' => $remix, 'path' => $path, 'name' => $file['name'] ?? '', 'text' => $file['text'] ?? ''];
        }
        $songs = [];
        foreach ($groups as $files) {
            usort($files, fn ($a, $b) => [$a['sample'], self::distance($a['rate'], $quality)] <=> [$b['sample'], self::distance($b['rate'], $quality)]);
            // A page whose only file is a sample does not offer the song.
            if ($files[0]['sample'] && count($groups) > 1) continue;
            $rawText = trim((string)($files[0]['text'] ?? ''));
            $cleanText = trim(preg_replace('/\s*—\s*(?:دانلود|دریافت(?:\s+فایل)?|پخش(?:\s+آنلاین)?|کیفیت|حجم|download|mp3|320|128|64).*$/iu', '', SongNames::digits($rawText)) ?? $rawText);
            $usefulText = $cleanText !== '' && !preg_match('/^(?:(?:دانلود|پخش|دریافت|لینک|مستقیم|کیفیت|آهنگ|موزیک|ترانه|فایل|صوت|صوتی|نسخه|اصلی|این|با|و|از|به|ریمیکس|آنلاین|download|direct|link|play|listen|song|track|music|audio|file|quality|original|remix|mp3|m4a|kbps|\d+)(?:[\s\-–—|:()]+|$))+$/iu', $cleanText) && count(SongNames::words($cleanText)) >= 1;
            $base = basename($files[0]['path']);
            $preferLabel = $usefulText && (preg_match('/^\d{1,4}\.(?:mp3|m4a)$/i', $base) || (preg_match('/\p{Arabic}/u', $cleanText) && !preg_match('/\p{Arabic}/u', $base)));
            $name = $files[0]['name'] !== '' ? $files[0]['name'] : ($preferLabel ? $cleanText : $base);
            $songs[] = ['url' => $files[0]['url'], 'name' => $name, 'files' => array_column($files, 'url'), 'remix' => $files[0]['remix']];
            if (count($songs) >= self::MOST) break;
        }
        return $songs;
    }

    /** Probing indirect audio buttons (e.g. /dl/123?q=320) and 1-hop download interstitials on a song page. */
    private static function behind(WebPage $page, int $quality, bool $robots, bool $deeper = true): array
    {
        $candidates = [];
        $add = function (string $url, string $text) use (&$candidates, $page) {
            if ($url === $page->url || isset($candidates[$url])) return;
            $lower = SongNames::digits($text . ' ' . rawurldecode((string)parse_url($url, PHP_URL_PATH)) . ' ' . (string)parse_url($url, PHP_URL_QUERY));
            if (preg_match('/(?:video|ویدیو|کلیپ|mp4|mkv|zip|rar|apk|exe|lyrics|متن|پیش[\x{200C} ]?نمایش|دمو|تیزر)/iu', $lower)) return;
            if (!preg_match('/(?:دانلود|پخش|دریافت|کیفیت|320|128|mp3|m4a|audio|download|dl|play|stream|get|track|song)/iu', $lower)) return;
            $candidates[$url] = ['url' => $url, 'text' => $text];
        };
        if (($refresh = $page->metaRefresh()) !== null) $add($refresh, 'download');
        foreach ($page->structuredMusic()['files'] as $u) $add($u, 'audio');
        foreach ($page->actions() as $action) if (!$action['frame']) $add($action['url'], $action['text']);
        foreach ($page->links() as $link) {
            if ($link['frame']) continue;
            $add($link['url'], $link['text']);
        }
        $list = array_values($candidates);
        usort($list, fn ($a, $b) => preg_match('/320|128|mp3|m4a|کیفیت|audio/iu', SongNames::digits($b['text'] . $b['url'])) <=> preg_match('/320|128|mp3|m4a|کیفیت|audio/iu', SongNames::digits($a['text'] . $a['url'])));

        $found = [];
        $interstitials = [];
        foreach (array_slice($list, 0, self::BUTTONS) as $cand) {
            try {
                $about = WebReader::about($cand['url'], $robots, $page->url);
            } catch (WebTrouble $e) {
                continue;
            }
            if (WebPage::isText($about['type'])) {
                if ($deeper && SitePages::near($about['url'], $page->url)) $interstitials[$about['url']] = true;
                continue;
            }
            if (self::isSound($about['type'], $about['name'])) {
                $found[] = ['url' => $cand['url'], 'text' => $cand['text'], 'name' => $about['name'], 'frame' => false];
            }
        }
        if ($found) return self::groupFiles($found, $quality);
        if (!$deeper) return [];
        foreach (array_slice(array_keys($interstitials), 0, 2) as $url) {
            try {
                $inside = WebReader::page($url, $robots, 30, $page->url);
            } catch (WebTrouble $e) {
                continue;
            }
            $songs = self::onPage($inside, $quality, false, $robots) ?: self::behind($inside, $quality, $robots, false);
            if ($songs) return $songs;
        }
        return [];
    }

    /** What the files of one song share when their quality is left out. */
    private static function alike(string $path): string
    {
        $bare = function (string $s) {
            $s = SongNames::digits($s);
            $s = preg_replace('/[(\[][^)\]]*\.[a-z]{2,4}[)\]]|(?:www\.)?[a-z0-9-]+\.(?:com|ir|net|org|co|info|me|music|site|xyz|top)/i', ' ', $s);
            $s = preg_replace('/(?<!\d)(?:320|256|192|160|128|96|64)(?!\d)\s*(?:kbps|kb|k)?/i', '', $s);
            $s = preg_replace('/(?<![a-z])(?:hq|lq|high|low|medium|original)(?![a-z])/i', '', $s);
            return SongNames::plain(preg_replace('/\.(?:mp3|m4a)$/i', '', $s));
        };
        $name = $bare(basename($path));
        return $name !== '' ? $name : $bare(dirname($path)) . '/';
    }

    private static function distance(int $rate, int $wanted): int
    {
        if ($wanted === 0) return $rate > 0 ? -$rate : 0;
        if ($rate === 0) return 100;
        // Rather better than asked for than worse.
        return $rate >= $wanted ? intdiv($rate - $wanted, 4) : $wanted - $rate + 20;
    }

    // ── Playlists, Internet Archive, WP REST API, Feeds ────────────────────

    private static function fromPlaylist(WebPage $page): array
    {
        $songs = [];
        foreach ($page->playlistEntries() as $entry) {
            $songs[] = self::song($entry['url'], $entry['name'], $entry['url'], [], null, $page->url);
            if (count($songs) >= self::MOST) break;
        }
        return $songs;
    }

    /** Internet Archive item metadata API (archive.org/details/<id>). */
    public static function archive(string $identifier, int $quality = 128): array
    {
        $base = rtrim((string)config('agent.archive_api', 'https://archive.org'), '/');
        $data = json_decode(WebReader::page("$base/metadata/" . rawurlencode($identifier), false)->body, true);
        if (!is_array($data) || empty($data['files']) || !is_array($data['files'])) {
            throw new WebTrouble('در این صفحهٔ آرشیو آهنگی پیدا نشد');
        }
        $meta = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $creator = is_array($meta['creator'] ?? null) ? (string)($meta['creator'][0] ?? '') : (string)($meta['creator'] ?? '');
        $title = is_array($meta['title'] ?? null) ? (string)($meta['title'][0] ?? '') : (string)($meta['title'] ?? $identifier);
        $words = array_values(array_filter(array_map('strval', (array)($meta['subject'] ?? []))));
        $picture = null;
        $rawFiles = [];
        foreach ($data['files'] as $f) {
            if (!is_array($f) || empty($f['name'])) continue;
            $fname = (string)$f['name'];
            if ($picture === null && preg_match('/\.(?:jpg|jpeg|png)$/i', $fname) && stripos($fname, '_spectrogram') === false) {
                $picture = "$base/download/" . rawurlencode($identifier) . '/' . implode('/', array_map('rawurlencode', explode('/', $fname)));
            }
            if (!preg_match('/\.(?:mp3|m4a)$/i', $fname)) continue;
            $url = "$base/download/" . rawurlencode($identifier) . '/' . implode('/', array_map('rawurlencode', explode('/', $fname)));
            $tTitle = is_string($f['title'] ?? null) && trim($f['title']) !== '' ? WebPage::line($f['title']) : pathinfo($fname, PATHINFO_FILENAME);
            $tArtist = is_string($f['creator'] ?? null) && trim($f['creator']) !== '' ? WebPage::line($f['creator']) : $creator;
            $label = trim(($tArtist ? "$tArtist - " : '') . $tTitle, ' -');
            $rawFiles[] = ['url' => $url, 'text' => (string)($f['bitrate'] ?? ''), 'name' => $label, 'frame' => false];
        }
        $grouped = self::groupFiles($rawFiles, $quality);
        if (!$grouped) throw new WebTrouble('در این صفحهٔ آرشیو فایل MP3 یا M4A پیدا نشد');
        $from = "$base/details/" . rawurlencode($identifier);
        $songs = array_map(fn ($s) => self::song($s['url'], $s['name'], $s['url'], $words, $picture, $from), $grouped);
        return ['songs' => $songs, 'state' => ['mode' => 'archive', 'title' => $title]];
    }

    private static function fromSitemap(WebPage $sitemap, int $maxAgeDays = 0, bool $followIndex = true): array
    {
        $parsed = $sitemap->sitemapEntries(self::MOST * 2);
        $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
        $songs = [];
        foreach ($parsed['entries'] as $entry) {
            if ($cutoff > 0 && $entry['time'] > 0 && $entry['time'] < $cutoff) continue;
            if (preg_match('#/(?:tag|tags|category|author|page|contact|about|privacy|rules|faq|search)/#i', $entry['url'])) continue;
            $songs[] = self::song($entry['url'], $entry['title'] ?: basename((string)parse_url($entry['url'], PHP_URL_PATH)), null, [], $entry['picture'], $entry['url']);
            if (count($songs) >= self::MOST) break;
        }
        if (!$songs && $followIndex && $parsed['sitemaps']) {
            $child = null;
            foreach ($parsed['sitemaps'] as $sm) {
                if (preg_match('/post|music|song|track|audio|mp3/i', $sm)) {
                    $child = $sm;
                    break;
                }
            }
            $child = $child ?? $parsed['sitemaps'][0];
            try {
                return self::fromSitemap(WebReader::page($child), $maxAgeDays, false);
            } catch (WebTrouble $e) {
                return [];
            }
        }
        return $songs;
    }

    private static function wpApiOf(WebPage $page, int $quality = 128, int $maxAgeDays = 0): ?array
    {
        if (!preg_match('#/wp-(?:content|includes)/#', $page->body)) return null;
        $api = WebReader::root($page->url) . '/wp-json/wp/v2/posts?per_page=20';
        try {
            $res = WebReader::page($api);
            $songs = self::fromWpApi($res, $quality, $maxAgeDays);
            return $songs ? ['url' => $api, 'songs' => $songs] : null;
        } catch (WebTrouble $e) {
            return null;
        }
    }

    private static function fromWpApi(WebPage $page, int $quality = 128, int $maxAgeDays = 0): array
    {
        $posts = json_decode($page->body, true);
        if (!is_array($posts) || !array_is_list($posts)) return [];
        $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
        $songs = [];
        foreach ($posts as $post) {
            if (!is_array($post) || empty($post['link'])) continue;
            $time = !empty($post['date_gmt']) ? (int)strtotime((string)$post['date_gmt'] . ' UTC') : (!empty($post['date']) ? (int)strtotime((string)$post['date']) : 0);
            if ($cutoff > 0 && $time > 0 && $time < $cutoff) continue;
            $url = WebReader::join($page->url, (string)$post['link']);
            if ($url === null) continue;
            $title = WebPage::line((string)($post['title']['rendered'] ?? ''));
            $html = (string)($post['content']['rendered'] ?? '');
            $inside = $html !== '' ? self::onPage(new WebPage($url, 'text/html', $html), $quality) : [];
            $sound = count($inside) === 1 ? $inside[0]['url'] : null;
            $songs[] = self::song($url, $title, $sound, [], null, $url);
            if (count($songs) >= self::MOST) break;
        }
        return $songs;
    }

    private static function fromFeed(WebPage $feed, int $quality = 128, int $maxAgeDays = 0): array
    {
        $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
        $songs = [];
        foreach ($feed->entries() as $entry) {
            if ($cutoff > 0 && $entry['time'] > 0 && $entry['time'] < $cutoff) continue;
            $sound = null;
            foreach ($entry['files'] as $file) if (self::isSound($file['type'], (string)parse_url($file['url'], PHP_URL_PATH))) $sound = $sound ?? $file['url'];
            $inside = $sound !== null || $entry['body'] === '' ? [] : self::onPage(new WebPage($entry['url'] ?: $feed->url, 'text/html', $entry['body']), $quality);
            // Several songs in one entry: its page tells them apart.
            if (count($inside) === 1) $sound = $inside[0]['url'];
            if ($entry['url'] === '' && $sound === null) continue;
            $songs[] = self::song($entry['url'] ?: $sound, $entry['title'], $sound, $entry['words'], $entry['picture'], $entry['url'] ?: null);
            if (count($songs) >= self::MOST) break;
        }
        return $songs;
    }

    /** The feed that lists what this very page lists, not the whole site's. */
    private static function feedOf(WebPage $page, int $quality = 128, int $maxAgeDays = 0): ?array
    {
        $own = rtrim(preg_replace('#[?\#].*$#', '', $page->url), '/');
        $root = (parse_url($page->url, PHP_URL_PATH) ?: '/') === '/';
        $try = array_filter($page->feeds(), function ($feed) use ($own, $root) {
            return $root || strncmp(rawurldecode($feed), rawurldecode($own) . '/', strlen(rawurldecode($own)) + 1) === 0;
        });
        if (!$try && preg_match('#/wp-(?:content|includes)/#', $page->body)) $try = ["$own/feed/"];
        foreach (array_slice(array_values($try), 0, 2) as $url) {
            try {
                $feed = WebReader::page($url);
                $songs = $feed->isFeed() ? self::fromFeed($feed, $quality, $maxAgeDays) : [];
                if ($songs) return ['url' => $feed->url, 'songs' => $songs];
            } catch (WebTrouble $e) {
                continue;
            }
        }
        return null;
    }

    // ── Links to song pages ────────────────────────────────────────────────

    /**
     * Links of [page] that lead to pages with a song. Song pages of one site
     * have addresses of one shape (or semantic `@cards`), so one page of each
     * likely shape is opened and the shape that led to a song is it.
     *
     * @return array{songs: array, shape: string}|null
     */
    private static function songLinks(WebPage $page, ?string $shape): ?array
    {
        $groups = SitePages::groups($page);
        $clean = function (array $links): array {
            $body = array_values(array_filter($links, fn ($l) => !$l['frame'])) ?: $links;
            if (!AgentBrain::enabled()) return $body;
            $filtered = array_values(array_filter($body, fn ($l) => AgentBrain::scoreLink($l, Agent::MUSIC) > -20.0));
            return $filtered ?: $body;
        };
        $songs = fn (array $links) => array_slice(array_map(fn ($l) => self::song($l['url'], $l['text'], null, [], $l['image'] ?? null, $page->url), array_values(array_filter($clean($links), fn ($l) => $l['text'] !== '' || $l['picture']))), 0, self::MOST);
        if ($shape !== null && isset($groups[$shape])) return ['songs' => $songs($groups[$shape]), 'shape' => $shape];

        $budget = 8;
        foreach (array_slice(SitePages::likely($groups, '/آهنگ|موزیک|ترانه|مداحی|پادکست|song|music|mp3|track|album|audio/iu', Agent::MUSIC), 0, self::PROBES) as $key) {
            if ($budget <= 0) break;
            $body = $clean($groups[$key]);
            $picked = AgentBrain::rankLinks(array_values(array_filter($body, fn ($l) => $l['picture'])) ?: $body, Agent::MUSIC);
            $indices = array_values(array_unique([0, min(1, count($picked) - 1), intdiv(count($picked), 2)]));
            foreach (array_slice($indices, 0, 3) as $idx) {
                if ($budget <= 0) break;
                $budget--;
                try {
                    $inside = WebReader::page($picked[$idx]['url'], true, 30, $page->url);
                    if (WebPage::isText($inside->type) ? (bool)self::onPage($inside, 128, true) : self::isSound($inside->type, $inside->name)) {
                        return ['songs' => $songs($groups[$key]), 'shape' => $key];
                    }
                } catch (WebTrouble $e) {
                    continue;
                }
            }
        }
        return null;
    }
}
