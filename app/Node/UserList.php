<?php

namespace App\Node;

use App\Services\AddonBillingService;
use App\Services\NodeIntervals;
use App\Services\ServerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use MessagePack\Packer;

/**
 * The users of one set of groups, as the nodes with those groups get them.
 *
 * Read from the database once and shared by every node with the same groups,
 * until something changes it (see Changes), an account in it runs out, or
 * Changes::maxAge() has passed. What a change did to the list is kept too: a
 * node that says which list it has and that it understands changes is sent
 * those few users instead of all of them.
 *
 * A set of changes carries a hash of the list it leads to: sha1 over one line
 * per user, by ascending id and joined by "\n", each
 * "id,speed_limit,device_limit,uuid" with 0 for a limit that is not set. V2bX
 * computes the same over the list it ends up with, so it notices when the two
 * sides disagree and asks for the whole list again.
 */
final class UserList
{
    /** Kept for a day after the last change; prepared again when they are gone. */
    private const TTL = 86400;
    /** How far back a node may be, in changed lists and in changed users. */
    private const MAX_STEPS = 120;
    private const MAX_CHANGES = 4000;

    /** @var string[] */
    private array $groups;
    private string $key;
    /** @var array{etag:string,hash:string,count:int,versions:array<string,string>,until:int}|null */
    private ?array $head = null;
    /** @var array{etag:string,lines:array<int,string>}|null */
    private ?array $content = null;

    public function __construct(array $groupIds)
    {
        $groups = array_values(array_unique(array_map('strval', $groupIds)));
        sort($groups, SORT_STRING);
        $this->groups = $groups;
        $this->key = 'NODE_SYNC_LIST_' . sha1(implode(',', $groups));
    }

    /** The cache key of the list's head: what FastLane needs to compare an ETag. */
    public function key(): string
    {
        return $this->key;
    }

    public function etag(): string
    {
        return $this->head()['etag'];
    }

    /**
     * The whole list and its ETag, encoded as "msgpack" or "json".
     *
     * @return string[] [ETag, body]
     */
    public function whole(string $format): array
    {
        $etag = $this->etag();
        $bodyKey = $this->key . '_' . strtoupper($format);
        $stored = Cache::get($bodyKey);
        if (is_array($stored) && ($stored['etag'] ?? null) === $etag) {
            return [$etag, $stored['body']];
        }
        // Prepared by another request since, or pushed out of the cache: then
        // this request reads the list itself rather than mix two of them.
        $content = $this->content ?? Cache::get($this->key . '_CONTENT');
        if (!is_array($content) || $content['etag'] !== $etag) {
            $this->head = $this->prepare();
            $content = $this->content;
            $etag = $content['etag'];
        }
        $payload = ['users' => self::users($content['lines'])];
        $body = $format === 'msgpack' ? (new Packer())->pack($payload) : json_encode($payload);
        Cache::put($bodyKey, ['etag' => $etag, 'body' => $body], self::TTL);
        return [$etag, $body];
    }

    /**
     * What turns the list a node has into the current one, as MessagePack
     * {base, set: [users], del: [ids], hash}. `del` may name a user the node
     * never had, one that came and went in between. Null when the way is not
     * known or not worth it, and the node needs the whole list.
     *
     * @param string $known the node's If-None-Match header
     */
    public function changesSince(string $known): ?string
    {
        if (!preg_match('/[0-9a-f]{40}/', $known, $match)) {
            return null;
        }
        $etag = $this->etag();
        $steps = Cache::get($this->key . '_STEPS');
        if (!is_array($steps) || !$steps || end($steps)['to'] !== $etag) {
            return null;
        }
        $from = null;
        foreach ($steps as $index => $step) {
            if ($step['from'] === $match[0]) {
                $from = $index;
            }
        }
        if ($from === null) {
            return null;
        }
        $set = $removed = [];
        foreach (array_slice($steps, $from) as $step) {
            foreach ($step['del'] as $id) {
                unset($set[$id]);
                $removed[$id] = true;
            }
            foreach ($step['set'] as $id => $line) {
                $set[$id] = $line;
                unset($removed[$id]);
            }
        }
        if (count($set) + count($removed) > max(100, intdiv($this->head()['count'], 2))) {
            return null;
        }
        return (new Packer())->pack(['base' => $match[0], 'set' => self::users($set), 'del' => array_keys($removed), 'hash' => $this->head()['hash']]);
    }

