'use strict';
// Real Chromium checks of both prebuilt admin bundles; no npm dependencies.
const { test, before, after, beforeEach, afterEach } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const http = require('node:http');
const { spawn } = require('node:child_process');
const root = path.resolve(__dirname, '..');
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
let server, chrome, profile, cdp, origin, state;
const pages = new Set();
class CDP {
    constructor(url) {
        this.ws = new WebSocket(url); this.next = 0; this.pending = new Map();
        this.ready = new Promise((resolve, reject) => { this.ws.addEventListener('open', resolve, { once: true }); this.ws.addEventListener('error', reject, { once: true }); });
        this.ws.addEventListener('message', event => {
            const message = JSON.parse(event.data);
            if (!message.id) return;
            const pending = this.pending.get(message.id); if (!pending) return;
            this.pending.delete(message.id); clearTimeout(pending.timeout);
            if (message.error) pending.reject(new Error(JSON.stringify(message.error))); else pending.resolve(message.result);
        });
    }
    async call(method, params = {}, sessionId) {
        await this.ready;
        const id = ++this.next;
        const result = new Promise((resolve, reject) => {
            const timeout = setTimeout(() => { this.pending.delete(id); reject(new Error('CDP timed out: ' + method)); }, 15000);
            this.pending.set(id, { resolve, reject, timeout });
        });
        this.ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
        return result;
    }
}

const types = ['ssr', 'socks5', 'http', 'snell', 'wireguard', 'shadowquic', 'gostrelay', 'ssh', 'mieru', 'sudoku', 'masque', 'openvpn', 'tailscale', 'zerotier', 'easytier'];
const formSelector = '[data-mihomo-form]';
function fieldSelector(name) { return formSelector + ' [data-mihomo-field=' + JSON.stringify(name) + ']'; }
async function chooseSelect(page, name, value) {
    const field = fieldSelector(name);
    if (value === '' || value == null) {
        const cleared = await page.evaluate(`(()=>{const field=document.querySelector(${JSON.stringify(field)}),clear=field.querySelector('.ant-select-selection__clear');if(!clear)return false;clear.click();return true;})()`);
        if (cleared) return;
    }
    await page.click(field + ' .ant-select-selection');
    await page.wait('Array.from(document.querySelectorAll(".ant-select-dropdown:not(.ant-select-dropdown-hidden) .ant-select-dropdown-menu-item")).some(e=>e.getBoundingClientRect().height>0)');
    await page.evaluate(`(()=>{const value=${JSON.stringify(String(value))},items=Array.from(document.querySelectorAll('.ant-select-dropdown:not(.ant-select-dropdown-hidden) .ant-select-dropdown-menu-item'));const item=items.find(item=>{const marked=item.matches('[data-mihomo-option]')?item:item.querySelector('[data-mihomo-option]');return marked&&marked.getAttribute('data-mihomo-option')===value;})||items.find(item=>item.getAttribute('data-value')===value||item.getAttribute('title')===value||item.textContent.trim().toLowerCase()===value.toLowerCase())||items.find(item=>value===''&&/No parent|بدون والد/.test(item.textContent));if(!item)throw new Error('Missing option '+value+' for '+${JSON.stringify(name)});item.click();})()`);
}
async function advanced(page) {
    if (!await page.evaluate('document.querySelector("[data-mihomo-advanced]").getAttribute("aria-expanded")==="true"')) await page.click('[data-mihomo-advanced]');
    await page.wait('document.querySelector("[data-mihomo-advanced]").getAttribute("aria-expanded")==="true"');
}

