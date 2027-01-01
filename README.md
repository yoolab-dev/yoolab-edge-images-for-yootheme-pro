# Yoolab Edge Images for YOOtheme Pro

Serves YOOtheme Pro's resized images (thumbnails, srcset widths, WebP/AVIF) through
**Cloudflare Image Transformations** instead of generating them with GD on your server. For
WordPress and Joomla. Code name: YOOedge. Not affiliated with YOOtheme GmbH.

**Website:** [yoolab.dev/plugins/edge-images](https://yoolab.dev/plugins/edge-images/) · **Guide:** [yoolab.dev/docs/edge-images](https://yoolab.dev/docs/edge-images/)

**Why:** YOOtheme writes ~6 variants per original into its cache folder (measured: 749 originals →
4,507 files, 497 MB), generates them on the first visit, and its hashed URLs clash with page
caches and CDNs. With this plugin the browser asks Cloudflare for
`/cdn-cgi/image/width=768,height=480,fit=cover,format=webp,quality=85,onerror=redirect/<original>`
and the server never generates a variant. Research: `../docs/research/2026-12-11-edge-images.md`.

## Status — 0.5.1 (2026-12-31)

| Scope | State |
|---|---|
| Transform mode (Cloudflare Image Transformations) | ✅ |
| Setting in the YOOtheme customizer: Settings → Advanced → **Edge Images** = Off / Test / On / Cache / R2 | ✅ |
| Guards: `onerror=redirect`, originals that Cloudflare cannot read stay with YOOtheme, origin fallback | ✅ |
| WordPress + Joomla packages (`bin/build.sh`) | ✅ |
| Zone check shown under the setting (M1) | ✅ — real zone answer verified 2026-12-11 (lvl99.pro): `200 application/json` `{"width":1,"height":1,"original":{…}}` → "OK" |
| Pilot on the Woolberry starter (`pilot/README.md`) | ✅ 2,593/2,593 URLs converted, cache +0 (vs +230 MB, 558 s GD); 402/402 delivered by Cloudflare |
| Cache mode (M2): stable, immutable variant URLs for any CDN or page cache — no Cloudflare feature needed | ✅ WP sandbox + Joomla pilot (URL rewriting on: 81/81 stable URLs); real Cloudflare: `MISS` → `HIT` |
| Release zips: reproducible, `SHA256SUMS`, clean install on fresh WordPress + Joomla (`dev/clean-install.sh`) | ✅ |
| Quota estimate under the setting (0.2.0) | ✅ sandbox WP, pilot |
| Freeing disk space: YOOtheme's own Clear Cache, verified with transform mode On | ✅ documented |
| WordPress Plugin Check (official, 2.2.0): no errors; WordPress.org `readme.txt` (0.3.0) | ✅ |
| Replaced images get new URLs in transform mode (`?v=` source version, 0.3.1) | ✅ local + live Cloudflare |
| R2 mode (0.4.0) | ✅ real bucket on WordPress and Joomla, 2026-12-27 (`dev/r2-live-test.sh`) |

## How it works

1. `url.resolve` listener at priority 20 (YOOtheme's own image listener runs at 10). Every
   YOOtheme image URL is `image:/<file>?<ops>&cachekey=…`; `TransformUrl` maps the ops:

   | YOOtheme | Cloudflare |
   |---|---|
   | `thumbnail=W,H,flip,x,y` | `width,height,fit=cover,gravity` (`flip` only swaps W/H for orientation; the URL already holds the final size) |
   | `crop=W,H,x,y` | `width,height,fit=crop,gravity` |
   | `resize=W,H,crop` | `width,height,fit=scale-down` (a colour background falls back) |
   | `rotate=90/180/270` | `rotate=270/180/90` (GD turns counter-clockwise, Cloudflare clockwise) |
   | `flip=h,v` | `flip=h/v/hv` |
   | `type=webp|avif|jpeg|png,q` | `format`, `quality` (WebP: q−5 below 100, see `pilot/README.md`) |

   Anything else (remote images, other angles, unknown ops) → YOOtheme unchanged.

   The source path carries YOOtheme's own `cachekey` as `?v=…` (a hash of the file, the
   operations and the file's modification time). Cloudflare caches the original and all its
   variants under that source URL, so an image replaced under the same name gets new URLs at
   once — no purge needed, as with YOOtheme's own cache. Each new version counts as new unique
   transformations at Cloudflare; the quota estimate counts the image once. Checked live
   (2026-12-11, zone lvl99.pro, temporary tunnel): `?v=a` MISS → HIT; after replacing the file,
   `?v=a` still served the old 800×600 original (the bug this fixes) while `?v=b` fetched the new
   1000×500 one; the origin received the `?v=` query.
2. **Mode** (`~theme.edge_images`): *Off* (default) · *Test* — only requests with the
   `X-Edge-Images` header (compare on the live site with a browser header extension) · *On*.
   Never inside the customizer preview.
3. **Guards**
   - `onerror=redirect` on every URL: if Cloudflare fails (quota, origin error), it answers 307
     to the original.
   - `SourceGuard`: AVIF/SVG originals (AVIF input is Enterprise-only), over 100 MP or 100 MB, or
     unreadable → YOOtheme generates as before (the redirect would ship the full original).
   - `OriginFallback`: a `/cdn-cgi/image/…` request that reaches the site means Cloudflare is not
     transforming (off for the zone, or the site is not proxied). The plugin redirects to the
     original and logs `{"level":"WARN","plugin":"edge-images","event":"origin_fallback",…}` — at
   most once a minute, path clipped to 200 characters (anonymous visitors can trigger it).
     Joomla needs URL rewriting on for this; WordPress in a subfolder is not covered.

4. **Zone check** (advisory, never blocks the setting). When the customizer opens, the server
   requests `https://<site>/cdn-cgi/image/width=1,format=json/<YOOtheme placeholder image>`.
   Only a zone with Transformations on answers 200 + JSON. The result is shown at the end of the
   field description ("Zone check: OK …" / "not working — <reason>") and stored in YOOtheme's
   storage (`edge_images.zone_check`): a success is reused for 1 hour, a failure is re-checked on
   every customizer load and logged as `zone_check_failed`. The site URL comes from the CMS
   (`home_url('/')`, `Uri::root()`), because YOOtheme only keeps the base path. The request goes
   through the CMS's HTTP API (`wp_remote_get`, Joomla's `HttpFactory`), so it honours the site's
   proxy and `WP_HTTP_BLOCK_EXTERNAL` settings; 3-second timeout; no redirects followed.

5. **Quota estimate** (under the setting). Cloudflare bills each source image + options once per
   calendar month, ignoring `format` and `quality`. On every page render, in every mode (Off
   included), the plugin computes what transform mode would request and records a 12-character
   hash per unique transformation in `edge-images/usage-<YYYY-MM>.txt` next to YOOtheme's image
   cache (`wp-content/uploads/yootheme/`, `media/yootheme/`)
   (no paths; this month and the previous one are kept; capped at 20,000). The customizer shows
   "up to N unique transformations" against the 5,000 free ones, with a warning from 80 %. It is
   an upper bound: browsers download one width of each srcset, and lazy images may never load.
   Customizer previews are not counted. YOOtheme's "Clear Cache" button does not reset it.
   Checked on the Woolberry pilot (30 pages): 2,187 recorded vs 2,137 unique transformations in
   the transform-mode HTML (+2.3 %: images YOOtheme resolves but does not print); stable across
   repeated renders. On the sandbox page: 24 recorded = 24 expected (60 URLs, WebP + original).

## Freeing disk space (transform mode)

Once **On** works (Zone check OK, pages show `/cdn-cgi/image/` URLs), press YOOtheme's own
**Settings → Advanced → Cache → Clear** to delete the variants it generated before. They do not
come back: the page HTML no longer links YOOtheme's image generator, and a `/cdn-cgi/image/`
request that reaches the server is redirected to the original, never generated. Only images the
guard keeps with YOOtheme (SVG, AVIF input, over 100 MB or 100 MP) are generated again.

Verified 2026-12-11 on the Woolberry pilot: 2,594 files / 225 MB → 0, still 0 after rendering the
30 pages in On mode (4,599 edge URLs, no generator URL). The same button also empties
`~theme/cache` (compiled CSS), which YOOtheme rebuilds on the next request; the quota estimate is
kept.

## Cache mode

For sites without Image Transformations (or that would rather not pay for them): YOOtheme keeps
generating the variants with GD, but each one gets a single, stable URL that a CDN, the browser
and a page cache can keep for a year.

**The problem it solves.** By default YOOtheme points a not-yet-generated variant at its PHP route
(`/index.php?yootheme=cache/…`, `/index.php/component/ajax?p=cache/…`) and switches to the static
file once it exists. The page HTML therefore changes after the first visit (a page cache can keep
the route URL forever), the route answers `Cache-Control: max-age=600, must-revalidate`, and a CDN
does not cache a URL without an image extension.

**What it does:**

1. Turns on YOOtheme's own *cache-friendly URLs* (`~theme.image_urls`) at runtime. Every variant
   is then `…/yootheme/cache/<xx>/<name>-<key>.<ext>?src=…&<ops>&hash=…` before and after it is
   generated: the web server serves the file if it exists and hands the request to YOOtheme if not.
2. Marks the generated response `Cache-Control: public, max-age=31536000, immutable` (an
   `app.request` middleware around YOOtheme's router). Safe because `<key>` hashes the source
   file, its operations and its modification time: a changed image gets a new URL.

3. Drops Joomla's session cookie from that response: Cloudflare does not cache a response that
   sets a cookie (`cf-cache-status: BYPASS`, seen on the first live run), and an image needs no
   session.

**Verified 2026-12-11** on the Joomla pilot behind a temporary Cloudflare tunnel (zone lvl99.pro,
no Image Transformations): variant URLs answered `MISS` then `HIT` with
`Cache-Control: public, max-age=31536000, immutable`. The cookie fix was verified locally only.

**Requires** WordPress permalinks, or Joomla SEF URLs **with URL rewriting** — the same condition
YOOtheme uses (`app.sef`). Without it the mode does nothing and the customizer says so.

**Files that already exist** are served by the web server, not PHP, so their cache header comes
from the server. Give `/yootheme/cache/` the same long lifetime there, e.g.:

- Apache (`.htaccess` in the site root). Keep the `<IfModule>` guard: without `mod_headers` a bare
  `Header` line makes Apache answer 500 for the whole site (seen on the official Joomla image).

  ```apache
  <IfModule mod_headers.c>
  <If "%{REQUEST_URI} =~ m#/yootheme/cache/#">
  Header set Cache-Control "public, max-age=31536000, immutable"
  </If>
  </IfModule>
  ```
- nginx: `location ~ /yootheme/cache/ { add_header Cache-Control "public, max-age=31536000, immutable"; try_files $uri /index.php?$args; }`
- Cloudflare: a Cache Rule for `http.request.uri.path contains "/yootheme/cache/"` with Edge TTL
  and Browser TTL overridden to 1 year (status 200 only).

## R2 mode

Cache mode plus a copy of every variant in a Cloudflare R2 bucket (object storage without egress
fees). Once a variant is uploaded, pages link the bucket's own domain and your server no longer
delivers it. The site itself does not have to be behind Cloudflare.

**Set up**

1. Cloudflare → R2: create a bucket and connect a custom domain to it (Settings → Custom Domains).
   Use a bucket of its own.
2. R2 → Manage API tokens: create an **Object Read & Write** token limited to that bucket.
3. Give the plugin the settings. The first non-empty source wins: constant (WordPress), environment
   variable, plugin options (Joomla: System → Plugins → System - Yoolab Edge Images for YOOtheme Pro).

   ```php
   // wp-config.php
   define('EDGE_IMAGES_R2_ACCOUNT_ID', '…');
   define('EDGE_IMAGES_R2_ACCESS_KEY_ID', '…');
   define('EDGE_IMAGES_R2_SECRET_ACCESS_KEY', '…');
   define('EDGE_IMAGES_R2_BUCKET', 'my-images');
   define('EDGE_IMAGES_R2_PUBLIC_URL', 'https://img.example.com');
   // define('EDGE_IMAGES_R2_PREFIX', 'yootheme-cache'); // optional folder in the bucket
   ```

   On Joomla prefer environment variables: plugin options are stored in the database unencrypted.
4. Choose **R2** under Settings → Advanced → Edge Images. The status under the setting uploads a small
   test file, reads it back from the public domain, and shows the error if that fails.

**How it behaves**

- YOOtheme still generates each variant once. It is uploaded after that response, or after a page
  view that shows it, up to 10 files per request; until then the page uses the local URL.
- A failed upload keeps the local URLs, pauses uploads for 5 minutes and logs `r2_upload_failed`.
- PHP-FPM and LiteSpeed upload after the visitor has the page. Under Apache's mod_php the connection
  stays open meanwhile, up to about 18 seconds in the worst case.

**Limits**

- The plugin remembers what it uploaded and does not check it again. **Do not delete objects from the
  bucket while R2 mode is on**: pages would link missing images. If that happened, change
  `EDGE_IMAGES_R2_PREFIX`: everything is uploaded again under the new folder.
- Variants of replaced or removed images stay in the bucket; the local copies are kept too.

## Requirements

- YOOtheme Pro **5.0.60 or later** (tested on 5.0.60). Below it the plugin stays inactive and images
  keep YOOtheme's own URLs: older versions have critical security holes (CVE-2026-102785 in the image
  handler, CVE-2026-154967 in GraphQL). WordPress admins see a notice; both CMSs say so under the setting.
- PHP 8.4 or newer. WordPress 7.2 or newer, or Joomla 5.4.12 or newer on the 5.4 line and 6.2.2 or newer on Joomla 6.
- Test/On: the site proxied by Cloudflare with **Images → Transformations → Enable for zone**.
  Free plan: 5,000 unique transformations/month (format/quality do not count), then $0.50/1,000.
- Cache/R2: WordPress permalinks, or Joomla SEF URLs with URL rewriting.
- With **Test** mode: requests that carry `X-Edge-Images` get `Cache-Control: private, no-store`
  and `Vary: X-Edge-Images`, so a CDN that honours them never stores that version. Joomla's page cache and WordPress cache
  plugins that respect `DONOTCACHEPAGE` do not store it either. A WordPress cache that answers before WordPress starts can
  still show you a page it stored earlier: empty it, or exclude the header there.

## Updates

- **WordPress** (from 0.5.0): the plugins screen shows new releases, with WordPress's own "update now" and automatic updates
  (off until you turn them on). The site asks GitHub for one small file (GitHub sees the server's IP address, not the site's); the zip must match
  the checksum in it. Versions up to 0.4.0 do not look for updates: install 0.5.0 by hand, once.
  In a network (multisite), activate the plugin for the network, or the network admin sees no notice.
- **Joomla**: *System → Update → Extensions*.
- Check a download yourself: `SHA256SUMS`, or
  `gh attestation verify <file> --repo yoolab-dev/yoolab-edge-images-for-yootheme-pro` (from 0.5.0).

If a file of the plugin is missing or a part of it fails, images keep YOOtheme's own addresses and the PHP error log gets one
line that names the reason.

## Removing the plugin

Images go back to YOOtheme's own URLs at once. Left behind on purpose: the `edge_images` value in
YOOtheme's theme configuration, the small `edge-images/` folder next to YOOtheme's image cache (quota
estimate and upload list; safe to delete) and, in R2 mode, the objects in your bucket.

## Develop

```bash
composer install && npm ci # dev tools only, versions locked; npm: axe-core for the browser checks, nothing of it is shipped
composer check             # pint + phpstan level 10 (both Joomla lines) + pest
composer mutate            # do the unit tests notice a wrong core? One to two minutes, see below
bin/build.sh               # dist/yoolab-edge-images-for-yootheme-pro-{wordpress,joomla}-<VERSION>.zip, the Joomla update
                           # feed (…-joomla-update.xml), the WordPress one (…-wordpress-update.json), SBOMs + SHA256SUMS:
                           # attach every file to the release
tests/e2e/lab/setup.sh     # WordPress :8890, Joomla 6 :8891, Joomla 5.4 :8892 with YOOtheme Pro; WordPress and Joomla 6 once
                           # more on the newest PHP, :8893 and :8894
tests/e2e/run.sh           # every mode on the five sites, a browser (BROWSER=firefox|webkit), the keyboard, axe-core and
                           # injected faults; PHP must report nothing about the plugin
tests/e2e/upgrade.sh       # 0.5.0 → this version → a later one through each CMS's updater, and a changed zip
dev/clean-install.sh       # installs both zips on a fresh WordPress + Joomla and smoke-tests them
tests/sandbox/run.sh       # integration test on the shared sandbox (see the script header)
```

How to run the checks against real sites: [`tests/e2e/README.md`](tests/e2e/README.md).

- **PHPStan** reads the CMSs' own code: WordPress from `php-stubs/wordpress-stubs`, Joomla's libraries of every line it still
  maintains through `bin/joomla-source.sh`, one run per line. Only YOOtheme's signatures are written by hand (`stubs/`).
- **A deprecation or a notice fails the unit tests**, on every PHP; CI also runs them on the newest one.
- **Mutation testing:** `composer mutate` changes the core and the update notice one detail at a time (`>` becomes `>=`, a call
  is removed) and runs the unit tests against each of some 1900 changes. A run below the minimum in `tests/mutation/settings`
  fails: a change came without a test that would notice it going wrong. How to read it, and which changes are known to stay:
  [`tests/mutation/README.md`](tests/mutation/README.md). It runs before every push of plugin code, and in CI in its own job.
- **At a release:** the WordPress version of `php-stubs/wordpress-stubs`, and the version and checksum of each Joomla line at the
  top of `bin/joomla-source.sh`. That script, the mutation runner and the tests of the update notice are the same files in every
  Yoolab plugin, generated from one source.

CI (`.github/workflows/ci.yml`) runs `composer check`, the build, the unit tests on the newest PHP and the mutation tests: the
integration suites need YOOtheme Pro (commercial) and a real zone, so they stay local. Run a job locally with `act -j check`
before pushing.

Live Cloudflare comparison (needs a zone and a temporary tunnel): `poc/cloudflare/` and
`poc/README.md`. `poc/` is the proof of concept and is not packaged.

## License

MIT (GPL-compatible, so it can be combined with WordPress and Joomla); see `LICENSE`. Releases up
to 0.2.0 were published under GPL-2.0-or-later and stay available under it. YOOtheme Pro is not
included; see `NOTICE`.
