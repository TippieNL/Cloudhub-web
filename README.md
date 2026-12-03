# Cloud File Hub — PHP 8.2 Migration

This project is a Node-free PHP 8.2+ migration of the supplied React/Express/TypeScript file server. The runtime frontend is HTML/CSS/vanilla JavaScript and the backend uses PHP, PDO, MySQL/MariaDB, filesystem APIs, ZipArchive, PHP session authentication, public share tokens, thumbnails, and WebDAV.

## Install

For Android/KSWEB video thumbnails, no FFmpeg installation is required; compatible videos are decoded by the browser.

1. Point the web server document root at `public/`, and route unknown paths to
   `public/index.php`. Apache needs `mod_rewrite`; for nginx, adapt
   `deploy/nginx-security.conf.example`. This layout keeps `.env`, `config/`,
   `src/`, `database/`, `tools/` and `storage/` outside the web root, which is a
   stronger guarantee than any deny rule. If you must serve the project directory
   itself, Apache's bundled `.htaccess` denies those paths — other servers need
   the equivalent rules configured by hand. Copy `vendor/` along with the rest:
   it is the bundled phpFastCache (see **Caching**), so no Composer run is needed.
2. Copy `.env.example` to `.env` and change the database credentials.
3. Create/import the database with `database/schema.sql`, then create the first
   administrator with `php tools/create-admin.php admin` — the schema seeds no
   account (see **Login**).
4. Ensure the PHP/web-server user can read/write `storage/` and `storage/.thumbnails/`.
5. Large uploads use the resumable chunk API, so `upload_max_filesize` and `post_max_size` only need to exceed `UPLOAD_CHUNK_MB` (8 MB by default). A practical PHP configuration is `upload_max_filesize=16M` and `post_max_size=20M`. The application-level per-file limit defaults to 5 GB.
6. Development: `php -S 127.0.0.1:8000 -t public`.
7. Background tasks (large copies, archives, extraction, deleting large folders,
   thumbnails, duplicate scans, checksums): run `php tools/worker.php` as the
   web server's user, under whatever keeps processes alive (see **Background
   tasks**). Without it the web server runs queued tasks itself.

An existing database gets the `jobs` table from `php database/migrate.php`,
which only adds what is missing.

## Public share links

Any file can be handed out as a URL that works without an account. Images, GIFs,
video and audio open in a viewer page; everything else downloads.

Three public routes back a token:

| Route | Purpose |
|---|---|
| `/share/{token}` | Viewer page for media, direct download otherwise |
| `/share/{token}/raw` | The bytes, inline and range-capable |
| `/share/{token}/download` | The bytes, as an attachment |

Possession of the token is the credential, so these routes sit outside the
authenticated API guard and no session is started for a visitor — a share link
issues no cookie and leaves no session file behind.

Create, change the lifetime of, and revoke links from the **Share** button on any
file. Lifetimes range from one hour to never; `SHARE_EXPIRY_HOURS` sets the
default for new links. Revoking takes effect immediately. Administrators can list
every live link with `GET /api/shares/list`; creating and revoking a link is
recorded in the audit trail, readable through `GET /api/security/events`.

**A link belongs to its file, not to its path.** Deleting a file — to the
trash or for good, through the API or over WebDAV — revokes its links, so a
file later saved under the same name is never served to someone holding an old
link; moving or renaming the file, or a folder above it, carries its links
along.

Paths are matched byte for byte. MySQL compares `file_path` ignoring case,
accents and trailing spaces, so `/Report.pdf` and `/report.pdf`, or
`/café.jpg` and `/cafe.jpg`, were one path to it: renaming one moved the
other's public link onto it — its holder was then served a file nobody had
shared — and sharing `/cafe.jpg` handed out `/café.jpg`'s live link. The same
rule now governs the upload ledger, where the collation moved or dropped quota
rows belonging to the lookalike.

A share URL ends in the file's extension, so `.htaccess`, `router.php` and
`deploy/nginx-security.conf.example` route `/share/` before any deny rule: a
shared `notes.log`, `dump.sql` or MPEG-TS `clip.ts` used to be refused with a
403. A deny rule of your own needs the same exemption.

**What a share link does not do.** Only image, video and audio types render
inline. Everything else — documents, archives, and in particular script-capable
content such as HTML and SVG — is sent as an attachment, and the bytes always
carry `X-Content-Type-Options: nosniff` and a `sandbox` CSP, so a shared file can
never execute markup on the application's origin. Shared pages are served
`X-Robots-Tag: noindex, nofollow`.

Shared video and audio are streamed with HTTP byte ranges, so a recipient can
seek without downloading the whole file.

## Thumbnails

Every photo in the store has a thumbnail of its own: a WebP no larger than
512 px on its longer side, made once by the server with GD and kept. Galleries
— the web grid, the duplicate finder, the Android app's grid and its photo
viewer's placeholder — only ever load thumbnails; the original is fetched only
when a photo is opened.

This is the thumbnail API of Cloudhub-2's server, which the Android app speaks
from 5.0: `ThumbnailService` and `ThumbnailScan` are that repository's, and
`GET /api/files/config` publishing `thumbnailFormat` and
`thumbnailScanSeconds` is what tells the app this server keeps thumbnails and
can make them ahead of time. Against a server without them the app runs no
scan and says thumbnails are made as photos are first shown.

### Where they live

`storage/.thumbnails/files` mirrors the store: the same folders and the same
name, with `.webp` on the end.

| Photo in the store        | Its thumbnail                                          |
|---------------------------|--------------------------------------------------------|
| `/Photos/2026/beach.jpg`  | `storage/.thumbnails/files/Photos/2026/beach.jpg.webp` |
| `/Photos/2026/beach.png`  | `storage/.thumbnails/files/Photos/2026/beach.png.webp` |

Appending the extension rather than replacing it keeps the mapping one to one,
so two photos that differ only in extension never share a thumbnail. The
mirror sits outside the store root, so it never shows up in a listing, a
search, a quota or a WebDAV client. Paths are mapped with the same rules as
every file route — a name with `..`, a NUL or a control character has no
thumbnail path — and nothing outside the mirror is ever written or deleted.
Originals are only read, never written.

### When one is current

A thumbnail carries its photo's modification time as its own (set before it
is renamed into place), so checking one costs two stats and a 12-byte read. An
edited or replaced photo has a new time, so its thumbnail is stale at once and
is made again the next time it is shown. Two details keep that true:

- File times are whole seconds, and a file written twice within one — a WebDAV
  client creating it empty and then filling it, a photo replaced straight after
  it arrived — keeps one time across both writes. So whenever the server writes
  a file itself (an upload, a WebDAV `PUT`, a restore from the trash) it also
  drops that file's thumbnail there and then, waiting for one being made from
  the old bytes at that moment rather than racing it. Thumbnail URLs carry the
  size beside the time for the same reason. Only a file changed twice within
  one second by something other than CloudHub can keep the first one's
  thumbnail, until a rebuild (see **Rebuilding them all**).
- Before a thumbnail is served its WebP header is checked, and the length the
  header declares against the file's, so one that a crash emptied or cut short
  is made again rather than sent.

Setting that time is the one thing the mirror needs of its storage beyond
writing files, and Android's shared storage has been known to refuse it on
some versions. Where a thumbnail cannot be kept — that, or a full disk — the
gallery is still answered with one made afresh rather than with an error, and
`/api/system/storage` (or `php tools/storage-check.php`) says whether the
thumbnail cache keeps file times; see **Checking what the storage can do**.

A file that cannot be decoded — not really an image, damaged, or declaring
more than 50 megapixels — gets a `.failed` marker beside where its thumbnail
would be, stamped with the same time, and is answered `415` or `422` without
being decoded again until the file changes. It still lists with its icon, and
still opens and downloads. (The 50-megapixel cap is measured from the header:
GD holds a decoded image at up to four bytes a pixel whatever the file's size,
so a 285 KB PNG declaring 10000x10000 pixels took one request to 704 MB, and
`memory_limit` does not see the system libgd's allocations.)

### When they are made

- **On upload.** Every way a file arrives — chunked upload, multipart, WebDAV
  `PUT`, trash restore — makes its thumbnail after the reply has gone. The
  upload has already succeeded by then: a thumbnail that cannot be made is
  logged (`[thumbnails] …` in the PHP error log) and nothing else. Under
  php-fpm or LiteSpeed the reply is finished first; under mod_php or `php -S`
  the client is still connected, so only a handful are made there in a couple
  of seconds and the rest when they are first shown.
- **When first shown.** `GET /api/thumbnail` makes a missing, stale or damaged
  one, keeps it and serves it. One lock per thumbnail means a gallery, a phone
  and the scan asking at once decode the photo once.
- **By the scan**, for photos that were there before — see below — or by
  **Make thumbnails** on a folder (a task; see **Background tasks**), which
  does the same for one folder.
- **By a rebuild**, which makes every one of them again — see **Rebuilding
  them all**.

Renaming, moving and copying carry thumbnails along — a copy is the same
picture, so it gets its original's thumbnail without a decode, a copy made as a
background task included. Deleting or trashing a photo removes its thumbnail,
at once even when the deleting itself is left to a task; restoring it makes a
new one. A folder renamed only in case on case-insensitive storage — a phone's
shared storage — keeps its thumbnails.

### Photos already in the store: the scan

Photos uploaded before this version, or copied straight onto the disk, are
found by a background scan that works in four phases:

1. **walk** — lists every file in the store into a work list on disk;
2. **catalogue** — brings each listed file's row in the media catalogue up to
   date and drops rows whose file has gone (see **Media catalogue**); skipped
   where the catalogue has not been migrated;
3. **make** — goes through the list, making each thumbnail that is missing,
   stale or damaged and counting the ones already current;
4. **sweep** — removes thumbnails and markers whose photo has gone, and the
   300 px thumbnails of the old flat cache in `storage/.thumbnails/images`
   (the video frames clients contributed to it are moved into the mirror).

It runs in slices of about eight seconds, its place kept in
`storage/.cache/thumbnail-scan.json`, so it needs no long-running process and
no request runs long. Memory does not grow with the collection: the work list
is read from disk, not held. One slice runs at a time; another caller is told
the scan is busy, and a slice never holds up the account's other requests. The
slice holds the scan with an advisory lock where the filesystem has one; on
Android's shared storage, which has none (`flock()` fails at once, every time,
as chunked uploads found; see **v10.2 Android shared-storage compatibility**),
it holds it with a claim file instead, which lapses
two minutes after its slice should have ended if that slice dies. Taking the
missing lock for someone else's used to make every slice answer busy there, so
the scan never ran and the app's **Check now** came to nothing. A photo whose
thumbnail cannot be kept at all — no room, nowhere to write, or storage that
will not set a file's time — stops the slice with the reason (`507`), which the
app shows as "Stopped: … · tries again later"; it used to count every photo as
unreadable, which blamed the photos for the server's storage. A
finished scan stands for a day, and asking again within it costs nothing.
Begun again, a scan makes nothing that is already current, so it is safe to
run as often as you like.

