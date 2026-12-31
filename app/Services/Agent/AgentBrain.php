<?php

namespace App\Services\Agent;

/**
 * Lightweight, zero-dependency local AI engine for the music and app agents.
 *
 * Engineered to run fast on weak/low-RAM hardware (pure PHP + tiny GD 9x8
 * buffers, zero external ML services or schema migrations):
 * - Online LLR Naive Bayes preference learning from admin approvals/refusals
 * - 0..100 scoring with Persian reasons for songs, installers, and chart offers
 * - Perceptual 64-bit dHash image quality scoring & cross-URL site-logo blocking
 * - Extractive Persian/English app description cleaning & lyrics mood inference
 * - Smart link classification, typo-tolerant fuzzy search, query expansion,
 *   custom music section prediction, adaptive polling, and search source ranking
 *
 * Security invariants (robots.txt, SSRF/DNS pinning, APK signer checks, and
 * mod/crack blocking) are never relaxed by the brain.
 */
final class AgentBrain
{
    /** Maximum learned features, section mappings, and perceptual site-logo hashes kept per model. */
    private const MAX_FEATURES = 260;
    private const MAX_SECTIONS = 140;
    private const MAX_LOGOS = 60;
    private const MAX_SEARCH_SOURCES = 100;

    /** Distinct artists/apps on the same host sharing a visual dHash before flagging as a site logo. */
    private const SITE_LOGO_ENTITIES = 3;

    /** Default minimum score for automatic publishing when a source has auto=true. */
    public const DEFAULT_MIN_SCORE = 65;

    /** Words that carry no useful signal for preference learning. */
    private const STOP = [
        'دانلود', 'اهنگ', 'موزیک', 'ترانه', 'جدید', 'برنامه', 'اپلیکیشن', 'نرم', 'افزار', 'نرمافزار',
        'نسخه', 'ورژن', 'رایگان', 'لینک', 'مستقیم', 'فایل', 'اصلی', 'کامل', 'برای', 'اندروید', 'ویندوز',
        'download', 'song', 'music', 'mp3', 'm4a', 'app', 'apk', 'exe', 'msi', 'free', 'new', 'latest',
        'version', 'official', 'for', 'android', 'windows', 'the', 'and', 'with', 'from', 'full',
    ];

    /** @var array<string, array> in-process cache of loaded brain models */
    private static array $cache = [];

    // ── Settings & Model Storage ───────────────────────────────────────────

    public static function enabled(): bool
    {
        return Agent::setting('ai') !== '0';
    }

    public static function learning(): bool
    {
        return self::enabled() && Agent::setting('ai_learn') !== '0';
    }

    public static function minScore(array $sourceOptions = []): int
    {
        $own = (int)($sourceOptions['min_score'] ?? 0);
        if ($own > 0) return min(95, max(10, $own));
        $global = Agent::setting('ai_min_score');
        return $global === null || !is_numeric($global) ? self::DEFAULT_MIN_SCORE : min(95, max(0, (int)$global));
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    /** Clears learned weights for one kind or both. */
    public static function reset(?string $kind = null): void
    {
        $kinds = $kind === null ? [Agent::MUSIC, Agent::APPS] : [$kind === Agent::APPS ? Agent::APPS : Agent::MUSIC];
        foreach ($kinds as $one) {
            unset(self::$cache[$one]);
            Agent::keep("brain_$one", null);
        }
    }

    /** @return array{v: int, yes: int, no: int, f: array<string, array{0: int, 1: int, 2: string}>, s: array<string, array<int, int>>, l: array<int, array{host: string, h: string, e: string[]}>, results: array<int, float>} */
    public static function load(string $kind): array
    {
        $kind = $kind === Agent::APPS ? Agent::APPS : Agent::MUSIC;
        if (isset(self::$cache[$kind])) return self::$cache[$kind];
        $raw = Agent::setting("brain_$kind");
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) $decoded = [];
        return self::$cache[$kind] = [
            'v' => 2,
            'yes' => max(0, (int)($decoded['yes'] ?? 0)),
            'no' => max(0, (int)($decoded['no'] ?? 0)),
            'f' => is_array($decoded['f'] ?? null) ? $decoded['f'] : [],
            's' => is_array($decoded['s'] ?? null) ? $decoded['s'] : [],
            'l' => is_array($decoded['l'] ?? null) ? $decoded['l'] : [],
            'results' => is_array($decoded['results'] ?? null) ? $decoded['results'] : [],
        ];
    }

    private static function save(string $kind, array $model): void
    {
        $kind = $kind === Agent::APPS ? Agent::APPS : Agent::MUSIC;
        if (count($model['f']) > self::MAX_FEATURES) {
            uasort($model['f'], fn ($a, $b) => (($b[0] + $b[1]) <=> ($a[0] + $a[1])) ?: (abs($b[0] - $b[1]) <=> abs($a[0] - $a[1])));
            $model['f'] = array_slice($model['f'], 0, self::MAX_FEATURES, true);
        }
        if (count($model['s']) > self::MAX_SECTIONS) {
            uasort($model['s'], fn ($a, $b) => array_sum($b) <=> array_sum($a));
            $model['s'] = array_slice($model['s'], 0, self::MAX_SECTIONS, true);
        }
        if (count($model['l']) > self::MAX_LOGOS) {
            usort($model['l'], fn ($a, $b) => count($b['e'] ?? []) <=> count($a['e'] ?? []));
            $model['l'] = array_slice($model['l'], 0, self::MAX_LOGOS);
        }
        self::$cache[$kind] = $model;
        Agent::keep("brain_$kind", json_encode($model, JSON_UNESCAPED_UNICODE));
    }

    // ── Online Learning ────────────────────────────────────────────────────

    /**
     * Updates the preference model from an admin decision (accept/refuse) and,
     * for songs, optional section assignments chosen by the admin.
     *
     * @param array<string, string> $features featureKey => human-readable Persian/Latin label
     * @param int[] $sections
     */
    public static function learn(string $kind, array $features, bool $positive, array $sections = []): void
    {
        if (!self::learning()) return;
        $model = self::load($kind);
        if ($positive) $model['yes']++;
        else $model['no']++;

        foreach ($features as $key => $label) {
            $cur = $model['f'][$key] ?? [0, 0, $label];
            if ($positive) $cur[0] = (int)$cur[0] + 1;
            else $cur[1] = (int)$cur[1] + 1;
            if ($label !== '') $cur[2] = mb_substr($label, 0, 50);
            $model['f'][$key] = $cur;
        }
        if ($positive && $kind === Agent::MUSIC && $sections) {
            foreach ($features as $key => $label) {
                if (strncmp($key, 'artist:', 7) !== 0 && strncmp($key, 'word:', 5) !== 0) continue;
                foreach (array_slice(array_unique(array_map('intval', $sections)), 0, 4) as $secId) {
                    if ($secId <= 0) continue;
                    $model['s'][$key][$secId] = (int)($model['s'][$key][$secId] ?? 0) + (strncmp($key, 'artist:', 7) === 0 ? 3 : 1);
                }
            }
        }
        self::save($kind, $model);
    }

