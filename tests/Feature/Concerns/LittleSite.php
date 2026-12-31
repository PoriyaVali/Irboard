<?php

namespace Tests\Feature\Concerns;

/**
 * A real web server on this machine for the agents to read: what a test puts
 * there is served as a site would, and what was asked for can be looked up.
 */
trait LittleSite
{
    /** @var resource|null */
    private static $server = null;
    private static string $place = '';
    private static string $site = '';

    private array $pages = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$place = sys_get_temp_dir() . '/little-site-' . bin2hex(random_bytes(6));
        self::$site = "http://127.0.0.1:$port";
        mkdir(self::$place);
        file_put_contents(self::$place . '/site.json', '{}');
        self::$server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", dirname(__DIR__, 2) . '/fixtures/little-site.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['LITTLE_SITE' => self::$place]
        );
        for ($i = 0; $i < 100; $i++) {
            $open = @fsockopen('127.0.0.1', $port, $code, $text, 0.2);
            if ($open) {
                fclose($open);
                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('the little site did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) proc_terminate(self::$server);
        self::$server = null;
        foreach (glob(self::$place . '/*') ?: [] as $file) unlink($file);
        rmdir(self::$place);
        parent::tearDownAfterClass();
    }

    protected function openSite(): void
    {
        foreach (glob(self::$place . '/*') ?: [] as $file) unlink($file);
        $this->pages = [];
        file_put_contents(self::$place . '/site.json', '{}');
        config(['agent.local' => substr(self::$site, 7), 'agent.pause' => 0]);
    }

    /** Puts something at [uri]: a page's HTML, or what little-site.php knows (file, type, to, status, headers, cut). */
    protected function serve(string $uri, $page): string
    {
        $this->pages[$uri] = is_array($page) ? $page : ['body' => $page];
        file_put_contents(self::$place . '/site.json', json_encode($this->pages, JSON_INVALID_UTF8_SUBSTITUTE));
        return self::$site . $uri;
    }

    /** Bytes at [uri], as a file of [type]. */
    protected function serveFile(string $uri, string $bytes, string $type = 'application/octet-stream', array $more = []): string
    {
        $file = self::$place . '/file-' . sha1($bytes);
        file_put_contents($file, $bytes);
        return $this->serve($uri, ['file' => $file, 'type' => $type] + $more);
    }

    protected function unserve(string $uri): void
    {
        unset($this->pages[$uri]);
        file_put_contents(self::$place . '/site.json', json_encode($this->pages, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** What was asked for since the last call; robots.txt aside. */
    protected function asked(): array
    {
        $log = self::$place . '/log';
        $lines = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
        @unlink($log);
        return array_values(array_filter(array_map(fn ($line) => json_decode($line, true), $lines), fn ($one) => $one['uri'] !== '/robots.txt'));
    }

    protected function html(string $title, string $body, string $head = ''): string
    {
        return "<!doctype html><html><head><meta charset=\"utf-8\"><title>$title</title>$head</head><body><header><a href=\"/\">خانه</a><nav><a href=\"/about\">درباره</a></nav></header><main>$body</main><footer><a href=\"/contact\">تماس</a></footer></body></html>";
    }
}
