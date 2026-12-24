<?php

namespace App\Services\Agent;

use App\Services\AudioTags;

/**
 * Names of songs as sites write them ("دانلود آهنگ جدید فلانی به نام فلان
 * با کیفیت ۳۲۰ + متن"), taken apart into singer and song; and whether two
 * names mean the same song.
 */
final class SongNames
{
    private const SONG = '(?:آهنگ|اهنگ|موزیک|ترانه|تک ?آهنگ|موزیک ?ویدیو|قطعه|نماهنگ|song|music|track|mp3)';

    /** Praise and dates that stand between "دانلود آهنگ" and the name. */
    private const PRAISE = '(?:های|ی|جدید(?:ترین)?|تازه|زیبا(?:ی)?|شنیدنی|شاد|غمگین|عاشقانه|احساسی|قدیمی|خاطره ?انگیز|معروف|محبوب|پرطرفدار|فوق ?العاده|بسیار|دلنشین|سوزناک|ریتمیک|کامل|اصلی|ایرانی|فارسی|رایگان|new|latest|free)';

    /** From here on a page's title is about the page: quality, lyrics, the site. */
    private const TAIL = '/(?<=\S)\s*(?:[(\[|»•+]|[-–—]\s*(?=(?:کیفیت|320|128|mp3)))?\s*(?:همراه (?:با )?متن|با متن|به همراه|\+?\s*متن (?:آهنگ|ترانه|کامل)|و متن|با (?:دو )?کیفیت|کیفیت (?:اصلی|عالی|بالا|320|128)|با لینک|لینک مستقیم|با پخش|و پخش|پخش آنلاین|دانلود رایگان|320 ?kbps|128 ?kbps|(?<!\d)320(?!\d)|(?<!\d)128(?!\d)|mp3|m4a|with (?:text|lyrics)|lyrics?\b|free download|direct link|high quality).*$/iu';

