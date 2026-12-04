<?php

namespace App\Payments;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\Order;
use App\Models\PaymentTrack;

class ZibalPayment
{
    private $config;

    public function __construct($config)
    {
        $this->config = $config;
    }

    public function form()
    {
        return [
            'zibal_merchant' => [
                'label' => 'کد مرچنت زیبال',
                'description' => '',
                'type' => 'input',
            ],
            'zibal_callback' => [
                'label' => 'آدرس بازگشت',
                'description' => '',
                'type' => 'input',
            ],
        ];
    }

    public function pay($order)
    {
        if (!isset($this->config['zibal_merchant'], $this->config['zibal_callback'])) {
            Log::error('Zibal config is missing required keys');
            throw new \Exception('تنظیمات زیبال ناقص است.');
        }

        $params = [
            'merchant' => $this->config['zibal_merchant'],
            'amount' => $order['total_amount'] * 10,
            'callbackUrl' => rtrim($this->config['zibal_callback'], '/') . '/' . $order['trade_no'],
            'orderId' => $order['trade_no'],
            'description' => 'پرداخت سفارش ' . $order['trade_no'],
        ];

        try {
            $result = $this->callGateway('zibal_request', 'https://gateway.zibal.ir/v1/request', $params);

            Log::channel('payment')->info('Zibal payment request:', $this->filterLogData($params));
            Log::channel('payment')->info('Zibal payment response:', $this->filterLogData($result));

            if (($result['result'] ?? 0) === 100) {
                $trackId = $result['trackId'];
                
                // Store trackId in payment_tracks table (critical for payment recovery)
                $trackSaved = false;
                
                try {
                    PaymentTrack::store(
                        trackId: $trackId,
                        orderId: $order['id'] ?? 0,
                        userId: $order['user_id'] ?? 0,
                        amount: $order['total_amount'] ?? 0,
                        method: 'zibal',
                        tradeNo: $order['trade_no'] ?? null
                    );
                    
                    $trackSaved = true;
                    
                    Log::channel('payment')->info('✓ TrackId stored successfully', [
                        'track_id' => $trackId,
                        'order_id' => $order['id'] ?? 0,
                        'trade_no' => $order['trade_no'],
                        'user_id' => $order['user_id'] ?? 0,
                        'amount' => $order['total_amount'] ?? 0
                    ]);
                    
                } catch (\Exception $e) {
                    Log::channel('payment')->critical('CRITICAL: Failed to store trackId in database', [
                        'track_id' => $trackId,
                        'order_id' => $order['id'] ?? 0,
                        'trade_no' => $order['trade_no'],
                        'user_id' => $order['user_id'] ?? 0,
                        'amount' => $order['total_amount'] ?? 0,
                        'error' => $e->getMessage(),
                        'exception_class' => get_class($e),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                        'warning' => 'This payment may be lost if callback fails'
                    ]);
                }
                
                // Store in cache as backup (3 days TTL)
                try {
                    cache()->put("zibal_track_{$order['trade_no']}", $trackId, 259200);
                    
                    if (!$trackSaved) {
                        Log::channel('payment')->warning('TrackId saved in cache only (DB failed)', [
                            'track_id' => $trackId,
                            'trade_no' => $order['trade_no']
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::channel('payment')->critical('CRITICAL: Failed to store trackId in both DB and cache', [
                        'track_id' => $trackId,
                        'trade_no' => $order['trade_no'],
                        'error' => $e->getMessage()
                    ]);
                }
                
                return [
                    'type' => 1,
                    'data' => 'https://gateway.zibal.ir/start/' . $trackId,
                ];
            }

            Log::channel('payment')->error('Zibal payment request failed', $result);
            throw new \Exception($result['message'] ?? 'خطای نامشخص از زیبال');

        } catch (\Exception $e) {
            Log::channel('payment')->error('Zibal payment exception', [
                'error' => $e->getMessage(),
                'order' => $order['trade_no'] ?? 'unknown'
            ]);
            return false;
        }
    }

    public function notify($params)
    {
        Log::channel('payment')->info('Zibal notify received', $this->filterLogData($params));

        // trackId الزامیه
        if (empty($params['trackId'])) {
            Log::channel('payment')->error('Missing trackId');
            return false;
        }

        // اگه orderId نبود از payment_tracks بخون
        if (empty($params['orderId'])) {
            $track = PaymentTrack::getByTrackId($params['trackId']);
            if ($track && $track->trade_no) {
                $params['orderId'] = $track->trade_no;
                Log::channel('payment')->info('orderId resolved from payment_tracks', [
                    'trackId' => $params['trackId'],
                    'orderId' => $params['orderId']
                ]);
            } else {
                Log::channel('payment')->error('Cannot resolve orderId', ['trackId' => $params['trackId']]);
                return false;
            }
        }

        if (!isset($params['success'])) {
            $params['success'] = 0;
        }

        // Check if already processed
        $processKey = "processed_{$params['orderId']}_{$params['trackId']}";
        if (cache()->has($processKey)) {
            Log::channel('payment')->info('Payment already processed', ['key' => $processKey]);
            return cache()->get("payment_result_{$params['orderId']}") ?: false;
        }

        // Validate trackId with payment_tracks table
        $trackId = $params['trackId'];
        
        if (!PaymentTrack::isValid($trackId)) {
            $track = PaymentTrack::getByTrackId($trackId);
            
            if ($track) {
                if ($track->is_used) {
                    Log::channel('payment')->error('TrackId already used', [
                        'track_id' => $trackId,
                        'order_id' => $params['orderId'],
                        'used_at' => $track->used_at ? $track->used_at->format('Y-m-d H:i:s') : null
                    ]);
                    return false;
                }
            } else {
                Log::channel('payment')->error('TrackId not found in database', [
                    'track_id' => $trackId,
                    'order_id' => $params['orderId']
                ]);
                
                // Check cache as fallback
                $cachedTrackId = cache()->get("zibal_track_{$params['orderId']}");
                if (!$cachedTrackId || $cachedTrackId !== $trackId) {
                    return false;
                }
                
                Log::channel('payment')->warning('TrackId found in cache but not in DB, continuing', [
                    'track_id' => $trackId
                ]);
            }
        }

        // Check payment status
        if ($params['success'] != 1) {
            Log::channel('payment')->error('Transaction failed', ['success_code' => $params['success']]);
            return false;
        }

        // Get order information
        // Read fresh: a cached copy could be a minute old, and the amount it is
        // checked against (total and handling fee) must be the order's own.
        $order = Order::where('trade_no', $params['orderId'])->first();

        if (!$order) {
            Log::channel('payment')->error('Order not found', ['order_id' => $params['orderId']]);
            return false;
        }

        // Verify with Zibal gateway
        try {
            $verifyParams = [
                'merchant' => $this->config['zibal_merchant'],
                'trackId' => $params['trackId']
            ];
            
            $result = $this->callGateway('zibal_verify', 'https://gateway.zibal.ir/v1/verify', $verifyParams);
            Log::channel('payment')->info('Zibal verify response', $this->filterLogData($result));

            // 201 = this trackId was verified already: an earlier attempt (the proxy,
            // or a timed-out try) reached Zibal but its answer was lost. Accepted only
            // when the gateway names this order, and the amount check below still applies.
            $code = $result['result'] ?? 0;
            $verifiedBefore = $code === 201 && isset($result['orderId'], $result['amount']);
            if ($code !== 100 && !$verifiedBefore) {
                Log::channel('payment')->error('Verify failed: Invalid result code', [
                    'result_code' => $result['result'] ?? null
                ]);
                return false;
            }

            // The gateway reports which order this payment was made for (the
            // trade_no sent at request time). Require it to be this order: the
            // callback's orderId arrives from the browser and was trusted on its
            // own, so a receipt could be presented for a different order of the
            // same price.
            if (isset($result['orderId']) && (string)$result['orderId'] !== (string)$order->trade_no) {
                Log::channel('payment')->error('Verify failed: payment belongs to another order', [
                    'expected_order' => $order->trade_no,
                    'paid_order' => $result['orderId'],
                    'track_id' => $trackId,
                ]);
                return false;
            }

            if (!isset($result['amount']) || (int)$result['amount'] !== self::expectedRial($order)) {
                Log::channel('payment')->error('Verify failed: Amount mismatch', [
                    'expected_amount' => self::expectedRial($order),
                    'received_amount' => $result['amount'] ?? null
                ]);
                return false;
            }

            $cardNumber = isset($result['cardNumber']) ? $this->maskCardNumber($result['cardNumber']) : 'N/A';

            $successResult = [
                'trade_no' => $params['orderId'],
                'callback_no' => $params['trackId'],
                'amount' => $order->total_amount,
                'card_number' => $cardNumber
            ];

            // Mark trackId as used
            $track = PaymentTrack::getByTrackId($trackId);
            if ($track && !$track->is_used) {
                $track->markAsUsed();
                Log::channel('payment')->info('✓ TrackId marked as used');
            }

            // Cache the result
            cache()->put($processKey, true, 86400);
            cache()->put("payment_result_{$params['orderId']}", $successResult, 86400);
            cache()->forget("order_{$params['orderId']}");

            Log::channel('payment')->info('Payment completed successfully', [
                'track_id' => $trackId,
                'order_id' => $order->id,
                'trade_no' => $params['orderId'],
                'amount' => $order->total_amount
            ]);

            return $successResult;
            
        } catch (\Exception $e) {
            Log::channel('payment')->error('Verify exception', [
                'track_id' => $trackId,
                'order_id' => $params['orderId'],
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Inquiry payment status from Zibal
     */
    public function inquiry($trackId)
    {
        try {
            $inquiryParams = [
                'merchant' => $this->config['zibal_merchant'],
                'trackId' => $trackId
            ];
            
            $result = $this->callGateway('zibal_inquiry', 'https://gateway.zibal.ir/v1/inquiry', $inquiryParams);
            Log::channel('payment')->info('Zibal inquiry response', $this->filterLogData($result));

            if (($result['result'] ?? 0) === 100) {
                return [
                    'status' => $result['status'] ?? null,
                    'amount' => isset($result['amount']) ? $result['amount'] / 10 : null,
                    'cardNumber' => $result['cardNumber'] ?? null,
                    'refNumber' => $result['refNumber'] ?? null,
                    'paidAt' => $result['paidAt'] ?? null,
                    'orderId' => $result['orderId'] ?? null,
                    'description' => $result['description'] ?? null,
                ];
            }

            Log::channel('payment')->error('Zibal inquiry failed', $result);
            return false;
            
        } catch (\Exception $e) {
            Log::channel('payment')->error('Zibal inquiry exception', [
                'track_id' => $trackId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Standalone verify used by payment recovery (CheckPendingPayments).
     * Returns true on result 100 (verified) or 201 (already verified).
     *
     * Given the order, the gateway's answer must also match it - the amount
     * paid and the order it was paid for - wherever the gateway reports them.
     * The callback path always checked the amount; this recovery path checked
     * nothing but the result code, so it would accept any verified payment.
     */
    public function verify($trackId, $order = null)
    {
        try {
            $verifyParams = [
                'merchant' => $this->config['zibal_merchant'],
                'trackId' => $trackId
            ];

            $result = $this->callGateway('zibal_verify', 'https://gateway.zibal.ir/v1/verify', $verifyParams);

            Log::channel('payment')->info('Zibal verify response (recovery)', $this->filterLogData($result));

            $code = $result['result'] ?? 0;
            if ($code === 100 || $code === 201) {
                if ($order !== null) {
                    if (isset($result['amount']) && (int)$result['amount'] !== self::expectedRial($order)) {
                        Log::channel('payment')->error('Zibal verify (recovery): amount mismatch', [
                            'track_id' => $trackId,
                            'expected_amount' => self::expectedRial($order),
                            'received_amount' => $result['amount'],
                        ]);
                        return false;
                    }
                    if (isset($result['orderId']) && (string)$result['orderId'] !== (string)$order->trade_no) {
                        Log::channel('payment')->error('Zibal verify (recovery): payment belongs to another order', [
                            'track_id' => $trackId,
                            'expected_order' => $order->trade_no,
                            'paid_order' => $result['orderId'],
                        ]);
                        return false;
                    }
                }
                return true;
            }

            Log::channel('payment')->error('Zibal verify failed (recovery)', $result);
            return false;

        } catch (\Exception $e) {
            Log::channel('payment')->error('Zibal verify exception (recovery)', [
                'track_id' => $trackId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * What the gateway was asked to collect for an order, in rial: the order
     * total plus the handling fee checkout added (see pay()). Comparing with
     * the total alone failed every payment once a fee was configured.
     */
    public static function expectedRial($order): int
    {
        return ((int)$order->total_amount + (int)($order->handling_amount ?? 0)) * 10;
    }

    private function filterLogData($data)
    {
        if (!is_array($data)) {
            return $data;
        }

        $filtered = $data;
        $sensitiveFields = ['merchant', 'cardNumber', 'token'];
        
        foreach ($sensitiveFields as $field) {
            if (isset($filtered[$field])) {
                $filtered[$field] = '***' . substr($filtered[$field], -4);
            }
        }
        
        array_walk_recursive($filtered, function (&$value, $key) use ($sensitiveFields) {
            if (in_array($key, $sensitiveFields) && is_string($value)) {
                $value = '***' . substr($value, -4);
            }
        });
        
        return $filtered;
    }

    private function maskCardNumber($cardNumber)
    {
        if (empty($cardNumber) || !is_string($cardNumber)) {
            return 'N/A';
        }
        
        $cardNumber = preg_replace('/\D/', '', $cardNumber);
        
        if (strlen($cardNumber) < 10) {
            return 'N/A';
        }
        
        return substr($cardNumber, 0, 6) . str_repeat('*', max(6, strlen($cardNumber) - 10)) . substr($cardNumber, -4);
    }

    /**
     * Seconds one gateway call may take, its retry included. Checkout and the
     * bank's return reach the panel through the Iran relay, which stops waiting
     * after 25s; the old 30s proxy + 3x20s direct retries outlasted it.
     */
    public const GATEWAY_BUDGET = 12;
    private const CONNECT_TIMEOUT = 3;
    private const PROXY_TIMEOUT = 9;
    private const DIRECT_TIMEOUT = 8;

    /**
     * Zibal's answer as an array ([] when there was none).
     *
     * With the payment proxy switched on, Zibal is reached ONLY through it: the
     * proxy is there so that Zibal sees the proxy's address and never this
     * server's. A proxy that is down, not configured or answers with an error
     * fails the call; it never falls back to a direct request. With the proxy
     * off, Zibal is called directly.
     */
    protected function callGateway(string $action, string $url, array $params): array
    {
        $deadline = microtime(true) + self::GATEWAY_BUDGET;
        $proxy = $this->proxySettings();
        return $proxy !== null
            ? $this->sendViaProxy($action, $params, $proxy, $deadline)
            : $this->sendDirect($action, $url, $params, $deadline);
    }

    /** null when the payment proxy is off, else its URL and secret (either may be empty). */
    protected function proxySettings(): ?array
    {
        $settings = \DB::table('v2_bot_settings')
            ->whereIn('key', ['payment_proxy_enable', 'payment_proxy_url', 'payment_proxy_secret'])
            ->pluck('value', 'key');

        if ((string) ($settings['payment_proxy_enable'] ?? '') !== '1') {
            return null;
        }
        return [
            'url' => trim((string) ($settings['payment_proxy_url'] ?? '')),
            'secret' => (string) ($settings['payment_proxy_secret'] ?? ''),
        ];
    }

    /**
     * ارسال درخواست از طریق proxy - و فقط از طریق آن.
     * A connection failure or a server error from the proxy is tried once more
     * while the budget allows; a 4xx is the proxy refusing (secret, action) and
     * is not repeated.
     */
    protected function sendViaProxy(string $action, array $data, array $proxy, float $deadline): array
    {
        $missing = array_keys(array_filter([
            'payment_proxy_url' => !preg_match('#\Ahttps?://#i', $proxy['url']),
            'payment_proxy_secret' => $proxy['secret'] === '',
        ]));
        if ($missing) {
            Log::channel('payment')->error('Payment proxy is on but its URL or secret is not set; Zibal was not contacted', [
                'action' => $action, 'missing' => $missing,
            ]);
            return [];
        }

        $data['_action'] = $action;
        $data['_secret'] = $proxy['secret'];
        [$url, $options] = $this->proxyTarget($proxy['url']);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $left = $deadline - microtime(true);
            if ($left < 1 || ($attempt > 1 && $left < self::CONNECT_TIMEOUT)) {
                break;
            }
            try {
                $response = Http::withOptions($options)
                    ->timeout((int) max(1, min(self::PROXY_TIMEOUT, floor($left))))
                    ->post($url, $data);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                Log::channel('payment')->warning('Payment proxy unreachable', ['action' => $action, 'attempt' => $attempt]);
                continue;
            } catch (\Exception $e) {
                Log::channel('payment')->warning('Payment proxy request failed', [
                    'action' => $action, 'attempt' => $attempt, 'exception' => get_class($e),
                ]);
                break;
            }

            $result = $response->json();
            // Zibal's own answer always carries "result"; anything else is the proxy's.
            if (is_array($result) && array_key_exists('result', $result)) {
                return $result;
            }
            Log::channel('payment')->warning('Payment proxy answered without Zibal\'s reply', [
                'action' => $action,
                'attempt' => $attempt,
                'status' => $response->status(),
                'error' => is_array($result) && is_string($result['error'] ?? null) ? $result['error'] : null,
            ]);
            if ($response->clientError()) {
                break;
            }
        }
        return [];
    }

    /**
     * Where to send the proxy request, and the HTTP options for it.
     *
     * The proxy is normally reached through the SSH tunnel: the documented URL
     * https://127.0.0.1:19443/payment_proxy.php is the Iran server's own port
     * 443, whose certificate names the site (drmobjay.com), never 127.0.0.1, so
     * the TLS check failed on every request. For a loopback https URL the request
     * still goes to 127.0.0.1 on that port, but SNI, Host and the certificate
     * check use the host of the Zibal callback - the site that serves both
     * zibal_transit.php and payment_proxy.php. The certificate is still verified.
     */
    protected function proxyTarget(string $proxyUrl): array
    {
        $options = ['connect_timeout' => self::CONNECT_TIMEOUT];
        $parts = parse_url($proxyUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $site = strtolower((string) parse_url((string) ($this->config['zibal_callback'] ?? ''), PHP_URL_HOST));
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !in_array($host, ['127.0.0.1', 'localhost'], true)
            || !preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+\z/', $site)
            || filter_var($site, FILTER_VALIDATE_IP)) {
            return [$proxyUrl, $options];
        }

        $port = (int) ($parts['port'] ?? 443);
        $options['curl'] = [CURLOPT_RESOLVE => ["{$site}:{$port}:127.0.0.1"]];
        $url = "https://{$site}:{$port}" . ($parts['path'] ?? '/')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
        return [$url, $options];
    }

    /** Zibal directly (proxy off); a failed connection is tried once more while the budget allows. */
    protected function sendDirect(string $action, string $url, array $params, float $deadline): array
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $left = $deadline - microtime(true);
            if ($left < 1 || ($attempt > 1 && $left < self::CONNECT_TIMEOUT)) {
                break;
            }
            try {
                $response = Http::withOptions(['connect_timeout' => self::CONNECT_TIMEOUT])
                    ->timeout((int) max(1, min(self::DIRECT_TIMEOUT, floor($left))))
                    ->post($url, $params);
                $result = $response->json();
                return is_array($result) ? $result : [];
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                Log::channel('payment')->warning('Zibal unreachable', ['action' => $action, 'attempt' => $attempt]);
            }
        }
        return [];
    }

}