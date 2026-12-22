<?php

namespace Tests\Feature;

use App\Services\ThemeService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Loading a theme for the first time, on a copy of the panel's directories. */
class ThemeConfigTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir() . '/irboard-theme-' . bin2hex(random_bytes(6));
        File::makeDirectory($this->base . '/public/theme/lab', 0777, true);
        $this->app->setBasePath($this->base);
        config(['theme.lab' => null]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function theme(array $fields): void
    {
        File::put($this->base . '/public/theme/lab/config.json', json_encode(['name' => 'Lab', 'configs' => $fields]));
    }

    public function testItsDefaultsAreWrittenAndUsedAtOnce(): void
    {
        $this->theme([['field_name' => 'theme_color', 'default_value' => 'blue'], ['field_name' => 'custom_html']]);
        // config:cache would leave a file behind that hides every later edit
        // of .env and config/ from the panel.
        Artisan::shouldReceive('call')->once()->with('config:clear')->andReturn(0);
        (new ThemeService('lab'))->init();
        $expected = ['theme_color' => 'blue', 'custom_html' => ''];
        $this->assertSame($expected, config('theme.lab'));
        $this->assertSame($expected, include $this->base . '/config/theme/lab.php');
    }

    public function testAThemeWithoutSettingsDoesNotHangTheWorker(): void
    {
        // Waited forever for a config("theme.lab") that is not empty.
        $this->theme([]);
        Artisan::shouldReceive('call')->once()->with('config:clear')->andReturn(0);
        (new ThemeService('lab'))->init();
        (new ThemeService('lab'))->init();
        $this->assertSame([], config('theme.lab'));
    }

    public function testAWorkerThatStartedEarlierKeepsWhatTheAdminSaved(): void
    {
        $this->theme([['field_name' => 'theme_color', 'default_value' => 'blue']]);
        File::makeDirectory($this->base . '/config/theme', 0777, true);
        File::put($this->base . '/config/theme/lab.php', "<?php\n return ['theme_color' => 'green'] ;");
        Artisan::shouldReceive('call')->never();
        (new ThemeService('lab'))->init();
        $this->assertSame(['theme_color' => 'green'], config('theme.lab'));
        $this->assertSame(['theme_color' => 'green'], include $this->base . '/config/theme/lab.php');
    }
}
