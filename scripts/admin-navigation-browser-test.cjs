// Deletes an account in the account editor in Chrome, under the Admin's real
// Content Security Policy, answering the confirmation question: "decline"
// cancels it and "accept" goes ahead. Started by
// scripts/admin-navigation-runtime-test.php against a disposable install,
// which checks the account in the database after each run. Every wait has a
// time limit.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, accountId, username, answer, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
if (!['decline', 'accept'].includes(answer)) {
  throw Error('Answer decline or accept.');
}
const LIMIT = 15000;
const result = {answer, questions: [], violations: []};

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
