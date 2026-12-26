'use strict';

// The music page of the web admin and the agents' panels in a real Chromium,
// against a panel that only exists here. Run: node --test tests/AdminMusicBrowserTest.cjs
const { test, before, after, beforeEach } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const { start, delay } = require('./fixtures/admin-browser.cjs');

const EVIL = '<img src=x onerror="window.pwned=1"><b>x</b>';
let admin, panel;

const track = (id, more) => ({ id, title: 'آهنگ ' + id, artist: 'خواننده', album: null, file: `f${id}.mp3`, size: 4000000, duration: 200000, bitrate: 128, cover: null, color: null,
    lyrics: null, show: true, plays: id, downloads: 0, added: 1700000000, sections: [], ...more });

/** A panel with two sections, three songs, one source of songs and something waiting. */
function fresh() {
    const now = Math.floor(Date.now() / 1000);
    return {
        settings: { enabled: true, daily_limit: 10, active_only: false, hosts: [] },
        sections: [{ id: 1, name: 'پاپ', icon: 'mic', image: null, color: null, show: true, tracks: [3, 1] }, { id: 2, name: 'شاد', icon: 'party', image: null, color: null, show: true, tracks: [] }],
        tracks: [track(3, { sections: [1] }), track(2), track(1, { sections: [1], title: EVIL, artist: EVIL })],
        source: { id: 5, name: EVIL, address: 'https://songs.example/new', wanted: null, enabled: true, auto: false, every: 360, per_day: 10, options: { sections: [], quality: 128, old: false, search: true },
            last: { at: now, new: 1, trouble: EVIL }, next_at: now + 9000, counts: { waiting: 2 } },
        waiting: [{ id: 71, source_id: 5, state: 'waiting', name: 'a', note: EVIL, url: 'javascript:window.pwned=2', at: now, track: track(71, { show: false }) },
            { id: 72, source_id: 5, state: 'waiting', name: 'b', note: null, url: 'https://songs.example/72', at: now, track: track(72, { show: false }) }],
        app: { id: 81, source_id: 6, state: 'waiting', name: 'برنامه', note: null, url: 'https://apps.example/81', at: now, platform: 'android', about: 'کوتاه', picture: null, replaces: '1.0', app_id: null,
            app: { package: 'com.example.app', version: '1.1', size: 9000000, hash: 'ab'.repeat(32), signer: 'cd'.repeat(32), needs: 24, runs: ['arm64-v8a'], address: 'https://panel.example/app.apk', builds: 1 } },
        leftItems: [],
        storeApps: [{ id: 'tg-android', name: 'تلگرام', version: '11.4.0', size: '45 MB', downloadUrl: 'https://cdn.example/tg-11.4.0.apk', external: true, description: 'پیام‌رسان' }],
        offset: 0, fail: 0, known: null, refuse: null,
    };
}
async function answer({ path, method, body, url }) {
    const p = panel;
    if (p.refuse && path === p.refuse) return { status: 422, message: 'پنل این را نپذیرفت' };
    switch (path) {
        case 'music/fetch': await p.hold; return { data: { settings: p.settings, icons: ['music', 'mic', 'party', 'night'], sections: p.sections, tracks: p.tracks, storage: { used: 5000000, room: 900000000, max_file: 1000, piece: 4 } } };
        case 'music/stats': return { data: { days: Array.from({ length: +url.searchParams.get('days') }, (_, i) => ({ day: 20260900 + 1 + i % 30, plays: i, downloads: 0 })), plays: 21, downloads: 0, downloaders: 0, tracks: [{ id: 1, plays: 21, downloads: 0 }, { id: 99, plays: 1, downloads: 0 }] } };
        case 'music/upload/begin': return { data: p.known ? { track: p.known } : { id: body.hash, offset: p.offset } };
        case 'music/upload/piece': if (p.fail-- > 0) return { status: 503, message: 'busy' }; return { data: { offset: body.offset + Buffer.from(body.data, 'base64').length } };
        case 'music/upload/finish': { const one = track(50, { title: 'تازه', sections: body.sections, show: body.show }); p.tracks.unshift(one); return { data: one }; }
        case 'music/track/probe': return { data: { url: 'https://cdn.example/stream-128.mp3', title: 'شب بارانی', artist: EVIL, album: 'آلبوم', format: 'mp3', bitrate: 128, duration: 195000, size: 3200000, https_ok: true } };
        case 'music/track/stream': {
            const one = track(60, { title: body.title || 'پخش آنلاین', artist: body.artist || 'خواننده', sections: body.sections || [], show: body.show !== false, stream_url: body.url, external: true });
            p.tracks.unshift(one);
            return { data: one };
        }
        case 'music/track/save': { const one = p.tracks.concat(p.waiting.map(w => w.track)).find(t => t.id === body.id); Object.assign(one, { title: body.title ?? one.title, show: body.show ?? one.show, sections: body.sections ?? one.sections }); return { data: one }; }
        case 'music/track/change': case 'music/track/drop': await delay(150); return { data: body.ids.length };
        case 'music/section/save': return { data: 9 };
        case 'agent/fetch': { const app = url.searchParams.get('kind') === 'app', waiting = app ? [p.app].filter(Boolean) : p.waiting;
            const counts = { waiting: waiting.length, missing: 1 };
            if (p.leftItems.length) counts.old = p.leftItems.length;
            return { data: { settings: { notify: true }, sources: app ? [] : [p.source], counts, waiting, last_run: Math.floor(Date.now() / 1000) } }; }
        case 'agent/items': {
            const st = url.searchParams.get('state');
            if (st === 'left') {
                const q = (url.searchParams.get('q') || '').trim();
                const items = q ? p.leftItems.filter(it => (it.name + ' ' + (it.note || '')).includes(q)) : p.leftItems;
                return { data: { total: items.length, items } };
            }
            return { data: { total: st === 'waiting' ? p.waiting.length : 1, items: [{ id: 90, source_id: 5, state: 'missing', name: EVIL, note: null, url: null, at: 1700000000, track: null }] } };
        }
        case 'agent/item/accept': case 'agent/item/refuse': p.waiting = p.waiting.filter(w => !body.ids.includes(w.id)); if (p.app && body.ids.includes(p.app.id)) p.app = null; return { data: body.ids.length };
        case 'agent/item/again': return { data: (body.ids || []).length };
        case 'agent/source/test': return { data: { title: 'x', found: 2, how: 'page', names: [EVIL, 'دو'] } };
        case 'appstore/list': return { data: { banners: [], categories: [{ id: 'android', title: 'اندروید', icon: '🤖', apps: p.storeApps }] } };
        case 'appstore/probe-url': return { data: { name: 'واتساپ', platform: 'android', version: '2.26.4', size: '62 MB', downloadUrl: 'https://cdn.example/wa-2.26.4.apk', description: 'پیام‌رسان سریع', external: true, https_ok: true } };
        case 'appstore/save-app': return { data: true, app: body };
        default: return { data: method === 'POST' ? true : [] };
    }
}

