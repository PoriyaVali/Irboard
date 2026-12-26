<?php

namespace App\Services\Agent;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Reads pages and files from the sites an admin names.
 *
 * Where a page leads is decided by strangers, and this runs inside the
 * server's own network. So every address - each redirect too - is looked up
 * here first, one that is not on the public internet is refused, and the
 * connection goes to exactly the address that was checked. Sizes and times
 * have limits.
 *
 * It says who it is, waits between two requests to the same site, and keeps
 * out of what the site's robots.txt closes to visitors like it.
 */
final class WebReader
{
    private const NAME = 'Mozilla/5.0 (compatible; DrMobileAgent/1.0)';
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const TOKEN = 'drmobileagent';

    private const PAGE_BYTES = 4 * 1024 * 1024;
    private const STEPS = 10;
    private const URL_LIMIT = 2048;

    /** Where web servers listen; anything else is some other service. */
    private const PORTS = [80, 443, 8080, 8443, 2053, 2083, 2087, 2096];

    /** Seconds between two requests to one site. */
    private const PAUSE = 1.0;

    /** Networks that are not the public internet, as first bytes and their length in bits. */
    private const INSIDE = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
        '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32',
        '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /** @var array<string, float> when each site was last asked */
    private static array $asked = [];

    // ── What others use ────────────────────────────────────────────────────

    /**
     * The page at [url]. An address that turns out to be a file comes back
     * with its type, size and name, and no body.
     */
    public static function page(string $url, bool $robots = true, int $seconds = 30, ?string $from = null, array $extraHeaders = []): WebPage
    {
        $body = '';
        $headers = [
            'Accept: text/html,application/xhtml+xml,application/rss+xml,application/atom+xml,application/xml;q=0.9,application/json;q=0.8,*/*;q=0.5',
            'Accept-Language: fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
        ];
        if ($from !== null) $headers[] = 'Referer: ' . self::encoded($from);
        foreach ($extraHeaders as $header) $headers[] = $header;
        $answer = self::get($url, $headers, function (string $bytes, array $answer) use (&$body) {
            if (!WebPage::isText($answer['type'])) return false;
            $body .= $bytes;
            return strlen($body) < self::PAGE_BYTES;
        }, $seconds, $robots, true);
        return new WebPage($answer['url'], $answer['type'], substr($body, 0, self::PAGE_BYTES), $answer['size'], $answer['name']);
    }

