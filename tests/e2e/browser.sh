#!/usr/bin/env bash
# The test page in a real browser on one of the sites:
#   look      with the setting off, on (each Cloudflare address ends at the fallback to the original here) and on "cache": every
#             picture must appear, without a script error
#   a11y      a11y.e2e.js with the plugin off, then on "on" and "cache": texts, Tab stops and axe-core must not change
#   settings  settings.e2e.js: our setting in the customizer, and Joomla's plugin options, have names for a screen reader
# Run after images.sh, which installs the plugin and the page. axe-core comes with `npm ci`.
#
# Usage: tests/e2e/browser.sh <site> [look|a11y|settings|every]   needs playwright-cli (PLAYWRIGHT_CLI overrides its path)
# BROWSER is the browser that PLAYWRIGHT_CLI drives (chrome); a11y.e2e.js fails when it runs in another.
# Status 75: void, Chrome lost files of the lab to a change in this machine's network (see watched).
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
site="$1"
steps="${2:-every}"
[[ "$steps" =~ ^(look|a11y|settings|every)$ ]] || { echo "browser: unknown step '$steps'" >&2; exit 2; }
cli="${PLAYWRIGHT_CLI:-playwright-cli}"
session="edge-images${LANE:+-$LANE}-$$" # its own, so the sites can be tested at the same time
work="$(mktemp -d)"
mkdir "$work/.playwright" # its own workspace: other projects' browser sessions stay out of reach
off= # the accessibility test has switched the plugin off
trap '[[ -z "$off" ]] || switch "$site" on || true; (cd "$work" && "$cli" -s="$session" close >/dev/null 2>&1) || true; rm -rf "${work:?}"' EXIT
axe="$root/node_modules/axe-core/axe.min.js"
[[ -f "$axe" ]] || { echo "browser: $axe is missing, run: npm ci" >&2; exit 2; }
cp "$axe" "$work/" # the browser reads files under the runner's folder only
(cd "$work" && "$cli" -s="$session" open about:blank >/dev/null)

# Chrome gives up every request that still waits for a connection (net::ERR_NETWORK_CHANGED) when a network address appears or
# disappears on this machine, and one does whenever any Docker container starts or stops. A page that lost a file of the lab this
# way proves nothing, pass or fail: that run is void (status 75) and run.sh starts the site again. No other failure is repeated.
watched() { # the test on stdin; prints it wrapped, so that a void run ends in "NETWORK CHANGED". A test that opens a context of its own hands it to e2eWatch
    cat <<'JS'
async page => {
  const dropped = [];
  page.e2eWatch = context => context.on('requestfailed', request => {
    if (request.failure()?.errorText === 'net::ERR_NETWORK_CHANGED' && /^http:\/\/(localhost|127\.0\.0\.\d+):/.test(request.url())) dropped.push(request.url());
  });
  page.e2eWatch(page.context());
  const test =
JS
    cat
    cat <<'JS'
  ;
  let result, error;
  try { result = await test(page); } catch (thrown) { error = thrown; }
  if (dropped.length) throw new Error(`NETWORK CHANGED: Chrome dropped ${dropped.length} requests, the first ${dropped[0]}`);
  if (error) throw error;
  return result;
}
JS
}

in_browser() { # <name>, the test on stdin: $out is what it returned, or the error; a void run ends the script with 75
    watched >"$work/$1.js"
    out="$(cd "$work" && "$cli" -s="$session" --raw run-code --filename="$1.js" 2>&1)" || true
    if grep -qE 'NETWORK CHANGED: Chrome dropped [0-9]+' <<<"$out"; then # with the number: an error can repeat the code too
        echo "$site $1: void. $(grep -m1 -oE 'Chrome dropped [0-9]+ [^"]*' <<<"$out" | cut -c1-200)"
        exit 75
    fi
}
with_data() { # <script> <json>: the script with its data in place
    python3 -Ic 'import sys; sys.stdout.write(open(sys.argv[1]).read().replace("__DATA__;", sys.argv[2] + ";"))' "$here/$1" "$2"
}

look() { # <address>: $out is {pictures, broken, edge, errors}
    in_browser look <<JS
async page => {
  const errors = [];
  const onError = e => errors.push(e.message);
  page.on('pageerror', onError);
  await page.goto($(jq -n --arg u "$1" '$u'), { waitUntil: 'load' });
  await page.evaluate(async () => { for (let y = 0; y < document.body.scrollHeight; y += 300) { scrollTo(0, y); await new Promise(r => setTimeout(r, 60)); } });
  await page.waitForFunction(() => [...document.images].every(i => i.complete), null, { timeout: 20000 }).catch(() => errors.push('pictures still loading'));
  const result = await page.evaluate(() => {
    const images = [...document.images].filter(i => /lab-(wide|tall)/.test(i.currentSrc || i.src));
    return { pictures: images.length, broken: images.filter(i => !i.naturalWidth).map(i => i.currentSrc), edge: images.filter(i => /cdn-cgi/.test(i.currentSrc)).length };
  });
  page.off('pageerror', onError);
  return { ...result, errors };
}
JS
}

