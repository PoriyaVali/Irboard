# AI work log and handoff

## Active handoff - 2026-12-31 - Claude - v2node nodes in every subscription, a Clash template mihomo accepts

Found while comparing the Rust panel with this one; the owner asked for both to be fixed.

- `App\Utils\V2nodeShape::unwrap()` gives a v2node node the columns of its
  protocol's own table. Stash, Loon, Surge and Surfboard replaced only the type
  and then read a column the row does not have, so one visible v2node node
  answered 500 to every subscriber of those clients. The Clash builders go
  through it as well: their VMess nodes had lost the certificate name and
  `allow_insecure`. A new protocol on v2node belongs in that one place.
- The classic Clash profile gave every v2node Shadowsocks node the obfs plugin
  (`$x ?? null == 'http'` is `$x ?? (null == 'http')`).
- `resources/rules/default.clash.yaml` held `time*.*.com`. mihomo from v1.19.31
  refuses the whole profile for a wildcard that is only part of a label. **A
  panel with its own `custom.clash.yaml` made from the old file needs the same
  change by hand.**
- `V2nodeSubscriptionTest` builds every format with a node of each protocol and
  checks the shipped templates. The profiles were also loaded in mihomo v1.19.36.

## Active handoff - 2026-12-31 - Claude - performance and compatibility audit with V2bX, brought together with `main`

Owner asked for a deep debug of Irboard and V2bX together: fix bugs, several
times the speed on less hardware, and full compatibility of the two. Both may be
edited. On 2026-12-31 the owner asked to put the work into the main branches,
`main` here and `dev_new` in V2bX. The work was done on
`claude/pensive-cori-tvo6v4` in both.

**START HERE: the panel's own fixes are done (`6a3d171` to `880fe9c`; each
message has the reasons and the numbers). What is left is in V2bX, listed in its
`AI_HANDOFF.md` under "What is left".**

Done:
- php-fpm starts from compiled config and routes that cannot go stale. The node
  API answers unchanged pulls without Laravel and sends user lists as changes
  (`X-User-Delta: 1` with `X-Response-Format: msgpack` and `If-None-Match`;
  replies are 304, a full list, or `{base,set,del,hash}`). Nodes that do not ask
  for changes get what they got.
- A traffic report is one atomic Redis step, written to the database once a
  minute, exactly once.
- Subscriptions prepare the node list once per node edit. Settings files are
  replaced as a whole.
- The scheduler survives a run that was killed. Horizon has three pools of
  workers instead of seven. No request can end a webman worker.
- Links, Clash profiles and node configs name the same TrustTunnel endpoint; a
  node's user list names a UUID once; Stash and Loon get VLESS encryption nodes.

What the music page and the agents of `main` needed:
- Their commands are scheduled like the others: asked through
  `Kernel::needed()`, and `withoutOverlapping()` has its minutes.
- `StoreCatalog::save()` goes through `AtomicFile`. That refused to replace a
  file of root's, and on aaPanel, where `chown` and `chgrp` are switched off, it
  ended with an error. webman saves as root and the agents work as www, so the
  agents could not have saved the store's list after an admin had. Both are
  fixed, and `AtomicFileTest` saves as each of them.

## Active handoff - 2026-12-26 - Antigravity - App Agent Disambiguation/Farsroid/Fallback Fixes & 4 Persian Music Portals Training

Owner requested two combined upgrades for `Irboard` (`main`, based on `fe7986b`):
1. Eliminate false-positive `"در این صفحه چند برنامه هست؛ نشانی صفحهٔ همان برنامه را بدهید"` and `"در این صفحه فایل نصبی برنامه پیدا نشد"` failures on Farsroid (`ChatGPT`, `Claude`, etc.) and other Iranian/foreign app sites, with smarter parameter training.
2. Inspect all page types of `musicdel.ir`, `mybia2music.com`, `musics-fa.com`, and `nicmusic.net` and train the Music Agent for top-level compatibility across all four portals.

What changed
- **App Agent disambiguation, Farsroid/Persian download boxes, XAPK/mod diagnostics & cross-source fallback:**
  - `app/Services/Agent/AppFinder.php`:
    - Expanded `PROCESSOR`, `ARM64`, `ARM32` (compact/underscore ABIs: `arm64_v8a`, `armeabi_v7a`, `armv8a`, `armv7a`, `v8a`, `v7a`, `noabi`, `nodpi`, `alldpi`), stripped `android\d+`/`api\d+`/`sdk\d+` in `bare()`, and expanded `GENERIC` download-box words while preserving distinct edition tokens (`x`, `plus`, `messenger`).
    - Made `isBlocked()` `public static`, normalized Persian/Arabic diacritics (`پَچ` -> `پچ`, `ي`/`ك`/`آ`), and stripped chained negated phrases (`بدون نیاز به کرک و پچ`, `مود شده ای وجود ندارد`, `no mod or crack`).
    - Added `urlFileName()` for query-string `.apk` links (`?file=ChatGPT.apk`), `allow_mod` support (`mod => bool` on entries with clean builds always ranked ahead of mod builds), and `has_bundles` / `has_blocked` tracking with actionable Persian errors in `throwNoInstaller()`.
    - Upgraded `buttons()`, `behind()` (1-hop CDN follow without recursive download-box loops), and `fromDownloadBox()` (JSON/HTML + 1-hop buttons + bundle/mod awareness).
    - Upgraded `apps()` with `stripHelperKeys()` (`MicroG`, `SAI`, `CPU-Z`, `ZArchiver`, `Shizuku`, etc.), `mergeRelatedKeys()` (vendor/empty keys while preserving `EDITION_WORDS`), `keyMatchScore()` (title, named title, URL slug, admin hint), and `isDirectoryTitle()` guard so single-app pages never falsely trigger `"در این صفحه چند برنامه هست"`.
    - Upgraded `links()` probe so category/chart pages whose sample pages are XAPK-only or mod-only still register as valid app lists.
  - `app/Services/Agent/Agent.php`:
    - Added `fallback_search` (default `true`) and `allow_mod` (default `false`) to `options(Agent::APPS)`.
    - Upgraded `search()` to gather candidates from up to 3 distinct searchable sources and accept `$excludeSite` for cross-source fallback.
  - `app/Services/Agent/AppAgent.php`:
    - Forwarded `allow_mod` across `look()`, `at()`, `newest()`, and `test()`.
    - Added automatic cross-source fallback search (`fallback_search`, `fallbackQuery()`, `hasOtherSearchable()`) when a single-app page has no standalone APK (e.g. Farsroid XAPK-only -> falls back to APKPure/APKMirror), plus clear Persian guidance when a multi-app listing URL is placed in `wanted` instead of `address`.
    - Enforced mandatory admin review (`$doubt`) in `settle()` whenever `$file['mod']` is true so modded builds never auto-publish.
  - `scripts/admin_music.js`, `public/assets/admin/umi.js`, `public/assets/admin/umi-fa.js`, `resources/views/admin.blade.php`:
    - Added `fallback_search` (`جست‌وجوی خودکار در منابع دیگر`) and `allow_mod` (`اجازهٔ نسخهٔ مودشده (با تایید ادمین)`) controls in the App Agent advanced drawer, repatched both admin bundles via `scripts/patch_admin_music.py`, and bumped the bundle cache-buster to `-music-4`.
