// The report cards of Admin -> Analytics in Chrome. Started by
// scripts/analytics-screen-runtime-test.php against a disposable install.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const result = {widths: {}};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      const context = await browser.newContext({viewport: {width, height}});
      await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
      const page = await context.newPage();
      await page.goto(base + '/admin/login.php');
      await page.locator('[name=username]').fill('owner');
      await page.locator('[name=password]').fill(password);
      await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
      await page.goto(base + '/admin/analytics.php');
      result.widths[width] = await page.evaluate(() => {
        const grid = document.querySelector('.analytics-report-grid');
        const top = grid.getBoundingClientRect().top;
        return [...grid.children].map((card) => {
          const box = card.getBoundingClientRect();
          return {left: Math.round(box.left), top: Math.round(box.top - top), bottom: Math.round(box.bottom - top), margin: getComputedStyle(card).marginTop};
        });
      });
      await context.close();
    }
  } finally {
    await browser.close();
  }
  fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result));
})().catch((error) => {
  console.error(error);
  process.exit(1);
});
