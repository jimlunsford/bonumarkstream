// Midnight Ledger in Chrome, for theme-settings-runtime-test.php: at 1440
// pixels, how wide each page's header, footer and content are, and the space
// inside its panels.
const { chromium } = require('playwright-core');

const [, , base, password, list] = process.argv;

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox'] });
  const result = {};
  try {
    const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
    await page.goto(base + '/admin/login.php');
    await page.fill('[name="username"]', 'owner');
    await page.fill('[name="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('[name="password"]', 'Enter')]);
    for (const [name, path] of Object.entries(JSON.parse(list))) {
      await page.goto(base + path);
      if (name.includes('comments')) { await page.waitForSelector('.stream-comments'); }
      result[name] = await page.evaluate(() => {
        const width = (selector) => Math.round(document.querySelector(selector).getBoundingClientRect().width);
        // What a visitor sees of the content: its panels, cards and texts.
        const shown = [...document.querySelectorAll('main article, main section, main form, main p, main h1, main h2')].filter((element) => element.getClientRects().length > 0);
        return {
          header: width('header.site-header'),
          footer: width('footer.site-footer'),
          content: shown.map((element) => Math.round(element.getBoundingClientRect().width)).join(' '),
          spacing: shown.map((element) => getComputedStyle(element).padding).join(', '),
        };
      });
    }
  } finally {
    await browser.close();
  }
  console.log(JSON.stringify(result));
})().catch((error) => { console.log(String(error)); process.exit(1); });