before(async () => { admin = await start(answer); });
beforeEach(() => { panel = fresh(); admin.requests.length = 0; });
after(async () => { if (admin) await admin.stop(); });

const give = (page, files) => page.evaluate(`(function(){var t=new DataTransfer();${JSON.stringify(files)}.forEach(function(f){t.items.add(new File([f[1]],f[0]))});
    var i=__find('.imu-drop input[type=file]');i.files=t.files;i.dispatchEvent(new Event('change'))})()`);

test('names from songs, sites and agents are shown as they are and never become markup', async () => {
    const page = await admin.open('/music');
    await page.wait(`document.querySelectorAll('#irboard-music .imu-row').length===3`);
    assert.ok((await page.text('.imu-list')).includes(EVIL), 'the name is there, as text');
    await page.click('[data-tab=stats]'); await page.find('.imu-tiles'); await page.find('text=حذف‌شده');
    await page.click('[data-tab=agent]'); await page.find('.imu-wait .imu-row');
    await page.wait(`document.querySelector('.imu-list.quiet .imu-row')`);
    await page.click('text=+ منبع تازه'); await page.click('.imu-box >> text=آزمایش'); await page.find('text=✓ ۲ آهنگ پیدا شد');
    await delay(150);
    assert.equal(await page.evaluate('window.pwned'), undefined);
    assert.equal(await page.evaluate(`document.querySelectorAll('#irboard-music img,.imu-box img').length`), 0);
    assert.equal(await page.evaluate(`Array.from(document.querySelectorAll('#irboard-music a')).map(function(a){return a.getAttribute('href')}).join()`), 'https://songs.example/72', 'only web addresses become links');
    assert.equal(admin.requests.find(one => one.path === 'music/fetch').authorization, 'test-admin');
    await page.close();
});

