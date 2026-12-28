# The agents that fetch songs and apps

An admin names sites and lists; the **music agent** brings new songs from
them into the music page ([music.md](music.md)), the **apps agent** brings
installers into the store ([digital-products.md](digital-products.md)) and
follows their new versions. What is found waits for an admin, unless a source
is set to publish by itself.

Only songs and programs the operator may distribute should be fetched.

| Code (`app/Services/Agent`) | |
|---|---|
| `Agent` | sources, items and their states, one run, messages to the admins |
| `AgentBrain` | lightweight local AI: Naive Bayes preference learner, 0–100 scoring, custom section prediction, adaptive intervals, search source ranking, keyword filters |
| `MusicAgent`, `SongFinder`, `SongNames`, `SongPlaces` | songs: finding, naming, the section |
| `AppAgent`, `AppFinder`, `ApkSources`, `AppPackage` | apps: finding (including native APKPure & APKMirror adapters), checking, versions |
| `SitePages`, `WebPage`, `WebReader`, `WebTrouble` | reading sites |
| `../StoreFiles` | the installers and pictures the panel hands out |

## How it runs

The scheduler asks every minute whether there is something to do and only then
starts `agent:run`. A run lasts at most about four minutes and leaves the rest
to the next; a second one beside it ends at once (`storage/agent.lock`). The
scheduler runs as root under aaPanel, so the command takes on the user
`storage/` belongs to before it writes anything. The web server runs as root
there, too, and makes the folders for songs and apps as root: those the
command gives to that user first.

By hand: `php artisan agent:run`. Tables come with `v2board:update`:
`v2_agent_source`, `v2_agent_item`, `v2_agent_setting`.

A **source** has an address (`address`), a list written by hand (`wanted`, a
name or an address per line, up to 2000 lines), or both. `every` is the time
between two looks in minutes (songs 6 hours, apps a day), `per_day` how many
new items it may bring in a day (0: any number), `auto` publishes by itself.

An **item** is one song, or one app on one platform. Its address or name is
kept for good, so nothing is fetched twice, and nothing refused comes back.

| State | |
|---|---|
| `new` | to be fetched, or tried again later |
| `offered` | an app in a list; not fetched before an admin chooses it |
| `waiting` | fetched and checked; an admin decides |
| `added` | in the music page or the store |
| `duplicate` | it was there already |
| `failed`, `missing` | the note says why; `missing` names are looked for daily, songs for 14 days, apps for 7 |
| `rejected`, `old` | refused; there before the source was added, or beyond its daily share |
| `opened` | a page of several songs or apps, each an item of its own now |

A failed item is tried again after 15 minutes, 2, 12 and 24 hours. Admins with
a linked Telegram account get one message an hour at most (setting `notify`).

## Songs

The address may be a site, a page of new songs, an album, an RSS/Atom feed, an
XML sitemap (`sitemap.xml` / `<urlset>` / `<sitemapindex>`), a WordPress REST
API site, an M3U/M3U8 or PLS playlist file (excluding HLS `.ts` streams), an
embedded WordPress `.wp-playlist-script` or APlayer/jPlayer JS playlist, a
Bandcamp album/track page (`data-tralbum`), an Internet Archive audio item
(`archive.org/details/...`), or a folder of files. Of a list only the newest
songs are taken at first; with the option `old` the older pages follow little by
little (using `rel="next"`, pager links, `/page/N/`, or `?page=N`).

