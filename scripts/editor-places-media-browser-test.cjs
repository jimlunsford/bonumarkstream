// The Location card, the Add Media tiles and the Publish card in Chrome.
// Started by scripts/editor-places-media-runtime-test.php against a
// disposable install.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, postId, pageId, out, handId] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const result = {violations: []};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}, permissions: ['geolocation'], geolocation: {latitude: 39.2014, longitude: -85.9214}});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.on('console', (message) => {
      if (/Content Security Policy|Refused to execute/i.test(message.text())) {
        result.violations.push(page.url() + ': ' + message.text());
      }
    });
    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);

    const addPlace = async (name, label) => {
      await page.locator('[data-place-create-open]').click();
      // The dialog focuses the name a moment after it opens. Typing before
      // that could be moved into the name from another field.
      await page.locator('[data-place-new-name]:focus').waitFor();
      await page.locator('[data-place-new-name]').fill(name);
      await page.locator('[data-place-new-public-label]').fill(label);
      await page.locator('[data-place-save]').click();
      await page.locator('[data-place-selected-primary]:text-is("' + name + '")').waitFor({timeout: 10000});
    };
    const shown = async () => (await page.locator('[data-place-selected-primary]').textContent()) + ' | ' + (await page.locator('[data-place-selected-secondary]').textContent());
    const mode = () => page.locator('[data-place-display-mode]').inputValue();

    // The composer: two new places, each at the position of its moment.
    await page.goto(base + '/?compose=1#stream-composer');
    await page.locator('[data-stream-body]').click();
    await page.locator('[data-local-places-toggle]').click();
    await addPlace('Cafe One', 'Columbus');
    await context.setGeolocation({latitude: 40.5, longitude: -87.5});
    await page.locator('[data-place-remove]').click();
    await addPlace('Museum Two', 'Gary');
    // A newly picked place starts with its own setting, and Show as changes
    // this post only.
    result.picked_mode = await mode();
    result.picked_shown = await shown();
    await page.locator('[data-place-display-mode]').selectOption('city');
    result.city_shown = await shown();
    await page.locator('[data-stream-body]').fill('Composed at a place.');
    await Promise.all([page.waitForNavigation(), page.locator('[data-stream-submit]').click()]);

    // The editor, for a post whose place was renamed in Local Places since.
    await page.goto(base + '/admin/edit.php?id=' + postId);
    await page.locator('[data-editor-card="location"] [data-side-card-toggle]').first().click();
    result.copy_shown = await shown();
    await page.locator('[data-place-display-mode]').selectOption('city');
    result.copy_city_shown = await shown();
    await page.locator('[data-place-change]').click();
    // The list shows no place chosen, so choosing the post's own is a change.
    result.change_value = await page.locator('[data-place-select]').inputValue();
    await page.locator('[data-place-create-open]').click();
    result.heading = await page.locator('.local-places-create-header h3').evaluate((h3) => {
      const style = getComputedStyle(h3);
      return [style.borderBottomWidth, style.marginTop, style.marginBottom, style.paddingBottom].join(' ');
    });
    await page.locator('.local-places-create-close').click();
    await Promise.all([page.waitForNavigation(), page.locator('button.publish-main-button').click()]);
    // A post whose place has a name and no ID, as from a Markdown file: it
    // shows in the picker, stays through a save, and goes with Remove.
    const hand = async () => {
      await page.goto(base + '/admin/edit.php?id=' + handId);
      const card = page.locator('[data-editor-card="location"] [data-side-card-toggle]').first();
      if (await card.getAttribute('aria-expanded') !== 'true') { await card.click(); }
      return [await shown(), await page.locator('[data-place-remove]').isVisible()];
    };
    const saved = () => Promise.all([page.waitForNavigation(), page.locator('button.publish-main-button').click()]);
    result.hand = [await hand()];
    await page.locator('[data-place-display-mode]').selectOption('area');
    result.hand_area = await shown();
    await page.locator('[data-place-display-mode]').selectOption('exact');
    await saved();
    result.hand.push(await hand());
    await page.locator('[data-place-remove]').click();
    result.hand_removed = await shown();
    await saved();
    result.hand.push(await hand());
    // The search by name reaches a place the list doesn't have, here and in
    // the composer, and Enter in it searches and sends nothing.
    result.found = {};
    for (const [kind, address, size] of [['editor', '/admin/edit.php?id=' + handId, [1440, 900]], ['composer', '/?compose=1#stream-composer', [390, 844]]]) {
      await page.setViewportSize({width: size[0], height: size[1]});
      await page.goto(base + address);
      if (kind === 'editor') {
        await hand();
      } else {
        await page.locator('[data-stream-body]').click();
        await page.locator('[data-local-places-toggle]').click();
      }
      const listed = await page.locator('[data-place-select] option').evaluateAll((all) => [all.filter((option) => option.textContent.includes('Zulu')).length, all[all.length - 1].textContent]);
      await page.locator('[data-place-search]').fill('ulu');
      await page.locator('.local-places-nearby-result').first().waitFor();
      const many = [await page.locator('.local-places-nearby-result').count(), await page.locator('[data-place-status]').textContent()];
      const before = page.url();
      await page.locator('[data-place-search]').fill('zulu caf\u00e9');
      await page.locator('[data-place-search]').press('Enter');
      await page.locator('.local-places-nearby-result:text-is("Zulu Cafe \u00b7 Hope")').click();
      result.found[kind] = {listed, many, stayed: page.url() === before, shown: await shown(), left: await page.locator('.local-places-nearby-result').count(), wide: await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)};
      await page.locator('[data-place-remove]').click();
      await page.locator('[data-place-search]').fill('nowhere at all');
      await page.locator('[data-place-status]', {hasText: 'No saved place has this in its name.'}).waitFor();
    }
    await page.setViewportSize({width: 1440, height: 900});
    // Both editors, at both widths: the Add Media tiles have one layout, and
    // no card stays over the others as the page scrolls.
    result.screens = {};
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      await page.setViewportSize({width, height});
      for (const [kind, address] of [['post', '/admin/edit.php?id=' + postId], ['page', '/admin/page-edit.php?id=' + pageId]]) {
        await page.goto(base + address);
        await page.waitForLoadState('load');
        const covered = await page.evaluate(async () => {
          const card = document.querySelector('.publish-card');
          window.scrollTo(0, 600);
          await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
          const box = card.getBoundingClientRect();
          return {position: getComputedStyle(card).position, under: Array.from(document.querySelectorAll('.editor-sidebar-column > .side-card:not(.publish-card)')).filter((other) => {
            const o = other.getBoundingClientRect();
            return o.height > 0 && o.top < box.bottom - 1 && o.bottom > box.top + 1;
          }).length};
        });
        await page.evaluate(() => window.scrollTo(0, 0));
        // The Page editor opens the window from its toolbar; the post editor's
        // Media tools card opens from its toggle too.
        if (!await page.locator('[data-open-media-picker]:visible').count()) {
          await page.locator('[data-editor-card="media"] [data-side-card-toggle]').first().click();
        }
        await page.locator('[data-open-media-picker]:visible').first().click();
        await page.locator('#media-tab-library').click();
        const tile = await page.locator('.media-picker-item').first().evaluate((item) => {
          const style = getComputedStyle(item);
          const thumb = item.querySelector('.media-picker-thumb').getBoundingClientRect();
          const title = item.querySelector('.media-picker-item-title').getBoundingClientRect();
          return [style.display, style.backgroundColor, style.color, title.top >= thumb.bottom, title.width >= item.getBoundingClientRect().width - 30];
        });
        await page.locator('[data-media-search]').fill('nothing matches this');
        const found = await page.locator('.media-picker-item:visible').count();
        await page.keyboard.press('Escape');
        result.screens[kind + '@' + width] = {covered, tile, found};
      }
    }
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
