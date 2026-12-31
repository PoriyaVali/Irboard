<?php
namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Agent\ApkSources;
use App\Services\Agent\AppFinder;
use App\Services\Agent\AppPackage;
use App\Services\Agent\WebPage;
use App\Services\Agent\WebReader;
use App\Services\Agent\WebTrouble;
use App\Services\MusicFiles;
use App\Services\StoreCatalog;
use App\Services\StoreFiles;
use Illuminate\Http\Request;

/**
 * The store's banners and apps, edited on the admin "Store" page next to the
 * digital products. Stored by StoreCatalog; the website and the app both read
 * them from there.
 */
class AppStoreController extends Controller
{
    private const MAX_UPLOAD = 400 * 1024 * 1024;

    private function loadData()
    {
        return StoreCatalog::load();
    }

    private function saveData($data)
    {
        StoreCatalog::save($data);
    }

    public function list(Request $request)
    {
        return response(['data' => $this->loadData()]);
    }

    public function saveApp(Request $request)
    {
        $hold = StoreCatalog::hold();
        $data = $this->loadData();
        $app = $request->only(['id', 'name', 'description', 'icon', 'version', 'size', 'downloadUrl', 'order']);
        $catId = trim((string)$request->input('category', ''));
        $app['name'] = trim((string)($app['name'] ?? ''));
        // A new app: the form sends no id.
        $isNew = empty($app['id']);
        if ($isNew) $app['id'] = StoreCatalog::newId($data, $app['name'], $catId);

        if ($app['name'] === '' || $catId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $catId)) {
            abort(422, 'نام و دستهٔ برنامه را وارد کنید');
        }
        $app['downloadUrl'] = trim((string)($app['downloadUrl'] ?? ''));
        if ($app['downloadUrl'] !== '' && !preg_match('#^https?://\S+$#i', $app['downloadUrl'])) {
            abort(422, 'نشانی دانلود معتبر نیست');
        }

        $oldEntry = null;
        foreach ($isNew ? [] : StoreCatalog::apps($data) as [, $old]) {
            if (($old['id'] ?? null) === $app['id']) {
                $oldEntry = $old;
                if (!empty($old['urls']) && ($old['downloadUrl'] ?? null) === $app['downloadUrl']) {
                    $app['urls'] = $old['urls'];
                }
                break;
            }
        }

        // Guarantee every app carries its resolved, up-to-date version after upload or URL update.
        $submittedVersion = AppFinder::cleanVersion(isset($app['version']) ? (string)$app['version'] : null);
        $oldVersion = AppFinder::cleanVersion(isset($oldEntry['version']) ? (string)$oldEntry['version'] : null);
        $urlChanged = $oldEntry !== null && ($oldEntry['downloadUrl'] ?? '') !== $app['downloadUrl'];
        $detected = self::detectAppMeta($app['downloadUrl']);
        if ($submittedVersion === null) {
            $submittedVersion = $detected['version'] ?? (!$urlChanged ? $oldVersion : null);
        } elseif ($urlChanged && $oldVersion !== null && $submittedVersion === $oldVersion && $detected['version'] !== null && $detected['version'] !== $oldVersion) {
            // Admin uploaded/switched to a newer installer URL without manually editing the version box.
            $submittedVersion = $detected['version'];
        }
        $app['version'] = $submittedVersion ?? '';
        if (trim((string)($app['size'] ?? '')) === '' && $detected['size'] !== null) {
            $app['size'] = $detected['size'];
        }
        if ($app['downloadUrl'] !== '') {
            $app['external'] = StoreFiles::named($app['downloadUrl']) === null;
        }
        $app['updated_at'] = time();

        if ($urlChanged && !empty($oldEntry['downloadUrl'])) {
            StoreFiles::leave(StoreFiles::named($oldEntry['downloadUrl']));
        }

