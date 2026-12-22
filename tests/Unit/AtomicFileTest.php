<?php

namespace Tests\Unit;

use App\Support\AtomicFile;
use Tests\TestCase;

/**
 * Saving the settings replaces their file: whoever reads it at that moment
 * gets the old settings or the new ones, and a save that fails loses nothing.
 */
class AtomicFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/atomic-file-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse(glob($this->dir . '/{,*/}*', GLOB_BRACE)) as $path) {
            is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testSettingsAreReadBackAsTheyWereSaved(): void
    {
        $file = $this->dir . '/v2board.php';
        $settings = ['app_name' => "it's \\ \"quoted\" \$x", 'rate' => 0.1, 'off' => null, 'on' => true, 'list' => ['a', ['b' => 1]], 'fa' => 'پنل'];
        $this->assertTrue(AtomicFile::putConfig($file, $settings));
        $this->assertSame($settings, include $file);
        $this->assertSame([$file], glob($this->dir . '/*'), 'nothing is left next to it');
    }

    public function testWhoeverHasTheFileOpenGoesOnReadingTheOldOne(): void
    {
        $file = $this->dir . '/v2board.php';
        AtomicFile::put($file, str_repeat('old ', 5000));
        $reader = fopen($file, 'r');
        $this->assertSame('old old ', fread($reader, 8));
        $this->assertTrue(AtomicFile::put($file, 'new'));
        $this->assertSame(str_repeat('old ', 5000), 'old old ' . stream_get_contents($reader));
        fclose($reader);
        $this->assertSame('new', file_get_contents($file));
    }

    public function testModeAndOwnerStay(): void
    {
        $file = $this->dir . '/v2board.php';
        file_put_contents($file, 'old');
        chmod($file, 0640);
        // Only root can give a file away. webman is root on a panel, and
        // php-fpm has to go on reading what it saves.
        $owner = posix_geteuid() === 0 ? 12345 : fileowner($file);
        $group = posix_geteuid() === 0 ? 23456 : filegroup($file);
        chown($file, $owner);
        chgrp($file, $group);
        $this->assertTrue(AtomicFile::put($file, 'new'));
        clearstatcache();
        $this->assertSame(['new', 0640, $owner, $group], [file_get_contents($file), fileperms($file) & 0777, fileowner($file), filegroup($file)]);
    }

    public function testALinkStaysALink(): void
    {
        mkdir($this->dir . '/shared');
        file_put_contents($this->dir . '/shared/v2board.php', 'old');
        symlink($this->dir . '/shared/v2board.php', $this->dir . '/v2board.php');
        $this->assertTrue(AtomicFile::put($this->dir . '/v2board.php', 'new'));
        $this->assertTrue(is_link($this->dir . '/v2board.php'));
        $this->assertSame('new', file_get_contents($this->dir . '/shared/v2board.php'));
    }

    public function testASaveThatFailsSaysSoAndLeavesNothingBehind(): void
    {
        // A folder where the file should be: renaming onto it fails.
        mkdir($this->dir . '/v2board.php');
        touch($this->dir . '/v2board.php/inside');
        $this->assertFalse(AtomicFile::put($this->dir . '/v2board.php', 'new'));
        $this->assertSame([$this->dir . '/v2board.php'], glob($this->dir . '/*'));
        $this->assertFalse(AtomicFile::put($this->dir . '/missing/v2board.php', 'new'));
    }
}
