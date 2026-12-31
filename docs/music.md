# The music page of the app

Songs an admin puts in sections, played in the app without limit and
downloaded within a daily limit. The panel keeps the files and the list; the
app shows them; the server in Iran (`drmobjay`) keeps a copy, so they are
reached without a VPN.

Only songs the operator may distribute belong here.

| Code | |
|---|---|
| `app/Services/MusicLibrary.php` | sections, songs, external stream links, settings, the list the app gets |
| `app/Services/MusicFiles.php` | the files, pictures, and external stream registry (`storage/app/music-streams.json`) on disk |
| `app/Http/Controllers/V1/Guest/MusicStreamController.php` | zero-disk `302 Found` redirect at `/music/t/{hash}.{format}` for online-only stream tracks |
| `app/Services/MusicUploads.php` | uploads in pieces |
| `app/Services/MusicUsage.php` | today's downloads, plays, likes, statistics |
| `app/Services/AudioTags.php` | names, picture, length and format out of MP3 and M4A files |
| `music:clean` (daily) | unfinished uploads, files no song uses, old counts |

Songs can also be brought by an agent: see [agents.md](agents.md).

## Files & Online Streaming

`public/music/t/<sha256>.mp3|m4a` are the songs, `public/music/c/<sha1>.jpg`
the pictures (800 px) with a small one beside each (`…-s.jpg`, 320 px). A name
is the hash of the content: it never comes to mean another file, may be kept
forever by browsers and copies, and the same song is there once however often
it is uploaded. The web server hands them out itself, ranges included.
Neither `git` nor `update.sh` touches them; a backup of the panel has to
include `public/music`.

A song is at most 100 MB, MP3 or M4A. An upload is refused while less than
1 GB of the disk is free.

**Online streaming without local storage:** Admins (via the `🌐 افزودن لینک پخش آنلاین`
button or `POST /music/track/stream`) and the Music Agent (`options.link_only: true`)
can register external MP3/M4A stream links without keeping audio files on the
panel disk. The external URL is stored atomically in `storage/app/music-streams.json`
(no DB migration needed). When a client requests `/music/t/<hash>.mp3|m4a`, Nginx
falls back to Laravel (`MusicStreamController@redirect`), which answers `302 Found`
to the external stream URL — keeping 100% compatibility with existing Android and
Windows `drmobile` apps. When probed (`probe: true`, default), the real SHA-256
and size are computed transiently and deleted immediately so client integrity
checks pass; for geo-blocked CDNs, `probe: false` stores `size = 0` and streams
directly.

## Database

`php artisan v2board:update` makes `v2_music_section`, `v2_music_track`,
`v2_music_section_track`, `v2_music_download`, `v2_music_like`,
`v2_music_day` and `v2_music_setting`. Until then the user API says
`enabled: false` and the admin API answers 503.

## User API (`/api/v1/user/music`)

Every request can be repeated without harm, and the app does so on the
panel's other address when an answer gets lost.

| Method | Path | |
|---|---|---|
| GET | `/fetch?rev=` | the list, see below; without `sections` and `tracks` when `rev` is the present one |
| GET | `/lyrics?id=` | the words of a song |
| POST | `/download` | `id` → the quota and `granted`. A song granted before is granted again without counting |
| POST | `/played` | `ids`: songs that were listened to, at least half of each or four minutes; at most one count per song, account and half hour |
| POST | `/like` | `id`, `on` |

`/fetch` answers `{enabled: false}`, or

```
enabled: true, rev, hosts[],
quota  {limit, used, left, tracks[], allowed, reason, resets_at}
liked[], top[]                          ids of songs
sections[{id, name, icon, image, color, tracks[]}]
tracks[{id, title, artist, album, file, size, duration, cover, color, lyrics, added, stream_url?}]
```

- `file` and `cover` are names below `/music/`; the app asks each of `hosts`
  first, then the panel's own addresses. `stream_url` is present only on
  external online-streaming tracks (and `/music/t/<hash>.<format>` also
  redirects `302 Found` to it for older clients). `duration` is in milliseconds.
- `reason` says why downloading is not allowed: `limit`, `off` (the limit is
  0) or `subscription`. A day ends at midnight in Tehran.
- `icon` is one of `MusicLibrary::ICONS`; the app draws a note for a name it
  does not know.

## Admin API (secure path, `/music`)

| Method | Path | |
|---|---|---|
| GET | `/fetch` | settings, sections, all songs with their counts, free disk space |
| GET | `/stats?days=` | plays and downloads by day and by song |
| POST | `/settings` | `enabled`, `daily_limit` (0–1000), `active_only`, `hosts` (one https address per line) |
| POST | `/section/save` | `id` to change; `name`, `icon`, `show`, `image` (base64) or `remove_image` |
| POST | `/section/drop` | `id`; the songs stay |
| POST | `/section/sort` | `ids` in the new order |
| POST | `/section/tracks` | `id`, `ids`: the songs of a section in their order; `was`: what it held when somebody began to arrange it, so that songs that came since stay → the songs it holds now |
| POST | `/track/probe` | `url`: probes a direct MP3/M4A URL or song webpage and returns detected metadata without storing audio bytes |
| POST | `/track/stream` | `url`, optional `title`, `artist`, `album`, `lyrics`, `sections`, `show`, `cover`/`cover_url`, `probe` (default `true`): registers an online-only streaming track |
| POST | `/track/save` | `id`, and what changes of `title`, `artist`, `album`, `lyrics`, `show`, `sections`, `cover` (base64), `remove_cover`, `stream_url` (for external tracks) |
| POST | `/track/change` | `ids`, and `show`, `add_section` or `remove_section` |
| POST | `/track/drop` | `ids`; the files (and any external stream registry entry) go, too |
| POST | `/upload/begin` | `hash` (sha256), `size`, `name` → `{id, offset}`, or `{track}` when the song is there already |
| POST | `/upload/piece` | `id`, `offset`, `data` (base64, at most 512 KB) → `{offset}` |
| POST | `/upload/finish` | `id`, `sections`, `show` → the song, named from its tags or its file name |
| POST | `/upload/cancel` | `id` |

An upload that breaks off goes on where it stopped when the same file is
begun again within three days.

The web admin's page for all of this is `#/music`: `scripts/admin_music.js`,
put into both bundles by `scripts/patch_admin_music.py`. Edit the first, run
the second, and change the string in `resources/views/admin.blade.php` that
makes browsers fetch the bundle anew. Tests: `tests/AdminMusicBrowserTest.cjs`.

## The copy in Iran

`GET /api/v1/mirror/music?rev=` with the header `X-Mirror-Secret`
(`mirror.sync_secret`) answers `{rev, files: {name: size}}`, or only `{rev}`
when nothing changed. `drmobjay` asks every few minutes, fetches what it
lacks, checks it against the hash in its name and serves it under the same
`/music/…` address; a song it does not have yet it passes through from the
panel. External-only stream tracks are excluded from `files` so the mirror
only syncs locally hosted audio and covers.