- **Music Agent training for `musicdel.ir`, `mybia2music.com`, `musics-fa.com`, and `nicmusic.net`:**
  - `app/Services/Agent/WebPage.php`:
    - Added `mini[_-]player|bottom[_-]player|random[_-]player|player[_-]queue|audio[_-]bar|walkman` to `FRAME` (ignoring `musics-fa` Walkman random player and `mybia2music` sticky queue player).
    - Added `unwrapImageUrl()` for Next.js `/_next/image?url=...` covers (`mybia2music.com`) across `ldImage()`, `pictures()`, `source()`, and `playerTracks()`.
    - Upgraded `hydrationData()`, `files()`, and `playerTracks()` to decode Next.js App Router `self.__next_f.push([1,"..."])` Flight payloads and double-escaped slashes `\\/`.
    - Added `normalizePresentation()` (Unicode NFKC for `musicdel.ir` Arabic Presentation Forms-B lyrics), upgraded `cleanLyrics()` to strip decorative glyphs (`●`, `───┤`, `├───`, `♭`) and credit/CTA lines (`ملودی :`, `تنظیم قطعه :`, `نمایش کامل متن`, `کارت شعر`).
    - Upgraded `musicCredits()` for pipe-separated `شناسنامهٔ قطعه: نام آهنگ: ... | خواننده: ...` (`musics-fa`), glued `ژانر: ...حس و حال: ...` (`mybia2music`, returning `mood`), `<table><th>خواننده</th><th>آهنگ</th>` (`musicdel`), and `کاور آهنگ X از Y` alt captions.
    - Added `musicRestriction()` for members-only (`فقط برای کاربران عضو`), copyright-restricted, and coming-soon (`به‌زودی منتشر می‌شود`) pages.
    - Upgraded `artists()` (stripping `دانلود آهنگ های` / `آهنگ های` / `فول آلبوم` prefixes and track counts) and `around()` / `nearbyTrackLabel()` (pairing `nicmusic.net` golchin `<p>خواننده - آهنگ</p>` siblings with generic `کیفیت 320`/`128` download links).
    - Also wired `inDownloadBox()`, `encodedActions` / `encodedScanned` guard, query-string `.apk` matching, `bundleFiles()`, and WordPress `/api/download-box/?post_id=` fallback.
  - `app/Services/Agent/SongNames.php`: added modern AI/app Persian->English aliases (`چت جی پی تی`, `کلود`, `جمینی`, `گروک`, `دیپ سیک`, `هیدیفای`, etc.) and upgraded `TAIL` / `fromTitle()` for all 4 portals' title templates, trailing edition tags, and parenthetical lyric hooks.
  - `app/Services/Agent/SongFinder.php` & `app/Services/Agent/MusicAgent.php`:
    - Added `skipRemix` handling in `SongFinder::look()` / `fromPageFiles()` (and `MusicAgent::look()` / `take()` / `test()`) so single-song pages with 1 original + 1 bonus remix (`musics-fa`, `musicdel`) drop the bonus remix when `skip_remix` is enabled (or when a wanted query doesn't ask for remix) while preserving full Persian title, credits, JSON-LD, and lyrics on the original track.
    - Preserved multi-quality fallback `files` in `MusicAgent::asItem()`, tightened generic download-button filtering in `groupFiles()`, forwarded `mood` credits into `words`, reported `musicRestriction()`, and upgraded `MusicAgent::take()` wanted search to try up to 4 candidates so `"به‌زودی"` hits fall through to live MP3 hits.
  - `app/Services/Agent/SitePages.php`, `AgentBrain.php`, `SongPlaces.php`:
    - Added `/search?q=` to `searchWays()` (`mybia2music.com`), tutorial demotion in `rankSearch()`, music URL scoring (demoting `بزودی`/`پخش دمو`/`کارائوکه`/`تیزر`/`اپلیکیشن`/`فال آهنگ` and boosting `/single-tracks/\d+`, `/download-song/\d+`, `/\d{5,}/slug`), and expanded `SongPlaces` (`کرمانجی`, `بستکی`, `شوتی`, `ارکستری`, `پر انرژی`, `هوش مصنوعی`).
- **Docs & tests:**
  - Updated `docs/agents.md`.
  - Added unit coverage in `tests/Unit/AgentReadingTest.php` and end-to-end feature coverage in `tests/Feature/AppAgentTest.php` and `tests/Feature/MusicAgentTest.php`.

Validation performed
- `php -l` passed on all 14 files in `app/Services/Agent/*.php`.
- `python3 scripts/patch_admin_music.py --check` and `python3 scripts/patch_admin_products.py --check` both passed (`changed: false`).
- PHPUnit 9.6.35 (all 7 suites executed individually, offline against `LittleSite`):
  - `AgentReadingTest`: 22/22 passed (407 assertions)
  - `AudioTagsTest`: 21/21 passed (2093 assertions)
  - `AgentBrainTest`: 12/12 passed (98 assertions)
  - `MusicTest`: 21/21 passed (474 assertions)
  - `StoreCatalogTest`: 8/8 passed (61 assertions)
  - `MusicAgentTest`: 22/22 passed, 1 root-only skipped (150 assertions)
  - `AppAgentTest`: 23/23 passed (188 assertions)
- Chromium browser suite (`node --test tests/AdminMusicBrowserTest.cjs`): 10/10 passed.

Unresolved risks / not checked
- Some live Iranian portals (`farsroid.com`, `musicdel.ir`, etc.) may enforce geo-blocking or Cloudflare Turnstile on non-Iranian datacenter IPs; `WebReader` deliberately stops cleanly on explicit anti-bot challenges without bypassing them, while `fallback_search` (Apps) and multi-candidate search (Music) automatically route around XAPK-only or coming-soon pages when multiple sources are configured.
- `mybia2music.com` VIP/members-only albums require site login and are intentionally reported cleanly with a Persian restriction note rather than bypassed.

## Active handoff - 2026-12-26 - Antigravity - First-Class APKPure & APKMirror Compatibility Across All Page Types

Owner requested highest-level compatibility with `APKPure` and `APKMirror`, plus a full analysis of every page type on both sites so operators know how to configure and train the app agent (`Irboard`, `main` based on `b04e714`).

What changed
- **`app/Services/Agent/ApkSources.php`** (new native adapter):
  - **APKPure (`apkpure.com`, `apkpure.net`, `m.apkpure.*`, `d.apkpure.*`, `d.cdnpure.com`):**
    - `parseApkPureUrl()` classifies desktop/mobile/`.net`/localized (`/fa/`, `/ar/`, etc.) app pages (protecting 2-letter app slugs like `/vk/com.vkontakte.android`), `/p/{pkg}`, `/download`, `/versions`, `/download/{code}-APK`, direct CDN `/b/APK/{pkg}` & `/b/XAPK/{pkg}`, and listing/category/chart/developer/search pages.
    - `readApkPure()` uses APKPure's JSON version history API (`v3/get_app_his_version`) with automatic HTML (`/download` -> app page) and CDN (`/b/APK/{pkg}?version=latest`) fallback; strictly skips `XAPK` split bundles (with a clear Persian error when XAPK-only) and maps `native_code` ABIs cleanly.
    - `readApkPureList()` extracts canonical `/{slug}/{pkg}` offers from homepage, `/app`, `/game`, categories, charts, developer, and search pages while skipping APKPure's self-promotion header banner (`com.apkpure.aegon`) and `/how-to/` articles.
    - `searchApkPure()` queries APKPure's JSON search API (`v3/search_query_new`, skipping `ad: true`) with HTML `/search?q=` fallback.
  - **APKMirror (`apkmirror.com`, `www.apkmirror.com`):**
    - `parseApkMirrorUrl()` classifies all 8 URL kinds: canonical app (`/apk/{dev}/{app}/`), app RSS feed (`/apk/{dev}/{app}/feed/`), release (`...-release/`), variant (`...-android-apk-download/` / `-apkm-download/`), download interstitial (`.../download/`), `download.php`, listing RSS feeds (`/uploads/feed/`, `/apk/{dev}/feed/`, `/categories/*/feed/`), and listing/developer/popular/category/search pages (including `/apk/{dev}/page/N/`).
    - `readApkMirror()` implements the full 4-hop chain (app page with `/feed/` RSS fallback -> semantic version descending sort fixing backports -> try up to 3 newest releases skipping BUNDLE-only releases -> parse `.variants-table` skipping `BUNDLE`/`APKM` and Android TV/Wear/Auto, joining cell text with spaces, ignoring `Android X.Y+` as version, ranking by `prefer_arch` -> `nodpi` -> lowest min Android version -> keep primary + per-ABI builds -> variant page skipping sidebar `apkmirror-installer` button -> `/download/` interstitial -> `download.php?id=...&key=...`).
    - `readApkMirrorList()` & `searchApkMirror()` strictly exclude `#secondary`/sidebar widgets (without blocking `/popular-apps/` main lists), strip `by {Developer}` before beta/non-phone checks so developers named `Dev`/`Test` are never falsely skipped, and canonicalize every `-release/` link to `/apk/{dev}/{app}/` so future daily updates work automatically.
    - `isEphemeralDownload()` flags short-lived APKMirror `download.php` tokenized URLs.
- **Core agent & Store wiring:**
  - `app/Services/Agent/WebReader.php`: detects `cf-mitigated: challenge` on HTTP `403`/`503` and stops immediately without browser-UA retry or bypass, throwing a clear Persian message.
  - `app/Services/Agent/AppFinder.php`: fixed `platform()` so explicit non-APK archives (`.xapk`, `.apkm`, `.apks`, `.obb`, `.zip`, etc.) never fall through to `application/vnd.android.package-archive` MIME; routed APKPure & APKMirror in `read()`, `look()` (`apkpure_list`/`apkmirror_list`), `isReleaseHost()`, `apps()`, and `named()`; included `allowBeta` and `preferArch` in `open()` cache keys.
  - `app/Services/Agent/SitePages.php`: passes full source address to `searchWays()` and uses dedicated `apkpure` / `apkmirror` search handlers.
  - `app/Services/Agent/AppAgent.php`: forwards `allow_beta` & `prefer_arch` across `look()`, `take()`, `search()`, `test()`; adds `apkpure.com`, `apkpure.net`, `apkmirror.com` to `official_host`; includes version in `$seen` for ephemeral downloads; flags `link_only` on ephemeral APKMirror `download.php` links with a clear Persian `waiting` warning.
  - `app/Http/Controllers/V1/Admin/AppStoreController.php` & `scripts/patch_admin_products.py` (repatched `umi.js` & `umi-fa.js`): `probeUrl()` resolves APKPure/APKMirror pages directly via `AppFinder` (so APKPure JSON API works even without HTML) and returns `ephemeral` with UI warning.
- **Docs & tests:**
  - Updated `docs/agents.md`.
  - Added unit coverage in `tests/Unit/AgentReadingTest.php` and end-to-end feature coverage in `tests/Feature/AppAgentTest.php` covering every APKPure & APKMirror page kind, fallback, XAPK/BUNDLE rejection, semantic sorting, canonicalization updates, search, `link_only` ephemeral warning, `probeUrl`, and Cloudflare challenge stop.

Validation performed
- `php -l` passed on all 6 created/modified PHP files.
- `python3 scripts/patch_admin_products.py` patched both admin bundles cleanly (`--check` verified below).
- PHPUnit 9.6.35 (each suite executed individually, offline against `LittleSite`):
  - `AgentReadingTest`: 20/20 passed (364 assertions)
  - `AudioTagsTest`: 21/21 passed (2093 assertions)
  - `AgentBrainTest`: 12/12 passed (98 assertions)
  - `MusicTest`: 21/21 passed (474 assertions)
  - `StoreCatalogTest`: 8/8 passed (61 assertions)
  - `MusicAgentTest`: 21/21 passed, 1 root-only skipped (132 assertions)
  - `AppAgentTest`: 22/22 passed (175 assertions)
- Chromium browser suite (`node --test tests/AdminMusicBrowserTest.cjs`): 10/10 passed.

Unresolved risks / not checked
- Live server IPs may encounter Cloudflare Turnstile on APKMirror HTML pages or APKPure HTML listing pages; `WebReader` deliberately does NOT bypass challenges (stops cleanly with a Persian error), while APKPure single-app pages and search use APKPure's JSON API (`tapi.pureapk.com`) and APKMirror app pages automatically fall back to `/feed/` RSS when HTML fails.
- APKMirror `download.php` tokens expire quickly; operators should keep `link_only` OFF for APKMirror sources (server-hosted mode), whereas APKPure works in both server-hosted and `link_only` modes.

## Active handoff - 2026-12-26 - Antigravity - Manual Skipped-Item Override, Guaranteed App Version Updates, Zero-Disk Online Streaming & Broader Site Intelligence

Owner requested four major upgrades for `Irboard` (`main`, based on `502fa6d`):
1. Manual override for skipped/over-quota items (`از قبل در سایت بود یا از سقف روزانه بیشتر بود`).
2. Guaranteed app version detection & update after upload or URL update.
3. Online streaming / direct external link mode (without storing audio/installer files on our server) for both Music and Apps.
4. Deeper intelligence, expanded source parameters, and broader compatibility with Iranian & foreign websites.

What changed
- **Manual override for skipped/over-quota items (`old`/`duplicate`/`rejected`/`offered`):**
  - `app/Services/Agent/Agent.php`, `app/Http/Controllers/V1/Admin/AgentController.php`, `app/Services/Agent/MusicAgent.php`, `app/Services/Agent/AppAgent.php`:
    - `Agent::again(array $ids, bool $publish = false)` supports `OFFERED`, sets `anyway=true` only for `SAME` (preserving duplicate/takeover safety), sets `manual=true` for `OLD`/`REFUSED` (propagated via `AppAgent::SAID`) to bypass automatic source filters and daily `per_day` limits, and sets `publish_now=true` when `publish=true`.
    - `Agent::items()` adds `'old'` state group and escaped `q` search across `name`, `note`, `url`.
    - `Agent::setting()` safely falls back to defaults on `QueryException` when `v2_agent_setting` has not been migrated yet.
  - `scripts/admin_music.js`: upgraded `کنار گذاشته` (`left`) tab with search input, multi-select checkboxes, per-row `افزودن دستی` / `افزودن و انتشار`, and bulk `افزودن دستی انتخاب‌شده‌ها` / `افزودن و انتشار فوری`.
- **Guaranteed App Version Detection & Auto-Update:**
  - `app/Http/Controllers/V1/Admin/AppStoreController.php`, `routes/web.php`:
    - `saveApp()` auto-detects/normalizes version from local `StoreFiles` (`AppPackage::read()`) or changed external `downloadUrl`, never wiping valid versions, and marks `external` + `updated_at`.
    - Added `POST /appstore/upload-app` (`uploadApp()`) validating APK/EXE/MSI, extracting real version/size/icon, and updating existing catalog entries in place (`apply=true`).
    - Added `POST /appstore/probe-url` (`probeUrl()`) probing direct external URLs or app webpages (auto-upgrading `http://` -> `https://` when available) without storing installer bytes on disk.
  - `app/Services/Agent/AppFinder.php`, `AppAgent.php`, `AgentController.php`, `scripts/admin_music.js`, `scripts/patch_admin_products.py`:
    - Added `AppFinder::cleanVersion()` (stripping Persian/English prefixes & parenthetical tags), Persian/English version labels, `WebPage::appVersion()`, admin `نسخه در فروشگاه` edit field in `editApp` (`agent/item/accept` `version` param), and Store Admin upload (`#apUp`) + direct-link probe (`#apPr`) + `🌐 لینک مستقیم` badge.
- **Zero-Disk Online Streaming / Direct External Links (Music + Apps):**
  - `app/Services/MusicFiles.php`, `app/Http/Controllers/V1/Guest/MusicStreamController.php`, `routes/web.php`:
    - Added zero-migration atomic external stream URL registry (`storage/app/music-streams.json`), automatically cleaned on `MusicFiles::delete()`.
    - Added `GET`/`HEAD /music/t/{hash}.{format}` (`MusicStreamController@redirect`) returning `302 Found` to external stream URLs (100% compatible with existing `drmobile` Android & Windows clients).
  - `app/Services/Agent/WebReader.php`, `app/Services/MusicLibrary.php`, `app/Http/Controllers/V1/Admin/MusicController.php`, `app/Http/Routes/V1/AdminRoute.php`:
    - Added `WebReader::inspectAudio()` (transient read computing real SHA-256 + ID3 tags + size and deleting temp file immediately -> 0 audio bytes kept on server disk; auto-upgrades `http://` -> `https://`).
    - Added `POST /music/track/probe` and `POST /music/track/stream` (supporting both probed exact-SHA mode and `probe=false` geo-blocked CDN mode with `size=0`), editable `stream_url` in `saveTrack()`, conditional `stream_url` in `catalogue()` (leaving local tracks at exact 11 keys), and excluded external-only tracks from `MusicLibrary::files()` (Iran mirror sync).
  - `app/Services/Agent/MusicAgent.php`, `AppAgent.php`, `AgentBrain.php`, `scripts/admin_music.js`:
    - Wired `options.link_only` in both MusicAgent and AppAgent (zero local audio/installer files on disk; HEAD-verified per-ABI `remoteBuilds()`; plain-HTTP external app warning), `AgentBrain` scoring reasons, `🌐 افزودن لینک پخش آنلاین` modal, and `🌐 پخش آنلاین` filter/badge.
- **Broader Site Compatibility & New Parameters:**
  - `app/Services/Agent/WebPage.php`, `SongFinder.php`, `AppFinder.php`, `Agent.php`:
    - Added XML Sitemap (`sitemap.xml` / `<urlset>` / `<sitemapindex>` sorted newest-first by `<lastmod>`), WordPress `.wp-playlist-script` + APlayer/jPlayer JS tracklists (`playerTracks()`), O(n) brace-balanced SPA hydration (`__NEXT_DATA__`, `__NUXT_DATA__`, `window.__INITIAL_STATE__`), `og:audio` / `music:musician` / HTML5 Microdata, and info-table `appVersion()`.
    - Added source options: `link_only`, `max_age_days`, `fetch_lyrics`, `prefer_persian` (Music) and `link_only`, `prefer_arch` (`universal`/`arm64-v8a`/`armeabi-v7a`), `max_age_days` (Apps).
- **Admin bundles, cache-busting, docs & tests:**
  - Repatched `public/assets/admin/umi.js` and `public/assets/admin/umi-fa.js` via both `scripts/patch_admin_music.py` and `scripts/patch_admin_products.py`; bumped cache-buster to `-music-2` in `resources/views/admin.blade.php`.
  - Updated `docs/agents.md` and `docs/music.md`.
  - Expanded PHPUnit suites (`AgentReadingTest`, `AgentBrainTest`, `MusicTest`, `StoreCatalogTest`, `MusicAgentTest`, `AppAgentTest`) and Chromium suite (`tests/AdminMusicBrowserTest.cjs`).

Validation performed
- `php -l` passed on all 22 modified/added PHP files.
- `python3 scripts/patch_admin_music.py --check` and `python3 scripts/patch_admin_products.py --check` both passed (`changed: false`).
- PHPUnit 9.6.35 (offline against `LittleSite`):
  - `AgentReadingTest`: 19/19 passed (296 assertions)
  - `AudioTagsTest`: 21/21 passed (2093 assertions)
  - `AgentBrainTest`: 12/12 passed (98 assertions)
  - `MusicTest`: 21/21 passed (474 assertions)
  - `StoreCatalogTest`: 8/8 passed (61 assertions)
  - `MusicAgentTest`: 21/21 passed, 1 root-only skipped (132 assertions)
  - `AppAgentTest`: 20/20 passed (136 assertions)
- Chromium browser suite (`node --test tests/AdminMusicBrowserTest.cjs`): 10/10 passed.

Unresolved risks / not checked
- Live production Nginx rewrite check: `/music/t/{hash}.{format}` `302 Found` redirect requires Nginx to pass missing `/music/t/*` files to Laravel (`try_files $uri $uri/ /index.php?$query_string;`, which is standard in V2Board/Irboard setups); if an operator has a custom static `location ^~ /music/` block returning `404` without `@laravel`, they should keep `try_files $uri /index.php?$query_string;` on `/music/t/`.
- Live external scraping against third-party websites was not run from this sandbox; all parsers and streaming flows were verified end-to-end against local `LittleSite` HTTP fixtures and headless Chromium.

## Active handoff - 2026-12-26 - Antigravity - Low-RAM Visual, Text, Lyrics & Discovery Intelligence Upgrade (`AgentBrain` v2)

Owner asked to push the lightweight AI further so it stays fast on weak hardware
while being much smarter at discovering items, extracting/cleaning texts, and
selecting covers/icons (`Irboard`, `main` based on `afc0236`).

What changed
- `app/Services/Agent/WebPage.php`:
  - Added `pictures(string $hint, bool $square)` multi-candidate image collector
    that pre-ranks JSON-LD, `og:image`, `twitter:image`, `<picture><source srcset>`,
    `<img>` (`srcset`/`data-src`), WordPress uncropped originals (`-150x150` -> full),
    and `apple-touch-icon` before downloading, penalizing logos/banners/ads/spacers;
    updated `picture()` to return the top-ranked candidate.
  - Added `lyrics()` Persian/English song lyrics extractor (dedicated lyric containers
    and `متن آهنگ` / `Lyrics` headings, stripping channel ads, URLs, and credits).
  - Added `musicCredits()` inline label extractor (`خواننده:`, `نام آهنگ:`, `آلبوم:`, `سبک:`)
    and `paragraphs()` clean body paragraph extractor for extractive app summaries.
- `app/Services/Agent/AgentBrain.php` (schema `v = 2`, still compact in `v2_agent_setting`):
  - **Perceptual Visual AI (low-RAM 9×8 GD buffer, <2 ms, ~20 KB RAM):**
    - `analyzeImage()` computes resolution, squareness, luminance contrast, alpha
      blankness, and a 64-bit perceptual dHash (with quantized RGB tagging for flat
      icons so distinct solid colors never collide).
    - `hamming()`, `isSiteLogo()`, `rememberImage()` learn cross-URL/cross-format
      site-logo fingerprints (Hamming `<= 6` across 3+ distinct entities per host)
      and expose `logos_blocked` in `summary()`.
  - **Smart Text & Mood AI (pure PHP, zero ML):**
    - `cleanWatermark()` strips `@channel`, `t.me/...`, URLs, and Iranian/foreign
      site stamps (using UTF-8 safe `/u` regex trimming).
    - `cleanAppAbout()` builds clean 1–2 sentence extractive app descriptions free
      of SEO download fluff (`دانلود رایگان ... با لینک مستقیم از فارسروید`).
    - `inferMoodWords()` infers Persian genre/mood tags from song lyrics + title
      (requiring `>= 2` signals for high precision).
  - **Smart Discovery & Fuzzy Search AI:**
    - `scoreLink()` & `rankLinks()` classify page links with Unicode word boundaries
      so tutorials, news, biographies, and music videos are filtered out and real
      song/app pages are probed first (fewer wasted HTTP requests on weak servers).
    - `expandQueries()`, `fuzzyScore()`, and `bigramDice()` provide typo-tolerant
      search (`شادمه` ↔ `شادمهر`) and media-type mismatch penalties.
- `app/Services/Agent/SongNames.php`, `SitePages.php`, `Agent.php`, `SongFinder.php`,
  `AppFinder.php`, `MusicAgent.php`, `AppAgent.php`, `app/Services/MusicLibrary.php`:
  - Expanded Persian↔English `ALIASES` for Iranian artists and popular apps.
  - Wired `AgentBrain` link scoring, query expansion, fuzzy matching, and dead
    search-endpoint skipping into `SitePages::likely()` / `search()`, `SongFinder::songLinks()`,
    and `AppFinder::links()`.
  - Added `SongFinder::fromPageFiles()` so single-song/album sources retain full
    lyrics, credits, JSON-LD, and ranked pictures without extra HTTP requests.
  - Wired watermark cleanup, page credits, lyrics persistence (`MusicLibrary::addTrack`
    `lyrics` & `drop_picture`), mood fallback into sections, perceptual cover/icon
    selection, and extractive app descriptions into `MusicAgent` and `AppAgent`.
- Admin UI (`scripts/admin_music.js`, patched into `public/assets/admin/umi.js` and
  `umi-fa.js`): displays `logos_blocked` in the `🧠 هوش مصنوعی` modal.
- Tests & Docs:
  - Expanded `tests/Feature/AgentBrainTest.php` to 11 tests (90 assertions) covering
    perceptual dHash site-logo blocking across resized PNG/JPEG, lyrics/credits/mood
    extraction, extractive SEO-free app descriptions, and typo-tolerant discovery.
  - Updated `docs/agents.md`.

Validation performed
- `php -l` passed on all 16 PHP files (`app/Services/Agent/*.php`, `MusicLibrary.php`,
  `AgentController.php`, `tests/Feature/AgentBrainTest.php`).
- `python3 scripts/patch_admin_music.py --check` passed (`changed: false`).
- PHPUnit 9.6.35 (offline against `LittleSite`):
  - `AgentBrainTest`: 11/11 passed (90 assertions)
  - `AgentReadingTest`: 18/18 passed (269 assertions)
  - `MusicAgentTest`: 20/20 passed, 1 root-only skipped (113 assertions)
  - `AppAgentTest`: 19/19 passed (115 assertions)
  - `AudioTagsTest`: 21/21 passed (2093 assertions)
  - `MusicTest`: 20/20 passed (440 assertions)
  - `StoreCatalogTest`: 7/7 passed (35 assertions)
- Chromium browser suite (`node --test tests/AdminMusicBrowserTest.cjs`): 8/8 passed.

Unresolved risks / not checked
- Live production scraping against external Iranian music/app websites was not run
  from this sandbox; all new extractors and perceptual GD scoring were validated
  end-to-end against realistic local `LittleSite` fixtures and headless Chromium.

## Active handoff - 2026-12-26 - Antigravity - Lightweight local AI (`AgentBrain`) & improved Music/App agent parameters

Owner asked to improve agent parameters and build a lightweight, simple local AI
for both the App Agent and Music Agent (`Irboard`, `main` based on `96066c5`).

What changed
- `app/Services/Agent/AgentBrain.php` (new):
  - Zero-dependency local AI engine persisted in `v2_agent_setting` (`brain_music`,
    `brain_app`, auto-pruned to `MAX_FEATURES = 260`, `MAX_SECTIONS = 140`, no DB
    schema migration needed).
  - Smoothed log-likelihood-ratio (LLR) Naive Bayes online learner trained strictly
    from human admin decisions (`Agent::accept`, `Agent::refuse`, `MusicAgent::settle`),
    never from auto-publishes.
  - Calibrated `0..100` scoring with Persian explanations for songs (`scoreMusic`),
    fetched installers (`scoreApp`), and pre-download chart offers (`scoreOffer`).
  - Custom music section prediction (`predictSections`) from learned artist/keyword
    weights even for custom section names unknown to `SongPlaces::KINDS`.
  - Cross-script keyword filtering (`allowedByKeywords`, `isPersian`, `isRemixOrLive`),
    adaptive polling backoff (`nextInterval`, up to 4× on quiet sources with `>= 3`
    empty runs, instant reset on new items), and search source ranking (`rankSources`
    + `recordSearch`).
- `app/Http/Controllers/V1/Admin/AgentController.php` & `app/Services/Agent/Agent.php`:
  - Expanded global settings: `ai` (default `1`), `ai_learn` (default `1`),
    `ai_min_score` (default `65`, `0..95`), `reset_brain` (`music`/`app`/`all`).
  - Expanded Music `options`: `quality` (`0` = auto-best, `128`, `320`), `include`,
    `exclude`, `min_duration` (`15..600`, default `45`), `max_duration` (`0..7200`),
    `min_bitrate` (`0..320`), `lang` (`any`/`fa`/`foreign`), `skip_remix`, `min_score`.
  - Expanded App `options`: `include`, `exclude`, `max_mb` (`5..1024`, default `400`),
    `require_signed`, `allow_beta`, `keep_builds` (default `true`), `min_score`.
  - Restored `saveSource()` URL limit to `1000` (matching `v2_agent_source.address
    varchar(1000)` in `database/install.sql` for strict MariaDB).
  - Exposed `brain` summary and per-source `health` in `Agent::forAdmin()`.
- `app/Services/Agent/SongFinder.php` & `app/Services/Agent/MusicAgent.php`:
  - Added `quality = 0` (auto-best) support in `SongFinder::distance()` and fixed
    quality propagation through `SongFinder::look()`, `older()`, `archive()`,
    `fromFeed()`, `fromWpApi()`, `MusicAgent::look()`, and `MusicAgent::test()`.
  - Enforced `min_duration`, `max_duration`, `min_bitrate`, `include`/`exclude`,
    `skip_remix`, and `lang` on automatic discovery (plus preview in `test()`);
    integrated AI scoring gate (`score < min_score` holds in `waiting`), custom
    section prediction, and human feedback hooks.
- `app/Services/Agent/AppFinder.php` & `app/Services/Agent/AppAgent.php`:
  - Fixed `AppFinder::EARLY` regex (`\d*`) for numbered prereleases (`beta1`, `alpha2`),
    added `allowBeta` forwarding through `look()`/`at()`/`apps()`/`newest()`/`pick()`.
  - Wired `include`/`exclude`, `max_mb`, `require_signed`, `allow_beta`, `keep_builds`,
    `scoreOffer()` + AI priority sorting on `auto = true` charts (natural order kept
    on manual lists), `scoreApp()` auto-publish gate, and `feedback()`.
- Admin UI (`scripts/admin_music.js`, patched into `public/assets/admin/umi.js` and
  `public/assets/admin/umi-fa.js` via `scripts/patch_admin_music.py`):
  - Added `🧠 هوش مصنوعی` settings & memory dialog (`editBrain`), AI score badges
    (`🧠 ۸۸٪`) and reason lines on waiting/offered/history items, `بازهٔ هوشمند` pill
    on quiet sources, and collapsible `⚙️ فیلترهای هوشمند و پارامترهای پیشرفته` panel
    in `editSource()` while staying backwards-compatible with default payloads.
- Tests & Docs:
  - Added `tests/Feature/AgentBrainTest.php` (7 end-to-end tests) and expanded
    `tests/AdminMusicBrowserTest.cjs` (8 Chromium tests).
  - Updated `docs/agents.md`.

Validation performed
- `php -l` passed on all PHP files in `app/Services/Agent/`, `AgentController.php`,
  and `tests/Feature/AgentBrainTest.php`.
- `python3 scripts/patch_admin_music.py --check` passed (`changed: false`).
- PHPUnit 9.6.35 (offline against `LittleSite`):
  - `AgentBrainTest`: 7/7 passed (61 assertions)
  - `AgentReadingTest`: 18/18 passed (269 assertions)
  - `MusicAgentTest`: 20/20 passed, 1 root-only skipped (113 assertions)
  - `AppAgentTest`: 19/19 passed (115 assertions)
  - `AudioTagsTest`: 21/21 passed (2093 assertions)
  - `MusicTest`: 20/20 passed (440 assertions)
  - `StoreCatalogTest`: 7/7 passed (35 assertions)
- Chromium browser suite (`node --test tests/AdminMusicBrowserTest.cjs`): 8/8 passed.

Unresolved risks / not checked
- Live production MariaDB/MySQL panel run was not executed from this sandbox; all
  schema constraints (`TEXT` / `VARCHAR(1000)`) and API/UI flows were verified
  against SQLite fixtures and headless Chromium.

## Active handoff - 2026-12-26 - Antigravity - Farsroid / ranked chart pages & Base64/AJAX download-box compatibility

Owner asked to make the agent compatible with pages like
`https://www.farsroid.com/most-downloaded-apps-of-month/` (`Irboard`, `main`
based on `b289f24`).

What changed
- `app/Services/Agent/WebPage.php`:
  - Expanded `FRAME` to exclude `sidebar-*`, `related-*`, `similar-*`,
    period/nav/filter/sort tabs, and WordPress mega/mobile/sub menus.
  - Fixed `inFrame()` so `<article>`/`<main>` clears `<header>` chrome while
    continuing ancestor traversal (so `<aside class="sidebar-single"><article>`
    and `<section class="related-posts"><article>` are properly treated as frame).
  - Upgraded `cardLinks()` to support body heading links outside `<article>`/`<main>`,
    `<a>` wrapping `<h1>`-`<h4>`, titled links (`.post-title`/`.app-title`/etc.),
    and headingless compact ranked charts (`<li>`/`<tr>`/repeated card divs with
    `<img>` + `<a>`), plus better lazy-image placeholder skipping.
  - Added `encodedFiles()` inside `files()` to decode chunked Base64 JSON
    download boxes (Farsroid's `#secure-json [data-j]`), single Base64 data
    attributes (`data-b64`/`data-json`/`data-links`), and inline JS `atob(...)`
    (including concatenated strings), preserving item labels/titles for mod & ABI
    filtering.
  - Added `downloadBoxUrls()` to detect WordPress AJAX download boxes
    (`data-post-id` / `data-post-version` -> `/api/download-box/?post_id=...`
    and `data-download-api` / `data-ajax-url`).
- `app/Services/Agent/SitePages.php`:
  - Preserved `@cards` whenever cards span 2+ shapes OR strip non-card clutter
    (tabs/banners/chrome) from a shared root `/{s}` shape, and boosted `@cards`
    priority in `likely()`.
- `app/Services/Agent/AppFinder.php` & `app/Services/Agent/SongFinder.php`:
  - Added `AppFinder::isBlocked()` so explicit `"بدون مود"` / `"غیر مود"` /
    `"unmodded"` originals are not falsely blocked by `NEVER`.
  - Added AJAX download-box fetching (`fromDownloadBox()`) in `AppFinder::behind()`.
  - Added multi-sample probing (up to 3 links per group, capped at 8 opens total)
    and non-frame list filtering in both `AppFinder::links()` / `look()` and
    `SongFinder::songLinks()` so a Mod-only/XAPK-only/dead #1 item never breaks
    discovery of the rest of the chart.
  - Upgraded `AppFinder::named()` for leading chart rank prefixes (`1. `, `2- `,
    `#2 `, `۱- ` without breaking `7-Zip`/`1Password`), Farsroid's ` -<Persian>`
    and Persian semicolon `؛` separators, `مخصوص اندروید`, and trailing `+ مود`.
- Tests & Docs:
  - Added unit tests in `tests/Unit/AgentReadingTest.php` and end-to-end
    Farsroid ranked-chart + `#secure-json` + AJAX download-box + compact grid
    tests in `tests/Feature/AppAgentTest.php`.
  - Updated `docs/agents.md`.

Validation performed
- `php -l` passed on all modified PHP files.
- PHPUnit 9.6.35 (offline against `LittleSite`):
  - `AgentReadingTest`: 18/18 passed (269 assertions)
  - `MusicAgentTest`: 20/20 passed, 1 root-only skipped (113 assertions)
  - `AppAgentTest`: 19/19 passed (115 assertions)
  - `AudioTagsTest`: 21/21 passed (2093 assertions)
  - `MusicTest`: 20/20 passed (440 assertions)
  - `StoreCatalogTest`: 7/7 passed (35 assertions)

Unresolved risks / not checked
- `farsroid.com` itself was unreachable from this sandbox (connection timed out),
  so real DOM/download-box patterns (`#secure-json [data-j]`, `data-post-id`,
  `.post-item-wide`, `.sidebar-single`, `most-downloaded-apps-of-*` tabs) were
  reconstructed from public open-source Farsroid parsers (`ImranR98/Obtainium`,
  `IHosseini083/froidapi`) and verified end-to-end against `LittleSite` fixtures.

## Active handoff - 2026-12-26 - Antigravity - Smart compatibility upgrade for Music & App agents (Iranian & foreign sites)

Owner asked to make the music and app agents smart and compatible with most
Iranian and foreign music & app websites (`Irboard`, `main` based on `3ae94f2`).

What changed
- `app/Services/Agent/WebReader.php`:
  - Raised redirect limit to `10` and URL length limit to `2048` (long Persian
    percent-encoded and signed CDN URLs).
  - Added per-request in-memory cookie jar (`Set-Cookie` -> domain/path/Secure
    scoped `Cookie` replay across redirect chains), HTTP `Refresh:` redirect
    support (skipping interstitial body bytes), `Content-Range` total size on
    `206`, improved RFC 5987 `Content-Disposition` decoding, URL query filename
    fallback, `Referer` + extra request headers on `page()`, single Chrome-UA
    retry on bot-blocking HTTP `403`/`406` (only when `robots.txt` permits and
    not on `x-ratelimit-remaining: 0`), and bounded `429` `Retry-After` retry.
- `app/Services/Agent/WebPage.php`:
  - Fixed Elementor (`elementor-widget*`) and `<article><header>` content links
    being misclassified as site chrome (`frame`), while still marking sticky
    players and sidebars as `frame`.
  - Added Schema.org JSON-LD parsing (`@graph`, `MusicRecording`,
    `SoftwareApplication`, `ItemList`), M3U/M3U8 & PLS playlists (excluding HLS
    `#EXT-X-*` streams), Bandcamp `data-tralbum`, `<meta http-equiv="refresh">`,
    action buttons (`data-url`/`data-href`/`data-download`/`onclick`/GET forms),
    semantic `cardLinks()`, `artists()`, `nextPage()`, broader `searchForm()`,
    leading/trailing site-name cleanup in `title()`, `srcset` cover extraction,
    and JS URL extraction supporting spaces & query tokens.
- `app/Services/Agent/SitePages.php`:
  - Dotted package IDs in `shape()`, multi-category sibling URL merging
    (`/software/{s}/{s}.html`), and `@cards` grouping for heterogeneous
    homepages.
  - Upgraded `search()` with Persian↔English fallback queries, WP REST
    `type=post`, `wp_html` (`/?s=`), `/search/` path search, F-Droid search,
    and Internet Archive search.
- `app/Services/Agent/SongNames.php` & `app/Services/Agent/SongPlaces.php`:
  - Fixed Persian ZWNJ (`\x{200C}`) handling, leading site names, Bandcamp
    `Song | Artist` splitting, foreign media suffixes (`Official Audio`,
    `Lyric Video`, `(2025)`), bidirectional Persian↔Latin alias + phonetic
    consonant-skeleton matching in `answers()`, `searchFallback()`, and
    expanded genre mapping.
- `app/Services/Agent/SongFinder.php` & `app/Services/Agent/MusicAgent.php`:
  - Added Internet Archive (`archive.org/details/...`) metadata adapter,
    M3U/PLS playlists, Bandcamp tracks, WP REST `/wp-json/wp/v2/posts` fallback,
    indirect audio button/interstitial probing (`behind()`), frame-only sticky
    player filtering, Persian digit bitrate detection (`۳۲۰`/`۱۲۸` + `hq`/`lq`),
    smart `rel="next"` pagination, and JSON-LD / artist link metadata merging.
- `app/Services/Agent/AppFinder.php` & `app/Services/Agent/Agent.php`:
  - Added native adapters for GitHub (multi-release scan + optional
    `GITHUB_TOKEN` + automatic HTML `/releases/latest` + `expanded_assets`
    fallback on 403 rate limit), GitLab, Codeberg, F-Droid, and SourceForge,
    plus external official release host following and RSS/Atom app feeds.
  - Added bilingual mod/crack/keygen filtering, OBB/data & non-target OS
    button skipping, `data-url`/`meta refresh`/JSON-LD probing, prefix+suffix
    site-stamp stripping, Persian digit version/title parsing, and `2048`-char
    source URL validation.
- Tests & Docs:
  - Extended `tests/fixtures/little-site.php` with `need_browser`, `need_cookie`,
    and redirect headers.
  - Added unit tests in `tests/Unit/AgentReadingTest.php` and real-HTTP feature
    tests in `tests/Feature/MusicAgentTest.php` and `tests/Feature/AppAgentTest.php`.
  - Updated `docs/agents.md`.

Validation performed
- `php -l` passed on all 16 modified/agent PHP files (PHP 8.3.6).
- PHPUnit 9.6.35 (all offline against `LittleSite` local HTTP server):
  - `tests/Unit/AgentReadingTest.php`: 17/17 passed (254 assertions)
  - `tests/Feature/MusicAgentTest.php`: 20/20 passed, 1 skipped (root-only `posix_geteuid() === 0` test) (113 assertions)
  - `tests/Feature/AppAgentTest.php`: 18/18 passed (110 assertions)
  - `tests/Unit/AudioTagsTest.php`: 21/21 passed (2093 assertions)
  - `tests/Feature/MusicTest.php`: 20/20 passed (440 assertions)
  - `tests/Feature/StoreCatalogTest.php`: 7/7 passed (35 assertions)

Unresolved risks / not checked
- Live external internet websites (Iranian or foreign) were NOT probed from
  this sandbox; all HTTP flows and platform adapters were verified against
  `LittleSite` test fixtures reproducing real-world site behaviors.
- Sites gated by interactive JavaScript challenges (Cloudflare Turnstile /
  CAPTCHA / SPA-only client rendering without SSR/JSON-LD/RSS/API) remain
  intentionally unsupported without a headless browser and cannot be bypassed.
- Production server has not been touched or deployed.

## Active handoff - 2026-12-25 - Claude - music page of the app, and agents that fetch songs and apps

Owner asked for an online music player in the app (sections the admin makes,
online playing without limit, 10 downloads a day per user) and for two agents
on the server: one that brings new songs from lists and sites the admin names,
one that does the same for the store's apps. Branch
`claude/nice-ramanujan-g8xq7n`, on `main` `cbed669`. **Merged into `main` on
2026-12-25**: the owner asked for that, to update the server themselves with
`update.sh`. Whether the server has it is for them to say; nobody else has
deployed it. The relay (`drmobjay`) and the app have branches of the same name,
**not merged**: users see the music only with an app that has its page.

What is here
- Music: `docs/music.md` has the files, the tables and the whole API.
  `app/Services/Music{Library,Files,Uploads,Usage}.php`, `AudioTags.php`,
  `V1/{User,Admin,Mirror}/MusicController.php`, `music:clean`, models
  `MusicSection`, `MusicTrack`.
- Agents: `docs/agents.md`. `app/Services/Agent/*`, `StoreFiles.php`,
  `V1/Admin/AgentController.php`, `V1/Mirror/AppStoreController.php`,
  `agent:run` (scheduled every minute, started only when due).
- Store: `StoreCatalog` writes its list by renaming a finished file, and
  everything that changes it takes `StoreCatalog::hold()` first, so an admin
  and the agent cannot undo each other. An entry may carry `urls` (a build for
  each processor), which the app has always understood.
- Web admin: page `#/music` (songs with uploads of whole folders, sections,
  agent, statistics, settings) and a tab "ایجنت برنامه‌ها" on the store page.
  Source `scripts/admin_music.js`, put into both bundles by
  `scripts/patch_admin_music.py`; the store page's own patch script got the
  tab, and a late answer for one tab no longer draws over the next.
- `database/install.sql` and `update.sql`: seven `v2_music_*` and three
  `v2_agent_*` tables. Old versions of the app ask for none of this.

Checked here
- Panel suite: 882 tests in three parts, 0 failures, 214 skipped (they need
  services this machine has not). The new tests fetch from a real little web
  server (`tests/fixtures/little-site.php`) with real APK and EXE files made
  for this, signed with throwaway keys (`tests/fixtures/agent`).
- MariaDB: a new install and an updated old one end up with the same music and
  agent tables; `update.sql` twice in a row does no harm.
- The scheduled event started as root on a copy of the panel with MariaDB and
  Redis: everything it wrote belonged to the owner of `storage/`, two runs at
  once did the work once.

- The web admin's page against a real copy of the panel in Chromium (desktop,
  phone width, dark): uploads, listening, editing, sorting, both agents with
  `agent:run` in between. `tests/AdminMusicBrowserTest.cjs` (7 tests, also in
  `ci.yml`) covers it with a made-up panel.
- 2026-12-25: the app's own code (its management pages and uploads, `drmobile`
  branch of the same name) against a copy of the panel with MariaDB and nginx,
  and `MusicTest`, `MusicAgentTest`, `AppAgentTest`, `ProductStoreTest` and
  `StoreCatalogTest` on MariaDB instead of SQLite. Repaired after that:
  "look now" pressed twice in a second said that the source was not there
  (MySQL only counts rows that change); an app whose source was dropped and
  added again came into the store a second time once an admin had renamed it
  (it is known by its file now); a wanted name whose song came another way was
  searched for every day; in the web admin a late answer took away what was
  just being typed into the settings. Duplicates are listed among what was left
  out, no longer among the trouble.
