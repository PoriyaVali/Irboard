<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The link a customer opens to reach the bank: the gateway's own, or wrapped in
 * the transit page (bot setting payment_transit_*), which the gateway sees as the
 * referring site. Used by the site/app checkout and by the Telegram bot.
 */
class PaymentRedirect
{
    public static function forGateway(string $gatewayUrl): string
    {
        if (!preg_match('#\Ahttps?://#i', $gatewayUrl)) {
            return $gatewayUrl;
        }

        $settings = DB::table('v2_bot_settings')
            ->whereIn('key', ['payment_transit_enable', 'payment_transit_url'])
            ->pluck('value', 'key');
        $transit = trim((string) ($settings['payment_transit_url'] ?? ''));
        if ((string) ($settings['payment_transit_enable'] ?? '') !== '1' || !preg_match('#\Ahttps?://#i', $transit)) {
            return $gatewayUrl;
        }

        // Encoded: base64 can hold "+", which a query string turns into a space.
        // A transit address that already has a query gets "&", not a second "?".
        $separator = str_contains($transit, '?') ? '&' : '?';
        if ($separator === '?') {
            $transit = rtrim($transit, '/');
        }
        return $transit . $separator . 'url=' . rawurlencode(base64_encode($gatewayUrl));
    }
}