async function openPage(lang = 'en', bundle = 'umi.js', auth = 'fixture-admin-token', viewport = { width: 1440, height: 1100 }, route = '/server/manage') {
    const { targetId } = await cdp.call('Target.createTarget', { url: 'about:blank' });
    const { sessionId } = await cdp.call('Target.attachToTarget', { targetId, flatten: true });
    const page = {
        sessionId,
        async evaluate(expression) {
            const result = await cdp.call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }, sessionId);
            if (result.exceptionDetails) throw new Error(JSON.stringify(result.exceptionDetails));
            return result.result.value;
        },
        async wait(expression) {
            const deadline = Date.now() + 10000;
            while (Date.now() < deadline) { if (await this.evaluate(`Boolean(${expression})`)) return; await delay(30); }
            const diagnostic = await this.evaluate('({url:location.href,text:document.body.innerText.slice(-1500),forms:document.querySelectorAll("[data-mihomo-form]").length,tables:document.querySelectorAll(".ant-table").length})');
            throw new Error('Browser condition timed out: ' + expression + ' ' + JSON.stringify(diagnostic));
        },
        async click(selector) { await this.evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`); },
        async set(name, value) {
            const selector = fieldSelector(name);
            const kind = await this.evaluate(`(()=>{const field=document.querySelector(${JSON.stringify(selector)});if(!field)throw new Error('Missing field '+${JSON.stringify(name)});const toggle=field.matches('.ant-switch')?field:field.querySelector('.ant-switch');if(toggle){const desired=${JSON.stringify(value)}===true||${JSON.stringify(value)}==='true';if((toggle.getAttribute('aria-checked')==='true')!==desired)toggle.click();return 'switch';}const native=field.matches('input,textarea,select')?field:field.querySelector('input:not([type=hidden]),textarea,select');if(field.querySelector('.ant-select'))return 'select';if(!native)throw new Error('Missing input '+${JSON.stringify(name)});const proto=native.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:native.tagName==='SELECT'?HTMLSelectElement.prototype:HTMLInputElement.prototype;Object.getOwnPropertyDescriptor(proto,'value').set.call(native,${JSON.stringify(String(value))});native.dispatchEvent(new Event(native.tagName==='SELECT'?'change':'input',{bubbles:true}));native.dispatchEvent(new Event('blur',{bubbles:true}));return 'input';})()`);
            if (kind === 'select') await chooseSelect(this, name, value);
        },
        async fieldValue(name) {
            return this.evaluate(`(()=>{const field=document.querySelector(${JSON.stringify(fieldSelector(name))});if(!field)return null;const toggle=field.querySelector('.ant-switch');if(toggle)return toggle.getAttribute('aria-checked')==='true';const selected=field.querySelector('.ant-select-selection-selected-value');if(selected)return selected.textContent.trim();const input=field.matches('input,textarea,select')?field:field.querySelector('input:not([type=hidden]),textarea,select');return input?input.value:field.textContent;})()`);
        },
        async toggle(name, checked) { await this.set(name, checked); },
        async screenshot(filename) {
            const result = await cdp.call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false }, sessionId);
            fs.writeFileSync(filename, Buffer.from(result.data, 'base64'));
        },
        async close() { await cdp.call('Target.closeTarget', { targetId }); pages.delete(page); }
    };
    pages.add(page);
    await cdp.call('Page.enable', {}, sessionId);
    await cdp.call('Emulation.setDeviceMetricsOverride', { width: viewport.width, height: viewport.height, deviceScaleFactor: 1, mobile: viewport.width <= 768 }, sessionId);
    if (viewport.touch) await cdp.call('Emulation.setTouchEmulationEnabled', {enabled: true, maxTouchPoints: 5}, sessionId);
    if (viewport.userAgent) await cdp.call('Network.setUserAgentOverride', { userAgent: viewport.userAgent }, sessionId);
    await cdp.call('Page.navigate', { url: `${origin}/secure-fixture?lang=${lang}&bundle=${bundle}&token=${encodeURIComponent(auth)}#${route}` }, sessionId);
    if (route !== '/server/manage') { await page.wait('window.fixtureReady && document.querySelector("#main-container .ant-tabs-tab")'); return page; }
    await page.wait('window.fixtureReady && document.querySelector("#main-container .ant-table, #main-container .ant-list")');
    if (state.nodes.length) await page.wait('document.querySelectorAll("#main-container tr.ant-table-row, #main-container .v2board_node_mobile").length>=' + Math.min(10, state.nodes.length));
    return page;
}
function freshState() {
    return { protocols: JSON.parse(fs.readFileSync(path.join(__dirname, 'Fixtures/MihomoCatalog.json'), 'utf8')), nodes: [], requests: [], fail: false, forbidden: false,
        portStatus: { ok: true, updated_at: new Date().toISOString(), ports: [] }, portRequests: [], portFailure: false,
        config: { site: { app_name: 'Irboard fixture' }, subscribe: { plan_change_enable: 1, reset_traffic_method: 0, surplus_enable: 1, allow_new_period: 0, new_order_event_id: 0,
            renew_order_event_id: 0, change_order_event_id: 0, show_info_to_server_enable: 0, show_subscribe_method: 0, show_subscribe_expire: 5, subscribe_serve_ips: 0 },
            invite: {}, frontend: {}, server: {}, email: {}, telegram: {}, app: {}, safe: {}, ticket: {}, deposit: {} }, configSaves: [] };
}
function nativeNode(row) {
    return { host: '', port: null, server_port: null, group_id: ['1'], route_id: [], tags: [], rate: 1, sort: 0, show: 0, parent_id: null,
        available_status: null, online: null, load_status: null, last_check_at: null, last_push_at: null, ...row };
}
before(async () => {
    state = freshState();
    server = http.createServer(async (req, res) => {
        const url = new URL(req.url, 'http://localhost');
        if (url.pathname.startsWith('/assets/admin/')) {
            const file = path.resolve(root, '.' + url.pathname.replace('/assets/', '/public/assets/'));
            if (!file.startsWith(path.join(root, 'public', 'assets') + path.sep) || !fs.existsSync(file)) { res.statusCode = 404; res.end(); return; }
            res.setHeader('Content-Type', file.endsWith('.css') ? 'text/css' : 'text/javascript'); res.end(fs.readFileSync(file)); return;
        }
        if (url.pathname.startsWith('/api/')) {
            res.setHeader('Content-Type', 'application/json');
            if (url.pathname.endsWith('/system/getNodePorts')) {
                state.portRequests.push({ auth: req.headers.authorization, method: req.method });
                if (req.headers.authorization !== 'fixture-admin-token') { res.statusCode = 403; res.end(JSON.stringify({ message: 'Admin access required' })); return; }
                if (state.portFailure) { res.statusCode = 503; res.end(JSON.stringify({ message: 'Unavailable' })); return; }
                res.end(JSON.stringify({ data: state.portStatus })); return;
            }
            const type = url.pathname.split('/').slice(-2)[0];
            const catalog = url.pathname.endsWith('/server/protocols');
            const specific = types.includes(type);
            const sorting = url.pathname.endsWith('/server/manage/sort');
            if (specific || sorting || catalog) {
                let raw = ''; for await (const part of req) raw += part;
                const action = sorting ? 'sort' : catalog ? 'fetch' : url.pathname.split('/').pop(), payload = raw ? JSON.parse(raw) : undefined;
                state.requests.push({ action, type, payload, auth: req.headers.authorization });
                if (state.forbidden || req.headers.authorization !== 'fixture-admin-token') { res.statusCode = 403; res.end(JSON.stringify({ message: 'Admin access required' })); return; }
                if (action === 'fetch') { res.end(JSON.stringify({ data: { version: '1.19.33', protocols: state.protocols,  } })); return; }
                if (state.fail) { res.statusCode = 422; res.end(JSON.stringify({ message: 'Invalid settings', errors: { 'password': ['Required credential'] } })); return; }
                const index = payload.id ? state.nodes.findIndex(row => row.id === payload.id && row.type === type) : -1;
                let savedId;
                if (action === 'save') {
                    const row = nativeNode({ ...payload, type, id: payload.id || Math.max(0, ...state.nodes.filter(row => row.type === type).map(row => row.id)) + 1 });
                    if (index >= 0) state.nodes[index] = row; else state.nodes.push(row);
                    savedId = row.id;
                }
                if (action === 'update') state.nodes[index].show = Number(payload.show);
                if (action === 'drop') state.nodes.splice(index, 1);
                if (action === 'copy') state.nodes.push({ ...state.nodes[index], id: Math.max(...state.nodes.map(row => row.id)) + 1, name: state.nodes[index].name + ' (copy)', show: 0 });
                if (action === 'sort') {
                    for (const row of state.nodes) if (payload[row.type] && payload[row.type][row.id] !== undefined) row.sort = payload[row.type][row.id];
                    state.nodes.sort((a, b) => a.sort - b.sort);
                }
                res.end(JSON.stringify(savedId ? { data: true, id: savedId } : { data: true })); return;
            }
            if (url.pathname.endsWith('/config/fetch')) { res.end(JSON.stringify({ data: state.config })); return; }
            if (url.pathname.endsWith('/config/save')) {
                let raw = ''; for await (const part of req) raw += part;
                const saved = Object.fromEntries(new URLSearchParams(raw));
                state.configSaves.push({ saved, auth: req.headers.authorization });
                for (const [key, value] of Object.entries(saved)) if (key in state.config.subscribe) state.config.subscribe[key] = Number(value);
                res.end(JSON.stringify({ data: true })); return;
            }
            const user = { email: 'fixture@example.invalid', is_admin: 1, avatar_url: '', balance: 0, commission_balance: 0 };
            const data = /\/user\/(info|checkLogin)$/.test(url.pathname) ? user :
                url.pathname.endsWith('/server/group/fetch') ? [{ id: 1, name: 'Group <b>one</b>' }] :
                url.pathname.endsWith('/server/route/fetch') ? [] :
                url.pathname.endsWith('/server/manage/getNodes') ? state.nodes : [];
            res.end(JSON.stringify({ data })); return;
        }
        const bundle = url.searchParams.get('bundle') === 'umi-fa.js' ? 'umi-fa.js' : 'umi.js';
        res.setHeader('Content-Type', 'text/html; charset=utf-8');
        res.end(`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no"><link rel="stylesheet" href="/assets/admin/components.chunk.css"><link rel="stylesheet" href="/assets/admin/umi.css"></head><body><div id="root"></div><script>localStorage.setItem('authorization',${JSON.stringify(url.searchParams.get('token'))});localStorage.setItem('umi_locale',${JSON.stringify(url.searchParams.get('lang') === 'fa' ? 'fa-IR' : 'en-US')});window.routerBase='/';window.settings={secure_path:'fixture-admin',title:'Irboard fixture',theme:{sidebar:'light',header:'light',color:'blue'},version:'test',background_url:'',logo:''};window.confirm=()=>true;window.fixtureReady=true;</script><script src="/assets/admin/vendors.async.js"></script><script src="/assets/admin/components.async.js"></script><script src="/assets/admin/${bundle}"></script></body></html>`);
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    const executable = [process.env.CHROME_BIN, '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'].filter(Boolean).find(file => fs.existsSync(file));
    assert.ok(executable, 'Chromium is required; set CHROME_BIN');
    profile = fs.mkdtempSync(path.join(os.tmpdir(), 'irboard-mihomo-browser-'));
    // Saved node forms hold usernames and passwords. Chrome's password manager
    // then checks them against Google's breach list, and for a fixture password
    // such as "pass" it opens a tab-modal warning that silently drops every
    // later click and key press on the page, so the + menu stops opening.
    fs.mkdirSync(path.join(profile, 'Default'));
    fs.writeFileSync(path.join(profile, 'Default', 'Preferences'), JSON.stringify({
        credentials_enable_service: false,
        profile: { password_manager_enabled: false, password_manager_leak_detection: false }
    }));
    chrome = spawn(executable, ['--headless=new', '--remote-debugging-port=0', '--no-first-run', '--no-default-browser-check', '--disable-background-networking', '--disable-component-update', '--disable-extensions', '--disable-sync', '--no-sandbox', '--user-data-dir=' + profile, 'about:blank'], { stdio: ['ignore', 'ignore', 'pipe'] });
    // Chromium's own output, kept for when it does not start: the runner image
    // is not ours, and a browser that exits or hangs says why only there.
    let chromeLog = '', chromeExit = null;
    chrome.stderr.on('data', chunk => { chromeLog = (chromeLog + chunk).slice(-8000); });
    chrome.on('exit', (code, signal) => { chromeExit = signal || code; });
    const activePort = path.join(profile, 'DevToolsActivePort');
    const deadline = Date.now() + 60000;
    while (!fs.existsSync(activePort) && chromeExit === null && Date.now() < deadline) await delay(50);
    assert.ok(fs.existsSync(activePort), `Chromium remote debugging did not start (${executable}, exit ${chromeExit}):\n${chromeLog}`);
    const [port, endpoint] = fs.readFileSync(activePort, 'utf8').trim().split(/\r?\n/);
    cdp = new CDP(`ws://127.0.0.1:${port}${endpoint}`); await cdp.ready;
});
beforeEach(() => { state = freshState(); });
afterEach(async () => { for (const page of Array.from(pages)) await page.close(); });
after(async () => {
    // Browser.close replies before Chromium finishes writing its profile.
    // Observe exit before deleting it, including the signal/exit-already case.
    const stopped = chrome && new Promise(resolve => {
        if (chrome.exitCode !== null || chrome.signalCode !== null) resolve();
        else chrome.once('exit', resolve);
    });
    if (cdp) { try { await cdp.call('Browser.close'); } catch (_) {} cdp.ws.close(); }
    if (chrome) chrome.kill();
    if (stopped) await stopped;
    if (server) await new Promise(resolve => server.close(resolve));
    if (profile) {
        const resolved = path.resolve(profile);
        assert.equal(path.dirname(resolved), path.resolve(os.tmpdir()), 'Refuse profile cleanup outside its temporary root');
        assert.ok(path.basename(resolved).startsWith('irboard-mihomo-browser-'), 'Refuse an unexpected profile path');
        await fs.promises.rm(resolved, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 });
    }
});
const addButton = '[data-mihomo-add-menu]';
const openMenu = '.ant-dropdown:not(.ant-dropdown-hidden) [data-mihomo-add]';
async function activate(page, selector, touch = false) {
    const point = await page.evaluate(`(() => {
        const element = document.querySelector(${JSON.stringify(selector)});
        const box = element.getBoundingClientRect();
        const x = box.left + box.width / 2, y = box.top + box.height / 2;
        const hit = element.contains(document.elementFromPoint(x, y));
        const stack = hit ? [] : document.elementsFromPoint(x, y).slice(0, 6).map(el => el.tagName + '#' + el.id + '.' + el.className);
        return {x, y, hit, stack};
    })()`);
    assert.ok(point.hit, selector + ' is covered or outside the viewport: ' + JSON.stringify(point));
    const {x, y} = point;
    if (touch) {
        await cdp.call('Input.dispatchTouchEvent', {type: 'touchStart', touchPoints: [{x, y}]}, page.sessionId);
        await cdp.call('Input.dispatchTouchEvent', {type: 'touchEnd', touchPoints: []}, page.sessionId);
    } else {
        for (const type of ['mousePressed', 'mouseReleased']) {
            await cdp.call('Input.dispatchMouseEvent', {type, x, y, button: 'left', clickCount: 1}, page.sessionId);
        }
    }
}
async function addMenu(page, touch = false) {
    // The node table mounts before its initial request has finished. AntD
    // deliberately blocks the entire toolbar while the loading mask is up.
    await page.wait('!document.querySelector("#main-container .ant-spin-spinning, #main-container .ant-spin-blur")');
    if (!await page.evaluate(`!!document.querySelector('${openMenu}')`)) await activate(page, addButton, touch);
    await page.wait(`(()=>{const item=document.querySelector('${openMenu}');if(!item)return false;const menu=item.closest(".ant-dropdown"),box=menu.getBoundingClientRect();return box.width>100 && box.height>100 && Number(getComputedStyle(menu).opacity)>=.99;})()`);
}
test('touch opens, dismisses and reopens the node picker on phones and tablets', async () => {
    for (const [width, height] of [[320, 568], [390, 844], [767, 720], [768, 1024], [820, 390], [1024, 768]]) {
        if (width !== 320) portFixture();
        const fa = width !== 768 && width !== 1024;
        const page = await openPage(fa ? 'fa' : 'en', fa ? 'umi-fa.js' : 'umi.js', 'fixture-admin-token', {
            width, height, touch: true,
            userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36'
        });
        await page.wait('!document.querySelector(".ant-spin-spinning")');
        assert.ok(await page.evaluate(`(() => {
            const b = document.querySelector('${addButton}').getBoundingClientRect();
            return b.width >= 44 && b.height >= 44 && b.left >= 0 && b.right <= innerWidth;
        })()`), 'reachable tap target at width ' + width);
        await addMenu(page, true);
        await activate(page, addButton, true);
        await page.wait(`!document.querySelector('${openMenu}')`);
        await addMenu(page, true);
        const item = '.ant-dropdown:not(.ant-dropdown-hidden) [data-mihomo-add="easytier"]';
        await page.evaluate(`document.querySelector('${item}').scrollIntoView({block:"nearest"})`);
        await activate(page, item, true);
        await page.wait('document.querySelector("[data-mihomo-form=easytier]")');
        await closeForm(page);
        await page.wait(`!document.querySelector('${openMenu}')`);
        await addMenu(page, true);
        await page.close();
    }
});
async function openForm(page, protocol) {
    await addMenu(page);
    await page.evaluate('document.querySelector(' + JSON.stringify('[data-mihomo-add="' + protocol + '"]').toString() + ').scrollIntoView({block:"nearest"})');
    await page.click('.ant-dropdown:not(.ant-dropdown-hidden) [data-mihomo-add="' + protocol + '"]');
    await page.wait('document.querySelector(' + JSON.stringify('[data-mihomo-form="' + protocol + '"]') + ') && document.querySelector("[data-mihomo-save]") && !document.querySelector("[data-mihomo-save]").disabled');
    await page.wait('(()=>{const form=document.querySelector("[data-mihomo-form]"),panel=form && form.closest(".ant-drawer-content-wrapper");if(!panel)return false;const box=panel.getBoundingClientRect();return box.width>=Math.min(innerWidth,450)-2 && box.width<=Math.min(innerWidth,550)+2 && box.left>=-2 && box.right<=innerWidth+2;})()');
}
async function closeForm(page) {
    await page.evaluate('document.querySelector("[data-mihomo-form]").closest(".ant-drawer").querySelector(".ant-drawer-close").click()');
    await page.wait('!document.querySelector("[data-mihomo-form]")');
    await page.wait('Array.from(document.querySelectorAll(".ant-drawer-mask")).every(mask=>{const style=getComputedStyle(mask),box=mask.getBoundingClientRect();return style.display==="none" || style.visibility==="hidden" || style.pointerEvents==="none" || box.width===0 || box.height===0;})');
}
async function selectGroup(page) {
    await page.click(fieldSelector('group_id') + ' .ant-select-selection');
    await page.wait('document.querySelector(".ant-select-dropdown:not(.ant-select-dropdown-hidden) .ant-select-dropdown-menu-item")');
    await page.click('.ant-select-dropdown:not(.ant-select-dropdown-hidden) .ant-select-dropdown-menu-item');
}
async function draft(page, protocol = 'socks5', name = 'Fictional node') {
    await openForm(page, protocol); await page.set('name', name); await selectGroup(page);
    if (!['tailscale', 'zerotier', 'easytier'].includes(protocol)) {
        await page.set('host', 'new.example.test'); await page.set('port', '1443');
    }
    await page.set('rate', '1.5');
}
async function saved(page, count) {
    await page.wait('!document.querySelector("[data-mihomo-form]") && document.querySelectorAll("#main-container tr.ant-table-row").length>=' + count);
    // A new managed node explains its next steps once; acknowledge it.
    await delay(150);
    if (await page.evaluate('!!document.querySelector("[data-mihomo-next-steps]")')) {
        await page.evaluate('document.querySelector("[data-mihomo-next-steps]").closest(".ant-modal-content").querySelector(".ant-btn-primary").click()');
        await page.wait('!document.querySelector("[data-mihomo-next-steps]")');
    }
}
async function rowAction(page, name, action) {
    await page.evaluate(`(()=>{const row=Array.from(document.querySelectorAll('#main-container tr.ant-table-row')).find(row=>row.textContent.includes(${JSON.stringify(name)}));if(!row)throw new Error('Missing native row');row.querySelector('a.ant-dropdown-trigger').click();})()`);
    await page.wait('document.querySelector(".ant-dropdown:not(.ant-dropdown-hidden)")');
    await page.evaluate(`(()=>{const menu=Array.from(document.querySelectorAll('.ant-dropdown [data-mihomo-edit]')).find(e=>e.getBoundingClientRect().y>=0).closest('ul');const item=Array.from(menu.querySelectorAll('li')).find(item=>item.textContent.trim()===${JSON.stringify(action)});if(!item)throw new Error('Missing native action');item.click();})()`);
}

test('all fifteen protocol choices open normal forms from the existing + menu in both bundles', async () => {
    for (const [lang, bundle] of [['en', 'umi.js'], ['fa', 'umi-fa.js']]) {
        const page = await openPage(lang, bundle);
        assert.equal(await page.evaluate('document.querySelectorAll("#main-container .ant-table").length'), 1);
        assert.equal(await page.evaluate('!!document.querySelector("#irboard-mihomo-nodes")'), false);
        await addMenu(page);
        if (lang === 'fa' && process.env.MIHOMO_SCREENSHOT_DIR) await page.screenshot(path.join(process.env.MIHOMO_SCREENSHOT_DIR, 'native-add-menu.png'));
        assert.deepEqual(await page.evaluate('Array.from(document.querySelectorAll(".ant-dropdown:not(.ant-dropdown-hidden) [data-mihomo-add]")).map(e=>e.dataset.mihomoAdd)'), types);
        assert.match(await page.evaluate('document.querySelector("[data-mihomo-add]").closest(".ant-dropdown").textContent'), /Shadowsocks/);
        for (const type of types) {
            await openForm(page, type);
            assert.equal(await page.evaluate('document.querySelector("[data-mihomo-form]").dataset.mihomoForm'), type);
            assert.ok(await page.evaluate('Boolean(document.querySelector("[data-mihomo-form] [name=name]") && document.querySelector("[data-mihomo-form] [name=rate]") && document.querySelector("[data-mihomo-form] .ant-select"))'));
            assert.ok(await page.evaluate('Array.from(document.querySelectorAll("[data-mihomo-form] [name]")).some(e=>!["name","rate","host","port","server_port","parent_id","sort","show"].includes(e.name))'), type + ' has ordinary protocol fields');
            if (!['tailscale', 'zerotier', 'easytier'].includes(type)) {
                assert.ok(await page.evaluate('Boolean(document.querySelector("[data-mihomo-form] [name=host]"))'));
                // Existing direct profiles are preserved. New supported nodes default to V2bX.
                assert.equal(await page.evaluate('Boolean(document.querySelector("[data-mihomo-listener]"))'), Boolean(state.protocols[type].managed_server || state.protocols[type].v2bx_gateway), type + ' listener summary');
            }
            assert.equal(await page.evaluate('document.querySelector("[data-mihomo-advanced]").getAttribute("aria-expanded")'), 'false');
            const controls = await page.evaluate('(()=>{const form=document.querySelector("[data-mihomo-form]");return {plain:Array.from(form.querySelectorAll("input:not([type=hidden]):not([type=file]),textarea")).filter(e=>!e.closest(".ant-select")&&!e.classList.contains("ant-input")).map(e=>e.name),help:Array.from(form.querySelectorAll("[data-mihomo-field]")).filter(e=>e.getBoundingClientRect().height>0).map(e=>({field:e.dataset.mihomoField,label:(e.querySelector("label")||{}).textContent||"",help:(e.querySelector("[data-mihomo-help]")||{}).textContent||""})),sections:Array.from(form.querySelectorAll("[data-mihomo-section]")).filter(e=>e.getBoundingClientRect().height>0).map(e=>e.textContent.trim()),footer:!!document.querySelector(".ant-drawer-open .v2board-drawer-action .ant-btn-primary[data-mihomo-save]")};})()');
            assert.deepEqual(controls.plain, [], type + ' uses the bundled AntD inputs');
            assert.ok(controls.help.length >= 7, type + ' exposes ordinary field guidance');
            for (const field of controls.help) {
                assert.ok(field.label.trim().length > 0, type + '/' + field.field + ' has a label');
                assert.ok(field.help.trim().length >= 18, type + '/' + field.field + ' explains what to enter or how the option works');
            }
            assert.ok(controls.sections.length >= 2, type + ' separates ordinary connection and protocol settings');
            assert.ok(controls.footer, type + ' uses the original drawer action footer');
            if (!['tailscale', 'zerotier', 'easytier'].includes(type)) assert.equal(await page.fieldValue('host'), '', type + ' never prefills the fixture server');
            assert.equal(await page.fieldValue('rate'), '1');
            const secrets = await page.evaluate('Array.from(document.querySelectorAll("[data-mihomo-form] input,[data-mihomo-form] textarea")).filter(e=>/^(username|password|private_key|pre_shared_key|psk|key|auth_key|network_secret|identity_secret)$/.test(e.name)).map(e=>({name:e.name,value:e.value}))');
            for (const field of secrets) assert.ok(field.value === '' || field.value === '{{uuid}}', type + '/' + field.name + ' has no fictional saved credential');
            if (lang === 'fa' && type === 'http' && process.env.MIHOMO_SCREENSHOT_DIR) await page.screenshot(path.join(process.env.MIHOMO_SCREENSHOT_DIR, 'native-managed-http-fa.png'));
            await advanced(page);
            const advancedHelp = await page.evaluate('Array.from(document.querySelectorAll("[data-mihomo-form] [data-mihomo-field]")).filter(e=>e.getBoundingClientRect().height>0).map(e=>({field:e.dataset.mihomoField,help:(e.querySelector("[data-mihomo-help]")||{}).textContent||""}))');
            if (state.protocols[type].managed_server) {
                assert.ok(await page.evaluate('!!document.querySelector("[data-mihomo-auth]")'));
                assert.deepEqual(advancedHelp.filter(field => ['username', 'password', 'key', 'psk', 'certificate', 'private_key'].includes(field.field)), [], type);
            }
            for (const field of advancedHelp) assert.ok(field.help.trim().length >= 18, type + '/' + field.field + ' advanced guidance');
            if (lang === 'fa' && type === 'ssh' && process.env.MIHOMO_SCREENSHOT_DIR) await page.screenshot(path.join(process.env.MIHOMO_SCREENSHOT_DIR, 'native-node-form.png'));
            await closeForm(page);
        }
        assert.match(await page.evaluate('document.querySelector("[data-mihomo-add-menu]").closest("#main-container").textContent'), /مدیریت|نود|ترتیب/);
        await page.close();
    }
});

test('ordinary fields create and edit a node in the same native table and keep typed advanced options', async () => {
    const page = await openPage(); const name = '<img src=x onerror="window.pwned=1">';
    await draft(page, 'http', name);
    await advanced(page); await page.set('server_port', '2443');
    await page.toggle('managed', false);
    await page.set('username', 'fixture-user'); await page.set('password', ' secret ');
    await page.set('tls', 'false'); await page.set('sort', '8');
    await advanced(page);
    const headers = { 'X-Test': ' value ' };
    await page.set('headers', JSON.stringify(headers));
    await page.click('[data-mihomo-save]'); await saved(page, 1);
    const request = state.requests.find(request => request.action === 'save'), payload = request.payload;
    assert.equal(request.type, 'http');
    assert.equal(payload.type, undefined); assert.equal(payload.outbound_settings, undefined);
    assert.equal(payload.host, 'new.example.test'); assert.equal(payload.port, 1443); assert.equal(payload.server_port, 2443); assert.equal(payload.rate, 1.5);
    assert.equal(payload.password, ' secret '); assert.equal(payload.tls, false); assert.deepEqual(payload.headers, headers);
    assert.deepEqual(payload.group_id, ['1']);
    assert.equal(await page.evaluate('!!document.querySelector("#main-container img[src=x]") || !!window.pwned'), false);
    assert.match(await page.evaluate('document.querySelector("#main-container .ant-table").textContent'), /HTTP/);
    await page.click('#main-container [data-mihomo-edit="1"]');
    await page.wait('document.querySelector("[data-mihomo-form] [name=rate]")');
    assert.equal(await page.evaluate('document.querySelector("[data-mihomo-form] [name=rate]").value'), '1.5');
    // An external service has no V2bX listener; its stored value is kept untouched.
    assert.equal(await page.evaluate('Boolean(document.querySelector("[data-mihomo-form] [name=server_port]"))'), false);
    await page.set('name', 'Edited native node');
    await page.click('[data-mihomo-save]'); await saved(page, 1);
    assert.equal(state.nodes[0].server_port, 2443);
    await page.wait('document.querySelector("#main-container .ant-table").textContent.includes("Edited native node")');
    assert.match(await page.evaluate('document.querySelector("#main-container .ant-table").textContent'), /Edited native node/);
});

test('native visibility, copy, delete and mixed ordering controls work for new protocols', async () => {
    state.nodes = [nativeNode({ id: 1, name: 'existing SS node', type: 'shadowsocks', host: 'native.example.test', port: 8443, group_id: ['1'], show: 1 }),
        nativeNode({ id: 1, name: 'New SOCKS node', type: 'socks5', host: 'node.example.test', port: 1080, server_port: 2080, group_id: ['1'], show: 0, sort: 1, username: 'fixture', password: 'fixture', udp: true })];
    const page = await openPage();
    await page.evaluate('Array.from(document.querySelectorAll("#main-container tr.ant-table-row")).find(row=>row.textContent.includes("New SOCKS node")).querySelector(".ant-switch").click()');
    await page.wait('Array.from(document.querySelectorAll("#main-container tr.ant-table-row")).some(row=>row.textContent.includes("New SOCKS node") && row.querySelector(".ant-switch-checked"))');
    assert.equal(state.nodes.find(row => row.type === 'socks5').show, 1);
    await rowAction(page, 'New SOCKS node', 'کپی');
    await page.wait('document.querySelector("#main-container .ant-table").textContent.includes("(copy)")');
    const copy = state.nodes.find(row => row.name.endsWith('(copy)'));
    assert.equal(copy.show, 0); assert.equal(copy.server_port, 2080);
    await page.evaluate('Array.from(document.querySelectorAll("#main-container button")).find(button=>button.textContent.includes("ویرایش ترتیب")).click()');
    await page.wait('Array.from(document.querySelectorAll("#main-container button")).some(button=>button.textContent.includes("ذخیره‌ی ترتیب"))');
    await page.evaluate('Array.from(document.querySelectorAll("#main-container button")).find(button=>button.textContent.includes("ذخیره‌ی ترتیب")).click()');
    await page.wait('Array.from(document.querySelectorAll("#main-container button")).some(button=>button.textContent.includes("ویرایش ترتیب"))');
    const sort = state.requests.find(request => request.action === 'sort');
    assert.ok(sort && sort.payload.socks5 && sort.payload.shadowsocks, 'native sorting sends all node types');
    await rowAction(page, copy.name, 'حذف');
    await page.wait('!document.querySelector("#main-container .ant-table").textContent.includes("(copy)")');
    assert.equal(state.nodes.filter(row => row.type === 'socks5').length, 1);
});

test('invalid advanced JSON and rejected saves retain ordinary form values', async () => {
    const page = await openPage(); await draft(page, 'http');
    await page.toggle('managed', false);
    await page.set('password', 'retained-password');
    await advanced(page);
    await page.set('headers', '{broken');
    await page.click('[data-mihomo-save]');
    assert.equal(state.requests.filter(request => request.action === 'save').length, 0);
    assert.equal(await page.evaluate('document.querySelector("[data-mihomo-form] [name=headers]").value'), '{broken');
    state.fail = true;
    await page.set('headers', '{"X-Test":"retained value"}');
    await page.click('[data-mihomo-save]');
    await page.wait('document.querySelector(".ant-drawer-open [role=alert]") && !document.querySelector("[data-mihomo-save]").disabled');
    assert.match(await page.evaluate('document.querySelector(".ant-drawer-open [role=alert]").textContent'), /Required credential/);
    assert.equal(await page.evaluate('document.querySelector("[data-mihomo-form] [name=name]").value'), 'Fictional node');
    assert.equal(await page.evaluate('document.querySelector("[data-mihomo-form] [name=port]").value'), '1443');
});

test('route and account changes discard a drawer draft and stale credentials', async () => {
    const page = await openPage(); await draft(page); await page.toggle('managed', false); await page.set('password', 'private-draft');
    await page.evaluate('location.hash="/plan"'); await page.wait('!document.querySelector("[data-mihomo-form]")');
    await page.evaluate('location.hash="/server/manage"'); await page.wait('document.querySelector("[data-mihomo-add-menu]")');
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-form]")'), false);
    await draft(page); await page.toggle('managed', false); await page.set('password', 'private-draft');
    const saves = state.requests.filter(request => request.action === 'save').length;
    await page.evaluate('localStorage.setItem("authorization","another-account")');
    await page.wait('!document.querySelector("[data-mihomo-form]")');
    assert.equal(state.requests.filter(request => request.action === 'save').length, saves);
    assert.equal(await page.evaluate('document.body.textContent.includes("private-draft")'), false);
});