test('songs are sent in pieces, through a line that fails, into the chosen section', async () => {
    const page = await admin.open('/music');
    await page.click('.imu-chips >> text=🎉 شاد');
    panel.fail = 1;
    await give(page, [['a.mp3', '0123456789'], ['notes.txt', 'no song'], ['large.mp3', 'x'.repeat(1001)]]);
    await page.wait(`document.querySelectorAll('.imu-upload.done').length===1`);
    assert.equal(await page.evaluate(`document.querySelectorAll('.imu-upload').length`), 2, 'the text file was left out');
    assert.match(await page.text('.imu-upload.failed'), /بزرگ‌تر از/);
    const hash = crypto.createHash('sha256').update('0123456789').digest('hex');
    assert.deepEqual(admin.sent('music/upload/begin'), [{ hash, size: 10, name: 'a.mp3' }]);
    const pieces = admin.sent('music/upload/piece');
    assert.deepEqual(pieces.map(one => one.offset), [0, 0, 4, 8], 'the piece that failed was sent again');
    assert.equal(pieces.slice(1).map(one => Buffer.from(one.data, 'base64').toString()).join(''), '0123456789');
    assert.deepEqual(admin.sent('music/upload/finish'), [{ id: hash, sections: [2], show: true }]);
    await page.wait(`document.querySelectorAll('#irboard-music .imu-list .imu-row').length===4`);

    // The half the panel already has is not sent again; a song it has gets only what was chosen.
    admin.requests.length = 0; panel.offset = 8;
    await give(page, [['b.mp3', 'abcdefghij']]);
    await page.wait(`document.querySelectorAll('.imu-upload.done').length===2`);
    assert.deepEqual(admin.sent('music/upload/piece').map(one => [one.offset, Buffer.from(one.data, 'base64').toString()]), [[8, 'ij']]);
    panel.known = track(2, { show: false });
    await give(page, [['c.mp3', 'klmnopqrst']]);
    await page.wait(`document.querySelectorAll('.imu-upload.known').length===1`);
    assert.deepEqual(admin.sent('music/track/change'), [{ ids: [2], add_section: 2 }, { ids: [2], show: true }]);
    await page.close();
});

test('songs are found, changed together, and nothing is sent twice', async () => {
    const page = await admin.open('/music');
    await page.type('.imu-line.tools input', 'آهنگ ۲'); await page.wait(`!document.querySelector('#irboard-music .imu-list .imu-row')`);
    await page.type('.imu-line.tools input', 'آهنگ 2'); await page.wait(`document.querySelectorAll('#irboard-music .imu-list .imu-row').length===1`);
    await page.type('.imu-line.tools input', '');
    await page.click('.imu-count input'); await page.find('text=۳ آهنگ انتخاب شده');
    await page.evaluate(`(function(b){b.click();b.click()})(__find('.imu-bulk >> text=پنهان'))`);
    await page.find('#imu-say');
    assert.deepEqual(admin.sent('music/track/change'), [{ ids: [1, 2, 3], show: false }]);
    await page.click('.imu-bulk >> text=حذف'); await page.click('.imu-box >> text=انصراف');
    assert.equal(admin.sent('music/track/drop').length, 0, 'deleting is asked first');
    await page.click('.imu-row[data-id="2"] >> text=ویرایش'); await page.type('.imu-box .imu-grid input', 'نام درست'); await page.click('.imu-box .imu-chip');
    await page.click('.imu-box >> text=ذخیره'); await page.wait(`!document.querySelector('.imu-box')`);
    const saved = admin.sent('music/track/save')[0];
    assert.deepEqual([saved.id, saved.title, saved.sections, 'cover' in saved, 'remove_cover' in saved], [2, 'نام درست', [1], false, false]);
    // What the panel says is told, and the window with what was typed stays.
    panel.refuse = 'music/track/save';
    await page.click('.imu-row[data-id="2"] >> text=ویرایش'); await page.click('.imu-box >> text=ذخیره'); await page.find('text=پنل این را نپذیرفت');
    assert.ok(await page.evaluate(`!!document.querySelector('.imu-box')`));
    await page.press('.imu-box', 'Escape'); await page.wait(`!document.querySelector('.imu-box')`);
    await page.close();
});

