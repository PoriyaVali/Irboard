<?php

namespace App\Services\Agent;

/**
 * Which of the admin's sections a new song belongs in: where the singer's
 * other songs are, or the section that goes by a word the song came with -
 * the categories of its page and the genre in the file. Only the admin's own
 * sections are ever chosen.
 */
final class SongPlaces
{
    /** Words that name the same kind of song, in the languages sites and files use. */
    private const KINDS = [
        ['شاد', 'رقص', 'رقصی', 'مهمونی', 'مهمانی', 'عروسی', 'تولد', 'پارتی', 'ارکستری', 'پر انرژی', 'پرانرژی', 'happy', 'dance', 'party'],
        ['غمگین', 'غم', 'سوزناک', 'گریه', 'دپ', 'جدایی', 'sad'],
        ['عاشقانه', 'عاشقی', 'احساسی', 'رمانتیک', 'love', 'romantic', 'ballad'],
        ['پاپ', 'pop', 'dance pop', 'synth pop', 'electropop'],
        ['رپ', 'هیپ هاپ', 'هیپهاپ', 'رپ فارسی', 'rap', 'hip hop', 'hiphop', 'trap', 'drill'],
        ['سنتی', 'اصیل', 'کلاسیک ایرانی', 'موسیقی سنتی', 'traditional', 'persian traditional', 'تلفیقی', 'fusion'],
        ['بی کلام', 'بیکلام', 'instrumental', 'soundtrack instrumental', 'آکوستیک', 'اکوستیک', 'acoustic'],
        ['ارامش', 'ارامش بخش', 'ملایم', 'مدیتیشن', 'خواب', 'لالایی', 'لوفای', 'calm', 'relax', 'relaxing', 'ambient', 'chillout', 'chill', 'new age', 'meditation', 'sleep', 'lofi', 'lo fi'],
        ['خارجی', 'انگلیسی', 'english', 'foreign', 'international'],
        ['ترکی', 'ترکیه', 'استانبولی', 'turkish'],
        ['اذری', 'azeri', 'azerbaijani'],
        ['کردی', 'کرمانجی', 'kurdish'], ['لری', 'بختیاری', 'lori', 'luri', 'bakhtiari'], ['گیلکی', 'gilaki'], ['مازنی', 'مازندرانی', 'شمالی'], ['بندری', 'بستکی', 'جنوبی', 'bandari'], ['بلوچی', 'balochi'], ['خراسانی'],
        ['عربی', 'arabic'], ['هندی', 'بالیوود', 'indian', 'bollywood', 'hindi'], ['افغانی', 'افغانستانی', 'هزارگی', 'تاجیکی', 'afghan', 'tajik'], ['کره ای', 'کی پاپ', 'kpop', 'k pop', 'korean'], ['ژاپنی', 'انیمه', 'japanese', 'anime', 'jpop'], ['روسی', 'russian'], ['اسپانیایی', 'لاتین', 'spanish', 'latin', 'reggaeton'], ['فرانسوی', 'french'], ['ایتالیایی', 'italian'], ['المانی', 'german'], ['یونانی', 'greek'], ['ارمنی', 'armenian'],
        ['راک', 'ایندی', 'rock', 'alternative', 'hard rock', 'indie', 'punk'], ['متال', 'metal', 'heavy metal'], ['جاز', 'بلوز', 'سول', 'ار اند بی', 'jazz', 'blues', 'soul', 'rnb', 'r b'],
        ['الکترونیک', 'هاوس', 'دیپ هاوس', 'تکنو', 'ترنس', 'فونک', 'سینث ویو', 'دابستپ', 'electronic', 'electronica', 'edm', 'house', 'deep house', 'techno', 'trance', 'phonk', 'synthwave', 'dubstep'],
        ['فولک', 'محلی', 'فولکلور', 'کانتری', 'رگی', 'دیسکو', 'فانک', 'folk', 'country', 'reggae', 'disco', 'funk'],
        ['کلاسیک', 'classical', 'classic', 'symphony'], ['پیانو', 'piano'], ['گیتار', 'guitar'],
        ['مداحی', 'نوحه', 'مذهبی', 'محرم', 'مولودی', 'مناجات', 'religious'],
        ['کودکانه', 'کودک', 'بچه گانه', 'شعر کودکانه', 'kids', 'children', 'childrens music'],
        ['قدیمی', 'نوستالژی', 'نوستالژیک', 'خاطره انگیز', 'خاطره ها', 'old', 'oldies', 'nostalgia', 'retro'],
        ['تیتراژ', 'فیلم', 'سریال', 'سینمایی', 'موسیقی متن', 'موسیقی فیلم', 'گیم', 'soundtrack', 'ost', 'movie', 'film', 'score'],
        ['ریمیکس', 'میکس', 'دیجی', 'دی جی', 'پادکست میکس', 'remix', 'mix', 'dj'],
        ['ورزشی', 'ورزش', 'باشگاه', 'باشگاهی', 'انگیزشی', 'پرانرژی', 'workout', 'gym', 'sport', 'motivation', 'fitness'],
        ['ماشین', 'سیستم', 'بیس دار', 'شوتی', 'جاده', 'سفر', 'رانندگی', 'car', 'driving', 'travel', 'bass'],
        ['پادکست', 'podcast'], ['کاور', 'cover'], ['هوش مصنوعی', 'ai'],
    ];

