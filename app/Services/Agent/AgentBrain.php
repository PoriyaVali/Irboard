<?php

namespace App\Services\Agent;

/**
 * Lightweight, zero-dependency local AI engine for the music and app agents.
 *
 * It learns directly from the admin's approvals, refusals, and section choices
 * using a compact smoothed Naive Bayes preference model persisted in
 * `v2_agent_setting` (`brain_music`, `brain_app`), scores every discovered song,
 * app, and chart offer on a 0..100 scale with short Persian explanations,
 * predicts custom music sections, orders search sources by historical success,
 * and adapts polling intervals when a source stays quiet.
 *
 * Security invariants (robots.txt, SSRF/DNS pinning, APK signer checks, and
 * mod/crack blocking) are never relaxed by the brain.
 */
final class AgentBrain
{
    /** Maximum learned features and section mappings kept per brain model (~20-35 KB JSON). */
    private const MAX_FEATURES = 260;
    private const MAX_SECTIONS = 140;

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

    /** @return array{v: int, yes: int, no: int, f: array<string, array{0: int, 1: int, 2: string}>, s: array<string, array<int, int>>} */
    public static function load(string $kind): array
    {
        $kind = $kind === Agent::APPS ? Agent::APPS : Agent::MUSIC;
        if (isset(self::$cache[$kind])) return self::$cache[$kind];
        $raw = Agent::setting("brain_$kind");
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) $decoded = [];
        return self::$cache[$kind] = [
            'v' => 1,
            'yes' => max(0, (int)($decoded['yes'] ?? 0)),
            'no' => max(0, (int)($decoded['no'] ?? 0)),
            'f' => is_array($decoded['f'] ?? null) ? $decoded['f'] : [],
            's' => is_array($decoded['s'] ?? null) ? $decoded['s'] : [],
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

        if (!empty($ctx['doubt'])) $score = min($score, 48);
        return self::verdict($score, $reasons, $ctx['min_score'] ?? self::DEFAULT_MIN_SCORE);
    }

    /**
     * Evaluates a fetched installer package (APK/EXE/MSI).
     *
     * @param array{name: string, platform: string, package: ?string, version: ?string, signer: ?string, size: int, has_icon: bool, about: ?string, builds: int, source_id: int, host: ?string, doubt: ?string, official_host: bool, min_score?: int} $ctx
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

    /** Orders searchable sources so historically reliable, high-hit sites are queried first. */
    public static function rankSources(array $sources): array
    {
        if (!self::enabled() || count($sources) < 2) return $sources;
        usort($sources, function ($a, $b) {
            $score = function ($s): float {
                $st = Agent::unpack($s->state ?? null);
                $br = is_array($st['brain'] ?? null) ? $st['brain'] : [];
                $tries = (int)($br['s_try'] ?? 0);
                $hits = (int)($br['s_hit'] ?? 0);
                $hitRate = ($hits + 1.0) / ($tries + 2.0);
                $misses = (int)($st['misses'] ?? 0);
                return $hitRate - min(0.5, $misses * 0.15);
            };
            return ($score($b) <=> $score($a)) ?: ((int)$a->id <=> (int)$b->id);
        });
        return $sources;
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
        return [
            'enabled' => self::enabled(),
            'learn' => self::learning(),
            'min_score' => self::minScore(),
            'samples' => $model['yes'] + $model['no'],
            'accepted' => $model['yes'],
            'refused' => $model['no'],
            'sections_learned' => count($model['s']),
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
