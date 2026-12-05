// Checks in Chrome what the editor's Link button stores (Work 59D, L49),
// where the panes point phone links, what HTML pasted into the middle of a
// paragraph becomes (L47), and the word count of each mode (L48).
// Started by scripts/editor-fidelity-runtime-test.php against a disposable
// install.
//
//   node editor-fidelity-browser-test.cjs <base URL> <JSON arguments> <report directory>
//
// Arguments: password; links, the addresses to type into the Link button,
// each with the word it links; and the file names of two Stream Posts that
// hold those words: visual (linked in the Visual pane) and markdown (linked
// in Markdown mode); phone, the file name of a Stream Post with phone
// links; and pastes, each a Stream Post's file name, the text
// the caret is put after in its Visual pane, whether Enter is pressed
// there, the HTML pasted, and the text typed after it; and counts, the file
// names of Stream Posts whose word counts are read.
// Writes results.json:
//   visual    for the Visual pane: the links it shows once the words are
//             linked (text => href), the Markdown that Markdown mode then
//             shows, whether Update Post saved, and the links the Visual
//             pane shows when the saved post is opened again
//   markdown  for Markdown mode: the Markdown once the words are linked,
//             the links the Visual pane then shows, and whether Update Post
//             saved
//   phone     the links the Visual pane and the Preview pane show for the
//             post with phone links (text => href)
//   pastes    for each paste, by file name: the Markdown that Markdown mode
//             shows after it, and whether Update Post saved
//   counts    for each counted post, by file name: the word and character
//             counts the Visual pane shows, those Markdown mode shows, and
//             those Markdown mode shows once a list item "- c" is typed at
//             the end
//   errors    page errors and failed steps
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, rawArguments, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = JSON.parse(rawArguments || '{}');
fs.mkdirSync(out, {recursive: true});
const result = {visual: {}, markdown: {}, pastes: {}, counts: {}, errors: []};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.on('pageerror', (error) => result.errors.push(page.url() + ': ' + error.message));
    // The Link button asks for the address: answer with the next one.
    let answer = null;
    page.on('dialog', (dialog) => {
      if (dialog.type() === 'prompt' && answer !== null) {
        const value = answer;
        answer = null;
        return dialog.accept(value);
      }
      return dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss();
    });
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
    const save = async () => {
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
    };
    // The links of the Visual pane: text => href, as the pane has them.
    const paneLinks = () => page.evaluate(() => {
      const links = {};
      document.querySelectorAll('#visual-editor a').forEach((link) => { links[link.textContent.trim()] = link.getAttribute('href'); });
      return links;
    });
    // Selects text in the Visual pane, as a drag over it would; with
    // collapse, puts the caret right after it instead.
    const selectInPane = (text, collapse) => page.evaluate(([text, collapse]) => {
      const visual = document.querySelector('#visual-editor');
      const walker = document.createTreeWalker(visual, NodeFilter.SHOW_TEXT);
      for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        const at = node.nodeValue.indexOf(text);
        if (at !== -1) {
          visual.focus();
          const range = document.createRange();
          range.setStart(node, collapse ? at + text.length : at);
          range.setEnd(node, at + text.length);
          window.getSelection().removeAllRanges();
          window.getSelection().addRange(range);
          return;
        }
      }
      throw Error('The Visual pane does not hold ' + JSON.stringify(text));
    }, [text, !!collapse]);
    // Selects text in Markdown mode; with collapse, puts the caret after it.
    const selectInMarkdown = (text, collapse) => page.evaluate(([text, collapse]) => {
      const field = document.querySelector('#body_markdown');
      const at = field.value.indexOf(text);
      if (at === -1) { throw Error('Markdown mode does not hold ' + JSON.stringify(text)); }
      field.focus();
      field.setSelectionRange(collapse ? at + text.length : at, at + text.length);
    }, [text, !!collapse]);

    await step('Link button, Visual pane', async () => {
      await open(args.visual);
      await mode('visual');
      for (const [word, address] of args.links) {
        await selectInPane(word);
        answer = address;
        await page.locator('[data-command="createLink"]').first().click();
      }
      // With nothing selected, the address is put in as its own link.
      await selectInPane(args.end, true);
      answer = args.solo;
      await page.locator('[data-command="createLink"]').first().click();
      result.visual.pane = await paneLinks();
      await mode('markdown');
      result.visual.markdown = await page.locator('#body_markdown').inputValue();
      await save();
      result.visual.saved = true;
      await open(args.visual);
      await mode('visual');
      result.visual.reopened = await paneLinks();
    });

    await step('Link button, Markdown mode', async () => {
      await open(args.markdown);
      await mode('markdown');
      for (const [word, address] of args.links) {
        await selectInMarkdown(word);
        answer = address;
        await page.locator('[data-markdown-command="link"]').first().click();
      }
      await selectInMarkdown(args.end, true);
      answer = args.solo;
      await page.locator('[data-markdown-command="link"]').first().click();
      result.markdown.markdown = await page.locator('#body_markdown').inputValue();
      await mode('visual');
      result.markdown.pane = await paneLinks();
      await save();
      result.markdown.saved = true;
    });

    if (args.phone) {
      await step('Phone links', async () => {
        await open(args.phone);
        await mode('visual');
        result.phone = {visual: await paneLinks()};
        await mode('preview');
        result.phone.preview = await page.evaluate(() => {
          const links = {};
          document.querySelectorAll('[data-editor-preview] a').forEach((link) => { links[link.textContent.trim()] = link.getAttribute('href'); });
          return links;
        });
      });
    }

    const counts = async () => ({
      words: (await page.locator('[data-editor-word-count]').textContent()).trim(),
      characters: (await page.locator('[data-editor-character-count]').textContent()).trim(),
    });
    for (const file of args.counts || []) {
      await step('Word counts of ' + file, async () => {
        await open(file);
        await mode('visual');
        const visual = await counts();
        await mode('markdown');
        // Long Markdown is counted once typing pauses: let that happen.
        await page.waitForTimeout(600);
        const markdown = await counts();
        await page.evaluate(() => {
          const field = document.querySelector('#body_markdown');
          field.focus();
          field.setSelectionRange(field.value.length, field.value.length);
        });
        await page.keyboard.type('\n- c');
        await page.waitForTimeout(600);
        result.counts[file] = {visual, markdown, typed: await counts()};
      });
    }

    for (const paste of args.pastes || []) {
      await step('Paste into ' + paste.file, async () => {
        await open(paste.file);
        await mode('visual');
        await selectInPane(paste.after, true);
        if (paste.enter) {
          await page.keyboard.press('Enter');
        }
        await page.evaluate(([html, text]) => {
          const transfer = new DataTransfer();
          transfer.setData('text/html', html);
          transfer.setData('text/plain', text);
          document.querySelector('#visual-editor').dispatchEvent(new ClipboardEvent('paste', {clipboardData: transfer, bubbles: true, cancelable: true}));
        }, [paste.html, paste.text || 'pasted text']);
        // The caret stays where the pasted HTML ends: typing goes on there.
        await page.keyboard.type(paste.typed || '');
        await mode('markdown');
        result.pastes[paste.file] = {markdown: await page.locator('#body_markdown').inputValue()};
        await save();
        result.pastes[paste.file].saved = true;
      });
    }
    await context.close();
  } catch (error) {
    result.errors.push(String(error && error.stack || error));
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})();
