<?php

namespace App\Utils;

/**
 * A v2node node in the shape of its protocol's own table.
 *
 * One v2node row can be any protocol, and keeps its TLS and transport options
 * in tls_settings and network_settings. The builders of Stash, Loon, Surge and
 * Surfboard read the columns of the per-protocol tables (tlsSettings,
 * server_name, insecure, version). They were handed the row with only its type
 * replaced, so the first column it does not have ended the whole request: one
 * visible v2node node answered 500 to every subscriber of those clients. The
 * Clash builders dropped the certificate name of its VMess nodes instead.
 */
final class V2nodeShape
{
    public static function unwrap(array $server): array
    {
        if (($server['type'] ?? null) !== 'v2node' || empty($server['protocol'])) {
            return $server;
        }
        $server['type'] = $server['protocol'];
        $tls = is_array($server['tls_settings'] ?? null) ? $server['tls_settings'] : [];
        $network = is_array($server['network_settings'] ?? null) ? $server['network_settings'] : [];
        $serverName = ($tls['server_name'] ?? '') !== '' ? $tls['server_name'] : null;
        $insecure = (int)($tls['allow_insecure'] ?? 0);

        switch ($server['type']) {
            case 'vmess':
                $server['networkSettings'] = $network;
                $server['tlsSettings'] = ['serverName' => $serverName, 'allowInsecure' => $insecure] + $tls;
                break;
            case 'trojan':
                $server['server_name'] = $serverName;
                $server['allow_insecure'] = $insecure;
                break;
            case 'hysteria2':
                $server['type'] = 'hysteria';
                $server['version'] = 2;
                $server['server_name'] = $serverName;
                $server['insecure'] = $insecure;
                break;
            case 'tuic':
            case 'anytls':
                $server['server_name'] = $serverName;
                $server['insecure'] = $insecure;
                break;
            case 'shadowsocks':
                // The HTTP obfuscation of the shadowsocks table's own columns.
                if (($server['network'] ?? null) === 'http') {
                    $server['obfs'] = 'http';
                    $server['obfs-host'] = $network['Host'] ?? '';
                    $server['obfs-path'] = $network['path'] ?? '/';
                }
                break;
        }

        return $server;
    }
}