- Names come from the file's tags, Schema.org JSON-LD (`MusicRecording`),
  OpenGraph audio (`og:audio`, `music:musician`), HTML5 Microdata, SPA hydration
  (`__NEXT_DATA__`, Next.js App Router `self.__next_f.push(...)` Flight chunks,
  `__NUXT_DATA__`, `window.__INITIAL_STATE__`), inline/table/pipe credit blocks
  (`شناسنامهٔ قطعه: نام آهنگ: ... | خواننده: ...`, `<table><th>خواننده</th>`,
  `ژانر:`/`حس و حال:`, and `کاور آهنگ X از Y` alt captions), artist links, and
  the title of its page — cleaned of adverts, site stamps, Persian ZWNJ and
  Arabic Presentation Forms-B variants (Unicode NFKC), decorative lyric symbols,
  parenthetical lyric hooks, Persian/Arabic digits, and foreign video/audio
  suffixes (`Official Audio`, `Lyric Video`, `(2025)`). A song whose title or
  singer cannot be told, or that is not what a wanted name asked for, waits
  whatever the source is set to.
- **Major Persian music portals (`musicdel.ir`, `mybia2music.com`,
  `musics-fa.com`, `nicmusic.net`).** Handles WordPress song/archive/artist
  pages (`/single-tracks/{id}/`, `/download-song/{id}/`, `/artists/{slug}/`),
  Next.js App Router pages (`mybia2music.com` Flight audio/tracks,
  `/_next/image?url=...` cover unwrapping, `/search?q=`), mega-playlist /
  golchin posts (`nicmusic.net` pairing sibling `<p>خواننده - آهنگ</p>` headings
  with generic `کیفیت 320`/`128` links), bonus remixes on single-song pages
  (picking the original with full credits/lyrics when `skip_remix` is on or a
  wanted query does not ask for a remix), global/walkman/queue sticky players,
  and explicit restriction notices (`فقط برای کاربران عضو`, copyright-restricted,
  and `به‌زودی منتشر می‌شود`).
- `quality` is `0` (auto-best), `128`, or `320` (also recognizing Persian digits
  `۳۲۰`/`۱۲۸` and `hq`/`lq`). Sticky/header/walkman/queue site players do not
  hide a homepage's song list, indirect audio download buttons and 1-hop
  interstitials are probed when no direct `.mp3`/`.m4a` link appears, and query
  tokens on CDN links are kept. Samples (`دمو`/`پخش دمو`/`پخش بزودی`), files
  under `min_duration` (default 45s) and pages that only look like files are
  left out; length and format are read from the file.
- **Online streaming without local storage (`options.link_only`).** When enabled
  on a music source, audio bytes are transiently inspected (real SHA-256, exact
  size, and ID3 tags via `WebReader::inspectAudio`) and deleted immediately so
  zero audio files are stored on server disk; the external URL is registered in
  `MusicFiles::streamsFile()` (`storage/app/music-streams.json`) and served to
  all existing `drmobile` clients via zero-disk `302 Found` redirect at
  `/music/t/{hash}.{format}` (auto-upgrading `http://` to `https://` when
  supported).
- A song the library has is recognised by its content, or by singer, title and
  length in any spelling. A remix is another song.
- The section is chosen from the admin's own by what page, JSON-LD genres,
  parsed mood/genre credits, lyrics mood, and file say, or by where the singer's
  other songs are. `sections` fixes it.
- A picture that comes with many singers is the site's and is not used.
- For a requested name, the agent gathers results from up to three sites
  that return matches. It supports RSS, WordPress REST, HTML forms, `/?s=`,
  `/search/`, `/search?q=`, Internet Archive and Persian/Finglish matching.
  It ranks originals and remixes according to the request. Equal scores
  favor the first result from each site before deeper matches.
- The music agent tries up to four distinct results and up to three files
  per result. It saves the selected page after the audio passes the format,
  duration and bitrate checks. Previews, invalid audio and broken links can
  therefore give way to a working file, including in `link_only` mode.
  A URL supplied explicitly stays pinned to that address.
- Both agents remember temporary search errors such as HTTP 429 or 503 while
  checking alternatives. If none works, the item follows the existing retry
  schedule. A rate-limited search endpoint stops further search methods on
  that site for this query. Previously unavailable search methods become
  eligible for a new check after one day.

## Apps