    /** Predicts admin's custom sections from learned artist & keyword weights. */
    public static function predictSections(array $sections, ?string $artist, array $words): array
    {
        if (!self::enabled() || !$sections) return [];
        $model = self::load(Agent::MUSIC);
        if (!$model['s']) return [];
        $scores = [];
        $keys = [];
        if ($artist !== null && ($ak = SongNames::key($artist)) !== '') $keys["artist:$ak"] = 3.0;
        foreach (self::tokens(implode(' ', $words)) as $tok) $keys["word:$tok"] = 1.0;
        foreach ($keys as $key => $weight) {
            foreach ($model['s'][$key] ?? [] as $secId => $hits) {
                if (!isset($sections[$secId])) continue;
                $scores[$secId] = ($scores[$secId] ?? 0.0) + $hits * $weight;
            }
        }
        if (!$scores) return [];
        arsort($scores);
        $best = array_key_first($scores);
        return $best !== null && $scores[$best] >= 2.0 ? [(int)$best] : [];
    }

    // ── Feature Extraction ─────────────────────────────────────────────────

    /** @return array<string, string> */
    public static function musicFeatures(?string $artist, ?string $title, array $words, int $sourceId, ?string $host, ?int $bitrate = null): array
    {
        $f = [];
        if ($sourceId > 0) $f["src:$sourceId"] = 'این منبع';
        if ($host !== null && $host !== '') $f["host:$host"] = $host;
        if ($artist !== null && ($ak = SongNames::key($artist)) !== '') $f["artist:$ak"] = $artist;
        $sample = trim(($artist ?? '') . ' ' . ($title ?? ''));
        if ($sample !== '') {
            $fa = self::isPersian($sample);
            $f[$fa ? 'lang:fa' : 'lang:en'] = $fa ? 'آهنگ فارسی' : 'آهنگ خارجی';
        }
        if ($bitrate !== null && $bitrate > 0) {
            $tier = $bitrate >= 256 ? 'hi' : ($bitrate >= 120 ? 'mid' : 'low');
            $f["rate:$tier"] = $tier === 'hi' ? 'کیفیت بالا' : ($tier === 'mid' ? 'کیفیت استاندارد' : 'کیفیت پایین');
        }
        if (self::isRemixOrLive($sample . ' ' . implode(' ', $words))) $f['kind:remix'] = 'ریمیکس/زنده';
        foreach (array_slice(self::tokens(($title ?? '') . ' ' . implode(' ', $words)), 0, 8) as $tok) {
            $f["word:$tok"] = $tok;
        }
        return $f;
    }

    /** @return array<string, string> */
    public static function appFeatures(string $name, ?string $platform, ?string $package, int $sourceId, ?string $host, ?bool $signed = null, ?string $about = null): array
    {
        $f = [];
        if ($sourceId > 0) $f["src:$sourceId"] = 'این منبع';
        if ($host !== null && $host !== '') $f["host:$host"] = $host;
        if ($platform !== null && $platform !== '') $f["plat:$platform"] = $platform === 'android' ? 'اندروید' : 'ویندوز';
        if ($signed !== null) $f[$signed ? 'signed:1' : 'signed:0'] = $signed ? 'دارای امضا' : 'بدون امضا';
        if ($package !== null && preg_match('/^([a-z0-9_]+\.[a-z0-9_]+)/i', $package, $m)) {
            $ns = strtolower($m[1]);
            $f["pkg:$ns"] = $ns;
        }
        foreach (array_slice(self::tokens($name . ' ' . ($about ?? '')), 0, 8) as $tok) {
            $f["word:$tok"] = $tok;
        }
        return $f;
    }

    // ── Scoring Engine (0..100 + Persian Reasons) ──────────────────────────

    /**
     * Evaluates a fetched song and returns a 0..100 confidence score, action
     * recommendation, and concise Persian reasons.
     *
     * @param array{title: ?string, artist: ?string, album: ?string, duration: int, bitrate: int, quality: int, has_cover: bool, sections: int[], words: string[], source_id: int, host: ?string, doubt: ?string, wanted: ?string} $ctx
     * @return array{score: int, action: string, reasons: string[]}
     */
    public static function scoreMusic(array $ctx): array
    {
        $score = 0.0;
        $reasons = [];

        // 1. Metadata completeness & audio quality (0..54)
        $hasTitle = !empty($ctx['title']);
        $hasArtist = !empty($ctx['artist']);
        if ($hasTitle && $hasArtist && empty($ctx['doubt'])) {
            $score += 34;
            $reasons[] = 'نام آهنگ و خواننده مشخص است';
        } elseif ($hasTitle || $hasArtist) {
            $score += 10;
        }
        if (!empty($ctx['has_cover'])) $score += 6;
        $dur = (int)($ctx['duration'] ?? 0);
        if ($dur >= 100000 && $dur <= 480000) $score += 6;
        elseif ($dur >= 45000 && $dur <= 720000) $score += 4;
        else $score += 1;

        $bitrate = (int)($ctx['bitrate'] ?? 0);
        $wantedQ = (int)($ctx['quality'] ?? 128);
        if ($bitrate >= ($wantedQ > 0 ? $wantedQ : 192)) {
            $score += $bitrate >= 256 ? 8 : 6;
            if ($bitrate >= 256) $reasons[] = 'کیفیت صوتی عالی';
        } elseif ($bitrate >= 112) {
            $score += 6;
        } else {
            $score += 2;
            $reasons[] = 'بیت‌ریت نسبتاً پایین';
        }

        // 2. Section match confidence (0..10)
        if (!empty($ctx['sections'])) {
            $score += 10;
            $reasons[] = 'بخش مناسب تشخیص داده شد';
        } else {
            $score += !empty($ctx['has_sections']) ? 3 : 6;
        }

        // 3. Learned admin taste (neutral +13.2 before training; strong positive/negative swing after learning)
        $features = self::musicFeatures($ctx['artist'] ?? null, $ctx['title'] ?? null, $ctx['words'] ?? [], (int)($ctx['source_id'] ?? 0), $ctx['host'] ?? null, $bitrate);
        $taste = self::taste(Agent::MUSIC, $features);
        $score += 13.2 + ($taste['prob'] - 0.55) * 60.0;
        if ($taste['confidence'] >= 0.25) {
            if ($taste['prob'] >= 0.68 && $taste['top_good']) $reasons[] = 'هم‌سلیقه با انتخاب‌های قبلی (' . $taste['top_good'][0] . ')';
            elseif ($taste['prob'] <= 0.35 && $taste['top_bad']) $reasons[] = 'مغایر با سلیقهٔ قبلی (' . $taste['top_bad'][0] . ')';
        }

        // 4. Cleanliness & wanted boost (0..10)
        if (!empty($ctx['wanted']) && empty($ctx['doubt'])) {
            $score += 10;
            $reasons[] = 'مطابق فهرست درخواستی شما';
        } elseif (empty($ctx['doubt'])) {
            $score += 8;
        }
        if (!empty($ctx['link_only'])) {
            $reasons[] = 'پخش آنلاین با لینک مستقیم';
        }

        if (!empty($ctx['doubt'])) $score = min($score, 48);
        return self::verdict($score, $reasons, $ctx['min_score'] ?? self::DEFAULT_MIN_SCORE);
    }