test('sections are made, sorted and filled', async () => {
    const page = await admin.open('/music');
    await page.click('[data-tab=sections]');
    await page.press('.imu-row[data-id="1"] .imu-grip', 'ArrowDown'); await page.find('text=ترتیب ذخیره شد');
    assert.deepEqual(admin.sent('music/section/sort'), [{ ids: [2, 1] }]);
    await page.click('text=+ بخش تازه'); await page.type('.imu-box input', 'شب'); await page.click('[data-icon=night]'); await page.click('.imu-box >> text=ذخیره'); await page.wait(`!document.querySelector('.imu-box')`);
    assert.deepEqual(admin.sent('music/section/save'), [{ name: 'شب', icon: 'night', show: true }]);
    await page.click('.imu-row[data-id="1"] >> text=آهنگ‌ها'); await page.click('.imu-box .imu-hits >> text=+ افزودن');
    await page.press('.imu-box .imu-list [data-id="2"] .imu-grip', 'ArrowDown'); await page.click('.imu-box >> text=ذخیره'); await page.wait(`!document.querySelector('.imu-box')`);
    assert.deepEqual(admin.sent('music/section/tracks'), [{ id: 1, ids: [3, 2, 1], was: [3, 1] }]);
    await page.click('[data-tab=settings]'); await page.type('.imu-form input[type=number]', '7'); await page.click('.imu-form >> text=ذخیره'); await page.find('text=ذخیره شد');
    assert.deepEqual(admin.sent('music/settings'), [{ enabled: true, daily_limit: '7', active_only: false, hosts: '' }]);
    await page.close();
});

test('an answer that takes its time leaves alone what the admin does meanwhile', async () => {
    const page = await admin.open('/music'), hold = () => { let go; panel.hold = new Promise(done => { go = done; }); return go; };
    const hide = async () => { await page.click('.imu-bulk >> text=پنهان'); await page.find('text=برای ۱ آهنگ انجام شد'); };
    let go = null;
    await page.click('.imu-row[data-id="2"] input');
    go = hold(); await hide();
    await page.evaluate(`__find('input[type=search]').focus()`); await page.type('input[type=search]', 'آهنگ');
    panel.tracks = [track(2), track(4)]; go(); await page.find('.imu-row[data-id="4"]');
    assert.deepEqual(await page.evaluate(`[document.activeElement.type,document.activeElement.value]`), ['search', 'آهنگ']);

    go = hold(); await hide();
    await page.click('[data-tab=settings]'); await page.type('.imu-form input[type=number]', '7');
    panel.settings = { ...panel.settings, enabled: false }; go(); await page.find('#imuState:not(.on)');
    panel.refuse = 'music/settings'; await page.click('.imu-form >> text=ذخیره'); await page.find('text=پنل این را نپذیرفت');
    await page.click('.imu-form >> text=ذخیره'); await delay(200);
    assert.equal(await page.evaluate(`__find('.imu-form input[type=number]').value`), '7');
    panel.refuse = null; panel.settings = { ...panel.settings, enabled: true, daily_limit: 7, hosts: ['https://a.example'] };
    await page.click('.imu-form >> text=ذخیره'); await page.find('#imuState.on');
    assert.deepEqual(await page.evaluate(`[__find('.imu-form input[type=number]').value,__find('.imu-form textarea').value]`), ['7', 'https://a.example'], 'saved: as the panel has it');
    await page.close();
});

