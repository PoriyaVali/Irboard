<?php

namespace App\Node;

use App\Support\BootCache;

/**
 * Answers a node without starting Laravel, when Laravel has already given the
 * answer and nothing it was made from has changed.
 *
 * Every pull interval a node asks for its settings, its users and the online
 * counts, and almost always gets what it has: 304. Starting the framework to
 * say so costs ten times as much as finding out. UniProxyController therefore
 * leaves a note for each node (publish()), and public/index.php asks here
 * first.
 *
 * It only ever says what Laravel would say. Whatever it does not recognise,
 * cannot verify or fails at is left to Laravel, which then also reports the
 * error: serve() returns false and has changed nothing.
 *
 * NODE_FAST_LANE=false in .env turns it off, as does BOOT_CACHE=false: without
 * the boot cache there is no way to know the settings here.
 *
 * Loaded before Composer's autoloader: no other classes than the ones
 * required below.
 */
final class FastLane
{
    /** Cache keys, each followed by "type#id". */
    public const USERS_OF = 'NODE_SYNC_USERS_OF_';
    public const CONFIG_OF = 'NODE_SYNC_CONFIG_OF_';
    /**
     * Seconds a note holds at most. Laravel then says it again: with other
     * code perhaps, after an update nobody announced.
     */
    public const NOTE_AGE = 300;

    private array $config;
    private string $bootId;
    private string $base;
    /** @var \Redis */
    private $redis;
    private string $prefix;

