<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The payment proxy on the Iran server (drmobjay public/payment_proxy.php).
 *
 * While it is switched on it is the panel's only way to Zibal, so that Zibal sees
 * the Iran server and never this one. Nothing about it needs setting by hand:
 * - Ways in: the configured URL, or the SSH tunnel the drmobjay setup creates
 *   (https://127.0.0.1:19443/payment_proxy.php) when none is set; for a tunnel URL
 *   also the same script on the site's public address. Both end on the Iran server.
 *   A tunnel URL is reached on 127.0.0.1 but its certificate is checked against
 *   the site's name (the Zibal callback's host), which is what the certificate names.
 * - The key: derived from MIRROR_SYNC_SECRET, which both servers already share for
 *   the mirror, so each side computes it and nothing is copied between them. A key
 *   typed into the admin page, and the key drmobjay accepted before this, are
 *   offered after it; whichever is accepted is remembered and offered first.
 * - check() asks each way in, without using Zibal's API, whether it answers,
 *   accepts the key and can reach Zibal; payment:proxy-check runs it every few
 *   minutes and tells the admins on Telegram when the answer changes.
 */
class PaymentProxy
{
    /** Seconds one try may take; two fit in ZibalPayment::GATEWAY_BUDGET. */
    public const ATTEMPT_TIMEOUT = 9;
    public const HEALTH_CACHE = 'payment_proxy_health';
    public const DEFAULT_URL = 'https://127.0.0.1:19443/payment_proxy.php';
    private const CONNECT_TIMEOUT = 3;
    private const MAX_TRIES = 4;
    private const DERIVE_LABEL = 'drmobjay-payment-proxy-v1';
    /** What drmobjay's payment_proxy.php accepted before keys were derived; it still does. */
    private const LEGACY_SECRET = 'DrMobj_Proxy_Secret_2026_XyZ';
    private const WORKING_KEY_CACHE = 'payment_proxy_working_key';

    private string $url;
    private string $typedSecret;
    private string $site;

    public function __construct(string $url, string $typedSecret, string $site)
    {
        $this->url = trim($url) !== '' ? trim($url) : self::DEFAULT_URL;
        $this->typedSecret = $typedSecret;
        $this->site = $site;
    }

    /**
     * null when the proxy is switched off. $callbackUrl is the Zibal callback (the
     * site that serves the proxy); without it the enabled Zibal payment's is used.
     */
    public static function fromSettings(?string $callbackUrl = null): ?self
    {
        $settings = DB::table('v2_bot_settings')
            ->whereIn('key', ['payment_proxy_enable', 'payment_proxy_url', 'payment_proxy_secret'])
            ->pluck('value', 'key');
        if ((string) ($settings['payment_proxy_enable'] ?? '') !== '1') {
            return null;
        }
        $callbackUrl = $callbackUrl ?? self::zibalCallback();
        return new self((string) ($settings['payment_proxy_url'] ?? ''), (string) ($settings['payment_proxy_secret'] ?? ''),
            self::siteOf((string) $callbackUrl));
    }

    /** The key both servers derive from the mirror secret they share; null when it is not set. */
    public static function derivedSecret(): ?string
    {
        $shared = (string) config('mirror.sync_secret', '');
        return $shared === '' ? null : hash_hmac('sha256', self::DERIVE_LABEL, $shared);
    }

    /**
     * The ways in, in the order they are tried: [label, url, http options].
     *
     * @return array<int, array{label: string, url: string, options: array}>
     */
    public function routes(): array
    {
        $parts = parse_url($this->url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return [];
        }
        $options = ['connect_timeout' => self::CONNECT_TIMEOUT];
        $tunnel = $scheme === 'https' && in_array($host, ['127.0.0.1', 'localhost'], true);
        if (!$tunnel || $this->site === '') {
            return [['label' => $tunnel ? 'tunnel' : 'proxy', 'url' => $this->url, 'options' => $options]];
        }

        $port = (int) ($parts['port'] ?? 443);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        return [
            ['label' => 'tunnel', 'url' => "https://{$this->site}:{$port}{$path}",
                'options' => $options + ['curl' => [CURLOPT_RESOLVE => ["{$this->site}:{$port}:127.0.0.1"]]]],
            ['label' => 'public', 'url' => "https://{$this->site}{$path}", 'options' => $options],
        ];
    }

