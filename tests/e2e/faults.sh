#!/usr/bin/env bash
# What a visitor sees when the plugin breaks: the page with YOOtheme's own image addresses, and a log line for the owner. Each
# fault is thrown at the start of one of the plugin's own functions, or a file is missing or cut short, in the lab's copy.
# All of it is undone again, also when the script stops.
#
# Usage: tests/e2e/faults.sh <site>   (after images.sh, which installs the plugin and the page)
# On the two sites with the newest PHP a deprecation in the plugin fails this too, also on a path only a fault reaches.
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
site="$1"
[[ -n "${base[$site]:-}" ]] || { echo "faults: unknown site '$site' ($all_sites)" >&2; exit 2; }
plugin="$(folder "$site")"
core=modules/yooedge
url="$(page_url "$site")"

repair() { # puts every changed or hidden file back
    compose exec -T "$site" sh -c "find $plugin -depth -name '*.fault' | while read -r f; do rm -rf \"\${f%.fault}\"; mv \"\$f\" \"\${f%.fault}\"; done"
}
trap 'repair || true; look_at_files "$site" usual' EXIT
inject() { # <file> <function>
    # shellcheck disable=SC2016 # PHP code
    compose exec -T "$site" php -r '
        [, $file, $function] = $argv;
        $code = preg_replace("/(function {$function}\([^{;]*\{)/", "$1 throw new \\Error(\"injected fault\");", $old = file_get_contents($file), 1, $n);
        $n === 1 || exit(1);
        rename($file, "$file.fault"); file_put_contents($file, $code);' "$plugin/$1" "$2"
}
hide() { compose exec -T "$site" mv "$plugin/$1" "$plugin/$1.fault"; }
cut_short() { compose exec -T "$site" sh -c "mv '$plugin/$1' '$plugin/$1.fault' && head -c \$((\$(wc -c <'$plugin/$1.fault') / 2)) '$plugin/$1.fault' >'$plugin/$1'"; }
expect() { # <name> <kind of addresses> [text in the log]: one page view, its images and the log
    local out log since
    since="$(log_mark "$site")"
    out="$(get "$url")"
    check "$site $1: $(kind "$out"), ${out##*status=}" shows "$out" "$2"
    [[ "$2" != native ]] || check "$site $1: its images answer" has "$(curl -s -g -o /dev/null -w '%{http_code} %{content_type}' "$(image_of "$site" "$out")")" '200 image/'
    log="$(log_since "$site" "$since")"
    check "$site $1: no fatal error" lacks "$log" 'PHP Fatal'
    if [[ -n "${3:-}" ]]; then
        check "$site $1: the log names it" has "$log" "$3"
        check "$site $1: a few lines per page, not one per image" [ "$(grep -c '"event":"failed"' <<<"$log")" -le 8 ]
    fi
}
customizer() { # the setting in the panel, as the administrator gets it (WordPress only)
    # shellcheck disable=SC2016 # PHP code
    wp eval 'YOOtheme\Event::emit("customizer.init"); echo implode(",", array_keys(YOOtheme\app(YOOtheme\Config::class)->get("customizer.panels.advanced.fields") ?: []));'
}

look_at_files "$site" always
start="$(log_mark "$site")"
set_mode "$site" on
expect healthy edge
silent "$site" healthy "$start"
[[ "$site" != wordpress* ]] || check "$site healthy: the setting is in the panel" has "$(customizer)" image_urls,edge_images
while read -r file function stays; do
    inject "$core/src/$file.php" "$function" || { check "$site $file::$function exists" false; continue; }
    expect "fault in $file::$function" "$stays" '"event":"failed"'
    repair
done <<'FAULTS'
ResolveListener url native
TransformUrl map native
SourceGuard check native
UsageMeter key native
ThemeVersion supported native
Mode active native
OriginFallback target edge
FAULTS
if [[ "$site" == wordpress* ]]; then
    inject "$core/src/CustomizerField.php" add
    check "$site fault in the setting: the panel stays, without it" [ "$(customizer | grep -c 'image_urls')$(customizer | grep -c edge_images)" = 10 ]
    repair
fi

set_mode "$site" cache
expect "healthy, cache" cache
new_image() { # a picture made for this request, by the CMS: its status, type and Cache-Control
    compose exec -T "$site" sh -c 'rm -rf wp-content/uploads/yootheme/cache media/yootheme/cache'
    curl -s -g -o /dev/null -D - "$(image_of "$site" "$(get "$url")")" | tr -d '\r' | grep -iE '^(HTTP|content-type|cache-control)'
}
check "$site healthy: a new image may be kept for a year" has "$(new_image)" immutable
inject "$core/src/CacheHeaders.php" mark
out="$(new_image)"
check "$site fault in CacheHeaders::mark: the image comes all the same" has "$out" 'image/'
check "$site fault in CacheHeaders::mark: with YOOtheme's own lifetime" lacks "$out" immutable
repair
set_mode "$site" on

mapfile -t files < <(cd "$root" && find "$core" -name '*.php' | sort)
[[ "$site" == wordpress* ]] || files+=(src/Extension/EdgeImages.php)
for file in "${files[@]}" modules; do # an update that stopped halfway
    hide "$file"
    expect "without $file" native '"where":"boot"'
    [[ "$site" != wordpress* ]] || check "$site without $file: the owner is told" has "$(wp --user=admin eval 'do_action("admin_notices");')" 'could not start'
    repair
done
for file in "${files[@]}"; do
    cut_short "$file"
    if [[ "$file" == */autoload.php ]]; then # the cut falls after the loader: nothing is missing but the check of the other files
        expect "with half of $file" edge
    else
        expect "with half of $file" native '"event":"failed"'
    fi
    repair
done
expect repaired edge
silent "$site" "through all faults, deprecations" "$start" Deprecated # a damaged file explains a warning, never a deprecation
finish "$site faults"
