<?php

namespace App\Services\Agent;

use App\Services\MusicFiles;
use App\Services\StoreCatalog;
use App\Services\StoreFiles;
use Illuminate\Support\Facades\DB;

/**
 * Apps for the store, from the pages, sites and GitHub projects an admin
 * names. One item is one app on one platform: its installer is fetched and
 * opened to see what it really is, and it waits for an admin's word. An app
 * that got into the store is looked for again whenever its source is, and a
 * newer version takes its place there.
 *
 * What shows that an update comes from the same people is the certificate an
 * Android app is signed with; such an update needs nobody's word. The
 * signature of a Windows program can only be checked by Windows, so those
 * wait, unless the source publishes by itself.
 */
final class AppAgent
{
    /** Larger installers are games, or no installers. */
    private const MOST = 400 * 1048576;

    /** Days a wanted name is looked for. */
    private const PATIENCE = 7;

    /** Apps of a list that are fetched at the first look when the source publishes by itself and has no daily share. */
    private const AT_ONCE = 20;

    /** Seconds an app stays on offer after the list it was in has dropped it. */
    private const OFFERED_FOR = 30 * 86400;

    private const TITLES = ['android' => 'اندروید', 'windows' => 'ویندوز'];

    /** What an admin said about an item stays with the apps its page turns out to have. */
    private const SAID = ['wanted' => 1, 'typed' => 1, 'chosen' => 1, 'manual' => 1];

    // ── Looking at a source ────────────────────────────────────────────────

    /** @return array{0: int, 1: array} how many apps are new, and the state to remember */
    public static function look(object $source, array $state): array
    {
        // Is there a newer version of what the store has from here, or of what still waits?
        DB::table('v2_agent_item')->where('source_id', $source->id)->whereIn('state', [Agent::ADDED, Agent::WAITS])->update(['next_at' => time(), 'tries' => 0]);
        $new = $source->wanted === null ? 0 : self::noteWanted($source);
        if ($source->address === null) return [$new, $state];
        $options = Agent::options(Agent::APPS, Agent::unpack($source->options));
        $found = AppFinder::look($source->address, $options['platforms'], $state, true, !empty($options['allow_beta']), (int)($options['max_age_days'] ?? 0), (string)($options['prefer_arch'] ?? 'universal'), !empty($options['allow_mod']));
        $state = $found['state'] + $state;
        $apps = $found['apps'];
        if ($found['offers']) {
            $apps = array_values(array_filter($apps, fn ($app) => AgentBrain::allowedByKeywords($app['name'] . ' ' . ($app['data']['title'] ?? ''), $options)));
            if (AgentBrain::enabled()) {
                $host = WebReader::site($source->address);
                $minScore = AgentBrain::minScore($options);
                foreach ($apps as $rank => $app) {
                    $apps[$rank]['data']['brain'] = AgentBrain::scoreOffer($app, (int)$source->id, $host, $rank, $minScore);
                }
                if ($source->auto) {
                    usort($apps, fn ($a, $b) => ($b['data']['brain']['score'] ?? 0) <=> ($a['data']['brain']['score'] ?? 0));
                }
            }
        }
        // The whole of a list goes to the admin, to choose from, and is fetched only by a source that publishes by itself.
        $take = $found['offers'] ? ($source->auto ? ($source->per_day ?: self::AT_ONCE) : 0) : count($apps);
        $new += Agent::note($source, array_slice($apps, 0, $take));
        $new += Agent::note($source, array_slice($apps, $take), Agent::OFFERED);
        if ($found['offers']) {
            // What the list no longer has, and nobody chose for a month, is no offer any more.
            $marks = array_map(fn ($app) => Agent::mark($app['url'], $app['part'] ?? ''), $apps);
            DB::table('v2_agent_item')->where('source_id', $source->id)->where('state', Agent::OFFERED)->where('created_at', '<', time() - self::OFFERED_FOR)
                ->whereNotIn('mark', $marks)->update(['state' => Agent::OLD, 'updated_at' => time()]);
        }
        return [$new, $state];
    }

    private static function platforms(object $source): array
    {
        return Agent::options(Agent::APPS, Agent::unpack($source->options))['platforms'];
    }

    private static function noteWanted(object $source): int
    {
        $found = [];
        foreach (explode("\n", $source->wanted) as $line) {
            $line = WebPage::line($line);
            if ($line === '') continue;
            // An address, with or without the app's name beside it.
            if (preg_match('#https?://\S+#i', $line, $m)) {
                $name = trim(str_replace($m[0], '', $line), " \t|-:");
                $found[] = ['url' => WebReader::encoded($m[0]), 'name' => $name === '' ? WebReader::site($m[0]) : $name, 'data' => ['typed' => true] + ($name === '' ? [] : ['wanted' => $name])];
            } else {
                $found[] = ['name' => $line, 'data' => ['wanted' => $line]];
            }
        }
        return Agent::note($source, $found);
    }

    // ── One app ────────────────────────────────────────────────────────────