Three ways to run it:

- **The Android app** (5.0 and later) keeps it going by itself, in the
  background, for accounts that may write; **Settings → Photo thumbnails**
  shows how far it has got, and **Check now** checks every photo again.
- **The command line**, for a large library or a cron job — as the web
  server's user, like `tools/worker.php`:

  ```bash
  php tools/thumbnails.php                    # carry on, or start, until it is done
  php tools/thumbnails.php --restart          # check every photo again from the start
  php tools/thumbnails.php --rebuild          # make every thumbnail again (see below)
  php tools/thumbnails.php --rebuild --videos # ...and drop every video frame
  php tools/thumbnails.php --stop             # stop a rebuild under way
  php tools/thumbnails.php --status           # print the last report
  ```

- **The API**, for other clients: `POST /api/thumbnails/scan` runs one slice
  and returns the report (`{"restart": true}` begins again;
  `{"rebuild": true}`, administrators only, begins a rebuild, and
  `"videos": true` with it drops video frames too);
  `GET /api/thumbnails/scan` reads it. Running a slice is a write (admins and
  editors, CSRF-guarded); reading the report is open to any signed-in account.
  Neither touches the store, so neither retires cached listings.

The report has `started`, `done`, `busy`, `phase`, `rebuild`, `videos`,
`found`, `processed`, `generated`, `valid` (already current), `adopted` (video
frames brought across), `failed`, `skipped` (videos with no frame yet, images
this server's GD cannot read), `removed`, `media` (the catalogue pass:
`added`, `updated`, `current`, `removed`, `skipped`), `startedAt`,
`finishedAt`, `format` and `gd` (false: this PHP has no GD; see "Without GD").
In a rebuild, `generated` is every thumbnail remade, `valid` the video frames
kept, and a video frame dropped is counted in `skipped` and in `removed`.

### Formats

JPEG, PNG, GIF, WebP and BMP, and AVIF where the server's GD reads it
(`gd_info()`). JPEG thumbnails are turned by the photo's EXIF orientation, so a
portrait phone photo stands upright in the grid as it does when opened, and
transparent PNG and GIF thumbnails stay transparent. SVG and HEIC have no
thumbnail — GD reads neither — and show their icon.

The server has no video decoder. A video's frame is decoded by the first
browser or phone that sees it and posted back to `POST /api/thumbnail/video`,
then kept in the same mirror — so a video is decoded once for everyone, rather
than re-fetched and re-decoded by every visitor on every load. Contributed
frames are validated as real WebP/JPEG/PNG images, bounded to 256 KB and
1280px, and re-encoded to WebP before being stored. `GET /api/files/list`
reports `hasThumbnail` for each video — from the time the listing row already
carries, so flagging one costs no second stat of the video — and the client
knows whether to fetch a kept frame or decode one, without having to ask and
treat the failure as an answer. Requesting a video thumbnail that has not been
generated yet returns `404`.

### Without GD

The PHP that serves the site needs the GD extension, and that is not always
the PHP on the command line: a stack such as KSWEB, or a PHP-FPM pool, has a
configuration of its own, so `php -m` in a terminal can list `gd` while the
site has none. Without it no image thumbnail can be made, and CloudHub says so
rather than failing later:

- the **Storage page** says GD is missing and what to do, and **Rebuild all
  thumbnails** is greyed out (the scan report's `gd` is `false`);
- **Make thumbnails** and **Rebuild all thumbnails** are refused when asked for
  (`503 NOT_AVAILABLE`, with that message) instead of being queued to fail —
  as is a rebuild over `POST /api/thumbnails/scan`;
- a task queued before GD went missing fails with the same message.

To fix it, enable GD in that PHP's `php.ini` (usually the line `extension=gd`;
some stacks have a switch for it in their settings instead) and restart that
PHP. Reload the Storage page: the message goes and the button comes back.

### Caching

Thumbnail URLs carry the photo's time and size (`&v=<time>-<size>`) and the
thumbnail format (`&t=2`), so they are immutable: served
`Cache-Control: private,max-age=31536000,immutable` with an `ETag` for the
reload case. A new format — the size went from 300 to 512 px with this one — is
a new URL, so a cache holding the old one for a year asks again. The web client
and the duplicate finder's previews ask that way, as the Android app does.
Images use native `loading="lazy"` and declare intrinsic dimensions, and video
frames are decoded through an `IntersectionObserver` two at a time.

Read-only endpoints release the PHP session lock as soon as authorization has
been decided. Without that, PHP's exclusive per-session file lock serialises
every request in a gallery no matter how many workers are free — the single
largest cost in loading a folder of images.

### Upgrading

Nothing to run. Thumbnails of the old flat cache are not used again: each photo
gets a 512 px one when it is next shown or when the scan reaches it, a video
keeps the frame a browser contributed (brought across the first time it is
asked for), and a finished scan removes `storage/.thumbnails/images`. The
mirror takes about two and a half times the space the 300 px thumbnails did.
Android app 4.x keeps working: it asks without `t`, and is served the new
thumbnails.

### Rebuilding them all

A scan only makes a thumbnail that is missing, stale or damaged. It cannot tell
a thumbnail that is whole and carries its photo's time but is still not the
one this version would make — made before a fix (EXIF orientation,
transparency), or by a server whose GD or settings have since changed without
`ThumbnailService::FORMAT` being raised — nor a photo remembered as unreadable
that a newer decoder would read. A **rebuild** makes every one of them again:

- **The Storage page** (administrators): **Rebuild all thumbnails** queues a
  `thumbnails-rebuild` task, which runs to the end on the server with the page
  closed, and shows its progress there and on the Tasks page. The confirmation
  offers to drop video frames too.
- **The command line**: `php tools/thumbnails.php --rebuild` (`--videos` to
  drop video frames too); `--stop` stops one.
- **The API**: `POST /api/thumbnails/scan` with `{"rebuild": true}`, as an
  administrator, then ordinary POSTs to carry it on.

It is the scan, in rebuild mode: the same walk, catalogue, make and sweep, in the same
slices, keeping its place the same way. In make it decodes every image again,
current or not, and every photo marked unreadable; the sweep then removes what
no longer belongs, as it always does. What makes it safe to run on a live
server:

- **No gaps.** Each new thumbnail replaces the old one in a single rename, so
  galleries keep being served the old thumbnail until the new one is in place,
  rather than nothing — and are not left making thousands on demand while the
  rebuild runs.
- **Video frames are kept** unless asked otherwise, because the server cannot
  make them: with `videos`, each is dropped (the mirror's and any left in the
  first layout) and the next browser or phone that shows the video makes it
  again.
- **One rebuild, whoever drives it.** Once under way, a rebuild is what the
  scan is doing: the Android app's background slices and **Check now**, the
  command line and the task all carry it on rather than starting something
  else, and asking for a rebuild again joins the one under way (one asking
  for the other kind — with or without video frames — begins again).
- **Stopping it.** Cancel the task on the Tasks page, or run
  `php tools/thumbnails.php --stop`. The scan carries on from where it was as
  an ordinary one: what was remade stays remade, and the rest keep the
  thumbnails they had. A task that fails — no room to keep thumbnails, say —
  leaves the rebuild under way, so **Retry** carries it on rather than
  starting over.

A rebuild decodes every photo in the store, which a scan never does for a photo
that already has a thumbnail, so beginning one is kept to administrators;
on a phone with a large library it can take hours.

Deleting `storage/.thumbnails/files` and `storage/.cache/thumbnail-scan.json`
by hand still works, and frees the space at once: every thumbnail is then made
when it is next shown, or by the next scan, and video frames by the next
browser or phone that plays them. Galleries are slower meanwhile, as each
folder is a cold cache again.

### Testing it

```bash
php tests/phase56_thumbnails_test.php  # the service and the scan, on a throwaway store
php tests/http/thumbnails_run.php      # and over HTTP, against the database
```

The first needs no database. It makes thumbnails from every format, checks the
mirror and the names, the edge cases (an unreadable file, a 400-megapixel
header, a name the mirror cannot hold, a path out of the store, a photo
replaced within one second, a WebDAV client's empty file filled a moment later,
a thumbnail cut short, a folder renamed only in case), keeps them in step
through rename, move, copy and delete, runs a scan of 250 photos in many short
slices, runs it again to make nothing, rebuilds it — every thumbnail replaced
in one rename, a wrong but valid-looking one put right, a photo marked
unreadable tried again, video frames kept or dropped, a rebuild carried on
rather than restarted, and stopped — and ends by checking that no original was
changed by any of it. The second does the same through the real routes —
chunked and multipart uploads, WebDAV, a video frame from a viewer, a
background copy and **Make thumbnails** run by the worker, the scan run to done
twice, a slice running while the same account lists a folder — and checks the
report has every field, of the type, the Android app reads.

## Tests

```bash
php tests/run.php
```

The suite is plain PHP check scripts — no framework or Composer install is
needed. A script fails the run if it exits non-zero or emits any
warning/notice. The database-schema checks read `database/migrate.php` rather
than connecting, so no MySQL server is required.

Two-step verification also has a suite that runs over real HTTP against a real
database (see **Two-step verification by email**):

```bash
php tests/http/two_factor_run.php
```

It needs the MySQL/MariaDB database `.env` points at, migrated, and PHP's
openssl extension. It starts its own CloudHub servers and two stand-in SMTP
servers (one speaking STARTTLS with a certificate from a CA it makes for the
run), creates its own accounts, and removes them when it is done.

Thumbnails have one too (see **Thumbnails**), against the same database:

```bash
php tests/http/thumbnails_run.php
```

It needs PHP's GD with JPEG and WebP. It starts its own CloudHub from this
checkout, creates its own accounts and a folder of its own in the store, runs
background tasks with `tools/worker.php --once`, and removes what it made when
it is done. It runs the thumbnail scan over the whole store, which makes
thumbnails and never changes a photo.