test('logged out pages do not fetch protocol settings without opening a valid drawer', async () => {
    const page = await openPage('en', 'umi.js', ''); await delay(350);
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-form]")'), false);
    assert.equal(state.requests.filter(request => request.action === 'fetch').length, 0);
});


test('parent choices stay within one protocol and optional booleans preserve their default', async () => {
    state.nodes = [
        nativeNode({id:1, type:'http', name:'HTTP root', host:'root.test', port:443}),
        nativeNode({id:2, type:'http', name:'HTTP child', parent_id:1, host:'child.test', port:443}),
        nativeNode({id:3, type:'http', name:'HTTP grandchild', parent_id:2, host:'grandchild.test', port:443}),
        nativeNode({id:4, type:'socks5', name:'Other protocol', host:'other.test', port:1080})
    ];
    const page = await openPage();
    await page.click('#main-container [data-mihomo-edit="2"]');
    await page.wait('document.querySelector("[data-mihomo-form] [data-mihomo-field=parent_id]")');
    await page.click(fieldSelector('parent_id') + ' .ant-select-selection');
    assert.deepEqual(await page.evaluate('Array.from(document.querySelectorAll(".ant-select-dropdown:not(.ant-select-dropdown-hidden) [data-mihomo-option]")).map(e=>e.getAttribute("data-mihomo-option"))'), ['', '1']);
    await page.evaluate('document.querySelector("[data-mihomo-form] [name=name]").focus()');
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-form] [name=password]")'), false);
    await page.set('parent_id', '');
    await page.wait('document.querySelector("[data-mihomo-form] [name=password]")');
    assert.match(await page.fieldValue('tls'), /Protocol default|پیش‌فرض/);
    await page.set('tls', 'false');
    await page.click('[data-mihomo-save]');
    await saved(page, 4);
    const request = state.requests.find(r=>r.action==='save');
    assert.equal(request.type, 'http');assert.equal(request.payload.id, 2);assert.equal(request.payload.parent_id, null);assert.equal(request.payload.tls, false);
});

