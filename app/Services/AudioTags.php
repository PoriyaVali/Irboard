<?php

namespace App\Services;

/**
 * What a song file says about itself: title, artist, album, lyrics and
 * picture, how long it lasts and at what bitrate.
 *
 * Read here and not in the app or the web admin, so a song added from either
 * is described the same way. MP3 (ID3v2.2 to 2.4, then ID3v1) and M4A (the
 * iTunes atoms). A length in a file is only a claim: each is checked against
 * the bytes that are there, and a field that makes no sense is left out.
 */
final class AudioTags
{
    public const MP3 = 'mp3';
    public const M4A = 'm4a';

    /** Tags and the M4A index are read into memory whole, up to this. */
    private const MAX_INDEX = 32 * 1024 * 1024;

    private const BITRATES_V1 = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];
    private const BITRATES_V2 = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
    private const RATES = [3 => [44100, 48000, 32000], 2 => [22050, 24000, 16000], 0 => [11025, 12000, 8000]];

    /** The first of the kinds ID3v1 numbered, which is what files hold. */
    private const GENRES = ['Blues', 'Classic Rock', 'Country', 'Dance', 'Disco', 'Funk', 'Grunge', 'Hip-Hop', 'Jazz', 'Metal', 'New Age', 'Oldies', 'Other', 'Pop', 'R&B', 'Rap',
        'Reggae', 'Rock', 'Techno', 'Industrial', 'Alternative', 'Ska', 'Death Metal', 'Pranks', 'Soundtrack', 'Euro-Techno', 'Ambient', 'Trip-Hop', 'Vocal', 'Jazz+Funk', 'Fusion',
        'Trance', 'Classical', 'Instrumental', 'Acid', 'House', 'Game', 'Sound Clip', 'Gospel', 'Noise', 'Alternative Rock', 'Bass', 'Soul', 'Punk', 'Space', 'Meditative',
        'Instrumental Pop', 'Instrumental Rock', 'Ethnic', 'Gothic', 'Darkwave', 'Techno-Industrial', 'Electronic', 'Pop-Folk', 'Eurodance', 'Dream', 'Southern Rock', 'Comedy'];

    /** Domains that song sites write into titles; ".me" and the like only ever after a name. */
    private const SITE = '(?:https?:\/\/)?(?:www\.)?[a-z0-9][a-z0-9-]{1,40}\.(?:com|ir|net|org|info|me|co|top|xyz|site|biz|pro|club|fun|mobi|tv|music)\b(?:\/\S*)?';

    /**
     * The song at [path], or null when it is not an MP3 or M4A sound file.
     * Texts (title, artist, album, genre, lyrics) are clean UTF-8 or null, `duration` is in milliseconds, `bitrate`
     * in kbit/s, and `picture` holds the bytes of the embedded picture.
     */
    public static function read(string $path): ?array
    {
        $file = @fopen($path, 'rb');
        if (!$file) return null;
        try {
            $size = (int)(fstat($file)['size'] ?? 0);
            $head = (string)fread($file, 12);
            if (strlen($head) < 12) return null;
            $found = substr($head, 4, 4) === 'ftyp' ? self::m4a($file, $size) : self::mp3($file, $size);
        } finally {
            fclose($file);
        }
        if ($found === null) return null;
        foreach (['title', 'artist', 'album'] as $key) $found[$key] = self::name($found[$key] ?? null);
        $found['genre'] = self::genre($found['genre'] ?? null);
        $found['lyrics'] = self::lyrics($found['lyrics'] ?? null);
        $found['picture'] = $found['picture'] ?? null;
        return $found;
    }

    /**
     * Title and artist out of a file name such as
     * "01. Artist - Song (www.site.com) 320.mp3".
     *
     * @return array{title: ?string, artist: ?string}
     */
    public static function fromName(string $name): array
    {
        $name = self::utf8($name);
        $name = preg_replace('/\.(?:mp3|m4a|aac|mp4)$/iu', '', basename(str_replace('\\', '/', $name))) ?? '';
        $name = str_replace(['_', '+'], ' ', $name);
        $name = preg_replace('/[\(\[\s\-]+(?:64|96|128|192|256|320)\s*(?:kbps|kb|k)?\s*[\)\]]?\s*$/iu', '', $name) ?? $name;
        $name = preg_replace('/^\s*\d{1,3}\s*[-.)]\s*(?=\S)/u', '', $name) ?? $name;
        $name = self::withoutSites($name);
        // Sites also write names with dashes for spaces: "Mohsen-Yeganeh-Behet".
        if (!preg_match('/\s/u', $name)) $name = str_replace('-', ' ', $name);
        $parts = preg_split('/\s+[-–—]\s+/u', $name, 2);
        if (count($parts) === 2 && self::name($parts[0]) !== null && self::name($parts[1]) !== null) {
            return ['title' => self::name($parts[1]), 'artist' => self::name($parts[0])];
        }
        return ['title' => self::name($name), 'artist' => null];
    }

    // ── Text ───────────────────────────────────────────────────────────────

    /** A title, artist or album as people read it, or null when it says nothing. */
    public static function name(?string $text): ?string
    {
        if ($text === null) return null;
        $text = self::withoutSites(self::utf8($text));
        // Control characters, and the invisible marks that change its direction.
        $text = preg_replace('/[\x{0000}-\x{001F}\x{007F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', $text) ?? '';
        $text = self::bare($text, '|~_');
        if ($text === '' || preg_match('/^(?:<?unknown>?(?: artist| album)?|untitled|track ?\d+|various artists?|no (?:title|artist))$/iu', $text)) return null;
        return mb_substr($text, 0, 160);
    }

    /**
     * [text] on one line, without the dashes, dots and [marks] around it. Not
     * trim(): that one works on bytes and would cut the last letter of "شرط".
     */
    public static function bare(string $text, string $marks = ''): string
    {
        $marks = preg_quote($marks, '/');
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        return preg_replace("/^[\\s\\-–—·•$marks]+|[\\s\\-–—·•$marks]+$/u", '', $text) ?? '';
    }

    /** The kind of music in words; old tags hold a number, as "(17)" or "17". */
    private static function genre(?string $text): ?string
    {
        if ($text !== null && preg_match('/^\s*\(?(\d{1,3})\)?\s*(.*)$/s', $text, $m)) $text = $m[2] !== '' ? $m[2] : (self::GENRES[(int)$m[1]] ?? null);
        $text = self::name($text);
        return $text === null ? null : mb_substr($text, 0, 60);
    }

    private static function lyrics(?string $text): ?string
    {
        if ($text === null) return null;
        $text = str_replace(["\r\n", "\r"], "\n", self::utf8($text));
        $text = preg_replace('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}\x{FEFF}]+/u', '', $text) ?? '';
        $text = trim(preg_replace("/\n{3,}/u", "\n\n", $text) ?? '');
        return $text === '' ? null : mb_substr($text, 0, 60000);
    }

    private static function withoutSites(string $text): string
    {
        $text = preg_replace('/[\(\[\{]\s*[^\)\]\}]*' . self::SITE . '[^\)\]\}]*[\)\]\}]/iu', ' ', $text) ?? $text;
        $text = preg_replace('/(?<![\w@.-])' . self::SITE . '/iu', ' ', $text) ?? $text;
        $text = preg_replace('/(?<!\S)@[a-z0-9_.]{4,40}\b/iu', ' ', $text) ?? $text;
        return trim($text);
    }

    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : self::oneByte($text);
    }

    /**
     * Text of one byte per letter. Files made in Iran often hold Windows-1256
     * there, whatever the tag claims; European names have few letters outside
     * ASCII, Persian ones have little else.
     */
    private static function oneByte(string $bytes): string
    {
        if (!preg_match('/[\x80-\xFF]/', $bytes)) return $bytes;
        if (mb_check_encoding($bytes, 'UTF-8')) return $bytes;
        if (self::mostlyHigh($bytes)) {
            $persian = @iconv('CP1256', 'UTF-8//IGNORE', $bytes);
            // That code page has only the Arabic forms of two Persian letters.
            if (is_string($persian) && preg_match_all('/\p{Arabic}/u', $persian) >= 2) return str_replace(['ي', 'ك'], ['ی', 'ک'], $persian);
        }
        return mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    private static function mostlyHigh(string $bytes): bool
    {
        $high = preg_match_all('/[\x80-\xFF]/', $bytes);
        return $high >= 2 && $high >= preg_match_all('/[A-Za-z]/', $bytes);
    }

    /**
     * Persian that some program once read as Western text and saved again
     * ("ÔÈ" for "شب"): the letters are back to bytes, and read properly.
     */
    private static function repaired(string $text): string
    {
        if (!preg_match('/[\x{0080}-\x{00FF}]/u', $text) || preg_match('/[^\x{0000}-\x{00FF}\x{0152}\x{0153}\x{0160}\x{0161}\x{0178}\x{017D}\x{017E}\x{0192}\x{02C6}\x{02DC}\x{2013}-\x{203A}\x{20AC}\x{2122}]/u', $text)) return $text;
        $bytes = @iconv('UTF-8', 'CP1252//IGNORE', $text);
        return is_string($bytes) && self::mostlyHigh($bytes) ? self::oneByte($bytes) : $text;
    }

    // ── MP3 ────────────────────────────────────────────────────────────────

    private static function mp3($file, int $size): ?array
    {
        $found = [];
        $start = 0;
        // Some files carry two tags in a row; the first that names the song wins.
        for ($i = 0; $i < 4; $i++) {
            fseek($file, $start);
            $header = (string)fread($file, 10);
            if (strlen($header) < 10 || substr($header, 0, 3) !== 'ID3') break;
            $length = self::syncSafe(substr($header, 6, 4));
            if ($length === null) break;
            $whole = 10 + $length + ((ord($header[5]) & 0x10) ? 10 : 0);
            if ($length > 0 && $length <= self::MAX_INDEX && $start + 10 + $length <= $size) {
                $found += self::id3((string)stream_get_contents($file, $length), ord($header[3]), ord($header[5]));
            }
            $start += $whole;
        }
        $sound = self::frames($file, $start, $size);
        if ($sound === null) return null;
        $found += self::id3v1($file, $size);
        return $found + $sound + ['format' => self::MP3];
    }

    /** Seven bits a byte, so that a length can never look like the start of a frame. */
    private static function syncSafe(string $bytes): ?int
    {
        $value = 0;
        for ($i = 0; $i < 4; $i++) {
            $byte = ord($bytes[$i] ?? "\xFF");
            if ($byte & 0x80) return null;
            $value = ($value << 7) | $byte;
        }
        return $value;
    }

    private static function id3(string $tag, int $version, int $flags): array
    {
        if ($version < 2 || $version > 4) return [];
        if (($flags & 0x80) && $version < 4) $tag = str_replace("\xFF\x00", "\xFF", $tag);
        $at = 0;
        if ($flags & 0x40) { // extended header (in 2.2 the flag means a compression nobody defined)
            if ($version === 2 || strlen($tag) < 4) return [];
            $at = $version === 3 ? 4 + unpack('N', $tag)[1] : (int)self::syncSafe(substr($tag, 0, 4));
        }
        $texts = ['TIT2' => 'title', 'TT2' => 'title', 'TPE1' => 'artist', 'TP1' => 'artist', 'TALB' => 'album', 'TAL' => 'album', 'TCON' => 'genre', 'TCO' => 'genre'];
        $found = [];
        $timed = null;
        $pictures = [];
        $end = strlen($tag);
        while ($at >= 0 && $at < $end) {
            $frame = self::id3Frame($tag, $at, $version);
            if ($frame === null) break;
            [$id, $body, $at] = $frame;
            if ($body === null || $body === '') continue;
            if (isset($texts[$id])) {
                $text = self::id3Text($body[0], substr($body, 1));
                if ($text !== '') $found[$texts[$id]] = $found[$texts[$id]] ?? $text;
            } elseif (($id === 'APIC' || $id === 'PIC') && count($pictures) < 8) {
                $picture = self::id3Picture($body, $id === 'PIC');
                if ($picture) $pictures[] = $picture;
            } elseif (($id === 'USLT' || $id === 'ULT') && strlen($body) > 4) {
                [, $text] = self::id3Pair($body[0], substr($body, 4));
                $text = trim(self::id3Text($body[0], $text));
                if ($text !== '') $found['lyrics'] = $found['lyrics'] ?? $text;
            } elseif (($id === 'TXXX' || $id === 'TXX') && strlen($body) > 2) {
                // Lyrics from programs that keep them in a field of their own.
                [$field, $text] = self::id3Pair($body[0], substr($body, 1));
                $text = trim(self::id3Text($body[0], $text));
                if ($text !== '' && preg_match('/^(?:uslt|(?:unsynced ?)?lyrics(?:-[a-z]{3})?)$/i', trim(self::id3Text($body[0], $field)))) $found['lyrics'] = $found['lyrics'] ?? $text;
            } elseif (($id === 'SYLT' || $id === 'SLT') && strlen($body) > 6 && ord($body[4]) === 2) {
                $timed = $timed ?? self::id3TimedLyrics($body);
            }
        }
        if ($timed !== null) $found['lyrics'] = $timed;
        // The front cover, or whatever picture there is.
        foreach ($pictures as [$kind, $bytes]) {
            if ($kind === 3 || !isset($found['picture'])) $found['picture'] = $bytes;
            if ($kind === 3) break;
        }
        return $found;
    }

    /** One frame as [id, body or null, where the next begins], or null at the end of the tag. */
    private static function id3Frame(string $tag, int $at, int $version): ?array
    {
        $end = strlen($tag);
        if ($version === 2) {
            if ($at + 6 > $end) return null;
            $id = substr($tag, $at, 3);
            if (!preg_match('/^[A-Z0-9]{3}$/', $id)) return null;
            $length = unpack('N', "\x00" . substr($tag, $at + 3, 3))[1];
            if ($at + 6 + $length > $end) return null;
            return [$id, substr($tag, $at + 6, $length), $at + 6 + $length];
        }
        if ($at + 10 > $end) return null;
        $id = substr($tag, $at, 4);
        if (!preg_match('/^[A-Z0-9]{4}$/', $id)) return null;
        $raw = substr($tag, $at + 4, 4);
        $length = unpack('N', $raw)[1];
        if ($version === 4) {
            $safe = self::syncSafe($raw);
            // iTunes wrote plain numbers here for years: the reading that lands
            // on another frame, or on the end of the tag, is the right one.
            $lands = function (?int $n) use ($tag, $at, $end): bool {
                if ($n === null || $at + 10 + $n > $end) return false;
                $next = substr($tag, $at + 10 + $n, 4);
                return $next === '' || $next[0] === "\x00" || preg_match('/^[A-Z0-9]{4}$/', $next) === 1;
            };
            if ($safe !== null && ($safe === $length || $lands($safe) || !$lands($length))) $length = $safe;
        }
        if ($length < 0 || $at + 10 + $length > $end) return null;
        $next = $at + 10 + $length;
        $body = substr($tag, $at + 10, $length);
        $how = ord($tag[$at + 9]);
        if ($version === 3) {
            if ($how & 0x40) return [$id, null, $next]; // encrypted
            $skip = (($how & 0x80) ? 4 : 0) + (($how & 0x20) ? 1 : 0);
            $packed = (bool)($how & 0x80);
        } else {
            if ($how & 0x04) return [$id, null, $next];
            $skip = (($how & 0x40) ? 1 : 0) + (($how & 0x01) ? 4 : 0);
            $packed = (bool)($how & 0x08);
        }
        $body = substr($body, $skip);
        if ($version === 4 && ($how & 0x02)) $body = str_replace("\xFF\x00", "\xFF", $body);
        if ($packed) {
            $body = @gzuncompress($body, self::MAX_INDEX);
            if ($body === false) $body = null;
        }
        return [$id, $body, $next];
    }

    /** The text in [bytes], encoded as the frame's first byte says. */
    private static function id3Text(string $encoding, string $bytes): string
    {
        switch (ord($encoding)) {
            case 1:
                $order = substr($bytes, 0, 2);
                if ($order === "\xFE\xFF") $text = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
                else $text = mb_convert_encoding($order === "\xFF\xFE" ? substr($bytes, 2) : $bytes, 'UTF-8', 'UTF-16LE');
                // Each value of a list may begin with a mark of its own.
                $text = self::repaired(str_replace(["\u{FEFF}", "\u{FFFE}"], '', $text));
                break;
            case 2:
                $text = self::repaired(mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE'));
                break;
            case 3:
                $text = self::repaired(self::utf8($bytes));
                break;
            default:
                $text = self::oneByte($bytes);
        }
        // Several values are separated by a zero: "Artist A, Artist B".
        return implode(', ', array_values(array_filter(array_map('trim', explode("\x00", $text)), fn ($v) => $v !== '')));
    }

    /** [bytes] split after its first text: [that text's bytes, the rest]. */
    private static function id3Pair(string $encoding, string $bytes): array
    {
        if (ord($encoding) !== 1 && ord($encoding) !== 2) {
            $at = strpos($bytes, "\x00");
            return $at === false ? ['', $bytes] : [substr($bytes, 0, $at), substr($bytes, $at + 1)];
        }
        $end = strlen($bytes) - 1;
        for ($i = 0; $i < $end; $i += 2) {
            if ($bytes[$i] === "\x00" && $bytes[$i + 1] === "\x00") return [substr($bytes, 0, $i), substr($bytes, $i + 2)];
        }
        return ['', $bytes];
    }

    /** @return array{0: int, 1: string}|null the kind of picture and its bytes */
    private static function id3Picture(string $body, bool $old): ?array
    {
        if ($old) {
            if (strlen($body) < 6) return null;
            $rest = substr($body, 4);
        } else {
            $at = strpos($body, "\x00", 1);
            if ($at === false || $at > 64) return null;
            if (substr($body, 1, $at - 1) === '-->') return null; // a link, not a picture
            $rest = substr($body, $at + 1);
        }
        if (strlen($rest) < 3) return null;
        [, $bytes] = self::id3Pair($body[0], substr($rest, 1));
        // Some programs write the description's end in the wrong width.
        foreach ([$bytes, ltrim($bytes, "\x00"), substr($rest, 2)] as $try) {
            if (self::isPicture($try)) return [ord($rest[0]), $try];
        }
        return null;
    }

    private static function isPicture(string $bytes): bool
    {
        return strncmp($bytes, "\xFF\xD8\xFF", 3) === 0 || strncmp($bytes, "\x89PNG", 4) === 0
            || (strncmp($bytes, 'RIFF', 4) === 0 && substr($bytes, 8, 4) === 'WEBP');
    }

    /** Lyrics with times, as LRC lines. */
    private static function id3TimedLyrics(string $body): ?string
    {
        [, $rest] = self::id3Pair($body[0], substr($body, 6));
        $lines = [];
        while (strlen($rest) > 4 && count($lines) < 2000) {
            [$text, $after] = self::id3Pair($body[0], $rest);
            if (strlen($after) < 4 || $after === $rest) break;
            $at = unpack('N', $after)[1];
            $rest = substr($after, 4);
            $text = trim(self::id3Text($body[0], $text));
            $lines[] = [$at, $text];
        }
        if (count($lines) < 2) return null;
        usort($lines, fn ($a, $b) => $a[0] <=> $b[0]);
        return implode("\n", array_map(fn ($l) => sprintf('[%02d:%02d.%02d]%s', intdiv($l[0], 60000), intdiv($l[0], 1000) % 60, intdiv($l[0] % 1000, 10), $l[1]), $lines));
    }

    private static function id3v1($file, int $size): array
    {
        if ($size < 128) return [];
        fseek($file, $size - 128);
        $tag = (string)fread($file, 128);
        if (strlen($tag) < 128 || substr($tag, 0, 3) !== 'TAG') return [];
        $found = [];
        foreach (['title' => 3, 'artist' => 33, 'album' => 63] as $key => $at) {
            $text = trim(self::oneByte(rtrim(explode("\x00", substr($tag, $at, 30), 2)[0])));
            if ($text !== '') $found[$key] = $text;
        }
        // 0 ("Blues") is also what programs write that know no kind.
        if (ord($tag[127]) > 0 && isset(self::GENRES[ord($tag[127])])) $found['genre'] = self::GENRES[ord($tag[127])];
        return $found;
    }

    /**
     * How long the sound lasts, by walking its frames from [start] to the
     * end. A header that states the length is not believed: a file that lost
     * its end would show a length nobody can reach.
     */
    private static function frames($file, int $start, int $size): ?array
    {
        $at = $start;
        $buffer = '';
        $from = 0; // where in the file the buffer begins
        $header = function (int $at) use ($file, &$buffer, &$from): ?array {
            if ($at < $from || $at + 4 > $from + strlen($buffer)) {
                fseek($file, $at);
                $buffer = (string)fread($file, 262144);
                $from = $at;
                if (strlen($buffer) < 4) return null;
            }
            return self::frame(substr($buffer, $at - $from, 4));
        };
        $count = 0;
        $bytes = 0;
        $time = 0.0;
        $missed = 0;
        while ($at + 4 <= $size) {
            $frame = $header($at);
            // The first frame counts only when others follow it: any two bytes
            // can look like the start of one.
            if ($frame && $count === 0) {
                $second = $at + $frame[0] + 4 <= $size ? $header($at + $frame[0]) : null;
                $third = $second && $at + $frame[0] + $second[0] + 4 <= $size ? $header($at + $frame[0] + $second[0]) : null;
                if (!$third || $second[2] !== $frame[2] || $third[2] !== $frame[2]) $frame = null;
            }
            if ($frame === null) {
                $at++;
                // Junk between the tag and the sound, or in the middle of it.
                if (++$missed > ($count === 0 ? 1048576 : 131072)) break;
                continue;
            }
            $missed = 0;
            $count++;
            $bytes += $frame[0];
            $time += $frame[1] / $frame[2];
            $at += $frame[0];
        }
        if ($count < 10 || $time <= 0) return null;
        return ['duration' => (int)round($time * 1000), 'bitrate' => (int)round($bytes * 8 / $time / 1000)];
    }

    /** A Layer III frame header as [length in bytes, samples, samples a second]. */
    private static function frame(string $bytes): ?array
    {
        if (strlen($bytes) < 4 || $bytes[0] !== "\xFF") return null;
        $b = ord($bytes[1]);
        $c = ord($bytes[2]);
        if (($b & 0xE0) !== 0xE0 || (($b >> 1) & 3) !== 1) return null;
        $version = ($b >> 3) & 3;
        $rate = self::RATES[$version][($c >> 2) & 3] ?? null;
        $kbps = ($version === 3 ? self::BITRATES_V1 : self::BITRATES_V2)[$c >> 4] ?? 0;
        if (!$rate || !$kbps) return null;
        $samples = $version === 3 ? 1152 : 576;
        return [intdiv($samples / 8 * $kbps * 1000, $rate) + (($c >> 1) & 1), $samples, $rate];
    }

    // ── M4A ────────────────────────────────────────────────────────────────

    private static function m4a($file, int $size): ?array
    {
        $at = 0;
        $moov = null;
        $bytes = 0;
        $pieces = [];
        for ($i = 0; $at + 8 <= $size && $i < 100000; $i++) {
            fseek($file, $at);
            $head = (string)fread($file, 16);
            if (strlen($head) < 8) break;
            [$length, $skip] = self::atomSize($head, $size - $at);
            if ($length < $skip) break;
            $type = substr($head, 4, 4);
            if ($type === 'mdat') $bytes += min($length, $size - $at) - $skip;
            if (($type === 'moov' && $moov === null) || $type === 'moof') {
                if ($length > self::MAX_INDEX || $at + $length > $size) break;
                fseek($file, $at + $skip);
                $body = $length > $skip ? (string)stream_get_contents($file, $length - $skip) : '';
                if ($type === 'moov') $moov = $body;
                else $pieces[] = $body;
            }
            $at += $length;
        }
        if ($moov === null) return null;

        $duration = 0;
        $sound = false;
        foreach (self::atoms($moov) as [$type, $body]) {
            if ($type !== 'trak') continue;
            $media = self::atom($body, 'mdia');
            if (substr((string)self::atom($media, 'hdlr'), 8, 4) !== 'soun') continue;
            $kinds = (string)self::atom(self::atom(self::atom($media, 'minf'), 'stbl'), 'stsd');
            // Apple Lossless and the protected songs of the old store play on
            // few phones; AAC plays on all of them.
            if (substr($kinds, 12, 4) !== 'mp4a') continue;
            $sound = true;
            $clock = self::atom($media, 'mdhd');
            $duration = max($duration, self::atomTime($clock));
            // A file made of fragments, as videos are split for the web, says
            // zero up front: its length is that of the fragments together.
            if ($duration === 0 && $pieces) $duration = self::pieces($pieces, $moov, (string)self::atom($body, 'tkhd'), (string)$clock);
        }
        if (!$sound) return null;
        if ($duration <= 0) $duration = self::atomTime(self::atom($moov, 'mvhd'));

        $found = ['format' => self::M4A, 'duration' => $duration, 'bitrate' => $duration > 0 ? (int)round($bytes * 8 / $duration) : 0];
        $meta = self::atom(self::atom($moov, 'udta'), 'meta');
        // "meta" has four bytes of its own before its atoms; QuickTime's has not.
        $list = self::atom(substr((string)$meta, 4), 'ilst') ?? self::atom($meta, 'ilst');
        $texts = ["\xA9nam" => 'title', "\xA9ART" => 'artist', "\xA9alb" => 'album', "\xA9lyr" => 'lyrics', 'aART' => 'band', "\xA9gen" => 'genre'];
        foreach (self::atoms((string)$list) as [$type, $body]) {
            if (!isset($texts[$type]) && $type !== 'covr') continue;
            foreach (self::atoms($body) as [$kind, $data]) {
                if ($kind !== 'data' || strlen($data) <= 8) continue;
                $value = substr($data, 8);
                if ($type === 'covr') {
                    if (!isset($found['picture']) && self::isPicture($value)) $found['picture'] = $value;
                } else {
                    $text = trim(self::repaired(self::utf8($value)));
                    if ($text !== '') $found[$texts[$type]] = $found[$texts[$type]] ?? $text;
                }
            }
        }
        if (!isset($found['artist']) && isset($found['band'])) $found['artist'] = $found['band'];
        unset($found['band']);
        return $found;
    }

    /** @return array{0: int, 1: int} an atom's whole length and the length of its header */
    private static function atomSize(string $head, int $left): array
    {
        $length = unpack('N', $head)[1];
        if ($length === 1) return strlen($head) < 16 ? [0, 16] : [(int)unpack('J', substr($head, 8, 8))[1], 16];
        return [$length === 0 ? $left : $length, 8];
    }

    /** @return iterable<array{0: string, 1: string}> the atoms inside [bytes] as [type, body] */
    private static function atoms(string $bytes): iterable
    {
        $at = 0;
        $end = strlen($bytes);
        while ($at + 8 <= $end) {
            [$length, $skip] = self::atomSize(substr($bytes, $at, 16), $end - $at);
            if ($length < $skip || $at + $length > $end) return;
            yield [substr($bytes, $at + 4, 4), (string)substr($bytes, $at + $skip, $length - $skip)];
            $at += $length;
        }
    }

    private static function atom(?string $bytes, string $type): ?string
    {
        foreach (self::atoms((string)$bytes) as [$name, $body]) if ($name === $type) return $body;
        return null;
    }

    /** The length of a track's fragments ("moof" atoms) together, in milliseconds. */
    private static function pieces(array $pieces, string $moov, string $tkhd, string $mdhd): int
    {
        if (strlen($tkhd) < 24 || strlen($mdhd) < 24) return 0;
        $track = unpack('N', substr($tkhd, ord($tkhd[0]) === 1 ? 20 : 12, 4))[1];
        $scale = unpack('N', substr($mdhd, ord($mdhd[0]) === 1 ? 20 : 12, 4))[1];
        if ($scale <= 0) return 0;
        $usual = 0;
        foreach (self::atoms((string)self::atom($moov, 'mvex')) as [$type, $body]) {
            if ($type === 'trex' && strlen($body) >= 16 && unpack('N', substr($body, 4, 4))[1] === $track) $usual = unpack('N', substr($body, 12, 4))[1];
        }
        $total = 0;
        foreach ($pieces as $piece) {
            foreach (self::atoms($piece) as [$type, $traf]) {
                $head = $type === 'traf' ? (string)self::atom($traf, 'tfhd') : '';
                if (strlen($head) < 8 || unpack('N', substr($head, 4, 4))[1] !== $track) continue;
                $flags = unpack('N', $head)[1] & 0xFFFFFF;
                $at = 8 + (($flags & 1) ? 8 : 0) + (($flags & 2) ? 4 : 0);
                $each = ($flags & 8) && strlen($head) >= $at + 4 ? unpack('N', substr($head, $at, 4))[1] : $usual;
                foreach (self::atoms($traf) as [$kind, $run]) {
                    if ($kind !== 'trun' || strlen($run) < 8) continue;
                    [, $flags, $count] = unpack('N2', $run);
                    if (!($flags & 0x100)) {
                        $total += $count * $each;
                        continue;
                    }
                    $at = 8 + (($flags & 1) ? 4 : 0) + (($flags & 4) ? 4 : 0);
                    $step = 4 * (1 + (($flags & 0x200) ? 1 : 0) + (($flags & 0x400) ? 1 : 0) + (($flags & 0x800) ? 1 : 0));
                    for ($i = 0; $i < $count && $at + 4 <= strlen($run); $i++, $at += $step) $total += unpack('N', substr($run, $at, 4))[1];
                }
            }
        }
        $time = $total / $scale * 1000;
        return $time < 86400000 ? (int)round($time) : 0;
    }

    /** The length in a "mdhd" or "mvhd" atom, in milliseconds. */
    private static function atomTime(?string $body): int
    {
        $long = $body !== null && $body !== '' && ord($body[0]) === 1;
        if ($body === null || strlen($body) < ($long ? 32 : 20)) return 0;
        $scale = unpack('N', substr($body, $long ? 20 : 12, 4))[1];
        $length = $long ? unpack('J', substr($body, 24, 8))[1] : unpack('N', substr($body, 16, 4))[1];
        if ($scale <= 0 || $length <= 0 || $length === 0xFFFFFFFF) return 0;
        $time = $length / $scale * 1000;
        return $time < 86400000 ? (int)round($time) : 0;
    }
}
