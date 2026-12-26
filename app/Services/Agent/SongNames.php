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
    private const SONG = '(?:آهنگ|اهنگ|موزیک|ترانه|تک[\x{200C} ]?آهنگ|موزیک[\x{200C} ]?ویدیو|قطعه|نماهنگ|مداحی|نوحه|پادکست|آلبوم|song|music|track|mp3|single|audio)';

    /** Praise and dates that stand between "دانلود آهنگ" and the name. */
    private const PRAISE = '(?:های|ی|جدید(?:ترین)?|تازه|زیبا(?:ی)?|شنیدنی|شاد|غمگین|عاشقانه|احساسی|قدیمی|خاطره[\x{200C} ]?انگیز|معروف|محبوب|پرطرفدار|فوق[\x{200C} ]?العاده|بسیار|دلنشین|سوزناک|ریتمیک|کامل|اصلی|ایرانی|فارسی|خارجی|ترکی|عربی|رایگان|نوستالژی|پرانرژی|new|latest|free|full)';

    /** From here on a page's title is about the page: quality, lyrics, the site. */
    private const TAIL = '/(?<=\S)\s*(?:[(\[|»•+]|[-–—]\s*(?=(?:کیفیت|320|128|mp3|official|lyric|visualizer|audio|موزیکدل|موزیکفا|موزیک فا|بیاتوموزیک|نیک موزیک|موزیکو|آپ موزیک)))?\s*(?:همراه (?:با )?متن|با متن|به[\x{200C} ]?همراه|\+?\s*متن (?:آهنگ|ترانه|کامل)|و متن|با (?:دو )?کیفیت|کیفیت (?:اصلی|عالی|بالا|320|128)|با لینک|لینک مستقیم|با پخش|و پخش|پخش آنلاین|دانلود رایگان|ترند\s+(?:معروف\s+)?اینستا(?:گرام)?|با\s+ریمیکس|اصلی\s*\+\s*ریمیکس|تمام\s+(?:اجراها|ورژن[\x{200C} ]?ها)|\+\s*(?:ترجمه\s*فارسی|موزیک[\x{200C} ]?ویدیو|ریمیکس(?:\s+هوش\s+مصنوعی)?)|320 ?kbps|128 ?kbps|(?<!\d)320(?!\d)|(?<!\d)128(?!\d)|mp3(?:\s+download)?|download\s+mp3|free\s+mp3|m4a|with (?:text|lyrics)|lyrics?\b|free download|direct link|high quality|official\s+(?:audio|music\s+video|video|lyric\s+video)|lyric\s+video|visualizer|audio\s+only|explicit|موزیکدل|موزیکفا|موزیک فا|بیاتوموزیک|نیک موزیک).*$/iu';

    /** Other spellings of the same thing in names. */
    private const SAME = ['ي' => 'ی', 'ك' => 'ک', 'ى' => 'ی', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ؤ' => 'و', 'ئ' => 'ی', 'ء' => ''];

    private const DIGITS = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

    /** Words that say nothing about which song it is. */
    private const EMPTY = ['دانلود', 'اهنگ', 'موزیک', 'ترانه', 'جدید', 'تک', 'به', 'نام', 'بنام', 'از', 'با', 'صدای', 'کیفیت', 'متن', 'و', 'همراه', 'پخش', 'انلاین', 'خواننده',
        'download', 'song', 'music', 'mp3', 'new', 'by', 'the', 'a', 'and', 'ft', 'feat', '320', '128', 'official', 'audio', 'video', 'lyric', 'lyrics', 'single'];

    /** Common Persian-to-English aliases for cross-script search fallback on foreign app/music sites. */
    private const ALIASES = [
        'تلگرام' => 'telegram', 'واتساپ' => 'whatsapp', 'واتس اپ' => 'whatsapp', 'اینستاگرام' => 'instagram',
        'یوتیوب' => 'youtube', 'اسپاتیفای' => 'spotify', 'دیسکورد' => 'discord', 'فایرفاکس' => 'firefox',
        'کروم' => 'chrome', 'روبیکا' => 'rubika', 'ایتا' => 'eitaa', 'سروش' => 'soroush', 'بله' => 'bale',
        'دیوار' => 'divar', 'اسنپ' => 'snapp', 'تپسی' => 'tapsi', 'دیجی کالا' => 'digikala', 'آپارات' => 'aparat',
        'فیلیمو' => 'filimo', 'سیگنال' => 'signal', 'توییتر' => 'twitter', 'فیسبوک' => 'facebook',
        'تیک تاک' => 'tiktok', 'پینترست' => 'pinterest', 'ردیت' => 'reddit', 'اسنپ چت' => 'snapchat',
        'نتفلیکس' => 'netflix', 'وین رر' => 'winrar', 'فتوشاپ' => 'photoshop', 'کلش آف کلنز' => 'clash of clans',
        'پابجی' => 'pubg', 'ماینکرافت' => 'minecraft', 'تلگرام ایکس' => 'telegram x', 'وی ال سی' => 'vlc',
        'فیلترشکن' => 'vpn', 'وی پی ان' => 'vpn', 'مکس پلیر' => 'mx player', 'اینشات' => 'inshot',
        'کپ کات' => 'capcut', 'پیکس آرت' => 'picsart', 'شریت' => 'shareit', 'زاپیا' => 'zapya',
        'ادگارد' => 'adguard', 'وی تو ری' => 'v2ray', 'اپرا' => 'opera', 'بریو' => 'brave', 'اج' => 'edge',
        'چت جی پی تی' => 'chatgpt', 'جی پی تی' => 'chatgpt', 'کلود' => 'claude', 'کلاود' => 'claude',
        'جمینی' => 'gemini', 'جمینای' => 'gemini', 'گروک' => 'grok', 'دیپ سیک' => 'deepseek',
        'کوپایلت' => 'copilot', 'کوپایلوت' => 'copilot', 'پرپلکسیتی' => 'perplexity',
        'هیدیفای' => 'hiddify', 'نکوباکس' => 'nekobox', 'نکو باکس' => 'nekobox', 'کلش' => 'clash',
        'تراست ولت' => 'trust wallet', 'بایننس' => 'binance', 'تروکالر' => 'truecaller', 'پروتون' => 'proton',
        'محسن چاوشی' => 'mohsen chavoshi', 'چاوشی' => 'chavoshi', 'شادمهر' => 'shadmehr',
        'شادمهر عقیلی' => 'shadmehr aghili', 'محسن یگانه' => 'mohsen yeganeh', 'یگانه' => 'yeganeh',
        'همایون شجریان' => 'homayoun shajarian', 'شجریان' => 'shajarian', 'معین' => 'moein',
        'هایده' => 'haydeh', 'ابی' => 'ebi', 'سیاوش قمیشی' => 'siavash ghomayshi', 'قمیشی' => 'ghomayshi',
        'یاس' => 'yas', 'تتلو' => 'tataloo', 'سیروان خسروی' => 'sirvan khosravi', 'سیروان' => 'sirvan',
        'رضا بهرام' => 'reza bahram', 'بهرام' => 'bahram', 'مهراد هیدن' => 'mehrad hidden', 'سوگند' => 'sogand',
        'گوگوش' => 'googoosh', 'داریوش' => 'dariush', 'حمیرا' => 'homeyra', 'مهستی' => 'mahasti',
    ];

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
        // Handle leading site names ("موزیک فا | دانلود آهنگ ...") and Bandcamp ("Song | Artist").
        $parts = preg_split('/\s*[|»•]\s*/u', $text) ?: [$text];
        if (count($parts) > 1) {
            if (count($parts) === 2 && self::known($parts[1], $singers) !== null && !preg_match('/دانلود|download/iu', $parts[0])) {
                $text = $parts[1] . ' - ' . $parts[0];
            } else {
                $picked = $parts[0];
                foreach ($parts as $i => $segment) {
                    if ($i > 0 && preg_match('/(?:دانلود|پخش|download|به[\x{200C} ]?نام|بنام|با صدای|\s[-–—]\s)/iu', $segment) && !preg_match('/(?:دانلود|پخش|download|به[\x{200C} ]?نام|بنام|با صدای|\s[-–—]\s)/iu', $picked)) {
                        $picked = $segment;
                        break;
                    }
                }
                $text = $picked;
            }
        }
        // "Nostalgia: download the song ..."
        $text = preg_replace('/^.{1,30}?[:–-]\s*(?=(?:دانلود|پخش|شنیدن|گوش دادن)\s)/u', '', $text) ?? $text;
        // The end first: what follows the name is about the page.
        $text = preg_replace(self::TAIL, '', $text) ?? $text;
        $text = preg_replace('/\s*[\(\[]\s*(?:13[7-9]\d|14[0-2]\d|19[5-9]\d|20[0-3]\d)\s*[\)\]]\s*$/u', '', $text) ?? $text;
        $before = $text;
        $text = preg_replace('/^متن\s+(?=' . self::SONG . '\s)/iu', '', $text) ?? $text;
        $text = preg_replace('/^(?:listen to\s+|play\s+|stream\s+|شنیدن\s+|گوش دادن به\s+|متن (?:و )?|پخش (?:آنلاین )?(?:و )?|معرفی )?(?:دانلود|download)(?: (?:و|and) (?:پخش|play)(?: آنلاین)?)?(?: فول[\x{200C} ]?آلبوم)?\s+/iu', '', $text) ?? $text;
        $text = preg_replace('/^(?:listen to|stream)\s+/iu', '', $text) ?? $text;
        $remix = false;
        $text = preg_replace('/^(?:ریمیکس|remix)\s+(?:' . self::SONG . '\s+)?/iu', '', $text, 1, $remix) ?? $text;
        $edition = null;
        if (preg_match('/^ورژن\s+اجرای\s+زنده\s+(?:' . self::SONG . '\s+)?(.+)$/iu', $text, $lm)) {
            $edition = 'اجرای زنده';
            $text = $lm[1];
        }
        $text = preg_replace('/^' . self::SONG . '(?:\s+(?:' . self::PRAISE . '|و)(?=\s))*\s+/iu', '', $text) ?? $text;
        $text = preg_replace('/^(?:' . self::PRAISE . '\s+)+' . self::SONG . '\s+/iu', '', $text) ?? $text;
        // "(the song) of Sara called Delbar"
        $text = preg_replace('/^(?:از|by)\s+(?=.+\s(?:به[\x{200C} ]?نام|بنام|به[\x{200C} ]?اسم|با نام|called|named|titled)\s)/iu', '', $text) ?? $text;
        // Detach trailing edition tags ("(هوش مصنوعی)", "(ورژن الکترونیک)") or long lyric hooks ("(سردی دستامو نبین...)") so artist matching at the end succeeds.
        if (preg_match('/^(.+?)\s*\(([^()]{2,80})\)?\s*$/u', $text, $pm)) {
            $insideParen = trim($pm[2]);
            if (preg_match('/^(?:هوش\s+مصنوعی|اجرای\s+زنده|آکوستیک(?:\s+ورژن)?|اکوستیک(?:\s+ورژن)?|آنپلاگد|بی[\x{200C} ]?کلام|ورژن\s+\S+(?:\s+\S+)?|اسلو\s+ورژن|گیتار\s+ورژن|پیانو\s+ورژن|ریمیکس|remix|live|acoustic|unplugged|slowed|ai)$/iu', $insideParen)) {
                $edition = $edition ?? $insideParen;
                $text = trim($pm[1]);
            } elseif (mb_strlen($insideParen) >= 16 || substr_count($insideParen, ' ') >= 3) {
                $text = trim($pm[1]);
            }
        }
        $offered = $text !== $before;
        $text = AudioTags::bare($text, ':،,."\'');
        if ($text === '') return ['title' => null, 'artist' => null, 'sure' => false];
        $found = self::apart($text, $singers, $offered);
        if ($found['title'] !== null) {
            if ($remix && stripos($found['title'], 'ریمیکس') === false && stripos($found['title'], 'remix') === false) {
                $found['title'] .= ' (ریمیکس)';
            }
            if ($edition !== null && mb_stripos($found['title'], $edition) === false) {
                $found['title'] .= " ($edition)";
            }
        }
        return $found;
    }

    private static function apart(string $text, array $singers, bool $offered): array
    {
        if (preg_match('/^(?<artist>.+?)\s*[«"]?\s*(?:به[\x{200C} ]?نام|بنام|به[\x{200C} ]?اسم|با نام|با عنوان|تحت عنوان|به[\x{200C} ]?عنوان|\b(?:called|titled|named)\b)\s*[:«"]?\s*(?<title>.+)$/iu', $text, $m)) {
            return self::pair($m['artist'], $m['title'], true);
        }
        if (preg_match('/^(?<title>.+?)\s+(?:با صدای|با اجرای|با خوانندگی|از خواننده)\s+(?<artist>.+)$/iu', $text, $m)) {
            return self::pair($m['artist'], $m['title'], true);
        }
        if (preg_match('/^(?<title>.+?)\s*[-–—]\s*(?:single|ep|album)\s+by\s+(?<artist>.+)$/iu', $text, $m)) {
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

    /** Replace Persian/Arabic digits with ASCII digits. */
    public static function digits(string $text): string
    {
        return strtr($text, self::DIGITS);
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

    /** Transliterates a plain Persian word into Latin phonetics for cross-script matching. */
    public static function romanize(string $text): string
    {
        static $map = [
            'ا' => 'a', 'ب' => 'b', 'پ' => 'p', 'ت' => 't', 'ث' => 's', 'ج' => 'j', 'چ' => 'ch', 'ح' => 'h', 'خ' => 'kh',
            'د' => 'd', 'ذ' => 'z', 'ر' => 'r', 'ز' => 'z', 'ژ' => 'zh', 'س' => 's', 'ش' => 'sh', 'ص' => 's', 'ض' => 'z',
            'ط' => 't', 'ظ' => 'z', 'ع' => 'a', 'غ' => 'gh', 'ف' => 'f', 'ق' => 'gh', 'ک' => 'k', 'گ' => 'g', 'ل' => 'l',
            'م' => 'm', 'ن' => 'n', 'و' => 'v', 'ه' => 'h', 'ی' => 'y',
        ];
        return strtr(self::plain($text), $map);
    }

    /** Consonant skeleton shared by Persian and Latin/Finglish spellings of one word. */
    private static function skeleton(string $word): string
    {
        $latin = preg_match('/\p{Arabic}/u', $word) ? self::romanize($word) : self::plain($word);
        $latin = strtr($latin, ['ph' => 'f', 'ck' => 'k', 'ch' => 'C', 'sh' => 'X', 'kh' => 'K', 'zh' => 'j', 'gh' => 'g', 'qu' => 'k', 'x' => 'ks', 'w' => 'v', 'q' => 'g', 'c' => 'k']);
        // Strip internal vowels & silent trailing 'h' ("Behet" / "Yeganeh" / "Telegram").
        $latin = preg_replace('/(?<=.)[aeiouy]/', '', $latin) ?? $latin;
        $latin = preg_replace('/(.)\1+/', '$1', $latin) ?? $latin;
        return strtolower($latin);
    }

    /** Fallback English query when searching foreign sites with a Persian or bilingual wanted name. */
    public static function searchFallback(string $wanted): ?string
    {
        $plain = self::plain($wanted);
        if (!preg_match('/\p{Arabic}/u', $plain)) return null;
        if (isset(self::ALIASES[$plain])) return self::ALIASES[$plain];
        // Bilingual name ("دانلود تلگرام Telegram") -> extract the Latin tokens.
        if (preg_match_all('/[a-z][a-z0-9+.-]{1,}/i', $wanted, $m)) {
            $latin = implode(' ', array_diff(array_map('strtolower', $m[0]), self::EMPTY));
            if ($latin !== '') return $latin;
        }
        $mapped = [];
        foreach (self::words($wanted) as $w) $mapped[] = self::ALIASES[$w] ?? self::romanize($w);
        $alt = trim(implode(' ', $mapped));
        return $alt !== '' && $alt !== $plain ? $alt : null;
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

    /** How well [found] answers a search for [wanted]: the share of the wanted words it has (including Persian↔Latin phonetic matches). */
    public static function answers(string $wanted, string $found): float
    {
        $want = array_unique(self::words($wanted));
        if (!$want) return 0.0;
        $have = self::words($found, false);
        $joined = implode('', $have);
        $plainWanted = self::plain($wanted);
        if (isset(self::ALIASES[$plainWanted])) {
            $aliasJoined = str_replace(' ', '', self::ALIASES[$plainWanted]);
            if (strpos($joined, $aliasJoined) !== false) return 1.0;
        }
        static $reverseAliases = null;
        if ($reverseAliases === null) {
            $reverseAliases = [];
            foreach (self::ALIASES as $fa => $en) $reverseAliases[$en][] = str_replace(' ', '', self::plain($fa));
        }
        if (isset($reverseAliases[$plainWanted])) {
            foreach ($reverseAliases[$plainWanted] as $faJoined) {
                if (strpos($joined, $faJoined) !== false) return 1.0;
            }
        }
        $haveSkel = null;
        $hits = 0;
        foreach ($want as $word) {
            if (in_array($word, $have, true) || (mb_strlen($word) >= 4 && strpos($joined, $word) !== false)) {
                $hits++;
                continue;
            }
            $alias = self::ALIASES[$word] ?? null;
            if ($alias !== null && (in_array($alias, $have, true) || strpos($joined, str_replace(' ', '', $alias)) !== false)) {
                $hits++;
                continue;
            }
            if (isset($reverseAliases[$word])) {
                $matchedAlias = false;
                foreach ($reverseAliases[$word] as $faJoined) {
                    if (strpos($joined, $faJoined) !== false) {
                        $matchedAlias = true;
                        break;
                    }
                }
                if ($matchedAlias) {
                    $hits++;
                    continue;
                }
            }
            // Cross-script Persian <-> Latin/Finglish phonetic matching.
            $wantArabic = (bool)preg_match('/\p{Arabic}/u', $word);
            $foundHasOtherScript = $wantArabic ? (bool)preg_match('/[a-z]/', $joined) : (bool)preg_match('/\p{Arabic}/u', $joined);
            if (!$foundHasOtherScript) continue;
            $wSkel = self::skeleton($word);
            $wRom = $wantArabic ? self::romanize($word) : $word;
            if ($haveSkel === null) {
                $haveSkel = array_map(fn ($h) => [self::skeleton($h), preg_match('/\p{Arabic}/u', $h) ? self::romanize($h) : $h], $have);
            }
            foreach ($haveSkel as [$hSkel, $hRom]) {
                if ($wRom === $hRom && strlen($wRom) >= 3) {
                    $hits++;
                    break;
                }
                if (strlen($wSkel) >= 3 && strlen($hSkel) >= 3 && ($wSkel === $hSkel || self::close($wSkel, $hSkel) >= 0.85)) {
                    $hits++;
                    break;
                }
            }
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
