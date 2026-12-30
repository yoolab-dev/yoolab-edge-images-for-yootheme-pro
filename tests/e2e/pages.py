#!/usr/bin/env python3
"""Writes the test page into a lab site: a page (Joomla: article) with builder elements that show resized pictures.

Usage: pages.py <wordpress|joomla|joomla54>   prints the SQL statements; lib.sh's sql() runs them.
"""
import json
import sys

wordpress = sys.argv[1] == "wordpress"
folder = "wp-content/uploads" if wordpress else "images"


def element(kind, props, children=None):
    return {k: v for k, v in {"type": kind, "props": props, "children": children}.items() if v}


def image(name, width, height, **more):
    return element("image", {"image": f"{folder}/{name}", "image_width": width, "image_height": height, **more})


grid = element("grid", {"image_width": "300", "image_height": "200", "show_image": True},
               [element("grid_item", {"image": f"{folder}/lab-{name}", "title": name}) for name in ("wide.jpg", "tall.png") * 3])
page = element("layout", {}, [element("section", {}, [element("row", {}, [element("column", {}, [
    element("text", {"content": "PAGE-ALWAYS"}),
    image("lab-wide.jpg", "640", "360"),
    image("lab-wide.jpg", "500", ""),
    image("lab-tall.png", "", "400"),
    grid,
])])])])


def value(content):
    return "CONVERT(0x" + content.encode().hex() + " USING utf8mb4)"


layout = value(f"<!-- {json.dumps(page)} -->")
if wordpress:
    print(f"""DELETE FROM #__posts WHERE post_name = 'images-lab';
INSERT INTO #__posts (post_title, post_name, post_type, post_status, post_content, post_excerpt, to_ping, pinged, post_content_filtered,
    post_date, post_date_gmt, post_modified, post_modified_gmt)
    VALUES ('Images Lab', 'images-lab', 'page', 'publish', {layout}, '', '', '', '', NOW(), NOW(), NOW(), NOW());""")
else:
    print(f"""DELETE FROM #__content WHERE alias = 'images-lab';
INSERT INTO #__content (title, alias, introtext, `fulltext`, state, catid, created, publish_up, modified, images, urls, attribs, metadata, metakey, metadesc, access, language)
    VALUES ('Images Lab', 'images-lab', '', {layout}, 1, 2, NOW(), NOW() - INTERVAL 1 DAY, NOW(), '{{}}', '{{}}', '{{}}', '{{}}', '', '', 1, '*');""")
