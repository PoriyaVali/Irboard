<?php

namespace Tests\Unit;

use App\Services\AudioTags;
use PHPUnit\Framework\TestCase;

/** What a song says about itself, from files made here byte by byte and from real ones. */
class AudioTagsTest extends TestCase
{
    private array $made = [];

    protected function tearDown(): void
    {
        foreach ($this->made as $file) @unlink($file);
        parent::tearDown();
    }

    private function read(string $bytes): ?array
    {
        $file = tempnam(sys_get_temp_dir(), 'song');
        $this->made[] = $file;
        file_put_contents($file, $bytes);
        return AudioTags::read($file);
    }

    /** [count] frames of silence: MPEG-1 Layer III, 128 kbit/s, 44.1 kHz, 26.12 ms each. */
    private function sound(int $count = 100): string
    {
        return str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x00", 413), $count);
    }

    private function safe(int $n): string
    {
        return chr(($n >> 21) & 127) . chr(($n >> 14) & 127) . chr(($n >> 7) & 127) . chr($n & 127);
    }

    /** An ID3v2 tag of [frames] (id => body); a list repeats the frame. */
    private function tag(int $version, array $frames, int $flags = 0, bool $plain = false): string
    {
        $body = '';
        foreach ($frames as $id => $list) {
            foreach ((array)$list as $data) {
                $length = strlen($data);
                if ($version === 2) $body .= $id . substr(pack('N', $length), 1) . $data;
                else $body .= $id . ($version === 4 && !$plain ? $this->safe($length) : pack('N', $length)) . "\x00\x00" . $data;
            }
        }
        if ($flags & 0x80) $body = str_replace("\xFF\x00", "\xFF\x00\x00", $body);
        return 'ID3' . chr($version) . "\x00" . chr($flags) . $this->safe(strlen($body)) . $body;
    }

