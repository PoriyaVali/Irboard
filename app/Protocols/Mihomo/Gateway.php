<?php

namespace App\Protocols\Mihomo;

use Illuminate\Validation\ValidationException;

/**
 * An optional V2bX listener in front of one fixed Mihomo outbound. The node
 * retains its original type and ID for accounting. Only the authenticated
 * SOCKS5/TLS listener is published, never the upstream profile.
 */
final class Gateway
{
    public const TYPES = ['wireguard', 'gostrelay', 'ssh', 'openvpn', 'tailscale', 'zerotier', 'easytier'];

    public const LOCAL_FIELDS = ['dialer_proxy', 'interface_name', 'routing_mark', 'state_dir', 'planet', 'listeners', 'mapped_listeners', 'proxy_networks', 'enable_exit_node'];

    public static function supports(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    public static function active(array $row): bool
    {
        return isset($row['gateway_host']) && $row['gateway_host'] !== '';
    }

    private static function fail(string $field, string $message): void
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public static function validate(string $type, array $row): void
    {
        if (!self::active($row)) return;
        $host = $row['gateway_host'];
        if (!self::supports($type) || !empty($row['parent_id'])) self::fail('parent_id', 'درگاه باید نود مستقل و بدون والد باشد.');
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !preg_match('/\.[a-z]{2,63}$/i', $host)) {
            self::fail('gateway_host', 'دامنهٔ عمومی سرور V2bX را بدون مسیر و پورت وارد کنید.');
        }
        if (empty($row['server_port']) || $row['server_port'] < 1 || $row['server_port'] > 65535) self::fail('server_port', 'پورت ورودی درگاه را تعیین کنید.');
        if (strcasecmp($host, rtrim($row['host'] ?? '', '.')) === 0 && (int)($row['port'] ?? 0) === (int)$row['server_port']) {
            self::fail('gateway_host', 'آدرس و پورت مقصد نمی‌تواند همان ورودی درگاه باشد.');
        }
        // The panel cannot choose the host's network interface, local files or
        // another dialer. Overlay state is isolated per node on the server.
        foreach (self::LOCAL_FIELDS as $field) {
            if (!empty($row[$field])) self::fail($field, 'این گزینه برای خروجی درگاه V2bX مجاز نیست.');
        }
        if (in_array($type, ['tailscale', 'zerotier', 'easytier'], true) && (!empty($row['host']) || !empty($row['port']))) {
            self::fail('host', 'شبکهٔ مجازی به آدرس و پورت سرویس جداگانه نیاز ندارد.');
        }
        if ($type === 'ssh' && empty($row['host_key'])) self::fail('host_key', 'برای درگاه، کلید عمومی تأییدشدهٔ میزبان SSH را وارد کنید.');
        if ($type === 'easytier' && empty($row['peers'])) self::fail('peers', 'درگاه EasyTier حداقل یک همتای خروجی می‌خواهد.');
        if ($type === 'tailscale' && !empty($row['control_url']) && !self::controlUrl($row['control_url'])) self::fail('control_url', 'نشانی کنترلر Headscale باید با https:// شروع شود.');
        foreach (array_merge(['host'], array_keys(ProtocolRegistry::all()[$type]['fields'])) as $column) {
            if (isset($row[$column]) && preg_match('/\{\{(?:uuid|user_id)\}\}/', json_encode($row[$column]))) {
                self::fail($column, 'درگاه از یک حساب ثابت سرویس بیرونی استفاده می‌کند. قالب کاربر را از این فیلد حذف کنید.');
            }
        }
        ManagedServer::validateRoutes(['managed' => true] + $row);
    }

    private static function controlUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_USER) === null;
    }

    /** Called only by the authenticated node API. */
    public static function config(string $type, array $row): array
    {
        self::validate($type, $row);
        $settings = Outbound::validate($type, ProtocolRegistry::options($type, $row));
        $settings = Outbound::adapterOptions($type, $settings);
        foreach (self::LOCAL_FIELDS as $field) unset($settings[str_replace('_', '-', $field)]);
        $settings = array_filter($settings, static function ($value) { return $value !== ''; });
        if ($type === 'easytier') $settings['no-listener'] = true;
        if ($type === 'tailscale' && empty($settings['hostname'])) $settings['hostname'] = 'irboard-' . $row['id'];
        return [
            'host' => $row['gateway_host'], 'server_name' => $row['gateway_host'],
            'server_port' => (int)$row['server_port'], 'tls' => true,
            'username' => '{{uuid}}', 'password' => '{{uuid}}',
            'gateway' => ['type' => ProtocolRegistry::all()[$type]['mihomo_type']] + $settings,
        ];
    }

    public static function subscription(array $row, $user): array
    {
        return [
            'name' => $row['name'], 'type' => 'socks5',
            'server' => $row['gateway_host'], 'port' => (int)$row['server_port'],
            'username' => (string)$user['uuid'], 'password' => (string)$user['uuid'],
            'tls' => true, 'skip-cert-verify' => false, 'udp' => !empty($row['udp']),
        ];
    }
}
