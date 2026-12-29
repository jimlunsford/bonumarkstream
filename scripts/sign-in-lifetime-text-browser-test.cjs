// Drives a disposable install in Chrome across the end of a sign-in, with
// text typed in the full editor, the Stream's composer, a comment form, Edit
// Profile and Quick edit, for a browser that is remembered and one that is not. Started by
// scripts/sign-in-lifetime-text-runtime-test.php, which seeds the records
// and checks the results and the database. Every wait has a time limit, and
// a wait that runs out says what it was waiting for.
//
// A sign-in ends as it would while a laptop sleeps: the page sends nothing
// (its requests fail as if offline) for longer than a sign-in lasts, which
// the site reads from a file on each request. With "cleanup" as the last
// argument, the site's session files are deleted instead, as a host's
// session cleanup does.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out, limitFile, sessions, ending] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
const shots = process.env.BMS_SIGN_IN_TEXT_SHOTS || '';
const LIMIT = 15000;
// How long a sign-in lasts while the test waits one out, in seconds.
const SHORT = 2;
// A PNG of 40 by 40 pixels.
const picture = process.env.BMS_SIGN_IN_TEXT_PICTURE || '';
const result = {ending: ending === 'cleanup' ? 'cleanup' : 'idle', scenarios: {}};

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
const sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));
const setLimit = (seconds) => fs.writeFileSync(limitFile, String(seconds));

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    let offline = false;
    const open = async () => {
      const context = await browser.newContext({viewport: {width: 1440, height: 900}});
      context.setDefaultTimeout(LIMIT);
      context.setDefaultNavigationTimeout(LIMIT);
      await context.route('**/*', (route) => {
        if (new URL(route.request().url()).origin !== base) { return route.abort(); }
        return offline ? route.abort('internetdisconnected') : route.continue();
      });
      const page = await context.newPage();
      page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
      page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));
      return {context, page};
    };
    const signIn = async (page, account, remember) => {
      if (account === 'owner') {
        await within('the sign-in page', page.goto(base + '/admin/login.php'));
        // A browser already signed in, by a remembered device, is sent on.
        if (!page.url().includes('/admin/login.php')) { return; }
        await page.locator('[name=username]').fill('owner');
        await page.locator('[name=password]').fill(password);
        if (remember) { await page.locator('#remember_me').check(); }
        await within('signing in', Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]));
        return;
      }
      await within('the account page', page.goto(base + '/account.php'));
      const form = page.locator('form.account-form');
      if (await form.count() === 0) { return; }
      await form.locator('[name=username]').fill(account);
      await form.locator('[name=password]').fill(password);
      if (remember) { await form.locator('[name=remember_me]').check(); }
      await within('signing in as ' + account, Promise.all([page.waitForNavigation(), form.locator('button[type=submit]').click()]));
    };
    // Signs in again in another tab of the same browser.
    const signInElsewhere = async (context, account) => {
      const other = await context.newPage();
      await signIn(other, account, false);
      await other.close();
    };
    // Ends the sign-in while the page sends nothing.
    const endSignIn = async () => {
      offline = true;
      if (result.ending === 'cleanup') {
        fs.readdirSync(sessions).filter((name) => name.startsWith('sess_')).forEach((name) => fs.unlinkSync(path.join(sessions, name)));
      } else {
        setLimit(SHORT);
        await sleep((SHORT + 1.5) * 1000);
      }
      offline = false;
    };
    // Runs action, the first thing done after the break, and waits for the
    // server's answer to the first request it sends; then a sign-in lasts an
    // hour again. Resolves to the answer's status and path. The page's own
    // heartbeat, every 30 seconds, may ask for scheduled posts at that very
    // moment, and is not the action's.
    const act = async (page, what, action) => {
      const first = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).origin === base && !new URL(response.url()).pathname.endsWith('/admin/scheduled-runner.php'));
      first.catch(() => {});
      await action();
      const response = await within('the first answer after the break, to ' + what, first);
      setLimit(3600);
      return {status: response.status(), path: new URL(response.url()).pathname};
    };
    const shoot = async (page, name) => {
      if (!shots) { return; }
      fs.mkdirSync(shots, {recursive: true});
      await page.screenshot({path: path.join(shots, name + '-desktop.png')});
      await page.setViewportSize({width: 390, height: 844});
      await sleep(300);
      await page.screenshot({path: path.join(shots, name + '-phone.png')});
      await page.setViewportSize({width: 1440, height: 900});
    };
    // Resolves to 'left' when the page leaves for another, and to 'message'
    // when an element that selector finds shows text, or any text when text
    // is ''.
    const outcome = (page, selector, text) => {
      const left = page.waitForNavigation().then(() => 'left');
      const said = page.waitForFunction(([selector, text]) => Array.prototype.some.call(document.querySelectorAll(selector), (element) => element.textContent.trim() !== '' && element.textContent.indexOf(text) !== -1), [selector, text]).then(() => 'message');
      left.catch(() => {});
      said.catch(() => {});
      return Promise.race([left, said]);
    };
    const pageText = async (page) => {
      await page.waitForLoadState();
      return (await page.locator('body').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 1500);
    };
    const typeInVisual = async (page, text) => {
      if ((await page.locator('[data-bonumark-editor]').getAttribute('data-current-mode')) !== 'visual') {
        await page.locator('#editor-tab-visual').click();
      }
      await page.locator('#visual-editor p').last().click();
      await page.keyboard.press('End');
      await page.keyboard.type(text);
    };
    const localCopies = (page) => page.evaluate(() => Object.keys(window.localStorage).filter((key) => key.indexOf('bonumark-autosave:') === 0).map((key) => [key, window.localStorage.getItem(key)]));

    // The full editor.
    for (const remember of [true, false]) {
      const name = 'editor-' + (remember ? 'remembered' : 'not-remembered');
      const address = base + '/admin/edit.php?type=published&file=' + name + '.md';
      const seen = result.scenarios[name] = {};
      const {context, page} = await open();
      await signIn(page, 'owner', remember);
      await within('the editor', page.goto(address));
      await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
      await typeInVisual(page, ' Written before the break.');
      await endSignIn();
      await typeInVisual(page, ' Written after the break.');
      const leaving = outcome(page, '[data-editor-save-state]', 'signed out');
      seen.firstAnswer = await act(page, 'the save', () => page.locator('.publish-main-button').first().click());
      seen.first = await within('the save to leave the editor or say why not', leaving);
      seen.url = page.url();
      if (seen.first === 'left') {
        seen.notice = await pageText(page);
      } else {
        seen.saveState = await page.locator('[data-editor-save-state]').innerText();
        seen.markdown = await page.locator('#body_markdown').inputValue();
        seen.copies = await localCopies(page);
        await shoot(page, name);
        await signInElsewhere(context, 'owner');
        await within('the second save to leave the editor', Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]));
        seen.secondUrl = page.url();
        seen.secondNotice = await pageText(page);
      }
      seen.copiesAfter = await localCopies(page);
      if (!String(seen.secondNotice || seen.notice || '').includes('Updated')) {
        // The save did not go through: signed in again, the owner opens the
        // post, and the editor offers what it holds of the changes.
        await signInElsewhere(context, 'owner');
        const asked = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).pathname.endsWith('/admin/autosave.php'));
        await within('the editor, opened again', page.goto(address));
        await within('the editor, opened again, to ask for an autosave', asked);
        await sleep(750);
        seen.reopenedOffer = await page.locator('[data-autosave-banner]').evaluate((banner) => (!banner.hidden && banner.style.display !== 'none' ? banner.textContent.replace(/\s+/g, ' ').trim() : ''));
        seen.reopenedMarkdown = await page.locator('#body_markdown').inputValue();
      }
      await context.close();
    }

    // The Stream's composer.
    for (const remember of [true, false]) {
      const name = 'composer-' + (remember ? 'remembered' : 'not-remembered');
      const text = 'Composer text across the break, ' + (remember ? 'remembered' : 'not remembered') + '.';
      const seen = result.scenarios[name] = {text};
      const {context, page} = await open();
      await signIn(page, 'owner', remember);
      await within('the Stream with its composer', page.goto(base + '/?compose=1'));
      const body = page.locator('[data-stream-form] [data-stream-body]');
      await body.waitFor({state: 'visible'});
      await body.fill(text);
      await endSignIn();
      const leaving = outcome(page, '[data-composer-error]', '');
      seen.firstAnswer = await act(page, 'the post', () => page.locator('[data-stream-form] [data-stream-submit]').click());
      seen.first = await within('the post to leave the page or say why not', leaving);
      seen.url = page.url();
      if (seen.first === 'message') {
        seen.notice = await page.locator('[data-composer-error]').innerText();
        seen.body = await body.inputValue();
        seen.copies = await localCopies(page);
        await shoot(page, name);
        // The owner reloads the page.
        await within('the page to reload', page.reload({waitUntil: 'networkidle'}));
        seen.reloadedComposer = await body.count() > 0;
        // Signed in, the owner opens the composer again.
        if (!seen.reloadedComposer) {
          await signIn(page, 'owner', false);
        }
        await within('the Stream with its composer, signed in', page.goto(base + '/?compose=1'));
        await body.waitFor({state: 'visible'});
        seen.restoredBody = await body.inputValue();
        seen.restoredNote = await page.locator('[data-composer-restored]').innerText().catch(() => '');
        if (seen.restoredBody !== '') {
          await shoot(page, name + '-restored');
          await within('the restored post to leave the page', Promise.all([page.waitForNavigation(), page.locator('[data-stream-form] [data-stream-submit]').click()]));
          seen.secondUrl = page.url();
        }
      }
      seen.copiesAfter = await localCopies(page);
      await context.close();
    }

    // A comment form, for a commenter.
    for (const remember of [true, false]) {
      const name = 'comment-' + (remember ? 'remembered' : 'not-remembered');
      const text = 'Comment across the break, ' + (remember ? 'remembered' : 'not remembered') + '.';
      const seen = result.scenarios[name] = {text};
      const {context, page} = await open();
      await signIn(page, 'reader', remember);
      await within('the post with its comments', page.goto(base + '/stream/comment-post/'));
      const body = page.locator('[data-comment-form] textarea');
      await body.waitFor({state: 'visible'});
      await body.fill(text);
      await endSignIn();
      seen.firstAnswer = await act(page, 'the comment', () => page.locator('[data-comment-form] button[type=submit]').click());
      const shown = page.waitForFunction((text) => {
        const list = document.querySelector('[data-public-comment-list]');
        const kept = document.querySelector('[data-comment-kept]');
        return (list && list.textContent.indexOf(text) !== -1) || (kept && kept.textContent !== '') || !document.querySelector('[data-comment-form]');
      }, text);
      await within('the comment to show, a notice to say why not, or the form to go', shown);
      seen.listed = await page.locator('[data-public-comment-list]').innerText().then((list) => list.indexOf(text) !== -1).catch(() => false);
      seen.notice = await page.locator('[data-comment-kept]').innerText().catch(() => '');
      seen.body = await body.inputValue({timeout: 1000}).catch(() => '');
      seen.panel = (await page.locator('[data-comments-mount]').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300);
      if (!seen.listed && seen.body === text) {
        await shoot(page, name);
        await signInElsewhere(context, 'reader');
        const again = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/comments.php') && response.status() === 200);
        await page.locator('[data-comment-form] button[type=submit]').click();
        await within('the comment, sent again, to be posted', again);
        await within('the comment to show', page.waitForFunction((text) => (document.querySelector('[data-public-comment-list]') || {textContent: ''}).textContent.indexOf(text) !== -1, text));
        seen.listedAfter = true;
      }
      await context.close();
    }

    // Edit Profile, for a commenter: a headline, a link added on the page and
    // a chosen picture. Remembered; not remembered, signed in again in
    // another tab; and with another account signed in in the other tab.
    for (const name of ['profile-remembered', 'profile-not-remembered', 'profile-another-account']) {
      const seen = result.scenarios[name] = {headline: 'Headline, ' + name};
      const {context, page} = await open();
      await signIn(page, 'reader', name === 'profile-remembered');
      await within('Edit Profile', page.goto(base + '/account.php?section=profile'));
      // The links an earlier browser saved go first.
      while (await page.locator('[data-profile-link-row]').count() > 1) { await page.locator('[data-profile-link-remove]').last().click(); }
      await page.locator('[name=headline]').fill(seen.headline);
      await page.locator('[name="profile_links[label][]"]').first().fill('First');
      await page.locator('[name="profile_links[url][]"]').first().fill('https://first.example/');
      await page.locator('[data-profile-link-add]').click();
      await page.locator('[data-profile-link-row]').last().locator('input').first().fill(name);
      await page.locator('[data-profile-link-row]').last().locator('input').last().fill('https://' + name + '.example/');
      await page.locator('[name=avatar]').setInputFiles({name: 'me.png', mimeType: 'image/png', buffer: Buffer.from(picture, 'base64')});
      await endSignIn();
      const save = page.locator('.profile-edit-save button');
      const press = async (what) => {
        await page.evaluate(() => { window.beforeSave = true; });
        await save.click();
        // A notice of an earlier press is gone by now.
        const how = await within(what, (async () => {
          for (;;) {
            const now = await page.evaluate(() => (!window.beforeSave && document.readyState === 'complete' ? 'left' : (document.querySelector('[data-profile-not-saved]') ? 'message' : ''))).catch(() => '');
            if (now !== '') { return now; }
            await sleep(50);
          }
        })());
        return how;
      };
      const view = () => page.evaluate(() => ({
        notice: (document.querySelector('[data-profile-not-saved], .account-notice') || {textContent: ''}).textContent.trim(),
        headline: (document.querySelector('[name=headline]') || {value: ''}).value,
        links: Array.from(document.querySelectorAll('[data-profile-link-row] input[name="profile_links[label][]"]')).map((input) => input.value),
        picture: ((document.querySelector('[name=avatar]') || {}).files || []).length,
        button: (document.querySelector('.profile-edit-save button') || {textContent: ''}).textContent.trim(),
      }));
      if (name === 'profile-another-account') {
        await context.clearCookies();
        setLimit(3600);
        await signInElsewhere(context, 'other');
      }
      seen.first = await press('Save Profile after the break');
      setLimit(3600);
      seen.after = await view();
      if (name !== 'profile-remembered') {
        await shoot(page, name);
        if (name === 'profile-another-account') { await context.clearCookies(); }
        await signInElsewhere(context, 'reader');
        seen.second = await press('Save Profile pressed again');
        seen.then = await view();
      }
      await context.close();
    }

    // Edit Profile's own check of the pictures' sizes, before the form is
    // sent: one larger than its field takes, and several that are more
    // together than a form may be.
    {
      const seen = result.scenarios['profile-sizes'] = {};
      const {context, page} = await open();
      await signIn(page, 'reader', false);
      await within('Edit Profile', page.goto(base + '/account.php?section=profile'));
      const limits = await page.evaluate(() => ({file: Number(document.querySelector('[name=avatar]').dataset.maxBytes), form: Number(document.querySelector('.profile-edit-form').dataset.maxBytes)}));
      seen.limits = limits;
      let sent = 0;
      page.on('request', (request) => { if (request.method() === 'POST' && request.url().includes('/account.php')) { sent += 1; } });
      await page.locator('[name=headline]').fill('Headline, profile-sizes');
      const file = (size) => ({name: 'large.png', mimeType: 'image/png', buffer: Buffer.alloc(size, 1)});
      await page.locator('[name=avatar]').setInputFiles(file(limits.file + 1));
      seen.message = await page.locator('[name=avatar]').evaluate((input) => input.validationMessage);
      await page.locator('.profile-edit-save button').click();
      await sleep(300);
      seen.sentWithOne = sent;
      // Each as large as its field takes: more together than the form may be.
      await page.evaluate((size) => {
        document.querySelector('.profile-edit-form').dataset.maxBytes = String(size);
      }, limits.file);
      await page.locator('[name=avatar]').setInputFiles(file(Math.floor(limits.file * 0.6)));
      seen.messageAfter = await page.locator('[name=avatar]').evaluate((input) => input.validationMessage);
      await page.locator('[name=cover_image]').setInputFiles(file(Math.floor(limits.file * 0.6)));
      await page.locator('.profile-edit-save button').click();
      await within('the notice', page.locator('[data-profile-not-saved]').waitFor());
      seen.notice = await page.locator('[data-profile-not-saved]').innerText();
      seen.headline = await page.locator('[name=headline]').inputValue();
      seen.sentTogether = sent;
      await shoot(page, 'profile-sizes');
      await context.close();
    }

    // A save of Edit Profile that takes long, stopped with the browser's
    // Stop: Save Profile works again after a while, and saves what was typed.
    {
      const seen = result.scenarios['profile-stopped'] = {};
      const {context, page} = await open();
      await signIn(page, 'reader', false);
      await within('Edit Profile', page.goto(base + '/account.php?section=profile'));
      await page.locator('[name=headline]').fill('Headline, profile-stopped');
      let held;
      const posted = new Promise((resolve) => { held = resolve; });
      await page.route('**/account.php**', (route) => (route.request().method() === 'POST' ? held() : route.fallback()));
      const save = page.locator('.profile-edit-save button');
      await save.click({noWaitAfter: true});
      await within('the form to be sent', posted);
      await (await context.newCDPSession(page)).send('Page.stopLoading');
      seen.sending = [await save.textContent(), await save.isDisabled()];
      await page.unroute('**/account.php**');
      await within('Save Profile to work again', page.waitForFunction(() => !document.querySelector('.profile-edit-save button').disabled));
      seen.stopped = [await save.textContent(), await page.locator('[name=headline]').inputValue()];
      await within('the second press', Promise.all([page.waitForNavigation(), save.click()]));
      seen.saved = [await page.locator('.account-notice').first().innerText().catch(() => ''), await page.locator('[name=headline]').inputValue()];
      await context.close();
    }

    // Quick edit, on a post's own page: the page has no composer, so nothing
    // on it keeps a sign-in going. Remembered; not remembered, signed in
    // again in another tab; not remembered, the page reloaded; not
    // remembered, the owner then signing in and out; and not remembered, the
    // post changed in another tab before the page is reloaded.
    const quickEditForm = (page) => page.locator('[data-stream-quick-edit-form]').first();
    const quickEditBox = (page) => quickEditForm(page).locator('[data-stream-quick-edit-textarea]');
    const openQuickEdit = async (page) => {
      const menu = page.locator('details[data-stream-actions-menu]').first();
      if (!await menu.evaluate((element) => element.open)) {
        await menu.locator('summary').click();
      }
      await page.locator('[data-stream-quick-edit-open]').first().click();
      // It takes the focus a moment after it opens, with the caret at its end.
      await quickEditForm(page).locator('[data-stream-quick-edit-textarea]:focus').waitFor();
    };
    const typeInQuickEdit = async (page, text) => {
      await quickEditBox(page).evaluate((box) => { box.focus(); box.setSelectionRange(box.value.length, box.value.length); });
      await page.keyboard.type(text);
    };
    // Resolves to 'saved' when Quick edit closes, and to 'message' when it
    // stays open and says why. Asked once the save has started.
    const quickEditOutcome = (page) => page.waitForFunction(() => {
      const form = document.querySelector('[data-stream-quick-edit-form]');
      const status = form ? form.querySelector('[data-stream-quick-edit-status]') : null;
      const said = status ? status.textContent.trim() : '';
      if (!form || form.dataset.saving === '1') { return false; }
      return form.hidden ? 'saved' : (said !== '' && said !== 'Saving…' ? 'message' : false);
    }).then((handle) => handle.jsonValue());
    const saveQuickEdit = async (page, what) => {
      await quickEditForm(page).locator('[data-stream-quick-edit-save]').click();
      return within(what, quickEditOutcome(page));
    };
    // What the owner sees of Quick edit and the post.
    const quickEditView = (page) => page.evaluate(() => {
      const form = document.querySelector('[data-stream-quick-edit-form]');
      const card = form ? form.closest('[data-stream-card]') : null;
      const content = card ? card.querySelector('[data-stream-quick-edit-content]') : null;
      const status = form ? form.querySelector('[data-stream-quick-edit-status]') : null;
      return {
        open: !!form && !form.hidden,
        status: status ? status.textContent.trim() : '',
        body: form ? form.querySelector('[data-stream-quick-edit-textarea]').value : '',
        post: content && !content.hidden ? content.textContent.replace(/\s+/g, ' ').trim() : '',
      };
    });
    for (const name of ['quick-edit-remembered', 'quick-edit-not-remembered', 'quick-edit-reloaded', 'quick-edit-signed-out', 'quick-edit-changed']) {
      const remember = name === 'quick-edit-remembered';
      const address = base + '/stream/' + name + '/';
      const seen = result.scenarios[name] = {};
      const {context, page} = await open();
      await signIn(page, 'owner', remember);
      await within('the post with Quick edit', page.goto(address));
      await openQuickEdit(page);
      await typeInQuickEdit(page, ' Written before the break.');
      await endSignIn();
      await typeInQuickEdit(page, ' Written after the break.');
      seen.firstAnswer = await act(page, 'Quick edit', () => quickEditForm(page).locator('[data-stream-quick-edit-save]').click());
      seen.first = await within('Quick edit to save or say why not', quickEditOutcome(page));
      Object.assign(seen, await quickEditView(page));
      seen.copies = await localCopies(page);
      if (seen.first === 'message' && name === 'quick-edit-not-remembered') {
        await shoot(page, name);
        await signInElsewhere(context, 'owner');
        seen.second = await saveQuickEdit(page, 'Quick edit, saved again, to save or say why not');
        seen.secondView = await quickEditView(page);
      } else if (seen.first === 'message' && name === 'quick-edit-reloaded') {
        // The owner reloads the page, then signs in again and opens the post.
        await within('the post to reload', page.reload({waitUntil: 'networkidle'}));
        seen.reloadedQuickEdit = await page.locator('[data-stream-quick-edit-form]').count() > 0;
        if (!seen.reloadedQuickEdit) {
          await signIn(page, 'owner', false);
        }
        await within('the post, signed in', page.goto(address, {waitUntil: 'networkidle'}));
        await quickEditForm(page).waitFor({state: 'attached'});
        seen.restored = await quickEditView(page);
        if (seen.restored.open) {
          await shoot(page, name + '-restored');
          seen.second = await saveQuickEdit(page, 'the restored edit to save or say why not');
          seen.secondView = await quickEditView(page);
        }
      } else if (seen.first === 'message' && name === 'quick-edit-signed-out') {
        // Signed in again, the owner signs out from Admin, then signs in and
        // opens the post once more.
        await signIn(page, 'owner', false);
        await within('Admin', page.goto(base + '/admin/index.php'));
        seen.copiesSignedIn = await localCopies(page);
        await within('signing out', Promise.all([page.waitForNavigation(), page.locator('.admin-sidebar-logout button[type=submit]').click()]));
        await within('the sign-in page to finish the sign-out', page.waitForFunction(() => window.location.hash === ''));
        seen.signedOutAt = new URL(page.url()).pathname;
        seen.copiesSignedOut = await localCopies(page);
        await signIn(page, 'owner', false);
        await within('the post, signed in again', page.goto(address, {waitUntil: 'networkidle'}));
        await quickEditForm(page).waitFor({state: 'attached'});
        seen.reopened = await quickEditView(page);
      } else if (seen.first === 'message' && name === 'quick-edit-changed') {
        // Signed in again in another tab, the post is changed there, as the
        // full editor or the API could. This page, reloaded, puts the edit
        // back, and the owner saves it.
        const other = await context.newPage();
        await signIn(other, 'owner', false);
        await within('the post in another tab', other.goto(address, {waitUntil: 'networkidle'}));
        seen.changedElsewhere = await within('the post to change in another tab', other.evaluate(async () => {
          const form = document.querySelector('[data-stream-quick-edit-form]');
          const fields = new FormData(form);
          fields.set('body', 'Changed in another tab.');
          const response = await fetch(form.action, {method: 'POST', body: fields, credentials: 'same-origin', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
          return response.status;
        }));
        await other.close();
        await within('the post to reload', page.reload({waitUntil: 'networkidle'}));
        await quickEditForm(page).waitFor({state: 'attached'});
        seen.restored = await quickEditView(page);
        if (seen.restored.open) {
          seen.second = await saveQuickEdit(page, 'the restored edit of a changed post to save or say why not');
          seen.secondView = await quickEditView(page);
        }
      }
      seen.copiesAfter = await localCopies(page);
      await context.close();
    }
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
