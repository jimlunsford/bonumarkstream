// Opens a site's static copy, served as plain files, in Chrome: presses Load
// More until nothing is left, and opens a post. Started by
// scripts/export-files-runtime-test.php. Every wait has a time limit.
const {chromium} = require('playwright-core');

const [base, post] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base)) {
  throw Error('A loopback address is required.');
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const page = await browser.newPage({viewport: {width: 1440, height: 900}});
    page.setDefaultTimeout(15000);
    const missing = [];
    page.on('response', response => {
      if (response.status() >= 400 && !response.url().endsWith('/favicon.ico')) {
        missing.push(response.url().slice(base.length));
      }
    });
    await page.goto(base + '/');
    const cards = () => page.locator('.stream-feed [data-stream-card]').count();
    const shown = [await cards()];
    while (await page.locator('.pagination-older a[href]').count() > 0 && shown.length < 10) {
      const before = shown[shown.length - 1];
      await page.click('.pagination-older a');
      await page.waitForFunction(count => document.querySelectorAll('.stream-feed [data-stream-card]').length > count, before);
      shown.push(await cards());
    }
    await page.goto(base + post);
    await page.waitForTimeout(500);
    const words = await page.locator('main').innerText();
    const actions = await page.locator('[data-stream-like], [data-public-comments], [data-comments-mount], a[href*="/profile/"]').count();
    process.stdout.write(JSON.stringify({shown, missing, words, actions}));
  } finally {
    await browser.close();
  }
})().catch(error => {
  process.stderr.write(String(error && error.stack || error));
  process.exit(1);
});
