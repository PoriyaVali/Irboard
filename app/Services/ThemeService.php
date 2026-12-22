<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

class ThemeService
{
    private $path;
    private $theme;

    public function __construct($theme)
    {
        $this->theme = $theme;
        $this->path = $path = public_path('theme/');
    }

    public function init()
    {
        $themeConfigFile = $this->path . "{$this->theme}/config.json";
        if (!File::exists($themeConfigFile)) abort(500, "{$this->theme}قالب یافت نشد");
        $themeConfig = json_decode(File::get($themeConfigFile), true);
        if (!isset($themeConfig['configs']) || !is_array($themeConfig)) abort(500, "{$this->theme}فایل پیکربندی قالب نامعتبر است");
        $configs = $themeConfig['configs'];
        $data = [];
        foreach ($configs as $config) {
            $data[$config['field_name']] = isset($config['default_value']) ? $config['default_value'] : '';
        }

        $file = base_path() . "/config/theme/{$this->theme}.php";
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
        // A worker that started before the admin saved this theme's settings
        // still lacks them and ends up here: use what was saved, never replace
        // it with the defaults.
        $saved = File::exists($file) ? include $file : null;
        if (!is_array($saved)) {
            $saved = $data;
            try {
                File::ensureDirectoryExists(dirname($file));
                if (!File::put($file, "<?php\n return " . var_export($data, 1) . " ;")) {
                    abort(500, "{$this->theme}مقداردهی اولیه ناموفق بود");
                }
            } catch (\Exception $e) {
                abort(500, 'لطفاً دسترسی پوشه‌ی V2Board را بررسی کنید');
            }
            // Nothing may go on serving a configuration cached without the
            // theme. It is not rebuilt here: config:cache would leave a file
            // behind that hides later edits of .env and config/ until it is
            // cleared, and php-fpm keeps its own (App\Support\BootCache).
            Artisan::call('config:clear');
        }
        config(["theme.{$this->theme}" => $saved]);
    }
}