- 2026-12-25, everything read a second time, with trials as the server really
  runs (webman as root, as `install.sh` sets it up). Repaired:
  - `AgentRun.php`: folders that webman made as root for an admin's upload
    could not be written by the agent, which works as the owner of `storage/`;
    it stopped at once and no admin saw why. The command now gives those
    folders (only ours, only root's) to that owner first, with `lchown`:
    aaPanel has `chown` among its switched-off functions. Its lock is
    `storage/agent.lock`. Memory ends at 512 MB.
  - `StoreFiles.php`: an installer that is here already (its folder is named by
    its hash) is not written again. Before, an app found once more failed when
    somebody else had made that folder.
  - Two older files, not mine: `RequestLog.php` wrote every 512 KB piece of an
    uploaded song into the panel's log, and `MysqlLoggerHandler.php` failed on
    anything over 64 KB, which put the whole statement into
    `storage/logs/laravel-*.log` instead - some 1.4 MB a megabyte of music.
    Pieces are not noted any more; long values (a picture, too) are shortened
    until the row takes them.
  - `WebReader.php`: a file that was whole when a run broke off failed for good
    (status 416). `Agent.php`: a file that kills the process is given up after
    five tries; a day's log that cannot be written stops nothing.
  - Songs that came into a section (an upload, the agent) while its order was
    being changed were thrown out of it by saving. `section/tracks` takes `was`
    now, and gives the songs the section holds; the web admin and the app send
    it. Without it all is as before.
  - Tests: `PanelLogTest`, and new ones in `MusicTest` and `MusicAgentTest`;
    each fails without its repair. The three classes pass on MariaDB as well.
- 2026-12-25, before the merge, with PHP 8.1.2, which `install.sh` expects on a
  server (the runs above were on 8.3): the same 882 tests, 0 failures.
  Then `update.sh` itself, on a copy of the panel at `cbed669` with the data of
  one in use, MariaDB 10.11, Redis, webman as root behind nginx with
  `_server_configs/backend_rewrite.conf`, and php-fpm as the web user:
  - it went through in 9 seconds, and once more with nothing left to do;
  - 125 requests of the app, the site, the web admin and subscriptions were
    answered as before the update, but for the time of day in them;
  - afterwards a song of 60 MB came through nginx and php-fpm in 121 pieces,
    a user got it, and `agent:run` worked as root from the scheduler, before and
    after the web user had written there.
  Repaired after a look at the page there: its header said "مدیریت سفارش‌ها",
  the page whose place it takes (`admin_music.js`, tested). The older pages in
  that place (store, devices, smart bot, group tariffs) still say so.

Not done, or not checked
- Store links lead to the server in Iran only after `drmobjay` (branch of the
  same name) is deployed with its new `rewrite-fragment.conf`; until then to
  `app_url`. Both servers were run side by side here with real nginx: copying,
  the change of the links to Iran and back, and an outdated web server rule.
- No agent has read a real site yet. This machine has no free access to the
  internet; page shapes in the tests are imitations.
- `public/music` and `public/app-files` are not in the panel's backups.
- No server of the owner's has been touched or looked at.
- Seen, older, left as it is: `ThemeService::init()` waits in `while (true)` for
  `config("theme.<name>")`, which a running webman never gets to see. The first
  look at a theme without `config/theme/<name>.php` (a new install) hangs until
  webman reloads. A panel in use has the file.

## Active handoff - 2026-12-17 - Antigravity - deep audit, bug fixes & performance optimization

Owner asked for a deep review, debugging, bug-fixing, and performance optimization pass
across Irboard, then asked to apply the changes on GitHub. Branch `fix/deep-audit-stability-perf`
based on `main` (`ace8cc1`).

What it does
- Orders, payments & concurrency:
  - `OrderService::open()`, `openOnce()`, `reservePlan()` require `status === 1` under
    `Order::lockForUpdate()` inside transactions, closing double-fulfillment and wallet
    double-credit races. `OrderService::paid()` supports `requireZeroAmount` for free
    checkouts under lock. `OrderService::cancel()` locks `CardPayment` (`STATUS_CLAIMED`)
    before `Order` (consistent global lock order `CardPayment -> Order -> User`).
  - `User\OrderController::checkout()` locks the order during status check and metadata
    persistence before calling the gateway, and passes `requireZeroAmount: true` on the
    free path.
  - `LoyaltyService::payOrder()` / `unpayOrder()` keep `commission_balance` proportional
    when points pay or unpay an order.
  - `CardPaymentService::verifyWithDifferentAmount()` cancels the order before crediting
    wallet balance (eliminating AB-BA deadlock).
  - `ExpirePendingCardPayments` transitions pending card rows atomically and marks
    abandoned rows on already-paid orders as cancelled.
  - `ProductOrderService` moves `ExchangeService::getCurrentRate()` outside the DB
    transaction, locks the user before checking limits/pending orders, and requires
    `status === 1` in `fulfil()`.
  - `Guest\PaymentController::notify()` lets `status === 2` orders through to gateway
    verification so verified late payments reconcile to wallet; `PaymentService::pay()`
    passes `order_id`; `routes/web.php` binds `ZibalPayment` default; `Admin\PaymentController`
    clears payment config caches on show/save/drop.
  - `CheckCommission` excludes refunded-to-wallet `status = 4` orders from auto-approval.
- Security & admin/staff controllers:
  - `AuthController::register()` checks existing email before testing OTP, adds 5-attempt
    OTP lockout, and `CommController` uses `random_int(100000, 999999)`.
  - `Staff\ResellerController` enforces non-admin/non-staff customer scoping, revokes
    sessions on ban/email change, clears `password_salt` on password change, blocks
    hidden/custom plans, clamps discount `[0, 100]`, locks customer row, and sets
    `expired_at = null` for `onetime_price`.
  - `Admin\UserController` allowlists filter/sort inputs, guards `allDel()`, null user
    checks, lock on `deleteReservedPlan()`, and fixes `dumpCSV()` units/typos.
  - `Admin\OrderController` fixes email `like` filter; `Admin\PlanController::drop()`
    guards missing id; `User\UserController` locks `newPeriod()`, guards null plan in
    `redeemgiftcard()`, and maps reserved plan period keys properly.
- Cron, jobs, Horizon & Telegram bot:
  - `CheckPendingPayments` adds `Cache::lock`, filters unused tracks, restores
    wallet/points/coupons/stock on expiry, and avoids stale model overwrites.
  - `AuditPayments` uses Unix timestamps and chunked/batched queries; `MirrorBuild` skips
    pruning when `--user` or `--limit` is passed; `ResetTraffic` fixes missing `break;`
    in `case 3:`, wraps lock in `try/finally`, chunks updates; `SendRemindMail` filters
    in SQL + `chunkById(500)`; `TrafficUpdate` sorts IDs and chunks updates; `CheckRenewal`
    caches plans, locks user before balance check, moves side effects after commit;
    `CheckTicket` uses a single indexed `UPDATE`; `SendScheduledBackup` runs in background
    with `pipefail`, avoids stdout pipe deadlock, and checks exit code; `Kernel.php` adds
    `withoutOverlapping()` to `check:ticket` and `send:remindMail`.
  - `StatServerJob` uses atomic `StatServer::upsert()`; `TrafficFetchJob` preserves
    idempotency marker after committed addon charge; `SendEmailJob` purges `mail.manager`,
    removes `sleep(2)`, redacts SMTP password; `config/horizon.php` sets `memory_limit`
    to 64 MB.
  - Telegram `Edit`, `Admin`, `Search` commands fix Toman `/ 100` / `* 100` bugs,
    broad-match default filter, timestamp queries, password hash disclosure, and broken
    `v2_stat` query; `TelegramBotService` caches positive channel membership (180s),
    memoizes plugin commands, persists settings via `BotSetting::set()`, and guards null
    card payments.
- Runtime, hot paths, protocols & schema:
  - `start.php` wraps request handling and OB cleanup in `try/finally`, rolls back
    leftover transactions, and resets auth guards & locale; `webman.php` fixes zombie
    killing, worker count, and `free -m` parsing; `WebmanRequest`, `Language`, `UAfilter`,
    `Client`, `CORS` harden per-request state, nullable headers, and division-by-zero.
  - `UniProxyController` restores `memory_limit` in `finally` and avoids double
    `json_encode()`; `ServerService` rewrites `getAvailableUsers()` correlated subquery
    into a 2-branch `UNION` and avoids redundant `parent_id`/`lastCheckAt` work;
    `ProtocolRegistry` and `ClientController` cache protocol discovery statically;
    `StatisticalService` uses indexed `record_at` and fixes Toman units.
  - Protocol fixes in `default.hiddify.json`, `Singbox`, `SingboxOld`, `Clash*`, `Stash`,
    `Shadowrocket`, `Helper.php`, and `UserService`.
  - `database/install.sql` and `database/update.sql` add hot-path composite/lookup indexes
    and widen `v2_stat` totals (`order_total`, `paid_total`, `commission_total`) to
    `bigint(20)`.
  - `tests/Feature/DeepAuditRegressionTest.php` adds 15 feature regression tests.

Validation that actually ran
- PHP syntax lint across all PHP files (`app`, `config`, `database`, `routes`, `tests`,
  `start.php`, `webman.php`): 0 errors.
- Full PHPUnit suite with `IRBOARD_NODE_SIMULATION=1 REDIS_HOST=127.0.0.1` (in-memory
  SQLite + local Redis): 794 tests, 15,212 assertions, 0 errors, 0 failures, 0 warnings,
  0 risky, 0 skipped.
- `python3 tests/WebmanLifecycleTest.py`: OK.
- `python3 tests/NodePortProbeTest.py`: 18 tests OK.
- `python3 tests/NodePortsAgentTest.py`: 23 tests OK.
- `node --test tests/AdminPriceInputTest.cjs`: 11/11 pass.

Not run / risks
- Not yet run locally against live MySQL 8 / MariaDB, production data, live Telegram API,
  or live Zibal gateway (GitHub Actions CI will run the MariaDB schema, installer, and
  multi-PHP matrix checks on the PR).
- On production deploy, apply `database/update.sql` and restart `webman` + `horizon`.

## Previous handoff - 2026-12-16 - Claude - loyalty points for past purchases (loyalty:backfill)

Owner asked that every account, old and new, gets the points of its existing purchase
history. Owner chose: purchase points plus the back-to-back bonus (replayed), and one
Telegram notice per account. Branch claude/loyalty-backfill on main 0c3bc98 (PRs 75-77
merged). No PR opened yet.

What it does
- `php artisan loyalty:backfill` reports only (nothing written). `--apply` credits;
  `--no-notify` skips the Telegram notice; `--user=ID` one account; `--per-second=20`
  notices queued per second. Apply refuses while loyalty_enable is off; the report runs
  whenever the schema is there.
- Purchase points, exact: every opened order (status 3, or status 4 only when an opened
  order's surplus_order_ids names it; a status 4 late payment that went to the wallet never
  opened) with no v2_loyalty_log row gets one row of type 'history' worth
  LoyaltyService::pointsFor() (top-ups 0, refunds negative), order_id set, so the unique key
  and the live "row exists" check keep it once. A second run credits nothing.
- Bonus, a replay: the account's plan and end date are rebuilt from its orders by today's
  rules (buyByPeriod: change and no-carry renewal start now, else from the end; one-time no
  end; tailored package its days; a reserved plan counts at purchase and takes effect at
  v2_reserved_plans.activated_at, a waiting or cancelled one not yet). The 3rd and 6th of a
  run get 'streak' rows like live ("TRADE_NO #n"); an order with any streak row is skipped.
  Only orders before the account's first live 'order' row or first points-paid order are
  replayed (the live run counted the rest). If the live run has not counted anything, the
  account's loyalty_streak / loyalty_streak_order are set to the replay's end, so the next
  live purchase continues the run.
- An account whose history is worth <= 0 in total (refunds to wallet) is left alone and
  counted in the report.
- Notice after commit, not for banned accounts or without telegram_id/bot token:
  "🎁 بابت N خرید قبلی شما X امتیاز ..." (+ "🔥 جایزهٔ خریدهای پشت‌سرهم: B") and the usual
  balance/footer. SendTelegramJob is dispatched with delay floor(k / per-second).
- Bot history shows 'history' rows as "خرید قبلی".

Files
- app/Services/LoyaltyHistoryService.php (new), app/Console/Commands/LoyaltyBackfill.php
  (new), tests/Feature/LoyaltyBackfillTest.php (new, 19 tests).
- app/Services/LoyaltyService.php: log() and notify() public, notify() takes a delay.
- app/Services/OrderService.php: periodEnd() public static (same body).
- app/Services/Telegram/TelegramBotService.php: 'history' label.
- database/install.sql, database/update.sql: log type column comment lists 'history'.

Validation that actually ran
- LoyaltyBackfillTest 19 tests. Full phpunit 779 OK, 214 skipped (the opt-in
  NodeLifecycleSimulationTest, as before).
- 19 mutations, each fails a test: all/no status 4, logged orders recredited, cutoff from
  live rows or from points-paid orders ignored, queued plan at purchase, tailored days
  ignored, bonus dedupe, negative accounts credited, live state overwritten, banned told,
  carry-over always/never, gaps ignored, --no-notify, --user, apply while off, dry run
  writing, bot label.
- Local MariaDB 10.11 + Redis queue, schema from install.sql, 2,000 synthetic accounts and
  11,338 orders (random renewals, gaps, changes with surplus, refunds, top-ups, cancelled,
  pending, reserved, tailored, 84 live accounts): report 2.6 s; apply equals the report;
  balance = sum of rows and = last row's balance for every account; no history row on an
  unopened/top-up/foreign order or a never-offset status 4; no order with two bonuses; no
  replayed bonus at or after a live order; 505 notices in send_telegram (20 ready, the
  rest delayed over ~25 s); second apply: 0.

Not run / risks
- Not run on production data, MySQL 8, live Telegram or Horizon actually sending the
  delayed jobs.
- The bonus is an estimate: plans set by hand, gift cards, trials and later rule changes
  are not in the order table. The points are exact at today's loyalty_toman_per_point.
- If some accounts bought after loyalty went live but before the backfill, their live run
  started at 1 and is not joined with the replayed one (their older bonuses are still
  credited). Run it soon after switching loyalty on.
- The cost: report the total and its toman value first (dry run); admins decide.

## Previous handoff - 2026-12-16 - Claude - loyalty points, phase 2 (streak bonus, paying with points)

Owner asked for more ways to earn and for points to pay plans: "3 / 6 renewals or purchases
without a gap over 2 days" (owner confirmed: the 3rd and 6th back-to-back purchase) and
"plans and the tailored package priced in points from an admin-set point value, paying all
of it or part and the rest by the customer". Branch claude/loyalty-phase2, on top of
claude/loyalty-points (PR 75, merged as 967db28), PR 77; server and bot only. The Doctor Mobile app
part is separate (drmobile repo).

What it does
- Streak: OrderService::open() reads the account's plan_id/expired_at before openOnce()
  and passes it to LoyaltyService::afterOpen(). A purchase continues the run when it was
  placed (order created_at, not paid_at, so a late receipt approval does not break it)
  at most 2 days after the previous subscription ended, or before. Counted: completed
  plan orders with money or points paid (not top-ups, reset_price, products, gift
  purchases, free orders). The 3rd and 6th of a run get loyalty_streak3_points (100) /
  loyalty_streak6_points (300), then it starts over (9th = 3rd). v2_user.loyalty_streak and
  loyalty_streak_order (last counted order id, so a replay cannot count twice).
- Paying: loyalty_point_toman (40, replaces loyalty_coupon_toman, which is still read as a
  fallback) is the value of a point for both codes and paying. LoyaltyService::payOrder
  puts points on a pending order: ceil(total / value) when the points are enough,
  otherwise all of them and the rest at the gateway. v2_order.loyalty_points and
  loyalty_amount; total_amount is reduced. unpayOrder takes them off. Only before payment
  starts (no payment_id, no v2_card_payments row) so a gateway link or card-to-card
  request never disagrees with the order. Not for top-ups, gifts, products or staff.
  cancel() gives the points back (restoreCancelledPoints) and a late payment on such a
  cancelled order goes to the wallet. Points paid earn no points. Order lock then account
  lock, as cancel() does.
- API: /loyalty/info adds point_toman, pay_enabled, streak, streak_bonus; POST /loyalty/pay
  and /loyalty/unpay (trade_no, session's own orders only). A fully covered order is then
  checked out as free by /order/checkout.
- Bot: checkout shows "⭐ پرداخت ... با N امتیاز" (or the share and "↩️ برگرداندن امتیاز"),
  a full cover is paid at once; a code is refused once points are on (it changes the
  price); plan screen lists each period in points; loyalty screen shows the point value
  and the run; order details and history show the new rows (streak, pay, unpay, refund).
- Admin: invite tab, "ارزش هر امتیاز (تومان)" and the two streak bonuses
  (umi.js/umi-fa.js same bytes, blade -loyalty-2).

Files
- app/Services/LoyaltyService.php, app/Services/OrderService.php,
  app/Http/Controllers/V1/User/LoyaltyController.php, app/Http/Routes/V1/UserRoute.php,
  app/Http/Controllers/V1/Admin/ConfigController.php, app/Http/Requests/Admin/ConfigSave.php,
  app/Services/Telegram/TelegramBotService.php, database/install.sql, database/update.sql,
  public/assets/admin/umi.js, public/assets/admin/umi-fa.js, resources/views/admin.blade.php,
  tests/Feature/LoyaltyPayAndStreakTest.php (new), tests/Feature/LoyaltyPointsTest.php
  (renamed setting).

Validation that actually ran
- LoyaltyPayAndStreakTest 11 tests, LoyaltyPointsTest 12; full phpunit 755 OK, 214 skipped.
- Mutations, each fails a test: gap ignored, paid_at instead of created_at, replay guard,
  free orders counting, rounding down, payment-started guard, double tap, restore on
  cancel, late payment to wallet, bot code guard, bot claimAction.
- MariaDB 10.11 (local): update.sql part two applies and re-runs with only the ignored
  duplicate errors. Races x3 each: 8 parallel pays -> points taken once; 4 pays vs 4
  cancels -> no deadlock, account always back to 5000; 4 pays vs 4 unpays -> account +
  order points always 5000 and the log matches.
- Admin form in headless Chromium, both bundles: 7 fields, saves the new keys, no old key.

Not run / risks
- Not run on MySQL 8, webman, live Telegram, a real gateway or the web user panel (no UI
  there; the API is there).
- Doctor Mobile app: PoriyaVali/drmobile claude/nifty-archimedes-pwayib 9857416e uses
  /loyalty/info and /loyalty/pay (prices in points on plans and the tailored builder, a
  "pay with points" switch on the payment page). It does not call /loyalty/unpay and has
  no history or redeem screen. Its tests run against a fake panel, not this server.
- A run can be pushed with cheap back-to-back purchases (each one is still paid for);
  admins set the bonus sizes, 0 turns them off.
- After checkout started, points need a cancel and a new order (by design, see above).

## Previous handoff - 2026-12-16 - Claude - fresh install dropped four tables

Owner approved fixing it in its own PR. Branch claude/install-sql-split on main 8460290.

Bug: v2board:install joined every line of database/install.sql and split on every ";",
then ignored every error. A ";" inside four column comments cut those CREATE TABLE
statements, and a "--" comment glued to the next statement hid it, so a fresh install
(init.sh) finished without v2_product, v2_user_network, v2_stat_user_device and
v2_mirror_export (68 of 72 tables) until the first ./update.sh. CI only checked >= 47.
The installer also exited 0 when it failed, so init.sh's "|| die" never fired.

Change
- New app/Utils/SqlScript.php: the quote- and comment-aware splitter that
  V2boardUpdate already had, moved as is, and it drops empty statements.
- app/Console/Commands/V2boardUpdate.php: uses it (same 151 statements as before,
  checked against the old private method on update.sql and install.sql).
- app/Console/Commands/V2boardInstall.php: uses it; lists failed statements with the
  driver's message and stops before the admin account if any failed; returns 0 / 1.
- .github/workflows/ci.yml: installer and aaPanel steps require exactly the number of
  tables in install.sql instead of >= 47.
- tests/Unit/SqlScriptTest.php: quotes, comments, empty pieces, every install.sql
  table as one whole statement, update.sql statements start with a keyword.

Validation that actually ran
- SqlScriptTest 5 tests; with quote tracking removed 3 fail. Full phpunit 737 OK,
  214 skipped (first run had 44 RedisException errors because local Redis had stopped;
  green after starting it).
- Local MariaDB 10.11, real `php artisan v2board:install` in a clean copy, CI prompts:
  fixed -> exit 0, 72 of 72 tables, 1 admin; main's installer -> exit 0, 68 tables;
  a broken install.sql -> exit 1, the statement and error listed, no admin, no config.
- Replaying install.sql with SqlScript twice into one database (the aaPanel CI step):
  0 failures both times. Schema from the installer path is identical (columns, indexes,
  comments) to `mysql < install.sql`.

Not run / risks
- Not run on MySQL 8 or 5.7. The installer now stops on any failed statement, where it
  used to carry on with a partial schema: an older server that rejects a statement now
  stops the install with the reason instead.
- Existing panels are not affected: update.sql already creates those four tables.

## Previous handoff - 2026-12-16 - Claude - loyalty points, phase 1

Owner asked for a loyalty points feature ("فاز اول را بساز"). Branch claude/loyalty-points,
stacked on claude/node-intervals (3921cab, PR 74, not merged yet) so admin.blade.php,
umi.js and ConfigSave do not conflict. Feature is OFF by default.

What it does
- Earn: when an order reaches status 3 (OrderService::open, after openOnce) the buyer gets
  floor((total_amount + balance_amount - refund_amount) / loyalty_toman_per_point) points,
  once per order (UNIQUE order_id in v2_loyalty_log, checked with a locking read). Wallet
  top-ups (type 9) earn nothing; spending the wallet later earns. A plan change whose
  refund exceeds the price gives negative points, so the balance can go below zero and
  then nothing can be spent until it is positive again. Failures are logged, never thrown
  into the order flow. A Telegram notice goes out after commit when the user has a bot.
- Spend (LoyaltyService::redeem, user row locked, per-user daily limit over 24 h):
  gb 1/5/10 GB of traffic, day 1/7/30 days (both need an active plan; days also need an
  expiry and then AddonBillingService::syncGrantExpiry), coupon 250/500/1000 points ->
  personal one-use coupon of points x loyalty_coupon_toman toman, valid 30 days, code LP..
  Personal coupons (v2_coupon.owner_user_id) only work for their owner (CouponService),
  come back on cancel (restoreCancelledCoupon) and a late payment on a cancelled order
  that used one is credited to the wallet, as with gift coupons.
- Settings (admin, System settings -> invite tab, saved with the invite group):
  loyalty_enable 0, loyalty_toman_per_point 1000, loyalty_gb_points 100,
  loyalty_day_points 150, loyalty_coupon_toman 40, loyalty_daily_limit 3. A unit of 0
  turns that reward off. Before v2board:update has run, ready() keeps it off.
- Bot: "⭐ امتیاز من" in the main menu and /points: balance, rewards (🔒 when short),
  confirm screen, one-shot "✅ تأیید و دریافت" (claimAction), history pages. A coupon code
  is also sent as its own message so it stays in the chat. Account screen shows points.
- API: user GET /loyalty/info, GET /loyalty/history, POST /loyalty/redeem (type, size);
  admin GET /user/loyalty/fetch, POST /user/loyalty/adjust (user_id, points, note).

Files
- New: app/Services/LoyaltyService.php, app/Services/LoyaltyException.php,
  app/Models/LoyaltyLog.php, app/Http/Controllers/V1/User/LoyaltyController.php,
  app/Http/Controllers/V1/Admin/LoyaltyController.php, tests/Feature/LoyaltyPointsTest.php
- Changed: database/install.sql and database/update.sql (v2_user.loyalty_points,
  v2_coupon.owner_user_id, table v2_loyalty_log), app/Services/OrderService.php (open,
  paid, cancel hooks), app/Services/CouponService.php (owner check),
  app/Http/Routes/V1/UserRoute.php, app/Http/Routes/V1/AdminRoute.php,
  app/Http/Controllers/V1/Admin/ConfigController.php, app/Http/Requests/Admin/ConfigSave.php,
  app/Services/Telegram/TelegramBotService.php, app/Services/Telegram/TelegramMenu.php,
  public/assets/admin/umi.js and umi-fa.js (same bytes), resources/views/admin.blade.php
  (cache buster -loyalty-1).

Validation that actually ran
- tests/Feature/LoyaltyPointsTest.php: 12 tests, 103 assertions. Mutation checks: removing
  the owner check, restore on cancel, late-payment guard, once-per-order, top-up skip,
  refund handling or the bot's loyalty_ok_ claimAction each makes a test fail.
- Full phpunit (SQLite): 744 tests, 10630 assertions, OK, 214 skipped (the Redis
  simulation), then NodeLifecycleSimulationTest with local Redis: 214 OK.
- MariaDB (local, not MySQL 8): update.sql loyalty statements applied and re-run gives only
  the duplicate errors v2board:update ignores; install.sql loaded with the mysql client has
  the table and both columns. Race script, 8 parallel awards of one order x 3 rounds: one
  award each round, no errors (the first version used a plain read inside the transaction
  and 6 of 8 hit the unique key; fixed with lockForUpdate). Parallel redeems with points for
  exactly two: 2 succeed, 6 refused.
- Admin UI in headless Chromium, both umi.js and umi-fa.js: fields hidden while off, the
  switch shows 5 inputs, autosave sends all six loyalty keys with the invite group.
- node --test tests/*.cjs: AdminMihomoNodesBrowserTest 34, AdminNodePortsTest 16,
  AdminPriceInputTest 11, AdminTailoredPricingBrowserTest 23 pass, 0 fail.

Not run / risks
- Not run on production MySQL 8, webman workers, live Telegram, or a real browser login.
- Run php artisan v2board:update on the server before turning it on.
- Wallet money from gift cards or deposit bonus earns points when spent (it cannot be told
  apart from paid money). Orders an admin marks paid earn too.
- No web user-panel or app screen yet (API only); no admin screen for per-user adjust
  (API only); no points expiry in phase 1.
- Found, not fixed here (also on main 8460290): v2board:install splits install.sql on every
  ";" and ignores errors, and four older column comments contain ";". Replayed on MariaDB,
  a fresh install finishes without v2_product, v2_user_network, v2_stat_user_device and
  v2_mirror_export (main: 68 of 72 tables, this branch: 69 of 73). init.sh does not run v2board:update, so they stay
  missing until the first ./update.sh. CI only checks for at least 47 tables. The loyalty
  table, both new columns and its keys do come through the fresh install.
  Fixed by claude/install-sql-split (PR 76), see the entry above.

## Previous handoff - 2026-12-16 - Claude - node pull/push intervals: how low is safe, with floors

Owner asked how far "فاصله زمانی بررسی دریافت نود" (server_pull_interval) and
"فاصله زمانی بررسی ارسال نود" (server_push_interval) can go down without crashing or
loading the nodes or the panel. Branch claude/node-intervals on main 7fdd8d6.

What one node does (V2bX dev_new 74638df, read only): every pull = GET config (ETag),
GET user (ETag, msgpack), GET alivelist; every push = POST push (X-Report-Id when there
is traffic) + POST alive; status every 60 s, fixed. The next run is timed after the last
one ends, so cycles never overlap; HTTP timeout 5 s; 0 or non-numeric means 60 s.

Cost per request on the local MariaDB 10.11 + Redis (best of 7, ms):

| panel users (node sees / active per push) | config 304 | user 304 | alivelist rebuilt | push + 3 jobs | alive | pull cycle | push cycle |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 1,000 (228 / 50) | 0.77 | 2.20 | 2.36 | 7.26 | 1.52 | 5.33 | 8.78 |
| 5,000 (1,143 / 250) | - | 5.58 | 7.06 | 25.25 | 2.93 | 13.52 | 28.17 |
| 20,000 (4,571 / 1,000) | - | 18.5 | 20.3 | 86.6 | 8.7 | 39.6 | 95.3 |

One whole minute of 20 nodes replayed through the HTTP kernel at 20,000 users and
1,000 active per push (scratchpad sim.php), wall time incl. MariaDB/Redis = share of
one core: 60/60 5.3%, 15/30 14.3%, 10/20 20.4%, 5/10 40.0% (120/340/500/980 requests a
minute). Model N x (pull/Tpull + push/Tpush + status/60) agrees within ~15-20%.
Redis: each push with traffic keeps a ~217-byte receipt 24 h (20 nodes at push 10 s =
~37.5 MB, at 30 s ~12.5 MB); idle pushes keep none.
Lower push gains little: usage reaches v2_user once a minute (traffic:update) and a
device stays counted >= 100 s (aliveWindows). Lower pull makes a new/renewed account
work, and a banned/expired one stop, sooner.
Advice given: pull 10-15 s, push 20-30 s.

Files (Claude):
- app/Services/NodeIntervals.php (new): pull()/push() effective values; floors
  PULL_MIN 5, PUSH_MIN 10; 0, empty or non-numeric -> 60 (as V2bX does).
- app/Http/Controllers/V1/Server/UniProxyController.php: base_config intervals,
  ONLINE_USER TTL and aliveWindows() use NodeIntervals.
- app/Http/Controllers/V2/Server/ServerController.php: base_config intervals likewise.
- app/Http/Requests/Admin/ConfigSave.php: integer|min:5 and integer|min:10 with Persian
  messages that carry the advice.
- public/assets/admin/umi.js and umi-fa.js (same bytes, still parse in node vm.Script):
  the two field hints now say the minimum and the advice. public/assets/admin/1/umi.js
  (Chinese) not changed.
- resources/views/admin.blade.php: umi cache-buster + "-intervals-1".
- tests/Feature/NodeIntervalsTest.php (new, 3 tests).

Validation:
- NodeIntervalsTest 3 OK; NodeApiContractTest 10, NodeApiCompatTest 10, NodeHotPathTest 3 OK.
- vendor/bin/phpunit --fail-on-warning --fail-on-risky: 732 tests OK (214 skipped);
  IRBOARD_NODE_SIMULATION=1 with local Redis: 214 OK.
Not run: production MySQL 8, webman, Horizon with real workers, real V2bX nodes.

Remaining risk / not changed:
- A panel that already stores a value under the floor keeps working (the node is sent
  the floor), but saving the admin "server" tab is refused until the field is raised.
- Not changed: the node user list is still built in full before a 304 (18.5 ms at
  20,000 users) and ALIVE_LIST is rebuilt after every alive report. Both matter only
  at large scale with very low intervals.
- Push receipts kept 24 h on purpose (long outages); lower push = more Redis memory.

## Handoff - 2026-12-16 - Claude - scheduled work: fewer jobs, scans and outside calls

Owner: continue "lowest resource use, fastest processing" after PR #72 (merged as
9887efe). Branch claude/perf-scheduler on main 9887efe. Measured on the same local
MariaDB 10.11 + Redis (20,000 users, 200,000 orders, 20,000 tickets, 50,000 card
payments, 36 nodes), best of 5:

| scheduled work | before | after |
| --- | --- | --- |
| check:order (every minute) | 124 ms, full order scan, 300 jobs queued that did nothing | 3 ms, only orders the job acts on |
| check:commission (every 15 min) | 143 ms, UPDATE scanned and locked every order | 1.5 ms, ~126 index rows |
| stat:devices (every 5 min) | 320 ms | 152 ms |
| mirror:build (hourly), 300 accounts | 29.7 s, 36,922 queries, plus one Telegram getMe per account | 4.6 s, 4,253 queries, getMe once |
| system:fix-logs-permissions (every minute) | 2 sudo processes (+ auth log lines) every run | sudo only when a file is off |
| bot: account lookup per update (20k users) | 3.7 ms full scan | 0.5 ms (index) |

Every php artisan boot is ~110 ms here (no CLI opcache), seven per minute; not changed.

Files (Claude):
- app/Console/Commands/CheckOrder.php, app/Jobs/OrderHandleJob.php: queue only status 1
  and status 0 older than OrderHandleJob::CANCEL_UNPAID_AFTER (the job's own 2 h, now a
  constant), trade_no only; the job still checks both. A cancel is at most one minute later.
- database/install.sql, database/update.sql: v2_order idx_status_created (status,
  created_at) and idx_commission (commission_status, status, invite_user_id); v2_user
  idx_telegram_id and idx_invite_user. Re-applying gives "Duplicate key name", which
  v2board:update counts as already applied (checked with its splitter and on MariaDB:
  install.sql + update.sql, and update.sql alone, both end with the four indexes).
- app/Console/Commands/FixLogsPermissionsCommand.php: needsFixing() lstat()s the tree
  first; anything unsure (no posix, no www user, unreadable) runs sudo as before.
- app/Console/Commands/SampleUserDevices.php: ids as rows (toBase), no User models.
- app/Console/Commands/MirrorBuild.php: knowledge list, plan list and bot info rendered
  once per build (sharedExtras(); none reads the user) and the build runs inside
  ServerService::snapshot(). Payload keys and order unchanged.
- app/Services/ServerService.php: snapshot(): node tables, protocol tables, heartbeats
  and user groups read once and re-read when 60 s old; getAvailableServers keeps the
  last account's list (mirror asks four times per account). Outside snapshot() nothing
  changes: requests read live rows as before.
- app/Http/Controllers/V1/User/TelegramController.php: bot username cached 1 h per token
  (botUsername()); a failed getMe is not cached and fails as before.
- tests/Feature/ScheduledWorkTest.php (new, 6 tests).

Validation:
- mirror:build payloads for 300 accounts byte-identical between origin/main (worktree)
  and this branch (vless/vmess/trojan/hysteria/socks5, a relay, heartbeats, a notice;
  Telegram unreachable in both, so telegramBot absent in both - the cached path is in
  ScheduledWorkTest).
- subscribe and node user list: same queries and bytes as main, time within noise.
- New tests fail on the old code (check:order queue list, mirror count 4 vs 1, snapshot
  reads 3 vs 1) and pass now.
- vendor/bin/phpunit --fail-on-warning --fail-on-risky: 729 tests OK (214 skipped);
  IRBOARD_NODE_SIMULATION=1 with local Redis: 214 OK.
Not run: production MySQL 8, webman, a real Telegram getMe, sudo/www on a real server.

Remaining risk / not changed:
- In a mirror build, serverFetch and the three files share one random pick for a node
  with a port range (before, each picked its own); heartbeats up to 60 s old.
- The new indexes are built by v2board:update on existing panels (online DDL; seconds
  for a large v2_order).
- Left alone: per-command Laravel boot (~110 ms x 7 a minute), routes with closures
  (no route:cache), Guest\TelegramController (not routed) logs whole messages.

## Handoff - 2026-12-15 - Claude - node reports and subscriptions with fewer queries and Redis round trips

Owner: lowest resource use with the fastest processing. Branch claude/perf-hot-paths on
main 8162da5. Measured first on a local MariaDB 10.11 + Redis with 20,000 users, 30
classic nodes and every protocol table (install.sql), through Laravel's HTTP kernel;
changed only what the numbers showed. Best of 5 runs:

| path (each node calls it every minute) | before | after |
| --- | --- | --- |
| push, 1500 users (jobs synchronous) | 759 ms, 3004 queries | 138 ms, 6 queries |
| alive, 1500 users | 268 ms, ~6000 Redis round trips | 14-16 ms, 4 round trips |
| alivelist rebuild (after every alive) | 126 ms | 28 ms |
| user list, node with ~6000 users | 47 ms | 20-21 ms |
| subscribe (any client) | 42 queries, ~22 ms | 27 queries, ~16 ms |

Files (Claude):
- app/Jobs/StatUserJob.php: one INSERT ... ON DUPLICATE KEY UPDATE u = u + values(u)
  (SQLite: excluded.u) per 500 users, rows sorted by user id, instead of a SELECT and an
  UPDATE per user. Also fixes a lost update: the UPDATE wrote back a total read before
  the transaction, and the old retry loop re-added rows it had already queued.
  addToStored() spells the expression per driver. Unique key (server_rate, user_id,
  record_at) is in install.sql.
- app/Http/Controllers/V1/Server/UniProxyController.php:
  - alive: mergeAliveReport() (the old per-user logic, unchanged) and
    storeAliveReports(): with a phpredis RedisStore, each user's lock is taken with SET NX
    EX 30 in one pipeline (same key and owner check as Cache::lock, so b24a10f's per-user
    exclusion holds), records read with one MGET, written with SETEX and the locks
    released with Laravel's releaseLock script in two more pipelines. Users whose lock
    is held, and every user when the cache is not phpredis, go through the old
    one-by-one locked path (3 s wait, then 503 as before).
  - alivelist: ids without User models (getDeviceLimitedUsers(true), toBase pluck:
    Eloquent pluck('id') built a model per row because of the key cast).
  - user: rows without models (getAvailableUsers($groups, true)).
- app/Services/ServerService.php: getAvailableUsers(..., bool $rows); tableExists()
  remembers, per DB connection (WeakMap), tables found to exist; a missing one is asked
  again. Used for the protocol tables in subscriptions, getAllServers and getServer.
- app/Services/UserService.php: getDeviceLimitedUsers(bool $idsOnly = false).
- tests: StatUserJobTest (new: sums per user and rate, 1200 users = 3 INSERTs and no
  SELECT, MySQL/SQLite spelling), NodeHotPathTest (new: schema asked once per table,
  model-free user list equals the model one, ids list),
  NodeLifecycleSimulationTest::testABatchedAliveReportHonoursEachUsersLockAndReleasesIt
  (real Redis; fails when the batch path is disabled).

Validation:
- Byte-for-byte: node user lists (JSON and msgpack, 3 vless + vmess), config,
  alivelist, the stored alive record, v2_stat_user/v2_stat_server after three pushes,
  user u/d after traffic:update, and subscriptions for clash.meta, sing-box, v2rayng,
  hiddify, shadowrocket and no flag: identical between origin/main (separate worktree,
  checked to load its own classes) and this branch on the same seeded MariaDB.
- StatUserJob sums checked on MariaDB (two rates, 1200 users, '1.50' and 1.5 one row).
- vendor/bin/phpunit --fail-on-warning --fail-on-risky: 723 tests, OK (214 skipped are
  the Redis simulation); IRBOARD_NODE_SIMULATION=1 with local Redis: 214 OK.
Not run: production MySQL 8 (VALUES() in ON DUPLICATE KEY is deprecated there but works,
and Laravel's own upsert uses it), a remote Redis (there the alive saving is larger), webman.

Remaining risk / not changed:
- A protocol table dropped while a worker runs would error until restart (updates only add).
- storeAliveReports depends on Laravel 8's RedisStore lock naming; other stores fall back.
- Seen but left: check:order loads every pending order each minute and queues a job per
  order; system:fix-logs-permissions runs chown -R and chmod -R every minute; each
  scheduled command boots Laravel in its own process.

## Active handoff - 2026-12-15 - Claude - Telegram menu stays at the bottom of the chat

Owner: messages that arrive after the editable menu (and are not deleted) push it up
until the user thinks the bot stopped answering. Branch claude/nifty-archimedes-pwayib
on main 4e1c00a. Builds on Codex 8f15044 (one editable menu, notices with "دیدم");
this changes its pinning, described below, and does not claim that work.

Cause: the menu was always edited in place. A typed command (/menu, a gift code, a
ticket text), a notice, a help file or photo, and the pin's own service message (a
pin in a private chat adds "pinned ..." under the menu) all sat below it, so the
answer appeared out of view.

Files (Claude):
- app/Services/Telegram/TelegramChatTail.php (new): per bot+chat, the newest message
  ids known (max 32, cache 30 days, Cache::lock with an unlocked fallback). Private
  chats number both sides in one sequence, so "a known id above the menu's" = buried.
- TelegramMenu::write: buried -> sendMessage at the bottom, then the old menu is
  deleted (deleteMessage); when Telegram refuses (older than 48h) it is edited to a
  short "moved down" line with no buttons and unpinned. Edit failures that mean the
  message is gone send once, as before, with no cleanup calls. No pinChatMessage any
  more; the last menu id is still kept forever under the old telegram:menu-pin key
  (recovery after the 4h history and claimAction behave as before), and a leftover
  previous_id from the pinning era is unpinned once.
- TelegramBotService: incoming private messages are noted; sendPhoto/sendDocument/
  cached file/upload/reply-keyboard sends noted; deleteMessage forgets. After a help
  file or image the same help section is shown again under it. Navigation buttons
  (main_menu, nav_*, lists, help_android/ios/windows) tapped on an older bot message
  now open that section in the current menu (with the toast "منوی ربات پایین گفت‌وگو
  به‌روز شد") instead of "این پیام قدیمی است"; every other old-message button is still
  refused, and claimAction still guards actions.
- TelegramNotice::send notes the notice; DeleteTelegramNoticeJob forgets it when the
  delete succeeded or Telegram says it is not found, so after "دیدم" the menu is last
  again and is edited in place. CardPaymentService (admin request + receipt photo)
  and BotFileCache::askAdmins note their sends to admin chats.
- Error text: TelegramOrderService (order, deposit, gateway link) and the gift-card
  redemption showed $e->getMessage() of any exception to the customer (SQL, HTTP
  client text). Now only abort()/HttpException messages are shown; others get a
  generic line and the exception class is logged.
- docs/telegram-bot.fa.md: the menu paragraph.
- tests/Feature/TelegramMenuNavigationTest.php: the message() helper now gives incoming
  messages a message_id from the same counter as the bot's (as Telegram does), so
  tests that typed text now expect a move (assertMoved) instead of an edit; pin
  assertions replaced. New: notice below the menu moves it; dismissed notice keeps
  the edit; menu too old to delete is emptied+unpinned; help image is followed by
  the section; old-message navigation vs old-message purchase; legacy pin cleanup.
  tests/Feature/TelegramErrorTextTest.php (new).

Validation (Linux, PHP 8.3.6, sqlite :memory:, local Redis, CI-style .env): CI
money/Telegram gate PASS 277 tests/1992 assertions with --fail-on-warning
--fail-on-risky; with app/ and docs/ stashed the navigation test has 10 failures
(the new/changed behaviour). Full suite: 716 tests, 0 failures or errors, 213 skipped.
TelegramChatTail checked against a real Redis cache (note/forget/limit). php -l and
git diff --check PASS. NOT run: a live Telegram bot (move/delete timing, the
48h fallback, toast text, how clients scroll when the menu moves), PHP 8.1/8.2 CI,
Horizon. Remaining risks: sends that are not noted (SendScheduledBackup's document
to admins, TelegramService::sendMessageWithKeyboard) leave the menu edited in place
as before; two concurrent updates can still race on the id list (cosmetic).
No migration. Not merged or deployed.

## Active handoff - 2026-12-15 - Claude - admin "+" node menu stops opening in the browser test

Owner: CI "Build & Test (PHP 8.2)" fails on main since Codex 3b9af62 (PR #69, its own
CI failed the same way) in tests/AdminMihomoNodesBrowserTest.cjs, test "all seven
gateway drafts ...": after two or three saved gateway nodes the "+" add-node menu no
longer opens. Branch claude/fix-add-node-menu on main 4e1c00a. Codex's forms and the
test's checks are unchanged; this does not claim that work.

Cause (not in the admin bundle): the test's own Chrome profile. Saving a form with a
username and a password ("pass", "secret") counts as a login for Chrome's password
manager, which then checks the pair against Google's breach list
(passwordsleakcheck-pa.googleapis.com, seen in Chrome's verbose log) and, for such a
well-known password, opens a tab-modal "change your password" warning. That browser
dialog is not in the page: Runtime.evaluate, requestAnimationFrame and the DOM keep
working, but every later CDP mouse/key/wheel event is dropped before it reaches the
page (not even a window capture listener sees it; a new tab still gets input). The
test's CDP click on "+" then does nothing. Where it stops depended on how fast the
breach answer came back (after gostrelay, ssh or openvpn).

Files (Claude):
- tests/AdminMihomoNodesBrowserTest.cjs: before Chrome starts, write
  Default/Preferences with credentials_enable_service false and
  profile.password_manager_enabled / password_manager_leak_detection false.
  No test, assertion or timeout changed; clicks still go through CDP input.

Validation (Playwright's Chromium 1243 at /opt/pw-browsers, headless=new):
- before: the test failed the same way as CI (menu never opened); with the change the
  breach-check request is gone from Chrome's log.
- node --test tests/AdminMihomoNodesBrowserTest.cjs: 34/34 passed, twice.
- The rest of the CI step: the five admin patch --check scripts, node --check of
  both bundles and scripts, AdminTailoredPricingBrowserTest 23/23,
  AdminNodePortsTest 16/16, patch_admin_mihomo_nodes / native_node_help --check,
  AdminPriceInputTest 11/11.
Not run: GitHub's google-chrome on the runner (CI on the PR is the check).

Remaining risk / follow-up (not changed here): a real admin using Chrome gets the same
"save password?" prompt and breach check for node credentials, and a saved panel
login may be offered for node username/password fields. The inputs already set
autocomplete="off", which Chrome ignores for password fields. If wanted, a separate
change can keep node secrets out of the browser's password manager.

## Active handoff - 2026-12-04 - Claude - payment proxy that needs no hand setup and reports itself

Owner: make the proxy never break and stay hidden, and sync the proxy secret
between Irboard and drmobjay with no admin work. Branch claude/payment-proxy-autopilot
(on top of claude/zibal-proxy-tunnel-tls 8a45b17, both unmerged at the time).

Files (Claude):
- app/Services/PaymentProxy.php (new): the only way to Zibal while the proxy is on.
  Ways in: payment_proxy_url, or DEFAULT_URL https://127.0.0.1:19443/payment_proxy.php
  (the drmobjay setup's reverse tunnel) when empty; for a loopback https URL the
  tunnel (CURLOPT_RESOLVE, certificate checked as the Zibal callback's host) and
  then https://<site>/payment_proxy.php (public, same Iran server). Keys: HMAC-SHA256
  ("drmobjay-payment-proxy-v1", MIRROR_SYNC_SECRET) - both servers already share
  MIRROR_SYNC_SECRET for the mirror, so nothing is copied; then a typed
  payment_proxy_secret; then the legacy constant drmobjay accepted before (also in
  the drmobjay repo). A 403 moves to the next key; the accepted key's sha256 is
  cached (payment_proxy_working_key) and offered first. Up to 4 tries within the
  budget; connection failure/5xx/non-Zibal answer moves to the next way in. check()
  sends {_action: ping} per way in (no Zibal API call): ok / ok_old_proxy (400
  "Invalid action" = key accepted by the old file) / secret_rejected / unreachable /
  transport_error / gateway_unreachable / bad_answer; state ok|degraded|down.
- app/Payments/ZibalPayment.php: callGateway uses PaymentProxy; GATEWAY_BUDGET 18
  (two 9s tries; the relay waits 25s). proxySettings/sendViaProxy/proxyTarget gone.
- app/Console/Commands/PaymentProxyCheck.php (new) + Kernel: payment:proxy-check every
  5 min (withoutOverlapping, background). Stores the report in cache
  payment_proxy_health; Telegram to admins (sendMessageWithAdmin) on state change
  (first check quiet if ok), reminder every 3h while degraded/down, also when the
  proxy is switched off (Zibal then sees this server).
- app/Services/Telegram/TelegramBotService.php showSettings: proxy health line.
- tests: GatewayRedirectTest (18; key order, derived key, tunnel->public fallback,
  remembered key), PaymentProxyCheckTest (6, new).
drmobjay (branch claude/payment-proxy-autopilot): public/payment_proxy.php accepts the
derived key (MIRROR_SYNC_SECRET from env or ../.env), PAYMENT_PROXY_SECRET if set, and
the legacy constant; "ping" answers {ok, gateway: TLS handshake to gateway.zibal.ir
within 3s, ms}; tests/Unit/PaymentProxyTest.php (5, real file under php -S with its
own .env); deploy docs say no secret/URL is needed.

Validation: Irboard money/Telegram gate + GatewayRedirectTest + PaymentProxyCheckTest
285/1932 PASS (--fail-on-warning --fail-on-risky); StaffScope/DeviceBan/UserNetwork
16 PASS; full suite 667, only the 5 known GoogleAuthTest errors; schedule:list shows
payment:proxy-check */5. drmobjay full suite 193: 190 pass, 2 skipped, the same
pre-existing StatusTest failure as main. Integration (no fakes): Irboard PaymentProxy
::check() -> TLS front with a site certificate on 127.0.0.1:19443 -> real
payment_proxy.php: derived key accepted; with a different MIRROR_SYNC_SECRET it fell
back to the legacy key. NOT run: the live tunnel, public route, Telegram delivery,
a real Zibal call.
Owner notes: MIRROR_SYNC_SECRET must be the same in both .env files (the mirror
already needs it); until drmobjay is redeployed the panel uses the legacy key, which
the deployed proxy accepts. The legacy key stays accepted for compatibility.

## Active handoff - 2026-12-04 - Claude - proxy secret missing in production; tunnel URL failed TLS

After PR61 was deployed the owner's log showed every Zibal payment failing with
"Payment proxy is on but its URL or secret is not set". The drmobjay setup docs
(deploy/server_configs/README.md, backend_laravel_changes.txt) and
ServerConfigController::apply set only payment_proxy_enable and payment_proxy_url,
never payment_proxy_secret, so before PR61 every request had gone straight to Zibal.
Second defect found: the documented URL https://127.0.0.1:19443/payment_proxy.php
(reverse SSH forward to the Iran server's 443) can never pass the TLS check - the
certificate names the site, not 127.0.0.1 (cURL error 60). Reproduced with a local
CA + node https server on 127.0.0.1:19443 using the panel's own Laravel HTTP client.

Files (Claude), branch claude/zibal-proxy-tunnel-tls from main af4c04e:
- app/Payments/ZibalPayment.php: proxyTarget() - for an https proxy URL on
  127.0.0.1/localhost, connect to 127.0.0.1:<port> via CURLOPT_RESOLVE but use the
  zibal_callback host as the URL host (SNI, Host header, certificate check). The
  certificate is still verified. Other proxy URLs are used as written. The
  "not set" error now logs which keys are missing.
- tests/Feature/GatewayRedirectTest.php: two tests (tunnel URL pinned and
  verified; a real hostname untouched).
Validation: GatewayRedirectTest 16 PASS; money/Telegram gate + it 277/1897 PASS
(--fail-on-warning --fail-on-risky); StaffScope/DeviceBan/UserNetwork 16 PASS; full
suite 659, only the 5 known GoogleAuthTest errors. Real TLS check: configured URL
-> cURL 60; pinned -> HTTP 200, SNI and Host = the site name. NOT run: the live
tunnel, the live proxy, a real Zibal call.
Owner action needed: set payment_proxy_secret (admin config, "Proxy Secret") to
the $validSecret in drmobjay public/payment_proxy.php; the Zibal callback must stay
on the drmobjay site (it is: https://drmobjay.com/zibal_transit.php per the log).

## Active handoff - 2026-12-04 - Claude - Zibal never sees the panel while the payment proxy is on

Owner: with the payment proxy on, Zibal must not learn where the request comes
from. Branch claude/zibal-proxy-only from main ea32a30 (PR60 merged). This replaces
the "falls back to direct" behaviour recorded in the entry below (Claude's own, and
already in the code before it: an empty URL/secret or a proxy error went direct).

Files (Claude): app/Payments/ZibalPayment.php - callGateway() picks one route:
proxySettings() null (proxy off) -> sendDirect() (unchanged: 2 tries on connection
failure, max 8s each); proxy on -> sendViaProxy() only, never a direct request.
Proxy on with no http(s) URL or an empty secret: nothing is sent, error logged,
pay/verify fail. Proxy: connect 3s, max 9s per try, inside the same 12s budget; a
connection failure, a 5xx or a non-Zibal answer (no "result" key, e.g. HTML) is
tried once more if 3s+ remain; a 4xx (proxy refused the secret or action) is not
repeated. An answer counts as Zibal's only when it carries "result".
tests/Feature/GatewayRedirectTest.php: the two fallback tests replaced by seven
proxy tests (route, proxy down, retry after 502, HTML page, 403 secret, empty
secret, verify via proxy); 5 fail on main ea32a30.
drmobjay (branch claude/zibal-proxy-only there): public/payment_proxy.php gateway
limits 3s connect / 8s total (were 10/30, longer than the panel waits), secret
compared with hash_equals. It already sends a fresh request with only
Content-Type/Accept and strips _action/_secret; nothing of the panel's reaches Zibal.

What Zibal still receives from the panel's data: merchant, amount, orderId,
description "پرداخت سفارش <trade_no>" and callbackUrl = the payment's
zibal_callback setting. That must point at the relay (drmobjay zibal_transit.php),
not at the panel's own domain; not checked live.

Validation (Linux, PHP 8.3.6, sqlite, local Redis, CI-style .env): money/Telegram
gate + GatewayRedirectTest PASS 275/1891 with --fail-on-warning --fail-on-risky;
StaffScope/DeviceBan/UserNetwork PASS 16; full suite 657, only the 5 known
GoogleAuthTest errors. payment_proxy.php under php -S: wrong or array secret 403,
unknown action 400, GET 405. NOT run: the live proxy, a real Zibal call.
DEPLOY RISK: a panel with the proxy on but a wrong/empty secret or a dead proxy
used to pay directly (leaking its address) and now fails every Zibal payment until
the proxy settings are right.

## Active handoff - 2026-12-04 - Claude - pay button to bank page faster; return accepts 201

Owner asked: review the payment page, the redirect to the gateway and the return,
fix what is wrong so the buyer reaches the bank as fast as possible, in Irboard and
in drmobjay. Branch claude/payment-redirect-speed from main fecb415. No Codex work
in these files since main; nothing of theirs replaced.

Causes found: checkout and the bank's return reach the panel through the drmobjay
relay, which waits 15s for the answer; ZibalPayment could spend 30s on the proxy and
3x20s on direct retries, so a slow gateway turned into "outcome unknown" on the site.
The transit link put raw base64 in the query (a "+" reached $_GET as a space, the
link broke for some gateways) and appended "?url=" even when the transit URL already
had a query. The bot's pay link came back as success with no URL when pay() returned
false. A Zibal verify that had already succeeded (201, e.g. after a lost answer) was
refused. The return page's bot-name lookup used file_get_contents with no timeout.

Files (Claude):
- app/Payments/ZibalPayment.php: callGateway() shared by request/verify/inquiry/
  recovery verify; one 12s budget (GATEWAY_BUDGET) for proxy (connect 3s, at most 6s)
  plus direct (at most 8s, a second direct try only after a connection failure and
  only while 3s+ remain). The proxy answer is used only when it is a successful JSON
  array (an HTML 502 from the proxy host falls back to direct). Proxy settings read
  in one query; proxy failure logs the exception class, not the message. notify()
  accepts result 201 only when Zibal names orderId and amount; the existing orderId,
  amount and PaymentTrack checks still decide.
- app/Services/PaymentRedirect.php (new): forGateway() wraps an http(s) gateway link
  in the transit page when payment_transit_enable is 1 and payment_transit_url is
  http(s): rawurlencode(base64), "&" when the transit URL has a query. Still decodes
  on the current transit.php (standard and url-safe alphabets).
- app/Http/Controllers/V1/User/OrderController.php (checkout) and
  app/Services/Telegram/TelegramOrderService.php (getPaymentLink) use it; the bot
  answers "درگاه پرداخت پاسخ نداد..." when pay() fails or gives no URL.
- app/Http/Controllers/V1/Guest/PaymentController.php: getTelegramBotUsername uses
  the configured name when valid, else getMe with Http::timeout(3), cached 1h.
- tests/Feature/GatewayRedirectTest.php (new, 9 tests; 5 fail on the old code).

drmobjay companion (branch claude/payment-redirect-speed there, Claude):
public/transit.php leaves from <head> with location.replace (no 1.5s timer, no second
timed navigation that restarted a slow bank page; noscript meta refresh for no-JS);
PanelWriteRelay waits 25s (was 15) for checkout and payment notify only, connect
timeout unchanged at 3s. Tests: tests/Unit/TransitPageTest.php, one new test in
tests/Feature/SafeWriteRelayTest.php. Chromium check of transit.php served by php -S:
old page reached the (intercepted) gateway after 1514ms, new after 12ms; Referer
(origin only), history length, disallowed-host-goes-home and no-JS all unchanged.

Validation (Linux, PHP 8.3.6, sqlite :memory:, local Redis, CI-style .env): money/
Telegram gate plus GatewayRedirectTest and AccessAndPaymentFixesTest PASS 283 tests/
1921 assertions with --fail-on-warning --fail-on-risky; StaffScope/DeviceBan/
UserNetwork PASS 16. Full suite: 652 tests, only the 5 known GoogleAuthTest errors.
(An earlier run showed 12 errors: Redis was not running; all passed once it was.)
php -l and git diff --check PASS. NOT run: a real Zibal request/verify, the live
payment proxy, the live relay or a real bank page. Whether Zibal's 201 answer carries
orderId was not confirmed live; without it the code refuses as before. No migration,
no settings change. Not merged or deployed.

Noted, not changed: drmobjay public/payment_proxy.php keeps its secret in the
repository; zibal_transit.php's Referer check is loose. The site checkout bundle
tests data===true / totalAmount===0 before the URL branch (harmless today).

## Active handoff - 2026-12-04 - Claude - PR59 Telegram bot follow-up (on top of Codex)

Owner asked Claude to finish draft PR59 (branch fix/telegram-bot-debug, base main
83aab10, unchanged at the time). Codex wrote both earlier commits and left no
handoff entry; this records them from the commits and PR body, not as Claude's work.

Codex ab1708b (binding, referrals, payments): one TelegramAccountBinding path for
start=bind_, /bind and /rebind (Rebind now extends Bind and accepts the permanent
token); the generated tg_<id> account is replaced and the menu switches to the
linked account; admin/staff still need the password (login wrong-password limit);
/unbind restores the generated account. Invite code kept across the channel-join
gate; membership API failure shows "check again" (checkChannelMembership is ?bool);
invite link falls back to getMe username. Charge/ticket prompts keep their buttons
after bad input; the action reservation runs after the pending-receipt block, so a
blocked button works once review ends. Expired receipts are refused in the claim
UPDATE; admin different-amount must be a positive integer (Persian digits OK);
admin buttons are edited on the tapping admin's own message. Single webhook route
(GuestRoute -> TelegramBotController; the routes/web.php duplicate removed).
Codex 8f15044 (menu, notices): setMyCommands lists only /start and /menu; the menu
message is pinned silently and recovered from the pin after the 4h history expires
(claimAction refuses actions on a recovered pin until /menu re-renders). Standalone
text notices (TelegramService::sendMessage, gateway result, card decision, support
reply, bot messages to other chats) go through TelegramNotice with a "دیدم" button;
tapping it queues DeleteTelegramNoticeJob on redis/send_telegram >=2s later (Telegram
deletes only within 48h). TelegramService::sendMessage now throws on delivery failure
(SendTelegramJob retries, as it did with the old abort).

Claude follow-up (this commit), files: app/Services/Telegram/TelegramBotService.php,
tests/Feature/TelegramBotFixesTest.php, docs/telegram-bot.fa.md, AI_HANDOFF.md.
- /bind or /rebind with a password argument: the user's message is deleted after
  processing, success or failure (bots may delete incoming private messages), so an
  admin/reseller password does not stay in the chat. Link-only messages are kept.
- Plugin command args ltrim: "/bind  <link>" (two spaces) made the link the second
  argument and the bind failed.
- deleteMessage (was unused) now has a timeout, try/catch and a logged rejection.
Review of the rest found no defect needing a change. Noted, not changed: /rebind
takes only the permanent token (as before); fail-closed membership check means a
misconfigured channel blocks every user with "check again"; admins with
notify_all_admins keep live card buttons on their copies (service refuses repeats).

Validation (Linux, PHP 8.3.6, sqlite :memory:, local Redis, CI-style .env): CI
money/Telegram gate PASS 261 tests/1852 assertions with --fail-on-warning
--fail-on-risky (260 before; new test fails without the fix); StaffScope/DeviceBan/
UserNetwork PASS 16. Full suite before this commit: 642 tests, only the 5 known
GoogleAuthTest baseline errors. php -l and git diff --check PASS. PHP 8.1/8.2 CI for
this commit must be read on GitHub. NOT run: live Telegram bot (pin, notice delete
via Horizon, password-message delete), real gateway. No migration. Not merged or
deployed; PR stays draft until the owner decides.

## Active handoff - 2026-12-03 - Claude - MDNS endpoint check uses server_port

Live read-only diagnosis (panel 91.107.255.204 + node 213.109.192.20): the
panel showed all nine MDNS nodes "No reply (UDP)". `v2_server_mdns.port` is
2096, `server_port` is 53, and the nodes listen only on 53. From the panel, a
DNS query under each node's own domain got an answer on UDP 53 from all nine
(rcode 3); on 2096 seven were silent and two refused. Fix: for type `mdns`,
`NodePortTargets::port()` returns `server_port` (no fallback to `port`), and the
admin drawer (`scripts/admin_mihomo_form.js`, re-patched into umi.js/umi-fa.js
with `patch_admin_mihomo_nodes.py`) matches the result on `server_port` too.
Files: app/Services/NodePortTargets.php, scripts/admin_mihomo_form.js,
public/assets/admin/umi.js, public/assets/admin/umi-fa.js,
tests/Unit/NodePortTargetsTest.php, tests/AdminNodePortsTest.cjs,
tests/AdminMihomoNodesBrowserTest.cjs,
docs/node-ports.md.
Validation on Windows: AdminNodePortsTest.cjs 15/15 PASS (new MDNS case),
patch --check PASS, node --check umi/umi-fa PASS, php -l PASS, manual PHP run of
fromServers PASS. NOT run locally: PHPUnit (no vendor here) - CI must run it.
AdminMihomoNodesBrowserTest 24/24 PASS with local Chrome (its MDNS fixture now
port 2096 / server_port 53). Pre-existing local failure, same without this change:
NodePortProbeTest test_a_refused_udp_port_is_closed (Windows only).
Not deployed to production. The TrustTunnel "Unreachable" on 213.109.192.20 is
not a panel bug: V2bX v1.14.0's shield went into lockdown (low memory) and
dropped the panel's probe; V2bX dev_new 6b9c82b allows the panel but is unreleased.

## Active handoff - 2026-11-26 - Codex - WebMan CI passed; fixture shutdown synchronization

CI45848870556 for ce1df6d passed ALL4 jobs (PHP8.1,PHP8.2,installer,schema), with
no failed step. Production implementation remains the same tested e651562d file.
Pre-merge review identified a valid P2 race in the test: TCP connect/send did
not prove that the child accepted the socket before SIGQUIT. Fixed test-only:
peek one response byte using MSG_PEEK before signaling; this confirms serving
has begun without consuming the pending response being tested. Fresh actual
PHP8.1 default-ini regression PASS both cases. No production change/restart.
Review finding: PR53 discussion_r4710367941. New head CI must be checked before
merge; the previous all-green run is recorded as previous, not as a new run.

## Active handoff - 2026-11-26 - Codex - WebMan CI fixture configuration corrected

Both initial runs (baef044,609895c) failed fixture startup in PHP8.1/8.2.
The second run's new stdout diagnostics prove Adapterman refused to initialize
because the fixture used the default PHP ini instead of the repository's
cli-php.ini (required native HTTP/session functions were not disabled).
Correction is test-only: default to the existing application cli-php.ini while
retaining PHP_INI override and startup stdout diagnostics. No runtime source,
dependency or ini content change. Fresh portable default-ini invocation on the
actual PHP8.1 server PASS both lifecycle tests; GitHub rerun is still pending.
These previous failures must not be relabeled as passed. Live runtime remains
the independently verified e651562d patch. No new service restart.

## Active handoff - 2026-11-26 - Codex - WebMan CI startup failure under investigation

PR53 initial commit baef044: both PHP matrix jobs FAILED in the new isolated
fixture startup (no child observed within5s); installer/schema jobs passed.
This is NOT a CI pass. Live server remains on the independently verified patch
and is healthy. Added fixture stdout to startup errors so CI can report the
actual startup reason; no production implementation change. Do not merge this
branch while validation is failing. New isolated portable tests passed on the
actual PHP8.1 server; GitHub startup difference is not diagnosed yet.

## Active handoff - 2026-11-26 - Codex - WebMan restart lifecycle repaired

Owner requested fixing the production WebMan restart. The inherited deployment
at 252782b had returned to the original webman.php (SHA256 484c45f0...) and was
STOPPING on graceful QUIT. Four drained HTTP children retained no listening or
HTTP socket; one retained only Redis sockets. Verified exact parent/command,
PID start time and idle CPU, then SIGINT only those drained children. The
owner's already-pending Supervisor restart completed. No SIGKILL was requested.

This integrates the previously documented Nov8 lifecycle patch into repository
source, so future installs/updates retain it. Replace undefined Worker::stopSelf
with supported child-local stopAll, which drains output before replacement.
During graceful shutdown, finish once TcpConnection::$connections is empty;
the destructor-based connection counter can retain closed Adapterman objects.
Do not exit while a live keepalive or pending output connection remains.
No vendor, dependency lock, runtime configuration, DB or Supervisor policy edit.

Exact source files: webman.php; tests/WebmanLifecycleTest.py (portable isolated
real Workerman/Adapterman subprocess regression); .github/workflows/ci.yml
(PHP8.1/8.2 build matrix runs it after composer install); AI_HANDOFF.md.
The regression harness is adapted from the private Nov8 four-case reproducer.
It uses temporary logs/PIDs, loopback ephemeral ports and the installed autoload,
without loading Laravel/start.php or connecting to the application DB.

ACTUAL validation before commit: PHP8.1.32/Workerman5.2.2/Adapterman0.7.1 syntax
PASS; original hang and undefined-method fatal both reproduced in isolation;
patched graceful keepalive/full512KiB response and request-limit recycle both
PASS. Portable committed-form harness also PASS both cases on the same runtime.
Scoped atomic live webman replacement preserved uid/gid/mode. Protected hashes
(.env, composer.lock, cli-php.ini, custom app rules, update.sh, webman-manager.php,
Supervisor WebMan.ini) all unchanged. Warm managed restart completed in5.614s,
without manual signals, with24 direct/HTTPS HTTP checks PASS, expected403 for
anonymous user info,30s monitor and2manager health cycles, no new inspected log
errors/fatals. Other services remain running. An existing owner updater restarted
the config agent after the initial unblock; that restart was not requested here.

At preparation: live webman patch is UNCOMMITTED at inherited252782b; source PR
commit/CI/merge are not yet complete. Full repository regression and GitHub CI
have NOT run for this change yet; don't claim them passed. Private backup and
verification receipts are /root/irboard-webman-repair-20261126. Prior untracked
transfer/node-probe files preserved. No server reboot or public release.

## Active handoff - 2026-11-25 - Codex - one editable Telegram menu and contextual Back

Owner's follow-up explicitly requested menu transitions without a flood of
messages, Back returning one step, and more improvements. Continued on the clean
fix/telegram-customer-experience branch from c505f5a, draft PR45, with main still
839bdb3. No deployment/merge requested or performed.

New TelegramMenu holds a bot/account/binding-scoped cache session (4h, max16
view entries), current message ID and bounded content pages. Customer menus,
forms and help now use inline buttons. handleWebhook buffers text rendering and
edits the final screen once per update; short feedback survives redirects.
Main menu resets history; menu_back, legacy cancel_input, /back and /cancel
restore the previous safe view/prompt. Refresh and list pagination replace the
current history entry. Back restores ticket subjects, clears obsolete input,
revalidates owner/status for coupons/checkout/receipts and never re-executes
purchase/payment/fulfilment/reset/ticket-send actions. Card receipt instructions
can be rebuilt from the existing record without creating another payment.

Telegram "not modified" is successful. Missing/uneditable menu -> one replacement,
best-effort retirement of old buttons; 429/5xx/timeouts never send a duplicate
fallback menu. Old message callbacks are rejected. Important current-menu actions
are checked against the offered buttons and reserved with atomic Cache::add
before business execution, preventing queued/double taps even before the first
menu edit completes. This complements, rather than replaces, existing financial
validators/transactions. Cache must be persistent (normal file/Redis; array is
test-only). Expired history recovers to home, editing the callback's text menu.

Help text remains in the panel; files, images and credentials are requested with
explicit buttons. Returning to help never downloads files or shows credentials
automatically. The existing per-platform credentials checkbox now enables the
request button. Existing file-id cache/upload/link fallbacks remain covered;
their test flows now explicitly request a file/credentials. Long ticket content
uses in-place text pages instead of emitting many messages. External notifications,
requested files/photos and incoming user messages are separate from the menu.

Validation on PHP8.2.36: all7 changed/new PHP source/test files lint; exact focused
CI money/order/gift/Telegram gate PASS196tests/1487assertions with
--fail-on-warning --fail-on-risky. Added16 TelegramMenuNavigationTest cases,
including an interleaved callback arriving after settlement but before menu edit;
existing180 tests still pass with updated interaction assertions. CI gate now
includes navigation tests. git diff --check PASS. Full repository suite and live
Telegram/gateway not run. SQLite :memory: and HTTP fakes only; no schema change.
docs/telegram-bot.fa.md updated. Refreshed the illustrative preview from actual
faked outgoing send/edit payloads at /workspace/scratch/irboard-telegram-preview
(.html/.png), visually inspected with headless Chromium, no horizontal overflow.

## Active handoff - 2026-11-25 - Codex - Telegram customer experience

Owner requested a professional, attractive and usable Telegram bot with working
customer features. Started from clean main 839bdb3d34122c69c8c504f9680e00adf65491b4
in /workspace/Irboard; branch fix/telegram-customer-experience. Work is scoped to
the actual Telegram conversation and its command registration, not a web-admin
bundle redesign.

TelegramBotService now uses escaped HTML cards, a persistent Persian dashboard,
complete sale-period buttons (including zero-price and perpetual plans), bounded
plan/order/ticket pages, correct perpetual-service links, usage/expiry status,
wallet presets and strict Persian/Arabic/ASCII integer amounts. Added owner-scoped
order details, payment resumption/status refresh and clear unavailable-gateway
handling. Existing TelegramOrderService/OrderService still own money operations.
Financial actions stay blocked during claimed card-receipt review, while tracking,
service information and support remain accessible. Returning home/cancelling input
clears both bot_step and bot_data; cancelling input retains the unpaid order.

Message and callback entry points enforce private owner chats, banned status and
channel membership; check_join now works. Empty-token webhooks are rejected.
Callbacks are acknowledged, long conversation text is chunked within Telegram's
limit, and parse errors can fall back to plain text. Incoming text and complete
Telegram sendMessage responses are no longer written to logs. Older media/payment
transport code is otherwise retained; this is not an audit of every Telegram log.

TelegramTrialService replaces the fake external-panel test success with a real,
row-locked activation of the existing native try_out_plan_id/try_out_hour plan.
It respects test_limit, refuses admin/staff/existing-plan/paid-order accounts,
preserves existing service and does not consume quota through old test_ID buttons.
External Marzban/X-UI provisioning is not implemented. BotView centralizes periods,
escaping, status, navigation and amount parsing. Tickets have guarded confirmation,
history pages and owner-scoped closure confirmation. TelegramService command
discovery adds customer shortcuts, strips unsupported leading slashes and dedupes.

Validation: PHP 8.2.36 in a temporary php:8.2-cli Docker container; Composer install
from unchanged lock, ignoring ext-pcntl ONLY for this test container (no Horizon
workers are run). All six changed/new PHP files lint. Exact CI money-path gate,
including new TelegramCustomerExperienceTest and CustomPlanAdminTest, PASS
180 tests / 1300 assertions, --fail-on-warning --fail-on-risky. The 29 new customer
tests cover navigation, channel checks, bans/group privacy, periods, pagination,
order ownership, perpetual/missing plans, amount validation, pending receipt
support, real trials/replays, ticket closure/history, command registration, HTML
fallback and unconfigured webhook rejection. CI's existing focused gate includes
the new test. git diff --check passes. Full repository suite was not run.

docs/telegram-bot.fa.md documents features and configuration. A local illustrative
preview renders actual faked outgoing payloads with synthetic SQLite data:
/workspace/scratch/irboard-telegram-preview.{html,png}; inspected with headless
Chromium, no horizontal overflow. It is a presentation preview, not a Telegram
client capture. No real bot token, gateway, production database, deployment,
live Telegram send, merge or release used. Native trial configuration and HTTPS
app_url must be set on the target panel; re-saving its webhook refreshes commands.

## Active handoff - 2026-11-19 - Claude - app template: `bypass-lan` on

Doctor Mobile 2.3.11 turns the LAN bypass on by default and makes all four of
its cores read the `bypass-lan` key (it used to reach sing-box only; MDns and
TrustTunnel had no LAN bypass at all). The template the app adopts as its
defaults must carry the app's own values, or publishing it changes phones, so
`resources/rules/default.dm-app.json` now has `"bypass-lan": true` (with a
note that every core reads it), and `tests/Feature/AppConfigDocumentTest.php`
asserts it. A panel that publishes its own `custom.dm-app.json` with `false`
keeps LAN traffic in the tunnel on sing-box, MDns and TrustTunnel.

Validated: `php artisan test --filter=AppConfigDocumentTest` (see the PR).

## Active handoff - 2026-11-19 - Claude - the IP-subscription switch in the web admin

The owner updated the panel and could not find `subscribe_serve_ips`: the
setting was saved and read by the server, but the prebuilt admin bundles only
draw the settings they were built with, so no switch existed in the web admin
(the app shows it only from drmobile 2.3.10, not built yet).

- `scripts/patch_admin_subscribe_serve_ips.py` (new, same contract as the
  smart-bot patch: one fenced row, anchors checked before writing, idempotent,
  `--check`): a switch "ارسال IP نودها در اشتراک" with a description, right after
  "نمایش اطلاعات اشتراک در اشتراک" on Settings > System settings >
  Subscription. It saves through the tab's own `config/save` call.
- Applied to `public/assets/admin/umi.js` and `umi-fa.js`; admin cache key
  bumped to `node-endpoints-3-serve-ips-1` in `resources/views/admin.blade.php`.
- CI runs the patch's `--check`. `tests/AdminMihomoNodesBrowserTest.cjs`: the
  fixture server answers `config/fetch` and `config/save`, `openPage` takes a
  route, and a new test opens the subscription tab in both bundles, finds the
  switch off, turns it on, checks the save carries `subscribe_serve_ips=1` with
  the rest of the tab unchanged, and that the switch reads on after the reload.
- `docs/node-ports.md`: where the switch is, and the config-file fallback.

Validated: the new browser test passes on the patched bundles and fails on the
unpatched ones (no row); `node --check` on both bundles; the other four bundle
patches still `--check`. Not run: the panel itself with a real browser login.

## Active handoff - 2026-11-19 - Claude - node IPs in subscriptions (server exposure audit)

The owner's exposure audit (app side in drmobile 2.3.8/2.3.9) found that
clients resolve node host names in plain DNS before the tunnel is up. New
setting `subscribe_serve_ips` (subscribe group, default 0; ConfigSave +
ConfigController fetch): `app/Services/NodeAddressResolver.php`, applied in
`ClientController::subscribe` (the relay mirror builds from it too) and the
legacy `AppController::getConfig`, serves a node's IPv4 address instead of its
host name where nothing depends on the name (rules in `docs/node-ports.md`):
TLS name pinned to the old host, HTTP transports need their own Host header,
Cloudflare addresses and `keep-domain`-tagged nodes untouched (tag not
served), only vless/vmess/trojan/hysteria/tuic/anytls/shadowsocks.
`tests/Unit/NodeAddressResolverTest.php` 7/7 through a minimal PHPUnit
stand-in, added to CI's focused phpunit gate. Not run: a live subscription
with the setting on. The owner turns the setting on.

Review fix (Codex P2): an empty top-level `server_name` (the AnyTLS column
defaults to NULL) is filled with the node's nested TLS name when it has one
(REALITY's cover site), else the old host. The AnyTLS link and Clash builder
prefer the top-level value, so filling it with the host had replaced the
cover site. Regression test failed on the first version, passes now.
Lookups are cached 10 minutes; a failed one is cached as '' for 2 minutes so
a name that stopped resolving does not cost every subscription a DNS
timeout (checked with a stand-in cache: localhost, a `.invalid` name).

## Active handoff - 2026-11-19 - Claude - UDP nodes get a real port check

The owner reported that every UDP node's badge read "UDP unverified". UDP
has no generic connect, so the probe now asks each UDP node the question its
protocol answers:

- `app/Services/NodePortTargets.php`: UDP targets carry a `probe` hint:
  `quic` for TUIC, ShadowQUIC, MASQUE and Hysteria (with `obfs`
  salamander/xplus and `obfs_password` when the node is obfuscated; an
  unknown obfuscation gets no probe), `dns` (+ first `domain`) for MDNS. A
  relay takes its root's obfuscation. Other UDP types get no hint.
- `scripts/node_port_probe.py`: `udp_endpoint()` sends a 1200-byte QUIC
  long-header datagram in the reserved version 0x1a2a3a4a (wrapped in
  Salamander: BLAKE2b-256(key||8-byte salt), or xplus: SHA-256(key||16-byte
  salt), both read from the hysteria/mihomo sources) or a DNS query, three
  tries a second apart, on a connected socket so an ICMP refusal surfaces.
  Results: open/quic_version_negotiation, open/dns_answer, open/udp_reply
  (any datagram back: the port is open), closed/refused,
  unreachable/no_reply. The key is never written to the report. Targets
  without a hint keep `udp_unverified` and get no packet.
- `scripts/admin_mihomo_form.js` (badge): Open (UDP) / Closed (UDP) / No
  reply (UDP) with a tooltip naming the protocol asked; silent protocols
  stay "UDP unverified". Both bundles re-patched (`--check` passes); admin
  cache key bumped to `node-endpoints-3`.

Device bans now stay on the device (same PR): a device ban used to ban only
the accounts it was applied to; its hash went into `v2_device_ban` and was
never consulted again, so the same phone could sign up again at once.
`DeviceIdentityService::bannedDevice($header)` matches the X-Device-Ids
pairs and bare hashes against unreverted ban rows (a failed query never
blocks sign-in). `AuthController::register` refuses a banned device;
`login` refuses it unless the account is admin or staff. Google sign-in is a
browser redirect without the header and is not covered; existing sessions
of other accounts on that device are not cut (sign-in/up only).
`tests/Feature/DeviceBanTest.php` (blocking CI step with StaffScopeTest).

Validated: `tests/NodePortProbeTest.py` 18/18 (new: real local UDP servers
for QUIC VN, Salamander and xplus, wrong key, DNS, ICMP-refused port, silent
protocols, key absent from the report); `tests/AdminNodePortsTest.cjs` 14/14
(new UDP evidence test); `tests/Unit/NodePortTargetsTest.php` 11/11 through a
minimal PHPUnit stand-in (CI runs the real one). Also checked against a real
quic-go listener built from the fork Hysteria uses (apernet/quic-go), plain
and behind a Salamander socket: both answered Version Negotiation; with a
wrong key it still answered a decoded-as-garbage datagram (open/udp_reply),
which is true of the port. Not run: a live Hysteria/TUIC/MDNS node from the
panel server.

## Active handoff - 2026-11-18 - Claude - review of Codex's node-port work (PR #37 follow-up, #38, #39)

The owner asked for Codex's recent work to be reviewed, integrated and its
bugs caught. Reviewed 557027d (scoped firewall ownership), #38 (port badge in
both Umi bundles) and #39 (endpoint reachability probe) at main 3edfe22.

- `scripts/node_ports.py`: on a dual-stack server whose ufw has `IPV6=no`,
  `Firewall.detect()` raised, so the agent changed nothing and no node port
  was ever opened. ufw then filters IPv4 only and its IPv4 rules are still
  needed: they are opened and the status gains `warnings` naming the limit.
  `tests/NodePortsAgentTest.py::test_ufw_with_ipv6_disabled_still_opens_ipv4_ports`
  fails on the earlier code with that RuntimeError and passes now (23/23).
- `server_config_agent.sh`: the reachability probe ran in the agent loop
  every minute; a batch (artisan up to 10 s, connects up to 20 s) held queued
  server-config tasks meanwhile. It now runs in the background under
  `flock -n` (falls back to the old inline run without flock): checked here,
  the loop returned in 2 ms and an overlapping second start was skipped.
- `docs/node-ports.md` notes both. No bundle, PHP or UI change.

Staff (reseller) scope, same PR:
- `Staff\UserController::sendMail` and `::ban` called a `filter()` the class
  never had, so both always failed with a 500; the admin filter they were
  copied from would have reached every account. A private `filter()` now
  always scopes to `invite_user_id = staff id`, then applies whitelisted
  filter rows only.
- `Staff\TicketController` listed, read, replied to and closed every ticket on
  the panel: it now sees only tickets of its own customers.
- Staff notice routes pointed at the admin's controller (create, change,
  delete notices every user sees): only `notice/fetch` remains, read-only
  (`Staff\NoticeController::fetch`; its unused save/drop were removed). The
  app uses only `staff/reseller/*`; no page calls the removed routes.
- `tests/Feature/StaffScopeTest.php` (new blocking CI step): ban and mail reach
  only the reseller's customers, tickets are only theirs, notices read-only.
  Not run here (no vendor in this container); `php -l` passes.

Not changed, by decision: the badge code stays fenced inside
`scripts/admin_mihomo_form.js`, the source the node-list patcher already
inlines into both bundles (moving it buys nothing at runtime).
Validated: `python3 tests/NodePortsAgentTest.py` 23/23, `python3
tests/NodePortProbeTest.py` 10/10, `bash -n server_config_agent.sh`. Not run: real
ufw/firewalld; the agent on a live server.

## Active handoff - 2026-11-16 - Codex - IN PROGRESS: remote endpoint evidence for node-port badges

Owner reports every badge Unknown. The deployed local firewall snapshot is
fresh but empty, while 21 remote nodes report serving. The earlier UI's
local-firewall-only scope cannot answer their requested endpoint status.
Add separate bounded background TCP reachability for each row's own client
host/port, including relays; expose the snapshot in the existing admin GET.
Refused is closed; timeouts are unreachable, and UDP remains unverified
without a protocol response. Never let probe failures change firewall rules.
All runtime UI code stays embedded in both Umi bundles, no JS sidecar.
Implemented separate bounded/deduplicated background observations with an
independent snapshot, exact own endpoint/version matching, TCP-qualified
labels, timeout versus refusal distinction, and explicit UDP-unverified
labels. MDNS is a UDP DNS tunnel and is not marked closed from a TCP refusal.
Unfinished batch-budget work stays Unknown, never unreachability evidence.

Validation: JavaScript13/13 PASS; probe Python10/10 on Windows and Debian;
existing firewall22/22 PASS (Windows uses import compatibility shim). Pure
target tests9/9 via minimal stand-in, not PHPUnit; real PHPUnit added to CI.
Chrome full23/23 PASS before final UDP label qualification, focused final7/7
PASS on both Umi and Persian mobile including MDNS no false TCP success.
PHP/Bash lint, patch --check and bundle syntax PASS. Real configured endpoint
observations verified privately; firewall rules unchanged. Source has no
operator hosts or node credentials. Preparing commit; CI/deployment pending.

## Active handoff - 2026-11-16 - Codex - LOCAL VALIDATED: node-port status embedded in both admin Umi bundles

Owner requests a green/red port-status badge next to each node address in
both admin Umi bundles. Work from main0a8746a in an isolated clone; previous
PR37 firewall fixes were merged and deployed in the preceding session.
Plan files: scripts/admin_mihomo_form.js, scripts/patch_admin_mihomo_nodes.py,
public/assets/admin/{umi.js,umi-fa.js}, resources/views/admin.blade.php,
tests/AdminNodePortsTest.cjs, tests/AdminMihomoNodesBrowserTest.cjs,
.github/workflows/ci.yml, docs/node-ports.md and this handoff.
Latest owner clarification: the feature must execute inside umi.js/umi-fa.js,
with no separately loaded JS. The maintained helper is embedded in the
existing admin_mihomo_form.js and patcher inlines it into both full bundles;
there is no new standalone source/served script. Admin view cache key bumped.
Unit tests 9/9 PASS for exact IDs/ports/transports, parents, stale/error/edit
neutral states, shared request, auth/navigation races, and Persian labels.
An initial strict parser rejected ISO milliseconds; corrected and retested.
A source-move encoding regression was caught by the Persian-label test and
corrected before publishing. All admin patch --check and bundle JS syntax
checks PASS. Real Chrome browser suite 19/19 PASS (71.48s), including the
existing node forms and three new status cases: both full bundles in EN/FA,
actual mobile UA/list rendering, adjacent column, green/red/gray indicators,
service-port/transports/parent mapping, stale/error neutral, one authenticated
read, and no standalone runtime script. Focused status tests also 3/3 PASS.
Screenshots inspected in Persian desktop/mobile. CI/commit/deploy pending.

The existing status API is local-firewall evidence, not an external port
scan: unsupported/remote/missing/stale/failed reports must remain neutral.
Map exact typed node references, current service port/range and transports;
parent rows use their parent's service listener. Share one authenticated
request/poll across all visible badges and discard responses across logout
or navigation. No firewall writes or new probe service in this task.

## Active handoff - 2026-11-16 - Codex - FIXED/LOCAL VALIDATED: PR37 firewall review fixes, CI and deployment pending

Owner authorized merge and deployment of PR37. Preparing fixes for four P2
findings before shipping: partial firewalld writes lose ownership, UFW
source-restricted allows are mistaken for public access, firewalld default
zone may differ from the ingress zone, and iptables ignores IPv6. Files to
change: scripts/node_ports.py, tests/NodePortsAgentTest.py, docs/node-ports.md
and this handoff. Work in an isolated local clone, not the live checkout.
Implemented scoped ownership: firewalld active zones, runtime/permanent
separately; public inbound UFW rules with independent IPv4/IPv6 ownership;
iptables/ip6tables independent rules; failed inspection/address discovery
stops safely. Existing operator rules are not adopted when only another
scope is missing. The command reports errors for partial operations and
retries them while keeping successful changes recorded.

Windows simulated tests 22/22 PASS (Linux import/nonroot compatibility shim
only), Debian 22/22 PASS. Real iptables + ip6tables in an isolated network
namespace: single ports, UDP ranges, re-add after flush/reboot simulation,
and removal all PASS, operator 443 rule preserved in both families. Actual
UFW --dry-run accepts add/delete syntax for both families and port ranges;
UFW was not enabled or changed. Host rules before/after namespace validation
match after excluding iptables-save timestamp comments. An initial raw-hash
audit failed because those comment timestamps changed; corrected audit PASS.
bash -n agent/update, Python compilation, admin native-help --check and git
diff --check PASS. Real firewalld and enabled-UFW integration not run. CI and
full Laravel tests pending; preparing commit, no merge/deployment yet.
Prior implementation and the failed-removal fix are Claude's commits; this
entry does not claim them. Known limits: all active firewalld
zones are managed (no per-node bind-interface setting); custom nftables/
chains and provider firewalls are outside scope; identical UFW rules later
replaced by an operator cannot be distinguished from the original rule.

## Active handoff - 2026-11-16 - Claude - node ports on the panel's own server, REALITY port help

The owner asked for this: a node running on the panel's server gets its port
opened in that server's firewall automatically, closed again when the node is
deleted, with shared ports kept open until their last node goes.

- `app/Services/LocalNodePorts.php` decides (pure, tested without a
  framework): a node is local when its V2bX last reported from one of this
  server's addresses, or its host is or resolves to one. Loopback never counts
  (SSH-tunnelled V2bX instances report from 127.0.0.1). Service port with the
  node type's protocols; children and unmanaged protocol nodes add none.
- `php artisan node:local-ports --ips=...` prints the union as JSON, or
  {"ok":false} on any failure.
- UniProxy `status`/`user` remember the reporter address for a day
  (`CacheKey NODE_REPORTER_IP`, keyed "type#id").
- `scripts/node_ports.py`, run by `server_config_agent.sh` every minute and at
  once on `storage/node_ports_dirty` (touched by every node model's saved and
  deleted events, AppServiceProvider): opens what is needed and not allowed,
  records it in `storage/node_ports_state.json`, closes only recorded ports no
  node needs, changes nothing when the panel cannot answer. firewalld, ufw and
  iptables (DROP/REJECT policy); an accept-by-default firewall needs nothing.
  artisan runs as the panel directory's owner (no root-owned storage files).
- Admin: `GET /{admin}/system/getNodePorts` returns the agent's last status
  (`storage/node_ports_status.json`): firewall, ports with their nodes,
  allowed, listener, opened/closed, errors.
- `update.sh` now restarts the server-config agent (a running bash loop keeps
  its old code otherwise).
- The REALITY dialog's "Server Port" showed the node listening-port help
  (common `server_port`); the `tls` section now has its own text (the cover
  site's port, normally 443). Bundles re-patched with
  `scripts/patch_admin_native_node_help.py`; `--check` passes.
- Docs: `docs/node-ports.md`.

Validated here: `tests/Unit/LocalNodePortsTest.php` 9/9 through a minimal
PHPUnit stand-in (no vendor here: composer filled the disk with source clones);
`tests/NodePortsAgentTest.py` 9/9 against simulated firewalld, ufw, iptables
and an open firewall; the reconcile against real iptables in an isolated
network namespace (opened 2053/tcp, 2053/udp and a 2000:2010/udp range with
the tag, left the operator's 443 rule alone, closed each when unneeded);
`php -l` on every changed PHP file, `bash -n` on the agent and update.sh, the
other admin patch scripts' `--check`. CI adds: the agent tests, a
`node:local-ports` run on the empty schema (must answer ok with no ports) and
LocalNodePortsTest in the focused phpunit gate. Not run here: the full
PHPUnit suite, ufw and firewalld for real (not installed), the agent on a live
aaPanel server.

Review fix (Codex, P2): a removal that failed or timed out used to drop the
port from the record anyway, so it was never retried and stayed open while the
status read success. Removal now reports success only once the rule is really
gone (firewalld runtime and permanent queries, ufw status, iptables -C), and a
failed one stays recorded with an error and is retried; the new test fails on
the earlier code for all three backends.

Risks: on ufw, `ufw delete allow` removes the rule even if an operator later
added the identical rule by hand; a node whose host and V2bX report are both
elsewhere but which still listens here (an unusual NAT) is not detected.

## Active handoff - 2026-11-14 - Claude - public templates name no operator host

This repository is public. One deployment's own hosts, relay IP rule and brand
tag were removed from what it ships; an operator keeps theirs in the custom.*
copies next to each template (resources/rules/.gitignore ignores custom.*).
Files: resources/rules/{default.clash.yaml,app.clash.yaml,default.sing-box.json,
default.sing-box.old.json,default.hiddify.json,default.dm-app.json};
config/{exchange,mirror}.php and app/Console/Commands/MirrorBuild.php (comments
only); host/path mentions in this file; .gitignore + `git rm --cached
storage/appstore/apps.json` (written by the admin app-store screen and names
download hosts); update.sh keeps runtime files under storage/ that an update
stops tracking (copied aside before the fast-forward, restored after);
app/Protocols/Singbox/SingboxOld.php; tests/Feature/{AppConfigDocumentTest,
SingboxPickerGroupTest}.php; a ci.yml step simulating the apps.json update.

- Rule-set URLs in the sing-box/Hiddify templates point at the upstream
  Chocolate4U/Iran-sing-box-rules release (each URL answered 200), downloaded
  through the proxy group rather than DIRECT.
- default.dm-app.json: update_sources names GitHub only (the app appends its
  built-ins after the list); transfer_check_endpoints is no longer published,
  so the app uses its built-in endpoint unless custom.dm-app.json sets one.
- SingboxOld filled the picker selector only when its tag equalled app_name;
  it now also fills a selector offering the automatic group, as Singbox does.
- AppConfigDocumentTest gains an allowlist of the hosts the shipped templates
  may name; a new host fails CI until it is added on purpose.

Validated here: templates parse (json/yaml), the appConfig flatten and the
document assertions via a standalone replica of the controller, the host
allowlist, SingboxOld before/after via a replica (old: picker offered only the
automatic group when app_name differed), php -l, the new ci.yml step against
the old update.sh (fails) and the new one (passes). The Laravel suite itself was
not run locally (no vendor tree): CI is the first full run.
Risks: an operator who relied on the removed values must copy each default.*
to custom.* before updating. Git history and existing forks still contain them.

## Active handoff - 2026-10-21 - Codex - both gift P1s FIXED/LOCAL PASS; CI required before merge

User authorized finishing all GitHub sync/merges. UNCOMMITTED runtimefix exactfiles:
app/Services/{GiftOrderService,CouponService,OrderService}.php;
app/Http/Controllers/V1/User/{OrderController,UserController}.php;
app/Console/Commands/ActivateReservedPlans.php; tests/Feature/PurchasedGiftOrderTest.php;
this handoff. Four regressioncases failed BEFORE changes, passAFTER. Latestrequired
set133tests/1102assertions PASS on LOCALPHP8.5.8, not8.1. Addedcouponcheckout +partial
schemarefusal beforemoney/transaction regressions. No newDDL/pricing/comma/formula
change. See ignored ../audit/github-complete-{gift-before,gift-after,panel-final}.*.

Fixed gifts now capture original commercialterms at save before payment, in typed
kind=fixed_gift snapshot in existing hidden custom_snapshot JSON. ALL couponuse
paths copy snapshot. ExistingplanIDs retained whencontractunchanged; edited/deleted
plans get hidden gift- keyed templates (existinguniqueindex), no mutation ofpublic
plans. Fulfilment and queuedactivation resolve frozenquota/name/group/device/speed/
reset/carry; summary reports originalterms. Fixedtemplates are NOT labelledtailored
in userresponse. Onetimequeuedactivation uses expired_atNULL, replay doesnotreset
usage. Newgiftcreation fails503 beforewalletcharge if snapshot schema/index partial.
Legacypaidfixedgifts with NO historicalsnapshot retain pre-existingliveplanbehavior;
original deleted/edited historicalterms cannot be magically reconstructed. Existing
zero-cash/coupon-once/buyerreceipt semantics retained byregressions. No runtime
productiondeploy or customertariff/data writes in this GitHubtask. Pushreviewfix,
wait freshPHP8.1+8.2 mandatoryCI, reply+resolveactualP1threads, then guardedmerge.

## Active handoff - 2026-10-21 - Codex - backend P1 reproduction/fix; OpenWrt modules recovered

appPR15 successfully MERGED at guardedhead4c27ff06 to mainedaf4b25 (GitHub result).
Backend P1 regressions reproduced BEFORE code changes:4tests/19assertions/4FAIL
(purchased quota/name changed, deletedplan500, queueddeletedplan neveractivated,
onetime activated expirednow). After fix4PASS/39assertions; requiredfinancialset
131PASS/1090assertions on currentdefaultPHP8.5.8 (NOT productionPHP8.1 yet). Exact
logs ../audit/github-complete-gift-{before,after} and panel-mandatory. Additional
coupon-checkout+partialschema tests added, pending final rerun/CI8.1+8.2.

UNCOMMITTED exact backend runtime files: GiftOrderService typed fixed_gift snapshot
in existing hidden custom_snapshot JSON; capture purchase-time quota/name/access/
reset/carry, preserve ordinary IDs iftermsmatch, hidden gift- template ifedited/
deleted; CouponService attaches same snapshot on ALL couponuse paths; OrderService
uses frozenplan; ActivateReservedPlans re-resolves underlocks and onetimeexpiryNULL;
OrderController snapshot beforewalletcharge +earlyfullschemagate; UserController
keeps fixedtemplate distinct from tailoredUI. PurchasedGiftOrderTest adds meaningful
regressions. NO newDDL or changes to comma/thousands/priceformula. Legacyfixedgifts
without historicalsnapshots keepexistingbehavior; oldterms cannot be reconstructed.
No productiondeployment/newpayment/tariffchange. DO NOT mergebackend beforefinalCI.

Root inherited20modulefiles copied ONLY into isolatedOpenWrt source dirs with LF;
rootpreserved. MultiWANWindowsrace/vet/LinuxARM64build/LinuxAMD64testcompilePASS.
DisposableownedVMresumed PID12864 using exactprioroverlay +secondusrQCOW; /usr
bindmounted frompersisteddisk. Nativekernelintegration justexecuted; inspectresult
beforeclaimpass. LiveNanoPi unchanged. Need moduleCI/syntax/patchchecks, validation
and sources update, commit/push/OpenWrtPR/merge; backendP1threadreplies/resolution
onlyafterpublishedfix. CurrentcodechangesUNCOMMITTED, no unsafecode shipped.

## Active handoff - 2026-10-21 - Codex - all GitHub synchronization/merges AUTHORIZED; backend P1s discovered

User explicitly requested complete correct synchronization of ALL remaining work
including inherited MultiWAN/WiFi modules and main merges. Fresh read/status/logs
read across root/OpenWrt/panel; preserve inherited files/authorship. Source appPR15
head4c27ff06 verified semanticdiff onlydocs fromtested0dc6662, CI39553978590testSUCCESS,
no reviewthreads. Guarded expectedhead MERGE succeeded: mainedaf4b25d8b56257f1c66ca9fc8b8385666d1272.
No release/tag/updater write, no productcode changed by this merge.

IMPORTANT: fresh backend reviewthread query found TWO unresolved P1 comments on
850f998 GiftOrderService: fixed gifts lack immutable entitlement on edited/deleted
plans; reserved onetime gift becomes expirednow in reserved:activate. They were
not surfaced by previous source-sync handoff and MUST be reproduced/fixed/tested
before backendPR15merge. Backendmain remainsfb1c64d. Runtime fix NOT yet made;
no productionchange this turn. Investigating safe snapshot path including existing
payment/coupon-route and queued activation; no comma-number contract changes.

Inherited root openwrt/multiwan + wifi-scan-fix were installed Oct15 per durable
records (reconstructed earlierwork), not new code authored this turn. Will recover
into isolatedfix/openwrt-2.2.5, review and run unit/race/nativekernel+syntax checks
before commit/push/PRmerge. Real router must stayconnected; no need to reinstall
alreadymatchingmodules merely for GitHub. Current .1 core deployment remains as
previous validated. No delegation. Current work UNCOMMITTED until stated below.

## Active handoff - 2026-10-21 - Codex - backend source synchronized; required CI PASS on PHP8.1/8.2

Owner-authorized source sync COMPLETE for runtime commit
850f9989df3c9f339b835709d7617c7d9ce8d06f, PUSHED to fix/posttest-gift-orders.
PR15 is ready for review, updated with current scope and validation, NOT MERGED:
https://github.com/PoriyaVali/Irboard/pull/15
Existing main remainsfb1c64d. This entry is a documentation-only checkpoint;
no runtime files or production state changed after the tested feature commit.

Fresh GitHub CI39552754029 SUCCESS at EXACT850f998:
https://github.com/PoriyaVali/Irboard/actions/runs/39552754029
All4jobs SUCCESS: PHP8.1, PHP8.2, installer, install.sql schema. Mandatory regression
127tests/1051assertions PASS on BOTH PHP versions. Real Chromium admin21PASS/0FAIL.
Local PHP8.1 same127/1051PASS. Fresh INFORMATIONAL whole-suite result on BOTH PHP
versions:176tests/1338assertions/5ERRORS, same unrelated GoogleAuth SQLite fixtures
as prior baseline. Required CI is green; this is NOT a whole-backend test pass.
Log ../audit/github225-panel-ci.log; no real payment or concurrent MySQL test.

Exact runtime/test changes in850f998: app/Http/Controllers/V1/User/UserController.php,
app/Services/GiftOrderService.php, tests/Feature/CustomPlanGiftOrderTest.php and
tests/Feature/PurchasedGiftOrderTest.php, plus this handoff. Additive active/reserved/
processing receipt metadata was ALREADY LIVE since152; no deployment, schema,
settings/reference approvals, tariff changes or customer writes in this task.

Paired app sourceeb00ef0d PUSHED to drmobile PR15 (ready, not merged), version
2.2.5+156, local full1361PASS/2SKIP/0FAIL. Owner already published binaries, all5
hashes matched final local156. No new release/tag/updater writes. Prior author
identities retained; new commits authored Codex. No force push or delegation.

## Active handoff - 2026-10-21 - Codex - receipt source PUSHED; PR15 ready; fresh CI running

Commit850f9989df3c9f339b835709d7617c7d9ce8d06f (Codex) is PUSHED to
origin/fix/posttest-gift-orders. Exactly five files: this AI_HANDOFF.md;
app/Http/Controllers/V1/User/UserController.php; app/Services/GiftOrderService.php;
tests/Feature/CustomPlanGiftOrderTest.php; tests/Feature/PurchasedGiftOrderTest.php.
No newly implemented runtime behavior this turn: this records the metadata patch
already LIVE since152. No redeployment, schema, setting/tariff or customer changes.

https://github.com/PoriyaVali/Irboard/pull/15 is UPDATED with final tailored-admin,
gift-card and receipt scope and READY FOR REVIEW, not merged. Main unchanged;
unrelated PR14 remains open. Owner explicitly authorized source synchronization;
no force push/history rewriting and previous authorship preserved. App source
commit eb00ef0d is also pushed; app PR15 ready with version2.2.5+156. Owner already
published2.2.5 binaries; no binary/tag/updater changes byagent here.

Local PHP8.1 mandatory regression127tests/1051assertions PASS (16.893s), deprecated
PHPUnit XML-schema notice only. Current app full1361PASS/2SKIP/0FAIL. Diff and
high-signal credential scans PASS. GitHub CI39552754029 at exact850f998 RUNNING;
PHP8.1, installer and schema already SUCCESS, PHP8.2 completing. Full backend suite
not rerun locally; historical unrelated GoogleAuth fixture failures documented
below. Do not claim whole-suite pass. Final CI result and final documentation commit
pending. No physical device, actual payment or true MySQL race test performed.

## Active handoff - 2026-10-21 - Codex - GitHub sync authorized; gift receipt source ready

Owner approved the app work and requested source synchronization on GitHub. The
previous GitHub hold is lifted for completed app and related backend source. No
server deployment, binary release, tag or updater change is part of this task.

Exact pending backend files: app/Http/Controllers/V1/User/UserController.php,
app/Services/GiftOrderService.php, tests/Feature/CustomPlanGiftOrderTest.php,
tests/Feature/PurchasedGiftOrderTest.php, and this AI_HANDOFF.md. The two runtime
files are the metadata-only patch already LIVE as recorded below; no new product
code changes in this turn. Additive receipt reports real plan/quota and fulfillment
state; failed optional reads cannot undo an already committed redemption.

Validation rerun on PHP8.1: mandatory financial/custom/gift set127tests and1051
assertions PASS; log ../audit/github225-panel-mandatory.log and exit0. Deprecated
PHPUnit XML-schema notice remains. Full backend suite not rerun; prior unrelated
GoogleAuth SQLite fixture errors remain a known limitation. App156 frozen source
matches1,011 build-time hashes. Existing remote PR15 is a draft atd4a9999, matching
local HEAD. Branch had a main-only fetch refspec; fetched its feature ref explicitly
without changing the refspec. No AGENTS.md here; root coordination rules apply.

Status: these five files UNCOMMITTED; commit/push and fresh PR CI pending. Existing
owner and other-agent authorship preserved. No force push/main merge or delegation.

## Active handoff - 2026-10-20 - Codex - FINAL152 verified241/241; stale Android AOT RESOLVED; Laravel metadata LIVE; GitHub/public app HOLD

Supersedes the Android-staleness correction and the earlier premature222-check
completion entry below. Actual current out/test152 APKs ARE fresh and ready for
OWNER testing. Prior stale152 APKs and their oldchecksums were moved OUT of the
release folder into ignored audit/test152-rejected-stale-aot/ (all preserved).
Version remains unchanged: app is2.2.5+152, original151files remain in out/ unchanged.

Android152 first reused151 AOT despite current source/version152. Detected before
final delivery by new binary literal inspection, not by signatures/manifest alone.
Preserved .dart_tool/flutter_build as flutter_build-stale152 and build/app/intermediates/
flutter as flutter-stale152. Forced exact previously logged Gradle assembleRelease
arguments with --rerun-tasks --no-build-cache; same local Maven/signing/native inputs.
Actual fresh build192s,945/945tasks EXECUTED,EXIT0 (test152-android-forced-build.*).
New libapp.so includes gift-redemption-result in BOTHABIs; prior151does not. Current
local152 inspector adds19 freshness/feature checks for both AndroidABIs and Windows;
original release/Actions strict inspectors remain unchanged. Final ACTUAL5files
PASS241/241,0FAIL (test152-verification.json/.log/.exit0). Source802files unchanged.
Before-freshness222-pass report retained under test152-verification-before-freshness.*;
explicit invalid-for-delivery proof test152-stale-aot-rejection.json. Do not use those
old hashes. Windows152 was already fresh and required no second Windows rebuild.

Completed feature files/tests/server details in earlier152completion handoff remain
valid: account_actions.dart, new model/gift_redemption.dart,4translations, pubspec152,
profile tests and NEW docs/testing/2.2.5-152-gift-results.fa.md. Persistent readable
receipt gives actual plan name/GB/duration and active/reserved/processing state from
Laravel; old/unknown purchased gifts NEVER mislabel value0 as unlimited. Confirmation
appears before slow profile sync; account/dispose guards intact. FullFlutter1316PASS/
2SKIP, finalprofile14+visual2PASS, targeted124PASS; analyzer0errors/30baselinewarnings/
1126infosEXIT1 (not clean). Laravel mandatory127tests/1051assertionsPASS and gifts45/
470PASS onPHP8.1; unrelated broad112test run1ERROR missing Redis (initially APP_KEY).
No real gift redemption/payment/device/installer test was performed.

Laravel metadata2filepatch IS LIVE on the production panel, exact hashes/backups/API runtime
and HTTP200/403 checks in prior152completion entry and gift152-health-final.log.
No DB/schema/tariff/fulfilmentchanges. SIGUSR2 API drain needed idle closed-counter
cleanup via SIGINT ONLY already-unlistening/noHTTPsocket/CPU-idle children; fresh4
APIworkers confirmed. No Horizon/config-agent restart, no SIGKILL/activeHTTP termination.
Do not describe this as pure SIGUSR2-only exit. Deployed source remains UNCOMMITTED
patch atop e9c7456; no new commit/PR/Actions/tag/updater/public app release. RootHEAD
 ef32475/app9e8ed9c/paneld4a9999 unchanged; inheritedrootopenwrt preserved.

FINAL ONLY delivery artifacts in app/out/test152/:
- DoctorMobile-2.2.5-android-universal.apk 126399327 bytes SHA256 ce03c0f1041171e2febb04a8b5c7782494db7fcd50ff26194b4e4574fb0fd21e
- DoctorMobile-2.2.5-android-arm64-v8a.apk 68489189 bytes SHA256 a2457d808511906f01cd48067a9cf23fdd23f0a41f2e78bfc01f001131a79b4e
- DoctorMobile-2.2.5-android-armeabi-v7a.apk 68257753 bytes SHA256 596ecf5cd48498d48ab499f4600c213206c03dae4cab510ac2e0f5568471f06b
- DoctorMobile-2.2.5-windows-x64-portable.zip 73360218 bytes SHA256 6b85218d6a6e5f02702fd3479b14d19268423a46823daad0fd5f4a5442abb794
- DoctorMobile-2.2.5-windows-x64-setup.exe 48338366 bytes SHA256 c6e28a493f4bf64242939b061a95b00400602dae879208920915dd6ea0c7c09c
DoctorMobile-2.2.5-SHA256SUMS.txt regenerated from these exact5verifiedfiles. All3APKs
original signer a3e2fd30008124bc2358c084fd8907b5fa9c179266088a995bf830a400d702c4,
appIDapp.drmobile.com/version2.2.5/code152. Windows runner2.2.5+152/original installer
identity; Windows has no Authenticode signature, matching baseline. Next step OWNER
manual test only; GitHub/public app release stays HOLD until user authorizes.

## Active correction - 2026-10-20 - Codex - Android152 STALE AOT detected; artifacts REJECTED pending clean rebuild

Do NOT deliver out/test152 APKs until this correction is superseded by VERIFIED
fresh Android binaries. The prior222checks passed signatures/versions/native code
but missed a stale Dart AOT snapshot:152 libapp.so was byte-identical to151 and
lacked gift-redemption-result, although current Windows app.so correctly contains
it. Additional literal feature inspection caught this BEFORE final delivery.
All151 Android features ARE present (tailored-open-editor/payment-as-gift), so151
itself was not rejected. Android Flutter/Gradle cached AOT did not track source
changes correctly in this Windows workspace. Preserve old cache and rejected152
APKs; force clean Flutter AOT and Gradle --rerun-tasks --no-build-cache, then require
new feature literals in BOTH Android ABI app.so plus all prior222checks. Source802
snapshot unchanged. Laravel metadata patch IS LIVE and healthy; no server rollback
needed. Windows152 binaries remain valid. GitHub/app-publication HOLD remains.

## Active handoff - 2026-10-20 - Codex - gift-card result COMPLETE; Laravel metadata LIVE; 2.2.5+152 local files VERIFIED; app/GitHub HOLD

User requested Persian gift-card label, readable registration confirmation, exact
plan name and real active/reserved state. ALL prior151 work preserved; local version
still2.2.5, build152 allows Android upgrade. NO commit/push/Actions/PR/tag/app release
or updater changes. AppHEAD9e8ed9c and panelHEADd4a9999 remain unchanged; new patch
is UNCOMMITTED. RootHEADef32475/openwrt preserved. Original151 files remain in out/;
ACTUAL new152 files are in app/out/test152/. Do NOT confuse their same version names.

NEW app files: lib/features/profile/model/gift_redemption.dart (typed strict server
receipt parser), lib/features/profile/widget/account_actions.dart (gift result dialog,
plan/volume/duration/status; immediate confirmation before optional profile fetch;
session/dispose guards retained),4assets/translations/{fa,en,ru,zh-CN}.i18n.json
(new result text, Persian label and confirmation changed to card-e hediye), ignored
generated Slang files, pubspec.yaml=2.2.5+152; profile test file
 test/features/profile/account_actions_dispose_test.dart. No display of placeholder
purchased-gift type5/value0 as unlimited. Old/invalid/missing metadata confirms code
acceptance and asks user to inspect subscription/reserved plans, never to redeem again.
Legacy credit/days/GB/reset/direct-plan cards retain their actual result descriptions.
Persistent result includes activated/reserved/processing/unknown, no status guessing.

NEW backend files: app/Services/GiftOrderService.php (optional authoritative receipt
summary, after committed redemption; failures returnnull),
app/Http/Controllers/V1/User/UserController.php (additive redemption object for purchased
and legacy plan cards; data/type/value/trade_no retained; method_exists guards mixed
old/new worker classes). Tests modified PurchasedGiftOrderTest.php,
CustomPlanGiftOrderTest.php. No schema, fulfilment, billing, coupon or pricing changes.

Validation: targeted app124PASS, full1316PASS/2SKIP/0FAIL (test152-full.log/.exit0).
Final Polish: profile14 +actual Persian demo screenshots2=16PASS; final active/reserved
screenshots .dart_tool/gift152-fa-{active,reserved}.png reviewed, no live purchases.
Final analyzer0errors/30baselinewarnings/1126infos EXIT1 due lint findings, not clean.
Laravel on official SHA256-verified portable PHP8.1.34: gifts45tests/470assertionsPASS;
exact mandatoryCI set127tests/1051assertionsPASS INCLUDING final method_exists guard.
No GitHub CI run represented. Tests pinned SQLite:memory, no productionDB access.
Additional broad112tests had1environmentERROR in AccessAndPaymentFixesTest::
testACardPaymentCannotBeClaimedForACancelledOrder: absent localAPP_KEY, then (after
supplying process-only test key) absent PHPRedis extension. NOT an all-backend pass;
failed logs retained. Initial legacy fixture lacked mandatory started_at/ended_at,
fixed fixture and rerun45PASS. First translation patch mismatched RU/ZH source text,
failed atomically; corrected UTF8 patch/regeneration passed. PHP syntax2filesPASS.

LIVE main-server PATCH (earlier user explicitly authorized Laravel deployment;
latest hold concerns GitHub/public app release). Exact baseline live2file hashes
matched HEAD before writing. Only additive response presentation installed on
the production panel. Root-owned0644 preserved.
Private payload/script/backups+metadata/journal under
<a private directory on the panel host>; source backups
private0700/0600. No .env/composer/config/routes/Umi/tariff/DB changes or test orders.
LIVE fileSHA256:
GiftOrderService.php 291b9d55e4165c575a371ac82a21a60513973d4700df10af3a0f3eb91d1bf5d1
UserController.php 80efc01214ebc295287e3406223350bbc8f685d9d0a9fc35eea35fdf5df78249
This is an UNCOMMITTED2file deployed patch atop e9c7456, NOT a new deployed commit.

RUNTIME: public main Nginx uses PHP8.1FPM; source timestamp validation preserved.
WebMan master3228410 also reloaded to ensure alternate API runtime fresh. Verified
installed Workerman5.2.2 SIGUSR2 contract before signaling. Pure graceful reload
stalled because AdapterMan retained closed-connection counters (20-43 per idleworker)
while actual/proc TCP HTTP sockets were gone. For EACH old HTTP child, verified
already-unlistening +zero actual HTTP sockets +1sCPU idle before SIGINT to end only
that drained child; master replaced it before draining next. No SIGKILL, no active
HTTP connection terminated, no Horizon/config-agent restart; do NOT claim every
child exit used only SIGUSR2. Old3228635-38 fully gone; newHTTP3393990,3394074,
3394089,3394117. Master3228410/Horizon3228409/config-agent1624741 retained andRUNNING.
Final HTTPS/SNI guest200; anonymous redeem403; exact installedhashes/ownersPASS.
Logs gift152-{deployment,finish-drain,health-final} and journals retained. Read-only
preflights first missed supervisorctlPATH and Worker.php moved tosrc; corrected.
Server private deployment script asserts old hashes, exact2paths, PHPsyntax, owners,
and Worker SIGUSR2 semantics before atomic replacements. Controller method_exists
protects in-flight mixed classes. No new public endpoint or financial mutation.

BUILD: local Windows86.6s, Android83.0s, Inno46.406s allEXIT0. Original Android signer
on ALL3APKs verified a3e2fd30008124bc2358c084fd8907b5fa9c179266088a995bf830a400d702c4,
appIDapp.drmobile.com, version2.2.5/code152. Windows runnerFile/Product2.2.5+152,
installer2.2.5/originalAppId; Windows historically NOT Authenticode signed. Reused
EXACT verified151 native inputs and pinned source, no new native compilation claim.
Process-only ignored local Flutter Maven cache reused from151, no global config edits.
All ACTUAL5files passed222/222 LOCAL binary/source/native/signature/runtime/import/
staging checks,0FAIL: audit/test152-verification.json/.log/.exit0. Source snapshot
802files includes NEWuntrackedmodel +ignored Slang outputs, unchanged after builds.
Original strict release/Actions inspectors UNCHANGED. New verify_local152.py remains
explicitly local/unpublished and binds prior native151 serial build evidence.
SHA256SUMS regenerated in out/test152. No physical device, real redemption/payment
or Windows installer execution; owner manual test still required. GitHub/public
app release HOLD continues until user approves after testing.

## Active handoff - 2026-10-20 - Codex - gift-card wording and authoritative redemption result IN PROGRESS

User asks Persian label card-e hediye and clear plan name + active/reserved outcome
on redemption. Preserve ALL uncommitted151 work and verified151 artifacts. GitHub,
app release and updater HOLD persists. Build refresh will stay2.2.5, increment152
so installed151 can update. No new commit/push/publication authorized by this turn.
Investigated actual Laravel controller: purchased gifts return type5/value0/trade_no,
which app wrongly labels unlimited; neither detail nor reserved endpoint reliably
exposes exact redemption state. Need additive redemption metadata from Laravel,
without changing fulfilment/transaction/coupon economics. App must accept older
responses and never infer active/unlimited for an unknown purchased gift result.
Planned files: app account_actions.dart, new gift_redemption model,4translations,
focused profile tests/pubspec; backend GiftOrderService.php/UserController.php and
purchased/custom gift response tests. Persistent readable result dialog; session/
dispose guards retained. Backend/app changes and builds NOT YET validated at entry.
Previous main-server deployment authorization exists in user history; assess final
safe metadata-only deployment after preparing actual tested source. No server
connection or mutation yet in this task. No physical or real purchase tests.

## Active handoff - 2026-10-20 - Codex - main backend DEPLOYED; 2.2.4+150 test files VERIFIED; public app HOLD

Production feature source e9c745603cf5ee3f26a4833c1b1e924a87154e1d is LIVE on main
the production panel, completed07:00:17UTC Oct20.
Five additive columns + exact unique indexes custom_key/gift_coupon_id verified.
No settings/reference approvals, tariff changes, real purchase or payment tests
performed. Custom pricing remains OFF/no row/no references until administrator
explicitly chooses finite-total/no-reset plan+period references and enables it.
Protected env/composer/custom app rules preserved. Both live customized Umi
bundles gained only665fencedbytes; installed4884205bytes SHA951c7179d096082c206309f1311607ca643364328f41c69d1cd2a5a144dd52b9,
UID/GID1000:1000/mode0644; stripping additions reproduces old26135ef... bytes.

Live HTTPS/SNI checks PASS: guestJSON200, adminHTML200 with bothaddon includes,
all4assets200 and exactfilehashes; anonymousadmin_custom/user_custom/orders403.
BothSupervisor groups RUNNING (initialnewPIDs3228409/3228410); unrelatedconfig-
agent untouched. Horizon stop signal corrected TERM, WebMan QUIT; bothwait600,
backedupconfig metadata/ownership preserved and reread/update loaded after new
source installation. Source/DB activation happened only after ALLoldapp processes
were zero. Newruntime acknowledged maintenance503, then UP200 before exposure.

New private full DBbackup at <a private directory on the panel host>:
7972743gzipbytes/176693724rawbytes, SHA63e0ac5a6faebc826ea45d333e8d3990d76a104567ffd763b63bf2485a7abe0c;
consistentInnoDB snapshot and gzipintegrityPASS; config/customization backups
private0700/0600. Rollout journal and logs there; local ignored audit/production-
resume-20261020b.log/exit0 +HTTP log. Prior attempt20261020 timedout duringruntime
stop BEFOREDDL/source, automatically restored originalUP200; failedlog preserved.
Successful nextattempt drainedfinancialwork at06:59:54, stoppedallapp processes
07:00:00, schema07:00:01/source07:00:05/UP07:00:17. No bounded HTTPforce-cleanup
branch was used in successful journal. Older attempts may have hit Supervisor's
old10s forced-stop; do not claim no forced termination across entire history.
No database restore or old-code rollback after traffic exposure is permitted.

App built source c2dc4f2b5bacb2d382d2699e08a3c0b65adddd9f, version2.2.4+150.
ExactCI39290407606 attempt1 ALLtest/Android/WindowsSUCCESS; releaseSKIPPED.
ACTUALall5files passed232/232strictchecks,0fail on2026-10-20T06:48:30UTC,
audit/test150-verification.json/.log/.exit0 +audit/test150/. Android original
signer/appID/150/nativepins, Windows150/runtime/imports/375installerpaths and
exactunchangednativecacheprovenance PASS. Strictnormalverify_release.py SHA
542f06952d18beada18913260f931ab93b67c757a66dc572f45b90e7b62889ae unchanged.
Historical147/148/149files preserved. docs/testing/2.2.4-150-artifacts.md newly
written;150ownerchecklist alreadycommitted withbuilt source. This final follow-up
commits DOCUMENTATION ONLY, with no implementation code change or rebuild.

Validation: app local1294PASS/3skip/0fail; exactLinux1287PASS/10platformskip;
analyzer0errors/30identical149warnings/1122infos. BackendexactCI39289450940:
124tests/1017assertionsbothPHP8.1+8.2 PASS,21ChromePASS+2customlivebundlecopy
checksPASS; full173/1304/5baselineGoogleAutherrors NOTwholepass. Independent
financial/API review clear; earlier failedscrolltestfixed+fullrerunretained.
No physicalAndroid/VPN, installerexecution, livegateway or trueMySQLrace test.

Admin: real Tailored sidebar directlybelowsubscriptions in BOTHUmi bundles.
App: first goldcustomcard insideBaseplans(no separatecustomtab), GB/day sliders,
groupedToman fromLaravelmodel/rate; explicit personal/gift. Normal+custom paid
codes retained/copyable inOrders; recipientProfile>Giftcard. Quotedintentbound,
noVIP/couponforgift, immutablecommercialdelivery. Commas remain THOUSANDS.
Main deployment authorized; public APP release/tag/assets/updater stillHOLD.
Do not publish or autoapprove references. Root inheritedef32475/openwrt preserved.

Final documentation scope in this commit: AI_HANDOFF.md plus app150 artifact
inventory/historical149 report pointer, or backend deployment guide respectively.
Implementation comes from the prior coordinated work and recorded commit authors;
this resumed turn verified actual artifacts, completed production rollout and
wrote final records. Public HOLD read-only snapshot confirms BOTH PRsOPEN/DRAFT,
oldv2.2.3tagfc861 unchanged/no2.2.4tag, botholdreleasesDRAFT/unpublished, public
updatermain845895c/version2.2.1 unchanged. Final snapshot is ignored
../audit/final150-publication-hold.json. No app release/merge/publicupload.

## Previous handoff - 2026-10-20 - Codex - resuming after usage interruption; owner restored Laravel, production rechecked

Owner requests completion and says Laravel was manually re-enabled after the
five-hour usage window expired. Do not blindly resume yesterday's scripts.
Fresh read-only server check: main HEADfb1c64dfff6bdf73fc85433e814ac82b7c607e11,
ONLY two customized Umi files dirty, original26135ef... hashes unchanged.
V2b/Horizon PID2883370 and WebMan PID2898796 RUNNING; Supervisor configs still
original QUIT/defaultwait. All five gift/custom columns and two indexes STILL
ABSENT. No custom pricing row or approved reference. Feature source NOT deployed.

Prior failed attempt2 (reconstructed from saved logs/current chat, not a pass):
maintenance entered, queues/background drained, old Horizon gracefully signaled.
WebMan graceful wait timed out180s on retained PHP connection counter despite
zero socket descriptors. Targeted idle-child TERM + supervisorstop wait7s also
timed out; Supervisor's old10s stop may have forcibly ended its master. Oldpinned
PIDs disappeared, four maintenance-era orphan workers were observed. No schema/
source/supervisorconfig mutation completed. Owner later restored Laravel. Failed
logs preserved; do not claim clean graceful shutdown or noforcedkill happened.
New rollout must recapture current PIDs and backups, drain actual financial work,
stop old runtime conclusively and retain new fulfilment handlers after exposure.

Implementation already COMMITTED/PUSHED: backend e9c745603cf5ee3f26a4833c1b1e924a87154e1d,
app c2dc4f2b5bacb2d382d2699e08a3c0b65adddd9f (2.2.4+150). Backend exactCI39289450940:
124tests/1017assertions bothPHP PASS,21ChromePASS; full173/1304/5baselineGoogleAuth
errors NOTwholepass. Local app1294PASS/3skip, analyzer0errors/30samewarnings/1122infos.
New signed appCI39290407606 now confirmed COMPLETE/SUCCESS; test/windows/android
SUCCESS, releaseSKIPPED. ActualLinux1287PASS/10skip, same30warnings. Strict actual
five-file150 verification started now; NOT yet a binary pass. Older147/148/149
files preserved. No new source change/rebuild needed unless a concrete issue.

Main backend deployment remains explicitly authorized. Public APP release/tag/
assets/updater HOLD persists. New admin tab below subscriptions; first goldcustom
card inside Base plans, two GB/day sliders/Toman, self or gift checkout. Defaults
OFF/no references until admin explicitly approves finite-total/no-reset plan+period.
Only A inferred; fixed formula and comma thousands contract unchanged. Current
local changes are durable handoff notes; inherited rootopenwrt/branch preserved.
No new sub-agent work: root owns remaining validation/deployment/documentation.

## Previous handoff - 2026-10-19 - Codex - owner steers new admin sidebar + first gold app card + custom gifts; build150 IN PROGRESS

Latest owner scope supersedes the old inside-/plan/separate-app-tab design.
Implement a real Tailored sidebar tab immediately BELOW subscription management
in BOTH umi.js/umi-fa.js; preserve existing tariff screen and production bundle
customizations with a maintained additive/fenced/idempotent patcher. App custom
card belongs FIRST in base plans, gold, two GB/day sliders, Toman from server
USD model/rate/rounding; explicit self/others intent for normal AND custom gifts.
Normal gift toggle was hidden while production capability false (old schema);
new UI must clearly explain unsupported gift checkout. No silent self purchase.

Implementation is UNCOMMITTED/UNVALIDATED. App new target2.2.4+150; root bumped
pubspec.yaml and owns shared handoffs/CI integration/commits/deployment. Backend
agent owns custom gift API/safe paid snapshot redemption + financial tests;
app agent owns purchase/model/payment/locales/tests and EXCLUSIVE Flutter slot;
admin UI agent owns both bundles/patcher/addon/browser tests. No public release.
Old149 test artifacts/105 PHP +15 browser results are HISTORICAL, not tests of
new source. Need new financial/browser/full app tests, independent review, exact
source CI + signed150 artifacts. New custom gift code must fit VARCHAR64.

Main backend deployment remains explicitly AUTHORIZED after this new source is
ready. NO functional deployment/DDL/restart/payment/settings/approval yet.
Actual prod fb1c64d at the production panel; only dirty two umi bundles4883540bytes each,
SHA26135ef246076243d19e8fd03a44f5daa393fbe935612269d23ecef6a91019be.
Private olda377 source/config backup preparation was interrupted locally;
completion UNKNOWN pending metadata verification, no full DB backup yet.
Olda377 bundle is obsolete as deployment target; do not ship it as final scope.
Default custom pricing OFF/no references remains; admin approves finite-total,
no-reset, PLAN+PERIOD explicitly. Fixed shape/inferonlyA; commas thousands.
Public APP release/tag/assets/updater HOLD persists, no permission re-ask.

Validation update within active150 scope: backend124tests/1017assertions PASS,
21actualChrome checks PASS +2realcustomproductionbundle firstclick checks PASS;
app focused55PASS/0fail + scopedanalyzer0errors/0warnings/32infos. Independent
financial review and fullapp validation still PENDING. UI/sharedsource UNCOMMITTED.
Maintainedpatcher addsONLY665bytes peractualproductionbundle; strippingourfences
returns originalbytes, originalhash26135ef..., patchedhash951c7179d096082c206309f1311607ca643364328f41c69d1cd2a5a144dd52b9.
Olda377 private source/config backups now verifiedgzipOK, nofunctionalchanges.
NEWprivatebackup <a private directory on the panel host> source/configOK;
fullconsistentInnoDB DBbackup exit0,5352149gzipbytes/37577876rawbytes,
SHA5da6c05c9070d525897f384ba880261367dcfab58472a376fb12644024fc9c11.
DBMySQL5.7.44,53tablesALLInnoDB; backupgzipverification stillpending.
Rootignoredtestartifactinspector preservedverified149copy, addedONLYexplicit
2.2.4+150pair withstrictnormalreleaseinspectorunchanged;37offlinegate testsPASS.
No150buildoractualartifactchecks yet. NoDDL/code/runtime/settingschangeonprod.

Final new backend source READY FOR SCOPED COMMIT: independentfinancial/API/UI
review CLEAR (../audit/custom-gift-independent-review.md; finishingreport),
124tests/1017assertionsPASS,7PHPsyntaxPASS,21actualChromePASS+2customlivebundle
copychecksPASS, JSsyntax/patcheridempotence/diffchecksPASS. Normalcodesunchanged;
custom256bit64hex<=VARCHAR64, intentboundtoken/dedicatedsaveCustomGift, rawgift
price/noVIP/coupons, immutablewhitelistedrecipientcommercialsnapshot, paidreceipt,
retry/withdrawal/cancel/reserve/no-cash regressions. No newDDLbeyondold5columns.
Exactnewfiles: app/Http/Controllers/V1/User/CustomPlanController.php;
app/Http/Routes/V1/UserRoute.php; app/Services/{CustomPlanService,GiftOrderService,
CouponService}.php; tests/Feature/{CustomPlanGiftOrderTest,CustomPlanOrderTest}.php;
public/assets/admin/{umi.js,umi-fa.js,tailored-pricing.js,tailored-pricing.css};
resources/views/admin.blade.php; scripts/patch_admin_tailored_pricing.py;
tests/AdminTailoredPricingBrowserTest.cjs; .github/workflows/ci.yml;
docs/{tailored-pricing-admin.fa.md,tailored-gifts.md};AI_HANDOFF.md.
RootownsnewcustomgiftmandatoryCIfilter/UIagentownssyntaxguardstep. NewexactCI
stillPENDING; nofullsuitePASSclaim. Mainserverfunctionalstate stilloriginal.

Source progress: backend18filesCOMMITTED/PUSHED e9c745603cf5ee3f26a4833c1b1e924a87154e1d;
exactautomaticCI39289450940 running. IndependentreviewCLEAR; all124/1017financial,
21Chrome+2custombundlechecks verified. Private fullDBgzipintegrity PASS,0600file/
0700directory. Source-v150.bundle SHA f787e0c86ad5c3ae4d9398c2d741da1a99f6ca7d36e0df60ecb4ff35f0db94e6
116460bytes uploadedprivate; NOTapplied/imported/sourceactivated. Supervisor
rolloutreview foundoldHorizonQUITunsupported anddefault10secforcekillrisks;
preparinggracefuldrain/configTERM+600guard, no liveconfigedit/restartyet.
AppfirstFULLsuite1293PASS/3skip/1FAIL: newpurchaseListView physicsviolatedexisting
sharedscrollcontract. RootremovedONLYlocalAlwaysScrollableScrollPhysics override;
initialfailedlogpreserved. FinalfullsuiteRE-RUNNING onfixedsource+strengthened
lostgift-save/withdrawaltest. No appcommit/build150/productionactivationyet.

AppsourceCOMMITTED/PUSHED c2dc4f2b5bacb2d382d2699e08a3c0b65adddd9f;
exactworkflow39290407606 attempt1 started17:00:30Z withandroid/windowsTRUE,
releaseFALSE/emptytag. Full1294/3skip/0fail+analyzer0/30/1122 recorded; exactsame
30warningmultiset149. Noactual150artifactverification yet; PR15 staysDRAFT.

Productionattempt1 FAILED atmaintenanceHTTPguard: direct6600guest503 butTLSorigin
500whilemaintenance; expected503guardaborted BEFOREpause/signals/configedit/DDL/
sourcechange. RootguardedoriginalHEADfb/noDDL/noPreparedmarker, artisanUP,
TLS200restoredimmediately. Originalservicesstillrunning. Privatefirstsupervisor
configsbackedup, code/config/DBarchivesunchanged, stagedsource/overlayproofPASS.
Failedlogproduction-v150-rollout.log/exit1 preserved; scriptsbeingadjustedto
verifyactualinternalmaintenance503 andallowexactexistingprivatebackupsonretry.
NOfunctionalfeaturedeploymentyet. Do notclaimfailedguard asproductbugwithout
originrouting/errorhandlingevidence. No automaticdatabase/source rollbackused.

## Previous handoff - 2026-10-19 - Codex - admin editor committed; exact CI105/796 +15browser verified, NOT deployed

FINAL status-onlyfollowup, UNCOMMITTEDdocumentation: latestdocHEADa37721bb7a69e7849e4e133c75f1f39339cd8820
is COMMITTED/PUSHED, ONLYAI_HANDOFF.md afterimplementation687f771. Its actual
automaticCI39251532038 all4SUCCESS: bothPHP105/796strictPASS/full154/1083/
5samebaselineGoogleAutherrors; actualChrome15PASS0skip0fail+Node22+syntax.
All4checkoutmergeb783ccba treesd4137ccd equal latestHEAD; APIparentsverified.
Evidence ../audit/panel-admin-tailored-ci/latest-doc-ci/{SUMMARY.md,audit-result.json,4rawlogs}.
No code changes aftervalidated687, no additional manual workflowtrigger or
tests by root. No required source/UI/artifact work remains for this scope;
ownerphysicaltests and laterauthorizedbackend/schema rollout remain unrun.

Implementation COMMITTED/PUSHED687f771aa6d26cef3fa544b8a74cb341cb63f483
atopb73a69a in existing OPEN/DRAFT PR15. ExactCI39250910665 all4jobsSUCCESS;
bothPHP8.1/8.2 strict105tests/796assertionsPASS, PHP8.2 actualChromium15PASS/
0FAIL/0SKIP+Node22+JSsyntaxPASS. InformationalFULL154tests/1083assertions/
5samebaselineGoogleAuth missingSQLitev2_plan errors on each; NOTwholePASS.
All4syntheticcheckoutmergeb65a2f88 trees5fc758c5 equal actual687f771 source
tree, APIparentsverified. ../audit/panel-admin-tailored-ci/{SUMMARY.md,
audit-result.json,4rawlogs} retains actual evidence. This follow-up changes
ONLYAI_HANDOFF.md aftervalidatedimplementation, preparingdocumentationcommit.
Implemented INSIDE existing Laravel "مدیریت اشتراک‌ها" route, without editing
prebuilt umi bundles. Both FA/EN supported, existing tariff editor/table kept.
Owner's explicit PLAN+PERIOD approvals, finite-total/no-reset ONLY, defaultoff/
none, no automaticfallback, compatibleaccess, fixedshape/medianA all enforced.
Editable classifications/references/enabled flag; readonly model/constants;
draftpreview/curves/residuals and explicit optimistic save. Actual price edits
remain in existing tariff editor. BotSetting boundedJSON configuration, no new
settings migration; original custom/gift schema still needs future rollout.

Exact files: .github/workflows/ci.yml; AI_HANDOFF.md;
app/Http/Routes/V1/AdminRoute.php; app/Services/CustomPlanService.php;
app/Services/CustomPlanSettingsService.php;
app/Http/Controllers/V1/Admin/CustomPlanController.php;
resources/views/admin.blade.php;
public/assets/admin/tailored-pricing.{js,css};
tests/Feature/{CustomPlanOrderTest.php,CustomPlanAdminTest.php};
tests/AdminTailoredPricingBrowserTest.cjs; tests/fixtures/tailored-admin.cjs;
docs/tailored-pricing-admin.fa.md. CI adds strictCustomPlanAdminTest and Node22
actualChrome15browser checks onPHP8.2; actualremote results now verified above.

Final local strict mandatory105tests/796assertionsPASS (old87/634 +new18/162),
actual ../audit/custom-admin-financial-second.log. SixPHPsyntaxPASS, all3JS/CJS
syntaxPASS, gitdiffcheckPASS. ActualChrome15/15PASS,0skip/0fail
../audit/admin-tailored-browser-final.log. Parent viewed actualclean FA/EN
screenshots ../audit/admin-tailored-preview/, demo data ONLY, readable axes.
Independent boundedbackend+UI review CLEAR, ../audit/tailored-admin-review.md.
No Flutter source change; existing app44568deb2.2.4+149 API contract retained.

Four real review findings fixed with controls: unrelated classified deleted
plan blocking pricing; capability response misreported; zero-rounded Toman
curve NaN; deleted selected ref unremovable in tab. InitialPHPtests had16wrong
route-prefix404s, fixed fixture; first105suite45errors/1failure because helper
dropsnonIDSQLprimarykeys. Bothcustomfixtures now restore actualsettingskey
uniqueindex; productiongate NOTweakened. Failedlogs preserved. No new fullPHP
localpass claimed; actualnewCIfull154/1083/5baselineerrors remains NOTPASS.
Actualschema52fresh/53update, installer50/admin200/API403/aaPanelPASS; SQL/
lock/installer blobs unchanged. Bothdependency scans retain25sameadvisories,
no remediation. UpgradedUNIQUEindex not separatelyasserted; true simultaneous
MySQLsave race, livegateway/device and browserwithliveLaravel UNRUN. Browser
suite uses fixtureAPI; actual LaravelAPI/middleware/DB tested separately.

Existing app149 all5files strictlyverified232/232PASS from39242819273 exact
44568deb, releaseSKIPPED. This does not deploy backend. Sourcecommit/push and
exactCI audit completed; documentationfollowup only remains. No merge,
productionDDL/payments/deployment, releaseassets/publish/updater; HOLD persists.

## Previous handoff - 2026-10-19 - Codex - implementing admin editor/curves inside subscription tab, UNVALIDATED, HOLD

Owner explicitly requires admin changes EDITABLE INSIDE "مدیریت اشتراک‌ها"
with patterns/model/charts/curves visible. Implementing agreed PLAN+PERIOD
approval, ONLY structured finite-total/no-reset2 sources. Fixedformula/medianA
and moneythousands conventions retained. No source commit/push/deployment yet;
new financial/UI tests and independent review REQUIRED, priorCI notnewscope.
Root changed exactfile .github/workflows/ci.yml to include CustomPlanAdminTest
in strict mandatory financial suite; shared handoff updates root-owned.
Backend agent owns settingsservice/controller/adminroutes/CustomPlanService
and meaningfultests (CustomPlanAdminTest +updatedexplicitapprovalfixtures in
CustomPlanOrderTest). UIagent owns new maintained public/assets/admin/tailored-
pricing.js/CSS, resources/views/admin.blade.php integration and browsertests.
Exact newfiles/results will be recorded when produced. Reviewer read-only.

Agreed protectedadmin API /plan/custom/{fetch,preview,save}; boundedBotSetting
JSON enabled/classifications[{plan_id,quota_type}]/references[{plan_id,period}],
settings_revision+source_revision for CAS/source drift, defaultnone/disabled.
Unknown/unlimited/FUP/resetting/invalid/incompatibleaccess refs rejected with
reasons. Draft preview readonly/nohiddenplans/noorders/nodebits. Ordinary
prices continue in existing tariffeditor; no duplicateprice store. Newsave
quote withdrawal validation must follow existingtrade idempotence lookup.
UI addon lives inside existingplanroute, bothFA/EN, keeps originaltable,
showsdraftvsaved state/derivedA/fixedformula/sourcepoints/model residuals and
interactivevolume/timeUSD/Toman curves, explicitpreview/save. No bundlehack or
externalCDNdependency required. Root publication HOLD: no merge, production
DDL/payment/deploy, publicassets/release/updater. App2.2.4+149contract unchanged.

## Previous handoff - 2026-10-19 - Codex - new admin-approved reference requirement; scenario discussion first, NOT IMPLEMENTED

Owner asks to review price derivation BEFORE continuing and requires admin to
approve reference tariffs, excluding unlimited. READ-ONLY audit performed;
NO source changes or new tests for this requirement. Source0a40a87/docsHEAD
b73a69a still automatically selects candidates and is NOT final for new scope.
This handoff entry alone is UNCOMMITTED. Previous CI validates previouscode.

Actual CustomPlanService.php:77-104 filters show1/custom_keyNULL/capacityNULL/
GB1..1024, first sort/id effective access/reset cohort; every valid positive
30/90/180/365day price contributes. :106-109 takes median USD/fixedshape to
infer A. There is no admin allowlist, structured unlimited/FUP type, or live
tariff inspection. Numeric filtering alone cannot exclude an unlimited/FUP
product carrying finite in-range quota. Database install.sql:350-386 lacks
semantic quota type. Telegram Search.php:129-138 labels0unlimited while
UserService.php:148,156 requires positive remaining quota; do not infer one
universal zero convention. Source reset0/1/3/4 can participate today whereas
custom delivery is total/no-reset2; matching cohort does not solve that semantic
comparison. Do not silently multiply monthly quota by nominal period.

Admin extension points: Admin/PlanController fetch/save/update and requests
Admin/{PlanSave,PlanUpdate}; AdminRoute admin/log middleware. Form source is
prebuilt public/assets/admin/{umi.js,umi-fa.js}, around82622planfields,
82889reset labels,83070list. No corresponding React build source found.
ConfigController/ConfigSave and BotSetting offer central settings storage but
currently no tailored settings. Need maintained UI covering both languagepaths.
Owner ANSWERED: PLAN+PERIOD individual approval; ONLY finite-total NO-RESET
sources. No resetting-source conversion. Do not ask again. OnlyAinferred;
fixedshape/thousands conventions retained. New control NOTIMPLEMENTED. Proposed default
none selected, compatible access, no automaticfallback; admin preview included
points/A/curve before enabling. No productionDDL/payment/deploy/merge/release.

## Previous handoff - 2026-10-19 - Codex - tailored/gift backend exact CI audited; not deployed, HOLD

Source COMMITTED/PUSHED0a40a87a85a67ba42b64033ac4c555593064687e atop0fbfa28
in existing OPEN/DRAFT PR15; priorgift4f572b0 retained. Actual CI39242808396
all4jobsSUCCESS. BothPHP8.1/8.2 mandatory87/634PASS. Informational FULLsuite
136tests/921assertions/5ERRORS on each; all5GoogleAuth missingSQLitev2_plan
names/errors match saved baseline. No wholePHPpass. All4checkoutsyntheticmerge
ac522ffd tree149ef006 exactly equals0a40a87 source tree; APIparentbinding proven.
Evidence ../audit/panel-tailored-ci/{SUMMARY.md,audit-result.json,4rawlogs}.
This follow-up is documentation only after validated implementation. Final mandatory
87tests/634assertionsPASS:33custom/316 +54existing/318. Actual final log
../audit/custom-plan-financial-final-delivery.log. All10changed/newPHPfiles
syntax PASS, gitdiffcheckPASS. Independent financial reviewer cleared final
source. Earlier UNSAFE/pending notes are preserved history, superseded now.
Full localPHPsuite NOTPASS: earlier128tests/827assertions/10errors,5known
GoogleAuth missingSQLitev2_plan and5localAPP_KEY/authfixtures; no whole-suite
rerun after final6controls, no broadPHPpass claimed.

Exact files: .github/workflows/ci.yml; AI_HANDOFF.md;
app/Console/Commands/{ActivateReservedPlans.php,CheckRenewal.php};
app/Http/Controllers/V1/User/{OrderController.php,UserController.php,CustomPlanController.php};
app/Http/Routes/V1/UserRoute.php; app/Models/Order.php;
app/Services/{OrderService.php,CustomPlanService.php};
database/{install.sql,update.sql}; tests/Feature/CustomPlanOrderTest.php.

Server reads eligible same-access-cohort canonical USD tariffs, infers median
normalizedA, preserves fixed shape, existing Toman flooring/thousands, creates
authenticated15minquotes and dedicated idempotent saves. TotalGB/exactdays,
reusedhiddenplan, snapshot delivery/reservation, capability bothcolumns+unique
index, no customgift. Actual3 financial prefails corrected and controlled:
currentcustom old ordinary surplus; custom->ordinary->ordinary oldhistory
revival; legitimate paid ordinary job delivered AFTER custom activation.
Boundary uses actual delivery time plus consumed same-secondIDs/frontier and
pending paid IDs; immutable commercial fields preserved. Reserved pending
orders remain globally excluded from credit. Cancelled late-paid refund and
existing gift/wallet paths remain covered. Full MySQL concurrency, real gateway
and live production schema unrun. App report records contract and evidence.

ActualfreshSQL52tables/update53/reapply53/upstreamcolumns checksPASS. Fresh
strictimport includes custom_keyUNIQUE DDL; upgrade does not explicitlyquery
thatindex and uses mysql--force. MandatorySQLite tests cover partialcolumns/
missinguniqueindexfailclosed, not liveMySQLconcurrency. Actualinstaller50tables/
admin200/protectedAPI403/aaPanelPASS; no individualnewfieldassertions. Both
dependency scans25advisories exactlypriorgiftset; unchangedcomposer.lock vs
baseline23scan, no remediation claimed. SourceandCIauditscomplete, no merge or
deployment. TWO additivecustomschema columns + prior3giftcolumns await future
authorized rollout. No productionDDL/payment/publish/updater; user HOLD persists.

## Previous handoff - 2026-10-19 - Codex - tailored-package backend IN PROGRESS for app2.2.4, HOLD

Latest user adds data-driven tailored tariff and changes app target2.2.4+149.
User confirms onlybasisAinferred; offset150/reference185GB/30days/alpha1.13/
beta.20 fixed. Source priorgift implementation4f572b0/docs0fbfa28 preserved in
draftPR15. Backend agent owns new service/controller/API/schema/order/reserved/
renewal/receipt/tests/CIchanges after reading durablehandoff/status/log. Parent
owns shared handoff. No new feature or validation PASS claimed yet.

Agreed dedicated GET/plan/custom, POST/plan/custom/quote, POST/order/saveCustom.
Read current canonical USD tariffs by same effective access/reset cohort,
infer mediannormalizedbase, quote price/currency server-side. New totalGB is
for exact tdays without monthlyreset. Hiddenreusedcustom accessplan +order
snapshot support exact paidfulfilment/reservation, immutable consent price,
user-bound15minquote/idempotenttrade and existing wallet/payment/cancel flows.
No publictariffrowperrequest. Generalpromocoupons obey actualcustomplanperiod
constraints; purchasedordinarygiftcards cannot become arbitrarycustomGB.
No customgift purchase thisscope; normalgiftfeature retained. Preserve existing
cancelled-order paymentreconciliation, exclude customPLAN-surpluscash minting.

No livepayment/productionDDL/deployment/merge/release/publicupload/updater.
Owner publication HOLD persists. PriorCI54/318mandatoryPASS plus5baselinefull
suiteerrors remain historical only for priorgift source; newcustomfinancial
tests/source/SQL/CIchecks are required before committing ascomplete.

UNSAFE NEW FINANCIAL PATH UNDER REPAIR (allnewsourceUNCOMMITTED): independent
review reproduced two phantom credit cases from exhausted ordinary history
while currentcustom and after custom->ordinary->ordinary. Author added real
prefail tests (expected1000actual0; expected200000actual150327) and is correcting
currentcustom surplus suppression plus an actual-delivery boundary, retaining
legitimate later ordinary/queued/late-paid rights and exact same-second order
chronology. Do not commit/deploy ascomplete while those regressions fail.
Earlier79mandatorytests/555assertions passed before these extra controls.
Full local suite128tests/827assertions/10errors consists of5knownGoogleAuth
and5knownlocalAPP_KEY/auth environment failures, not a fullsuitePASS.

Exactnewbackendfiles: .github/workflows/ci.yml;
app/Console/Commands/{ActivateReservedPlans.php,CheckRenewal.php};
app/Http/Controllers/V1/User/{OrderController.php,UserController.php,CustomPlanController.php};
app/Http/Routes/V1/UserRoute.php; app/Models/Order.php;
app/Services/{OrderService.php,CustomPlanService.php};
database/{install.sql,update.sql}; tests/Feature/CustomPlanOrderTest.php.
No production action, merge, commit or push of this custom feature yet.

## Previous handoff - 2026-10-18 - Codex - current PR15 CI39138995692 verified, NOT deployed

Documentation follow-up0fbfa28f9bc41139d7d1e6ce47e2cb7bfd669499 is COMMITTED/
PUSHED and remains the OPEN/DRAFT PR15 head. Only AI_HANDOFF.md changed after
implementation4f572b0. LatestCI39138995692 all4jobs SUCCESS on currentPRhead;
both PHP8.1/8.2 logs again verify mandatory54tests/318assertions PASS and actual
full suite103tests/605assertions/5samebaselineGoogleAuth missing-v2_plan errors.
Evidence ../audit/panel-posttest-ci/latest-ci-39138995692.md. This new status
entry alone is UNCOMMITTED documentation, not new application source.

No merge, live database update, payment, deployment, public release/upload or
updater activation. Owner publication HOLD persists. App paired draftPR15 at
5d357d42 is running unpublished test148 CI39139130147; do not infer that build
has passed yet. Gift rollout and real concurrency/gateway testing remain pending.
Separate pricePR14 is preserved. Previous validation/risks remain below.

## Previous handoff - 2026-10-18 - Codex - mandatory financial CI PASS; full suite retains5baseline errors, HOLD

Review PR15 remains OPEN/DRAFT at pushed ea184ca (implementation4f572b0), not
merged/deployed. Independent CI39137931184 audit verified all4jobs succeed;
checked-out merge23cee56484a31b8ec14d64ede1a4c89ebb84cfbb tree exactly matches
PR head. Mandatory54financialtests/318assertions PASS on PHP8.1 and8.2,
including23gift cases. Informational full suite has103tests/605assertions and
5GoogleAuth SQLite missing-v2_plan errors on BOTH versions. Baseline38027975879
has80tests/390assertions and the identical5errors. Existing continue-on-error
does not make that full suite passing; no claim of fullPHP PASS.

MariaDB fresh schema52tables, update/reapply53; upstream schema comparison
passes, bothSQL files include all3gift columns and unique coupon link. Actual
installer50tables matches baseline50, but does not explicitly assert gift
columns; difference vs direct SQL52 remains unexplained/investigated only.
Route/model/runtime audits pass with existing exclusions. Dependency scan now
reports25advisories vsbaseline23 with UNCHANGED composer.lock (new scan IDs
CVE-2026-108082/CVE-2026-109413); no dependency changes/remediation claimed.
Evidence is in ../audit/panel-posttest-ci/ and its separate audit handoff.

Exact new local change is this UNCOMMITTED documentation entry only. No
production code after tested4f572b0, live database/DDL/payment/deployment,
merge, release, public upload or updater activation. User publication HOLD
continues; app test148 is being finalized in sibling checkout. Gift capability
requires later authorized rollout of backend plus3additive columns. Real
MySQL concurrency and live gateway behavior remain unrun. Separate pricePR14
is preserved unchanged.

## Previous handoff - 2026-10-18 - Codex - review PR15 pushed; NOT merged or deployed

Parent pushed implementation4f572b0656859ce2ac47b24a6f370bf1655d21c8 plus
documentationea184ca18eba85358d6e9bc04030f1330b557872 to
fix/posttest-gift-orders and created OPEN/DRAFT
https://github.com/PoriyaVali/Irboard/pull/15. Exact source/test/SQL/CI files
remain as validated below (54 strict tests / 318 assertions; 13 PHP syntax
checks). This status entry alone is a new UNCOMMITTED local documentation
change; no production source changed after that tested implementation.

CI is pending, not claimed passing. No merge, production migration/DDL,
deployment, gateway/card payment or app publication occurred. The owner's
publication hold persists. Separate grouped-price PR14 is unchanged. Parent
is completing app test148 and final connection validation; backend deployment
requires later authorized rollout of the additive schema and application code.

## Previous handoff - 2026-10-17 - Codex - reviewed backend locally committed; NOT pushed or deployed

Parent reviewed the final contract and financial diffs, then created scoped
implementation commit 4f572b0656859ce2ac47b24a6f370bf1655d21c8 on
fix/posttest-gift-orders. All 17 feature/test/SQL/CI/handoff files are committed;
this status entry is a later UNCOMMITTED documentation update. The exact tested
source is unchanged: 54 strict financial tests / 318 assertions pass, PHP syntax
passes for all 13 changed/new PHP files, and whitespace checks pass. Earlier
environment-dependent expanded test errors remain recorded below.

No branch push, PR, merge, live payment, production database update, deployment,
or release has occurred. User's publication hold remains active. Main and the
separate grouped-price PR14 are unchanged. The app uses dedicated saveGift and
requires explicit schema capability, so older servers cannot silently charge
the purchaser for an ordinary subscription. Parent is finishing the final app
background-start regression before preparing a new unpublished test build.

## Previous handoff - 2026-10-17 - Codex independent backend review - UNCOMMITTED; publication/deployment HOLD

Objective: review and finish the prior Codex agent's purchased-gift source, preserving
all source in this isolated fix/posttest-gift-orders checkout at fb1c64d. The prior
implementation below is inherited work, not newly authored by this review. No commit,
push, release, production database/migration, deployment, or live payment occurred.
Separate grouped-price branch/PR14 remains untouched.

This review changed app/Http/Controllers/V1/User/OrderController.php,
app/Http/Routes/V1/UserRoute.php, app/Http/Controllers/V1/Guest/PaymentController.php,
tests/Feature/PurchasedGiftOrderTest.php, app/Services/GiftOrderService.php,
app/Models/Order.php, database/{install,update}.sql, .github/workflows/ci.yml,
and this AI_HANDOFF.md.
POST /api/v1/user/order/saveGift forces is_gift=true server-side and delegates to
validated gift creation. App clients must use this unique route and never fall back
to ordinary /order/save: older mixed-rollout panels may silently ignore is_gift on
ordinary creation. The dedicated route remains schema-gated (503; no charge/order).
App payment callback links append is_gift=1. Corrected an independently reproduced
existing callback defect: HTML-escaped ampersands were reused inside JavaScript,
so automatic redirects lost trade_no and gift identity. HTML attributes stay escaped;
JavaScript now embeds a JSON-encoded URI with script-safe hexadecimal escapes.

Validation during review: initial strict focused PurchasedGiftOrderTest,
OrderMoneyFlowTest, TelegramBotFixesTest, ExchangeRateTest PASS 47 tests / 252
assertions. New dedicated-endpoint regression failed before implementation with
404; callback gift query regression failed before flag; callback URI parsing
regression then independently failed because trade_no was missing. Final targeted
three tests PASS 3 / 27. New card-claim safety regression passed on inherited code:
existing bot-wide pending-card guard already prevents replacing a paid-but-unverified
order with a gift coupon; no redundant money-path patch was added.
An expanded local run including AccessAndPaymentFixesTest FAILED 60 tests / 278
assertions / 5 errors: four AuthService JWT errors due missing local APP_KEY and one
bot panel redirect fixture error, unrelated files untouched. No Redis service is
running locally. These expanded environment failures remain unresolved and are not
claimed fixed. The final focused result below supersedes earlier focused counts.
SQLite :memory: test isolation is explicit in phpunit.xml. MySQL concurrency,
real gateway/card administrator/browser/device behavior remain UNRUN.


Further review fixes: a real late-payment bug in Guest PaymentController::handleOrder
returned success for cancelled status2 before OrderService could reconcile funds.
New controller-level regression failed (status2, wallet40k instead of status4,
wallet100k after verified60k gateway share). Cancelled callbacks now go through
paid(); repeated callbacks remain idempotent. App/Telegram receipt text for status4
correctly explains wallet credit, without promising a gift code.
Owner requirement for persistent code receipts also failed before correction when
the coupon was deleted. New hidden gift_code_snapshot is written transactionally
with issuance and exposed only as owner-scoped gift_code after status3. Deleted
coupon keeps receipt/code copyable with gift_status=unavailable; it is never reissued.
Both install/update SQL include snapshot; capability requires all three gift columns.
Receipt-schema regression exposed a partial-DDL hazard: gift source recognition
also depended on snapshot readiness, so existing purchased coupons became ordinary
coupons and could stack VIP/surplus cash. Test failed (is_gift=false). Recognition
now needs only the source-link columns, independently of full purchase capability;
targeted regression passes with no recipient cash. CI focused gate now also fails
on PHPUnit warnings and risky tests. Recipient-fulfilment rollback test passes,
restoring the coupon use/order/user atomically on an injected failure.
Final validation PASS: php vendor/bin/phpunit --no-coverage --fail-on-warning
--fail-on-risky --filter 'PurchasedGiftOrderTest|OrderMoneyFlowTest|TelegramBotFixesTest|ExchangeRateTest'
completed 54 tests / 318 assertions, exit0, on SQLite :memory:. This includes all
23 purchased-gift tests and the existing financial/Telegram/exchange regressions.
PHP syntax PASS for all 13 changed/new PHP files; git diff --check PASS.
PHPUnit reports the existing deprecated XML schema notice; no PHPUnit test warning
or risky test occurred. No full-suite pass is claimed; no live payment, MySQL
concurrency, production DDL, deployment, or device/browser payment test was run.
Backend source is ready for parent review and remains entirely UNCOMMITTED.
No known unresolved defect was found within the reviewed purchased-gift paths.
Publication/deployment HOLD remains explicit; parent must review before commit.

Inherited uncommitted source also includes .github/workflows/ci.yml;
app/Http/Controllers/V1/User/{CouponController,PlanController,UserController}.php;
app/Http/Requests/User/OrderSave.php; app/Models/Order.php;
app/Services/{CouponService,GiftOrderService,OrderService}.php;
app/Services/Telegram/TelegramBotService.php; database/{install,update}.sql.
Read the older entry for design/contract, but its progress counts are historical.

## Previous handoff - 2026-10-17 - Codex - purchased gifts implemented locally; publication and deployment HOLD

User reported seven post-test issues and requested friends/family gift purchases.
Parent agent owns Flutter and release coordination. This isolated worktree is on
fix/posttest-gift-orders from latest origin/main fb1c64d (explicit fetch verified),
not the older fix/grouped-price-input branch. The separate price PR14 remains
unmerged and untouched. No push, merge, release, database update or live payment.

Current source is UNCOMMITTED. Exact files: app/Services/GiftOrderService.php;
app/Services/{CouponService,OrderService}.php; app/Models/Order.php;
app/Http/Requests/User/OrderSave.php; app/Http/Controllers/V1/User/
{CouponController,OrderController,PlanController,UserController}.php;
database/{install,update}.sql; tests/Feature/PurchasedGiftOrderTest.php; this file.

Chosen contract: is_gift=true on ordinary order/save; gifts charge the server's
published plan/period tariff with optional wallet payment, no purchaser VIP,
coupon or existing-plan surplus benefits. Only subscription periods qualify.
After successful paid settlement, row-locked transactional fulfilment creates
exactly one cryptographically random one-use 100% coupon restricted to that
plan and period. Purchaser's subscription remains untouched. Owner-scoped
order fetch/detail expose gift_code, gift_code_type=coupon and gift_status;
no code before status3. Purchased gifts are excluded from future surplus credit.
Cancel refunds only wallet money and issues no gift. A late payment after a
mixed-wallet cancellation credits the gateway portion without gifting again.

Plan/fetch adds top-level gift_purchase_enabled only when schema columns exist;
app must require explicit true and recheck before gifting. Existing coupon/check
now accepts period and returns is_gift. Purchased coupons require exact source
plan/period even during preview, skip recipient VIP stacking, and work either
through normal coupon checkout or existing redeemgiftcard. Direct redemption
creates/fulfils a normal recipient order and preserves existing active plans by
reservation. Cancelling an unpaid gift redemption restores its one use once;
late payment of that cancelled zero-price order cannot deliver it again.

Validation so far: composer install from committed lock (119 packages, no
composer files changed); local PHP8.5.8 lacks pcntl/posix/zip, so those platform
requirements ignored for local dependency install only. No vendor files tracked.
PHPUnit uses existing mandatory SQLite :memory: isolation. Initial new tests
needed a cached auth-session fixture because no local Redis; no production auth
was changed. New PurchasedGiftOrderTest PASS 9 tests / 96 assertions. Existing
OrderMoneyFlowTest PASS 9 / 37 before the final focused suite. Tests cover full
wallet payment, server price, no purchaser activation, unpaid forgery, callback
and stale-job replays, owner visibility, exact plan/period, recipient replay,
active-recipient reservation, VIP/no wallet cash, cancellation restoration and
late callback, no recursive discounted gifting, and capability/schema fail-close.

Unresolved work: finish card-to-card integration, schema/receipt persistence,
rollback atomicity and core money-path regression validation; review source
carefully before commit. True concurrent MySQL transactions and production
gateway/admin/browser behavior are not tested locally. Existing full-suite
GoogleAuthTest SQLite setup errors from baseline are not claimed fixed.


## Active handoff - 2026-10-16 - Codex - WEB FIX PUSHED AS PR14; INHERITED PHPUNIT ERRORS VERIFIED

COMMITTED/PUSHED source0042e385ca9b0d7dce9cf88ce9a9e5a45deab0f3,
OPEN/unmerged https://github.com/PoriyaVali/Irboard/pull/14.
App counterpart sourcebe7142997dac029344e730b4e5b9602e4c5dca4e is pushed
to drmobile PR13; owner-requested joint report:
https://github.com/PoriyaVali/drmobile/pull/13#issuecomment-6218619533.
Both source commits authored by Codex; earlier app changes are Claude's.
This follow-up changes only AI_HANDOFF.md, recording publication/CI evidence.

CI run38922474180 for exact source0042e385: four jobs report success.
The new Admin prices retain thousands separators step PASSED in PHP8.1/8.2.
CAUTION: overall green does NOT mean the full PHP suite passes. Existing
Run tests (informational) uses continue-on-error and phpunit ||true. Actual
logs in both matrix jobs report80tests/390assertions/5ERRORS, all GoogleAuthTest
SQLite setup missing tablev2_plan. Read baselinefb1c64d CI run38027975879,
job114142786807: SAME5errors and summary, confirming these predate this fix.
No PHP source was changed; these inherited test-setup errors remain unresolved.
Do not claim full Laravel tests passed. Local price11tests/syntax/whitespace
validation passed as recorded below. No real database or production request,
browser deployment, merge or release performed. No source changes after the
validated source commit; handoff-only follow-up needs no product test rerun.

## Previous handoff - 2026-10-16 - Codex - GROUPED ADMIN PRICES IMPLEMENTED AND VALIDATED

Owner requested comma-grouped prices for readability, correction of the
reproduced web input issue, and a report on drmobile PR13. This repository
contains the separate web fix; it will be linked from that app PR.

Exact files: public/assets/admin/umi.js and umi-fa.js (identical bundles),
tests/AdminPriceInputTest.cjs, .github/workflows/ci.yml, and AI_HANDOFF.md.
Valid grouped Persian/Arabic/ASCII prices are normalized before the existing
web price conversion and form serialization. USD fractions retain their
value. Existing plan inputs open grouped and regroup on blur; all8Toman
table columns show grouping. Input onChange keeps visible text, so typing
does not lose the separators or have its cursor reset by formatting.

No backend, stored price unit, legacy display /100/submit x100 scale, FX rate,
rounding or database behavior was changed. Malformed grouping such as1,5
remains invalid; it is not assigned a decimal meaning. Valid comma removal
is intentional, not a vulnerability. Existing table records are cloned
before formatting the editor, so opening it cannot mutate table values.

Validation PASS: node --check on both bundles; node --test
tests/AdminPriceInputTest.cjs11/11. Harness executes actual bundled handler,
editor constructor, table render, plan model, and form serializer with a
recording HTTP adapter. Before source fix, initial9-test version had6failures
including valid thousands becoming NaN;3passed. Added real editor/table
coverage after the first9passed. Both bundles still byte-identical.
git diff --check PASS. No Laravel vendor directory here, so full PHP feature
suite NOT RUN; no PHP source changed. No real browser/server/database/payment
request, deployment, merge or release. GitHub CI has not run for this branch
at the time of this entry. Code is ready for commit/push and a linked PR.

## Previous handoff - 2026-10-16 - Codex - GROUPED ADMIN PRICES IN PROGRESS

Owner explicitly requested preserving visible comma thousands separators,
fixing the reproduced issue, and reporting it in drmobile PR13. Commas are
never decimal marks in this project's input contract. No price-unit, exchange
rate, rounding, deployment or database behavior change is authorized here.

Base fb1c64dfff6bdf73fc85433e814ac82b7c607e11, clean isolated clone inspected
before changes. No existing handoff or AGENTS file present. Own branch
fix/grouped-price-input. Planned source changes public/assets/admin/umi.js
and umi-fa.js, regression tests tests/AdminPriceInputTest.cjs, CI step
.github/workflows/ci.yml, and this record. The Node harness exercises actual
bundle onChange/model/form serializer with HTTP stubbed; no real requests.
New tests are being run against the old code before applying the fix.
No commit, push, deployment, database mutation, merge or release yet.
