// Drives a disposable install in Chrome whose host gives PHP another
// character set than UTF-8: reads its Home page, and saves Site Identity
// with accents and quotes in the tagline. Started by
// scripts/character-set-runtime-test.php, which checks the results. Every
// wait has a time limit.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out, tagline] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const LIMIT = 15000;
const result = {steps: {}};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox', '--no-proxy-server']});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    context.setDefaultTimeout(LIMIT);
    context.setDefaultNavigationTimeout(LIMIT);
    await context.route('**/*', (route) => (new URL(route.request().url()).origin === base ? route.continue() : route.abort()));
    const page = await context.newPage();
    await page.goto(base + '/');
    result.steps.home = {charset: await page.evaluate(() => document.characterSet), text: await page.locator('body').innerText()};
    await page.goto(base + '/admin/login.php');
    result.steps.signIn = {charset: await page.evaluate(() => document.characterSet)};
    await page.locator('#username').fill('owner');
    await page.locator('#password').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('form.panel button[type=submit]').click()]);
    await page.goto(base + '/admin/site-identity.php');
    const field = page.locator('[name=site_tagline]');
    result.steps.form = {charset: await page.evaluate(() => document.characterSet), before: await field.inputValue()};
    await field.fill(tagline);
    await Promise.all([page.waitForNavigation(), field.evaluate((element) => element.form.requestSubmit())]);
    result.steps.saved = {after: await page.locator('[name=site_tagline]').inputValue()};
  } catch (error) {
    result.error = String(error.message).split('\n')[0];
    console.error(error.stack);
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'result.json'), JSON.stringify(result, null, 2));
  }
  process.exit(result.error ? 1 : 0);
})();
