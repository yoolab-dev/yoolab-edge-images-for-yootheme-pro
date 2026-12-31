# End-to-end tests

They run against real WordPress and Joomla sites with YOOtheme Pro, so they are local only: YOOtheme Pro is commercial and its
zips are read from the nearest `yootheme/` folder above the repository (or `YOOTHEME_ZIPS`), never committed.

```bash
tests/e2e/lab/setup.sh                       # WordPress :8890, Joomla 6 :8891, Joomla 5.4 :8892, all on PHP 8.4
[BROWSER=firefox|webkit] tests/e2e/run.sh    # images.sh, browser.sh; in Chrome faults.sh too; the sites at the same time
bin/build.sh all 0.5.0 && VERSION=0.5.0 tests/e2e/upgrade.sh
tests/e2e/lab/compose.sh down -v             # remove the lab
```

- `images.sh` checks each mode as a visitor sees it, with the plugin off as the control, and the redirect to the original.
- `browser.sh` opens the page: every picture must appear.
- `faults.sh` makes functions throw, then removes each PHP file and cuts it in half: images must keep YOOtheme's addresses.
- `upgrade.sh` installs 0.4.0, this version over it, and a made-up later one through each CMS's own updater.

Not covered: Cloudflare itself (`poc/cloudflare/`, `dev/r2-live-test.sh`), R2 mode (`dev/r2-local-test.sh`), a multisite network,
Safari on a Mac or iPhone.
