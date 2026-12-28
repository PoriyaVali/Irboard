/*
 * The music page of the web admin (#/music) and the agents that fetch songs
 * and apps. Put into both bundles by scripts/patch_admin_music.py; edit it
 * here and run that. The API is described in docs/music.md and docs/agents.md.
 *
 * What comes from the panel or from strangers' sites (titles, singers, notes)
 * only ever becomes text or an attribute, never markup: see h().
 */
;(function () {
'use strict';

// ── Building blocks ───────────────────────────────────────────────────────

/** An element: h('div.imu-row', {onclick: …}, child, 'text'). Strings are text, whatever is in them. */
function h(what, props) {
  var parts = what.split('.'), node = document.createElement(parts[0] || 'div');
  if (parts.length > 1) node.className = parts.slice(1).join(' ');
  props = props || {};
  Object.keys(props).forEach(function (key) {
    var value = props[key];
    if (value === undefined || value === null || value === false) return;
    if (key.slice(0, 2) === 'on') node.addEventListener(key.slice(2), value);
    else if (key === 'style') node.style.cssText = value;
    else if (key in node && typeof value !== 'string') node[key] = value;
    else node.setAttribute(key, value === true ? '' : value);
  });
  add(node, Array.prototype.slice.call(arguments, 2));
  return node;
}
function add(node, kids) {
  kids.forEach(function (kid) {
    if (kid === undefined || kid === null || kid === false || kid === '') return;
    if (Array.isArray(kid)) add(node, kid);
    else node.appendChild(kid instanceof Node ? kid : document.createTextNode(String(kid)));
  });
  return node;
}
function fill(node) {
  while (node.firstChild) node.removeChild(node.firstChild);
  return add(node, Array.prototype.slice.call(arguments, 1));
}
function button(label, act, kind, more) {
  return h('button.imu-btn' + (kind ? '.' + kind : ''), Object.assign({type: 'button', onclick: act}, more || {}), label);
}
/** A link that a stranger's text may have made: only web addresses lead anywhere. */
function link(address, label) {
  if (!/^https?:\/\//i.test(address || '')) return null;
  return h('a', {href: address, target: '_blank', rel: 'noopener noreferrer'}, label);
}

/** Pieces of a line, each with its own direction: Persian and Latin next to each other keep their order. */
function bits(list) {
  return list.filter(Boolean).map(function (one, at) { return [at > 0 && ' · ', one instanceof Node ? one : h('bdi', {}, one)]; });
}
function num(value) { return Number(value || 0).toLocaleString('fa-IR'); }
function size(bytes) {
  bytes = Number(bytes || 0);
  if (bytes >= 1073741824) return (bytes / 1073741824).toLocaleString('fa-IR', {maximumFractionDigits: 1}) + ' گیگابایت';
  if (bytes >= 1048576) return (bytes / 1048576).toLocaleString('fa-IR', {maximumFractionDigits: 1}) + ' مگابایت';
  return num(Math.max(1, Math.round(bytes / 1024))) + ' کیلوبایت';
}
function length(ms) {
  var seconds = Math.round(Number(ms || 0) / 1000), two = function (n) { return n.toLocaleString('fa-IR', {minimumIntegerDigits: 2}); };
  return num(Math.floor(seconds / 60)) + ':' + two(seconds % 60);
}
function ago(time) {
  if (!time) return 'هنوز نه';
  var seconds = Date.now() / 1000 - time;
  if (seconds < 60) return 'همین حالا';
  if (seconds < 3600) return num(Math.floor(seconds / 60)) + ' دقیقه پیش';
  if (seconds < 86400) return num(Math.floor(seconds / 3600)) + ' ساعت پیش';
  if (seconds < 30 * 86400) return num(Math.floor(seconds / 86400)) + ' روز پیش';
  return new Date(time * 1000).toLocaleDateString('fa-IR', {timeZone: 'Asia/Tehran'});
}
/** For searching: one spelling of the letters that are written in two ways. */
function plain(text) {
  return String(text || '').toLowerCase().replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[\u064B-\u065F\u200c]/g, '').replace(/\s+/g, ' ').trim();
}

// ── The panel ─────────────────────────────────────────────────────────────

function ask(path, body) {
  var options = {headers: {Authorization: localStorage.getItem('authorization') || ''}};
  if (body !== undefined) {
    options.method = 'POST';
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(body);
  }
  return fetch('/api/v1/' + window.settings.secure_path + path, options).then(function (answer) {
    return answer.json().catch(function () { return null; }).then(function (json) {
      if (answer.ok && json) return json.data;
      var error = new Error(json && json.message || 'پنل خطا داد (' + answer.status + ')');
      error.again = answer.status >= 502 || answer.status === 429;
      throw error;
    });
  }, function () {
    var error = new Error('ارتباط با پنل برقرار نشد');
    error.again = true;
    throw error;
  });
}
/** Once more after 1, 3 and 8 seconds when the line, not the panel, was the trouble. */
function insist(path, body, tries) {
  return ask(path, body).catch(function (error) {
    var wait = [1000, 3000, 8000][tries || 0];
    if (!error.again || !wait) throw error;
    return new Promise(function (go) { setTimeout(go, wait); }).then(function () { return insist(path, body, (tries || 0) + 1); });
  });
}

// ── Messages and windows ──────────────────────────────────────────────────

function say(text, bad) {
  var old = document.getElementById('imu-say');
  if (old) old.remove();
  var box = h('div' + (bad ? '.bad' : ''), {id: 'imu-say', role: 'status'}, text);
  document.body.appendChild(box);
  setTimeout(function () { box.remove(); }, bad ? 7000 : 3500);
}
function trouble(error) { say(error.message, true); }
/** Runs [work] with the button switched off meanwhile, so that nothing is sent twice. */
function busy(event, work) {
  var it = event && event.currentTarget;
  if (it) it.disabled = true;
  return work().catch(trouble).then(function (value) { if (it) it.disabled = false; return value; });
}
var windows = [];
document.addEventListener('keydown', function (event) {
  if (event.key === 'Escape' && windows.length) windows[windows.length - 1].close();
});
function dialog(title, content, buttons, wide) {
  var back = document.activeElement;
  function close() {
    box.remove();
    windows = windows.filter(function (one) { return one !== me; });
    if (back && back.isConnected) back.focus();
  }
  var foot = h('div.imu-foot');
  var box = h('div.imu-over', {}, h('div.imu-box' + (wide ? '.wide' : ''), {role: 'dialog', 'aria-modal': 'true', 'aria-label': title},
    h('div.imu-head', {}, h('h4', {}, title), button('✕', function () { close(); }, 'x', {'aria-label': 'بستن'})), content, foot));
  var me = {close: close};
  add(foot, buttons.map(function (one) {
    return button(one[0], function (event) { if (!one[1]) return close(); busy(event, function () { return Promise.resolve(one[1](me)); }); }, one[2]);
  }));
  if (buttons.every(function (one) { return one[1]; })) add(foot, [button('انصراف', close, 'l')]);
  windows.push(me);
  document.body.appendChild(box);
  var first = box.querySelector('input:not([type=checkbox]):not([type=file]),textarea');
  if (first) first.focus();
  return me;
}
function sure(question, label, work) {
  dialog('مطمئن هستید؟', h('p.imu-text', {}, question), [[label, function (d) { return work().then(d.close); }, 'r']]);
}
function field(label, input, hint) {
  return h('label.imu-field', {}, h('span', {}, label), input, hint && h('small', {}, hint));
}
function toggle(label, on, change, hint) {
  var input = h('input', {type: 'checkbox', checked: !!on, onchange: function () { if (change) change(input.checked, input); }});
  var node = h('label.imu-toggle', {}, input, h('i'), h('span', {}, label, hint && h('small', {}, hint)));
  node.input = input;
  return node;
}
function select(options, value, change) {
  var node = h('select', {onchange: function () { if (change) change(node.value); }}, options.map(function (one) { return h('option', {value: String(one[0])}, one[1]); }));
  node.value = String(value);
  return node;
}
/** Any number of [options] ([id, label]); .value() gives the chosen ids in their order. */
function chips(options, chosen, change) {
  var on = {};
  (chosen || []).forEach(function (id) { on[id] = true; });
  var node = h('div.imu-chips', {}, options.map(function (one) {
    var chip = h('button.imu-chip' + (on[one[0]] ? '.on' : ''), {type: 'button', 'aria-pressed': on[one[0]] ? 'true' : 'false', onclick: function () {
      on[one[0]] = !on[one[0]];
      chip.classList.toggle('on', on[one[0]]);
      chip.setAttribute('aria-pressed', on[one[0]] ? 'true' : 'false');
      if (change) change(node.value());
    }}, one[1]);
    return chip;
  }));
  node.value = function () { return options.filter(function (one) { return on[one[0]]; }).map(function (one) { return one[0]; }); };
  return node;
}
/** Rows that are put in another order by their handle (.imu-grip), with a finger or a mouse, or with the arrow keys. */
function sortable(list, changed) {
  list.addEventListener('pointerdown', function (event) {
    var grip = event.target.closest('.imu-grip'), row = grip && grip.closest('[data-id]');
    if (!row || row.parentNode !== list) return;
    event.preventDefault();
    var before = order();
    row.classList.add('moving');
    function move(e) {
      var others = Array.prototype.filter.call(list.children, function (one) { return one !== row && one.dataset.id; });
      var next = others.filter(function (one) { var r = one.getBoundingClientRect(); return e.clientY < r.top + r.height / 2; })[0];
      if (next !== row.nextElementSibling) list.insertBefore(row, next || null);
      if (e.clientY < 80) window.scrollBy(0, -12); else if (e.clientY > window.innerHeight - 80) window.scrollBy(0, 12);
    }
    function end() {
      document.removeEventListener('pointermove', move);
      document.removeEventListener('pointerup', end);
      document.removeEventListener('pointercancel', end);
      row.classList.remove('moving');
      if (order().join() !== before.join()) changed(order());
    }
    document.addEventListener('pointermove', move);
    document.addEventListener('pointerup', end);
    document.addEventListener('pointercancel', end);
  });
  list.addEventListener('keydown', function (event) {
    var grip = event.target.closest('.imu-grip'), row = grip && grip.closest('[data-id]');
    if (!row || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return;
    event.preventDefault();
    var to = event.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling;
    if (!to) return;
    list.insertBefore(event.key === 'ArrowUp' ? row : to, event.key === 'ArrowUp' ? to : row);
    grip.focus();
    changed(order());
  });
  function order() { return Array.prototype.map.call(list.children, function (one) { return Number(one.dataset.id); }).filter(Boolean); }
  list.order = order;
  return list;
}
function grip() { return h('button.imu-grip', {type: 'button', title: 'برای جابه‌جایی بکشید', 'aria-label': 'جابه‌جایی؛ با کلیدهای بالا و پایین هم می‌شود'}, '⠿'); }

/** A picture an admin chose, no larger than it needs to be, as base64. */
function picture(file) {
  return new Promise(function (done, fail) {
    var image = new Image(), address = URL.createObjectURL(file);
    image.onload = function () {
      URL.revokeObjectURL(address);
      var scale = Math.min(1, 1200 / Math.max(image.naturalWidth, image.naturalHeight));
      var canvas = h('canvas');
      canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
      canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
      var paint = canvas.getContext('2d');
      paint.fillStyle = '#fff';
      paint.fillRect(0, 0, canvas.width, canvas.height);
      paint.drawImage(image, 0, 0, canvas.width, canvas.height);
      done(canvas.toDataURL('image/jpeg', 0.9));
    };
    image.onerror = function () { URL.revokeObjectURL(address); fail(new Error('این فایل تصویر نیست')); };
    image.src = address;
  });
}
/** Shows a picture and lets it be changed; .value() is {} when nothing changed. */
function pictureField(now, blank, names) {
  var change = {}, shown = h('div.imu-pic');
  function show(address) { fill(shown, address ? h('img', {src: address, alt: ''}) : h('span', {}, blank)); }
  var file = h('input', {type: 'file', accept: 'image/*', hidden: true, onchange: function () {
    if (!file.files[0]) return;
    picture(file.files[0]).then(function (data) { change = {}; change[names[0]] = data; show(data); }).catch(trouble);
    file.value = '';
  }});
  show(now);
  var node = h('div.imu-picture', {}, shown, h('div', {}, button('انتخاب تصویر', function () { file.click(); }, 'l'),
    button('بدون تصویر', function () { change = {}; change[names[1]] = true; show(null); }, 'l')), file);
  node.value = function () { return change; };
  return node;
}

// ── Listening ─────────────────────────────────────────────────────────────

var player = null;
function play(track) {
  if (player && player.id === track.id) { stop(); return; }
  stop();
  var src = track.stream_url || ('/music/' + track.file);
  var audio = h('audio', {controls: true, autoplay: true, preload: 'auto', src: src, onended: stop, onerror: function () { say('این آهنگ پخش نشد', true); stop(); }});
  player = {id: track.id, box: h('div.imu-player', {}, h('span', {}, track.title + (track.artist ? ' – ' + track.artist : '') + (track.external || track.stream_url ? ' (پخش آنلاین)' : '')), audio, button('✕', stop, 'x', {'aria-label': 'بستن پخش'}))};
  document.body.appendChild(player.box);
  marks();
}
function stop() {
  if (!player) return;
  var audio = player.box.querySelector('audio');
  audio.pause();
  player.box.remove();
  player = null;
  marks();
}
function marks() {
  Array.prototype.forEach.call(document.querySelectorAll('[data-play]'), function (one) { one.classList.toggle('on', !!player && String(player.id) === one.dataset.play); });
}
function cover(track) {
  return h('button.imu-cover', {type: 'button', 'data-play': String(track.id), 'aria-label': 'پخش ' + track.title, onclick: function () { play(track); },
    style: 'background-color:' + (/^#[0-9a-f]{6}$/i.test(track.color || '') ? track.color : '#a9a4c8')},
    track.cover ? h('img', {src: '/music/' + track.cover.replace(/\.jpg$/, '-s.jpg'), alt: '', loading: 'lazy'}) : '♪', h('b'));
}

// ── The music page ────────────────────────────────────────────────────────

var ICONS = {music: '🎵', mic: '🎤', headphones: '🎧', guitar: '🎸', piano: '🎹', radio: '📻', podcast: '🎙️', album: '💿', star: '⭐', fire: '🔥', heart: '❤️',
  sad: '😢', party: '🎉', dance: '💃', sport: '🏃', car: '🚗', night: '🌙', sun: '☀️', rain: '🌧️', coffee: '☕', study: '📖', kids: '🧸', film: '🎬',
  globe: '🌍', classic: '🎻', calm: '🌿', bolt: '⚡', flower: '🌸', gift: '🎁', flag: '🚩'};
var TABS = [['songs', 'آهنگ‌ها'], ['sections', 'بخش‌ها'], ['agent', 'ایجنت'], ['stats', 'آمار'], ['settings', 'تنظیمات']];
var PAGE = 100;

var data = null, tab = 'songs';
var view = {search: '', section: '', sort: 'new', count: PAGE, chosen: {}};
var body = null;

function section(id) { return data.sections.filter(function (one) { return one.id === id; })[0]; }
function sectionOptions() { return data.sections.map(function (one) { return [one.id, (one.image ? '🖼 ' : (ICONS[one.icon] || '🎵') + ' ') + one.name]; }); }
/** A song as the panel now has it: in the list, and in the sections it says. */
function put(track) {
  var at = data.tracks.map(function (one) { return one.id; }).indexOf(track.id);
  if (at < 0) data.tracks.unshift(track); else data.tracks[at] = track;
  data.sections.forEach(function (one) {
    var here = one.tracks.indexOf(track.id), wanted = track.sections.indexOf(one.id) >= 0;
    if (wanted && here < 0) one.tracks.unshift(track.id);
    if (!wanted && here >= 0) one.tracks.splice(here, 1);
  });
}
/** How many things the agent has for the admin, on its tab. */
function badge(count) {
  var node = document.querySelector('#irboard-music [data-tab=agent]');
  if (node) fill(node, 'ایجنت', count > 0 && h('sup', {}, num(count)));
}
function reload() { return ask('/music/fetch').then(function (fresh) { data = fresh; redraw(); }); }

function page(area) {
  var tabs = h('div.imu-tabs', {role: 'tablist'});
  body = h('div.imu-body');
  fill(area, h('div.block.block-rounded.imu', {id: 'irboard-music'},
    h('div.block-header.imu-top', {}, h('h3.block-title', {}, '🎵 موزیک'), h('span', {id: 'imuState'})),
    h('div.block-content', {}, h('p.imu-lead', {}, 'آهنگ‌های این‌جا در بخش «موزیک» برنامه پخش می‌شوند. فقط آهنگ‌هایی را بگذارید که اجازهٔ پخش آن‌ها را دارید.'), tabs, body)));
  TABS.forEach(function (one) {
    tabs.appendChild(h('button.imu-tab', {type: 'button', role: 'tab', 'data-tab': one[0], onclick: function () { tab = one[0]; draw(); }}, one[1]));
  });
  fill(body, h('div.imu-empty', {}, 'در حال بارگذاری…'));
  ask('/agent/items?kind=music&state=waiting&size=1').then(function (got) { badge(got.total); }).catch(function () {});
  reload().catch(function (error) {
    fill(body, h('div.imu-empty', {}, error.message, h('br'), button('دوباره', function () { page(area); })));
  });
}
function draw() {
  if (!body || !data) return;
  head();
  fill(body);
  ({songs: songs, sections: sections, agent: function () { agent('music', body); }, stats: stats, settings: settings})[tab]();
}
/** The same once an answer is there, which may take its time: what the admin does meanwhile goes on. */
function redraw() {
  if (!body || !data) return;
  var at = document.activeElement, seeks = at && at.type === 'search' && body.contains(at);
  if (body.querySelector('.imu-form.typed') || (tab === 'agent' && body.querySelector('.imu-agent'))) return head();
  draw();
  at = seeks && body.querySelector('input[type=search]');
  if (at) at.focus();
}
function head() {
  Array.prototype.forEach.call(document.querySelectorAll('#irboard-music .imu-tab'), function (one) {
    one.classList.toggle('on', one.dataset.tab === tab);
    one.setAttribute('aria-selected', one.dataset.tab === tab ? 'true' : 'false');
  });
  var chip = document.getElementById('imuState');
  if (chip) { chip.className = 'imu-state' + (data.settings.enabled ? ' on' : ''); chip.textContent = data.settings.enabled ? 'روشن' : 'خاموش'; }
}

// ── Songs ─────────────────────────────────────────────────────────────────

function songs() {
  uploads.sections = uploads.sections.filter(section);
  var into = chips(sectionOptions(), uploads.sections, function (ids) { uploads.sections = ids; });
  var file = h('input', {type: 'file', multiple: true, accept: '.mp3,.m4a,audio/mpeg,audio/mp4', hidden: true, onchange: function () { take(file.files); file.value = ''; }});
  var drop = h('div.imu-drop', {ondragover: function (event) { event.preventDefault(); drop.classList.add('over'); }, ondragleave: function () { drop.classList.remove('over'); },
    ondrop: function (event) { event.preventDefault(); drop.classList.remove('over'); dropped(event.dataTransfer); }},
    h('div', {}, h('b', {}, 'آهنگ‌ها را این‌جا رها کنید'), h('small', {}, 'چند آهنگ یا یک پوشه با هم؛ MP3 و M4A تا ' + size(data.storage.max_file) + '. یا با لینک مستقیم بدون بارگذاری روی سرور پخش آنلاین اضافه کنید.')),
    h('div', {}, button('انتخاب فایل', function () { file.click(); }, 'g'), button('🌐 افزودن لینک پخش آنلاین', function () { addStreamSong(); }, 'l')), file);
  uploads.box = h('div.imu-uploads');
  var list = h('div.imu-list'), bulk = h('div.imu-bulk'), foot = h('div.imu-more');
  function refresh() { drawSongs(list, bulk, foot, refresh); }
  uploads.changed = refresh;
  add(body, [drop,
    h('div.imu-line', {}, data.sections.length ? [h('span', {}, 'بخش آهنگ‌های تازه:'), into] : h('span', {}, 'هنوز بخشی نساخته‌اید؛ آهنگ‌ها را بعداً هم می‌شود در بخش‌ها گذاشت.'),
      toggle('بعد از بارگذاری دیده شود', uploads.show, function (on) { uploads.show = on; })),
    uploads.box,
    h('div.imu-line.tools', {},
      h('input', {type: 'search', placeholder: 'جست‌وجوی نام، خواننده یا آلبوم', value: view.search, 'aria-label': 'جست‌وجو', oninput: function (event) { view.search = event.target.value; view.count = PAGE; refresh(); }}),
      select([['', 'همهٔ بخش‌ها'], ['external', '🌐 پخش آنلاین'], ['none', 'بدون بخش'], ['hidden', 'پنهان‌ها']].concat(sectionOptions()), view.section, function (value) { view.section = value; view.count = PAGE; refresh(); }),
      select([['new', 'تازه‌ترین'], ['plays', 'پرشنونده‌ترین'], ['downloads', 'پردانلودترین'], ['title', 'نام آهنگ'], ['artist', 'نام خواننده']], view.sort, function (value) { view.sort = value; refresh(); })),
    bulk, list, foot]);
  drawUploads();
  refresh();
}
function addStreamSong() {
  var url = h('input', {placeholder: 'https://dl.example.com/song.mp3 یا نشانی صفحهٔ آهنگ', style: 'direction:ltr'});
  var title = h('input', {maxlength: '160', placeholder: 'خودکار از لینک یا تگ خوانده می‌شود'});
  var artist = h('input', {maxlength: '160'});
  var album = h('input', {maxlength: '160'});
  var lyrics = h('textarea', {rows: '4', placeholder: 'اختیاری'});
  var inside = chips(sectionOptions(), uploads.sections.slice());
  var show = toggle('در برنامه دیده شود', uploads.show);
  var directOnly = toggle('ثبت مستقیم بدون بررسی از سرور', false, null, 'اگر لینک فقط برای کاربران داخل ایران باز است، این گزینه را بزنید و نام آهنگ را دستی وارد کنید.');
  var report = h('div.imu-report');
  var coverUrl = '';
  var probeBtn = button('بررسی خودکار لینک', function (e) {
    fill(report, 'در حال بررسی لینک و خواندن مشخصات…');
    busy(e, function () {
      return ask('/music/track/probe', {url: url.value}).then(function (got) {
        if (got.url) url.value = got.url;
        if (got.title && !title.value.trim()) title.value = got.title;
        if (got.artist && !artist.value.trim()) artist.value = got.artist;
        if (got.album && !album.value.trim()) album.value = got.album;
        if (got.lyrics && !lyrics.value.trim()) lyrics.value = got.lyrics;
        coverUrl = got.cover_url || '';
        fill(report, h('b', {}, '✓ معتبر (', bits([got.format && got.format.toUpperCase(), got.bitrate && num(got.bitrate) + ' kbps', length(got.duration), size(got.size)]), ')'),
          got.https_ok === false && h('div.imu-warn', {}, 'نشانی http است؛ اگر پخش روی اندروید خطا داد از لینک https استفاده کنید.'));
      }, function (error) { fill(report, h('span.imu-warn', {}, error.message)); });
    });
  }, 'l');
  dialog('🌐 افزودن آهنگ پخش آنلاین (بدون بارگذاری روی سرور)', h('div', {},
    field('نشانی لینک مستقیم صوتی یا صفحهٔ آهنگ', url, 'فایل صوتی روی سرور شما ذخیره نمی‌شود و مستقیماً از لینک مبدا پخش می‌شود.'),
    h('div.imu-line', {}, probeBtn, report),
    h('div.imu-grid', {}, field('نام آهنگ', title), field('خواننده', artist), field('آلبوم (اختیاری)', album)),
    data.sections.length > 0 && h('div.imu-field', {}, h('span', {}, 'بخش‌ها'), inside),
    field('متن آهنگ (اختیاری)', lyrics), show, directOnly), [
    ['افزودن پخش آنلاین', function (d) {
      var payload = {url: url.value, title: title.value, artist: artist.value, album: album.value, lyrics: lyrics.value, sections: inside.value(), show: show.input.checked, probe: !directOnly.input.checked};
      if (coverUrl) payload.cover_url = coverUrl;
      return ask('/music/track/stream', payload).then(function (track) {
        put(track);
        d.close();
        say('لینک پخش آنلاین اضافه شد (بدون اشغال فضای سرور)');
        redraw();
      });
    }, 'g']
  ], true);
}
function found() {
  var words = plain(view.search).split(' ').filter(Boolean);
  var rows = data.tracks.filter(function (one) {
    if (view.section === 'external' && !(one.external || one.stream_url)) return false;
    if (view.section === 'none' && one.sections.length) return false;
    if (view.section === 'hidden' && one.show) return false;
    if (Number(view.section) && one.sections.indexOf(Number(view.section)) < 0) return false;
    var text = plain(one.title + ' ' + (one.artist || '') + ' ' + (one.album || ''));
    return words.every(function (word) { return text.indexOf(word) >= 0; });
  });
  var by = {plays: function (a, b) { return b.plays - a.plays; }, downloads: function (a, b) { return b.downloads - a.downloads; },
    title: function (a, b) { return a.title.localeCompare(b.title, 'fa'); }, artist: function (a, b) { return (a.artist || '').localeCompare(b.artist || '', 'fa') || a.title.localeCompare(b.title, 'fa'); }}[view.sort];
  return by ? rows.sort(by) : rows;
}
function drawSongs(list, bulk, foot, refresh) {
  var rows = found(), ids = {};
  data.tracks.forEach(function (one) { ids[one.id] = true; });
  Object.keys(view.chosen).forEach(function (id) { if (!ids[id]) delete view.chosen[id]; });
  var chosen = Object.keys(view.chosen).map(Number);
  function change(what) { return ask('/music/track/change', Object.assign({ids: chosen}, what)).then(function (n) { say('برای ' + num(n) + ' آهنگ انجام شد'); return reload(); }); }
  fill(bulk, chosen.length > 0 && h('div', {}, h('b', {}, num(chosen.length) + ' آهنگ انتخاب شده'),
    button('نمایش', function (e) { busy(e, function () { return change({show: true}); }); }, 'l'),
    button('پنهان', function (e) { busy(e, function () { return change({show: false}); }); }, 'l'),
    data.sections.length > 0 && select([['', 'افزودن به بخش…']].concat(sectionOptions()), '', function (id) { if (id) change({add_section: Number(id)}).catch(trouble); }),
    data.sections.length > 0 && select([['', 'برداشتن از بخش…']].concat(sectionOptions()), '', function (id) { if (id) change({remove_section: Number(id)}).catch(trouble); }),
    button('حذف', function () { dropSongs(chosen); }, 'r'),
    button('هیچ‌کدام', function () { view.chosen = {}; refresh(); }, 'l')));
  var all = rows.length > 0 && rows.every(function (one) { return view.chosen[one.id]; });
  fill(list, rows.length > 0 && h('div.imu-count', {},
    h('label', {}, h('input', {type: 'checkbox', checked: all, onchange: function (event) {
      rows.forEach(function (one) { if (event.target.checked) view.chosen[one.id] = true; else delete view.chosen[one.id]; });
      refresh();
    }}), ' همهٔ این ' + num(rows.length) + ' آهنگ')),
    rows.slice(0, view.count).map(function (one) { return songRow(one, refresh); }),
    !rows.length && h('div.imu-empty', {}, data.tracks.length ? 'آهنگی با این مشخصات نیست.' : 'هنوز آهنگی نیست. چند فایل را در کادر بالا رها کنید، یا از «ایجنت» بخواهید بیاورد.'));
  fill(foot, rows.length > view.count && button('نمایش بیشتر (' + num(rows.length - view.count) + ' آهنگ دیگر)', function () { view.count += PAGE; refresh(); }, 'l'));
  marks();
}
function songRow(one, refresh) {
  return h('div.imu-row' + (one.show ? '' : '.hidden'), {'data-id': String(one.id)},
    h('input', {type: 'checkbox', checked: !!view.chosen[one.id], 'aria-label': 'انتخاب ' + one.title, onchange: function (event) {
      if (event.target.checked) view.chosen[one.id] = true; else delete view.chosen[one.id];
      refresh();
    }}),
    cover(one),
    h('div.imu-name', {}, h('b', {}, one.title), h('span', {}, one.artist || one.album ? bits([one.artist, one.album]) : 'بدون نام خواننده')),
    h('div.imu-tags', {}, (one.external || one.stream_url) && h('i.imu-ai.hi', {}, '🌐 پخش آنلاین'), !one.show && h('i.off', {}, 'پنهان'), one.sections.map(function (id) { var s = section(id); return s && h('i', {}, s.name); }), one.lyrics && h('i', {}, 'متن')),
    h('div.imu-meta', {}, h('span', {title: 'مدت'}, length(one.duration)), h('span', {title: 'پخش'}, '▶ ' + num(one.plays)), h('span', {title: 'دانلود'}, '⬇ ' + num(one.downloads))),
    h('div.imu-acts', {}, button('ویرایش', function () { editSong(one); }, 'l'),
      button(one.show ? 'پنهان' : 'نمایش', function (e) { busy(e, function () { return ask('/music/track/save', {id: one.id, show: !one.show}).then(function (track) { put(track); refresh(); }); }); }, 'l')));
}
function dropSongs(ids, after) {
  sure(ids.length === 1 ? 'این آهنگ با فایلش از پنل حذف شود؟' : num(ids.length) + ' آهنگ با فایل‌هایشان از پنل حذف شوند؟', 'حذف', function () {
    return ask('/music/track/drop', {ids: ids}).then(function (n) { say(num(n) + ' آهنگ حذف شد'); view.chosen = {}; if (after) after(); return reload(); });
  });
}
function editSong(one, saved) {
  var title = h('input', {value: one.title, maxlength: '160'}), artist = h('input', {value: one.artist || '', maxlength: '160'}), album = h('input', {value: one.album || '', maxlength: '160'});
  var streamInput = (one.external || one.stream_url) ? h('input', {value: one.stream_url || '', style: 'direction:ltr', maxlength: '1000'}) : null;
  var lyrics = h('textarea', {rows: '7', placeholder: 'هر خط آهنگ در یک خط'}, one.lyrics || '');
  var image = pictureField(one.cover ? '/music/' + one.cover : null, '♪', ['cover', 'remove_cover']);
  var inside = chips(sectionOptions(), one.sections), show = toggle('در برنامه دیده شود', one.show);
  dialog('ویرایش آهنگ', h('div', {}, image, h('div.imu-grid', {}, field('نام آهنگ', title), field('خواننده', artist), field('آلبوم', album)),
    streamInput && field('لینک پخش آنلاین (بدون ذخیره روی سرور)', streamInput),
    data.sections.length > 0 && h('div.imu-field', {}, h('span', {}, 'بخش‌ها'), inside), field('متن آهنگ', lyrics), show,
    h('p.imu-note', {}, bits([one.external || one.stream_url ? 'پخش آنلاین (بدون اشغال فضا)' : size(one.size), one.bitrate && num(one.bitrate) + ' kbps', length(one.duration), 'افزوده‌شده ' + ago(one.added)]))), [
    ['ذخیره', function (d) {
      var payload = Object.assign({id: one.id, title: title.value, artist: artist.value, album: album.value, lyrics: lyrics.value, show: show.input.checked, sections: inside.value()}, image.value());
      if (streamInput && streamInput.value.trim() !== (one.stream_url || '')) payload.stream_url = streamInput.value.trim();
      return ask('/music/track/save', payload)
        .then(function (track) { put(track); d.close(); say('ذخیره شد'); if (saved) saved(track); else redraw(); });
    }, 'g'],
    ['حذف آهنگ', function (d) { dropSongs([one.id], d.close); }, 'r']], true);
}

// ── Uploads ───────────────────────────────────────────────────────────────
// They go on while other pages of the admin are open; two at a time.

var uploads = {jobs: [], running: 0, sections: [], show: true, box: null, changed: null};

function dropped(transfer) {
  var entries = Array.prototype.map.call(transfer.items || [], function (one) { return one.webkitGetAsEntry && one.webkitGetAsEntry(); }).filter(Boolean);
  if (!entries.length) return take(transfer.files);
  var files = [];
  function open(entry) {
    if (entry.isFile) return new Promise(function (go) { entry.file(function (file) { files.push(file); go(); }, go); });
    var reader = entry.createReader();
    return new Promise(function (go) {
      (function more() { // a folder is handed out a hundred entries at a time
        reader.readEntries(function (some) { if (!some.length) return go(); Promise.all(some.map(open)).then(more); }, go);
      })();
    });
  }
  Promise.all(entries.map(open)).then(function () { take(files); });
}
function take(files) {
  if (!(window.crypto && crypto.subtle)) return say('برای بارگذاری، پنل را با https باز کنید', true);
  var most = data ? data.storage.max_file : 104857600, left = 0;
  Array.prototype.forEach.call(files, function (file) {
    if (!/\.(mp3|m4a)$/i.test(file.name)) { left++; return; }
    var large = file.size > most;
    uploads.jobs.push({file: large ? null : file, name: file.name, state: large ? 'failed' : 'waits', note: large ? 'بزرگ‌تر از ' + size(most) : '', done: 0, sections: uploads.sections.slice(), show: uploads.show});
  });
  if (left) say(num(left) + ' فایل آهنگ نبود و کنار گذاشته شد', true);
  drawUploads();
  pump();
}
function pump() {
  while (uploads.running < 2) {
    var job = uploads.jobs.filter(function (one) { return one.state === 'waits'; })[0];
    if (!job) break;
    uploads.running++;
    job.state = 'sending';
    (function (job) {
      send(job).then(function (track) {
        job.state = job.known ? 'known' : 'done';
        job.file = null;
        if (data) { put(track); if (tab === 'songs' && body && uploads.changed) uploads.changed(); }
      }, function (error) { job.state = 'failed'; job.note = error.message; }).then(function () { uploads.running--; drawUploads(); pump(); });
    })(job);
  }
  drawUploads();
}
function send(job) {
  var piece = data ? data.storage.piece : 524288, bytes, id;
  return job.file.arrayBuffer().catch(function () { throw new Error('این فایل خوانده نشد'); }).then(function (read) {
    bytes = new Uint8Array(read);
    return crypto.subtle.digest('SHA-256', bytes);
  }).then(function (hash) {
    id = Array.prototype.map.call(new Uint8Array(hash), function (one) { return ('0' + one.toString(16)).slice(-2); }).join('');
    return insist('/music/upload/begin', {hash: id, size: bytes.length, name: job.name});
  }).then(function (begun) {
    if (begun.track) { job.known = true; return known(begun.track, job); }
    var stuck = 0;
    return (function next(offset) {
      job.done = offset / bytes.length;
      drawUpload(job);
      if (offset >= bytes.length) return insist('/music/upload/finish', {id: id, sections: job.sections, show: job.show});
      return insist('/music/upload/piece', {id: id, offset: offset, data: base64(bytes.subarray(offset, offset + piece))}).then(function (answer) {
        if (answer.offset <= offset && ++stuck > 5) throw new Error('بارگذاری پیش نمی‌رود؛ دوباره امتحان کنید');
        return next(answer.offset);
      });
    })(begun.offset);
  });
}
/** The panel has this song: it only gets what was chosen for the upload. */
function known(track, job) {
  var steps = job.sections.filter(function (id) { return track.sections.indexOf(id) < 0; }).map(function (id) { return {add_section: id}; });
  if (job.show && !track.show) steps.push({show: true});
  return steps.reduce(function (before, step) { return before.then(function () { return ask('/music/track/change', Object.assign({ids: [track.id]}, step)); }); }, Promise.resolve()).then(function () {
    return Object.assign({}, track, {show: track.show || job.show, sections: track.sections.concat(job.sections.filter(function (id) { return track.sections.indexOf(id) < 0; }))});
  });
}
function base64(bytes) {
  var text = '';
  for (var i = 0; i < bytes.length; i += 32768) text += String.fromCharCode.apply(null, bytes.subarray(i, i + 32768));
  return btoa(text);
}
function drawUploads() {
  var box = uploads.box;
  if (!box) return;
  var jobs = uploads.jobs, over = jobs.filter(function (one) { return one.state === 'done' || one.state === 'known'; }).length;
  fill(box, jobs.length > 0 && h('div.imu-line', {}, h('b', {}, over === jobs.length ? 'همه آماده شد' : num(over) + ' از ' + num(jobs.length) + ' آهنگ آماده شد'),
    jobs.some(function (one) { return one.state === 'failed' && one.file; }) && button('دوباره برای ناموفق‌ها', function () { jobs.forEach(function (one) { if (one.state === 'failed' && one.file) { one.state = 'waits'; one.note = ''; } }); pump(); }, 'l'),
    jobs.every(function (one) { return one.state !== 'waits' && one.state !== 'sending'; }) && button('پاک کردن این فهرست', function () { uploads.jobs = []; drawUploads(); }, 'l')),
    jobs.slice().sort(function (a, b) { var rank = {sending: 0, failed: 1, waits: 2, done: 3, known: 3}; return rank[a.state] - rank[b.state]; }).slice(0, 12).map(function (job) {
      job.row = h('div.imu-upload', {}, h('span', {}, job.name), h('i', {}, h('u')), h('em'));
      return job.row;
    }));
  jobs.forEach(drawUpload);
}
function drawUpload(job) {
  if (!job.row) return;
  var done = job.state === 'done' || job.state === 'known';
  job.row.className = 'imu-upload ' + job.state;
  job.row.querySelector('u').style.width = (done ? 100 : Math.round(job.done * 100)) + '%';
  job.row.querySelector('em').textContent = {waits: 'در صف', sending: job.done >= 1 ? 'در حال آماده‌سازی…' : num(Math.round(job.done * 100)) + '٪', done: 'آماده شد', known: 'از قبل بود', failed: job.note}[job.state];
}
window.addEventListener('beforeunload', function (event) {
  if (uploads.running) { event.preventDefault(); event.returnValue = ''; }
});

// ── Sections ──────────────────────────────────────────────────────────────

function sections() {
  var list = sortable(h('div.imu-list'), function (ids) {
    ask('/music/section/sort', {ids: ids}).then(function () {
      data.sections.sort(function (a, b) { return ids.indexOf(a.id) - ids.indexOf(b.id); });
      say('ترتیب ذخیره شد');
    }).catch(function (error) { trouble(error); redraw(); });
  });
  data.sections.forEach(function (one) {
    list.appendChild(h('div.imu-row' + (one.show ? '' : '.hidden'), {'data-id': String(one.id)}, grip(), sectionPicture(one),
      h('div.imu-name', {}, h('b', {}, one.name), h('span', {}, num(one.tracks.length) + ' آهنگ' + (one.show ? '' : ' · پنهان'))),
      h('div.imu-acts', {}, button('آهنگ‌ها', function () { sectionSongs(one); }), button('ویرایش', function () { editSection(one); }, 'l'),
        button(one.show ? 'پنهان' : 'نمایش', function (e) { busy(e, function () { return ask('/music/section/save', {id: one.id, show: !one.show}).then(function () { one.show = !one.show; redraw(); }); }); }, 'l'),
        button('حذف', function () { sure('بخش «' + one.name + '» حذف شود؟ آهنگ‌هایش در پنل می‌مانند.', 'حذف', function () { return ask('/music/section/drop', {id: one.id}).then(reload); }); }, 'r'))));
  });
  add(body, [h('div.imu-line', {}, button('+ بخش تازه', function () { editSection(null); }, 'g'), h('small', {}, 'ترتیب این فهرست همان ترتیب برنامه است.')), list,
    !data.sections.length && h('div.imu-empty', {}, 'هنوز بخشی نیست؛ مثلاً «پاپ»، «سنتی» یا «شاد» بسازید.')]);
}
function sectionPicture(one) {
  return h('div.imu-tile', {style: /^#[0-9a-f]{6}$/i.test(one.color || '') ? 'background-color:' + one.color : ''}, one.image ? h('img', {src: '/music/' + one.image.replace(/\.jpg$/, '-s.jpg'), alt: ''}) : ICONS[one.icon] || '🎵');
}
function editSection(one) {
  var name = h('input', {value: one ? one.name : '', maxlength: '80', placeholder: 'مثلاً پاپ'}), icon = one && one.icon || 'music';
  var image = pictureField(one && one.image ? '/music/' + one.image : null, '🖼', ['image', 'remove_image']), show = toggle('در برنامه دیده شود', one ? one.show : true);
  var icons = h('div.imu-icons', {}, data.icons.map(function (key) {
    return h('button' + (key === icon ? '.on' : ''), {type: 'button', 'aria-label': key, 'data-icon': key, onclick: function (event) {
      icon = key;
      Array.prototype.forEach.call(icons.children, function (other) { other.classList.toggle('on', other === event.currentTarget); });
    }}, ICONS[key] || key);
  }));
  dialog(one ? 'ویرایش بخش' : 'بخش تازه', h('div', {}, field('نام بخش', name), h('div.imu-field', {}, h('span', {}, 'تصویر'), image, h('small', {}, 'اگر تصویر بگذارید به‌جای آیکون دیده می‌شود.')),
    h('div.imu-field', {}, h('span', {}, 'آیکون'), icons), show), [['ذخیره', function (d) {
    return ask('/music/section/save', Object.assign({name: name.value, icon: icon, show: show.input.checked}, one ? {id: one.id} : {}, image.value())).then(function () { d.close(); say('ذخیره شد'); return reload(); });
  }, 'g']]);
}
/** The songs of a section in their order, and all the others to choose from. */
function sectionSongs(one) {
  var ids = one.tracks.slice(), byId = {};
  data.tracks.forEach(function (track) { byId[track.id] = track; });
  var list = sortable(h('div.imu-list'), function (now) { ids = now; });
  var search = h('input', {type: 'search', placeholder: 'جست‌وجو در همهٔ آهنگ‌ها برای افزودن', 'aria-label': 'جست‌وجو برای افزودن', oninput: hits}), results = h('div.imu-hits');
  function line(track, act) { return h('div.imu-row.small', {'data-id': String(track.id)}, act[0], cover(track), h('div.imu-name', {}, h('b', {}, track.title), h('span', {}, track.artist || '')), act[1]); }
  function rows() {
    fill(list, ids.map(function (id) { return byId[id] && line(byId[id], [grip(), button('برداشتن', function () { ids = ids.filter(function (other) { return other !== id; }); rows(); hits(); }, 'l')]); }),
      !ids.length && h('div.imu-empty', {}, 'این بخش هنوز آهنگی ندارد.'));
    marks();
  }
  function hits() {
    var words = plain(search.value).split(' ').filter(Boolean);
    var some = data.tracks.filter(function (track) {
      var text = plain(track.title + ' ' + (track.artist || '') + ' ' + (track.album || ''));
      return ids.indexOf(track.id) < 0 && words.every(function (word) { return text.indexOf(word) >= 0; });
    }).slice(0, words.length ? 30 : 6);
    fill(results, some.map(function (track) { return line(track, [null, button('+ افزودن', function () { ids.unshift(track.id); rows(); hits(); }, 'g')]); }));
    marks();
  }
  rows();
  hits();
  dialog('آهنگ‌های «' + one.name + '»', h('div', {}, search, results, h('h5.imu-sub', {}, 'ترتیب در این بخش'), list), [['ذخیره', function (d) {
    // What it held when this was opened: songs that came since are not lost.
    return ask('/music/section/tracks', {id: one.id, ids: ids, was: one.tracks}).then(function () { d.close(); say('ذخیره شد'); return reload(); });
  }, 'g']], true);
}

// ── Statistics ────────────────────────────────────────────────────────────

var days = 30;
function stats() {
  var box = h('div', {}, h('div.imu-empty', {}, 'در حال بارگذاری…'));
  add(body, [h('div.imu-line', {}, h('span', {}, 'بازه:'), select([[7, '۷ روز'], [30, '۳۰ روز'], [90, '۹۰ روز'], [365, 'یک سال']], days, function (value) { days = Number(value); draw(); })), box]);
  ask('/music/stats?days=' + days).then(function (all) {
    var byId = {};
    data.tracks.forEach(function (track) { byId[track.id] = track; });
    fill(box, h('div.imu-tiles', {}, tile('پخش کامل', num(all.plays)), tile('دانلود', num(all.downloads)), tile('کاربرانی که دانلود کرده‌اند', num(all.downloaders)), tile('فضای آهنگ‌ها', size(data.storage.used))),
      columns('پخش', all.days, 'plays', '#257de0'), columns('دانلود', all.days, 'downloads', '#f47230'),
      h('h5.imu-sub', {}, 'پرشنونده‌ترین‌ها'),
      all.tracks.length ? h('div.imu-scroll', {}, h('table.imu-table', {}, h('thead', {}, h('tr', {}, ['', 'آهنگ', 'خواننده', 'پخش', 'دانلود'].map(function (one) { return h('th', {}, one); }))),
        h('tbody', {}, all.tracks.map(function (row, at) { var track = byId[row.id]; return h('tr', {}, h('td', {}, num(at + 1)), h('td', {}, track ? track.title : 'حذف‌شده'), h('td', {}, track && track.artist || '—'), h('td.n', {}, num(row.plays)), h('td.n', {}, num(row.downloads))); }))))
        : h('div.imu-empty', {}, 'در این بازه آهنگی پخش نشده است.'));
  }).catch(function (error) { fill(box, h('div.imu-empty', {}, error.message)); });
}
function tile(label, value) { return h('div.imu-stat', {}, h('span', {}, label), h('b', {}, value)); }
function day(number) {
  var text = String(number);
  return new Date(Date.UTC(+text.slice(0, 4), +text.slice(4, 6) - 1, +text.slice(6))).toLocaleDateString('fa-IR', {timeZone: 'UTC', month: 'long', day: 'numeric'});
}
/** One column a day, or a week of a long time; the newest on the right. The numbers are in the bubble and in the table below. */
function columns(what, daily, key, colour) {
  var weekly = daily.length > 120, all = weekly ? [] : daily;
  for (var end = daily.length; weekly && end > 0; end -= 7) {
    var one = {day: daily[end - 1].day};
    one[key] = daily.slice(Math.max(0, end - 7), end).reduce(function (sum, d) { return sum + d[key]; }, 0);
    all.unshift(one);
  }
  var title = what + ' در هر ' + (weekly ? 'هفته' : 'روز'), called = function (one) { return (weekly ? 'هفتهٔ منتهی به ' : '') + day(one.day); };
  var NS = 'http://www.w3.org/2000/svg', W = Math.min(1200, Math.max(300, body ? body.clientWidth : 900)), H = 190, top = 18, foot = 24, side = 46;
  function s(tag, props, text) { var node = document.createElementNS(NS, tag); Object.keys(props).forEach(function (k) { node.setAttribute(k, props[k]); }); if (text !== undefined) node.textContent = text; return node; }
  var most = all.reduce(function (m, one) { return Math.max(m, one[key]); }, 0), step = Math.max(1, nice(most / 3)), high = Math.max(step, Math.ceil(most / step) * step);
  var plot = H - top - foot, slot = (W - side) / all.length, wide = Math.min(24, Math.max(1.5, slot - Math.max(2, slot * 0.25)));
  var svg = s('svg', {viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': title + '؛ بیشترین ' + num(most)});
  for (var y = 0; y <= high; y += step) {
    var at = top + plot - y / high * plot;
    svg.appendChild(s('line', {x1: side, x2: W, y1: at, y2: at, stroke: y ? '#e7e7e7' : '#c2c2c2', 'stroke-width': 1}));
    svg.appendChild(s('text', {x: side - 8, y: at + 4, class: 'tick'}, num(y)));
  }
  var bubble = h('div.imu-bubble', {hidden: true}), peak = -1;
  all.forEach(function (one, i) { if (one[key] > 0 && (peak < 0 || one[key] > all[peak][key])) peak = i; });
  all.forEach(function (one, i) {
    var middle = side + (i + 0.5) * slot, x = middle - wide / 2, tall = one[key] / high * plot, base = top + plot, r = Math.min(4, wide / 2, tall);
    var group = s('g', {class: 'col', tabindex: '0', 'aria-label': called(one) + ': ' + num(one[key])});
    if (tall > 0) group.appendChild(s('path', {d: 'M' + x + ' ' + base + 'v' + -(tall - r) + 'q0 ' + -r + ' ' + r + ' ' + -r + 'h' + (wide - 2 * r) + 'q' + r + ' 0 ' + r + ' ' + r + 'v' + (tall - r) + 'z', fill: colour}));
    group.appendChild(s('rect', {x: middle - slot / 2, y: 0, width: slot, height: H, fill: 'transparent'}));
    function show() { fill(bubble, h('b', {}, num(one[key])), ' ', called(one)); bubble.hidden = false; var half = bubble.offsetWidth / 2, room = bubble.parentNode.clientWidth; bubble.style.left = Math.min(room - half, Math.max(half, middle / W * room)) + 'px'; }
    group.addEventListener('pointerenter', show);
    group.addEventListener('focus', show);
    group.addEventListener('pointerleave', function () { bubble.hidden = true; });
    group.addEventListener('blur', function () { bubble.hidden = true; });
    svg.appendChild(group);
    if (i === peak) svg.appendChild(s('text', {x: Math.min(W - 20, middle), y: Math.max(12, base - tall - 5), class: 'peak'}, num(one[key])));
    if (i === 0 || i === all.length - 1 || (all.length > 10 && i === Math.floor(all.length / 2))) svg.appendChild(s('text', {x: Math.min(W - 30, Math.max(side + 26, middle)), y: H - 6, class: 'day'}, day(one.day)));
  });
  return h('div.imu-chart', {}, h('h5.imu-sub', {}, title), h('div.imu-plot', {}, svg, bubble),
    h('details', {}, h('summary', {}, weekly ? 'جدول هفته‌ها' : 'جدول روزها'), h('div.imu-scroll', {}, h('table.imu-table', {}, h('tbody', {}, all.slice().reverse().map(function (one) { return h('tr', {}, h('td', {}, called(one)), h('td.n', {}, num(one[key]))); }))))));
}
function nice(value) {
  if (value <= 1) return 1;
  var ten = Math.pow(10, Math.floor(Math.log10(value))), part = value / ten;
  return (part <= 1 ? 1 : part <= 2 ? 2 : part <= 5 ? 5 : 10) * ten;
}

// ── Settings ──────────────────────────────────────────────────────────────

function settings() {
  var now = data.settings;
  var on = toggle('بخش موزیک در برنامه روشن باشد', now.enabled, null, 'خاموش که باشد کاربر فقط فروشگاه را می‌بیند؛ آهنگ‌ها پاک نمی‌شوند.');
  var limit = h('input', {type: 'number', min: '0', max: '1000', value: String(now.daily_limit), style: 'max-width:140px'});
  var active = toggle('دانلود فقط با اشتراک فعال', now.active_only, null, 'پخش آنلاین همیشه برای همه آزاد است.');
  var hosts = h('textarea', {rows: '3', placeholder: 'https://dl.example.com', style: 'direction:ltr'}, now.hosts.join('\n'));
  function save() {
    form.classList.remove('typed');
    return ask('/music/settings', {enabled: on.input.checked, daily_limit: limit.value, active_only: active.input.checked, hosts: hosts.value})
      .then(function () { say('ذخیره شد'); return reload(); }, function (error) { form.classList.add('typed'); throw error; });
  }
  var form = h('div.imu-form', {oninput: function () { form.classList.add('typed'); }}, on, field('سقف دانلود هر کاربر در روز', limit, 'صفر یعنی دانلود خاموش است. روز، نیمه‌شب به وقت ایران عوض می‌شود.'), active,
    field('نشانی‌های دیگر فایل‌ها (اختیاری)', hosts, 'هر خط یک نشانی https که همین فایل‌ها را زیر /music/ می‌دهد. برنامه اول این‌ها را امتحان می‌کند. سرور ایران نیازی به نوشتن ندارد.'),
    button('ذخیره', function (e) { busy(e, save); }, 'g'));
  add(body, [form, h('p.imu-note', {}, 'فضای آهنگ‌ها: ' + size(data.storage.used) + (data.storage.room === null ? '' : ' · جای خالی برای آهنگ تازه: ' + size(data.storage.room)))]);
}

// ── The agents ────────────────────────────────────────────────────────────
// One panel for both kinds; the store page shows the one for apps.

var EVERY = [[30, 'هر نیم ساعت'], [60, 'هر ساعت'], [180, 'هر ۳ ساعت'], [360, 'هر ۶ ساعت'], [720, 'هر ۱۲ ساعت'], [1440, 'روزی یک بار'], [10080, 'هفته‌ای یک بار']];
var PLATFORMS = {android: '🤖 اندروید', windows: '💻 ویندوز'};
var ANDROID = {21: '۵', 22: '۵٫۱', 23: '۶', 24: '۷', 25: '۷٫۱', 26: '۸', 27: '۸٫۱', 28: '۹', 29: '۱۰', 30: '۱۱', 31: '۱۲', 32: '۱۲', 33: '۱۳', 34: '۱۴', 35: '۱۵', 36: '۱۶'};
var STATES = {'new': 'در صف', waiting: 'منتظر شما', added: 'اضافه شد', duplicate: 'تکراری', failed: 'ناموفق', missing: 'پیدا نشد', rejected: 'رد شده', old: 'کنار گذاشته', offered: 'پیشنهاد'};
var asked = 0; // each time the panel is drawn the older ones stop looking for news

function agent(kind, box) {
  var song = kind === 'music', mine = ++asked, timer = 0, seen = '', all = null, picked = {}, otherPicked = {}, otherQuery = '', group = 'done', sheet = 1;
  var state = h('div.imu-line'), waits = h('div'), sources = h('div.imu-list'), others = h('div');
  fill(box, h('div.imu-agent', {}, state, waits,
    h('div.imu-line.spread', {}, h('h5.imu-sub', {}, 'منابع'), button('+ منبع تازه', function () { editSource(null); }, 'g')), sources, others));
  if (song && !data) return;
  look();

  /** Asks again by itself while the agent has something to do, as long as this panel is what is shown. */
  function look() {
    return ask('/agent/fetch?kind=' + kind).then(function (fresh) {
      if (mine !== asked || !box.isConnected) return;
      var text = JSON.stringify(fresh);
      all = fresh;
      if (text !== seen) { seen = text; paint(); }
      clearTimeout(timer);
      timer = setTimeout(function () { if (mine === asked && box.isConnected) look(); }, working() ? 5000 : 30000);
    }).catch(function (error) { if (mine === asked && !all) fill(waits, h('div.imu-empty', {}, error.message)); });
  }
  function working() {
    var now = Date.now() / 1000;
    return all.counts['new'] > 0 || all.sources.some(function (one) { return one.enabled && one.next_at <= now; });
  }
  function paint() {
    var silent = Date.now() / 1000 - all.last_run > 600, brain = all.brain || {};
    var aiOn = all.settings.ai !== false;
    var aiLabel = '🧠 هوش مصنوعی' + (aiOn ? (brain.samples ? ' (' + num(brain.samples) + ' نمونه)' : '') : ' (خاموش)');
    fill(state, h('span' + (silent ? '.imu-warn' : ''), {}, silent ? '⚠️ ایجنت ' + (all.last_run ? 'از ' + ago(all.last_run) + ' کار نکرده' : 'هنوز کار نکرده') + '؛ کرون پنل (schedule:run) را بررسی کنید.' : (working() ? '⏳ ایجنت مشغول کار است…' : '✓ ایجنت آماده است؛ آخرین بررسی ' + ago(all.last_run))),
      button(aiLabel, function () { editBrain(); }, 'l'),
      button('مدل محلی', manageModel, 'l'),
      toggle('خبر در تلگرام', all.settings.notify, function (on, input) { ask('/agent/settings', {notify: on}).catch(function (error) { input.checked = !on; trouble(error); }); }));
    paintWaiting();
    fill(sources, all.sources.map(sourceRow), !all.sources.length && h('div.imu-empty', {}, song
      ? 'نشانی یک سایت، یک صفحه از آهنگ‌های تازه یا فهرستی از نام آهنگ‌ها را بدهید؛ ایجنت بقیه‌اش را انجام می‌دهد.'
      : 'نشانی صفحهٔ یک برنامه، فهرستی از برنامه‌ها یا یک پروژهٔ گیت‌هاب را بدهید؛ ایجنت دانلود می‌کند و نسخه‌های تازه را خودش پیدا می‌کند.'));
    paintOthers();
  }
  function manageModel() {
    var body = h('div', {}, 'در حال بررسی منابع سرور…'), timer, seq = 0, choice = 'auto', initialized = false;
    dialog('مدل محلی Qwen3', body, [['بستن']]);
    function update(action, model) {
      var mine = ++seq;
      clearTimeout(timer);
      return ask('/agent/model', action ? {action: action, model: model} : undefined).then(function (s) {
        if (mine !== seq || !body.isConnected) return;
        var r = s.resources, current = s.models.find(function (m) { return m.id === s.id; });
        if (!initialized && current && s.state === 'error') choice = current.id;
        initialized = true;
        var repair = s.state === 'error' && !s.runtime && current && current.stored;
        var titles = {off: 'خاموش', queued: 'در صف نصب', downloading: 'در حال دانلود و بررسی فایل‌ها', testing: 'در حال آزمون مدل', ready: 'آمادهٔ استفاده', error: 'خطا', removing: 'در صف حذف'};
        var info = h('div.imu-brain-box', {role: 'status'},
          h('b', {}, bits([s.id && 'Qwen3 ' + s.id, titles[s.state]])),
          s.state === 'downloading' && h('div', {}, h('progress', {style: 'width:100%', max: s.total, value: s.bytes}), size(s.bytes) + ' از ' + size(s.total)),
          s.busy && h('div', {}, 'زمان‌بند پنل هر دقیقه صف را بررسی می‌کند. می‌توانید این پنجره را ببندید.'),
          s.busy && Date.now() / 1000 - s.updated > 300 && h('div.imu-warn', {}, 'وضعیت به‌روز نشده است. اجرای schedule:run را بررسی کنید.'),
          repair && h('div', {}, 'مدل موجود است. برای نصب موتور سازگار با دبیان ۱۱، همان مدل را بررسی و فعال کنید. فایل سالم دوباره دانلود نمی‌شود.'),
          !repair && s.message && h('div.imu-warn', {}, s.message),
          s.inference && s.inference.time && h('div' + (s.inference.ok ? '' : '.imu-warn'), {},
            (s.inference.ok ? 'آخرین اجرای موفق مدل ' : 'آخرین اجرا ناموفق بود، پردازش سبک ادامه دارد · ') + ago(s.inference.time)),
          s.inference && s.inference.reason && h('div.imu-warn', {}, s.inference.reason),
          !s.ai && h('div.imu-warn', {}, 'برای استفاده از مدل، هوش مصنوعی سبک را در تنظیمات ایجنت روشن کنید.'),
          s.state === 'ready' && current && r.available < current.min_free && h('div.imu-warn', {}, 'تا آزاد شدن حافظه، فقط پردازش سبک فعال است.'));
        var choices = [['auto', s.recommended ? 'انتخاب خودکار · Qwen3 ' + s.recommended : 'حافظه یا فضای خالی کافی نیست']];
        s.models.forEach(function (m) { choices.push([m.id, 'Qwen3 ' + m.id + ' · ' + size(m.size) + (m.stored ? ' · دریافت شده' : '') + (!m.fits ? ' · منابع ناکافی' : '')]); });
        var picker = select(choices, choice, function (id) { choice = id; details(); });
        s.models.forEach(function (m, i) { picker.options[i + 1].disabled = !m.fits; });
        var detail = h('div.imu-text');
        var install = button('دانلود و فعال‌سازی', function (e) {
          busy(e, function () { return update('install', choice); });
        }, 'g');
        function details() {
          var m = s.models.find(function (item) { return item.id === (choice === 'auto' ? s.recommended : choice); });
          install.disabled = !m || !m.fits;
          install.textContent = m && m.stored ? 'بررسی و فعال‌سازی' : 'دانلود و فعال‌سازی';
          fill(detail, m && bits(['حجم مدل ' + size(m.size), 'حداقل رم کل ' + size(m.min_ram), 'حداقل رم آزاد ' + size(m.min_free)]));
        }
        details();
        fill(body, info,
          h('p.imu-text', {}, 'مدل در انتخاب بین نتایج نزدیک، گزینش توضیحات برنامه و تشخیص دستهٔ نامشخص موسیقی کمک می‌کند. مدل پس از پاسخ از حافظه خارج می‌شود.'),
          h('div.imu-line', {}, bits([r.os, r.arch, s.runtime, num(r.threads) + ' رشتهٔ پردازشی'])),
          h('div.imu-line', {}, bits([r.ram ? 'رم آزاد ' + (r.available ? size(r.available) : '۰') + ' از ' + size(r.ram) : 'رم قابل تشخیص نیست',
            r.disk ? 'دیسک آزاد ' + size(r.disk) : 'فضای دیسک در دسترس نیست'])),
          !s.supported && h('p.imu-warn', {}, 'این ترکیب سیستم‌عامل و معماری برای موتور محلی پشتیبانی نمی‌شود. پردازش سبک ادامه دارد.'),
          s.supported && !s.recommended && h('p.imu-warn', {}, 'رم یا دیسک کافی تشخیص داده نشد. منابع پیش از نصب و رم آزاد پیش از هر اجرا بررسی می‌شود.'),
          !s.busy && s.supported && [field('اندازهٔ مدل', picker, 'موتور قابل‌حمل llamafile از GitHub و مدل از Hugging Face دریافت می‌شود. داده‌های ایجنت روی سرور شما می‌ماند.'), detail],
          h('div.imu-line', {style: 'margin-top:12px'},
            !s.busy && s.supported && install,
            s.state !== 'off' && s.state !== 'removing' && button(s.busy ? 'توقف' : 'غیرفعال‌سازی', function (e) { busy(e, function () { return update('disable'); }); }, 'l'),
            !s.busy && (s.id || s.models.some(function (m) { return m.stored; })) && button('حذف فایل‌ها', function () {
              sure('همهٔ مدل‌های دانلودشده و موتور محلی حذف شوند؟ حافظهٔ یادگیری ایجنت‌ها باقی می‌ماند.', 'حذف', function () { return update('remove'); });
            }, 'r')));
        timer = setTimeout(function refresh() {
          if (!body.isConnected) return;
          if (!s.busy && body.contains(document.activeElement)) { timer = setTimeout(refresh, 5000); return; }
          update().catch(trouble);
        }, s.busy ? 4000 : 30000);
      });
    }
    update().catch(function (e) { fill(body, h('p.imu-warn', {}, e.message)); });
  }
  function editBrain() {
    var brain = all.brain || {}, s = all.settings || {};
    var ai = toggle('هوش مصنوعی سبک روشن باشد', s.ai !== false, null, 'امتیازدهی هوشمند، یادگیری سلیقه، استخراج خودکار متن آهنگ و توضیحات تمیز، انتخاب هوشمند کاور/آیکون، حذف لوگوی تکراری سایت‌ها و جست‌وجوی هوشمند کم‌مصرف.');
    var learn = toggle('یادگیری خودکار از تأیید و رد شما', s.ai_learn !== false, null, 'هر تأیید یا رد شما مدل محلی را دقیق‌تر می‌کند؛ بدون نیاز به سرویس خارجی یا سخت‌افزار قوی.');
    var minScore = h('input', {type: 'number', min: '0', max: '95', value: String(s.ai_min_score != null ? s.ai_min_score : 65)});
    var favs = (brain.favorites || []), avoid = (brain.avoided || []);
    var stats = h('div.imu-brain-box', {},
      h('div', {}, 'تجربهٔ یادگرفته‌شده: ', h('b', {}, num(brain.samples || 0)), ' تصمیم (', num(brain.accepted || 0), ' تأیید · ', num(brain.refused || 0), ' رد)', song && brain.sections_learned ? ' · ' + num(brain.sections_learned) + ' الگوی بخش' : '', brain.logos_blocked ? ' · ' + num(brain.logos_blocked) + ' لوگوی سایت مسدودشده' : ''),
      favs.length > 0 && h('div.imu-tags', {}, h('span', {}, 'علاقه‌مندی‌ها:'), favs.map(function (w) { return h('i.imu-ai.hi', {}, w); })),
      avoid.length > 0 && h('div.imu-tags', {}, h('span', {}, 'کم‌اولویت‌ها:'), avoid.map(function (w) { return h('i.imu-ai.lo', {}, w); })));
    dialog('🧠 هوش مصنوعی سبک (' + (song ? 'موزیک' : 'برنامه‌ها') + ')', h('div', {},
      ai, learn,
      field('حداقل امتیاز برای انتشار خودکار (۰ تا ۹۵)', minScore, 'در منابع با انتشار خودکار، موارد با امتیاز کمتر از این عدد منتظر تأیید شما می‌مانند.'),
      stats), [
      ['ذخیره', function (d) {
        var score = minScore.value === '' ? 65 : Number(minScore.value);
        if (isNaN(score)) score = 65;
        return ask('/agent/settings', {ai: ai.input.checked, ai_learn: learn.input.checked, ai_min_score: Math.max(0, Math.min(95, Math.round(score)))}).then(function () { d.close(); say('تنظیمات هوش مصنوعی ذخیره شد'); return again(); });
      }, 'g'],
      (brain.samples > 0 || brain.logos_blocked > 0) && ['بازنشانی حافظه', function (d) {
        sure('حافظهٔ یادگیری هوش مصنوعی این بخش پاک شود؟ تنظیمات منابع تغییر نمی‌کند.', 'پاک کن', function () {
          return ask('/agent/settings', {reset_brain: kind}).then(function () { d.close(); say('حافظهٔ هوش مصنوعی بازنشانی شد'); return again(); });
        });
      }, 'r']
    ].filter(Boolean));
  }
  function brainPill(one) {
    var b = one && one.brain;
    if (!b || typeof b.score !== 'number') return null;
    var cls = b.score >= 75 ? '.hi' : b.score >= 45 ? '.mid' : '.lo';
    return h('i.imu-ai' + cls, {title: (b.reasons || []).join(' · ')}, '🧠 ' + num(b.score) + '٪');
  }
  function brainWhy(one) {
    var b = one && one.brain;
    return b && b.reasons && b.reasons.length ? h('span.imu-ai-why', {}, '🧠 ' + b.reasons.join(' · ')) : null;
  }

  // What waits for an answer.
  function paintWaiting() {
    var items = all.waiting, total = (all.counts.waiting || 0) + (all.counts.offered || 0);
    if (song) badge(total);
    var chosen = items.filter(function (one) { return picked[one.id]; }), some = chosen.length ? chosen : items, ids = some.map(function (one) { return one.id; });
    fill(waits, items.length > 0 && h('div.imu-wait', {}, h('div.imu-line.spread', {}, h('h5.imu-sub', {}, 'منتظر شما (' + num(total) + ')'), h('div', {},
      button((song ? 'انتشار ' : 'تأیید ') + (chosen.length ? num(chosen.length) + ' انتخاب‌شده' : 'همه'), function (e) {
        if (chosen.length || ids.length <= 5) return busy(e, function () { return accept(ids); });
        sure(song ? 'این ' + num(ids.length) + ' آهنگ منتشر شوند؟' : 'این ' + num(ids.length) + ' برنامه در فروشگاه گذاشته شوند؟ آن‌هایی که هنوز دانلود نشده‌اند اول دانلود می‌شوند.', song ? 'انتشار همه' : 'تأیید همه', function () { return accept(ids); });
      }, 'g'),
      button('رد ' + (chosen.length ? num(chosen.length) + ' انتخاب‌شده' : 'همه'), function () {
        if (chosen.length) return refuse(ids).catch(trouble);
        sure('همهٔ ' + num(ids.length) + ' مورد رد شوند؟ دیگر پیشنهاد نمی‌شوند.', 'رد همه', function () { return refuse(ids); });
      }, 'l'))),
      h('div.imu-list', {}, items.map(function (one) { return song ? songItem(one) : appItem(one); }))));
    marks();
  }
  function accept(ids, more) { return ask('/agent/item/accept', Object.assign({ids: ids}, more || {})).then(function (n) { picked = {}; say(num(n) + ' مورد تأیید شد'); return again(); }); }
  function refuse(ids) { return ask('/agent/item/refuse', {ids: ids}).then(function (n) { picked = {}; say(num(n) + ' مورد رد شد'); return again(); }); }
  function again() {
    seen = '';
    return Promise.all([look(), song ? ask('/music/fetch').then(function (fresh) { data = fresh; }) : null]);
  }
  function pick(one) {
    return h('input', {type: 'checkbox', checked: !!picked[one.id], 'aria-label': 'انتخاب ' + one.name, onchange: function (event) { if (event.target.checked) picked[one.id] = true; else delete picked[one.id]; paintWaiting(); }});
  }
  function answers(one, more) {
    return h('div.imu-acts', {}, more, button(one.state === 'offered' ? 'بیاور' : song ? 'انتشار' : 'تأیید', function (e) { busy(e, function () { return accept([one.id]); }); }, 'g'),
      button('رد', function (e) { busy(e, function () { return refuse([one.id]); }); }, 'l'));
  }
  function songItem(one) {
    var track = one.track;
    if (!track) return h('div.imu-row', {}, pick(one), h('div.imu-name', {}, h('b', {}, one.name), brainWhy(one)), h('div.imu-tags', {}, brainPill(one)), answers(one));
    return h('div.imu-row', {'data-item': String(one.id)}, pick(one), cover(track),
      h('div.imu-name', {}, h('b', {}, track.title), h('span', {}, bits([track.artist || 'خواننده نامشخص', length(track.duration), track.bitrate && num(track.bitrate) + ' kbps'])), brainWhy(one), one.note && h('em.imu-warn', {}, one.note)),
      h('div.imu-tags', {}, (track.external || track.stream_url) && h('i.imu-ai.hi', {}, '🌐 پخش آنلاین'), brainPill(one), track.sections.map(function (id) { var s = data && section(id); return s && h('i', {}, s.name); }), !track.sections.length && h('i.off', {}, 'بدون بخش'), link(one.url, 'صفحهٔ آهنگ')),
      answers(one, button('ویرایش', function () { editSong(track, function () { again(); }); }, 'l')));
  }
  function appItem(one) {
    var app = one.app, facts = [];
    if (app) facts = [app.version ? 'نسخهٔ ' + app.version : '', size(app.size), one.platform === 'android' && app.needs ? 'اندروید ' + (ANDROID[app.needs] || 'API ' + num(app.needs)) + ' به بالا' : '', app.runs.length ? app.runs.join('، ') : ''];
    return h('div.imu-row.app', {'data-item': String(one.id)}, pick(one), h('div.imu-tile', {}, one.picture ? h('img', {src: one.picture, alt: '', loading: 'lazy', referrerpolicy: 'no-referrer', onerror: function (event) { event.target.replaceWith('📦'); }}) : '📦'),
      h('div.imu-name', {}, h('b', {}, one.name), h('span', {}, bits([PLATFORMS[one.platform]].concat(facts))), brainWhy(one),
        one.replaces && h('span', {}, 'جای نسخهٔ ' + one.replaces + ' را می‌گیرد'), one.note && h('em.imu-warn', {}, one.note),
        app && h('details', {}, h('summary', {}, 'مشخصات فایل'), h('div.imu-facts', {}, app.package && h('div', {}, 'شناسه: ', h('code', {}, app.package)), h('div', {}, 'امضا: ', h('code', {}, app.signer ? app.signer.slice(0, 60) : 'ندارد')),
          h('div', {}, 'SHA-256: ', h('code', {}, app.hash)), h('div', {}, link(app.address, 'دانلود و آزمایش فایل'), ' · ', link('https://www.virustotal.com/gui/file/' + app.hash, 'جست‌وجو در VirusTotal'))))),
      h('div.imu-tags', {}, app && app.external && h('i.imu-ai.hi', {}, '🌐 لینک مستقیم'), brainPill(one), link(one.url, 'صفحهٔ برنامه')),
      answers(one, app && button('ویرایش و تأیید', function () { editApp(one); }, 'l')));
  }
  function editApp(one) {
    var origVer = (one.app && one.app.version) ? String(one.app.version) : '';
    var name = h('input', {value: one.name, maxlength: '120'});
    var ver = h('input', {value: origVer, maxlength: '32', style: 'direction:ltr', placeholder: 'مثلاً 2.4.1'});
    var about = h('textarea', {rows: '3', maxlength: '300'}, one.about || '');
    dialog('ویرایش و تأیید', h('div', {}, field('نام در فروشگاه', name), field('نسخه در فروشگاه', ver), field('توضیح کوتاه', about)), [['تأیید', function (d) {
      var payload = {name: name.value, description: about.value};
      if (ver.value.trim() !== origVer) payload.version = ver.value.trim();
      return accept([one.id], payload).then(d.close);
    }, 'g']]);
  }

  // Where it looks.
  function sourceRow(one) {
    var last = one.last, counts = one.counts, seconds = one.next_at - Date.now() / 1000, health = one.health || {}, opts = one.options || {};
    var told = [one.auto ? 'انتشار خودکار' : 'با تأیید شما', (EVERY.filter(function (e) { return e[0] === one.every; })[0] || [0, 'هر ' + num(one.every) + ' دقیقه'])[1], one.per_day ? 'روزی ' + num(one.per_day) + ' مورد' : 'بی‌حد'];
    return h('div.imu-row' + (one.enabled ? '' : '.hidden'), {'data-source': String(one.id)}, h('div.imu-tile', {}, one.address ? '🌐' : '📝'),
      h('div.imu-name', {}, h('b', {}, one.name), one.address && h('span.ltr', {}, readable(one.address)), h('span', {}, bits(told)),
        last && last.trouble ? h('em.imu-warn', {}, last.trouble + ' (' + ago(last.at) + ')') : h('span', {}, !one.enabled ? 'خاموش' : seconds <= 0 ? 'همین حالا نوبت آن است' : last ? 'آخرین نگاه ' + ago(last.at) + '؛ ' + (last['new'] ? num(last['new']) + ' مورد تازه' : 'چیز تازه‌ای نبود') : '')),
      h('div.imu-tags', {}, opts.link_only && h('i.imu-ai.hi', {}, song ? '🌐 پخش آنلاین' : '🌐 لینک مستقیم'), health.quiet >= 3 && h('i.imu-ai.mid', {}, 'بازهٔ هوشمند'), ['added', 'waiting', 'offered', 'new', 'failed', 'missing'].map(function (key) { return counts[key] ? h('i' + (key === 'failed' ? '.off' : ''), {}, num(counts[key]) + ' ' + STATES[key]) : null; })),
      h('div.imu-acts', {}, one.enabled && button('اکنون نگاه کن', function (e) { busy(e, function () { return ask('/agent/source/run', {id: one.id}).then(function () { say('تا یک دقیقهٔ دیگر شروع می‌کند'); return again(); }); }); }, 'l'),
        button('ویرایش', function () { editSource(one); }, 'l'),
        button('حذف', function () { sure('منبع «' + one.name + '» حذف شود؟ آنچه اضافه شده می‌ماند و آنچه منتظر تأیید است می‌رود.' + (song ? '' : ' نسخه‌های تازهٔ برنامه‌هایش هم دیگر دنبال نمی‌شود.'), 'حذف', function () { return ask('/agent/source/drop', {id: one.id}).then(again); }); }, 'r')));
  }
  function readable(address) { try { return decodeURI(address); } catch (e) { return address; } }
  function editSource(one) {
    var options = one ? one.options : {};
    var address = h('input', {value: one && one.address || '', placeholder: song ? 'https://example.com/new-songs' : 'https://example.com/app/telegram', style: 'direction:ltr'}), report = h('div.imu-report');
    var wanted = h('textarea', {rows: '4', placeholder: song ? 'خواننده – نام آهنگ\nhttps://example.com/song.mp3' : 'نام برنامه\nhttps://github.com/2dust/v2rayNG'}, one && one.wanted || '');
    var name = h('input', {value: one ? one.name : '', placeholder: 'خودش نام سایت را می‌گذارد', maxlength: '120'});
    var every = select(EVERY.concat(one && !EVERY.some(function (e) { return e[0] === one.every; }) ? [[one.every, 'هر ' + num(one.every) + ' دقیقه']] : []), one ? one.every : song ? 360 : 1440);
    var most = h('input', {type: 'number', min: '0', max: '500', value: String(one ? one.per_day : 10)});
    var auto = toggle('انتشار خودکار، بدون تأیید من', one && one.auto, null, song ? 'آهنگی که نام یا خواننده‌اش نامشخص یا امتیازش پایین باشد باز هم منتظر شما می‌ماند.' : 'اندروید: نسخهٔ تازه با امضای یکسان همیشه خودش جایگزین می‌شود؛ امضای متفاوت همیشه منتظر شما می‌ماند.');
    var on = toggle('روشن', one ? one.enabled : true), search = toggle('نام‌های فهرست را در این سایت جست‌وجو کن', options.search !== false);
    var inside = song && chips(sectionOptions(), options.sections);
    var quality = song && select([[128, '۱۲۸ (کم‌حجم‌تر)'], [320, '۳۲۰ (باکیفیت‌تر)'], [0, 'بهترین کیفیت موجود (خودکار)']], options.quality != null ? options.quality : 128);
    var old = song && toggle('آهنگ‌های قدیمی سایت را هم کم‌کم بیاور', options.old);
    var platforms = !song && chips(Object.keys(PLATFORMS).map(function (key) { return [key, PLATFORMS[key]]; }), options.platforms || Object.keys(PLATFORMS));

    // Advanced smart filters & AI parameters
    var inc = h('input', {value: options.include || '', placeholder: song ? 'مثلاً: محسن چاوشی، پاپ' : 'مثلاً: تلگرام، واتساپ، فیلترشکن', maxlength: '500'});
    var exc = h('input', {value: options.exclude || '', placeholder: song ? 'مثلاً: مداحی، ریمیکس، دمو' : 'مثلاً: بازی، گیم، بتا', maxlength: '500'});
    var minScore = h('input', {type: 'number', min: '0', max: '95', value: String(options.min_score || 0)});
    var maxAge = h('input', {type: 'number', min: '0', max: '3650', value: String(options.max_age_days || 0)});
    var linkOnly = toggle(song ? '🌐 پخش آنلاین بدون بارگذاری روی سرور (فقط لینک پخش)' : '🌐 لینک مستقیم بدون ذخیره فایل نصبی روی سرور', !!options.link_only, null,
      song ? 'فایل صوتی روی سرور شما ذخیره نمی‌شود و مستقیماً از لینک سایت مبدا پخش می‌شود.' : 'فایل نصبی روی سرور شما ذخیره نمی‌شود؛ لینک مستقیم سایت مبدا به همراه نسخهٔ جدید در فروشگاه ثبت می‌شود.');
    var lang = song && select([['any', 'همه زبان‌ها'], ['fa', 'فقط فارسی'], ['foreign', 'فقط خارجی']], options.lang || 'any');
    var minDur = song && h('input', {type: 'number', min: '15', max: '600', value: String(options.min_duration || 45)});
    var maxDur = song && h('input', {type: 'number', min: '0', max: '7200', value: String(options.max_duration || 0)});
    var minBitrate = song && select([[0, 'بدون محدودیت'], [96, '۹۶ kbps'], [128, '۱۲۸ kbps'], [192, '۱۹۲ kbps'], [256, '۲۵۶ kbps'], [320, '۳۲۰ kbps']], options.min_bitrate || 0);
    var skipRemix = song && toggle('ریمیکس، کاور و اجرای زنده را رد کن', !!options.skip_remix);
    var fetchLyrics = song && toggle('استخراج خودکار متن آهنگ از صفحه', options.fetch_lyrics !== false);
    var preferPersian = song && toggle('ترجیح نام فارسی صفحه نسبت به تگ انگلیسی فایل', options.prefer_persian !== false);
    var maxMb = !song && h('input', {type: 'number', min: '5', max: '1024', value: String(options.max_mb || 400)});
    var preferArch = !song && select([['universal', 'همگانی (Universal)'], ['arm64-v8a', '۶۴ بیتی (arm64-v8a)'], ['armeabi-v7a', '۳۲ بیتی (armeabi-v7a)']], options.prefer_arch || 'universal');
    var reqSigned = !song && toggle('فقط فایل‌های دارای امضای دیجیتال را قبول کن', !!options.require_signed);
    var allowBeta = !song && toggle('نسخه‌های آزمایشی (Beta / Pre-release) را هم بگیر', !!options.allow_beta);
    var keepBuilds = !song && toggle('نسخهٔ جداگانهٔ پردازنده‌ها (arm64 / v7a) را هم نگه دار', options.keep_builds !== false);
    var fallbackSearch = !song && toggle('جست‌وجوی جایگزین خودکار در سایر منابع (اگر صفحه فایل APK مستقل نداشت)', options.fallback_search !== false, null,
      'مثلاً اگر صفحهٔ برنامه در فارسروید فقط XAPK داشت، به‌صورت خودکار از APKPure یا APKMirror فایل APK مستقل را پیدا می‌کند.');
    var allowMod = !song && toggle('پذیرش نسخهٔ پچ/آنلاک/مود در صورت نبود نسخهٔ اصلی (همیشه با تأیید ادمین)', !!options.allow_mod, null,
      'فایل اصلی همیشه اولویت دارد و نسخهٔ پچ/مود هرگز بدون تأیید دستی شما منتشر نمی‌شود.');

    var hasAdv = !!(options.include || options.exclude || options.min_score || options.link_only || options.max_age_days || (song
      ? ((options.lang && options.lang !== 'any') || (options.min_duration && options.min_duration !== 45) || options.max_duration || options.min_bitrate || options.skip_remix || options.fetch_lyrics === false || options.prefer_persian === false)
      : ((options.max_mb && options.max_mb !== 400) || (options.prefer_arch && options.prefer_arch !== 'universal') || options.require_signed || options.allow_beta || options.keep_builds === false || options.fallback_search === false || options.allow_mod)));
    var adv = h('details.imu-adv', hasAdv ? {open: ''} : {},
      h('summary', {}, '⚙️ فیلترهای هوشمند و پارامترهای پیشرفته'),
      linkOnly,
      h('div.imu-grid', {}, field('کلمات اجباری (جداشده با ویرگول)', inc), field('کلمات ممنوعه', exc)),
      song ? h('div', {},
        h('div.imu-grid', {}, field('زبان آهنگ', lang), field('حداقل کیفیت (kbps)', minBitrate), field('حداقل مدت (ثانیه)', minDur), field('حداکثر مدت (ثانیه؛ ۰ نامحدود)', maxDur), field('حداقل امتیاز هوش مصنوعی (۰=پیش‌فرض)', minScore), field('حداکثر سن مطالب (روز؛ ۰ نامحدود)', maxAge)),
        skipRemix, fetchLyrics, preferPersian)
      : h('div', {},
        h('div.imu-grid', {}, field('حداکثر حجم فایل (مگابایت)', maxMb), field('معماری ترجیحی اندروید', preferArch), field('حداقل امتیاز هوش مصنوعی (۰=پیش‌فرض)', minScore), field('حداکثر سن مطالب (روز؛ ۰ نامحدود)', maxAge)),
        reqSigned, allowBeta, keepBuilds, fallbackSearch, allowMod));

    function chosen() {
      var intOf = function (el, fallback) { var n = el.value === '' ? fallback : Number(el.value); return isNaN(n) ? fallback : Math.round(n); };
      var out = song
        ? {sections: inside.value(), quality: intOf(quality, 128), old: old.input.checked, search: search.input.checked}
        : {platforms: platforms.value(), search: search.input.checked};
      var ms = intOf(minScore, 0), ma = intOf(maxAge, 0);
      if (inc.value.trim() !== '' || options.include) out.include = inc.value.trim();
      if (exc.value.trim() !== '' || options.exclude) out.exclude = exc.value.trim();
      if (ms > 0 || options.min_score) out.min_score = ms;
      if (ma > 0 || options.max_age_days) out.max_age_days = ma;
      if (linkOnly.input.checked || options.link_only) out.link_only = linkOnly.input.checked;
      if (song) {
        var dMin = intOf(minDur, 45), dMax = intOf(maxDur, 0), bMin = intOf(minBitrate, 0);
        if (lang.value !== 'any' || (options.lang && options.lang !== 'any')) out.lang = lang.value;
        if (dMin !== 45 || (options.min_duration && options.min_duration !== 45)) out.min_duration = dMin;
        if (dMax > 0 || options.max_duration) out.max_duration = dMax;
        if (bMin > 0 || options.min_bitrate) out.min_bitrate = bMin;
        if (skipRemix.input.checked || options.skip_remix) out.skip_remix = skipRemix.input.checked;
        if (!fetchLyrics.input.checked || options.fetch_lyrics === false) out.fetch_lyrics = fetchLyrics.input.checked;
        if (!preferPersian.input.checked || options.prefer_persian === false) out.prefer_persian = preferPersian.input.checked;
      } else {
        var mb = intOf(maxMb, 400);
        if (mb !== 400 || (options.max_mb && options.max_mb !== 400)) out.max_mb = mb;
        if (preferArch.value !== 'universal' || (options.prefer_arch && options.prefer_arch !== 'universal')) out.prefer_arch = preferArch.value;
        if (reqSigned.input.checked || options.require_signed) out.require_signed = reqSigned.input.checked;
        if (allowBeta.input.checked || options.allow_beta) out.allow_beta = allowBeta.input.checked;
        if (!keepBuilds.input.checked || options.keep_builds === false) out.keep_builds = keepBuilds.input.checked;
        if (!fallbackSearch.input.checked || options.fallback_search === false) out.fallback_search = fallbackSearch.input.checked;
        if (allowMod.input.checked || options.allow_mod) out.allow_mod = allowMod.input.checked;
      }
      return out;
    }
    var test = button('آزمایش', function (e) {
      fill(report, 'در حال خواندن سایت… تا یک دقیقه طول می‌کشد.');
      busy(e, function () {
        return ask('/agent/source/test', {kind: kind, address: address.value, options: chosen()}).then(function (got) {
          fill(report, got.found ? [h('b', {}, '✓ ' + num(got.found) + (song ? ' آهنگ' : ' برنامه') + ' پیدا شد'), got.names.length > 0 && h('div', {}, got.names.join('، ') + (got.found > got.names.length ? ' و …' : ''))] : h('span.imu-warn', {}, 'چیزی پیدا نشد؛ نشانی صفحه‌ای را بدهید که فهرست ' + (song ? 'آهنگ‌ها' : 'برنامه‌ها') + ' در آن است.'));
        }, function (error) { fill(report, h('span.imu-warn', {}, error.message)); });
      });
    }, 'l');
    dialog(one ? 'ویرایش منبع' : 'منبع تازه', h('div', {},
      field(song ? 'نشانی سایت، صفحه یا فهرست پخش' : 'نشانی صفحهٔ برنامه، فهرست برنامه‌ها یا پروژهٔ گیت‌هاب', address), h('div.imu-line', {}, test, report),
      field('فهرست خودتان (اختیاری)', wanted, song ? 'هر خط یک آهنگ یا یک نشانی؛ نام‌ها در سایت‌هایی که معرفی کرده‌اید جست‌وجو می‌شوند.' : 'هر خط یک برنامه یا یک نشانی؛ نام‌ها در سایت‌هایی که معرفی کرده‌اید جست‌وجو می‌شوند.'),
      h('div.imu-grid', {}, field('نام منبع', name), field('هر چند وقت نگاه کند', every), field('حداکثر مورد تازه در روز', most, 'صفر یعنی بی‌حد'), song && field('کیفیت', quality)),
      song && data.sections.length > 0 && h('div.imu-field', {}, h('span', {}, 'بخش'), inside, h('small', {}, 'اگر چیزی انتخاب نکنید، خود ایجنت و هوش مصنوعی از روی سبک، خواننده و انتخاب‌های قبلی بخش مناسب را پیدا می‌کنند.')),
      !song && h('div.imu-field', {}, h('span', {}, 'برای'), platforms), auto, old, search, on, adv), [['ذخیره', function (d) {
      return ask('/agent/source/save', Object.assign({kind: kind, address: address.value, wanted: wanted.value, name: name.value, every: Number(every.value), per_day: most.value, auto: auto.input.checked, enabled: on.input.checked, options: chosen()}, one ? {id: one.id} : {}))
        .then(function () { d.close(); say(one ? 'ذخیره شد' : 'اضافه شد؛ تا یک دقیقهٔ دیگر شروع می‌کند'); return again(); });
    }, 'g']], true);
  }

  // What became of everything else (including manual add for skipped/old/over-quota items).
  function paintOthers() {
    var counts = all.counts, of = function (keys) { return keys.reduce(function (sum, key) { return sum + (counts[key] || 0); }, 0); };
    var groups = [['done', 'اضافه‌شده', of(['added'])], ['trouble', 'مشکل‌دار', of(['failed', 'missing'])], ['left', 'کنار گذاشته', of(['duplicate', 'old', 'rejected'])]];
    if (!groups.some(function (one) { return one[2]; })) return fill(others);
    if (!groups.some(function (one) { return one[0] === group && one[2]; })) { group = groups.filter(function (one) { return one[2]; })[0][0]; otherPicked = {}; otherQuery = ''; }
    var tools = h('div'), bulk = h('div.imu-bulk'), list = h('div.imu-list.quiet', {}, h('div.imu-empty', {}, 'در حال بارگذاری…')), foot = h('div.imu-more');
    var searchTimer = 0;
    if (group === 'left') {
      fill(tools, h('div.imu-line.tools', {},
        h('span', {}, 'موارد کنارگذاشته‌شده (از قبل در سایت بوده یا بیشتر از سقف روزانه) را می‌توانید دستی اضافه کنید:'),
        h('input', {type: 'search', placeholder: 'جست‌وجو در کنارگذاشته‌ها…', value: otherQuery, oninput: function (event) {
          otherQuery = event.target.value; sheet = 1;
          clearTimeout(searchTimer); searchTimer = setTimeout(loadOtherPage, 250);
        }})));
    }
    fill(others, h('div.imu-tabs.inner', {}, groups.map(function (one) { return h('button.imu-tab' + (one[0] === group ? '.on' : ''), {type: 'button', onclick: function () { group = one[0]; sheet = 1; otherPicked = {}; otherQuery = ''; paintOthers(); }}, one[1] + ' (' + num(one[2]) + ')'); })), tools, bulk, list, foot);

    function bringManual(ids, publishNow) {
      var payload = publishNow ? {ids: ids, publish: true} : {ids: ids};
      return ask('/agent/item/again', payload).then(function (n) {
        otherPicked = {};
        say(publishNow ? num(n) + ' مورد برای افزودن و انتشار فوری در صف قرار گرفت' : (group === 'left' ? num(n) + ' مورد برای افزودن دستی در صف قرار گرفت' : 'تا یک دقیقهٔ دیگر دوباره امتحان می‌شود'));
        return again();
      });
    }

    function loadOtherPage() {
      var qs = '/agent/items?kind=' + kind + '&state=' + group + '&size=25&page=' + sheet + (otherQuery.trim() ? '&q=' + encodeURIComponent(otherQuery.trim()) : '');
      ask(qs).then(function (got) {
        if (!list.isConnected) return;
        function drawOtherRows() {
          var selectable = group !== 'done';
          var chosen = got.items.filter(function (one) { return otherPicked[one.id]; }).map(function (one) { return one.id; });
          fill(bulk, selectable && chosen.length > 0 && h('div', {},
            h('b', {}, num(chosen.length) + ' مورد انتخاب شده'),
            button('افزودن دستی انتخاب‌شده‌ها', function (e) { busy(e, function () { return bringManual(chosen, false); }); }, 'g'),
            button('افزودن و انتشار فوری', function (e) { busy(e, function () { return bringManual(chosen, true); }); }, 'l'),
            button('هیچ‌کدام', function () { otherPicked = {}; drawOtherRows(); }, 'l')));
          var allChecked = got.items.length > 0 && got.items.every(function (one) { return otherPicked[one.id]; });
          fill(list,
            selectable && got.items.length > 1 && h('div.imu-count', {},
              h('label', {}, h('input', {type: 'checkbox', checked: allChecked, onchange: function (event) {
                got.items.forEach(function (one) { if (event.target.checked) otherPicked[one.id] = true; else delete otherPicked[one.id]; });
                drawOtherRows();
              }}), ' انتخاب همهٔ این صفحه (' + num(got.items.length) + ' مورد)')),
            got.items.map(function (one) {
              var name = one.track ? one.track.title + (one.track.artist ? ' – ' + one.track.artist : '') : one.name;
              return h('div.imu-row.small', {'data-other-item': String(one.id)},
                selectable && h('input', {type: 'checkbox', checked: !!otherPicked[one.id], 'aria-label': 'انتخاب ' + name, onchange: function (event) {
                  if (event.target.checked) otherPicked[one.id] = true; else delete otherPicked[one.id];
                  drawOtherRows();
                }}),
                h('div.imu-name', {}, h('b', {}, name + (one.platform ? ' (' + PLATFORMS[one.platform].slice(3) + ')' : '')), one.note && h('em.imu-warn', {}, one.note)),
                h('div.imu-tags', {}, (one.track && (one.track.external || one.track.stream_url) || one.app && one.app.external) && h('i.imu-ai.hi', {}, song ? '🌐 پخش آنلاین' : '🌐 لینک مستقیم'), brainPill(one), h('i' + (group === 'done' ? '' : '.off'), {}, STATES[one.state] || one.state), one.app && one.app.version && h('i', {}, one.app.version), h('span', {}, ago(one.at)), link(one.url, 'صفحه')),
                group === 'left'
                  ? h('div.imu-acts', {},
                      button('افزودن دستی', function (e) { busy(e, function () { return bringManual([one.id], false); }); }, 'g'),
                      button('افزودن و انتشار', function (e) { busy(e, function () { return bringManual([one.id], true); }); }, 'l'))
                  : group === 'trouble' && h('div.imu-acts', {}, button('دوباره', function (e) { busy(e, function () { return bringManual([one.id], false); }); }, 'l')));
            }),
            !got.items.length && h('div.imu-empty', {}, 'موردی پیدا نشد.'));
        }
        drawOtherRows();
        var pages = Math.ceil(got.total / 25);
        fill(foot, pages > 1 && [button('قبلی', function () { sheet--; otherPicked = {}; paintOthers(); }, 'l', {disabled: sheet <= 1}), ' ' + num(sheet) + ' از ' + num(pages) + ' ', button('بعدی', function () { sheet++; otherPicked = {}; paintOthers(); }, 'l', {disabled: sheet >= pages})]);
      }).catch(function (error) { fill(list, h('div.imu-empty', {}, error.message)); });
    }
    loadOtherPage();
  }
}
/** For the store page: the agent that brings apps, drawn into [box]. */
window.irboardAppsAgent = function (box) { styles(); agent('app', box); };

// ── Looks ─────────────────────────────────────────────────────────────────

function styles() {
  if (document.getElementById('imu-style')) return;
  document.head.appendChild(h('style', {id: 'imu-style'}, CSS));
}
var CSS = [
  '.imu,.imu-agent,.imu-over,.imu-player,#imu-say{direction:rtl;text-align:right;--p:#6c5ce7;--ink:#2d3142;--soft:#6b7080;--line:#e6e8f0}',
  '.imu{margin-top:20px}.imu-top{background:linear-gradient(135deg,#6c5ce7,#a855f7)}.imu-top .block-title{color:#fff}.imu-state{background:rgba(255,255,255,.25);color:#fff;border-radius:12px;padding:2px 12px;font-size:12px}.imu-state.on{background:#1e9e58}',
  '.imu-lead,.imu-note{font-size:12px;color:var(--soft);margin:0 0 10px}.imu-note{margin:12px 0}.imu-text{color:var(--ink);margin:6px 0 14px}',
  '.imu-tabs{display:flex;gap:2px;border-bottom:1px solid var(--line);margin-bottom:14px;overflow-x:auto}.imu-tabs.inner{margin-top:22px}.imu-tab{padding:10px 14px;border:0;background:none;color:var(--soft);border-bottom:2px solid transparent;white-space:nowrap;font-size:14px}.imu-tab sup{background:#cf3b3b;color:#fff;border-radius:9px;padding:1px 6px;margin-right:4px;font-size:11px;top:-.3em}.imu-tab.on{color:var(--p);border-bottom-color:var(--p);font-weight:600}',
  '.imu-btn{padding:7px 13px;border:0;border-radius:8px;font-size:12.5px;font-weight:600;background:var(--p);color:#fff;margin:2px;white-space:nowrap;line-height:1.5}.imu-btn:hover{filter:brightness(1.07)}.imu-btn:disabled{opacity:.5;cursor:default}.imu-btn.g{background:#1a8a4d}.imu-btn.r{background:#cf3b3b}.imu-btn.l{background:#eef0f6;color:#343a4d}.imu-btn.x{background:none;color:var(--soft);font-size:15px;padding:4px 9px}',
  '.imu-btn,.imu-chip,.imu-tab,.imu-cover{cursor:pointer}.imu-btn:focus-visible,.imu-chip:focus-visible,.imu-tab:focus-visible,.imu-grip:focus-visible,.imu-cover:focus-visible,.imu-icons button:focus-visible{outline:2px solid var(--p);outline-offset:2px}',
  '.imu-line{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:10px 0;font-size:13px;color:var(--soft)}.imu-line.spread{justify-content:space-between}.imu-line b{color:var(--ink)}.imu-line.tools input{flex:1 1 220px}.imu-line.tools select{flex:0 1 auto}',
  '.imu input[type=search],.imu select,.imu-box input:not([type=checkbox]),.imu-box select,.imu-box textarea,.imu-form input:not([type=checkbox]),.imu-form textarea,.imu-agent select{width:100%;padding:8px 10px;border:1px solid #d5d9e6;border-radius:8px;font-size:13px;background:#fff;color:var(--ink)}.imu-line select,.imu-line input[type=search]{width:auto}.imu input:focus,.imu-box input:focus,.imu-box textarea:focus,.imu select:focus,.imu-box select:focus,.imu-form textarea:focus{outline:2px solid #c9c2fb;border-color:var(--p)}',
  '.imu-drop{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;border:2px dashed #cfd3e3;border-radius:12px;padding:18px;background:#fafbff}.imu-drop.over{border-color:var(--p);background:#f3f0ff}.imu-drop b{display:block;color:var(--ink)}.imu-drop small{color:var(--soft)}',
  '.imu-upload{display:grid;grid-template-columns:minmax(0,1fr) 140px 220px;gap:12px;align-items:center;font-size:12.5px;padding:5px 2px;border-bottom:1px solid #f1f2f7}.imu-upload span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;unicode-bidi:plaintext}.imu-upload i{height:6px;border-radius:3px;background:#e4e1fb;overflow:hidden}.imu-upload u{display:block;height:100%;width:0;background:var(--p);transition:width .2s}.imu-upload.done u,.imu-upload.known u{background:#1a8a4d}.imu-upload.failed u{background:#cf3b3b}.imu-upload em{font-style:normal;color:var(--soft)}.imu-upload.failed em{color:#b02a2a}',
  '.imu-count{padding:6px 10px;font-size:12px;color:var(--soft)}.imu-count label{margin:0}.imu-bulk>div{display:flex;flex-wrap:wrap;gap:6px;align-items:center;background:#f3f0ff;border-radius:10px;padding:8px 12px;margin-bottom:8px;font-size:13px;position:sticky;top:0;z-index:2}.imu-bulk select{width:auto}',
  '.imu-row{display:flex;align-items:center;gap:12px;border:1px solid var(--line);border-radius:12px;padding:9px 12px;margin-bottom:8px;background:#fff}.imu-row.small{padding:6px 10px;margin-bottom:5px}.imu-row.hidden{background:#f7f7fa}.imu-row.hidden .imu-name,.imu-row.hidden .imu-cover,.imu-row.hidden .imu-tile{opacity:.6}.imu-row.moving{box-shadow:0 6px 20px rgba(60,50,120,.25);background:#f7f5ff;position:relative;z-index:3}',
  '.imu-name{flex:1 1 180px;min-width:0}.imu-name b,.imu-name>span{display:block;overflow:hidden;text-overflow:ellipsis;unicode-bidi:plaintext;text-align:right}.imu-name b{color:var(--ink);font-size:14px;font-weight:600}.imu-name>span{font-size:12px;color:var(--soft)}.imu-name>span.ltr{direction:ltr;text-align:right;white-space:nowrap}.imu-name em{display:block}',
  '.imu-warn{color:#a04a00;font-size:12px;font-style:normal}.imu-tags{display:flex;flex-wrap:wrap;gap:4px;align-items:center;font-size:12px;color:var(--soft)}.imu-tags i{font-style:normal;background:#eeecfd;color:#4a3fb5;border-radius:10px;padding:1px 9px;font-size:11.5px}.imu-tags i.off{background:#eceef3;color:#5b6070}.imu-tags i.imu-ai.hi{background:#e3f7ec;color:#146c3d}.imu-tags i.imu-ai.mid{background:#fff4db;color:#8f5800}.imu-tags i.imu-ai.lo{background:#fdeaea;color:#a32c2c}.imu-ai-why{font-size:11.5px!important;color:#5a5096!important}.imu-meta{display:flex;gap:12px;font-size:12px;color:var(--soft);white-space:nowrap;font-variant-numeric:tabular-nums}.imu-acts{display:flex;flex-wrap:wrap;justify-content:flex-end}',
  '.imu-adv{margin-top:12px;padding:8px 12px;border:1px solid var(--line);border-radius:10px;background:#fafbff}.imu-adv>summary{cursor:pointer;font-size:13px;font-weight:600;color:var(--p)}.imu-brain-box{background:#f7f5ff;border:1px solid #e4e0fb;border-radius:10px;padding:10px 12px;margin-top:10px;font-size:12.5px;display:flex;flex-direction:column;gap:8px}',
  '.imu-cover,.imu-tile{position:relative;flex:none;width:46px;height:46px;border:0;border-radius:9px;overflow:hidden;color:#fff;font-size:20px;display:flex;align-items:center;justify-content:center;padding:0}.imu-tile{background:#f0eefc;font-size:23px}.imu-cover img,.imu-tile img{width:100%;height:100%;object-fit:cover}.imu-cover b{position:absolute;inset:0;background:rgba(20,16,50,.45);opacity:0;display:flex;align-items:center;justify-content:center}.imu-cover b:before{content:"▶";font-size:15px}.imu-cover:hover b,.imu-cover:focus-visible b,.imu-cover.on b{opacity:1}.imu-cover.on b:before{content:"❚❚"}',
  '.imu-grip{border:0;background:none;color:#9aa0b5;font-size:20px;cursor:grab!important;touch-action:none;padding:4px 6px;line-height:1}.imu-empty{text-align:center;color:var(--soft);padding:26px 12px}.imu-more{text-align:center;padding:8px;font-size:13px}',
  '.imu-chips{display:flex;flex-wrap:wrap;gap:6px}.imu-chip{border:1px solid #d5d9e6;background:#fff;border-radius:16px;padding:4px 12px;font-size:12.5px;color:#3d4357}.imu-chip.on{background:var(--p);border-color:var(--p);color:#fff}',
  '.imu-toggle,.imu-field small,.imu-count label{font-weight:400}.imu-toggle{display:flex;align-items:flex-start;gap:9px;font-size:13px;color:var(--ink);margin:10px 0;cursor:pointer}.imu-line .imu-toggle{margin:0}.imu-toggle input{position:absolute;opacity:0;width:0;height:0}.imu-toggle i{flex:none;width:36px;height:20px;border-radius:10px;background:#c9cddb;position:relative;transition:background .15s}.imu-toggle i:after{content:"";position:absolute;top:2px;right:2px;width:16px;height:16px;border-radius:50%;background:#fff;transition:right .15s}.imu-toggle input:checked+i{background:#1a8a4d}.imu-toggle input:checked+i:after{right:18px}.imu-toggle input:focus-visible+i{outline:2px solid var(--p);outline-offset:2px}.imu-toggle small,.imu-field small{display:block;color:var(--soft);font-size:11.5px;margin-top:2px}',
  '.imu-over{position:fixed;inset:0;z-index:100000;background:rgba(18,16,38,.55);display:flex;align-items:flex-start;justify-content:center;padding:28px 12px;overflow:auto}.imu-box{background:#fff;border-radius:14px;max-width:520px;width:100%;padding:16px 20px}.imu-box.wide{max-width:760px}.imu-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px}.imu-head h4{margin:0;font-size:17px;color:var(--ink)}.imu-foot{display:flex;flex-wrap:wrap;gap:4px;border-top:1px solid var(--line);margin-top:16px;padding-top:12px}',
  '.imu-field{display:block;margin:10px 0}.imu-field>span{display:block;font-size:12.5px;color:#4d5265;margin-bottom:4px;font-weight:600}.imu-grid{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}.imu-form{max-width:560px}.imu-report{flex:1;font-size:12.5px;color:var(--soft)}',
  '.imu-picture{display:flex;align-items:center;gap:12px}.imu-pic{width:84px;height:84px;border-radius:12px;background:#f0eefc;display:flex;align-items:center;justify-content:center;font-size:30px;overflow:hidden;flex:none}.imu-pic img{width:100%;height:100%;object-fit:cover}.imu-icons{display:flex;flex-wrap:wrap;gap:5px}.imu-icons button{width:38px;height:38px;border:1px solid var(--line);background:#fff;border-radius:9px;font-size:19px;padding:0;cursor:pointer}.imu-icons button.on{border-color:var(--p);background:#eeecfd}',
  '.imu-sub{font-size:14px;color:var(--ink);margin:14px 0 8px}.imu-line .imu-sub{margin:0}.imu-hits{margin:8px 0}.imu-wait{background:#fffaf0;border:1px solid #f3e2bd;border-radius:12px;padding:4px 12px 6px;margin:8px 0 16px}.imu-facts{font-size:12px;color:var(--soft);padding-top:4px}.imu-facts code{direction:ltr;unicode-bidi:embed;word-break:break-all;color:#3d4357}.imu-row summary{font-size:12px;color:var(--p);cursor:pointer}',
  '.imu-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:8px}.imu-stat{border:1px solid var(--line);border-radius:12px;padding:12px 14px}.imu-stat span{display:block;font-size:12px;color:var(--soft)}.imu-stat b{font-size:22px;color:var(--ink);font-weight:600}.imu-plot{position:relative}.imu-plot svg{width:100%;height:auto;display:block}.imu-plot .tick,.imu-plot .day{font-size:12px;fill:#666}.imu-plot .tick{text-anchor:end}.imu-plot svg{direction:ltr}.imu-plot .day,.imu-plot .peak{text-anchor:middle}.imu-plot .peak{font-size:12px;fill:#191919;font-weight:600}.imu-plot .col{outline:none}.imu-plot .col:hover rect,.imu-plot .col:focus rect{fill:rgba(40,40,80,.06)}.imu-bubble{position:absolute;top:0;transform:translateX(-50%);background:#22243a;color:#fff;border-radius:7px;padding:3px 10px;font-size:12px;white-space:nowrap;pointer-events:none}.imu-chart details{font-size:12px;color:var(--soft)}',
  '.imu-scroll{overflow:auto;max-height:460px}.imu-table{width:100%;font-size:13px}.imu-table td,.imu-table th{padding:7px 9px;border-bottom:1px solid #f0f1f6;text-align:right}.imu-table th{color:var(--soft);font-weight:600}.imu-table .n{font-variant-numeric:tabular-nums}',
  '#imu-say{position:fixed;bottom:26px;left:50%;transform:translateX(-50%);z-index:100002;background:#1c6b40;color:#fff;border-radius:10px;padding:10px 18px;font-size:13.5px;box-shadow:0 6px 24px rgba(0,0,0,.25);max-width:90vw}#imu-say.bad{background:#a32c2c}',
  '.imu-player{position:fixed;bottom:0;left:0;right:0;z-index:100001;background:#fff;border-top:1px solid var(--line);box-shadow:0 -4px 20px rgba(30,30,70,.12);display:flex;align-items:center;gap:12px;padding:8px 16px;font-size:13px;color:var(--ink)}.imu-player span{flex:1 1 120px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.imu-player audio{height:36px;flex:0 1 420px;min-width:0;direction:ltr}',
  '@media(max-width:760px){.imu-row{flex-wrap:wrap}.imu-name{flex:1 1 60%}.imu-row.app .imu-name{flex-basis:55%}.imu-acts{width:100%}.imu-grid{grid-template-columns:1fr}.imu-upload{grid-template-columns:minmax(0,1fr) 70px auto}}'
].join('\n');

// ── The address ───────────────────────────────────────────────────────────

var shown = null, HEADING = 'موزیک', heading = null;
/** The admin's header names the page whose place this one takes: the orders. */
function nameHeader(ours) {
  var box = document.querySelector('.v2board-container-title'), text = box && box.firstChild;
  if (!text || (text.nodeValue === HEADING) === ours) return;
  if (ours) { heading = text.nodeValue; text.nodeValue = HEADING; }
  else if (heading !== null) text.nodeValue = heading;
}
function here() {
  var area = /^#\/music(\b|$)/.test(location.hash || '') ? document.getElementById('main-container') : null;
  nameHeader(!!area);
  if (!area) {
    if (shown) { shown = null; body = null; uploads.box = null; stop(); }
    return;
  }
  // The admin's own page draws into the same place whenever it likes.
  if (shown && shown === area && document.getElementById('irboard-music')) return;
  shown = area;
  styles();
  page(area);
}
new MutationObserver(here).observe(document.body, {childList: true, subtree: true});
window.addEventListener('hashchange', function () { setTimeout(here, 60); });
setTimeout(here, 300);
})();
