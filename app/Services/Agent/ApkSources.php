<?php

namespace App\Services\Agent;

use DOMElement;

/**
 * First-class compatibility adapter for APKPure (apkpure.com / apkpure.net /
 * m.apkpure.* / d.apkpure.* / d.cdnpure.com) and APKMirror (apkmirror.com).
 *
 * Covers every page type on both sites:
 * - APKPure: single app pages (any locale, mobile/desktop, /download, /versions,
 *   /download/{code}-APK, /p/{pkg}, direct CDN /b/APK/{pkg}), homepage, charts,
 *   categories, developer pages, and search results, using APKPure's JSON version
 *   & search APIs with HTML fallback and strict standalone-APK vs XAPK filtering.
 * - APKMirror: canonical app pages (/apk/{dev}/{app}/), app RSS feeds, release
 *   pages (...-release/), variant pages (...-android-apk-download/), download
 *   interstitials (.../download/ -> download.php?id=...&key=...), homepage,
 *   /uploads/, /popular-*, /categories/*, /apk/{dev}/ developer pages, listing
 *   RSS feeds, and search pages, with strict APK vs BUNDLE (APKM) filtering,
 *   architecture/DPI/minSDK ranking, semantic version sorting, and canonical app
 *   URL normalization so discovered apps receive automatic future updates.
 */
final class ApkSources
{
    private const APKPURE_HOSTS = [
        'apkpure.com', 'apkpure.net', 'm.apkpure.com', 'm.apkpure.net',
        'd.apkpure.com', 'd.apkpure.net', 'd.cdnpure.com',
    ];

    private const APKPURE_CDN_HOSTS = ['d.apkpure.com', 'd.apkpure.net', 'd.cdnpure.com'];

    private const APKPURE_NON_APP_PREFIXES = [
        'how-to', 'news', 'reviews', 'articles', 'topics', 'developer', 'developers',
        'search', 'tag', 'tags', 'category', 'categories', 'game', 'app', 'store',
        'discover', 'pre-register', 'videos', 'community', 'user', 'about', 'contact',
    ];

    private const ASSET_EXT = '/\.(?:html?|php|xml|json|png|jpe?g|webp|svg|gif|css|js|ico|pdf|txt)$/i';

    private const PACKAGE_RE = '/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)+$/';

    private const APKPURE_API_HEADERS = [
        'Ual-Access-Businessid: projecta',
        'Ual-Access-ProjectA: {"device_info":{"os_ver":"34"}}',
        'Accept: application/json',
    ];

    private const APKMIRROR_NON_PHONE = '/(?:\bandroid\s*tv\b|\bgoogle\s*tv\b|\bwear\s*os\b|\bandroid\s*auto\b|\bautomotive\b|\bdaydream\b|\bcar\b|\btv\b)/i';

    private const EARLY_RE = '/(?<![a-z])(?:alpha|beta|rc|dev|debug|nightly|canary|preview|test)\d*(?![a-z])/i';

    private const MAX_OFFERS = 80;

    // ── Host detection ─────────────────────────────────────────────────────

    public static function isApkPure(string $url): bool
    {
        $site = WebReader::site($url);
        if (in_array($site, self::APKPURE_HOSTS, true)) return true;
        foreach (['agent.apkpure_web', 'agent.apkpure_cdn'] as $key) {
            $cfg = (string)config($key, '');
            if ($cfg !== '' && self::sameHostPort($url, $cfg)) return true;
        }
        return false;
    }

    public static function isApkMirror(string $url): bool
    {
        $site = WebReader::site($url);
        if ($site === 'apkmirror.com') return true;
        $cfg = (string)config('agent.apkmirror_web', '');
        return $cfg !== '' && self::sameHostPort($url, $cfg);
    }

    public static function isSupportedHost(string $url): bool
    {
        return self::isApkPure($url) || self::isApkMirror($url);
    }

