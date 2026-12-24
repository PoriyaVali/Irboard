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

    /** Parts of a page that are the same on every page of the site. */
    private const FRAME = '/(?:^|[\s_-])(?:nav|navbar|menu|header|footer|sidebar|side-bar|aside|breadcrumbs?|widget|social|share|related|pagination|comments?|tags?|tagcloud|topbar)(?:$|[\s_-])/i';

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
        $type = explode(';', $type)[0];
        return $type === '' || strncmp($type, 'text/', 5) === 0 || preg_match('#^application/(?:[a-z.+-]*xml|[a-z.+-]*json|javascript)$#', $type);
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
        if ($site !== null) $title = preg_replace('/\s*[|\-–—»:•]\s*' . preg_quote($site, '/') . '\s*$/iu', '', $title) ?? $title;
        return trim($title) ?: null;
    }

    public function describes(): ?string
    {
        return $this->meta('og:description', 'description', 'twitter:description');
    }

    /** The picture the page shows for itself. */
    public function picture(): ?string
    {
        $url = $this->meta('og:image:secure_url', 'og:image', 'twitter:image', 'twitter:image:src', 'image');
        return $url === null ? null : WebReader::join($this->url, $url);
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

    /** Categories, tags and the like: the words that place the page among others. */
    public function words(): array
    {
        $words = [];
        foreach ($this->dom()->query("//meta[@property='article:section' or @property='article:tag' or @name='keywords']") as $tag) {
            foreach (preg_split('/[,،;|]/u', $tag->getAttribute('content')) ?: [] as $word) $words[] = $word;
        }
        foreach ($this->dom()->query("//a[contains(concat(' ',normalize-space(@rel),' '),' tag ') or contains(@rel,'category')]") as $tag) $words[] = $tag->textContent;
        foreach ($this->dom()->query("//*[contains(@class,'breadcrumb')]//a") as $tag) $words[] = $tag->textContent;
        $words = array_filter(array_map([self::class, 'line'], $words), fn ($w) => $w !== '' && mb_strlen($w) <= 60);
        return array_slice(array_values(array_unique($words)), 0, 40);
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
            if ($text === '') $text = self::line($tag->getAttribute('title') ?: ($image instanceof DOMElement ? $image->getAttribute('alt') : ''));
            $link = ['url' => $url, 'text' => mb_substr($text, 0, 200), 'frame' => $this->inFrame($tag), 'picture' => $image !== null,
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
        }
        return $this->linked = array_values($found);
    }

    /** Where a picture really is: many pages load theirs late and name a blank one first. */
    private function source(DOMElement $image): ?string
    {
        foreach (['data-src', 'data-lazy-src', 'data-original', 'src'] as $name) {
            $value = trim($image->getAttribute($name));
            if ($value !== '' && strncmp($value, 'data:', 5) !== 0) return WebReader::join($this->url, $value);
        }
        return null;
    }

    private function inFrame(DOMElement $tag): bool
    {
        $node = $tag;
        for ($i = 0; $i < 14 && $node instanceof DOMElement; $i++, $node = $node->parentNode) {
            $name = strtolower($node->nodeName);
            if (in_array($name, ['nav', 'footer', 'aside'], true)) return true;
            // An article's own header holds its title.
            if ($name === 'article' || $name === 'main') return false;
            if ($name === 'header') return true;
            if (in_array($name, ['body', 'html'], true)) return false;
            if (preg_match(self::FRAME, $node->getAttribute('class') . ' ' . $node->getAttribute('id'))) return true;
        }
        return false;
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

    /** Where the site's own search form sends a query: [address, name of the field, other fields]. */
    public function searchForm(): ?array
    {
        foreach ($this->dom()->query('//form') as $form) {
            if (strtolower($form->getAttribute('method') ?: 'get') !== 'get') continue;
            foreach ($this->dom()->query('.//input[@name]', $form) as $input) {
                if (!in_array(strtolower($input->getAttribute('type') ?: 'text'), ['text', 'search'], true)) continue;
                if (!preg_match('/^(?:s|q|query|search|keyword|word|term)$/i', $input->getAttribute('name'))) continue;
                $fields = [];
                foreach ($this->dom()->query(".//input[@type='hidden'][@name]", $form) as $hidden) $fields[$hidden->getAttribute('name')] = $hidden->getAttribute('value');
                $action = $form->getAttribute('action');
                $url = $action === '' ? $this->url : WebReader::join($this->url, $action);
                if ($url !== null) return [$url, $input->getAttribute('name'), $fields];
            }
        }
        return null;
    }

    // ── Files it offers ────────────────────────────────────────────────────

    /**
     * Files whose name ends in one of [endings], wherever the page mentions
     * them: links, players, and the settings of players in scripts.
     *
     * @return array<int, array{url: string, text: string, frame: bool}>
     */
    public function files(array $endings): array
    {
        $ending = '(?:' . implode('|', $endings) . ')';
        $found = [];
        $add = function (?string $url, string $text, bool $frame) use (&$found, $ending) {
            if ($url === null || !preg_match("/\.$ending\$/i", rawurldecode((string)parse_url($url, PHP_URL_PATH)))) return;
            $frame = $frame && ($found[$url]['frame'] ?? true);
            if (!isset($found[$url]) || ($found[$url]['text'] === '' && $text !== '')) $found[$url] = ['url' => $url, 'text' => mb_substr($text, 0, 200)];
            $found[$url]['frame'] = $frame;
        };
        foreach ($this->dom()->query('//*[@href or @src or @data-src or @data-url or @data-mp3 or @data-file or @data-audio or @data-song or @data-link or @data-href or @data-download or @content]') as $tag) {
            foreach ($tag->attributes as $attribute) {
                if (!preg_match("/\.$ending\b/i", $attribute->value)) continue;
                $add(WebReader::join($this->url, $attribute->value), $this->around($tag), $this->inFrame($tag));
            }
        }
        // Players are often started by a script that carries the address.
        if (preg_match_all('~https?:(?:\\\\?/){2}[^\s"\'<>]+?\.' . $ending . '(?=["\'\\\\<>\s?&]|$)~iu', $this->body, $all)) {
            foreach ($all[0] as $url) {
                $url = WebReader::join($this->url, str_replace('\\/', '/', $url));
                if ($url !== null && !isset($found[$url])) $add($url, '', false);
            }
        }
        return array_values($found);
    }

    /** The words at a file's link, or right beside it when the link has none. */
    private function around(DOMElement $tag): string
    {
        $text = self::line($tag->textContent) ?: self::line($tag->getAttribute('title'));
        for ($node = $tag->parentNode, $i = 0; $text === '' && $i < 3 && $node instanceof DOMElement; $i++, $node = $node->parentNode) {
            $text = self::line($node->textContent);
            if (mb_strlen($text) > 160) return '';
        }
        return $text;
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
        $text = html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+/u', ' ', $text) ?? '');
    }
}
