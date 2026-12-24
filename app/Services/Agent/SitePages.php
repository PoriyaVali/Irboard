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
    private const ELSEWHERE = '#/(?:tag|tags|category|categories|cat|author|page|login|register|signup|wp-login\.php|wp-admin|wp-content|wp-json|contact|contact-us|about|about-us|privacy|dmca|rules|terms|feed|comments?|cart|account|ads|advertis\w*|search|archive|archives)(?:/|$|\?)#i';

    /** Pages of a search that are worth a look. */
    private const ANSWERS = 5;

    // ── Links of one kind ──────────────────────────────────────────────────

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

    /**
     * Links of [page] to pages of its own site, by the shape of their
     * addresses: pages of one kind share it.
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
        return self::merged($groups);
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

    /**
     * The shapes of [groups], the one most likely to be what the page lists
     * first: many links with pictures or names, in the page's body, that speak
     * of what [telling] names.
     *
     * @return string[]
     */
    public static function likely(array $groups, string $telling): array
    {
        $likely = [];
        foreach ($groups as $shape => $links) {
            $body = array_filter($links, fn ($l) => !$l['frame']);
            $links = $body ?: $links;
            $named = count(array_filter($links, fn ($l) => $l['picture'] || count(SongNames::words($l['text'], false)) >= 2));
            if ($named) $likely[$shape] = $named * ($body ? 3 : 1) * (preg_match($telling, implode(' ', array_column($links, 'text')) . $shape) ? 2 : 1);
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
     * likeliest first. Which way of asking works is remembered in [state].
     *
     * @return array<int, array{url: string, name: string, score: float}>
     */
    public static function search(string $address, string $wanted, array &$state): array
    {
        $parts = parse_url($address);
        $root = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $query = rawurlencode(implode(' ', SongNames::words($wanted)) ?: $wanted);
        $ways = [
            // WordPress, which most of these sites are, answers a search as a feed.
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
                $words = $title . ' ' . strtr(rawurldecode((string)parse_url($url, PHP_URL_PATH)), '-_/', '   ');
                $score = SongNames::answers($wanted, $words);
                // Of two that have every word the plainer one is meant: "Telegram", not "Telegram X".
                if ($score >= 0.6 && !isset($good[$url])) $good[$url] = ['url' => $url, 'name' => $title, 'score' => $score, 'more' => count(SongNames::words($title))];
            }
            usort($good, fn ($a, $b) => [$b['score'], $a['more']] <=> [$a['score'], $b['more']]);
            if ($good) return array_slice($good, 0, self::ANSWERS);
        }
        if ($last && $last->passing) throw $last;
        return [];
    }
}
