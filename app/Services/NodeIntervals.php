<?php

namespace App\Services;

/**
 * How often V2bX pulls from the panel and pushes to it, as the nodes are told.
 *
 * Each pull is three requests (node config, user list, online list) and each
 * push two (traffic, online devices) plus three queued jobs and a Redis
 * receipt kept 24 hours. All of it scales with nodes / interval, so very
 * small values multiply the load for little gain: usage reaches the user
 * table only once a minute (traffic:update) and a device is counted for at
 * least 100 seconds (UniProxyController::aliveWindows). The floors below keep
 * a typo such as 1 from turning every node into a flood; 0 or an empty value
 * means the default, as V2bX itself treats it.
 */
final class NodeIntervals
{
    public const DEFAULT = 60;
    public const PULL_MIN = 5;
    public const PUSH_MIN = 10;

    public static function pull(): int
    {
        return self::effective(config('v2board.server_pull_interval', self::DEFAULT), self::PULL_MIN);
    }

    public static function push(): int
    {
        return self::effective(config('v2board.server_push_interval', self::DEFAULT), self::PUSH_MIN);
    }

    public static function effective($value, int $min): int
    {
        $seconds = is_numeric($value) ? (int)$value : 0;
        if ($seconds <= 0) {
            return self::DEFAULT;
        }
        return max($min, $seconds);
    }
}
