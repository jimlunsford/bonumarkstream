// The Page editor in Chrome, for page-values-follow-runtime-test.php: what
// Slug and the address read as the title is typed.
const { chromium } = require('playwright-core');

const [, , base, password, ids] = process.argv;
const pages = JSON.parse(ids);

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox'] });
  const result = { errors: [] };
  try {
    const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
    page.on('pageerror', (error) => result.errors.push(String(error)));
    page.on('console', (message) => { if (message.type() === 'error') { result.errors.push(message.text()); } });
    await page.goto(base + '/admin/login.php');
    await page.fill('[name="username"]', 'owner');
    await page.fill('[name="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('[name="password"]', 'Enter')]);
    const read = () => page.evaluate(() => {
      const slug = document.querySelector('#page_slug').value;
      const address = document.querySelector('[data-page-permalink-preview]').textContent;
      return [slug, address, document.querySelector('#page_final_url').value.endsWith(address)];
    });
    const open = (id) => page.goto(base + '/admin/page-edit.php?id=' + id);

    await open(pages.own);
    await page.fill('#page_title', 'Rowing at dawn');
    result.own = await read();
    await open(pages.public);
    await page.fill('#page_title', 'Diving at dawn');
    result.public = await read();
    await open(pages.retyped);
    await page.fill('#page_title', 'Fishing at dawn');
    await page.evaluate(() => document.querySelector('[data-editor-card="page-url"]').classList.remove('is-collapsed'));
    await page.fill('#page_slug', 'fishing');
    result.retyped = await read();
    await Promise.all([page.waitForNavigation(), page.click('.publish-main-button')]);
    // Left and come back to with the browser's Back, which puts the fields
    // back as they were.
    page.on('dialog', (dialog) => dialog.accept());
    const leaveAndGoBack = async () => {
      await page.goto(base + '/admin/pages.php');
      await page.goBack();
      await page.waitForFunction(() => document.readyState === 'complete');
      await page.waitForTimeout(300);
    };
    const show = () => page.evaluate(() => document.querySelector('[data-editor-card="page-url"]').classList.remove('is-collapsed'));
    await open(pages.back);
    await page.fill('#page_title', 'Diving bell at dawn');
    await show();
    await page.fill('#page_slug', 'diving-bell');
    await leaveAndGoBack();
    result.returned = [await page.inputValue('#page_title'), ...await read()];
    await Promise.all([page.waitForNavigation(), page.click('.publish-main-button')]);
    await open(pages.typed);
    await show();
    await page.fill('#page_slug', 'my-lagoon');
    await leaveAndGoBack();
    await page.fill('#page_title', 'Lagoon at dawn');
    result.typedBefore = await read();
    await open(pages.follows);
    await page.fill('#page_title', 'Reef at dusk');
    await leaveAndGoBack();
    const restored = await read();
    await page.fill('#page_title', 'Reef at dawn');
    result.stillFollows = [restored[0], ...await read()];
    // A save that numbered the address, then Back to the form it was sent from.
    await open(pages.numbered);
    await page.fill('#page_title', 'Sailing');
    await Promise.all([page.waitForNavigation(), page.click('.publish-main-button')]);
    await page.goBack();
    await page.waitForFunction(() => document.readyState === 'complete');
    await page.waitForTimeout(300);
    await page.fill('#page_title', 'Canoes');
    result.numbered = await read();
    await Promise.all([page.waitForNavigation(), page.click('.publish-main-button')]);
    // The number taken off by the owner, before leaving and coming back.
    await open(pages.unnumbered);
    await show();
    await page.fill('#page_slug', 'kayak');
    await leaveAndGoBack();
    await Promise.all([page.waitForNavigation(), page.click('.publish-main-button')]);
    await open(pages.draft);
    result.opened = await read();
    await page.fill('#page_title', 'Sailing & Rowing');
    result.typed = await read();
    await page.fill('#page_title', 'Sailing');
    result.back = await read();
    await page.fill('#page_title', 'Sailing & Rowing');
    await Promise.all([page.waitForNavigation(), page.click('.publish-main-button')]);
  } finally {
    await browser.close();
  }
  process.stdout.write(JSON.stringify(result));
})().catch((error) => {
  process.stderr.write(String(error && error.stack ? error.stack : error));
  process.exit(1);
});