The address may be the page of one app, a single- or multi-category list of
apps, a ranked/most-downloaded chart page (such as Farsroid's
`most-downloaded-apps-of-month` with period tabs, headingless grids, or mixed
root slugs, grouped via semantic `@cards` with multi-sample probing), an
RSS/Atom feed, an XML sitemap (`sitemap.xml` / `<urlset>` / `<sitemapindex>`), a
project on GitHub (API with optional `GITHUB_TOKEN` and automatic HTML
`/releases/latest` + `expanded_assets` fallback on 403 rate limit), GitLab,
Codeberg, F-Droid, SourceForge, **APKPure** (`apkpure.com`, `apkpure.net`,
`m.apkpure.*`, `d.apkpure.*`, `d.cdnpure.com`), **APKMirror** (`apkmirror.com`),
or the file itself. Official app landing pages linking out to those release
hosts are followed too.

- **APKPure (`ApkSources::readApkPure` / `searchApkPure`).** Supports all page
  types: single app pages (desktop, mobile `m.`, `.net`, localized `/fa/` etc.,
  2-letter slugs, `/p/{pkg}`, `/download`, `/versions`, `/download/{code}-APK`,
  and direct CDN `/b/APK/{pkg}`), plus listing/chart/category/developer/search
  pages (`apkpure_list`, stripping APKPure's own header banner
  `com.apkpure.aegon` and `/how-to/` articles). Uses APKPure's JSON version
  history API (`v3/get_app_his_version`) and JSON search API
  (`v3/search_query_new`, skipping `ad: true`) with automatic HTML/CDN fallback,
  strictly skipping `XAPK` split bundles (with a clear Persian message when an
  app is XAPK-only) and mapping `native_code` ABIs cleanly. Compatible with
  `options.link_only`.
- **APKMirror (`ApkSources::readApkMirror` / `searchApkMirror`).** Supports all
  8 page shapes: canonical app pages (`/apk/{dev}/{app}/`), app RSS feeds
  (`/apk/{dev}/{app}/feed/`, used automatically as fallback when HTML fails),
  release pages (`...-release/`), variant pages (`...-android-apk-download/`),
  download interstitials (`.../download/`), `download.php`, listing/category/
  popular/uploads/developer pages (`/uploads/`, `/popular-apps/`,
  `/categories/*`, `/apk/{dev}/`, `/uploads/feed/`), and search
  (`/?post_type=app_release&searchtype=app&s=`). Excludes sidebar widgets,
  Android TV/Wear OS/Auto builds, and `BUNDLE`/`APKM` packages; sorts releases
  by semantic version descending (fixing out-of-order backports), skips
  BUNDLE-only releases automatically, ranks APK variants by `prefer_arch` →
  `nodpi` → lowest min Android version, resolves all 4 hops to `download.php`,
  and canonicalizes every discovered release link to `/apk/{dev}/{app}/` so
  future daily updates work automatically. Because APKMirror `download.php`
  keys expire quickly, `options.link_only` holds items in `waiting` with an
  ephemeral-link warning (use server-hosted storage for APKMirror).
- An installer is opened before anything else happens: package, version, name,
  picture, processors and signer come from the APK, EXE or MSI, with normalized
  fallback to filename, HTML5 Microdata (`itemprop="softwareVersion"`), SPA
  hydration, and Persian/English info-table version labels (`WebPage::appVersion`,
  `AppFinder::cleanVersion`). Explicit non-installer archives (`.xapk`, `.apkm`,
  `.apks`, `.obb`, `.zip`, etc.) are rejected even when served with an Android
  APK MIME header. At most `max_mb` (default 400 MB).
- **Direct external app links (`options.link_only`).** When enabled on an app
  source, the installer is checked transiently (falling back to HEAD-only
  metadata if disk space is tight) and never stored under `public/app-files/f/`.
  The resolved external `downloadUrl` (and HEAD-verified per-ABI `urls`) is
  stored in `StoreCatalog` with `external: true` and its updated version; plain
  `http://` links and short-lived APKMirror `download.php` tokens hold in
  `waiting` with a clear warning.
