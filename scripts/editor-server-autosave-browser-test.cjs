// Drives the editors of a disposable install in Chrome until autosave stores
// each post on the server, then saves it, refused and accepted, and reopens
// it. Started by scripts/editor-server-autosave-runtime-test.php, which seeds
// the records, reads the database at each point, and checks the results.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+(\/.*)?$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    const origin = new URL(base).origin;
    await context.route('**/*', (route) => (new URL(route.request().url()).origin === origin ? route.continue() : route.abort()));
    const page = await context.newPage();
    page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
    page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));
    // The editor autosaves every 30 seconds; the test moves its clock on.
    await page.clock.install();

    // Reports a point and waits until the PHP side has read the database.
    const point = async (name, data) => {
      console.log('POINT ' + name + ' ' + JSON.stringify(data));
      const flag = path.join(out, 'continue-' + name);
      for (let waited = 0; !fs.existsSync(flag); waited += 50) {
        if (waited > 30000) { throw Error('The test did not read point ' + name + '.'); }
        await new Promise((resolve) => setTimeout(resolve, 50));
      }
    };
    const isAutosave = (method) => (response) => response.request().method() === method && new URL(response.url()).pathname.endsWith('/admin/autosave.php');
    // Opens an editor and waits until it has asked the server for an autosave;
    // returns whether it offers to restore one.
    const open = async (url) => {
      const asked = page.waitForResponse(isAutosave('GET'));
      await page.goto(base + url);
      await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
      await (await asked).finished();
      await new Promise((resolve) => setTimeout(resolve, 750));
      return page.locator('[data-autosave-banner]').evaluate((banner) => !banner.hidden && banner.style.display !== 'none');
    };
    const typeInVisual = async (text) => {
      if ((await page.locator('[data-bonumark-editor]').getAttribute('data-current-mode')) !== 'visual') {
        await page.locator('#editor-tab-visual').click();
      }
      await page.locator('#visual-editor p').last().click();
      await page.keyboard.press('End');
      await page.keyboard.type(text);
    };
    const autosave = async () => {
      const saved = page.waitForResponse(isAutosave('POST'));
      await page.clock.runFor(31000);
      const response = await saved;
      await response.finished();
      if (!response.ok()) { throw Error('Autosave failed: ' + response.status()); }
    };
    const save = async () => {
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
    };
    const notice = () => page.locator('.admin-content').first().innerText().then((text) => text.slice(0, 400));

    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);

    // The server refuses a Stream Post's save that takes another post's
    // slug, and a published Page's save that changes its live URL unconfirmed.
    for (const [kind, url, slugField, refusedSlug] of [
      ['post', '/admin/edit.php?type=published&file=server-post.md', '#stream_slug', 'server-other-post'],
      ['page', '/admin/page-edit.php?type=published&file=server-page.md', '#page_slug', 'server-page-moved'],
    ]) {
      await open(url);
      await typeInVisual(' Autosaved text.');
      await autosave();
      await point(kind + '-autosaved', {kind});
      await page.locator(slugField).evaluate((field, value) => { field.value = value; }, refusedSlug);
      await save();
      const refusal = await notice();
      const offeredAfterRefusal = await open(url);
      await point(kind + '-refused', {kind, notice: refusal, banner: offeredAfterRefusal});
      await typeInVisual(' Saved for real.');
      await save();
      await point(kind + '-saved', {kind, banner: await open(url)});
    }

    // A new Page, saved from Admin → Pages → New.
    await open('/admin/page-new.php');
    await page.locator('#page_title').fill('Server New Page');
    await page.locator('#editor-tab-markdown').click();
    await page.locator('#body_markdown').fill('First paragraph of a new Page. Autosaved text.');
    await page.locator('#body_markdown').dispatchEvent('input');
    await autosave();
    await point('new-page-autosaved', {kind: 'new-page'});
    await save();
    await point('new-page-saved', {kind: 'new-page', banner: await open('/admin/page-new.php')});

    await context.close();
  } finally {
    await browser.close();
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
