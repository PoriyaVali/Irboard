<?php

namespace App\Services\Agent;

/**
 * Finds the installers behind an address an admin gives: a file, a project on
 * GitHub, the page of one app, or a site that lists many.
 *
 * A page is asked for its files and, when it names none, its download buttons
 * are followed. Which file is the right one is read from the names: the newest
 * version, for as many devices as one file can serve. What the file really is
 * says only the file itself (AppPackage).
 */
final class AppFinder
{
    public const PLATFORMS = ['android', 'windows'];

    private const ENDINGS = ['apk' => 'android', 'exe' => 'windows', 'msi' => 'windows'];

    private const TYPES = [
        'application/vnd.android.package-archive' => 'android',
        'application/x-msdownload' => 'windows', 'application/x-msdos-program' => 'windows', 'application/x-dosexec' => 'windows',
        'application/vnd.microsoft.portable-executable' => 'windows', 'application/x-msi' => 'windows', 'application/x-ms-installer' => 'windows',
    ];

    /** Apps taken from one list. */
    private const MOST = 80;

    /** Pages opened to learn which links of a list lead to apps. */
    private const PROBES = 4;

    /** Download buttons tried on one page, and pages behind them. */
    private const BUTTONS = 8;
    private const DEEPER = 3;

    /** Nothing a store should ever hand out, whatever page offers it. */
    private const NEVER = '/crack|keygen|key-?gen|activat|patch|serial|loader|\bkms/i';

    /** The processor a file is for, as names write it. */
    private const PROCESSOR = '/(?<![a-z0-9])(?:arm64(?:-?v8a)?|aarch64|armeabi(?:-?v7a)?|arm-?v[78]a?(?:hf)?|arm(?:32)?|x86[_-]64|x86|x64|amd64|win(?:dows)?[_-]?(?:64|32|x64|x86)|ia32|i[36]86|(?:64|32)[ _-]?bit|universal|noarch|all)(?![a-z0-9])/i';

    private const VERSION = '/(?<![a-z0-9])v?(\d+(?:[._]\d+)+|(?<=v)\d+(?![a-z0-9]))/i';

    /** Not for everybody yet. */
    private const EARLY = '/(?<![a-z])(?:alpha|beta|rc\d*|dev|debug|nightly|canary|preview|test)(?![a-z])/i';

    private const ARM64 = 'arm64(?:-?v8a)?|aarch64|arm-?v8a?';
    private const ARM32 = 'armeabi(?:-?v7a)?|arm-?v7a?(?:hf)?|arm(?:32)?';
    private const X86 = 'x86[_-]64|x64|amd64|x86|i[36]86';

    /** Not for phones. */
    private const SPECIAL = '(?:android)?-?tv|wear(?:os)?|automotive|car';

    private const DOWNLOAD = '/(?:^| )(?:دانلود|دریافت|نصب|downloads?|dl|get|apk|exe|installer|setup)(?: |$)/u';

    /** Words of download buttons and file names that name no app; in SongNames::plain spelling. */
    private const GENERIC = ['دانلود', 'دریافت', 'نصب', 'نصبی', 'لینک', 'لینکهای', 'مستقیم', 'غیرمستقیم', 'فایل', 'فایلهای', 'نسخه', 'ورژن', 'برنامه', 'اپلیکیشن', 'اپ', 'نرم', 'افزار', 'نرمافزار', 'بازی',
        'اندروید', 'ویندوز', 'کامپیوتر', 'رایگان', 'کم', 'حجم', 'مگابایت', 'مگ', 'سرور', 'کمکی', 'اصلی', 'برای', 'از', 'با', 'و', 'به', 'یا', 'در', 'جدید', 'جدیدترین', 'اخرین', 'اخر', 'رسمی', 'بیت', 'بیتی', 'معماری', 'گوشی', 'گوشیهای', 'ها', 'های', 'کنید', 'اینجا',
        'download', 'downloads', 'dl', 'get', 'install', 'installer', 'setup', 'apk', 'exe', 'msi', 'file', 'direct', 'link', 'for', 'android', 'windows', 'win', 'pc', 'desktop', 'mobile', 'phone', 'app', 'apps', 'application', 'free', 'latest', 'version', 'ver', 'new', 'official',
        'mb', 'gb', 'kb', 'bit', 'server', 'mirror', 'here', 'click', 'now', 'the', 'and', 'or', 'our', 'to', 'from', 'release', 'signed', 'final', 'stable', 'full', 'portable', 'universal', 'arm', 'all', 'com', 'org', 'net', 'io', 'www'];

