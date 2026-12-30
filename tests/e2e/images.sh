#!/usr/bin/env bash
# Installs the built packages on the lab's three sites and checks every mode as a visitor sees it, with the plugin off as the
# control. Leaves the plugin on, the page there and the setting on "cache". Start the lab first: tests/e2e/lab/setup.sh
#
# Usage: tests/e2e/images.sh [wordpress|joomla|joomla54|all] [version]   (default 0.0.0-dev, as built by bin/build.sh all)
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
sites="${1:-all}"
[[ "$sites" != all ]] || sites="wordpress joomla joomla54"
version="${2:-0.0.0-dev}"
answer() { curl -s -g -o /dev/null -D - "$@" | tr -d '\r'; } # response headers
header() { awk -F': ' -v name="$2" 'tolower($1) == name { print $2 }' <<<"$1"; }
page_cache() { # <joomla site> <1|0>: the plugin System - Page Cache, starting empty
    sql "$1" "UPDATE #__extensions SET enabled = $2 WHERE element = 'cache' AND folder = 'system' AND type = 'plugin'"
    compose exec -T "$1" sh -c 'rm -rf administrator/cache/page administrator/cache/com_plugins'
}
probe=wp-content/mu-plugins/edgeimages-lab.php

for site in $sites; do
    cms="$([[ $site == wordpress ]] && echo wordpress || echo joomla)"
    [[ "$site" == wordpress ]] && picture=/wp-content/uploads/lab-wide.jpg || picture=/images/lab-wide.jpg
    install_zip "$site" "$root/dist/$slug-$cms-$version.zip"
    switch "$site" off
    fixtures "$site"
    url="$(page_url "$site")"
    for mode in on cache; do
        set_mode "$site" "$mode"
        sleep 3 # OPcache looks at files again every 2 s
        check "$site plugin off, setting $mode: YOOtheme's addresses" shows "$(get "$url")" native
    done
    switch "$site" on

    set_mode "$site" ''
    check "$site off: YOOtheme's addresses" shows "$(get "$url")" native
    set_mode "$site" test
    check "$site test, ordinary visitor" shows "$(get "$url")" native
    out="$(get -D /tmp/edgeimages-headers -H 'X-Edge-Images: 1' "$url")"
    check "$site test, with the header" shows "$out" edge
    check "$site test page stays out of shared caches" grep -qi '^cache-control:.*no-store' /tmp/edgeimages-headers
    if [[ "$site" == wordpress ]]; then
        # What page cache plugins ask before they store a page.
        compose exec -T wordpress sh -c "mkdir -p wp-content/mu-plugins && cat >$probe" <<<'<?php add_action("send_headers", fn() => header("X-Lab-Nocache: " . (defined("DONOTCACHEPAGE") ? "yes" : "no")));'
        check "$site test page is marked for cache plugins" [ "$(header "$(answer -H 'X-Edge-Images: 1' "$url")" x-lab-nocache)" = yes ]
        check "$site other pages are not" [ "$(header "$(answer "$url")" x-lab-nocache)" = no ]
        compose exec -T wordpress rm -f "$probe"
    else
        page_cache "$site" 1
        check "$site page cache, tester first" shows "$(get -H 'X-Edge-Images: 1' "$url")" edge
        check "$site page cache, then a visitor" shows "$(get "$url")" native
        check "$site page cache keeps the visitor's page" [ "$(compose exec -T "$site" sh -c 'ls administrator/cache/page 2>/dev/null | wc -l' | tr -d '[:space:]')" -gt 0 ]
        check "$site page cache, tester again" shows "$(get -H 'X-Edge-Images: 1' "$url")" edge
        page_cache "$site" 0
    fi

    set_mode "$site" on
    out="$(get "$url")"
    check "$site on: Cloudflare's addresses" shows "$out" edge
    check "$site on: each one falls back to the original" [ "$(count '/cdn-cgi/image/' "$out")" = "$(count '/cdn-cgi/image/[^/"]*onerror=redirect' "$out")" ]
    # Nobody answers /cdn-cgi/ here, as on a site without Cloudflare.
    head="$(answer "${base[$site]}/cdn-cgi/image/width=300,onerror=redirect$picture")"
    check "$site fallback redirects to the original" has "$head" ' 302 '
    check "$site fallback stays on the site: $(header "$head" location)" grep -qE "^(${base[$site]})?$picture\$" <<<"$(header "$head" location)"
    for bad in '//evil.example/a.php' '//evil.example/a.jpg' '/%2e%2e/configuration.jpg' '/\evil.example/a.jpg'; do
        check "$site fallback never leaves the site: $bad" lacks "$(header "$(answer --path-as-is "${base[$site]}/cdn-cgi/image/width=300$bad")" location)" '//evil'
    done

    set_mode "$site" cache
    compose exec -T "$site" sh -c 'rm -rf wp-content/uploads/yootheme/cache media/yootheme/cache'
    out="$(get "$url")"
    check "$site cache: one stable address per image" shows "$out" cache
    head="$(answer "$(image_of "$site" "$out")")"
    check "$site cache: the new image may be kept for a year" [ "$(header "$head" cache-control)" = 'public, max-age=31536000, immutable' ]
    check "$site cache: it is an image" has "$(header "$head" content-type)" image/
    check "$site cache: it sets no cookie" [ -z "$(header "$head" set-cookie)" ]
    check "$site cache: the same address after the image exists" [ "$(image_of "$site" "$(get "$url")")" = "$(image_of "$site" "$out")" ]
    # A signature that is not YOOtheme's gets nothing, and nothing is marked for a year.
    head="$(answer "$(image_of "$site" "$out" | sed -E 's/lab-wide-[0-9a-f]+/lab-wide-00000000/; s/hash=[0-9a-f]+/hash=00000000/')")"
    check "$site cache: a forged address is refused" lacks "$head" immutable
done
finish