- **Single-app disambiguation, Persian download boxes & automatic fallback.**
  Single-app pages (such as Farsroid, Soft98, and Apktops) that include helper
  installers (`MicroG`, `SAI`, `CPU-Z`, `ZArchiver`, `Shizuku`) or mixed vendor
  / architecture filenames (`arm64_v8a`, `armeabi_v7a`, `openai-chatgpt` +
  `chatgpt`) are automatically disambiguated by stripping helpers, merging
  related variant keys (while preserving distinct editions like `X`, `Lite`,
  `Business`, `Pro`), and matching against the page title, URL slug, and admin
  hint instead of falsely failing with `"در این صفحه چند برنامه هست"`. Download
  gateways using chunked/single Base64 JSON boxes (e.g. `#secure-json [data-j]`,
  `data-b64`, inline `atob(...)`), WordPress AJAX download-box endpoints
  (`data-post-id` / `data-download-api` / `/api/download-box/?post_id=`),
  query-string `.apk` links (`?file=App.apk`), `data-url`/`data-href`/`onclick`/
  GET forms, 1-hop CDN landing pages, `<meta http-equiv="refresh">`, HTTP
  `Refresh:` headers, Schema.org `SoftwareApplication` / Microdata / SPA
  hydration metadata, and in-memory redirect cookies are followed. Cracked/
  modded/keygen builds (Persian and English, normalized for diacritics and
  chained negations like `بدون نیاز به کرک و پچ` / `مود شده ای وجود ندارد`) as
  well as OBB/data packs and non-target OS buttons (`iOS`/`macOS`/`Linux`) are
  skipped by default; when `options.allow_mod` is explicitly enabled, clean
  builds still rank first and modded builds are held in `waiting` for manual
  admin review (never auto-published). When a single-app page only provides
  split bundles (`XAPK`/`APKS`/`APKM`) or blocked mods, the agent reports the
  exact reason and — when `options.fallback_search` is enabled (default `true`)
  — automatically searches other configured app sources (e.g. APKPure /
  APKMirror) for a clean standalone APK.
- The modified-build check covers direct URLs, filename parameters, release
  assets, intermediate download buttons, final redirects and filenames from
  response headers. A marked build needs explicit opt-in and admin review.
  A search continues past a modified-only result to look for a clean choice.
  Filename and label checks cannot establish whether a file is safe.
- If a signed version is already installed in the store and the update's
  signer is missing or different, the existing version stays in place until
  review. `require_signed` still rejects unsigned files outright.
- One app means one item for Android and one for Windows; a list gives offers,
  and an accepted offer goes into the store as soon as it is fetched and in
  order.
- **New versions.** Every publish (agent auto-update, admin accept with optional
  `version` override, manual Store Admin upload via `POST /appstore/upload-app`,
  or external URL update via `POST /appstore/save-app` / `probe-url`) guarantees
  the new normalized version is written to `StoreCatalog`. An Android update
  signed with the same certificate replaces the old version by itself. One signed
  by others waits with a warning, whatever the source is set to. The signature of
  a Windows program can only be verified on Windows, so those wait unless the
  source publishes by itself; one without a signature says so. An older version
  is never taken.
- What an admin wrote about an app (name, description, order, category) stays
  when a new version comes. An app deleted from the store is not brought back.
  An entry made by hand under the same name is taken over only after an
  admin's word, and so is one whose source was dropped: that one is known by
  its file, whatever it is called now. Only when it is still the very same
  file is there nothing to ask.
- Smaller builds for single processors are kept beside the general one
  (`urls`), and the app downloads the one for its phone.