    /**
     * Zibal's answer for $action through the proxy, or [] when there was none.
     * Never contacts Zibal any other way. A failed connection, a server error or
     * an answer that is not Zibal's moves to the next way in (or tries the only one
     * again); a refused key moves to the next key; within $deadline.
     */
    public function send(string $action, array $data, float $deadline): array
    {
        $routes = $this->routes();
        if ($routes === []) {
            Log::channel('payment')->error('Payment proxy URL is not usable; Zibal was not contacted', ['action' => $action]);
            return [];
        }
        $keys = $this->credentials();
        $route = 0;
        $key = 0;

        for ($try = 1; $try <= self::MAX_TRIES; $try++) {
            $left = $deadline - microtime(true);
            if ($left < 1 || ($try > 1 && $left < self::CONNECT_TIMEOUT)) {
                break;
            }
            $way = $routes[$route];
            [$response, $failure] = $this->post($way, $data + ['_action' => $action, '_secret' => $keys[$key]],
                (int) max(1, min(self::ATTEMPT_TIMEOUT, floor($left))));

            if ($response !== null) {
                $result = $response->json();
                // Zibal's own answer always carries "result"; anything else is the proxy's.
                if (is_array($result) && array_key_exists('result', $result)) {
                    $this->remember($keys[$key]);
                    return $result;
                }
                $failure = 'HTTP ' . $response->status();
                if ($response->status() === 403 && isset($keys[$key + 1])) {
                    $key++;
                    continue;
                }
                if ($response->clientError()) {
                    Log::channel('payment')->error('Payment proxy refused the request', ['action' => $action,
                        'way' => $way['label'], 'status' => $response->status(), 'error' => $this->proxyError($result)]);
                    break;
                }
            }
            Log::channel('payment')->warning('Payment proxy try failed', ['action' => $action, 'way' => $way['label'],
                'try' => $try, 'failure' => $failure]);
            $route = min($route + 1, count($routes) - 1);
        }
        return [];
    }

    /**
     * One harmless request to each way in (no Zibal API call): does it answer,
     * accept a key, and reach Zibal from Iran.
     *
     * @return array{state: string, routes: array<int, array>}
     */
    public function check(): array
    {
        $routes = [];
        foreach ($this->routes() as $way) {
            $status = 'unreachable';
            $detail = null;
            foreach ($this->credentials() as $index => $secret) {
                [$response, $failure] = $this->post($way, ['_action' => 'ping', '_secret' => $secret], self::ATTEMPT_TIMEOUT);
                if ($response === null) {
                    [$status, $detail] = [$failure === 'unreachable' ? 'unreachable' : 'transport_error', $failure];
                    break;
                }
                $body = $response->json();
                if ($response->status() === 403) {
                    $status = 'secret_rejected';
                    continue;
                }
                $kind = $this->kindOf($secret);
                if ($response->status() === 400 && $this->proxyError($body) === 'Invalid action') {
                    // The key was accepted; the proxy file predates "ping".
                    $this->remember($secret);
                    [$status, $detail] = ['ok_old_proxy', $kind];
                } elseif ($response->successful() && is_array($body) && ($body['ok'] ?? false) === true) {
                    $this->remember($secret);
                    [$status, $detail] = [($body['gateway'] ?? false) === true ? 'ok' : 'gateway_unreachable', $kind];
                } else {
                    [$status, $detail] = ['bad_answer', 'HTTP ' . $response->status()];
                }
                break;
            }
            $routes[] = ['label' => $way['label'], 'status' => $status, 'detail' => $detail];
        }

        $healthy = count(array_filter($routes, fn ($r) => in_array($r['status'], ['ok', 'ok_old_proxy'], true)));
        $state = $healthy === 0 ? 'down' : ($healthy < count($routes) ? 'degraded' : 'ok');
        return ['state' => $state, 'routes' => $routes];
    }