test('the V2bX listening port is offered only for a managed root node, and SSH explains host verification', async () => {
    const page = await openPage();
    const listening = () => page.evaluate('Boolean(document.querySelector("[data-mihomo-form] [name=server_port]"))');
    await openForm(page, 'http');
    assert.equal(await listening(), false);
    await advanced(page);
    assert.equal(await listening(), true);
    await page.toggle('managed', false);
    assert.equal(await listening(), false, 'an external service has no V2bX listener');
    await page.toggle('managed', true);
    assert.equal(await listening(), true);
    await closeForm(page);
    await openForm(page, 'ssh');
    assert.equal(await listening(), true);
    await page.toggle('gateway', false);
    assert.equal(await listening(), false);
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-direct]")'), true);
    assert.match(await page.evaluate('document.querySelector("[data-mihomo-section=security]").textContent'), /SSH server verification/);
    assert.match(await page.evaluate('document.querySelector("[data-mihomo-field=host_key] textarea").placeholder'), /^ssh-ed25519 /);
});

test('all seven gateway drafts use separate ports, fixed credentials and minimal controls', async () => {
    const page = await openPage();
    for (const [type, fields] of Object.entries({
        wireguard: {private_key: 'private', public_key: 'public', ip: '10.0.0.2'},
        gostrelay: {username: 'user', password: 'pass'},
        ssh: {username: 'user', password: 'secret', host_key: 'ssh-ed25519 first\nssh-rsa second'},
        openvpn: {ca: 'embedded', username: 'name', password: 'pass'},
        tailscale: {auth_key: 'secret', control_url: 'https://control.example.test'},
        zerotier: {network: '1234567890abcdef'},
        easytier: {network_name: 'overlay', network_secret: 'secret', peers: 'tcp://peer.test:11010\nudp://peer2.test:11010'}
    })) {
        await draft(page, type);
        assert.equal(await page.fieldValue('gateway'), true);
        if (type === 'wireguard') assert.match(await page.evaluate('document.querySelector("[data-mihomo-help=private_key]").textContent'), /Only V2bX/);
        if (type === 'gostrelay') assert.doesNotMatch(await page.evaluate('document.querySelector("[data-mihomo-help=password]").textContent'), /client subscription/);
        assert.equal(await page.fieldValue('server_port'), '443');
        assert.equal(await page.fieldValue('route_id'), null);
        assert.equal(await page.fieldValue('host_key_algorithms'), null);
        const listenPort = 3443 + state.nodes.length;
        await page.set('gateway_host', 'gw.example.test:' + listenPort);
        assert.equal(await page.fieldValue('server_port'), String(listenPort));
        for (const [key, value] of Object.entries(fields)) await page.set(key, value);
        const count = state.nodes.length + 1;
        await page.click('[data-mihomo-save]');
        await page.wait('document.querySelector("[data-mihomo-next-steps] textarea")');
        const cmd = await page.evaluate('document.querySelector("[data-mihomo-next-steps] textarea").value');
        assert.ok(cmd.includes('--nodes ' + type + ':1 ') && !cmd.includes('secret'));
        await saved(page, count);
        const payload = state.requests.filter(r => r.action === 'save').at(-1).payload;
        assert.equal(payload.gateway_host, 'gw.example.test');
        assert.equal(payload.server_port, listenPort);
        assert.ok(!('gateway' in payload) && !('managed' in payload));
        if (payload.host) assert.equal(payload.port, 1443);
        if (fields.host_key) assert.deepEqual(payload.host_key, fields.host_key.split('\n'));
        if (fields.peers) assert.deepEqual(payload.peers, fields.peers.split('\n'));
    }
});