Files are in `public/app-files`: `f/<hash>/<name>.apk|exe|msi` and
`i/<hash>.png`. One that no app uses goes after two days. The app takes only
https addresses, so `app_url` must be one.

## What keeps it safe

Pages are written by strangers, and the panel stands inside its own network.
Every address, each redirect (including `Refresh`) included, is resolved first;
one that is not on the public internet is refused, and the connection goes to
the address that was checked. Only the usual web ports are used. Pages are read
up to 4 MB, at one request a second for each site, as `DrMobileAgent` (with a
single browser-UA retry on bot-filtering HTTP `403`/`406` responses only when
`robots.txt` permits the URL and not on API rate limits; explicit anti-bot /
CAPTCHA challenges such as `cf-mitigated: challenge` stop immediately without
retry or bypass), and `robots.txt` is respected for what the agent finds by
itself. Cookies collected during a redirect chain live only in memory for that
single request and are scoped by host, path, and `Secure`.

A file is never run on the server. That an installer is what it says it is
does not make it harmless: the hash is shown so that an admin can look it up
before saying yes.

## Lightweight local AI (`AgentBrain`)

Both agents include a zero-dependency, offline intelligence engine designed to run
fast on low-spec/low-RAM hardware (pure PHP + tiny 9×8 GD buffers, persisted in
`v2_agent_setting` as `brain_music` and `brain_app` with automatic pruning and no
schema migration):

- **Online taste learning:** Every human admin approval, refusal, or section
  assignment updates a smoothed log-likelihood-ratio Naive Bayes model (auto-publishes
  never train the model, avoiding confirmation-bias loops).
- **0–100 scoring & auto-publish gate:** Every fetched song, installer, and app
  chart offer receives a `0–100` score and concise Persian reasons (`brain.score`,
  `brain.reasons`). Even on `auto = true` sources, items scoring below `ai_min_score`
  (default `65`, overridable per source via `options.min_score`) wait for admin review.
  Security checks (robots.txt, SSRF/DNS pinning, APK signer verification, mod/crack
  filtering) are never relaxed by AI scores.
- **Perceptual visual intelligence (`analyzeImage`, 64-bit dHash):** Pre-ranks page
  image candidates (`WebPage::pictures`, including `srcset` and full-res WordPress
  originals) before downloading, analyzes resolution, squareness, and contrast in a
  9×8 GD buffer (<2 ms, ~20 KB RAM), rejects blank placeholders and wide banners, and
  learns perceptual 64-bit dHash site-logo fingerprints (`logos_blocked`) so repeated
  site logos are automatically skipped even across different URLs, sizes, or formats.
- **Text, lyrics & mood intelligence:** Extracts clean song lyrics (`WebPage::lyrics`)
  and inline metadata credits (`خواننده:`, `نام آهنگ:`, `آلبوم:`) from song pages,
  strips `@channel`/URL/site watermarks from dirty ID3 tags, infers mood/genre tags
  from lyrics (`inferMoodWords`) alongside custom section prediction (`predictSections`),
  and builds clean 1–2 sentence extractive Persian/English app descriptions
  (`cleanAppAbout`) free of SEO download boilerplate.
- **Smart discovery, typo-tolerant search & resource efficiency:** Classifies and
  ranks page links (`scoreLink`/`rankLinks`) to skip tutorials, news, biographies, and
  music videos before probing; expands wanted queries (`expandQueries`) with Persian↔English
  aliases and O(N) character-bigram fuzzy matching (`fuzzyScore`); skips repeatedly dead
  search endpoints; prioritizes `auto = true` app charts by AI score; backs off quiet
  sources up to 4×; and queries historically highest hit-rate search sources first.

When learning is enabled, source ranking also uses recent results. The music
agent checks for valid audio and the app agent checks for a matching installer
during discovery. A source gets one observation per query. A later success
overrides earlier unusable matches from that source. Temporary errors alone
do not count as negative observations. Each model retains scores for the
last 100 observed sources, weighting the previous score at 80% and the new
outcome at 20%. Resetting the model clears those scores.

