// Drives two disposable installs at one address, the root and /blog, in one
// Chrome browser: each install's composer and Quick edit keep text while
// that install has signed the browser out, put it back once signed in again,
// and each install is signed out in turn. Then copies an earlier version
// kept under keys with no path are put back by the first install to open
// its composer and Quick edit. Last, the root install's editor is opened
// through a second folder name, /alias, and the root is signed out from its
// own Admin; then again with that editor left open in a second tab, which
// keeps a copy after the sign-out, is closed, and the root is signed in and
// out once more. Records the browser's storage at each step. Started by scripts/browser-copies-installs-runtime-test.php,
// which seeds the records and checks the results. Every wait has a time
// limit, and a wait that runs out says what it was waiting for.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [origin, password, out, installsJson] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
// For each install: base (its address), postId, cookie (its sign-in cookie).
const installs = JSON.parse(installsJson);
const LIMIT = 15000;
const result = {points: {}, editorKeys: {}};
const texts = {
  root: {composer: 'Root composer text.', quickEdit: ' Root Quick edit text.'},
  blog: {composer: 'Blog composer text.', quickEdit: ' Blog Quick edit text.'},
};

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
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    context.setDefaultTimeout(LIMIT);
    context.setDefaultNavigationTimeout(LIMIT);
    await context.route('**/*', (route) => (new URL(route.request().url()).origin === origin ? route.continue() : route.abort()));
    const page = await context.newPage();
    page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
    page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));

    const signIn = async (install) => {
      await within('the sign-in page of ' + install, page.goto(installs[install].base + '/admin/login.php'));
      await page.locator('[name=username]').fill('owner');
      await page.locator('[name=password]').fill(password);
      await within('signing in to ' + install, Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]));
    };
    // The browser is signed out of one install: its sign-in cookie is gone,
    // as when the sign-in has ended. The other install's sign-in stays.
    const endSignIn = (install) => context.clearCookies({name: installs[install].cookie});
    const signedIn = async (install) => (await page.request.get(installs[install].base + '/admin/index.php', {maxRedirects: 0})).status() === 200;
    const point = async (name, extra) => {
      const local = await page.evaluate(() => {
        const values = {};
        for (let index = 0; index < window.localStorage.length; index += 1) {
          const key = window.localStorage.key(index);
          values[key] = window.localStorage.getItem(key);
        }
        return values;
      });
      result.points[name] = Object.assign({local}, extra || {});
      console.log('POINT ' + name + ' ' + Object.keys(local).filter((key) => key.indexOf('bonumark-autosave:') === 0).sort().join(' '));
    };
    const composer = () => page.locator('[data-stream-form] [data-stream-body]');
    const quickEditForm = () => page.locator('[data-stream-quick-edit-form]').first();
    const quickEditBox = () => quickEditForm().locator('[data-stream-quick-edit-textarea]');
    const openQuickEdit = async () => {
      const menu = page.locator('details[data-stream-actions-menu]').first();
      if (!await menu.evaluate((element) => element.open)) {
        await menu.locator('summary').click();
      }
      await page.locator('[data-stream-quick-edit-open]').first().click();
      // It takes the focus a moment after it opens, with the caret at its end.
      await quickEditForm().locator('[data-stream-quick-edit-textarea]:focus').waitFor();
    };
    const quickEditStatus = () => page.waitForFunction(() => {
      const form = document.querySelector('[data-stream-quick-edit-form]');
      const status = form ? form.querySelector('[data-stream-quick-edit-status]') : null;
      const said = status ? status.textContent.trim() : '';
      return form && form.dataset.saving !== '1' && said !== '' && said !== 'Saving…' ? said : false;
    }).then((handle) => handle.jsonValue());

    await page.goto(origin + '/admin/login.php');
    await page.evaluate(() => window.localStorage.setItem('another-application:setting', 'keep me'));
    for (const install of ['root', 'blog']) {
      await signIn(install);
      // The key the editor keeps its copy of the post under, as the
      // install's editor names it.
      await within('the editor of ' + install, page.goto(installs[install].base + '/admin/edit.php?type=published&file=same-id-post.md'));
      result.editorKeys[install] = await page.locator('input[name="autosave_key"]').first().inputValue();
    }
    // A copy of each install's editor.
    await page.evaluate((keys) => {
      keys.forEach((key) => window.localStorage.setItem(key, JSON.stringify({title: 'Same Id Post', slug: 'same-id-post', markdown: 'A copy of ' + key + '.', savedAt: new Date().toISOString(), source: 'browser'})));
    }, [result.editorKeys.root, result.editorKeys.blog]);
    await point('signed-in');

    // Each install's composer, with that install's sign-in ended.
    const composerNotices = {};
    for (const install of ['root', 'blog']) {
      await within('the Stream of ' + install + ' with its composer', page.goto(installs[install].base + '/?compose=1'));
      await composer().waitFor({state: 'visible'});
      await composer().fill(texts[install].composer);
      await endSignIn(install);
      await page.locator('[data-stream-form] [data-stream-submit]').click();
      await within('the composer of ' + install + ' to say why it did not post', page.waitForFunction(() => {
        const notice = document.querySelector('[data-composer-error]');
        return notice && notice.textContent.trim() !== '';
      }));
      composerNotices[install + ' composer'] = (await page.locator('[data-composer-error]').innerText()).trim();
    }
    await point('composers-kept', {notices: composerNotices});

    // Each install's Quick edit of its post of the same id, with that
    // install's sign-in ended.
    const quickEditNotices = {};
    for (const install of ['root', 'blog']) {
      await signIn(install);
      await within('the post of ' + install, page.goto(installs[install].base + '/stream/same-id-post/'));
      await openQuickEdit();
      await quickEditBox().evaluate((box) => { box.focus(); box.setSelectionRange(box.value.length, box.value.length); });
      await page.keyboard.type(texts[install].quickEdit);
      await endSignIn(install);
      await quickEditForm().locator('[data-stream-quick-edit-save]').click();
      quickEditNotices[install + ' Quick edit'] = await within('Quick edit of ' + install + ' to say why it did not save', quickEditStatus());
    }
    await point('quick-edits-kept', {notices: quickEditNotices});

    // The copies an earlier version's composer and Quick edit kept under
    // keys with no path, as they were before an upgrade. An install with
    // copies of its own leaves them where they are.
    const earlier = {composer: 'bonumark-autosave:composer', quickEdit: 'bonumark-autosave:quick-edit:' + installs.root.postId};
    const keepEarlierCopies = () => page.evaluate((keys) => {
      window.localStorage.setItem(keys.composer, JSON.stringify({body: 'An earlier version\'s composer text.', savedAt: new Date().toISOString()}));
      window.localStorage.setItem(keys.quickEdit, JSON.stringify({body: 'An earlier version\'s Quick edit text.', contentHash: '', savedAt: new Date().toISOString()}));
    }, earlier);
    await keepEarlierCopies();

    // Signed in again, each install's composer and Quick edit.
    for (const install of ['root', 'blog']) {
      await signIn(install);
      await within('the Stream of ' + install + ' with its composer, signed in again', page.goto(installs[install].base + '/?compose=1'));
      await composer().waitFor({state: 'visible'});
      const seen = {composer: await composer().inputValue(), composerNote: await page.locator('[data-composer-restored]').innerText().catch(() => '')};
      await within('the post of ' + install + ', signed in again', page.goto(installs[install].base + '/stream/same-id-post/', {waitUntil: 'networkidle'}));
      await quickEditForm().waitFor({state: 'attached'});
      seen.quickEditOpen = await quickEditForm().evaluate((form) => !form.hidden);
      seen.quickEdit = await quickEditBox().inputValue();
      await point(install + '-restored', seen);
    }

    // Signing out of /blog, then of the root, from each one's Admin.
    for (const install of ['blog', 'root']) {
      await within('the Admin of ' + install, page.goto(installs[install].base + '/admin/index.php'));
      await within('signing out of ' + install, Promise.all([page.waitForNavigation(), page.locator('.admin-sidebar-logout button[type=submit]').click()]));
      await within('the sign-in page of ' + install + ' to finish the sign-out', page.waitForFunction(() => window.location.hash === ''));
      await point(install + '-signed-out', {landedAt: new URL(page.url()).pathname, blogSignedIn: await signedIn('blog'), rootSignedIn: await signedIn('root')});
    }

    // An earlier version's copies again, with no install keeping copies of
    // its own: the root, opened first, puts them back and keeps them under
    // its own keys; /blog, opened next, has none to put back.
    await keepEarlierCopies();
    for (const install of ['root', 'blog']) {
      await signIn(install);
      await within('the Stream of ' + install + ' with its composer, after an earlier version', page.goto(installs[install].base + '/?compose=1'));
      await composer().waitFor({state: 'visible'});
      const note = page.locator('[data-composer-restored]');
      const seen = {composer: await composer().inputValue(), composerNote: (await note.count()) > 0 ? (await note.innerText()).trim() : ''};
      await within('the post of ' + install + ', after an earlier version', page.goto(installs[install].base + '/stream/same-id-post/', {waitUntil: 'networkidle'}));
      await quickEditForm().waitFor({state: 'attached'});
      seen.quickEditOpen = await quickEditForm().evaluate((form) => !form.hidden);
      seen.quickEdit = await quickEditBox().inputValue();
      seen.quickEditStatus = await quickEditForm().evaluate((form) => {
        const status = form.querySelector('[data-stream-quick-edit-status]');
        return status ? status.textContent.trim() : '';
      });
      await point(install + '-after-earlier-copies', seen);
    }

    // The root install opened through a second folder name, /alias, too:
    // its editor there names a key with that folder's path. Then the root
    // is signed out from its own Admin, at its base path.
    await within('the editor of root through /alias', page.goto(origin + '/alias/admin/edit.php?id=' + installs.root.postId));
    result.editorKeys.alias = await page.locator('input[name="autosave_key"]').first().inputValue();
    await page.evaluate((key) => {
      window.localStorage.setItem(key, JSON.stringify({title: 'Same Id Post', slug: 'same-id-post', markdown: 'A copy of ' + key + '.', savedAt: new Date().toISOString(), source: 'browser'}));
    }, result.editorKeys.alias);
    await point('alias-kept', {at: new URL(page.url()).pathname});
    await within('the Admin of root', page.goto(installs.root.base + '/admin/index.php'));
    await within('signing out of root, after /alias', Promise.all([page.waitForNavigation(), page.locator('.admin-sidebar-logout button[type=submit]').click()]));
    await within('the sign-in page of root to finish the sign-out, after /alias', page.waitForFunction(() => window.location.hash === ''));
    await point('alias-signed-out', {landedAt: new URL(page.url()).pathname, rootSignedIn: await signedIn('root')});

    // The editor of root through /alias left open in a second tab while the
    // root is signed out in this one. Once the browser is signed out, the
    // tab writes a copy of the post under that editor's key, as its autosave,
    // which runs every 30 seconds, does; then the tab is closed, and the root
    // is signed in and out again.
    await signIn('root');
    const second = await context.newPage();
    second.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
    second.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));
    await within('the editor of root through /alias, in a second tab', second.goto(origin + '/alias/admin/edit.php?id=' + installs.root.postId));
    await within('the Admin of root, with that tab open', page.goto(installs.root.base + '/admin/index.php'));
    await within('signing out of root, with that tab open', Promise.all([page.waitForNavigation(), page.locator('.admin-sidebar-logout button[type=submit]').click()]));
    await within('the sign-in page of root to finish that sign-out', page.waitForFunction(() => window.location.hash === ''));
    // The tab hears of the change to storage on its own schedule.
    const noted = await page.waitForFunction(() => window.localStorage.getItem('bonumark-sign-out-every-copy:/') !== null, null, {timeout: 3000}).then(() => true, () => false);
    await second.evaluate((key) => {
      window.localStorage.setItem(key, JSON.stringify({title: 'Same Id Post', slug: 'same-id-post', markdown: 'A copy kept once the browser was signed out.', savedAt: new Date().toISOString(), source: 'browser'}));
    }, result.editorKeys.alias);
    await point('alias-open-signed-out', {noted, rootSignedIn: await signedIn('root')});
    await second.close();
    await signIn('root');
    await within('the Admin of root, that tab closed', page.goto(installs.root.base + '/admin/index.php'));
    await within('signing out of root again', Promise.all([page.waitForNavigation(), page.locator('.admin-sidebar-logout button[type=submit]').click()]));
    await within('the sign-in page of root to finish the sign-out again', page.waitForFunction(() => window.location.hash === ''));
    await point('alias-closed-signed-out', {landedAt: new URL(page.url()).pathname, rootSignedIn: await signedIn('root')});

    // A text the browser keeps stays until it is posted, also when the
    // composer meanwhile holds another, here one shared from a phone.
    const root = installs.root.base;
    const send = async () => {
      await within('the composer to post', Promise.all([page.waitForNavigation(), page.locator('[data-stream-form] [data-stream-submit]').click()]));
      await composer().waitFor({state: 'visible'});
    };
    const sendSignedOut = async () => {
      await endSignIn('root');
      await page.locator('[data-stream-form] [data-stream-submit]').click();
      await within('the composer to say why it did not post', page.waitForFunction(() => {
        const notice = document.querySelector('[data-composer-error]');
        return notice && notice.textContent.trim() !== '';
      }));
    };
    const openComposer = async () => {
      await within('the Stream with its composer', page.goto(root + '/?compose=1'));
      await composer().waitFor({state: 'visible'});
    };
    const holds = async () => ({
      composer: await composer().inputValue(),
      composerNote: (await page.locator('[data-composer-restored]').innerText().catch(() => '')).trim(),
    });
    // A share, as a phone's share sheet sends it.
    const share = (text) => page.request.post(root + '/admin/share-target.php', {form: {title: '', text, url: ''}, maxRedirects: 0});

    await signIn('root');
    await openComposer();
    await composer().fill('Written while signed out.');
    await sendSignedOut();
    await signIn('root');
    await share('Shared from the phone.');
    await openComposer();
    await point('kept-beside-share', await holds());
    await send();
    await point('share-posted', await holds());
    await composer().fill('Written while signed out, then edited.');
    await send();
    await point('kept-posted', await holds());

    await composer().fill('First kept text.');
    await sendSignedOut();
    await signIn('root');
    await share('Second shared text.');
    await openComposer();
    await sendSignedOut();
    await point('two-kept');

    // A script that reads an Admin page for its form token takes no notice.
    await signIn('root');
    await openComposer();
    await share('');
    await page.evaluate((url) => window.BonumarkShared.adminPageToken(url), root + '/admin/index.php');
    await within('the Admin after that', page.goto(root + '/admin/index.php'));
    await point('token-read', {notice: (await page.content()).includes('No shared text or URL was received.')});

    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
