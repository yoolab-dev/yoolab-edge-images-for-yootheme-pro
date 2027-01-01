#!/usr/bin/env python3
"""Writes the test page into a lab site: a page (Joomla: article) with builder elements that show resized pictures.

Usage: pages.py <site> [gallery]   prints the SQL statements; lib.sh's sql() runs them.
  gallery: a second page instead, with more pictures (works.py)
"""
import json
import sys

wordpress = sys.argv[1].startswith("wordpress")
folder = "wp-content/uploads" if wordpress else "images"


def element(kind, props, children=None):
    return {k: v for k, v in {"type": kind, "props": props, "children": children}.items() if v}


def image(name, width, height, **more):  # each with a text for those who do not see it: a11y.e2e.js looks for it
    text = f"{'Wide' if 'wide' in name else 'Tall'} picture {width or 'auto'} by {height or 'auto'}"
    return element("image", {"image": f"{folder}/{name}", "image_alt": text, "image_width": width, "image_height": height, **more})


def grid(width, height, pictures):
    return element("grid", {"image_width": str(width), "image_height": str(height), "show_image": True},
                   [element("grid_item", {"image": f"{folder}/lab-{name}", "image_alt": f"{name[:4].title()} picture {number} of the grid", "title": name})
                    for number, name in enumerate(pictures, 1)])


if sys.argv[2:] == ["gallery"]:
    title, alias = "Images Lab Gallery", "images-lab-gallery"
    elements = [image("lab-wide.jpg", "1280", "720"), grid(400, 300, ("wide.jpg", "tall.png") * 12)]
else:
    title, alias = "Images Lab", "images-lab"
    elements = [
        image("lab-wide.jpg", "640", "360", link="#measure-one"),
        image("lab-wide.jpg", "500", ""),
        image("lab-tall.png", "", "400", link="#measure-two"),
        grid(300, 200, ("wide.jpg", "tall.png") * 3),
    ]
page = element("layout", {}, [element("section", {}, [element("row", {}, [element("column", {}, [element("text", {"content": "PAGE-ALWAYS"}), *elements])])])])


def value(content):
    return "CONVERT(0x" + content.encode().hex() + " USING utf8mb4)"


layout = value(f"<!-- {json.dumps(page)} -->")
if wordpress:
    print(f"""DELETE FROM #__posts WHERE post_name = '{alias}';
INSERT INTO #__posts (post_title, post_name, post_type, post_status, post_content, post_excerpt, to_ping, pinged, post_content_filtered,
    post_date, post_date_gmt, post_modified, post_modified_gmt)
    VALUES ('{title}', '{alias}', 'page', 'publish', {layout}, '', '', '', '', NOW(), NOW(), NOW(), NOW());""")
else:
    print(f"""DELETE FROM #__content WHERE alias = '{alias}';
INSERT INTO #__content (title, alias, introtext, `fulltext`, state, catid, created, publish_up, modified, images, urls, attribs, metadata, metakey, metadesc, access, language)
    VALUES ('{title}', '{alias}', '', {layout}, 1, 2, NOW(), NOW() - INTERVAL 1 DAY, NOW(), '{{}}', '{{}}', '{{}}', '{{}}', '', '', 1, '*');""")