So does the media catalogue (see **Media catalogue**), the same way:

```bash
php tests/http/media_run.php
```

The probe's fixtures in `tests/fixtures/media` are real files made by ffmpeg;
see the README there.

## Required PHP extensions

`pdo`, `pdo_mysql`, `fileinfo`, `json`, `mbstring`; `zip` for multi-file ZIP downloads; `gd` for image thumbnails; `apcu` or `redis` only for those cache drivers. OPcache is strongly recommended. OpenSSL is recommended. Remote storage protocols may additionally require `ftp`, `ssh2`, cURL, or an OS SMB client when those adapters are enabled.

## Migration map

- `server/index.ts`, `routes.ts` → `public/index.php` front controller/router.
- `server/config.ts` → `config/config.php` + `.env`.
- `server/auth.ts` → `src/Services/Auth.php` session authentication with CSRF protection.
- `server/fileRoutes.ts` → file API routes in `public/index.php` + `FileService`.
- `server/webdav.ts` → `src/Services/WebDav.php`.
- `server/shares.ts` → MySQL-backed `share_links` routes. Unlike the original in-memory Map, links survive restarts.
- `server/thumbnails.ts` → browser-decoded video frames plus GD/WebP image thumbnails and `.thumbnails` cache.
- `server/storage.ts`, `shared/schema.ts` → PDO repository + `database/schema.sql`.
- `client/src/App.tsx`, `file-manager.tsx`, `upload-dialog.tsx` → `views/pages/app.php`, `public/assets/js/app.js`, `public/assets/css/app.css`.
- React Query/Wouter/Radix/shadcn/Tailwind/Vite → native fetch, History/URL routing, HTML controls, deployable CSS; no Node build is required.

## Behaviour implemented differently

Share links are stored in MySQL instead of memory, improving restart persistence. The React component tree is replaced with server-delivered HTML and browser JavaScript. Image thumbnail generation uses GD. Video thumbnails are generated client-side with the browser's native video decoder and Canvas; the server only provides authenticated range-capable media streaming. WebDAV remains filesystem-backed and keeps the original methods: OPTIONS, PROPFIND, GET, PUT, DELETE, MKCOL and MOVE.

## Current limitation

The supplied project contains FTP/SFTP/SMB/HTTP storage-adapter logic. Server records, activation/default management, local file management, uploads, sharing, thumbnails and WebDAV are migrated. Protocol-specific remote browse/test/upload implementations require the corresponding PHP extension or system client and are not enabled by default in this portable build; the UI identifies configured remote servers rather than pretending those transports work without their runtime dependencies.


## Subdirectory installation

The application detects its own URL base path, so it runs at the web root (`/`)
or in a subdirectory such as `/Cloud-File-Hub-PHP/` with no configuration. API
requests, assets, in-app navigation and generated share links all follow the
detected base path.

Two entry points exist, and the one that runs decides where static assets are
requested from (see `Http::assetBase()`):

- **`public/index.php`** — used when the document root is `public/`. Preferred:
  it keeps `.env`, `config/`, `src/`, `database/` and `storage/` outside the web
  root entirely.
- **`index.php`** in the project root — used when the project directory itself
  is the document root, for example a shared host that serves a subdirectory.

For Apache, enable `mod_rewrite` and `AllowOverride All` so the bundled
`.htaccess` can route clean URLs and deny the application's internals. For nginx,
adapt `deploy/nginx-security.conf.example`. Any server must send unknown paths to
the front controller, otherwise clean URLs — including `/share/<token>` — will
404.

For PHP's built-in server, from inside the project directory:

```bash
php -S 0.0.0.0:8000 -t public      # open http://localhost:8000/
```

or, to serve the project from a parent directory as a subdirectory install:

```bash
php -S 0.0.0.0:8000 router.php     # open http://localhost:8000/
```

Without `router.php` the built-in server takes any path that ends in an
extension for a file of its own and answers 404 without running CloudHub: a
share link (`/share/<token>.jpg`) and every WebDAV file. Use `router.php` to try
either. It also tells the application its front controller for such a path,
which the built-in server (8.2 and 8.3 alike) reports as the path itself;
`Http::basePath()` took that path's folder for the install's, so the same
requests answered "Not found" even through the router until it did.

## Login

Authentication is database-backed and uses PHP sessions. **No account is created
for you.** Since Phase 4 the schema deliberately seeds no user, so create the
first administrator yourself:

```bash
php tools/create-admin.php admin
```

The tool prompts for a password (minimum 12 characters), stores an Argon2id hash
where available, and gives the account the `admin` role. Run it again with the
same username to reset that password. A role can be passed as a second
argument — `php tools/create-admin.php alice editor` — which is how non-admin
accounts were created before the Users screen existed.

## Moving, copying and searching

Select one or more items and use **Move** or **Copy**, or pick *Move to…* /
*Copy to…* from a file's ⋮ menu. Either way the destination is chosen by
browsing folders rather than typing a path.

`POST /api/files/move` and `POST /api/files/copy` take a list of source paths
and one destination folder. A failure on one item does not abandon the rest:
every source is attempted and the failures come back named, so twenty files
selected at once cannot report a bare success over a partial result. Neither
route overwrites silently — with `ALLOW_OVERWRITE=false` a name clash is a
409, otherwise the arriving item is given a `(2)` suffix. A folder cannot be
moved into itself, and moving an item into the folder it is already in is
refused; copying into the same folder is allowed, because that is how you
duplicate something. A copy is new bytes, so it has to fit the storage limit
and the copier's quota before it is made (`507` otherwise, per item).

`POST /api/files/rename` follows the same rule: it never replaces what already
has the name. With `ALLOW_OVERWRITE=false` a clash is a 409; otherwise the item
takes a free name and the response's `message` says so. Renaming a file to its
own name, or changing only its case on case-insensitive storage, is not a
clash.

The search box has two modes. **This folder** filters the listing already on
screen, so it stays instant. **All folders** calls `GET /api/files/search`,
which walks the tree below the folder you are in, breadth first, so the
shallowest matches come first. It examines up to 200,000 entries; results stop
at `limit` (200 by default, at most 500). Either bound, when reached, is
reported as `truncated` rather than silently returning a short list.

A walk reads each folder once and classifies its entries from the folder's
link count: once a folder's subfolders have all been found, the rest are files
and need no further system call. A 6,000-photo camera folder costs one
directory read. On a 44,000-file phone storage over the worst-case FUSE mount
described under **Caching**, the whole tree takes 0.8 s; the old walk took
10 s and stopped after 20,000 entries, which on that storage meant WhatsApp's
media was never searched at all.

`budget` (milliseconds, 250–20,000, default 20,000) is how long the server may
walk before answering with what it has found. The answer then says
`incomplete: true`, and the same request again carries on where it stopped —
the web app and the Android app do that, showing results as they grow. Without
the application cache there is nothing to carry on from, so the walk gets the
full 20 seconds.

## Media catalogue

Every photo and video in the store has a row in the `media` table describing
it. The files themselves stay exactly where and as they are — nothing is
renamed, moved or copied to build it — because folders, WebDAV, share links,
favorites and thumbnails all find a file by its path. The catalogue follows the
files.

| Column | What it holds |
|---|---|
| `id` | the row's id; it stays the same through renames and moves |
| `filename` | the file's name now |
| `original_filename` | the name it was uploaded with — "beach.jpg" when the store saved it as "beach (1).jpg", and still "IMG_0001.jpg" after it is renamed |
| `mime_type` | what the bytes are (a PNG named `.jpg` is `image/png`), else by extension |
| `media_type` | `image` or `video`, by extension, as the web app decides |
| `file_size` | bytes |
| `file_path` | where it is in the store, `/Photos/2026/beach.jpg` |
| `thumbnail_path` | where its thumbnail is kept, relative to the project (`storage/.thumbnails/files/Photos/2026/beach.jpg.webp`); `NULL` until one is, and again from when one is dropped (a rebuild with `videos` drops every video frame) until it is made again |
| `width`, `height` | as shown: a phone photo stored on its side (EXIF orientation), a HEIC with a rotation, a portrait phone video with a rotation matrix all report the upright size |
| `duration_ms` | a video's length in milliseconds |
| `uploaded_at` | when it was uploaded, UTC |

`path_hash` (one row per path, compared byte for byte) and `file_mtime` (so a
file changed in place is described again) are bookkeeping.

**What it can measure.** Everything is read from the files' own headers, in
PHP, with no ffmpeg or other program — KSWEB has none. JPEG, PNG, GIF, WebP,
BMP and TIFF through `getimagesize()`; HEIC, HEIF and AVIF, MP4, M4V, MOV,
3GP, fragmented MP4 (OBS, browser recordings), WebM, MKV and AVI by small
readers in `src/Services/Media/`; SVG from its root element. A probe reads a
few kilobytes and never more than 1 MB, whatever a file claims about itself.
MPEG-PS (`.mpg`), MPEG-TS (`.ts`, `.mts`, `.m2ts`) and Ogg are catalogued
without a size or length, as is anything damaged: `NULL`, not a guess. A WebM
recorded live by a browser often states no length at all; it has none here
either.

**Keeping it in step.** Every route that writes, moves or removes a file tells
the catalogue, beside the ledger, share links and favorites: uploads (both
kinds), WebDAV `PUT`, `MOVE` and `DELETE`, rename, move, copy, delete, the
trash (which keeps the rows with the entry, so a restored photo comes back with
its original name and upload date) and background copies and extractions. A
thumbnail is recorded on its row the moment it is kept. A failure is logged
and never fails the operation it was describing.

**Files already uploaded.** `php database/migrate.php` creates the table and
then catalogues every photo and video already in the store. Each gets the name
it was uploaded under and its upload date from the upload ledger
(`file_metadata`), which has both for everything uploaded through CloudHub
since quotas began; a file the ledger never saw — copied straight onto the
disk, say — gets its own name and its modification time. Run again, it only
checks. On a very large store, `php database/migrate.php --skip-media` leaves
it to the background scan instead.

After that, files that arrive behind CloudHub's back are caught by the
background thumbnail scan's **catalogue** phase (the Android app drives it;
see **Thumbnails**), which also drops rows whose file has gone; the scan state
from before this version is begun again, so the first slice after upgrading
covers the whole store. Or all at once:

```bash
php tools/media.php            # describe every photo and video now
php tools/media.php --status   # how many are catalogued
```