    public static function take(object $item, object $source): void
    {
        $data = Agent::unpack($item->data);
        if ($item->app_id !== null && !self::entry(StoreCatalog::load(), $item->app_id)) {
            if ($item->state !== Agent::FRESH) {
                self::drop($data['next'] ?? null);
                unset($data['next'], $data['app']);
                Agent::change($item, ['state' => Agent::REFUSED, 'app_id' => null, 'data' => $data, 'note' => 'از فروشگاه حذف شده است و دیگر دنبال نمی‌شود']);
                return;
            }
            // Asked for once more: from the beginning.
            unset($data['app']);
            Agent::change($item, ['app_id' => null]);
        }
        if (isset($data['platform'])) {
            self::fetch($item, $source, $data);
            return;
        }
        $options = Agent::options(Agent::APPS, Agent::unpack($source->options));
        $allowBeta = !empty($options['allow_beta']);
        $preferArch = (string)($options['prefer_arch'] ?? 'universal');
        $allowMod = !empty($options['allow_mod']);
        $fallbackSearch = !empty($options['fallback_search']);
        $apps = null;
        if ($item->url === null) {
            [$url, $apps] = self::search((string)$data['wanted'], $options['platforms'], $allowBeta, $preferArch, $allowMod);
            if ($url === null) {
                $given = $item->tries >= self::PATIENCE;
                Agent::change($item, ['state' => $given ? Agent::FAILED : Agent::MISSING, 'next_at' => time() + 86400,
                    'note' => Agent::searchable(Agent::APPS) ? 'در سایت‌های معرفی‌شده پیدا نشد' . ($given ? '' : '؛ هر روز دوباره جست‌وجو می‌شود') : 'برای پیدا کردن برنامه با نام، یک سایت هم معرفی کنید']);
                return;
            }
        }
        if ($apps === null) {
            $hint = self::fallbackQuery($item, $data);
            $trouble = null;
            try {
                $apps = AppFinder::at($item->url, $options['platforms'], empty($data['typed']), $allowBeta, $preferArch, $allowMod, $hint !== '' ? $hint : null);
            } catch (WebTrouble $e) {
                $trouble = $e;
                $apps = null;
            }
            if (!$apps && $fallbackSearch && $hint !== '' && self::hasOtherSearchable((string)$item->url)) {
                [$altUrl, $altApps] = self::search($hint, $options['platforms'], $allowBeta, $preferArch, $allowMod, (string)$item->url);
                if ($altUrl !== null && $altApps) {
                    $apps = $altApps;
                    // The replacement URL was discovered automatically, not supplied by the admin.
                    unset($data['typed']);
                    $data['wanted'] = $hint;
                }
            }
            if (!$apps && $trouble && $trouble->passing) throw $trouble;
            if (!$apps && !empty($data['typed'])) {
                try {
                    $looked = AppFinder::look($item->url, $options['platforms'], [], false, $allowBeta, 0, $preferArch, $allowMod);
                    if (!empty($looked['offers']) && ($looked['state']['mode'] ?? '') !== 'files') {
                        throw new WebTrouble('این نشانی صفحهٔ فهرست برنامه‌هاست؛ آن را در فیلد «نشانی سایت» منبع قرار دهید تا فهرست برنامه‌ها برای انتخاب نمایش داده شود');
                    }
                } catch (WebTrouble $e) {
                    if (strpos($e->getMessage(), 'فیلد «نشانی سایت»') !== false) throw $e;
                }
            }
            if (!$apps) {
                if ($trouble) throw $trouble;
                throw new WebTrouble('در این صفحه چند برنامه هست؛ نشانی صفحهٔ همان برنامه را بدهید');
            }
        }
        // From here on each platform's app goes its own way.
        $said = array_intersect_key($data, self::SAID);
        if (!empty($data['publish_now'])) $said['publish_now'] = true;
        Agent::note($source, array_map(fn ($app) => ['data' => $said + $app['data']] + $app, $apps));
        if ($item->asked) {
            $marks = array_map(fn ($app) => Agent::mark($app['url'], $app['part']), $apps);
            Agent::again(DB::table('v2_agent_item')->where('source_id', $source->id)->whereIn('mark', $marks)->pluck('id')->all(), !empty($data['publish_now']));
        }
        Agent::change($item, ['state' => Agent::OPENED, 'done_at' => time(), 'note' => null]);
    }

    /** Extracts a clean app name for disambiguation or cross-source fallback search from item metadata or URL slug. */
    private static function fallbackQuery(object $item, array $data): string
    {
        if (!empty($data['wanted'])) return trim((string)$data['wanted']);
        $site = $item->url ? WebReader::site((string)$item->url) : '';
        $name = trim((string)$item->name);
        if ($name !== '' && $name !== $site && !preg_match('#^https?://#i', $name)) {
            $clean = AppFinder::named($name);
            if ($clean !== '') return $clean;
        }
        if (!empty($data['title'])) {
            $clean = AppFinder::named((string)$data['title']);
            if ($clean !== '') return $clean;
        }
        if ($item->url) {
            $path = trim(rawurldecode((string)parse_url((string)$item->url, PHP_URL_PATH)), '/');
            $seg = basename($path);
            if ($seg !== '' && !ctype_digit($seg)) {
                $words = array_values(array_diff(SongNames::words(strtr($seg, '-_.', '   '), false), ['app', 'apps', 'android', 'windows', 'download', 'apk', 'exe', 'msi', 'free', 'latest', 'mod', 'full', 'for', 'دانلود', 'برنامه', 'اندروید']));
                if ($words) return implode(' ', array_slice($words, 0, 4));
            }
        }
        return '';
    }

    /** Whether at least one enabled searchable app source exists on a different site than [url]. */
    private static function hasOtherSearchable(string $url): bool
    {
        $site = WebReader::site($url);
        foreach (Agent::searchable(Agent::APPS) as $src) {
            if (WebReader::site($src->address) !== $site) return true;
        }
        return false;
    }