    /**
     * Saves the file at [url] as [path] and says what it was. A part that is
     * already there is gone on with when the server still has the same file.
     *
     * @return array{type: string, size: int, url: string, name: string}
     */
    public static function file(string $url, string $path, int $max, bool $robots = true, ?string $from = null, int $seconds = 1800): array
    {
        $part = "$path.part";
        $about = "$path.about";
        $last = null;
        for ($try = 0; $try < 4; $try++) {
            clearstatcache();
            $have = is_file($part) ? (int)filesize($part) : 0;
            $known = $have ? (string)@file_get_contents($about) : '';
            if ($known === '') $have = 0; // no way to tell that it is the same file
            $headers = ['Accept: */*'];
            if ($from !== null) $headers[] = 'Referer: ' . self::encoded($from);
            if ($have) array_push($headers, "Range: bytes=$have-", "If-Range: $known");
            $out = null;
            $total = null;
            $full = false;
            try {
                $answer = self::get($url, $headers, function (string $bytes, array $answer) use (&$out, &$total, &$full, $part, $about, $max, $have) {
                    if ($out === null) {
                        $rest = $answer['status'] === 206 && $have > 0;
                        $total = $answer['range_total'] ?? ($answer['size'] === null ? null : $answer['size'] + ($rest ? $have : 0));
                        if ($total !== null && $total > $max) throw new WebTrouble('حجم این فایل بیش از حد مجاز است (' . self::mega($total) . ')');
                        file_put_contents($about, $answer['mark']);
                        $out = @fopen($part, $rest ? 'ab' : 'wb');
                        if (!$out) throw new WebTrouble('در پوشهٔ دانلود سرور نمی‌توان نوشت');
                    }
                    if (ftell($out) + strlen($bytes) > $max) throw new WebTrouble('حجم این فایل بیش از حد مجاز است');
                    if (fwrite($out, $bytes) !== strlen($bytes)) {
                        $full = true;
                        return false;
                    }
                    return true;
                }, $seconds, $robots, false);
            } catch (WebTrouble $e) {
                if (is_resource($out)) fclose($out);
                if ($e->status === 416 && $have) {
                    // Nothing comes after what is here: from the beginning, to be sure of it.
                    self::forget($path);
                    $last = $e;
                    continue;
                }
                if (!$e->passing) {
                    self::forget($path);
                    throw $e;
                }
                $last = $e;
                clearstatcache();
                // Cut off on the way: go on at once, as long as something arrives.
                if (is_file($part) && filesize($part) > $have) continue;
                throw $e;
            }
            if (is_resource($out)) fclose($out);
            if ($full) {
                self::forget($path);
                throw new WebTrouble('فضای خالی سرور کافی نیست', true);
            }
            clearstatcache();
            $size = is_file($part) ? (int)filesize($part) : 0;
            if ($size === 0) throw new WebTrouble('این فایل خالی است');
            if ($total !== null && $size < $total) {
                $last = new WebTrouble('دانلود نیمه‌کاره ماند', true);
                continue;
            }
            @unlink($about);
            if (!@rename($part, $path)) throw new WebTrouble('در پوشهٔ دانلود سرور نمی‌توان نوشت');
            return ['type' => $answer['type'], 'size' => $size, 'url' => $answer['url'], 'name' => $answer['name']];
        }
        throw $last ?? new WebTrouble('دانلود نیمه‌کاره ماند', true);
    }

    public static function forget(string $path): void
    {
        foreach ([$path, "$path.part", "$path.about"] as $file) if (is_file($file)) @unlink($file);
    }

    /** What is at [url], from the headers alone, asked as a link on the page [from] would. */
    public static function about(string $url, bool $robots = true, ?string $from = null): array
    {
        return self::get($url, array_merge(['Accept: */*'], $from === null ? [] : ['Referer: ' . self::encoded($from)]), fn () => false, 20, $robots, false);
    }

