# Security policy

Please report vulnerabilities **privately**, never in a public issue.

- Use this repository's private vulnerability reporting: "Security" tab, then
  "Report a vulnerability".
- No GitHub account? Write to security@yoolab.dev.
- Include the affected version, the CMS (WordPress / Joomla), the YOOtheme Pro version, and the
  steps to reproduce.

You will get an acknowledgement within 7 days. Fixes are released as patch versions and credited
unless you ask otherwise.

## Supported versions

Only the latest release gets security fixes. Update before you report, if you can.

## Scope notes

- **Off, Test, On and Cache modes: no credentials.** The plugin rewrites image URLs in the HTML and, in Cache mode,
  sets cache headers; Cloudflare's edge does the work. While the customizer is open, the site may request one small
  image from its own public address, to see whether Cloudflare transforms it. Nothing is sent to anyone else.
- **R2 mode (since 0.4.0, off by default): one secret, one destination.**
  - It signs its requests with an R2 access key. Use a token limited to **Object Read & Write** on that one bucket.
  - WordPress reads the key from constants in `wp-config.php` or from environment variables. Joomla reads environment
    variables or the plugin's options, which Joomla stores **unencrypted in the database**: prefer the variables.
  - The secret signs requests on the server and is never written to the theme configuration, the page or the logs. A
    way to read it through the plugin is a vulnerability.
  - Image variants (up to 20 MB each) and a small test file are sent to `<account>.r2.cloudflarestorage.com`, and the
    test file is read back from the bucket's public address. No visitor data is sent. Everything in the bucket is
    public, so give it a bucket of its own.
  - The plugin does not use the Cloudflare API (`api.cloudflare.com`).
- **Origin fallback redirect.** A request for `/cdn-cgi/image/<options>/<path>` that reaches the
  site is redirected (302, `no-store`) to `<path>`. The target is always a same-site absolute path:
  a single leading slash (never `//host`), no `.`/`..` segments (also percent-encoded), no
  backslash, and it must end in an image extension. It is not an open redirect and exposes nothing
  that the web server does not already serve directly.
- **Files read.** `getimagesize()`/`filesize()` on originals YOOtheme already references in the page and, in R2 mode,
  the variants in YOOtheme's image cache folder. Paths with `.` or `..` segments are refused.
- **Updates.** Version, checksum and zip all come from this repository's releases over HTTPS. The checksum catches a
  damaged or swapped file, not a takeover of the repository itself. On WordPress the update file can only name a version:
  the plugin builds the download address, and it always points here. The request carries no site address.
- **Faults.** With files missing or after a fault, images keep YOOtheme's own addresses.
- **Logs.** One JSON line per event, such as an origin fallback (requested image path only), a failed upload
  (reason and variant name) or a fault of the plugin. No key, no visitor data.