    /**
     * Evaluates a fetched installer package (APK/EXE/MSI).
     *
     * @param array{name: string, platform: string, package: ?string, version: ?string, signer: ?string, size: int, has_icon: bool, about: ?string, builds: int, source_id: int, host: ?string, doubt: ?string, official_host: bool, link_only?: bool, remote_only?: bool, min_score?: int} $ctx
     * @return array{score: int, action: string, reasons: string[]}
     */
    public static function scoreApp(array $ctx): array
    {
        $score = 0.0;
        $reasons = [];

        // 1. Security & trust (0..37)
        if (!empty($ctx['signer'])) {
            $score += 20;
            $reasons[] = 'امضای دیجیتال معتبر';
        } elseif (!empty($ctx['remote_only'])) {
            $score += 12;
        } else {
            $reasons[] = 'بدون امضای دیجیتال';
        }
        if (!empty($ctx['official_host'])) {
            $score += 8;
            $reasons[] = 'منبع رسمی انتشار';
        } else {
            $score += 5;
        }
        if (!empty($ctx['package'])) $score += 6;
        if ((int)($ctx['builds'] ?? 0) > 0) $score += 3;
        if (!empty($ctx['link_only'])) {
            $reasons[] = 'لینک مستقیم (بدون اشغال فضای سرور)';
        }

        // 2. Metadata & package health (0..23)
        if (!empty($ctx['version'])) $score += 8;
        if (!empty($ctx['has_icon'])) $score += 6;
        if (!empty($ctx['about'])) $score += 4;
        $size = (int)($ctx['size'] ?? 0);
        if ($size >= 100000 && $size <= 200 * 1048576) $score += 5;
        elseif ($size > 0) $score += 3;

        // 3. Learned admin taste (neutral +13.2 before training; strong positive/negative swing after learning)
        $features = self::appFeatures(
            (string)($ctx['name'] ?? ''),
            $ctx['platform'] ?? null,
            $ctx['package'] ?? null,
            (int)($ctx['source_id'] ?? 0),
            $ctx['host'] ?? null,
            !empty($ctx['signer']),
            $ctx['about'] ?? null
        );
        $taste = self::taste(Agent::APPS, $features);
        $score += 13.2 + ($taste['prob'] - 0.55) * 60.0;
        if ($taste['confidence'] >= 0.25) {
            if ($taste['prob'] >= 0.68 && $taste['top_good']) $reasons[] = 'هم‌راستا با برنامه‌های تأییدشده (' . $taste['top_good'][0] . ')';
            elseif ($taste['prob'] <= 0.35 && $taste['top_bad']) $reasons[] = 'مشابه موارد ردشده (' . $taste['top_bad'][0] . ')';
        }

        // 4. Cleanliness bonus (0..10)
        if (empty($ctx['doubt'])) $score += 10;
        else $score = min($score, 45);

        return self::verdict($score, $reasons, $ctx['min_score'] ?? self::DEFAULT_MIN_SCORE);
    }

    /**
     * Lightweight pre-download scoring for an offered app on a list/chart page
     * (e.g. Farsroid most-downloaded-apps-of-month), used to rank offers cleanly.
     *
     * @return array{score: int, action: string, reasons: string[]}
     */
    public static function scoreOffer(array $offer, int $sourceId, ?string $host, int $rank = 0, int $minScore = self::DEFAULT_MIN_SCORE): array
    {
        $name = (string)($offer['name'] ?? '');
        $title = (string)($offer['data']['title'] ?? $name);
        $platform = $offer['data']['platform'] ?? null;
        $score = 45.0;
        $reasons = [];

        if ($rank >= 0 && $rank < 10) {
            $score += max(2, 10 - $rank);
            if ($rank < 5) $reasons[] = 'جزو رتبه‌های برتر لیست';
        }
        if (!empty($offer['data']['picture'])) $score += 5;
        if (AppFinder::version($title) !== null) $score += 5;
        if (preg_match('/(?:بازی|game|مود|mod)/iu', $title) && !preg_match('/بدون\s*مود/iu', $title)) {
            $score -= 6;
        }

        $features = self::appFeatures($name, $platform, null, $sourceId, $host, null, $title);
        $taste = self::taste(Agent::APPS, $features);
        $score += ($taste['prob'] - 0.55) * 54.0;
        if ($taste['confidence'] >= 0.25) {
            if ($taste['prob'] >= 0.66 && $taste['top_good']) $reasons[] = 'پیشنهاد هوشمند (' . $taste['top_good'][0] . ')';
            elseif ($taste['prob'] <= 0.35 && $taste['top_bad']) $reasons[] = 'احتمالاً مورد نیاز نیست (' . $taste['top_bad'][0] . ')';
        }
        if (!$reasons) $reasons[] = 'آمادهٔ بررسی';
        return self::verdict($score, $reasons, $minScore);
    }

    /**
     * Smoothed Naive Bayes log-likelihood-ratio evaluation over learned features.
     *
     * Each feature contributes its lift over the global prior so shared background
     * traits (same source/host/language) never drown out specific artist/package/word
     * preferences.
     *
     * @param array<string, string> $features
     * @return array{prob: float, confidence: float, top_good: string[], top_bad: string[]}
     */
    public static function taste(string $kind, array $features): array
    {
        $model = self::load($kind);
        $total = $model['yes'] + $model['no'];
        if ($total === 0 || !$features) {
            return ['prob' => 0.55, 'confidence' => 0.0, 'top_good' => [], 'top_bad' => []];
        }
        $priorYes = ($model['yes'] + 2.0) / ($total + 4.0);
        $priorLogit = log($priorYes / (1.0 - $priorYes));
        $logOdds = $priorLogit * 0.45;
        $seenWeight = 0.0;
        $good = [];
        $bad = [];

        foreach ($features as $key => $label) {
            $stat = $model['f'][$key] ?? null;
            if (!$stat) continue;
            $y = (int)$stat[0];
            $n = (int)$stat[1];
            $obs = $y + $n;
            if ($obs === 0) continue;
            // Specific identity features carry highest weight; shared background traits stay subtle.
            $w = strncmp($key, 'artist:', 7) === 0 || strncmp($key, 'pkg:', 4) === 0 ? 2.1
                : (strncmp($key, 'word:', 5) === 0 || strncmp($key, 'kind:', 5) === 0 ? 1.15 : 0.4);
            $p = ($y + 1.0) / ($obs + 2.0);
            $rawLogit = log($p / (1.0 - $p));
            $lift = $rawLogit - $priorLogit;
            $logOdds += $lift * $w;
            $seenWeight += min(1.0, $obs / 2.5) * $w;
            $shown = (string)($stat[2] ?? $label);
            if ($shown !== '' && $shown !== 'این منبع' && strncmp($key, 'host:', 5) !== 0) {
                if ($y > $n && ($rawLogit > 0.35 || $lift > 0.35)) $good[$shown] = max($rawLogit, $lift) * $w;
                elseif ($n > $y && ($rawLogit < -0.35 || $lift < -0.35)) $bad[$shown] = max(-$rawLogit, -$lift) * $w;
            }
        }
        // Shrink toward neutral when observations are still small.
        $confidence = min(1.0, $seenWeight / 2.5);
        $logOdds = max(-3.5, min(3.5, $logOdds * (0.4 + 0.6 * $confidence)));
        $prob = 1.0 / (1.0 + exp(-$logOdds));
        arsort($good);
        arsort($bad);
        return [
            'prob' => $prob,
            'confidence' => $confidence,
            'top_good' => array_slice(array_keys($good), 0, 2),
            'top_bad' => array_slice(array_keys($bad), 0, 2),
        ];
    }

