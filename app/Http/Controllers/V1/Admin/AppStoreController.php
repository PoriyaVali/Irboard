<?php
namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\StoreCatalog;
use Illuminate\Http\Request;

/**
 * The store's banners and apps, edited on the admin "Store" page next to the
 * digital products. Stored by StoreCatalog; the website and the app both read
 * them from there.
 */
class AppStoreController extends Controller
{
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
        if (!empty($app['downloadUrl']) && !preg_match('#^https?://\S+$#i', $app['downloadUrl'])) {
            abort(422, 'نشانی دانلود معتبر نیست');
        }

        // The forms know nothing of the smaller files an app may have for one
        // kind of processor (AppAgent); they belong to its download.
        foreach ($isNew ? [] : StoreCatalog::apps($data) as [, $old]) {
            if (($old['id'] ?? null) === $app['id'] && !empty($old['urls']) && ($old['downloadUrl'] ?? null) === ($app['downloadUrl'] ?? null)) $app['urls'] = $old['urls'];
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
        return response(['data' => true]);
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

    private static function withoutEmpty(array $categories): array
    {
        return array_values(array_filter($categories, fn ($c) => !empty($c['apps'])));
    }
}
