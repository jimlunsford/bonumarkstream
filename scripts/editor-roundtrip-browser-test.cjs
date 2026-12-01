// Drives the Stream Post and Page editors of a disposable install in Chrome.
// Started by scripts/editor-roundtrip-runtime-test.php, which seeds the
// records and checks what each save stored.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
const result = {version: '', steps: []};
const step = (label) => { result.steps.push(label); console.log('STEP ' + label); };

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  result.version = browser.version();
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.on('dialog', (dialog) => dialog.dismiss());
    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);

    const open = async (url) => {
      await page.goto(base + url);
      // The editor script marks its root with the current mode once it runs.
      await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    };
    const save = async () => {
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
    };
    const mode = async (name) => {
      await page.locator('#editor-tab-' + name).click();
    };

    // A Visual-mode save with no edits.
    await open('/admin/edit.php?type=published&file=roundtrip-visual.md');
    await save();
    step('visual-save');

    // Switching through every mode without editing, then saving from Visual.
    await open('/admin/edit.php?type=published&file=roundtrip-modes.md');
    await mode('markdown');
    await mode('visual');
    await mode('preview');
    await mode('visual');
    await save();
    step('mode-switch-save');

    // The same for a Page, which shares the editor.
    await open('/admin/page-edit.php?type=published&file=roundtrip-page.md');
    await save();
    step('page-visual-save');

    // The owner's last mode is remembered. Opening a post straight into
    // Markdown mode and saving must not rewrite it either.
    await open('/admin/edit.php?type=published&file=roundtrip-markdown.md');
    await mode('markdown');
    await open('/admin/edit.php?type=published&file=roundtrip-markdown.md');
    await save();
    step('markdown-mode-save');

    // A Markdown edit is stored exactly as typed.
    await open('/admin/edit.php?type=published&file=roundtrip-markdown-edit.md');
    await mode('markdown');
    const textarea = page.locator('#body_markdown');
    // Select the trailing line break so the typed paragraph follows the last one.
    await textarea.evaluate((node) => { node.focus(); node.setSelectionRange(node.value.trimEnd().length, node.value.length); });
    await page.keyboard.type('\n\nAdded in Markdown.');
    await save();
    step('markdown-edit-save');

    // An edit in the Visual pane is still written back.
    await open('/admin/edit.php?type=published&file=roundtrip-visual-edit.md');
    await mode('visual');
    await page.locator('#visual-editor p').last().click();
    await page.keyboard.press('End');
    await page.keyboard.type(' Added in Visual.');
    await save();
    step('visual-edit-save');

    await page.screenshot({path: path.join(out, 'editor-after-visual-edit.png'), fullPage: false});
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