## Optional local Qwen3 model

Open **مدل محلی** on either agent tab. Choose a size or leave **انتخاب خودکار**
selected and press **دانلود و فعال‌سازی**. The two agents share one selection.
Installation is off by default. Keep **هوش مصنوعی سبک** enabled for inference.
The dialog reports download progress, the self-test, available resources and
the most recent inference. The scheduler processes requests in the background,
so the browser can be closed after queuing an install.

The automatic choice is the largest Q4_K_M model that fits the current
memory and disk budget. The panel reserves 256 MiB beyond the remaining
engine and model downloads. It checks resources when you queue a request
and again when the worker starts. Each inference also checks memory.
On Linux these estimates include visible cgroup v1 and v2 memory limits,
reclaimable file cache and the process address space limit when available.
The dialog refreshes the estimates while open. If memory cannot be measured
or is too low, the agents continue using their built-in rules. On a busy
VPS, choose a smaller size to reduce latency.

| Qwen3 | Model download | Minimum total RAM | Minimum available RAM |
|---|---:|---:|---:|
| 0.6B | 397 MB | 1750 MiB | 1152 MiB |
| 1.7B | 1.11 GB | 3500 MiB | 2048 MiB |
| 4B | 2.50 GB | 7000 MiB | 3840 MiB |
| 8B | 5.03 GB | 14000 MiB | 7168 MiB |

