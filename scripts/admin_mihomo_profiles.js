/* Local, data-only import for the Umi drawer. Never interpret shell hooks,
 * follow file references, or guess between multiple remote endpoints. */
function imnEndpoint(value) {
    var pair = /^(?:\[([a-f0-9:.]+)\]|([^\s\/:@?#]+)):(\d{1,5})$/i.exec(value.trim());
    return pair && +pair[3] > 0 && +pair[3] <= 65535 ? {host: pair[1] || pair[2], port: +pair[3]} : null;
}

function imnProfile(type, text) {
    function fail(line) {
        // Never echo a line of the profile: it may contain a private key.
        throw new Error(imnText('تنظیم نامعتبر، تکراری یا پشتیبانی‌نشده در خط ', 'Invalid, duplicate or unsupported setting at line ') + line);
    }
    function assign(target, key, value, line) {
        if (Object.prototype.hasOwnProperty.call(target, key) || value === '') fail(line);
        target[key] = value;
    }
    function list(value) { return value.split(',').map(part => part.trim()).filter(Boolean); }
    function number(value, line) {
        if (!/^\d+$/.test(value) || !Number.isSafeInteger(Number(value))) fail(line);
        return Number(value);
    }
    if (!text || text.length > 131072 || text.includes('\0')) throw new Error(imnText('فایل متنی حداکثر ۱۲۸ کیلوبایت وارد کنید.', 'Use a text profile up to 128 KiB.'));
    var lines = text.replace(/^\uFEFF/, '').split(/\r?\n/), out = {};
    if (type === 'wireguard') {
        var section = '', peers = [], peer;
        lines.forEach((raw, index) => {
            var line = index + 1, entry = raw.split('#')[0].trim();
            if (!entry || entry.startsWith(';')) return;
            if (/^\[interface\]$/i.test(entry) && !section) { section = 'interface'; return; }
            if (/^\[peer\]$/i.test(entry) && section) {
                section = 'peer'; peer = {}; peers.push(peer); return;
            }
            var parts = /^([a-z]+)\s*=\s*(.+)$/i.exec(entry);
            if (!parts || !section) fail(line);
            var key = parts[1].toLowerCase(), value = parts[2].trim();
            if (section === 'interface') {
                if (key === 'address') list(value).forEach(ip => assign(out, ip.includes(':') ? 'ipv6' : 'ip', ip, line));
                else if (key === 'privatekey') assign(out, 'private_key', value, line);
                else if (key === 'mtu') assign(out, 'mtu', number(value, line), line);
                else if (key === 'dns') { assign(out, 'dns', list(value), line); out.remote_dns_resolve = true; }
                else fail(line);
            } else if (key === 'endpoint') {
                var endpoint = imnEndpoint(value);
                if (!endpoint) fail(line);
                assign(peer, 'server', endpoint.host, line); peer.port = endpoint.port;
            } else if (key === 'publickey') assign(peer, 'public-key', value, line);
            else if (key === 'presharedkey') assign(peer, 'pre-shared-key', value, line);
            else if (key === 'allowedips') assign(peer, 'allowed-ips', list(value), line);
            else if (key === 'persistentkeepalive') {
                var interval = number(value, line);
                if (out.persistent_keepalive != null && out.persistent_keepalive !== interval) fail(line);
                out.persistent_keepalive = interval;
            } else fail(line);
        });
        if (!out.private_key || !(out.ip || out.ipv6) || !peers.length ||
            peers.some(p => !p.server || !p['public-key'] || !p['allowed-ips'] || !p['allowed-ips'].length)) {
            throw new Error(imnText('آدرس، کلید خصوصی و اطلاعات کامل هر همتا لازم است.', 'Provide an address, private key and complete peer entries.'));
        }
        if (peers.length > 1) return Object.assign(out, {peers: peers, host: '', port: null});
        out.host = peer.server; out.port = peer.port; out.public_key = peer['public-key'];
        if (peer['pre-shared-key']) out.pre_shared_key = peer['pre-shared-key'];
        out.allowed_ips = peer['allowed-ips'];
        return out;
    }
    if (type !== 'openvpn') fail(1);
    for (var i = 0; i < lines.length; i++) {
        var entry = lines[i].trim(), line = i + 1;
        if (!entry || /^[#;]/.test(entry)) continue;
        var block = /^<(ca|cert|key|tls-auth|tls-crypt|tls-crypt-v2|auth-user-pass)>$/i.exec(entry);
        if (block) {
            var name = block[1].toLowerCase(), contents = [];
            while (++i < lines.length && lines[i].trim().toLowerCase() !== '</' + name + '>') contents.push(lines[i]);
            if (i === lines.length) fail(line);
            if (name === 'auth-user-pass') {
                if (contents.length !== 2) fail(line);
                assign(out, 'username', contents[0], line); assign(out, 'password', contents[1], line);
            } else assign(out, name.replace(/-/g, '_'), contents.join('\n').trim(), line);
            continue;
        }
        var words = entry.replace(/\s+[#;].*$/, '').split(/\s+/), directive = words.shift().toLowerCase();
        if (['client','tls-client','nobind','persist-key','persist-tun','auth-nocache','pull'].includes(directive) && !words.length) continue;
        if (['verb','resolv-retry'].includes(directive) && words.length === 1) continue;
        if (directive === 'auth-user-pass' && !words.length) continue;
        if (directive === 'remote-cert-tls' && words.length === 1 && words[0] === 'server') continue;
        if (directive === 'remote') {
            if (!words.length || words.length > 3) fail(line);
            assign(out, 'host', words[0].replace(/^\[(.+)\]$/, '$1'), line);
            if (words[1]) assign(out, 'port', number(words[1], line), line);
            if (words[2] && out.proto !== words[2]) assign(out, 'proto', words[2], line);
        } else if (words.length === 1) {
            var field = directive.replace(/-/g, '_');
            if (field === 'proto' && out.proto === words[0]) continue;
            if (['proto','dev','cipher','auth','data_ciphers_fallback','key_direction','comp_lzo'].includes(field)) assign(out, field, words[0], line);
            else if (['port','ping','ping_restart','tran_window','tun_mtu'].includes(field)) assign(out, field === 'tun_mtu' ? 'mtu' : field, number(words[0], line), line);
            else if (field === 'data_ciphers') assign(out, field, words[0].split(':'), line);
            else fail(line);
        } else fail(line);
    }
    if (!out.host || !out.ca || (!!out.cert !== !!out.key)) throw new Error(imnText('یک مقصد، CA داخلی و در صورت استفاده، جفت گواهی و کلید لازم است.', 'Expected one remote, embedded CA and a matching certificate/key pair if used.'));
    return out;
}
