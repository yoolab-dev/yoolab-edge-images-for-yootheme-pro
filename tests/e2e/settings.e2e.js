// The setting in YOOtheme's customizer, and on Joomla the options of the plugin, as an administrator with a screen reader
// meets them: every field must have a name, and the one the page shows beside it. browser.sh replaces __DATA__.
async page => {
  const { login, customizer, options, r2 } = __DATA__;
  const done = [], errors = [];
  // The "ResizeObserver loop" notice is the browser postponing a layout step (UIkit), not a script that failed.
  page.on('pageerror', error => /^ResizeObserver loop/.test(error.message) || errors.push(error.message));
  const check = (name, ok, detail = '') => {
    if (!ok) throw new Error(`FAIL ${name}: ${JSON.stringify(detail)}`);
    done.push(name);
  };

  // WordPress puts the focus into the user field 200 ms after the page was read, and text typed then lands in the wrong
  // field: fill until both fields hold their text. Then wait for the form to be gone, not for a quiet network: WebKit
  // calls the page loaded before the redirect.
  await page.goto(login.url);
  for (let tries = 0; tries < 30; tries++) {
    await page.locator(login.user).fill('admin');
    await page.locator(login.password).fill('yootheme-local-123');
    if ((await page.locator(login.user).inputValue()) === 'admin' && (await page.locator(login.password).inputValue()) === 'yootheme-local-123') break;
    await page.waitForTimeout(100);
  }
  await page.locator(login.submit).click();
  await page.locator(login.user).waitFor({ state: 'detached', timeout: 30000 });

  // A new site greets the first visit to the editor with a "What's New" window.
  const news = page.getByText("What's New in YOOtheme Pro");
  await page.addLocatorHandler(news, async () => {
    await page.keyboard.press('Escape');
    await news.waitFor({ state: 'hidden' });
  });

  await page.goto(customizer);
  await page.getByRole('link', { name: 'Settings', exact: true }).click();
  await page.getByRole('link', { name: 'Advanced', exact: true }).click();
  const heading = page.getByRole('heading', { name: 'Edge Images', exact: true }).filter({ visible: true });
  await heading.waitFor();
  check('the setting stands in Settings, Advanced', await heading.count() === 1);
  const select = page.getByRole('combobox', { name: 'Edge Images', exact: true });
  const names = await page.locator('select:visible').evaluateAll(all => all.map(e => `${e.getAttribute('aria-label')}: ${[...e.options].map(o => o.value).join(',')}`));
  check('a screen reader says its name', await select.count() === 1, names);
  check('it is our setting', await select.locator('option').evaluateAll(all => all.map(o => o.value).join()) === ',test,on,cache,r2', names);
  await select.focus();
  check('the keyboard reaches it', await select.evaluate(el => el === document.activeElement));
  check('it says how the zone stands', await page.getByText('Zone check:').filter({ visible: true }).count() === 1);

  if (options) {
    await page.goto(options);
    const fields = page.locator('[name^="jform[params]"]:visible');
    await page.getByRole('tab', { name: r2 }).click();
    await fields.first().waitFor();
    const labels = await fields.evaluateAll(all => all.map(e => (e.labels?.[0]?.textContent ?? e.getAttribute('aria-label') ?? '').trim().replace(/\s+/g, ' ')));
    check('each option of the plugin has a name', labels.length === 6 && labels.every(Boolean) && new Set(labels).size === 6, labels);
  }
  check('no JavaScript errors', errors.length === 0, errors);
  return done;
}