    /** The admins' message for a check() report (or the "off" state). */
    public static function describe(array $report): string
    {
        $state = $report['state'] ?? 'down';
        if ($state === 'off') {
            return "⚠️ پروکسی درگاه پرداخت خاموش است.\nدرخواست‌های زیبال مستقیم از سرور اصلی فرستاده می‌شوند و زیبال آدرس آن را می‌بیند.";
        }
        $title = [
            'ok' => '✅ پروکسی درگاه پرداخت سالم است.',
            'degraded' => '⚠️ پروکسی درگاه پرداخت از یک راه قطع است؛ پرداخت از راه دیگر انجام می‌شود.',
            'down' => "❌ پروکسی درگاه پرداخت قطع است.\nتا وصل نشود پرداخت زیبال انجام نمی‌شود (راه مستقیم برای پنهان ماندن سرور بسته است).",
        ][$state] ?? '❌ پروکسی درگاه پرداخت قطع است.';
        $labels = ['tunnel' => 'تونل', 'public' => 'آدرس عمومی', 'proxy' => 'پروکسی'];
        $statuses = [
            'ok' => '✅ سالم',
            'ok_old_proxy' => '✅ سالم (فایل پروکسی قدیمی است؛ رسیدن به زیبال را نمی‌سنجد)',
            'secret_rejected' => '❌ کلید را نپذیرفت (MIRROR_SYNC_SECRET دو سرور یکی نیست)',
            'unreachable' => '❌ در دسترس نیست',
            'transport_error' => '❌ خطای اتصال یا گواهی',
            'gateway_unreachable' => '❌ از ایران به زیبال نمی‌رسد',
            'bad_answer' => '❌ جواب نامعتبر',
        ];
        $lines = [$title];
        foreach ($report['routes'] ?? [] as $route) {
            $line = '• ' . ($labels[$route['label']] ?? $route['label']) . ': ' . ($statuses[$route['status']] ?? $route['status']);
            if (!in_array($route['status'], ['ok', 'ok_old_proxy', 'gateway_unreachable', 'secret_rejected'], true) && $route['detail']) {
                $line .= ' - ' . $route['detail'];
            }
            $lines[] = $line;
        }
        if (($report['routes'] ?? []) === []) {
            $lines[] = '• آدرس پروکسی قابل استفاده نیست.';
        }
        return implode("\n", $lines);
    }

    /** Keys to offer, the one accepted last time first. */
    private function credentials(): array
    {
        $keys = array_values(array_unique(array_filter([self::derivedSecret(), $this->typedSecret, self::LEGACY_SECRET],
            fn ($k) => is_string($k) && $k !== '')));
        $working = Cache::get(self::WORKING_KEY_CACHE);
        usort($keys, fn ($a, $b) => (int) (hash('sha256', $b) === $working) <=> (int) (hash('sha256', $a) === $working));
        return $keys;
    }

    private function remember(string $secret): void
    {
        $digest = hash('sha256', $secret);
        if (Cache::get(self::WORKING_KEY_CACHE) !== $digest) {
            Cache::forever(self::WORKING_KEY_CACHE, $digest);
        }
    }

    private function kindOf(string $secret): string
    {
        if ($secret === self::derivedSecret()) return 'shared';
        return $secret === self::LEGACY_SECRET ? 'legacy' : 'typed';
    }

    /** [response or null, failure label]. */
    private function post(array $way, array $payload, int $timeout): array
    {
        try {
            return [Http::withOptions($way['options'])->timeout($timeout)->post($way['url'], $payload), null];
        } catch (ConnectionException $e) {
            // Laravel 8 reports refused connections, timeouts and TLS failures alike here.
            return [null, str_contains($e->getMessage(), 'SSL') || str_contains($e->getMessage(), 'certificate')
                ? 'tls' : 'unreachable'];
        } catch (\Exception $e) {
            return [null, class_basename($e)];
        }
    }

    private function proxyError($body): ?string
    {
        return is_array($body) && is_string($body['error'] ?? null) ? $body['error'] : null;
    }

    private static function zibalCallback(): string
    {
        $config = DB::table('v2_payment')->where('payment', 'ZibalPayment')->where('enable', 1)->orderBy('sort')->value('config');
        $config = is_string($config) ? json_decode($config, true) : null;
        return is_array($config) ? (string) ($config['zibal_callback'] ?? '') : '';
    }

    private static function siteOf(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+\z/', $host)
            && !filter_var($host, FILTER_VALIDATE_IP) ? $host : '';
    }
}
