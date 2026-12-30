#!/usr/bin/env bash
# Everything against real sites: installs the built packages on the lab's three sites and checks every mode (images.sh), then
# opens the page in a browser (browser.sh). In Chrome also what does not depend on the browser: the plugin's own faults
# (faults.sh). Start the lab first: tests/e2e/lab/setup.sh
#
# Usage: [BROWSER=chrome|firefox|webkit] tests/e2e/run.sh
# PLAYWRIGHT_CLI must drive that browser; for Firefox and WebKit "gate.sh record" sets it.
# VERSION=0.5.0 tests the zips of that version already in dist/ instead of building 0.0.0-dev.
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
browser="${BROWSER:-chrome}"
if [[ "$browser" != chrome && -z "${PLAYWRIGHT_CLI:-}" ]]; then
    echo "run: BROWSER=$browser needs PLAYWRIGHT_CLI, or this would test Chrome again" >&2
    exit 2
fi
[[ -n "${VERSION:-}" ]] || "$here/../../bin/build.sh" all 0.0.0-dev >/dev/null
failed=0
"$here/images.sh" all "${VERSION:-0.0.0-dev}" || failed=1
"$here/browser.sh" || failed=1
if [[ "$browser" == chrome ]]; then
    # Each site has its own files and database tables, so they can run side by side.
    pids=()
    for site in wordpress joomla joomla54; do "$here/faults.sh" "$site" & pids+=($!); done
    for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
fi
exit "$failed"
