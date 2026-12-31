<?php

namespace App\Services\Agent;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * One page (or feed, or folder listing) as the agents see it: what it is
 * about, where it leads, and which files it offers.
 *
 * Everything in it was written by strangers. It is only ever read - as names,
 * addresses and pictures - and never decides what an agent does.
 */
final class WebPage
{
    public string $url;
    public string $type;
    public string $body;
    public ?int $size;
    public string $name;

    private ?DOMXPath $path = null;
    private ?array $entries = null;
    private ?array $linked = null;
    private ?array $ld = null;

    /** Parts of a page that are the same on every page of the site (without falsely catching Elementor or article cards). */
    private const FRAME = '/(?:^|\s)(?:(?:site|main|top|global)[_-](?:header|nav|navbar|menu|footer)|nav|navbar|navigation|(?:main|top|footer|header|mobile|mega|sub|dropdown|drawer)[_-]menu|header[_-]nav|off[_-]canvas|site[_-]footer|footer|sidebar(?:[_-][a-z0-9-]+)?|side-bar|aside|breadcrumbs?|social(?:[_-]share)?|share[_-]box|(?:related|similar)(?:[_-](?:posts?|apps?|games?|songs?|tracks?|items?|box|section|list))?|pagination|comments?|comment[_-]list|tagcloud|topbar|top-bar|widget[_-]area|footer[_-]widget|(?:nav|period|rank|sort|filter)[_-]tabs?|tabs?[_-]nav|(?:filter|sort)[_-]bar|sticky[_-]player|fixed[_-]player|global[_-]player|mini[_-]player|bottom[_-]player|random[_-]player|player[_-]queue|audio[_-]bar|walkman)(?:$|\s)/i';

    private const PLAYLIST_TYPES = [
        'audio/mpegurl', 'audio/x-mpegurl', 'application/vnd.apple.mpegurl', 'application/x-mpegurl', 'audio/x-scpls', 'application/pls+xml',
    ];

    public function __construct(string $url, string $type, string $body, ?int $size = null, string $name = '')
    {
        $this->url = $url;
        $this->type = explode(';', $type)[0];
        $this->size = $size;
        $this->name = $name;
        $this->body = self::utf8($body, explode(';', $type)[1] ?? '');
    }

    /** Whether a content type is something to read rather than to download. */
    public static function isText(string $type): bool
    {
        $type = strtolower(explode(';', $type)[0]);
        return $type === '' || strncmp($type, 'text/', 5) === 0
            || in_array($type, self::PLAYLIST_TYPES, true)
            || (bool)preg_match('#^application/(?:[a-z.+-]*xml|[a-z.+-]*json|javascript)$#', $type);
    }

    private static function utf8(string $body, string $charset): string
    {
        if ($body === '') return '';
        if (preg_match('/^\xEF\xBB\xBF/', $body)) $body = substr($body, 3);
        if (mb_check_encoding($body, 'UTF-8')) return $body;
        if ($charset === '' && preg_match('/<meta[^>]+charset=["\']?\s*([\w-]+)/i', substr($body, 0, 4096), $m)) $charset = strtolower($m[1]);
        if ($charset === '' && preg_match('/^<\?xml[^>]+encoding=["\']([\w-]+)/i', $body, $m)) $charset = strtolower($m[1]);
        if ($charset !== '' && $charset !== 'utf-8') {
            $text = @iconv($charset, 'UTF-8//IGNORE', $body);
            if (is_string($text) && $text !== '') return $text;
        }
        // A page cut at the size limit can end inside a letter.
        return mb_convert_encoding($body, 'UTF-8', 'UTF-8');
    }

    // ── What it is ─────────────────────────────────────────────────────────

    public function isFeed(): bool
    {
        return (bool)preg_match('/^\s*(?:<\?xml[^>]*\?>\s*)?(?:<!--.*?-->\s*)*(?:<\?[^>]*\?>\s*)*<(?:rss|feed|rdf:RDF)\b/s', substr($this->body, 0, 4096));
    }

    /** Whether this XML document is a standard XML Sitemap (<urlset> or <sitemapindex>). */
    public function isSitemap(): bool
    {
        return (bool)preg_match('/^\s*(?:<\?xml[^>]*\?>\s*)?(?:<!--.*?-->\s*)*(?:<\?[^>]*\?>\s*)*<(?:urlset|sitemapindex)\b/si', substr($this->body, 0, 4096));
    }

    /**
     * Entries from an XML sitemap (<urlset>), newest first by <lastmod>.
     * For a <sitemapindex>, returns child sitemap URLs under `sitemaps`.
     *
     * @return array{entries: array<int, array{url: string, title: string, picture: ?string, time: int}>, sitemaps: string[]}
     */
    public function sitemapEntries(int $limit = 120): array
    {
        if (!$this->isSitemap()) return ['entries' => [], 'sitemaps' => []];
        $before = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($this->body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        if (!$xml) return ['entries' => [], 'sitemaps' => []];
        $sitemaps = [];
        foreach ($xml->sitemap ?? [] as $sm) {
            $loc = WebReader::join($this->url, trim((string)$sm->loc));
            if ($loc !== null) $sitemaps[] = $loc;
            if (count($sitemaps) >= 20) break;
        }
        $entries = [];
        foreach ($xml->url ?? [] as $u) {
            $loc = WebReader::join($this->url, trim((string)$u->loc));
            if ($loc === null) continue;
            $time = (int)strtotime(trim((string)$u->lastmod));
            $imgNs = $u->children('http://www.google.com/schemas/sitemap-image/1.1');
            $picture = null;
            $title = '';
            if (isset($imgNs->image)) {
                $picture = WebReader::join($this->url, trim((string)$imgNs->image->loc));
                $title = self::line((string)$imgNs->image->title);
            }
            if ($title === '') {
                $slug = rawurldecode(trim((string)parse_url($loc, PHP_URL_PATH), '/'));
                $lastSeg = basename($slug);
                $title = self::line(str_replace(['-', '_'], ' ', preg_replace('/\.(?:html?|php)$/i', '', $lastSeg)));
            }
            $entries[] = ['url' => $loc, 'title' => mb_substr($title, 0, 250), 'picture' => $picture, 'time' => $time];
        }
        if (count($entries) > 1 && array_filter(array_column($entries, 'time'))) {
            usort($entries, fn ($a, $b) => $b['time'] <=> $a['time']);
        }
        return ['entries' => array_slice($entries, 0, $limit), 'sitemaps' => $sitemaps];
    }

    public function isPlaylist(): bool
    {
        $head = ltrim(substr($this->body, 0, 4096));
        if ($head === '' || $head[0] === '<') return false;
        // HLS streaming manifests hold .ts segments, not downloadable songs.
        if (preg_match('/^#EXT-X-(?:TARGETDURATION|STREAM-INF)\b/m', $head)) return false;
        if (preg_match('/^(?:#EXTM3U\b|\[playlist\])/i', $head)) return true;
        $ext = strtolower(pathinfo((string)parse_url($this->url, PHP_URL_PATH), PATHINFO_EXTENSION));
        return in_array($this->type, self::PLAYLIST_TYPES, true) || in_array($ext, ['m3u', 'm3u8', 'pls'], true);
    }

    /**
     * Tracks from an M3U/M3U8 or PLS playlist file.
     *
     * @return array<int, array{url: string, name: string}>
     */
    public function playlistEntries(): array
    {
        if (!$this->isPlaylist()) return [];
        $lines = preg_split('/\R/', $this->body) ?: [];
        if (preg_match('/^\s*\[playlist\]/i', $this->body)) {
            $files = [];
            $titles = [];
            foreach ($lines as $line) {
                if (preg_match('/^\s*File(\d+)\s*=\s*(.+)$/i', $line, $m)) $files[(int)$m[1]] = trim($m[2]);
                elseif (preg_match('/^\s*Title(\d+)\s*=\s*(.+)$/i', $line, $m)) $titles[(int)$m[1]] = self::line($m[2]);
            }
            ksort($files);
            $out = [];
            foreach ($files as $idx => $raw) {
                $url = WebReader::join($this->url, $raw);
                if ($url === null) continue;
                $name = $titles[$idx] ?? rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
                $out[] = ['url' => $url, 'name' => mb_substr($name, 0, 250)];
            }
            return $out;
        }
        $out = [];
        $title = '';
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (stripos($line, '#EXTINF:') === 0) {
                $comma = strpos($line, ',');
                $title = $comma === false ? '' : self::line(substr($line, $comma + 1));
                continue;
            }
            if ($line[0] === '#') continue;
            $url = WebReader::join($this->url, $line);
            if ($url !== null) {
                $name = $title !== '' ? $title : rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
                $out[] = ['url' => $url, 'name' => mb_substr($name, 0, 250)];
            }
            $title = '';
        }
        return $out;
    }