        // An edited app moved to another category: out of the old one, so it
        // is not listed twice.
        foreach ($isNew ? [] : $data['categories'] as $i => $cat) {
            if (($cat['id'] ?? null) === $catId) continue;
            $data['categories'][$i]['apps'] = array_values(array_filter($cat['apps'] ?? [], fn ($a) => ($a['id'] ?? null) !== $app['id']));
        }
        $data['categories'] = self::withoutEmpty($data['categories']);

        $data = StoreCatalog::place($data, $catId, (string)$request->input('category_title', $catId), $app);

        $this->saveData($data);
        return response(['data' => true, 'app' => $app]);
    }

    /**
     * Direct installer upload (.apk, .exe, .msi) from the Store admin modal:
     * extracts real version, size, name and icon from the package and stores it
     * in StoreFiles, optionally updating an existing catalog app in place.
     */
    public function uploadApp(Request $request)
    {
        $file = $request->file('file');
        if (!$file || !$file->isValid()) {
            abort(422, 'فایل نصبی معتبر ارسال نشد');
        }
        $size = (int)$file->getSize();
        $max = (int)config('agent.max_upload', self::MAX_UPLOAD);
        if ($size <= 0 || $size > $max) {
            abort(422, 'حجم فایل نصبی خارج از حد مجاز است');
        }
        $origName = (string)$file->getClientOriginalName();
        $tmpDir = MusicFiles::ready(MusicFiles::incoming());
        $tmp = $tmpDir . '/store-upload-' . bin2hex(random_bytes(8));
        try {
            if (!@copy($file->getRealPath(), $tmp)) {
                abort(500, 'ذخیرهٔ موقت فایل ممکن نشد');
            }
            $package = AppPackage::read($tmp);
            if (!$package) {
                abort(422, 'این فایل نصب‌کنندهٔ معتبر APK، EXE یا MSI نیست');
            }
            if ($package['type'] === 'apk' && $package['signer'] === null) {
                abort(422, 'این فایل APK امضای دیجیتال ندارد و روی گوشی نصب نمی‌شود');
            }
            $platform = $package['type'] === 'apk' ? 'android' : 'windows';
            $version = AppFinder::cleanVersion($package['version'])
                ?? AppFinder::version($origName)
                ?? ($package['build'] > 0 ? (string)$package['build'] : null);
            $name = $package['name'] ?? AppFinder::spoken($origName);
            $hash = hash_file('sha256', $tmp);
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'app';
            $verPart = $version ? '-' . preg_replace('/[^A-Za-z0-9.]+/', '-', $version) : '';
            $storeFileName = substr($slug, 0, 40) . substr($verPart, 0, 26) . '.' . $package['type'];
            $kept = StoreFiles::keep($tmp, $hash, $storeFileName);
            $downloadUrl = StoreFiles::address($kept);
            $iconName = $package['icon'] !== null ? StoreFiles::picture($package['icon']) : null;
            $iconUrl = $iconName !== null ? StoreFiles::address($iconName) : null;
            $sizeText = self::formatSize($size);

            $updated = false;
            $appId = trim((string)$request->input('app_id', ''));
            if ($appId !== '' && $request->boolean('apply', false)) {
                $hold = StoreCatalog::hold();
                $data = $this->loadData();
                foreach ($data['categories'] as $ci => $cat) {
                    foreach ($cat['apps'] ?? [] as $ai => $entry) {
                        if (($entry['id'] ?? null) !== $appId) continue;
                        if (!empty($entry['downloadUrl'])) StoreFiles::leave(StoreFiles::named($entry['downloadUrl']));
                        $entry['downloadUrl'] = $downloadUrl;
                        $entry['size'] = $sizeText;
                        if ($version !== null) $entry['version'] = $version;
                        if ($iconUrl !== null && (empty($entry['icon']) || StoreFiles::named($entry['icon']) !== null)) {
                            $entry['icon'] = $iconUrl;
                        }
                        $entry['external'] = false;
                        $entry['updated_at'] = time();
                        $data['categories'][$ci]['apps'][$ai] = $entry;
                        $this->saveData($data);
                        $updated = true;
                        break 2;
                    }
                }
            }

            return response()->json(['data' => [
                'name' => $name,
                'platform' => $platform,
                'version' => $version ?? '',
                'build' => $package['build'],
                'package' => $package['id'],
                'size' => $sizeText,
                'bytes' => $size,
                'downloadUrl' => $downloadUrl,
                'icon' => $iconUrl,
                'hash' => $hash,
                'external' => false,
                'updated' => $updated,
            ]], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Probes an external app URL or app page without keeping the installer on
     * our server: resolves direct link, version, size, platform and icon.
     */
    public function probeUrl(Request $request)
    {
        $url = trim((string)$request->input('url', ''));
        if ($url === '') abort(422, 'نشانی دانلود برنامه را وارد کنید');
        if (!preg_match('#^https?://#i', $url)) $url = 'https://' . ltrim($url, '/');
        $url = WebReader::encoded($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || strlen($url) > 1000) {
            abort(422, 'نشانی دانلود معتبر نیست');
        }
        $directPageSource = (ApkSources::isApkPure($url) && ApkSources::parseApkPureUrl($url)['kind'] !== 'cdn')
            || (ApkSources::isApkMirror($url) && ApkSources::parseApkMirrorUrl($url)['kind'] !== 'download_php');

        $about = ['url' => $url, 'type' => 'text/html', 'name' => '', 'size' => null];
        if (!$directPageSource) {
            try {
                $about = WebReader::about($url, false);
            } catch (WebTrouble $e) {
                abort(422, $e->getMessage());
            }
        }

        $finalUrl = $about['url'] ?: $url;
        $platform = $directPageSource ? null : AppFinder::platform($about['type'], $about['name']);
        $name = null;
        $version = null;
        $sizeText = $about['size'] ? self::formatSize((int)$about['size']) : '';
        $icon = null;
        $description = '';

        // If admin pasted an app page (e.g. APKPure / APKMirror / GitHub / Farsroid / Soft98), resolve the direct installer URL from it.
        if ($platform === null && ($directPageSource || WebPage::isText($about['type']))) {
            try {
                AppFinder::forget();
                $wantedPlatforms = $request->filled('category') && in_array($request->input('category'), AppFinder::PLATFORMS, true)
                    ? [(string)$request->input('category')]
                    : AppFinder::PLATFORMS;
                $apps = AppFinder::at($finalUrl, $wantedPlatforms, false);
                if (!$apps) abort(422, 'در این صفحه فایل نصبی مستقیمی پیدا نشد');
                $first = $apps[0];
                $newest = AppFinder::newest($first['url'], $first['data']['platform'], $first['data']['key'], false);
                $finalUrl = $newest['url'];
                $platform = $first['data']['platform'];
                $name = $first['name'];
                $version = AppFinder::cleanVersion($newest['version'] ?? ($newest['page_version'] ?? null))
                    ?? AppFinder::version((string)($newest['title'] ?? ''));
                $description = (string)($newest['about'] ?? '');
                $icon = StoreCatalog::https($newest['pictures'][0] ?? null);
                try {
                    $fileAbout = WebReader::about($finalUrl, false, $newest['from'] ?? null);
                    $finalUrl = $fileAbout['url'] ?: $finalUrl;
                    if ($fileAbout['size']) $sizeText = self::formatSize((int)$fileAbout['size']);
                    if ($version === null) $version = AppFinder::version($fileAbout['name']);
                } catch (WebTrouble $e) {
                    // Direct link was found on page; keep what we know.
                }
            } catch (WebTrouble $e) {
                abort(422, $e->getMessage());
            }
        } else {
            // Try upgrading http:// to https:// so mobile apps accept it seamlessly.
            if (stripos($finalUrl, 'http://') === 0) {
                $httpsUrl = 'https://' . substr($finalUrl, 7);
                try {
                    $check = WebReader::about($httpsUrl, false);
                    if (!WebPage::isText($check['type'])) {
                        $finalUrl = $check['url'] ?: $httpsUrl;
                        $about = $check;
                        if ($check['size']) $sizeText = self::formatSize((int)$check['size']);
                    }
                } catch (WebTrouble $e) {
                    // Keep original http:// URL.
                }
            }
            $name = AppFinder::spoken($about['name']);
            $version = AppFinder::version($about['name']) ?? AppFinder::version($finalUrl);
        }

        return response()->json(['data' => [
            'name' => $name ?? '',
            'platform' => $platform ?? (string)$request->input('category', 'android'),
            'version' => $version ?? '',
            'size' => $sizeText,
            'downloadUrl' => $finalUrl,
            'icon' => $icon,
            'description' => $description,
            'external' => true,
            'https_ok' => StoreCatalog::https($finalUrl) !== null,
            'ephemeral' => ApkSources::isEphemeralDownload($finalUrl),
        ]], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function deleteApp(Request $request)
    {
        $hold = StoreCatalog::hold();
        $data = $this->loadData();
        $appId = $request->input('app_id');
        $catId = $request->input('category');

        foreach ($data['categories'] as $i => $cat) {
            if ($cat['id'] === $catId) {
                $data['categories'][$i]['apps'] = array_values(array_filter($cat['apps'], function($a) use ($appId) {
                    return $a['id'] !== $appId;
                }));
                break;
            }
        }
        // An empty category would be an empty tab in the store.
        $data['categories'] = self::withoutEmpty($data['categories']);

        $this->saveData($data);
        return response(['data' => true]);
    }

    public function saveBanner(Request $request)
    {
        $hold = StoreCatalog::hold();
        $data = $this->loadData();
        $banner = StoreCatalog::banner($request->only(['id', 'title', 'description', 'badge', 'gradient', 'color', 'image', 'link', 'enabled']));

        if (empty($banner['title']) && empty($banner['image'])) abort(422, 'عنوان یا تصویر بنر را وارد کنید');
        if ($request->filled('link') && !isset($banner['link'])) abort(422, 'لینک بنر معتبر نیست');

        if (empty($banner['id'])) {
            $banner['id'] = time();
            $data['banners'][] = $banner;
        } else {
            foreach ($data['banners'] as $i => $b) {
                if ($b['id'] == $banner['id']) {
                    $data['banners'][$i] = $banner;
                    break;
                }
            }
        }

        $this->saveData($data);
        return response(['data' => true]);
    }

    public function deleteBanner(Request $request)
    {
        $hold = StoreCatalog::hold();
        $data = $this->loadData();
        $id = $request->input('id');
        $data['banners'] = array_values(array_filter($data['banners'], function($b) use ($id) {
            return $b['id'] != $id;
        }));
        $this->saveData($data);
        return response(['data' => true]);
    }

    /** Extracts version and size from a local StoreFiles installer or from a remote download URL. */
    private static function detectAppMeta(string $downloadUrl): array
    {
        if ($downloadUrl === '') return ['version' => null, 'size' => null];
        $local = StoreFiles::named($downloadUrl);
        if ($local !== null) {
            $path = StoreFiles::root() . '/' . $local;
            if (is_file($path)) {
                $pkg = AppPackage::read($path);
                $bytes = (int)@filesize($path);
                $ver = AppFinder::cleanVersion($pkg['version'] ?? null)
                    ?? AppFinder::version(basename($local))
                    ?? (!empty($pkg['build']) ? (string)$pkg['build'] : null);
                return ['version' => $ver, 'size' => $bytes > 0 ? self::formatSize($bytes) : null];
            }
        }
        return ['version' => AppFinder::version($downloadUrl), 'size' => null];
    }

    private static function formatSize(int $bytes): string
    {
        if ($bytes < 1048576) return max(1, (int)round($bytes / 1024)) . ' KB';
        return ($bytes < 10485760 ? round($bytes / 1048576, 1) : (int)round($bytes / 1048576)) . ' MB';
    }

    private static function withoutEmpty(array $categories): array
    {
        return array_values(array_filter($categories, fn ($c) => !empty($c['apps'])));
    }
}