test('what an agent found is published, refused or corrected, and sources are entered', async () => {
    const page = await admin.open('/music');
    await page.find('[data-tab=agent] sup');
    await page.click('[data-tab=agent]');
    await page.click('[data-item="72"] >> text=انتشار'); await page.wait(`!document.querySelector('[data-item="72"]')`);
    await page.click('[data-item="71"] >> text=رد'); await page.wait(`!document.querySelector('[data-item]')`);
    assert.deepEqual(admin.sent('agent/item/accept'), [{ ids: [72] }]);
    assert.deepEqual(admin.sent('agent/item/refuse'), [{ ids: [71] }]);
    await page.wait(`!document.querySelector('[data-tab=agent] sup')`);
    await page.click('text=+ منبع تازه'); await page.type('.imu-box input', 'https://songs.example'); await page.type('.imu-box textarea', 'سارا – باران');
    await page.click('.imu-box .imu-chips >> text=🎤 پاپ'); await page.click('.imu-box >> text=ذخیره'); await page.wait(`!document.querySelector('.imu-box')`);
    assert.deepEqual(admin.sent('agent/source/save'), [{ kind: 'music', address: 'https://songs.example', wanted: 'سارا – باران', name: '', every: 360, per_day: '10', auto: false, enabled: true, options: { sections: [1], quality: 128, old: false, search: true } }]);
    await page.click('[data-source="5"] >> text=اکنون نگاه کن'); await page.find('text=تا یک دقیقهٔ دیگر شروع می‌کند');
    assert.deepEqual(admin.sent('agent/source/run'), [{ id: 5 }]);
    await page.click('.imu-list.quiet >> text=دوباره'); await page.find('text=تا یک دقیقهٔ دیگر دوباره امتحان می‌شود');
    assert.deepEqual(admin.sent('agent/item/again'), [{ ids: [90] }]);
    await page.close();
});

test('the store page has the agent for apps, and pages follow each other', async () => {
    const page = await admin.open('/store', { width: 390, height: 844 });
    await page.click('[data-t=agent]'); await page.find('[data-item="81"]');
    const text = await page.text('[data-item="81"]');
    for (const one of ['برنامه', '1.1', 'اندروید ۷ به بالا', 'جای نسخهٔ 1.0 را می‌گیرد']) assert.ok(text.includes(one), one);
    assert.equal(await page.evaluate(`__find('text=جست‌وجو در VirusTotal').href`), 'https://www.virustotal.com/gui/file/' + 'ab'.repeat(32));
    await page.click('[data-item="81"] >> text=ویرایش و تأیید'); await page.type('.imu-box input', 'نام بهتر'); await page.click('.imu-box >> text=تأیید'); await page.wait(`!document.querySelector('[data-item="81"]')`);
    assert.deepEqual(admin.sent('agent/item/accept'), [{ ids: [81], name: 'نام بهتر', description: 'کوتاه' }]);
    assert.ok(await page.evaluate('document.documentElement.scrollWidth<=innerWidth'), 'nothing sticks out on a phone');
    // To the music page through the menu, away, and back.
    await page.click('#sidebar >> text=موزیک');
    await page.wait(`location.hash==='#/music'&&document.querySelectorAll('#irboard-music .imu-row').length===3`);
    // The header has the name of the page that is there, also on the page whose place this one takes.
    const heading = (name) => page.wait(`document.querySelector('.v2board-container-title').textContent===${JSON.stringify(name)}`);
    await heading('موزیک');
    await page.evaluate(`location.hash='#/coupon'`); await page.wait(`!document.getElementById('irboard-music')`);
    await heading('مدیریت کوپن‌ها');
    await page.evaluate(`location.hash='#/music'`); await page.wait(`document.querySelectorAll('#irboard-music .imu-row').length===3`);
    await heading('موزیک');
    await page.evaluate(`location.hash='#/order'`); await page.wait(`!document.getElementById('irboard-music')`);
    await heading('مدیریت سفارش‌ها');
    await page.close();
});