    private function dom(): DOMXPath
    {
        if ($this->path) return $this->path;
        $dom = new DOMDocument();
        $before = libxml_use_internal_errors(true);
        // The prefix is the only way to tell this parser about UTF-8.
        $dom->loadHTML('<?xml encoding="UTF-8">' . ($this->body === '' ? '<html></html>' : $this->body), LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        return $this->path = new DOMXPath($dom);
    }

    /** All Schema.org JSON-LD nodes embedded in the page, flattened across @graph. */
    public function jsonLd(): array
    {
        if ($this->ld !== null) return $this->ld;
        $nodes = [];
        $walk = function ($item) use (&$walk, &$nodes) {
            if (!is_array($item)) return;
            if (array_is_list($item)) {
                foreach ($item as $child) $walk($child);
                return;
            }
            if (isset($item['@graph']) && is_array($item['@graph'])) $walk($item['@graph']);
            if (isset($item['@type'])) $nodes[] = $item;
        };
        foreach ($this->dom()->query("//script[@type='application/ld+json']") as $script) {
            $raw = trim($script->textContent);
            if ($raw === '' || strlen($raw) > 500000) continue;
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $walk($decoded);
        }
        return $this->ld = $nodes;
    }

    /** Lowercased Schema.org @type values of a JSON-LD node. */
    private static function ldTypes(array $node): array
    {
        $type = $node['@type'] ?? [];
        return array_map(fn ($t) => strtolower((string)$t), is_array($type) ? $type : [$type]);
    }

    /** Unwraps Next.js /_next/image?url=... proxy image URLs to their direct original cover image URL. */
    private function unwrapImageUrl(?string $url): ?string
    {
        if ($url === null || $url === '') return null;
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (preg_match('#/_next/image/?$#i', $path)) {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
            if (is_string($q['url'] ?? null) && trim($q['url']) !== '') {
                $direct = WebReader::join($this->url, rawurldecode(trim($q['url'])));
                if ($direct !== null) return $direct;
            }
        }
        return $url;
    }

    private function ldImage($image): ?string
    {
        if (is_string($image)) return $this->unwrapImageUrl(WebReader::join($this->url, $image));
        if (is_array($image)) {
            if (isset($image['url']) && is_string($image['url'])) return $this->unwrapImageUrl(WebReader::join($this->url, $image['url']));
            if (isset($image['contentUrl']) && is_string($image['contentUrl'])) return $this->unwrapImageUrl(WebReader::join($this->url, $image['contentUrl']));
            foreach ($image as $one) {
                $found = $this->ldImage($one);
                if ($found !== null) return $found;
            }
        }
        return null;
    }

    private static function ldText($value): ?string
    {
        if (is_string($value)) {
            $line = self::line($value);
            return $line === '' ? null : $line;
        }
        if (is_array($value)) {
            if (isset($value['name']) && is_string($value['name'])) return self::ldText($value['name']);
            foreach ($value as $one) {
                $t = self::ldText($one);
                if ($t !== null) return $t;
            }
        }
        return null;
    }

    /**
     * Structured music metadata from Schema.org JSON-LD (MusicRecording, AudioObject, MusicAlbum, PodcastEpisode).
     *
     * @return array{title: ?string, artist: ?string, album: ?string, words: string[], picture: ?string, files: string[], tracks: array}
     */
    public function structuredMusic(): array
    {
        $out = ['title' => null, 'artist' => null, 'album' => null, 'words' => [], 'picture' => null, 'files' => [], 'tracks' => []];
        foreach ($this->jsonLd() as $node) {
            $types = self::ldTypes($node);
            if (!array_intersect($types, ['musicrecording', 'audioobject', 'musicalbum', 'musicplaylist', 'podcastepisode'])) continue;
            $isAlbum = (bool)array_intersect($types, ['musicalbum', 'musicplaylist']);
            $name = self::ldText($node['name'] ?? null);
            $artist = self::ldText($node['byArtist'] ?? $node['author'] ?? $node['creator'] ?? null);
            $album = $isAlbum ? $name : self::ldText($node['inAlbum'] ?? null);
            if (!$isAlbum && $out['title'] === null) $out['title'] = $name;
            if ($out['artist'] === null) $out['artist'] = $artist;
            if ($out['album'] === null) $out['album'] = $album;
            if ($out['picture'] === null) $out['picture'] = $this->ldImage($node['image'] ?? $node['thumbnailUrl'] ?? null);
            foreach ((array)($node['genre'] ?? []) as $g) {
                if (is_string($g) && trim($g) !== '') $out['words'][] = self::line($g);
            }
            foreach (['contentUrl', 'url'] as $field) {
                if (isset($node['audio']) && is_array($node['audio'])) {
                    $audioList = array_is_list($node['audio']) ? $node['audio'] : [$node['audio']];
                    foreach ($audioList as $a) {
                        if (is_array($a) && is_string($a[$field] ?? null)) {
                            $u = WebReader::join($this->url, $a[$field]);
                            if ($u !== null) $out['files'][] = $u;
                        }
                    }
                }
                if (in_array('audioobject', $types, true) && is_string($node[$field] ?? null)) {
                    $u = WebReader::join($this->url, $node[$field]);
                    if ($u !== null) $out['files'][] = $u;
                }
            }
            if (isset($node['encoding']) && is_array($node['encoding'])) {
                $encs = array_is_list($node['encoding']) ? $node['encoding'] : [$node['encoding']];
                foreach ($encs as $enc) {
                    if (is_array($enc) && is_string($enc['contentUrl'] ?? null)) {
                        $u = WebReader::join($this->url, $enc['contentUrl']);
                        if ($u !== null) $out['files'][] = $u;
                    }
                }
            }
            $tracks = $node['track'] ?? null;
            if (is_array($tracks)) {
                $list = isset($tracks['itemListElement']) && is_array($tracks['itemListElement']) ? $tracks['itemListElement'] : (array_is_list($tracks) ? $tracks : [$tracks]);
                foreach ($list as $t) {
                    if (!is_array($t)) continue;
                    $t = isset($t['item']) && is_array($t['item']) ? $t['item'] : $t;
                    $tUrl = is_string($t['url'] ?? null) ? WebReader::join($this->url, $t['url']) : null;
                    $tSound = is_string($t['audio']['contentUrl'] ?? $t['contentUrl'] ?? null) ? WebReader::join($this->url, (string)($t['audio']['contentUrl'] ?? $t['contentUrl'])) : null;
                    $tName = self::ldText($t['name'] ?? null);
                    $tArtist = self::ldText($t['byArtist'] ?? null) ?? $artist;
                    if ($tUrl !== null || $tSound !== null) {
                        $out['tracks'][] = ['url' => $tUrl ?? $tSound, 'sound' => $tSound, 'name' => trim(($tArtist ? "$tArtist - " : '') . ($tName ?? ''), ' -'), 'picture' => $this->ldImage($t['image'] ?? null) ?? $out['picture']];
                    }
                }
            }
        }
        // Enrich from OpenGraph audio & HTML5 microdata (foreign + Iranian pages without JSON-LD).
        foreach (['og:audio:secure_url', 'og:audio', 'og:audio:url'] as $ogAudio) {
            $u = $this->meta($ogAudio);
            if ($u !== null && ($joined = WebReader::join($this->url, $u)) !== null) $out['files'][] = $joined;
        }
        if ($out['artist'] === null) $out['artist'] = $this->meta('music:musician') ?? $this->microdata('byArtist', 'author');
        if ($out['album'] === null) $out['album'] = $this->meta('music:album') ?? $this->microdata('inAlbum');
        if ($out['title'] === null) $out['title'] = $this->microdata('name');
        if ($out['picture'] === null && ($mp = $this->microdata('image')) !== null) $out['picture'] = WebReader::join($this->url, $mp);
        foreach ($this->hydrationData()['audio'] as $u) $out['files'][] = $u;
        $out['files'] = array_values(array_unique($out['files']));
        $out['words'] = array_values(array_unique($out['words']));
        return $out;
    }

    /**
     * Structured app metadata from Schema.org JSON-LD, HTML5 Microdata, and SPA hydration.
     *
     * @return array{name: ?string, version: ?string, about: ?string, picture: ?string, os: string, files: string[]}
     */
    public function structuredApp(): array
    {
        $out = ['name' => null, 'version' => null, 'about' => null, 'picture' => null, 'os' => '', 'files' => []];
        foreach ($this->jsonLd() as $node) {
            $types = self::ldTypes($node);
            if (!array_intersect($types, ['softwareapplication', 'mobileapplication', 'webapplication'])) continue;
            $out['name'] = $out['name'] ?? self::ldText($node['name'] ?? null);
            $out['version'] = $out['version'] ?? self::ldText($node['softwareVersion'] ?? $node['version'] ?? null);
            $out['about'] = $out['about'] ?? self::ldText($node['description'] ?? null);
            $out['picture'] = $out['picture'] ?? $this->ldImage($node['image'] ?? null);
            if ($out['os'] === '' && is_string($node['operatingSystem'] ?? null)) $out['os'] = strtolower($node['operatingSystem']);
            foreach (['downloadUrl', 'installUrl'] as $field) {
                if (is_string($node[$field] ?? null)) {
                    $u = WebReader::join($this->url, $node[$field]);
                    if ($u !== null) $out['files'][] = $u;
                }
            }
        }
        // HTML5 Microdata fallback (APKPure, APKMirror, Uptodown, WordPress app themes).
        $out['name'] = $out['name'] ?? $this->microdata('name');
        $out['version'] = $out['version'] ?? $this->microdata('softwareVersion', 'version');
        $out['about'] = $out['about'] ?? $this->microdata('description');
        if ($out['os'] === '' && ($os = $this->microdata('operatingSystem')) !== null) $out['os'] = strtolower($os);
        if (($dl = $this->microdata('downloadUrl', 'installUrl')) !== null && ($joined = WebReader::join($this->url, $dl)) !== null) {
            $out['files'][] = $joined;
        }
        // SPA hydration fallback (__NEXT_DATA__, __NUXT__, __INITIAL_STATE__).
        $hyd = $this->hydrationData();
        if ($out['version'] === null && $hyd['version'] !== null) $out['version'] = $hyd['version'];
        if ($out['about'] === null && $hyd['description'] !== null) $out['about'] = $hyd['description'];
        foreach ($hyd['installers'] as $u) $out['files'][] = $u;
        $out['files'] = array_values(array_unique($out['files']));
        return $out;
    }

    /** First non-empty HTML5 Microdata value matching any of [props]. */
    public function microdata(string ...$props): ?string
    {
        foreach ($props as $prop) {
            foreach ($this->dom()->query("//*[@itemprop='$prop']") as $node) {
                if (!$node instanceof DOMElement || $this->inFrame($node)) continue;
                foreach (['content', 'href', 'src'] as $attr) {
                    $v = self::line($node->getAttribute($attr));
                    if ($v !== '') return $v;
                }
                $v = self::line($node->textContent);
                if ($v !== '' && mb_strlen($v) <= 500) return $v;
            }
        }
        return null;
    }

    /**
     * Extracts explicit app version from structured data, spec tables, or Persian/English
     * info lists ("نسخه فعلی", "آخرین نسخه", "Version", "Latest Version", etc.).
     */
    public function appVersion(): ?string
    {
        $structured = $this->structuredApp()['version'];
        if ($structured !== null && ($v = AppFinder::cleanVersion($structured)) !== null) return $v;

        $labelRe = '/^(?:آخرین\s*نسخه|نسخه\s*فعلی|نسخه\s*برنامه|نسخه\s*جدید|نسخه|ورژن|latest\s*version|current\s*version|app\s*version|version|ver\.?)\s*[:：\-]?$/iu';
        $inlineRe = '/(?:آخرین\s*نسخه|نسخه\s*فعلی|نسخه\s*برنامه|نسخه\s*جدید|نسخه|ورژن|latest\s*version|current\s*version|app\s*version|version)\s*[:：\-]\s*v?([0-9۰-۹]+(?:[._][0-9۰-۹]+)+(?:\s*[-a-z0-9.]+)?)/iu';

        // 1. Key-value table/definition pairs (<th>/<td>, <dt>/<dd>).
        foreach ($this->dom()->query('//tr[th and td] | //dl//dt') as $node) {
            if (!$node instanceof DOMElement || $this->inFrame($node)) continue;
            if (strtolower($node->nodeName) === 'tr') {
                $th = $this->dom()->query('./th[1]', $node)->item(0);
                $td = $this->dom()->query('./td[1]', $node)->item(0);
                if ($th && $td && preg_match($labelRe, self::line($th->textContent))) {
                    $v = AppFinder::cleanVersion($td->textContent);
                    if ($v !== null) return $v;
                }
            } else {
                if (preg_match($labelRe, self::line($node->textContent))) {
                    $dd = $this->dom()->query('./following-sibling::dd[1]', $node)->item(0);
                    if ($dd && ($v = AppFinder::cleanVersion($dd->textContent)) !== null) return $v;
                }
            }
        }

        // 2. Spec list rows / info boxes (<li>, <div>, <p>, <span>).
        $checked = 0;
        foreach ($this->dom()->query('//article//*[self::li or self::p or self::div or self::span or self::tr] | //main//*[self::li or self::p or self::div or self::span or self::tr]') as $node) {
            if (!$node instanceof DOMElement || $this->inFrame($node)) continue;
            $text = self::line($node->textContent);
            if ($text === '' || mb_strlen($text) > 120) continue;
            if (preg_match($inlineRe, $text, $m)) {
                $v = AppFinder::cleanVersion($m[1]);
                if ($v !== null) return $v;
            }
            if (++$checked >= 160) break;
        }

        return AppFinder::version((string)($this->title() ?? ''));
    }

    /** @var array{audio: string[], installers: string[], version: ?string, description: ?string, links: array}|null */
    private ?array $hydration = null;

    /**
     * Lightweight, depth-bounded extraction of embedded SPA hydration payloads
     * (__NEXT_DATA__, Next.js App Router self.__next_f.push, window.__NUXT__,
     * window.__INITIAL_STATE__, __PRELOADED_STATE__).
     *
     * @return array{audio: string[], installers: string[], version: ?string, description: ?string, links: array, tracks: array}
     */
    public function hydrationData(): array
    {
        if ($this->hydration !== null) return $this->hydration;
        $out = ['audio' => [], 'installers' => [], 'version' => null, 'description' => null, 'links' => [], 'tracks' => []];
        $blobs = [];
        foreach ($this->dom()->query("//script[@id='__NEXT_DATA__' or @id='__NUXT_DATA__']") as $script) {
            $raw = trim($script->textContent);
            if ($raw !== '' && strlen($raw) <= 524288) $blobs[] = $raw;
        }
        if (preg_match_all('/window\.__(?:INITIAL_STATE|PRELOADED_STATE|NEXT_DATA|NUXT)__\s*=\s*(\{)/', $this->body, $m, PREG_OFFSET_CAPTURE)) {
            foreach (array_slice($m[1], 0, 2) as $hit) {
                $slice = self::balancedJson($this->body, (int)$hit[1], 262144);
                if ($slice !== null) $blobs[] = $slice;
            }
        }
        // Next.js App Router Flight chunks: self.__next_f.push([1,"..."]) (used by modern Next.js music/app portals like mybia2music.com).
        $flightText = '';
        if (strpos($this->body, '__next_f.push') !== false
            && preg_match_all('/__next_f\.push\(\[\s*\d+\s*,\s*("(?:[^"\\\\]|\\\\.)*")\s*\]\)/s', $this->body, $fm)
        ) {
            foreach (array_slice($fm[1], 0, 40) as $quotedChunk) {
                $decodedChunk = json_decode($quotedChunk, true);
                if (is_string($decodedChunk) && $decodedChunk !== '') {
                    $flightText .= "\n" . $decodedChunk;
                    if (strlen($flightText) >= 524288) break;
                }
            }
        }
        if (!$blobs && $flightText === '') return $this->hydration = $out;

        $visited = 0;
        $walk = function ($node, int $depth = 0) use (&$walk, &$out, &$visited) {
            if ($depth > 8 || ++$visited > 1800) return;
            if (is_string($node)) {
                if (preg_match('/\.(?:mp3|m4a)(?:\?|$)/i', $node) && ($u = WebReader::join($this->url, $node)) !== null) {
                    $out['audio'][] = $u;
                } elseif (preg_match('/\.(?:apk|exe|msi)(?:\?|$)/i', $node) && ($u = WebReader::join($this->url, $node)) !== null) {
                    $out['installers'][] = $u;
                }
                return;
            }
            if (!is_array($node)) return;
            foreach (['softwareVersion', 'versionName', 'latestVersion', 'appVersion'] as $vk) {
                if ($out['version'] === null && is_string($node[$vk] ?? null) && preg_match('/\d/', $node[$vk])) {
                    $out['version'] = self::line($node[$vk]);
                }
            }
            if ($out['description'] === null && is_string($node['description'] ?? null) && mb_strlen(trim($node['description'])) >= 25) {
                $out['description'] = self::line($node['description']);
            }
            foreach ($node as $child) {
                if (is_array($child) || is_string($child)) $walk($child, $depth + 1);
            }
        };
        foreach ($blobs as $raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $walk($decoded);
        }
        if ($flightText !== '') {
            if (preg_match_all('~https?://[^\s"\'<>\\\\]+?\.(?:mp3|m4a)(?:\?[^\s"\'<>\\\\]*)?~iu', $flightText, $am)) {
                foreach (array_slice($am[0], 0, 160) as $rawUrl) {
                    $u = WebReader::join($this->url, $rawUrl);
                    if ($u !== null) $out['audio'][] = $u;
                }
            }
            if (preg_match_all('~https?://[^\s"\'<>\\\\]+?\.(?:apk|exe|msi)(?:\?[^\s"\'<>\\\\]*)?~iu', $flightText, $im)) {
                foreach (array_slice($im[0], 0, 40) as $rawUrl) {
                    $u = WebReader::join($this->url, $rawUrl);
                    if ($u !== null) $out['installers'][] = $u;
                }
            }
            if (preg_match_all('/\{[^{}]{10,1400}?\.(?:mp3|m4a)(?:\?[^"\'\s}]*)?[^{}]{0,600}?\}/iu', $flightText, $objs)) {
                foreach (array_slice($objs[0], 0, 80) as $obj) {
                    if (!preg_match('/"(?:url|src|mp3|m4a|file|audio|link320|link128|mp3_320|mp3_128|hq|lq|stream)"\s*:\s*"([^"]+\.(?:mp3|m4a)(?:\?[^"]*)?)"/iu', $obj, $um)) continue;
                    $title = preg_match('/"(?:title|name|song|track_name|fa_title)"\s*:\s*"([^"]{1,200})"/iu', $obj, $tm) ? self::line(stripslashes($tm[1])) : '';
                    $artist = preg_match('/"(?:artist|author|singer|artist_name|fa_artist)"\s*:\s*"([^"]{1,160})"/iu', $obj, $arm) ? self::line(stripslashes($arm[1])) : '';
                    $pic = preg_match('/"(?:cover|poster|pic|image|thumb|artwork)"\s*:\s*"([^"]{4,500})"/iu', $obj, $pm) ? stripslashes($pm[1]) : null;
                    $out['tracks'][] = ['url' => $um[1], 'title' => $title, 'artist' => $artist, 'picture' => $pic];
                }
            }
        }
        $out['audio'] = array_values(array_unique($out['audio']));
        $out['installers'] = array_values(array_unique($out['installers']));
        return $this->hydration = $out;
    }

    /** Slices one balanced JSON object starting at [offset] within [maxBytes] in O(n) time. */
    private static function balancedJson(string $text, int $offset, int $maxBytes): ?string
    {
        $end = min(strlen($text), $offset + $maxBytes);
        $depth = 0;
        $inString = false;
        $escape = false;
        for ($i = $offset; $i < $end; $i++) {
            $ch = $text[$i];
            if ($inString) {
                if ($escape) $escape = false;
                elseif ($ch === '\\') $escape = true;
                elseif ($ch === '"') $inString = false;
                continue;
            }
            if ($ch === '"') $inString = true;
            elseif ($ch === '{') $depth++;
            elseif ($ch === '}') {
                if (--$depth === 0) return substr($text, $offset, $i - $offset + 1);
            }
        }
        return null;
    }

    /**
     * Embedded HTML/JS music playlists: native WordPress `.wp-playlist-script`
     * JSON blocks, Next.js Flight hydration tracks, and APlayer / jPlayer / Plyr inline JS audio arrays.
     *
     * @return array<int, array{url: string, name: string, files: string[], picture: ?string}>
     */
    public function playerTracks(): array
    {
        $tracks = [];
        $seen = [];
        $push = function (?string $rawUrl, string $title = '', string $artist = '', ?string $rawPic = null) use (&$tracks, &$seen) {
            if ($rawUrl === null || $rawUrl === '') return;
            $url = WebReader::join($this->url, str_replace('\\/', '/', $rawUrl));
            if ($url === null || isset($seen[$url]) || !preg_match('/\.(?:mp3|m4a)(?:\?|$)/i', rawurldecode((string)parse_url($url, PHP_URL_PATH)))) return;
            $seen[$url] = true;
            $label = trim(($artist !== '' ? "$artist - " : '') . $title, ' -');
            $tracks[] = [
                'url' => $url,
                'name' => $label !== '' ? mb_substr($label, 0, 250) : rawurldecode(basename((string)parse_url($url, PHP_URL_PATH))),
                'files' => [$url],
                'picture' => $rawPic !== null ? $this->unwrapImageUrl(WebReader::join($this->url, str_replace('\\/', '/', $rawPic))) : null,
            ];
        };

        // 1. WordPress native playlist shortcode (<script type="application/json" class="wp-playlist-script">).
        foreach ($this->dom()->query("//script[contains(@class,'wp-playlist-script')]") as $script) {
            $data = json_decode(trim($script->textContent), true);
            if (!is_array($data) || !is_array($data['tracks'] ?? null)) continue;
            foreach ($data['tracks'] as $t) {
                if (!is_array($t) || empty($t['src'])) continue;
                $meta = is_array($t['meta'] ?? null) ? $t['meta'] : [];
                $thumb = is_array($t['thumb'] ?? null) ? ($t['thumb']['src'] ?? null) : null;
                $push((string)$t['src'], self::line((string)($t['title'] ?? '')), self::line((string)($meta['artist'] ?? '')), is_string($thumb) ? $thumb : null);
                if (count($tracks) >= 80) break 2;
            }
        }

        // 2. Next.js App Router Flight track objects (e.g. mybia2music playlists & albums).
        if (!$tracks) {
            foreach ($this->hydrationData()['tracks'] as $t) {
                $push($t['url'], $t['title'], $t['artist'], $t['picture']);
                if (count($tracks) >= 80) break;
            }
        }

        // 3. APlayer / jPlayer / inline JS playlist objects containing mp3/m4a URLs + title/name/artist.
        if (!$tracks && preg_match_all('/\{[^{}]{10,1200}?\.(?:mp3|m4a)(?:\?[^"\'\s}]*)?[^{}]{0,600}?\}/iu', $this->body, $objects)) {
            foreach (array_slice($objects[0], 0, 80) as $obj) {
                if (!preg_match('/(?:url|src|mp3|m4a|file|audio)\s*["\']?\s*:\s*["\']([^"\']+\.(?:mp3|m4a)(?:\?[^"\']*)?)["\']/iu', $obj, $um)) continue;
                $title = preg_match('/(?:title|name|song)\s*["\']?\s*:\s*["\']([^"\']{1,200})["\']/iu', $obj, $tm) ? self::line(stripslashes($tm[1])) : '';
                $artist = preg_match('/(?:artist|author|singer)\s*["\']?\s*:\s*["\']([^"\']{1,160})["\']/iu', $obj, $am) ? self::line(stripslashes($am[1])) : '';
                $pic = preg_match('/(?:cover|poster|pic|image|thumb)\s*["\']?\s*:\s*["\']([^"\']{4,500})["\']/iu', $obj, $pm) ? stripslashes($pm[1]) : null;
                $push($um[1], $title, $artist, $pic);
            }
        }

        return $tracks;
    }

    /** Links listed inside Schema.org ItemList / CollectionPage JSON-LD. */
    public function itemListLinks(): array
    {
        $out = [];
        foreach ($this->jsonLd() as $node) {
            $items = $node['itemListElement'] ?? ($node['mainEntity']['itemListElement'] ?? null);
            if (!is_array($items)) continue;
            foreach ($items as $entry) {
                if (!is_array($entry)) continue;
                $item = isset($entry['item']) && is_array($entry['item']) ? $entry['item'] : $entry;
                $raw = is_string($item['url'] ?? null) ? $item['url'] : (is_string($entry['url'] ?? null) ? $entry['url'] : (is_string($item['@id'] ?? null) ? $item['@id'] : null));
                if ($raw === null) continue;
                $url = WebReader::join($this->url, $raw);
                if ($url === null || isset($out[$url])) continue;
                $text = self::ldText($item['name'] ?? $entry['name'] ?? null) ?? '';
                $image = $this->ldImage($item['image'] ?? $entry['image'] ?? null);
                $out[$url] = ['url' => $url, 'text' => mb_substr($text, 0, 200), 'frame' => false, 'picture' => $image !== null, 'image' => $image, 'rel' => ''];
            }
        }
        return array_values($out);
    }

    /** Bandcamp embedded data-tralbum tracklist, when present on the page. */
    public function bandcampTracks(): array
    {
        foreach ($this->dom()->query('//script[@data-tralbum]') as $script) {
            $json = html_entity_decode($script->getAttribute('data-tralbum'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $data = json_decode($json, true);
            if (!is_array($data) || empty($data['trackinfo']) || !is_array($data['trackinfo'])) continue;
            $artist = self::ldText($data['artist'] ?? null);
            $album = self::ldText($data['current']['title'] ?? null);
            $tracks = [];
            foreach ($data['trackinfo'] as $t) {
                if (!is_array($t) || empty($t['file']) || !is_array($t['file'])) continue;
                $urls = [];
                foreach ($t['file'] as $u) {
                    if (is_string($u)) {
                        $joined = WebReader::join($this->url, $u);
                        if ($joined !== null) $urls[] = $joined;
                    }
                }
                if (!$urls) continue;
                $title = self::ldText($t['title'] ?? null) ?? '';
                $tArtist = self::ldText($t['artist'] ?? null) ?? $artist;
                $tracks[] = [
                    'url' => $urls[0],
                    'name' => trim(($tArtist ? "$tArtist - " : '') . $title, ' -') ?: basename((string)parse_url($urls[0], PHP_URL_PATH)),
                    'files' => $urls,
                ];
            }
            if ($tracks) return ['artist' => $artist, 'album' => $album, 'picture' => $this->picture(), 'tracks' => $tracks];
        }
        return [];
    }

    /** The content of the first meta tag among [names]. */
    public function meta(string ...$names): ?string
    {
        foreach ($names as $name) {
            foreach ($this->dom()->query("//meta[@property='$name' or @name='$name' or @itemprop='$name']") as $tag) {
                $value = self::line($tag->getAttribute('content'));
                if ($value !== '') return $value;
            }
        }
        return null;
    }

    /** URL of a <meta http-equiv="refresh"> redirect, if present. */
    public function metaRefresh(): ?string
    {
        foreach ($this->dom()->query("//meta[translate(@http-equiv,'REFRESH','refresh')='refresh'][@content]") as $tag) {
            if (preg_match('/url\s*=\s*["\']?([^"\';\s]+)/i', $tag->getAttribute('content'), $m)) {
                $url = WebReader::join($this->url, $m[1]);
                if ($url !== null && $url !== $this->url) return $url;
            }
        }
        return null;
    }

    public function siteName(): ?string
    {
        return $this->meta('og:site_name', 'application-name');
    }

    /** What the page says it is about, without the site's own name. */
    public function title(): ?string
    {
        $title = $this->meta('og:title', 'twitter:title');
        if ($title === null) foreach ($this->dom()->query('//h1 | //title') as $tag) {
            $title = self::line($tag->textContent);
            if ($title !== '') break;
        }
        if ($title === null || $title === '') return null;
        $site = $this->siteName();
        if ($site !== null) {
            $q = preg_quote($site, '/');
            $title = preg_replace('/\s*[|\-–—»:•]\s*' . $q . '\s*$/iu', '', $title) ?? $title;
            $title = preg_replace('/^\s*' . $q . '\s*[|\-–—»:•]\s*/iu', '', $title) ?? $title;
        }
        return trim($title) ?: null;
    }

    public function describes(): ?string
    {
        return $this->meta('og:description', 'description', 'twitter:description') ?? $this->structuredApp()['about'];
    }

    /**
     * Ranked candidate cover/icon image URLs on the page (best first, up to 6),
     * pre-scored before download so logos, banners, ads and tiny thumbnails drop
     * behind real square covers and app icons.
     *
     * @return string[]
     */
    public function pictures(string $hint = '', bool $square = true): array
    {
        $candidates = [];
        $hintWords = $hint !== '' ? array_filter(SongNames::words($hint), fn ($w) => mb_strlen($w) >= 3) : [];
        $add = function (?string $url, float $base, string $context = '', int $w = 0, int $h = 0) use (&$candidates, $hintWords, $square) {
            $url = $this->unwrapImageUrl($url);
            if ($url === null || $url === '' || preg_match('/\.(?:ico|svg|gif)(?:$|\?)/i', $url)) return;
            $lower = strtolower(rawurldecode($url) . ' ' . $context);
            if (preg_match('/(?:1x1|spacer|blank|pixel|spinner|loading|loader|placeholder|no[-_]?image|default[-_]?(?:thumb|cover|avatar|image)|gravatar)/i', $lower)) return;
            $score = $base;
            if (preg_match('/(?:\/logo|site[-_]?logo|brand[-_]?logo|header[-_]?logo|footer[-_]?logo|watermark|banner|advert|ads\/|promo|telegram|instagram|whatsapp[-_]?channel|subscribe|share[-_]?img|avatar|author)/i', $lower)) {
                $score -= 45;
            }
            if (preg_match('/(?:cover|artwork|album|poster|app[-_]?icon|wp-post-image|featured|thumbnail|icon)/i', $lower)) {
                $score += 12;
            }
            if ($hintWords) {
                $plainCtx = SongNames::plain($context . ' ' . basename((string)parse_url($url, PHP_URL_PATH)));
                $matched = 0;
                foreach (array_slice($hintWords, 0, 5) as $word) {
                    if ($plainCtx !== '' && strpos($plainCtx, $word) !== false) $matched++;
                }
                if ($matched > 0) $score += min(18, $matched * 8);
            }
            // Infer dimensions from explicit attributes or WordPress -WxH suffix.
            if (($w <= 0 || $h <= 0) && preg_match('/-(\d{2,4})x(\d{2,4})\.(?:jpe?g|png|webp)(?:$|\?)/i', $url, $dm)) {
                $w = (int)$dm[1];
                $h = (int)$dm[2];
            }
            if ($w > 0 && $h > 0) {
                $minSide = min($w, $h);
                $ratio = $minSide / max($w, $h);
                if ($minSide < 64) $score -= 35;
                elseif ($minSide >= 240) $score += 8;
                if ($square) {
                    if ($ratio >= 0.82) $score += 14;
                    elseif ($ratio < 0.62) $score -= 22;
                }
            }
            if (!isset($candidates[$url]) || $score > $candidates[$url]) $candidates[$url] = $score;

            // WordPress cropped thumbnail (-150x150.jpg): also consider its uncropped full-res sibling.
            if (preg_match('/^(.+)-\d{2,4}x\d{2,4}(\.(?:jpe?g|png|webp))(\?.*)?$/i', $url, $wm)) {
                $full = $wm[1] . $wm[2] . ($wm[3] ?? '');
                $fullScore = $score + (($w > 0 && min($w, $h) <= 220) ? 10 : 4);
                if (!isset($candidates[$full]) || $fullScore > $candidates[$full]) $candidates[$full] = $fullScore;
            }
        };

        $fromLd = $this->structuredMusic()['picture'] ?? $this->structuredApp()['picture'];
        if ($fromLd !== null) $add($fromLd, 72, 'jsonld cover');
        foreach (['og:image:secure_url' => 70, 'og:image' => 70, 'twitter:image' => 64, 'twitter:image:src' => 62, 'image' => 60] as $meta => $base) {
            $u = $this->meta($meta);
            if ($u !== null) {
                $w = (int)($this->meta('og:image:width') ?? 0);
                $h = (int)($this->meta('og:image:height') ?? 0);
                $add(WebReader::join($this->url, $u), $base, $meta, $w, $h);
            }
        }
        $seen = 0;
        $imgQuery = "//article//img | //main//img | //img[contains(@class,'wp-post-image') or contains(@class,'cover') or contains(@class,'artwork') or contains(@class,'app-icon') or contains(@class,'icon')]";
        foreach ($this->dom()->query($imgQuery) as $img) {
            if (!$img instanceof DOMElement || $this->inFrame($img)) continue;
            $src = $this->source($img);
            if ($src === null) continue;
            $ctx = trim($img->getAttribute('class') . ' ' . $img->getAttribute('id') . ' ' . $img->getAttribute('alt'));
            $w = (int)$img->getAttribute('width');
            $h = (int)$img->getAttribute('height');
            // Check parent <picture><source srcset> and img's own srcset for higher-res variants.
            if ($img->parentNode instanceof DOMElement && strtolower($img->parentNode->nodeName) === 'picture') {
                foreach ($this->dom()->query('./source[@srcset]', $img->parentNode) as $source) {
                    if ($source instanceof DOMElement && ($hi = $this->bestSrcset($source->getAttribute('srcset'))) !== null) {
                        $add(WebReader::join($this->url, $hi), 68, $ctx, $w, $h);
                    }
                }
            }
            foreach (['data-lazy-srcset', 'data-srcset', 'srcset'] as $attr) {
                if (($hi = $this->bestSrcset($img->getAttribute($attr))) !== null) {
                    $add(WebReader::join($this->url, $hi), 67, $ctx, $w, $h);
                }
            }
            $base = $seen === 0 ? 64 : max(44, 60 - $seen * 4);
            $add($src, $base, $ctx, $w, $h);
            if (++$seen >= 8) break;
        }
        if (($icon = $this->icon()) !== null) $add($icon, 42, 'apple-touch-icon');
        if (!$candidates) return [];
        arsort($candidates);
        return array_slice(array_keys($candidates), 0, 6);
    }

    /** The best picture the page shows for itself. */
    public function picture(): ?string
    {
        return $this->pictures($this->title() ?? '', true)[0] ?? null;
    }

    /** The page's icon, the largest it names. */
    public function icon(): ?string
    {
        $best = null;
        $most = 0;
        foreach ($this->dom()->query("//link[contains(@rel,'icon')]") as $tag) {
            $side = preg_match('/(\d+)x\d+/', $tag->getAttribute('sizes'), $m) ? (int)$m[1] : (stripos($tag->getAttribute('rel'), 'apple') !== false ? 180 : 32);
            $url = WebReader::join($this->url, $tag->getAttribute('href'));
            if ($url !== null && $side > $most && !preg_match('/\.(?:ico|svg)(?:$|\?)/i', $url)) [$best, $most] = [$url, $side];
        }
        return $best;
    }

    /**
     * Extracts clean Persian or English song lyrics from dedicated lyric boxes
     * or "متن آهنگ / Lyrics" headings, stripping ads, watermarks and credits.
     */
    public function lyrics(): ?string
    {
        $blocks = [];
        // 1. Explicit lyric containers.
        $query = "//*[contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'lyric')"
            . " or contains(translate(@id,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'lyric')"
            . " or contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'matn')"
            . " or contains(translate(@id,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'matn')"
            . " or contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'song-text')"
            . " or contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'poetry')]";
        foreach ($this->dom()->query($query) as $node) {
            if (!$node instanceof DOMElement || $this->inFrame($node)) continue;
            $text = $this->nodeLines($node);
            if ($text !== '') $blocks[] = $text;
            if (count($blocks) >= 4) break;
        }
        // 2. Headings declaring "متن آهنگ / متن ترانه / تکست آهنگ / Lyrics" followed by sibling paragraphs.
        if (!$blocks) {
            foreach ($this->dom()->query('//h2 | //h3 | //h4 | //article//strong | //article//p | //main//strong | //main//p') as $tag) {
                if (!$tag instanceof DOMElement || $this->inFrame($tag)) continue;
                $head = self::line($tag->textContent);
                if (mb_strlen($head) > 90 || !preg_match('/^(?:متن\s*(?:کامل\s*)?(?:آهنگ|اهنگ|ترانه|موزیک|شعر)|تکست\s*(?:آهنگ|ترانه)|lyrics?\b)/iu', $head)) continue;
                $parts = [];
                $anchor = in_array(strtolower($tag->nodeName), ['strong', 'b', 'span'], true) && $tag->parentNode instanceof DOMElement ? $tag->parentNode : $tag;
                for ($sib = $anchor->nextSibling, $n = 0; $sib !== null && $n < 28; $sib = $sib->nextSibling) {
                    if (!$sib instanceof DOMElement) continue;
                    $name = strtolower($sib->nodeName);
                    if (in_array($name, ['h1', 'h2', 'h3', 'h4', 'form', 'nav', 'aside', 'footer', 'section', 'audio', 'video'], true)) break;
                    $line = $this->nodeLines($sib);
                    if ($line === '') continue;
                    if (preg_match('/^(?:دانلود\s+آهنگ|پخش\s+آنلاین|لینک\s*های\s+دانلود|دیدگاه|نظرات|مطالب\s+مرتبط|آهنگ\s*های\s+مشابه|ارسال\s+به)/iu', $line)) break;
                    $parts[] = $line;
                    $n++;
                }
                if ($parts) {
                    $blocks[] = implode("\n", $parts);
                    break;
                }
            }
        }
        foreach ($blocks as $raw) {
            $clean = self::cleanLyrics($raw);
            if ($clean !== null) return $clean;
        }
        return null;
    }

    /**
     * Inline Persian/English music metadata labels on a song page
     * (single-line labels, musics-fa pipe-separated "شناسنامهٔ قطعه", mybia2music
     * genre/mood badges, musicdel metadata tables, and "کاور آهنگ X از Y" alt text).
     *
     * @return array{artist: ?string, title: ?string, album: ?string, genre: ?string, mood: ?string}
     */
    public function musicCredits(): array
    {
        $out = ['artist' => null, 'title' => null, 'album' => null, 'genre' => null, 'mood' => null];
        $junk = '/^(?:هنرمند\s*ناشناس|هنرمندان\s*مختلف|برخی\s*هنرمندان|ناشناس|نامشخص|unknown|various(?:\s+artists)?|منتشر\s+شده\s+در.*)$/iu';
        $take = function (string $key, string $val, int $max) use (&$out, $junk) {
            if ($out[$key] !== null) return;
            $val = trim(preg_replace('/\s*[|•؛].*$/u', '', $val) ?? $val, " \t\n\r\0\x0B:：-–—«»\"'");
            if ($val === '' || mb_strlen($val) > $max || preg_match($junk, $val)) return;
            $out[$key] = $val;
        };

        $checked = 0;
        foreach ($this->dom()->query('//article//*[self::p or self::li or self::div or self::tr or self::span] | //main//*[self::p or self::li or self::div or self::tr or self::span]') as $node) {
            if (!$node instanceof DOMElement || $this->inFrame($node)) continue;
            $text = self::line($node->textContent);
            if ($text === '' || mb_strlen($text) > 260 || (strpos($text, ':') === false && strpos($text, '：') === false)) continue;
            if (++$checked > 100) break;
            // Strip optional card header ("شناسنامهٔ قطعه: نام آهنگ: ستاره | خواننده: حمید عسکری") and split glued labels ("ژانر: آر اند بیحس و حال: عاشقانه").
            $text = preg_replace('/^شناسنامه(?:ٔ| ی)?\s*(?:قطعه|آهنگ|اثر)\s*[:：]\s*/iu', '', $text) ?? $text;
            $text = preg_replace('/(?<!^)(?=(?:خواننده|هنرمند|نام\s*(?:آهنگ|اهنگ|ترانه|قطعه)|آلبوم|البوم|ژانر|سبک|حس\s*و\s*حال|تاریخ\s*انتشار|تعداد\s*پخش)\s*[:：])/iu', ' | ', $text) ?? $text;
            foreach (preg_split('/\s*[|•؛]\s*/u', $text) ?: [$text] as $part) {
                $part = trim($part);
                if ($part === '' || mb_strlen($part) > 140) continue;
                if (preg_match('/^(?:خواننده|هنرمند|با\s*صدای|artist|singer)\s*[:：]\s*(.+)$/iu', $part, $m)) {
                    $take('artist', $m[1], 80);
                } elseif (preg_match('/^(?:نام\s*(?:آهنگ|اهنگ|ترانه|قطعه)|عنوان|track|song|title)\s*[:：]\s*(.+)$/iu', $part, $m)) {
                    $take('title', $m[1], 100);
                } elseif (preg_match('/^(?:آلبوم|البوم|album)\s*[:：]\s*(.+)$/iu', $part, $m)) {
                    $take('album', $m[1], 80);
                } elseif (preg_match('/^(?:سبک|ژانر|genre|style)\s*[:：]\s*(.+)$/iu', $part, $m)) {
                    $take('genre', $m[1], 50);
                } elseif (preg_match('/^(?:حس\s*و\s*حال|حال\s*و\s*هوا|مود|mood)\s*[:：]\s*(.+)$/iu', $part, $m)) {
                    $take('mood', $m[1], 50);
                }
            }
        }

        // Metadata tables (e.g. musicdel.ir: <th>خواننده</th><th>آهنگ</th><th>مدت</th>).
        if ($out['artist'] === null || $out['title'] === null) {
            foreach ($this->dom()->query('//table') as $table) {
                if (!$table instanceof DOMElement || $this->inFrame($table)) continue;
                $rows = $this->dom()->query('.//tr', $table);
                if ($rows->length < 2) continue;
                $headers = [];
                foreach ($this->dom()->query('./th|./td', $rows->item(0)) as $i => $cell) {
                    $headers[$i] = self::line($cell->textContent);
                }
                if (!$headers) continue;
                $cells = [];
                foreach ($this->dom()->query('./td|./th', $rows->item(1)) as $i => $cell) {
                    $cells[$i] = self::line($cell->textContent);
                }
                foreach ($headers as $i => $h) {
                    $val = $cells[$i] ?? '';
                    if ($val === '') continue;
                    if (preg_match('/^(?:خواننده|هنرمند|artist|singer)$/iu', $h)) $take('artist', $val, 80);
                    elseif (preg_match('/^(?:آهنگ|اهنگ|نام\s*آهنگ|ترانه|عنوان|song|track|title)$/iu', $h)) $take('title', $val, 100);
                    elseif (preg_match('/^(?:آلبوم|البوم|album)$/iu', $h)) $take('album', $val, 80);
                    elseif (preg_match('/^(?:سبک|ژانر|genre)$/iu', $h)) $take('genre', $val, 50);
                }
            }
        }

        // Cover alt captions ("کاور آهنگ چشمای ایرونی از آرتا – Arta Cheshmaye Iruni", "کاور آهنگ ستاره از حمید عسکری").
        if ($out['artist'] === null || $out['title'] === null) {
            foreach ($this->dom()->query('//article//img[@alt] | //main//img[@alt] | //img[contains(@alt,"کاور") or contains(@alt,"پوستر")]') as $img) {
                if (!$img instanceof DOMElement || $this->inFrame($img)) continue;
                $alt = self::line($img->getAttribute('alt'));
                if ($alt === '' || mb_strlen($alt) > 180) continue;
                if (preg_match('/^(?:کاور|پوستر|عکس)\s+(?:آهنگ|اهنگ|ترانه|موزیک)\s+(.+?)\s+از\s+([^–—|•]+?)(?:\s*[–—|•].*)?$/iu', $alt, $m)) {
                    $take('title', $m[1], 100);
                    $take('artist', $m[2], 80);
                    break;
                }
            }
        }

        return $out;
    }

    /** Explains why a music page legitimately offers no downloadable audio (coming soon, members-only, or copyright-restricted). */
    public function musicRestriction(): ?string
    {
        $text = '';
        foreach ($this->dom()->query('//article | //main') as $node) {
            if ($node instanceof DOMElement) $text .= ' ' . self::line($node->textContent);
        }
        if ($text === '') $text = self::line(strip_tags(substr($this->body, 0, 12000)));
        if (preg_match('/(?:این\s+(?:آلبوم|آهنگ|صفحه)\s+)?فقط\s+برای\s+کاربران\s+عضو|برای\s+(?:شنیدن|دانلود).{0,40}وارد\s+حساب\s+کاربری/iu', $text)) {
            return 'این صفحه فقط برای کاربران عضو سایت در دسترس است';
        }
        if (preg_match('/پخش\s+و\s+دانلود\s+محدود\s+است|به\s+دلیل\s+(?:حق\s+)?کپی\s*رایت|لینک\s+دانلود\s+حذف\s+شد/iu', $text)) {
            return 'پخش و دانلود این آهنگ در سایت منبع محدود شده است';
        }
        if (preg_match('/ب[هه‌][\x{200C}\s]*زودی\s+منتشر\s+می[\x{200C}\s]*شود|پخش\s+ب[هه‌][\x{200C}\s]*زودی|در\s+انتظار\s+پخش/iu', $text)) {
            return 'این آهنگ هنوز منتشر نشده است (به‌زودی / در انتظار پخش)';
        }
        return null;
    }

    /** Clean body paragraphs (excluding nav/footer/comments/download boxes) for extractive summaries. */
    public function paragraphs(int $limit = 6): array
    {
        $out = [];
        foreach ($this->dom()->query('//article//p | //main//p | //div[contains(@class,"content") or contains(@class,"description") or contains(@class,"entry")]//p') as $p) {
            if (!$p instanceof DOMElement || $this->inFrame($p)) continue;
            $text = self::line($p->textContent);
            if (mb_strlen($text) < 35 || mb_strlen($text) > 900) continue;
            if (preg_match('/^(?:دانلود\s+با\s+کیفیت|لینک\s+مستقیم|حجم\s+فایل|نسخه\s+اندروید|پسورد\s+فایل|کد\s+مخفی|برای\s+نصب)/iu', $text)) continue;
            $out[] = $text;
            if (count($out) >= $limit) break;
        }
        return array_values(array_unique($out));
    }

    /** Preserves visual line breaks (<br>, <p>, <div>) inside one DOM node without loading external entities. */
    private function nodeLines(DOMElement $node): string
    {
        $html = $node->ownerDocument->saveHTML($node);
        if (!is_string($html) || $html === '') return '';
        $html = preg_replace('/<(?:script|style|noscript|audio|video|button|form)\b[^>]*>.*?<\/(?:script|style|noscript|audio|video|button|form)>/is', '', $html) ?? $html;
        $html = preg_replace('/<br\s*\/?>|<\/(?:p|div|li|h[1-6])>/i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim($text);
    }

    /** Normalizes Arabic Presentation Forms-A/B (e.g. musicdel.ir lyrics) into standard Unicode Persian/Arabic characters. */
    public static function normalizePresentation(string $text): string
    {
        if (!preg_match('/[\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFC}]/u', $text)) return $text;
        if (class_exists(\Normalizer::class)) {
            $norm = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if (is_string($norm) && $norm !== '') return strtr($norm, ['ي' => 'ی', 'ك' => 'ک']);
        }
        return $text;
    }

    /** Filters site ads/credits out of raw lyrics text and verifies poetic multi-line structure. */
    private static function cleanLyrics(string $raw): ?string
    {
        $raw = self::normalizePresentation($raw);
        $lines = [];
        foreach (preg_split('/\R/u', $raw) ?: [] as $line) {
            $line = trim(preg_replace('/[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+/u', ' ', $line) ?? '');
            $line = trim(str_replace(['♬', '♪', '♫', '♩', '♭', '♯', '🎵', '🎶', '●', '•', '•••', '---', '─', '┤', '├', '═', '━', '★', '☆', '◆', '◇', '▪', '▫', '❤', '❤️'], ' ', $line));
            $line = trim(preg_replace('/\s{2,}/u', ' ', $line) ?? '');
            if ($line === '') {
                if ($lines && end($lines) !== '') $lines[] = '';
                continue;
            }
            if (mb_strlen($line) > 130) continue;
            if (preg_match('/(?:https?:\/\/|www\.|t\.me\/|@[a-z0-9_]{3,}|کانال\s+تلگرام|دانلود\s+آهنگ|پخش\s+آنلاین|لینک\s+مستقیم|تنظیم(?:\s+قطعه)?\s*[:：]|ملودی\s*[:：]|ترانه[\x{200C} ]?سرا\s*[:：]|آهنگساز\s*[:：]|نوازنده\s*[:：]|گیتار\s*[:：]|شعر\s*[:：]|کاور\s*[:：]|میکس\s*(?:و\s*مستر)?\s*[:：]|مسترینگ\s*[:：]|منبع\s*[:：]|متن\s+(?:آهنگ|ترانه)|نمایش\s+کامل\s+متن|کارت\s+شعر|متن\s+این\s+آهنگ\s+مشکلی|lyrics?\s*[:：]?$)/iu', $line)) {
                continue;
            }
            $lines[] = $line;
            if (count($lines) >= 140) break;
        }
        while ($lines && end($lines) === '') array_pop($lines);
        $nonEmpty = array_values(array_filter($lines, fn ($l) => $l !== ''));
        if (count($nonEmpty) < 4) return null;
        $joined = implode("\n", $lines);
        if (mb_strlen($joined) < 40) return null;
        return mb_substr($joined, 0, 6000);
    }

    /** Artist or singer names mentioned explicitly by structured data or artist links on the page. */
    public function artists(): array
    {
        $found = [];
        $push = function (string $raw) use (&$found) {
            $text = self::line($raw);
            $text = preg_replace('/^(?:دانلود\s+)?(?:تمام\s+|همه(?:[\x{200C} ]?ی)?\s+|کاملترین\s+|آرشیو\s+)?(?:فول[\x{200C} ]?آلبوم\s+|آهنگ[\x{200C} ]?های\s+(?:دیگر\s+|جدید\s+)?|اهنگ[\x{200C} ]?های\s+(?:دیگر\s+|جدید\s+)?|موزیک[\x{200C} ]?های\s+|نوحه[\x{200C} ]?های\s+|مداحی[\x{200C} ]?های\s+|ترانه[\x{200C} ]?های\s+)/iu', '', $text) ?? $text;
            $text = preg_replace('/\s*[\d۰-۹]+\s*(?:آهنگ|اهنگ|ترانه|قطعه|موزیک)\s*$/u', '', $text) ?? $text;
            $text = trim($text, " \t\n\r\0\x0B-–—:•|");
            if ($text === '' || mb_strlen($text) < 2 || mb_strlen($text) > 60) return;
            if (preg_match('/^(?:آهنگ\s*(?:جدید|شاد|غمگین|عاشقانه|کردی|ترکی|لری|محلی|خارجی|ترند.*)|ترند\s*اینستا.*|هنرمندان\s*مختلف|برخی\s*هنرمندان|هنرمند\s*ناشناس|دانلود\s*آهنگ)$/iu', $text)) return;
            $found[] = $text;
        };
        $music = $this->structuredMusic();
        if ($music['artist'] !== null) $push($music['artist']);
        foreach ($this->dom()->query("//a[contains(@href,'/singer/') or contains(@href,'/singers/') or contains(@href,'/artist/') or contains(@href,'/artists/') or contains(@href,'/khanandeh/') or contains(@href,'/musician/') or contains(@href,'/vocalist/') or contains(@class,'artist') or contains(@class,'singer') or @itemprop='byArtist']") as $tag) {
            if ($this->inFrame($tag)) continue;
            $push($tag->textContent);
        }
        return array_values(array_unique($found));
    }

    /** Categories, tags and the like: the words that place the page among others. */
    public function words(): array
    {
        $words = $this->structuredMusic()['words'];
        foreach ($this->jsonLd() as $node) {
            if (!in_array('breadcrumblist', self::ldTypes($node), true)) continue;
            foreach ((array)($node['itemListElement'] ?? []) as $step) {
                $t = is_array($step) ? self::ldText($step['name'] ?? ($step['item']['name'] ?? null)) : null;
                if ($t !== null) $words[] = $t;
            }
        }
        foreach ($this->dom()->query("//meta[@property='article:section' or @property='article:tag' or @name='keywords']") as $tag) {
            foreach (preg_split('/[,،;|]/u', $tag->getAttribute('content')) ?: [] as $word) $words[] = $word;
        }
        foreach ($this->dom()->query("//a[contains(concat(' ',normalize-space(@rel),' '),' tag ') or contains(@rel,'category')] | //*[@itemprop='genre']") as $tag) $words[] = $tag->textContent;
        foreach ($this->dom()->query("//*[contains(@class,'breadcrumb') or contains(@class,'post-categories') or contains(@class,'cat-links') or contains(@class,'cats') or contains(@class,'post-tags') or contains(@class,'tag-links') or contains(@class,'genre')]//a") as $tag) $words[] = $tag->textContent;
        $words = array_filter(array_map([self::class, 'line'], $words), fn ($w) => $w !== '' && mb_strlen($w) <= 60);
        return array_slice(array_values(array_unique($words)), 0, 50);
    }

    // ── Where it leads ─────────────────────────────────────────────────────

    /**
     * Every link once, in the page's order.
     *
     * @return array<int, array{url: string, text: string, frame: bool, picture: bool, image: ?string, rel: string}>
     */
    public function links(): array
    {
        if ($this->linked !== null) return $this->linked;
        $found = [];
        foreach ($this->dom()->query('//a[@href]') as $tag) {
            $url = WebReader::join($this->url, $tag->getAttribute('href'));
            if ($url === null) continue;
            $text = self::line($tag->textContent);
            $image = $this->dom()->query('.//img', $tag)->item(0);
            if ($text === '') $text = self::line($tag->getAttribute('title') ?: $tag->getAttribute('aria-label') ?: ($image instanceof DOMElement ? $image->getAttribute('alt') : ''));
            $link = ['url' => $url, 'text' => mb_substr($text, 0, 200), 'frame' => $this->inFrame($tag), 'dlbox' => $this->inDownloadBox($tag), 'picture' => $image !== null,
                'image' => $image instanceof DOMElement ? $this->source($image) : null, 'rel' => strtolower($tag->getAttribute('rel'))];
            if (!isset($found[$url])) {
                $found[$url] = $link;
                continue;
            }
            // The same address again: a picture and its caption are one link.
            if (mb_strlen($link['text']) > mb_strlen($found[$url]['text'])) $found[$url]['text'] = $link['text'];
            $found[$url]['picture'] = $found[$url]['picture'] || $link['picture'];
            $found[$url]['image'] = $found[$url]['image'] ?? $link['image'];
            $found[$url]['frame'] = $found[$url]['frame'] && $link['frame'];
            $found[$url]['dlbox'] = $found[$url]['dlbox'] || $link['dlbox'];
        }
        return $this->linked = array_values($found);
    }

    /** Semantic post/item card links from JSON-LD ItemList, headings, titled links, or compact image cards. */
    public function cardLinks(): array
    {
        $site = WebReader::site($this->url);
        $found = [];
        foreach ($this->itemListLinks() as $link) {
            if (WebReader::site($link['url']) === $site && $link['url'] !== $this->url) $found[$link['url']] = $link;
        }
        $query = "//h1//a[@href] | //h2//a[@href] | //h3//a[@href] | //h4//a[@href]"
            . " | //a[@href][.//h1 or .//h2 or .//h3 or .//h4]"
            . " | //a[@href][contains(@class,'post-title') or contains(@class,'entry-title') or contains(@class,'app-title') or contains(@class,'item-title') or contains(@class,'card-title') or contains(@class,'song-title') or contains(@class,'track-title')]";
        foreach ($this->dom()->query($query) as $tag) {
            if (!$tag instanceof DOMElement || $this->inFrame($tag)) continue;
            $url = WebReader::join($this->url, $tag->getAttribute('href'));
            if ($url === null || $url === $this->url || WebReader::site($url) !== $site || isset($found[$url])) continue;
            $rel = strtolower($tag->getAttribute('rel'));
            if (preg_match('/\b(?:tag|category|prev|next)\b/', $rel)) continue;
            $heading = $this->dom()->query('.//h1 | .//h2 | .//h3 | .//h4', $tag)->item(0);
            $text = self::line($heading ? $heading->textContent : $tag->textContent) ?: self::line($tag->getAttribute('title') ?: $tag->getAttribute('aria-label'));
            $image = $this->cardImage($tag);
            if ($text === '' && $image === null) continue;
            $found[$url] = ['url' => $url, 'text' => mb_substr($text, 0, 200), 'frame' => false, 'picture' => $image !== null, 'image' => $image, 'rel' => $rel];
        }
        // Fallback for compact ranked charts / grids (e.g. "Most Downloaded" lists without <h2>/<h3> tags).
        if (count($found) < 2) {
            $boxQuery = "//article[.//img and .//a[@href]] | //li[.//img and .//a[@href]] | //tr[.//img and .//a[@href]]"
                . " | //div[(contains(@class,'item') or contains(@class,'card') or contains(@class,'post') or contains(@class,'app') or contains(@class,'game') or contains(@class,'entry') or contains(@class,'song') or contains(@class,'track') or contains(@class,'row')) and .//img and .//a[@href]]";
            foreach ($this->dom()->query($boxQuery) as $box) {
                if (!$box instanceof DOMElement || $this->inFrame($box)) continue;
                $boxName = strtolower($box->nodeName);
                if ($boxName === 'div' && $this->dom()->query('.//article | .//li', $box)->length > 0) continue;
                $anchors = $this->dom()->query('.//a[@href]', $box);
                $uniqueUrls = [];
                $best = null;
                foreach ($anchors as $a) {
                    if (!$a instanceof DOMElement) continue;
                    $u = WebReader::join($this->url, $a->getAttribute('href'));
                    if ($u === null || $u === $this->url || WebReader::site($u) !== $site) continue;
                    $uniqueUrls[$u] = true;
                    if (count($uniqueUrls) > 4) {
                        $best = null;
                        break;
                    }
                    $rel = strtolower($a->getAttribute('rel'));
                    if (preg_match('/\b(?:tag|category|prev|next)\b/', $rel)) continue;
                    if (preg_match('#/(?:cat|category|categories|tag|tags|author|page|comments?)(?:/|$|\?)#i', $u)) continue;
                    $img = $this->dom()->query('.//img', $a)->item(0);
                    $txt = self::line($a->textContent) ?: self::line($a->getAttribute('title') ?: $a->getAttribute('aria-label') ?: ($img instanceof DOMElement ? $img->getAttribute('alt') : ''));
                    if ($best === null || mb_strlen($txt) > mb_strlen($best['text'])) {
                        $best = ['url' => $u, 'text' => $txt, 'rel' => $rel];
                    }
                }
                if ($best === null || $best['text'] === '' || isset($found[$best['url']])) continue;
                $img = $this->dom()->query('.//img', $box)->item(0);
                $image = $img instanceof DOMElement ? $this->source($img) : null;
                if ($image === null) continue;
                $found[$best['url']] = ['url' => $best['url'], 'text' => mb_substr($best['text'], 0, 200), 'frame' => false, 'picture' => true, 'image' => $image, 'rel' => $best['rel']];
            }
        }
        return array_values($found);
    }

    /** Finds the thumbnail image belonging to one card link without crossing into sibling cards. */
    private function cardImage(DOMElement $tag): ?string
    {
        $own = $this->dom()->query('.//img', $tag)->item(0);
        if ($own instanceof DOMElement && ($src = $this->source($own)) !== null) return $src;
        for ($parent = $tag->parentNode, $i = 0; $i < 4 && $parent instanceof DOMElement; $i++, $parent = $parent->parentNode) {
            $name = strtolower($parent->nodeName);
            if (in_array($name, ['body', 'html', 'main', 'ul', 'ol', 'table', 'section'], true)) break;
            $img = $this->dom()->query('.//img', $parent)->item(0);
            if ($img instanceof DOMElement && ($src = $this->source($img)) !== null) return $src;
            if (in_array($name, ['article', 'li', 'tr'], true)) break;
        }
        return null;
    }

    /** @var array<int, array{url: string, text: string, frame: bool}> */
    private array $encodedActions = [];
    private bool $encodedScanned = false;

    /**
     * Non-<a> clickable download targets: <button data-url>, <a data-download>, <form action>, onclick redirects,
     * plus non-extension download URLs decoded from obfuscated #secure-json / Base64 download boxes.
     *
     * @return array<int, array{url: string, text: string, frame: bool}>
     */
    public function actions(): array
    {
        if (!$this->encodedScanned) {
            $this->encodedFiles(['apk', 'exe', 'msi'], '(?:apk|exe|msi)', static function () {});
        }
        $found = [];
        $add = function (?string $url, string $text, bool $frame) use (&$found) {
            if ($url === null || $url === $this->url || isset($found[$url])) return;
            $found[$url] = ['url' => $url, 'text' => mb_substr($text, 0, 200), 'frame' => $frame];
        };
        foreach ($this->encodedActions as $ea) {
            $add($ea['url'], $ea['text'], $ea['frame']);
        }
        foreach ($this->dom()->query('//*[@data-url or @data-href or @data-download or @data-link or @data-file or @data-download-url or @onclick]') as $tag) {
            if (!$tag instanceof DOMElement) continue;
            $frame = $this->inFrame($tag);
            $text = $this->around($tag);
            foreach (['data-url', 'data-href', 'data-download', 'data-link', 'data-file', 'data-download-url'] as $attr) {
                $val = trim($tag->getAttribute($attr));
                if ($val !== '' && (preg_match('#^(?:https?:)?//#i', $val) || $val[0] === '/')) {
                    $add(WebReader::join($this->url, $val), $text, $frame);
                }
            }
            $onclick = $tag->getAttribute('onclick');
            if ($onclick !== '' && preg_match('/(?:location(?:\.href)?\s*=|window\.open\s*\(|location\.replace\s*\()\s*["\']([^"\']+)["\']/i', $onclick, $m)) {
                $add(WebReader::join($this->url, $m[1]), $text, $frame);
            }
        }
        foreach ($this->dom()->query('//form[@action]') as $form) {
            if (!$form instanceof DOMElement || $this->inFrame($form)) continue;
            if (strtolower($form->getAttribute('method') ?: 'get') !== 'get') continue;
            $text = self::line($form->textContent);
            if (!preg_match('/دانلود|دریافت|download|get|apk|exe|msi|mp3/iu', $text)) continue;
            $action = WebReader::join($this->url, $form->getAttribute('action'));
            if ($action === null) continue;
            $fields = [];
            foreach ($this->dom()->query(".//input[@type='hidden'][@name]", $form) as $hidden) {
                if ($hidden instanceof DOMElement) $fields[$hidden->getAttribute('name')] = $hidden->getAttribute('value');
            }
            if ($fields) $action .= (strpos($action, '?') === false ? '?' : '&') . http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
            $add($action, $text, false);
        }
        // Inline JS auto-redirects used by countdown/interstitial download pages.
        if (preg_match_all('/(?:window\.)?location(?:\.href)?\s*=\s*["\']((?:https?:|\/)[^"\']+)["\']|location\.replace\(\s*["\']((?:https?:|\/)[^"\']+)["\']\s*\)/i', $this->body, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $raw = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
                if ($raw !== '' && preg_match('/\.(?:apk|exe|msi|mp3|m4a)(?:$|\?)|(?:download|dl|get|file)/i', $raw)) {
                    $add(WebReader::join($this->url, str_replace('\\/', '/', $raw)), 'download', false);
                }
            }
        }
        return array_values($found);
    }

    /** Where a picture really is: many pages load theirs late and name a blank one first. */
    private function source(DOMElement $image): ?string
    {
        foreach (['data-src', 'data-lazy-src', 'data-original', 'data-lazy', 'data-echo', 'src'] as $name) {
            $value = trim($image->getAttribute($name));
            if ($value !== '' && strncmp($value, 'data:', 5) !== 0 && !preg_match('/(?:placeholder|spacer|blank|transparent|1x1)\.(?:gif|png|svg|jpg)/i', $value)) {
                return $this->unwrapImageUrl(WebReader::join($this->url, $value));
            }
        }
        foreach (['data-lazy-srcset', 'data-srcset', 'srcset'] as $name) {
            $best = $this->bestSrcset($image->getAttribute($name));
            if ($best !== null) return $this->unwrapImageUrl(WebReader::join($this->url, $best));
        }
        return null;
    }

    /** Highest-resolution non-data URL from an HTML srcset attribute. */
    private function bestSrcset(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') return null;
        $best = null;
        $maxW = -1.0;
        foreach (explode(',', $value) as $part) {
            $tokens = preg_split('/\s+/', trim($part)) ?: [];
            if (empty($tokens[0]) || strncmp($tokens[0], 'data:', 5) === 0) continue;
            $w = 0.0;
            if (isset($tokens[1])) {
                if (preg_match('/^(\d+)w$/i', $tokens[1], $m)) $w = (float)$m[1];
                elseif (preg_match('/^(\d+(?:\.\d+)?)x$/i', $tokens[1], $m)) $w = (float)$m[1] * 100.0;
            }
            if ($w >= $maxW) [$best, $maxW] = [$tokens[0], $w];
        }
        return $best;
    }

    private function inDownloadBox(DOMElement $tag): bool
    {
        for ($node = $tag, $i = 0; $i < 8 && $node instanceof DOMElement; $i++, $node = $node->parentNode) {
            $name = strtolower($node->nodeName);
            if (in_array($name, ['body', 'html', 'main', 'article'], true)) break;
            $attrs = strtolower($node->getAttribute('class') . ' ' . $node->getAttribute('id'));
            if ($attrs !== ' ' && preg_match('/(?:download[-_]?box|downloadbox|download[-_]?links|download[-_]?center|dl[-_]?box|dlbox|dl[-_]?links|secure-json)/i', $attrs)) {
                return true;
            }
        }
        return false;
    }

    private function inFrame(DOMElement $tag): bool
    {
        $node = $tag;
        $sawHeader = false;
        for ($i = 0; $i < 16 && $node instanceof DOMElement; $i++, $node = $node->parentNode) {
            $name = strtolower($node->nodeName);
            $role = strtolower($node->getAttribute('role'));
            if (in_array($name, ['nav', 'footer', 'aside'], true) || in_array($role, ['navigation', 'banner', 'contentinfo', 'complementary'], true)) return true;
            $attrs = $node->getAttribute('class') . ' ' . $node->getAttribute('id');
            if ($attrs !== ' ' && preg_match(self::FRAME, $attrs)) return true;
            // A <header> inside <article>/<main> is the card's own title, not site chrome; keep checking ancestors above it.
            if ($name === 'article' || $name === 'main' || $role === 'main') {
                $sawHeader = false;
                continue;
            }
            if ($name === 'header') {
                $sawHeader = true;
                continue;
            }
            if (in_array($name, ['body', 'html'], true)) return $sawHeader;
        }
        return $sawHeader;
    }

    /** Feeds the page points at, except those of comments. */
    public function feeds(): array
    {
        $feeds = [];
        foreach ($this->dom()->query("//link[@rel='alternate'][contains(@type,'rss') or contains(@type,'atom')]") as $tag) {
            $url = WebReader::join($this->url, $tag->getAttribute('href'));
            if ($url !== null && !preg_match('#/comments?/|/wp-json/#i', $url)) $feeds[] = $url;
        }
        return array_values(array_unique($feeds));
    }

    /** The link to the next listing page (or specifically page [number]), when the HTML names one. */
    public function nextPage(int $number = 2): ?string
    {
        $site = WebReader::site($this->url);
        foreach ($this->dom()->query("//link[@rel='next'][@href] | //a[contains(concat(' ',normalize-space(@rel),' '),' next ')][@href]") as $tag) {
            $url = WebReader::join($this->url, $tag->getAttribute('href'));
            if ($url !== null && $url !== $this->url && WebReader::site($url) === $site) return $url;
        }
        $wanted = (string)$number;
        $persian = strtr($wanted, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
        foreach ($this->dom()->query("//*[contains(@class,'paginat') or contains(@class,'pager') or contains(@class,'nav-links') or contains(@class,'wp-pagenavi') or @role='navigation']//a[@href]") as $tag) {
            $url = WebReader::join($this->url, $tag->getAttribute('href'));
            if ($url === null || $url === $this->url || WebReader::site($url) !== $site) continue;
            $text = self::line($tag->textContent);
            $cls = strtolower($tag->getAttribute('class'));
            if ($text === $wanted || $text === $persian || preg_match('/\bnext\b/i', $cls) || preg_match('/^(?:بعدی|صفحه بعد|بعد|next|older|»|›)$/iu', $text)) {
                return $url;
            }
        }
        return null;
    }

    /** Where the site's own search form sends a query: [address, name of the field, other fields]. */
    public function searchForm(): ?array
    {
        foreach ($this->dom()->query('//form') as $form) {
            if (strtolower($form->getAttribute('method') ?: 'get') !== 'get') continue;
            foreach ($this->dom()->query('.//input[@name]', $form) as $input) {
                if (!$input instanceof DOMElement) continue;
                $type = strtolower($input->getAttribute('type') ?: 'text');
                if (!in_array($type, ['text', 'search'], true)) continue;
                $name = $input->getAttribute('name');
                $hint = $input->getAttribute('placeholder') . ' ' . $input->getAttribute('aria-label');
                $ok = $type === 'search'
                    || preg_match('/^(?:s|q|query|search|keyword|word|term|story|text|k|search_query|searchword|find|str)$/i', $name)
                    || preg_match('/جست[\x{200C} ]?جو|search|find/iu', $hint);
                if (!$ok) continue;
                $fields = [];
                foreach ($this->dom()->query(".//input[@type='hidden'][@name]", $form) as $hidden) {
                    if ($hidden instanceof DOMElement) $fields[$hidden->getAttribute('name')] = $hidden->getAttribute('value');
                }
                $action = $form->getAttribute('action');
                $url = $action === '' ? $this->url : WebReader::join($this->url, $action);
                if ($url !== null) return [$url, $name, $fields];
            }
        }
        return null;
    }

    // ── Files it offers ────────────────────────────────────────────────────

    /**
     * AJAX download-box endpoints embedded in download containers (e.g. WordPress
     * themes using data-post-id / data-post-version, data-download-api, or Farsroid post IDs).
     *
     * @return string[]
     */
    public function downloadBoxUrls(): array
    {
        $urls = [];
        $root = WebReader::root($this->url);
        foreach ($this->dom()->query('//*[@data-download-api or @data-ajax-url or @data-api-url]') as $tag) {
            if (!$tag instanceof DOMElement || $this->inFrame($tag)) continue;
            $ctx = strtolower($tag->getAttribute('class') . ' ' . $tag->getAttribute('id'));
            if ($ctx !== ' ' && !preg_match('/download|dl|box|link|file|release|app/i', $ctx) && !$tag->hasAttribute('data-download-api')) continue;
            foreach (['data-download-api', 'data-ajax-url', 'data-api-url'] as $attr) {
                $val = trim($tag->getAttribute($attr));
                if ($val === '') continue;
                $u = WebReader::join($this->url, $val);
                if ($u !== null) $urls[$u] = true;
            }
        }
        foreach ($this->dom()->query('//*[@data-post-id or @data-postid]') as $tag) {
            if (!$tag instanceof DOMElement || $this->inFrame($tag)) continue;
            $ctx = strtolower($tag->getAttribute('class') . ' ' . $tag->getAttribute('id'));
            if (!preg_match('/download|dl-?box|dl-?link|dl-?center/i', $ctx)) continue;
            $postId = trim($tag->getAttribute('data-post-id') ?: $tag->getAttribute('data-postid'));
            if (!ctype_digit($postId)) continue;
            $ver = trim($tag->getAttribute('data-post-version') ?: $tag->getAttribute('data-version'));
            $u = "$root/api/download-box/?post_id=$postId" . ($ver !== '' ? '&post_version=' . rawurlencode($ver) : '');
            $urls[$u] = true;
        }
        // Farsroid WordPress fallback when post_id lives in shortlink / article#post-N / body.postid-N.
        if (!$urls && stripos(WebReader::site($this->url), 'farsroid') !== false) {
            $postId = null;
            foreach ($this->dom()->query("//link[@rel='shortlink'][@href]") as $sl) {
                if ($sl instanceof DOMElement && preg_match('/[?&]p=(\d+)/', $sl->getAttribute('href'), $m)) {
                    $postId = $m[1];
                    break;
                }
            }
            if ($postId === null && preg_match('/\bpostid-(\d+)\b|<article[^>]+id=["\']post-(\d+)["\']/i', $this->body, $m)) {
                $postId = $m[1] !== '' ? $m[1] : ($m[2] ?? null);
            }
            if ($postId !== null && ctype_digit($postId)) {
                $ver = $this->appVersion();
                $urls["$root/api/download-box/?post_id=$postId" . ($ver !== null ? '&post_version=' . rawurlencode($ver) : '')] = true;
            }
        }
        return array_slice(array_keys($urls), 0, 4);
    }

    /**
     * Files whose name ends in one of [endings], wherever the page mentions
     * them: links, players, structured data, Base64-obfuscated boxes, and scripts.
     *
     * @return array<int, array{url: string, text: string, frame: bool}>
     */
    public function files(array $endings): array
    {
        $ending = '(?:' . implode('|', $endings) . ')';
        $found = [];
        $add = function (?string $url, string $text, bool $frame) use (&$found, $ending) {
            if ($url === null) return;
            $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
            $matches = (bool)preg_match("/\.$ending\$/i", $path);
            if (!$matches) {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
                foreach (['file', 'filename', 'name', 'download', 'f'] as $qk) {
                    if (is_string($q[$qk] ?? null) && preg_match("/\.$ending\$/i", rawurldecode($q[$qk]))) {
                        $matches = true;
                        break;
                    }
                }
            }
            if (!$matches) return;
            $frame = $frame && ($found[$url]['frame'] ?? true);
            if (!isset($found[$url]) || ($found[$url]['text'] === '' && $text !== '')) $found[$url] = ['url' => $url, 'text' => mb_substr($text, 0, 200)];
            $found[$url]['frame'] = $frame;
        };
        foreach ($this->dom()->query('//*[@*]') as $tag) {
            if (!$tag instanceof DOMElement) continue;
            $inFrame = null;
            foreach ($tag->attributes as $attribute) {
                $val = $attribute->value;
                if (!preg_match("/\.$ending\b/i", $val)) continue;
                $inFrame = $inFrame ?? $this->inFrame($tag);
                if (stripos($attribute->name, 'on') === 0 || strpos($val, "'") !== false || strpos($val, '"') !== false) {
                    if (preg_match_all('/["\']([^"\']+?\.' . $ending . '(?:\?[^"\']*)?)["\']/iu', $val, $quoted)) {
                        foreach ($quoted[1] as $raw) $add(WebReader::join($this->url, str_replace('\\/', '/', $raw)), $this->around($tag), $inFrame);
                        continue;
                    }
                }
                $add(WebReader::join($this->url, $val), $this->around($tag), $inFrame);
            }
        }
        foreach ($this->structuredMusic()['files'] as $u) $add($u, '', false);
        foreach ($this->structuredApp()['files'] as $u) $add($u, '', false);
        $hyd = $this->hydrationData();
        if (array_intersect($endings, ['mp3', 'm4a'])) {
            foreach ($hyd['audio'] as $u) $add($u, '', false);
        }
        if (array_intersect($endings, ['apk', 'exe', 'msi'])) {
            foreach ($hyd['installers'] as $u) $add($u, '', false);
        }
        if (($refresh = $this->metaRefresh()) !== null) $add($refresh, '', false);

        // Obfuscated download boxes (e.g. Farsroid #secure-json [data-j], data-b64, atob(...)).
        $this->encodedFiles($endings, $ending, $add);

        // Players and download widgets are often configured in scripts; keep query tokens and allow spaces inside quotes.
        if (preg_match_all('~(["\'])((?:https?:(?:\\\\{1,2}/|/){2}|//|/)[^"\'<>\r\n]+?\.' . $ending . '(?:\?[^"\'<>\r\n]*)?)\1~iu', $this->body, $quoted)) {
            foreach ($quoted[2] as $raw) {
                $url = WebReader::join($this->url, str_replace(['\\\\/', '\\/'], '/', $raw));
                if ($url !== null && !isset($found[$url])) $add($url, '', false);
            }
        }
        if (preg_match_all('~https?:(?:\\\\{1,2}/|/){2}[^\s"\'<>]+?\.' . $ending . '(?:\?[^\s"\'<>]*)?~iu', $this->body, $all)) {
            foreach ($all[0] as $raw) {
                $url = WebReader::join($this->url, str_replace(['\\\\/', '\\/'], '/', $raw));
                if ($url !== null && !isset($found[$url])) $add($url, '', false);
            }
        }
        return array_values($found);
    }

    /** Whether the page offers Android split-APK containers (.xapk, .apks, .apkm) in links, scripts, or #secure-json. */
    public function bundleFiles(): array
    {
        return $this->files(['xapk', 'apks', 'apkm']);
    }

    /** Decodes chunked or single Base64 JSON/HTML/URL payloads hidden in DOM attributes, #secure-json, or inline atob(). */
    private function encodedFiles(array $endings, string $ending, callable $add): void
    {
        $this->encodedScanned = true;
        $seen = [];
        $decode = function (string $b64, bool $frame, string $fallbackText = '') use ($endings, $ending, $add, &$seen) {
            $b64 = rawurldecode(preg_replace('/\s+/', '', $b64) ?? '');
            $len = strlen($b64);
            if ($len < 16 || $len > 524288 || isset($seen[$b64]) || !preg_match('/^[A-Za-z0-9+\/_=-]+$/', $b64)) return;
            $seen[$b64] = true;
            $norm = strtr($b64, '-_', '+/');
            if (($rem = strlen($norm) % 4) > 0) $norm .= str_repeat('=', 4 - $rem);
            $raw = base64_decode($norm, true);
            if ($raw === false || $raw === '') $raw = base64_decode($norm, false);
            if ($raw === false || $raw === '' || !mb_check_encoding($raw, 'UTF-8')) return;
            $this->extractPayload($raw, $endings, $ending, $frame, $fallbackText, $add);
        };

        // 1. Chunked Base64 containers (e.g. #secure-json [data-j], or sibling [data-j]/[data-chunk]/[data-b64-part]).
        foreach ($this->dom()->query("//*[@id='secure-json'] | //*[count(./*[@data-j]) >= 1] | //*[count(./*[@data-chunk]) >= 2] | //*[count(./*[@data-b64-part]) >= 2]") as $box) {
            if (!$box instanceof DOMElement) continue;
            $inFrame = $this->inFrame($box);
            $foundChunks = false;
            foreach (['data-j', 'data-chunk', 'data-b64-part', 'data-k', 'data-d'] as $attr) {
                $parts = [];
                foreach ($this->dom()->query(".//*[@$attr]", $box) as $chunk) {
                    if ($chunk instanceof DOMElement) $parts[] = $chunk->getAttribute($attr);
                }
                if ($parts) {
                    $foundChunks = true;
                    $decode(implode('', $parts), $inFrame);
                }
            }
            if (!$foundChunks && strtolower($box->getAttribute('id')) === 'secure-json') {
                $direct = trim($box->textContent);
                if ($direct !== '') {
                    if ($direct[0] === '{' || $direct[0] === '[') $this->extractPayload($direct, $endings, $ending, $inFrame, '', $add);
                    else $decode($direct, $inFrame);
                }
            }
        }

        // 2. Single Base64 attributes on download elements.
        foreach ($this->dom()->query('//*[@data-b64 or @data-base64 or @data-json or @data-links or @data-files or @data-download or @data-url or @data-link or @data-j]') as $tag) {
            if (!$tag instanceof DOMElement) continue;
            $inFrame = null;
            foreach (['data-b64', 'data-base64', 'data-json', 'data-links', 'data-files', 'data-download', 'data-url', 'data-link', 'data-j'] as $attr) {
                if (!$tag->hasAttribute($attr)) continue;
                $val = trim($tag->getAttribute($attr));
                if ($val === '' || $val[0] === '/' || stripos($val, 'http') === 0) continue;
                $inFrame = $inFrame ?? $this->inFrame($tag);
                if ($val[0] === '{' || $val[0] === '[') {
                    $this->extractPayload($val, $endings, $ending, $inFrame, $this->around($tag), $add);
                } else {
                    $decode($val, $inFrame, $this->around($tag));
                }
            }
        }

        // 3. Inline JS atob('...') or atob('part1' + 'part2').
        if (preg_match_all('/\batob\s*\(\s*((?:["\'][A-Za-z0-9+\/_=\s-]+["\']\s*\+?\s*)+)\)/', $this->body, $matches)) {
            foreach (array_slice($matches[1], 0, 20) as $expr) {
                if (preg_match_all('/["\']([A-Za-z0-9+\/_=\s-]+)["\']/', $expr, $chunks)) {
                    $decode(implode('', $chunks[1]), false);
                }
            }
        }
    }

    /** Extracts matching file URLs (and non-extension download action URLs) from a decoded payload string. */
    private function extractPayload(string $raw, array $endings, string $ending, bool $frame, string $fallbackText, callable $add): void
    {
        $trimmed = trim($raw);
        if ($trimmed === '') return;
        if ($trimmed[0] === '{' || $trimmed[0] === '[') {
            $json = json_decode($trimmed, true);
            if (is_array($json)) {
                $walk = function ($node) use (&$walk, $ending, $frame, $fallbackText, $add) {
                    if (is_string($node)) {
                        if (preg_match("/\.$ending(?:\?|$)/i", $node)) $add(WebReader::join($this->url, $node), $fallbackText, $frame);
                        return;
                    }
                    if (!is_array($node)) return;
                    $url = null;
                    foreach (['url', 'href', 'link', 'file', 'download_url', 'downloadUrl', 'src'] as $k) {
                        if (is_string($node[$k] ?? null) && $node[$k] !== '') {
                            $url = $node[$k];
                            break;
                        }
                    }
                    if ($url !== null) {
                        $label = '';
                        foreach (['title', 'label', 'name', 'text'] as $k) {
                            if (is_string($node[$k] ?? null) && trim($node[$k]) !== '') {
                                $label = trim($label . ' ' . self::line($node[$k]));
                            }
                        }
                        if ($label === '' && is_string($node['version'] ?? null) && trim($node['version']) !== '') {
                            $label = self::line($node['version']);
                        }
                        $joined = WebReader::join($this->url, $url);
                        $finalLabel = $label !== '' ? $label : $fallbackText;
                        if ($joined !== null) {
                            $add($joined, $finalLabel, $frame);
                            // Also keep non-extension redirect/token download URLs (e.g. /dl/78551e) for behind() probing.
                            if (!preg_match('/\.(?:xapk|apks|apkm|obb|zip|rar|7z|png|jpe?g|webp|gif|svg|css|js)(?:$|\?)/i', rawurldecode((string)parse_url($joined, PHP_URL_PATH)))
                                && !preg_match("/\.$ending(?:\?|$)/i", rawurldecode((string)parse_url($joined, PHP_URL_PATH)))
                                && count($this->encodedActions) < 20
                            ) {
                                $this->encodedActions[] = ['url' => $joined, 'text' => $finalLabel ?: 'download', 'frame' => $frame];
                            }
                        }
                    }
                    foreach ($node as $child) {
                        if (is_array($child) || is_string($child)) $walk($child);
                    }
                };
                $walk($json);
                return;
            }
        }
        if (strpos($trimmed, '<') !== false && preg_match('/<a\b/i', $trimmed)) {
            $sub = new self($this->url, 'text/html; charset=utf-8', $trimmed);
            foreach ($sub->files($endings) as $f) {
                $add($f['url'], $f['text'] !== '' ? $f['text'] : $fallbackText, $frame || $f['frame']);
            }
            return;
        }
        if (preg_match_all('~https?://[^\s"\'<>]+?\.' . $ending . '(?:\?[^\s"\'<>]*)?~iu', $trimmed, $m)) {
            foreach ($m[0] as $u) $add(WebReader::join($this->url, $u), $fallbackText, $frame);
        } elseif (preg_match("/\.$ending(?:\?|$)/i", $trimmed)) {
            $add(WebReader::join($this->url, $trimmed), $fallbackText, $frame);
        }
    }

    /** The words at a file's link, or right beside it when the link has none (or only a generic quality button on a playlist page). */
    private function around(DOMElement $tag): string
    {
        $text = self::line($tag->textContent) ?: self::line($tag->getAttribute('title') ?: $tag->getAttribute('aria-label'));
        for ($node = $tag->parentNode, $i = 0; $text === '' && $i < 3 && $node instanceof DOMElement; $i++, $node = $node->parentNode) {
            $text = self::line($node->textContent);
            if (mb_strlen($text) > 160) return '';
        }
        if ($text !== '' && preg_match('/^(?:دانلود|دریافت(?:\s+فایل)?|پخش(?:\s+آنلاین)?|لینک\s+مستقیم|کیفیت(?:\s+(?:عالی|خوب|بالا|پایین|متوسط))?|حجم\s+پایین|download|play|listen|mp3|m4a|320|128|64|kbps|با|و|فایل|\d+|[\(\)\[\]\-\s])+$/iu', SongNames::digits($text))) {
            $label = $this->nearbyTrackLabel($tag);
            if ($label !== '') return mb_substr("$label — $text", 0, 200);
        }
        return $text;
    }

    /** Finds a compact track title right before or around a generic quality button ("کیفیت 320", "دانلود 128", "download") in playlist/golchin pages. */
    private function nearbyTrackLabel(DOMElement $tag): string
    {
        $isGeneric = fn (string $s): bool => $s === '' || mb_strlen($s) > 110
            || (bool)preg_match('/^(?:دانلود|دریافت(?:\s+فایل)?|پخش(?:\s+آنلاین)?|لینک\s*های?\s*دانلود|کیفیت(?:\s+(?:عالی|خوب|بالا|پایین|متوسط))?|حجم\s+پایین|download|play|listen|mp3|m4a|320|128|64|kbps|با|و|فایل|\d+|[\(\)\[\]\-\s])+$/iu', SongNames::digits($s));

        // 1. Check immediate compact row/item wrapper (<li>, <tr>, <div>) if it contains only 1 song's links.
        for ($p = $tag->parentNode, $i = 0; $i < 3 && $p instanceof DOMElement; $i++, $p = $p->parentNode) {
            $pName = strtolower($p->nodeName);
            if (in_array($pName, ['article', 'main', 'body', 'section', 'ul', 'ol', 'table'], true)) break;
            if (in_array($pName, ['li', 'tr', 'div', 'p'], true)) {
                $raw = self::line($p->textContent);
                $stripped = trim(preg_replace('/\b(?:دانلود(?:\s+آهنگ)?(?:\s+با)?|دریافت(?:\s+فایل)?|پخش(?:\s+آنلاین)?|کیفیت(?:\s+(?:عالی|خوب|بالا|پایین|متوسط))?|حجم\s+پایین|download|mp3|320|128|64|kbps)\b/iu', ' ', SongNames::digits($raw)) ?? '');
                $stripped = trim(preg_replace('/[\s()\[\]|:•—–\-]+/u', ' ', $stripped) ?? '');
                if (!$isGeneric($stripped) && mb_strlen($stripped) >= 4 && mb_strlen($raw) <= 140) {
                    // Prefer an explicit heading/title child if present inside the row.
                    foreach ($this->dom()->query('.//h2|.//h3|.//h4|.//h5|.//strong|.//p|.//*[contains(@class,"title") or contains(@class,"name")]', $p) as $head) {
                        if ($head instanceof DOMElement && !$head->isSameNode($tag)) {
                            $ht = self::line($head->textContent);
                            if (!$isGeneric($ht) && mb_strlen($ht) >= 3) return $ht;
                        }
                    }
                    // Otherwise use the stripped row text if the row isn't a multi-button page-wide download box.
                    if ($this->dom()->query('.//a[@href]', $p)->length <= 4) {
                        $clean = trim(preg_replace('/(?:کیفیت\s*(?:عالی|خوب|بالا|پایین|متوسط)?\s*\(?\s*(?:320|128|64)\s*\)?|دانلود\s*(?:320|128|64)|پخش\s*آنلاین|دریافت\s*فایل|download)/iu', '', SongNames::digits($raw)) ?? '');
                        $clean = trim($clean, " \t\n\r\0\x0B|-–—:•()");
                        if (!$isGeneric($clean) && mb_strlen($clean) >= 4) return $clean;
                    }
                }
            }
            // 2. Check preceding sibling elements (e.g. nicmusic.net: <p>سیاوش قمیشی - غم پاییز</p> followed by <a href="...">کیفیت 128</a> <a href="...">کیفیت 320</a>).
            for ($prev = $p->previousSibling, $steps = 0; $prev !== null && $steps < 5; $prev = $prev->previousSibling) {
                if (!$prev instanceof DOMElement) continue;
                $steps++;
                $name = strtolower($prev->nodeName);
                if (in_array($name, ['h2', 'h3', 'h4', 'h5', 'p', 'strong', 'span', 'div'], true)) {
                    $pt = self::line($prev->textContent);
                    if (!$isGeneric($pt) && mb_strlen($pt) >= 4 && $this->dom()->query('.//a[@href]', $prev)->length <= 1) {
                        return $pt;
                    }
                }
            }
        }
        // 3. Direct previous sibling of the <a> tag itself.
        for ($prev = $tag->previousSibling, $steps = 0; $prev !== null && $steps < 5; $prev = $prev->previousSibling) {
            if (!$prev instanceof DOMElement) continue;
            $steps++;
            $name = strtolower($prev->nodeName);
            if ($name === 'a') continue;
            if (in_array($name, ['h2', 'h3', 'h4', 'h5', 'p', 'strong', 'span', 'div'], true)) {
                $pt = self::line($prev->textContent);
                if (!$isGeneric($pt) && mb_strlen($pt) >= 4) return $pt;
            }
        }
        return '';
    }

    // ── Feeds ──────────────────────────────────────────────────────────────

    /**
     * The entries of a feed, in its order.
     *
     * @return array<int, array{url: string, title: string, words: string[], picture: ?string, time: int, body: string, files: array}>
     */
    public function entries(): array
    {
        if ($this->entries !== null) return $this->entries;
        $this->entries = [];
        $before = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($this->body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        if (!$xml) return [];
        $items = $xml->channel->item ?? null;
        if ($items === null || !count($items)) $items = count($xml->entry) ? $xml->entry : $xml->item;
        foreach ($items ?? [] as $item) {
            $url = trim((string)$item->link);
            foreach ($item->link as $link) {
                if ($url !== '') break;
                if (in_array((string)$link['rel'], ['', 'alternate'], true)) $url = trim((string)$link['href']);
            }
            if ($url === '') $url = trim((string)$item->guid);
            $url = WebReader::join($this->url, $url);
            $content = $item->children('http://purl.org/rss/1.0/modules/content/');
            $media = $item->children('http://search.yahoo.com/mrss/');
            $itunes = $item->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
            $body = (string)($content->encoded ?? '') ?: ((string)$item->content ?: (string)($item->description ?: $item->summary));
            $files = [];
            foreach ($item->enclosure as $file) $files[] = ['url' => (string)$file['url'], 'type' => (string)$file['type']];
            foreach ($item->link as $link) if ((string)$link['rel'] === 'enclosure') $files[] = ['url' => (string)$link['href'], 'type' => (string)$link['type']];
            foreach ($media->content ?? [] as $file) $files[] = ['url' => (string)$file->attributes()['url'], 'type' => (string)$file->attributes()['type']];
            $picture = null;
            if (isset($itunes->image)) $picture = (string)$itunes->image->attributes()['href'];
            if (!$picture && isset($media->thumbnail)) $picture = (string)$media->thumbnail->attributes()['url'];
            foreach ($files as $file) if (!$picture && strncmp($file['type'], 'image/', 6) === 0) $picture = $file['url'];
            if (!$picture && preg_match('/<img[^>]+src=["\']([^"\']+)/i', $body, $m)) $picture = $m[1];
            $words = [];
            foreach ($item->category as $word) $words[] = self::line((string)$word ?: (string)$word['term']);
            foreach ($files as $i => $file) $files[$i]['url'] = WebReader::join($this->url, $file['url']);
            if ($url === null && !$files) continue;
            $this->entries[] = [
                'url' => $url ?? '',
                'title' => mb_substr(self::line((string)$item->title), 0, 250),
                'words' => array_values(array_filter(array_unique($words))),
                'picture' => $picture ? WebReader::join($this->url, $picture) : null,
                'time' => (int)strtotime((string)($item->pubDate ?: $item->published ?: $item->updated)),
                'body' => $body,
                'files' => array_values(array_filter($files, fn ($f) => $f['url'] !== null)),
            ];
        }
        return $this->entries;
    }

    public static function line(?string $text): string
    {
        $text = self::normalizePresentation(html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return trim(preg_replace('/[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+/u', ' ', $text) ?? '');
    }
}