test('gateway edits keep credentials private, direct profiles stay direct and ports avoid collisions', async () => {
    state.nodes = [
        nativeNode({id: 5, type: 'ssh', name: 'Gateway', host: 'server.example.test', port: 22, managed: true,
            gateway_host: 'edge.example.test', server_port: 443, username: 'upstream', host_key: ['ssh-ed25519 sample'], password: 'pass'}),
        nativeNode({id: 9, type: 'gostrelay', name: 'Existing direct profile', host: 'legacy.example.test', port: 8443})
    ];
    const page = await openPage();
    await page.click('#main-container [data-mihomo-edit="5"]');
    await page.wait('document.querySelector("[data-mihomo-form=ssh]")');
    await page.toggle('gateway', false);
    assert.equal(await page.fieldValue('gateway'), true);
    assert.equal(await page.fieldValue('host_key'), 'ssh-ed25519 sample');
    assert.equal(await page.fieldValue('server_port'), '443');
    await closeForm(page);
    await page.click('#main-container [data-mihomo-edit="9"]');
    await page.wait('document.querySelector("[data-mihomo-form=gostrelay]")');
    assert.equal(await page.fieldValue('gateway'), false);
    assert.equal(await page.fieldValue('gateway_host'), null);
    await closeForm(page);
    await draft(page,'gostrelay');
    await page.set('gateway_host','edge.example.test');
    assert.equal(await page.fieldValue('server_port'),'8443');
    await page.set('server_port','443');
    await page.click('[data-mihomo-save]');
    await page.wait('document.querySelector("[data-mihomo-error=server_port]")');
    await page.set('server_port','7443');
    await page.set('gateway_host','other.example.test');
    assert.equal(await page.fieldValue('server_port'),'7443');
    assert.equal(state.requests.filter(r=>r.action==='save').length,0);
});

