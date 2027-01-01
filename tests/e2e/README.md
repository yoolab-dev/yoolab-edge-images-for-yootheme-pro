# End-to-end tests

They run against real WordPress and Joomla sites with YOOtheme Pro, so they are local only: YOOtheme Pro is commercial and its
zips are read from the nearest `yootheme/` folder above the repository (or `YOOTHEME_ZIPS`), never committed.

```bash
npm ci                                       # axe-core for a11y.e2e.js
tests/e2e/lab/setup.sh                       # the five sites below
[BROWSER=firefox|webkit] tests/e2e/run.sh    # images.sh, browser.sh; in Chrome faults.sh too; the sites at the same time
tests/e2e/upgrade.sh                         # needs gh, to download the published release
tests/e2e/lab/compose.sh stop                # stop the lab; "down -v" removes it with its sites
```

| `<site>` | Address | PHP |
|---|---|---|
| `wordpress` | http://localhost:8890 | 8.4, the minimum |
| `joomla` | http://localhost:8891, Joomla 6 | 8.4 |
| `joomla54` | http://localhost:8892, Joomla 5.4 | 8.4 |
| `wordpress-php86` | http://localhost:8893 | 8.6, the newest; it reports everything |
| `joomla-php85` | http://localhost:8894, Joomla 6 | 8.5, the newest of Joomla's image; it reports everything |

**Several runs at the same time** need a copy of the lab each, because a run changes the sites' settings and files. `LANE=<1 to 9>`
before each command gives one, with the same ports on 127.0.0.2, 127.0.0.3, …; `BUILT=1` uses the build in `dist/`, which they share:

```bash
bin/build.sh all 0.0.0-dev
LANE=1 tests/e2e/lab/setup.sh && LANE=1 BUILT=1 tests/e2e/run.sh        # in one terminal
LANE=2 tests/e2e/lab/setup.sh && LANE=2 BUILT=1 tests/e2e/upgrade.sh    # in another
LANE=1 tests/e2e/lab/compose.sh down -v                                 # removes that copy
```

On every site `run.sh` fails when PHP reported anything about the plugin meanwhile. Only the last two sites also report
deprecations and notices: the official images hide them.

| Script | What it does |
|---|---|
| `images.sh <site> [version]` | Installs the package and checks each mode as a visitor sees it, with the plugin off as the control, and the redirect to the original |
| `browser.sh <site> look` | Opens the page in each mode: every picture must appear, without a script error |
| `browser.sh <site> a11y` | The same page with the plugin off, which is the measure, then on "on" and "cache", at desktop and phone width. Each picture keeps its text, its place and its size, Tab stops at the same places in the same order and shows its focus there, and axe-core finds nothing it does not find without the plugin |
| `browser.sh <site> settings` | An administrator: our setting in the customizer has the name that stands beside it, and so has each option of the Joomla plugin |
| `faults.sh <site>` | Makes functions throw, then removes each PHP file and cuts it in half: images must keep YOOtheme's addresses |
| `upgrade.sh` | The published release; this build, refused while the CMS says it is one patch below the plugin's minimum, then installed over it; then a made-up later one through each CMS's own updater; a changed zip is refused. The sites on PHP 8.4 only |
| `works.py <site> prepare\|address` | The two pages of a load test: makes them with the setting on "cache", and prints their addresses |

The browser scripts use `playwright-cli` in a session of their own.
A run in which Chrome lost a file of the lab to a change in this machine's network (`net::ERR_NETWORK_CHANGED`: a Docker
container started or stopped) is void: `run.sh` says so and starts the browser part again, three times at most. No other failure
is repeated.

There is no load test of our own here: the one of the skill `yootheme-plugin-repo` measures the pages of `works.py` with the
plugin off and on.

Not covered: Cloudflare itself (`poc/cloudflare/`, `dev/r2-live-test.sh`), R2 mode (`dev/r2-local-test.sh`), a multisite network,
Safari on a Mac or iPhone, a real screen reader (the name of a field is read from the page).
