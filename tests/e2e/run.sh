#!/usr/bin/env bash
# Everything against real sites: installs the built packages on the lab's five sites and checks every mode (images.sh), then
# opens the page and the setting in a browser, also as someone who uses the keyboard or a screen reader (browser.sh). In Chrome
# also what does not depend on the browser: the plugin's own faults (faults.sh). PHP must report nothing about the plugin
# meanwhile; on the two sites with the newest PHP that includes deprecations and notices.
# Start the lab first: tests/e2e/lab/setup.sh; axe-core comes with npm ci.
#
# Usage: [BROWSER=chrome|firefox|webkit] tests/e2e/run.sh [all|"<site> <site>..."]   (several sites: at the same time)
#   Sites: wordpress joomla joomla54 wordpress-php86 joomla-php85 (all: these five)
# PLAYWRIGHT_CLI must drive that browser; for Firefox and WebKit "gate.sh record" sets it.
# LANE=<n>: on a copy of the lab (lab/compose.sh), so that several browsers can run at the same time.
# BUILT=1: dist/ holds the build already; needed then, because they share it. VERSION=0.5.0 tests the zips of that version
# already in dist/ instead of 0.0.0-dev.
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
sites="${1:-all}"
[[ "$sites" != all ]] || sites="$all_sites"
for site in $sites; do [[ -n "${base[$site]:-}" ]] || { echo "run: unknown site '$site' ($all_sites)" >&2; exit 2; }; done
browser="${BROWSER:-chrome}"
if [[ "$browser" != chrome && -z "${PLAYWRIGHT_CLI:-}" ]]; then
    echo "run: BROWSER=$browser needs PLAYWRIGHT_CLI, or this would test Chrome again" >&2
    exit 2
fi
[[ -n "${BUILT:-}${VERSION:-}" ]] || "$root/bin/build.sh" all 0.0.0-dev >/dev/null # the sites share dist/
export VERSION="${VERSION:-0.0.0-dev}"
if [[ "$sites" == *" "* ]]; then
    # shellcheck disable=SC2086 # one word per site
    side_by_side "$here/run.sh" $sites
    exit
fi
site="$sites"
runs "$site"
since="$(log_mark "$site")"
"$here/images.sh" "$site" "$VERSION" || failed=1
for try in 1 2 3; do # again when Chrome lost files of the lab to a change in this machine's network (75, see browser.sh); no other failure is repeated
    status=0
    "$here/browser.sh" "$site" || status=$?
    [[ $status == 75 && $try != 3 ]] || break
    echo "$site: run again"
done
[[ $status != 75 ]] || echo "FAIL $site: void three times, too many containers start and stop on this machine"
[[ $status == 0 ]] || failed=1
silent "$site" "on its pages and in the browser" "$since"
if [[ "$browser" == chrome ]]; then "$here/faults.sh" "$site" || failed=1; fi
exit "$failed"
