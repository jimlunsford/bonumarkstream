// Drives a disposable install in Chrome with two commenter accounts in one
// browser: Alice types a comment, and in another tab of the same browser she
// signs out, and Bob, or Alice again, signs in. Then Alice's tab posts the
// comment. Started by scripts/comment-account-change-runtime-test.php,
// which seeds the post and checks the results and the database. Then Alice
// posts a comment whose answer never arrives, or arrives as another server's
// error page, and posts it again, and one after which the comments can't be
// shown. Every wait has a time limit, and a wait that runs out says what it
// was waiting for.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
const shots = process.env.BMS_COMMENT_ACCOUNT_SHOTS || '';
const LIMIT = 15000;
const result = {scenarios: {}};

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

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const open = async () => {
      const context = await browser.newContext({viewport: {width: 1440, height: 900}});
      context.setDefaultTimeout(LIMIT);
      context.setDefaultNavigationTimeout(LIMIT);
      await context.route('**/*', (route) => (new URL(route.request().url()).origin === base ? route.continue() : route.abort()));
      const page = await context.newPage();
      page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));
      return {context, page};
    };
    const signIn = async (page, account) => {
      await within('the account page', page.goto(base + '/account.php'));
      const form = page.locator('form.account-form');
      if (await form.count() === 0) { throw Error('The account page has no sign-in form for ' + account + '.'); }
      await form.locator('[name=username]').fill(account);
      await form.locator('[name=password]').fill(password);
      await within('signing in as ' + account, Promise.all([page.waitForNavigation(), form.locator('button[type=submit]').click()]));
    };
    const signOut = async (page) => {
      await within('the account page', page.goto(base + '/account.php'));
      await within('signing out', Promise.all([page.waitForNavigation(), page.locator('form[data-sign-out] button[type=submit]').click()]));
    };
    const shoot = async (page, name) => {
      if (!shots) { return; }
      fs.mkdirSync(shots, {recursive: true});
      const form = page.locator('[data-comment-form]');
      await form.scrollIntoViewIfNeeded();
      await page.screenshot({path: path.join(shots, name + '-desktop.png')});
      await page.setViewportSize({width: 390, height: 844});
      await sleep(300);
      await form.scrollIntoViewIfNeeded();
      await page.screenshot({path: path.join(shots, name + '-phone.png')});
      await page.setViewportSize({width: 1440, height: 900});
    };
    const listed = (page, text) => page.locator('[data-public-comment-list]').innerText().then((list) => list.indexOf(text) !== -1).catch(() => false);

    for (const scenario of ['other-account', 'same-account']) {
      const text = 'Comment typed by Alice, ' + scenario + '.';
      const seen = result.scenarios[scenario] = {text, posts: []};
      const {context, page} = await open();
      page.on('response', (response) => {
        if (response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/comments.php')) { seen.posts.push(response.status()); }
      });
      await signIn(page, 'alice');
      await within('the post with its comments', page.goto(base + '/stream/comment-post/'));
      const body = page.locator('[data-comment-form] textarea');
      await body.waitFor({state: 'visible'});
      await body.fill(text);
      seen.formAccount = await page.locator('[data-comment-form]').getAttribute('data-comment-account');

      // Another tab of the same browser.
      const other = await context.newPage();
      await signOut(other);
      await signIn(other, scenario === 'other-account' ? 'bob' : 'alice');
      await other.close();

      await page.locator('[data-comment-form] button[type=submit]').click();
      await within('the comment to show, or a notice to say why not', page.waitForFunction((text) => {
        const list = document.querySelector('[data-public-comment-list]');
        const kept = document.querySelector('[data-comment-kept]');
        return (list && list.textContent.indexOf(text) !== -1) || (kept && kept.textContent !== '');
      }, text));
      // Long enough for a comment sent again on its own to be answered.
      await sleep(1500);
      seen.postsAfterClick = seen.posts.slice();
      seen.listed = await listed(page, text);
      seen.notice = await page.locator('[data-comment-kept]').innerText().catch(() => '');
      seen.body = await body.inputValue({timeout: 1000}).catch(() => '');
      seen.formAccountAfter = await page.locator('[data-comment-form]').getAttribute('data-comment-account').catch(() => '');
      if (scenario === 'other-account' && seen.body === text) {
        await shoot(page, 'comment-other-account');
        const again = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/comments.php'));
        await page.locator('[data-comment-form] button[type=submit]').click();
        seen.postedAgain = (await within('the comment, posted again, to be answered', again)).status();
        await within('the comment to show', page.waitForFunction((text) => (document.querySelector('[data-public-comment-list]') || {textContent: ''}).textContent.indexOf(text) !== -1, text));
        seen.listedAfter = true;
      }
      await context.close();
    }

    // The comment is stored, and what comes back doesn't say so.
    for (const scenario of ['lost-answer', 'gateway-error']) {
      const text = 'Comment typed by Alice, ' + scenario + '.';
      const seen = result.scenarios[scenario] = {text};
      const {context, page} = await open();
      await signIn(page, 'alice');
      await within('the post with its comments', page.goto(base + '/stream/comment-post/'));
      const body = page.locator('[data-comment-form] textarea');
      await body.waitFor({state: 'visible'});
      await body.fill(text);
      let answers = 0;
      await page.route('**/comments.php', async (route) => {
        if (route.request().method() !== 'POST' || answers++ > 1) { return route.fallback(); }
        await route.fetch();
        return scenario === 'lost-answer' ? route.abort() : route.fulfill({status: 504, contentType: 'text/html', body: '<h1>Gateway Timeout</h1>'});
      });
      seen.notices = [];
      for (let time = 0; time < 2; time++) {
        const done = page.waitForFunction((before) => {
          const kept = document.querySelector('[data-comment-kept]');
          const button = document.querySelector('[data-comment-form] button[type=submit]');
          return kept && kept !== before && button && !button.disabled;
        }, await page.locator('[data-comment-kept]').elementHandle({timeout: 100}).catch(() => null));
        await page.locator('[data-comment-form] button[type=submit]').click();
        await within('what the form says of a comment with no answer', done);
        seen.notices.push(await page.locator('.comment-notice').allInnerTexts());
      }
      seen.body = await body.inputValue();
      await shoot(page, 'comment-' + scenario);
      await page.locator('[data-comment-form] button[type=submit]').click();
      await within('the comment to show', page.waitForFunction((text) => (document.querySelector('[data-public-comment-list]') || {textContent: ''}).textContent.indexOf(text) !== -1, text));
      seen.notice = await page.locator('.comment-notice').allInnerTexts();
      seen.shown = await page.locator('.comment-item', {hasText: text}).count();
      seen.bodyAfter = await body.inputValue();
      await context.close();
    }

    {
      // The site's own view of the comments fails once this one is among them.
      const text = 'Comment typed by Alice, unreadable-list.';
      const seen = result.scenarios['unreadable-list'] = {text};
      const {context, page} = await open();
      await signIn(page, 'alice');
      await within('the post with its comments', page.goto(base + '/stream/comment-post/'));
      const body = page.locator('[data-comment-form] textarea');
      await body.waitFor({state: 'visible'});
      await body.fill(text);
      await page.locator('[data-comment-form] button[type=submit]').click();
      await within('the answer', page.waitForFunction(() => !document.querySelector('[data-comment-form]') || document.querySelector('.comment-notice')));
      seen.mount = (await page.locator('[data-comments-mount]').innerText()).trim();
      if (shots) { await page.screenshot({path: path.join(shots, 'comment-unreadable-list-desktop.png')}); }
      await context.close();
    }
  } catch (error) {
    result.error = String(error && error.message ? error.message : error);
    console.error(result.error);
    process.exitCode = 1;
  } finally {
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
    await browser.close();
  }
})();