**Reading it.** `GET /api/media` returns a page, newest upload first:
`?type=image|video`, `?folder=/Photos` (everything beneath it),
`?limit=` (1–500, default 100) and `?offset=`; the answer has `media`,
`total`, `limit` and `offset`. `?path=/Photos/beach.jpg` or `?id=12` return
one row. Each row is `id`, `filename`, `originalFilename`, `mimeType`,
`mediaType`, `fileSize`, `filePath`, `thumbnailPath`, `width`, `height`,
`durationMs` and `uploadedAt` (ISO 8601, UTC). It is a read, open to every
signed-in account as a folder listing is; the thumbnail itself is still served
by `GET /api/thumbnail?path=`. Until the table exists it answers `503`.

## Favorites

Accounts can star files and find them again in one place. This server provides
the API; the Cloud File Hub Android app puts the star in a file's action sheet
and on the photo viewer's and the player's bar, marks starred files with a gold
badge, and lists them on its Favorites screen (All, Photos, Videos, Other). The
contract is the same as Cloudhub-2's, so the app works against either server.

Favorites belong to the account. Nobody else sees them, and a **viewer** can
keep them as freely as an editor: starring is a preference, not a change to a
file, so it is exempt from the write capability (never from CSRF) and works in
read-only mode. Only files can be starred; one account can keep up to 5,000.

A favorite stays pointed at its file. Renaming or moving the file — or a
folder above it, through the API or WebDAV — carries the star along. Deleting
it to the trash keeps the stars with the trash entry (`favorites.json`, beside
the metadata and never listed), so a restore gives them back with their
original dates; deleting permanently, or emptying that entry, drops them, and
a file saved later under the same name does not arrive starred. Deleting an
account deletes its favorites. A file removed behind CloudHub's back, straight
from the disk, is dropped from the list the next time it is read.

| Route | Purpose |
|---|---|
| `GET /api/favorites` | This account's favorites, as listing rows plus `favoritedAt`, newest first, and `limit` |
| `POST /api/favorites` `{"path": …}` | Star a file; starring it again is not an error |
| `DELETE /api/favorites` `{"path": …}` | Unstar it; unstarring what is not starred is not an error |

The folder listing does not say which of its files are starred, on purpose:
`/api/files/list` touches no database, and a gallery fires it beside dozens of
thumbnail requests. Clients read `/api/favorites` once and keep their stars in
step with what they change.

An existing installation needs `php database/migrate.php` to create the
`favorites` table. Until then everything else works as before and
`/api/favorites` answers with an error.

## Trash

Deleting moves an item to a trash inside the storage root; the **Trash**
screen restores it or removes it for good. This is on by default; set
`TRASH_ENABLED=false` to delete permanently instead, and
`TRASH_RETENTION_DAYS` (default 30, `0` to disable expiry) to say how long
items are kept. Expired entries are dropped as later deletions happen.

The trash keeps one directory per deletion, holding the item under its own
name plus a small metadata file recording where it came from, who deleted it
and when. Restore never overwrites: if something has since taken the original
name the item is restored beside it with a suffix, and a parent folder that
was deleted too is recreated. A restored item is charged again to whoever
uploaded it: the trash entry keeps its ledger rows (`attribution.json`, beside
the metadata and never listed), where it used to come back attributed to
nobody — upload, trash, restore stepped round any quota.

The trash lives at `.trash` inside the storage root, so moving a file into it
is always a same-filesystem rename — instant, and impossible to half-finish.
That directory is reserved: it is never listed, never searched, and cannot be
addressed through any file route, so the trash cannot be browsed or emptied
except through `/api/trash`. The same goes for `.uploads` and `.thumbnails`,
and no upload, move or copy can create any of the three at the root either
(`403 That name is reserved`): a file uploaded as `.trash` before anything had
been deleted used to take the trash's place and make every later delete fail,
and a folder moved in as `.thumbnails` vanished from every listing and quota.
Bulk ZIP downloads leave them out too. Listing the trash needs only read access;
restoring and purging need write access, like any other change to the store.

## Accounts and roles

Administrators manage accounts from the **Users** screen: create and delete
them, set the role, enable and disable them, and reset a password. Every
signed-in user can change their own password from **Security** → **Change
password**, which requires their current one. (The header button was called
**Password** before two-step verification gave it a second section.)

| Role | Can |
|---|---|
| `viewer` | Browse, preview and download (including bulk ZIP) |
| `editor` | Also upload, rename, move, delete and create share links |

A share link hands a file to anyone who holds it, without an account, so
creating and revoking one needs the `editor` role: `POST /api/shares/create`
answers a viewer with `403`. (This table used to list share links under
`viewer`; the server has always required `editor`.)
| `admin` | Also manage storage servers and accounts, and read the audit trail |

The API behind the screen is `/api/users` (administrator-only) plus
`POST /api/users/me/password` (any signed-in user). Password hashes are never
returned by any of them.

Storage-server configuration is administrator-only as well. `GET
/api/servers/active`, which any signed-in account may call, returns each
active server's id, name, type and flags; it used to return the whole
configuration — hosts, accounts, paths and the HTTP adapter's request
headers, bearer tokens included — to viewers. Administrators see the
configuration with every credential-like field masked (`password`,
`passphrase`, `apiKey`, `privateKey`, `headers`, anything named like a token
or secret), and a masked value sent back in a `PUT` keeps the stored one.

Every request that is not a read — anything but `GET`, `HEAD`, `OPTIONS` and
WebDAV's `PROPFIND` — needs the CSRF token and the `editor` role, WebDAV's
`MKCOL` and `MOVE` included. The guard used to list `POST`, `PUT`, `PATCH` and
`DELETE`, so a viewer could create folders and move any file over another.

Guards that cannot be bypassed by editing the page: you cannot delete your own
account, you cannot remove your own administrator access, and the last enabled
administrator cannot be disabled, demoted or deleted — otherwise nobody could
reach these settings again.

Role and enabled changes reach a signed-in user's existing session within a
minute; disabling an account ends its session rather than waiting for a sign
out. The check is throttled to roughly one query per user per minute so that a
gallery's worth of thumbnail requests does not each incur one.

Passwords are stored using PHP-compatible password hashes and are re-hashed to
the preferred algorithm on the next successful login. The browser no longer
receives a `WWW-Authenticate` header, so native Basic Auth popups are not used.

## Two-step verification by email

Any account can add a second step to signing in: after the password, a
six-digit code emailed to an address its owner has proven. It is off for every
account until its owner turns it on, and nothing about signing in changes for
accounts that leave it off. SECURITY.md has the threat model and what email
does not protect against.

**For a person.** **Security** → **Two-step verification** → **Turn on**: enter
the email address for codes and the current password; type the code that
arrives (it is valid for 5 minutes; **Send a new code** works after a minute).
Ten recovery codes are then shown once — copy or download them. From then on
signing in asks for the emailed code; **Use a recovery code instead** is the
way in without the mailbox. The same panel changes the address, turns it off
and makes new recovery codes.

| Change | Asks for |
|---|---|
| Turn on | password + code emailed to the new address |
| Change email | password + code emailed to the new address, and first a code from the current one (or a recovery code) unless this session proved it in the last 10 minutes — signing in counts |
| Turn off | password + code from the current address, or a recovery code |
| New recovery codes | password + code from the current address, or a recovery code |

The old address is emailed when the address changes or two-step verification
is turned off, so a change nobody asked for does not go unnoticed.

**Lost access to the mailbox.** Sign in with a recovery code, then **Change
email**: having just signed in, only the new address's code is asked for.
Without recovery codes either, an administrator resets it from the **Users**
screen (**Reset two-step**, which asks for the administrator's own password, is
audited, and emails the owner); the account then signs in with its password
until its owner turns it on again. An administrator cannot reset their own
this way — it would bypass the mailbox — so for the only administrator, the
server's operator runs:

```bash
php tools/reset-two-factor.php <username>
```

**Codes and limits.** Codes are six digits from `random_int()`, single-use, and
valid for `TWO_FACTOR_CODE_TTL_SECONDS` (300). A code is kept only in the
session that asked for it, as a salted hash — never in the database, so a copy
of the database (a backup, a phpMyAdmin left open) holds nothing that turns
into a live code. Each sign-in has its own: signing in on a second device does
not stop a code already sent to the first, and no session can use another's.
Each code survives `TWO_FACTOR_MAX_ATTEMPTS` wrong guesses; asking for another
replaces it and waits `TWO_FACTOR_RESEND_SECONDS` (60).

The hourly limits are kept in the database, per account and per client
address, so opening new sessions does not reset them. Per hour, at most
`TWO_FACTOR_EMAIL_PER_HOUR` code emails go to one account and to one address,
`TWO_FACTOR_EMAIL_IP_PER_HOUR` from one client address, and after
`TWO_FACTOR_FAILURES_PER_HOUR` wrong codes (or recovery codes) for one account
— `TWO_FACTOR_IP_FAILURES_PER_HOUR` from one client address — verification is
refused until the hour has passed. Recovery codes are 16 characters (79 random
bits), stored as SHA-256, and each works once.

**Sessions.** A correct password for such an account gives the session a new
ID and CSRF token and remembers which account is waiting — but no signed-in
user, so every route, WebDAV included, answers it `401` exactly as it answers
someone signed out. Only the code signs it in, with another new ID. The wait
lasts 15 minutes. When an account turns two-step verification on, its other
sessions that only ever proved the password — another browser, or the Android
app — are signed out within a minute; the session that turned it on carries on.
CloudHub has no remember-me or self-service password reset that could go
round the code.

**What the server needs.**

1. `php database/migrate.php` — adds two nullable columns to `users`
   (`two_factor_email`, `two_factor_enabled_at`), the table
   `two_factor_recovery_codes`, and the `email_*` values of
   `login_attempts.scope`. No account data is deleted, and every account
   starts with it off. (A database set up by an earlier version also has
   `two_factor_challenges`, where codes used to wait; nothing uses it now, and
   `migrate.php` says it can be dropped.) Until it has run, sign-in works
   exactly as before and the settings panel says the database needs updating.
   Without a PHP command line (phpMyAdmin or Adminer only), run
   `database/migrations/20261009_two_factor_email.sql` against the CloudHub
   database instead: the same changes as plain SQL, and safe to run again.
   Both work on a database that never had two-step verification and on one set
   up for the earlier text-message codes (see **Coming from text-message
   codes** below).