    /** @return array{0: ?string, 1: ?array} the page of the [wanted] app and what can be installed from it */
    private static function search(string $wanted, array $platforms, bool $allowBeta = false, string $preferArch = 'universal', bool $allowMod = false, ?string $excludeSite = null): array
    {
        $retry = null;
        $modified = null;
        $outcomes = [];
        foreach (Agent::search(Agent::APPS, $wanted, $excludeSite, $retry) as $page) {
            try {
                $apps = AppFinder::at($page['url'], $platforms, true, $allowBeta, $preferArch, $allowMod, $wanted);
            } catch (WebTrouble $e) {
                if ($e->passing) $retry = $e;
                else $outcomes[$page['source_id']] = false;
                continue;
            }
            if (!$apps) {
                $outcomes[$page['source_id']] = false;
                continue;
            }
            if (!array_filter($apps, fn ($app) => empty($app['data']['mod']))) {
                $modified = $modified ?? [$page['url'], $apps];
                continue;
            }
            $outcomes[$page['source_id']] = true;
            AgentBrain::recordResults(Agent::APPS, $outcomes);
            return [$page['url'], $apps];
        }
        AgentBrain::recordResults(Agent::APPS, $outcomes);
        if ($modified) return $modified;
        if ($retry) throw $retry;
        return [null, null];
    }

    /** Gets the newest installer of the app (or verifies its external link in link_only mode) and decides what becomes of it. */
    private static function fetch(object $item, object $source, array $data): void
    {
        $options = Agent::options(Agent::APPS, Agent::unpack($source->options));
        $linkOnly = !empty($options['link_only']);
        $maxBytes = max(5, (int)$options['max_mb']) * 1048576;
        if ($item->state === Agent::FRESH) {
            // Left over from a run that did not get to its end.
            self::drop($data['next'] ?? null);
            unset($data['next']);
        }
        $now = $data['app'] ?? null;
        $known = $data['next'] ?? $now;
        $file = AppFinder::newest($item->url, $data['platform'], $data['key'], empty($data['typed']), !empty($options['allow_beta']), (string)($options['prefer_arch'] ?? 'universal'), !empty($options['allow_mod']));
        $about = WebReader::about($file['url'], false, $file['from']);
        $remoteUrl = $about['url'] ?: $file['url'];
        if ($linkOnly && stripos($remoteUrl, 'http://') === 0) {
            $httpsUrl = 'https://' . substr($remoteUrl, 7);
            try {
                $check = WebReader::about($httpsUrl, false, $file['from']);
                if (!WebPage::isText($check['type'])) {
                    $about = $check;
                    $remoteUrl = $check['url'] ?: $httpsUrl;
                }
            } catch (WebTrouble $e) {
                // Keep original http:// URL.
            }
        }
        self::checkInstaller($file, $about, $options);
        $seenParts = [strtok($remoteUrl, '?'), $about['size'], $about['mark']];
        if (ApkSources::isEphemeralDownload($remoteUrl)) $seenParts[] = (string)($file['version'] ?? '');
        $seen = $about['size'] === null && $about['mark'] === '' ? null : sha1(implode('|', $seenParts));
        $data = ['key' => $file['key'], 'title' => $file['title'], 'about' => $file['about'], 'from' => $file['from'] ?? $item->url] + $data;
        if ($known && $seen !== null && $seen === ($data['seen'] ?? null)) {
            self::rest($item, $data);
            return;
        }
        if ($about['size'] > $maxBytes && !$linkOnly) throw new WebTrouble('حجم این فایل بیش از حد مجاز است (' . WebReader::mega($about['size']) . ')');

        $room = MusicFiles::room();
        $canInspectLocal = !$linkOnly || (($about['size'] === null || $about['size'] <= $maxBytes) && ($room === null || $room >= ($about['size'] ?? 104857600) + 20 * 1048576));
        if (!$linkOnly && $room !== null && $room < 2 * ($about['size'] ?? 104857600)) {
            throw new WebTrouble('فضای خالی سرور کافی نیست', true);
        }

        if ($linkOnly && !$canInspectLocal) {
            $app = self::remoteOnlyApp($data['platform'], $file, $about, $remoteUrl);
            $data['seen'] = $seen;
            if ($known && ($app['hash'] === $known['hash'] || in_array($app['hash'], $data['refused'] ?? [], true) || !self::newer($app, $known))) {
                self::rest($item, $data);
                return;
            }
            self::settle($item, $source, $data, $app, null, null, $file, $options, $maxBytes, $remoteUrl);
            return;
        }

        $path = MusicFiles::ready(MusicFiles::incoming()) . '/agent-app-' . $item->id;
        try {
            // What arrived of a file that breaks off stays, and the next try goes on from there.
            // Always fetch via $file['url'] so cookie/refresh download gates still run.
            // In link_only mode this temporary file is inspected for version/signer/icon and deleted right away (0 bytes kept on disk).
            $download = WebReader::file($file['url'], $path, $maxBytes, false, $file['from']);
            self::checkInstaller($file, $download, $options);
            [$app, $picture] = self::opened($path, $data['platform'], $file);
            $data['seen'] = $seen;
            if ($known && ($app['hash'] === $known['hash'] || in_array($app['hash'], $data['refused'] ?? [], true) || !self::newer($app, $known))) {
                self::rest($item, $data);
                return;
            }
            self::settle($item, $source, $data, $app, $picture, $linkOnly ? null : $path, $file, $options, $maxBytes, $linkOnly ? $remoteUrl : null);
        } finally {
            @unlink($path);
        }
    }

    private static function checkInstaller(array &$file, array $response, array $options): void
    {
        if (AppFinder::markedInstaller($response['url'], $response['name'])) $file['mod'] = true;
        if (!empty($file['mod']) && empty($options['allow_mod'])) {
            throw new WebTrouble('نسخهٔ مود/پچ‌شده طبق تنظیم منبع رد شد');
        }
    }

