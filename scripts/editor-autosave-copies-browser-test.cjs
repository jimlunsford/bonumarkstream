// Drives the editors of a disposable install in Chrome with every autosave
// request refused, and records the browser's storage at each step. Started
// by scripts/editor-autosave-copies-runtime-test.php, which seeds the records
// and checks the results.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
const result = {version: '', points: {}};
const preserved = {
  local: {
    'bonumark-editor-state:screen-controls': JSON.stringify({density: 'compact'}),
    'bonumark-editor-state:sidebar-cards': JSON.stringify({'url-card': false}),
    'another-application:setting': 'keep me',
  },
  // Kept, though the editor may change it: the mode it last used.
  mode: {'bonumark-editor-state:global': JSON.stringify({lastMode: 'visual'})},
  session: {'another-application:session': 'keep me too'},
};
result.preserved = preserved;

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  result.version = browser.version();
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.route('**/*', (route) => {
      const request = route.request();
      if (new URL(request.url()).origin !== base) { return route.abort(); }
      // Every autosave is refused, so the editor falls back to its browser copy.
      if (request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/admin/autosave.php')) {
        return route.fulfill({status: 500, contentType: 'text/plain', body: 'Autosave refused by the test.'});
      }
      return route.continue();
    });
    const page = await context.newPage();
    page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
    page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));
    // The editor autosaves every 30 seconds; the test moves its clock on.
    await page.clock.install();

    const login = async () => {
      await page.goto(base + '/admin/login.php');
      await page.locator('[name=username]').fill('owner');
      await page.locator('[name=password]').fill(password);
      await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
    };
    const storage = () => page.evaluate(() => {
      const read = (store) => {
        const values = {};
        for (let index = 0; index < store.length; index += 1) {
          const key = store.key(index);
          values[key] = store.getItem(key);
        }
        return values;
      };
      return {local: read(window.localStorage), session: read(window.sessionStorage)};
    });
    const workers = () => page.evaluate(() => ('serviceWorker' in navigator ? navigator.serviceWorker.getRegistrations().then((list) => list.length) : 0));
    const point = async (name, extra) => {
      const state = await storage();
      result.points[name] = Object.assign({local: state.local, session: state.session, workers: await workers()}, extra || {});
      console.log('POINT ' + name + ' ' + Object.keys(state.local).filter((key) => key.indexOf('bonumark-autosave:') === 0).join(' '));
    };
    const seed = async (copies) => {
      await page.evaluate(({preserved, copies}) => {
        Object.entries(preserved.local).forEach(([key, value]) => window.localStorage.setItem(key, value));
        Object.entries(preserved.mode).forEach(([key, value]) => window.localStorage.getItem(key) === null && window.localStorage.setItem(key, value));
        Object.entries(preserved.session).forEach(([key, value]) => window.sessionStorage.setItem(key, value));
        copies.forEach((key) => window.localStorage.setItem(key, JSON.stringify({title: 'Other', slug: 'other', markdown: 'A copy of another post.', savedAt: new Date().toISOString(), source: 'browser'})));
      }, {preserved, copies});
    };
    const open = async (url) => {
      await page.goto(base + url);
      await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    };
    const typeInVisual = async (text) => {
      if ((await page.locator('[data-bonumark-editor]').getAttribute('data-current-mode')) !== 'visual') {
        await page.locator('#editor-tab-visual').click();
      }
      await page.locator('#visual-editor p').last().click();
      await page.keyboard.press('End');
      await page.keyboard.type(text);
    };
    const failAutosave = async (key) => {
      await page.clock.runFor(31000);
      await page.waitForFunction((key) => window.localStorage.getItem(key) !== null, key, {timeout: 10000});
    };
    const save = async () => {
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
    };
    const signedOut = async () => {
      const response = await page.request.get(base + '/admin/index.php', {maxRedirects: 0});
      return response.status() === 302 || response.status() === 303;
    };

    await login();
    // The public site registers its service worker (the installable-app
    // setting is on); wait for it to be active, for at most 15 seconds.
    await page.goto(base + '/');
    await Promise.race([
      page.evaluate(() => ('serviceWorker' in navigator ? navigator.serviceWorker.ready.then(() => true) : false)),
      new Promise((resolve) => setTimeout(resolve, 15000)),
    ]);
    result.workers = await workers();
    const editorPath = new URL(base + '/admin/edit.php').pathname;
    const pageEditorPath = new URL(base + '/admin/page-edit.php').pathname;
    result.postKey = 'bonumark-autosave:' + editorPath + ':file:copy-post.md';
    result.otherPostKey = 'bonumark-autosave:' + editorPath + ':file:another-post.md';
    result.pageKey = 'bonumark-autosave:' + pageEditorPath + ':file:copy-page.md';
    result.otherPageKey = 'bonumark-autosave:' + pageEditorPath + ':file:another-page.md';

    // A Stream Post: autosave fails, the server refuses one save, then saves.
    await open('/admin/edit.php?type=published&file=copy-post.md');
    await seed([result.otherPostKey]);
    await typeInVisual(' Saved for real.');
    await failAutosave(result.postKey);
    await point('post-copy');
    // The server refuses a slug another Stream Post uses.
    await page.locator('#stream_slug').evaluate((field) => { field.value = 'copy-other-post'; });
    await save();
    await page.locator('[data-bonumark-editor]').waitFor({state: 'attached'});
    await point('post-refused', {notice: await page.locator('.admin-content').first().innerText().then((text) => text.slice(0, 400))});
    await typeInVisual(' Saved for real.');
    await save();
    await point('post-saved');

    // A Page: autosave fails, then the Page editor's Save saves it.
    await open('/admin/page-edit.php?type=published&file=copy-page.md');
    await seed([result.otherPageKey]);
    await typeInVisual(' Saved for real.');
    await failAutosave(result.pageKey);
    await point('page-copy');
    await save();
    await point('page-saved');

    // Each way to sign out deletes every copy.
    const allCopies = () => page.evaluate(() => Object.keys(window.localStorage).filter((key) => key.indexOf('bonumark-autosave:') === 0));
    const newPostKey = 'bonumark-autosave:' + new URL(base + '/admin/page-new.php').pathname + ':new-stream-post';
    await page.goto(base + '/admin/index.php');
    await seed([result.otherPostKey, newPostKey]);
    let before = await allCopies();
    await Promise.all([page.waitForNavigation(), page.locator('.admin-sidebar-logout button').click()]);
    await point('sidebar-signed-out', {copiesBefore: before, signedOut: await signedOut()});

    await login();
    await seed([result.otherPostKey, newPostKey]);
    await page.goto(base + '/admin/logout.php');
    before = await allCopies();
    await Promise.all([page.waitForNavigation(), page.locator('main form.stacked-actions button[type=submit]').click()]);
    await point('logout-page-signed-out', {copiesBefore: before, signedOut: await signedOut()});

    await login();
    await seed([result.otherPostKey, newPostKey]);
    await page.goto(base + '/account.php');
    before = await allCopies();
    await Promise.all([page.waitForNavigation(), page.locator('form.inline-account-form button[type=submit]').click()]);
    await point('account-signed-out', {copiesBefore: before, signedOut: await signedOut()});

    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
