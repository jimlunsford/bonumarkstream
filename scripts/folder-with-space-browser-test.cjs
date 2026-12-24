// Drives a disposable install in a folder named "my blog" in Chrome: signs
// in without and with Remember this device, opens Admin pages, saves a post
// in the full editor, signs out, and likes a post. Started by scripts/folder-with-space-runtime-test.php,
// which seeds the post and checks the results. Every wait has a time limit,
// and a wait that runs out says what it was waiting for.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out, sessionName, post] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+\/my%20blog$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install in the folder "my blog" is required.');
}
fs.mkdirSync(out, {recursive: true});
const LIMIT = 15000;
const origin = new URL(base).origin;
const result = {steps: {}};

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
    const open = async () => {
      const context = await browser.newContext({viewport: {width: 1440, height: 900}});
      context.setDefaultTimeout(LIMIT);
      context.setDefaultNavigationTimeout(LIMIT);
      await context.route('**/*', (route) => (new URL(route.request().url()).origin === origin ? route.continue() : route.abort()));
      const page = await context.newPage();
      page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));
      return {context, page};
    };
    // The cookies Chrome keeps, by name, with the path each has.
    const cookies = async (context) => (await context.cookies()).map((cookie) => ({name: cookie.name, path: cookie.path, value: cookie.value})).sort((a, b) => (a.name < b.name ? -1 : 1));
    const shown = (list) => list.map((cookie) => ({name: cookie.name, path: cookie.path}));
    // Whether the page is an Admin page for a signed-in owner.
    const signedIn = async (page) => new URL(page.url()).pathname.indexOf('/admin/login.php') === -1 && (await page.locator('form[data-sign-out]').count()) > 0;
    const signIn = async (page, remember) => {
      await within('the sign-in page', page.goto(base + '/admin/login.php'));
      await page.locator('#username').fill('owner');
      await page.locator('#password').fill(password);
      if (remember) {
        await page.locator('#remember_me').check();
      }
      // The sign-in answers with a redirect to the Dashboard, or with an error.
      const answered = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/admin/login.php'));
      const landed = page.waitForNavigation().catch(() => null);
      await page.locator('form.panel button[type=submit]').click();
      const answer = await within('the sign-in to be answered', answered);
      await within('the page after signing in', landed);
      return {status: answer.status(), signedIn: await signedIn(page), title: await page.title()};
    };
    // Sign out with the Admin's Sign out button; whether the Admin then asks to sign in.
    const signOut = async (page) => {
      if (!(await signedIn(page))) {
        return false;
      }
      await within('signing out', Promise.all([page.waitForNavigation(), page.locator('form[data-sign-out] button[type=submit]').first().click()]));
      await within('the Dashboard, after signing out', page.goto(base + '/admin/'));
      return new URL(page.url()).pathname.endsWith('/admin/login.php') && (await page.locator('#password').count()) > 0;
    };

    const first = await open();
    const step = result.steps['sign in'] = await signIn(first.page, false);
    step.cookies = shown(await cookies(first.context));
    const pages = result.steps.pages = {};
    for (const address of ['/admin/', '/admin/content.php', '/admin/media.php']) {
      await within(address, first.page.goto(base + address));
      pages[address] = await signedIn(first.page);
    }
    // The full editor, with the copy it keeps in the browser when an
    // autosave fails.
    const copies = () => first.page.evaluate(() => Object.keys(window.localStorage).filter((key) => key.indexOf('bonumark-autosave:') === 0));
    const editor = async () => {
      await within('the full editor', first.page.goto(base + '/admin/edit.php?id=' + post));
      await first.page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    };
    await editor();
    await first.page.evaluate((key) => window.localStorage.setItem(key, JSON.stringify({title: 'A Post To Like', slug: 'post-to-like', markdown: 'Text the browser kept.', savedAt: new Date(Date.now() + 3600000).toISOString(), source: 'browser'})), await first.page.locator('form input[name=autosave_key]').first().inputValue());
    const save = result.steps['editor save'] = {kept: await copies()};
    await within('the save', Promise.all([first.page.waitForNavigation(), first.page.locator('.publish-main-button').first().click()]));
    save.left = await copies();
    const answered = first.page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).pathname.endsWith('/admin/autosave.php'));
    await editor();
    await within('the server\'s answer about its copy', answered);
    save.offered = await first.page.locator('[data-autosave-banner]').evaluate((banner) => !banner.hidden && banner.style.display !== 'none');

    const before = (await cookies(first.context)).find((cookie) => cookie.name === sessionName);
    const signedOut = await signOut(first.page);
    const after = (await cookies(first.context)).find((cookie) => cookie.name === sessionName);
    result.steps['sign out'] = {signedOut, sessionKept: !!(before && after && before.value === after.value)};

    const remembered = result.steps['remembered sign in'] = await signIn(first.page, true);
    remembered.cookies = shown(await cookies(first.context));
    const device = (await first.context.cookies()).filter((cookie) => cookie.name === 'bms_remember');
    await first.context.close();

    // A new window with only the remembered-device cookie.
    const second = await open();
    await second.context.addCookies(device);
    await within('the Dashboard, with the remembered device', second.page.goto(base + '/admin/'));
    result.steps['remembered device'] = {signedIn: await signedIn(second.page)};
    const deviceSignedOut = await signOut(second.page);
    result.steps['remembered sign out'] = {signedOut: deviceSignedOut, cookies: shown(await cookies(second.context))};
    await second.context.close();

    const third = await open();
    await within('the post', third.page.goto(base + '/stream/post-to-like/'));
    const button = third.page.locator('[data-stream-like][data-like-slug="post-to-like"]').first();
    await button.waitFor({state: 'visible'});
    const [answer] = await within('the like to be answered', Promise.all([
      third.page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/stream-like.php')),
      button.click(),
    ]));
    await within('the like button to show the like', third.page.waitForFunction(() => {
      const liked = document.querySelector('[data-stream-like][data-like-slug="post-to-like"]');
      return liked && liked.getAttribute('aria-pressed') === 'true';
    }).catch(() => null));
    const likeCookie = (await third.context.cookies()).find((cookie) => cookie.name === 'bms_stream_like_key');
    result.steps.like = {
      status: answer.status(),
      pressed: await button.getAttribute('aria-pressed'),
      count: await button.getAttribute('data-like-count'),
      likeCookiePath: likeCookie ? likeCookie.path : '',
    };
    await third.context.close();
  } catch (error) {
    result.error = String(error && error.message ? error.message : error);
    console.error(result.error);
    process.exitCode = 1;
  } finally {
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
    await browser.close();
  }
})();