    /** Header-only app descriptor used in link_only mode when the server has no spare temp disk room. */
    private static function remoteOnlyApp(string $platform, array $file, array $about, string $remoteUrl): array
    {
        $ext = strtolower(pathinfo($about['name'] ?: $file['name'], PATHINFO_EXTENSION));
        $type = $platform === 'android' ? 'apk' : ($ext === 'msi' ? 'msi' : 'exe');
        $version = AppFinder::cleanVersion($file['version'] ?? null)
            ?? AppFinder::cleanVersion($file['page_version'] ?? null)
            ?? AppFinder::version($about['name'] ?: $file['name'])
            ?? AppFinder::version((string)($file['title'] ?? ''));
        return [
            'type' => $type,
            'id' => null,
            'name' => $file['title'] !== null ? AppFinder::named($file['title']) : AppFinder::spoken($about['name'] ?: $file['name']),
            'version' => $version,
            'build' => 0,
            'signer' => null,
            'needs' => 0,
            'runs' => $file['runs'] ? [$file['runs']] : [],
            'size' => (int)($about['size'] ?? 0),
            'hash' => hash('sha256', 'remote:' . $remoteUrl . '|' . ($about['size'] ?? 0) . '|' . ($about['mark'] ?? '')),
            'remote_only' => true,
        ];
    }

    /** Nothing new: the item is as it was, until its source is looked at again. */
    private static function rest(object $item, array $data): void
    {
        Agent::change($item, ['data' => $data, 'next_at' => 0, 'tries' => 0] + ($item->state === Agent::ADDED ? ['note' => null] : []));
    }

    /** What the installer at [path] is, from the file itself, and its picture. */
    private static function opened(string $path, string $platform, array $file): array
    {
        $package = AppPackage::read($path);
        if (!$package || ($package['type'] === 'apk') !== ($platform === 'android')) throw new WebTrouble('فایلی که از این نشانی آمد نصب‌کنندهٔ این سیستم‌عامل نیست');
        if ($platform === 'android' && $package['signer'] === null) throw new WebTrouble('این فایل امضا ندارد و روی هیچ گوشی نصب نمی‌شود');
        $version = AppFinder::cleanVersion($package['version'] ?? null)
            ?? AppFinder::cleanVersion($file['version'] ?? null)
            ?? AppFinder::cleanVersion($file['page_version'] ?? null)
            ?? AppFinder::version((string)($file['title'] ?? ''))
            ?? ($package['build'] > 0 ? (string)$package['build'] : null);
        return [[
            'type' => $package['type'],
            'id' => $package['id'],
            'name' => $package['name'] ?? ($file['title'] !== null ? AppFinder::named($file['title']) : AppFinder::spoken($file['name'])),
            'version' => $version,
            'build' => $package['build'],
            'signer' => $package['signer'],
            'needs' => $package['needs'],
            'runs' => $package['runs'],
            'size' => (int)filesize($path),
            'hash' => hash_file('sha256', $path),
        ], $package['icon']];
    }

    /** Whether [app] is a later version than [known]. What does not say so is taken for one: its file is another. */
    private static function newer(array $app, array $known): bool
    {
        if ($app['version'] !== null && $known['version'] !== null) {
            $order = version_compare(self::number($app['version']), self::number($known['version']));
            if ($order !== 0) return $order > 0;
            return $app['build'] > $known['build'];
        }
        return $app['build'] === $known['build'] || $app['build'] > $known['build'];
    }

    /** "11.2.0 (5432)" and "v11.2" down to what can be compared. */
    private static function number(string $version): string
    {
        return preg_match('/\d+(?:\.\d+)*/', $version, $m) ? preg_replace('/(?:\.0)+$/', '', $m[0]) : $version;
    }

