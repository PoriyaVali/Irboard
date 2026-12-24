<?php

namespace App\Services\Agent;

/**
 * Finds songs behind an address an admin gives, whatever it is: a song file,
 * the page of one song or album, a folder listing, a feed, or the page of a
 * singer, a category or a whole site.
 *
 * How a site is read is worked out once, by trying, and remembered in the
 * source's state: its feed, or the shape its song pages' addresses share. When
 * that stops giving songs it is worked out again.
 */
final class SongFinder
{
    public const ENDINGS = ['mp3', 'm4a'];

    /** Songs taken from one page. */
    private const MOST = 80;

    /** Pages opened to learn which links lead to songs. */
    private const PROBES = 4;

    /** Parts of addresses that lead to anything but a song. */
    private const ELSEWHERE = '#/(?:tag|tags|category|categories|cat|author|page|login|register|signup|wp-login\.php|wp-admin|wp-content|wp-json|contact|contact-us|about|about-us|privacy|dmca|rules|terms|feed|comments?|cart|account|ads|advertis\w*|search|archive|archives)(?:/|$|\?)#i';

    /**
     * What the address offers now, newest first.
     *
     * @return array{songs: array<int, array{url: string, name: string, sound: ?string, words: string[], picture: ?string}>, state: array}
     */
    public static function look(string $address, array $state): array
    {
        if (($state['mode'] ?? '') === 'feed' && !empty($state['feed'])) {
            try {
                $songs = self::fromFeed(WebReader::page($state['feed']));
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
        if ($page->isFeed()) return ['songs' => self::fromFeed($page), 'state' => ['mode' => 'feed', 'feed' => $page->url]];

        $here = self::onPage($page);
        $feed = self::feedOf($page);
        if ($feed && count($feed['songs']) >= max(2, count($here))) return ['songs' => $feed['songs'], 'state' => ['mode' => 'feed', 'feed' => $feed['url'], 'title' => $page->title()]];
        if ($here) {
            $alone = count($here) === 1;
            return ['songs' => array_map(fn ($s) => self::song($s['url'], $alone ? (string)$page->title() : $s['name'], $s['url'], $page->words(), $page->picture(), $page->url), $here),
                'state' => ['mode' => 'files', 'title' => $page->title()]];
        }
        $links = self::songLinks($page, $state['shape'] ?? null);
        if ($links) return ['songs' => $links['songs'], 'state' => ['mode' => 'links', 'shape' => $links['shape'], 'title' => $page->title()]];
        if ($feed && $feed['songs']) return ['songs' => $feed['songs'], 'state' => ['mode' => 'feed', 'feed' => $feed['url'], 'title' => $page->title()]];
        throw new WebTrouble('در این صفحه آهنگی پیدا نشد');
    }

    /**
     * The page before the ones read so far, for a source that should give its
     * older songs too; no songs means there is none.
     */
    public static function older(string $address, array $state, int $number): array
    {
        $mode = $state['mode'] ?? '';
        if ($mode === 'feed') {
            $feed = (string)$state['feed'];
            return self::fromFeed(WebReader::page($feed . (strpos($feed, '?') === false ? '?' : '&') . "paged=$number"));
        }
        if ($mode !== 'links' && $mode !== 'files') return [];
        $page = WebReader::page(preg_replace('#/+$#', '', explode('?', $address)[0]) . "/page/$number/");
        if ($mode === 'files') return array_map(fn ($s) => self::song($s['url'], $s['name'], $s['url'], $page->words(), $page->picture(), $page->url), self::onPage($page));
        return self::songLinks($page, $state['shape'])['songs'] ?? [];
    }

    private static function song(string $url, string $name, ?string $sound = null, array $words = [], ?string $picture = null, ?string $from = null): array
    {
        return ['url' => $url, 'name' => mb_substr($name, 0, 250), 'sound' => $sound, 'words' => $words, 'picture' => $picture, 'from' => $from];
    }

    public static function isSound(string $type, string $name): bool
    {
        return strncmp($type, 'audio/', 6) === 0 || preg_match('/\.(?:' . implode('|', self::ENDINGS) . ')$/i', $name);
    }

    // ── Songs on a page ────────────────────────────────────────────────────

    /**
     * The songs whose files the page offers, each once, with all its files in
     * the order they should be tried.
     *
     * @return array<int, array{url: string, name: string, files: string[]}>
     */
    public static function onPage(WebPage $page, int $quality = 128): array
    {
        $groups = [];
        foreach ($page->files(self::ENDINGS) as $file) {
            $path = rawurldecode((string)parse_url($file['url'], PHP_URL_PATH));
            $sample = (bool)preg_match('/(?:^|[^a-z])(?:demo|preview|sample|teaser|intro|ringtone)(?:[^a-z]|$)|پیش ?نمایش|دمو|تیزر|زنگ/iu', $path . ' ' . $file['text']);
            $rate = preg_match('/(?<!\d)(320|256|192|160|128|96|64)(?!\d)/', basename($path), $m) || preg_match('/(?<!\d)(320|256|192|160|128|96|64)(?!\d)/', $file['text'] . ' ' . $path, $m) ? (int)$m[1] : 0;
            $groups[self::alike($path)][] = ['url' => $file['url'], 'rate' => $rate, 'sample' => $sample, 'path' => $path];
        }
        $songs = [];
        foreach ($groups as $files) {
            usort($files, fn ($a, $b) => [$a['sample'], self::distance($a['rate'], $quality)] <=> [$b['sample'], self::distance($b['rate'], $quality)]);
            // A page whose only file is a sample does not offer the song.
            if ($files[0]['sample'] && count($groups) > 1) continue;
            $songs[] = ['url' => $files[0]['url'], 'name' => basename($files[0]['path']), 'files' => array_column($files, 'url')];
            if (count($songs) >= self::MOST) break;
        }
        return $songs;
    }

    /** What the files of one song share when their quality is left out. */
    private static function alike(string $path): string
    {
        $bare = function (string $s) {
            $s = preg_replace('/(?<!\d)(?:320|256|192|160|128|96|64)(?!\d)\s*(?:kbps|kb|k)?/i', '', $s);
            return SongNames::plain(preg_replace('/\.(?:mp3|m4a)$/i', '', $s));
        };
        $name = $bare(basename($path));
        return $name !== '' ? $name : $bare(dirname($path)) . '/';
    }

    private static function distance(int $rate, int $wanted): int
    {
        if ($rate === 0) return 100;
        // Rather better than asked for than worse.
        return $rate >= $wanted ? intdiv($rate - $wanted, 4) : $wanted - $rate + 20;
    }

    // ── Feeds ──────────────────────────────────────────────────────────────

    private static function fromFeed(WebPage $feed): array
    {
        $songs = [];
        foreach ($feed->entries() as $entry) {
            $sound = null;
            foreach ($entry['files'] as $file) if (self::isSound($file['type'], (string)parse_url($file['url'], PHP_URL_PATH))) $sound = $sound ?? $file['url'];
            $inside = $sound !== null || $entry['body'] === '' ? [] : self::onPage(new WebPage($entry['url'] ?: $feed->url, 'text/html', $entry['body']));
            // Several songs in one entry: its page tells them apart.
            if (count($inside) === 1) $sound = $inside[0]['url'];
            if ($entry['url'] === '' && $sound === null) continue;
            $songs[] = self::song($entry['url'] ?: $sound, $entry['title'], $sound, $entry['words'], $entry['picture'], $entry['url'] ?: null);
            if (count($songs) >= self::MOST) break;
        }
        return $songs;
    }

    /** The feed that lists what this very page lists, not the whole site's. */
    private static function feedOf(WebPage $page): ?array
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
                $songs = $feed->isFeed() ? self::fromFeed($feed) : [];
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
     * have addresses of one shape, so one page of each likely shape is opened
     * and the shape that led to a song is it.
     *
     * @return array{songs: array, shape: string}|null
     */
    private static function songLinks(WebPage $page, ?string $shape): ?array
    {
        $site = WebReader::site($page->url);
        $groups = [];
        foreach ($page->links() as $link) {
            if (WebReader::site($link['url']) !== $site || $link['url'] === $page->url || preg_match(self::ELSEWHERE, $link['url'])) continue;
            if (preg_match('/\b(?:tag|category|nofollow author|prev|next)\b/', $link['rel'])) continue;
            $groups[self::shape($link['url'])][] = $link;
        }
        $groups = self::merged($groups);
        $songs = fn (array $links) => array_slice(array_map(fn ($l) => self::song($l['url'], $l['text']), array_values(array_filter($links, fn ($l) => $l['text'] !== '' || $l['picture']))), 0, self::MOST);
        if ($shape !== null && isset($groups[$shape])) return ['songs' => $songs($groups[$shape]), 'shape' => $shape];

        $likely = [];
        foreach ($groups as $key => $links) {
            $body = array_filter($links, fn ($l) => !$l['frame']);
            $links = $body ?: $links;
            $telling = count(array_filter($links, fn ($l) => $l['picture'] || count(SongNames::words($l['text'], false)) >= 2));
            if ($telling) $likely[$key] = $telling * ($body ? 3 : 1) * (preg_match('/آهنگ|موزیک|song|music|mp3|track/iu', implode(' ', array_column($links, 'text')) . $key) ? 2 : 1);
        }
        arsort($likely);
        foreach (array_slice(array_keys($likely), 0, self::PROBES) as $key) {
            $first = array_values(array_filter($groups[$key], fn ($l) => !$l['frame'])) ?: $groups[$key];
            try {
                $inside = WebReader::page($first[0]['url']);
                if (WebPage::isText($inside->type) ? self::onPage($inside) : self::isSound($inside->type, $inside->name)) return ['songs' => $songs($groups[$key]), 'shape' => $key];
            } catch (WebTrouble $e) {
                continue;
            }
        }
        return null;
    }

    /** An address with the parts that differ from page to page left out. */
    public static function shape(string $url): string
    {
        $parts = array_map(function ($part) {
            if (ctype_digit($part)) return '{n}';
            $ending = preg_match('/\.(?:html?|php|aspx?)$/i', $part, $m) ? $m[0] : '';
            $part = substr($part, 0, strlen($part) - strlen($ending));
            return (preg_match('/[-%_\d]|[^\x00-\x7F]/', $part) || strlen($part) > 15 ? '{s}' : $part) . $ending;
        }, array_values(array_filter(explode('/', (string)parse_url($url, PHP_URL_PATH)), fn ($p) => $p !== '')));
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        return '/' . implode('/', $parts) . ($query ? '?' . implode('&', array_keys($query)) : '');
    }

    /** One-word names ("/song/entekhab") have a shape of their own until several stand side by side. */
    private static function merged(array $groups): array
    {
        $beside = [];
        foreach ($groups as $shape => $links) {
            if (count($links) === 1 && preg_match('#^(.*/)[^/{}?]+$#', $shape, $m)) $beside[$m[1]][] = $shape;
        }
        foreach ($beside as $before => $shapes) {
            if (count($shapes) < 3) continue;
            foreach ($shapes as $shape) {
                $groups[$before . '{s}'] = array_merge($groups[$before . '{s}'] ?? [], $groups[$shape]);
                unset($groups[$shape]);
            }
        }
        return $groups;
    }

    // ── Searching a site ───────────────────────────────────────────────────

    /**
     * Pages of the site at [address] that may be the song called [wanted],
     * the likeliest first.
     *
     * @return array<int, array{url: string, name: string, score: float}>
     */
    public static function search(string $address, string $wanted, array &$state): array
    {
        $parts = parse_url($address);
        $root = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $query = rawurlencode(implode(' ', SongNames::words($wanted)) ?: $wanted);
        $ways = [
            // WordPress, which most song sites are, answers a search as a feed.
            'feed' => fn () => array_map(fn ($e) => [$e['url'], $e['title']], WebReader::page("$root/?s=$query&feed=rss2")->entries()),
            'json' => function () use ($root, $query) {
                $found = json_decode(WebReader::page("$root/wp-json/wp/v2/search?per_page=20&subtype=post&search=$query")->body, true);
                return array_map(fn ($e) => [(string)($e['url'] ?? ''), (string)($e['title'] ?? '')], array_filter(is_array($found) ? $found : [], 'is_array'));
            },
            'form' => function () use ($root, $query, &$state) {
                $form = $state['form'] ?? WebReader::page("$root/")->searchForm();
                if (!$form) return [];
                $state['form'] = $form;
                [$url, $field, $others] = $form;
                $all = http_build_query($others, '', '&', PHP_QUERY_RFC3986);
                $page = WebReader::page(explode('?', $url)[0] . "?$field=$query" . ($all === '' ? '' : "&$all"));
                return array_map(fn ($l) => [$l['url'], $l['text']], array_filter($page->links(), fn ($l) => !$l['frame'] && WebReader::site($l['url']) === WebReader::site($root)));
            },
        ];
        $last = null;
        foreach (array_unique(array_merge(isset($state['search']) ? [$state['search']] : [], array_keys($ways))) as $way) {
            if (!isset($ways[$way])) continue;
            try {
                $found = $ways[$way]();
            } catch (WebTrouble $e) {
                $last = $e;
                continue;
            }
            if (!$found) continue;
            $state['search'] = $way;
            $good = [];
            foreach ($found as [$url, $title]) {
                if ($url === '' || preg_match(self::ELSEWHERE, $url)) continue;
                $title = WebPage::line($title);
                $score = SongNames::answers($wanted, $title . ' ' . strtr(rawurldecode((string)parse_url($url, PHP_URL_PATH)), '-_/', '   '));
                if ($score >= 0.6 && !isset($good[$url])) $good[$url] = ['url' => $url, 'name' => $title, 'score' => $score];
            }
            usort($good, fn ($a, $b) => $b['score'] <=> $a['score']);
            if ($good) return array_slice($good, 0, 5);
        }
        if ($last && $last->passing) throw $last;
        return [];
    }
}