    /** @return array{score: int, action: string, reasons: string[]} */
    private static function verdict(float $score, array $reasons, int $minScore): array
    {
        $clamped = max(1, min(99, (int)round($score)));
        $action = $clamped >= $minScore ? 'publish' : ($clamped >= 35 ? 'review' : 'skip');
        return [
            'score' => $clamped,
            'action' => $action,
            'reasons' => array_slice(array_values(array_unique(array_filter($reasons))), 0, 3),
        ];
    }

    // ── Smart Filters & Parameters ─────────────────────────────────────────

    /** Parses comma/newline/semicolon-separated keywords into clean phrases. */
    public static function keywords(string $raw): array
    {
        $parts = preg_split('/[\r\n,،;؛]+/u', $raw) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = WebPage::line($p);
            if ($p !== '' && mb_strlen($p) <= 60) $out[] = mb_substr($p, 0, 60);
        }
        return array_slice(array_values(array_unique($out)), 0, 40);
    }

    /**
     * Checks whether [text] passes the source's `include` and `exclude` keyword
     * filters (supporting Persian↔Latin cross-script matching via SongNames).
     */
    public static function allowedByKeywords(string $text, array $options): bool
    {
        $inc = self::keywords((string)($options['include'] ?? ''));
        $exc = self::keywords((string)($options['exclude'] ?? ''));
        if (!$inc && !$exc) return true;
        $plain = SongNames::plain($text);
        $match = function (string $kw) use ($text, $plain): bool {
            $p = SongNames::plain($kw);
            if ($p === '') return false;
            if (strpos(" $plain ", " $p ") !== false) return true;
            if (mb_strlen($p) >= 3 && strpos($plain, $p) !== false) return true;
            return SongNames::answers($kw, $text) >= 0.99;
        };
        if ($inc) {
            $hit = false;
            foreach ($inc as $kw) {
                if ($match($kw)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) return false;
        }
        foreach ($exc as $kw) {
            if ($match($kw)) return false;
        }
        return true;
    }

    public static function isPersian(string $text): bool
    {
        return (bool)preg_match('/[\x{0600}-\x{06FF}]/u', $text);
    }

    public static function isRemixOrLive(string $text): bool
    {
        return (bool)preg_match('/(?<![a-z])(?:remix|live|cover|mashup|slowed|reverb|speed\s*up|acoustic|unplugged|dj\s*mix)(?![a-z])|ریمیکس|اجرای\s*زنده|لایو|کاور|میکس|اسلو|آنپلاگد/iu', $text);
    }

    // ── Adaptive Scheduling & Search Source Ranking ────────────────────────

    /**
     * Computes adaptive next check interval in seconds for a source based on
     * recent yield, avoiding hammering static pages while staying responsive on active ones.
     */
    public static function nextInterval(int $everyMinutes, array &$state, int $newCount, bool $hadError): int
    {
        $base = max(1800, $everyMinutes * 60);
        if (!self::enabled()) return $base;
        $brain = is_array($state['brain'] ?? null) ? $state['brain'] : [];
        $brain['checks'] = (int)($brain['checks'] ?? 0) + 1;
        if ($hadError) {
            $brain['fails'] = (int)($brain['fails'] ?? 0) + 1;
            $state['brain'] = $brain;
            return $base;
        }
        if ($newCount > 0) {
            $brain['quiet'] = 0;
            $brain['yield'] = (int)($brain['yield'] ?? 0) + $newCount;
            $state['brain'] = $brain;
            return $base;
        }
        $quiet = (int)($brain['quiet'] ?? 0) + 1;
        $brain['quiet'] = $quiet;
        $state['brain'] = $brain;
        if ($quiet < 3) return $base;
        $factor = min(4.0, 1.0 + 0.5 * ($quiet - 2));
        return min(7 * 86400, (int)round($base * $factor));
    }

    /** Records whether a searchable site returned a good answer for a wanted name. */
    public static function recordSearch(array &$state, bool $hit): void
    {
        $brain = is_array($state['brain'] ?? null) ? $state['brain'] : [];
        $brain['s_try'] = (int)($brain['s_try'] ?? 0) + 1;
        if ($hit) $brain['s_hit'] = (int)($brain['s_hit'] ?? 0) + 1;
        $state['brain'] = $brain;
    }

    /**
     * Learn once per source per query. A later usable result outweighs earlier
     * dead links. Temporary failures and untried sources have no observation.
     * @param array<int, bool> $outcomes
     */
    public static function recordResults(string $kind, array $outcomes): void
    {
        if (!$outcomes || !self::learning()) return;
        $model = self::load($kind);
        foreach ($outcomes as $id => $usable) {
            $previous = (float)($model['results'][$id] ?? 0);
            unset($model['results'][$id]);
            $model['results'][$id] = 0.8 * $previous + ($usable ? 0.2 : -0.2);
        }
        $model['results'] = array_slice($model['results'], -self::MAX_SEARCH_SOURCES, null, true);
        self::save($kind, $model);
    }

    /** Prefer sources that both find matches and return usable results. */
    public static function rankSources(array $sources, string $kind = Agent::MUSIC): array
    {
        if (count($sources) < 2 || !self::enabled()) return $sources;
        $results = self::load($kind)['results'];
        usort($sources, function ($a, $b) use ($results) {
            $score = function ($s) use ($results): float {
                $st = Agent::unpack($s->state ?? null);
                $br = is_array($st['brain'] ?? null) ? $st['brain'] : [];
                $tries = (int)($br['s_try'] ?? 0);
                $hits = (int)($br['s_hit'] ?? 0);
                $hitRate = ($hits + 1.0) / ($tries + 2.0);
                $misses = (int)($st['misses'] ?? 0);
                $quality = max(-1.0, min(1.0, (float)($results[$s->id] ?? 0)));
                return $hitRate + 0.25 * $quality - min(0.5, $misses * 0.15);
            };
            return ($score($b) <=> $score($a)) ?: ((int)$a->id <=> (int)$b->id);
        });
        return $sources;
    }

    // ── Perceptual Image Intelligence (Low-RAM GD 9×8 dHash) ───────────────

    /**
     * Evaluates an image's real visual quality in <2ms and ~20KB RAM by
     * downsampling to a 9x8 grayscale grid: detects blank/monochrome placeholders,
     * scores resolution & aspect ratio, and computes a 64-bit perceptual dHash.
     *
     * @return ?array{width: int, height: int, aspect: float, contrast: float, mean: float, dhash: string, score: int, blank: bool}
     */
    public static function analyzeImage(string $bytes, bool $square = true): ?array
    {
        if ($bytes === '' || strlen($bytes) > 8 * 1048576) return null;
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return null;
        [$w, $h] = [(int)$info[0], (int)$info[1]];
        if ($w < 16 || $h < 16 || $w > 5000 || $h > 5000) return null;
        if (!function_exists('imagecreatefromstring')) {
            $aspect = min($w, $h) / max($w, $h);
            return ['width' => $w, 'height' => $h, 'aspect' => $aspect, 'contrast' => 25.0, 'mean' => 128.0, 'dhash' => '', 'score' => (int)round(50 + $aspect * 30), 'blank' => false];
        }
        $img = @imagecreatefromstring($bytes);
        if (!$img) return null;
        $tiny = imagecreatetruecolor(9, 8);
        imagealphablending($tiny, true);
        $bg = imagecolorallocate($tiny, 245, 245, 245);
        imagefilledrectangle($tiny, 0, 0, 8, 7, $bg);
        imagecopyresampled($tiny, $img, 0, 0, 0, 0, 9, 8, $w, $h);

        // Sample alpha transparency on a tiny 8x8 copy for PNG icons before discarding full image.
        $opaque = 0;
        for ($sy = 0; $sy < 8; $sy++) {
            for ($sx = 0; $sx < 8; $sx++) {
                $px = imagecolorat($img, (int)floor(($sx + 0.5) * $w / 8), (int)floor(($sy + 0.5) * $h / 8));
                $alpha = ($px >> 24) & 0x7F;
                if ($alpha < 115) $opaque++;
            }
        }
        imagedestroy($img);

        $lums = [];
        $rSum = 0;
        $gSum = 0;
        $bSum = 0;
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 9; $x++) {
                $rgb = imagecolorat($tiny, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $rSum += $r;
                $gSum += $g;
                $bSum += $b;
                $lums[$y][$x] = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            }
        }
        imagedestroy($tiny);

        $flat = [];
        foreach ($lums as $row) foreach ($row as $v) $flat[] = $v;
        $mean = array_sum($flat) / count($flat);
        $var = 0.0;
        foreach ($flat as $v) $var += ($v - $mean) * ($v - $mean);
        $contrast = sqrt($var / count($flat));

        // 64-bit horizontal gradient hash (perceptual fingerprint invariant to resizing & JPEG recompression).
        $hex = '';
        for ($y = 0; $y < 8; $y++) {
            $byte = 0;
            for ($x = 0; $x < 8; $x++) {
                $byte = ($byte << 1) | ($lums[$y][$x] < $lums[$y][$x + 1] ? 1 : 0);
            }
            $hex .= sprintf('%02x', $byte);
        }
        // Flat single-color images share an all-zero dHash; tag them with quantized RGB so distinct colors never collide.
        $dhash = $contrast < 4.0
            ? sprintf('f:%02x%02x%02x', (int)round($rSum / 72 / 16), (int)round($gSum / 72 / 16), (int)round($bSum / 72 / 16))
            : $hex;

        $transparentBlank = $opaque <= 4;
        $whiteOrBlackBlank = $contrast < 2.0 && ($mean > 250.0 || $mean < 5.0);
        $blank = $transparentBlank || $whiteOrBlackBlank;

        $minSide = min($w, $h);
        $aspect = $minSide / max($w, $h);
        $score = 45.0;
        if ($minSide >= 400) $score += 20;
        elseif ($minSide >= 200) $score += 14;
        elseif ($minSide >= 96) $score += 6;
        else $score -= 22;

        if ($square) {
            if ($aspect >= 0.85) $score += 20;
            elseif ($aspect >= 0.72) $score += 8;
            else $score -= 28;
        } else {
            $score += $aspect >= 0.5 ? 10 : -15;
        }

        if ($contrast >= 22.0) $score += 15;
        elseif ($contrast >= 8.0) $score += 8;
        else $score -= 22;
        if ($blank) $score = 5.0;

        return [
            'width' => $w,
            'height' => $h,
            'aspect' => round($aspect, 3),
            'contrast' => round($contrast, 2),
            'mean' => round($mean, 1),
            'dhash' => $dhash,
            'score' => max(1, min(100, (int)round($score))),
            'blank' => $blank,
        ];
    }

    /** Bitwise Hamming distance between two 16-hex-char 64-bit dHashes. */
    public static function hamming(string $a, string $b): int
    {
        if ($a === '' || $b === '') return 64;
        if (strncmp($a, 'f:', 2) === 0 || strncmp($b, 'f:', 2) === 0) return $a === $b ? 0 : 64;
        if (strlen($a) !== 16 || strlen($b) !== 16) return 64;
        static $bits = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];
        $dist = 0;
        for ($i = 0; $i < 16; $i++) {
            $x = hexdec($a[$i]) ^ hexdec($b[$i]);
            $dist += $bits[$x];
        }
        return $dist;
    }

    /** True if this visual fingerprint has already appeared across 3+ distinct singers/apps on the same host. */
    public static function isSiteLogo(string $kind, ?string $host, string $dhash): bool
    {
        if (!self::enabled() || $host === null || $host === '' || $dhash === '') return false;
        $model = self::load($kind);
        foreach ($model['l'] as $entry) {
            if (($entry['host'] ?? '') !== $host) continue;
            if (self::hamming((string)($entry['h'] ?? ''), $dhash) <= 6) {
                return count($entry['e'] ?? []) >= self::SITE_LOGO_ENTITIES;
            }
        }
        return false;
    }

    /** Records an image's perceptual fingerprint against a host and entity (artist/app) to learn generic site logos. */
    public static function rememberImage(string $kind, ?string $host, string $dhash, string $entityKey): void
    {
        if (!self::enabled() || $host === null || $host === '' || $dhash === '') return;
        $entityKey = SongNames::key($entityKey);
        if ($entityKey === '') return;
        $model = self::load($kind);
        $matched = null;
        foreach ($model['l'] as $i => $entry) {
            if (($entry['host'] ?? '') === $host && self::hamming((string)($entry['h'] ?? ''), $dhash) <= 6) {
                $matched = $i;
                break;
            }
        }
        if ($matched === null) {
            $model['l'][] = ['host' => $host, 'h' => $dhash, 'e' => [$entityKey]];
        } else {
            $entities = is_array($model['l'][$matched]['e'] ?? null) ? $model['l'][$matched]['e'] : [];
            if (in_array($entityKey, $entities, true)) return;
            $entities[] = $entityKey;
            $model['l'][$matched]['e'] = array_slice($entities, 0, 5);
        }
        self::save($kind, $model);
    }

    // ── Smart Text Intelligence (Zero-ML Persian/English NLP) ──────────────

    /** Removes Telegram channel handles, URLs, and Iranian/foreign site watermarks from titles/artists/tags. */
    public static function cleanWatermark(?string $text): ?string
    {
        if ($text === null) return null;
        $s = WebPage::line($text);
        $s = preg_replace('/https?:\/\/\S+|(?:www\.|t\.me\/|telegram\.me\/|instagram\.com\/)\S+|@[a-z0-9_]{3,}/iu', ' ', $s) ?? $s;
        $s = preg_replace('/[\(\[]\s*(?:www\.)?[a-z0-9-]+\.(?:ir|com|net|org|me|co|music|app|dl)\s*[\)\]]/iu', ' ', $s) ?? $s;
        $s = preg_replace('/\s*[-–—|»•]\s*(?:فارسروید|سافت\s*98|سافت\s*۹۸|یاس\s*دانلود|موزیک\s*فا|نکس\s*وان\s*موزیک|آپ\s*موزیک|فاز\s*موزیک|ملودی\s*فا|رادیو\s*جوان|farsroid|soft98|yasdl|music-?fa|nex1music|upmusics|fazmusic|radiojavan)\s*$/iu', '', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        $s = preg_replace('/^[\s\-–—|•·:]+|[\s\-–—|•·:]+$/u', '', $s) ?? $s;
        return $s === '' ? null : $s;
    }

    /**
     * Lightweight extractive Persian/English description cleaner & summarizer for apps:
     * strips SEO download fluff ("دانلود رایگان ... با لینک مستقیم از فارسروید") and
     * picks the 1-2 most informative sentences describing what the app actually does.
     */
    public static function cleanAppAbout(?string $meta, ?string $ld, array $paragraphs, string $appName = ''): ?string
    {
        $sources = array_values(array_filter([$ld, $meta, ...array_slice($paragraphs, 0, 5)], fn ($s) => is_string($s) && trim($s) !== ''));
        if (!$sources) return null;

        $stripSeo = function (string $s): string {
            $s = self::cleanWatermark($s) ?? '';
            $s = preg_replace('/^(?:دانلود\s+(?:رایگان\s+|جدیدترین\s+|آخرین\s+)?(?:نسخه\s*(?:جدید|اصلی|کامل|رسمی)?\s*)?(?:برنامه|اپلیکیشن|نرم[\x{200C} ]?افزار|بازی)?\s*[^.!؟\n]{0,65}?(?:برای\s+(?:اندروید|ویندوز|گوشی)|با\s+لینک\s+مستقیم|رایگان)\s*[-–—:|،.]?\s*)/iu', '', $s) ?? $s;
            $s = preg_replace('/(?:با\s+لینک\s+مستقیم(?:\s+و\s+رایگان)?|از\s+(?:وب[\x{200C} ]?)?سایت\s+\S+|در\s+سایت\s+\S+|همین\s+حالا\s+دانلود\s+کنید|در\s+ادامه\s+مطلب(?:\s+همراه\s+ما\s+باشید)?|پیشنهاد\s+می[\x{200C} ]?کنیم\s+حتماً\s+دانلود\s+کنید|رایگان\s+دانلود\s+کنید)[^.!؟\n]*/iu', '', $s) ?? $s;
            $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
            return preg_replace('/^[\s\-–—|•·،,:]+|[\s\-–—|•·،,:]+$/u', '', $s) ?? $s;
        };

        $sentences = [];
        foreach ($sources as $idx => $raw) {
            $cleaned = $stripSeo($raw);
            if ($cleaned === '') continue;
            $parts = preg_split('/(?<=[.!؟?])\s+|\R+/u', $cleaned) ?: [$cleaned];
            foreach ($parts as $part) {
                $part = preg_replace('/^[\s\-–—|•·]+|[\s\-–—|•·]+$/u', '', $part) ?? $part;
                $len = mb_strlen($part);
                if ($len < 12) continue;
                $score = $idx === 0 ? 18.0 : ($idx === 1 ? 14.0 : 10.0);
                if ($len >= 28 && $len <= 220) $score += 18;
                elseif ($len <= 320) $score += 6;
                else $score -= 10;
                if (preg_match('/(?:پیام[\x{200C} ]?رسان|فیلترشکن|مرورگر|پخش[\x{200C} ]?کننده|ویرایش|مدیریت|امنیت|سرعت|سریع|ساده|کاربردی|قدرتمند|هوشمند|رایگان|متن[\x{200C} ]?باز|پشتیبانی|ابزار|مسیریاب|موسیقی|ویدئو|عکس|زنگ|ساعت|زمان[\x{200C} ]?سنج|chat|messenger|fast|secure|privacy|browser|player|editor|vpn|proxy|open[\s-]?source|lightweight|tool|utility|clock|music|video|photo)/iu', $part)) {
                    $score += 20;
                }
                if (preg_match('/(?:دانلود\s+(?:نسخه|فایل|رایگان)|لینک\s+مستقیم|نسخه\s+مود|مود\s+شده|کرک\s+شده|کانال\s+تلگرام|پسورد\s+فایل|رمز\s+فایل|کلیک\s+کنید|فارسروید|سافت\s*98|سافت\s*۹۸|یاس\s*دانلود|click here|download now|free download|cracked|modded)/iu', $part)) {
                    $score -= 35;
                }
                if ($appName !== '' && mb_strlen($appName) >= 3 && SongNames::answers($appName, $part) >= 0.8) {
                    $score += 6;
                }
                $key = SongNames::plain($part);
                if ($key !== '' && (!isset($sentences[$key]) || $score > $sentences[$key]['score'])) {
                    $sentences[$key] = ['text' => $part, 'score' => $score];
                }
            }
        }
        if (!$sentences) {
            $fallback = $stripSeo($sources[0]);
            return $fallback !== '' ? mb_substr($fallback, 0, 260) : null;
        }
        uasort($sentences, fn ($a, $b) => $b['score'] <=> $a['score']);
        $picked = [];
        $totalLen = 0;
        foreach (ModelChoice::description($appName, $sentences) as $entry) {
            if ($entry['score'] < 0 && $picked) break;
            $t = $entry['text'];
            $len = mb_strlen($t);
            if ($picked && $totalLen + $len + 1 > 260) continue;
            $picked[] = $t;
            $totalLen += $len + 1;
            if (count($picked) >= 2 || $totalLen >= 160) break;
        }
        $result = trim(implode(' ', $picked));
        return $result === '' ? null : mb_substr($result, 0, 260);
    }

    /**
     * Infers semantic Persian genre/mood tags from song lyrics, title, and page words
     * using a compact lexicon (requires >=2 distinct signals for lyrics to stay high-precision).
     *
     * @return string[]
     */
    public static function inferMoodWords(string $title, ?string $lyrics, array $words = []): array
    {
        static $lexicon = [
            'غمگین' => ['دلتنگی', 'دلتنگ', 'اشک', 'گریه', 'بغض', 'تنهایی', 'تنها', 'جدایی', 'حسرت', 'زخم', 'غصه', 'افسوس', 'رفتی', 'شکسته', 'تاریک', 'غم', 'درد', 'heartbreak', 'tears', 'lonely', 'crying', 'pain', 'sad'],
            'عاشقانه' => ['عاشق', 'عاشقی', 'عشق', 'دوستت', 'قلبم', 'آغوش', 'بوسه', 'چشمات', 'چشمانت', 'دیوونتم', 'معشوق', 'جانم', 'دلبری', 'عزیزم', 'love', 'heart', 'darling', 'kiss', 'romance', 'forever'],
            'شاد' => ['رقص', 'برقص', 'شادی', 'جشن', 'مهمونی', 'مهمانی', 'عروسی', 'تولد', 'بخند', 'لبخند', 'هورا', 'امشب', 'شاد', 'dance', 'party', 'celebrate', 'happy', 'groove'],
            'سنتی' => ['غزل', 'تار', 'سه تار', 'سنتور', 'کمانچه', 'تصنیف', 'مولانا', 'حافظ', 'سعدی', 'ساقی', 'میخانه', 'باده', 'خرابات', 'صبا'],
            'رپ' => ['بیت', 'فلو', 'دیس', 'میکروفن', 'خیابون', 'هیپ هاپ', 'قافیه', 'فری استایل', 'freestyle', 'hiphop', 'bars', 'rapper'],
            'مداحی' => ['کربلا', 'حسین', 'عاشورا', 'محرم', 'ابوالفضل', 'عباس', 'زینب', 'نوحه', 'روضه', 'سینه زنی', 'بین الحرمین', 'مداحی', 'صلوات'],
            'آرامش بخش' => ['لالایی', 'آرامش', 'خواب', 'سکوت', 'نسیم', 'رویا', 'مهتاب', 'باران', 'دریا', 'calm', 'sleep', 'relax', 'ambient', 'lofi', 'peaceful'],
            'تیتراژ' => ['تیتراژ', 'سریال', 'فیلم', 'سینمایی', 'soundtrack', 'ost'],
            'ریمیکس' => ['ریمیکس', 'میکس', 'دی جی', 'remix', 'mashup', 'club mix'],
        ];
        $titlePlain = ' ' . SongNames::plain($title . ' ' . implode(' ', $words)) . ' ';
        $lyricsPlain = $lyrics !== null && $lyrics !== '' ? (' ' . SongNames::plain($lyrics) . ' ') : '';
        if (trim($titlePlain) === '' && trim($lyricsPlain) === '') return [];

        $hits = [];
        foreach ($lexicon as $mood => $terms) {
            $score = 0;
            foreach ($terms as $term) {
                $p = SongNames::plain($term);
                if ($p === '') continue;
                if (strpos($titlePlain, " $p ") !== false) $score += 2;
                elseif ($lyricsPlain !== '' && strpos($lyricsPlain, " $p ") !== false) $score += 1;
            }
            if ($score >= 2) $hits[$mood] = $score;
        }
        arsort($hits);
        return array_slice(array_keys($hits), 0, 2);
    }

    // ── Smart Discovery & Typo-Tolerant Fuzzy Search ───────────────────────

    /**
     * Scores a discovered page link by how likely it is to be an actual song or app
     * page rather than a tutorial, biography, news post, music video, or promo page.
     */
    public static function scoreLink(array $link, string $kind): float
    {
        $url = (string)($link['url'] ?? '');
        $text = (string)($link['text'] ?? '');
        $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
        $hay = $text . ' ' . strtr($path, '-_/.', '    ');

        $score = empty($link['frame']) ? 12.0 : -15.0;
        if (!empty($link['picture'])) $score += 8.0;
        if (count(SongNames::words($text, false)) >= 2) $score += 6.0;

        // Strong negative cues: blog/news/tutorials/biographies/ads are rarely downloadable items.
        $nonItem = (bool)preg_match('/(?<![\p{L}])(?:آموزش|مقاله|مقالات|بیوگرافی|زندگینامه|اخبار|خبر|نقد\s+و\s+بررسی|راهنما|سوالات\s+متداول|تبلیغات|تماس\s+با|درباره\s+ما|قوانین|کد\s+پیشواز|رینگتون|والپیپر|پس[\x{200C} ]?زمینه)(?![\p{L}])|\/(?:news|blog|article|tutorial|guide|how-to|biography|review|faq|wallpaper|ringtone)\b/iu', $hay);
        if ($nonItem) $score -= 60.0;

        if ($kind === Agent::MUSIC) {
            if (preg_match('/(?:موزیک[\x{200C} ]?ویدیو|ویدیو[\x{200C} ]?کلیپ|نماهنگ|تیزر|کارائوکه|پخش\s*دمو|پخش\s*ب[هه‌]?زودی|ب[هه‌][\x{200C}\s]*زودی\s+منتشر|در\s+انتظار\s+پخش|فال\s+آهنگ|درخواست\s+آهنگ|اپلیکیشن\s+|کپی\s*رایت|music[-_ ]?video|video[-_ ]?clip|karaoke|\.mp4\b)|\/(?:user-playlist|app)(?:\/|$)/iu', $hay . ' ' . $path)) {
                $score -= 55.0;
                $nonItem = true;
            }
            if (!$nonItem && preg_match('/(?:دانلود\s+آهنگ|آهنگ|موزیک|ترانه|به[\x{200C} ]?نام|بنام|\s[-–—]\s|\/(?:music|song|songs|track|tracks|single-tracks|download-song|mp3|album)\b)/iu', $hay)) {
                $score += 20.0;
            }
            if (!$nonItem && preg_match('#/(?:single-tracks|download-song)/\d+/?$|/\d{5,}/[a-z0-9-]+/?$#i', $path)) {
                $score += 14.0;
            }
        } else {
            if (preg_match('/(?:نسخه\s+مود|مود\s+شده|کرک\s+شده|آموزش\s+نصب|\/(?:mod-only|crack|keygen)\b)/iu', $hay) && !preg_match('/بدون\s*مود/iu', $hay)) {
                $score -= 28.0;
            }
            if (!$nonItem && preg_match('/(?:دانلود|نسخه|ورژن|برنامه|اپلیکیشن|نرم[\x{200C} ]?افزار|اندروید|ویندوز|\bv?\d+\.\d+|\/(?:app|apps|software|android|windows|download|apk|releases)\b)/iu', $hay)) {
                $score += 20.0;
            }
        }
        return $score;
    }

    /** Orders candidate links so probing opens genuine song/app pages first, saving requests on weak hardware. */
    public static function rankLinks(array $links, string $kind): array
    {
        if (!self::enabled() || count($links) < 2) return $links;
        $indexed = [];
        foreach (array_values($links) as $i => $link) {
            $indexed[] = ['i' => $i, 's' => self::scoreLink($link, $kind), 'link' => $link];
        }
        usort($indexed, fn ($a, $b) => ($b['s'] <=> $a['s']) ?: ($a['i'] <=> $b['i']));
        return array_column($indexed, 'link');
    }

    /**
     * Generates up to 3 progressively broader clean search queries for a wanted name:
     * 1) Cleaned core phrase, 2) Persian<->English/Finglish alias, 3) Short distinctive fallback.
     *
     * @return string[]
     */
    public static function expandQueries(string $wanted, string $kind = Agent::MUSIC): array
    {
        $clean = trim(preg_replace('/^(?:دانلود|دریافت|نصب|پخش|شنیدن|download)\s+(?:رایگان\s+)?(?:جدیدترین\s+)?(?:نسخه\s+)?(?:آهنگ|اهنگ|موزیک|ترانه|برنامه|اپلیکیشن|نرم[\x{200C} ]?افزار|بازی|song|music|app)?\s*(?:جدید\s+)?/iu', '', WebPage::line($wanted)) ?? $wanted);
        $clean = trim(preg_replace('/\s+(?:به[\x{200C} ]?نام|بنام|برای\s+اندروید|برای\s+ویندوز|با\s+لینک\s+مستقیم|نسخه\s+جدید|کیفیت\s*\d+)\b/iu', ' ', $clean) ?? $clean);
        $core = implode(' ', SongNames::words($clean)) ?: $clean;

        $queries = [];
        $push = function (?string $q) use (&$queries) {
            $q = trim(preg_replace('/\s+/u', ' ', (string)$q) ?? '');
            if ($q !== '' && !in_array($q, $queries, true)) $queries[] = $q;
        };
        $push($core);
        $push(SongNames::searchFallback($clean));

        // 3rd fallback: for "Artist - Title" songs, try the title or longest 2 tokens; for apps, try Latin/core brand.
        if ($kind === Agent::MUSIC) {
            $parsed = SongNames::fromTitle($clean);
            if ($parsed['sure'] && $parsed['title'] !== null && mb_strlen($parsed['title']) >= 3) {
                $push($parsed['title']);
            }
        }
        $words = SongNames::words($clean);
        if (count($words) >= 3) {
            $push(implode(' ', array_slice($words, 0, 2)));
        }
        return array_slice($queries, 0, 3);
    }

    /**
     * Typo-tolerant semantic relevance score (0..1) combining SongNames::answers()
     * with O(N) character-bigram Dice similarity and content-type mismatch penalties.
     */
    public static function fuzzyScore(string $wanted, string $candidate, string $kind = ''): float
    {
        $base = SongNames::answers($wanted, $candidate);
        $score = $base;
        if ($score < 0.85) {
            $need = SongNames::words($wanted);
            $have = SongNames::words($candidate, false);
            if ($need && $have) {
                $sum = 0.0;
                foreach ($need as $nw) {
                    $best = 0.0;
                    foreach ($have as $hw) {
                        $d = self::bigramDice($nw, $hw);
                        if ($d > $best) $best = $d;
                    }
                    $sum += $best;
                }
                $fuzzy = ($sum / count($need)) * 0.92;
                if ($fuzzy > $score) $score = $fuzzy;
            }
        }
        // Penalize mismatched media/article types unless the user explicitly asked for them.
        $wPlain = SongNames::plain($wanted);
        $cPlain = SongNames::plain($candidate);
        if ($kind !== Agent::APPS && preg_match('/(?:موزیک ویدیو|ویدیو کلیپ|نماهنگ|بیوگرافی|کد پیشواز|اموزش|music video)/u', $cPlain)
            && !preg_match('/(?:ویدیو|کلیپ|نماهنگ|video)/u', $wPlain)) {
            $score *= 0.45;
        }
        if ($kind === Agent::APPS && preg_match('/(?:اموزش|نقد و بررسی|اخبار|مود شده|کرک شده|tutorial|review)/u', $cPlain)
            && !preg_match('/(?:اموزش|مود|کرک|بدون مود)/u', $wPlain)) {
            $score *= 0.5;
        }
        return max(0.0, min(1.0, $score));
    }

    /** Fast O(N) Unicode character bigram Dice similarity for catching typos (e.g. شادمه <-> شادمهر). */
    public static function bigramDice(string $a, string $b): float
    {
        $a = SongNames::plain($a);
        $b = SongNames::plain($b);
        if ($a === '' || $b === '') return 0.0;
        if ($a === $b) return 1.0;
        $ca = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $cb = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($ca) < 2 || count($cb) < 2) return 0.0;
        $ba = [];
        for ($i = 0; $i < count($ca) - 1; $i++) {
            $g = $ca[$i] . $ca[$i + 1];
            $ba[$g] = ($ba[$g] ?? 0) + 1;
        }
        $matches = 0;
        $tb = count($cb) - 1;
        for ($i = 0; $i < $tb; $i++) {
            $g = $cb[$i] . $cb[$i + 1];
            if (!empty($ba[$g])) {
                $matches++;
                $ba[$g]--;
            }
        }
        return (2.0 * $matches) / ((count($ca) - 1) + $tb);
    }

    // ── Admin Summary ──────────────────────────────────────────────────────

    /** Compact AI status & learned preferences summary for the web admin panel. */
    public static function summary(string $kind): array
    {
        $model = self::load($kind);
        $favs = [];
        $avoid = [];
        foreach ($model['f'] as $key => $stat) {
            if (strncmp($key, 'src:', 4) === 0 || strncmp($key, 'rate:', 5) === 0 || strncmp($key, 'signed:', 7) === 0) continue;
            $y = (int)($stat[0] ?? 0);
            $n = (int)($stat[1] ?? 0);
            $label = (string)($stat[2] ?? '');
            if ($label === '' || $y + $n < 2) continue;
            if ($y > $n) $favs[$label] = $y - $n + $y / ($y + $n);
            elseif ($n > $y) $avoid[$label] = $n - $y + $n / ($y + $n);
        }
        arsort($favs);
        arsort($avoid);
        $logosBlocked = count(array_filter($model['l'], fn ($e) => count($e['e'] ?? []) >= self::SITE_LOGO_ENTITIES));
        return [
            'enabled' => self::enabled(),
            'learn' => self::learning(),
            'min_score' => self::minScore(),
            'samples' => $model['yes'] + $model['no'],
            'accepted' => $model['yes'],
            'refused' => $model['no'],
            'sections_learned' => count($model['s']),
            'logos_blocked' => $logosBlocked,
            'favorites' => array_slice(array_keys($favs), 0, 6),
            'avoided' => array_slice(array_keys($avoid), 0, 6),
        ];
    }

    /** @return string[] */
    private static function tokens(string $text): array
    {
        static $stop = null;
        $stop = $stop ?? array_flip(self::STOP);
        $out = [];
        foreach (SongNames::words($text, false) as $w) {
            if (mb_strlen($w) < 3 || isset($stop[$w]) || ctype_digit($w)) continue;
            $out[$w] = true;
        }
        return array_keys($out);
    }
}
