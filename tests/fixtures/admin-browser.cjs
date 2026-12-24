'use strict';

/**
 * The web admin as it is shipped, in a real Chromium, with a panel that only
 * exists in the test: no npm package is needed. CHROME_BIN selects the browser.
 *
 *   const admin = await start(async ({ path, method, body, url }) => ({ status: 200, data: … }));
 *   const page = await admin.open('/music');
 *   await page.click('text=ذخیره'); await page.wait('…'); await admin.stop();
 */
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const http = require('node:http');
const { spawn } = require('node:child_process');

const root = path.resolve(__dirname, '..', '..');
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

const BROWSERS = [process.env.CHROME_BIN, process.env.CHROME_PATH, '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe'];

const TYPES = { '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8' };

const html = `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/assets/admin/components.chunk.css"><link rel="stylesheet" href="/assets/admin/umi.css"></head><body><div id="root"></div>
<script>localStorage.setItem('authorization','test-admin');localStorage.setItem('umi_locale','fa-IR');window.routerBase='/';
window.settings={secure_path:'fixture-admin',title:'Test',theme:{sidebar:'light',header:'light',color:'blue'},version:'test',background_url:'',logo:''};</script>
<script src="/assets/admin/vendors.async.js"></script><script src="/assets/admin/components.async.js"></script><script src="/assets/admin/umi-fa.js"></script></body></html>`;

/** Finds an element by a selector, or by its text ("text=…", the innermost that has exactly it), within an optional outer selector ("outer >> inner"). */
const FIND = `window.__find=function(what){return what.split(' >> ').reduce(function(from,part){if(!from)return null;
if(part.slice(0,5)!=='text=')return from.querySelector(part);var text=part.slice(5);
return Array.prototype.filter.call(from.querySelectorAll('*'),function(n){return n.textContent.trim()===text&&!Array.prototype.some.call(n.children,function(c){return c.textContent.trim()===text})})[0]||null},document)};`;