    /** Whether [url] is a short-lived tokenized download link (e.g. APKMirror download.php) unsuitable for link_only storage. */
    public static function isEphemeralDownload(string $url): bool
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        return (bool)preg_match('#/wp-content/themes/APKMirror/download\.php$#i', $path)
            || (self::isApkMirror($url) && preg_match('/[?&](?:key|id)=/i', $url));
    }

    private static function sameHostPort(string $url, string $configuredBase): bool
    {
        $a = parse_url($url) ?: [];
        $b = parse_url($configuredBase) ?: [];
        if (empty($a['host']) || empty($b['host'])) return false;
        $hostA = strtolower(preg_replace('/^www\./', '', (string)$a['host']));
        $hostB = strtolower(preg_replace('/^www\./', '', (string)$b['host']));
        if ($hostA !== $hostB) return false;
        $portA = (int)($a['port'] ?? (strtolower($a['scheme'] ?? 'https') === 'https' ? 443 : 80));
        $portB = (int)($b['port'] ?? (strtolower($b['scheme'] ?? 'https') === 'https' ? 443 : 80));
        if ($portA !== $portB) return false;
        $prefix = rtrim((string)($b['path'] ?? ''), '/');
        if ($prefix === '') return true;
        $pathA = (string)($a['path'] ?? '/');
        return $pathA === $prefix || strncmp($pathA, $prefix . '/', strlen($prefix) + 1) === 0;
    }

    /** Strips any test-only path prefix (from agent.apkpure_web / agent.apkmirror_web) before classifying site paths. */
    private static function relativePath(string $url, string $configKey): string
    {
        $path = (string)(parse_url($url, PHP_URL_PATH) ?? '/');
        $cfg = (string)config($configKey, '');
        if ($cfg !== '' && self::sameHostPort($url, $cfg)) {
            $prefix = rtrim((string)(parse_url($cfg, PHP_URL_PATH) ?? ''), '/');
            if ($prefix !== '' && ($path === $prefix || strncmp($path, $prefix . '/', strlen($prefix) + 1) === 0)) {
                $path = substr($path, strlen($prefix)) ?: '/';
            }
        }
        return $path;
    }

    private static function configuredBase(string $url, string $configKey, string $defaultRoot): string
    {
        $cfg = rtrim((string)config($configKey, ''), '/');
        if ($cfg !== '' && self::sameHostPort($url, $cfg)) return $cfg;
        $root = WebReader::root($url);
        return $root !== '' ? $root : $defaultRoot;
    }

    // ══════════════════════════════════════════════════════════════════════
    //  APKPURE
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Classifies any APKPure URL (desktop, mobile `m.`, `.net`, localized `/fa/`,
     * `/download`, `/versions`, `/p/{pkg}`, direct CDN `/b/APK/{pkg}`, or listing pages).
     *
     * @return array{kind: string, package: ?string, slug: ?string, canonical: string, base: string, xapk: bool}
     */
    public static function parseApkPureUrl(string $url): array
    {
        $site = WebReader::site($url);
        $base = self::configuredBase($url, 'agent.apkpure_web', 'https://apkpure.com');
        $base = preg_replace('#^(https?://)m\.#i', '$1', $base) ?? $base;
        $path = self::relativePath($url, 'agent.apkpure_web');
        $segs = array_values(array_filter(explode('/', $path), fn ($s) => $s !== ''));

        // Direct CDN URL: d.apkpure.com/b/APK/{package}?version=latest or d.cdnpure.com/b/APK/{package}
        $isCdn = in_array($site, self::APKPURE_CDN_HOSTS, true)
            || ((string)config('agent.apkpure_cdn', '') !== '' && self::sameHostPort($url, (string)config('agent.apkpure_cdn')));
        if ($isCdn || (count($segs) >= 3 && strtolower($segs[0]) === 'b' && in_array(strtoupper($segs[1]), ['APK', 'XAPK'], true))) {
            $cdnSegs = $segs;
            $cdnCfg = (string)config('agent.apkpure_cdn', '');
            if ($cdnCfg !== '' && self::sameHostPort($url, $cdnCfg)) {
                $cdnSegs = array_values(array_filter(explode('/', self::relativePath($url, 'agent.apkpure_cdn')), fn ($s) => $s !== ''));
            }
            if (count($cdnSegs) >= 3 && strtolower($cdnSegs[0]) === 'b' && in_array(strtoupper($cdnSegs[1]), ['APK', 'XAPK'], true)) {
                $pkg = rawurldecode($cdnSegs[2]);
                if (self::isPackageName($pkg)) {
                    $defaultWeb = str_ends_with($site, 'apkpure.net') ? 'https://apkpure.net' : 'https://apkpure.com';
                    $webBase = rtrim((string)config('agent.apkpure_web', ''), '/') ?: $defaultWeb;
                    return [
                        'kind' => 'cdn',
                        'package' => $pkg,
                        'slug' => 'p',
                        'canonical' => "$webBase/p/$pkg",
                        'base' => $webBase,
                        'xapk' => strtoupper($cdnSegs[1]) === 'XAPK',
                    ];
                }
            }
        }

        // Strip optional 2-letter / region locale prefix (/fa/, /ar/, /de/, /zh-cn/, /pt-br/, /cn/, /jp/, /kr/, /tw/),
        // never stripping a 2-letter app slug (e.g. /vk/com.vkontakte.android) when segment[1] is already a package name.
        $idx = 0;
        if (isset($segs[0]) && preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/i', $segs[0]) && count($segs) >= 2 && strtolower($segs[0]) !== 'p' && !self::isPackageName(rawurldecode($segs[1]))) {
            $idx = 1;
        }
        $rest = array_slice($segs, $idx);

        // App page: /{slug}/{package} or /p/{package}, optionally followed by /download, /download/{ver}, /versions, /pre-register
        if (count($rest) >= 2) {
            $slug = rawurldecode($rest[0]);
            $pkg = rawurldecode($rest[1]);
            $tail = isset($rest[2]) ? strtolower($rest[2]) : '';
            if (!in_array(strtolower($slug), self::APKPURE_NON_APP_PREFIXES, true)
                && self::isPackageName($pkg)
                && ($tail === '' || in_array($tail, ['download', 'versions', 'pre-register', 'old-versions', 'faq'], true))
            ) {
                return [
                    'kind' => 'app',
                    'package' => $pkg,
                    'slug' => $slug,
                    'canonical' => "$base/" . rawurlencode($slug) . '/' . $pkg,
                    'base' => $base,
                    'xapk' => isset($rest[3]) && (bool)preg_match('/xapk/i', $rest[3]),
                ];
            }
        }

        return ['kind' => 'list', 'package' => null, 'slug' => null, 'canonical' => $url, 'base' => $base, 'xapk' => false];
    }

    /**
     * Reads any APKPure page: app detail/download/versions/CDN via JSON API + HTML fallback,
     * or listing/chart/category/developer/search pages as normalized app offers.
     *
     * @return array{how: string, title: ?string, about: ?string, pictures: string[], framed: bool, files: array, offers?: array, page: ?WebPage, page_version?: ?string}
     */
    public static function readApkPure(string $address, bool $robots = true, bool $allowBeta = false, int $maxAgeDays = 0): array
    {
        $parsed = self::parseApkPureUrl($address);
        if ($parsed['kind'] === 'list') {
            return self::readApkPureList($address, $parsed['base'], $robots);
        }
        $package = (string)$parsed['package'];
        $canonical = $parsed['canonical'];

        // 1. Primary: APKPure's structured JSON version history API (fast, exact ABI/type metadata, no HTML bot wall).
        $fromApi = self::apkPureFromApi($package, $canonical, $allowBeta, $maxAgeDays);
        if ($fromApi !== null) {
            return $fromApi;
        }

        // 2. Fallback: parse HTML page (/download -> app page -> /versions) + direct CDN check.
        return self::apkPureFromHtml($address, $package, $canonical, $parsed['base'], $robots, $parsed['xapk']);
    }

    private static function apkPureFromApi(string $package, string $canonical, bool $allowBeta, int $maxAgeDays): ?array
    {
        $apiBase = rtrim((string)config('agent.apkpure_api', 'https://tapi.pureapk.com'), '/');
        if ($apiBase === '') return null;
        try {
            $res = WebReader::page(
                "$apiBase/v3/get_app_his_version?package_name=" . rawurlencode($package) . '&hl=en',
                false,
                30,
                null,
                self::APKPURE_API_HEADERS
            );
        } catch (WebTrouble $e) {
            return null;
        }
        $data = json_decode($res->body, true);
        if (!is_array($data) || empty($data['version_list']) || !is_array($data['version_list'])) return null;

        $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
        $files = [];
        $sawXapk = false;
        $title = null;
        $about = null;
        $pictures = [];
        $newestVer = null;

        foreach ($data['version_list'] as $entry) {
            if (!is_array($entry)) continue;
            if ($title === null && is_string($entry['title'] ?? null) && trim($entry['title']) !== '') {
                $title = WebPage::line($entry['title']);
            }
            if ($about === null && is_string($entry['whatsnew'] ?? null) && trim($entry['whatsnew']) !== '') {
                $about = WebPage::line($entry['whatsnew']);
            }
            foreach ([$entry['icon']['original']['url'] ?? null, $entry['icon']['thumbnail']['url'] ?? null, is_string($entry['icon'] ?? null) ? $entry['icon'] : null] as $pic) {
                if (is_string($pic) && preg_match('#^https?://#i', $pic) && !in_array($pic, $pictures, true)) {
                    $pictures[] = $pic;
                }
            }

            $asset = is_array($entry['asset'] ?? null) ? $entry['asset'] : [];
            $type = strtoupper(trim((string)($asset['type'] ?? '')));
            $url = is_string($asset['url'] ?? null) ? trim($asset['url']) : '';
            if ($url === '' || !preg_match('#^https?://#i', $url)) continue;
            if ($type === 'XAPK' || preg_match('#/b/XAPK/|\.xapk(?:\?|$)#i', $url)) {
                $sawXapk = true;
                continue;
            }
            if ($type !== '' && $type !== 'APK') continue;

            $upd = is_string($entry['update_date'] ?? null) ? (int)strtotime($entry['update_date']) : 0;
            if ($cutoff > 0 && $upd > 0 && $upd < $cutoff && $files) continue;

            $ver = AppFinder::cleanVersion(is_string($entry['version_name'] ?? null) ? $entry['version_name'] : null);
            $code = (int)($entry['version_code'] ?? 0);
            $native = is_array($entry['native_code'] ?? null)
                ? array_values(array_filter(array_map('strval', $entry['native_code']), fn ($a) => $a !== ''))
                : [];
            [$rank, $runs, $archLabel] = self::apkPureArch($native);
            $plain = $ver === null || !preg_match(self::EARLY_RE, $ver);
            $fileName = $package . ($ver !== null ? "-$ver" : ($code > 0 ? "-$code" : '')) . ($archLabel !== '' ? "-$archLabel" : '') . '.apk';

            if ($newestVer === null && $ver !== null && ($allowBeta || $plain)) $newestVer = $ver;
            $files[] = [
                'url' => $url,
                'name' => $fileName,
                'platform' => 'android',
                'key' => self::packageKey($package),
                'version' => $ver,
                'rank' => $rank,
                'plain' => $plain,
                'runs' => $runs,
                'from' => $canonical,
                'frame' => false,
            ];
        }

        if (!$files) {
            if ($sawXapk) {
                throw new WebTrouble('این برنامه در APKPure فقط به‌صورت بستهٔ XAPK (چندتکه‌ای) منتشر شده و فایل APK مستقل ندارد');
            }
            return null;
        }

        return [
            'how' => 'apkpure',
            'title' => $title ?? $package,
            'about' => $about,
            'pictures' => array_slice($pictures, 0, 6),
            'framed' => false,
            'files' => $files,
            'page' => null,
            'page_version' => $newestVer,
        ];
    }

    /** Maps APKPure native_code ABI array to [rank, runs, label]. */
    private static function apkPureArch(array $native): array
    {
        $lower = array_map('strtolower', $native);
        if (!$lower || array_intersect($lower, ['universal', 'unlimited', 'noarch', 'all'])) {
            return [0, null, 'universal'];
        }
        $has64 = (bool)array_intersect($lower, ['arm64-v8a', 'arm64_v8a', 'aarch64']);
        $has32 = (bool)array_intersect($lower, ['armeabi-v7a', 'armeabi_v7a', 'armeabi']);
        $hasX86 = (bool)array_intersect($lower, ['x86', 'x86_64']);
        if ($has64 && $has32) return [0, null, 'universal'];
        if ($has64 && !$hasX86) return [2, 'arm64-v8a', 'arm64-v8a'];
        if ($has32 && !$hasX86) return [3, 'armeabi-v7a', 'armeabi-v7a'];
        if ($hasX86 && !$has64 && !$has32) return [5, null, 'x86'];
        return [1, null, implode('-', array_slice($lower, 0, 2))];
    }

    private static function apkPureFromHtml(string $address, string $package, string $canonical, string $base, bool $robots, bool $hintXapk): array
    {
        $title = null;
        $about = null;
        $pictures = [];
        $pageVersion = null;
        $files = [];
        $sawXapk = $hintXapk;

        $tryUrls = array_values(array_unique(array_filter([
            preg_match('#/(?:download|versions)(?:/|$)#i', $address) ? $address : "$canonical/download",
            $canonical,
        ])));

        foreach ($tryUrls as $pageUrl) {
            try {
                $page = WebReader::page($pageUrl, $robots);
            } catch (WebTrouble $e) {
                if (stripos($e->getMessage(), 'Cloudflare') !== false || stripos($e->getMessage(), 'چالش امنیتی') !== false) throw $e;
                continue;
            }
            if (!WebPage::isText($page->type)) {
                $platform = AppFinder::platform($page->type, $page->name);
                if ($platform === 'android') {
                    $files[] = self::makeFile($page->url, $page->name ?: "$package.apk", $package, AppFinder::version($page->name), 1, true, null, $canonical);
                    break;
                }
                if (preg_match('/\.xapk$/i', $page->name)) $sawXapk = true;
                continue;
            }

            $ld = $page->structuredApp();
            $title = $title ?? self::cleanApkPureTitle($page->title() ?? $ld['name'] ?? '');
            $about = $about ?? (AgentBrain::enabled()
                ? AgentBrain::cleanAppAbout($page->describes(), $ld['about'], $page->paragraphs(), $title ?? '')
                : ($page->describes() ?? $ld['about']));
            if (!$pictures) {
                $pictures = $page->pictures($title ?? $package, true);
                if ($ld['picture'] !== null && !in_array($ld['picture'], $pictures, true)) array_unshift($pictures, $ld['picture']);
            }
            $pageVersion = $pageVersion ?? $page->appVersion() ?? AppFinder::cleanVersion($ld['version'] ?? null) ?? AppFinder::version((string)$page->title());

            // Extract direct APK links & variant cards from APKPure HTML.
            $foundOnPage = self::extractApkPureHtmlFiles($page, $package, $pageVersion, $sawXapk);
            if ($foundOnPage) {
                $files = $foundOnPage;
                break;
            }
        }

        // Last resort: check APKPure's standard direct APK endpoint d.apkpure.com/b/APK/{package}?version=latest.
        if (!$files) {
            $cdnHost = rtrim((string)config('agent.apkpure_cdn', ''), '/');
            if ($cdnHost === '') {
                $domain = str_ends_with(WebReader::site($base), 'apkpure.net') ? 'd.apkpure.net' : 'd.apkpure.com';
                $cdnHost = "https://$domain";
            }
            $directUrl = "$cdnHost/b/APK/$package?version=latest";
            try {
                $aboutRes = WebReader::about($directUrl, false, "$canonical/download");
                if (!WebPage::isText($aboutRes['type'])) {
                    if (preg_match('/\.xapk$/i', $aboutRes['name'])) {
                        $sawXapk = true;
                    } elseif (AppFinder::platform($aboutRes['type'], $aboutRes['name']) === 'android') {
                        $name = $aboutRes['name'] !== '' ? $aboutRes['name'] : "$package.apk";
                        $ver = AppFinder::version($name) ?? $pageVersion;
                        $files[] = self::makeFile($directUrl, $name, $package, $ver, 1, $ver === null || !preg_match(self::EARLY_RE, $ver), null, "$canonical/download");
                    }
                }
            } catch (WebTrouble $e) {
                // Fall through to error message below.
            }
        }

        if (!$files) {
            throw new WebTrouble($sawXapk
                ? 'این برنامه در APKPure فقط به‌صورت بستهٔ XAPK (چندتکه‌ای) منتشر شده و فایل APK مستقل ندارد'
                : 'در این صفحهٔ APKPure فایل APK مستقل پیدا نشد');
        }

        return [
            'how' => 'apkpure',
            'title' => ($title !== null && $title !== '') ? $title : $package,
            'about' => $about,
            'pictures' => array_slice(array_values(array_unique($pictures)), 0, 6),
            'framed' => false,
            'files' => $files,
            'page' => null,
            'page_version' => $pageVersion ?? ($files[0]['version'] ?? null),
        ];
    }

    /** Extracts standalone APK links (and ABI/version metadata) from an APKPure download or versions HTML page. */
    private static function extractApkPureHtmlFiles(WebPage $page, string $package, ?string $fallbackVer, bool &$sawXapk): array
    {
        $found = [];
        $seen = [];
        foreach ($page->links() as $link) {
            if ($link['frame']) continue;
            $url = $link['url'];
            $text = $link['text'];
            $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
            if (preg_match('#/b/XAPK/|\.xapk(?:\?|$)#i', $url) || preg_match('/\bxapk\b/i', $text)) {
                if (stripos($url, $package) !== false || preg_match('/\bdownload\b/i', $text)) $sawXapk = true;
                continue;
            }
            $isDirectApk = (bool)preg_match('#/b/APK/' . preg_quote($package, '#') . '(?:$|\?)#i', $url)
                || (bool)preg_match('/\.apk(?:\?|$)/i', $path);
            if (!$isDirectApk || isset($seen[$url])) continue;
            $seen[$url] = true;
            $ver = AppFinder::version($text . ' ' . $url) ?? $fallbackVer;
            $about = "$text $url";
            [$rank, $runs] = self::archFromText($about);
            $plain = $ver === null || !preg_match(self::EARLY_RE, $ver . ' ' . $text);
            $name = basename($path);
            if (!preg_match('/\.apk$/i', $name)) {
                $name = $package . ($ver !== null ? "-$ver" : '') . ($runs !== null ? "-$runs" : '') . '.apk';
            }
            $found[] = self::makeFile($url, $name, $package, $ver, $rank, $plain, $runs, $page->url);
        }

        // Also inspect raw script/attribute CDN URLs (/b/APK/{package}...).
        if (!$found && preg_match_all('~https?://[^\s"\'<>]+?/b/APK/' . preg_quote($package, '~') . '(?:\?[^\s"\'<>]*)?~i', $page->body, $m)) {
            foreach (array_unique($m[0]) as $u) {
                $u = str_replace('\\/', '/', html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (isset($seen[$u])) continue;
                $seen[$u] = true;
                $ver = AppFinder::version($u) ?? $fallbackVer;
                $found[] = self::makeFile($u, $package . ($ver !== null ? "-$ver" : '') . '.apk', $package, $ver, 1, $ver === null || !preg_match(self::EARLY_RE, $ver), null, $page->url);
            }
        }
        return $found;
    }

    /** Extracts app offers from any APKPure listing/category/chart/developer/search page. */
    private static function readApkPureList(string $address, string $base, bool $robots): array
    {
        $page = WebReader::page($address, $robots);
        if (!WebPage::isText($page->type)) {
            throw new WebTrouble('این نشانی صفحهٔ فهرست APKPure نیست');
        }
        $offers = [];
        $seen = [];
        $pushLink = function (array $link) use (&$offers, &$seen, $address) {
            if ($link['frame'] || $link['url'] === $address) return;
            $parsed = self::parseApkPureUrl($link['url']);
            if ($parsed['kind'] !== 'app' || $parsed['package'] === null) return;
            $pkg = $parsed['package'];
            // Skip APKPure's own header/footer self-promotion banner unless the path/query explicitly mentions apkpure.
            $pathQuery = self::relativePath($address, 'agent.apkpure_web') . '?' . (string)parse_url($address, PHP_URL_QUERY);
            if ($pkg === 'com.apkpure.aegon' && stripos($pathQuery, 'apkpure') === false) return;
            if (isset($seen[$pkg])) return;
            $name = self::cleanApkPureTitle($link['text']);
            if ($name === '' || preg_match('/^(?:download|install|get|all versions|old versions|more)$/i', $name)) {
                $name = ucwords(str_replace(['-', '_'], ' ', (string)$parsed['slug']));
            }
            if ($name === '') return;
            $seen[$pkg] = true;
            $offers[] = [
                'url' => $parsed['canonical'],
                'name' => mb_substr($name, 0, 80),
                'data' => array_filter([
                    'title' => $link['text'] ?: $name,
                    'picture' => $link['image'] ?? null,
                    'package' => $pkg,
                ]),
            ];
        };

        // Semantic cards first (cleanest main-content ordering), then body links as fallback.
        foreach ($page->cardLinks() as $link) {
            $pushLink($link);
            if (count($offers) >= self::MAX_OFFERS) break;
        }
        if (count($offers) < 2) {
            foreach ($page->links() as $link) {
                $pushLink($link);
                if (count($offers) >= self::MAX_OFFERS) break;
            }
        }
        if (!$offers) {
            throw new WebTrouble('در این صفحهٔ APKPure فهرست برنامه‌ای پیدا نشد');
        }
        return [
            'how' => 'apkpure_list',
            'title' => $page->title() ?? 'APKPure',
            'about' => null,
            'pictures' => [],
            'framed' => false,
            'files' => [],
            'offers' => $offers,
            'page' => null,
        ];
    }

    /** Searches APKPure via its JSON search API, falling back to HTML /search?q=. */
    public static function searchApkPure(string $root, string $rawQuery): array
    {
        $query = rawurlencode($rawQuery);
        $webBase = self::configuredBase($root, 'agent.apkpure_web', 'https://apkpure.com');
        $webBase = preg_replace('#^(https?://)m\.#i', '$1', $webBase) ?? $webBase;
        $apiBase = rtrim((string)config('agent.apkpure_api', 'https://tapi.pureapk.com'), '/');
        $out = [];
        $seen = [];

        if ($apiBase !== '') {
            try {
                $res = WebReader::page("$apiBase/v3/search_query_new?key=$query", false, 20, null, self::APKPURE_API_HEADERS);
                $json = json_decode($res->body, true);
                $groups = $json['data']['data'] ?? [];
                if (is_array($groups)) {
                    foreach ($groups as $group) {
                        $items = is_array($group['data'] ?? null) ? $group['data'] : [];
                        foreach ($items as $row) {
                            if (!is_array($row) || !empty($row['ad'])) continue;
                            $info = is_array($row['app_info'] ?? null) ? $row['app_info'] : null;
                            if (!$info) continue;
                            $pkg = trim((string)($info['package_name'] ?? ''));
                            $title = WebPage::line((string)($info['title'] ?? ''));
                            if (!self::isPackageName($pkg) || isset($seen[$pkg])) continue;
                            $seen[$pkg] = true;
                            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') ?: 'p';
                            $out[] = ["$webBase/$slug/$pkg", $title !== '' ? $title : $pkg];
                            if (count($out) >= 15) break 2;
                        }
                    }
                }
            } catch (WebTrouble $e) {
                // Fall back to HTML search below.
            }
        }
        if ($out) return $out;

        $page = WebReader::page("$webBase/search?q=$query", true, 30, "$webBase/");
        foreach (array_merge($page->cardLinks(), $page->links()) as $link) {
            if ($link['frame']) continue;
            $parsed = self::parseApkPureUrl($link['url']);
            if ($parsed['kind'] !== 'app' || $parsed['package'] === null || isset($seen[$parsed['package']])) continue;
            $seen[$parsed['package']] = true;
            $title = self::cleanApkPureTitle($link['text']) ?: $parsed['package'];
            $out[] = [$parsed['canonical'], $title];
            if (count($out) >= 15) break;
        }
        return $out;
    }

    public static function cleanApkPureTitle(string $title): string
    {
        $t = WebPage::line($title);
        $t = preg_replace('/\s*[-|–—]\s*APKPure(?:\.(?:com|net))?\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/^(?:Download|دانلود)\s+/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+(?:Latest\s+Version\s+)?(?:X?APKs?\s+)?v?\d+(?:\.\d+)+.*$/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+X?APKs?(?:\s+for\s+Android)?(?:\s+(?:Download|Old\s+Versions|File))?\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+for\s+Android\s*(?:Download)?\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+\d\.\d\s*$/u', '', $t) ?? $t; // trailing card rating like "8.2"
        return trim($t, " \t\n\r\0\x0B-|–—:");
    }

    // ══════════════════════════════════════════════════════════════════════
    //  APKMIRROR
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Classifies any APKMirror URL into:
     * `download_php`, `download_interstitial`, `variant`, `release`, `app_feed`, `app`, `list_feed`, or `list`.
     *
     * @return array{kind: string, dev: ?string, app: ?string, canonical: string, base: string}
     */
    public static function parseApkMirrorUrl(string $url): array
    {
        $base = self::configuredBase($url, 'agent.apkmirror_web', 'https://www.apkmirror.com');
        $path = self::relativePath($url, 'agent.apkmirror_web');
        $segs = array_values(array_filter(explode('/', $path), fn ($s) => $s !== ''));
        $n = count($segs);

        if (preg_match('#/wp-content/themes/APKMirror/download\.php$#i', $path)) {
            return ['kind' => 'download_php', 'dev' => null, 'app' => null, 'canonical' => $url, 'base' => $base];
        }

        if ($n >= 1 && strtolower($segs[0]) === 'apk') {
            $dev = $segs[1] ?? null;
            $app = $segs[2] ?? null;
            if ($dev !== null && $app !== null && !in_array(strtolower($app), ['feed', 'page'], true)) {
                $canonical = "$base/apk/$dev/$app/";
                $seg3 = $segs[3] ?? '';
                $seg4 = $segs[4] ?? '';
                $seg5 = $segs[5] ?? '';
                $isVarSeg = (bool)preg_match('/-(?:apk|apkm|bundle)-download$/i', $seg4);
                if ($n === 3) {
                    return ['kind' => 'app', 'dev' => $dev, 'app' => $app, 'canonical' => $canonical, 'base' => $base];
                }
                if ($n === 4 && strtolower($seg3) === 'feed') {
                    return ['kind' => 'app_feed', 'dev' => $dev, 'app' => $app, 'canonical' => $canonical, 'base' => $base];
                }
                if ($n === 4 && str_ends_with(strtolower($seg3), '-release')) {
                    return ['kind' => 'release', 'dev' => $dev, 'app' => $app, 'canonical' => $canonical, 'base' => $base];
                }
                if ($n === 5 && $isVarSeg) {
                    return ['kind' => 'variant', 'dev' => $dev, 'app' => $app, 'canonical' => $canonical, 'base' => $base];
                }
                if ($n >= 6 && $isVarSeg && strtolower($seg5) === 'download') {
                    return ['kind' => 'download_interstitial', 'dev' => $dev, 'app' => $app, 'canonical' => $canonical, 'base' => $base];
                }
                // App sub-pages like /apk/{dev}/{app}/variant-... or paginated /apk/{dev}/{app}/page/2/
                return ['kind' => 'app', 'dev' => $dev, 'app' => $app, 'canonical' => $canonical, 'base' => $base];
            }
            // Developer feed (/apk/{dev}/feed/) or developer listing (/apk/{dev}/ or /apk/{dev}/page/2/)
            if ($dev !== null && strtolower((string)$app) === 'feed') {
                return ['kind' => 'list_feed', 'dev' => $dev, 'app' => null, 'canonical' => $url, 'base' => $base];
            }
            return ['kind' => 'list', 'dev' => $dev, 'app' => null, 'canonical' => $url, 'base' => $base];
        }

        if ($n >= 1 && strtolower($segs[$n - 1]) === 'feed') {
            return ['kind' => 'list_feed', 'dev' => null, 'app' => null, 'canonical' => $url, 'base' => $base];
        }

        return ['kind' => 'list', 'dev' => null, 'app' => null, 'canonical' => $url, 'base' => $base];
    }

    /**
     * Reads any APKMirror URL:
     * - Listings / charts / uploads / categories / developers / RSS feeds -> canonical app offers.
     * - App page / app RSS feed / release page / variant page / download interstitial -> standalone APK files.
     *
     * @return array{how: string, title: ?string, about: ?string, pictures: string[], framed: bool, files: array, offers?: array, page: ?WebPage, page_version?: ?string}
     */
    public static function readApkMirror(string $address, bool $robots = true, bool $allowBeta = false, int $maxAgeDays = 0, string $preferArch = 'universal'): array
    {
        $parsed = self::parseApkMirrorUrl($address);

        if ($parsed['kind'] === 'download_php') {
            $about = WebReader::about($address, $robots);
            if (WebPage::isText($about['type'])) {
                throw new WebTrouble('این لینک دانلود APKMirror منقضی شده یا به فایل APK نمی‌رسد');
            }
            $name = $about['name'] ?: 'app.apk';
            if (preg_match('/\.(?:apkm|xapk|apks)$/i', $name)) {
                throw new WebTrouble('این فایل بستهٔ BUNDLE (APKM) است و فایل APK مستقل نیست');
            }
            return [
                'how' => 'apkmirror',
                'title' => AppFinder::spoken($name),
                'about' => null,
                'pictures' => [],
                'framed' => false,
                'files' => [self::makeFile($address, $name, AppFinder::key($name), AppFinder::version($name), 1, true, null, null)],
                'page' => null,
                'page_version' => AppFinder::version($name),
            ];
        }

        if ($parsed['kind'] === 'list' || $parsed['kind'] === 'list_feed') {
            return self::readApkMirrorList($address, $parsed['base'], $robots, $allowBeta, $maxAgeDays);
        }

        if ($parsed['kind'] === 'download_interstitial') {
            $page = WebReader::page($address, $robots);
            $direct = self::extractApkMirrorDownloadPhp($page);
            if ($direct === null) throw new WebTrouble('لینک دانلود مستقیم در صفحهٔ APKMirror پیدا نشد');
            $ver = AppFinder::version($page->title() ?? $address);
            $name = ($parsed['app'] ?? 'app') . ($ver !== null ? "-$ver" : '') . '.apk';
            return [
                'how' => 'apkmirror',
                'title' => self::cleanApkMirrorTitle($page->title() ?? (string)$parsed['app']),
                'about' => null,
                'pictures' => array_values(array_filter([self::apkMirrorIcon($page)])),
                'framed' => false,
                'files' => [self::makeFile($direct, $name, $parsed['app'] ?? 'app', $ver, 1, true, null, $page->url)],
                'page' => null,
                'page_version' => $ver,
            ];
        }

        if ($parsed['kind'] === 'variant') {
            $variantPage = WebReader::page($address, $robots);
            $file = self::resolveApkMirrorVariantPage($variantPage, $parsed['app'] ?? 'app', $robots);
            if ($file === null) {
                throw new WebTrouble('این صفحهٔ APKMirror بستهٔ BUNDLE (APKM) است یا لینک دانلود APK ندارد');
            }
            return [
                'how' => 'apkmirror',
                'title' => self::cleanApkMirrorTitle($variantPage->title() ?? (string)$parsed['app']),
                'about' => self::cleanApkMirrorAbout($variantPage),
                'pictures' => array_values(array_filter([self::apkMirrorIcon($variantPage)])),
                'framed' => false,
                'files' => [$file],
                'page' => null,
                'page_version' => $file['version'],
            ];
        }

        if ($parsed['kind'] === 'release') {
            $releasePage = WebReader::page($address, $robots);
            $sawBundle = false;
            $files = self::resolveApkMirrorReleasePage($releasePage, $parsed['app'] ?? 'app', $robots, $preferArch, $sawBundle);
            if (!$files) {
                throw new WebTrouble($sawBundle
                    ? 'این نسخه در APKMirror فقط به‌صورت بستهٔ BUNDLE (APKM) منتشر شده و فایل APK مستقل ندارد'
                    : 'در این نسخهٔ APKMirror فایل APK مستقلی پیدا نشد');
            }
            $ver = $files[0]['version'] ?? self::apkMirrorVersionFromTitle($releasePage->title() ?? '');
            return [
                'how' => 'apkmirror',
                'title' => self::cleanApkMirrorTitle($releasePage->title() ?? (string)$parsed['app']),
                'about' => self::cleanApkMirrorAbout($releasePage),
                'pictures' => array_values(array_filter([self::apkMirrorIcon($releasePage)])),
                'framed' => false,
                'files' => $files,
                'page' => null,
                'page_version' => $ver,
            ];
        }

        // App page (/apk/{dev}/{app}/) or app RSS feed (/apk/{dev}/{app}/feed/)
        return self::readApkMirrorApp($address, $parsed, $robots, $allowBeta, $maxAgeDays, $preferArch);
    }

    private static function readApkMirrorApp(string $address, array $parsed, bool $robots, bool $allowBeta, int $maxAgeDays, string $preferArch): array
    {
        $canonical = $parsed['canonical'];
        $appSlug = (string)$parsed['app'];
        $title = null;
        $about = null;
        $pictures = [];
        $releases = [];

        $isSameAppRelease = static function (string $url) use ($parsed): bool {
            $ep = self::parseApkMirrorUrl($url);
            return $ep['kind'] === 'release'
                && strcasecmp((string)$ep['dev'], (string)$parsed['dev']) === 0
                && strcasecmp((string)$ep['app'], (string)$parsed['app']) === 0;
        };

        $readFeed = function (string $feedUrl) use (&$releases, &$pictures, $isSameAppRelease, $robots, $allowBeta, $maxAgeDays) {
            $feed = WebReader::page($feedUrl, $robots);
            if (!$feed->isFeed()) return;
            $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
            foreach ($feed->entries() as $entry) {
                if ($entry['url'] === '' || !$isSameAppRelease($entry['url'])) continue;
                if ($cutoff > 0 && $entry['time'] > 0 && $entry['time'] < $cutoff) continue;
                $t = $entry['title'];
                $tClean = self::stripDeveloper($t);
                if (preg_match(self::APKMIRROR_NON_PHONE, $tClean)) continue;
                $isEarly = (bool)preg_match(self::EARLY_RE, $tClean);
                if (!$allowBeta && $isEarly) continue;
                $ver = self::apkMirrorVersionFromTitle($t);
                $releases[$entry['url']] = [
                    'url' => $entry['url'],
                    'title' => $t,
                    'version' => $ver,
                    'plain' => !$isEarly,
                    'time' => $entry['time'],
                ];
                if (!$pictures && $entry['picture'] !== null) $pictures[] = $entry['picture'];
            }
        };

        if ($parsed['kind'] === 'app_feed') {
            $readFeed($address);
        } else {
            try {
                $appPage = WebReader::page($canonical, $robots);
                if ($appPage->isFeed()) {
                    // Server redirected or served feed directly.
                    foreach ($appPage->entries() as $entry) {
                        if ($entry['url'] === '' || !$isSameAppRelease($entry['url'])) continue;
                        $tClean = self::stripDeveloper($entry['title']);
                        if (preg_match(self::APKMIRROR_NON_PHONE, $tClean)) continue;
                        $isEarly = (bool)preg_match(self::EARLY_RE, $tClean);
                        if (!$allowBeta && $isEarly) continue;
                        $releases[$entry['url']] = [
                            'url' => $entry['url'],
                            'title' => $entry['title'],
                            'version' => self::apkMirrorVersionFromTitle($entry['title']),
                            'plain' => !$isEarly,
                            'time' => $entry['time'],
                        ];
                    }
                } else {
                    $title = self::cleanApkMirrorTitle($appPage->title() ?? $appSlug);
                    $about = self::cleanApkMirrorAbout($appPage);
                    $icon = self::apkMirrorIcon($appPage);
                    if ($icon !== null) $pictures[] = $icon;
                    $releases = self::extractApkMirrorReleases($appPage, $parsed, $allowBeta);
                }
            } catch (WebTrouble $e) {
                // Fallback to the app's official RSS feed (/feed/) when HTML is unavailable.
                try {
                    $readFeed(rtrim($canonical, '/') . '/feed/');
                } catch (WebTrouble $feedErr) {
                    throw $e;
                }
            }
            if (!$releases) {
                try {
                    $readFeed(rtrim($canonical, '/') . '/feed/');
                } catch (WebTrouble $e) {
                    // Keep empty; handled below.
                }
            }
        }

        if (!$releases) {
            throw new WebTrouble('در این صفحهٔ APKMirror نسخه‌ای برای دانلود پیدا نشد');
        }

        // Sort releases: stable first (unless allowBeta), then highest semantic version (fixing out-of-order backports!).
        $ordered = array_values($releases);
        usort($ordered, function (array $a, array $b) use ($allowBeta): int {
            if (!$allowBeta && $a['plain'] !== $b['plain']) return $b['plain'] <=> $a['plain'];
            $vc = version_compare($b['version'] ?? '0', $a['version'] ?? '0');
            if ($vc !== 0) return $vc;
            return ($b['time'] ?? 0) <=> ($a['time'] ?? 0);
        });

        // Try up to 3 newest releases to find one with a standalone APK (not BUNDLE-only).
        $sawBundle = false;
        $files = [];
        $pickedVer = null;
        foreach (array_slice($ordered, 0, 3) as $rel) {
            try {
                $relPage = WebReader::page($rel['url'], $robots, 30, $canonical);
            } catch (WebTrouble $e) {
                if (stripos($e->getMessage(), 'Cloudflare') !== false || stripos($e->getMessage(), 'چالش امنیتی') !== false) throw $e;
                continue;
            }
            if ($title === null || $title === '' || $title === $appSlug) {
                $title = self::cleanApkMirrorTitle($relPage->title() ?? $rel['title']);
            }
            if ($about === null) $about = self::cleanApkMirrorAbout($relPage);
            if (!$pictures && ($ic = self::apkMirrorIcon($relPage)) !== null) $pictures[] = $ic;
            $found = self::resolveApkMirrorReleasePage($relPage, $appSlug, $robots, $preferArch, $sawBundle);
            if ($found) {
                $files = $found;
                $pickedVer = $found[0]['version'] ?? $rel['version'];
                break;
            }
        }

        if (!$files) {
            throw new WebTrouble($sawBundle
                ? 'این برنامه در APKMirror فقط به‌صورت بستهٔ BUNDLE (APKM) منتشر شده و فایل APK مستقل ندارد'
                : 'در نسخه‌های اخیر این برنامه در APKMirror فایل APK مستقلی پیدا نشد');
        }

        return [
            'how' => 'apkmirror',
            'title' => ($title !== null && $title !== '') ? $title : ucwords(str_replace('-', ' ', $appSlug)),
            'about' => $about,
            'pictures' => array_slice(array_values(array_unique($pictures)), 0, 6),
            'framed' => false,
            'files' => $files,
            'page' => null,
            'page_version' => $pickedVer,
        ];
    }

    /** Extracts same-app `-release/` links from an APKMirror app page (excluding sidebar widgets). */
    private static function extractApkMirrorReleases(WebPage $page, array $parsedApp, bool $allowBeta): array
    {
        $dom = self::xpath($page->body);
        $releases = [];
        // Prefer main content area (#primary / main) so sidebar Popular/Latest widgets never mix in.
        $nodes = $dom->query("//*[@id='primary']//a[contains(@href,'-release')] | //main//a[contains(@href,'-release')]");
        if (!$nodes || $nodes->length === 0) {
            $nodes = $dom->query("//a[contains(@href,'-release')]");
        }
        foreach ($nodes ?: [] as $a) {
            if (!$a instanceof DOMElement) continue;
            if (self::inSidebar($a)) continue;
            $url = WebReader::join($page->url, $a->getAttribute('href'));
            if ($url === null) continue;
            $ep = self::parseApkMirrorUrl($url);
            if ($ep['kind'] !== 'release'
                || strcasecmp((string)$ep['dev'], (string)$parsedApp['dev']) !== 0
                || strcasecmp((string)$ep['app'], (string)$parsedApp['app']) !== 0
            ) continue;
            $path = (string)parse_url($url, PHP_URL_PATH);
            $relSlug = basename(rtrim($path, '/'));
            $url = rtrim($url, '/') . '/';
            $text = WebPage::line($a->textContent ?: $a->getAttribute('title'));
            if ($text === '' || preg_match('/^(?:download|see more|view)$/i', $text)) continue;
            if (preg_match(self::APKMIRROR_NON_PHONE, $text . ' ' . $relSlug)) continue;
            $isEarly = (bool)preg_match(self::EARLY_RE, $text . ' ' . $relSlug);
            if (!$allowBeta && $isEarly) continue;
            if (!isset($releases[$url])) {
                $releases[$url] = [
                    'url' => $url,
                    'title' => $text,
                    'version' => self::apkMirrorVersionFromTitle($text) ?? AppFinder::version($relSlug),
                    'plain' => !$isEarly,
                    'time' => 0,
                ];
            }
        }
        return $releases;
    }

    /**
     * Parses an APKMirror release page's Variants table, strictly skipping BUNDLE (APKM)
     * and TV/Wear variants, picking the best primary APK (for preferArch + nodpi + low minSDK)
     * plus up to 2 per-ABI builds, and resolving each to its direct download.php URL.
     */
    private static function resolveApkMirrorReleasePage(WebPage $page, string $appSlug, bool $robots, string $preferArch, bool &$sawBundle): array
    {
        $dom = self::xpath($page->body);
        $releaseVer = self::apkMirrorVersionFromTitle($page->title() ?? '') ?? $page->appVersion() ?? AppFinder::version($page->url);
        $variants = [];

        // 1. Parse APKMirror's .variants-table .table-row rows.
        foreach ($dom->query("//*[contains(@class,'variants-table')]//*[contains(@class,'table-row')]") ?: [] as $row) {
            if (!$row instanceof DOMElement) continue;
            $rowText = self::cellText($dom, $row);
            if ($rowText === '' || (stripos($rowText, 'Architecture') !== false && stripos($rowText, 'Minimum Version') !== false)) continue;

            // Check type badge (APK vs BUNDLE).
            $badgeText = '';
            foreach ($dom->query(".//*[contains(@class,'apkm-badge')]", $row) ?: [] as $badge) {
                $badgeText .= ' ' . strtoupper(trim($badge->textContent));
            }
            if (preg_match('/\b(?:BUNDLE|APKM)\b/i', $badgeText) || (!preg_match('/\bAPK\b/i', $badgeText) && preg_match('/\b(?:BUNDLE|APKM)\b/i', $rowText))) {
                $sawBundle = true;
                continue;
            }
            if (preg_match(self::APKMIRROR_NON_PHONE, $rowText)) continue;

            $linkNode = $dom->query(".//a[contains(@href,'-apk-download') or contains(@href,'-apkm-download')]", $row)->item(0);
            if (!$linkNode instanceof DOMElement) continue;
            $variantUrl = WebReader::join($page->url, $linkNode->getAttribute('href'));
            if ($variantUrl === null) continue;
            $varSlug = basename(rtrim((string)parse_url($variantUrl, PHP_URL_PATH), '/'));

            [$rank, $runs] = self::archFromText($rowText . ' ' . $varSlug);
            $dpiPenalty = preg_match('/\b(?:nodpi|universal)\b/i', $rowText)
                ? 0
                : (preg_match('/\b\d{2,3}-\d{3}dpi\b/i', $rowText) || !preg_match('/\b\d{2,3}dpi\b/i', $rowText) ? 1 : 2);
            $minApi = preg_match('/Android\s+(\d+(?:\.\d+)?)\+/i', $rowText, $am) ? (float)$am[1] : 99.0;
            // Strip "Android 8.0+" and DPI numbers so minSDK is never mistaken for the app's own version.
            $rowWithoutOs = preg_replace('/\bAndroid\s+\d+(?:\.\d+)*\+?|\b\d{2,3}(?:-\d{3})?dpi\b/i', ' ', $rowText) ?? $rowText;
            $ver = $releaseVer ?? AppFinder::version($rowWithoutOs);
            $plain = !preg_match(self::EARLY_RE, $rowWithoutOs . ' ' . ($ver ?? ''));
            $variants[$variantUrl] = [
                'url' => $variantUrl,
                'rank' => $rank,
                'runs' => $runs,
                'dpi' => $dpiPenalty,
                'min_api' => $minApi,
                'version' => $ver,
                'plain' => $plain,
            ];
        }

        // 2. Fallback: direct -android-apk-download/ links in main content when table markup differs.
        if (!$variants) {
            foreach ($dom->query("//a[contains(@href,'-apk-download')]") ?: [] as $a) {
                if (!$a instanceof DOMElement || self::inSidebar($a)) continue;
                $variantUrl = WebReader::join($page->url, $a->getAttribute('href'));
                if ($variantUrl === null || isset($variants[$variantUrl])) continue;
                $ctx = $a->parentNode instanceof DOMElement ? self::cellText($dom, $a->parentNode) : WebPage::line($a->textContent);
                $varSlug = basename(rtrim((string)parse_url($variantUrl, PHP_URL_PATH), '/'));
                if (preg_match('/\b(?:BUNDLE|APKM)\b/i', $ctx)) {
                    $sawBundle = true;
                    continue;
                }
                if (preg_match(self::APKMIRROR_NON_PHONE, $ctx . ' ' . $varSlug)) continue;
                [$rank, $runs] = self::archFromText($ctx . ' ' . $varSlug);
                $ctxClean = preg_replace('/\bAndroid\s+\d+(?:\.\d+)*\+?|\b\d{2,3}(?:-\d{3})?dpi\b/i', ' ', $ctx) ?? $ctx;
                $variants[$variantUrl] = [
                    'url' => $variantUrl,
                    'rank' => $rank,
                    'runs' => $runs,
                    'dpi' => preg_match('/\bnodpi\b/i', $ctx) ? 0 : 1,
                    'min_api' => preg_match('/Android\s+(\d+(?:\.\d+)?)\+/i', $ctx, $am) ? (float)$am[1] : 99.0,
                    'version' => $releaseVer ?? AppFinder::version($ctxClean),
                    'plain' => !preg_match(self::EARLY_RE, $ctxClean),
                ];
            }
        }

        // 3. Single-page release with direct downloadButton (no separate variant page).
        if (!$variants) {
            $direct = self::resolveApkMirrorVariantPage($page, $appSlug, $robots);
            return $direct !== null ? [$direct] : [];
        }

        // Sort variants: preferred arch -> nodpi -> lower min Android version.
        $list = array_values($variants);
        $scoreArch = static function (array $v) use ($preferArch): int {
            if ($preferArch !== 'universal' && $v['runs'] === $preferArch) return -1;
            return $v['rank'];
        };
        usort($list, fn ($a, $b) => [$scoreArch($a), $a['dpi'], $a['min_api']] <=> [$scoreArch($b), $b['dpi'], $b['min_api']]);

        // Pick primary variant + at most one arm64-v8a & one armeabi-v7a build (max 3 total).
        $chosen = [$list[0]];
        $wantAbis = array_values(array_diff(['arm64-v8a', 'armeabi-v7a'], array_filter([$list[0]['runs']])));
        foreach ($wantAbis as $abi) {
            foreach ($list as $v) {
                if ($v['runs'] === $abi && $v['url'] !== $list[0]['url']) {
                    $chosen[] = $v;
                    break;
                }
            }
        }

        $files = [];
        foreach ($chosen as $v) {
            try {
                $vPage = WebReader::page($v['url'], $robots, 30, $page->url);
            } catch (WebTrouble $e) {
                continue;
            }
            $resolved = self::resolveApkMirrorVariantPage($vPage, $appSlug, $robots, $v);
            if ($resolved !== null) $files[] = $resolved;
        }
        return $files;
    }

    /** Resolves an APKMirror variant page (...-android-apk-download/) through its /download/ interstitial to download.php. */
    private static function resolveApkMirrorVariantPage(WebPage $page, string $appSlug, bool $robots, ?array $hint = null): ?array
    {
        $dom = self::xpath($page->body);
        $btn = null;
        foreach ($dom->query("//a[contains(@class,'downloadButton')] | //a[contains(@href,'/download/') or contains(@href,'download.php')]") ?: [] as $cand) {
            if (!$cand instanceof DOMElement || self::inSidebar($cand)) continue;
            $rawHref = $cand->getAttribute('href');
            if ($rawHref === '' || preg_match('/apkmirror-installer|play\.google\.com/i', $rawHref)) continue;
            $btn = $cand;
            if (stripos($cand->getAttribute('class'), 'downloadButton') !== false) break;
        }
        if (!$btn instanceof DOMElement) return null;

        $btnText = WebPage::line($btn->textContent);
        if (preg_match('/\b(?:APK\s*Bundle|APKM|Bundle)\b/i', $btnText)) return null;

        $href = WebReader::join($page->url, $btn->getAttribute('href'));
        if ($href === null) return null;

        $from = $page->url;
        $direct = null;
        if (preg_match('#download\.php\?#i', $href)) {
            $direct = $href;
        } else {
            try {
                $dlPage = WebReader::page($href, $robots, 30, $page->url);
            } catch (WebTrouble $e) {
                return null;
            }
            if (!WebPage::isText($dlPage->type)) {
                $direct = $dlPage->url;
            } else {
                $direct = self::extractApkMirrorDownloadPhp($dlPage);
                $from = $dlPage->url;
            }
        }
        if ($direct === null) return null;

        $titleNoDev = self::stripDeveloper($page->title() ?? '');
        $ver = ($hint['version'] ?? null) ?? self::apkMirrorVersionFromTitle($page->title() ?? '') ?? $page->appVersion() ?? AppFinder::version($page->url);
        $varSlug = basename(rtrim((string)parse_url($page->url, PHP_URL_PATH), '/'));
        [$rank, $runs] = $hint !== null ? [$hint['rank'], $hint['runs']] : self::archFromText("$titleNoDev $varSlug");
        $plain = $hint['plain'] ?? ($ver === null || !preg_match(self::EARLY_RE, "$ver $titleNoDev"));
        $name = $appSlug . ($ver !== null ? "-$ver" : '') . ($runs !== null ? "-$runs" : '') . '.apk';
        return self::makeFile($direct, $name, $appSlug, $ver, $rank, $plain, $runs, $from);
    }

    /** Extracts the final signed `download.php?id=...&key=...` link from an APKMirror `/download/` interstitial page. */
    private static function extractApkMirrorDownloadPhp(WebPage $page): ?string
    {
        $dom = self::xpath($page->body);
        foreach ($dom->query("//a[contains(@href,'download.php')]") ?: [] as $a) {
            if (!$a instanceof DOMElement) continue;
            $u = WebReader::join($page->url, $a->getAttribute('href'));
            if ($u !== null) return $u;
        }
        if (($refresh = $page->metaRefresh()) !== null) return $refresh;
        if (preg_match('#https?://[^\s"\'<>]+?/wp-content/themes/APKMirror/download\.php\?[^\s"\'<>]+#i', $page->body, $m)) {
            return WebReader::join($page->url, $m[0]);
        }
        return null;
    }

    /**
     * Reads any APKMirror listing/hub/developer/category/uploads/popular/search page or listing RSS feed,
     * normalizing every app release link to its canonical `/apk/{dev}/{app}/` page so future updates work automatically.
     */
    private static function readApkMirrorList(string $address, string $base, bool $robots, bool $allowBeta, int $maxAgeDays): array
    {
        $page = WebReader::page($address, $robots);
        $offers = [];
        $seen = [];

        $push = function (string $rawUrl, string $rawTitle, ?string $picture = null) use (&$offers, &$seen, $allowBeta) {
            $p = self::parseApkMirrorUrl($rawUrl);
            if (!in_array($p['kind'], ['app', 'release', 'variant'], true) || $p['app'] === null) return;
            $titleNoDev = self::stripDeveloper($rawTitle);
            $tailSlug = basename(rtrim((string)parse_url($rawUrl, PHP_URL_PATH), '/'));
            if (preg_match(self::APKMIRROR_NON_PHONE, "$titleNoDev $tailSlug")) return;
            if (!$allowBeta && preg_match(self::EARLY_RE, $titleNoDev)) return;
            $canonical = $p['canonical'];
            if (isset($seen[$canonical])) return;
            $name = self::cleanApkMirrorTitle($rawTitle);
            if ($name === '') $name = ucwords(str_replace('-', ' ', $p['app']));
            $seen[$canonical] = true;
            $offers[] = [
                'url' => $canonical,
                'name' => mb_substr($name, 0, 80),
                'data' => array_filter([
                    'title' => $rawTitle !== '' ? $rawTitle : $name,
                    'picture' => $picture,
                ]),
            ];
        };

        if ($page->isFeed()) {
            $cutoff = $maxAgeDays > 0 ? time() - $maxAgeDays * 86400 : 0;
            foreach ($page->entries() as $entry) {
                if ($cutoff > 0 && $entry['time'] > 0 && $entry['time'] < $cutoff) continue;
                $push($entry['url'], $entry['title'], $entry['picture']);
                if (count($offers) >= self::MAX_OFFERS) break;
            }
        } else {
            $dom = self::xpath($page->body);
            // Focus on main column appRows first so sidebar widgets (Popular / Latest) do not pollute developer/category/search pages.
            $rows = $dom->query("//*[@id='primary']//*[contains(@class,'appRow')] | //main//*[contains(@class,'appRow')]");
            if (!$rows || $rows->length === 0) {
                $rows = $dom->query("//*[contains(@class,'appRow')]");
            }
            foreach ($rows ?: [] as $row) {
                if (!$row instanceof DOMElement || self::inSidebar($row)) continue;
                $a = $dom->query(".//*[contains(@class,'appRowTitle')]//a[@href] | .//a[contains(@class,'fontBlack')][@href]", $row)->item(0);
                if (!$a instanceof DOMElement) continue;
                $url = WebReader::join($page->url, $a->getAttribute('href'));
                if ($url === null) continue;
                $title = WebPage::line($a->textContent ?: $a->getAttribute('title'));
                $img = $dom->query('.//img[@src or @data-src]', $row)->item(0);
                $pic = null;
                if ($img instanceof DOMElement) {
                    $rawSrc = $img->getAttribute('data-src') ?: $img->getAttribute('src');
                    $rawSrc = preg_replace('/([?&](?:w|h))=32\b/', '$1=128', $rawSrc) ?? $rawSrc;
                    $pic = WebReader::join($page->url, $rawSrc);
                }
                $push($url, $title, $pic);
                if (count($offers) >= self::MAX_OFFERS) break;
            }
            // Fallback for custom/compact APKMirror pages without .appRow classes.
            if (!$offers) {
                foreach ($page->links() as $link) {
                    if ($link['frame']) continue;
                    $push($link['url'], $link['text'], $link['image'] ?? null);
                    if (count($offers) >= self::MAX_OFFERS) break;
                }
            }
        }

        if (!$offers) {
            throw new WebTrouble('در این صفحهٔ APKMirror فهرست برنامه‌ای پیدا نشد');
        }

        return [
            'how' => 'apkmirror_list',
            'title' => $page->title() ?? 'APKMirror',
            'about' => null,
            'pictures' => [],
            'framed' => false,
            'files' => [],
            'offers' => $offers,
            'page' => null,
        ];
    }

    /** Searches APKMirror via `/?post_type=app_release&searchtype=app&s={query}`, normalizing hits to `/apk/{dev}/{app}/`. */
    public static function searchApkMirror(string $root, string $rawQuery): array
    {
        $base = self::configuredBase($root, 'agent.apkmirror_web', 'https://www.apkmirror.com');
        $query = rawurlencode($rawQuery);
        $page = WebReader::page("$base/?post_type=app_release&searchtype=app&s=$query", true, 30, "$base/");
        $dom = self::xpath($page->body);
        $rows = $dom->query("//*[@id='primary']//*[contains(@class,'appRow')] | //main//*[contains(@class,'appRow')]");
        if (!$rows || $rows->length === 0) $rows = $dom->query("//*[contains(@class,'appRow')]");

        $out = [];
        $seen = [];
        foreach ($rows ?: [] as $row) {
            if (!$row instanceof DOMElement || self::inSidebar($row)) continue;
            $a = $dom->query(".//*[contains(@class,'appRowTitle')]//a[@href] | .//a[contains(@class,'fontBlack')][@href]", $row)->item(0);
            if (!$a instanceof DOMElement) continue;
            $url = WebReader::join($page->url, $a->getAttribute('href'));
            if ($url === null) continue;
            $p = self::parseApkMirrorUrl($url);
            if (!in_array($p['kind'], ['app', 'release', 'variant'], true) || isset($seen[$p['canonical']])) continue;
            $title = WebPage::line($a->textContent ?: $a->getAttribute('title'));
            if (preg_match(self::APKMIRROR_NON_PHONE, self::stripDeveloper($title))) continue;
            $seen[$p['canonical']] = true;
            $out[] = [$p['canonical'], self::cleanApkMirrorTitle($title) ?: (string)$p['app']];
            if (count($out) >= 15) break;
        }
        return $out;
    }

    private static function stripDeveloper(string $title): string
    {
        $t = WebPage::line($title);
        $t = preg_replace('/\s*[-|–—]\s*APKMirror.*$/iu', '', $t) ?? $t;
        return preg_replace('/\s+by\s+.+$/i', '', $t) ?? $t;
    }

    public static function cleanApkMirrorTitle(string $title): string
    {
        $t = WebPage::line($title);
        $t = preg_replace('/\s*[-|–—]\s*APKMirror.*$/iu', '', $t) ?? $t;
        $t = preg_replace('/^Download\s+/i', '', $t) ?? $t;
        $t = preg_replace('/\s+by\s+.+$/i', '', $t) ?? $t;
        $t = preg_replace('/\s+APKs?\s+(?:Download\s*)?(?:for\s+Android)?\s*$/i', '', $t) ?? $t;
        $t = preg_replace('/\([^)]*\)|\[[^\]]*\]/', ' ', $t) ?? $t;
        $t = preg_replace('/\s+v?\d+(?:\.\d+)+(?:[-._a-z0-9]*)?.*$/i', '', $t) ?? $t;
        $t = preg_replace('/\s+APK\s*$/i', '', $t) ?? $t;
        return trim(preg_replace('/\s+/', ' ', $t) ?? '', " \t\n\r\0\x0B-|–—:");
    }

    public static function apkMirrorVersionFromTitle(string $title): ?string
    {
        $t = preg_replace('/\s+by\s+.+$/i', '', WebPage::line($title)) ?? $title;
        $t = preg_replace('/\([^)]*\)|\[[^\]]*\]/', ' ', $t) ?? $t;
        $t = preg_replace('/\bAndroid\s+\d+(?:\.\d+)*\+?/i', ' ', $t) ?? $t;
        if (preg_match('/(?:^|\s)v?(\d+(?:\.\d+)+(?:[-._](?:beta|alpha|rc|prod)\d*(?:\.\d+)?)?)(?=\s|$)/i', $t, $m)) {
            return AppFinder::cleanVersion($m[1]);
        }
        return AppFinder::version($t);
    }

    private static function apkMirrorIcon(WebPage $page): ?string
    {
        $og = $page->meta('og:image:secure_url', 'og:image', 'twitter:image');
        if ($og !== null && !preg_match('/apkmirror[-_]?logo|default[-_]?og/i', $og)) {
            $u = WebReader::join($page->url, $og);
            if ($u !== null) return $u;
        }
        return $page->pictures($page->title() ?? '', true)[0] ?? null;
    }

    private static function cleanApkMirrorAbout(WebPage $page): ?string
    {
        $desc = $page->describes();
        if ($desc !== null && preg_match('/Free and safe Android APK downloads/i', $desc)) $desc = null;
        return AgentBrain::enabled()
            ? AgentBrain::cleanAppAbout($desc, null, $page->paragraphs(), self::cleanApkMirrorTitle($page->title() ?? ''))
            : $desc;
    }

    // ── Shared helpers ─────────────────────────────────────────────────────

    private static function isPackageName(string $value): bool
    {
        return $value !== ''
            && strlen($value) <= 180
            && !preg_match(self::ASSET_EXT, $value)
            && (bool)preg_match(self::PACKAGE_RE, $value);
    }

    private static function packageKey(string $package): string
    {
        return AppFinder::key(str_replace('.', ' ', $package)) ?: strtolower($package);
    }

    /** @return array{0: int, 1: ?string} [rank, runs] */
    private static function archFromText(string $text): array
    {
        $hasUni = (bool)preg_match('/(?<![a-z0-9])(?:universal|noarch|all|unlimited)(?![a-z0-9])/i', $text);
        $has64 = (bool)preg_match('/(?<![a-z0-9])(?:arm64(?:-?v8a)?|aarch64|arm-?v8a?)(?![a-z0-9])/i', $text);
        $has32 = (bool)preg_match('/(?<![a-z0-9])(?:armeabi(?:-?v7a)?|arm-?v7a?)(?![a-z0-9])/i', $text);
        $hasX86 = (bool)preg_match('/(?<![a-z0-9])(?:x86[_-]64|x86|amd64|i[36]86)(?![a-z0-9])/i', $text);
        if ($hasUni || ($has64 && $has32)) return [0, null];
        if ($hasX86 && !$has64 && !$has32) return [5, null];
        if ($has64) return [2, 'arm64-v8a'];
        if ($has32) return [3, 'armeabi-v7a'];
        return [1, null];
    }

    private static function makeFile(string $url, string $name, string $keySeed, ?string $version, int $rank, bool $plain, ?string $runs, ?string $from): array
    {
        return [
            'url' => $url,
            'name' => $name,
            'platform' => 'android',
            'key' => self::packageKey($keySeed),
            'version' => $version,
            'rank' => $rank,
            'plain' => $plain,
            'runs' => $runs,
            'from' => $from,
            'frame' => false,
        ];
    }

    private static function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . ($html === '' ? '<html></html>' : $html), LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        return new \DOMXPath($dom);
    }

    /** Joins descendant text nodes with spaces so adjacent cells (<div>a</div><div>b</div>) never fuse into one token. */
    private static function cellText(\DOMXPath $dom, DOMElement $node): string
    {
        $parts = [];
        foreach ($dom->query('.//text()', $node) ?: [] as $textNode) {
            $t = trim($textNode->nodeValue);
            if ($t !== '') $parts[] = $t;
        }
        return WebPage::line(implode(' ', $parts));
    }

    private static function inSidebar(DOMElement $node): bool
    {
        for ($cur = $node; $cur instanceof DOMElement; $cur = $cur->parentNode) {
            $tag = strtolower($cur->tagName);
            if (in_array($tag, ['aside', 'header', 'nav', 'footer'], true)) return true;
            $cls = strtolower($cur->getAttribute('class') . ' ' . $cur->getAttribute('id'));
            if (preg_match('/(?:sidebar|widget_apkmirror_popular|widget-area|secondary|site-footer|site-header|navbar|nav-menu)/', $cls)) return true;
        }
        return false;
    }
}