test('lightweight AI modal, score pills and advanced source filters work safely', async () => {
    panel.waiting[1].brain = { score: 88, action: 'publish', reasons: ['کیفیت صوتی عالی', EVIL] };
    panel.source.health = { quiet: 4, checks: 6 };
    const orig = panel;
    const page = await admin.open('/music');
    await page.click('[data-tab=agent]');
    await page.find('[data-item="72"] .imu-ai.hi');
    assert.ok((await page.text('[data-item="72"]')).includes('۸۸٪'));
    assert.ok((await page.text('[data-source="5"]')).includes('بازهٔ هوشمند'));
    assert.equal(await page.evaluate('window.pwned'), undefined, 'AI reason text never becomes markup');
    assert.equal(await page.evaluate(`document.querySelectorAll('#irboard-music img').length`), 0);

    // Open lightweight AI settings dialog and save new threshold.
    await page.click('text=🧠 هوش مصنوعی');
    await page.find('.imu-box .imu-brain-box');
    await page.type('.imu-box input[type=number]', '75');
    await page.click('.imu-box >> text=ذخیره');
    await page.wait(`!document.querySelector('.imu-box')`);
    assert.deepEqual(admin.sent('agent/settings'), [{ ai: true, ai_learn: true, ai_min_score: 75 }]);

    // Open new source dialog, expand advanced smart filters, and save.
    await page.click('text=+ منبع تازه');
    await page.type('.imu-box input', 'https://songs.example/new');
    await page.click('.imu-box .imu-adv > summary');
    await page.evaluate(`(function(){
        var box = document.querySelector('.imu-box');
        var inputs = box.querySelectorAll('.imu-adv input[type="text"], .imu-adv input:not([type])');
        inputs[0].value = 'محسن چاوشی';
        inputs[1].value = 'مداحی';
        var skip = Array.from(box.querySelectorAll('.imu-adv label.imu-toggle')).find(function(l){ return l.textContent.includes('ریمیکس'); });
        if (skip) skip.querySelector('input').click();
    })()`);
    await page.click('.imu-box >> text=ذخیره');
    await page.wait(`!document.querySelector('.imu-box')`);
    const saved = admin.sent('agent/source/save')[0];
    assert.equal(saved.options.include, 'محسن چاوشی');
    assert.equal(saved.options.exclude, 'مداحی');
    assert.equal(saved.options.skip_remix, true);
    void orig;
    await page.close();
});

test('online streaming modal, skipped-item manual override, and link_only source toggle work safely', async () => {
    const now = Math.floor(Date.now() / 1000);
    panel.leftItems = [
        { id: 91, source_id: 5, state: 'old', name: 'سارا – باران قدیمی', note: 'از قبل در سایت بود یا از سقف روزانه بیشتر بود', url: 'https://songs.example/old-1', at: now, track: null },
        { id: 92, source_id: 5, state: 'old', name: 'مهراد – نسیم روزانه', note: 'از قبل در سایت بود یا از سقف روزانه بیشتر بود', url: 'https://songs.example/old-2', at: now, track: null },
    ];
    const page = await admin.open('/music');
    await page.wait(`document.querySelectorAll('#irboard-music .imu-row').length===3`);

    // 1. Add external online stream track via modal (probe + submit + XSS safety).
    await page.click('text=🌐 افزودن لینک پخش آنلاین');
    await page.type('.imu-box input', 'https://songs.example/page/shab');
    await page.click('.imu-box >> text=بررسی خودکار لینک');
    await page.wait(`document.querySelector('.imu-box .imu-report') && document.querySelector('.imu-box .imu-report').textContent.includes('✓ معتبر') && !document.querySelector('.imu-box .imu-report').textContent.includes('[object')`);
    await page.click('.imu-box >> text=افزودن پخش آنلاین');
    await page.wait(`!document.querySelector('.imu-box')`);
    await page.find('text=لینک پخش آنلاین اضافه شد (بدون اشغال فضای سرور)');
    assert.deepEqual(admin.sent('music/track/probe'), [{ url: 'https://songs.example/page/shab' }]);
    const streamed = admin.sent('music/track/stream')[0];
    assert.equal(streamed.url, 'https://cdn.example/stream-128.mp3');
    assert.equal(streamed.title, 'شب بارانی');
    assert.equal(streamed.artist, EVIL);
    assert.equal(streamed.probe, true);
    assert.ok((await page.text('.imu-row[data-id="60"]')).includes('🌐 پخش آنلاین'));
    assert.equal(await page.evaluate('window.pwned'), undefined, 'streamed artist never becomes markup');
    assert.equal(await page.evaluate(`document.querySelectorAll('#irboard-music img,.imu-box img').length`), 0);

    // 2. Agent tab -> "کنار گذاشته" (left) tab: manual single add, single add+publish, and bulk add+publish.
    await page.click('[data-tab=agent]');
    await page.click('.imu-tabs.inner >> text=کنار گذاشته (۲)');
    await page.find('[data-other-item="91"]');
    await page.find('[data-other-item="92"]');

    await page.click('[data-other-item="91"] >> text=افزودن دستی');
    await page.find('text=۱ مورد برای افزودن دستی در صف قرار گرفت');
    await page.click('[data-other-item="92"] >> text=افزودن و انتشار');
    await page.find('text=۱ مورد برای افزودن و انتشار فوری در صف قرار گرفت');

    // Select all on page and bulk add + publish immediately.
    await page.click('.imu-list.quiet .imu-count input[type=checkbox]');
    await page.find('text=۲ مورد انتخاب شده');
    await page.click('.imu-agent .imu-bulk >> text=افزودن و انتشار فوری');
    await page.find('text=۲ مورد برای افزودن و انتشار فوری در صف قرار گرفت');
    assert.deepEqual(admin.sent('agent/item/again'), [
        { ids: [91] },
        { ids: [92], publish: true },
        { ids: [91, 92], publish: true },
    ]);

    // 3. New source dialog: enable link_only toggle in advanced options.
    await page.click('text=+ منبع تازه');
    await page.type('.imu-box input', 'https://songs.example/stream-only');
    await page.click('.imu-box .imu-adv > summary');
    await page.evaluate(`(function(){
        var box = document.querySelector('.imu-box');
        var lo = Array.from(box.querySelectorAll('.imu-adv label.imu-toggle')).find(function(l){ return l.textContent.includes('پخش آنلاین'); });
        if (lo) lo.querySelector('input').click();
    })()`);
    await page.click('.imu-box >> text=ذخیره');
    await page.wait(`!document.querySelector('.imu-box')`);
    assert.equal(admin.sent('agent/source/save')[0].options.link_only, true);
    await page.close();
});