accessible() { # a11y.e2e.js with the plugin off, then in both modes that change addresses
    local mode json saw=null
    for mode in without on cache; do
        if [[ $mode == without ]]; then off=yes; switch "$site" off; else switch "$site" on; off=; set_mode "$site" "$mode"; fi
        sleep 1
        in_browser a11y < <(with_data a11y.e2e.js "$(jq -cn --arg site "$site" --arg browser "${BROWSER:-chrome}" --arg mode "$mode" --arg url "$(page_url "$site")" --argjson before "$saw" '$ARGS.named')")
        if ! json="$(jq -r 'fromjson? // .' <<<"$out" 2>/dev/null)" || ! jq -e .results <<<"$json" >/dev/null 2>&1; then
            check "$site a11y $mode: a result from the browser, not $(head -c 600 <<<"$out")" false
            return
        fi
        jq -r '.notes[] | "note \(.)"' <<<"$json" | cut -c1-900
        jq -r '.results[] | select(.pass | not) | "FAIL \(.name) \(.detail)"' <<<"$json" | cut -c1-900
        passed=$((passed + $(jq '[.results[] | select(.pass)] | length' <<<"$json")))
        jq -e '.results | length > 0 and all(.pass)' <<<"$json" >/dev/null || failed=1
        [[ $mode != without ]] || saw="$(jq -c .seen <<<"$json")"
    done
}

settings() { # the login form and the addresses, as JSON, for settings.e2e.js
    local data style plugin
    if [[ "$site" == wordpress* ]]; then
        data="$(jq -cn --arg base "${base[$site]}" --arg url "$(page_url "$site")" '{login: {url: ($base + "/wp-login.php"), user: "#user_login", password: "#user_pass", submit: "#wp-submit"},
            customizer: ($base + "/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer&site=" + ($url | @uri)), options: null, r2: ""}')"
    else
        # The welcome tour redirects out of the customizer.
        style="$(sql "$site" "UPDATE #__guidedtours SET published = 0; SELECT id FROM #__template_styles WHERE template = 'yootheme' AND home = '1'")"
        plugin="$(sql "$site" "SELECT extension_id FROM #__extensions WHERE element = 'edgeimages' AND folder = 'system'")"
        data="$(jq -cn --arg base "${base[$site]}/administrator/" --arg style "$style" --arg plugin "$plugin" --arg url "$(page_url "$site")" '{login: {url: $base, user: "#mod-login-username", password: "#mod-login-password", submit: "#btn-login-submit"},
            customizer: ($base + "index.php?option=com_ajax&templateStyle=" + $style + "&p=customizer&format=html&site=" + ($url | @uri)),
            options: ($base + "index.php?option=com_plugins&task=plugin.edit&extension_id=" + $plugin), r2: "R2 storage (optional)"}')"
    fi
    in_browser settings < <(with_data settings.e2e.js "$data")
    if jq -e 'index("no JavaScript errors")' <<<"$out" >/dev/null 2>&1; then
        passed=$((passed + $(jq length <<<"$out")))
    else
        check "$site settings: $(grep -m3 -E 'Error|FAIL' <<<"$out" | cut -c1-600)" false
        (cd "$work" && "$cli" -s="$session" screenshot --filename="${SHOT_DIR:-$work}/$site-settings.png" >/dev/null 2>&1) || true
    fi
}

if [[ "$steps" == look || "$steps" == every ]]; then
    for mode in '' on cache; do
        set_mode "$site" "$mode"
        sleep 1
        look "$(page_url "$site")"
        want="$([[ $mode == on ]] && echo 9 || echo 0)"
        # shellcheck disable=SC2016 # jq
        check "$site ${mode:-off}: $(jq -c . <<<"$out" 2>/dev/null || echo "$out")" jq -e --argjson edge "$want" '.pictures == 9 and .broken == [] and .errors == [] and .edge == $edge' <<<"$out" >/dev/null
    done
fi
[[ "$steps" != a11y && "$steps" != every ]] || accessible
[[ "$steps" != settings && "$steps" != every ]] || settings
finish "$site browser"
