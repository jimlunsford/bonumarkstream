// Deletes an account in the account editor in Chrome, under the Admin's real
// Content Security Policy, answering the confirmation question: "decline"
// cancels it and "accept" goes ahead. With "composer" instead, it writes two
// posts in the Stream composer: one saved with Save draft after choosing a
// slug and indexing in Advanced options, one sent on with Continue in full
// editor. Started by scripts/admin-navigation-runtime-test.php against a
// disposable install, which checks the account or the posts in the database
// after each run. Every wait has a time limit.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, accountId, username, answer, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
if (!['decline', 'accept', 'composer'].includes(answer)) {
  throw Error('Answer decline or accept, or name composer.');
}
const LIMIT = 15000;
const result = {answer, questions: [], violations: []};

// Writes one post in the Stream composer and sends it with the More options
// action named action (draft or continue). What the page shows on the way
// goes into seen step by step, so a step that fails leaves the earlier ones.
// Returns the address the composer opens.
async function compose(page, seen, body, slug, robots, action) {
  await page.goto(base + '/?compose=1');
  const form = page.locator('#stream-composer-form');
  const more = form.locator('[data-stream-more-menu]');
  const toggle = more.locator('[data-stream-advanced-toggle]');
  const panel = form.locator('[data-stream-advanced-panel]');
  seen.start = {advanced: await panel.isVisible(), menu: await toggle.isVisible()};
  await more.locator('summary').click();
  seen.menu = {items: (await more.locator('button').allInnerTexts()).map((text) => text.trim()), advanced: await panel.isVisible()};
  await toggle.click();
  seen.advanced = {
    advanced: await panel.isVisible(),
    expanded: await toggle.getAttribute('aria-expanded'),
    menu: await more.evaluate((details) => details.open),
    focus: await page.evaluate(() => (document.activeElement && document.activeElement.getAttribute('name')) || ''),
  };
  await form.locator('[name=stream_body]').fill(body);
  await panel.locator('[name=stream_slug]').fill(slug);
  await panel.locator('[name=stream_robots]').selectOption(robots);
  await more.locator('summary').click();
  await Promise.all([page.waitForNavigation(), more.locator('[data-stream-action=' + action + ']').click()]);
  return page.url();
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    context.setDefaultTimeout(LIMIT);
    context.setDefaultNavigationTimeout(LIMIT);
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.on('console', (message) => {
      if (/Content Security Policy|Refused to execute/i.test(message.text())) {
        result.violations.push(page.url() + ': ' + message.text());
      }
    });
    page.on('dialog', async (dialog) => {
      result.questions.push(dialog.type() + ': ' + dialog.message());
      await (answer === 'accept' ? dialog.accept() : dialog.dismiss());
    });

    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);

    if (answer === 'composer') {
      result.composer = {};
      result.composer.draft = {url: await compose(page, result.composer, 'Composer draft from Chrome.', 'composer-chrome-draft', 'noindex,follow', 'draft')};
      const url = await compose(page, {}, 'Composer continue from Chrome.', 'composer-chrome-continue', '', 'continue');
      result.composer.continue = {url, body: await page.locator('[name=body_markdown]').first().inputValue()};
      await context.close();
      return;
    }

    await page.goto(base + '/admin/user-edit.php?id=' + accountId);
    const form = page.locator('form[data-confirm]', {has: page.locator('#confirm_username')});
    result.forms = await form.count();
    // The form's own required confirmation comes first: the username.
    await form.locator('#confirm_username').fill(username);
    const submit = form.locator('button[type=submit]').first();
    if (answer === 'accept') {
      await Promise.all([page.waitForNavigation(), submit.click()]);
    } else {
      await submit.click();
      // Declined, the form is not sent: nothing navigates.
      await page.waitForTimeout(1000);
    }
    result.url = page.url();
    result.text = (await page.locator('body').innerText()).slice(0, 4000);
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results-' + answer + '.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