2. An SMTP server in `.env` (examples in `.env.example`). No `SMTP_HOST`: nobody
   can turn two-step verification on.

   | Setting | |
   |---|---|
   | `SMTP_HOST` | the provider's SMTP server, a host name only (no `smtp://`, no port) |
   | `SMTP_PORT`, `SMTP_ENCRYPTION` | `587` + `tls` (STARTTLS, the usual), or `465` + `ssl`; `none` only for a relay on this machine or the local network |
   | `SMTP_USERNAME`, `SMTP_PASSWORD` | the mailbox's login — for Gmail an **app password**, not the account password |
   | `MAIL_FROM_ADDRESS` | the sender; the provider must allow sending as it |
   | `MAIL_FROM_NAME` | the sender's name, also used in each message (default `CloudHub`) |
   | `SMTP_TIMEOUT_SECONDS` | how long to wait for the server (default 10) |
   | `SMTP_CA_FILE` | a CA bundle, for a PHP without one (Android/KSWEB) |

   `TWO_FACTOR_SECRET`, which earlier versions asked for, is no longer read:
   codes stay out of the database, so there is nothing for it to protect.
   Remove it from `.env` whenever convenient.

   For example, Gmail (needs 2-Step Verification on the Google account, then
   an app password from *Google Account → Security → App passwords*):

   ```ini
   SMTP_HOST=smtp.gmail.com
   SMTP_PORT=587
   SMTP_ENCRYPTION=tls
   SMTP_USERNAME=you@gmail.com
   SMTP_PASSWORD=abcdefghijklmnop
   MAIL_FROM_ADDRESS=you@gmail.com
   ```

   Other providers take the same settings with their own host, from their
   SMTP settings page; a transactional service (Brevo, Mailgun, Postmark,
   Amazon SES…) works with the SMTP credentials it issues. CloudHub signs in
   with a username and password (AUTH PLAIN or LOGIN), so a provider that only
   allows OAuth for SMTP cannot be used. A domain of your own needs SPF and
   DKIM set up for the sender, or codes land in spam. Quotes and spaces around
   a value are removed when `.env` is read, so a password that begins or ends
   with a quote character or a space arrives changed (the log then says
   `AUTH refused (535)`): have the provider issue another.

   Certificates are always verified against `SMTP_HOST`. On Android/KSWEB,
   whose PHP often has no CA bundle, download one (for example curl's
   `cacert.pem`) and point `SMTP_CA_FILE` at it; otherwise every email fails
   with *"TLS with … failed"* in the log.

   **Trying it locally**: run a mail catcher such as Mailpit and point CloudHub
   at it — `SMTP_HOST=127.0.0.1`, `SMTP_PORT=1025`, `SMTP_ENCRYPTION=none`, no
   username — then read the codes in its web page. There is deliberately no
   mode that writes codes to a log file.

   Settings that are given but cannot work — no sender address, a URL in
   `SMTP_HOST`, port 465 with `tls`, unencrypted SMTP to the internet, a CA file
   that cannot be read — are logged once to `logs/php-error.log`, as
   `[mail] …` naming the setting at fault (never its value), and treated as no
   mail server: the web page then says *"no mail server is set up on this
   server"*. That never opens a way round the code: accounts that have it on
   can then only finish signing in with a recovery code. The same holds when
   the server is down, slow or refuses the message; the person is told the
   email could not be sent and can try again or use a recovery code, and the
   log says which step failed (`two-step code not sent: smtp: …`).

   An administrator does not have to read the log: **Security** →
   **Two-step verification** says the same, as *Server setting: …* (the API
   answers it as `mailProblem`, to administrators only). It also catches a
   setting written twice in `.env` — only the first line counts, so a section
   pasted in below the one it was meant to replace leaves the old, empty
   `SMTP_HOST` in charge. When a code cannot be sent, an administrator's
   message also names the mail server's step and status (for example `AUTH
   refused (535)`, with a reminder that Gmail needs an app password).

**Coming from text-message codes.** The update removes the SMS gateway
settings (`SMS_*`, `TWILIO_*` — delete them from `.env`) and code. An account
that had text-message codes on keeps two-step verification on, but has no
address yet: it signs in with a recovery code, then adds one under **Security**
(**Add email**), asking only for that address's code. Without recovery codes,
reset it as above. `migrate.php` says how many such accounts there are.
`users.two_factor_phone` is kept, unused, so nothing is deleted; SECURITY.md
has the statement to drop it once you are done.

**API.** The web app uses these; another client can too.

| Route | |
|---|---|
| `POST /api/auth/login` | unchanged for accounts without it. For one with it: `401` `TWO_FACTOR_REQUIRED`, with `twoFactor` (`method: "email"`, `emailHint`, `codeLength`, `emailAvailable`, `codeSent`, `resendIn`, `expiresIn`) and a fresh `csrfToken`. No email is sent yet |
| `POST /api/auth/two-factor/send` | email a code; `429` with `Retry-After` while waiting, `503` when no email can be sent, `409` `TWO_FACTOR_NO_EMAIL` for an account with no address |
| `POST /api/auth/two-factor/verify` | `{"code"}` or `{"recoveryCode"}`; the usual sign-in answer on success |
| `POST /api/auth/two-factor/cancel` | give up the sign-in |
| `GET /api/auth/status` | also carries `twoFactor` while a sign-in waits for its code |
| `GET /api/users/me/two-factor` | the caller's settings: `enabled`, `emailHint`, `recoveryCodesLeft`, `available`, `emailAvailable`, … |
| `POST /api/users/me/two-factor/start` | `{"action": "email" \| "disable" \| "recovery", "currentPassword", "email"?, "method"?: "recovery"}` |
| `POST /api/users/me/two-factor/confirm` | `{"code"}`, or `{"recoveryCode"}` for the current address; a change of address may answer `"done": false` and ask for the new address's code next |
| `POST /api/users/me/two-factor/resend`, `…/cancel` | |
| `DELETE /api/users/{id}/two-factor` | administrator reset, `{"currentPassword"}` |

The `/api/auth/two-factor/*` routes check CSRF themselves; the others sit behind
the same guard as every other route. Refusals carry stable codes —
`TWO_FACTOR_CODE_INVALID` (with `attemptsLeft`), `TWO_FACTOR_CODE_EXPIRED`,
`TWO_FACTOR_LOCKED`, `TWO_FACTOR_RESEND_COOLDOWN`, `TWO_FACTOR_EMAIL_LIMIT`,
`EMAIL_UNAVAILABLE`, `EMAIL_REJECTED`, `EMAIL_NOT_CONFIGURED`, … — and answers
show at most a masked address (`k•••@example.com`). The Users list
(`GET /api/users`) gains `twoFactorEnabled`, never an address.

**The Android app** (Cloudhub-2) was built for the text-message codes, up to
and including 4.7. It can finish a sign-in — after a right password it asks
the server to send the code and checks it, or a recovery code — but speaks of
a texted code and a phone number ending in "••". Its **Settings** → **Two-step
verification** screen cannot manage email codes: it asks for a phone number
and reports that the server cannot send text messages. Turn it on, change the
address and make new recovery codes from the web app. Version 4.2 and earlier
show the server's message — *"This account uses two-step verification…"* —
instead of signing in, and cost no email.

## Storage and quotas

Administrators get a **Storage** screen: what the store holds, how much of the
disk is free, what is reclaimable from the trash, a breakdown by folder and by
kind of file, the largest files, and how much each account has uploaded.

Measuring means walking the whole tree, so the figure is deliberately not
recomputed per request: it is cached for `USAGE_CACHE_SECONDS` (default 300),
the screen says how old it is, and **Recalculate** forces a fresh measurement.
The cache lives outside the storage root, so it is neither listed, searched,
nor counted in the number it holds. Bounding the walk was rejected — a
dashboard that stops counting early reports a number that is simply wrong.

Two optional limits, both `0` (unlimited) by default, checked on every way
bytes arrive — `POST /api/uploads/init` before a single byte is staged and
again at `POST /api/uploads/complete` (bytes still being staged count against
nobody, so uploads started side by side each passed the first check and all
landed), and likewise a copy, a WebDAV `PUT` and the legacy multipart upload:

| Setting | Caps |
|---|---|
| `STORAGE_LIMIT_GB` | the whole file store, measured from disk |
| `USER_QUOTA_GB` | what one account has uploaded |

Refusals come back as `507 INSUFFICIENT_STORAGE` and say where the caller
stands (`You have used 4.1 GB of your 5 GB quota`) — 5xx messages are
otherwise hidden, but a caller cannot act on what they are not told. The same
goes for `503 NOT_AVAILABLE`, which says what the server is missing (PHP's GD
or zip extension, a database update) and how to add it.

### What the per-account figure counts

The per-user quota needs to know who uploaded what, and nothing recorded that:
`file_metadata` was declared in `schema.sql` from the beginning and referenced
by no PHP at all. It is now an upload ledger, with an added nullable
`uploaded_by` column (`php database/migrate.php` adds it to an existing
installation).

It counts **bytes an account uploaded through CloudHub that are still on
disk**, by any route — the resumable upload, the multipart upload and WebDAV
`PUT`. Moves, renames, copies, deletes, trashing and restores all keep it in
step: trashing frees the quota, and a restore charges the uploader again. Files
that predate the feature, or that arrive by a change made directly on disk, are
unattributed: they count towards `STORAGE_LIMIT_GB` but towards nobody's
personal quota. A periodic sweep drops
rows whose file has since disappeared, so the ledger converges instead of
requiring every write in the system to remember it.

A copy is charged to whoever made it, not to the original uploader — a quota
avoided by uploading one file and copying it a hundred times is not a quota.

Every ledger operation fails open. A bookkeeping problem means "the quota does
not bind", never "a legitimate upload is refused".

## Upgrading an older Cloud File Hub database (v5)

Do not re-import `schema.sql` over an existing installation. Copy your existing `.env` into this release, back up the database, then run:

```bash
php database/migrate.php
```

The migration creates missing tables/columns/indexes without deleting existing
rows, and creates a local storage server only when there are no storage-server
rows. It covers every schema change through Phase 8 — including the
`login_attempts` and `security_events` tables and the `users.role` column — so
the files in `database/migrations/` do not need to be applied separately. An
existing account named `admin` is promoted to the `admin` role the first time
the role column is added.

The migration creates no user accounts. If the database has none, create one
with `php tools/create-admin.php admin`.


## Portable routing fix (v6)

The UI and API now use the root `index.php` front controller with a `route` query parameter. This means a subdirectory install such as `/Cloud-File-Hub-PHP/` works even when URL rewriting is unavailable, including PHP's built-in server started from a parent directory. Apache clean URLs remain supported by `.htaccess`.

From the project directory, use `php -S 0.0.0.0:8000 router.php`. Prefer it over a
bare `php -S 0.0.0.0:8000` from the parent directory: the built-in server does not
read `.htaccess`, so only `router.php` applies the rules that keep `.env`, `config/`,
`src/` and `database/` from being served.

## Upload system

The file manager uses an in-application upload dialog rather than opening a hidden file input directly. The dialog shows the current target directory, selected files and sizes, configured limits, upload progress, transferred bytes, and explicit success/error states.

Upload progress is implemented with `XMLHttpRequest` because its `upload.onprogress` event exposes bytes transferred while the request body is being sent. Authentication remains session-based and the request includes the application's CSRF token. After a successful upload the current directory is refreshed automatically.

Both layers validate uploads. Browser-side checks provide immediate feedback for `MAX_UPLOAD_FILES` and `MAX_UPLOAD_MB`; `public/index.php` repeats those checks and handles PHP's native `UPLOAD_ERR_*` conditions. Server validation is authoritative. The effective PHP configuration (`upload_max_filesize` and `post_max_size`) must be large enough for the limits configured in `.env`.

Relevant files:

- `views/pages/app.php` — upload dialog markup and configured limit values.
- `public/assets/js/app.js` — selection validation, progress events, status messages, cancellation, and directory refresh.
- `public/assets/css/app.css` — responsive dialog, progress, and success/error presentation.
- `public/index.php` — upload endpoint and server-side validation/error translation.


## Navigation URL handling

Application page links use the installation base directory rather than exposing
`index.php` in the browser URL. For example, a subdirectory installation uses
`/Cloud-File-Hub-PHP/` for Files and query-string routes for other application
pages. The front controller remains an internal implementation detail.

Legacy requests to `/index.php` and `/public/index.php` are normalized to the
Files route for compatibility with cached links and older package versions.
API requests continue to use the portable `route` query parameter so the
application works when installed in a subdirectory without clean-URL rewriting.


## Integrated file previews

The Files view now includes an authenticated preview dialog.

Supported inline previews:

- Images: JPEG, PNG, GIF, WebP, BMP and AVIF where supported by the browser. SVG
  is fetched as text and drawn through an `<img>` from a Blob, where nothing in
  it can run.
- Video: MP4, WebM, OGV, MOV and M4V where the browser has a compatible codec; thumbnails are generated client-side without FFmpeg.
- Audio: MP3, WAV, OGG, M4A, AAC and FLAC where browser codec support is available.
- PDF: embedded using the browser PDF viewer.
- Text/source: common text, web, PHP, SQL, configuration and source-code extensions.

The `/api/files/preview` endpoint uses the same authenticated filesystem
sanitisation as downloads and only permits MIME types suitable for inline
display. Text and source files — JSON, XML, HTML, SVG, scripts, configuration
— are served as `text/plain` with `nosniff`, so markup previews as its source
and can never execute on this origin. The dialog asks for the first 512 KB with
a `Range` header and says when a file was cut short, rather than downloading a
multi-gigabyte log to show its start.

Downloads are handed to the browser's own download manager, which streams them
to disk; the page used to read the whole file into memory first. A `HEAD`
request goes first, so a missing file is reported rather than saved as a file
holding an error, and names outside ASCII travel in `filename*`.

Bulk ZIP downloads store photos, video, audio and archives as they are and
deflate only what compresses; deflating 100 MB of video again took 2.2–3.0 s
against 0.1–0.9 s for the same size.

## File names

File names are bytes on Linux, and one written on a Latin-1 system — an old
archive unpacked, a Samba share, a WebDAV client — is not valid UTF-8 and has
no JSON form. Such a name no longer breaks its folder: it lists with `�` in
place of the bytes it cannot show (it used to turn the whole folder's listing
into a 500). Moving one to the trash is refused with `422` and the file stays
where it is — it used to be moved with an empty `meta.json`, after which it
was unlisted, unrestorable and never purged. Rename it over WebDAV, or on the
disk, first. CloudHub itself no longer creates such names: uploads, new
folders, renames and WebDAV targets must be valid UTF-8 (`400`).

A WebDAV `PUT` whose body ends before its `Content-Length` — a client that
disconnected mid-upload — is discarded with `400` rather than committed over
the file it was replacing.

Existing image thumbnails continue to use the on-disk thumbnail cache. Full
media is loaded only after the user requests a preview.


## Checking what the storage can do

When uploads are slow, or a deployment cannot write where it expects to, the
answer is usually in what the filesystem underneath actually does. Two ways to
ask, both producing the same report:

```text
php tools/storage-check.php          facts only
php tools/storage-check.php 32       and measure 32 MB of throughput
```

```text
GET /api/system/storage              facts only, administrator-only
GET /api/system/storage?measure=1&mb=16
```

It reports, for ROOT_DIR, the upload staging directory, the thumbnail cache and
`logs/`: whether PHP can genuinely create and remove files there (a real probe,
not `is_writable()`, which Android shared storage answers unreliably), for the
thumbnail cache whether a file's modification time can be set (a kept thumbnail
is matched to its photo by it: see **Thumbnails**), how many entries each holds, the PHP version and SAPI, the request-size limits with a
warning when one sits at or below the chunk size, the deployed commit, and
whether finishing an upload is an instant rename or a whole-file copy.

**Prefer the endpoint on Android.** A KSWEB install may not expose PHP CLI at
all, and where a shell is available it is often a different PHP — Termux, for
instance — which would report its own `php.ini`, user and permissions rather
than the ones actually serving uploads.

The endpoint is administrator-only and reports directory entry counts, never
filenames. `?measure=1` writes and reads a probe file, so it is opt-in and `mb`
is capped; without it the call is cheap.

It also says whether the application cache is on and actually working — by
writing and reading back a probe entry — and why not, if it is not. A cache
that has switched itself off only makes things slow, so nothing else would
ever tell you.

## Caching

Opening a folder and loading Favorites each cost one `stat()` per entry, as
searching did until its walk was rewritten (see **Moving, copying and
searching**). On a server disk that is nothing; on Android's FUSE-backed
shared storage it is most of the response time. CloudHub bundles
[phpFastCache](https://www.phpfastcache.com) 9.2 in `vendor/` — nothing to
install on the phone — and uses it for exactly those three answers, and only
when producing one was slow.

Measured over HTTP on a FUSE mount with the kernel's attribute cache off (the
worst case), OPcache on; the folder and Favorites rows on a 13,200-file tree,
the search rows on a 44,000-file tree laid out like a phone's shared storage
(DCIM, WhatsApp's media under `Android/media`, Download, Music, …):

| | before | after, first request | after, repeated |
|---|---|---|---|
| open a 3,200-file folder | 1,375 ms | 1,269 ms | 7 ms |
| search a 44,000-file phone storage | 10,228 ms, and only 20,000 entries searched | 811 ms, all of it | 230 ms |
| type "belasting" into that search, 7 queries | 67,291 ms | 2,164 ms | 1,703 ms |
| Favorites, 500 of them | 449 ms | 536 ms | 5 ms |
| `/api/storage/me` | 511 ms | — | 3 ms |

On a local disk the same routes take 2–25 ms, nothing is slow enough to be
kept, and the timings are unchanged — except search, whose new walk covers
that 44,000-file tree in 33 ms where the old one took 59 ms for 20,000. Without OPcache, loading phpFastCache adds
about 4 ms to a request that reads an entry — and nothing to one that cannot
have one.

**What a cached answer is checked against before it is used again:**

| | checked against | can lag by |
|---|---|---|
| folder listing | the folder's mtime and ctime, so a file added, removed or renamed — by anyone — misses at once; the cache *generation*, which every request that may change the store retires as it finishes, so anything done through CloudHub shows at once; `CACHE_TTL_SECONDS` | a file another program rewrites in place keeps its old size and time for up to the TTL |
| search | a record of each folder walked, each re-proven against the disk on every use, so a change costs that folder alone; result rows are always read fresh | nothing: the same answer as uncached |
| Favorites | the account's stored paths, the generation, the TTL | a favorite deleted by another program is listed for up to the TTL |

A folder's times only vouch for it once they are a few seconds old — a second
change within the same timestamp tick would not move them — so a folder that
has only just changed is never cached, and read again by a search every time
until it settles. Typing into the search box sends one query per pause; from
the second on, each replays the record, which is shared by searches from every
folder, and a search that stopped early leaves a record the next one carries
on from.

The storage ledger's backstop sweep, which re-checks up to 500 recorded files,
now runs at most every 30 seconds from `/api/storage/me` and upload checks
rather than on every call; CloudHub's own deletions still leave the ledger at
once, so this can only keep a file removed behind CloudHub's back counted a
little longer. The admin dashboard and restores still sweep every time.

| Setting | Default | |
|---|---|---|
| `CACHE_DRIVER` | `files` | `files`, `apcu`, `redis`, or `none` to turn it all off — including the sweep throttle, which restores the previous behaviour exactly |
| `CACHE_PATH` | `storage/.cache/phpfastcache` | where entries, and the generation token, are kept |
| `CACHE_TTL_SECONDS` | `30` | the lag above; `0` stops caching listings and Favorites |
| `CACHE_MIN_COMPUTE_MS` | `50` | answers quicker than this are never kept |
| `CACHE_REDIS_HOST`, `_PORT`, `_PASSWORD`, `_DATABASE` | `127.0.0.1`, `6379`, empty, `0` | only for `redis`; give CloudHub a database of its own |

**Security.** phpFastCache reads entries back with `unserialize()`, so anyone
who can write into the cache directory can run code as the web server. The
cache refuses — and the storage report says so — a `CACHE_PATH` inside
`ROOT_DIR`, where account holders upload, or inside `public/`. The default is
outside both and, like `vendor/` and `composer.json`/`composer.lock`, denied by
`.htaccess` and `router.php` in the project-root layout. A custom path must stay
out of every web root and away from other local accounts. The directory is not
named after the `Host` header (phpFastCache's default, which lets any client
make it create directories), never falls back to the shared temp directory,
and entries are written to a temporary file and renamed into place.

**Failure.** Every cache operation is best effort. A missing `vendor/`, an
unwritable path, a damaged entry or an unreachable Redis is logged once and
the request carries on uncached. The generation token and stamps are files, so
the cache is for a single host.

**Updating phpFastCache:** `composer update phpfastcache/phpfastcache --no-dev
--prefer-dist`, keep each package's `lib/` or `src/`, its `composer.json` and its
licence, and commit `vendor/`. `tests/phase46_cache_test.php` checks that
`vendor/` holds exactly what `composer.lock` pins, and no tests or `.git`.

## Duplicate finder

Finds photos and videos that are stored more than once. Matches are
**byte-identical only**: a match is never a judgement call, so deleting one copy
cannot lose a file that was merely similar. A resized or re-encoded copy is a
different file and is not reported, and perceptual matching is not possible for
video in this application at all, which has no server-side decoder and extracts
video frames in the browser.

Almost none of the work happens. Files are grouped by exact byte size first,
then by a hash of their first and last 64 KB, and only what survives both is
read in full. Measured on 440 files across 92.5 MB, size grouping alone
discarded 356 of them before a single byte was read.

### Protocol

Scanning is a poll loop, because hashing a media library does not finish inside
one request on a phone:

1. `POST /api/duplicates/scan` with `{"path": "/", "restart": true}` starts a
   scan and does one bounded slice of the work.
2. `POST /api/duplicates/scan` with `{"path": "/"}` continues it. Repeat while
   the response has `"done": false`.
3. `GET /api/duplicates/scan` returns the last result without doing any work.
4. `DELETE /api/duplicates/scan` discards the saved scan state.

The web app no longer drives this loop: it queues a `duplicates` background
task (see **Background tasks**), which runs the same scan to the end on the
server and finishes with the browser closed; the page reads its progress with
`GET`. While such a task is queued or running, `POST` and `DELETE` answer
**409**, because the scan state is one per installation and two drivers would
overwrite each other's progress.

Each slice runs for `DUPLICATE_SCAN_SECONDS` and returns:

```json
{
  "path": "/", "done": false, "truncated": false,
  "scanned": 440, "candidates": 84, "hashed": 120, "computed": 118, "toHash": 164,
  "duplicateFiles": 40, "reclaimable": 8798208,
  "startedAt": "2026-09-02T14:57:54+00:00", "finishedAt": null,
  "groups": [
    { "bytes": 220000, "count": 2, "reclaimable": 220000,
      "files": [ { "path": "/Photos/p1.jpg", "bytes": 220000, "mtime": 1788360664 } ] }
  ]
}
```

`scanned` counts media files walked and `candidates` how many shared a size with
another file; `hashed` is progress through those and `computed` how many digests
were actually calculated rather than reused from cache, so a re-scan of an
unchanged library reports `computed: 0`. `reclaimable` is what deleting the
extra copies would free — group size × (copies − 1), never × copies.
`truncated` is true when the walk hit `DUPLICATE_MAX_FILES`, so a client can say
the result is partial rather than quietly under-reporting.

Digests are cached by path, size and mtime. A cached digest is only reused when
the file is strictly older than the moment it was hashed, because mtime has
one-second granularity and a file rewritten in the same second would otherwise
keep a stale digest — which in this feature means reporting two files as
identical when they are not. No mtime-keyed cache can detect a write that
preserves the timestamp; deleting `storage/.cache/duplicate-hashes.json` forces
a full re-read.

### Permissions

Reading a finished scan needs only read access. **Starting one requires an
editor account**, because a scan walks the whole store and reads files — the
same on-demand expense `/api/storage/me` declines to hand every account. A
viewer can therefore see what a scan found but cannot trigger one.

### Deleting duplicates

There is no bulk-delete endpoint. Clients call the ordinary
`DELETE /api/files/delete` once per file, which moves each to the trash, honours
`ALLOW_DELETE`, forgets the ledger row and writes the audit entry. Keeping one
copy per group is a client-side affordance and the server does not enforce it:
deleting every copy is something the file list already allows, so the scan adds
no capability that did not exist.

### Other clients

The endpoints are plain JSON with no browser-specific behaviour, and the
Android build (`TippieNL/Cloudhub-2`) already has what it needs to call them:
its OkHttp client keeps the session cookie jar and sends `X-CSRF-Token` on
mutating requests. Authenticate with `POST /api/auth/login`, which returns
`csrfToken` and sets the session cookie; `GET /api/auth/status` returns the
token again for a restored session. A native client does not send
`Sec-Fetch-Site: cross-site`, so the cross-site guard does not apply to it.

`GET /api/files/config` publishes `duplicateMinBytes`, `duplicateScanSeconds`
and `duplicateMaxFiles` alongside the upload limits, so a client reads them from
the server rather than keeping its own copy of the defaults.

### Relevant environment settings

```ini
DUPLICATE_MIN_BYTES=1024
DUPLICATE_SCAN_SECONDS=8
DUPLICATE_MAX_FILES=50000
```

Files below `DUPLICATE_MIN_BYTES` are skipped: every empty file is identical to
every other one, which would otherwise produce a single enormous and useless
group.


## Background tasks

Long file operations run on the server as tasks, so nothing depends on a
browser request staying open. The Tasks page lists them with status, progress,
the item being worked on, times, errors and results, and offers Cancel, Retry,
Remove and Download; the header shows how many are running.

| Task         | Started from                                                  | Needs   |
|--------------|---------------------------------------------------------------|---------|
| `copy`       | Copy to… on a large selection (the copy route decides)         | editor  |
| `archive`    | Download as ZIP, or a large Download selected (`download`)     | viewer  |
| `archive`    | Compress to ZIP (`save`: the ZIP is placed in the store)       | editor  |
| `extract`    | Extract here on a `.zip`                                       | editor  |
| `purge`      | Emptying a large trash; deleting a large folder with the trash off | editor |
| `thumbnails` | Make thumbnails on a folder                                    | editor  |
| `thumbnails-rebuild` | Rebuild all thumbnails on the Storage page (see **Rebuilding them all**) | admin |
| `duplicates` | Scan on the Duplicates page                                    | editor  |
| `checksum`   | Checksum (SHA-256) on a file                                   | viewer  |

Small operations stay synchronous. The copy, delete and trash-purge routes only
queue when the client sends `"background": "auto"` *and* the work is larger than
`QUEUE_SYNC_MAX_FILES` / `QUEUE_SYNC_MAX_MB` (or `"background": true`). The
Android app and scripts send neither, so for them nothing changed. Moving is a
rename and never needs a task.

### Running tasks

`php tools/worker.php` claims and runs tasks until it is stopped. Run it as the
**same user as the web server**, so the files it writes are ones the web server
can read and delete, and restart it after changing `.env`: a running worker
keeps the configuration it started with.

```sh
php tools/worker.php            # keep running
php tools/worker.php --once     # run what is queued, then exit (e.g. from cron every minute)
php tools/worker.php --status   # counts per status, and the workers alive
```

A systemd unit is enough to keep it alive:

```ini
[Service]
User=www-data
WorkingDirectory=/var/www/cloudhub
ExecStart=/usr/bin/php tools/worker.php --max-seconds=3600
Restart=always
```

Several workers may run at once, on one machine or several sharing the
database. `SIGTERM`/Ctrl+C lets the task in hand reach its next checkpoint and
go back to the queue; nothing is lost.

With **no worker running** (KSWEB may have no PHP command line), the web server
runs queued tasks itself: the page sends `POST /api/jobs/run`, which answers at
once and then works through the queue in that PHP process
(`QUEUE_RUNNER=auto`). Under PHP-FPM the connection is released before the
work starts; under other servers the answer carries its length and
`Connection: close`, and either way the task carries on if the browser goes
away. Such a runner is still subject to the web server's own limits — PHP-FPM's
`request_terminate_timeout`, for one — which a worker is not; a task cut off
that way is recovered like any other. PHP's built-in development server only
runs tasks this way when started with `PHP_CLI_SERVER_WORKERS` ≥ 2, as it
otherwise answers one request at a time.

### What keeps it correct

- **Claiming** is a compare-and-set on the row, so two workers never run one
  task, and everything a worker writes afterwards names its claim token: a
  worker that stalled long enough to lose its task cannot overwrite the new
  owner's progress or verdict.
- **Recovery.** A task whose worker has died on this machine (its process is
  gone) goes back to the queue within about ten seconds; one whose heartbeat has
  been silent for `QUEUE_STALE_SECONDS` goes back from anywhere. After
  `QUEUE_MAX_ATTEMPTS` it fails with a message instead of crashing workers in a
  loop.
- **Nothing half-done is ever visible.** Copies, extractions and saved archives
  are built in `ROOT_DIR/.jobs/<task>/attempt-<n>/` and moved into place with
  one `rename()`. A cancel, a failure or a killed worker leaves nothing in the
  store; the staging is removed. A copy remembers which items it has placed, so
  a retry or the next attempt after a crash only copies the rest.
- **Deleting for good** moves the items into the task's folder first — instant,
  and the items are out of every listing, search and restore — and the task
  deletes them afterwards. Such a task cannot be cancelled.
- **Ownership and roles are checked twice**: when a task is queued and again
  when it runs. An account demoted, disabled or deleted in between gets a failed
  task, not the write. Store-changing tasks are refused while `READ_ONLY` is on.

### Security

- Task routes need a session and, except `GET`, the CSRF token. Each task type
  declares the role it needs; checksums and archives to download are reads,
  everything else is a write.
- Every route is scoped to the caller's own tasks. A task id is 32 hex
  characters or it names nothing, and someone else's task answers **404**,
  never 403, so ids cannot be probed.
- Only registered task types can be queued, and `purge` only by the routes that
  prepare it. Parameters are validated into canonical paths through the same
  `FileService` checks every route uses — traversal, absolute paths, symlinks
  and CloudHub's own folders are refused — and resolved again when the task
  runs. No shell command is ever run; archives use `ZipArchive`.
- **Extraction** refuses the whole archive if any entry has an absolute path, a
  drive letter, a `..` component, a control character or a name that is not
  UTF-8, or is encrypted. Symbolic links, devices and pipes are skipped. The
  declared size must fit `QUEUE_EXTRACT_MAX_FILES`, `QUEUE_EXTRACT_MAX_GB`, the
  quota and the free disk, and an entry that produces more bytes than it
  declares stops the extraction.
- An account may have `QUEUE_MAX_ACTIVE_PER_USER` tasks queued or running, and
  three archives waiting to be downloaded.
- `.jobs` is reserved at the storage root like `.trash` and `.uploads`. A folder
  called `.jobs` that already exists there is hidden from then on — rename it
  before upgrading.

### API

```
GET    /api/jobs                  this account's tasks; ?active=1 for unfinished only
POST   /api/jobs                  {"type": "checksum", "params": {"paths": ["/a.iso"]}}
GET    /api/jobs/{id}             one task
POST   /api/jobs/{id}/cancel      at once if queued; at its next checkpoint if running
POST   /api/jobs/{id}/retry       a failed or cancelled task; a copy carries on
DELETE /api/jobs/{id}             forget a finished task, and its download
GET    /api/jobs/{id}/download    a finished archive (Range supported)
POST   /api/jobs/clear            forget every finished task
POST   /api/jobs/run              run queued tasks here when no worker does
```

`GET /api/jobs` also reports `runner`: `cli` when a worker is running,
`inline` when the web server will run tasks, `none` when they wait for a
worker. A task never shows its claim, its worker, its stored parameters or its
saved state.

### Relevant environment settings

```ini
QUEUE_RUNNER=auto              # auto | worker | inline
QUEUE_RETENTION_HOURS=24       # finished tasks and their downloads are then removed
QUEUE_MAX_ACTIVE_PER_USER=10
QUEUE_STALE_SECONDS=120
QUEUE_MAX_ATTEMPTS=3
QUEUE_SYNC_MAX_FILES=200       # "background": "auto" queues above these
QUEUE_SYNC_MAX_MB=256
QUEUE_EXTRACT_MAX_FILES=20000
QUEUE_EXTRACT_MAX_GB=20
```

### Adding a task type

Write a class implementing `CloudHub\Services\Jobs\JobType` (extending
`BaseJobType` gives safe defaults and the path checks), register it in
`JobTypes::standard()`, and call `$ctx->checkpoint()` between files and chunks.
The queue, the worker, the API and the Tasks page need nothing else.


## Resumable large-file uploads

Cloud File Hub now uploads files in configurable chunks rather than one large
`multipart/form-data` request. The default application limits are **5 GB per
file** (`MAX_UPLOAD_MB=5120`) and **150 files per batch**
(`MAX_UPLOAD_FILES=150`, where `0` means no limit); the default chunk size is
8 MB.

The protocol is:

1. `POST /api/uploads/init` creates or resumes a staging session.
2. `PUT /api/uploads/chunk` sends one raw chunk at the server-confirmed offset.
3. `GET /api/uploads/status` returns the confirmed byte offset for recovery.
4. `POST /api/uploads/complete` validates the byte count and moves the staged
   file into its destination.
5. `DELETE /api/uploads/cancel` removes an explicitly cancelled staging upload.

Transient chunk failures are retried with exponential backoff. Before a retry,
the browser re-queries the server offset, so a lost HTTP response does not cause
the same bytes to be appended twice. Retrying the same file selection resumes
from the staged offset while the staging session still exists.

### Conflict handling

`UPLOAD_CONFLICT` can be `rename`, `overwrite`, or `reject`. The upload dialog
also exposes this choice per upload batch. `rename` is the default and produces
names such as `video (1).mp4`. `overwrite` still respects `ALLOW_OVERWRITE`.

The legacy multipart `POST /api/files/upload` takes the same rule as a
`conflict` form field, defaulting to `rename`; it used to move the upload
straight over an existing file of that name.

### Abandoned upload cleanup

Incomplete data is stored under the application-owned `storage/uploads` directory by default. Sessions older than
`UPLOAD_ABANDON_HOURS` (24 hours by default) are removed automatically whenever
a new upload starts. Administrators may also invoke the authenticated
`POST /api/uploads/cleanup` endpoint. For low-traffic installations, a scheduled
request or CLI maintenance task can invoke cleanup periodically.

### Relevant environment settings

```ini
MAX_UPLOAD_MB=5120
MAX_UPLOAD_FILES=150
UPLOAD_CHUNK_MB=8
UPLOAD_RETRY_COUNT=3
UPLOAD_ABANDON_HOURS=24
UPLOAD_CONFLICT=rename
```

`MAX_UPLOAD_MB=5120` is an application policy limit, not a requirement to allow
5 GB PHP request bodies. Keep PHP request limits modestly above the configured
chunk size.

At the default of 5120 MB a **64-bit PHP build is required**, not merely
recommended: `filesize()`, `fseek()` and the offsets the chunk protocol writes
at all go through PHP's signed integer, so a 32-bit runtime accepts a file past
2 GB and then mis-handles it. `tools/storage-check.php` (and
`GET /api/storage/check`) reports this as a warning when the build cannot meet
the configured limit. The destination filesystem must also support files that
large -- FAT32, which some removable cards still use, caps a single file at 4 GB.

`MAX_UPLOAD_FILES` bounds how many files may be queued in one batch; `0` removes
the bound. It applies to the browser's resumable uploads. The legacy
`POST /api/files/upload` multipart route is separately bound by PHP's own
`max_file_uploads` (20 by default), which silently truncates `$_FILES` past that
count -- so that route refuses a request reaching the ceiling rather than
reporting success for the files that survived.


## v10.1 upload staging repair

Resumable upload staging is no longer derived from `ROOT_DIR`. It defaults to
`storage/uploads`, keeping temporary upload state separate from the served file
tree. Set `UPLOAD_STAGING_DIR` to an absolute writable directory to override it.

Metadata is written atomically through a temporary file and rename. Corrupt
metadata left by an interrupted request is automatically discarded when the
same upload is initialised again. The service also performs a real write probe
so permission failures are reported before chunk transfer begins.

The PHP/web-server user must have write permission to both `storage/uploads`
and the configured file-server destination.


## v10.2 Android shared-storage compatibility

Upload staging now tests actual create/write/delete operations instead of
requiring Unix-style `is_writable()` behaviour or advisory `flock()` support.
Metadata temporary files are written without `LOCK_EX` and are still committed
using an atomic rename. This supports PHP installations under Android paths such
as `/storage/emulated/0/htdocs`.


## v10.3 large video/audio preview streaming

The authenticated preview endpoint now implements HTTP byte-range streaming for
large media. Browsers may request only the sections they need for metadata,
playback and seeking instead of forcing PHP to transmit the entire file.

Supported behaviour includes:

- `GET` and `HEAD` preview requests.
- `Accept-Ranges: bytes`.
- Single `Range: bytes=start-end` requests.
- Open-ended and suffix byte ranges.
- `206 Partial Content` with `Content-Range`.
- `416 Range Not Satisfiable` for invalid ranges.
- Bounded 1 MiB PHP streaming buffers.
- Early termination when the client disconnects.

This improves large MP4/video and audio previews while preserving the existing
authenticated path validation and MIME restrictions.

An open-ended range for inline media is answered with at most 8 MB, which HTTP
allows and every player handles by asking for the next piece. PHP's built-in
server serves one request at a time, and one playing film used to hold it
against every other request. Attachments are never shortened: a download
manager resuming one reads a short answer as the rest of the file.


## v11 modern file-management UX

The Files screen now supports drag-and-drop upload selection, a visible upload
queue with per-file progress, persistent grid/list views, persistent sorting,
multi-select bulk download/delete controls, contextual file menus, improved
breadcrumbs, and application-owned confirmation/input dialogs. File cards also
support desktop right-click menus and double-click open/preview behaviour.

The existing resumable 2 GB upload protocol and HTTP range media streaming are
unchanged; the new interface sits on top of those stable v10.3 APIs.


## v11.1 upload UI/retry fixes

- File-toolbar buttons now use a consistent control height on mobile.
- Recoverable chunk retries no longer display the alarming
  "Connection interrupted" message while an upload is successfully continuing.
- During a transient retry, the active queue item displays "Retrying chunk…".
- Genuine failures are still reported by the upload error state after the retry
  budget is exhausted; resumable upload behaviour is unchanged.


## v12 Phase 2 — Core security foundation

Centralized HTTP/browser security policy, hardened sessions, session expiry,
password rehash migration, stronger CSRF checks, nonce-based CSP/security
headers, and explicit production HTTPS/reverse-proxy/HSTS configuration have
been added. See `SECURITY.md`.

This phase does not claim production readiness.


## v12 Phase 3 — Filesystem hardening

Strict storage-root containment, traversal rejection, symlink denial, safer
mutation destinations, root deletion protection and hardened WebDAV path
handling have been added. See `SECURITY.md` and
`deploy/nginx-security.conf.example`.


## v12 Phase 4 — Authentication hardening

Adds database-backed login throttling, per-user and per-IP attempt limits,
HMAC-pseudonymised throttle keys, periodic authenticated session-ID rotation,
Argon2id preference/automatic password rehashing, and removes the predefined
admin account from fresh-install schema.

Existing installations pick this up from `php database/migrate.php`.
Administrators are created with `php tools/create-admin.php admin`.


## v12 Phase 5 — API hardening

Adds bounded JSON parsing, media-type enforcement, validation helpers, bulk
request limits, stable JSON errors/request IDs, safe 5xx responses and
predictable API route handling.


## v12 Phase 6 — Authorization hardening

Adds viewer/editor/admin roles, capability enforcement and per-user resumable
upload-session ownership. Existing installations pick this up from
`php database/migrate.php`.


## v12 Phase 6.1 — basePath hotfix

Restores `Http::basePath()`, which is required by `public/index.php` when
CloudHub is installed in a subdirectory such as `/Cloud-File-Hub-PHP`.
A regression test covers root, subdirectory, and `/public` entry-point paths.


## v12 Phase 7 — Security audit trail

Adds a database-backed `security_events` audit trail with request IDs, user,
event type, outcome, IP, user agent and redacted JSON context. Login success/
failure, logout and key file mutations are recorded. Administrators can query
recent events through `/api/security/events`. Audit logging is best-effort and
does not break the primary operation if logging itself fails.

## v12 Phase 8 — Uploaded-content and deployment hardening

User-controlled active content is no longer rendered inline. HTML and other
script-capable text types download as attachments; inline preview is restricted
to media, PDF and plain text. Public share responses add `nosniff` and a
restrictive sandbox CSP. Apache rules additionally deny common backup, SQL,
log, INI and development/documentation artefacts.

When the project directory itself is the document root, `.htaccess` and
`router.php` also refuse every dot-segment — `/.git/config` and `.gitignore`
used to be served — except `/.well-known/`, which ACME certificate renewal
answers from, and the Node/React trees this port sits beside (`client/`,
`server/`, `shared/`, `script/`, `node_modules/`) with their tool configs.

Existing installations pick this up from `php database/migrate.php`.
