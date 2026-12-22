<?php

namespace App\Node;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Knows when an answer prepared for the nodes may no longer be right.
 *
 * Every node asks for its settings and its users each pull interval, and the
 * answer is nearly always the one it already has. Finding that out used to
 * take a query over all accounts and half a megabyte of JSON, per node. Now an
 * answer is kept together with the versions below, and a version is replaced
 * the moment the panel writes something that could change the answer: any
 * statement of any code path, because the database connection itself is
 * watched rather than models or controllers.
 *
 * What the panel does not write itself (a row edited in phpMyAdmin) cannot be
 * seen this way. For that, answers also expire: see maxAge().
 */
final class Changes
{
    /** Who may use which group, and each account's id, uuid and limits. */
    public const USERS = 'NODE_SYNC_VERSION_USERS';
    /** Wallet balances. They decide access to priced groups only, and are written far more often. */
    public const WALLETS = 'NODE_SYNC_VERSION_WALLETS';
    /** Nodes, their groups and their routes. */
    public const NODES = 'NODE_SYNC_VERSION_NODES';
    /** There while the node tables were compared with their checksum a short time ago. */
    public const NODES_CHECKED = 'NODE_SYNC_NODES_CHECKED';
    private const NODES_SUM = 'NODE_SYNC_NODES_SUM';

    private const USER_COLUMNS = '/(?<!\w)(?:id|uuid|group_id|banned|u|d|transfer_enable|expired_at|speed_limit|device_limit)(?!\w)/i';
    private const GRANT_COLUMNS = '/(?<!\w)(?:id|user_id|group_id|expired_at|is_paid)(?!\w)/i';

    /** @var array<string,array<string,bool>> versions touched by a transaction that is still open, by connection */
    private static array $pending = [];