    private static function settle(object $item, object $source, array $data, array $app, ?string $picture, ?string $path, array $file, array $options, int $maxBytes, ?string $remoteUrl = null): void
    {
        $linkOnly = $remoteUrl !== null;
        $now = $data['app'] ?? null;
        if ($now === null && empty($data['wanted']) && empty($data['chosen']) && empty($data['typed']) && empty($item->asked) && empty($data['anyway']) && empty($data['manual'])) {
            $filterText = trim($app['name'] . ' ' . ($data['title'] ?? '') . ' ' . ($data['about'] ?? ''));
            if (!AgentBrain::allowedByKeywords($filterText, $options)) {
                Agent::change($item, ['state' => Agent::OLD, 'name' => $app['name'], 'done_at' => time(), 'note' => 'با فیلتر کلمات منبع مطابقت نداشت']);
                return;
            }
        }
        if (!empty($options['require_signed']) && $app['signer'] === null) {
            throw new WebTrouble('این فایل امضای دیجیتال ندارد و طبق تنظیم منبع رد شد');
        }
        $doubt = null;
        $back = false;
        if ($now) {
            if (!self::sameId($now, $app)) $doubt = 'فایل تازهٔ این صفحه برنامهٔ دیگری است' . ($app['id'] === null ? '' : ": {$app['id']}");
            elseif ($now['signer'] !== null && $app['signer'] === null) $doubt = 'نسخهٔ قبلی امضا داشت اما امضای نسخهٔ تازه قابل بررسی نیست';
            elseif ($now['signer'] !== null && $app['signer'] !== $now['signer']) $doubt = 'امضای این نسخه با نسخهٔ قبلی فرق دارد؛ شاید دست‌کاری شده باشد';
        } else {
            [$twin, $entry, $there] = empty($data['anyway']) ? self::twins($item, $data['platform'], $app) : [null, null, null];
            if ($twin) {
                Agent::change($item, ['state' => Agent::SAME, 'done_at' => time(), 'name' => $app['name'], 'data' => $data, 'note' => "این برنامه از منبع دیگری هم می‌آید: $twin->name"]);
                return;
            }
            $data['takes'] = $entry ? $data['platform'] . '/' . $entry['id'] : null;
            // The very file the store has, whose source was taken away and is here again: nothing changes for anybody.
            $back = $there && $there['hash'] === $app['hash'];
            if ($entry && !$back) {
                $doubt = "«{$entry['name']}» در فروشگاه هست؛ با تأیید شما لینک و نسخهٔ آن عوض می‌شود";
                if ($there && $there['signer'] !== null && $app['signer'] !== null && $app['signer'] !== $there['signer']) $doubt .= '. امضای این نسخه با نسخهٔ قبلی فرق دارد؛ شاید دست‌کاری شده باشد';
            } elseif (!$back && $data['platform'] === 'windows' && $app['signer'] === null && !$source->auto && empty($app['remote_only'])) $doubt = 'این برنامه امضای دیجیتال ندارد';
        }
        if (!empty($file['mod']) && $doubt === null) {
            $doubt = 'این فایل نسخهٔ مود/پچ‌شده است؛ پیش از انتشار بررسی کنید';
        }
        if ($linkOnly && ApkSources::isEphemeralDownload($remoteUrl) && $doubt === null) {
            $doubt = 'لینک مستقیم APKMirror موقتی است و پس از چند دقیقه منقضی می‌شود؛ برای این سایت حالت ذخیره روی سرور را انتخاب کنید';
        }
        if ($linkOnly && StoreCatalog::https($remoteUrl) === null && $doubt === null) {
            $doubt = 'لینک مستقیم این برنامه http است؛ اپلیکیشن برای نمایش آن به لینک https نیاز دارد';
        }

        self::drop($data['next'] ?? null);
        $host = WebReader::site((string)($data['from'] ?? $item->url));
        if ($linkOnly) {
            $app['file'] = null;
            $app['remote'] = $remoteUrl;
            $app['icon'] = self::picture($picture, $file, $app['name'], $host) ?? StoreCatalog::https($file['pictures'][0] ?? null);
            $app['builds'] = $data['platform'] === 'android' && !empty($options['keep_builds']) ? self::remoteBuilds($app, $file) : [];
        } else {
            $app['file'] = StoreFiles::keep($path, $app['hash'], self::fileName($app, $data));
            $app['icon'] = self::picture($picture, $file, $app['name'], $host);
            $app['builds'] = $data['platform'] === 'android' && !empty($options['keep_builds']) ? self::builds($item, $app, $data, $file, $maxBytes) : [];
        }
        $data['next'] = $app;
        $minScore = AgentBrain::minScore($options);
        $brain = AgentBrain::enabled() ? AgentBrain::scoreApp([
            'name' => $app['name'],
            'platform' => $data['platform'],
            'package' => $app['id'],
            'version' => $app['version'],
            'signer' => $app['signer'],
            'size' => $app['size'],
            'has_icon' => $app['icon'] !== null,
            'about' => $data['about'] ?? null,
            'builds' => count($app['builds']),
            'source_id' => (int)$source->id,
            'host' => $host,
            'doubt' => $doubt,
            'official_host' => in_array($host, ['github.com', 'gitlab.com', 'codeberg.org', 'f-droid.org', 'sourceforge.net', 'apkpure.com', 'apkpure.net', 'apkmirror.com'], true),
            'link_only' => $linkOnly,
            'remote_only' => !empty($app['remote_only']),
            'min_score' => $minScore,
        ]) : null;
        if ($brain !== null) $data['brain'] = $brain;
        $publishNow = !empty($data['publish_now']);
        if ($now === null && !$back && !$publishNow && empty($data['chosen']) && $source->auto && $doubt === null && $brain !== null && $brain['score'] < $minScore) {
            $doubt = "امتیاز هوش مصنوعی ({$brain['score']}٪) کمتر از حد مجاز ({$minScore}٪) است";
        }
        Agent::change($item, ['state' => Agent::WAITS, 'name' => $app['name'], 'note' => $doubt, 'data' => $data, 'done_at' => time(), 'next_at' => 0, 'tries' => 0]);
        if ($doubt !== null || !($back || $source->auto || $publishNow || ($now ? $data['platform'] === 'android' : !empty($data['chosen'])))) return;
        self::publish($item, null);
        Agent::change($item, ['state' => Agent::ADDED]);
    }

    /** Android knows an app by its package. Windows programs only have a name, and some put the version in it. */
    private static function sameId(array $a, array $b): bool
    {
        if ($a['id'] === null || $b['id'] === null) return $a['type'] !== 'apk';
        $plain = fn (array $app) => $app['type'] === 'apk' ? $app['id'] : SongNames::key(preg_replace('/\d+(?:\.\d+)*/', '', $app['id']));
        return $plain($a) === $plain($b);
    }

    /** Whether both say which app they are, and it is one app. */
    private static function isOne(?array $a, array $b): bool
    {
        return $a && (($a['hash'] ?? null) === $b['hash'] || $a['id'] !== null && $b['id'] !== null && self::sameId($a, $b));
    }