    public static function serve(string $base): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || !preg_match('#^/api/v1/server/UniProxy/(user|config|alivelist)(?:\?|$)#D', $_SERVER['REQUEST_URI'] ?? '', $match)) {
            return false;
        }
        try {
            require_once $base . '/app/Support/BootCache.php';
            require_once $base . '/app/Node/Changes.php';
            require_once $base . '/app/Node/OnlineCounts.php';
            $cache = BootCache::open($base);
            $config = $cache === null || $cache->id() === null || is_file($base . '/storage/framework/down') ? null : $cache->config();
            if ($config === null || !($config['app']['node_fast_lane'] ?? false)) {
                return false;
            }
            $answer = (new self($config, $cache->id(), $base))->answer($match[1], $_GET, $_SERVER);
        } catch (\Throwable $e) {
            return false;
        }
        if ($answer === null) {
            return false;
        }
        [$status, $headers, $body] = $answer;
        http_response_code($status);
        header('Cache-Control: no-cache, private');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $body;
        return true;
    }

    public function __construct(array $config, string $bootId, string $base)
    {
        $this->config = $config;
        $this->bootId = $bootId;
        $this->base = $base;
    }

    /**
     * @param array $query  as $_GET
     * @param array $server as $_SERVER
     * @return array{0:int,1:array<string,string>,2:string}|null null when Laravel has to answer
     */
    public function answer(string $question, array $query, array $server): ?array
    {
        $agent = $server['HTTP_USER_AGENT'] ?? '';
        $type = $query['node_type'] ?? '';
        $id = $query['node_id'] ?? '';
        $token = $query['token'] ?? '';
        if (!is_string($token) || $token === '' || $token !== ($this->config['v2board']['server_token'] ?? null)
            || !is_string($type) || !preg_match('/^[a-z0-9]{2,20}$/D', $type)
            || !is_string($id) || !preg_match('/^[1-9]\d{0,9}$/D', $id)
            // Laravel reads the parameters of such a request from its body.
            || stripos($server['CONTENT_TYPE'] ?? '', 'json') !== false
            // A browser: Middleware\CORS has something to add.
            || isset($server['HTTP_ORIGIN']) || isset($server['HTTP_REFERER'])
            // Middleware\UAfilter turns these away.
            || preg_match('#MicroMessenger|QQ/|python-requests#', $agent)
            || !$this->connect()) {
            return null;
        }
        $type = ['v2ray' => 'vmess', 'hysteria2' => 'hysteria'][$type] ?? $type;
        $node = $type . '#' . $id;
        $known = $server['HTTP_IF_NONE_MATCH'] ?? '';

        if ($question === 'config') {
            $published = $this->published(self::CONFIG_OF . $node);
            if ($published === null) {
                return null;
            }
            if ($known !== '' && strpos($known, $published['etag']) !== false) {
                return [304, ['ETag' => '"' . $published['etag'] . '"'], ''];
            }
            return [200, ['Content-Type' => 'application/json', 'ETag' => '"' . $published['etag'] . '"'], $published['body']];
        }

        if ($question === 'alivelist') {
            $limited = $this->published(self::USERS_OF . $node) === null ? null : $this->get(OnlineCounts::LIMITED);
            if (!is_array($limited) || time() > $limited['until'] || !$this->current($limited['versions'])) {
                return null;
            }
            $alive = OnlineCounts::fromHash($this->redis->hGetAll($this->prefix . OnlineCounts::HASH) ?: [], time());
            return $alive === null ? null
                : [200, ['Content-Type' => 'application/json'], json_encode(['alive' => (object)array_intersect_key($alive, $limited['ids'])])];
        }

        $published = $known === '' ? null : $this->published(self::USERS_OF . $node);
        $list = $published === null ? null : $this->get($published['list']);
        if (!is_array($list) || time() > $list['until'] || strpos($known, $list['etag']) === false || !$this->current($list['versions'])) {
            return null;
        }
        $ip = self::clientIp($server, (string)($this->config['app']['trusted_proxies'] ?? ''), $this->base);
        $this->redis->pipeline();
        $this->redis->setex($this->prefix . 'SERVER_' . strtoupper($type) . '_LAST_CHECK_AT_' . $id, 3600, time());
        if ($ip !== '') {
            $this->redis->setex($this->prefix . 'NODE_REPORTER_IP_' . $node, 86400, serialize($ip));
        }
        if (in_array(false, $this->redis->exec() ?: [false], true)) {
            return null;
        }
        return [304, ['ETag' => '"' . $list['etag'] . '"'], ''];
    }

    /** A note UniProxyController left about a node, if it still holds. */
    private function published(string $key): ?array
    {
        [$checked, $version, $note] = $this->many([Changes::NODES_CHECKED, Changes::NODES, $key]);
        return is_array($note) && $checked !== null && is_string($version) && time() <= $note['until']
            && $note['nodes'] === $version && $note['boot'] === $this->bootId ? $note : null;
    }

    /** @param array<string,string> $versions */
    private function current(array $versions): bool
    {
        return $versions && $this->many(array_keys($versions)) === array_values($versions);
    }

    /** The cache as Laravel opens it, or false for a setup only Laravel knows how to handle. */
    private function connect(): bool
    {
        $store = $this->config['cache']['stores'][$this->config['cache']['default'] ?? ''] ?? [];
        $redis = $this->config['database']['redis'] ?? [];
        $server = $redis[$store['connection'] ?? 'default'] ?? null;
        if (($store['driver'] ?? '') !== 'redis' || ($redis['client'] ?? '') !== 'phpredis' || !is_array($server)
            || !empty($server['url']) || !class_exists('Redis', false)
            || array_diff_key($server, ['url' => 1, 'host' => 1, 'port' => 1, 'password' => 1, 'database' => 1])
            || array_diff_key($redis['options'] ?? [], ['cluster' => 1, 'prefix' => 1])) {
            return false;
        }
        $this->redis = new \Redis();
        if (!$this->redis->connect((string)$server['host'], (int)$server['port'], 2.0)
            || (!empty($server['password']) && !$this->redis->auth($server['password']))
            || !$this->redis->select((int)($server['database'] ?? 0))) {
            return false;
        }
        $prefix = (string)($store['prefix'] ?? $this->config['cache']['prefix'] ?? '');
        $this->prefix = ($redis['options']['prefix'] ?? '') . ($prefix === '' ? '' : $prefix . ':');
        return true;
    }

    /** @return mixed */
    private function get(string $key)
    {
        return $this->many([$key])[0];
    }

    /** @return array values in the order of the keys, null for a missing one; as Illuminate\Cache\RedisStore stores them */
    private function many(array $keys): array
    {
        $values = $this->redis->mget(array_map(function ($key) { return $this->prefix . $key; }, $keys));
        if (!is_array($values)) {
            throw new \RuntimeException('No answer from Redis');
        }
        return array_map(static function ($value) {
            return $value === false ? null : (is_numeric($value) ? $value : unserialize($value, ['allowed_classes' => false]));
        }, $values);
    }

    /**
     * Request::ip() behind Middleware\TrustProxies: the last address in
     * X-Forwarded-For that is not itself a trusted proxy.
     */
    public static function clientIp(array $server, string $trusted, string $base): string
    {
        $remote = (string)($server['REMOTE_ADDR'] ?? '');
        $forwarded = $server['HTTP_X_FORWARDED_FOR'] ?? null;
        if ($forwarded === null) {
            return $remote;
        }
        if (!class_exists(\Symfony\Component\HttpFoundation\IpUtils::class, false)) {
            require_once $base . '/vendor/symfony/http-foundation/IpUtils.php';
        }
        $trusted = trim($trusted);
        $proxies = $trusted === '' || $trusted === '*' ? [$remote] : array_values(array_filter(array_map('trim', explode(',', $trusted))));
        if (!$proxies || !\Symfony\Component\HttpFoundation\IpUtils::checkIp($remote, $proxies)) {
            return $remote;
        }
        $client = $firstProxy = null;
        foreach (array_merge(array_map('trim', explode(',', $forwarded)), [$remote]) as $ip) {
            if (strpos($ip, '.')) {
                $port = strpos($ip, ':');
                $ip = $port ? substr($ip, 0, $port) : $ip;
            } elseif (strncmp($ip, '[', 1) === 0) {
                $ip = substr($ip, 1, (int)strpos($ip, ']', 1) - 1);
            }
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                continue;
            }
            if (\Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, $proxies)) {
                $firstProxy = $firstProxy ?? $ip;
            } else {
                $client = $ip;
            }
        }
        return (string)($client ?? $firstProxy);
    }
}
