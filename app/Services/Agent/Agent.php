<?php

namespace App\Services\Agent;

use App\Models\MusicSection;
use App\Services\MusicFiles;
use App\Services\MusicLibrary;
use App\Services\MusicUsage;
use App\Services\StoreFiles;
use App\Services\TelegramService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * The agents that fetch songs for the app's music page (MusicAgent) and apps
 * for its store (AppAgent) from the sites and lists an admin gives them.
 *
 * A source is such a site or list. Looking at it gives items, one row for
 * each address or wanted name, ever: whatever became of it - added, refused,
 * a song the library has - it is never fetched a second time by itself. Each
 * item is one small job that may fail and be tried again without the others
 * noticing, so a run can stop anywhere and the next goes on.
 *
 * What is found waits for an admin's word unless the source publishes by
 * itself. `agent:run` does the work every minute; see docs/agents.md.
 */
final class Agent
{
    public const MUSIC = 'music';
    public const APPS = 'app';

    /** To be done, or to be tried again at next_at. */
    public const FRESH = 'new';
    /** Fetched; an admin decides. */
    public const WAITS = 'waiting';
    public const ADDED = 'added';
    /** The library has it. */
    public const SAME = 'duplicate';
    public const FAILED = 'failed';
    /** A wanted name no site has yet; looked for again every day. */
    public const MISSING = 'missing';
    public const REFUSED = 'rejected';
    /** Was there before the source was added, or more than its daily share. */
    public const OLD = 'old';
    /** A page of several songs, each an item of its own now. */
    public const OPENED = 'opened';
    /** An app seen on a page; not downloaded before an admin wants it. */
    public const OFFERED = 'offered';

    /** An app in one of these is looked at again with its source. */
    private const FOLLOWED = [self::ADDED, self::WAITS];

    public const STATES = [self::FRESH, self::WAITS, self::ADDED, self::SAME, self::FAILED, self::MISSING, self::REFUSED, self::OLD, self::OPENED, self::OFFERED];

    public const DEFAULTS = [
        // Admins hear on Telegram about what came in.
        'notify' => 1,
        // Lightweight local AI brain: scoring, taste learning, smart sections & adaptive intervals.
        'ai' => 1,
        'ai_learn' => 1,
        'ai_min_score' => AgentBrain::DEFAULT_MIN_SCORE,
    ];

    /** When a failed item is tried again, in seconds; after the last it stays failed. */
    private const AGAIN = [900, 7200, 43200, 86400];

    /** Seconds between two messages to the admins. */
    private const QUIET = 3600;

    public static function ready(): bool
    {
        static $ready = null;
        $ready = $ready ?? new \WeakMap();
        $connection = DB::connection();
        if (isset($ready[$connection])) return true;
        foreach (['source', 'item', 'setting'] as $table) if (!Schema::hasTable('v2_agent_' . $table)) return false;
        if (!MusicLibrary::ready()) return false;
        return $ready[$connection] = true;
    }

    /** @return class-string<MusicAgent>|class-string<AppAgent> */
    private static function worker(string $kind): string
    {
        return $kind === self::APPS ? AppAgent::class : MusicAgent::class;
    }

    // ── Settings ───────────────────────────────────────────────────────────

    public static function setting(string $name): ?string
    {
        try {
            $value = DB::table('v2_agent_setting')->where('name', $name)->value('value');
        } catch (\Illuminate\Database\QueryException $e) {
            $value = null;
        }
        return $value ?? (isset(self::DEFAULTS[$name]) ? (string)self::DEFAULTS[$name] : null);
    }

    public static function keep(string $name, $value): void
    {
        DB::table('v2_agent_setting')->updateOrInsert(['name' => $name], ['value' => $value === null ? null : (string)$value]);
    }

    public static function settings(): array
    {
        return [
            'notify' => self::setting('notify') === '1',
            'ai' => AgentBrain::enabled(),
            'ai_learn' => AgentBrain::learning(),
            'ai_min_score' => AgentBrain::minScore(),
        ];
    }

