<?php

namespace App\Services\Agent;

/**
 * Finding the way on a site nobody described: which links of a page lead to
 * pages of one kind, and what the site's own search knows. The finders of
 * songs and of apps both start here.
 */
final class SitePages
{
    /** Parts of addresses that lead to anything but the page of one song or app. */
    private const ELSEWHERE = '#/(?:tag|tags|category|categories|cat|author|authors|page|login|signin|register|signup|wp-login\.php|wp-admin|wp-content|wp-includes|wp-json|wp-cron\.php|contact|contact-us|about|about-us|privacy|privacy-policy|dmca|rules|terms|terms-of-service|faq|help|support|feed|comments?|cart|checkout|basket|wishlist|account|profile|users?|members?|forum|forums|ticket|ads|advertis\w*|search|archive|archives|sitemap[^/]*|cdn-cgi|rss|atom)(?:/|$|\?)#i';

    /** Pages of a search that are worth a look. */
    private const ANSWERS = 6;

    // ── Links of one kind ──────────────────────────────────────────────────

    /** An address with the parts that differ from page to page left out. */
    public static function shape(string $url): string
    {
        $parts = array_map(function ($part) {
            if (ctype_digit($part)) return '{n}';
            $ending = preg_match('/\.(?:html?|php|aspx?)$/i', $part, $m) ? $m[0] : '';
            $part = substr($part, 0, strlen($part) - strlen($ending));
            return (preg_match('/[-%_\d.]|[^\x00-\x7F]/', $part) || strlen($part) > 15 ? '{s}' : $part) . $ending;
        }, array_values(array_filter(explode('/', (string)parse_url($url, PHP_URL_PATH)), fn ($p) => $p !== '')));
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        return '/' . implode('/', $parts) . ($query ? '?' . implode('&', array_keys($query)) : '');
    }

    /**
     * Links of [page] to pages of its own site, by the shape of their
     * addresses: pages of one kind share it. When a homepage mixes several
     * categories (e.g. Soft98, YasDL, Music-FA), semantic post cards are
     * offered as the `@cards` group as well.
     *
     * @return array<string, array>
     */
    public static function groups(WebPage $page): array
    {
        $site = WebReader::site($page->url);
        $groups = [];
        foreach ($page->links() as $link) {
            if (WebReader::site($link['url']) !== $site || $link['url'] === $page->url || preg_match(self::ELSEWHERE, $link['url'])) continue;
            if (preg_match('/\b(?:tag|category|nofollow author|prev|next)\b/', $link['rel'])) continue;
            $groups[self::shape($link['url'])][] = $link;
        }
        $groups = self::merged($groups);

        $cards = array_values(array_filter($page->cardLinks(), fn ($l) => !preg_match(self::ELSEWHERE, $l['url']) && !preg_match('/\b(?:tag|category|prev|next)\b/', $l['rel'])));
        if (count($cards) >= 2) {
            $cardShapes = array_values(array_unique(array_map(fn ($l) => self::shape($l['url']), $cards)));
            // Keep @cards whenever cards span multiple URL shapes OR strip tabs/banners/chrome out of a shared shape (e.g. root /{s} sites like Farsroid).
            if (count($cardShapes) >= 2 || count($cards) < count($groups[$cardShapes[0]] ?? [])) {
                $groups['@cards'] = $cards;
            }
        }
        return $groups;
    }

