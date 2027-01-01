#!/usr/bin/env python3
"""The pages of a load test, which compares them with the plugin off and on.

Usage: python3 tests/e2e/works.py <a site of the lab> <prepare|address>   (after the plugin is installed and on)
  prepare: the test page, a gallery of 25 pictures, the setting on "cache", and every picture made
  address: the two pages, one full address per line

"cache" is what a site without Cloudflare in front of it runs: its own server makes the pictures, and the plugin gives each
one a lasting address. With "on" the page links /cdn-cgi/, which only Cloudflare answers. The pictures exist before the load:
YOOtheme's own addresses change once they do, and a page would change in the middle of a run.
"""

import html
import re
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urljoin
from urllib.request import urlopen

if len(sys.argv) != 3 or sys.argv[2] not in ("prepare", "address"):
    sys.exit("usage: works.py <a site of the lab> <prepare|address>")
site, mode = sys.argv[1:]

LAB = r"""
source "$1"; site="$2"
[[ -n "${base[$site]:-}" ]] || { echo "works: unknown site '$site' ($all_sites)" >&2; exit 2; }
pages=("$(page_url "$site")" "$(page_url "$site" images-lab-gallery)")
if [[ "$3" == prepare ]]; then
    fixtures "$site"
    python3 -I "$here/pages.py" "$site" gallery | sql "$site"
    set_mode "$site" cache
fi
for page in "${pages[@]}"; do
    for _ in $(seq 20); do # PHP takes up to 2 s to see changed files
        if [[ "$3" == address ]]; then has "$(get "$page")" PAGE-ALWAYS; else shows "$(get "$page")" cache; fi && continue 2
        [[ "$3" == prepare ]] || { echo "works: $page is not there yet, run tests/e2e/works.py $site prepare first" >&2; exit 2; }
        sleep 0.5
    done
    echo "works: $page does not show the plugin's addresses: install it on $site and switch it on first" >&2
    exit 2
done
printf '%s\n' "${pages[@]}"
"""
lab = subprocess.run(["bash", "-euo", "pipefail", "-c", LAB, "works", str(Path(__file__).with_name("lib.sh")), site, mode], check=False, stdout=subprocess.PIPE, text=True)
if lab.returncode or mode == "address":
    print(lab.stdout, end="")
    sys.exit(lab.returncode)


def get(address):
    try:
        with urlopen(address, timeout=60) as answer:
            return answer.status, answer.headers.get_content_type(), answer.read()
    except HTTPError as error:
        return error.code, error.headers.get_content_type(), b""


for page in lab.stdout.split():
    found = re.findall(r'[^\s"]*/yootheme/cache/[^\s"]+', get(page)[2].decode())  # every size, not only what one browser takes
    pictures = sorted({urljoin(page, html.unescape(address)) for address in found})
    with ThreadPoolExecutor(8) as pool:
        answers = pool.map(get, pictures)
        bad = [f"{picture}: {status} {kind}" for picture, (status, kind, _) in zip(pictures, answers) if status != 200 or not kind.startswith("image/")]
    if bad or not pictures:
        sys.exit(f"works: {len(bad)} of {len(pictures)} pictures of {page} do not come, the first: {bad[:1]}")
    print(f"{page}: {len(pictures)} pictures")