    /** Other spellings of the same thing in names. */
    private const SAME = ['ي' => 'ی', 'ك' => 'ک', 'ى' => 'ی', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ؤ' => 'و', 'ئ' => 'ی', 'ء' => ''];

    private const DIGITS = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

    /** Words that say nothing about which song it is. */
    private const EMPTY = ['دانلود', 'اهنگ', 'موزیک', 'ترانه', 'جدید', 'تک', 'به', 'نام', 'بنام', 'از', 'با', 'صدای', 'کیفیت', 'متن', 'و', 'همراه', 'پخش', 'انلاین', 'خواننده',
        'download', 'song', 'music', 'mp3', 'new', 'by', 'the', 'a', 'and', 'ft', 'feat', '320', '128', 'official', 'audio', 'video'];

    /**
     * Singer and song in a page's title. `sure` is false when the words could
     * be taken apart in another way. [singers] are names known from elsewhere:
     * the library and the page's own categories.
     *
     * @return array{title: ?string, artist: ?string, sure: bool}
     */
    public static function fromTitle(string $text, array $singers = []): array
    {
        $text = trim(strtr(WebPage::line($text), ["\u{200C}\u{200C}" => "\u{200C}", '|' => ' | ']));
        $text = strtr($text, self::DIGITS);
        // «Name» is a quotation; a lone » separates, as in "Home » Music".
        $text = preg_replace('/«\s*([^«»]+?)\s*»/u', '"$1"', $text) ?? $text;
        // "Nostalgia: download the song ..."
        $text = preg_replace('/^.{1,30}?[:–-]\s*(?=(?:دانلود|پخش)\s)/u', '', $text) ?? $text;
        // The end first: what follows the name is about the page.
        $text = preg_replace(self::TAIL, '', $text) ?? $text;
        $text = preg_replace('/\s*[|»•].*$/u', '', $text) ?? $text;
        $before = $text;
        $text = preg_replace('/^متن\s+(?=' . self::SONG . '\s)/iu', '', $text) ?? $text;
        $text = preg_replace('/^(?:متن (?:و )?|پخش (?:آنلاین )?(?:و )?|معرفی )?(?:دانلود|download)(?: (?:و|and) (?:پخش|play)(?: آنلاین)?)?(?: فول ?آلبوم)?\s+/iu', '', $text) ?? $text;
        $remix = false;
        $text = preg_replace('/^(?:ریمیکس|remix)\s+(?:' . self::SONG . '\s+)?/iu', '', $text, 1, $remix) ?? $text;
        $text = preg_replace('/^' . self::SONG . '(?:\s+(?:' . self::PRAISE . '|و)(?=\s))*\s+/iu', '', $text) ?? $text;
        $text = preg_replace('/^(?:' . self::PRAISE . '\s+)+' . self::SONG . '\s+/iu', '', $text) ?? $text;
        // "(the song) of Sara called Delbar"
        $text = preg_replace('/^(?:از|by)\s+(?=.+\s(?:به نام|بنام|به اسم|با نام|called|named|titled)\s)/iu', '', $text) ?? $text;
        $offered = $text !== $before;
        $text = AudioTags::bare($text, ':،,."\'');
        if ($text === '') return ['title' => null, 'artist' => null, 'sure' => false];
        $found = self::apart($text, $singers, $offered);
        if ($remix && $found['title'] !== null) $found['title'] .= ' (ریمیکس)';
        return $found;
    }

    private static function apart(string $text, array $singers, bool $offered): array
    {
        if (preg_match('/^(?<artist>.+?)\s*[«"]?\s*\b(?:به ?نام|بنام|به اسم|با نام|با عنوان|تحت عنوان|به عنوان|called|titled|named)\b\s*[:«"]?\s*(?<title>.+)$/iu', $text, $m)) {
            return self::pair($m['artist'], $m['title'], true);
        }
        if (preg_match('/^(?<title>.+?)\s+(?:با صدای|با اجرای|با خوانندگی|از خواننده)\s+(?<artist>.+)$/iu', $text, $m)) {
            return self::pair($m['artist'], $m['title'], true);
        }
        $known = self::known($text, $singers);
        if (preg_match('/^(?<a>.+?)\s+[-–—]\s+(?<b>.+)$/u', $text, $m) || preg_match('/^(?<a>[^"]+?)\s*"(?<b>[^"]+)"$/u', $text, $m)) {
            // "Song - Singer" exists too; a known singer decides.
            if ($known !== null && self::key($known) === self::key($m['b'])) return self::pair($m['b'], $m['a'], true);
            return self::pair($m['a'], $m['b'], true);
        }
        if ($known !== null) {
            // Whole words in, whole words out: the rest is the song.
            $rest = self::without($text, $known);
            $rest = trim(preg_replace('/^(?:از|by)\s+|\s+(?:از|by)$/iu', '', $rest) ?? $rest, ' "');
            if ($rest !== '') return self::pair($known, $rest, true);
        }
        if (preg_match('/^(?<title>.+)\s+by\s+(?<artist>\S+(?:\s+\S+){0,3})$/iu', $text, $m)) {
            return self::pair($m['artist'], $m['title'], true);
        }
        // "... از ..." alone decides nothing: it is a word of many songs.
        return ['title' => $offered || mb_strlen($text) <= 60 ? AudioTags::name(AudioTags::bare($text, '"')) : null, 'artist' => null, 'sure' => false];
    }

    private static function pair(string $artist, string $title, bool $sure): array
    {
        $clean = fn (string $s) => AudioTags::name(AudioTags::bare($s, ':،,."\'«»'));
        return ['title' => $clean($title), 'artist' => $clean($artist), 'sure' => $sure && $clean($title) !== null && $clean($artist) !== null];
    }

    /** The longest name among [singers] that [text] starts or ends with. */
    private static function known(string $text, array $singers): ?string
    {
        $words = ' ' . implode(' ', self::words($text, false)) . ' ';
        $best = null;
        foreach ($singers as $singer) {
            $name = implode(' ', self::words((string)$singer, false));
            if (mb_strlen($name) < 3) continue;
            $starts = strncmp($words, " $name ", strlen($name) + 2) === 0;
            $ends = substr($words, -strlen($name) - 2) === " $name ";
            if (($starts || $ends) && ($best === null || mb_strlen($singer) > mb_strlen($best))) $best = (string)$singer;
        }
        return $best;
    }

    /** [text] with the words of [name] taken from its start or end. */
    private static function without(string $text, string $name): string
    {
        $all = preg_split('/\s+/u', trim($text)) ?: [];
        $count = count(preg_split('/\s+/u', trim($name)) ?: []);
        $key = self::key($name);
        foreach ([$count, $count + 1, $count - 1] as $n) {
            if ($n < 1 || $n >= count($all)) continue;
            if (self::key(implode(' ', array_slice($all, 0, $n))) === $key) return implode(' ', array_slice($all, $n));
            if (self::key(implode(' ', array_slice($all, -$n))) === $key) return implode(' ', array_slice($all, 0, -$n));
        }
        return '';
    }

    // ── Comparing ──────────────────────────────────────────────────────────

    /** Lower case, one spelling, no marks: "بهتْ قول مي‌دم" and "بهت قول میدم" alike. */
    public static function plain(string $text): string
    {
        $text = mb_strtolower(strtr($text, self::SAME + self::DIGITS + ["\u{200C}" => '', "\u{0640}" => '']));
        $text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{0300}-\x{036F}]+/u', '', $text) ?? $text;
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');
    }