    /**
     * Verifies a remote audio URL without keeping the audio file on our server:
     * upgrades http->https when the remote host supports HTTPS, computes the
     * exact SHA-256 and reads real MP3/M4A tags (duration, bitrate, title,
     * artist, cover, lyrics), deleting any transient read buffer immediately.
     *
     * @return array{url: string, hash: string, size: int, name: string, type: string, tags: array}
     */
    public static function inspectAudio(string $url, int $maxBytes, bool $robots = false, ?string $from = null, int $seconds = 120): array
    {
        $url = self::encoded($url);
        // Prefer HTTPS when available so mobile players (e.g. Android ExoPlayer) follow 302 redirects cleanly.
        if (stripos($url, 'http://') === 0) {
            $https = 'https://' . substr($url, 7);
            try {
                $check = self::about($https, $robots, $from);
                if (!WebPage::isText($check['type'])) {
                    $url = $check['url'] ?: $https;
                }
            } catch (WebTrouble $e) {
                // Keep original http:// URL.
            }
        }

        $tmp = rtrim(sys_get_temp_dir(), '/') . '/irboard-stream-' . bin2hex(random_bytes(8));
        $out = @fopen($tmp, 'wb');
        $hashCtx = hash_init('sha256');
        $bytes = 0;
        $head = '';
        $useTempFile = is_resource($out);
        $headers = ['Accept: */*'];
        if ($from !== null) $headers[] = 'Referer: ' . self::encoded($from);
        try {
            $answer = self::get($url, $headers, function (string $chunk, array $ans) use (&$out, &$useTempFile, &$bytes, &$head, $hashCtx, $maxBytes) {
                if ($bytes === 0 && $ans['size'] !== null && $ans['size'] > $maxBytes) {
                    throw new WebTrouble('حجم این فایل بیش از حد مجاز است (' . self::mega($ans['size']) . ')');
                }
                $len = strlen($chunk);
                if ($bytes + $len > $maxBytes) {
                    throw new WebTrouble('حجم این فایل بیش از حد مجاز است');
                }
                hash_update($hashCtx, $chunk);
                $bytes += $len;
                if ($useTempFile) {
                    if (@fwrite($out, $chunk) !== $len) {
                        @fclose($out);
                        $out = null;
                        $useTempFile = false;
                    }
                }
                if (!$useTempFile && strlen($head) < 524288) {
                    $head .= substr($chunk, 0, 524288 - strlen($head));
                }
                return true;
            }, $seconds, $robots, false);

            if (is_resource($out)) {
                fclose($out);
                $out = null;
            }
            if ($bytes === 0) throw new WebTrouble('این فایل خالی است');

            $tags = null;
            if ($useTempFile && is_file($tmp)) {
                $tags = \App\Services\AudioTags::read($tmp);
            } elseif ($head !== '') {
                $fallback = $tmp . '.head';
                if (@file_put_contents($fallback, $head) === strlen($head)) {
                    $tags = \App\Services\AudioTags::read($fallback);
                    @unlink($fallback);
                    if ($tags && $tags['format'] === \App\Services\AudioTags::MP3 && $tags['bitrate'] > 0 && $bytes > strlen($head)) {
                        $tags['duration'] = (int)round(($bytes * 8) / $tags['bitrate']);
                    }
                }
            }
            if (!$tags) throw new WebTrouble('فایل این نشانی آهنگ MP3 یا M4A معتبر نیست');

            return [
                'url' => $answer['url'],
                'hash' => hash_final($hashCtx),
                'size' => $bytes,
                'name' => $answer['name'],
                'type' => $answer['type'],
                'tags' => $tags,
            ];
        } finally {
            if (is_resource($out)) fclose($out);
            @unlink($tmp);
        }
    }