    private function head(): array
    {
        if ($this->head !== null) {
            return $this->head;
        }
        $head = Cache::get($this->key);
        if (self::usable($head)) {
            return $this->head = $head;
        }
        // Many nodes ask within the same second, for instance after the
        // minute's traffic was counted: one prepares the list, the others wait.
        $lock = Cache::lock($this->key . '_LOCK', 30);
        for ($tries = 0; !($locked = $lock->get()) && $tries < 100; $tries++) {
            usleep(50000);
            $head = Cache::get($this->key);
            if (self::usable($head)) {
                return $this->head = $head;
            }
        }
        try {
            $head = Cache::get($this->key);
            return $this->head = self::usable($head) ? $head : $this->prepare();
        } finally {
            if ($locked) {
                $lock->release();
            }
        }
    }

    /** @param mixed $head */
    private static function usable($head): bool
    {
        return is_array($head) && time() <= ($head['until'] ?? 0) && Changes::current($head['versions']);
    }

    /** Reads the list from the database and shares it with the other nodes. */
    private function prepare(): array
    {
        $names = [Changes::USERS];
        if (array_intersect($this->groups, array_map('strval', array_keys(AddonBillingService::paidGroups(true))))) {
            $names[] = Changes::WALLETS;
        }
        $versions = Changes::versions($names);
        $now = time();
        $until = $now + Changes::maxAge(NodeIntervals::pull());
        $lines = $owners = $left = [];
        foreach ((new ServerService())->availableUserRows($this->groups, $now) as $id => $row) {
            // Nothing keeps two accounts from having one uuid, or none, after
            // an import for one. A node's cores refuse such a list, and one
            // account kept everybody on the node out.
            if (trim((string)$row->uuid) === '' || isset($owners[$row->uuid])) {
                $left[] = $id;
                continue;
            }
            $owners[$row->uuid] = true;
            // A limit that is not set stays empty. The uuid is last because it
            // is the one part that could contain a comma.
            $lines[$id] = $id . ',' . $row->speed_limit . ',' . $row->device_limit . ',' . $row->uuid;
            if ($row->valid_until !== null && $row->valid_until < $until) {
                $until = (int)$row->valid_until;
            }
        }
        if ($left && Cache::add('NODE_SYNC_LEFT_OUT_' . sha1(implode(',', $left)), 1, self::TTL)) {
            Log::warning('Users left out of the node lists because they have no UUID, or that of a user with a lower ID; reset their UUID: ' . implode(', ', $left));
        }
        $text = implode("\n", $lines);
        $etag = sha1($text);
        $this->content = ['etag' => $etag, 'lines' => $lines];

        $contentKey = $this->key . '_CONTENT';
        $before = Cache::get($contentKey);
        if (!is_array($before) || $before['etag'] !== $etag) {
            $this->remember($before, $etag, $lines);
            Cache::put($contentKey, $this->content, self::TTL);
        }
        $head = [
            'etag' => $etag,
            // No limit and a limit of 0 are the same number in V2bX.
            'hash' => sha1(str_replace(',,', ',0,', str_replace(',,', ',0,', $text))),
            'count' => count($lines),
            'versions' => $versions,
            'until' => $until,
        ];
        // Last, so that whoever sees it finds the rest.
        Cache::put($this->key, $head, self::TTL);
        return $head;
    }

    /**
     * Notes what changed between the previous list and this one.
     *
     * @param array{etag:string,lines:array<int,string>}|mixed $before
     * @param array<int,string>                                $lines
     */
    private function remember($before, string $etag, array $lines): void
    {
        $stepsKey = $this->key . '_STEPS';
        $steps = is_array($before) ? Cache::get($stepsKey) : null;
        $steps = is_array($steps) && $steps && end($steps)['to'] === $before['etag'] ? $steps : [];
        if (is_array($before)) {
            $steps[] = [
                'from' => $before['etag'],
                'to' => $etag,
                'set' => array_diff_assoc($lines, $before['lines']),
                'del' => array_keys(array_diff_key($before['lines'], $lines)),
            ];
        }
        $changes = 0;
        for ($first = count($steps); $first > 0; $first--) {
            $step = $steps[$first - 1];
            $changes += count($step['set']) + count($step['del']);
            if ($changes > self::MAX_CHANGES || count($steps) - $first >= self::MAX_STEPS) {
                break;
            }
        }
        Cache::put($stepsKey, array_slice($steps, $first), self::TTL);
    }

    /**
     * @param  array<int,string> $lines
     * @return array<int,array<string,int|string>> users as the nodes read them; a limit that is not set is left out
     */
    private static function users(array $lines): array
    {
        $users = [];
        foreach ($lines as $line) {
            [$id, $speed, $devices, $uuid] = explode(',', $line, 4);
            $user = ['id' => (int)$id, 'uuid' => $uuid];
            if ($speed !== '') {
                $user['speed_limit'] = (int)$speed;
            }
            if ($devices !== '') {
                $user['device_limit'] = (int)$devices;
            }
            $users[] = $user;
        }
        return $users;
    }
}
