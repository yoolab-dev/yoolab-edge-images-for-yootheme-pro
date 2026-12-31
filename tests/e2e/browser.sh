#!/usr/bin/env bash
# Opens the test page in a real browser on one of the sites, with the setting off, on (each Cloudflare address ends at the
# fallback to the original here) and on "cache": every picture must appear, without a script error.
# Run after images.sh, which installs the plugin and the page.
#
# Usage: tests/e2e/browser.sh <wordpress|joomla|joomla54>   needs playwright-cli (PLAYWRIGHT_CLI overrides its path)
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
site="$1"
cli="${PLAYWRIGHT_CLI:-$HOME/.claude/node_modules/.bin/playwright-cli}"
session="edge-images-$$" # its own, so the sites can be tested at the same time
work="$(mktemp -d)"
mkdir "$work/.playwright" # its own workspace: other projects' browser sessions stay out of reach
trap '(cd "$work" && "$cli" -s="$session" close >/dev/null 2>&1) || true; rm -rf "${work:?}"' EXIT
(cd "$work" && "$cli" -s="$session" open about:blank >/dev/null)
look() { # <address>: {pictures, broken, edge, errors}
    cat >"$work/look.js" <<JS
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
    (cd "$work" && "$cli" -s="$session" --raw run-code --filename=look.js)
}
for mode in '' on cache; do
    set_mode "$site" "$mode"
    sleep 1
    seen="$(look "$(page_url "$site")")"
    want="$([[ $mode == on ]] && echo 9 || echo 0)"
    # shellcheck disable=SC2016 # jq
    check "$site ${mode:-off}: $(jq -c . <<<"$seen" 2>/dev/null || echo "$seen")" jq -e --argjson edge "$want" '.pictures == 9 and .broken == [] and .errors == [] and .edge == $edge' <<<"$seen" >/dev/null
done
finish "$site browser"