    /** @var array<string, array> what was at the addresses opened in this run, without the pages themselves */
    private static array $opened = [];

    /** From here on every address is opened anew. */
    public static function forget(): void
    {
        self::$opened = [];
    }

    // ── What an address is ─────────────────────────────────────────────────

    /**
     * What [address] offers: its app, once for each platform, or a list of
     * apps an admin may choose from (`offers`).
     *
     * @return array{apps: array, offers: bool, state: array}
     */
    public static function look(string $address, array $platforms, array $state = [], bool $robots = true): array
    {
        if (($state['mode'] ?? '') === 'links' && !empty($state['shape'])) {
            $listed = self::listed(SitePages::groups(WebReader::page($address, $robots))[$state['shape']] ?? []);
            if ($listed) return ['apps' => $listed, 'offers' => true, 'state' => $state];
        }
        $opened = self::read($address, $robots);
        self::$opened[$address] = ['page' => null] + $opened;
        $apps = self::apps($opened, $platforms);
        // What stands in the frame of every page is the site's own app; a list counts for more.
        $list = $opened['page'] && (!$apps || $opened['framed']) ? self::links($opened['page']) : null;
        if ($list) return ['apps' => $list['apps'], 'offers' => true, 'state' => ['mode' => 'links', 'shape' => $list['shape'], 'title' => $opened['title']]];
        if (!$apps) {
            throw new WebTrouble($opened['files'] ? 'اینجا فایل نصبی برای سیستم‌عامل‌هایی که انتخاب کرده‌اید نیست' : 'در این صفحه فایل نصبی برنامه (APK، EXE یا MSI) پیدا نشد');
        }
        $many = count($apps) > count(array_unique(array_column($apps, 'platform')));
        return ['apps' => array_map(fn ($app) => self::item($address, $app, $opened, $many), $apps), 'offers' => $many, 'state' => ['mode' => $many ? 'files' : 'app', 'title' => $opened['title']]];
    }

    /** The app at [address], once for each platform; none when it is a page of several apps. */
    public static function at(string $address, array $platforms, bool $robots = true): array
    {
        $opened = self::open($address, $robots);
        $apps = self::apps($opened, $platforms);
        if (count($apps) > count(array_unique(array_column($apps, 'platform')))) return [];
        if (!$apps) throw new WebTrouble('در این صفحه فایل نصبی برنامه پیدا نشد');
        return array_map(fn ($app) => self::item($address, $app, $opened, false), $apps);
    }

