# shellcheck shell=bash disable=SC2034,SC2016
# Shared by run.sh, images.sh, browser.sh, faults.sh and upgrade.sh. Start the lab first: tests/e2e/lab/setup.sh
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
slug=yoolab-edge-images-for-yootheme-pro
lab="edgeimages-hardening-lab${LANE:+-$LANE}" # the containers are named after it; LANE: a copy, see lab/compose.sh
host="$([[ -n "${LANE:-}" ]] && echo "127.0.0.$((LANE + 1))" || echo localhost)"
# A name that starts with "wordpress" is a WordPress site, any other a Joomla site. The last two run the newest PHP.
all_sites="wordpress joomla joomla54 wordpress-php86 joomla-php85"
declare -A base=([wordpress]="http://$host:8890" [joomla]="http://$host:8891" [joomla54]="http://$host:8892"
    [wordpress-php86]="http://$host:8893" [joomla-php85]="http://$host:8894")
declare -A database=([wordpress]=wordpress [joomla]=joomla6 [joomla54]=joomla54 [wordpress-php86]=wordpress86 [joomla-php85]=joomla85)
failed=0
passed=0

compose() { "$here/lab/compose.sh" "$@"; }
cms() { if [[ "$1" == wordpress* ]]; then echo wordpress; else echo joomla; fi; } # <site>
folder() { if [[ "$1" == wordpress* ]]; then echo "wp-content/plugins/$slug"; else echo plugins/system/edgeimages; fi; } # <site>: the plugin's files
wp() { wp_on "${site:-wordpress}" "$@"; } # on the site the script works on
wp_on() { docker exec -i "$lab-wp-cli${1#wordpress}-1" wp "${@:2}" 2>/dev/null; } # <site> <arguments>; wp-cli stays on: a new container per command takes a second
prefix() { if [[ "$1" == wordpress* ]]; then echo wp_; else compose exec -T "$1" php -r 'include "configuration.php"; echo (new JConfig)->dbprefix;'; fi; }
sql() { # <site> [statement]: the statement, or stdin; #__ is the site's prefix
    local statement="${2-}"
    [[ $# -gt 1 ]] || statement="$(cat)"
    compose exec -T db mariadb -uroot -plab-local "${database[$1]}" -N <<<"${statement//#__/$(prefix "$1")}"
}
check() { # <name> <command...>: one line per check
    local name="$1"
    shift
    if "$@"; then passed=$((passed + 1)); else echo "FAIL $name"; failed=1; fi
}
has() { [[ "$1" == *"$2"* ]]; }
lacks() { [[ "$1" != *"$2"* ]]; }
finish() { echo "$1: $passed passed, $([[ $failed == 0 ]] && echo "none failed" || echo "with failures")"; exit "$failed"; }

page_url() { # <site> [page]: the test page, or another one of pages.py
    [[ "$1" == wordpress* ]] && echo "${base[$1]}/${2:-images-lab}/" || echo "${base[$1]}/component/content/article/${2:-images-lab}?catid=2"
}
get() { curl -sL -g --max-time 60 -w '\nstatus=%{http_code}' "$@"; }
count() { { grep -oE "$1" <<<"$2" || true; } | wc -l; }
# Whose addresses the page's images have: edge (Cloudflare), cache (one stable address each), native (YOOtheme's own) or mixed.
# "native" also stands for a page where YOOtheme already links the finished files.
kind() {
    local edge stable own
    edge="$(count '/cdn-cgi/image/' "$1")"
    stable="$(count '/yootheme/cache/[^" ,?]*\?src=[^" ]*hash=' "$1")"
    own="$(count '(/yootheme/cache/|yootheme=cache/|p=cache/)' "$1")"
    if ((edge > 0 && own == 0)); then echo edge
    elif ((edge == 0 && own > 0 && stable == own)); then echo cache
    elif ((edge == 0 && own > 0)); then echo native
    else echo "mixed ($edge edge, $stable stable, $own own)"; fi
}
shows() { # <html> <kind>: a whole page with its images, no fault visible
    has "$1" status=200 && has "$1" '</html>' && has "$1" PAGE-ALWAYS && [ "$(kind "$1")" = "$2" ] && lacks "$1" 'Fatal error' && lacks "$1" 'injected fault'
}
image_of() { # <site> <html>: the first image made by this server, as an address a browser would ask for
    local path
    path="$(grep -oE '(src|srcset|data-src)="[^" ]*(/yootheme/cache/|yootheme=cache/|p=cache/)[^" ]*' <<<"$2" | head -n 1 | cut -d'"' -f2 | sed 's/&amp;/\&/g')"
    [[ "$path" == http* ]] && echo "$path" || echo "${base[$1]}$path"
}
set_mode() { # <site> <''|test|on|cache|r2>: the setting as the customizer saves it
    if [[ "$1" == wordpress* ]]; then
        wp eval "\$c = json_decode((string) get_theme_mod('config'), true) ?: []; \$c['edge_images'] = '$2'; set_theme_mod('config', json_encode(\$c, JSON_UNESCAPED_SLASHES));" >/dev/null
    else
        compose exec -T -e MODE="$2" "$1" php -r '
            include "configuration.php"; $j = new JConfig; $db = new mysqli($j->host, $j->user, $j->password, $j->db);
            $row = $db->query("SELECT id, params FROM {$j->dbprefix}template_styles WHERE template = \"yootheme\" AND home = \"1\"")->fetch_assoc();
            $p = json_decode($row["params"], true); $c = json_decode($p["config"] ?? "{}", true) ?: [];
            $c["edge_images"] = getenv("MODE"); $p["config"] = json_encode($c);
            $db->execute_query("UPDATE {$j->dbprefix}template_styles SET params = ? WHERE id = ?", [json_encode($p), $row["id"]]);'
        compose exec -T "$1" sh -c 'rm -rf cache/com_* cache/_system administrator/cache/_system'
    fi
}
fixtures() { # <site>: clean addresses, two pictures and a page of image elements
    local pictures=images
    [[ "$1" != wordpress* ]] || pictures=wp-content/uploads
    if [[ "$1" == wordpress* ]]; then
        wp option update permalink_structure '/%postname%/' >/dev/null
        compose exec -T "$1" sh -c 'printf "RewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %%{REQUEST_FILENAME} !-f\nRewriteCond %%{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n" >.htaccess'
        wp rewrite flush >/dev/null
    else
        compose exec -T "$1" sh -c 'cp htaccess.txt .htaccess; chmod u+w configuration.php; sed -i "s/\$sef = .*/\$sef = true;/; s/\$sef_rewrite = .*/\$sef_rewrite = true;/" configuration.php; chown www-data: .htaccess configuration.php'
    fi
    # shellcheck disable=SC2016 # PHP code
    compose exec -T -e FOLDER="$pictures" "$1" php -r '
        @mkdir(getenv("FOLDER"), 0755, true);
        foreach (["lab-wide.jpg" => [1600, 900], "lab-tall.png" => [900, 1400]] as $name => [$w, $h]) {
            $i = imagecreatetruecolor($w, $h);
            for ($x = 0; $x < $w; $x += 20) { imagefilledrectangle($i, $x, 0, $x + 19, $h, imagecolorallocate($i, $x % 255, 90, 160)); }
            str_ends_with($name, "png") ? imagepng($i, getenv("FOLDER") . "/$name") : imagejpeg($i, getenv("FOLDER") . "/$name");
        }'
    compose exec -T "$1" sh -c "chown -R www-data: '$pictures'"
    python3 -I "$here/pages.py" "$1" | sql "$1"
}
install_zip() { # <site> <zip on this machine>, through the CMS's own installer; $said is what the installer answered
    local status=0
    said=
    if [[ "$1" == wordpress* ]]; then
        compose cp "$2" "$1:/var/www/html/edgeimages-test.zip" >/dev/null 2>&1
        said="$(docker exec -i "$lab-wp-cli${1#wordpress}-1" wp plugin install /var/www/html/edgeimages-test.zip --force --activate 2>&1)" || status=$?
        compose exec -T "$1" rm -f edgeimages-test.zip
    else
        compose cp "$2" "$1:/var/www/html/tmp/plugin.zip" >/dev/null 2>&1
        compose exec -T "$1" chown -R www-data: tmp
        said="$(compose exec -T -u www-data "$1" php cli/joomla.php extension:install --path=tmp/plugin.zip -n 2>&1)" || status=$?
    fi
    return "$status"
}
switch() { # <site> <on|off>; Joomla in the database, because 5.4 has no extension:enable command
    if [[ "$1" == wordpress* ]]; then
        wp plugin "$([[ $2 == on ]] && echo activate || echo deactivate)" "$slug" >/dev/null || true
    else
        sql "$1" "UPDATE #__extensions SET enabled = $([[ $2 == on ]] && echo 1 || echo 0) WHERE element = 'edgeimages' AND folder = 'system'"
    fi
}
runs() { # <site>: the versions under test, for the record of a run
    if [[ "$1" == wordpress* ]]; then
        echo "$1: WordPress $(wp_on "$1" core version), YOOtheme Pro $(wp_on "$1" theme get yootheme --field=version), PHP $(compose exec -T "$1" php -r 'echo PHP_VERSION;')"
    else
        # shellcheck disable=SC2016 # PHP code
        compose exec -T "$1" php -r 'define("_JEXEC", 1); require "libraries/src/Version.php";
            echo $argv[1], ": Joomla ", (new Joomla\CMS\Version())->getShortVersion(), ", YOOtheme Pro ", simplexml_load_file("templates/yootheme/templateDetails.xml")->version, ", PHP ", PHP_VERSION, "\n";' "$1"
    fi
}
log_mark() { # <site>: writes a line of its own into the site's log, and prints it
    local line="e2e-$EPOCHSECONDS-$RANDOM$RANDOM$RANDOM"
    # shellcheck disable=SC2016 # sh expands it
    docker exec "$lab-$1-1" sh -c 'echo "$1" >/proc/1/fd/2' sh "$line"
    echo "$line"
}
log_since() { # <site> <that line>: what the web server and PHP logged after it. Docker collects the output with a delay: a second line, written now, shows that nothing is missing
    local end from="${2#e2e-}" text
    end="$(log_mark "$1")"
    for _ in $(seq 200); do
        if text="$(docker logs --since "${from%%-*}" "$lab-$1-1" 2>&1 | awk -v from="$2" -v to="$end" \
            'index($0, to) { end = 1 } start && !end { print } index($0, from) { start = 1 } END { exit !(start && end) }')"; then
            echo "$text"
            return
        fi
        sleep 0.05
    done
    echo "FAIL $1: the log does not show the lines written into it" >&2
    return 1
}
silent() { # <site> <when> <a line of log_mark> [kinds]: since then PHP reported nothing about this plugin (its files, its name).
    # Counted: every kind, or only those named. What PHP says about other code is printed as a note. Only the sites on the
    # newest PHP report everything; the others keep their images' list, without notices and deprecations.
    local said ours kinds="${4:-Deprecated|Notice|Warning|Fatal error|Parse error|Recoverable fatal error}"
    said="$(log_since "$1" "$3" | { grep -oE 'PHP (Deprecated|Notice|Warning|Fatal error|Parse error|Recoverable fatal error):.*' || true; } | sed -E 's/, referer: .*//' | sort | uniq -c | sort -rn)"
    ours="$({ grep -iE 'edge.?images|yooedge' || true; } <<<"$said" | { grep -E "PHP ($kinds):" || true; })"
    { grep -viE 'edge.?images|yooedge' || true; } <<<"$said" | sed -E "/^\$/d; s/^ *([0-9]+) /note $1 $2, PHP about other code, \\1 times: /" | cut -c1-400
    check "$1 $2: PHP reports nothing about the plugin" [ -z "$ours" ]
    [[ -z "$ours" ]] || sed -E 's/^ *([0-9]+) /    \1 times: /' <<<"$ours" | cut -c1-600
}
look_at_files() { # <site> <always|usual>: PHP looks at changed files every 2 s; a script that changes them all the time lets it look at every request.
    # Everything else runs with that default, as real sites do: it counts in the load test and in an update.
    # shellcheck disable=SC2016 # sh expands it
    docker exec "$lab-$1-1" sh -c '
        old="$(cat /proc/1/task/1/children)" ini=/usr/local/etc/php/conf.d/zz-e2e.ini
        if [ "$1" = always ]; then echo opcache.revalidate_freq=0 >"$ini"; else rm -f "$ini"; fi
        apache2ctl graceful 2>/dev/null
        for process in $old; do # done when the last process with the old setting is gone
            n=0
            while [ -d "/proc/$process" ] && [ "$n" -lt 200 ]; do n=$((n + 1)); sleep 0.05; done
        done' sh "$2"
}
side_by_side() { # <script> <sites...>: one job per site, each with its own container, database and browser; the output comes site by site
    local script="$1" out site status=0
    local -A jobs=()
    shift
    out="$(mktemp -d)"
    # Cut off: stops every process of each job, then waits until the site is cleaned up.
    trap 'kill -- "${jobs[@]/#/-}" 2>/dev/null; while kill -0 -- "${jobs[@]/#/-}" 2>/dev/null; do sleep 0.2; done; exit 1' INT TERM
    for site in "$@"; do
        setsid "$script" "$site" </dev/null >"$out/$site" 2>&1 &
        jobs[$site]=$!
    done
    for site in "$@"; do
        wait "${jobs[$site]}" || status=1
        cat "$out/$site"
    done
    rm -rf "${out:?}"
    return "$status"
}
