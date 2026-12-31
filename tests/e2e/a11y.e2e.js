// What a visitor gets from the pictures who does not see them, or uses the keyboard. browser.sh runs this on the same page
// three times: with the plugin off, which is the measure, then with the setting on "on" (Cloudflare's addresses) and on
// "cache" (YOOtheme's lasting ones). The plugin changes addresses only, so everything else must be the same: each picture's
// text and size, each place Tab stops at and that the focus shows there, and what axe-core finds.
// browser.sh replaces __DATA__: the site, the browser, the page, the mode, what the first run saw.
async main => {
  const { site, browser: wanted, url, mode, before } = __DATA__;
  const sizes = { desktop: { width: 1280, height: 800 }, mobile: { width: 390, height: 800 } };
  const results = [], notes = [], seen = {};
  const check = (name, pass, detail = '') => results.push({ name: `${site} ${mode}: ${name}`, pass: !!pass, detail: pass ? '' : JSON.stringify(detail) });
  // A runner that quietly falls back to Chrome would record a test that never ran.
  const agent = await main.evaluate(() => navigator.userAgent);
  check(`runs in ${wanted}`, (/Firefox\//.test(agent) ? 'firefox' : /Chrome\//.test(agent) ? 'chrome' : 'webkit') === wanted, agent);

  // What the first list has and the second has not, each entry counted.
  const less = (list, other) => { const rest = [...other]; return list.filter(x => { const at = rest.indexOf(x); if (at >= 0) rest.splice(at, 1); return at < 0; }); };
  const same = (name, was, is) => check(name, was.length > 0 && JSON.stringify(was) === JSON.stringify(is), { gone: less(was, is), new: less(is, was), count: [was.length, is.length] });

  for (const [size, viewport] of Object.entries(sizes)) {
    const context = await main.context().browser().newContext({ viewport });
    main.e2eWatch?.(context); // a file lost to a change in this machine's network makes the run void, see browser.sh
    try {
      await context.addInitScript({ path: 'axe.min.js' });
      const page = await context.newPage();
      const errors = [];
      // The "ResizeObserver loop" notice is the browser postponing a layout step (UIkit), not a script that failed.
      page.on('pageerror', e => /^ResizeObserver loop/.test(e.message) || errors.push(e.message));
      await page.goto(url, { waitUntil: 'load' });
      await page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; }' });
      await page.evaluate(async () => {
        for (let y = 0; y < document.body.scrollHeight; y += 300) { scrollTo(0, y); await new Promise(r => setTimeout(r, 60)); }
        scrollTo(0, 0);
      });
      await page.waitForFunction(() => [...document.images].every(i => i.complete), null, { timeout: 20000 });

      const pictures = await page.evaluate(() => [...document.images].filter(i => /lab-(wide|tall)/.test(i.currentSrc || i.src)).map(i => {
        const box = i.getBoundingClientRect();
        // Whole pixels, one off allowed for: Cloudflare is not here, so a picture of "on" is the original in the same frame.
        return { text: i.getAttribute('alt'), box: `${Math.round(box.width)}x${Math.round(box.height)}`, role: i.getAttribute('role'), hidden: !!i.closest('[aria-hidden="true"]'), loaded: i.naturalWidth > 0, edge: /cdn-cgi/.test(i.currentSrc) || /cdn-cgi/.test(i.srcset) };
      }));

      // Tab from the top until the focus leaves the page or comes round again.
      const stops = [];
      const look = `(el => [el, el.parentElement].filter(Boolean).map(e => { const s = getComputedStyle(e); return [s.outlineStyle, s.outlineWidth, s.outlineColor, s.boxShadow, s.backgroundColor, s.color, s.textDecorationLine].join(' '); }).join('|'))`;
      while (stops.length < 80) {
        await page.keyboard.press('Tab');
        await page.waitForTimeout(40); // Firefox moves the focus a moment after the key
        const stop = await page.evaluate(`(() => {
          const el = document.activeElement;
          if (!el || el === document.body || el === document.documentElement) return null;
          const all = window.e2eStops ??= [];
          if (all.includes(el)) return null;
          all.push(el);
          const name = (el.getAttribute('aria-label') || el.textContent.trim() || [...el.querySelectorAll('img')].map(i => i.alt).join(' ') || '').replace(/\\s+/g, ' ').slice(0, 60);
          return { what: el.localName + ' "' + name + '" ' + (el.getAttribute('href') ?? ''), look: ${look}(el) };
        })()`);
        if (!stop) break;
        stops.push(stop);
      }
      const calm = await page.evaluate(`(() => { document.activeElement?.blur?.(); return (window.e2eStops ?? []).map(${look}); })()`);
      const walk = stops.map((s, n) => `${s.what} ${s.look !== calm[n] ? 'shown' : 'not shown'}`);

      // axe-core, every rule. A finding is named by its rule and its element, without the picture's address.
      const axe = await page.evaluate(async () => {
        const found = await window.axe.run(document, { resultTypes: ['violations'] });
        const plain = html => html.replace(/ (src|srcset|data-src|data-srcset|sizes)="[^"]*"/g, '').replace(/\s+/g, ' ').slice(0, 160);
        return { rules: found.passes.length + found.violations.length, violations: found.violations.flatMap(v => v.nodes.map(n => `${v.id} (${v.impact}): ${plain(n.html)}`)) };
      });

      const now = seen[size] = { texts: pictures.map(p => p.text), boxes: pictures.map(p => `${p.text} ${p.box}`), roles: pictures.map(p => `${p.role} ${p.hidden}`), walk, violations: axe.violations };
      check(`${size}: nine pictures, all there`, pictures.length === 9 && pictures.every(p => p.loaded), pictures);
      check(`${size}: every picture has its text`, pictures.every(p => /^(Wide|Tall) picture/.test(p.text ?? '')), now.texts);
      check(`${size}: the addresses are those of this mode`, pictures.every(p => p.edge === (mode === 'on')), pictures);
      check(`${size}: axe-core looked at the page`, axe.rules >= 15, axe.rules);
      check(`${size}: Tab reaches the linked pictures`, walk.filter(s => /#measure-/.test(s)).length === 2 && walk.filter(s => /#measure-/.test(s)).every(s => s.endsWith(' shown')), walk);
      check(`${size}: no script error`, errors.length === 0, errors);
      const was = before?.[size];
      if (was) {
        same(`${size}: the pictures keep their texts`, was.texts, now.texts);
        same(`${size}: the pictures keep their place and size`, was.boxes, now.boxes);
        same(`${size}: assistive technology meets the same pictures`, was.roles, now.roles);
        same(`${size}: Tab stops at the same places in the same order`, was.walk, now.walk);
        const more = less(now.violations, was.violations);
        check(`${size}: axe-core finds nothing it does not find without the plugin`, more.length === 0, more);
      } else {
        notes.push(`${site} ${size}: ${walk.length} Tab stops; axe-core, ${axe.rules} rules, on the page without the plugin: ${axe.violations.length ? [...new Set(axe.violations)].join('; ') : 'nothing'}`);
      }
    } finally { await context.close(); }
  }
  return JSON.stringify({ seen, results, notes });
}