async function start(answer) {
    const executable = BROWSERS.filter(Boolean).find(file => fs.existsSync(file));
    if (!executable) throw new Error('An installed Chromium browser is required; set CHROME_BIN');
    const requests = [];
    const server = http.createServer(async (req, res) => {
        const url = new URL(req.url, 'http://localhost');
        if (url.pathname.startsWith('/assets/admin/')) {
            const file = path.join(root, 'public', path.normalize(url.pathname));
            if (!fs.existsSync(file) || !fs.statSync(file).isFile()) { res.statusCode = 404; res.end(); return; }
            res.setHeader('Content-Type', TYPES[path.extname(file)] || 'application/octet-stream');
            res.end(fs.readFileSync(file)); return;
        }
        if (url.pathname.startsWith('/api/')) {
            let text = ''; for await (const part of req) text += part;
            const request = { path: url.pathname.replace('/api/v1/fixture-admin/', ''), method: req.method, url, body: text ? JSON.parse(text) : null, authorization: req.headers.authorization };
            requests.push(request);
            const user = { email: 'fixture-admin@example.invalid', is_admin: 1, avatar_url: '', balance: 0, commission_balance: 0 };
            const given = /\/user\/(info|checkLogin)$/.test(url.pathname) ? { data: user } : await answer(request) || { data: [] };
            res.statusCode = given.status || 200;
            res.setHeader('Content-Type', 'application/json');
            res.end(JSON.stringify(given.message ? { message: given.message } : { data: given.data })); return;
        }
        if (url.pathname !== '/') { res.statusCode = 404; res.end(); return; }
        res.setHeader('Content-Type', 'text/html; charset=utf-8'); res.end(html);
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;

    const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'irboard-admin-browser-'));
    const chrome = spawn(executable, ['--headless=new', '--remote-debugging-port=0', '--no-first-run', '--no-default-browser-check', '--no-proxy-server', '--disable-background-networking',
        '--disable-component-update', '--disable-extensions', '--disable-sync', '--no-sandbox', '--user-data-dir=' + profile, 'about:blank'], { stdio: ['ignore', 'ignore', 'pipe'] });
    let said = '';
    chrome.stderr.on('data', part => { said = (said + part).slice(-4000); });
    const portFile = path.join(profile, 'DevToolsActivePort');
    for (let i = 0; i < 600 && !(fs.existsSync(portFile) && fs.readFileSync(portFile, 'utf8').includes('\n')); i++) {
        if (chrome.exitCode !== null) throw new Error('Chromium ended: ' + said);
        await delay(50);
    }
    const [port, address] = fs.readFileSync(portFile, 'utf8').trim().split('\n');
    const socket = new WebSocket(`ws://127.0.0.1:${port}${address}`), waiting = new Map(); let last = 0;
    await new Promise((resolve, reject) => { socket.addEventListener('open', resolve); socket.addEventListener('error', reject); });
    socket.addEventListener('message', event => {
        const message = JSON.parse(event.data), one = waiting.get(message.id);
        if (!one) return;
        waiting.delete(message.id);
        if (message.error) one[1](new Error(JSON.stringify(message.error))); else one[0](message.result);
    });
    const call = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
        waiting.set(++last, [resolve, reject]);
        socket.send(JSON.stringify({ id: last, method, params, ...(sessionId ? { sessionId } : {}) }));
    });

    return {
        requests, origin,
        /** What was sent to [path], oldest first. */
        sent: name => requests.filter(one => one.path === name && one.method === 'POST').map(one => one.body),
        async open(route, viewport = { width: 1360, height: 900 }) {
            const { targetId } = await call('Target.createTarget', { url: 'about:blank' });
            const { sessionId } = await call('Target.attachToTarget', { targetId, flatten: true });
            await call('Page.enable', {}, sessionId);
            await call('Page.addScriptToEvaluateOnNewDocument', { source: FIND }, sessionId);
            await call('Emulation.setDeviceMetricsOverride', { ...viewport, deviceScaleFactor: 1, mobile: viewport.width < 768 }, sessionId);
            const page = {
                async evaluate(expression) {
                    const result = await call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }, sessionId);
                    if (result.exceptionDetails) throw new Error(result.exceptionDetails.text + ': ' + (result.exceptionDetails.exception || {}).description);
                    return result.result.value;
                },
                async wait(expression) {
                    for (const end = Date.now() + 10000; Date.now() < end; await delay(30)) if (await page.evaluate(`Boolean(${expression})`).catch(() => false)) return;
                    throw new Error('did not happen: ' + expression + '\n' + (await page.evaluate('document.body.innerText')).slice(0, 1500));
                },
                find: what => page.wait(`window.__find&&__find(${JSON.stringify(what)})`),
                // Found and used in one go: a page may be drawn again in between.
                use: (what, script) => page.wait(`window.__find&&(function(n){if(!n)return false;${script};return true})(__find(${JSON.stringify(what)}))`),
                click: what => page.use(what, 'n.click()'),
                type: (what, value) => page.use(what, `Object.getOwnPropertyDescriptor(Object.getPrototypeOf(n),'value').set.call(n,${JSON.stringify(value)});n.dispatchEvent(new Event('input',{bubbles:true}));n.dispatchEvent(new Event('change',{bubbles:true}))`),
                press: (what, key) => page.use(what, `n.dispatchEvent(new KeyboardEvent('keydown',{key:${JSON.stringify(key)},bubbles:true,cancelable:true}))`),
                async text(what) { await page.find(what); return page.evaluate(`__find(${JSON.stringify(what)}).innerText`); },
                close: () => call('Target.closeTarget', { targetId }),
            };
            await call('Page.navigate', { url: `${origin}/?${++last}#${route}` }, sessionId);
            return page;
        },
        async stop() {
            const ended = new Promise(resolve => chrome.once('exit', resolve));
            chrome.kill();
            await ended;
            server.closeAllConnections(); server.close();
            // Its helpers write there for a moment longer.
            for (let i = 0; i < 30; i++) try { fs.rmSync(profile, { recursive: true, force: true }); break; } catch (_) { await delay(100); }
        },
    };
}

module.exports = { start, delay };
