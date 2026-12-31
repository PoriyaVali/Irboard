<?php

namespace App\Services;

use App\Models\MusicTrack;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What accounts do with the songs: the daily download limit, likes, and the
 * plays and downloads the statistics are made of.
 *
 * Playing is unlimited. Downloads are counted here and not in the app, so the
 * limit is one for the account, however many phones it is on. A day is a day
 * in Iran: the count starts again at midnight there.
 */
final class MusicUsage
{
    /** Iran has had one offset, +03:30, all year since 2022. */
    private const TEHRAN = 12600;

    /** The same song counts as played once in this time, for one account. */
    private const PLAY_AGAIN = 1800;

    /** The day in Iran at [time], as yyyymmdd. */
    public static function day(?int $time = null): int
    {
        return (int)gmdate('Ymd', ($time ?? time()) + self::TEHRAN);
    }

    /** When the day in Iran ends. */
    public static function dayEnds(?int $time = null): int
    {
        $local = ($time ?? time()) + self::TEHRAN;
        return $local - $local % 86400 + 86400 - self::TEHRAN;
    }

    // ── The daily limit ────────────────────────────────────────────────────

    /**
     * @return array{limit: int, used: int, left: int, tracks: int[], allowed: bool, reason: ?string, resets_at: int}
     *   `tracks` are today's songs: one of them again costs nothing.
     */
    public static function quota(int $userId, array $settings): array
    {
        $tracks = DB::table('v2_music_download')->where('user_id', $userId)->where('day', self::day())
            ->orderBy('id')->pluck('track_id')->map(fn ($id) => (int)$id)->all();
        $reason = null;
        if ($settings['daily_limit'] === 0) $reason = 'off';
        elseif ($settings['active_only'] && !self::active($userId)) $reason = 'subscription';
        $left = max(0, $settings['daily_limit'] - count($tracks));
        return [
            'limit' => $settings['daily_limit'],
            'used' => count($tracks),
            'left' => $reason === null ? $left : 0,
            'tracks' => $tracks,
            'allowed' => $reason === null,
            'reason' => $reason ?? ($left === 0 ? 'limit' : null),
            'resets_at' => self::dayEnds(),
        ];
    }

    private static function active(int $userId): bool
    {
        $user = User::find($userId);
        return $user && (new UserService())->isAvailable($user);
    }

    /**
     * One download of [track] for the account, if today still has one.
     * The answer is the quota after it, with `granted`.
     */
    public static function download(int $userId, MusicTrack $track, array $settings): array
    {
        // Two phones of one account can ask at the same moment.
        return Cache::lock('music_download_' . $userId, 10)->block(5, function () use ($userId, $track, $settings) {
            $quota = self::quota($userId, $settings);
            if (!$quota['allowed']) return ['granted' => false] + $quota;
            if (in_array((int)$track->id, $quota['tracks'], true)) return ['granted' => true] + $quota;
            if ($quota['left'] === 0) return ['granted' => false] + $quota;
            DB::table('v2_music_download')->insertOrIgnore([
                'user_id' => $userId, 'track_id' => $track->id, 'day' => self::day(), 'created_at' => time(),
            ]);
            self::count((int)$track->id, 'downloads');
            return ['granted' => true] + self::quota($userId, $settings);
        });
    }

    // ── Plays ──────────────────────────────────────────────────────────────

    /** Songs the account listened to; returns how many of them counted. */
    public static function played(int $userId, array $ids): int
    {
        $known = MusicTrack::whereIn('id', array_slice(MusicLibrary::ids($ids), 0, 100))->where('show', 1)->pluck('id');
        $count = 0;
        foreach ($known as $id) {
            if (!Cache::add("music_play_{$userId}_{$id}", 1, self::PLAY_AGAIN)) continue;
            self::count((int)$id, 'plays');
            $count++;
        }
        return $count;
    }

    private static function count(int $trackId, string $what): void
    {
        MusicTrack::where('id', $trackId)->toBase()->increment($what);
        DB::table('v2_music_day')->insertOrIgnore(['track_id' => $trackId, 'day' => self::day(), 'plays' => 0, 'downloads' => 0]);
        DB::table('v2_music_day')->where('track_id', $trackId)->where('day', self::day())->increment($what);
    }

    // ── Likes ──────────────────────────────────────────────────────────────

    /** @return int[] the songs the account likes, newest first */
    public static function liked(int $userId): array
    {
        return DB::table('v2_music_like')->where('user_id', $userId)->orderByDesc('created_at')->orderByDesc('track_id')
            ->limit(5000)->pluck('track_id')->map(fn ($id) => (int)$id)->all();
    }

    public static function like(int $userId, int $trackId, bool $on): void
    {
        if (!$on) {
            DB::table('v2_music_like')->where('user_id', $userId)->where('track_id', $trackId)->delete();
        } elseif (MusicTrack::where('id', $trackId)->exists()) {
            DB::table('v2_music_like')->insertOrIgnore(['user_id' => $userId, 'track_id' => $trackId, 'created_at' => time()]);
        }
    }

    // ── Statistics ─────────────────────────────────────────────────────────

    /** The last [days] days: every day, the songs that did best, and the accounts that downloaded. */
    public static function stats(int $days): array
    {
        $days = min(365, max(1, $days));
        $from = self::day(time() - ($days - 1) * 86400);
        $byDay = DB::table('v2_music_day')->where('day', '>=', $from)->groupBy('day')
            ->selectRaw('day, sum(plays) as plays, sum(downloads) as downloads')->get()->keyBy('day');
        $list = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = self::day(time() - $i * 86400);
            $list[] = ['day' => $day, 'plays' => (int)($byDay[$day]->plays ?? 0), 'downloads' => (int)($byDay[$day]->downloads ?? 0)];
        }
        $best = DB::table('v2_music_day')->where('day', '>=', $from)->groupBy('track_id')
            ->selectRaw('track_id, sum(plays) as plays, sum(downloads) as downloads')
            ->havingRaw('sum(plays) + sum(downloads) > 0')
            ->orderByRaw('sum(plays) desc, sum(downloads) desc')->limit(100)->get();
        return [
            'days' => $list,
            'plays' => array_sum(array_column($list, 'plays')),
            'downloads' => array_sum(array_column($list, 'downloads')),
            'downloaders' => (int)DB::table('v2_music_download')->where('day', '>=', $from)->distinct()->count('user_id'),
            'tracks' => $best->map(fn ($row) => ['id' => (int)$row->track_id, 'plays' => (int)$row->plays, 'downloads' => (int)$row->downloads])->all(),
        ];
    }

    /** Days nobody asks about any more; the totals stay on the songs. */
    public static function clean(): void
    {
        DB::table('v2_music_download')->where('day', '<', self::day(time() - 365 * 86400))->delete();
        DB::table('v2_music_day')->where('day', '<', self::day(time() - 400 * 86400))->delete();
    }
}
