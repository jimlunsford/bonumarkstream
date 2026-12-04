// Runs the Markdown corpus through the Stream Post and Page editors of a
// disposable install in Chrome, then saves whole-corpus bodies through the
// real Admin forms. Started by scripts/editor-markdown-corpus-runtime-test.php,
// which writes cases.json, seeds the records, and checks the results.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const {runs, forms} = JSON.parse(fs.readFileSync(path.join(out, 'cases.json'), 'utf8'));
const result = {version: '', editors: {}, saved: []};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  result.version = browser.version();
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    // Leaving an editor with changes that were never saved asks first.
    page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
    page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));
    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);

    const open = async (url) => {
      await page.goto(base + url);
      await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    };
    const mode = async (name) => {
      await page.locator('#editor-tab-' + name).click();
      await page.locator('[data-bonumark-editor][data-current-mode="' + name + '"]').waitFor({state: 'attached'});
    };
    const textarea = page.locator('#body_markdown');
    const show = async (markdown) => {
      await mode('markdown');
      await textarea.fill(markdown);
      await mode('visual');
    };
    const read = async () => {
      await mode('markdown');
      return textarea.inputValue();
    };
    // Puts the caret right after text, in the first element of the Visual
    // pane that matches selector and holds it, as a click there would.
    const caretAfter = async (selector, text) => {
      await page.evaluate(({selector, text}) => {
        const visual = document.querySelector('#visual-editor');
        const scope = Array.from(visual.querySelectorAll(selector)).find((node) => node.textContent.includes(text));
        if (!scope) { throw Error('No ' + selector + ' holds ' + JSON.stringify(text)); }
        const walker = document.createTreeWalker(scope, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
          const at = node.nodeValue.indexOf(text);
          if (at !== -1) {
            visual.focus();
            const range = document.createRange();
            range.setStart(node, at + text.length);
            range.collapse(true);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
            return;
          }
        }
        throw Error(JSON.stringify(text) + ' is split across elements.');
      }, {selector, text});
    };
    const touch = async (edit) => {
      await caretAfter(edit.selector, edit.text);
      await page.keyboard.type('x');
      await page.keyboard.press('Backspace');
    };

    // The corpus in each editor. Nothing here is saved.
    for (const [editor, url] of [['stream', '/admin/edit.php?type=published&file=corpus-scratch.md'], ['page', '/admin/page-edit.php?type=published&file=corpus-page-scratch.md']]) {
      await open(url);
      result.editors[editor] = {};
      for (const run of runs) {
        const outcome = {edits: []};
        try {
          await show(run.markdown);
          outcome.none = await read();
          await show(run.markdown);
          await touch(run.edits[0]);
          outcome.touch = await read();
          for (const edit of run.edits) {
            try {
              await show(run.markdown);
              await caretAfter(edit.selector, edit.text);
              await page.keyboard.type(edit.typed);
              outcome.edits.push(await read());
            } catch (error) {
              outcome.edits.push({error: String(error.message || error)});
              console.error(editor + ' ' + run.id + ': ' + (error.message || error));
            }
          }
        } catch (error) {
          outcome.error = String(error.message || error);
          console.error(editor + ' ' + run.id + ': ' + outcome.error);
        }
        result.editors[editor][run.id] = outcome;
      }
      console.log('CORPUS ' + editor + ' ' + runs.length + ' cases');
    }

    // The real Admin forms, on whole-corpus bodies.
    for (const [slug, type, variant] of forms) {
      await open((type === 'page' ? '/admin/page-edit.php?type=published&file=' : '/admin/edit.php?type=published&file=') + slug + '.md');
      await mode(variant === 'markdown' ? 'markdown' : 'visual');
      if (variant === 'touch') {
        await touch({selector: 'p', text: 'Alpha paragraph.'});
      } else if (variant === 'edit') {
        await caretAfter('p', 'Alpha paragraph.');
        await page.keyboard.type(' Edited.');
        await page.screenshot({path: path.join(out, type + '-visual-edit.png'), fullPage: false});
      }
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
      result.saved.push(slug);
      console.log('SAVED ' + slug);
    }
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
