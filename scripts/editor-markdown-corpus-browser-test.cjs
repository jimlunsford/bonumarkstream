// Runs the Markdown corpus through the Stream Post and Page editors of a
// disposable install in Chrome, then saves whole-corpus bodies through the
// real Admin forms, and links made in the editor through Update Post.
// Started by scripts/editor-markdown-corpus-runtime-test.php, which writes
// cases.json, seeds the records, and checks the results.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const {runs, forms, links} = JSON.parse(fs.readFileSync(path.join(out, 'cases.json'), 'utf8'));
const result = {version: '', editors: {}, public_lists: {}, public_targets: {}, public_breaks: {}, public_texts: {}, saved: [], links: {}};

// Runs in the page: the outermost lists in the element selector names, or
// in html, each as its kind, the number it starts at, and its items, each
// with its text and the lists nested under it, written as HTML.
const listsIn = ({selector, html}) => {
  let root = null;
  if (typeof html === 'string') {
    const template = document.createElement('template');
    template.innerHTML = html;
    root = template.content;
  } else {
    root = document.querySelector(selector);
  }
  if (!root) { return null; }
  const isList = (node) => node.nodeType === 1 && /^(UL|OL)$/.test(node.tagName);
  const write = (list) => {
    const tag = list.tagName.toLowerCase();
    const start = tag === 'ol' && list.hasAttribute('start') ? ' start="' + list.getAttribute('start') + '"' : '';
    return '<' + tag + start + '>' + Array.from(list.children).map((item) => {
      const text = Array.from(item.childNodes).filter((child) => !isList(child)).map((child) => child.textContent).join('').replace(/\s+/g, ' ').trim();
      return '<li>' + text + Array.from(item.children).filter(isList).map(write).join('') + '</li>';
    }).join('') + '</' + tag + '>';
  };
  return Array.from(root.querySelectorAll('ul, ol'))
    .filter((list) => !(list.parentElement && list.parentElement.closest('ul, ol')))
    .map(write);
};

// Runs in the page: where each link, image, and media element in the
// element selector names, or in html, points, in document order.
const targetsIn = ({selector, html}) => {
  let root = null;
  if (typeof html === 'string') {
    const template = document.createElement('template');
    template.innerHTML = html;
    root = template.content;
  } else {
    root = document.querySelector(selector);
  }
  if (!root) { return null; }
  return Array.from(root.querySelectorAll('a[href], img[src], audio[src], video[src], source[src]'))
    .map((node) => node.tagName.toLowerCase() + ' ' + node.getAttribute(node.tagName === 'A' ? 'href' : 'src'));
};

// Runs in the page: each block in the element selector names, or in html,
// that holds a line break (<br>), as its text with each break written as
// "|", in document order (Work 65A).
const breaksIn = ({selector, html}) => {
  let root = null;
  if (typeof html === 'string') {
    const template = document.createElement('template');
    template.innerHTML = html;
    root = template.content;
  } else {
    root = document.querySelector(selector);
  }
  if (!root) { return null; }
  const blocks = [];
  root.querySelectorAll('br').forEach((br) => {
    const block = br.parentElement && br.parentElement.closest('p, li, td, th, h1, h2, h3, h4, h5, h6');
    if (block && blocks.indexOf(block) === -1) { blocks.push(block); }
  });
  const text = (node) => Array.from(node.childNodes).map((child) => {
    if (child.nodeType === 3) { return child.nodeValue; }
    if (child.nodeType !== 1) { return ''; }
    return child.tagName === 'BR' ? '|' : text(child);
  }).join('');
  return blocks.map((block) => text(block).replace(/\s+/g, ' ').replace(/ ?\| ?/g, '|').trim());
};