The installer downloads the pinned [llamafile 0.10.7 thin build](https://github.com/mozilla-ai/llamafile/releases/tag/0.10.7)
(47 MB). Its portable llama.cpp engine runs on Debian 11 without requiring
a newer system glibc. The panel checks the OS and architecture against
[upstream platform support](https://github.com/mozilla-ai/llamafile/blob/0.10.7/docs/support.md).
Candidates include 64-bit Linux, macOS and FreeBSD on x86-64 or ARM64,
and Windows, NetBSD and OpenBSD on x86-64. Actual support depends on
the CPU features exposed by the VPS, OS permissions and PHP setup.
The worker tests the engine before downloading model weights.

PHP CLI needs cURL and the proc_open family of functions. On Unix, enable
the POSIX extension and provide /bin/sh and standard utilities including
gzip and dd. On Windows, resource and privilege checks use PowerShell.
The existing `schedule:run` task starts `php artisan agent:run --model`
for pending jobs. Run the worker as an unprivileged user with write and
execute access in `storage/agent-models`. If cron starts as root, the
worker tries to switch to the owner of storage. Use the same non-root
storage owner for scheduled installs and inference.

The panel fetches Qwen3 GGUF weights from Hugging Face (Unsloth for 0.6B
and 1.7B, Qwen for 4B and 8B). It checks sizes and SHA-256 against the
catalog in ModelAssets.php before using the downloads. No external model
API or listening port is needed. The repository excludes model weights
and executables.

If the old b7050 engine failed its self-test, update the panel, open
**مدل محلی** and press **بررسی و فعال‌سازی** for the same model. The worker
installs the portable engine and reuses verified weights. Existing working
b7050 installations can keep running until the next activation.

If a transfer fails, retry the same size to resume the partial download.
The worker tests inference before activation. Disabling stops new requests
and retains downloaded files. Removing queues deletion of all sizes and
the runtime. Changing sizes keeps earlier files available for reuse.

The local process may break close ties between eligible search results,
select among similarly scored app descriptions and choose a music section
when the normal rules and learned preferences give no match (up to nine
sections). The model only returns an option from a bounded list. Existing
signer, modified-build, URL, content and publication checks still apply.
The panel sends short labels to the local process, caches the option number
for a day and runs up to three uncached decisions per agent run, at most
20 seconds each, using one or two CPU threads. The process exits after
each decision. During installation, low memory, a timeout or a model failure,
ordinary agent processing continues.

## Admin API (secure path, `/agent`)

`kind` is `music` or `app`.

| Method | Path | |
|---|---|---|
| GET | `/fetch?kind=` | settings (`notify`, `ai`, `ai_learn`, `ai_min_score`), AI `brain` summary, sources with counts and `health`, waiting items, `last_run` |
| GET | `/items?kind=&state=&source_id=&q=&page=&size=` | `state`: `waiting`, `done`, `trouble`, `left`, `old`, or `all`; optional `q` text search over name, note, and URL |
| GET | `/model` | Local model status, resources, recommended size and progress |
| POST | `/model` | `action` (`install`, `disable`, `remove`), optional `model` (`auto`, `0.6B`, `1.7B`, `4B`, `8B`) |
| POST | `/settings` | `notify`, `ai`, `ai_learn`, `ai_min_score` (`0..95`), `reset_brain` (`music`, `app`, or `all`) |
| POST | `/source/save` | `id` to change; `kind`, `name`, `address`, `wanted`, `enabled`, `auto`, `every`, `per_day`, `options` |
| POST | `/source/drop` | `id`; what it brought stays |
| POST | `/source/run` | `id`: look now (and switch it on) |
| POST | `/source/test` | `kind`, `address`, `options` → what this address would give (applying source filters) |
| POST | `/item/accept` | `ids`; for songs `sections`, for one app `name`, `version`, and `description` |
| POST | `/item/refuse` | `ids` |
| POST | `/item/again` | `ids` and optional `publish` (`bool`): manually bring skipped/over-quota (`old`), offered, failed, refused, or duplicate items bypassing daily `per_day` limits and automatic source filters (`publish: true` publishes immediately when clean) |

`options` for songs: `sections`, `quality` (`0` = auto-best, `128`, `320`), `old`,
`search`, `include`, `exclude` (comma-separated, Persian↔Latin cross-script),
`min_duration` (`15..600`, default `45`s), `max_duration` (`0..7200`, `0` = unlimited),
`min_bitrate` (`0..320`), `lang` (`any`, `fa`, `foreign`), `skip_remix`, `min_score`
(`0..95`), `link_only` (online streaming without local audio storage), `fetch_lyrics`
(default `true`), `prefer_persian` (default `true`), `max_age_days` (`0..3650`, `0` = unlimited).

`options` for apps: `platforms` (`android`, `windows`), `search`, `include`, `exclude`,
`max_mb` (`5..1024`, default `400`), `require_signed`, `allow_beta`, `allow_mod`
(default `false`; modded builds still rank behind clean builds and always wait
for admin approval), `fallback_search` (default `true`; automatically searches
other configured sources when a single-app page has no standalone APK),
`keep_builds` (default `true`), `prefer_arch` (`universal`, `arm64-v8a`,
`armeabi-v7a`), `min_score` (`0..95`), `link_only` (direct external link without
storing installer on server), `max_age_days` (`0..3650`, `0` = unlimited).

In the web admin the agent for songs is a tab of the music page and the one
for apps a tab of the store page; both are `agent()` in
`scripts/admin_music.js` (patched into `public/assets/admin/umi.js` and `umi-fa.js`
via `scripts/patch_admin_music.py`). The **کنار گذاشته** (`left`) tab supports
search, multi-select checkboxes, and per-row/bulk **افزودن دستی** / **افزودن و
انتشار** overrides for `old`, `duplicate`, and `rejected` items. A waiting song
that is shown or deleted on the music page itself has its answer and feeds the
AI learner, too.

## The copy in Iran

`GET /api/v1/mirror/apps?rev=` works like the list of songs. When `drmobjay`
adds `X-Mirror-Address` with its own https address it says that it hands these
files out, and the store links to it from then on. If it is not heard of for
three days, the links go back to the panel. External `link_only` apps and
external-only music stream tracks are automatically excluded from local file
sync.
