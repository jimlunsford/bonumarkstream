// The Location card, the Add Media tiles and the Publish card in Chrome.
// Started by scripts/editor-places-media-runtime-test.php against a
// disposable install.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, postId, pageId, out] = process.argv.slice(2);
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
      await page.locator('[data-place-new-name]').fill(name);
      await page.locator('[data-place-new-public-label]').fill(label);
      await page.locator('[data-place-save]').click();
      await page.locator('[data-place-selected-primary]', {hasText: name}).waitFor({timeout: 10000});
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
    await page.locator('[data-place-create-open]').click();
    result.heading = await page.locator('.local-places-create-header h3').evaluate((h3) => {
      const style = getComputedStyle(h3);
      return [style.borderBottomWidth, style.marginTop, style.marginBottom, style.paddingBottom].join(' ');
    });
    await page.locator('.local-places-create-close').click();
    await Promise.all([page.waitForNavigation(), page.locator('button.publish-main-button').click()]);
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
