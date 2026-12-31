// Drives the editors of a disposable install in Chrome with every autosave
// request refused, and records the browser's storage at each step. Started
// by scripts/editor-autosave-copies-runtime-test.php, which seeds the records
// and checks the results. Every wait has a time limit.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out, post, moving, placed] = process.argv.slice(2);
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
    context.setDefaultTimeout(15000);
    context.setDefaultNavigationTimeout(15000);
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
    result.postKey = 'bonumark-autosave:' + editorPath + ':post:' + post;
    result.movingKey = 'bonumark-autosave:' + editorPath + ':post:' + moving;
    // As an earlier version kept it.
    result.earlierPostKey = 'bonumark-autosave:' + editorPath + ':file:copy-post.md';
    result.otherPostKey = 'bonumark-autosave:' + editorPath + ':file:another-post.md';
    result.earlierPageKey = 'bonumark-autosave:' + pageEditorPath + ':file:copy-page.md';
    result.otherPageKey = 'bonumark-autosave:' + pageEditorPath + ':file:another-page.md';

    // A Stream Post: autosave fails, the server refuses one save, then saves.
    await open('/admin/edit.php?type=published&file=copy-post.md');
    await seed([result.otherPostKey, result.earlierPostKey]);
    await typeInVisual(' Saved for real.');
    await failAutosave(result.postKey);
    await point('post-copy');
    // The server refuses a slug another Stream Post uses.
    await page.locator('#stream_slug').evaluate((field) => { field.value = 'copy-other-post'; });
    await save();
    await page.locator('[data-bonumark-editor]').waitFor({state: 'attached'});
    await point('post-refused', {notice: await page.locator('.admin-content').first().innerText().then((text) => text.slice(0, 400))});
    // The editor comes back with what was typed (Work 85A), the slug too.
    await page.locator('#stream_slug').evaluate((field) => { field.value = 'copy-post'; });
    await save();
    await point('post-saved');

    // A Page: autosave fails, then the Page editor's Save saves it.
    await open('/admin/page-edit.php?type=published&file=copy-page.md');
    result.pageKey = await page.locator('input[name="autosave_key"]').inputValue();
    await seed([result.otherPageKey, result.earlierPageKey]);
    await typeInVisual(' Saved for real.');
    await failAutosave(result.pageKey);
    await point('page-copy');
    await save();
    await point('page-saved');

    // A draft whose address changes while this browser keeps a copy of its
    // text: Quick Edit in another tab gives it a new title.
    const keepCopy = (key, copy) => page.evaluate(([key, copy]) => window.localStorage.setItem(key, JSON.stringify(Object.assign({title: '', slug: '', savedAt: new Date().toISOString()}, copy))), [key, copy]);
    const byFile = (file) => 'bonumark-autosave:' + editorPath + ':file:' + file;
    await keepCopy(result.movingKey, {markdown: 'Text of another site.', postCreated: '2025-01-05 09:00:00'});
    // As an earlier version kept it, of a post that had the file's name before.
    await keepCopy(byFile('harbor-notes.md'), {markdown: 'Text of another post.', savedAt: '2025-12-01T09:00:00.000Z'});
    await open('/admin/edit.php?id=' + moving);
    await new Promise((resolve) => setTimeout(resolve, 1000));
    result.otherSite = await page.locator('[data-autosave-banner]').isVisible();
    await typeInVisual(' Typed since.');
    await page.evaluate((key) => window.localStorage.removeItem(key), result.movingKey);
    await failAutosave(result.movingKey);
    const tab = await context.newPage();
    await tab.goto(base + '/admin/quick-edit.php?id=' + moving);
    await tab.locator('#stream_title').fill('Low water');
    await Promise.all([tab.waitForNavigation(), tab.locator('form:has(#stream_title) button[type=submit]').first().click()]);
    await tab.close();
    await open('/admin/edit.php?id=' + moving);
    const banner = page.locator('[data-autosave-banner]');
    const offered = await banner.waitFor({state: 'visible'}).then(() => true, () => false);
    const source = offered ? await banner.getAttribute('data-autosave-source') : '';
    if (offered) { await page.locator('[data-autosave-restore]').click(); }
    await point('draft-moved', {source, slug: await page.locator('#stream_slug').inputValue(), text: await page.locator('#body_markdown').inputValue()});
    await save();
    await point('draft-saved');
    // And one of its own.
    const file = await page.locator('#stream-editor-form').getAttribute('data-editor-file');
    await keepCopy(byFile(file), {markdown: 'Text an earlier version kept.'});
    await open('/admin/edit.php?id=' + moving);
    result.earlierOffered = await banner.waitFor({state: 'visible'}).then(() => banner.getAttribute('data-autosave-source'), () => '');
    await page.evaluate((keys) => keys.forEach((key) => window.localStorage.removeItem(key)), [byFile(file), byFile('harbor-notes.md')]);

    // A post with a note at Slug, while this browser remembers the Post URL
    // card closed, and then hidden by Screen Controls as well.
    const remember = (name, value) => page.evaluate(([name, value]) => window.localStorage.setItem('bonumark-editor-state:' + name, JSON.stringify(value)), [name, value]);
    const noteSeen = () => page.locator('#stream-slug-hidden-place').isVisible();
    await remember('sidebar-cards', {'post-url': true});
    await open('/admin/edit.php?id=' + placed);
    result.note = {closed: await noteSeen()};
    await remember('screen-controls', {cards: {'post-url': false}});
    await open('/admin/edit.php?id=' + placed);
    result.note.hidden = await noteSeen();
    result.note.cards = await page.evaluate(() => window.localStorage.getItem('bonumark-editor-state:sidebar-cards'));
    await remember('screen-controls', {cards: {'post-url': true}});
    await open('/admin/edit.php?id=' + post);
    result.note.other = await page.locator('#stream_slug').isVisible();

    // Each way to sign out. Offline, or refused by the server, it keeps every
    // copy; once the server has signed out, the page it lands on deletes them.
    const allCopies = () => page.evaluate(() => Object.keys(window.localStorage).filter((key) => key.indexOf('bonumark-autosave:') === 0).sort());
    const newPostKey = 'bonumark-autosave:' + new URL(base + '/admin/page-new.php').pathname + ':new-stream-post';
    const signedIn = async () => (await page.request.get(base + '/admin/index.php', {maxRedirects: 0})).status() === 200;
    const ways = [
      {name: 'sidebar', from: '/admin/index.php', form: '.admin-sidebar-logout', post: '/admin/logout.php', landing: '/admin/login.php'},
      {name: 'logout-page', from: '/admin/logout.php', form: 'main form.stacked-actions', post: '/admin/logout.php', landing: '/admin/login.php'},
      {name: 'account', from: '/account.php', form: 'form.inline-account-form', post: '/account.php', landing: '/account.php'},
    ];
    const isSignOut = (way) => (request) => request.method() === 'POST' && new URL(request.url()).pathname === new URL(base + way.post).pathname;
    // An editor that is left with words in it: this tab keeps them.
    await page.goto(base + '/admin/page-new.php');
    await page.click('#editor-tab-markdown');
    await page.fill('#body_markdown', 'Left in this tab.');
    for (const way of ways) {
      const button = way.form + ' button[type=submit]';

      // Offline: the sign-out request never reaches the server.
      await page.goto(base + way.from);
      await seed([result.otherPostKey, newPostKey]);
      let before = await allCopies();
      const offline = (route) => (isSignOut(way)(route.request()) ? route.abort('internetdisconnected') : route.fallback());
      await context.route('**/*', offline);
      const failed = page.waitForEvent('requestfailed', isSignOut(way));
      await page.locator(button).click();
      await failed;
      // Chrome shows its own error page for the failed request.
      await page.waitForURL((url) => url.protocol === 'chrome-error:', {timeout: 10000}).catch(() => {});
      await context.unroute('**/*', offline);
      await page.goto(base + way.from);
      await point(way.name + '-offline', {copiesBefore: before, signedIn: await signedIn()});

      // Refused: the server answers 403 to a wrong request token.
      before = await allCopies();
      await page.locator(way.form + ' input[name=csrf_token]').evaluate((field) => { field.value = 'refused-by-the-test'; });
      const refused = page.waitForResponse((response) => isSignOut(way)(response.request()));
      await Promise.all([page.waitForNavigation(), page.locator(button).click()]);
      const refusedStatus = (await refused).status();
      await point(way.name + '-refused', {copiesBefore: before, signedIn: await signedIn(), status: refusedStatus});

      // Signed out.
      await page.goto(base + way.from);
      before = await allCopies();
      const landed = page.waitForResponse((response) => response.request().method() === 'GET' && response.request().isNavigationRequest() && new URL(response.url()).pathname === new URL(base + way.landing).pathname);
      await Promise.all([page.waitForNavigation(), page.locator(button).click()]);
      const landing = await landed;
      await page.waitForFunction(() => window.location.hash === '', null, {timeout: 10000});
      await point(way.name + '-signed-out', {copiesBefore: before, signedOut: !(await signedIn()), url: page.url(), landingCookies: landing.headers()['set-cookie'] || ''});
      await login();
    }

    // A link that carries a sign-out code deletes nothing, even while this
    // tab holds the code of an earlier sign-out that failed.
    await page.goto(base + '/admin/index.php');
    await seed([result.otherPostKey, newPostKey]);
    const before = await allCopies();
    await page.evaluate(() => window.sessionStorage.setItem('bonumark-sign-out', '0123456789abcdef0123456789abcdef'));
    await page.goto(base + '/account.php#bonumark-signed-out=fedcba9876543210fedcba9876543210');
    await page.waitForFunction(() => window.location.hash === '', null, {timeout: 5000}).catch(() => {});
    await point('forged-link', {copiesBefore: before, signedIn: await signedIn()});

    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
