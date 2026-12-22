<?php

namespace Tests\Unit;

use App\Node\Changes;
use PHPUnit\Framework\TestCase;

/** Which statements make an answer prepared for the nodes obsolete. */
class NodeChangesTest extends TestCase
{
    public static function statements(): array
    {
        $users = [Changes::USERS];
        $wallets = [Changes::WALLETS];
        $nodes = [Changes::NODES];
        return [
            // Everything that decides who may connect and with which limits.
            'ban' => ['update `v2_user` set `banned` = ?, `v2_user`.`updated_at` = ? where `id` = ?', $users],
            'sqlite quoting' => ['update "v2_user" set "device_limit" = ? where "id" = ?', $users],
            'no quoting, lower case' => ['update v2_user set u=0, d=0 where id in (1,2)', $users],
            'traffic of the last minute' => ["UPDATE v2_user SET\n  u = u + CASE id WHEN 1 THEN 5 ELSE 0 END, updated_at = 1 WHERE id IN (1)", $users],
            'a purchase' => ['update `v2_user` set `balance` = ?, `plan_id` = ?, `group_id` = ? where `id` = ?', [Changes::USERS, Changes::WALLETS]],
            'joined update' => ['update `v2_user` inner join `v2_plan` on `v2_plan`.`id` = `v2_user`.`plan_id` set `v2_user`.`speed_limit` = 5', [Changes::USERS, Changes::WALLETS]],
            'new account' => ['insert into `v2_user` (`email`, `balance`) values (?, ?)', [Changes::USERS, Changes::WALLETS]],
            'deleted account' => ['delete from `v2_user` where `id` = ?', [Changes::USERS, Changes::WALLETS]],
            'emptied' => ['truncate table `v2_user`', [Changes::USERS, Changes::WALLETS]],
            'grant' => ['insert into `v2_user_group` (`user_id`, `group_id`) values (?, ?)', $users],
            'grant paid for' => ['update `v2_user_group` set `is_paid` = ? where `id` = ?', $users],
            'price of a group' => ['update `v2_server_group` set `price_per_gb` = ? where `id` = ?', [Changes::USERS, Changes::NODES]],
            'node' => ['update `v2_server_vless` set `port` = ? where `id` = ?', $nodes],
            'node of any protocol' => ['insert into `v2_server_shadowquic` (`name`) values (?)', $nodes],
            'route' => ['delete from `v2_server_route` where `id` = ?', $nodes],
            'charge' => ['update `v2_user` set `balance` = ?, `v2_user`.`updated_at` = ? where `id` = ?', $wallets],
            'leading space' => ["\n   update `v2_user` set `banned` = 1", $users],

            // What happens all the time and changes nothing a node sees.
            'login' => ['update `v2_user` set `last_login_at` = ?, `updated_at` = ? where `id` = ?', []],
            'last seen, by another column' => ['update `v2_user` set `t` = ? where `id` = ? and `banned` = 0', []],
            'grant counters' => ['update `v2_user_group` set `unbilled_bytes` = ? where `user_id` = ?', []],
            'order' => ['update `v2_order` set `status` = ? where `user_id` in (select `id` from `v2_user`)', []],
            'statistics' => ['insert into `v2_stat_user` (`user_id`, `u`, `d`) values (?, ?, ?)', []],
            'a table with a longer name' => ['update `v2_user_group_usage` set `u` = ? where `user_id` = ?', []],
            'read' => ['select * from `v2_user` where `banned` = 0', []],
            'read in brackets of a union' => ['(select `id` from `v2_user`) union (select `user_id` from `v2_user_group`)', []],
            'schema question' => ['show tables like ?', []],
            'savepoint' => ['SAVEPOINT trans2', []],
        ];
    }

    /** @dataProvider statements */
    public function testAStatementTouchesWhatItWrites(string $sql, array $versions): void
    {
        $touched = Changes::touchedBy($sql);
        sort($touched);
        sort($versions);
        $this->assertSame($versions, $touched);
    }

    public function testDirectEditsAreFoundAboutAsSoonAsTheNextPull(): void
    {
        foreach ([5 => 10, 15 => 10, 30 => 15, 60 => 30, 600 => 30] as $pull => $seconds) {
            $this->assertSame($seconds, Changes::maxAge($pull));
        }
    }
}
