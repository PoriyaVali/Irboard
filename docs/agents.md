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
| `AppAgent`, `AppFinder`, `AppPackage` | apps: finding, checking, versions |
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

The address may be a site, a page of new songs, an album, an RSS/Atom feed, a
WordPress REST API site, an M3U/M3U8 or PLS playlist file (excluding HLS `.ts`
streams), a Bandcamp album/track page (`data-tralbum`), an Internet Archive
audio item (`archive.org/details/...`), or a folder of files. Of a list only
the newest songs are taken at first; with the option `old` the older pages
follow little by little (using `rel="next"`, pager links, `/page/N/`, or
`?page=N`).

- Names come from the file's tags, Schema.org JSON-LD (`MusicRecording`),
  artist links, and the title of its page — cleaned of adverts, site stamps,
  Persian ZWNJ variants, Persian/Arabic digits, and foreign video/audio
  suffixes (`Official Audio`, `Lyric Video`, `(2025)`). A song whose title or
  singer cannot be told, or that is not what a wanted name asked for, waits
  whatever the source is set to.
- `quality` is 128 or 320 (also recognizing Persian digits `۳۲۰`/`۱۲۸` and
  `hq`/`lq`). Sticky/header site players do not hide a homepage's song list,
  indirect audio download buttons and 1-hop interstitials are probed when no
  direct `.mp3`/`.m4a` link appears, and query tokens on CDN links are kept.
  Samples, files under 45 seconds and pages that only look like files are left
  out; length and format are read from the file.
- A song the library has is recognised by its content, or by singer, title and
  length in any spelling. A remix is another song.
- The section is chosen from the admin's own by what page, JSON-LD genres and
  file say, or by where the singer's other songs are. `sections` fixes it.
- A picture that comes with many singers is the site's and is not used.
- Wanted names are searched for on every site the panel has as a source (RSS
  search, WP REST search, HTML search forms, `/?s=`, `/search/`, and Internet
  Archive search), with automatic Persian↔English/Finglish fallback and
  cross-script matching. One whose song came another way, from a site's own
  list or an admin, is found.

## Apps

The address may be the page of one app, a single- or multi-category list of
apps, a ranked/most-downloaded chart page (such as Farsroid's
`most-downloaded-apps-of-month` with period tabs, headingless grids, or mixed
root slugs, grouped via semantic `@cards` with multi-sample probing), an
RSS/Atom feed, a project on GitHub (API with optional `GITHUB_TOKEN` and
automatic HTML `/releases/latest` + `expanded_assets` fallback on 403 rate
limit), GitLab, Codeberg, F-Droid, SourceForge, or the file itself. Official
app landing pages linking out to those release hosts are followed too.

- An installer is opened before anything else happens: package, version, name,
  picture, processors and signer come from the APK, EXE or MSI. A web page
  under the name of an installer, or a package for another platform, is left
  out. At most 400 MB.
- Download gateways using chunked/single Base64 JSON boxes (e.g.
  `#secure-json [data-j]`, `data-b64`, inline `atob(...)`), WordPress AJAX
  download-box endpoints (`data-post-id` / `data-download-api`),
  `data-url`/`data-href`/`onclick`/GET forms, `<meta http-equiv="refresh">`,
  HTTP `Refresh:` headers, Schema.org `SoftwareApplication` metadata, and
  in-memory redirect cookies are followed. Cracked/modded/keygen builds
  (Persian and English, while still allowing explicit `بدون مود` / `unmodded`
  originals) as well as OBB/data packs and non-target OS buttons
  (`iOS`/`macOS`/`Linux`) are skipped.
- One app means one item for Android and one for Windows; a list gives offers,
  and an accepted offer goes into the store as soon as it is fetched and in
  order.
- **New versions.** An Android update signed with the same certificate
  replaces the old version by itself. One signed by others waits with a
  warning, whatever the source is set to. The signature of a Windows program
  can only be verified on Windows, so those wait unless the source publishes
  by itself; one without a signature says so. An older version is never taken.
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
`robots.txt` permits the URL and not on API rate limits), and `robots.txt` is
respected for what the agent finds by itself. Cookies collected during a
redirect chain live only in memory for that single request and are scoped by
host, path, and `Secure`.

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

## Admin API (secure path, `/agent`)

`kind` is `music` or `app`.

| Method | Path | |
|---|---|---|
| GET | `/fetch?kind=` | settings (`notify`, `ai`, `ai_learn`, `ai_min_score`), AI `brain` summary, sources with counts and `health`, waiting items, `last_run` |
| GET | `/items?kind=&state=&source_id=&page=&size=` | `state`: `waiting`, `done`, `trouble`, `left` or `all` |
| POST | `/settings` | `notify`, `ai`, `ai_learn`, `ai_min_score` (`0..95`), `reset_brain` (`music`, `app`, or `all`) |
| POST | `/source/save` | `id` to change; `kind`, `name`, `address`, `wanted`, `enabled`, `auto`, `every`, `per_day`, `options` |
| POST | `/source/drop` | `id`; what it brought stays |
| POST | `/source/run` | `id`: look now (and switch it on) |
| POST | `/source/test` | `kind`, `address`, `options` → what this address would give (applying source filters) |
| POST | `/item/accept` | `ids`; for songs `sections`, for one app `name` and `description` |
| POST | `/item/refuse` | `ids` |
| POST | `/item/again` | `ids`: try once more, also what was refused or taken for a duplicate |

`options` for songs: `sections`, `quality` (`0` = auto-best, `128`, `320`), `old`,
`search`, `include`, `exclude` (comma-separated, Persian↔Latin cross-script),
`min_duration` (`15..600`, default `45`s), `max_duration` (`0..7200`, `0` = unlimited),
`min_bitrate` (`0..320`), `lang` (`any`, `fa`, `foreign`), `skip_remix`, `min_score` (`0..95`).

`options` for apps: `platforms` (`android`, `windows`), `search`, `include`, `exclude`,
`max_mb` (`5..1024`, default `400`), `require_signed`, `allow_beta`, `keep_builds`
(default `true`), `min_score` (`0..95`).

In the web admin the agent for songs is a tab of the music page and the one
for apps a tab of the store page; both are `agent()` in
`scripts/admin_music.js` (patched into `public/assets/admin/umi.js` and `umi-fa.js`
via `scripts/patch_admin_music.py`). A waiting song that is shown or deleted on the
music page itself has its answer and feeds the AI learner, too.

## The copy in Iran

`GET /api/v1/mirror/apps?rev=` works like the list of songs. When `drmobjay`
adds `X-Mirror-Address` with its own https address it says that it hands these
files out, and the store links to it from then on. If it is not heard of for
three days, the links go back to the panel.