    /**
     * The item that brings the same app from elsewhere, or else the store's
     * entry for it that no item keeps up to date: one an admin made by hand,
     * or one whose source is gone. Of the latter also what its file is.
     *
     * @return array{0: ?object, 1: ?array, 2: ?array}
     */
    private static function twins(object $item, string $platform, array $app): array
    {
        $taken = [];
        foreach (DB::table('v2_agent_item')->where('kind', Agent::APPS)->whereIn('state', [Agent::ADDED, Agent::WAITS])->where('id', '<>', $item->id)->orderBy('id')->get() as $other) {
            $data = Agent::unpack($other->data);
            if (($data['platform'] ?? null) !== $platform) continue;
            if (self::isOne($data['next'] ?? $data['app'] ?? null, $app)) return [$other, null, null];
            if ($other->app_id !== null) $taken[$other->app_id] = true;
        }
        $free = [];
        foreach (StoreCatalog::apps(StoreCatalog::load()) as [$category, $entry]) {
            if ($category === $platform && isset($entry['id'], $entry['name']) && !isset($taken["$category/{$entry['id']}"])) $free[] = $entry;
        }
        // The file tells which app it is, whatever an admin calls it.
        foreach ($free as $entry) {
            $file = StoreFiles::named($entry['downloadUrl'] ?? null);
            $path = StoreFiles::root() . "/$file";
            $there = $file === null ? null : AppPackage::read($path);
            if ($there && self::isOne($there += ['hash' => hash_file('sha256', $path)], $app)) return [null, $entry, $there];
        }
        foreach ($free as $entry) if (SongNames::key((string)$entry['name']) === SongNames::key($app['name'])) return [null, $entry, null];
        return [null, null, null];
    }

