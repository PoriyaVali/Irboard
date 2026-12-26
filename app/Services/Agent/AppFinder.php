<?php

namespace App\Services\Agent;

/**
 * Finds the installers behind an address an admin gives: a file, a project on
 * GitHub/GitLab/Codeberg/F-Droid/SourceForge, the page of one app, a feed,
 * or a site that lists many.
 *
 * A page is asked for its files and, when it names none, its download buttons,
 * actions, meta-refresh redirects, and structured metadata are followed.
 * Which file is the right one is read from the names: the newest version, for
 * as many devices as one file can serve. What the file really is says only the
 * file itself (AppPackage).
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
    private const PROBES = 5;

    /** Download buttons tried on one page, and pages behind them. */
    private const BUTTONS = 10;
    private const DEEPER = 3;

    /** Nothing a store should ever hand out, whatever page offers it (English + Persian). */
    private const NEVER = '/crack|keygen|key-?gen|activator|pre-?activated|serial|\bkms|(?<![a-z])(?:patch(?:ed|er)?|loader|mod|modded|hack|hacked|unlock(?:ed)?|repack)(?![a-z])|کرک|(?<![\p{L}])(?:مود|مودشده|هک|هک[\x{200C} ]?شده|آنلاک|فعال[\x{200C} ]?ساز|کیجن|پچ|سریال)(?![\p{L}])/iu';

    /** Buttons pointing to data bundles or non-target OS installers, skipped before probing. */
    private const SKIP_BUTTON = '/(?<![a-z])(?:obb|xapk|apks|apkm|dmg|pkg|ipa|ios|macos|linux|appimage|deb|rpm|flatpak|snap|tar\.gz|tar\.xz|source\s*code)(?![a-z])|فایل\s*دیتا|دیتا|آیفون|مک[\x{200C} ]?اواس|لینوکس/iu';

    /** The processor a file is for, as names write it. */
    private const PROCESSOR = '/(?<![a-z0-9])(?:arm64(?:-?v8a)?|aarch64|armeabi(?:-?v7a)?|arm-?v[78]a?(?:hf)?|arm(?:32)?|x86[_-]64|x86|x64|amd64|win(?:dows)?[_-]?(?:64|32|x64|x86)|ia32|i[36]86|(?:64|32)[ _-]?bit|universal|noarch|all)(?![a-z0-9])/i';

    private const VERSION = '/(?<![a-z0-9])v?(\d+(?:[._]\d+)+|(?<=v)\d+(?![a-z0-9]))/i';

    /** Not for everybody yet. */
    private const EARLY = '/(?<![a-z])(?:alpha|beta|rc|dev|debug|nightly|canary|preview|test)\d*(?![a-z])/i';

    private const ARM64 = 'arm64(?:-?v8a)?|aarch64|arm-?v8a?';
    private const ARM32 = 'armeabi(?:-?v7a)?|arm-?v7a?(?:hf)?|arm(?:32)?';
    private const X86 = 'x86[_-]64|x64|amd64|x86|i[36]86';

    /** Not for phones. */
    private const SPECIAL = '(?:android)?-?tv|wear(?:os)?|automotive|car';

    private const DOWNLOAD = '/(?:^| )(?:دانلود|دریافت|نصب|downloads?|dl|get|apk|exe|msi|installer|setup)(?: |$)/u';

    /** Words of download buttons and file names that name no app; in SongNames::plain spelling. */
    private const GENERIC = ['دانلود', 'دریافت', 'نصب', 'نصبی', 'لینک', 'لینکهای', 'مستقیم', 'غیرمستقیم', 'فایل', 'فایلهای', 'نسخه', 'ورژن', 'برنامه', 'اپلیکیشن', 'اپ', 'نرم', 'افزار', 'نرمافزار', 'بازی',
        'اندروید', 'ویندوز', 'کامپیوتر', 'رایگان', 'کم', 'حجم', 'مگابایت', 'مگ', 'سرور', 'کمکی', 'اصلی', 'برای', 'از', 'با', 'و', 'به', 'یا', 'در', 'جدید', 'جدیدترین', 'اخرین', 'اخر', 'رسمی', 'بیت', 'بیتی', 'معماری', 'گوشی', 'گوشیهای', 'ها', 'های', 'کنید', 'اینجا',
        'ایران', 'ایرانی', 'اورجینال', 'سالم', 'افلاین', 'انلاین', 'دوم', 'اول', 'سوم', 'مخصوص', 'پردازنده', 'تست', 'نصاب', 'موبایل', 'تبلت', 'سیستم', 'دسکتاپ', 'رایانه', 'اینه', 'مستقل', 'پیشنهادی', 'بهترین', 'کامل', 'گیتهاب', 'گیتلب', 'افدروید', 'ریلیز', 'گیت', 'هاب', 'لب', 'اف', 'دروید',
        'download', 'downloads', 'dl', 'get', 'install', 'installer', 'setup', 'apk', 'exe', 'msi', 'file', 'direct', 'link', 'for', 'android', 'windows', 'win', 'pc', 'desktop', 'mobile', 'phone', 'app', 'apps', 'application', 'free', 'latest', 'version', 'ver', 'new', 'official',
        'mb', 'gb', 'kb', 'bit', 'server', 'mirror', 'here', 'click', 'now', 'the', 'and', 'or', 'our', 'to', 'from', 'on', 'it', 'release', 'releases', 'assets', 'repo', 'repository', 'source', 'signed', 'final', 'stable', 'full', 'portable', 'universal', 'arm', 'all', 'com', 'org', 'net', 'io', 'www',
        'github', 'gitlab', 'codeberg', 'fdroid', 'f', 'droid', 'sourceforge', 'apkpure', 'apkmirror', 'xapk', 'apkm', 'bundle', 'nodpi', 'noarch', 'variant', 'variants',
        'fast', 'safe', 'start', 'original', 'arm64', 'armv7', 'armeabi', 'aarch64', '64bit', '32bit', 'x64', 'x86', 'amd64', 'win64', 'win32', 'cdn', 'button'];

    /** Non-installer extensions that must never fall through to MIME type (e.g. .xapk/.apkm served as android package MIME). */
    private const NON_INSTALLER_EXT = ['xapk', 'apkm', 'apks', 'obb', 'zip', 'rar', '7z', 'dmg', 'ipa', 'deb', 'rpm', 'pkg', 'html', 'htm', 'xml', 'json', 'pdf', 'txt'];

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
    public static function look(string $address, array $platforms, array $state = [], bool $robots = true, bool $allowBeta = false, int $maxAgeDays = 0, string $preferArch = 'universal'): array
    {
        if (($state['mode'] ?? '') === 'apkpure_list' && ApkSources::isApkPure($address)) {
            $opened = ApkSources::readApkPure($address, $robots, $allowBeta, $maxAgeDays);
            if (!empty($opened['offers'])) {
                return ['apps' => $opened['offers'], 'offers' => true, 'state' => ['mode' => 'apkpure_list', 'title' => $opened['title']]];
            }
        }
        if (($state['mode'] ?? '') === 'apkmirror_list' && ApkSources::isApkMirror($address)) {
            $opened = ApkSources::readApkMirror($address, $robots, $allowBeta, $maxAgeDays, $preferArch);
            if (!empty($opened['offers'])) {
                return ['apps' => $opened['offers'], 'offers' => true, 'state' => ['mode' => 'apkmirror_list', 'title' => $opened['title']]];
            }
        }
        if (($state['mode'] ?? '') === 'feed' && !empty($state['feed'])) {
            try {
                $feedPage = WebReader::page($state['feed'], $robots);
                $listed = $feedPage->isFeed() ? self::fromFeed($feedPage, $maxAgeDays) : [];
                if ($listed) return ['apps' => $listed, 'offers' => true, 'state' => $state];
            } catch (WebTrouble $e) {
                if ($e->passing) throw $e;
            }
        }
        if (($state['mode'] ?? '') === 'sitemap' && !empty($state['sitemap'])) {
            try {
                $smPage = WebReader::page($state['sitemap'], $robots);
                $listed = $smPage->isSitemap() ? self::fromSitemap($smPage, $maxAgeDays, $robots) : [];
                if ($listed) return ['apps' => $listed, 'offers' => true, 'state' => $state];
            } catch (WebTrouble $e) {
                if ($e->passing) throw $e;
            }
        }
        if (($state['mode'] ?? '') === 'links' && !empty($state['shape'])) {
            $raw = SitePages::groups(WebReader::page($address, $robots))[$state['shape']] ?? [];
            $clean = array_values(array_filter($raw, fn ($l) => !$l['frame'])) ?: $raw;
            $listed = self::listed($clean);
            if ($listed) return ['apps' => $listed, 'offers' => true, 'state' => $state];
        }
        $opened = self::read($address, $robots, $maxAgeDays, $allowBeta, $preferArch);
        self::$opened[self::cacheKey($address, $allowBeta, $preferArch)] = ['page' => null] + $opened;
        if (in_array($opened['how'], ['apkpure_list', 'apkmirror_list'], true)) {
            return ['apps' => $opened['offers'], 'offers' => true, 'state' => ['mode' => $opened['how'], 'title' => $opened['title']]];
        }
        if ($opened['how'] === 'feed') {
            return ['apps' => $opened['offers'], 'offers' => true, 'state' => ['mode' => 'feed', 'feed' => $address, 'title' => $opened['title']]];
        }
        if ($opened['how'] === 'sitemap') {
            return ['apps' => $opened['offers'], 'offers' => true, 'state' => ['mode' => 'sitemap', 'sitemap' => $address, 'title' => $opened['title']]];
        }
        $apps = self::apps($opened, $platforms, $allowBeta, $preferArch);
        // What stands in the frame of every page is the site's own app; a list counts for more.
        $list = $opened['page'] && (!$apps || $opened['framed']) ? self::links($opened['page']) : null;
        if ($list) return ['apps' => $list['apps'], 'offers' => true, 'state' => ['mode' => 'links', 'shape' => $list['shape'], 'title' => $opened['title']]];
        if (!$apps && $opened['page']) {
            $feed = self::feedOffers($opened['page'], $robots, $maxAgeDays);
            if ($feed) return ['apps' => $feed['apps'], 'offers' => true, 'state' => ['mode' => 'feed', 'feed' => $feed['url'], 'title' => $opened['title']]];
        }
        if (!$apps) {
            throw new WebTrouble($opened['files'] ? 'اینجا فایل نصبی برای سیستم‌عامل‌هایی که انتخاب کرده‌اید نیست' : 'در این صفحه فایل نصبی برنامه (APK، EXE یا MSI) پیدا نشد');
        }
        $many = count($apps) > count(array_unique(array_column($apps, 'platform')));
        return ['apps' => array_map(fn ($app) => self::item($address, $app, $opened, $many), $apps), 'offers' => $many, 'state' => ['mode' => $many ? 'files' : 'app', 'title' => $opened['title']]];
    }

    /** The app at [address], once for each platform; none when it is a page of several apps. */
    public static function at(string $address, array $platforms, bool $robots = true, bool $allowBeta = false, string $preferArch = 'universal'): array
    {
        $opened = self::open($address, $robots, $allowBeta, $preferArch);
        $apps = self::apps($opened, $platforms, $allowBeta, $preferArch);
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
                'page_version' => $opened['page_version'] ?? null,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * The file to take now for the app [key] of [platform] at [address]; the
     * first look and every later one end here. `builds` are smaller files of
     * the same version, each for one processor.
     *
     * @return array{url: string, name: string, version: ?string, page_version: ?string, from: ?string, builds: array, title: ?string, about: ?string, pictures: string[]}
     */
    public static function newest(string $address, string $platform, string $key, bool $robots = true, bool $allowBeta = false, string $preferArch = 'universal'): array
    {
        $opened = self::open($address, $robots, $allowBeta, $preferArch);
        $files = array_values(array_filter($opened['files'], fn ($file) => $file['platform'] === $platform));
        $same = array_values(array_filter($files, fn ($file) => $file['key'] === $key));
        // The files got another name: the page's own app then, as at the first look.
        if (!$same) $same = self::apps(['files' => $files] + $opened, [$platform], $allowBeta, $preferArch);
        if (!$same) throw new WebTrouble('فایل نصبی این برنامه دیگر در این صفحه نیست');
        $file = self::pick($same, $allowBeta, $preferArch);
        $builds = [];
        foreach ($same as $one) {
            if ($one['runs'] !== null && $one['url'] !== $file['url'] && $one['key'] === $file['key'] && $one['version'] === $file['version'] && $one['plain'] === $file['plain']) $builds[$one['runs']] = $builds[$one['runs']] ?? $one['url'];
        }
        return $file + [
            'builds' => $builds,
            'title' => $opened['title'],
            'about' => $opened['about'],
            'pictures' => $opened['pictures'],
            'page_version' => $opened['page_version'] ?? null,
        ];
    }

    private static function cacheKey(string $address, bool $allowBeta, string $preferArch): string
    {
        return $address . '|' . ($allowBeta ? '1' : '0') . '|' . $preferArch;
    }

    /**
     * Everything to install that [address] leads to.
     *
     * @return array{how: string, title: ?string, about: ?string, pictures: string[], framed: bool, files: array, page: ?WebPage, page_version?: ?string}
     */
    private static function open(string $address, bool $robots = true, bool $allowBeta = false, string $preferArch = 'universal'): array
    {
        // First its source is looked at, then its app for Android, then the one for Windows: one visit will do.
        $key = self::cacheKey($address, $allowBeta, $preferArch);
        return self::$opened[$key] = self::$opened[$key] ?? ['page' => null] + self::read($address, $robots, 0, $allowBeta, $preferArch);
    }

    private static function read(string $address, bool $robots, int $maxAgeDays = 0, bool $allowBeta = false, string $preferArch = 'universal'): array
    {
        if (preg_match('~^https?://(?:www\.)?github\.com/([\w.-]+)/([\w.-]+?)(?:\.git)?(?:[/?#]|$)~i', $address, $m)) return self::github($m[1], $m[2]);
        if (preg_match('~^https?://(?:www\.)?gitlab\.com/([\w.-]+(?:/[\w.-]+)+?)(?:/-/.*|\.git)?(?:[?#]|$)~i', $address, $m)) return self::gitlab($m[1]);
        if (preg_match('~^https?://(?:www\.)?codeberg\.org/([\w.-]+)/([\w.-]+?)(?:\.git)?(?:[/?#]|$)~i', $address, $m)) return self::codeberg($m[1], $m[2]);
        if (preg_match('~^https?://(?:www\.)?f-droid\.org/(?:[a-z_-]+/)?packages/([A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)+)(?:/|$|\?)~i', $address, $m)) return self::fdroid($m[1], $address, $robots);
        if (preg_match('~^https?://(?:www\.)?sourceforge\.net/projects/([A-Za-z0-9._-]+)(?:/|$|\?)~i', $address, $m)) return self::sourceforge($m[1]);
        if (ApkSources::isApkPure($address)) return ApkSources::readApkPure($address, $robots, $allowBeta, $maxAgeDays);
        if (ApkSources::isApkMirror($address)) return ApkSources::readApkMirror($address, $robots, $allowBeta, $maxAgeDays, $preferArch);

        $page = WebReader::page($address, $robots);
        if (!WebPage::isText($page->type)) {
            $platform = self::platform($page->type, $page->name);
            if ($platform === null) throw new WebTrouble('این نشانی نه صفحه است و نه فایل نصبی برنامه');
            return ['how' => 'file', 'title' => null, 'about' => null, 'pictures' => [], 'framed' => false, 'files' => [self::file($address, $page->name, $platform, null)], 'page' => null, 'page_version' => self::version($page->name)];
        }
        if ($page->isFeed()) {
            $offers = self::fromFeed($page, $maxAgeDays);
            if ($offers) return ['how' => 'feed', 'title' => $page->title(), 'about' => null, 'pictures' => [], 'framed' => false, 'files' => [], 'offers' => $offers, 'page' => null];
        }
        if ($page->isSitemap()) {
            $offers = self::fromSitemap($page, $maxAgeDays, $robots);
            if ($offers) return ['how' => 'sitemap', 'title' => $page->title() ?? basename((string)parse_url($address, PHP_URL_PATH)), 'about' => null, 'pictures' => [], 'framed' => false, 'files' => [], 'offers' => $offers, 'page' => null];
        }
        $ld = $page->structuredApp();
        $files = self::onPage($page);
        $inside = array_values(array_filter($files, fn ($file) => !$file['frame'])) ?: self::behind($page, $robots);
        $title = $page->title() ?? $ld['name'];
        $pictures = $page->pictures($title ?? '', true);
        if ($ld['picture'] !== null && !in_array($ld['picture'], $pictures, true)) array_unshift($pictures, $ld['picture']);
        $about = AgentBrain::enabled()
            ? AgentBrain::cleanAppAbout($page->describes(), $ld['about'], $page->paragraphs(), $title ?? '')
            : ($page->describes() ?? $ld['about']);
        return [
            'how' => 'page',
            'title' => $title,
            'about' => $about,
            'pictures' => array_slice(array_values(array_unique($pictures)), 0, 6),
            'framed' => !$inside && $files,
            'files' => $inside ?: $files,
            'page' => $page,
            'page_version' => $page->appVersion(),
        ];
    }

    /** Whether [url] points to a known software release platform that AppFinder can read natively. */
    private static function isReleaseHost(string $url): bool
    {
        if (ApkSources::isSupportedHost($url)) return true;
        return (bool)preg_match('~^https?://(?:www\.)?(?:github\.com/[\w.-]+/[\w.-]+|gitlab\.com/[\w.-]+/[\w.-]+|codeberg\.org/[\w.-]+/[\w.-]+|f-droid\.org/(?:[a-z_-]+/)?packages/[A-Za-z0-9._-]+|sourceforge\.net/projects/[A-Za-z0-9._-]+)~i', $url);
    }

    // ── Files ──────────────────────────────────────────────────────────────

    public static function platform(string $type, string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== '' && isset(self::ENDINGS[$ext])) return self::ENDINGS[$ext];
        if ($ext !== '' && in_array($ext, self::NON_INSTALLER_EXT, true)) return null;
        return self::TYPES[explode(';', $type)[0]] ?? null;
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

    /** Whether a file name or button label advertises a cracked/modded build (allowing explicit "بدون مود" / "unmodded"). */
    private static function isBlocked(string $text): bool
    {
        $clean = preg_replace('/(?:بدون|غیر)[\x{200C}\s]*(?:مود|کرک|دستکاری)|(?<![a-z])(?:no|non|un)[ -]?(?:mod(?:ded)?|crack(?:ed)?)(?![a-z])/iu', ' ', $text) ?? $text;
        return (bool)preg_match(self::NEVER, $clean);
    }

    private static function onPage(WebPage $page): array
    {
        $found = [];
        foreach ($page->files(array_keys(self::ENDINGS)) as $file) {
            $name = basename(rawurldecode((string)parse_url($file['url'], PHP_URL_PATH)));
            if (self::isBlocked($name . ' ' . $file['text'])) continue;
            $found[] = self::file($file['url'], $name, self::platform('', $name), $page->url, $file['text'], $file['frame']);
        }
        return $found;
    }

    /** Files behind AJAX download boxes, buttons, data-url actions, meta-refresh, Schema.org, or official release links. */
    private static function behind(WebPage $page, bool $robots, bool $deeper = true): array
    {
        foreach ($page->downloadBoxUrls() as $boxUrl) {
            try {
                $res = WebReader::page($boxUrl, $robots, 20, $page->url, ['X-Requested-With: XMLHttpRequest']);
            } catch (WebTrouble $e) {
                continue;
            }
            $boxFiles = self::fromDownloadBox($res, $page->url);
            if ($boxFiles) return $boxFiles;
        }
        $found = [];
        $pages = [];
        $candidates = [];
        $add = function (string $url, string $text) use (&$candidates, $page) {
            if ($url === $page->url || isset($candidates[$url])) return;
            $check = $text . ' ' . rawurldecode((string)parse_url($url, PHP_URL_PATH));
            if (self::isBlocked($check) || preg_match(self::SKIP_BUTTON, $check)) return;
            $candidates[$url] = ['url' => $url, 'text' => $text];
        };
        if (($refresh = $page->metaRefresh()) !== null) $add($refresh, 'download');
        foreach ($page->structuredApp()['files'] as $u) $add($u, 'download');
        foreach ($page->actions() as $action) {
            if (!$action['frame']) $add($action['url'], $action['text']);
        }
        foreach (self::buttons($page) as $link) $add($link['url'], $link['text']);

        foreach (array_slice(array_values($candidates), 0, self::BUTTONS) as $link) {
            if ($deeper && self::isReleaseHost($link['url']) && WebReader::site($link['url']) !== WebReader::site($page->url)) {
                try {
                    $external = self::read($link['url'], $robots);
                    if ($external['files']) return $external['files'];
                } catch (WebTrouble $e) {
                    continue;
                }
            }
            try {
                $about = WebReader::about($link['url'], $robots, $page->url);
            } catch (WebTrouble $e) {
                continue;
            }
            if (WebPage::isText($about['type'])) {
                if (SitePages::near($about['url'], $page->url) || self::isReleaseHost($about['url'])) $pages[$about['url']] = true;
                continue;
            }
            $platform = self::platform($about['type'], $about['name']);
            if ($platform !== null && !self::isBlocked($about['name'] . ' ' . $link['text'])) {
                $found[] = self::file($link['url'], $about['name'], $platform, $page->url, $link['text']);
            }
        }
        if ($found || !$deeper) return $found;
        foreach (array_slice(array_keys($pages), 0, self::DEEPER) as $url) {
            if (self::isReleaseHost($url) && WebReader::site($url) !== WebReader::site($page->url)) {
                try {
                    $external = self::read($url, $robots);
                    if ($external['files']) return $external['files'];
                } catch (WebTrouble $e) {
                    continue;
                }
            }
            try {
                $inside = WebReader::page($url, $robots, 30, $page->url);
            } catch (WebTrouble $e) {
                continue;
            }
            $found = array_filter(self::onPage($inside), fn ($file) => !$file['frame']) ?: self::behind($inside, $robots, false);
            if ($found) return array_values($found);
        }
        return [];
    }

    /** Extracts installer files from an AJAX download-box JSON or HTML response. */
    private static function fromDownloadBox(WebPage $res, string $from): array
    {
        $body = trim($res->body);
        if ($body === '') return [];
        if ($body[0] === '{' || $body[0] === '[') {
            $json = json_decode($body, true);
            if (is_array($json)) {
                $html = null;
                foreach ([$json['data']['content'] ?? null, $json['data']['html'] ?? null, $json['content'] ?? null, $json['html'] ?? null] as $part) {
                    if (is_string($part) && trim($part) !== '') {
                        $html = $part;
                        break;
                    }
                }
                if ($html !== null) return self::onPage(new WebPage($from, 'text/html; charset=utf-8', $html));
                $found = [];
                $walk = function ($node) use (&$walk, &$found, $from) {
                    if (!is_array($node)) return;
                    $url = is_string($node['url'] ?? null) ? $node['url'] : (is_string($node['href'] ?? null) ? $node['href'] : null);
                    if ($url !== null) {
                        $joined = WebReader::join($from, $url);
                        $name = $joined !== null ? basename(rawurldecode((string)parse_url($joined, PHP_URL_PATH))) : '';
                        $platform = $name !== '' ? self::platform('', $name) : null;
                        $label = WebPage::line((string)($node['title'] ?? $node['label'] ?? $node['name'] ?? ''));
                        if ($joined !== null && $platform !== null && !self::isBlocked($name . ' ' . $label)) {
                            $found[] = self::file($joined, $name, $platform, $from, $label);
                        }
                    }
                    foreach ($node as $child) if (is_array($child)) $walk($child);
                };
                $walk($json);
                return $found;
            }
        }
        return self::onPage(new WebPage($from, 'text/html; charset=utf-8', $body));
    }

    /**
     * Links that say "download" and nothing the page is not about. On a list
     * every link says it too, but with the name of another app.
     */
    private static function buttons(WebPage $page): array
    {
        $title = (string)$page->title();
        $own = array_flip(SongNames::words($title, false));
        $generic = array_flip(self::GENERIC);
        $found = [];
        foreach ($page->links() as $link) {
            if ($link['frame'] || $link['url'] === $page->url) continue;
            $check = $link['text'] . ' ' . rawurldecode((string)parse_url($link['url'], PHP_URL_PATH));
            if (self::isBlocked($check) || preg_match(self::SKIP_BUTTON, $check)) continue;
            $path = SongNames::plain(rawurldecode((string)parse_url($link['url'], PHP_URL_PATH)));
            $plainText = SongNames::plain($link['text']);
            if (!preg_match(self::DOWNLOAD, $plainText . ' ' . $path) && !self::isReleaseHost($link['url'])) continue;
            $words = SongNames::words($link['text'], false);
            $unknown = 0;
            foreach ($words as $word) {
                if (isset($own[$word]) || isset($generic[$word]) || preg_match('/\d/', $word)) continue;
                if ($title !== '' && SongNames::answers($word, $title) >= 1.0) continue;
                $unknown++;
            }
            // Reject buttons naming another app ("دانلود رادیو"); allow 1 benign qualifier on multi-word direct/mirror buttons.
            $strongSignal = (bool)preg_match('/مستقیم|سرور|direct|mirror|apk|exe|msi|arm64|64|32/iu', $plainText . ' ' . $path);
            if ($unknown > ($strongSignal && count($words) >= 3 ? 1 : 0)) continue;
            $found[] = $link;
        }
        // The buttons for one of the platforms before "all downloads".
        usort($found, fn ($a, $b) => preg_match('/android|apk|win|exe|msi|اندروید|ویندوز/iu', $b['text'] . $b['url']) <=> preg_match('/android|apk|win|exe|msi|اندروید|ویندوز/iu', $a['text'] . $a['url']));
        return array_slice($found, 0, self::BUTTONS);
    }

    /** One file for each app and platform; an app's page also names others, whose names are not in its title. */
    private static function apps(array $opened, array $platforms, bool $allowBeta = false, string $preferArch = 'universal'): array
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
            if (in_array($opened['how'], ['github', 'gitlab', 'codeberg', 'fdroid', 'sourceforge', 'apkpure', 'apkmirror'], true)) {
                uasort($keys, fn ($a, $b) => count($b) <=> count($a));
                $keys = array_slice($keys, 0, 1, true);
            }
            foreach ($keys as $files) $apps[] = self::pick($files, $allowBeta, $preferArch);
        }
        return array_slice($apps, 0, self::MOST);
    }

    /** The file most people can use: no early version (unless allowed), the newest, matching preferred architecture. */
    private static function pick(array $files, bool $allowBeta = false, string $preferArch = 'universal'): array
    {
        $archRank = static function (array $f) use ($preferArch): int {
            if ($f['platform'] !== 'android' || $preferArch === 'universal') return $f['rank'];
            if ($f['runs'] === $preferArch) return -1;
            return $f['rank'];
        };
        usort($files, fn ($a, $b) => ($allowBeta ? 0 : ($b['plain'] <=> $a['plain'])) ?: version_compare($b['version'] ?? '0', $a['version'] ?? '0') ?: ($b['plain'] <=> $a['plain']) ?: ($archRank($a) <=> $archRank($b)));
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
        // Strip site stamps in brackets, at start ("Soft98.iR-WinRAR-7.01"), or at end ("Telegram.5.8_Soft98.iR").
        $domains = '(?:com|ir|net|org|co|info|me|app|site|xyz|top|cc|pro|club|download)';
        $name = preg_replace('/[(\[][^)\]]*\.[a-z]{2,4}[)\]]/i', ' ', $name);
        $name = preg_replace('/^(?:www\.)?[a-z0-9-]+\.' . $domains . '[_\s@-]+/i', ' ', $name);
        $name = preg_replace('/[_\s@-](?:www\.)?[a-z0-9-]+\.' . $domains . '$/i', ' ', $name);
        return preg_replace([self::PROCESSOR, self::VERSION, self::EARLY, '/\+/'], [' ', ' ', ' ', ' plus '], $name);
    }

    public static function version(string $name): ?string
    {
        $clean = (string)preg_replace(self::PROCESSOR, ' ', SongNames::digits($name));
        // Explicit Persian/English version label first ("نسخه 12.3.4", "ورژن 2.1", "Version: 3.4.5").
        if (preg_match('/(?:نسخه(?:‌?ی| ی)?|ورژن|version|ver\.?)\s*[:：\-]?\s*v?(\d+(?:[._]\d+)+|\d{1,5}(?:\.[a-z0-9]+)?)/iu', $clean, $m)) {
            return self::cleanVersion(strtr($m[1], '_', '.'));
        }
        if (preg_match(self::VERSION, $clean, $m)) {
            return self::cleanVersion(strtr($m[1], '_', '.'));
        }
        return null;
    }

    /** Normalizes a version string for display and storage (strips leading v/نسخه, converts Persian digits). */
    public static function cleanVersion(?string $version): ?string
    {
        if ($version === null) return null;
        $v = SongNames::digits(WebPage::line($version));
        $v = preg_replace('/^(?:نسخه(?:‌?ی| ی)?|ورژن|version|ver\.?)\s*[:：\-]?\s*/iu', '', $v) ?? $v;
        $v = preg_replace('/\s*[(\[][^)\]]*[)\]]\s*$/u', '', $v) ?? $v;
        $v = preg_replace('/^v\.?(?=\d)/i', '', trim($v)) ?? $v;
        $v = trim($v, " \t\n\r\0\x0B-_()[]");
        if ($v === '' || !preg_match('/\d/', $v)) return null;
        return mb_substr($v, 0, 32);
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
        $parts = preg_split('/\s*[|»•]\s*/u', $text) ?: [$text];
        if (count($parts) > 1 && !preg_match('/^(?:دانلود|دریافت|download)\b/iu', $parts[0])) {
            foreach (array_slice($parts, 1) as $segment) {
                if (preg_match('/^(?:دانلود|دریافت|download)\b/iu', $segment)) {
                    $text = $segment;
                    break;
                }
            }
        }
        $bare = SongNames::digits($text);
        // Strip leading chart rank numbers ("1. Telegram", "#1 Telegram", "2- Telegram", "۱- تلگرام") without breaking "7-Zip" or "1Password".
        $bare = preg_replace('/^\s*(?:#\s*\d{1,3}\s+|\d{1,3}\s*[.)]\s+|\d{1,3}\s*[-–—:]\s+|\d{1,3}\s*[-–—]\s*(?=\p{Arabic}))/u', '', $bare);
        $bare = preg_replace('/^(?:دانلود|دریافت|download)\s+/iu', '', $bare);
        $bare = preg_replace('/^(?:(?:رایگان|آخرین|جدیدترین|نسخه(?:‌?ی| ی)?|برنامه(?:‌?ی| ی)?|نرم[\x{200C} ]?افزار|اپلیکیشن|بازی)\s+)+(?=\S)/u', '', $bare);
        $bare = preg_replace('/\s*[-–—]\s*(?:APKPure(?:\.(?:com|net))?|APKMirror).*$/iu', '', $bare);
        $bare = preg_replace('/\s+(?:v\.?\s?|نسخه(?:‌?ی| ی)?\s+|ورژن\s+)?\d+(?:\.\d+)+.*$/iu', '', $bare);
        $bare = preg_replace('/\s*(?:[–—|»•:؛]|\s-(?=\s|\p{Arabic})).*$/u', '', $bare);
        $bare = preg_replace('/\s*\+\s*(?:نسخه|مود|دیتا|دانلود|mod|full|data|apk).*$/iu', '', $bare);
        $bare = preg_replace('/\s+(?:(?:برای|مخصوص)\s+(?:اندروید|ویندوز|کامپیوتر|گوشی)|(?:x?apks?|exe)\s+(?:for\s+android\s+)?download(?:\s+by\s+.+)?|x?apks?\s+for\s+android|free\s+download|for\s+(?:android|windows)).*$/iu', '', $bare);
        $bare = preg_replace('/^[\s\-–—|:،؛]+|[\s\-–—|:،؛]+$/u', '', $bare);
        return mb_substr($bare !== '' ? $bare : $text, 0, 80);
    }

    /** The name of a file as a person would write it, for the time until it is opened. */
    public static function spoken(string $name): string
    {
        $bare = trim(preg_replace('/[\s._-]+/', ' ', self::bare(preg_replace('/(?<![a-z])(?:setup|installer|release|signed)(?![a-z])/i', ' ', $name))));
        return mb_substr($bare !== '' ? $bare : $name, 0, 80);
    }

    // ── Lists & Feeds ──────────────────────────────────────────────────────

    /** The links of [page] that lead to apps, found out by opening up to 3 samples of each likely kind. */
    private static function links(WebPage $page): ?array
    {
        $groups = SitePages::groups($page);
        $budget = 8;
        foreach (array_slice(SitePages::likely($groups, '/دانلود|برنامه|نرم|بازی|اندروید|ویندوز|android|windows|download|apps?\b|software|apk|packages/iu', Agent::APPS), 0, self::PROBES) as $shape) {
            if ($budget <= 0) break;
            $raw = array_values(array_filter($groups[$shape], fn ($link) => !$link['frame'])) ?: $groups[$shape];
            $filtered = AgentBrain::enabled() ? array_values(array_filter($raw, fn ($l) => AgentBrain::scoreLink($l, Agent::APPS) > -20.0)) : $raw;
            $links = $filtered ?: $raw;
            // One link is no list.
            if (count($links) < 2) continue;
            $picked = AgentBrain::rankLinks(array_values(array_filter($links, fn ($l) => $l['picture'])) ?: $links, Agent::APPS);
            $indices = array_values(array_unique([0, min(1, count($picked) - 1), intdiv(count($picked), 2)]));
            foreach (array_slice($indices, 0, 3) as $idx) {
                if ($budget <= 0) break;
                $budget--;
                try {
                    $opened = self::open($picked[$idx]['url']);
                    if ($opened['files'] && !$opened['framed']) {
                        return ['apps' => self::listed($links), 'shape' => $shape];
                    }
                } catch (WebTrouble $e) {
                    continue;
                }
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

    private static function fromFeed(WebPage $feed, int $maxAgeDays = 0): array
    {
        $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
        $found = [];
        foreach ($feed->entries() as $entry) {
            if ($entry['url'] === '') continue;
            if ($cutoff > 0 && $entry['time'] > 0 && $entry['time'] < $cutoff) continue;
            $name = self::named($entry['title']);
            if ($name === '') continue;
            $found[] = ['url' => $entry['url'], 'name' => $name, 'data' => array_filter(['title' => $entry['title'], 'picture' => $entry['picture']])];
            if (count($found) >= self::MOST) break;
        }
        return $found;
    }

    private static function fromSitemap(WebPage $sitemap, int $maxAgeDays = 0, bool $robots = true, bool $followIndex = true): array
    {
        $parsed = $sitemap->sitemapEntries(self::MOST * 2);
        $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
        $found = [];
        foreach ($parsed['entries'] as $entry) {
            if ($cutoff > 0 && $entry['time'] > 0 && $entry['time'] < $cutoff) continue;
            if (preg_match('#/(?:tag|tags|category|author|page|contact|about|privacy|rules|faq|search)/#i', $entry['url'])) continue;
            $name = self::named($entry['title'] ?: basename((string)parse_url($entry['url'], PHP_URL_PATH)));
            if ($name === '') continue;
            $found[] = ['url' => $entry['url'], 'name' => $name, 'data' => array_filter(['title' => $entry['title'], 'picture' => $entry['picture']])];
            if (count($found) >= self::MOST) break;
        }
        if (!$found && $followIndex && $parsed['sitemaps']) {
            $child = null;
            foreach ($parsed['sitemaps'] as $sm) {
                if (preg_match('/post|app|soft|android|windows|download|program/i', $sm)) {
                    $child = $sm;
                    break;
                }
            }
            $child = $child ?? $parsed['sitemaps'][0];
            try {
                return self::fromSitemap(WebReader::page($child, $robots), $maxAgeDays, $robots, false);
            } catch (WebTrouble $e) {
                return [];
            }
        }
        return $found;
    }

    private static function feedOffers(WebPage $page, bool $robots, int $maxAgeDays = 0): ?array
    {
        $own = rtrim(preg_replace('#[?\#].*$#', '', $page->url), '/');
        $root = (parse_url($page->url, PHP_URL_PATH) ?: '/') === '/';
        $try = array_filter($page->feeds(), fn ($feed) => $root || strncmp(rawurldecode($feed), rawurldecode($own) . '/', strlen(rawurldecode($own)) + 1) === 0);
        if (!$try && preg_match('#/wp-(?:content|includes)/#', $page->body)) $try = ["$own/feed/"];
        foreach (array_slice(array_values($try), 0, 2) as $url) {
            try {
                $feed = WebReader::page($url, $robots);
                $apps = $feed->isFeed() ? self::fromFeed($feed, $maxAgeDays) : [];
                if ($apps) return ['url' => $feed->url, 'apps' => $apps];
            } catch (WebTrouble $e) {
                continue;
            }
        }
        return null;
    }

    // ── GitHub, GitLab, Codeberg, F-Droid, SourceForge ─────────────────────

    /** The newest release of a project, from GitHub's API with automatic HTML fallback on rate limit. */
    private static function github(string $owner, string $project): array
    {
        $api = rtrim((string)config('agent.github_api', 'https://api.github.com'), '/') . '/repos/' . rawurlencode($owner) . '/' . rawurlencode($project);
        $token = (string)config('agent.github_token', env('GITHUB_TOKEN', ''));
        $headers = $token !== '' ? ["Authorization: Bearer $token", 'Accept: application/vnd.github+json'] : ['Accept: application/vnd.github+json'];
        try {
            $about = self::json($api, $headers);
        } catch (WebTrouble $e) {
            if ($e->status === 403) return self::githubHtml($owner, $project);
            throw $e;
        }
        if (!$about) throw new WebTrouble('این پروژه در GitHub پیدا نشد');
        try {
            $release = self::json("$api/releases/latest", $headers);
            $files = $release ? self::githubAssets($release) : [];
            // Projects that tag prereleases or ship separate platform releases need a look at recent releases.
            if (!$files) {
                $recent = self::json("$api/releases?per_page=8", $headers) ?? [];
                foreach ([false, true] as $allowPre) {
                    foreach ($recent as $one) {
                        if (!is_array($one) || empty($one['assets']) || (!empty($one['prerelease']) && !$allowPre)) continue;
                        $candidate = self::githubAssets($one);
                        if ($candidate) {
                            $release = $one;
                            $files = $candidate;
                            break 2;
                        }
                    }
                }
            }
        } catch (WebTrouble $e) {
            if ($e->status === 403) return self::githubHtml($owner, $project);
            throw $e;
        }
        if (!$release) throw new WebTrouble('این پروژه در GitHub فایلی منتشر نکرده است');
        $words = fn ($text) => is_string($text) && trim($text) !== '' ? WebPage::line($text) : null;
        return ['how' => 'github', 'title' => $words($about['name'] ?? null) ?? $project, 'about' => $words($about['description'] ?? null),
            'pictures' => array_values(array_filter([$about['owner']['avatar_url'] ?? null], 'is_string')), 'framed' => false, 'files' => $files, 'page' => null];
    }

    private static function githubAssets(array $release): array
    {
        $files = [];
        foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
            $name = (string)($asset['name'] ?? '');
            $platform = self::platform('', $name);
            if ($platform === null || !is_string($asset['browser_download_url'] ?? null)) continue;
            $files[] = ['version' => self::version((string)($release['tag_name'] ?? '')) ?? self::version($name)] + self::file($asset['browser_download_url'], $name, $platform, $release['html_url'] ?? null);
        }
        return $files;
    }

    /** HTML fallback when GitHub API returns 403 rate limit (60 req/hr unauthenticated). */
    private static function githubHtml(string $owner, string $project): array
    {
        $web = rtrim((string)config('agent.github_web', 'https://github.com'), '/');
        $repoPath = rawurlencode($owner) . '/' . rawurlencode($project);
        $latest = WebReader::page("$web/$repoPath/releases/latest", false);
        $files = self::onPage($latest);
        $tag = preg_match('#/releases/tag/([^/?\#]+)#', $latest->url, $m) ? rawurldecode($m[1]) : null;
        if (!$files && $tag !== null) {
            try {
                $expanded = WebReader::page("$web/$repoPath/releases/expanded_assets/" . rawurlencode($tag), false, 30, $latest->url);
                $files = self::onPage($expanded);
            } catch (WebTrouble $e) {
                // Keep whatever was on the release page.
            }
        }
        if ($tag !== null) {
            $ver = self::version($tag);
            foreach ($files as $i => $f) if ($f['version'] === null && $ver !== null) $files[$i]['version'] = $ver;
        }
        if (!$files) throw new WebTrouble('GitHub فعلا به این سرور جواب نمی‌دهد؛ کمی بعد دوباره امتحان می‌شود', true, 403);
        return ['how' => 'github', 'title' => $project, 'about' => $latest->describes(), 'pictures' => array_values(array_filter([$latest->picture()])), 'framed' => false, 'files' => $files, 'page' => null];
    }

    /** GitLab public releases API (gitlab.com/group/project). */
    private static function gitlab(string $projectPath): array
    {
        $api = rtrim((string)config('agent.gitlab_api', 'https://gitlab.com/api/v4'), '/');
        $encoded = rawurlencode(trim($projectPath, '/'));
        $about = self::json("$api/projects/$encoded");
        $releases = self::json("$api/projects/$encoded/releases?per_page=5") ?? [];
        $files = [];
        foreach ($releases as $release) {
            if (!is_array($release)) continue;
            $tag = (string)($release['tag_name'] ?? '');
            $from = is_string($release['_links']['self'] ?? null) ? $release['_links']['self'] : null;
            foreach ((array)($release['assets']['links'] ?? []) as $link) {
                if (!is_array($link)) continue;
                $url = is_string($link['direct_asset_url'] ?? null) ? $link['direct_asset_url'] : (is_string($link['url'] ?? null) ? $link['url'] : null);
                if ($url === null) continue;
                $name = basename(rawurldecode((string)parse_url($url, PHP_URL_PATH))) ?: (string)($link['name'] ?? '');
                $platform = self::platform('', $name);
                if ($platform === null) continue;
                $files[] = ['version' => self::version($tag) ?? self::version($name)] + self::file($url, $name, $platform, $from, (string)($link['name'] ?? ''));
            }
            if (!$files && is_string($release['description'] ?? null)) {
                $descPage = new WebPage($from ?? "https://gitlab.com/$projectPath", 'text/html', $release['description']);
                foreach (self::onPage($descPage) as $f) {
                    $files[] = ['version' => self::version($tag) ?? $f['version']] + $f;
                }
            }
            if ($files) break;
        }
        if (!$files) throw new WebTrouble('این پروژه در GitLab فایل نصبی منتشر نکرده است');
        $name = is_string($about['name'] ?? null) ? WebPage::line($about['name']) : basename($projectPath);
        $desc = is_string($about['description'] ?? null) ? WebPage::line($about['description']) : null;
        return ['how' => 'gitlab', 'title' => $name, 'about' => $desc, 'pictures' => array_values(array_filter([$about['avatar_url'] ?? null], 'is_string')), 'framed' => false, 'files' => $files, 'page' => null];
    }

    /** Codeberg / Forgejo public releases API (codeberg.org/owner/repo). */
    private static function codeberg(string $owner, string $project): array
    {
        $api = rtrim((string)config('agent.codeberg_api', 'https://codeberg.org/api/v1'), '/') . '/repos/' . rawurlencode($owner) . '/' . rawurlencode($project);
        $about = self::json($api);
        if (!$about) throw new WebTrouble('این پروژه در Codeberg پیدا نشد');
        $releases = self::json("$api/releases?limit=5") ?? [];
        $files = [];
        foreach ($releases as $release) {
            if (!is_array($release) || empty($release['assets'])) continue;
            $files = self::githubAssets($release);
            if ($files) break;
        }
        if (!$files) throw new WebTrouble('این پروژه در Codeberg فایل نصبی منتشر نکرده است');
        $words = fn ($text) => is_string($text) && trim($text) !== '' ? WebPage::line($text) : null;
        return ['how' => 'codeberg', 'title' => $words($about['name'] ?? null) ?? $project, 'about' => $words($about['description'] ?? null),
            'pictures' => array_values(array_filter([$about['avatar_url'] ?? ($about['owner']['avatar_url'] ?? null)], 'is_string')), 'framed' => false, 'files' => $files, 'page' => null];
    }

    /** F-Droid official package API (f-droid.org/packages/<id>/). */
    private static function fdroid(string $pkg, string $address, bool $robots): array
    {
        $base = rtrim((string)config('agent.fdroid_api', 'https://f-droid.org'), '/');
        $data = self::json("$base/api/v1/packages/" . rawurlencode($pkg));
        if (!$data || empty($data['packages']) || !is_array($data['packages'])) {
            throw new WebTrouble('این برنامه در F-Droid پیدا نشد');
        }
        $suggested = (int)($data['suggestedVersionCode'] ?? 0);
        $files = [];
        foreach ($data['packages'] as $p) {
            if (!is_array($p) || empty($p['versionCode'])) continue;
            $code = (int)$p['versionCode'];
            if ($suggested > 0 && $code !== $suggested) continue;
            $ver = is_string($p['versionName'] ?? null) ? $p['versionName'] : (string)$code;
            $name = "{$pkg}_{$code}.apk";
            $files[] = ['version' => self::version($ver) ?? $ver] + self::file("$base/repo/$name", $name, 'android', $address);
        }
        if (!$files) {
            $first = $data['packages'][0];
            $code = (int)($first['versionCode'] ?? 0);
            if ($code > 0) {
                $ver = is_string($first['versionName'] ?? null) ? $first['versionName'] : (string)$code;
                $name = "{$pkg}_{$code}.apk";
                $files[] = ['version' => self::version($ver) ?? $ver] + self::file("$base/repo/$name", $name, 'android', $address);
            }
        }
        if (!$files) throw new WebTrouble('در F-Droid فایل APK برای این برنامه پیدا نشد');
        $title = $pkg;
        $about = null;
        $pictures = [];
        try {
            $htmlUrl = $base === 'https://f-droid.org' ? $address : "$base/en/packages/" . rawurlencode($pkg) . '/';
            $html = WebReader::page($htmlUrl, $robots);
            $title = $html->title() ?? $title;
            $about = $html->describes();
            $pictures = array_values(array_filter([$html->picture(), $html->icon()]));
        } catch (WebTrouble $e) {
            // Package API alone is enough; APK carries name and icon inside.
        }
        return ['how' => 'fdroid', 'title' => $title, 'about' => $about, 'pictures' => $pictures, 'framed' => false, 'files' => $files, 'page' => null];
    }

    /** SourceForge project best_release.json & RSS feed (sourceforge.net/projects/<name>/). */
    private static function sourceforge(string $project): array
    {
        $web = rtrim((string)config('agent.sourceforge_web', 'https://sourceforge.net'), '/');
        $slug = rawurlencode($project);
        $files = [];
        $best = self::json("$web/projects/$slug/best_release.json");
        if ($best) {
            $releases = array_filter([
                $best['platform_releases']['windows'] ?? null,
                $best['release'] ?? null,
            ], 'is_array');
            foreach ($releases as $rel) {
                $url = is_string($rel['url'] ?? null) ? $rel['url'] : null;
                $fname = is_string($rel['filename'] ?? null) ? basename($rel['filename']) : '';
                $platform = self::platform('', $fname);
                if ($url !== null && $platform !== null && !self::isBlocked($fname)) {
                    $files[] = self::file($url, $fname, $platform, "$web/projects/$slug/");
                }
            }
        }
        if (!$files) {
            try {
                $rss = WebReader::page("$web/projects/$slug/rss", false);
                foreach ($rss->entries() as $entry) {
                    $url = $entry['url'];
                    $path = preg_replace('#/download$#i', '', rawurldecode((string)parse_url($url, PHP_URL_PATH)));
                    $fname = basename($path);
                    $platform = self::platform('', $fname);
                    if ($platform === null || self::isBlocked($fname)) continue;
                    $files[] = self::file($url, $fname, $platform, "$web/projects/$slug/");
                    if (count($files) >= 12) break;
                }
            } catch (WebTrouble $e) {
                // Fall through to error below.
            }
        }
        if (!$files) throw new WebTrouble('در این پروژهٔ SourceForge فایل نصبی پیدا نشد');
        return ['how' => 'sourceforge', 'title' => $project, 'about' => null, 'pictures' => [], 'framed' => false, 'files' => $files, 'page' => null];
    }

    private static function json(string $url, array $headers = []): ?array
    {
        try {
            $data = json_decode(WebReader::page($url, false, 30, null, $headers)->body, true);
        } catch (WebTrouble $e) {
            if ($e->status === 404) return null;
            // Rate-limited APIs (e.g. GitHub's 60 req/hr unauthenticated limit) are passing troubles; GitHub falls back to HTML above.
            if ($e->status === 403) throw new WebTrouble('سایت فعلا به این سرور جواب نمی‌دهد؛ کمی بعد دوباره امتحان می‌شود', true, 403);
            throw $e;
        }
        return is_array($data) ? $data : null;
    }
}