    /** Validates that [url] is syntactically valid HTTP(S) and does not point at a private IP literal or disallowed port. */
    public static function validatePublicSyntax(string $url): string
    {
        $url = self::encoded($url);
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || strlen($url) > 1000) {
            throw new WebTrouble('این نشانی معتبر نیست');
        }
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (config('agent.local') !== "$host:$port") {
            if (!in_array($port, self::PORTS, true)) throw new WebTrouble('درگاه این نشانی پذیرفته نیست');
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
                throw new WebTrouble('این نشانی به شبکهٔ داخلی سرور می‌رسد و پذیرفته نیست');
            }
            if (filter_var($host, FILTER_VALIDATE_IP) && !self::isPublic($host)) {
                throw new WebTrouble('این نشانی به شبکهٔ داخلی سرور می‌رسد و پذیرفته نیست');
            }
        }
        return $url;
    }

    /** [link] as found on the page [base], whole; null when it leads to no page or file. */
    public static function join(string $base, string $link): ?string
    {
        $link = trim(html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($link === '' || $link[0] === '#' || preg_match('/^(?!https?:)[a-z][a-z0-9+.-]*:/i', $link)) return null;
        try {
            $url = (string)UriResolver::resolve(new Uri(self::encoded($base)), new Uri(self::encoded($link)))->withFragment('');
        } catch (Throwable $e) {
            return null;
        }
        return preg_match('#^https?://[^/]#i', $url) && strlen($url) <= self::URL_LIMIT ? $url : null;
    }

    /** Letters and spaces a browser would send as %XX; what is already encoded stays. */
    public static function encoded(string $url): string
    {
        $url = trim($url);
        if (preg_match('#^(https?://)([^/?\#]*[^\x00-\x7F][^/?\#]*)(.*)$#isu', $url, $m) && function_exists('idn_to_ascii')) {
            $host = idn_to_ascii($m[2], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($host) $url = $m[1] . $host . $m[3];
        }
        return preg_replace_callback('/[^\x21-\x7E]|["<>\\\\^`{|}]/', fn ($m) => rawurlencode($m[0]), $url) ?? $url;
    }

    /** The site an address belongs to, without "www.". */
    public static function site(string $url): string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        return preg_replace('/^www\d?\./', '', $host);
    }

    /** Scheme, host and optional port of [url]. */
    public static function root(string $url): string
    {
        $parts = parse_url($url) ?: [];
        return strtolower(($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function mega(int $bytes): string
    {
        return $bytes < 1048576 ? max(1, (int)round($bytes / 1024)) . ' کیلوبایت' : round($bytes / 1048576, $bytes < 10485760 ? 1 : 0) . ' مگابایت';
    }

    // ── One request ────────────────────────────────────────────────────────

    /**
     * Follows redirects to the answer and hands its body to [take], which
     * says whether to go on.
     *
     * @return array{status: int, type: string, size: ?int, range_total: ?int, url: string, name: string, mark: string}
     */
    private static function get(string $url, array $headers, callable $take, int $seconds, bool $robots, bool $unpack): array
    {
        $url = self::encoded($url);
        $cookies = [];
        $browser = false;
        $retriedRate = false;
        for ($step = 0; $step < self::STEPS; $step++) {
            [$host, $port, $addresses] = self::checked($url);
            if ($robots && !self::allowed($url)) throw new WebTrouble('این سایت خواندن خودکار این صفحه را بسته است (robots.txt)');
            self::pause($host);
            $answer = ['status' => 0, 'type' => '', 'size' => null, 'range_total' => null, 'url' => $url, 'name' => '', 'mark' => '', 'retry_after' => null, 'rate_limited' => false, 'challenged' => false];
            $location = null;
            $refresh = null;
            $enough = false;
            $trouble = null;
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            $path = (string)(parse_url($url, PHP_URL_PATH) ?: '/');
            $sendHeaders = $headers;
            if ($browser) {
                $sendHeaders[] = 'Upgrade-Insecure-Requests: 1';
                $sendHeaders[] = 'Sec-Fetch-Dest: ' . ($unpack ? 'document' : 'empty');
                $sendHeaders[] = 'Sec-Fetch-Mode: ' . ($unpack ? 'navigate' : 'no-cors');
                $sendHeaders[] = 'Sec-Fetch-Site: none';
            }
            $cookieHeader = self::cookieHeader($cookies, $host, $path, $scheme === 'https');
            if ($cookieHeader !== '') $sendHeaders[] = 'Cookie: ' . $cookieHeader;

            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_USERAGENT => $browser ? self::BROWSER : self::NAME,
                CURLOPT_HTTPHEADER => $sendHeaders,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 12,
                CURLOPT_TIMEOUT => $seconds,
                CURLOPT_LOW_SPEED_LIMIT => 512,
                CURLOPT_LOW_SPEED_TIME => 45,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_RESOLVE => ["$host:$port:" . implode(',', $addresses)],
                CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$answer, &$location, &$refresh, &$cookies, $host) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                        $answer = ['status' => (int)$m[1], 'type' => '', 'size' => null, 'range_total' => null, 'name' => '', 'mark' => '', 'retry_after' => null, 'rate_limited' => false, 'challenged' => false] + $answer;
                        $location = null;
                        $refresh = null;
                    } elseif (preg_match('/^([a-z0-9-]+):\s*(.*?)\s*$/i', $line, $m)) {
                        $value = $m[2];
                        switch (strtolower($m[1])) {
                            case 'location': $location = $value; break;
                            case 'refresh':
                                if (preg_match('/url\s*=\s*["\']?([^"\';\s]+)/i', $value, $r)) $refresh = $r[1];
                                break;
                            case 'set-cookie': self::storeCookie($cookies, $host, $value); break;
                            case 'content-type': $answer['type'] = strtolower(trim(explode(';', $value)[0])) . (preg_match('/charset=["\']?([\w-]+)/i', $value, $c) ? ';' . strtolower($c[1]) : ''); break;
                            case 'content-length': $answer['size'] = ctype_digit($value) ? (int)$value : null; break;
                            case 'content-range':
                                if (preg_match('#bytes\s+\d+-\d+/(\d+)#i', $value, $r)) $answer['range_total'] = (int)$r[1];
                                break;
                            case 'content-disposition': $answer['name'] = self::named($value); break;
                            // A weak mark does not promise the same bytes.
                            case 'etag': if (strncmp($value, 'W/', 2) !== 0) $answer['mark'] = $value; break;
                            case 'last-modified': $answer['mark'] = $answer['mark'] ?: $value; break;
                            case 'retry-after': if (ctype_digit($value)) $answer['retry_after'] = (int)$value; break;
                            case 'x-ratelimit-remaining': if ($value === '0') $answer['rate_limited'] = true; break;
                            case 'cf-mitigated': if (stripos($value, 'challenge') !== false) $answer['challenged'] = true; break;
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($curl, string $bytes) use (&$answer, &$enough, &$trouble, &$refresh, $take) {
                    if (($answer['status'] !== 200 && $answer['status'] !== 206) || $refresh !== null) return strlen($bytes);
                    try {
                        if ($take($bytes, $answer)) return strlen($bytes);
                    } catch (WebTrouble $e) {
                        $trouble = $e;
                    }
                    $enough = true;
                    return 0;
                },
            ]);
            if ($unpack) curl_setopt($curl, CURLOPT_ENCODING, '');
            curl_exec($curl);
            $error = curl_errno($curl);
            $times = curl_error($curl);
            curl_close($curl);
            if ($trouble) throw $trouble;
            if ($error && !$enough) throw self::explained($error, $times);

            $status = $answer['status'];
            // Stop cleanly on bot/CAPTCHA challenges (e.g. Cloudflare Turnstile) without retrying or spoofing.
            if ($answer['challenged'] && in_array($status, [403, 503], true)) {
                throw new WebTrouble('این سایت درخواست خودکار سرور را با چالش امنیتی/کپچا (Cloudflare) مسدود کرده است؛ برای APKPure از نشانی صفحهٔ برنامه (API) یا از منابع رسمی مانند GitHub و F-Droid استفاده کنید', true, $status);
            }
            // Many Iranian and foreign CDNs/WAFs reject non-browser UAs with 403/406 even when robots.txt allows access.
            if (!$browser && in_array($status, [403, 406], true) && !$answer['rate_limited']) {
                $browser = true;
                $step--;
                continue;
            }
            if (!$retriedRate && $status === 429 && $answer['retry_after'] !== null && $answer['retry_after'] >= 1 && $answer['retry_after'] <= 5) {
                $retriedRate = true;
                if ((float)config('agent.pause', self::PAUSE) > 0) sleep($answer['retry_after']);
                $step--;
                continue;
            }
            $target = in_array($status, [301, 302, 303, 307, 308], true) ? $location : ($status === 200 ? $refresh : null);
            if ($target !== null) {
                $next = self::join($url, $target);
                if ($next === null) throw new WebTrouble('این نشانی به جای نامعتبری می‌رود');
                $url = $next;
                continue;
            }
            if ($status !== 200 && $status !== 206) throw self::refused($status);
            if ($answer['name'] === '') $answer['name'] = self::nameFromUrl($url);
            return ['url' => $url] + $answer;
        }
        throw new WebTrouble('این نشانی پیوسته به جای دیگری می‌رود');
    }

    private static function storeCookie(array &$cookies, string $host, string $header): void
    {
        $parts = array_map('trim', explode(';', $header));
        $pair = array_shift($parts);
        if (!$pair || strpos($pair, '=') === false) return;
        [$name, $value] = explode('=', $pair, 2);
        $name = trim($name);
        if ($name === '' || count($cookies) >= 40) return;
        $domain = $host;
        $subdomains = false;
        $path = '/';
        $secure = false;
        foreach ($parts as $attr) {
            if (stripos($attr, 'domain=') === 0) {
                $d = strtolower(ltrim(trim(substr($attr, 7)), '.'));
                if ($d !== '' && ($host === $d || str_ends_with($host, ".$d"))) {
                    $domain = $d;
                    $subdomains = true;
                }
            } elseif (stripos($attr, 'path=') === 0) {
                $p = trim(substr($attr, 5));
                if ($p !== '' && $p[0] === '/') $path = $p;
            } elseif (strcasecmp($attr, 'secure') === 0) {
                $secure = true;
            }
        }
        $cookies["$domain|$path|$name"] = ['name' => $name, 'value' => trim($value), 'domain' => $domain, 'subdomains' => $subdomains, 'path' => $path, 'secure' => $secure];
    }

    private static function cookieHeader(array $cookies, string $host, string $path, bool $https): string
    {
        $pairs = [];
        foreach ($cookies as $c) {
            if ($c['secure'] && !$https) continue;
            $domainMatch = $host === $c['domain'] || ($c['subdomains'] && str_ends_with($host, '.' . $c['domain']));
            $cp = $c['path'];
            $pathMatch = $path === $cp || (str_ends_with($cp, '/') ? strncmp($path, $cp, strlen($cp)) === 0 : strncmp($path, "$cp/", strlen($cp) + 1) === 0);
            if (!$domainMatch || !$pathMatch) continue;
            $pairs[$c['name']] = $c['name'] . '=' . $c['value'];
        }
        return implode('; ', $pairs);
    }

    private static function nameFromUrl(string $url): string
    {
        $base = rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
        if (preg_match('/\.(?:mp3|m4a|apk|exe|msi)$/i', $base)) return $base;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        foreach (['filename', 'file', 'name', 'download', 'f'] as $key) {
            $v = is_string($query[$key] ?? null) ? basename(rawurldecode($query[$key])) : '';
            if ($v !== '' && preg_match('/\.(?:mp3|m4a|apk|exe|msi)$/i', $v)) return $v;
        }
        return $base;
    }

    private static function explained(int $error, string $text): WebTrouble
    {
        switch ($error) {
            case CURLE_COULDNT_CONNECT:
            case CURLE_OPERATION_TIMEOUTED: return new WebTrouble('سایت جواب نداد', true);
            case CURLE_SSL_CACERT:
            case CURLE_SSL_CONNECT_ERROR:
            case CURLE_SSL_PEER_CERTIFICATE: return new WebTrouble('گواهی امنیتی این سایت معتبر نیست', true);
        }
        return new WebTrouble('ارتباط با سایت قطع شد', true);
    }

    private static function refused(int $status): WebTrouble
    {
        if ($status === 404 || $status === 410) return new WebTrouble('این صفحه یا فایل دیگر در سایت نیست', false, $status);
        if ($status === 401 || $status === 403 || $status === 451) return new WebTrouble("سایت اجازه نداد ($status)", false, $status);
        return new WebTrouble("سایت خطا داد ($status)", $status === 429 || $status >= 500, $status);
    }

    /** The file name in a Content-Disposition header. */
    private static function named(string $value): string
    {
        if (preg_match("/filename\*\s*=\s*([^']*)'[^']*'([^;]+)/i", $value, $m)) {
            $raw = rawurldecode(trim($m[2], " \"'"));
            $charset = strtolower(trim($m[1]));
            if ($charset !== '' && $charset !== 'utf-8' && $charset !== 'utf8') $raw = @iconv($charset, 'UTF-8//IGNORE', $raw) ?: $raw;
            return basename(str_replace('\\', '/', $raw));
        }
        if (preg_match('/filename\s*=\s*"([^"]+)"/i', $value, $m) || preg_match('/filename\s*=\s*([^;]+)/i', $value, $m)) {
            return basename(str_replace('\\', '/', trim($m[1], " \"'")));
        }
        return '';
    }

    private static function pause(string $host): void
    {
        $wait = (self::$asked[$host] ?? 0) + (float)config('agent.pause', self::PAUSE) - microtime(true);
        if ($wait > 0) usleep((int)($wait * 1e6));
        self::$asked[$host] = microtime(true);
    }

    // ── Where a request may go ─────────────────────────────────────────────

    /** @return array{string, int, string[]} host, port, and the public addresses it stands for */
    private static function checked(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user'])) throw new WebTrouble('این نشانی معتبر نیست');
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        // The tests' own little web server.
        if (config('agent.local') === "$host:$port") return [$host, $port, [$host]];
        if (!in_array($port, self::PORTS, true)) throw new WebTrouble('درگاه این نشانی پذیرفته نیست');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } else {
            $addresses = @gethostbynamel($host) ?: [];
            if (!$addresses) foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) $addresses[] = $record['ipv6'];
            if (!$addresses) throw new WebTrouble('این سایت پیدا نشد', true);
        }
        foreach ($addresses as $address) if (!self::isPublic($address)) throw new WebTrouble('این نشانی به شبکهٔ داخلی سرور می‌رسد و پذیرفته نیست');
        return [$host, $port, array_map(fn ($a) => strpos($a, ':') === false ? $a : "[$a]", $addresses)];
    }

    public static function isPublic(string $address): bool
    {
        $bytes = @inet_pton($address);
        if ($bytes === false) return false;
        foreach (self::INSIDE as $network) {
            [$start, $bits] = explode('/', $network);
            $start = inet_pton($start);
            if (strlen($start) !== strlen($bytes)) continue;
            $whole = intdiv((int)$bits, 8);
            $left = (int)$bits % 8;
            if (substr($bytes, 0, $whole) !== substr($start, 0, $whole)) continue;
            $mask = (0xFF << (8 - $left)) & 0xFF;
            if ($left === 0 || (ord($bytes[$whole]) & $mask) === (ord($start[$whole]) & $mask)) return false;
        }
        return true;
    }

    // ── robots.txt ─────────────────────────────────────────────────────────

    private static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        $origin = strtolower($parts['scheme'] . '://' . $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $rules = Cache::remember('agent_robots_' . md5($origin), 21600, function () use ($origin) {
            $text = '';
            try {
                self::get("$origin/robots.txt", ['Accept: text/plain'], function (string $bytes) use (&$text) {
                    $text .= $bytes;
                    return strlen($text) < 200000;
                }, 10, false, true);
            } catch (WebTrouble $e) {
                return []; // none, or not to be had: nothing is said against it
            }
            return self::rules($text);
        });
        return self::permits($rules, ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''));
    }

    /** The lines of [text] that speak to this reader: [allowed, pattern]. */
    public static function rules(string $text): array
    {
        $groups = [];
        $names = [];
        $open = false;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (!preg_match('/^\s*(user-agent|allow|disallow)\s*:\s*([^#]*)/i', $line, $m)) continue;
            $key = strtolower($m[1]);
            $value = trim($m[2]);
            if ($key === 'user-agent') {
                if (!$open) $names = [];
                $open = true;
                $names[] = strtolower($value);
                foreach ($names as $name) $groups[$name] = $groups[$name] ?? [];
                continue;
            }
            $open = false;
            if ($value !== '') foreach ($names as $name) $groups[$name][] = [$key === 'allow', $value];
        }
        return $groups[self::TOKEN] ?? $groups['*'] ?? [];
    }

    /** The longest pattern that fits decides, and between equals the one that allows. */
    public static function permits(array $rules, string $path): bool
    {
        $best = -1;
        $allowed = true;
        foreach ($rules as [$allow, $pattern]) {
            $end = substr($pattern, -1) === '$';
            $regex = '#^' . str_replace('\*', '.*', preg_quote($end ? substr($pattern, 0, -1) : $pattern, '#')) . ($end ? '$' : '') . '#';
            if (!@preg_match($regex, $path)) continue;
            $length = strlen($pattern);
            if ($length > $best || ($length === $best && $allow)) {
                $best = $length;
                $allowed = $allow;
            }
        }
        return $allowed;
    }
}