    private function utf16(string $text): string
    {
        return "\x01\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    }

    private const JPEG = "\xFF\xD8\xFF\xE0front";
    private const PNG = "\x89PNG\r\n\x1a\nother";

    public function testAUsualMp3()
    {
        $song = $this->read($this->tag(3, [
            'TIT2' => $this->utf16('نسیم شب') . "\x00\x00",
            'TPE1' => $this->utf16('گروه آوا'),
            'TALB' => "\x00Nights",
            'USLT' => "\x01eng\xFF\xFE\x00\x00\xFF\xFE" . mb_convert_encoding("خط اول\r\nخط دوم", 'UTF-16LE', 'UTF-8'),
            'APIC' => ["\x00image/png\x00\x00\x00" . self::PNG, "\x00image/jpeg\x00\x03cover\x00" . self::JPEG],
        ]) . str_repeat("\x00", 300) . $this->sound());
        $this->assertSame('نسیم شب', $song['title']);
        $this->assertSame('گروه آوا', $song['artist']);
        $this->assertSame('Nights', $song['album']);
        $this->assertSame("خط اول\nخط دوم", $song['lyrics']);
        $this->assertSame(self::JPEG, $song['picture'], 'the front cover, not the first picture');
        $this->assertSame('mp3', $song['format']);
        $this->assertSame(2612, $song['duration']);
        $this->assertSame(128, $song['bitrate']);
    }

    public function testVersion24WithBothWaysOfWritingALength()
    {
        // Longer than 127 bytes, so that the two ways differ.
        $long = "\x03" . str_repeat('a', 200);
        foreach ([false, true] as $plain) {
            $song = $this->read($this->tag(4, ['TALB' => $long, 'TIT2' => "\x03Déjà vu", 'TPE1' => "\x03Motörhead\x00Björk"], 0, $plain) . $this->sound());
            $this->assertSame('Déjà vu', $song['title']);
            $this->assertSame('Motörhead, Björk', $song['artist']);
            $this->assertSame(160, mb_strlen($song['album']));
        }
    }

    public function testTheOldestVersion()
    {
        $song = $this->read($this->tag(2, ['TT2' => "\x00Title", 'TP1' => "\x00Artist", 'PIC' => "\x00JPG\x03\x00" . self::JPEG]) . $this->sound());
        $this->assertSame(['Title', 'Artist', self::JPEG], [$song['title'], $song['artist'], $song['picture']]);
    }

    public function testPersianInTheOldCodePage()
    {
        $persian = iconv('UTF-8', 'CP1256', 'نسيم شب');
        // Said to be Western text, one byte a letter ...
        $song = $this->read($this->tag(3, ['TIT2' => "\x00" . $persian, 'TPE1' => "\x00Beyonc\xE9"]) . $this->sound());
        $this->assertSame('نسیم شب', $song['title']);
        $this->assertSame('Beyoncé', $song['artist']);
        // ... or already turned into Western letters by some program.
        $song = $this->read($this->tag(3, ['TIT2' => $this->utf16(mb_convert_encoding($persian, 'UTF-8', 'Windows-1252')), 'TPE1' => $this->utf16('Sigur Rós')]) . $this->sound());
        $this->assertSame('نسیم شب', $song['title']);
        $this->assertSame('Sigur Rós', $song['artist']);
        // UTF-8 in a field that has no way to say so.
        $song = $this->read($this->tag(3, ['TIT2' => "\x00" . 'باران']) . $this->sound());
        $this->assertSame('باران', $song['title']);
    }

    public function testTimedLyricsBecomeLrc()
    {
        $body = "\x03eng\x02\x01\x00" . "یک\x00" . pack('N', 1500) . "دو\x00" . pack('N', 62340) . "سه\x00" . pack('N', 61000);
        $song = $this->read($this->tag(4, ['USLT' => "\x03eng\x00plain", 'SYLT' => $body]) . $this->sound());
        $this->assertSame("[00:01.50]یک\n[01:01.00]سه\n[01:02.34]دو", $song['lyrics']);
        $song = $this->read($this->tag(3, ['TXXX' => "\x00LYRICS\x00from a player"]) . $this->sound());
        $this->assertSame('from a player', $song['lyrics']);
    }

    public function testAnUnsynchronisedTag()
    {
        $picture = "\xFF\xD8\xFF\xE0\xFF\x00\xFF\x00tail";
        $song = $this->read($this->tag(3, ['TIT2' => $this->utf16('Song'), 'APIC' => "\x00image/jpeg\x00\x03\x00" . $picture], 0x80) . $this->sound());
        $this->assertSame('Song', $song['title']);
        $this->assertSame($picture, $song['picture']);
    }

    public function testATagAtTheEnd()
    {
        $song = $this->read($this->sound() . 'TAG' . str_pad('Old Song', 30, "\x00") . str_pad('Old Band', 30, ' ') . str_pad('', 65, "\x00"));
        $this->assertSame(['Old Song', 'Old Band', null], [$song['title'], $song['artist'], $song['album']]);
        $this->assertSame(2612, $song['duration']);
    }

    public function testTheLengthIsWhatIsThere()
    {
        // Junk before the sound and in the middle of it is stepped over.
        $song = $this->read(str_repeat("\x12\xFF\xFB", 50) . $this->sound(50) . str_repeat("\xFF\x00z", 100) . $this->sound(50));
        $this->assertSame(2612, $song['duration']);
        // A file cut off shows the length it still has.
        $song = $this->read(substr($this->sound(100), 0, 417 * 40));
        $this->assertSame(1045, $song['duration']);
    }

    public function testRealFiles()
    {
        $dir = dirname(__DIR__) . '/Fixtures/music/';
        $song = AudioTags::read($dir . 'song.mp3');
        $this->assertSame(['نسیم شب', 'گروه آوا', 'شب‌ها', 'mp3'], [$song['title'], $song['artist'], $song['album'], $song['format']]);
        $this->assertEqualsWithDelta(1550, $song['duration'], 80);
        $this->assertSame([160, 120], array_slice(getimagesizefromstring($song['picture']), 0, 2));

        $song = AudioTags::read($dir . 'song.m4a');
        $this->assertSame(['ستاره‌ها', 'گروه آوا', 'متن', 'm4a'], [$song['title'], $song['artist'], $song['lyrics'], $song['format']]);
        $this->assertEqualsWithDelta(1550, $song['duration'], 80);
        $this->assertSame([160, 120], array_slice(getimagesizefromstring($song['picture']), 0, 2));

        $this->assertEqualsWithDelta(1550, AudioTags::read($dir . 'fragments.m4a')['duration'], 80);
        $this->assertNull(AudioTags::read($dir . 'lossless.m4a'), 'few phones play Apple Lossless');
    }

    public function testWhatIsNoSong()
    {
        $this->assertNull($this->read(''));
        $this->assertNull($this->read('<html>not found</html>'));
        $this->assertNull($this->read($this->tag(3, ['TIT2' => "\x00Only a tag"])));
        $this->assertNull($this->read(str_repeat("\xFF\xFB", 5000)));
        $this->assertNull(AudioTags::read('/no/such/file'));
    }

    /** Damaged files give up or give less; they never raise an error. */
    public function testDamagedFilesDoNoHarm()
    {
        mt_srand(7);
        $dir = dirname(__DIR__) . '/Fixtures/music/';
        $whole = [
            file_get_contents($dir . 'song.mp3'), file_get_contents($dir . 'song.m4a'), file_get_contents($dir . 'fragments.m4a'),
            $this->tag(4, ['TIT2' => "\x03x", 'SYLT' => "\x01eng\x02\x01\xFF\xFE\x00\x00a\x00\x00\x00" . pack('N', 1), 'APIC' => "\x01image/jpeg\x00\x03a" . self::JPEG]) . $this->sound(12),
        ];
        for ($i = 0; $i < 400; $i++) {
            $bytes = $whole[$i % 4];
            for ($n = mt_rand(1, 12); $n > 0; $n--) $bytes[mt_rand(0, min(strlen($bytes) - 1, 3000))] = chr(mt_rand(0, 255));
            if ($i % 5 === 0) $bytes = substr($bytes, 0, mt_rand(0, strlen($bytes)));
            $song = $this->read($bytes);
            if ($song === null) continue;
            $this->assertGreaterThanOrEqual(0, $song['duration']);
            foreach (['title', 'artist', 'album', 'lyrics'] as $key) $this->assertTrue($song[$key] === null || mb_check_encoding($song[$key], 'UTF-8'));
        }
        $this->addToAssertionCount(1);
    }

    /** @dataProvider names */
    public function testNamesOutOfFileNames(string $file, ?string $title, ?string $artist)
    {
        $this->assertSame(['title' => $title, 'artist' => $artist], AudioTags::fromName($file));
    }

    public static function names(): array
    {
        return [
            ['01. Shadmehr Aghili - Taghdir (www.site.com) 320.mp3', 'Taghdir', 'Shadmehr Aghili'],
            ['Artist_-_Song_Name_128k.mp3', 'Song Name', 'Artist'],
            ['گروه آوا - نسیم شب [Music-Site.ir].mp3', 'نسیم شب', 'گروه آوا'],
            ['Mohsen-Yeganeh-Behet-128.mp3', 'Mohsen Yeganeh Behet', null],
            ['7 rings.mp3', '7 rings', null],
            ['Mr. Big - To Be With You.m4a', 'To Be With You', 'Mr. Big'],
            ['NMusic.ir - Song.mp3', 'Song', null],
            ['C:\\Music\\My Song.MP3', 'My Song', null],
            ['track01.mp3', null, null],
        ];
    }

    public function testSiteNamesAreNoPartOfASong()
    {
        $this->assertSame('Taghdir', AudioTags::name('Taghdir | www.Some-Music.com'));
        $this->assertSame('آهنگ شب', AudioTags::name("آهنگ شب [ SiteName.Ir ]\u{200F}"));
        $this->assertSame('Song', AudioTags::name('Song @my_channel'));
        $this->assertNull(AudioTags::name('www.site.com'));
        $this->assertNull(AudioTags::name('Unknown Artist'));
        $this->assertNull(AudioTags::name(" \x00 "));
        $this->assertSame('St. Anger', AudioTags::name('St. Anger'));
        $this->assertSame('A.I. Love', AudioTags::name('A.I. Love'));
    }
}