test('local profile imports reject hooks and replace only connection settings', async () => {
    const page = await openPage('fa', 'umi-fa.js');
    const upload = async text => page.evaluate(`(()=>{const input=document.querySelector('[data-mihomo-import]');const d=new DataTransfer();d.items.add(new File([${JSON.stringify(text)}],"profile.conf"));input.files=d.files;input.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    await openForm(page, 'wireguard');
    await page.set('gateway_host', 'edge.example.test');
    assert.match(await page.fieldValue('name'), /edge\.example\.test/);
    await page.set('name', 'Custom name');
    await selectGroup(page);
    const wg = '[Interface]\nPrivateKey = private\nAddress=10.1.1.1/24\n[Peer]\nEndpoint=[2001:db8::1]:5151\nPublicKey=public\nAllowedIPs=10.0.0.0/8\n';
    await upload(wg + 'PostUp = never-run');
    await page.wait('document.querySelector("[data-mihomo-form]").parentNode.querySelector("[role=alert]")');
    assert.equal(await page.fieldValue('private_key'), '');
    await upload(wg);
    await page.wait('document.querySelector("[name=host]").value==="2001:db8::1"');
    assert.equal(await page.fieldValue('port'), '5151');
    assert.equal(await page.fieldValue('name'), 'Custom name');
    assert.equal(await page.fieldValue('gateway_host'), 'edge.example.test');
    await page.click('[data-mihomo-save]'); await saved(page, 1);
    const payload = state.requests.filter(r=>r.action==='save').at(-1).payload;
    assert.deepEqual(payload.allowed_ips,['10.0.0.0/8']);
    await openForm(page, 'openvpn');
    await upload('client\nremote vpn.example.test 2345\nproto udp\nremote-cert-tls server\n<ca>\nCA test\n</ca>\n<auth-user-pass>\nexample\nsecret\n</auth-user-pass>');
    await page.wait('document.querySelector("[name=host]").value==="vpn.example.test"');
    assert.equal(await page.fieldValue('ca'), 'CA test');
    assert.equal(await page.fieldValue('password'), 'secret');
    await upload('client\nremote new.example.test\n<ca>\nnew CA\n</ca>');
    await page.wait('document.querySelector("[name=host]").value==="new.example.test"');
    assert.equal(await page.fieldValue('password'), '');
    assert.equal(await page.fieldValue('port'), '1194');
});

test('managed username and password defaults work for all four login-based protocols', async () => {
    const page = await openPage();
    for (const type of ['http','socks5','mieru','shadowquic']) {
        await draft(page,type,'Managed '+type);
        assert.equal(await page.fieldValue('managed'),true);
        await advanced(page);
        assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-field=username],[data-mihomo-field=password]")'),false);
        const expectedCount = state.nodes.length + 1;
        await page.click('[data-mihomo-save]');await saved(page,expectedCount);
        const request=state.requests.filter(r=>r.action==='save').at(-1);
        assert.equal(request.payload.managed,true);assert.ok(!('username' in request.payload) && !('password' in request.payload));
    }
    await openForm(page,'wireguard');
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-field=managed]")'),false);
});


test('managed Snell accepts a hostname without JSON and leaves subscriber keys to V2bX', async () => {
    const page = await openPage();
    await draft(page, 'snell');
    await page.click('[data-mihomo-save]');
    await page.wait('document.querySelector("[data-mihomo-error=obfs_opts]")');
    await page.set('obfs_opts', 'tls.example.test');
    await advanced(page);
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-field=psk]")'), false);
    const count = state.nodes.length + 1;
    await page.click('[data-mihomo-save]'); await saved(page, count);
    assert.deepEqual(state.requests.filter(r => r.action === 'save').at(-1).payload.obfs_opts,
        {mode: 'shadow-tls', version: 3, host: 'tls.example.test'});
});

test('Mieru retains the single port while switching between external ranges and managed mode', async () => {
    const page = await openPage('fa', 'umi-fa.js');
    await draft(page, 'mieru');
    const visible = name => page.evaluate('!!document.querySelector("[data-mihomo-form] [name=' + name + ']")');
    assert.equal(await visible('port_range'), false);
    await page.toggle('managed', false);
    await page.set('port_range', '3000-2000');
    assert.equal(await visible('port'), false);
    await page.click('[data-mihomo-save]');
    await page.wait('document.querySelector("[data-mihomo-error=port_range]")');
    await page.set('port_range', '2000-3000');
    await page.toggle('managed', true);
    assert.equal(await visible('port_range'), false);
    assert.equal(await page.fieldValue('port'), '1443');
    const count = state.nodes.length + 1;
    await page.click('[data-mihomo-save]'); await saved(page, count);
    const payload = state.requests.filter(r => r.action === 'save').at(-1).payload;
    assert.equal(payload.port, 1443);
    assert.equal(payload.port_range, null);
});

test('required native fields show actionable inline errors before sending a save', async () => {
    const page = await openPage();
    await openForm(page, 'http');
    await page.click('[data-mihomo-save]');
    await page.wait('document.querySelector("[data-mihomo-form] .has-error, [data-mihomo-form] [data-mihomo-error]")');
    assert.equal(state.requests.filter(request => request.action === 'save').length, 0);
    const errors = await page.evaluate('document.querySelector("[data-mihomo-form]").textContent');
    assert.match(errors, /required|enter|select/i);
    await page.set('name', 'Validated node');
    await page.set('host', 'node.example.test');
    await page.set('port', '1443');
    await page.set('rate', '1');
    await page.click('[data-mihomo-save]');
    assert.equal(state.requests.filter(request => request.action === 'save').length, 0, 'an access group must be chosen');
    await selectGroup(page);
    await page.click('[data-mihomo-save]');
    await saved(page, 1);
    assert.equal(state.requests.filter(request => request.action === 'save').length, 1);
});

test('editing an external node preserves explicit false, null and user-selected protocol settings', async () => {
    state.nodes = [nativeNode({ id: 9, name: 'Existing external HTTP', type: 'http', host: 'external.example.test', port: 8080, server_port: 8080,
        managed: false, tls: null, skip_cert_verify: false, udp: false, username: 'external-user', password: 'retained-secret', headers: { 'X-Original': 'preserved' } })];
    const page = await openPage();
    await page.click('#main-container [data-mihomo-edit="9"]');
    await page.wait('document.querySelector("[data-mihomo-form] [data-mihomo-field=managed]")');
    assert.equal(await page.fieldValue('managed'), false, 'new managed default is not applied to saved external nodes');
    assert.match(await page.fieldValue('tls'), /Protocol default|پیش‌فرض/);
    assert.equal(await page.fieldValue('username'), 'external-user');
    await page.set('name', 'Renamed external HTTP');
    await page.click('[data-mihomo-save]');
    await saved(page, 1);
    const payload = state.requests.find(request => request.action === 'save').payload;
    assert.equal(payload.managed, false);
    assert.equal(payload.tls, null);
    assert.equal(payload.skip_cert_verify, false);
    assert.equal(payload.username, 'external-user');
    assert.equal(payload.password, 'retained-secret');
    assert.deepEqual(payload.headers, { 'X-Original': 'preserved' });
});

test('editing a WireGuard peer list preserves its saved optional single-peer endpoint', async () => {
    const peers = [{server: 'peer.example.test', port: 51820, 'public-key': 'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=', 'allowed-ips': ['0.0.0.0/0']}];
    state.nodes = [nativeNode({id: 12, type: 'wireguard', name: 'Peer node', host: 'retained.example.test', port: 51820, server_port: 51820,
        private_key: 'YmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmI=', ip: '10.0.0.2', peers: peers})];
    const page = await openPage();
    await page.click('#main-container [data-mihomo-edit="12"]');
    await page.wait('document.querySelector("[data-mihomo-form] [name=name]")');
    await page.set('name', 'Renamed peer node');
    await page.set('peers', JSON.stringify(peers, null, 2));
    await page.click('[data-mihomo-save]'); await saved(page, 1);
    const payload = state.requests.find(request => request.action === 'save').payload;
    assert.equal(payload.host, 'retained.example.test'); assert.equal(payload.port, 51820);
    assert.deepEqual(payload.peers, peers);
});

test('mobile Persian forms fit the viewport and retain the native drawer actions', async () => {
    const page = await openPage('fa', 'umi-fa.js', 'fixture-admin-token', { width: 390, height: 844 });
    await openForm(page, 'http');
    const geometry = await page.evaluate('(()=>{const form=document.querySelector("[data-mihomo-form]"),panel=form.closest(".ant-drawer-content-wrapper"),box=panel.getBoundingClientRect(),action=document.querySelector(".ant-drawer-open .v2board-drawer-action"),save=document.querySelector("[data-mihomo-save]");return {width:box.width,left:box.left,right:box.right,scroll:form.scrollWidth,client:form.clientWidth,actions:action?Array.from(action.querySelectorAll("button")).map(b=>({text:b.textContent,native:b.classList.contains("ant-btn")})):[],save:save.getBoundingClientRect().toJSON(),drawer:{scroll:form.closest(".ant-drawer-body").scrollWidth,client:form.closest(".ant-drawer-body").clientWidth},offenders:Array.from(form.querySelectorAll("*")).map(e=>({tag:e.tagName,cls:e.className,box:e.getBoundingClientRect().toJSON()})).filter(e=>e.box.height>0&&(e.box.right>innerWidth+2||e.box.left < -2)).slice(0,8)};})()');
    assert.ok(geometry.left >= -2 && geometry.right <= 392, JSON.stringify(geometry));
    assert.ok(geometry.width >= 388 && geometry.width <= 392, JSON.stringify(geometry));
    if (process.env.MIHOMO_SCREENSHOT_DIR) await page.screenshot(path.join(process.env.MIHOMO_SCREENSHOT_DIR, 'native-node-mobile-fa.png'));
    assert.ok(geometry.drawer.scroll <= geometry.drawer.client + 2, 'drawer content has no horizontal overflow: '+JSON.stringify(geometry));
    assert.ok(geometry.actions.length >= 2 && geometry.actions.every(action => action.native));
    assert.ok(geometry.save.bottom <= 846 && geometry.save.top >= 0, 'save remains visible at the bottom of the mobile drawer');
    await advanced(page);
    assert.ok(await page.evaluate('document.querySelector("[data-mihomo-form]").closest(".ant-drawer-body").scrollWidth<=document.querySelector("[data-mihomo-form]").closest(".ant-drawer-body").clientWidth+2'));
    if (process.env.MIHOMO_SCREENSHOT_DIR) await page.screenshot(path.join(process.env.MIHOMO_SCREENSHOT_DIR, 'native-node-mobile-fa.png'));
});

test('external credentials stay in their draft and never enter a managed save', async () => {
    const page = await openPage();
    await draft(page, 'socks5');
    await advanced(page);
    await page.toggle('managed', false);
    await page.set('username', 'shared-user'); await page.set('password', 'shared-password');
    await page.set('private_key', 'provider-key'); await page.set('certificate', 'provider-certificate');
    await page.toggle('managed', true);
    assert.equal(await page.evaluate('!!document.querySelector("[name=password],[name=private_key]")'), false);
    await page.toggle('managed', false);
    assert.equal(await page.fieldValue('password'), 'shared-password');
    await page.toggle('managed', true);
    await page.click('[data-mihomo-save]'); await saved(page, 1);
    const payload = state.requests.find(request => request.action === 'save').payload;
    assert.equal(payload.managed, true);
    for (const key of ['username', 'password', 'private_key', 'certificate']) assert.ok(!(key in payload));
});

test('a saved Sudoku master key never becomes an external subscriber key', async () => {
    state.nodes = [nativeNode({id: 8, type: 'sudoku', name: 'Sudoku', managed: true, host: 'node.test', port: 443, key: 'a'.repeat(64)})];
    const page = await openPage();
    await page.click('#main-container [data-mihomo-edit="8"]');
    await page.wait('document.querySelector("[data-mihomo-auth]")');
    await advanced(page);
    await page.toggle('managed', false);
    assert.ok(await page.evaluate('!!document.querySelector("[data-mihomo-mode-change]")'));
    assert.equal(await page.fieldValue('key'), '');
    await page.click('[data-mihomo-save]');
    await page.wait('document.querySelector("[data-mihomo-error=key]")');
    await page.toggle('managed', true);
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-mode-change]")'), false);
    await page.click('[data-mihomo-save]'); await saved(page, 1);
    assert.ok(!('key' in state.requests.find(r => r.action === 'save').payload));
});

test('optional TLS and SSH controls follow their prerequisites', async () => {
    const page = await openPage();
    await openForm(page, 'http'); await advanced(page);
    const visible = field => page.evaluate('!!document.querySelector("[data-mihomo-field=' + field + ']")');
    assert.ok(await visible('sni'));
    await page.set('tls', 'false');
    assert.equal(await visible('sni'), false);
    assert.equal(await visible('fingerprint'), false);
    await closeForm(page);
    await openForm(page, 'ssh'); await advanced(page);
    assert.equal(await visible('private_key_passphrase'), false);
    await page.set('private_key', 'key');
    assert.ok(await visible('private_key_passphrase'));
});

test('the ten original protocol drawers keep their native controls and explain their fields', async () => {
    const protocols = [
        ['v2node', 'V2node'], ['shadowsocks', 'Shadowsocks'], ['vmess', 'VMess'],
        ['trojan', 'Trojan'], ['hysteria', 'Hysteria'], ['tuic', 'Tuic'],
        ['vless', 'VLess'], ['anytls', 'AnyTLS'], ['mdns', 'MDNS'], ['trusttunnel', 'TrustTunnel']
    ];
    for (const [lang, bundle] of [['en', 'umi.js'], ['fa', 'umi-fa.js']]) {
        const page = await openPage(lang, bundle);
        for (const [protocol, label] of protocols) {
            await addMenu(page);
            await page.evaluate(`(()=>{const dropdown=document.querySelector('.ant-dropdown:not(.ant-dropdown-hidden) [data-mihomo-add]').closest('.ant-dropdown'),item=Array.from(dropdown.querySelectorAll('li')).find(item=>!item.querySelector('[data-mihomo-add]')&&item.textContent.trim().toLowerCase().includes(${JSON.stringify(label.toLowerCase())}));if(!item)throw new Error('Missing original protocol '+${JSON.stringify(protocol)});const trigger=item.querySelector('a');trigger.scrollIntoView({block:'nearest'});trigger.click();})()`);
            const hook = '.ant-drawer-open [data-native-node-intro="' + protocol + '"]';
            await page.wait('document.querySelector(' + JSON.stringify(hook) + ')');
            const guidance = await page.evaluate(`(()=>{const intro=document.querySelector(${JSON.stringify(hook)}),drawer=intro.closest('.ant-drawer');return {intro:intro.textContent,help:Array.from(drawer.querySelectorAll('[data-native-node-help]')).filter(e=>e.getBoundingClientRect().height>0).map(e=>({field:e.dataset.nativeNodeHelp,text:e.textContent})),groups:Array.from(drawer.querySelectorAll('.form-group')).filter(e=>e.getBoundingClientRect().height>0&&e.querySelector('input.ant-input,textarea.ant-input,.ant-select,.ant-switch')).map(e=>({label:(e.querySelector('label')||{}).textContent||'',help:!!e.querySelector('[data-native-node-help]')})),inputs:Array.from(drawer.querySelectorAll('input.ant-input,textarea.ant-input')).filter(e=>e.getBoundingClientRect().height>0).map(e=>({label:e.getAttribute('aria-label'),help:e.getAttribute('aria-describedby')})),footer:!!drawer.querySelector('.v2board-drawer-action .ant-btn-primary')};})()`);
            assert.ok(guidance.intro.trim().length >= 30, protocol + ' explains the protocol');
            assert.ok(guidance.help.length >= 5, protocol + ' has guidance for the native fields');
            for (const field of guidance.help) assert.ok(field.text.trim().length >= 18, protocol + '/' + field.field + ' guidance');
            for (const group of guidance.groups) assert.ok(group.help, protocol + '/' + group.label + ' has field guidance');
            for (const input of guidance.inputs) assert.ok(input.help, protocol + ' inputs associate visible guidance for assistive technology');
            assert.ok(guidance.footer, protocol + ' keeps the native fixed action footer');
            if (process.env.MIHOMO_SCREENSHOT_DIR && lang === 'fa' && protocol === 'vless') await page.screenshot(path.join(process.env.MIHOMO_SCREENSHOT_DIR, 'native-original-vless-fa.png'));
            await page.evaluate('document.querySelector(' + JSON.stringify(hook) + ').closest(".ant-drawer").querySelector(".ant-drawer-close").click()');
            await page.wait('!document.querySelector(' + JSON.stringify(hook) + ')');
        }
        await page.close();
    }
});

test('ShadowQUIC setup uses only an independent DNS name for the JLS upstream', async () => {
    const page = await openPage('fa', 'umi-fa.js');
    for (const [index, host] of ['quic.example.test', 'new.example.test', 'bad.example;id'].entries()) {
        await draft(page, 'shadowquic');
        await page.set('sni', host);
        await page.click('[data-mihomo-save]');
        await page.wait('document.querySelector("[data-mihomo-next-steps]")');
        const command = await page.evaluate('document.querySelector("[data-mihomo-next-steps] textarea")?.value');
        if (index === 0) assert.match(command, /--mihomo-jls-upstream quic.example.test:443 --mihomo-jls-sni quic.example.test$/);
        else assert.equal(command, undefined);
        await saved(page, index + 1);
    }
});

test('quick edits follow the public port and preserve distinct listen ports and custom settings', async () => {
    for (const port of [443, 8443]) {
        state.nodes = [nativeNode({id: 9, name: 'Custom HTTP', type: 'http', managed: true, host: 'old.example.test',
            port: 443, server_port: port, tls: false, tags: ['private'], sort: 7})];
        const page = await openPage();
        await page.click('#main-container [data-mihomo-edit="9"]');
        await page.wait('document.querySelector("[data-mihomo-listener]")');
        await page.set('host', 'new.example.test'); await page.set('port', '1443');
        assert.equal(await page.fieldValue('name'), 'Custom HTTP');
        assert.ok((await page.evaluate('document.querySelector("[data-mihomo-listener]").textContent')).includes(port === 443 ? '1443' : '8443'));
        await page.click('[data-mihomo-save]'); await saved(page, 1);
        const payload = state.requests.filter(r => r.action === 'save').at(-1).payload;
        assert.equal(payload.server_port, port === 443 ? null : port);
        assert.equal(payload.tls, false); assert.deepEqual(payload.tags, ['private']); assert.equal(payload.sort, 7);
        await page.close();
    }
});

test('a managed node needs only its name, groups, address and port, and says what comes next', async () => {
    const page = await openPage();
    await openForm(page, 'sudoku');
    assert.equal(await page.fieldValue('managed'), true);
    assert.match(await page.evaluate('document.querySelector("[data-mihomo-description]").textContent'), /V2bX synchronizes subscribers and usage/);
    assert.equal(await page.evaluate('!!document.querySelector("[data-mihomo-field=key]")'), false, 'the panel generates the key');
    await selectGroup(page);
    await page.set('host', 'first.example.test');
    assert.equal(await page.fieldValue('name'), 'Sudoku · first.example.test');
    await page.set('host', 'new.example.test'); await page.set('port', '2443');
    await page.click('[data-mihomo-save]');
    await page.wait('document.querySelector("[data-mihomo-next-steps=\'1\']") && document.body.textContent.includes("v2bx config")');
    assert.match(await page.evaluate('document.querySelector(".ant-modal-content").textContent'), /saved with ID 1/);
    const command = await page.evaluate('document.querySelector("[data-mihomo-next-steps] textarea").value');
    assert.match(command, /--nodes sudoku:1 --core mihomo --api-key-file/);
    assert.doesNotMatch(command, /fixture-admin-token|--output \/etc\/V2bX\/config.json/);
    await saved(page, 1);
    const payload = state.requests.find(request => request.action === 'save').payload;
    assert.equal(payload.name, 'Sudoku · new.example.test');
    assert.equal(payload.managed, true);
    assert.equal(payload.server_port, null, 'the panel uses the connection port');
});

function portFixture() {
    state.nodes = [
        nativeNode({ id: 1, type: 'vless', name: 'Open TCP', host: 'tcp.example.test', port: 443, server_port: 2053 }),
        nativeNode({ id: 2, type: 'trojan', name: 'Blocked TCP', host: 'blocked.example.test', port: 443, server_port: 2083 }),
        nativeNode({ id: 3, type: 'shadowsocks', name: 'Mixed TCP UDP', host: 'mixed.example.test', port: 8388, server_port: 8388 }),
        nativeNode({ id: 4, type: 'hysteria', name: 'Open UDP', host: 'udp.example.test', port: 2443, server_port: 2443 }),
        nativeNode({ id: 5, type: 'mieru', name: 'Mieru range', host: 'mieru.example.test', port: null, server_port: null, port_range: '2000-2010', transport: 'UDP', managed: true }),
        nativeNode({ id: 6, type: 'vmess', name: 'Remote unmeasured', host: 'elsewhere.example.test', port: 443, server_port: 8443 }),
        nativeNode({ id: 9, type: 'vless', name: 'Child listener', host: 'relay.example.test', port: 8443, server_port: 8443, parent_id: 1 })
    ];
    const entry = (ref, port, proto, allowed) => ({ nodes: [ref], port, proto, allowed });
    state.portStatus = { ok: true, updated_at: new Date().toISOString(), ports: [
        entry('vless#1', '2053', 'tcp', true), entry('trojan#2', '2083', 'tcp', false),
        entry('shadowsocks#3', '8388', 'tcp', true), entry('shadowsocks#3', '8388', 'udp', false),
        entry('hysteria#4', '2443', 'udp', true), entry('mieru#5', '2000-2010', 'udp', true)
    ] };
}
function portSelector(ref) { return '[data-node-port-ref=' + JSON.stringify(ref) + ']'; }
async function portBadge(page, ref) {
    const selector = JSON.stringify(portSelector(ref));
    return page.evaluate(`(()=>{const badge=document.querySelector(${selector}),dot=badge&&badge.querySelector('[data-node-port-dot]');if(!badge)return null;return {state:badge.getAttribute('data-node-port-state'),label:badge.getAttribute('aria-label'),text:badge.textContent,title:badge.title,dot:dot?getComputedStyle(dot).backgroundColor:null,role:badge.getAttribute('role')};})()`);
}
async function portScreenshot(page, filename) {
    if (!process.env.IRBOARD_PORT_UI_SCREENSHOT_DIR) return;
    const directory = path.resolve(process.env.IRBOARD_PORT_UI_SCREENSHOT_DIR);
    fs.mkdirSync(directory, { recursive: true });
    await page.screenshot(path.join(directory, filename));
}

test('port status column is adjacent to Address in both Umi bundles with real green red and neutral badges', async () => {
    for (const [lang, bundle] of [['en', 'umi.js'], ['fa', 'umi-fa.js']]) {
        portFixture(); state.portRequests = [];
        const page = await openPage(lang, bundle);
        await page.wait(`document.querySelector(${JSON.stringify(portSelector('vless#1'))}).getAttribute('data-node-port-state')==='open'`);
        const headers = await page.evaluate('Array.from(document.querySelectorAll("#main-container .ant-table-thead th")).map(cell=>cell.textContent.trim())');
        const address = headers.indexOf('آدرس');
        assert.ok(address >= 0, JSON.stringify(headers));
        assert.equal(headers[address + 1], lang === 'fa' ? 'وضعیت پورت' : 'Port status');
        for (const [ref, expected] of [['vless#1', 'open'], ['trojan#2', 'closed'], ['shadowsocks#3', 'closed'],
            ['hysteria#4', 'open'], ['mieru#5', 'open'], ['vmess#6', 'unknown'], ['vless#9', 'open']]) {
            const badge = await portBadge(page, ref);
            assert.equal(badge.state, expected, ref + ': ' + JSON.stringify(badge));
            assert.equal(badge.role, 'status');
            assert.equal(badge.dot, expected === 'open' ? 'rgb(82, 196, 26)' : expected === 'closed' ? 'rgb(245, 34, 45)' : 'rgb(140, 140, 140)');
            if (lang === 'fa') assert.equal(badge.label, 'وضعیت پورت: ' + ({ open: 'باز', closed: 'بسته', unknown: 'نامشخص' })[expected]);
        }
        assert.match((await portBadge(page, 'vless#9')).title, /2053/);
        assert.match((await portBadge(page, 'mieru#5')).title, /2000-2010/);
        assert.match((await portBadge(page, 'hysteria#4')).title, /UDP/);
        assert.equal(state.portRequests.length, 1, 'all visible badges share one read');
        assert.deepEqual(state.portRequests[0], { auth: 'fixture-admin-token', method: 'GET' });
        assert.equal(await page.evaluate('Array.from(document.scripts).some(script=>/admin_node_ports|node-port-status/.test(script.src))'), false,
            'port status executes inside the Umi bundle');
        await portScreenshot(page, 'port-status-' + lang + '-desktop.png');
        await page.close();
    }
});

test('port status stays neutral for stale failed and unavailable reports in both Umi bundles', async () => {
    for (const bundle of ['umi.js', 'umi-fa.js']) {
        for (const failure of ['stale', 'failed', 'unavailable']) {
            portFixture(); state.portRequests = [];
            if (failure === 'stale') state.portStatus.updated_at = new Date(Date.now() - 181000).toISOString();
            if (failure === 'failed') state.portStatus.ok = false;
            state.portFailure = failure === 'unavailable';
            const page = await openPage('fa', bundle);
            await page.wait(`document.querySelectorAll('[data-node-port-ref]').length===7`);
            await page.wait('Array.from(document.querySelectorAll("[data-node-port-ref]")).every(badge=>badge.getAttribute("data-node-port-state")==="unknown")');
            assert.equal(state.portRequests.length, 1);
            assert.equal((await portBadge(page, 'vless#1')).label, 'وضعیت پورت: نامشخص');
            await page.close();
        }
        state.portFailure = false;
    }
});

test('port status is beside each address on a Persian mobile node list with accessible colored labels', async () => {
    portFixture();
    const page = await openPage('fa', 'umi-fa.js', 'fixture-admin-token', { width: 390, height: 844,
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36' });
    await page.wait('document.querySelectorAll("#main-container .v2board_node_mobile").length===7');
    await page.wait(`document.querySelector(${JSON.stringify(portSelector('vless#1'))}).getAttribute('data-node-port-state')==='open'`);
    const open = await portBadge(page, 'vless#1'), closed = await portBadge(page, 'trojan#2');
    assert.equal(open.text, 'وضعیت پورت: باز');
    assert.equal(closed.text, 'وضعیت پورت: بسته');
    assert.equal(open.dot, 'rgb(82, 196, 26)'); assert.equal(closed.dot, 'rgb(245, 34, 45)');
    const geometry = await page.evaluate(`(()=>{const badge=document.querySelector(${JSON.stringify(portSelector('vless#1'))}),description=badge.closest('.ant-list-item-meta-description'),box=badge.getBoundingClientRect();return {address:description.textContent,badgeParent:badge.parentElement.textContent,left:box.left,right:box.right,width:innerWidth};})()`);
    assert.match(geometry.address, /tcp\.example\.test:443/);
    assert.match(geometry.badgeParent, /tcp\.example\.test:443/);
    assert.ok(geometry.left >= -2 && geometry.right <= geometry.width + 2, JSON.stringify(geometry));
    assert.equal(state.portRequests.length, 1);
    await portScreenshot(page, 'port-status-fa-mobile.png');
});

function endpointPortFixture() {
    portFixture();
    state.nodes.push(nativeNode({ id: 10, type: 'mdns', name: 'DNS tunnel UDP', host: 'dns-tunnel.example.test', port: 2096, server_port: 53 }));
    state.portStatus.ports = []; // The production case: every node is remote.
    const result = (node, port, transport, status, reason) => ({ node: node.type + '#' + node.id,
        host: node.host, port, transport, state: status, reason, updated_at: node.updated_at || 0 });
    state.portStatus.reachability = { ok: true, updated_at: new Date().toISOString(), errors: [], results: [
        result(state.nodes[0], '443', 'tcp', 'open', 'connected'),
        result(state.nodes[1], '443', 'tcp', 'closed', 'refused'),
        result(state.nodes[2], '8388', 'tcp', 'open', 'connected'),
        result(state.nodes[3], '2443', 'udp', 'unknown', 'udp_unverified'),
        result(state.nodes[4], '2000-2010', 'udp', 'unknown', 'udp_unverified'),
        result(state.nodes[6], '8443', 'tcp', 'unreachable', 'timeout'),
        // MDNS is checked on its DNS listener (server_port 53), not its client
        // port 2096. A malformed TCP success cannot prove a UDP DNS tunnel is reachable.
        result(state.nodes[7], '53', 'tcp', 'open', 'connected')
    ] };
}
async function endpointReportRendered(page) {
    await page.wait('performance.getEntriesByType("resource").some(entry=>entry.name.endsWith("/system/getNodePorts")&&entry.responseEnd>0)');
    await page.evaluate('new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))');
}

test('remote endpoint port status uses client TCP results even when the local firewall list is empty in both Umi bundles', async () => {
    for (const bundle of ['umi.js', 'umi-fa.js']) {
        for (const lang of ['en', 'fa']) {
            endpointPortFixture(); state.portRequests = [];
            const page = await openPage(lang, bundle);
            await page.wait(`document.querySelector(${JSON.stringify(portSelector('vless#1'))}).getAttribute('data-node-port-state')==='open'`);
            for (const [ref, expected] of [['vless#1', 'open'], ['trojan#2', 'closed'], ['shadowsocks#3', 'open'],
                ['hysteria#4', 'unknown'], ['mieru#5', 'unknown'], ['vmess#6', 'unknown'], ['vless#9', 'unreachable'], ['mdns#10', 'unknown']]) {
                const badge = await portBadge(page, ref);
                assert.equal(badge.state, expected, bundle + '/' + lang + '/' + ref + ': ' + JSON.stringify(badge));
                if (expected === 'open') assert.equal(badge.dot, 'rgb(82, 196, 26)');
                if (expected === 'closed' || expected === 'unreachable') assert.equal(badge.dot, 'rgb(245, 34, 45)');
                const udpOnly = ['hysteria#4', 'mieru#5', 'mdns#10'].includes(ref);
                if (lang === 'fa') assert.equal(badge.label, 'وضعیت پورت: ' + (udpOnly ? 'UDP بررسی نشده' : ({ open: 'باز (TCP)', closed: 'بسته (TCP)', unknown: 'نامشخص', unreachable: 'در دسترس نیست' })[expected]));
                if (lang === 'en') assert.equal(badge.label, 'Port status: ' + (udpOnly ? 'UDP unverified' : ({ open: 'Open (TCP)', closed: 'Closed (TCP)', unknown: 'Unknown', unreachable: 'Unreachable' })[expected]));
            }
            const tcp = await portBadge(page, 'vless#1'), child = await portBadge(page, 'vless#9');
            assert.match(tcp.title, /TCP/);
            assert.match(tcp.title, /tcp\.example\.test:443/);
            assert.doesNotMatch(tcp.title, /2053/, 'service port is not the remote client endpoint');
            assert.match(child.title, /relay\.example\.test:8443/, 'the relay is measured independently from its parent');
            assert.equal(state.portRequests.length, 1, 'one shared cached read supplies all endpoint results');
            assert.deepEqual(state.portRequests[0], { auth: 'fixture-admin-token', method: 'GET' });
            assert.equal(await page.evaluate('Array.from(document.scripts).some(script=>/admin_node_ports|node-port-status/.test(script.src))'), false,
                'endpoint status executes within the existing full Umi bundle');
            await portScreenshot(page, 'reachability-' + lang + '-' + bundle.replace('.js', '') + '-desktop.png');
            await page.close();
        }
    }
});

test('remote endpoint port status never reuses an old host port edit or parent success in both Umi bundles', async () => {
    for (const bundle of ['umi.js', 'umi-fa.js']) {
        for (const invalid of ['host', 'port', 'edited', 'missing-child', 'stale', 'failed']) {
            endpointPortFixture(); state.portRequests = [];
            let ref = 'vless#1';
            // A successful local parent firewall result must not mask an absent
            // or invalid endpoint measurement once reachability is supplied.
            state.portStatus.ports = [{ nodes: ['vless#1'], port: '2053', proto: 'tcp', allowed: true }];
            if (invalid === 'host') state.nodes[0].host = 'changed.example.test';
            if (invalid === 'port') state.nodes[0].port = 1443;
            if (invalid === 'edited') state.nodes[0].updated_at = Math.floor(Date.now() / 1000);
            if (invalid === 'missing-child') {
                ref = 'vless#9';
                state.portStatus.reachability.results = state.portStatus.reachability.results.filter(result => result.node !== ref);
            }
            if (invalid === 'stale') state.portStatus.reachability.updated_at = new Date(Date.now() - 181000).toISOString();
            if (invalid === 'failed') state.portStatus.reachability.ok = false;
            const page = await openPage('fa', bundle);
            await page.wait(`document.querySelectorAll('[data-node-port-ref]').length===8`);
            await endpointReportRendered(page);
            assert.equal((await portBadge(page, ref)).state, 'unknown', bundle + '/' + invalid);
            assert.equal((await portBadge(page, ref)).label, 'وضعیت پورت: نامشخص');
            assert.equal(state.portRequests.length, 1);
            await page.close();
        }
    }
});

test('remote endpoint port status remains available if the independent local firewall report failed', async () => {
    endpointPortFixture(); state.portStatus.ok = false;
    const page = await openPage('fa', 'umi-fa.js');
    await page.wait(`document.querySelector(${JSON.stringify(portSelector('vless#1'))}).getAttribute('data-node-port-state')==='open'`);
    assert.equal((await portBadge(page, 'vless#1')).label, 'وضعیت پورت: باز (TCP)');
    assert.equal((await portBadge(page, 'trojan#2')).label, 'وضعیت پورت: بسته (TCP)');
});

test('remote endpoint port status displays actual client and relay outcomes on the Persian mobile list', async () => {
    endpointPortFixture();
    const page = await openPage('fa', 'umi-fa.js', 'fixture-admin-token', { width: 390, height: 844,
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36' });
    await page.wait('document.querySelectorAll("#main-container .v2board_node_mobile").length===8');
    await page.wait(`document.querySelector(${JSON.stringify(portSelector('vless#1'))}).getAttribute('data-node-port-state')==='open'`);
    assert.equal((await portBadge(page, 'vless#1')).text, 'وضعیت پورت: باز (TCP)');
    assert.equal((await portBadge(page, 'trojan#2')).text, 'وضعیت پورت: بسته (TCP)');
    assert.equal((await portBadge(page, 'vless#9')).text, 'وضعیت پورت: در دسترس نیست');
    assert.equal((await portBadge(page, 'hysteria#4')).state, 'unknown', 'a TCP probe does not claim UDP connectivity');
    assert.equal((await portBadge(page, 'hysteria#4')).label, 'وضعیت پورت: UDP بررسی نشده');
    const mdns = await portBadge(page, 'mdns#10');
    assert.equal(mdns.state, 'unknown', 'MDNS is a UDP DNS tunnel, not a TCP listener');
    assert.equal(mdns.text, 'وضعیت پورت: UDP بررسی نشده');
    assert.equal(mdns.dot, 'rgb(140, 140, 140)');
    const geometry = await page.evaluate(`(()=>{const badge=document.querySelector(${JSON.stringify(portSelector('vless#1'))}),box=badge.getBoundingClientRect();return {left:box.left,right:box.right,width:innerWidth};})()`);
    assert.ok(geometry.left >= -2 && geometry.right <= geometry.width + 2, JSON.stringify(geometry));
    assert.equal(state.portRequests.length, 1);
    await portScreenshot(page, 'reachability-fa-mobile.png');
    await page.evaluate(`document.querySelector(${JSON.stringify(portSelector('mdns#10'))}).scrollIntoView({block:'center'})`);
    await portScreenshot(page, 'reachability-fa-mobile-mdns.png');
});

test('the subscription settings tab offers the serve-node-IPs switch and saves it in both Umi bundles', async () => {
    for (const [lang, bundle] of [['en', 'umi.js'], ['fa', 'umi-fa.js']]) {
        state = freshState();
        const page = await openPage(lang, bundle, 'fixture-admin-token', { width: 1440, height: 1100 }, '/config/system');
        // The subscription tab is the third one in every locale; its label is the bundle's own.
        await page.evaluate(`document.querySelectorAll('#main-container .ant-tabs-tab')[2].click()`);
        const row = `Array.from(document.querySelectorAll('.ant-tabs-tabpane-active .row')).find(row => row.textContent.includes('ارسال IP نودها در اشتراک'))`;
        await page.wait(row);
        assert.equal(await page.evaluate(`${row}.querySelectorAll('.ant-switch').length`), 1, bundle);
        assert.ok(await page.evaluate(`${row}.textContent.includes('keep-domain')`), bundle);
        assert.equal(await page.evaluate(`${row}.querySelector('.ant-switch').getAttribute('aria-checked')`), 'false', bundle);
        await page.evaluate(`${row}.querySelector('.ant-switch').click()`);
        const deadline = Date.now() + 10000;
        while (!state.configSaves.length && Date.now() < deadline) await delay(30);
        assert.equal(state.configSaves.length, 1, bundle + ': one save');
        const { saved, auth } = state.configSaves[0];
        assert.equal(auth, 'fixture-admin-token');
        assert.equal(saved.subscribe_serve_ips, '1', bundle);
        // The rest of the tab goes out unchanged with it.
        assert.equal(saved.show_subscribe_expire, '5', bundle);
        assert.equal(saved.plan_change_enable, '1', bundle);
        // After the save the page reads the settings back and shows the switch on.
        await page.wait(`${row} && ${row}.querySelector('.ant-switch').getAttribute('aria-checked') === 'true'`);
        await page.close();
    }
});