    private static function item(string $address, array $file, array $opened, bool $many): array
    {
        $title = $opened['title'];
        return [
            'url' => $address,
            // One address can stand for an app on two platforms, or for several apps.
            'part' => $file['platform'] . ($many ? '/' . $file['key'] : ''),
            'name' => $title === null || $many || self::other($title, $file['key']) ? self::spoken($file['name']) : self::named($title),
            'data' => array_filter([
                'platform' => $file['platform'],
                'key' => $file['key'],
                'title' => $title,
                'about' => $opened['about'],
                'picture' => $opened['pictures'][0] ?? null,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * The file to take now for the app [key] of [platform] at [address]; the
     * first look and every later one end here. `builds` are smaller files of
     * the same version, each for one processor.
     *
     * @return array{url: string, name: string, version: ?string, from: ?string, builds: array, title: ?string, about: ?string, pictures: string[]}
     */
    public static function newest(string $address, string $platform, string $key, bool $robots = true): array
    {
        $opened = self::open($address, $robots);
        $files = array_values(array_filter($opened['files'], fn ($file) => $file['platform'] === $platform));
        $same = array_values(array_filter($files, fn ($file) => $file['key'] === $key));
        // The files got another name: the page's own app then, as at the first look.
        if (!$same) $same = self::apps(['files' => $files] + $opened, [$platform]);
        if (!$same) throw new WebTrouble('فایل نصبی این برنامه دیگر در این صفحه نیست');
        $file = self::pick($same);
        $builds = [];
        foreach ($same as $one) {
            if ($one['runs'] !== null && $one['url'] !== $file['url'] && $one['key'] === $file['key'] && $one['version'] === $file['version'] && $one['plain'] === $file['plain']) $builds[$one['runs']] = $builds[$one['runs']] ?? $one['url'];
        }
        return $file + ['builds' => $builds, 'title' => $opened['title'], 'about' => $opened['about'], 'pictures' => $opened['pictures']];
    }

    /**
     * Everything to install that [address] leads to.
     *
     * @return array{how: string, title: ?string, about: ?string, pictures: string[], framed: bool, files: array, page: ?WebPage}
     */
    private static function open(string $address, bool $robots = true): array
    {
        // First its source is looked at, then its app for Android, then the one for Windows: one visit will do.
        return self::$opened[$address] = self::$opened[$address] ?? ['page' => null] + self::read($address, $robots);
    }

    private static function read(string $address, bool $robots): array
    {
        if (preg_match('~^https?://(?:www\.)?github\.com/([\w.-]+)/([\w.-]+?)(?:\.git)?(?:[/?#]|$)~i', $address, $m)) return self::github($m[1], $m[2]);
        $page = WebReader::page($address, $robots);
        if (!WebPage::isText($page->type)) {
            $platform = self::platform($page->type, $page->name);
            if ($platform === null) throw new WebTrouble('این نشانی نه صفحه است و نه فایل نصبی برنامه');
            return ['how' => 'file', 'title' => null, 'about' => null, 'pictures' => [], 'framed' => false, 'files' => [self::file($address, $page->name, $platform, null)], 'page' => null];
        }
        $files = self::onPage($page);
        $inside = array_values(array_filter($files, fn ($file) => !$file['frame'])) ?: self::behind($page, $robots);
        return ['how' => 'page', 'title' => $page->title(), 'about' => $page->describes(), 'pictures' => array_values(array_filter([$page->picture(), $page->icon()])),
            'framed' => !$inside && $files, 'files' => $inside ?: $files, 'page' => $page];
    }

    // ── Files ──────────────────────────────────────────────────────────────

    public static function platform(string $type, string $name): ?string
    {
        return self::ENDINGS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? self::TYPES[explode(';', $type)[0]] ?? null;
    }

    private static function file(string $url, string $name, string $platform, ?string $from, string $text = '', bool $frame = false): array
    {
        $about = "$name $text";
        return [
            'url' => $url, 'name' => $name, 'platform' => $platform, 'key' => self::key($name), 'version' => self::version($name),
            'rank' => self::rank($platform, $about), 'plain' => !preg_match(self::EARLY, $name) && !self::says($about, self::SPECIAL),
            'runs' => $platform !== 'android' || self::says($about, self::X86) ? null : (self::says($about, self::ARM64) ? 'arm64-v8a' : (self::says($about, self::ARM32) ? 'armeabi-v7a' : null)),
            'from' => $from, 'frame' => $frame,
        ];
    }

    private static function onPage(WebPage $page): array
    {
        $found = [];
        foreach ($page->files(array_keys(self::ENDINGS)) as $file) {
            $name = basename(rawurldecode((string)parse_url($file['url'], PHP_URL_PATH)));
            if (preg_match(self::NEVER, $name . ' ' . $file['text'])) continue;
            $found[] = self::file($file['url'], $name, self::platform('', $name), $page->url, $file['text'], $file['frame']);
        }
        return $found;
    }

    /** Files behind buttons: at addresses that do not name one, or on a page in between. */
    private static function behind(WebPage $page, bool $robots, bool $deeper = true): array
    {
        $found = [];
        $pages = [];
        foreach (self::buttons($page) as $link) {
            try {
                $about = WebReader::about($link['url'], $robots, $page->url);
            } catch (WebTrouble $e) {
                continue;
            }
            if (WebPage::isText($about['type'])) {
                if (SitePages::near($about['url'], $page->url)) $pages[$about['url']] = true;
                continue;
            }
            $platform = self::platform($about['type'], $about['name']);
            if ($platform !== null && !preg_match(self::NEVER, $about['name'])) $found[] = self::file($link['url'], $about['name'], $platform, $page->url, $link['text']);
        }
        if ($found || !$deeper) return $found;
        foreach (array_slice(array_keys($pages), 0, self::DEEPER) as $url) {
            try {
                $inside = WebReader::page($url, $robots);
            } catch (WebTrouble $e) {
                continue;
            }
            $found = array_filter(self::onPage($inside), fn ($file) => !$file['frame']) ?: self::behind($inside, $robots, false);
            if ($found) return array_values($found);
        }
        return [];
    }

    /**
     * Links that say "download" and nothing the page is not about. On a list
     * every link says it too, but with the name of another app.
     */
    private static function buttons(WebPage $page): array
    {
        $own = array_flip(SongNames::words((string)$page->title(), false));
        $generic = array_flip(self::GENERIC);
        $found = [];
        foreach ($page->links() as $link) {
            if ($link['frame'] || $link['url'] === $page->url) continue;
            $path = SongNames::plain(rawurldecode((string)parse_url($link['url'], PHP_URL_PATH)));
            if (!preg_match(self::DOWNLOAD, SongNames::plain($link['text']) . ' ' . $path)) continue;
            foreach (SongNames::words($link['text'], false) as $word) {
                if (!isset($own[$word]) && !isset($generic[$word]) && !preg_match('/\d/', $word)) continue 2;
            }
            $found[] = $link;
        }
        // The buttons for one of the platforms before "all downloads".
        usort($found, fn ($a, $b) => preg_match('/android|apk|win|exe|اندروید|ویندوز/iu', $b['text'] . $b['url']) <=> preg_match('/android|apk|win|exe|اندروید|ویندوز/iu', $a['text'] . $a['url']));
        return array_slice($found, 0, self::BUTTONS);
    }

    /** One file for each app and platform; an app's page also names others, whose names are not in its title. */
    private static function apps(array $opened, array $platforms): array
    {
        $groups = [];
        foreach ($opened['files'] as $file) if (in_array($file['platform'], $platforms, true)) $groups[$file['platform']][$file['key']][] = $file;
        $apps = [];
        foreach ($groups as $keys) {
            if (count($keys) > 1 && $opened['title'] !== null) {
                $own = array_filter(array_keys($keys), fn ($key) => self::names($opened['title'], (string)$key));
                // "Telegram X" and "Telegram" are both in the title of Telegram X.
                usort($own, fn ($a, $b) => strlen((string)$b) <=> strlen((string)$a));
                if ($own) $keys = [$own[0] => $keys[$own[0]]];
            }
            // A project's release is one app, whatever it calls the files.
            if ($opened['how'] === 'github') {
                uasort($keys, fn ($a, $b) => count($b) <=> count($a));
                $keys = array_slice($keys, 0, 1, true);
            }
            foreach ($keys as $files) $apps[] = self::pick($files);
        }
        return array_slice($apps, 0, self::MOST);
    }

    /** The file most people can use: no early version, the newest, for the most devices. */
    private static function pick(array $files): array
    {
        usort($files, fn ($a, $b) => ($b['plain'] <=> $a['plain']) ?: version_compare($b['version'] ?? '0', $a['version'] ?? '0') ?: ($a['rank'] <=> $b['rank']));
        return $files[0];
    }

    private static function says(string $about, string $words): bool
    {
        return (bool)preg_match("/(?<![a-z0-9])(?:$words)(?![a-z0-9])/i", $about);
    }

    /** How few can use a file: 0 is for everybody. */
    private static function rank(string $platform, string $about): int
    {
        $is = fn (string $words) => self::says($about, $words);
        if ($platform === 'android') return $is('universal|noarch|all') ? 0 : ($is(self::X86) ? 5 : ($is(self::ARM64) ? 2 : ($is(self::ARM32) ? 3 : 1)));
        $rank = $is('arm64|aarch64') ? 12 : ($is('x86[_-]64|x64|amd64|win(?:dows)?[_-]?(?:x)?64|64[ _-]?bit') ? 0 : ($is('x86|win(?:dows)?[_-]?(?:x86|32)|ia32|i[36]86|32[ _-]?bit') ? 4 : 1));
        return $rank + ($is('portable|پرتابل') ? 6 : 0) + ($is('msi') ? 1 : 0);
    }

    // ── Names ──────────────────────────────────────────────────────────────

    /** What the files of one app share: their name without version, processor and the site's own stamp. */
    public static function key(string $name): string
    {
        return implode(' ', array_diff(SongNames::words(self::bare($name), false), self::GENERIC));
    }

    private static function bare(string $name): string
    {
        $name = preg_replace('/\.(?:apk|exe|msi)$/i', '', $name);
        // "Telegram-v11.2(Farsroid.Com)", "Telegram.5.8_Soft98.iR"
        $name = preg_replace('/[(\[][^)\]]*\.[a-z]{2,4}[)\]]|[_\s@-](?:www\.)?[a-z0-9-]+\.(?:com|ir|net|org|co|info|me|app)$/i', ' ', $name);
        return preg_replace([self::PROCESSOR, self::VERSION, self::EARLY, '/\+/'], [' ', ' ', ' ', ' plus '], $name);
    }

    public static function version(string $name): ?string
    {
        return preg_match(self::VERSION, (string)preg_replace(self::PROCESSOR, ' ', $name), $m) ? strtr($m[1], '_', '.') : null;
    }

    /** Whether [title] names the app the files of [key] are of. */
    private static function names(string $title, string $key): bool
    {
        return $key !== '' && SongNames::answers($key, $title) >= 0.6;
    }

    /** Whether a file goes by another name than its page. "ساعت" and "clock" may well be one. */
    private static function other(string $title, string $key): bool
    {
        return preg_match('/[a-z]{3}/i', $title) && preg_match('/[a-z]{3}/', $key) && !self::names($title, $key);
    }

    /** A page's title down to the app: "دانلود Telegram 11.2.1 – پیام‌رسان تلگرام" is "Telegram". */
    public static function named(string $title): string
    {
        $text = WebPage::line($title);
        $bare = preg_replace('/^(?:دانلود|دریافت|download)\s+/iu', '', $text);
        $bare = preg_replace('/^(?:(?:رایگان|آخرین|جدیدترین|نسخه(?:‌?ی| ی)?|برنامه(?:‌?ی| ی)?|نرم[\x{200C} ]?افزار|اپلیکیشن|بازی)\s+)+(?=\S)/u', '', $bare);
        $bare = preg_replace('/\s+(?:v\.?\s?|نسخه(?:‌?ی| ی)?\s+|ورژن\s+)?\d+(?:\.\d+)+.*$/iu', '', $bare);
        $bare = preg_replace('/\s*(?:[–—|»•:]|\s-)\s.*$/u', '', $bare);
        $bare = preg_replace('/^[\s\-–—|:،]+|[\s\-–—|:،]+$/u', '', $bare);
        return mb_substr($bare !== '' ? $bare : $text, 0, 80);
    }

    /** The name of a file as a person would write it, for the time until it is opened. */
    public static function spoken(string $name): string
    {
        $bare = trim(preg_replace('/[\s._-]+/', ' ', self::bare(preg_replace('/(?<![a-z])(?:setup|installer|release|signed)(?![a-z])/i', ' ', $name))));
        return mb_substr($bare !== '' ? $bare : $name, 0, 80);
    }

    // ── Lists ──────────────────────────────────────────────────────────────

    /** The links of [page] that lead to apps, found out by opening one of each likely kind. */
    private static function links(WebPage $page): ?array
    {
        $groups = SitePages::groups($page);
        foreach (array_slice(SitePages::likely($groups, '/دانلود|برنامه|نرم|بازی|android|download|apps?\b|software|apk/iu'), 0, self::PROBES) as $shape) {
            $links = array_values(array_filter($groups[$shape], fn ($link) => !$link['frame'])) ?: $groups[$shape];
            // One link is no list.
            if (count($links) < 2) continue;
            try {
                $first = self::open($links[0]['url']);
                if ($first['files'] && !$first['framed']) return ['apps' => self::listed($groups[$shape]), 'shape' => $shape];
            } catch (WebTrouble $e) {
                continue;
            }
        }
        return null;
    }

    private static function listed(array $links): array
    {
        $found = [];
        foreach ($links as $link) {
            $name = self::named($link['text']);
            if ($name !== '') $found[] = ['url' => $link['url'], 'name' => $name, 'data' => array_filter(['title' => $link['text'], 'picture' => $link['image'] ?? null])];
        }
        return array_slice($found, 0, self::MOST);
    }

    // ── GitHub ─────────────────────────────────────────────────────────────

    /** The newest release of a project, from GitHub's own interface for programs. */
    private static function github(string $owner, string $project): array
    {
        $api = rtrim((string)config('agent.github_api', 'https://api.github.com'), '/') . '/repos/' . rawurlencode($owner) . '/' . rawurlencode($project);
        $about = self::json($api);
        if (!$about) throw new WebTrouble('این پروژه در GitHub پیدا نشد');
        $release = self::json("$api/releases/latest");
        // Projects that call every release a test have no "latest".
        if (!$release) foreach (self::json("$api/releases?per_page=5") ?? [] as $one) if (is_array($one) && !empty($one['assets'])) {
            $release = $one;
            break;
        }
        if (!$release) throw new WebTrouble('این پروژه در GitHub فایلی منتشر نکرده است');
        $files = [];
        foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
            $name = (string)($asset['name'] ?? '');
            $platform = self::platform('', $name);
            if ($platform === null || !is_string($asset['browser_download_url'] ?? null)) continue;
            $files[] = ['version' => self::version((string)($release['tag_name'] ?? '')) ?? self::version($name)] + self::file($asset['browser_download_url'], $name, $platform, $release['html_url'] ?? null);
        }
        $words = fn ($text) => is_string($text) && trim($text) !== '' ? WebPage::line($text) : null;
        return ['how' => 'github', 'title' => $words($about['name'] ?? null) ?? $project, 'about' => $words($about['description'] ?? null),
            'pictures' => array_values(array_filter([$about['owner']['avatar_url'] ?? null], 'is_string')), 'framed' => false, 'files' => $files, 'page' => null];
    }

    private static function json(string $url): ?array
    {
        try {
            $data = json_decode(WebReader::page($url, false)->body, true);
        } catch (WebTrouble $e) {
            if ($e->status === 404) return null;
            // 60 questions an hour, shared by everybody behind this address.
            if ($e->status === 403) throw new WebTrouble('GitHub فعلا به این سرور جواب نمی‌دهد؛ کمی بعد دوباره امتحان می‌شود', true, 403);
            throw $e;
        }
        return is_array($data) ? $data : null;
    }
}