    /** The app's name in the letters of file names and ids, from wherever it has one. */
    private static function plainName(array $app, array $data): string
    {
        $latin = fn (?string $text) => trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$text)), '-');
        return substr($latin(preg_replace('/\d+(?:\.\d+)+/', '', $app['name'])) ?: ($latin($data['key']) ?: ($latin(substr((string)strrchr('.' . $app['id'], '.'), 1)) ?: 'app')), 0, 40);
    }

    private static function fileName(array $app, array $data, string $build = ''): string
    {
        $version = preg_replace('/[^A-Za-z0-9.]+/', '-', (string)$app['version']);
        return self::plainName($app, $data) . ($version === '' ? '' : '-' . substr($version, 0, 24)) . ($build === '' ? '' : "-$build") . '.' . $app['type'];
    }

    /** The app's picture: its own (if not blank), else the highest-quality non-logo square image on its page. */
    private static function picture(?string $own, array $file, ?string $appName = null, ?string $host = null): ?string
    {
        $useAi = AgentBrain::enabled();
        if ($own !== null) {
            $ownInfo = $useAi ? AgentBrain::analyzeImage($own, true) : null;
            if (!$useAi || ($ownInfo !== null && !$ownInfo['blank'])) {
                $kept = StoreFiles::picture($own);
                if ($kept !== null) return $kept;
            }
        }
        $path = MusicFiles::incoming() . '/agent-picture-' . getmypid();
        $bestBytes = null;
        $bestScore = -1;
        $bestHash = '';
        foreach (array_slice($file['pictures'], 0, 3) as $url) {
            try {
                WebReader::file($url, $path, 4 * 1048576, false, $file['from'], 40);
                $bytes = (string)file_get_contents($path);
            } catch (WebTrouble $e) {
                continue;
            } finally {
                WebReader::forget($path);
            }
            $info = $useAi ? AgentBrain::analyzeImage($bytes, true) : null;
            if ($useAi) {
                if ($info === null || $info['blank'] || AgentBrain::isSiteLogo(Agent::APPS, $host, $info['dhash'])) continue;
                if (min($info['width'], $info['height']) < 32 || max($info['width'], $info['height']) > 1.3 * min($info['width'], $info['height'])) continue;
            }
            $score = $info !== null ? $info['score'] : 50;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestBytes = $bytes;
                $bestHash = $info['dhash'] ?? '';
            }
            if ($bestScore >= 85) break;
        }
        if ($bestBytes === null) return null;
        $kept = StoreFiles::picture($bestBytes);
        if ($kept !== null && $bestHash !== '' && $appName !== null) {
            AgentBrain::rememberImage(Agent::APPS, $host, $bestHash, $appName);
        }
        return $kept;
    }

    /**
     * The smaller files for one kind of processor that came out together with
     * [app]: most phones are spared half the download, and old ones get one
     * that runs at all. They have to be the same app of the same people.
     *
     * @return array<string, array{file: string, size: int}>
     */
    private static function builds(object $item, array $app, array $data, array $file, int $maxBytes = self::MOST): array
    {
        $kept = [];
        foreach (['arm64-v8a', 'armeabi-v7a'] as $build) {
            if (!isset($file['builds'][$build]) || $app['runs'] === [$build] || !$app['runs']) continue;
            $path = MusicFiles::incoming() . "/agent-app-$item->id-$build";
            try {
                $download = WebReader::file($file['builds'][$build], $path, $maxBytes, false, $file['from']);
                if (AppFinder::markedInstaller($download['url'], $download['name'])) continue;
                [$one] = self::opened($path, 'android', $file);
                if ($one['id'] !== $app['id'] || $one['signer'] !== $app['signer'] || $one['version'] !== $app['version'] || $one['runs'] !== [$build]) continue;
                $kept[$build] = ['file' => StoreFiles::keep($path, $one['hash'], self::fileName($app, $data, $build)), 'size' => $one['size']];
            } catch (WebTrouble $e) {
                continue; // the one for all is there
            } finally {
                WebReader::forget($path);
            }
        }
        return $kept;
    }

    /** External per-ABI download URLs verified with HEAD only (0 bytes kept on disk) for link_only mode. */
    private static function remoteBuilds(array $app, array $file): array
    {
        $kept = [];
        foreach (['arm64-v8a', 'armeabi-v7a'] as $build) {
            if (!isset($file['builds'][$build]) || $app['runs'] === [$build]) continue;
            try {
                $about = WebReader::about($file['builds'][$build], false, $file['from']);
                $u = $about['url'] ?: $file['builds'][$build];
                if (AppFinder::markedInstaller($u, $about['name'])) continue;
                $allowed = StoreCatalog::https($u) !== null || (config('agent.local') && preg_match('#^http://[^\s"\'<>]+$#i', $u));
                if ($allowed && !WebPage::isText($about['type'])) {
                    $kept[$build] = ['remote' => $u, 'size' => (int)($about['size'] ?? 0)];
                }
            } catch (WebTrouble $e) {
                continue;
            }
        }
        return $kept;
    }

    private static function files(?array $app): array
    {
        if (!$app) return [];
        $list = [];
        if (!empty($app['file'])) $list[] = $app['file'];
        if (!empty($app['icon']) && StoreCatalog::https($app['icon']) === null) $list[] = $app['icon'];
        foreach ($app['builds'] ?? [] as $b) {
            if (!empty($b['file'])) $list[] = $b['file'];
        }
        return $list;
    }

    private static function drop(?array $app): void
    {
        foreach (self::files($app) as $file) StoreFiles::drop($file);
    }

    // ── In the store ───────────────────────────────────────────────────────

    /** The entry called [id], as "category/id", and null when it is gone. */
    private static function entry(array $catalog, ?string $id): ?array
    {
        foreach (StoreCatalog::apps($catalog) as [$category, $app]) if ($category . '/' . ($app['id'] ?? '') === $id) return $app;
        return null;
    }

    /**
     * Puts the version that waits into the store: as a new entry, or into the
     * one it has, whose name, description and order are the admin's.
     * Supports both locally hosted installers and direct external links (link_only),
     * always stamping the resolved new version cleanly.
     */
    public static function publish(object $item, ?array $options): void
    {
        $data = Agent::unpack($item->data);
        $app = $data['next'] ?? null;
        if (!$app) return;
        $isRemote = !empty($app['remote']);
        if ($isRemote) {
            $downloadUrl = (string)$app['remote'];
            if (!preg_match('#^https?://[^\s"\'<>]+$#i', $downloadUrl)) abort(422, 'نشانی مستقیم برنامه معتبر نیست');
        } else {
            if (empty($app['file']) || !is_file(StoreFiles::root() . '/' . $app['file'])) abort(422, 'فایل این برنامه دیگر روی سرور نیست؛ «دوباره» را بزنید');
            // The app takes nothing else, and would leave the entry out without a word.
            $downloadUrl = StoreFiles::address($app['file']);
            if (StoreCatalog::https($downloadUrl) === null) abort(422, 'نشانی پنل در تنظیمات (نشانی سایت) باید با https شروع شود');
        }
        $hold = StoreCatalog::hold();
        $catalog = StoreCatalog::load();
        $platform = $data['platform'];
        $entry = self::entry($catalog, $item->app_id ?? $data['takes'] ?? null);
        if (!$entry) {
            $entry = ['id' => StoreCatalog::newId($catalog, self::plainName($app, $data), $platform), 'name' => $app['name'], 'description' => self::description($data['about'] ?? null)];
        }
        foreach (['name' => 80, 'description' => 500] as $field => $length) {
            $text = trim((string)($options[$field] ?? ''));
            if ($text !== '') $entry[$field] = mb_substr($text, 0, $length);
        }
        foreach (array_merge([$entry['downloadUrl'] ?? null, $entry['icon'] ?? null], array_values($entry['urls'] ?? [])) as $address) StoreFiles::leave(StoreFiles::named($address));
        // An icon an admin chose stays.
        if (!empty($app['icon']) && (empty($entry['icon']) || StoreFiles::named($entry['icon']) !== null)) {
            $entry['icon'] = StoreCatalog::https($app['icon']) ?? StoreFiles::address($app['icon']);
        }
        $overrideVer = AppFinder::cleanVersion(isset($options['version']) ? (string)$options['version'] : null);
        $resolvedVer = $overrideVer
            ?? AppFinder::cleanVersion($app['version'] ?? null)
            ?? AppFinder::version((string)($app['file'] ?? $app['remote'] ?? ''));
        if ($resolvedVer !== null) {
            $entry['version'] = $resolvedVer;
            $app['version'] = $resolvedVer;
        } elseif (!isset($entry['version'])) {
            $entry['version'] = '';
        }
        $entry['size'] = !empty($app['size']) ? self::size((int)$app['size']) : ($entry['size'] ?? '');
        $entry['downloadUrl'] = $downloadUrl;
        $entry['external'] = $isRemote;
        $entry['updated_at'] = time();
        unset($entry['urls']);
        if (!empty($app['builds'])) {
            $entry['urls'] = array_map(fn ($build) => !empty($build['remote']) ? (string)$build['remote'] : StoreFiles::address($build['file']), $app['builds']);
        }
        StoreCatalog::save(StoreCatalog::place($catalog, $platform, self::TITLES[$platform], $entry));

        if (isset($data['app'])) $data['updated'] = time();
        unset($data['next'], $data['takes'], $data['publish_now']);
        $data['app'] = $app;
        Agent::change($item, ['app_id' => $platform . '/' . $entry['id'], 'name' => $entry['name'], 'data' => $data, 'note' => null, 'next_at' => 0, 'tries' => 0]);
    }

    /** One or two sentences in Persian; the others are for the people of the page it is from. */
    private static function description(?string $about): string
    {
        if ($about === null || !preg_match('/\p{Arabic}/u', $about)) return '';
        if (mb_strlen($about) <= 160) return $about;
        $short = mb_substr($about, 0, 160);
        return preg_match('/^.{40,}[.!؟](?=\s|$)/su', $short, $m) ? $m[0] : trim(preg_replace('/\s\S*$/u', '', $short), ' ,') . '…';
    }

    private static function size(int $bytes): string
    {
        if ($bytes < 1048576) return max(1, (int)round($bytes / 1024)) . ' KB';
        return ($bytes < 10485760 ? round($bytes / 1048576, 1) : (int)round($bytes / 1048576)) . ' MB';
    }

    // ── What Agent asks of a worker ────────────────────────────────────────

    /** Trains the lightweight AI brain from an admin's approval or refusal of an app/offer. */
    public static function feedback(object $item, bool $positive, ?array $unused = null): void
    {
        if (!AgentBrain::learning()) return;
        $data = Agent::unpack($item->data);
        $app = $data['next'] ?? $data['app'] ?? null;
        $host = ($data['from'] ?? $item->url) ? WebReader::site((string)($data['from'] ?? $item->url)) : null;
        $features = AgentBrain::appFeatures(
            (string)($app['name'] ?? $item->name ?? ''),
            $data['platform'] ?? null,
            $app['id'] ?? null,
            (int)$item->source_id,
            $host,
            $app ? !empty($app['signer']) : null,
            (string)($data['about'] ?? $data['title'] ?? '')
        );
        AgentBrain::learn(Agent::APPS, $features, $positive);
    }

    /** What was fetched and not wanted goes; an app the store has stays there with the version it has. */
    public static function discard(array $items): void
    {
        foreach ($items as $item) {
            $path = MusicFiles::incoming() . "/agent-app-$item->id";
            WebReader::forget($path);
            foreach (glob($path . '-*') ?: [] as $left) @unlink($left);
            $data = Agent::unpack($item->data);
            $next = $data['next'] ?? null;
            if (!$next) continue;
            unset($data['next']);
            $data['refused'] = array_slice(array_merge([$next['hash']], $data['refused'] ?? []), 0, 5);
            Agent::change($item, ['data' => $data] + ($item->app_id === null ? [] : ['state' => Agent::ADDED, 'note' => null, 'next_at' => 0]));
            self::drop($next);
        }
    }

    /** The files of versions that wait; nothing else knows of them. */
    public static function waiting(): array
    {
        $files = [];
        foreach (DB::table('v2_agent_item')->where('kind', Agent::APPS)->where('state', Agent::WAITS)->pluck('data') as $data) {
            $files = array_merge($files, self::files(Agent::unpack($data)['next'] ?? null));
        }
        return $files;
    }

    public static function describe(array $items): array
    {
        return array_map(function ($item) {
            $data = Agent::unpack($item->data);
            $app = $data['next'] ?? $data['app'] ?? null;
            $pic = null;
            if (!empty($app['icon'])) {
                $pic = StoreCatalog::https($app['icon']) ?? StoreFiles::address($app['icon']);
            } else {
                $pic = StoreCatalog::https($data['picture'] ?? null);
            }
            return [
                'id' => (int)$item->id,
                'source_id' => (int)$item->source_id,
                'state' => $item->state,
                'name' => $item->name,
                'note' => $item->note,
                'url' => $data['from'] ?? $item->url,
                'at' => (int)($item->done_at ?? $item->created_at),
                'platform' => $data['platform'] ?? null,
                'about' => $data['about'] ?? null,
                'picture' => $pic,
                'brain' => is_array($data['brain'] ?? null) ? $data['brain'] : null,
                'app' => $app ? [
                    'package' => $app['id'],
                    'version' => $app['version'],
                    'size' => $app['size'],
                    'hash' => $app['hash'],
                    'signer' => $app['signer'],
                    'needs' => $app['needs'],
                    'runs' => $app['runs'],
                    'address' => !empty($app['remote']) ? (string)$app['remote'] : StoreFiles::address($app['file']),
                    'external' => !empty($app['remote']),
                    'builds' => array_keys($app['builds'] ?? []),
                ] : null,
                // The version the store has while a newer one waits.
                'replaces' => isset($data['next'], $data['app']) ? $data['app']['version'] : null,
                'app_id' => $item->app_id,
            ];
        }, $items);
    }

    public static function test(string $address, array $input): array
    {
        $options = Agent::options(Agent::APPS, (array)($input['options'] ?? []));
        $found = AppFinder::look(WebReader::encoded($address), $options['platforms'], [], true, !empty($options['allow_beta']), (int)($options['max_age_days'] ?? 0), (string)($options['prefer_arch'] ?? 'universal'), !empty($options['allow_mod']));
        $apps = $found['offers']
            ? array_values(array_filter($found['apps'], fn ($app) => AgentBrain::allowedByKeywords($app['name'] . ' ' . ($app['data']['title'] ?? ''), $options)))
            : $found['apps'];
        return [
            'title' => $found['state']['title'] ?? null,
            'found' => count($apps),
            'how' => $found['state']['mode'],
            'names' => array_map(fn ($app) => $app['name'] . (isset($app['data']['platform']) ? ' (' . self::TITLES[$app['data']['platform']] . ')' : ''), array_slice($apps, 0, 8)),
        ];
    }
}