    /** @return string[] */
    public static function words(string $text, bool $telling = true): array
    {
        $words = array_values(array_filter(explode(' ', self::plain($text)), fn ($w) => $w !== ''));
        if (!$telling) return $words;
        $left = array_values(array_diff($words, self::EMPTY));
        return $left ?: $words;
    }

    /** What two spellings of one name have in common; spaces do not count. */
    public static function key(?string $name): string
    {
        $name = preg_replace('/[\(\[]?\s*\b(?:ft|feat|featuring|with|و|همراهی)\b\.?\s.*$/iu', '', (string)$name) ?? (string)$name;
        return str_replace(' ', '', self::plain($name));
    }

    /**
     * Whether two songs are the same one. Lengths are in milliseconds, 0 when
     * not known. A remix or a live recording is another song.
     */
    public static function same(?string $artist, ?string $title, int $length, ?string $otherArtist, ?string $otherTitle, int $otherLength): bool
    {
        [$a, $b] = [self::plain((string)$title), self::plain((string)$otherTitle)];
        if ($a === '' || $b === '') return false;
        foreach (['remix', 'ریمیکس', 'live', 'اجرای زنده', 'acoustic', 'اکوستیک', 'instrumental', 'بی کلام', 'بیکلام', 'slowed', 'cover', 'کاور', 'demo', 'version', 'نسخه', 'ورژن'] as $kind) {
            if ((strpos($a, $kind) !== false) !== (strpos($b, $kind) !== false)) return false;
        }
        $near = $length > 0 && $otherLength > 0 ? abs($length - $otherLength) : null;
        [$one, $two] = [self::key($title), self::key($otherTitle)];
        [$by, $of] = [self::key($artist), self::key($otherArtist)];
        $singers = $by === '' || $of === '' ? null : ($by === $of || strpos($by, $of) !== false || strpos($of, $by) !== false || self::close($by, $of) >= 0.85);
        if ($singers === false) return false;
        if ($one === $two) return $singers === true ? $near === null || $near < 25000 : $near !== null && $near < 2500;
        return $singers === true && $near !== null && $near < 2500 && self::close($one, $two) >= 0.8;
    }

    /** How much of the shorter way from one text to the other is already gone, 0 to 1. */
    private static function close(string $a, string $b): float
    {
        $a = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY);
        $b = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY);
        [$n, $m] = [count($a), count($b)];
        if (!$n || !$m || $n > 200 || $m > 200) return 0.0;
        $row = range(0, $m);
        for ($i = 1; $i <= $n; $i++) {
            $corner = $row[0];
            $row[0] = $i;
            for ($j = 1; $j <= $m; $j++) {
                $next = min($row[$j] + 1, $row[$j - 1] + 1, $corner + ($a[$i - 1] === $b[$j - 1] ? 0 : 1));
                $corner = $row[$j];
                $row[$j] = $next;
            }
        }
        return 1 - $row[$m] / max($n, $m);
    }

    /** How well [found] answers a search for [wanted]: the share of the wanted words it has. */
    public static function answers(string $wanted, string $found): float
    {
        $want = array_unique(self::words($wanted));
        if (!$want) return 0.0;
        $have = self::words($found, false);
        $joined = implode('', $have);
        $hits = 0;
        foreach ($want as $word) {
            if (in_array($word, $have, true) || (mb_strlen($word) >= 4 && strpos($joined, $word) !== false)) $hits++;
        }
        return $hits / count($want);
    }

    /** One line of a list: "Artist - Song", "Song", with a number or bullet before it. */
    public static function wanted(string $line): array
    {
        $line = trim(preg_replace('/^\s*(?:[\d۰-۹]{1,3}\s*[-.)ـ]|[-*•–])\s*/u', '', WebPage::line($line)) ?? $line);
        $read = self::fromTitle($line);
        return ['text' => $line, 'title' => $read['title'], 'artist' => $read['artist']];
    }
}