    public static function watch(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, static function (QueryExecuted $query) {
            // DB::raw() arrives here as the object it is.
            $sql = (string)$query->sql;
            // Nine in ten statements are reads.
            if (($sql[0] ?? 's') === 's') {
                return;
            }
            $versions = self::touchedBy($sql);
            if (!$versions) {
                return;
            }
            if ($query->connection->transactionLevel() > 0) {
                // Nobody else can see the row yet. Replaced now, the version
                // would label an answer still built from the old rows.
                self::$pending[$query->connectionName] = (self::$pending[$query->connectionName] ?? []) + array_fill_keys($versions, true);
            } else {
                self::renew($versions);
            }
        });
        $events->listen(TransactionCommitted::class, static function (TransactionCommitted $event) {
            if (isset(self::$pending[$event->connectionName]) && $event->connection->transactionLevel() === 0) {
                $versions = array_keys(self::$pending[$event->connectionName]);
                unset(self::$pending[$event->connectionName]);
                self::renew($versions);
            }
        });
        $events->listen(TransactionRolledBack::class, static function (TransactionRolledBack $event) {
            if ($event->connection->transactionLevel() === 0) {
                unset(self::$pending[$event->connectionName]);
            }
        });
    }

    /**
     * The versions a statement makes obsolete. Unsure means yes: a version
     * replaced for nothing costs one query, a missed one leaves a node with
     * users it should no longer serve.
     *
     * @return string[]
     */
    public static function touchedBy(string $sql): array
    {
        // A union is read as "(select ...) union (select ...)".
        $head = ltrim(substr($sql, 0, 400), " \n\r\t(");
        if (preg_match('/^(?:select|show|set|savepoint|release|describe|explain|pragma|create|begin|start|commit|rollback)\b/i', $head)
            || !preg_match_all('/(?<!\w)v2_(?:user|user_group|server_\w+)(?!\w)/i', $head, $found)) {
            return [];
        }
        $tables = array_unique(array_map('strtolower', $found[0]));
        $columns = null;
        if (preg_match('/^update\s+[`"]?(\w+)[`"]?\s+set\s/i', $head, $update)) {
            // Only the table being updated changes, and only in the columns
            // between SET and WHERE. A login or a charge writes neither an
            // account's access nor its limits.
            $tables = array_intersect([strtolower($update[1])], $tables);
            $sql = ltrim($sql, " \n\r\t(");
            $end = strripos($sql, ' where ');
            $columns = substr($sql, strlen($update[0]), $end === false ? null : max(0, $end - strlen($update[0])));
        }
        $versions = [];
        foreach ($tables as $table) {
            if ($table === 'v2_user') {
                if ($columns === null || preg_match(self::USER_COLUMNS, $columns)) {
                    $versions[] = self::USERS;
                }
                if ($columns === null || preg_match('/(?<!\w)balance(?!\w)/i', $columns)) {
                    $versions[] = self::WALLETS;
                }
            } elseif ($table === 'v2_user_group') {
                if ($columns === null || preg_match(self::GRANT_COLUMNS, $columns)) {
                    $versions[] = self::USERS;
                }
            } elseif ($table === 'v2_server_group') {
                // A group's price decides which grants need a funded wallet.
                array_push($versions, self::USERS, self::NODES);
            } else {
                $versions[] = self::NODES;
            }
        }
        return array_values(array_unique($versions));
    }

    /** @param string[] $versions */
    public static function renew(array $versions): void
    {
        foreach ($versions as $version) {
            try {
                Cache::forever($version, 'v' . bin2hex(random_bytes(8)));
            } catch (\Throwable $e) {
                // Never let this fail the purchase or the edit that caused it.
                // The answers expire on their own a few seconds later.
                Log::warning('Node answers not renewed after a change: ' . $e->getMessage());
            }
        }
    }

    /**
     * The versions in force. Read them before the rows an answer is built
     * from: a change in between then makes the answer obsolete, never current.
     *
     * @param string[] $names
     * @return array<string,string>
     */
    public static function versions(array $names): array
    {
        $versions = [];
        foreach (Cache::many($names) as $name => $version) {
            if (!is_string($version)) {
                self::renew([$name]);
                $version = Cache::get($name);
            }
            $versions[$name] = (string)$version;
        }
        return $versions;
    }

    /** @param array<string,string> $versions as an answer was labelled */
    public static function current(array $versions): bool
    {
        return $versions && !in_array('', $versions, true) && Cache::many(array_keys($versions)) === $versions;
    }

    /**
     * The version of the nodes, after making sure at most every $maxAge
     * seconds that nobody else changed them. The tables hold a few dozen rows
     * in all, so the database compares them whole in a millisecond or two;
     * that one look serves every node, however many there are.
     */
    public static function nodes(int $maxAge): string
    {
        if (Cache::add(self::NODES_CHECKED, 1, $maxAge)) {
            $sum = self::nodesChecksum();
            if (Cache::get(self::NODES_SUM) !== $sum) {
                self::renew([self::NODES]);
                Cache::forever(self::NODES_SUM, $sum);
            }
        }
        return self::versions([self::NODES])[self::NODES];
    }

    private static function nodesChecksum(): string
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return 'none';
        }
        $tables = [];
        foreach ($connection->select("SHOW TABLES LIKE 'v2\\_server\\_%'") as $row) {
            $table = (string)current((array)$row);
            // Not a node table, and in old installations a very large one.
            if ($table !== 'v2_server_log') {
                $tables[] = $connection->getQueryGrammar()->wrapTable($table);
            }
        }
        sort($tables);
        return 'sum:' . sha1(json_encode($tables ? $connection->select('CHECKSUM TABLE ' . implode(', ', $tables)) : []));
    }

    /**
     * Seconds after which an answer is prepared again even though the panel
     * changed nothing: half a pull interval, so that a change made directly in
     * the database arrives about as soon as it did without any of this.
     */
    public static function maxAge(int $pullInterval): int
    {
        return min(30, max(10, intdiv($pullInterval, 2)));
    }
}
