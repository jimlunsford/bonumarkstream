// Checks in Chrome that the editor keeps the text of blocks, list items,
// table cells, and lines apart (Work 59C, L45). Started by
// scripts/plain-text-blocks-runtime-test.php against a disposable install.
//
//   node plain-text-blocks-browser-test.cjs <base URL> <JSON arguments> <report directory>
//
// Arguments: password, and the file names of three Stream Posts: counted
// (a paragraph, a list with a nested item, and a table), typed ("Alpha"),
// and pasted (empty). Writes results.json:
//   counted  the word and character counts the Visual pane shows for counted
//   typed    the counts after Enter, "Beta", Shift+Enter, "Gamma" are typed
//            after "Alpha" in the Visual pane; the Markdown that Markdown
//            mode then shows; the HTML of the Visual pane's block that holds
//            "Beta" when it is shown again from that Markdown (Work 65A);
//            and whether Update Post saved it
//   pasted   the Markdown of pasted after HTML is pasted into its empty
//            Visual pane, as Markdown mode shows it, and whether Update Post
//            saved it
//   errors   page errors and failed steps
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, rawArguments, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = JSON.parse(rawArguments || '{}');
fs.mkdirSync(out, {recursive: true});
const result = {counted: {}, typed: {}, pasted: {}, errors: []};

// HTML another page might put on the clipboard: a definition list, a
// details element, a table in a list item, a line break in inline code, and
// a code block laid out as a list, one item a line.
const PASTED = '<dl><dt>Term</dt><dd>Definition</dd></dl>'
  + '<details><summary>Summary</summary>Details text</details>'
  + '<ul><li>Item<table><tr><td>A</td><td>B</td></tr><tr><td>C</td><td>D</td></tr></table></li></ul>'
  + '<p>Use <code>one<br>two</code> here</p>'
  + '<pre><ol><li>line one</li><li>line two</li></ol></pre>';

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.on('pageerror', (error) => result.errors.push(page.url() + ': ' + error.message));
    const step = async (label, callback) => {
      process.stdout.write(new Date().toISOString() + ' ' + label + '\n');
      try {
        await callback();
      } catch (error) {
        result.errors.push(label + ': ' + String(error.message || error).split('\n')[0]);
      }
    };

    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(args.password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);

    const open = async (file) => {
      await page.goto(base + '/admin/edit.php?type=published&file=' + file);
      await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    };
    const mode = async (name) => {
      await page.locator('#editor-tab-' + name).click();
      await page.locator('[data-bonumark-editor][data-current-mode="' + name + '"]').waitFor({state: 'attached'});
    };
    const counts = async () => ({
      words: (await page.locator('[data-editor-word-count]').textContent()).trim(),
      characters: (await page.locator('[data-editor-character-count]').textContent()).trim(),
    });
    // Puts the caret right after text in the Visual pane, as a click there would.
    const caretAfter = (text) => page.evaluate((text) => {
      const visual = document.querySelector('#visual-editor');
      const walker = document.createTreeWalker(visual, NodeFilter.SHOW_TEXT);
      for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        const at = node.nodeValue.indexOf(text);
        if (at !== -1) {
          visual.focus();
          const range = document.createRange();
          range.setStart(node, at + text.length);
          range.collapse(true);
          window.getSelection().removeAllRanges();
          window.getSelection().addRange(range);
          return;
        }
      }
      throw Error('The Visual pane does not hold ' + JSON.stringify(text));
    }, text);

    await step('Counts of a list and a table', async () => {
      await open(args.counted);
      await mode('visual');
      result.counted = await counts();
    });

    await step('Counts of typed paragraphs and lines', async () => {
      await open(args.typed);
      await mode('visual');
      await caretAfter('Alpha');
      await page.keyboard.press('Enter');
      await page.keyboard.type('Beta');
      await page.keyboard.press('Shift+Enter');
      await page.keyboard.type('Gamma');
      result.typed = await counts();
      await mode('markdown');
      result.typed.markdown = await page.locator('#body_markdown').inputValue();
      await mode('visual');
      result.typed.visual = await page.evaluate(() => {
        const block = Array.from(document.querySelectorAll('#visual-editor p')).find((node) => node.textContent.includes('Beta'));
        return block ? block.innerHTML : null;
      });
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
      result.typed.saved = true;
    });

    await step('Pasted HTML', async () => {
      await open(args.pasted);
      await mode('visual');
      await page.locator('#visual-editor').focus();
      await page.evaluate((html) => {
        const transfer = new DataTransfer();
        transfer.setData('text/html', html);
        transfer.setData('text/plain', 'plain text');
        document.querySelector('#visual-editor').dispatchEvent(new ClipboardEvent('paste', {clipboardData: transfer, bubbles: true, cancelable: true}));
      }, PASTED);
      await mode('markdown');
      result.pasted.markdown = await page.locator('#body_markdown').inputValue();
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
      result.pasted.saved = true;
    });
    await context.close();
  } catch (error) {
    result.errors.push(String(error && error.stack || error));
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})();
