// Drives the editors of a disposable install in Chrome until autosave stores
// each post on the server, then saves it, refused and accepted, and reopens
// it; then restores another post's server autosave. Started by scripts/editor-server-autosave-runtime-test.php, which seeds
// the records, reads the database at each point, and checks the results.
// Every wait has a time limit, and a wait that runs out says what it was
// waiting for.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out, moving, moved] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+(\/.*)?$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
const LIMIT = 15000;

// Waits for promise for at most LIMIT milliseconds. When it fails or runs
// late, the error says what the test was waiting for.
const within = async (what, promise) => {
  promise.catch(() => {});
  let timer;
  const late = new Promise((resolve, reject) => {
    timer = setTimeout(() => reject(Error('nothing happened for ' + LIMIT / 1000 + ' seconds')), LIMIT);
  });
  try {
    return await Promise.race([promise, late]);
  } catch (error) {
    throw Error('Waiting for ' + what + ': ' + String(error.message).split('\n')[0]);
  } finally {
    clearTimeout(timer);
  }
};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    // The browser's clock is in Asia/Kathmandu, UTC+05:45, so a time read
    // in the wrong zone shows.
    const context = await browser.newContext({viewport: {width: 1440, height: 900}, timezoneId: 'Asia/Kathmandu', locale: 'en-US'});
    context.setDefaultTimeout(LIMIT);
    context.setDefaultNavigationTimeout(LIMIT);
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
      asked.catch(() => {});
      await within('the editor at ' + url + ' to load', page.goto(base + url));
      await within('the editor at ' + url + ' to start', page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}));
      const response = await within('the editor at ' + url + ' to ask the server for an autosave', asked);
      await within('the server\'s autosave answer for ' + url + ' to arrive in full', response.finished());
      await new Promise((resolve) => setTimeout(resolve, 750));
      return within('the restore offer of the editor at ' + url, page.locator('[data-autosave-banner]').evaluate((banner) => !banner.hidden && banner.style.display !== 'none'));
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
      saved.catch(() => {});
      await within('the page clock to move 31 seconds on', page.clock.runFor(31000));
      const response = await within('the editor to autosave to the server', saved);
      await within('the server\'s answer to the autosave to arrive in full', response.finished());
      if (!response.ok()) { throw Error('Autosave failed: ' + response.status()); }
    };
    const save = async () => {
      await within('the save to open the next page', Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]));
    };
    const notice = () => page.locator('.admin-content').first().innerText().then((text) => text.slice(0, 400));

    await within('the sign-in page to load', page.goto(base + '/admin/login.php'));
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(password);
    await within('signing in to open Admin', Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]));

    // Copies an earlier version kept are offered. They are not used here.
    const movedOffered = await open('/admin/edit.php?id=' + moved);
    const movedSlug = await page.locator('#stream_slug').inputValue();
    if (movedOffered) { await page.locator('[data-autosave-restore]').click(); }
    await point('earlier-moved', {banner: movedOffered, slug: movedSlug, text: await page.locator('#body_markdown').inputValue()});
    const earlierOffered = await open('/admin/edit.php?type=published&file=server-post.md');
    if (earlierOffered) { await page.locator('[data-autosave-restore]').click(); }
    await point('post-earlier', {banner: earlierOffered, text: await page.locator('#body_markdown').inputValue()});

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

    // A draft whose title the site made: its copy, restored once the draft
    // was saved in another window, which the test does at the first point.
    await open('/admin/edit.php?type=draft&file=server-draft.md');
    await typeInVisual(' And more.');
    await autosave();
    await point('draft-autosaved', {kind: 'draft'});
    const draftOffered = await open('/admin/edit.php?type=draft&file=server-draft.md');
    if (draftOffered) { await page.locator('[data-autosave-restore]').click(); }
    await point('draft-restored', {
      kind: 'draft', banner: draftOffered, title: await page.locator('#stream_title').inputValue(),
      slug: await page.locator('#stream_slug').inputValue(), text: await page.locator('#body_markdown').inputValue(),
    });

    // A draft whose address changes while the server keeps a copy of its
    // text: the test saves it in Quick Edit at the first point.
    const leftOffered = await open('/admin/edit.php?id=' + moving);
    await typeInVisual(' Typed since.');
    await autosave();
    await point('moving-autosaved', {kind: 'moving', banner: leftOffered});
    const movingOffered = await open('/admin/edit.php?id=' + moving);
    if (movingOffered) { await page.locator('[data-autosave-restore]').click(); }
    await point('moving-restored', {kind: 'moving', banner: movingOffered, slug: await page.locator('#stream_slug').inputValue(), text: await page.locator('#body_markdown').inputValue()});
    await save();
    await point('moving-saved', {kind: 'moving', banner: await open('/admin/edit.php?id=' + moving)});

    // Another post's server autosave, restored: the label gives the time the
    // server kept it, in the browser's time zone.
    const offered = await open('/admin/edit.php?type=published&file=server-other-post.md');
    let label = '';
    if (offered) {
      await page.locator('[data-autosave-restore]').click();
      label = await page.locator('[data-editor-save-state]').innerText();
    }
    await point('other-restored', {kind: 'other', banner: offered, label});

    await context.close();
  } finally {
    await browser.close();
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