    public static function saveSettings(array $input): void
    {
        if (array_key_exists('notify', $input)) self::keep('notify', filter_var($input['notify'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        if (array_key_exists('ai', $input)) self::keep('ai', filter_var($input['ai'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        if (array_key_exists('ai_learn', $input)) self::keep('ai_learn', filter_var($input['ai_learn'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        if (array_key_exists('ai_min_score', $input) && is_numeric($input['ai_min_score'])) {
            self::keep('ai_min_score', min(95, max(0, (int)$input['ai_min_score'])));
        }
        if (!empty($input['reset_brain'])) {
            $target = is_string($input['reset_brain']) && in_array($input['reset_brain'], [self::MUSIC, self::APPS], true)
                ? $input['reset_brain']
                : (in_array($input['kind'] ?? null, [self::MUSIC, self::APPS], true) ? (string)$input['kind'] : null);
            AgentBrain::reset($target);
        }
        AgentBrain::forget();
    }

    // ── Sources ────────────────────────────────────────────────────────────

    /** What a source of this kind may be told besides its address. */
    public static function options(string $kind, array $input): array
    {
        $sections = MusicLibrary::ids($input['sections'] ?? []);
        $yes = fn ($key, $default) => filter_var($input[$key] ?? $default, FILTER_VALIDATE_BOOLEAN);
        $text = fn ($key) => mb_substr(trim((string)($input[$key] ?? '')), 0, 500);
        $int = fn ($key, $min, $max, $default) => is_numeric($input[$key] ?? null) ? min($max, max($min, (int)$input[$key])) : $default;
        if ($kind === self::APPS) {
            $platforms = array_values(array_intersect(AppFinder::PLATFORMS, (array)($input['platforms'] ?? [])));
            $rawArch = (string)($input['prefer_arch'] ?? 'universal');
            $preferArch = in_array($rawArch, ['universal', 'arm64-v8a', 'armeabi-v7a'], true) ? $rawArch : 'universal';
            return [
                'platforms' => $platforms ?: AppFinder::PLATFORMS,
                'search' => $yes('search', true),
                'include' => $text('include'),
                'exclude' => $text('exclude'),
                'max_mb' => $int('max_mb', 5, 1024, 400),
                'require_signed' => $yes('require_signed', false),
                'allow_beta' => $yes('allow_beta', false),
                'keep_builds' => $yes('keep_builds', true),
                'min_score' => $int('min_score', 0, 95, 0),
                'link_only' => $yes('link_only', false),
                'prefer_arch' => $preferArch,
                'max_age_days' => $int('max_age_days', 0, 3650, 0),
                'fallback_search' => $yes('fallback_search', true),
                'allow_mod' => $yes('allow_mod', false),
            ];
        }
        $rawQuality = $input['quality'] ?? 128;
        $quality = is_numeric($rawQuality) && in_array((int)$rawQuality, [0, 128, 320], true) ? (int)$rawQuality : 128;
        $rawLang = (string)($input['lang'] ?? 'any');
        $lang = in_array($rawLang, ['any', 'fa', 'foreign'], true) ? $rawLang : 'any';
        $minDuration = $int('min_duration', 15, 600, 45);
        $maxDuration = $int('max_duration', 0, 7200, 0);
        if ($maxDuration > 0 && $maxDuration < $minDuration) $maxDuration = $minDuration;
        return [
            // Fixed sections; none lets the agent and AI brain choose among the admin's.
            'sections' => $sections ? MusicSection::whereIn('id', $sections)->pluck('id')->map(fn ($id) => (int)$id)->all() : [],
            // 0 = highest available quality, 128, or 320.
            'quality' => $quality,
            // The songs that were there before, too, little by little.
            'old' => $yes('old', false),
            // Wanted names are looked for on this site.
            'search' => $yes('search', true),
            'include' => $text('include'),
            'exclude' => $text('exclude'),
            'min_duration' => $minDuration,
            'max_duration' => $maxDuration,
            'min_bitrate' => $int('min_bitrate', 0, 320, 0),
            'lang' => $lang,
            'skip_remix' => $yes('skip_remix', false),
            'min_score' => $int('min_score', 0, 95, 0),
            'link_only' => $yes('link_only', false),
            'fetch_lyrics' => $yes('fetch_lyrics', true),
            'prefer_persian' => $yes('prefer_persian', true),
            'max_age_days' => $int('max_age_days', 0, 3650, 0),
        ];
    }

    public static function saveSource(array $input): int
    {
        $id = (int)($input['id'] ?? 0);
        $row = $id ? DB::table('v2_agent_source')->find($id) : null;
        if ($id && !$row) abort(404, 'این منبع یافت نشد');
        $kind = $row->kind ?? (($input['kind'] ?? '') === self::APPS ? self::APPS : self::MUSIC);
        $address = trim((string)($input['address'] ?? $row->address ?? ''));
        $wanted = trim(str_replace("\r\n", "\n", (string)($input['wanted'] ?? $row->wanted ?? '')));
        if ($address !== '') {
            if (!preg_match('#^https?://#i', $address)) $address = 'https://' . ltrim($address, '/');
            $address = WebReader::encoded($address);
            if (!filter_var($address, FILTER_VALIDATE_URL) || strlen($address) > 1000) abort(422, 'این نشانی معتبر نیست');
        } elseif ($wanted === '') {
            abort(422, $kind === self::APPS ? 'نشانی صفحهٔ برنامه را وارد کنید' : 'نشانی سایت یا فهرست آهنگ‌ها را وارد کنید');
        }
        if (strlen($wanted) > 200000 || substr_count($wanted, "\n") > 2000) abort(422, 'فهرست بیش از حد بلند است؛ حداکثر ۲۰۰۰ خط');
        $number = function (string $key, int $least, int $most, int $default) use ($input, $row) {
            $value = $input[$key] ?? $row->$key ?? $default;
            return is_numeric($value) ? min($most, max($least, (int)$value)) : $default;
        };
        $name = trim((string)($input['name'] ?? $row->name ?? ''));
        $changed = !$row || $address !== (string)$row->address || $wanted !== (string)$row->wanted;
        $now = time();
        $values = [
            'kind' => $kind,
            'name' => mb_substr($name !== '' ? $name : ($address !== '' ? WebReader::site($address) : 'فهرست من'), 0, 120),
            'address' => $address === '' ? null : $address,
            'wanted' => $wanted === '' ? null : $wanted,
            'enabled' => filter_var($input['enabled'] ?? $row->enabled ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'auto' => filter_var($input['auto'] ?? $row->auto ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'every' => $number('every', 30, 10080, $kind === self::APPS ? 1440 : 360),
            'per_day' => $number('per_day', 0, 500, 10),
            'options' => json_encode(self::options($kind, ($input['options'] ?? null) ?: (self::unpack($row->options ?? null)))),
            'updated_at' => $now,
        ];
        // Another site is read in another way.
        if (!$row || $address !== (string)$row->address) $values['state'] = null;
        if ($changed) $values['next_at'] = 0;
        if ($row) {
            DB::table('v2_agent_source')->where('id', $id)->update($values);
            return $id;
        }
        return (int)DB::table('v2_agent_source')->insertGetId($values + ['created_at' => $now]);
    }

    /** The source goes, with what still waited; what was added stays. */
    public static function dropSource(int $id): void
    {
        $source = DB::table('v2_agent_source')->find($id);
        if (!$source) abort(404, 'این منبع یافت نشد');
        $waiting = DB::table('v2_agent_item')->where('source_id', $id)->where('state', self::WAITS)->get()->all();
        DB::table('v2_agent_source')->where('id', $id)->delete();
        DB::table('v2_agent_item')->where('source_id', $id)->delete();
        self::worker($source->kind)::discard($waiting);
    }

    /** The source is looked at in the next minute. */
    public static function runSource(int $id): void
    {
        $source = DB::table('v2_agent_source')->where('id', $id);
        // Asked first: a second press in the same second changes no row.
        if (!$source->exists()) abort(404, 'این منبع یافت نشد');
        $source->update(['next_at' => 0, 'enabled' => 1, 'updated_at' => time()]);
    }

    // ── Items ──────────────────────────────────────────────────────────────

    /** The same address or name gives the same mark, however it was written. [part] tells apart what one address has several of. */
    public static function mark(string $of, string $part = ''): string
    {
        if (preg_match('#^https?://#i', $of)) {
            $of = preg_replace(['#^https?://(?:www\.)?#i', '~\#.*$~', '#/+$#'], '', rawurldecode($of));
        } else {
            $of = implode(' ', SongNames::words($of));
        }
        return sha1(mb_strtolower($of) . ($part === '' ? '' : "\n$part"));
    }

    /**
     * Notes [found] (url, part, name, data) as items of the source, in this
     * order; those it has already stay as they are. Returns how many are new.
     */
    public static function note(object $source, array $found, string $state = self::FRESH, ?string $note = null): int
    {
        $rows = [];
        $now = time();
        foreach ($found as $one) {
            $mark = self::mark($one['mark'] ?? $one['url'] ?? $one['name'], $one['part'] ?? '');
            $rows[$mark] = $rows[$mark] ?? [
                'source_id' => $source->id,
                'kind' => $source->kind,
                'mark' => $mark,
                'url' => $one['url'] ?? null,
                'name' => mb_substr((string)($one['name'] ?? ''), 0, 250),
                'state' => $state,
                'note' => $note,
                'data' => json_encode($one['data'] ?? (object)[], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $new = 0;
        foreach (array_chunk(array_values($rows), 100) as $some) $new += DB::table('v2_agent_item')->insertOrIgnore($some);
        return $new;
    }

    public static function change(object $item, array $values): void
    {
        if (isset($values['data']) && is_array($values['data'])) $values['data'] = json_encode($values['data'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (isset($values['note'])) $values['note'] = mb_substr($values['note'], 0, 250);
        if (isset($values['name'])) $values['name'] = mb_substr($values['name'], 0, 250);
        DB::table('v2_agent_item')->where('id', $item->id)->update($values + ['updated_at' => time()]);
        foreach ($values as $key => $value) $item->$key = $value;
    }

    public static function unpack(?string $json): array
    {
        $data = json_decode((string)$json, true);
        return is_array($data) ? $data : [];
    }

    // ── The work ───────────────────────────────────────────────────────────

    /**
     * Looks at the sources whose time has come and does their items, until
     * [seconds] are over. Returns what happened, for the log.
     */
    public static function work(int $seconds): array
    {
        $until = microtime(true) + $seconds;
        ModelChoice::begin($until);
        $did = ['looked' => 0, 'done' => 0];
        AppFinder::forget();
        MusicAgent::forget();
        AgentBrain::forget();
        while (microtime(true) < $until) {
            $source = DB::table('v2_agent_source')->where('enabled', 1)->where('next_at', '<=', time())->orderBy('next_at')->orderBy('id')->first();
            if (!$source) break;
            self::look($source);
            $did['looked']++;
        }
        while (microtime(true) < $until) {
            $item = self::next();
            if (!$item) break;
            self::take($item);
            $did['done']++;
        }
        self::report();
        if (self::untidy()) self::tidy();
        return $did;
    }

    /** Whether the next run would have anything to do; asked every minute, and noted: it shows that somebody asks. */
    public static function due(): bool
    {
        if (!self::ready()) return false;
        self::keep('last_run', time());
        return DB::table('v2_agent_source')->where('enabled', 1)->where('next_at', '<=', time())->exists()
            || self::next() !== null || self::untold()->isNotEmpty() || self::untidy();
    }

    private static function untidy(): bool
    {
        return (int)self::setting('tidied_at') < time() - 86400;
    }

    /** Once a day: files nobody uses, halves of files nobody went on with, addresses of a server that is gone. */
    private static function tidy(): void
    {
        self::keep('tidied_at', time());
        foreach (glob(MusicFiles::incoming() . '/agent-*') ?: [] as $left) if (@filemtime($left) < time() - 3 * 86400) @unlink($left);
        try {
            StoreFiles::follow();
            StoreFiles::clean(AppAgent::waiting());
        } catch (Throwable $e) {
            self::why($e);
        }
    }

    private static function look(object $source): void
    {
        $state = self::unpack($source->state);
        // First, so that a look that kills this process is not the first thing the next one does.
        DB::table('v2_agent_source')->where('id', $source->id)->update(['next_at' => time() + $source->every * 60]);
        $last = ['at' => time(), 'new' => 0, 'trouble' => null];
        $again = null;
        try {
            [$new, $state] = self::worker($source->kind)::look($source, $state);
            $last['new'] = $new;
            $state['misses'] = 0;
        } catch (Throwable $e) {
            $last['trouble'] = self::why($e);
            $state['misses'] = ($state['misses'] ?? 0) + 1;
            // A site that is down for a moment is asked again soon, but not for ever.
            if ($e instanceof WebTrouble && $e->passing && $state['misses'] <= 3) $again = time() + 600 * $state['misses'];
        }
        $interval = AgentBrain::nextInterval((int)$source->every, $state, $last['new'], $last['trouble'] !== null);
        $state['last'] = $last;
        $values = ['state' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
        if ($again && $again < time() + $interval) $values['next_at'] = $again;
        elseif ($interval !== (int)$source->every * 60) $values['next_at'] = time() + $interval;
        DB::table('v2_agent_source')->where('id', $source->id)->update($values);
    }

    /** The next item that may be done now: of a source that is on and has not had its daily share. */
    private static function next(): ?object
    {
        $sources = DB::table('v2_agent_source')->where('enabled', 1)->get(['id', 'per_day'])->keyBy('id');
        // Apps the store has first: they are few, and a newer version of one is no new app.
        $followed = DB::table('v2_agent_item')->where('kind', self::APPS)->whereIn('state', self::FOLLOWED)->whereIn('source_id', $sources->keys())
            ->where('next_at', '>', 0)->where('next_at', '<=', time())->orderBy('next_at')->orderBy('id')->first();
        if ($followed) return $followed;
        $today = MusicUsage::dayEnds() - 86400;
        $done = DB::table('v2_agent_item')->whereIn('source_id', $sources->keys())->where('done_at', '>=', $today)
            ->whereIn('state', [self::WAITS, self::ADDED, self::REFUSED])->groupBy('source_id')->selectRaw('source_id, count(*) as n')->pluck('n', 'source_id');
        $open = $sources->filter(fn ($s) => !$s->per_day || ($done[$s->id] ?? 0) < $s->per_day)->keys();
        // What an admin asked for by hand has no daily share, nor does its source have to be on.
        return DB::table('v2_agent_item')->whereIn('state', [self::FRESH, self::MISSING])->where('next_at', '<=', time())
            ->where(fn ($query) => $query->whereIn('source_id', $open)->orWhere('next_at', 1))
            ->orderByDesc(DB::raw('next_at = 1'))->orderBy('tries')->orderBy('id')->first();
    }

    private static function take(object $item): void
    {
        $source = DB::table('v2_agent_source')->find($item->source_id);
        $followed = $item->kind === self::APPS && in_array($item->state, self::FOLLOWED, true);
        $item->asked = (int)$item->next_at === 1;
        // Counted before the work: a file that kills the process is not tried
        // for ever. Whatever else goes wrong ends below, the last time as well.
        if ($item->state === self::FRESH && $item->tries > count(self::AGAIN)) {
            self::change($item, ['state' => self::FAILED, 'note' => 'کار ایجنت هر بار سر این مورد نیمه‌تمام ماند؛ شاید فایل آن خراب است', 'done_at' => time()]);
            return;
        }
        self::change($item, ['tries' => $item->tries + 1, 'next_at' => time() + (self::AGAIN[$item->tries] ?? 86400)]);
        try {
            self::worker($item->kind)::take($item, $source);
        } catch (Throwable $e) {
            $passing = $e instanceof WebTrouble ? $e->passing : !($e instanceof HttpException && $e->getStatusCode() < 500);
            $give = !$passing || $item->tries > count(self::AGAIN);
            if ($followed) {
                // The store goes on with the version it has, and the next look at the source asks again.
                self::change($item, ($give ? ['next_at' => 0] : []) + ($item->state === self::ADDED ? ['note' => self::why($e)] : []));
                return;
            }
            self::change($item, ['state' => $give ? self::FAILED : self::FRESH, 'note' => self::why($e), 'done_at' => time()]);
        }
    }

    private static function why(Throwable $e): string
    {
        if ($e instanceof WebTrouble || $e instanceof HttpException) return $e->getMessage();
        self::log(get_class($e) . ' ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        return 'خطای داخلی؛ جزئیات در گزارش سرور است';
    }

    /** The day's log may be root's until the scheduler has seen to it: no reason to stop working. */
    private static function log(string $text): void
    {
        try {
            Log::warning("agent: $text");
        } catch (Throwable $e) {
            // Nowhere to say it.
        }
    }

    // ── Wanted names ───────────────────────────────────────────────────────

    /** The sources of this kind whose sites are asked for wanted names. */
    public static function searchable(string $kind): array
    {
        return DB::table('v2_agent_source')->where('kind', $kind)->where('enabled', 1)->whereNotNull('address')->orderBy('id')->get()
            ->filter(fn ($s) => self::options($kind, self::unpack($s->options))['search'] && !in_array(WebReader::site($s->address), ['github.com', 'gitlab.com', 'codeberg.org', 'sourceforge.net'], true))->all();
    }

    /**
     * Highest scoring matches first. If some sources failed temporarily,
     * callers can retry after exhausting the candidates from other sources.
     * @param WebTrouble|null $retry Temporary error from a search endpoint, if any.
     */
    public static function search(string $kind, string $wanted, ?string $excludeSite = null, ?WebTrouble &$retry = null): array
    {
        $pages = [];
        $retry = null;
        $trouble = null;
        $asked = [];
        $hits = 0;
        $exclude = $excludeSite !== null ? WebReader::site($excludeSite) : null;
        foreach (AgentBrain::rankSources(self::searchable($kind), $kind) as $source) {
            $site = WebReader::site($source->address);
            if (isset($asked[$site]) || ($exclude !== null && $site === $exclude)) continue;
            $asked[$site] = true;
            $state = self::unpack($source->state);
            $before = $state;
            $found = [];
            $temporary = false;
            try {
                $found = SitePages::search($source->address, $wanted, $state, $kind);
                foreach ($found as $position => $page) {
                    // For equal scores try the top result of each site before deeper matches.
                    $key = explode('#', $page['url'], 2)[0];
                    if (!isset($pages[$key]) || $page['score'] > $pages[$key]['score']) {
                        $pages[$key] = $page + ['position' => $position, 'source_id' => (int)$source->id];
                    }
                }
            } catch (WebTrouble $e) {
                $temporary = $e->passing;
                if ($temporary) $retry = $e;
                $trouble = $e;
            }
            if (!$temporary) AgentBrain::recordSearch($state, !empty($found));
            if ($state !== $before) DB::table('v2_agent_source')->where('id', $source->id)->update(['state' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
            if ($found) $hits++;
            // Gather hits from up to 3 sources so if site #1 lacks a usable file (e.g. XAPK-only or coming-soon), callers recover from site #2/#3.
            if ($hits >= 3) break;
        }
        if (!$pages && $trouble) throw $retry ?? $trouble;
        usort($pages, fn ($a, $b) => ($b['score'] <=> $a['score']) ?: ($a['position'] <=> $b['position']));
        return ModelChoice::rank($kind, $wanted, $pages);
    }

    // ── What an admin decides ──────────────────────────────────────────────

    /** @return object[] the items among [ids] in one of [states] */
    private static function chosen(array $ids, array $states): array
    {
        return DB::table('v2_agent_item')->whereIn('id', MusicLibrary::ids($ids))->whereIn('state', $states)->orderBy('id')->get()->all();
    }

    /** What waited is published; an app that was only offered is fetched. */
    public static function accept(array $ids, ?array $options = null): int
    {
        $count = 0;
        foreach (self::chosen($ids, [self::WAITS, self::OFFERED]) as $item) {
            if ($item->state === self::OFFERED) {
                self::worker($item->kind)::feedback($item, true);
                self::change($item, ['state' => self::FRESH, 'tries' => 0, 'next_at' => 1, 'data' => ['chosen' => true] + self::unpack($item->data)]);
            } else {
                self::worker($item->kind)::publish($item, $options);
                self::worker($item->kind)::feedback($item, true, isset($options['sections']) ? MusicLibrary::ids((array)$options['sections']) : null);
                self::change($item, ['state' => self::ADDED]);
            }
            $count++;
        }
        return $count;
    }

    public static function refuse(array $ids): int
    {
        $items = self::chosen($ids, [self::WAITS, self::OFFERED, self::FRESH, self::MISSING, self::FAILED]);
        foreach ($items as $item) {
            if (in_array($item->state, [self::WAITS, self::OFFERED], true)) self::worker($item->kind)::feedback($item, false);
            self::change($item, ['state' => self::REFUSED]);
        }
        foreach ([self::MUSIC, self::APPS] as $kind) self::worker($kind)::discard(array_filter($items, fn ($i) => $i->kind === $kind));
        return count($items);
    }

    /** Fetches again what failed, and manually brings what was left out (old/over-quota, duplicate, or refused). */
    public static function again(array $ids, bool $publish = false): int
    {
        $items = self::chosen($ids, [self::FAILED, self::MISSING, self::REFUSED, self::OLD, self::SAME, self::FRESH, self::OFFERED]);
        foreach ($items as $item) {
            $data = self::unpack($item->data);
            unset($data['refused']);
            if ($item->state === self::SAME) $data['anyway'] = true;
            if (in_array($item->state, [self::OLD, self::REFUSED], true)) $data['manual'] = true;
            if ($item->state === self::OFFERED) $data['chosen'] = true;
            if ($publish) $data['publish_now'] = true;
            self::change($item, ['state' => self::FRESH, 'tries' => 0, 'next_at' => 1, 'note' => null, 'data' => $data]);
        }
        return count($items);
    }

    // ── What an admin sees ─────────────────────────────────────────────────

    public static function forAdmin(string $kind): array
    {
        if ($kind === self::MUSIC) MusicAgent::settle();
        $counts = [];
        foreach (DB::table('v2_agent_item')->where('kind', $kind)->groupBy('source_id', 'state')->selectRaw('source_id, state, count(*) as n')->get() as $row) {
            $counts[$row->source_id][$row->state] = (int)$row->n;
        }
        $sources = DB::table('v2_agent_source')->where('kind', $kind)->orderBy('id')->get()->map(function ($source) use ($counts) {
            $state = self::unpack($source->state);
            return [
                'id' => (int)$source->id,
                'name' => $source->name,
                'address' => $source->address,
                'wanted' => $source->wanted,
                'enabled' => (bool)$source->enabled,
                'auto' => (bool)$source->auto,
                'every' => (int)$source->every,
                'per_day' => (int)$source->per_day,
                'options' => self::options($source->kind, self::unpack($source->options)),
                'last' => $state['last'] ?? null,
                'health' => is_array($state['brain'] ?? null) ? $state['brain'] : null,
                'next_at' => (int)$source->next_at,
                'counts' => (object)($counts[$source->id] ?? []),
            ];
        })->all();
        $total = [];
        foreach ($counts as $some) foreach ($some as $state => $n) $total[$state] = ($total[$state] ?? 0) + $n;
        return [
            'settings' => self::settings(),
            'brain' => AgentBrain::summary($kind),
            'sources' => $sources,
            'counts' => (object)$total,
            'waiting' => self::items($kind, ['state' => 'waiting'])['items'],
            'last_run' => (int)self::setting('last_run'),
        ];
    }

    /** One page of items: `state` is waiting, done, trouble, left, old or all. */
    public static function items(string $kind, array $input): array
    {
        if ($kind === self::MUSIC) MusicAgent::settle();
        $groups = [
            'waiting' => [self::WAITS, self::OFFERED],
            'done' => [self::ADDED],
            'trouble' => [self::FAILED, self::MISSING],
            'left' => [self::SAME, self::OLD, self::REFUSED],
            'old' => [self::OLD],
            'all' => array_values(array_diff(self::STATES, [self::OPENED])),
        ];
        $query = DB::table('v2_agent_item')->where('kind', $kind)->whereIn('state', $groups[$input['state'] ?? 'all'] ?? $groups['all']);
        if (!empty($input['source_id'])) $query->where('source_id', (int)$input['source_id']);
        $q = trim((string)($input['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 120)) . '%';
            $query->where(fn ($sub) => $sub->where('name', 'like', $like)->orWhere('note', 'like', $like)->orWhere('url', 'like', $like));
        }
        $total = (clone $query)->count();
        $size = min(200, max(1, (int)($input['size'] ?? 100)));
        $rows = $query->orderByDesc('id')->offset(max(0, (int)($input['page'] ?? 1) - 1) * $size)->limit($size)->get()->all();
        return ['total' => $total, 'items' => self::worker($kind)::describe($rows)];
    }

    // ── Telling the admins ─────────────────────────────────────────────────

    /** What came in since the last message, once it is time for the next one. */
    private static function untold(): Collection
    {
        $since = (int)self::setting('told_at');
        if (self::setting('notify') !== '1' || $since > time() - self::QUIET) return collect();
        return DB::table('v2_agent_item')->where('done_at', '>', $since)->whereIn('state', [self::ADDED, self::WAITS])->orderBy('id')->get();
    }

    /** One message for all that came in since the last one, at most every hour. */
    private static function report(): void
    {
        $items = self::untold();
        if ($items->isEmpty()) return;
        $since = (int)self::setting('told_at');
        $lines = [];
        foreach ([self::MUSIC => '🎵 ایجنت موزیک', self::APPS => '📦 ایجنت برنامه‌ها'] as $kind => $title) {
            $groups = $items->where('kind', $kind)->groupBy(function ($item) use ($since) {
                if ($item->state === self::WAITS) return 'منتظر تأیید شماست';
                return (self::unpack($item->data)['updated'] ?? 0) > $since ? 'به‌روز شد' : 'اضافه شد';
            });
            if ($groups->isNotEmpty()) $lines[] = $title;
            foreach ($groups as $what => $some) {
                $lines[] = $some->count() . ' مورد ' . $what . ': ' . $some->take(5)->pluck('name')->implode('، ') . ($some->count() > 5 ? ' و …' : '');
            }
        }
        self::keep('told_at', time());
        try {
            // Names come from strangers; these signs would be read as formatting.
            (new TelegramService())->sendMessageWithAdmin(str_replace(['*', '`', '[', ']'], ['', '', '(', ')'], implode("\n", $lines)));
        } catch (Throwable $e) {
            self::log('no Telegram message: ' . $e->getMessage());
        }
    }

    /** What a source would give, without adding anything: for the "check" button. */
    public static function test(array $input): array
    {
        $address = trim((string)($input['address'] ?? ''));
        if ($address === '') abort(422, 'نشانی را وارد کنید');
        if (!preg_match('#^https?://#i', $address)) $address = "https://$address";
        AppFinder::forget();
        try {
            return self::worker(($input['kind'] ?? '') === self::APPS ? self::APPS : self::MUSIC)::test($address, $input);
        } catch (WebTrouble $e) {
            abort(422, $e->getMessage());
        }
    }
}