    /** Words of pages that name no kind of song. */
    private const NOTHING = ['اهنگ', 'اهنگ ها', 'اهنگها', 'اهنگ های', 'موزیک', 'جدید', 'جدیدترین', 'دانلود', 'خانه', 'صفحه اصلی', 'تک اهنگ', 'music', 'song', 'songs', 'home', 'new', 'single', 'ایرانی', 'فارسی', 'persian', 'iranian', 'other', 'سایر', 'دسته بندی نشده', 'uncategorized'];

    /**
     * @param array<int, string> $sections id => name
     * @param string[] $words the page's categories and the file's genre
     * @param array<int, int> $singers how many of the singer's songs each section holds
     * @return int[] section ids, none when nothing fits
     */
    public static function choose(array $sections, array $words, array $singers = [], int $songs = 0): array
    {
        $named = array_filter(array_map([SongNames::class, 'plain'], $sections));
        $kinds = [];
        foreach ($words as $word) {
            $word = SongNames::plain((string)$word);
            if ($word === '' || in_array($word, self::NOTHING, true)) continue;
            // "آهنگ های شاد", "موزیک ترکی": the telling part.
            $bare = trim(preg_replace('/(?:^|\s)(?:دانلود|اهنگ|اهنگها|اهنگهای|موزیک|ترانه|ها|های|جدید|ایرانی|music|songs?)(?=\s|$)/u', ' ', $word));
            foreach (array_filter(array_unique([$word, trim(preg_replace('/\s+/', ' ', $bare))])) as $w) $kinds[$w] = true;
        }
        $kinds = array_keys($kinds);

        $chosen = [];
        foreach ($named as $id => $name) {
            foreach ($kinds as $kind) if (self::means($name, $kind)) $chosen[$id] = true;
        }
        // Two places at most: a song with ten tags is not at home in ten sections.
        if ($chosen) return array_slice(array_keys($chosen), 0, 2);
        arsort($singers);
        $most = array_key_first($singers);
        return $most !== null && isset($sections[$most]) && $singers[$most] * 2 >= max(1, $songs) ? [$most] : [];
    }

    /** Whether a section of this name is the place for songs called [kind]. */
    private static function means(string $name, string $kind): bool
    {
        if ($name === $kind || self::within($name, $kind)) return true;
        foreach (self::KINDS as $words) {
            if (in_array($kind, $words, true)) {
                foreach ($words as $word) if ($name === $word || self::within($name, $word)) return true;
            }
        }
        return false;
    }

    /** [word] as whole words inside [name]. */
    private static function within(string $name, string $word): bool
    {
        return mb_strlen($word) >= 3 && strpos(" $name ", " $word ") !== false;
    }
}
