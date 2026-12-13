#!/usr/bin/env python3
"""Validate exported fictional profiles with the actual, pinned Mihomo core.

First run MihomoSubscriptionTest with IRBOARD_MIHOMO_CONTRACT_DIR set, then:
python3 tests/ValidateMihomoConfig.py --binary /path/to/mihomo --profiles /path/to/ClashMeta.json
Managed.json in the same directory, the managed profiles, is validated too, and so is
Xhttp.json, the XHTTP profiles.
Pass --served with the ServedNodeContractTest export for all 24 client protocols.
Exported credentials are validated without substitution. State lives in a temporary directory.
"""
import argparse
import json
import pathlib
import subprocess
import tempfile


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--binary', required=True, type=pathlib.Path)
    parser.add_argument('--profiles', required=True, type=pathlib.Path)
    parser.add_argument('--served', type=pathlib.Path, help='served.json exported by ServedNodeContractTest')
    args = parser.parse_args()
    binary = args.binary.resolve()
    version = subprocess.run([str(binary), '-v'], check=True, capture_output=True, text=True).stdout
    if 'v1.19.33 ' not in version:
        raise SystemExit('This contract targets Mihomo v1.19.33; use the pinned binary.')
    profiles = json.loads(args.profiles.read_text())
    expected = {'ssr', 'socks5', 'http', 'snell', 'wireguard', 'shadowquic', 'gost-relay', 'ssh',
                'mieru', 'sudoku', 'masque', 'openvpn', 'tailscale', 'zerotier', 'easytier', 'trusttunnel'}
    if {p['type'] for p in profiles} != expected or len(profiles) != len(expected):
        raise SystemExit('The exported contract must contain all 15 added protocols and TrustTunnel.')
    # Managed profiles, rendered for one subscriber, sit beside the catalog export.
    managed = args.profiles.with_name('Managed.json')
    if managed.exists():
        extra = json.loads(managed.read_text())
        if {p['type'] for p in extra} != {'http', 'socks5', 'mieru', 'shadowquic', 'sudoku', 'snell'}:
            raise SystemExit('Managed.json must contain the six managed protocols.')
        profiles = profiles + extra
    # Irboard exports provider settings separately for V2bX. Only the
    # subscriber side may become a client proxy.
    gateways = args.profiles.with_name('subscribers.json')
    if gateways.exists():
        extra = json.loads(gateways.read_text())
        if len(extra) != 7 or any(p.get('type') != 'socks5' or p.get('tls') is not True
                                  or p.get('skip-cert-verify') is not False for p in extra):
            raise SystemExit('Expected seven verified TLS gateway subscriptions.')
        profiles.extend(extra)
    # VLESS over XHTTP with the node's settings mapped into xhttp-opts, from
    # XhttpSubscriptionTest.
    xhttp = args.profiles.with_name('Xhttp.json')
    if xhttp.exists():
        extra = json.loads(xhttp.read_text())
        if len(extra) < 2 or any(p.get('network') != 'xhttp' for p in extra):
            raise SystemExit('Xhttp.json must contain the exported XHTTP profiles.')
        profiles = profiles + extra
    if args.served:
        if not managed.exists() or not xhttp.exists():
            raise SystemExit('Full protocol validation requires Managed.json and Xhttp.json.')
        nodes = json.loads(args.served.read_text())['nodes']
        profiles.extend(node['clash'] for node in nodes.values() if node['clash'] is not None)
        expected.update({'ss', 'vmess', 'vless', 'trojan', 'hysteria', 'hysteria2', 'tuic', 'anytls'})
        actual = {profile['type'] for profile in profiles}
        if actual != expected:
            raise SystemExit('Unexpected protocol coverage: ' + ', '.join(sorted(expected ^ actual)))

    with tempfile.TemporaryDirectory(prefix='irboard-mihomo-') as folder:
        root = pathlib.Path(folder)

        def validate(label, proxies):
            config = {'mode': 'rule', 'log-level': 'error', 'proxies': proxies,
                      'proxy-groups': [{'name': 'TEST', 'type': 'select', 'proxies': [p['name'] for p in proxies]}],
                      'rules': ['MATCH,DIRECT']}
            filename = root / 'config.json'
            filename.write_text(json.dumps(config))
            result = subprocess.run([str(binary), '-t', '-d', str(root), '-f', str(filename)],
                                    capture_output=True, text=True, timeout=30)
            if result.returncode:
                raise SystemExit(label + ': ' + result.stdout + result.stderr)
            print('PASS ' + label)

        for profile in profiles:
            validate(profile['name'], [profile])
        validate('combined subscription', profiles)
    print(f'All {len(profiles)} profiles across {len(expected)} protocols accepted by Mihomo v1.19.33.')


if __name__ == '__main__':
    main()