// Runs in the page: the alt text and title of each image, and the title of
// each link, in the element selector names, or in html, as a reader gets
// them, in document order (Work 65A).
const textsIn = ({selector, html}) => {
  let root = null;
  if (typeof html === 'string') {
    const template = document.createElement('template');
    template.innerHTML = html;
    root = template.content;
  } else {
    root = document.querySelector(selector);
  }
  if (!root) { return null; }
  return Array.from(root.querySelectorAll('img, a[title]')).map((node) => node.tagName === 'IMG'
    ? 'img ' + JSON.stringify(node.getAttribute('alt')) + (node.hasAttribute('title') ? ' ' + JSON.stringify(node.getAttribute('title')) : '')
    : 'a ' + JSON.stringify(node.getAttribute('title')));
};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  result.version = browser.version();
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    // Leaving an editor with changes that were never saved asks first. The
    // link control asks for its URL: answer is what it is given next.
    let answer = null;
    page.on('dialog', (dialog) => {
      if (dialog.type() === 'beforeunload') { return dialog.accept(); }
      if (dialog.type() === 'prompt' && answer !== null) {
        const value = answer;
        answer = null;
        return dialog.accept(value);
      }
      return dialog.dismiss();
    });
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
          // The lists of the Visual pane, and those the server renders.
          outcome.lists = {
            pane: await page.evaluate(listsIn, {selector: '#visual-editor'}),
            server: await page.evaluate(listsIn, {html: run.html}),
            expected: run.lists === null ? null : await page.evaluate(listsIn, {html: run.lists}),
          };
          // Where its links, images, and media point, and where the server's do.
          outcome.targets = {
            pane: await page.evaluate(targetsIn, {selector: '#visual-editor'}),
            server: await page.evaluate(targetsIn, {html: run.html}),
          };
          // Its line breaks, and the server's.
          outcome.breaks = {
            pane: await page.evaluate(breaksIn, {selector: '#visual-editor'}),
            server: await page.evaluate(breaksIn, {html: run.html}),
          };
          // Its alt text and titles, and the server's.
          outcome.texts = {
            pane: await page.evaluate(textsIn, {selector: '#visual-editor'}),
            server: await page.evaluate(textsIn, {html: run.html}),
          };
          outcome.none = await read();
          await mode('preview');
          outcome.targets.preview = await page.evaluate(targetsIn, {selector: '[data-editor-preview]'});
          outcome.breaks.preview = await page.evaluate(breaksIn, {selector: '[data-editor-preview]'});
          outcome.texts.preview = await page.evaluate(textsIn, {selector: '[data-editor-preview]'});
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

    // The whole corpus in the Visual pane and on the public page, before
    // any form saves it.
    for (const [type, slug, editUrl, publicUrl, content] of [
      ['stream', 'corpus-markdown', '/admin/edit.php?type=published&file=corpus-markdown.md', '/stream/corpus-markdown/', '.stream-card-content'],
      ['page', 'corpus-page-markdown', '/admin/page-edit.php?type=published&file=corpus-page-markdown.md', '/pages/corpus-page-markdown/', '.site-page-content'],
    ]) {
      await open(editUrl);
      await mode('visual');
      const pane = await page.evaluate(listsIn, {selector: '#visual-editor'});
      const paneTargets = await page.evaluate(targetsIn, {selector: '#visual-editor'});
      const paneBreaks = await page.evaluate(breaksIn, {selector: '#visual-editor'});
      const paneTexts = await page.evaluate(textsIn, {selector: '#visual-editor'});
      await mode('preview');
      const previewTargets = await page.evaluate(targetsIn, {selector: '[data-editor-preview]'});
      const previewBreaks = await page.evaluate(breaksIn, {selector: '[data-editor-preview]'});
      const previewTexts = await page.evaluate(textsIn, {selector: '[data-editor-preview]'});
      await page.goto(base + publicUrl);
      const shown = await page.evaluate(listsIn, {selector: content});
      result.public_lists[type] = {slug, pane, public: shown};
      result.public_targets[type] = {slug, pane: paneTargets, preview: previewTargets, public: await page.evaluate(targetsIn, {selector: content})};
      result.public_breaks[type] = {slug, pane: paneBreaks, preview: previewBreaks, public: await page.evaluate(breaksIn, {selector: content})};
      result.public_texts[type] = {slug, pane: paneTexts, preview: previewTexts, public: await page.evaluate(textsIn, {selector: content})};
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

    // Links made in the editor, each post saved with Update Post: copied in
    // the Visual pane and pasted there with Chrome's own copy and paste,
    // pasted from another page, pasted as Markdown text, and made with the
    // link control in Visual and in Markdown mode.
    const selectText = async (selector, text) => {
      await page.evaluate(({selector, text}) => {
        const visual = document.querySelector('#visual-editor');
        const scope = Array.from(visual.querySelectorAll(selector)).find((node) => node.textContent.includes(text));
        if (!scope) { throw Error('No ' + selector + ' holds ' + JSON.stringify(text)); }
        const range = document.createRange();
        if (scope.textContent === text) {
          range.selectNodeContents(scope);
        } else {
          const walker = document.createTreeWalker(scope, NodeFilter.SHOW_TEXT);
          let node = walker.nextNode();
          while (node && node.nodeValue.indexOf(text) === -1) { node = walker.nextNode(); }
          if (!node) { throw Error(JSON.stringify(text) + ' is split across elements.'); }
          range.setStart(node, node.nodeValue.indexOf(text));
          range.setEnd(node, node.nodeValue.indexOf(text) + text.length);
        }
        visual.focus();
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
      }, {selector, text});
    };
    const paste = (data) => page.evaluate((data) => {
      const transfer = new DataTransfer();
      Object.keys(data).forEach((type) => transfer.setData(type, data[type]));
      document.querySelector('#visual-editor').dispatchEvent(new ClipboardEvent('paste', {clipboardData: transfer, bubbles: true, cancelable: true}));
    }, data);
    for (const [slug, action] of links) {
      const steps = [];
      try {
        await open('/admin/edit.php?type=published&file=' + slug + '.md');
        if (action === 'paste') {
          await mode('visual');
          await selectText('p', 'Source with a docs link and mail.');
          await page.keyboard.press('Control+C');
          await caretAfter('p', 'Copied here.');
          await page.keyboard.press('Control+V');
          steps.push('copied and pasted');
          await caretAfter('p', 'Outside here.');
          await paste({'text/html': '<meta charset="utf-8"><a href="https://example.com/outside">an outside link</a>', 'text/plain': 'an outside link'});
          steps.push('pasted from another page');
          await caretAfter('p', 'Text here.');
          await paste({'text/plain': ' [a pasted text link](https://example.com/text-paste)'});
          steps.push('pasted as Markdown text');
        } else if (action === 'control') {
          await mode('visual');
          for (const [word, url] of [['Web', 'https://example.com/control'], ['mail', 'mailto:owner@example.com'], ['page', 'about/']]) {
            await selectText('p', word);
            answer = url;
            await page.locator('[data-command="createLink"]').first().click();
            steps.push(word + ' → ' + url);
          }
        } else if (action === 'markdown-control') {
          await mode('markdown');
          await page.evaluate(() => {
            const field = document.querySelector('#body_markdown');
            const at = field.value.indexOf('me.');
            field.focus();
            field.setSelectionRange(at, at + 2);
          });
          answer = 'mailto:owner@example.com';
          await page.locator('[data-markdown-command="link"]').first().click();
          steps.push('me → mailto:owner@example.com');
        }
        await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
        result.links[slug] = {steps};
        console.log('SAVED ' + slug);
      } catch (error) {
        result.links[slug] = {steps, error: String(error.message || error)};
        console.error(slug + ': ' + (error.message || error));
      }
    }
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