test('store admin direct link probe, external chip, and app agent version override work', async () => {
    const page = await admin.open('/store');

    // 1. Apps tab shows external chip and modal supports direct link probe + installer upload button.
    await page.click('[data-t=apps]');
    await page.find('text=تلگرام');
    assert.ok((await page.text('#dprBody')).includes('🌐 لینک مستقیم'));

    await page.click('#dprNew');
    await page.find('#apUp');
    await page.find('#apPr');
    await page.type('#apU', 'https://apps.example/whatsapp');
    await page.click('#apPr');
    await page.wait(`document.getElementById('apSt') && document.getElementById('apSt').textContent.includes('✓ لینک مستقیم معتبر')`);
    assert.deepEqual(admin.sent('appstore/probe-url'), [{ url: 'https://apps.example/whatsapp', category: 'android' }]);
    assert.deepEqual(await page.evaluate(`[document.getElementById('apN').value,document.getElementById('apV').value,document.getElementById('apS').value,document.getElementById('apU').value]`),
        ['واتساپ', '2.26.4', '62 MB', 'https://cdn.example/wa-2.26.4.apk']);
    await page.click('.dpr-box >> text=ذخیره');
    await page.wait(`!document.querySelector('.dpr-modal')`);
    assert.equal(admin.sent('appstore/save-app')[0].version, '2.26.4');

    // 2. App Agent tab -> Edit & Accept sends modified version to agent/item/accept.
    await page.click('[data-t=agent]');
    await page.find('[data-item="81"]');
    await page.click('[data-item="81"] >> text=ویرایش و تأیید');
    await page.evaluate(`(function(){
        var inputs = document.querySelectorAll('.imu-box input');
        inputs[1].value = '1.2.5';
        inputs[1].dispatchEvent(new Event('input', {bubbles: true}));
    })()`);
    await page.click('.imu-box >> text=تأیید');
    await page.wait(`!document.querySelector('[data-item="81"]')`);
    assert.deepEqual(admin.sent('agent/item/accept'), [{ ids: [81], name: 'برنامه', description: 'کوتاه', version: '1.2.5' }]);
    await page.close();
});