    /** One-word names ("/song/entekhab") and sibling category buckets ("/software/net/{s}.html") share one shape when several stand side by side. */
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
        // Merge category-nested post URLs like /software/internet/{s}.html + /software/media/{s}.html + /software/tools/{s}.html.
        $nested = [];
        foreach ($groups as $shape => $links) {
            if (preg_match('#^(.*)/[^/{}?]+/(\{[sn]\}(?:\.[a-z]+)?)$#i', $shape, $m)) {
                $nested[$m[1] . '/{s}/' . $m[2]][] = $shape;
            }
        }
        foreach ($nested as $mergedShape => $shapes) {
            if (count($shapes) < 3) continue;
            foreach ($shapes as $shape) {
                $groups[$mergedShape] = array_merge($groups[$mergedShape] ?? [], $groups[$shape]);
                unset($groups[$shape]);
            }
        }
        return $groups;
    }

    /**
     * The shapes of [groups], the one most likely to be what the page lists
     * first: many links with pictures or names, in the page's body, that speak
     * of what [telling] names, adjusted by AgentBrain's link classifier.
     *
     * @return string[]
     */
    public static function likely(array $groups, string $telling, string $kind = ''): array
    {
        $likely = [];
        foreach ($groups as $shape => $links) {
            $body = array_filter($links, fn ($l) => !$l['frame']);
            $links = $body ?: $links;
            $named = count(array_filter($links, fn ($l) => $l['picture'] || count(SongNames::words($l['text'], false)) >= 2));
            if ($named) {
                $boost = $shape === '@cards' ? 2.5 : 1.0;
                $quality = 1.0;
                if ($kind !== '' && AgentBrain::enabled()) {
                    $sample = array_slice($links, 0, 8);
                    $avg = array_sum(array_map(fn ($l) => AgentBrain::scoreLink($l, $kind), $sample)) / max(1, count($sample));
                    $quality = max(0.15, min(2.0, ($avg + 30.0) / 50.0));
                }
                $likely[$shape] = $named * ($body ? 3 : 1) * (preg_match($telling, implode(' ', array_column($links, 'text')) . $shape) ? 2 : 1) * $boost * $quality;
            }
        }
        arsort($likely);
        return array_map('strval', array_keys($likely));
    }

    /** Whether two addresses are of one site, a host for its downloads included. */
    public static function near(string $a, string $b): bool
    {
        [$a, $b] = [WebReader::site($a), WebReader::site($b)];
        return $a === $b || str_ends_with($a, ".$b") || str_ends_with($b, ".$a");
    }

    // ── The site's own search ──────────────────────────────────────────────

    /**
     * Pages of the site at [address] that may be the [wanted] one, the
     * likeliest first. Which way of asking works is remembered in [state], and
     * repeatedly dead search endpoints are skipped to save requests on weak hosts.
     *
     * @return array<int, array{url: string, name: string, score: float}>
     */
    public static function search(string $address, string $wanted, array &$state, string $kind = ''): array
    {
        $root = WebReader::root($address);
        $site = WebReader::site($address);
        $queries = AgentBrain::enabled()
            ? AgentBrain::expandQueries($wanted, $kind ?: Agent::MUSIC)
            : array_values(array_unique(array_filter([implode(' ', SongNames::words($wanted)) ?: $wanted, SongNames::searchFallback($wanted)])));
        $dead = is_array($state['dead_search'] ?? null) ? $state['dead_search'] : [];
        // Re-probe previously unavailable search methods after a site redesign.
        if ($dead && ($state['retry_search_at'] ?? 0) <= time()) {
            unset($state['dead_search'], $state['retry_search_at'], $state['form']);
            $dead = [];
        }
        $retry = null;
        foreach ($queries as $rawQuery) {
            $query = rawurlencode($rawQuery);
            $ways = self::searchWays($address, $root, $site, $query, $state);
            foreach (array_unique(array_merge(isset($state['search']) ? [$state['search']] : [], array_keys($ways))) as $way) {
                if (!isset($ways[$way])) continue;
                if (($dead[$way] ?? 0) >= 2 && ($state['search'] ?? '') !== $way) continue;
                try {
                    $found = $ways[$way]();
                } catch (WebTrouble $e) {
                    if ($e->passing) {
                        $retry = $e;
                        if ($e->status === 429) break 2;
                    } else {
                        $dead[$way] = ($dead[$way] ?? 0) + 1;
                        $state['retry_search_at'] = $state['retry_search_at'] ?? time() + 86400;
                    }
                    continue;
                }
                unset($dead[$way]);
                if (!$found) continue;
                $good = self::rankSearch($found, $wanted, $kind);
                if ($good) {
                    $state['search'] = $way;
                    if ($dead) $state['dead_search'] = $dead;
                    else unset($state['dead_search'], $state['retry_search_at']);
                    return array_slice($good, 0, self::ANSWERS);
                }
            }
        }
        if ($dead) $state['dead_search'] = $dead;
        else unset($state['dead_search'], $state['retry_search_at']);
        if ($retry) throw $retry;
        return [];
    }

    /** @return array<string, callable> */
    private static function searchWays(string $address, string $root, string $site, string $query, array &$state): array
    {
        $extractHtml = function (WebPage $page) use ($root) {
            $cards = $page->cardLinks();
            $links = $cards ?: array_filter($page->links(), fn ($l) => !$l['frame'] && self::near($l['url'], $root));
            return array_map(fn ($l) => [$l['url'], $l['text']], $links);
        };
        if (ApkSources::isApkPure($address)) {
            return ['apkpure' => fn () => ApkSources::searchApkPure($address, rawurldecode($query))];
        }
        if (ApkSources::isApkMirror($address)) {
            return ['apkmirror' => fn () => ApkSources::searchApkMirror($address, rawurldecode($query))];
        }
        $ways = [];
        if ($site === 'f-droid.org') {
            $fdroidSearch = rtrim((string)config('agent.fdroid_search', 'https://search.f-droid.org'), '/');
            $ways['fdroid'] = function () use ($fdroidSearch, $query) {
                $page = WebReader::page("$fdroidSearch/?q=$query&lang=en");
                return array_values(array_filter(
                    array_map(fn ($l) => [$l['url'], $l['text']], $page->links()),
                    fn ($pair) => (bool)preg_match('#/packages/[A-Za-z0-9._-]+#', $pair[0])
                ));
            };
        }
        if ($site === 'archive.org') {
            $archiveApi = rtrim((string)config('agent.archive_api', 'https://archive.org'), '/');
            $ways['archive'] = function () use ($archiveApi, $query) {
                $data = json_decode(WebReader::page("$archiveApi/advancedsearch.php?q=($query)+AND+mediatype:(audio)&fl[]=identifier,title,creator&rows=12&output=json", false)->body, true);
                $docs = is_array($data['response']['docs'] ?? null) ? $data['response']['docs'] : [];
                return array_values(array_filter(array_map(function ($doc) {
                    if (!is_array($doc) || empty($doc['identifier'])) return null;
                    $title = trim((string)(is_array($doc['creator'] ?? null) ? ($doc['creator'][0] ?? '') : ($doc['creator'] ?? '')) . ' - ' . (is_array($doc['title'] ?? null) ? ($doc['title'][0] ?? '') : ($doc['title'] ?? '')), ' -');
                    return ['https://archive.org/details/' . rawurlencode((string)$doc['identifier']), $title ?: (string)$doc['identifier']];
                }, $docs)));
            };
        }
        // WordPress, which most Iranian and many foreign sites use, answers a search as a feed, REST API, or HTML.
        $ways['feed'] = fn () => array_map(fn ($e) => [$e['url'], $e['title']], WebReader::page("$root/?s=$query&feed=rss2")->entries());
        $ways['json'] = function () use ($root, $query) {
            $found = json_decode(WebReader::page("$root/wp-json/wp/v2/search?per_page=20&type=post&search=$query")->body, true);
            return array_map(fn ($e) => [(string)($e['url'] ?? ''), (string)($e['title'] ?? '')], array_filter(is_array($found) ? $found : [], 'is_array'));
        };
        $ways['form'] = function () use ($root, $query, &$state, $extractHtml) {
            $form = $state['form'] ?? WebReader::page("$root/")->searchForm();
            if (!$form) return [];
            $state['form'] = $form;
            [$url, $field, $others] = $form;
            $all = http_build_query($others, '', '&', PHP_QUERY_RFC3986);
            $page = WebReader::page(explode('?', $url)[0] . "?$field=$query" . ($all === '' ? '' : "&$all"), true, 30, "$root/");
            return $extractHtml($page);
        };
        $ways['wp_html'] = fn () => $extractHtml(WebReader::page("$root/?s=$query", true, 30, "$root/"));
        $ways['query'] = fn () => $extractHtml(WebReader::page("$root/search?q=$query", true, 30, "$root/"));
        $ways['path'] = fn () => $extractHtml(WebReader::page("$root/search/$query", true, 30, "$root/"));
        return $ways;
    }

    /** @return array<int, array{url: string, name: string, score: float, more: int}> */
    private static function rankSearch(array $found, string $wanted, string $kind = ''): array
    {
        $good = [];
        $useAi = AgentBrain::enabled();
        foreach ($found as [$url, $title]) {
            if ($url === '' || preg_match(self::ELSEWHERE, $url)) continue;
            $title = WebPage::line($title);
            $words = $title . ' ' . strtr(rawurldecode((string)parse_url($url, PHP_URL_PATH)), '-_/.', '    ');
            $score = $useAi ? AgentBrain::fuzzyScore($wanted, $words, $kind) : SongNames::answers($wanted, $words);
            if ($score < 0.6) continue;
            $linkQuality = ($useAi && $kind !== '')
                ? AgentBrain::scoreLink(['url' => $url, 'text' => $title, 'picture' => false, 'frame' => false], $kind)
                : 0.0;
            // Demote tutorials, news, and how-to posts below real download pages when searching.
            $adjScore = $linkQuality <= -18.0 ? max(0.0, $score - 0.35) : $score;
            // Prefer the requested recording when both the original and a remix match.
            if ($adjScore >= 0.55 && $kind === Agent::MUSIC && SongFinder::isRemix($wanted) !== SongFinder::isRemix($title)) {
                $adjScore = max(0.55, $adjScore - 0.15);
            }
            if ($adjScore >= 0.55 && !isset($good[$url])) {
                $good[$url] = ['url' => $url, 'name' => $title, 'score' => $adjScore, 'quality' => $linkQuality, 'more' => count(SongNames::words($title))];
            }
        }
        usort($good, fn ($a, $b) => [$b['score'], $b['quality'] >= 0 ? 1 : 0, $a['more']] <=> [$a['score'], $a['quality'] >= 0 ? 1 : 0, $b['more']]);
        return array_map(fn ($r) => ['url' => $r['url'], 'name' => $r['name'], 'score' => $r['score'], 'more' => $r['more']], $good);
    }
}
