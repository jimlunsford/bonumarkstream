// Writes in the editor, the composer and Quick edit of a disposable install
// in Chrome, with key presses, clicks and the clipboard, and checks what each
// keeps. Started by scripts/editor-writing-runtime-test.php.
//
//   node editor-writing-browser-test.cjs <base URL> <JSON arguments> <report directory>
//
// Arguments: password; part, the steps to run, or '' for all (see the runtime
// test); ids, the posts and Pages by name; photos, two files
// that together pass what the server takes; addresses, texts and the address
// the composer asks for a link card of. Writes results.json: checks, each
// [passed, label, what was seen], and errors.
const {chromium} = require('playwright-core');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const [base, rawArguments, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const {password, part, ids, photos, addresses} = JSON.parse(rawArguments);
const result = {checks: [], errors: []};
const same = (seen, expected, label) => result.checks.push([JSON.stringify(seen) === JSON.stringify(expected), label, JSON.stringify(seen)]);

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  const signIn = async (page) => {
    await page.goto(base + '/admin/login.php');
    await page.fill('[name=username]', 'owner');
    await page.fill('[name=password]', password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').first().click()]);
  };
  const newContext = async () => {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], {origin: base});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.on('dialog', (dialog) => dialog.accept());
    page.on('pageerror', (error) => result.errors.push(page.url() + ': ' + error.message));
    await signIn(page);
    return {context, page};
  };
  const {context, page} = await newContext();
  // Which part of the test the steps are of, from each of these lines on.
  let of = 'writing';
  const step = async (label, callback) => {
    if (part && part !== of) { return; }
    process.stdout.write(new Date().toISOString() + ' ' + label + '\n');
    try {
      await callback();
    } catch (error) {
      // Where in this file it stopped, too.
      const at = String(error.stack || '').match(/editor-writing-browser-test\.cjs:(\d+)/);
      result.errors.push(label + (at ? ', line ' + at[1] : '') + ': ' + String(error.message || error).split('\n')[0]);
    }
  };
  const open = async (url, on = page) => {
    await on.goto(base + url);
    await on.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
  };
  const mode = (name, on = page) => on.click('#editor-tab-' + name);
  const fill = async (markdown) => {
    await mode('markdown');
    await page.fill('#body_markdown', markdown);
    await mode('visual');
  };
  const read = async (on = page) => {
    await mode('markdown', on);
    return on.inputValue('#body_markdown');
  };
  const save = (selector = '.publish-main-button', on = page) => Promise.all([on.waitForNavigation(), on.locator(selector).first().click()]);
  const key = (name, times = 1) => Array.from({length: times}).reduce((done) => done.then(() => page.keyboard.press(name)), Promise.resolve());
  const notices = async (on = page) => (await on.locator('.flash').allTextContents()).join(' ').replace(/\s+/g, ' ').trim();
  const field = (selector, on = page) => on.inputValue(selector);
  // The caret at offset in the first text under selector, -1 for its end; with
  // toSelector, a selection up to toOffset there.
  const select = (selector, offset, toSelector, toOffset) => page.evaluate(([from, at, to, end]) => {
    const visual = document.querySelector('#visual-editor');
    const point = (selector, offset) => {
      const node = document.createTreeWalker(visual.querySelector(selector), NodeFilter.SHOW_TEXT).nextNode();
      return [node, offset < 0 ? node.length : offset];
    };
    visual.focus();
    const range = document.createRange();
    range.setStart(...point(from, at));
    range.setEnd(...point(to || from, to ? end : at));
    getSelection().removeAllRanges();
    getSelection().addRange(range);
  }, [selector, offset, toSelector, toOffset]);
  const paste = async (text, html) => {
    await page.evaluate(async ([text, html]) => {
      const parts = {'text/plain': new Blob([text], {type: 'text/plain'})};
      if (html) { parts['text/html'] = new Blob([html], {type: 'text/html'}); }
      await navigator.clipboard.write([new ClipboardItem(parts)]);
    }, [text, html || '']);
    await page.keyboard.press('Control+V');
  };

  // Work 87: italics that come to stand against a letter stay italic, also
  // where bold text in code, which Markdown can't hold, is in the paragraph.
  await step('Italics written with underscores, against a letter', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    for (const [markdown, code, expected] of [
      ['Then _wait_ for it', false, 'Then *wait*for it'],
      ['Run `make` then _wait_ for it', true, 'Run `make` then *wait*for it'],
      ['**Then _wait_ for** it', false, '**Then** ***wait*****for** it'],
    ]) {
      await fill(markdown);
      await page.evaluate((code) => {
        const visual = document.querySelector('#visual-editor');
        if (code) { visual.querySelector('code').innerHTML = '<strong>mak</strong>e'; }
        const after = visual.querySelector('em').nextSibling;
        const range = document.createRange();
        range.setStart(after, 1);
        range.collapse(true);
        visual.focus();
        getSelection().removeAllRanges();
        getSelection().addRange(range);
      }, code);
      await page.keyboard.press('Backspace');
      same(await read(), expected, 'Without the space after it, ' + markdown + ' keeps its italics');
    }
  });

  // Work 88B: a phrase made bold and a part of it italic, or the other way
  // round, is stored so that the page shows both. Each entry is the text, then
  // each selection with the mark put on it, and what is stored.
  await step('Bold with italics inside', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const mark = async (from, to, name) => {
      await page.evaluate(([from, to]) => {
        const visual = document.querySelector('#visual-editor');
        const point = (at) => {
          const walker = document.createTreeWalker(visual, NodeFilter.SHOW_TEXT);
          while (walker.nextNode() && at > walker.currentNode.length) { at -= walker.currentNode.length; }
          return [walker.currentNode, at];
        };
        visual.focus();
        const range = document.createRange();
        range.setStart(...point(from));
        range.setEnd(...point(to));
        getSelection().removeAllRanges();
        getSelection().addRange(range);
      }, [from, to]);
      await key('Control+' + name);
    };
    for (const [markdown, marks, expected] of [
      ['very good news', [[0, 14, 'b'], [5, 9, 'i']], '**very _good_ news**'],
      ['very good news', [[0, 14, 'b'], [0, 4, 'i']], '**_very_ good news**'],
      ['very good news', [[0, 14, 'b'], [10, 14, 'i']], '**very good _news_**'],
      ['very good news', [[0, 14, 'b'], [0, 14, 'i']], '***very good news***'],
      ['very good news', [[0, 14, 'i'], [5, 9, 'b']], '*very **good** news*'],
      ['very good news', [[0, 9, 'b'], [5, 14, 'i']], '**very _good_** *news*'],
      ['unbelievable news', [[0, 12, 'b'], [2, 8, 'i']], '**un*****believ*****able** news'],
      ['so [a link](/x) here', [[0, 14, 'b'], [3, 9, 'i']], '**so [*a link*](/x) here**'],
      ['run `make` now', [[0, 12, 'b'], [9, 12, 'i']], '**run `make` _now_**'],
      ['very *good* news', [[0, 14, 'b']], '**very _good_ news**'],
      ['max_input_vars and more', [[0, 23, 'b'], [15, 18, 'i']], '**max_input_vars _and_ more**'],
      ['- very good news', [[0, 14, 'b'], [5, 9, 'i']], '- **very _good_ news**'],
    ]) {
      await fill(markdown);
      for (const [from, to, name] of marks) { await mark(from, to, name); }
      const seen = await page.evaluate(() => document.querySelector('#visual-editor').textContent.trim());
      same(await read(), expected, markdown + ' with ' + marks.map((one) => one[2]).join(' and ') + ' is stored so that the page shows both');
      await mode('visual');
      same(await page.evaluate(() => document.querySelector('#visual-editor').textContent.trim()), seen, 'Read again, it shows the same letters');
    }
    // What was typed in Markdown and reads otherwise stays as it was typed.
    await fill('**very *good* news**\n\nMore'); await select('p[data-md-block="1"]', -1); await page.keyboard.type('.');
    same(await read(), '**very *good* news**\n\nMore.', 'A paragraph nobody edited keeps its marks');
  });

  // Work 89: a line made bold or italic that ends in a web address is stored
  // so that the page shows it, and a space before the last mark goes behind it.
  await step('Bold that ends in a web address', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const all = async (name) => { await page.click('#visual-editor'); await key('Control+a'); await key('Control+' + name); };
    const linked = () => page.evaluate(() => Array.from(document.querySelectorAll('#visual-editor a')).map((link) => [link.getAttribute('href'), link.closest('strong') !== null, link.closest('em') !== null]));
    const at = 'https://example.com/a';
    for (const [markdown, names, expected, links] of [
      ['see ' + at, ['b'], '**see ' + at + '**', [[at, true, false]]],
      ['see ' + at, ['i'], '*see ' + at + '*', [[at, false, true]]],
      ['see ' + at, ['b', 'i'], '***see ' + at + '***', [[at, true, true]]],
      ['\u6771\u4eac' + at + ' and ' + at + '_', ['b'], '**\u6771\u4eac' + at + ' and ' + at + '_**', [[at, true, false], [at + '_', true, false]]],
      ['old https://web.archive.org/web/*/example.com', ['i'], '*old https://web.archive.org/web/*/example.com*', [['https://web.archive.org/web/*/example.com', false, true]]],
      ['all https://example.com/*', ['b'], '**all https://example.com/***', [['https://example.com/*', true, false]]],
    ]) {
      await fill(markdown);
      for (const name of names) { await all(name); }
      same(await read(), expected, markdown + ' made ' + names.join(' and ') + ' is stored with its marks around it');
      await mode('visual');
      same(await linked(), links, 'Read again, each link has its address and its marks');
      same(await page.evaluate(() => document.querySelector('#visual-editor').textContent.trim()), markdown, 'And no mark shows');
    }
    await fill('**see ' + at + ' ** and more'); await select('p', -1); await key('Control+End'); await page.keyboard.type('.');
    await mode('markdown'); await mode('visual');
    same(await linked(), [[at, true, false]], 'Bold text with a space before its last marks stays bold after an edit');
  });

  // Work 90C: a link that shows its own address, made bold or italic as a
  // whole, is stored as the address in its marks, so that those the address
  // has itself are no marks. Next to other bold text it stays a link.
  await step('A whole web address made bold or italic', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const star = 'https://web.archive.org/web/*/example.com';
    const init = 'https://example.com/__init__';
    const made = async (names) => {
      await page.evaluate(() => {
        const link = document.querySelector('#visual-editor a');
        document.querySelector('#visual-editor').focus();
        getSelection().selectAllChildren(link);
      });
      for (const name of names) { await key('Control+' + name); }
    };
    const seen = () => page.evaluate(() => [document.querySelector('#visual-editor').textContent.replace(/\s+/g, ' ').trim(),
      ...Array.from(document.querySelectorAll('#visual-editor a')).map((link) => [link.getAttribute('href'), link.closest('strong, b') !== null || link.querySelector('strong, b') !== null, link.closest('em, i') !== null || link.querySelector('em, i') !== null])]);
    for (const [markdown, names, expected] of [
      ['See ' + star + ' now', 'b', 'See **' + star + '** now'],
      ['See ' + init, 'i', 'See *' + init + '*'],
      [init + ', then', 'bi', '***' + init + '***, then'],
      ['- https://example.com/a', 'b', '- **https://example.com/a**'],
      ['https://example.com/*', 'b', '**https://example.com/***'],
      ['_so_ [https://example.com/a](https://example.com/a) it is', 'b', '_so_ **https://example.com/a** it is'],
      // Another address, a title, or a letter right before it: as a link.
      ['[https://example.com/a](https://example.com/b)', 'b', '[**https://example.com/a**](https://example.com/b)'],
      ['[https://example.com/a](https://example.com/a "A title")', 'b', '[**https://example.com/a**](https://example.com/a "A title")'],
      ['x[https://example.com/a](https://example.com/a)', 'i', 'x[*https://example.com/a*](https://example.com/a)'],
    ]) {
      await fill(markdown);
      await made(names);
      const shown = await seen();
      same(await read(), expected, markdown + ' with its address made ' + Array.from(names).join(' and '));
      await mode('visual');
      same(await seen(), shown, 'Read again, it shows as it was made');
      if (names === 'b') {
        await made(names);
        same((await read()).includes('**'), false, 'And bold goes off it again');
      }
    }
    // An edit right after the marks, where the page would read them as the
    // address's own: the address is written as a link then.
    for (const [markdown, key, expected] of [
      ['Go *see https://example.com/a*, ok', 'z', 'Go *see [https://example.com/a](https://example.com/a)*,z ok'],
      ['Go **see https://example.com/a**, ok', 'z', 'Go **see https://example.com/a**,z ok'],
      ['Go **see https://example.com/a** ok', 'z', 'Go **see https://example.com/a** zok'],
      // Marks nobody touched keep the space before the last of them.
      ['Go *see https://example.com/a * **more** x', 'z', 'Go *see https://example.com/a * **more** xz'],
    ]) {
      await fill(markdown);
      await page.evaluate(() => {
        const last = document.querySelector('#visual-editor p').lastChild;
        document.querySelector('#visual-editor').focus();
        getSelection().collapse(last, /^, /.test(last.data) || last.data === ' ok' ? 1 : last.length);
      });
      await page.keyboard.type(key);
      const shown = await seen();
      same(await read(), expected, 'With ' + key + ' typed after it, ' + markdown);
      await mode('visual');
      same(await seen(), shown, 'Read again, it shows as it was typed');
    }
    // A part of a link's text made italic stays a part of that link.
    for (const [markdown, end, expected] of [
      ['See https://example.com/a now', 20, 'See [*https://example.com/*a](https://example.com/a) now'],
      ['See [read https://example.com/a,here](https://example.com/z) now', 26, 'See [*read https://example.com/a*,here](https://example.com/z) now'],
    ]) {
      await fill(markdown); await select('a', 0, 'a', end); await key('Control+i');
      same(await read(), expected, 'The first ' + end + ' letters of the link in ' + markdown + ' made italic');
    }
    // So is an address typed just now, which the pane shows as text.
    await fill(''); await page.click('#visual-editor');
    await page.keyboard.type('Hi '); await key('Control+i'); await page.keyboard.type('see https://example.com/a?b=1&c=2'); await key('Control+i'); await page.keyboard.type(',then');
    same(await read(), 'Hi *see [https://example.com/a?b=1&c=2](https://example.com/a?b=1&c=2)*,then', 'An address typed in italics, with a word typed right after them');
    await fill(''); await page.click('#visual-editor');
    await page.keyboard.type('Hi '); await key('Control+b'); await page.keyboard.type('see https://example.com/a'); await key('Control+b'); await page.keyboard.type(', then');
    same(await read(), 'Hi **see https://example.com/a**, then', 'With a space there it stays an address');
  });

  // Work 90C: bold or italics that hold only line breaks and spaces are not
  // stored, and marks stand inside the line breaks at their ends.
  await step('Bold and italics around a line break', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    for (const [start, keys, expected] of [
      ['One', ['^b', 'Shift+Enter'], 'One'],
      ['One', ['^b', 'Shift+Enter', 'two'], 'One  \n**two**'],
      ['One', ['^i', 'Shift+Enter', 'two', '^i', ' three'], 'One  \n*two* three'],
      ['One', ['^b', 'Shift+Enter', '^b', 'two'], 'One  \ntwo'],
      ['One', [' ', '^b', 'two', 'Shift+Enter', '^b', 'three'], 'One **two**  \nthree'],
      ['One', [' ', '^b', 'two', 'Shift+Enter', 'three', '^b', ' four'], 'One **two  \nthree** four'],
      ['One', ['^b', '^i', 'Shift+Enter', 'two'], 'One  \n***two***'],
      ['- One', ['^b', 'Shift+Enter', 'two'], '- One\n- **two**'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await key('Control+End');
      for (const one of keys) {
        if (/^\^/.test(one)) { await key('Control+' + one[1]); } else if (one === 'Shift+Enter') { await key(one); } else { await page.keyboard.type(one); }
      }
      same(await read(), expected, keys.join(' ') + ' after ' + start);
    }
    // Two after each other show an empty line, and a new paragraph has one
    // when the text is opened again (Work 93).
    for (const [selector, at, expected] of [['strong', 0, 'One\n\n**two** three'], ['strong', -1, 'One **two**\n\nthree'], ['em', 0, 'One\n\n*two* three']]) {
      await fill(selector === 'em' ? 'One *two* three' : 'One **two** three'); await select(selector, at); await key('Shift+Enter', 2);
      same((await read()).replace(/\n +/g, '\n'), expected, 'Two line breaks ' + (at ? 'after' : 'before') + ' a word in ' + selector);
      await mode('visual');
      same(await page.evaluate(() => [document.querySelectorAll('#visual-editor p').length, document.querySelector('#visual-editor').textContent.includes('*')]), [2, false], 'Read again, there are two paragraphs, and no mark shows');
    }
    for (const [start, keys, expected] of [
      ['One', ['Shift+Enter', 'Shift+Enter', 'two'], 'One\n\ntwo'],
      ['One', ['Shift+Enter', 'Shift+Enter', 'Shift+Enter', 'two', 'Shift+Enter', 'three'], 'One\n\ntwo  \nthree'],
      ['One', ['^b', 'Shift+Enter', 'Shift+Enter', 'two'], 'One\n\n**two**'],
      ['One **bold**', ['Shift+Enter', 'Shift+Enter', 'two'], 'One **bold**\n\n**two**'],
      ['One', ['Shift+Enter', 'Shift+Enter'], 'One'],
      ['> One', ['Shift+Enter', 'Shift+Enter', 'two'], '> One\n>\n> two'],
      ['- One', ['Shift+Enter', 'Shift+Enter', 'two'], '- One\n\ntwo'],
      ['Before.\n\nOne', ['Shift+Enter', 'Shift+Enter', 'two', '^z', '^z', '^z', '^z', '^z', '^z'], 'Before.\n\nOne'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await key('Control+End');
      for (const one of keys) {
        if (/^\^/.test(one)) { await key('Control+' + one[1]); } else if (one === 'Shift+Enter') { await key(one); } else { await page.keyboard.type(one); }
      }
      same(await read(), expected, keys.join(' ') + ' after ' + start);
    }
    // One in the middle of a text that is opened again and typed in.
    await fill('Before.\n\nOne\n\nAfter.'); await select('p[data-md-block="1"]', -1); await key('Shift+Enter', 2); await page.keyboard.type('two');
    same(await read(), 'Before.\n\nOne\n\ntwo\n\nAfter.', 'Two line breaks in the middle of a text leave the paragraphs beside them');
    await mode('visual'); await select('p[data-md-block="2"]', -1); await page.keyboard.type(' more');
    same(await read(), 'Before.\n\nOne\n\ntwo more\n\nAfter.', 'and the space is there when it is opened again');
    // In the middle of a text.
    await fill('One two'); await select('p', 3); await key('Control+b'); await key('Shift+Enter'); await page.keyboard.type('new');
    same((await read()).replace(/ +\n/, '\n'), 'One\n**new** two', 'A line break and a word in bold typed in the middle of a text');
  });

  // Work 89: Ctrl+B and Ctrl+I both on while typing. Chrome writes one of the
  // two as a style there, which the page does not let it use. Each letter is
  // read by the weight and the slant the pane shows it in, and is stored so.
  await step('Typing in bold and italics', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const shown = () => page.evaluate(() => {
      const walker = document.createTreeWalker(document.querySelector('#visual-editor'), NodeFilter.SHOW_TEXT);
      let seen = '';
      while (walker.nextNode()) {
        const style = getComputedStyle(walker.currentNode.parentElement);
        const marks = (Number(style.fontWeight) >= 600 ? 'b' : '') + (style.fontStyle === 'normal' ? '' : 'i');
        for (const letter of walker.currentNode.data.replace(/\s+/g, '')) { seen += letter + marks + ' '; }
      }
      return seen;
    });
    for (const [start, keys, expected] of [
      ['say', [' ', '^b', '^i', 'one'], 'say ***one***'],
      ['say', [' ', '^i', '^b', 'one', '^i', '^b', ' done'], 'say ***one*** done'],
      ['say', [' ', '^b', '^i', 'one', '^b', ' it'], 'say ***one*** *it*'],
      ['say', [' ', '^b', '^i', 'one', '^i', ' it'], null],
      ['say', [' ', '^i', 'one ', '^b', 'two', '^b', '^i', ' done'], 'say *one **two*** done'],
      ['say', [' ', '^b', 'one ', '^i', 'two', '^i', '^b', ' done'], 'say **one _two_** done'],
      ['say', [' ', '^b', '^i', 'one', 'Enter', 'two', '^b', ' it'], 'say ***one***\n\n***two*** *it*'],
      ['> quoted', ['^b', '^i', 'one'], '> quoted***one***'],
      ['> quoted', [' ', '^b', '^i', 'one', 'Enter', 'two'], '> quoted ***one***\n>\n> ***two***'],
      ['- item', ['Enter', '^b', '^i', 'one', '^b', ' it'], '- item\n- ***one*** *it*'],
      ['say', [' ', '^b', '^i', '\u6771\u4eac', '^i', '^b', '\u3067\u3059'], 'say ***\u6771\u4eac***\u3067\u3059'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await key('Control+End');
      for (const one of keys) {
        if (/^\^/.test(one)) { await key('Control+' + one[1]); } else if (one === 'Enter') { await key(one); } else { await page.keyboard.type(one); }
      }
      const seen = await shown();
      const stored = await read();
      if (expected !== null) { same(stored, expected, keys.join(' ') + ' after ' + start + ' is stored with the marks that were on'); }
      await mode('visual');
      same(await shown(), seen, 'Read again, ' + keys.join(' ') + ' shows each letter as it was typed');
    }
    await fill('say'); await page.click('#visual-editor'); await key('Control+End');
    await key('Control+b'); await key('Control+i'); await page.keyboard.type(' one');
    for (let i = 0; i < 12 && await page.evaluate(() => document.querySelector('#visual-editor').textContent.trim() !== 'say'); i += 1) { await key('Control+z'); }
    same(await read(), 'say', 'Undo takes back what was typed in bold and italics');
    // Right before code, what is typed stays out of it.
    await fill('some `code words` b'); await select('p', -1); await key('Control+b'); await key('Control+i'); await page.keyboard.type('aabb');
    same(await read(), 'some ***aabb***`code words` b', 'Typed in bold and italics right before code, it stays out of the code');
    // A selection with italics in it, made bold and then not, is as it was: Chrome leaves a style that says bold on the italics.
    await fill('some *it* words'); await page.click('#visual-editor'); await key('Control+a'); await key('Control+b'); await key('Control+a'); await key('Control+b');
    same([(await shown()).replace(/ /g, ''), await read()], ['someiitiwords', 'some *it* words'], 'Bold switched off for a selection with italics in it goes');
    // What a paste brings in is read as before.
    await fill('say'); await page.click('#visual-editor'); await key('Control+End');
    await paste('two', '<i style="font-weight: bold;">two</i>');
    same(await read(), 'say*two*', 'A pasted style is not read');
  });

  // Work 93: the editor writes the marks itself, as elements. Selections are by
  // the letters of the pane's texts.
  await step('Bold and italics do what they say', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const pick = (from, to, on = page) => on.evaluate(([from, to]) => {
      const visual = document.querySelector('#visual-editor'); visual.focus();
      const at = (offset, end) => {
        const walker = document.createTreeWalker(visual, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
          const node = walker.currentNode;
          if (!node.data.trim() && node.parentElement.matches('#visual-editor, blockquote, ul, ol')) { continue; }
          if (offset < node.length || (end && offset === node.length)) { return [node, offset]; }
          offset -= node.length;
        }
        return [visual, visual.childNodes.length];
      };
      const range = document.createRange(); range.setStart(...at(from, from === to)); range.setEnd(...at(to, true));
      const selection = window.getSelection(); selection.removeAllRanges(); selection.addRange(range);
    }, [from, to]);
    const selected = () => page.evaluate(() => window.getSelection().toString());
    const pressed = () => page.evaluate(async () => { await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))); return ['bold', 'italic'].map((command) => document.querySelector('[data-command="' + command + '"]').getAttribute('aria-pressed') === 'true'); });
    // What is selected, each press, and what is stored after it.
    for (const [start, from, to, presses] of [
      ['one two three', 4, 7, [['b', 'one **two** three'], ['i', 'one ***two*** three'], ['b', 'one *two* three'], ['i', 'one two three']]],
      ['one **two** three', 0, 13, [['b', '**one two three**'], ['b', 'one two three']]],
      ['**bold _in_ it** end', 5, 7, [['b', '**bold** _in_ **it** end'], ['b', '**bold** **_in_** **it** end']]],
      ['*it **in** al* and', 3, 5, [['i', '*it* **in** *al* and'], ['b', '*it* in *al* and']]],
      ['words words words', 0, 17, [['b', '**words words words**']]],
      ['> quoted words\n>\n> more', 7, 12, [['i', '> quoted *words*\n>\n> more'], ['b', '> quoted ***words***\n>\n> more']]],
      ['- one two\n- three\n  - four five', 4, 16, [['b', '- one **two**\n- **three**\n  - **four** five'], ['b', '- one two\n- three\n  - four five']]],
      ['| a | b |\n| --- | --- |\n| c d | e |', 2, 5, [['i', '| a | b |\n| --- | --- |\n| *c d* | e |']]],
      ['see [the docs](/x) now', 0, 7, [['b', '**see** [**the** docs](/x) now'], ['b', 'see [the docs](/x) now']]],
      ['see [the docs](/x) now', 4, 12, [['b', 'see [**the docs**](/x) now']]],
      ['see [the docs](/x) now', 0, 16, [['i', '*see [the docs](/x) now*']]],
      // Code in a line has marks around it as a whole, or none.
      ['a `code` b', 0, 8, [['b', '**a `code` b**'], ['b', 'a `code` b']]],
      ['a `code` b', 2, 6, [['b', 'a **`code`** b'], ['b', 'a `code` b']]],
      ['a `code` b', 3, 5, [['b', 'a `code` b']]],
      // A heading shows in bold as it is.
      ['## Some **head** line', 5, 9, [['b', '## Some head line'], ['b', '## Some head line'], ['i', '## Some *head* line']]],
      ['one\n\n```\ncode\n```\n\nthree', 0, 12, [['b', '**one**\n\n```\ncode\n```\n\n**three**'], ['b', 'one\n\n```\ncode\n```\n\nthree']]],
    ]) {
      await fill(start); await pick(from, to);
      const text = await selected();
      for (const [press, expected] of presses) {
        await key('Control+' + press);
        const [bold, italic] = await pressed();
        const still = await selected();
        same([await read(), still], [expected, text], 'Ctrl+' + press.toUpperCase() + ' on "' + text.replace(/\n+/g, ' / ') + '" in ' + start.replace(/\n+/g, ' / ') + ', which stays selected');
        await mode('visual'); await pick(from, to);
        same(await pressed(), [bold, italic], 'The buttons show the same when it is opened again');
      }
    }
    // Undo and Redo, across it too, with what was selected.
    await fill('one two three'); await page.click('#visual-editor'); await key('Control+End'); await page.keyboard.type(' four');
    await pick(4, 7); await key('Control+b'); await pick(8, 13); await key('Control+i'); await key('Control+End'); await page.keyboard.type(' x');
    const steps = [await page.textContent('#visual-editor')];
    const marks = () => page.evaluate(() => Array.from(document.querySelectorAll('#visual-editor strong, #visual-editor em')).map((node) => node.tagName + ' ' + node.textContent).join(', '));
    for (let i = 0; i < 8 && await marks() === 'STRONG two, EM three'; i += 1) { await key('Control+z'); }
    same([await marks(), await selected()], ['STRONG two', 'three'], 'Undo takes back the italics alone, and selects what they were on');
    await key('Control+z');
    same([await marks(), await selected(), (await page.textContent('#visual-editor')).trim()], ['', 'two', 'one two three four'], 'and then the bold');
    await key('Control+y');
    same([await marks(), await selected()], ['STRONG two', 'two'], 'Redo puts it on again');
    await key('Control+y');
    same([await marks(), await selected(), steps.length], ['STRONG two, EM three', 'three', 1], 'and the italics');
    // In what the browser made itself: a list by its button, which it puts in
    // a paragraph, two paragraphs joined, and the text after a list. The caret
    // and the selection stay where they were.
    for (const [start, keys, expected] of [
      ['Shopping:', ['Enter', 'insertUnorderedList', '^b', 'milk', '^b', ' and eggs'], 'Shopping:\n\n- **milk** and eggs'],
      ['Shopping:', ['Enter', 'insertOrderedList', 'milk ', '^i', 'and', '^i', ' eggs', 'Enter', 'tea'], 'Shopping:\n\n1. milk *and* eggs\n2. tea'],
      ['We went out.\n\nThen home.', ['p[data-md-block="1"]', 'Backspace', 'End', ' ', '^b', 'Late', '^b', ' it was'], 'We went out.Then home. **Late** it was'],
      ['- milk\n- eggs', ['Enter', 'Enter', 'Then ', '^b', 'home', '^b', ' at six'], '- milk\n- eggs\n\nThen **home** at six'],
      ['- milk', ['Enter', 'Enter', 'Dear Anna, thank you', '=Anna', '^b', 'Bob'], '- milk\n\nDear **Bob**, thank you'],
      ['- milk', ['Enter', 'Enter', 'Dear Anna, thank you', '=Anna', '^b', '^i', '^b', 'Bob'], '- milk\n\nDear *Bob*, thank you'],
      ['Shopping for Anna', ['insertUnorderedList', '=for', '^i', 'with'], '- Shopping *with* Anna'],
      // A space alone in a mark is a space.
      ['Say hello', ['^b', ' ', '^b', 'to Anna'], 'Say hello to Anna'],
      ['- Say hello', ['^i', ' ', '^i', 'to Anna'], '- Say hello to Anna'],
      ['## Say hello', ['^i', ' ', '^i', 'to Anna'], '## Say hello to Anna'],
      ['Say hello', ['^b', '^i', ' ', '^b', 'to Anna'], 'Say hello *to Anna*'],
      // An address in a text that is marked as a whole stays one.
      ['*soup*https://example.com/a now', ['=https://example.com/a now', '^i'], '*soup[https://example.com/a](https://example.com/a) now*'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await key('Control+End');
      for (const one of keys) {
        if (/^\^/.test(one)) {
          await key('Control+' + one[1]);
        } else if (/^p\[/.test(one)) {
          await select(one, 0);
        } else if (/^=./.test(one)) {
          const at = await page.evaluate((text) => { const walker = document.createTreeWalker(document.querySelector('#visual-editor'), NodeFilter.SHOW_TEXT); let seen = ''; while (walker.nextNode()) { const node = walker.currentNode; if (node.data.trim() || !node.parentElement.matches('#visual-editor, blockquote, ul, ol')) { seen += node.data; } } return seen.replace(/\u00a0/g, ' ').indexOf(text); }, one.slice(1));
          await pick(at, at + one.length - 1);
        } else if (/^insert/.test(one)) {
          await page.click('[data-command="' + one + '"]');
        } else if (/^(Enter|Backspace|End)$/.test(one)) {
          await key(one);
        } else {
          await page.keyboard.type(one);
        }
      }
      const empty = await page.evaluate(() => Array.from(document.querySelectorAll('#visual-editor p')).filter((paragraph) => !paragraph.firstChild).length);
      same([await read(), empty], [expected, 0], keys.join(' | ') + ' in ' + start.replace(/\n+/g, ' / '));
      await mode('visual');
    }
    // Typed with a switch: in a quote, before code, in text that has both.
    for (const [start, at, keys, expected] of [
      ['> quoted', 6, ['^b', '^i', 'one', '^i', '^b', ' two'], '> quoted***one*** two'],
      ['some `code` b', 5, ['^b', '^i', 'one', '^b', ' two'], 'some ***one*** *two*`code` b'],
      ['***bold words***', 6, ['^b', 'x'], '***bold w**x**ords***'],
      ['***bold words***', 6, ['^b', '^i', 'xy'], '***bold w***xy***ords***'],
      ['***bold words***', 6, ['^i', 'x', '^i', 'y'], null],
      ['[***the docs***](/x) z', 3, ['^b', 'q'], '[***the**q **docs***](/x) z'],
      ['**one** two', 3, ['^i', 'x', '^b', 'y', '^i', 'z'], null],
      ['## Head', 4, ['^b', 'x', '^i', 'y'], '## Headx*y*'],
    ]) {
      await fill(start); await pick(at, at);
      const typed = [];
      for (const one of keys) {
        if (/^\^/.test(one)) { await key('Control+' + one[1]); typed.push(await pressed()); } else { await page.keyboard.type(one); }
      }
      const show = () => page.evaluate(() => { const walker = document.createTreeWalker(document.querySelector('#visual-editor'), NodeFilter.SHOW_TEXT); let seen = ''; while (walker.nextNode()) { const style = getComputedStyle(walker.currentNode.parentElement); for (const letter of walker.currentNode.data.replace(/\s+/g, '')) { seen += letter + (Number(style.fontWeight) >= 600 ? 'b' : '') + (style.fontStyle === 'normal' ? '' : 'i') + ' '; } } return seen; });
      const seen = await show();
      const stored = await read();
      if (expected !== null) { same(stored, expected, keys.join(' ') + ' at letter ' + at + ' of ' + start); }
      await mode('visual');
      same(await show(), seen, 'Read again, ' + keys.join(' ') + ' in ' + start + ' shows each letter as it was typed');
    }
    // With an input method, as for Japanese.
    const input = await context.newCDPSession(page);
    const compose = async (text) => {
      for (let length = 1; length <= text.length; length += 1) { await input.send('Input.imeSetComposition', {text: text.slice(0, length), selectionStart: length, selectionEnd: length}); }
      await input.send('Input.insertText', {text});
    };
    for (const [start, at, keys, expected] of [
      ['one', 3, ['^b'], 'one**\u3068\u3046x**'],
      ['one', 3, ['^b', '^i'], 'one***\u3068\u3046x***'],
      ['***one***', 2, ['^b', '^i'], '***on***\u3068\u3046x***e***'],
      ['***one***', 2, ['^b'], '***on**\u3068\u3046x**e***'],
      ['> quoted ***a***', 8, ['^b'], '> quoted ***a**\u3068\u3046x*'],
    ]) {
      await fill(start); await pick(at, at);
      for (const one of keys) { await key('Control+' + one[1]); }
      await compose('\u3068\u3046'); await page.keyboard.type('x');
      same(await read(), expected, keys.join(' ') + ' and an input method at letter ' + at + ' of ' + start);
    }
    await input.detach();
    // The buttons do what the keys do, and show what is on.
    await fill('one **two** three'); await pick(4, 7);
    const states = [await pressed()];
    await page.click('[data-command="italic"]'); states.push(await pressed());
    await pick(1, 1); states.push(await pressed()); await pick(5, 5); states.push(await pressed());
    await key('Control+End'); await page.click('[data-command="bold"]'); states.push(await pressed()); await page.keyboard.type('x'); states.push(await pressed());
    same([states, await read()], [[[true, false], [true, true], [false, false], [true, true], [true, false], [true, false]], 'one ***two*** three**x**'], 'The buttons show what is on where the caret or the selection is');
    // End leaves the caret at the end of a text, and what was switched there is off again.
    await fill('One'); await page.click('#visual-editor'); await key('Control+End'); await key('Control+b');
    const ended = [await pressed()]; await key('End'); ended.push(await pressed()); await page.keyboard.type(' more');
    same([ended, await read()], [[[true, false], [false, false]], 'One more'], 'A button that a key switched off again shows it');
    // A line above one that begins with a mark, selected by a triple press: the
    // selection ends beside the line break. Then a press further on.
    await fill('Monday **Soup** and bread\n\nnext words here'); await select('strong', 0); await key('Shift+Enter');
    await page.click('#visual-editor p', {clickCount: 3, position: {x: 8, y: 8}}); await key('Control+i'); await pick(26, 31); const next = await selected(); await key('Control+b');
    await key('Control+z', 2); await key('Control+y');
    same([next, await read()], ['words', '*Monday*  \n**Soup** and bread\n\nnext words here'], 'Undo twice and Redo once give the first of two presses');
    await mode('visual');
    // An item of a list in a list whose Bullets are pressed: the browser leaves
    // it right inside another item, and a press there puts the pane in whole.
    // Undo and Redo of a press on and off again over two paragraphs after it
    // stay in order, and lose neither, by the keys and by the browser's menu.
    await fill('- milk\n  - monday\n  - eggs\n- bread\n\nnext words here\n\nlast one'); await pick(6, 6); await page.click('[data-command="insertUnorderedList"]');
    const nested = () => page.evaluate(() => document.querySelector('#visual-editor').innerHTML.replace(/ data-md[a-z-]*="[^"]*"|<\/?span[^>]*>|\n/g, ''));
    const kept = [await nested()]; await pick(4, 10); await key('Control+b'); kept.push(await nested());
    const both = await page.evaluate(() => { const [next, last] = Array.from(document.querySelectorAll('#visual-editor > p')).slice(-2).map((block) => block.firstChild); document.querySelector('#visual-editor').focus(); window.getSelection().setBaseAndExtent(next, 5, last, 4); return window.getSelection().toString().replace(/\s+/g, ' '); });
    await key('Control+i'); kept.push(await nested()); await key('Control+i'); kept.push(await nested());
    // The menu sends the command alone, with no key of the page's.
    const browserMenu = await context.newCDPSession(page); const menu = async (name) => { for (const type of ['rawKeyDown', 'keyUp']) { await browserMenu.send('Input.dispatchKeyEvent', Object.assign({type: type, key: 'F20', code: 'F20', windowsVirtualKeyCode: 131}, type === 'keyUp' ? {} : {commands: [name]})); } };
    for (const [step, how] of [[(name) => key(name === 'undo' ? 'Control+z' : 'Control+y'), 'the keys'], [menu, "the browser's menu"]]) {
      const inOrder = []; for (const [name, at] of [['undo', 2], ['undo', 1], ['undo', 0], ['redo', 1], ['redo', 2], ['redo', 3], ['undo', 2], ['redo', 3]]) { await step(name); inOrder.push(await nested() === kept[at]); }
      same([both, kept[1] !== kept[0], kept[3] === kept[1], inOrder.filter((right) => !right).length], ['words here last', true, true, 0], 'Undo and Redo by ' + how + ' go back and forth through each press');
    }
    // A letter typed in the title before a press: the menu takes the press back
    // first, and then the letter.
    const titleField = page.locator('#stream_title, #page_title').first(); const titled = await titleField.inputValue(); await titleField.click(); await key('End'); await page.keyboard.type('s');
    await pick(4, 10); await key('Control+b'); const took = [await nested() !== kept[3]]; await menu('undo'); took.push(await nested() === kept[3], await titleField.inputValue() === titled + 's'); await menu('undo'); took.push(await nested() === kept[3], await titleField.inputValue() === titled);
    same(took, [true, true, true, true, true], "The browser's menu takes back a press before a letter typed in the title before it");
    // Typed after the press, the letter goes first, and alone.
    await pick(4, 10); await key('Control+b'); const marked = await nested(); await titleField.click(); await key('End'); await page.keyboard.type('s');
    await pick(0, 4); await key('Control+z'); const alone = [await nested() === marked, await titleField.inputValue() === titled]; await key('Control+z'); alone.push(await nested() === kept[3], await titleField.inputValue() === titled);
    same(alone, [true, true, true, true], 'Undo in the pane takes back a letter typed in the title after a press, and then the press');
    // A line of a list made text, and one above a list: a triple press selects
    // to the start of the next line. A press leaves that line alone, and so does
    // what is typed over the selection, which has no other letters than before.
    for (const [start, change, line, presses, expected] of [
      ['- milk\n- monday\n- eggs', ['=monday', 'insertUnorderedList'], 'monday', ['Control+b', 'X'], '- milk\n\n**X**\n\n- eggs'],
      ['- milk\n- monday\n- eggs', ['=monday', 'insertUnorderedList'], 'monday', ['Control+b', 'Control+i'], '- milk\n\n***monday***\n\n- eggs'],
      ['1. milk\n2. monday\n3. eggs', ['=milk', 'insertOrderedList'], 'milk', ['Control+i', 'Backspace', 'tea'], '*tea*\n\n1. monday\n3. eggs'],
      ['Monday soup and bread\n\nmore', ['=soup', 'Home', 'Shift+Enter', 'insertUnorderedList'], 'Monday', ['Control+b', 'Control+i'], '***Monday***\n\n- soup and bread\n\nmore'],
      ['Monday soup and bread\n\nmore', ['=soup', 'Home', 'Shift+Enter', 'insertUnorderedList'], 'Monday', ['Control+b', 'X'], '**X**\n\n- soup and bread\n\nmore'],
    ]) {
      await fill(start);
      for (const one of change) {
        if (one === 'Home') { continue; }
        if (/^insert/.test(one)) { await page.click('[data-command="' + one + '"]'); continue; }
        if (one === 'Shift+Enter') { await key(one); continue; }
        await page.evaluate((text) => { const walker = document.createTreeWalker(document.querySelector('#visual-editor'), NodeFilter.SHOW_TEXT); while (walker.nextNode()) { const at = walker.currentNode.data.indexOf(text); if (at >= 0) { document.querySelector('#visual-editor').focus(); window.getSelection().collapse(walker.currentNode, at); return; } } }, one.slice(1));
      }
      const spot = await page.evaluate((text) => { const walker = document.createTreeWalker(document.querySelector('#visual-editor'), NodeFilter.SHOW_TEXT); while (walker.nextNode()) { const at = walker.currentNode.data.indexOf(text); if (at >= 0) { const range = document.createRange(); range.setStart(walker.currentNode, at); range.setEnd(walker.currentNode, at + text.length); const box = range.getBoundingClientRect(); return [(box.left + box.right) / 2, (box.top + box.bottom) / 2]; } } return null; }, line);
      await page.mouse.click(spot[0], spot[1], {clickCount: 3});
      const before = (await selected()).replace(/\s+/g, ''); let after = before;
      for (const one of presses) {
        if (/^Control|^Backspace$/.test(one)) { await key(one); } else { await page.keyboard.type(one); }
        if (/^Control/.test(one)) { after = (await selected()).replace(/\s+/g, ''); }
      }
      same([after, await read()], [before, expected], presses.join(' | ') + ' on the line "' + line + '", after ' + change.join(' | ') + ' in ' + start.replace(/\n+/g, ' / '));
      await mode('visual');
    }
    // A line across the page, and HTML that stays as it is, before and after the
    // text that gets the mark: they stay selected too, and go with it.
    for (const [start, expected] of [
      ['---\n\nsoup and bread\n\n---', '---\n\n**soup and bread**\n\n---'],
      ['<figure class="x"><figcaption>kept</figcaption></figure>\n\nsoup\n\n- bread\n\n---', '<figure class="x"><figcaption>kept</figcaption></figure>\n\n**soup**\n\n- **bread**\n\n---'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await page.evaluate(() => { const range = document.createRange(); range.selectNodeContents(document.querySelector('#visual-editor')); const selection = window.getSelection(); selection.removeAllRanges(); selection.addRange(range); });
      const holds = () => page.evaluate(() => { const range = window.getSelection().getRangeAt(0); return [range.toString().replace(/\s+/g, ''), range.cloneContents().querySelectorAll('hr, .editor-protected-block').length]; });
      const before = await holds(); await key('Control+b'); const after = await holds(); const stored = await read();
      await mode('visual'); same([after, stored], [before, expected], 'Bold on all of ' + start.replace(/\n+/g, ' / ') + ' keeps all of it selected');
    }
    // A list made in a heading looks as it did.
    await fill('## soup and bread'); await page.click('#visual-editor'); await page.click('[data-command="insertUnorderedList"]'); await pick(0, 4); await key('Control+i');
    same([await page.evaluate(() => getComputedStyle(document.querySelector('#visual-editor li')).fontWeight >= 600), await read()], [await page.evaluate(() => document.querySelector('#visual-editor h2') !== null), '- *soup* and bread'], 'Italics in a list that was made in a heading leave its look alone');
    await mode('visual');
    // Code in a line that is selected in part stays selected so.
    await fill('one `code` two'); await pick(1, 6); await key('Control+b');
    same([await selected(), await read()], ['ne co', 'o**ne** `code` two'], 'Code selected in part stays as it is, and selected');
    await mode('visual');
    // Where the browser doesn't give back what it was given, the pane is put in
    // whole. Undo and Redo go the same way back and forth, whatever is beside it.
    const whole = await context.newPage();
    await whole.route('**/assets/editor.js*', async (route) => {
      const answer = await route.fetch(); const code = await answer.text(); const at = 'const places = !done || ';
      if (code.split(at).length !== 2) { throw new Error('The editor no longer decides there whether the pane is put in whole.'); }
      await route.fulfill({response: answer, body: code.replace(at, 'const places = window.putInWhole || !done || ')});
    });
    await open('/admin/edit.php?id=' + ids.code, whole); await mode('visual', whole);
    for (const plan of ['whole browser browser', 'browser whole browser', 'whole whole browser', 'whole typed browser', 'typed whole typed whole']) {
      await mode('markdown', whole); await whole.fill('#body_markdown', 'Monday soup and bread\n\nnext words here\n\nlast one'); await mode('visual', whole);
      const state = () => whole.evaluate(() => document.querySelector('#visual-editor').innerHTML.replace(/ data-md[a-z-]*="[^"]*"|<\/?p>|\n/g, ''));
      const states = [await state()], places = [[0, 6], [26, 31], [36, 40], [16, 21]];
      for (const [index, how] of plan.split(' ').entries()) {
        if (how === 'typed') {
          await whole.click('#visual-editor'); await whole.keyboard.press('Control+End'); await whole.keyboard.type('x');
        } else {
          await pick(...places[index], whole); await whole.evaluate((put) => { window.putInWhole = put; }, how === 'whole');
          await whole.keyboard.press(index % 2 ? 'Control+i' : 'Control+b'); await whole.evaluate(() => { window.putInWhole = false; });
        }
        states.push(await state());
      }
      const last = states.length - 1, seen = [];
      const path = [...Array(last).keys()].reverse().map((at) => ['z', at]).concat([...Array(last).keys()].map((at) => ['y', at + 1]), [['y', last], ['z', last - 1], ['z', last - 2], ['y', last - 1], ['z', last - 2], ['y', last - 1], ['y', last]]);
      for (const [press, at] of path) { await whole.keyboard.press('Control+' + press); seen.push(await state() === states[at]); }
      same([new Set(states).size, seen.filter((right) => !right).length], [states.length, 0], 'Undo and Redo after ' + plan + ', ' + path.length + ' presses, give each state as it was');
    }
    await whole.close();
    // Presses at random, one after another: each does what it says to what
    // is selected, and to no other letter.
    let seed = 93;
    const random = (count) => { seed = (seed * 1103515245 + 12345) % 2147483648; return Math.floor(seed / 2147483648 * count); };
    const words = ['some', 'words', '\u0434\u043e\u043c', '**bold**', '_italic_', '***both***', '**bold _in_ it**', '*it **in** al*', '[link](/x)', '`code`', 'end.'];
    const letters = () => page.evaluate(() => { const visual = document.querySelector('#visual-editor'); const walker = document.createTreeWalker(visual, NodeFilter.SHOW_TEXT); const seen = []; while (walker.nextNode()) { const style = getComputedStyle(walker.currentNode.parentElement); for (const letter of walker.currentNode.data) { seen.push([letter, Number(style.fontWeight) >= 600, style.fontStyle !== 'normal']); } } return seen; });
    const shownAs = (seen) => seen.filter((letter) => letter[0].trim()).map((letter) => letter[0] + (letter[1] ? 'b' : '') + (letter[2] ? 'i' : '')).join(' ');
    const wrong = [];
    let count = 0;
    for (let text = 0; text < 40 && wrong.length < 3; text += 1) {
      const start = Array.from({length: 2 + random(4)}, () => words[random(words.length)]).join(' ');
      const did = [];
      await fill(start);
      for (let press = 0; press < 4; press += 1) {
        const before = await letters();
        const starts = before.map((letter, index) => [letter, index]).filter(([letter, index]) => letter[0].trim() && (index === 0 || !before[index - 1][0].trim())).map(([, index]) => index);
        const from = starts[random(starts.length)];
        let to = from;
        for (let more = 1 + random(3); more > 0; more -= 1) { while (to < before.length && !before[to][0].trim()) { to += 1; } while (to < before.length && before[to][0].trim()) { to += 1; } }
        const which = random(2);
        const off = before.slice(from, to).filter((letter) => letter[0].trim()).every((letter) => letter[1 + which]);
        await pick(from, to); await key(which ? 'Control+i' : 'Control+b'); did.push((which ? '^i ' : '^b ') + before.slice(from, to).map((letter) => letter[0]).join('')); count += 1;
        const expected = before.map((letter, index) => { const other = letter.slice(); if (index >= from && index < to) { other[1 + which] = !off; } return other; });
        if (shownAs(expected) !== shownAs(await letters())) { wrong.push([start, did]); break; }
      }
      const shown = shownAs(await letters());
      const stored = await read(); await mode('visual');
      if (shownAs(await letters()) !== shown) { wrong.push([start, did, stored]); }
    }
    same([count >= 150, wrong], [true, []], 'Each of ' + count + ' presses on a random selection does what it says, and is stored so');
  });

  // For Work 95's steps, on what the pane shows.
  // The caret at a letter of a text in the pane, or from there to another.
  const putCaret = (text, from, to = from) => page.evaluate(([text, from, to]) => {
    const visual = document.querySelector('#visual-editor'); visual.focus();
    const walker = document.createTreeWalker(visual, NodeFilter.SHOW_TEXT);
    while (walker.nextNode() && !walker.currentNode.data.includes(text)) { /* the next text */ }
    const at = walker.currentNode.data.indexOf(text);
    window.getSelection().setBaseAndExtent(walker.currentNode, at + from, walker.currentNode, at + to);
  }, [text, from, to]);
  const pressedMarks = () => page.evaluate(async () => { await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))); return ['bold', 'italic'].filter((command) => document.querySelector('[data-command="' + command + '"]').getAttribute('aria-pressed') === 'true').join(' and '); });
  // The pane's letters, each with its marks: b, i, and h in a heading.
  const markedLetters = () => page.evaluate(() => {
    const seen = []; const walker = document.createTreeWalker(document.querySelector('#visual-editor'), NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
      const around = walker.currentNode.parentElement; const marks = (around.closest('strong, b') ? 'b' : '') + (around.closest('em, i') ? 'i' : '') + (around.closest('h2') ? 'h' : '');
      for (const letter of walker.currentNode.data.replace(/\s+/g, '')) { seen.push(letter + marks); }
    }
    return seen.join(' ');
  });
  const pressAll = async (list) => {
    for (const one of list) {
      if (Array.isArray(one)) { await putCaret(...one); } else if (/^\^/.test(one)) { await key('Control+' + one.slice(1)); } else if (/^((Shift\+)?Enter|Backspace|Delete|Arrow\w+)$/.test(one)) { await key(one); } else if (/^insert/.test(one)) { await page.click('[data-command="' + one + '"]'); } else { await page.keyboard.type(one); }
    }
  };

  // Work 95: the buttons say what the next letter gets, the others keep what
  // they have, and all are stored so.
  await step('What the next letter gets', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const u = 'https://example.com/a';
    for (const [start, keys, says, expected] of [
      // Enter takes what was switched along, and what is on the new line keeps its own.
      ['***two three***', [['three', 0], '^i', 'Enter'], 'bold', '***two***\n\n**x*****three***'],
      ['***two three***', [['three', 0], '^b', 'Enter'], 'italic', '***two***\n\n*x**three***'],
      ['*two three*', [['three', 0], '^i', 'Enter'], '', '*two*\n\nx*three*'],
      ['*two three*', [['three', 0], '^i', 'Shift+Enter'], '', '*two*  \nx*three*'],
      ['- ***two three***', [['three', 0], '^i', 'Enter', 'Enter'], 'bold', null],
      // Beside a link, the letter is not in it.
      ['So [**a link**](' + u + ') now', [['a link', 6]], '', 'So [**a link**](' + u + ')x now'],
      ['So [**a link**](' + u + ') now', [['a link', 6], '^b'], 'bold', 'So [**a link**](' + u + ')**x** now'],
      ['So [**a link**](' + u + ') now', [['a link', 6], '^b', '^b'], '', 'So [**a link**](' + u + ')x now'],
      ['So [**a link**](' + u + ') now', [['a link', 6], '^i'], 'italic', 'So [**a link**](' + u + ')*x* now'],
      ['[**a link**](' + u + ') now', [['a link', 0]], '', 'x[**a link**](' + u + ') now'],
      ['[**a link**](' + u + ') now', [['a link', 0], '^b'], 'bold', '**x**[**a link**](' + u + ') now'],
      ['One  \n[**a link**](' + u + ') now', [['a link', 0]], '', 'One  \nx[**a link**](' + u + ') now'],
      ['One  \n[**a link**](' + u + ') now', [['a link', 0], '^b'], 'bold', 'One  \n**x**[**a link**](' + u + ') now'],
      ['**So [a *link*](' + u + ') now**', [['link', 4]], 'bold', '**So [a *link*](' + u + ')x now**'],
      ['**So [a *link*](' + u + ') now**', [['link', 4], '^b'], '', '**So [a *link*](' + u + ')**x **now**'],
      ['See **[a link](' + u + ')** now', [['a link', 6]], 'bold', 'See **[a link](' + u + ')x** now'],
      ['So [a **link** here](' + u + ')', [['link', 4]], 'bold', 'So [a **linkx** here](' + u + ')'],
      ['So [**a link**](' + u + ') now', [['a link', 0], '^b', 'Enter'], 'bold', 'So\n\n**x**[**a link**](' + u + ') now'],
      ['So [**a link**](' + u + ') now', [['a link', 6], '^i', 'Enter'], 'italic', 'So [**a link**](' + u + ')\n\n*x*now'],
      ['- So [**a link**](' + u + ') now', [['a link', 6], '^i', 'Shift+Enter'], 'italic', '- So [**a link**](' + u + ')\n- *x*now'],
      // Where something was taken out beside it, it gets what that had.
      ['So [**a link**](' + u + ') now', [['a link', 6], 'Backspace'], 'bold', 'So [**a lin**](' + u + ')**x** now'],
      ['So [**a link**](' + u + ') now', [['a link', 6], 'Backspace', 'Backspace'], 'bold', 'So [**a li**](' + u + ')**x** now'],
      ['So [**a link**](' + u + ')', [['a link', 6], 'Backspace'], 'bold', 'So [**a lin**](' + u + ')**x**'],
      ['So [**a link**](' + u + ') now', [['a link', 5], 'Delete'], 'bold', 'So [**a lin**](' + u + ')**x** now'],
      ['So [**a link**](' + u + ') now', [['a link', 2, 6], 'Backspace'], 'bold', null],
      ['So [**a link**](' + u + ') now', [['a link', 2, 6], '^x'], 'bold', null],
      ['So [**a link**](' + u + ') now', [['a link', 6], 'Backspace', '^b'], '', 'So [**a lin**](' + u + ')x now'],
      ['So [**a link**](' + u + ') now', [['a link', 6], 'Backspace', 'ArrowLeft', 'ArrowRight'], '', 'So [**a lin**](' + u + ')x now'],
      ['So [*a link*](' + u + ') now', [['a link', 6], 'Backspace'], 'italic', 'So [*a lin*](' + u + ')*x* now'],
      ['So [**a link**](' + u + ') now', [[' now', 4], 'Backspace', 'Backspace', 'Backspace', 'Backspace'], '', 'So [**a link**](' + u + ')x'],
      ['So [**a link**](' + u + ') now', [[' now', 0], 'Delete'], '', 'So [**a link**](' + u + ')xnow'],
      ['Some *slant* here\n\n## So [a link](' + u + ') now', [['slant', 5], 'Backspace', [' now', 0, 4], '^x'], '', 'Some *slan* here\n\n## So [a link](' + u + ')x'],
      ['## So [**a link**](' + u + ') now', [['a link', 2, 6], '^x'], null, null],
      // A list button can leave the caret before the link.
      ['[**a link**](' + u + ') now', [['now', 2], 'insertUnorderedList'], null, null],
      ['[**a link**](' + u + ') now', [['a link', 3], 'insertOrderedList'], null, null],
      // After a line break in the link, it goes into it.
      ['So [**a link**](' + u + ') now', [['a link', 2], 'Shift+Enter'], 'bold', null],
    ]) {
      await fill(start); await page.click('#visual-editor'); await pressAll(keys);
      const before = await markedLetters(); const said = await pressedMarks(); await page.keyboard.type('x'); const after = await markedLetters(); const stored = await read(); await mode('visual');
      const typed = after.split(' ').filter((letter) => /^x/.test(letter)).map((letter) => letter.slice(1).replace('h', '')).join();
      same([said, typed, after.replace(/(^| )x[bih]*(?= |$)/, '').trim(), await markedLetters()], [says === null ? said : says, (said.includes('bold') ? 'b' : '') + (said.includes('italic') ? 'i' : ''), before, after], keys.map(String).join(' ') + ' in ' + start.replace(/\n+/g, ' / ') + ': the letter gets what the buttons say, and the others keep what they have');
      if (expected !== null) { same(stored, expected, 'and it is stored so'); }
    }
  });

  await step('An address that was typed, with a mark in it', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const u = 'https://example.com/a';
    for (const [keys, expected] of [
      [['^b', u, '^b', ['/a', 0, 2], '^i'], '**[https://example.com*/a*](' + u + ')**'],
      [['^b', u, '^b', ['ple.com/a', 0, 9], '^i'], '**[https://exam*ple.com/a*](' + u + ')**'],
      [['See ', u, ' now', ['example', 0, 7], '^b'], 'See [https://**example**.com/a](' + u + ') now'],
      [['See ', '^i', u, '^i', ', now', ['https://example', 0, 15], '^b'], 'See *[**https://example**.com/a](' + u + ')*, now'],
      [['See ', u + '_b_c', ' now', ['/a_b', 0, 4], '^b'], 'See [https://example.com**/a_b**_c](' + u + '_b_c) now'],
      [['See ', u, ' now', ['See https', 0, 9], '^i'], '*See* [*https*://example.com/a](' + u + ') now'],
      [['^b', 'https://', '^b', 'example.com/a', ' now'], '[**https://**example.com/a](' + u + ') now'],
      // Where Markdown has no way to write the mark in the address, all of it gets it.
      [['See ', 'https://example.com/New_York_City', ' now', ['York', 0, 4], '^b'], 'See **https://example.com/New_York_City** now'],
      [['See ', 'https://example.com/?a[]=rain', ' now', ['rain', 0, 4], '^b'], 'See **https://example.com/?a[]=rain** now'],
      [['See ', 'https://example.com/__init__.py', ' now', ['init', 0, 4], '^i'], 'See *https://example.com/__init__.py* now'],
      [['^b', 'https://example.com/list[2]', '^b', ' now', ['list', 0, 4], '^b'], 'https://example.com/list[2] now'],
    ]) {
      await fill(''); await page.click('#visual-editor'); await pressAll(keys);
      const seen = await markedLetters(); const stored = await read(); await mode('visual');
      same([stored, await markedLetters(), await page.locator('#visual-editor a').evaluateAll((all) => all.map((link) => link.getAttribute('href')))], [expected, seen, [keys.find((one) => String(one).startsWith('https://example.com/')) || u]], 'An address typed as ' + keys.map(String).join(' ') + ' is one link, with its marks');
    }
    // So they do in a line that something was taken out of, which the browser holds in pieces then.
    for (const [start, keys, expected] of [
      ['We had **fresh** coffee by the river.', [['fresh', 0, 5], 'Backspace', ['coffee', 0, 6], '^i'], 'We had *coffee* by the river.'],
      ['- We had [fresh](/x) coffee.', [['fresh', 0, 5], 'Delete', ['coffee', 0, 6], '^b'], '- We had **coffee**.'],
      ['We had coffee by the river.', [['coffee', 3], 'Shift+Enter', 'Backspace', ['river', 0, 5], '^b'], 'We had coffee by the **river**.'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await pressAll(keys);
      same(await read(), expected, keys.map(String).join(' ') + ' in ' + start + ' marks the word');
    }
    // One undo takes back the press, and so does a second press.
    const stored = [];
    for (const again of ['^z', '^b']) { await fill(''); await page.click('#visual-editor'); await pressAll(['See ', u, ' now', ['example', 0, 7], '^b', again]); stored.push(await read()); }
    same(stored, ['See ' + u + ' now', 'See ' + u + ' now'], 'The address is as it was typed after one undo, and after a second press');
  });

  await step('Bullets and Numbers after a line break in bold or italics', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const [bullets, numbers] = ['insertUnorderedList', 'insertOrderedList'];
    for (const [start, keys, expected] of [
      ['', ['^b', 'Before', 'Shift+Enter', '^b', 'after', bullets], '**Before**\n\n- after'],
      ['', ['One ', '^i', 'two', 'Shift+Enter', '^i', 'three', numbers], 'One *two*\n\n1. three'],
      ['Some **bold  \nafter** words  \nand more', [['after', 2], bullets], 'Some **bold**\n\n- **after** words\n\nand more'],
      // Where Markdown has no way to write the mark in the address, all of it gets it.
      [['See ', 'https://example.com/New_York_City', ' now', ['York', 0, 4], '^b'], 'See **https://example.com/New_York_City** now'],
      [['See ', 'https://example.com/?a[]=rain', ' now', ['rain', 0, 4], '^b'], 'See **https://example.com/?a[]=rain** now'],
      [['See ', 'https://example.com/__init__.py', ' now', ['init', 0, 4], '^i'], 'See *https://example.com/__init__.py* now'],
      [['^b', 'https://example.com/list[2]', '^b', ' now', ['list', 0, 4], '^b'], 'https://example.com/list[2] now'],
      ['**_One  \ntwo_ three**', [['two', 1], numbers], '**_One_**\n\n1. **_two_ three**'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await pressAll(keys.slice(0, -1));
      const was = [await markedLetters(), await page.textContent('#visual-editor')];
      await pressAll(keys.slice(-1));
      const seen = [await markedLetters(), await page.locator('#visual-editor > ul, #visual-editor > ol').count()];
      await page.keyboard.type('!');
      const stored = await read(); await mode('visual');
      same([seen, stored.replace('!', ''), stored.includes('!'), (await markedLetters()).replace(/ ?![bih]*/, '')], [[was[0], 1], expected, true, seen[0]], keys.map(String).join(' ') + (start === '' ? '' : ' in ' + start.replace(/\n/g, ' / ')) + ': each letter keeps what it had');
      await fill(start); await page.click('#visual-editor'); await pressAll(keys); await key('Control+z');
      same([await markedLetters(), await page.textContent('#visual-editor'), await page.locator('#visual-editor ul, #visual-editor ol').count()], was.concat([0]), 'and one Ctrl+Z takes the list back');
      await key('Control+y');
      same([await markedLetters(), await page.locator('#visual-editor > ul, #visual-editor > ol').count()], seen, 'and Ctrl+Y brings it again');
    }
  });

  // A part of a heading is text where it is pasted, and a whole one a heading.
  await step('Cut from a heading', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const u = 'https://example.com/a';
    const walk = '## A fine **morning** walk\n\nWe went out.';
    for (const [start, cut, to, expected] of [
      [walk, ['fine', 0, 4], ['out', 0], '## A **morning** walk\n\nWe went fineout.'],
      [walk, ['morning', 0, 7], ['out', 0], '## A fine  walk\n\nWe went **morning**out.'],
      ['## See [the docs](' + u + ') now\n\n- item', ['docs', 0, 4], ['item', 4], '## See [the](' + u + ') now\n\n- item[docs](' + u + ')'],
      ['## One\n\n## Two words', ['words', 0, 5], ['One', 3], '## Onewords\n\n## Two'],
      ['## A fine walk\n\nWe went out.', ['A fine walk', 0, 11], ['out', 0], 'We went\n\n## A fine walk\n\nout.'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await putCaret(...cut); await key('Control+x'); await putCaret(...to); await key('Control+v'); await page.waitForTimeout(100);
      same((await read()).replace(/  +(?=\S)/g, (spaces) => (expected.includes('fine  walk') ? '  ' : ' ')), expected, 'Cut from a heading, "' + cut[0] + '" is ' + (cut[2] === 11 ? 'the heading still' : 'text') + ' where it is pasted');
    }
    await fill(walk); await page.click('#visual-editor'); await putCaret('fine', 0, 4); await key('Control+x'); await key('Control+z');
    same(await read(), walk, 'Ctrl+Z after the cut brings the word back');
  });

  // A heading and a list item are one line each.
  await step('Shift+Enter', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    for (const [start, at, expected] of [
      ['## A fine morning', ['morning', 0], '## A fine\n\n## xmorning'],
      ['## A fine morning\n\nMore', ['morning', 7], '## A fine morning\n\nx\n\nMore'],
      ['- one two\n- three', ['two', 0], '- one\n- xtwo\n- three'],
      ['1. one\n   1. two three', ['three', 0], '1. one\n   1. two\n   2. xthree'],
      ['> - quoted item', ['item', 0], '> - quoted\n> - xitem'],
      ['One two', ['two', 0], 'One  \nxtwo'],
      ['> quoted words', ['words', 0], '> quoted  \n> xwords'],
    ]) {
      const stored = [];
      for (const how of ['Shift+Enter', 'Enter']) { await fill(start); await page.click('#visual-editor'); await putCaret(...at); await pressAll([how, 'x']); stored.push(await read()); }
      same(/^(One|> quoted)/.test(start) ? stored[0] : stored, /^(One|> quoted)/.test(start) ? expected : [expected, expected], 'Shift+Enter in ' + start.replace(/\n+/g, ' / ') + (/^(One|> quoted)/.test(start) ? ' is a line break' : ' does what Enter does'));
    }
  });

  await step('A mark right after a web address, and loose stars', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const link = '[https://example.com/a](https://example.com/a)';
    for (const [start, keys, expected] of [
      ['See https://example.com/a', ['^b', 'w'], 'See ' + link + '**w**'],
      ['See https://example.com/a', ['^i', 'w', '^i', ' x'], 'See ' + link + '*w* x'],
      ['', ['See https://example.com/a', '^b', 'word', '^b', ' more'], 'See ' + link + '**word** more'],
      ['See https://example.com/a.', ['^b', 'w'], 'See ' + link + '.**w**'],
      ['See https://example.com/a', ['^b', ' w'], 'See https://example.com/a **w**'],
      ['https://example.com/b and https://example.com/a', ['^b', 'w'], 'https://example.com/b and ' + link + '**w**'],
      ['', ['Hi ', '^i', 'see https://example.com/a '], 'Hi *see https://example.com/a*'],
    ]) {
      await fill(start); await page.click('#visual-editor'); await key('Control+End');
      for (const one of keys) { if (/^\^/.test(one)) { await key('Control+' + one[1]); } else { await page.keyboard.type(one); } }
      same(await read(), expected, keys.join(' ') + ' after ' + (start || 'nothing'));
      await mode('visual');
      same(await page.evaluate(() => [document.querySelector('#visual-editor').textContent.includes('*'), Array.from(document.querySelectorAll('#visual-editor a')).pop().getAttribute('href')]), [false, 'https://example.com/a'], 'Read again, no mark shows, and the address is the address');
    }
    // A star between spaces is a sign of the text, though two of them read as
    // italics: their spaces stay when the line is edited.
    for (const [start, expected] of [['5 * 3 and 4 * 2 = x', '5 * 3 yand 4 * 2 = x'], ['5 ** 3 and 4 ** 2', '5 ** 3 yand 4 ** 2'], ['5 _ 3 and 4 _ 2', '5 _ 3 yand 4 _ 2']]) {
      await fill(start); await select(start.includes('**') ? 'strong' : 'em', 3); await page.keyboard.type('y');
      same(await read(), expected, 'A letter typed between the signs of ' + start);
    }
  });

  await step('Text a code box shows', async () => {
    await open('/admin/edit.php?id=' + ids.code);
    const boxed = 'Run:\n\n```sh\nls\ncd x\n```\n\nThen **read** it.\n\nEnd.';
    const after = 'p[data-md-block="2"]';
    const joined = 'Run:\n\n```sh\nls\ncd xThen read it.\n```\n\nEnd.';
    await fill(boxed); await select(after, 0); await key('Backspace');
    same(await read(), joined, 'Backspace at the start of the paragraph after a code box: the box, its language and lines, holds the paragraph');
    await fill(boxed); await select('pre code', -1); await key('Delete');
    same(await read(), joined, 'Delete at the end of the code does the same');
    await fill(boxed); await select('pre code', 4, after, 5); await page.keyboard.type('Z');
    same(await read(), 'Run:\n\n```sh\nls\ncZread it.\n```\n\nEnd.', 'Typing over a selection that runs out of the code keeps what is left of the paragraph');
    await fill(boxed); await select('pre code', -1); await key('Enter'); await page.keyboard.type('new');
    same(await read(), boxed.replace('cd x', 'cd x\nnew'), 'A line added in the box is one line');
    await fill('Run:\n\n```\nls\n```\n\nThen.'); await select(after, 0); await key('Backspace'); await save();
    same(await read(), 'Run:\n\n```\nlsThen.\n```\n', 'The save stores what the box shows');
  });

  await step('Pastes', async () => {
    await open('/admin/edit.php?id=' + ids.paste);
    const code = 'if x:\n    find . -name "*.log" -newer __pycache__\n\n\tend';
    await fill('A\n\n```sh\nls\n```\n\nB'); await select('pre code', 0, 'pre code', -1); await paste(code);
    same(await read(), 'A\n\n```sh\n' + code + '\n```\n\nB', 'A paste in a code box keeps its indentation, blank lines and underscores');
    await fill('A\n\n```sh\nls\n```\n\nB'); await select('pre code', 0, 'pre code', -1); await paste(code); await key('Control+Z');
    same(await read(), 'A\n\n```sh\nls\n```\n\nB', 'One Ctrl+Z brings back the code it replaced');
    await fill('See `the x` cat'); await select('code', 4); await paste('__b__ *c*');
    same(await read(), 'See `the __b__ *c*x` cat', 'A paste in a code span goes in as it is');
    await fill('See the cat today.'); await select('p', 8); await paste('big ');
    same(await read(), 'See the big cat today.', 'A paste of one line keeps the space after it');
    await fill('See the'); await select('p', -1); await paste(' big '); await page.keyboard.type('dog');
    same(await read(), 'See the big dog', 'And at the end of a paragraph, the space at either end');
    await fill('Alpha.'); await select('p', -1); await page.keyboard.type(' Typed.'); await paste('PASTED'); await key('Control+Z');
    same(await read(), 'Alpha. Typed.', 'Ctrl+Z after a paste takes the paste back and leaves what was typed before');
    await fill('Saved line.\n\n- a\n- b'); await select('p', -1); await page.keyboard.type(' New.'); await key('Control+A'); await paste('oops');
    same(await read(), 'oops', 'A paste over everything replaces it');
    await fill('Saved line.\n\n- a\n- b'); await select('p', -1); await page.keyboard.type(' New.'); await key('Control+A'); await paste('oops'); await key('Control+Z');
    same(await read(), 'Saved line. New.\n\n- a\n- b', 'and one Ctrl+Z brings it all back, the unsaved words too');
    await fill('Alpha.'); await select('p', -1); await paste('one'); await paste('\n\ntwo\n\n- x'); await key('Control+Z', 2); await key('Control+Shift+Z', 2);
    same(await read(), 'Alpha.one\n\ntwo\n\n- x', 'Two pastes undone and redone are both there');
    const four = 'one\n\ntwo\n\nthree\n\nfour';
    await fill(four); await select('p[data-md-block="1"]', 2); await paste('P1'); await key('Control+Z'); await page.keyboard.type('Q');
    same(await read(), 'one\n\ntwQo\n\nthree\n\nfour', 'After Ctrl+Z the caret is back where it was, and typing goes on there');
    await fill('- one\n- two\n\nfour'); await select('li', 1); await paste('P1'); await key('Control+Z'); await key('Control+Y'); await page.keyboard.type('Q');
    same(await read(), '- oP1Qne\n- two\n\nfour', 'and after Ctrl+Y it is after what was pasted');
    await fill('one\n\ntwo'); await select('p', -1); await key('Enter'); await paste('aa\n\nbb'); await key('Control+Z', 2); await key('Control+Y', 2);
    same(await read(), 'one\n\naa\n\nbb\n\ntwo', 'A new line and a paste, both undone and redone, are both there');
    await fill('one\n\nsee [the link](/a)'); await select('p', -1); await page.keyboard.type('X'); await select('a', 3); await paste('- a\n- b'); await key('Control+Z');
    same(await read(), 'oneX\n\nsee [the link](/a)', 'A list pasted into a link is taken back too, and what was typed before stays');
    await fill('one\n\ntwo'); await select('p[data-md-block="1"]', -1); await page.keyboard.type(' ab'); await key('Shift+ArrowLeft', 3); await key('Delete'); await key('Control+Z');
    same(await read(), 'one\n\ntwo ab', 'What was typed and deleted comes back');
    await fill('one\n\ntwo'); await select('p[data-md-block="1"]', -1); await paste(' pasted'); await mode('markdown'); await mode('visual'); await page.locator('#visual-editor p').first().click(); await key('Control+Z', 2);
    same(await read(), 'one\n\ntwo pasted', 'Undo stops where Visual mode was opened, and puts nothing in twice');
    await fill('Intro.'); await select('p', -1);
    await paste('First\nSecond\nOne', '<b style="font-weight:normal;" id="docs-internal-guid-x"><p><span>First</span></p><p><span>Second</span></p><ul><li><p><span>One</span></p></li><li><p>Two</p></li></ul></b>');
    same(await read(), 'Intro.\n\nFirst\n\nSecond\n\n- One\n- Two', 'A copy wrapped whole in one element, as Google Docs makes it, keeps its paragraphs and its list');
    await fill('Intro.'); await select('p', -1);
    await paste('x', '<figure><table><tbody><tr><td>Name</td><td>Price</td></tr><tr><td><a href="' + base + '/a">Apple</a></td><td>1</td></tr></tbody></table><figcaption>Fruit</figcaption></figure>');
    same(await read(), 'Intro.\n\n| Name | Price |\n| --- | --- |\n| [Apple](' + base + '/a) | 1 |\n\n*Fruit*', 'A table in a figure is pasted whole, with its caption');
    await fill('Intro.'); await select('p', -1);
    await paste('x', '<figure><figure><img src="' + base + '/a.png" alt="a"><figcaption>Inner</figcaption></figure><figcaption>Outer</figcaption></figure>');
    same(await read(), 'Intro.\n\n![a](' + base + '/a.png)\n\n*Inner*\n\n*Outer*', 'A figure in a figure keeps both captions, each once');
    await fill('See:'); await select('p', -1);
    await page.evaluate(async () => {
      const canvas = document.createElement('canvas');
      const picture = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
      await navigator.clipboard.write([new ClipboardItem({'image/png': picture})]);
    });
    await key('Control+V');
    await page.locator('[data-editor-save-state]', {hasText: 'Use Add Media'}).waitFor();
    same(await read(), 'See:', 'A picture on the clipboard is refused, with a word on Add Media');
    const held = 'data:image/png;base64,iVBORw0KGgo=';
    const note = () => page.locator('[data-editor-save-state]').textContent();
    await fill('Intro.'); await select('p', -1);
    await paste('Before After', '<p>Before</p><p><a href="' + base + '/x"><img src="' + held + '" alt="shot"></a></p><p>After</p>');
    same([await note(), await read()], ['A picture in it was not pasted. Use Add Media to upload it and put it here.', 'Intro.\n\nBefore\n\nAfter'], 'A picture that holds itself is left out of a pasted text, with a word on Add Media');
    await fill('Intro.'); await select('p', -1);
    await paste('Before After', '<p>Before</p><p><img src="' + held + '" alt="shot"></p><p>After</p>'); await key('Control+Z');
    same(await read(), 'Intro.', 'and one Ctrl+Z takes the text back');
    await fill('Intro.'); await select('p', -1);
    await paste('x', '<p>One <img src="' + held + '" alt="a"> two <img src="file:///C:/a.png" alt="b"></p><p><img src="' + base + '/a.png" alt="c"></p>');
    same([await note(), await read()], ['2 pictures in it were not pasted. Use Add Media to upload them and put them here.', 'Intro.\n\nOne two\n\n![c](' + base + '/a.png)'], 'So is one on the computer it was copied from, and a picture with an address stays');
    // Code marks in a picture's words would make it code, and so would they
    // in a link's title. A picture that was there keeps what is written.
    await fill('![A ` mark](' + base + '/b.png "One ` more")\n\nIntro.'); await select('p[data-md-block="1"]', -1);
    await paste('x', '<p>One <img src="' + base + '/a.png" alt="The `ls` command" title="Its `-l` option"> and <a href="' + base + '/x" title="The `ls` page">a <code>link</code></a></p>');
    same(await read(), '![A ` mark](' + base + '/b.png "One ` more")\n\nIntro.One ![The \'ls\' command](' + base + '/a.png "Its \'-l\' option") and [a `link`](' + base + '/x "The \'ls\' page")', 'A pasted picture and a pasted link with code marks in their words keep them as apostrophes');
  });

  await step('Bullets and Numbers', async () => {
    await fill('alpha\n\nbeta'); await select('p', 2); await page.click('[data-command="insertUnorderedList"]');
    same(await read(), '- alpha\n\nbeta', 'Bullets on a paragraph that was there makes a list');
    await fill('alpha **x**\n\nbeta\n\nc'); await select('p', 0, 'p[data-md-block="1"]', -1); await page.click('[data-command="insertOrderedList"]');
    same(await read(), '1. alpha **x**\n2. beta\n\nc', 'Numbers on two makes a list of two');
    // On items of a list in a list, which the browser leaves in the middle of
    // the item above: each line the pane shows is stored as one (Work 94).
    const shown = () => page.evaluate(() => document.querySelector('#visual-editor').innerText.split('\n').map((line) => line.trim()).filter(Boolean));
    const at = (words) => page.evaluate((words) => {
      const visual = document.querySelector('#visual-editor'); const range = document.createRange();
      words.forEach((word, index) => {
        const walker = document.createTreeWalker(visual, NodeFilter.SHOW_TEXT);
        while (walker.nextNode() && !walker.currentNode.data.includes(word)) { /* the next text */ }
        const start = walker.currentNode.data.indexOf(word);
        if (index === 0) { range.setStart(walker.currentNode, start + (words.length > 1 ? 0 : word.length)); range.collapse(true); }
        if (index === 1) { range.setEnd(walker.currentNode, start + word.length); }
      });
      visual.focus(); getSelection().removeAllRanges(); getSelection().addRange(range);
    }, words);
    const [bullets, numbers] = ['insertUnorderedList', 'insertOrderedList'];
    const nested = '- milk\n  - monday\n  - eggs\n- bread';
    for (const [start, steps, expected] of [
      [nested, [['monday'], bullets], '- milk\n- monday\n  - eggs\n- bread'],
      [nested, [['eggs'], bullets], '- milk\n  - monday\n- eggs\n- bread'],
      [nested, [['monday', 'eggs'], bullets], '- milk\n- monday\n- eggs\n- bread'],
      [nested, [['monday'], bullets, ['monday'], 'Enter', 'x', ['milk'], 'Enter', 'y'], '- milk\n- y\n- monday\n- x\n  - eggs\n- bread'],
      ['1. milk\n   1. monday\n   2. eggs\n2. bread', [['monday'], numbers], '1. milk\n2. monday\n   1. eggs\n2. bread'],
      ['- **milk** and\n  - *monday* [soup](https://example.com/)\n- bread', [['soup'], bullets], '- **milk** and\n- *monday* [soup](https://example.com/)\n- bread'],
      ['- milk\n  - monday\n    - tea\n    - eggs\n  - jam\n- bread', [['tea'], bullets], '- milk\n  - monday\n  - tea\n    - eggs\n  - jam\n- bread'],
      // Its text comes to stand after a list, or in one element with it.
      ['- milk\n  - monday\n  - eggs\n    - bread\n- tea', [['bread'], bullets, ['eggs'], bullets], '- milk\n  - monday\n- eggs\n- bread\n- tea'],
      ['- milk\n- **monday**\n  1. **eggs**\n     - bread\n  1. tea', [['monday', 'eggs'], bullets], '- milk\n- **eggs**\n     - bread\n- **monday**\n\n1. tea'],
    ]) {
      await fill(start);
      for (const one of steps) {
        if (Array.isArray(one)) { await at(one); } else if (/^insert/.test(one)) { await page.click('[data-command="' + one + '"]'); } else if (one === 'Enter') { await key(one); } else { await page.keyboard.type(one); }
      }
      const seen = await shown(); const stored = await read(); await mode('visual');
      same([stored, await shown()], [expected, seen], steps.map((one) => Array.isArray(one) ? one.join(' to ') : one).join(' | ') + ' in ' + start.replace(/\n+/g, ' / '));
    }
  });

  // Side by side, a "!" and a link are a picture in Markdown (Work 94).
  await step('An exclamation mark right before a link', async () => {
    const link = '[here](' + base + '/x)';
    // The caret right before the text of the first element selector names.
    const before = (selector) => page.evaluate((selector) => {
      const visual = document.querySelector('#visual-editor'); const node = visual.querySelector(selector); const range = document.createRange();
      const text = node.nodeName === 'A' ? document.createTreeWalker(node, NodeFilter.SHOW_TEXT).nextNode() : null;
      if (text) { range.setStart(text, 0); } else { range.setStartBefore(node); }
      range.collapse(true); visual.focus(); getSelection().removeAllRanges(); getSelection().addRange(range);
    }, selector);
    const holds = () => page.evaluate(() => { const visual = document.querySelector('#visual-editor'); return ['a', 'img', 'audio'].map((tag) => visual.querySelectorAll(tag).length).join(' ') + ' ' + visual.innerText.replace(/\s+/g, ''); });
    for (const [what, start, selector, expected] of [
      ['a link', 'Look ' + link + ' now', 'a', 'Look! ' + link + ' now'],
      ['a link in bold text', '**Look ' + link + ' now**', 'a', '**Look! ' + link + ' now**'],
      ['a link that is bold', 'Look **' + link + '** now', 'a', 'Look!**' + link + '** now'],
      ['a link whose text is bold', 'Look [**here**](' + base + '/x)', 'a', 'Look! [**here**](' + base + '/x)'],
      ['a link in a list and a heading', '## Look ' + link + '\n\n- so ' + link, 'li a', '## Look ' + link + '\n\n- so! ' + link],
      ['a link in a table', '| A |\n| --- |\n| Look ' + link + ' |', 'a', '| A |\n| --- |\n| Look! ' + link + ' |'],
      ['a linked picture', 'Look [![Dusk](/media/none.jpg)](' + base + '/x)', 'a', 'Look! [![Dusk](/media/none.jpg)](' + base + '/x)'],
      ['a player', 'Look now [Sound](/media/none.mp3)', 'audio', 'Look now! [Sound](/media/none.mp3)'],
      ['a web address', 'Look ' + base + '/x now', 'a', 'Look!' + base + '/x now'],
      ['a picture', 'Look ![Dusk](/media/none.jpg) now', 'img', 'Look!![Dusk](/media/none.jpg) now'],
    ]) {
      await fill(start); await before(selector); if (what !== 'a player') { await key('Backspace'); } await page.keyboard.type('!');
      const typed = await holds(); const stored = await read(); await mode('visual');
      same([stored, await holds()], [expected, typed], 'A "!" typed right before ' + what + ' leaves it what it is');
    }
  });

  await step('Media and rules', async () => {
    const add = async (alt, caption) => {
      await page.click('[data-editor-toolbar]:not([hidden]) [data-open-media-picker]');
      await page.click('#media-tab-upload');
      await page.setInputFiles('#media_quick_file', photos[0]);
      await page.click('#media_quick_alt'); await page.keyboard.type(alt);
      if (caption) { await page.click('#media_quick_caption'); await page.keyboard.type(caption); }
      await page.click('[data-media-upload-insert]');
      await page.waitForFunction(() => document.querySelector('[data-media-picker]').hidden);
    };
    const shown = async () => (await read()).replace(/\/media\/[^)]*/g, 'x');
    await fill('First.\n\nSecond.'); await select('p[data-md-block="1"]', -1); await add('alt', 'By @jim_l, shot *#3* [x]');
    same(await shown(), 'First.\n\nSecond.\n\n![alt](x)\n\n*By @jim_l, shot #3 [x]*', 'Media goes where the caret was, whatever was typed in the window, and its caption keeps its characters');
    await fill('First.\n\nSecond.'); await select('p[data-md-block="1"]', 0); await add('alt'); await key('Control+Z');
    same(await shown(), 'First.\n\nSecond.', 'Ctrl+Z takes it out');
    const atTop = async (text) => { await mode('markdown'); await page.fill('#body_markdown', text); await page.click('#body_markdown'); await key('Control+Home'); };
    await atTop('First.\n\nSecond.'); await add('alt');
    same(await shown(), '![alt](x)\n\nFirst.\n\nSecond.', 'In the Markdown field, at the very top too');
    // Code marks in alt text would make it code: "!" and a link, and no picture.
    await atTop('First.'); await add('The `ls` command');
    same(await shown(), "![The 'ls' command](x)\n\nFirst.", 'Alt text with code marks keeps its picture, in the Markdown field');
    await fill('First.'); await select('p', -1); await add('The `ls` command');
    same(await shown(), "First.![The 'ls' command](x)", 'and in Visual mode');
    // The page shows each backslash it finds in alt text, so one is written once.
    const words = 'C:\\dir [x] and a\\';
    await atTop('First.'); await add(words);
    same(await shown(), '![C:\\dir x and a\\](x)\n\nFirst.', 'A backslash in alt text is written once, in the Markdown field');
    await fill('First.'); await select('p', -1); await add(words);
    same([await shown(), await page.evaluate(() => { const picture = document.querySelector('#visual-editor img'); return picture ? picture.getAttribute('alt') : 'no picture'; })], ['First.![C:\\dir x and a\\](x)', 'C:\\dir x and a\\'], 'and in Visual mode, which shows the picture with it');
    await atTop('First.\n\nSecond.'); await key('Shift+ArrowRight', 6); await page.click('[data-markdown-command="rule"]');
    same(await read(), '---\n\nSecond.', 'A rule replaces a selection from the top, and nothing is copied');
    await atTop('First.\nSecond.'); await key('ArrowDown'); await key('Home'); await page.click('[data-markdown-command="rule"]');
    same(await read(), 'First.\n\n---\n\nSecond.', 'A rule gets its blank line');
    await fill('Saved.'); await save();
    const state = () => page.textContent('[data-editor-save-state]');
    await page.click('[data-screen-controls-toggle]'); await page.click('[data-side-cards-open]'); await page.click('[data-screen-controls-close]');
    await page.click('[data-open-media-picker][data-media-picker-mode="gallery"]'); await page.click('#media-tab-library'); await page.locator('[data-insert-media]').first().click();
    same(await state(), 'Unsaved changes.', 'A photo added to the gallery is an unsaved change');
  });

  // Work 94: a text longer than its pane stays where it is while it is typed
  // in, and the line that is typed on can be seen, in the pane and in the
  // window: after a letter, Enter, a paste, Bold, Undo and Redo, and once the
  // window has another size.
  await step('A long text', async () => {
    const long = Array.from({length: 60}, (_, at) => 'Paragraph ' + (at + 1) + ' with some words in it, long enough for a line.').join('\n\n');
    const settle = () => page.waitForTimeout(150);
    // Whether the caret's line shows, how far the pane is scrolled, and where
    // the line ends. In the Markdown field the caret is at the end of the text here.
    const seen = (selector) => page.evaluate((selector) => {
      const pane = document.querySelector(selector);
      const box = pane.getBoundingClientRect();
      let line;
      if (pane.tagName === 'TEXTAREA') {
        const bottom = box.top + pane.scrollHeight - pane.scrollTop - parseFloat(getComputedStyle(pane).paddingBottom);
        line = {top: bottom - parseFloat(getComputedStyle(pane).lineHeight), bottom};
      } else {
        const range = getSelection().getRangeAt(0);
        const at = range.startContainer.childNodes[range.startOffset] || range.startContainer;
        line = Array.from(range.getClientRects()).pop() || (at.nodeType === Node.ELEMENT_NODE ? at : at.parentElement).getBoundingClientRect();
      }
      // On a phone the bar with Save Draft stands over the bottom of the page.
      const bar = document.querySelector('[data-editor-mobile-action-bar]');
      const low = bar.offsetHeight && getComputedStyle(bar).visibility !== 'hidden' ? bar.getBoundingClientRect().top : innerHeight;
      // The browser shows the letters, not the space a line has around them.
      return [line.top >= Math.max(0, box.top) - 4 && line.bottom <= Math.min(low, box.bottom) + 4, Math.round(pane.scrollTop), Math.round(line.bottom)];
    }, selector);
    for (const [width, height, name] of [[1440, 900, 'a desk'], [390, 844, 'a phone']]) {
      await page.setViewportSize({width, height});
      for (const [pane, selector, bold] of [['visual', '#visual-editor', '[data-command="bold"]'], ['markdown', '#body_markdown', '[data-markdown-command="bold"]']]) {
        await open('/admin/edit.php?id=' + ids.code);
        await fill(long); await mode(pane); await page.click(selector); await key('Control+End'); await settle();
        const lost = [];
        const look = async (what) => { await settle(); if (!(await seen(selector))[0]) { lost.push(what); } };
        await page.keyboard.type('abc'); await look('letters');
        await key('Enter'); await look('Enter');
        await page.keyboard.type('More'); await look('letters after it');
        await paste('One.\n\nTwo.\n\nThree.', '<p>One.</p><p>Two.</p><p>Three.</p>'); await look('a paste');
        await key('Shift+Home'); await page.click(bold); await page.click(selector, {trial: true}); await key('End'); await look('Bold');
        await key('Control+Z', 2); await look('Undo'); await key('Control+Y', 2); await key('Control+End'); await page.keyboard.type('d'); await look('Redo');
        for (const [across, down] of [[width, height - 250], [Math.round(width * 0.7), height], [height, Math.min(width, 640)], [width, height]]) {
          await page.setViewportSize({width: across, height: down}); await look('a window of ' + across + ' by ' + down);
          await page.keyboard.type('e'); await look('a letter in it');
        }
        if (name === 'a phone') {
          // The bar is away while the Publish card is on the screen, and comes back in a window that ends just below the line.
          await page.evaluate(() => document.querySelector('.editor-publish-card').scrollIntoView({block: 'end'})); await page.waitForTimeout(400);
          if (await page.locator('[data-editor-mobile-action-bar]').isVisible()) { lost.push('the bar, which should be away'); }
          await page.setViewportSize({width, height: (await seen(selector))[2] + 20}); await look('a window that ends just below it');
          await page.setViewportSize({width, height});
        }
        same(lost, [], 'The line that is typed on can be seen in the ' + (pane === 'visual' ? 'Visual pane' : 'Markdown field') + ' on ' + name);
        // The owner scrolls away to read, and an address bar comes or goes.
        const box = await page.locator(selector).boundingBox();
        await page.mouse.move(box.x + 40, Math.max(box.y + 40, 200)); await page.mouse.wheel(0, -900); await page.waitForTimeout(400);
        const away = (await seen(selector)).slice(0, 2);
        await page.setViewportSize({width, height: height - 56}); await settle();
        same([away[0], (await seen(selector)).slice(0, 2)], [false, away], 'and what is read elsewhere in it stays, with the window a little lower');
        await page.setViewportSize({width, height});
      }
      // The bar at the top of Admin covers neither the line that is typed on,
      // once the owner has scrolled down to the Publish card, nor a control that
      // Shift+Tab stops at.
      const bar = () => page.evaluate(() => Array.from(document.querySelectorAll('.admin-mobile-bar, .admin-topbar')).find((one) => one.offsetHeight > 0).getBoundingClientRect().bottom);
      await mode('markdown'); await page.click('#body_markdown'); await key('Control+Home');
      await page.evaluate(() => window.scrollBy(0, document.querySelector('.editor-publish-card').getBoundingClientRect().top - 60)); await settle();
      await page.keyboard.type('a'); await page.waitForTimeout(300);
      const first = await page.evaluate(() => { const pane = document.querySelector('#body_markdown'); return pane.getBoundingClientRect().top + parseFloat(getComputedStyle(pane).paddingTop) - pane.scrollTop; });
      same([first >= await bar() - 4, first < height - 100], [true, true], 'A letter typed after scrolling down to the Publish card is seen on ' + name);
      await page.evaluate(() => { window.scrollTo(0, document.documentElement.scrollHeight); const all = Array.from(document.querySelectorAll('.editor-sidebar-column :is(a[href], button, input, select, textarea, summary)')).filter((one) => one.offsetWidth && !one.disabled && one.type !== 'hidden'); all[all.length - 1].focus(); });
      const behind = []; let stops = 0;
      while (stops < 60) {
        await key('Shift+Tab'); await page.waitForTimeout(30);
        const stop = await page.evaluate(() => { const one = document.activeElement; const box = one.getBoundingClientRect(); return one.closest('.admin-content') ? [box.top, box.height, (one.id || one.textContent).trim().slice(0, 30)] : null; });
        if (!stop) { break; }
        stops += 1;
        // A field that is taller shows the line of its caret.
        if (stop[1] < 300 && stop[0] < await bar() - 1) { behind.push(stop[2]); }
      }
      same([behind, stops > 15 || stops], [[], true], 'and so is each control that Shift+Tab stops at');
      await mode('preview');
      await page.evaluate(() => { document.querySelector('[data-editor-preview]').scrollTop = 700; }); await settle();
      await page.setViewportSize({width, height: height - 100}); await settle();
      same(await page.evaluate(() => Math.round(document.querySelector('[data-editor-preview]').scrollTop)), 700, 'The Preview stays where it is on ' + name);
      await page.setViewportSize({width, height});
    }
    await page.setViewportSize({width: 1440, height: 900});
  });

  // A button whose save was stopped by an ended sign-in, then another.
  for (const [label, url, first, status] of [
    ['a draft: Post Now, then Save Draft', '/admin/edit.php?id=' + ids.intent, 'button[value="publish"]', 'Draft'],
    ['a draft Page: Publish Page, then Save Draft', '/admin/page-edit.php?id=' + ids.intentPage, 'button[value="publish"]', 'Draft'],
    ['a draft: Schedule, then Save Draft', '/admin/edit.php?id=' + ids.intent, '.schedule-submit-button', 'Draft'],
    ['a scheduled post: Cancel Schedule, then Save Scheduled Post', '/admin/edit.php?id=' + ids.intentScheduled, '.publish-primary-actions button[value="draft"]', 'Scheduled'],
  ]) {
    await step('Signed out: ' + label, async () => {
      const own = await newContext();
      await open(url, own.page);
      if (first === '.schedule-submit-button') {
        await own.page.click('.schedule-disclosure summary');
        await own.page.fill('#stream_scheduled_at', new Date(Date.now() + 6 * 86400000).toISOString().slice(0, 16));
      }
      await own.context.clearCookies();
      await own.page.locator('.publish-card ' + first).first().click();
      await own.page.locator('[data-editor-save-state]', {hasText: 'You are signed out'}).waitFor();
      const other = await own.context.newPage();
      await signIn(other);
      await own.page.bringToFront();
      await save('.publish-main-button', own.page);
      same((await own.page.textContent('.publish-status-badge')).trim(), status, 'Stopped, signed in again: ' + label + ': the second button is what happens');
      await own.context.close();
    });
  }

  of = 'editor';
  await step('One post in two editors', async () => {
    const newer = await context.newPage();
    for (const [name, script] of [['post', 'edit'], ['Page', 'page-edit']]) {
      const url = '/admin/' + script + '.php?id=' + ids['two' + name];
      const title = name === 'post' ? '#stream_title' : '#page_title';
      await open(url); await open(url, newer);
      await mode('markdown', newer); await newer.fill('#body_markdown', 'From the newer tab.'); await save('.publish-main-button', newer);
      await mode('markdown'); await page.fill('#body_markdown', 'From the older tab.'); await page.fill(title, 'Older title'); await save();
      same([(await page.textContent('[data-editor-changed]')).includes('changed elsewhere since you opened the editor'), await field('#body_markdown'), await field(title)], [true, 'From the older tab.', 'Older title'], name + ': the older editor is told, and has what was typed');
      same(await page.locator('[data-autosave-banner]').isVisible(), false, name + ': and it offers no other copy over it');
      await page.reload(); await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
      same([await field('#body_markdown'), await page.textContent('[data-editor-save-state]')], ['From the older tab.', 'Not saved. Your changes are here.'], name + ': after a reload too');
      await open(url, newer);
      same(await read(newer), 'From the newer tab.\n', name + ': the stored version is the newer one');
      await save();
      same([await page.locator('[data-editor-changed]').count(), await read(), /typed=/.test(page.url())], [0, 'From the older tab.\n', false], name + ': a second press saves over it');
    }
    await newer.close();
  });

  const banner = async (on) => (await on.textContent('[data-autosave-banner]')).replace(/\s+/g, ' ').trim();
  // What is kept of the post in on: the server's text, and this browser's.
  const left = (on) => on.evaluate(async () => {
    const answer = await fetch(document.querySelector('[data-autosave-url]').getAttribute('data-autosave-url') + '?key=' + encodeURIComponent(document.querySelector('input[name=autosave_key]').value));
    return [(((await answer.json()).autosave || {}).markdown || '').replace(/\r\n/g, '\n'), Object.keys(localStorage).filter((key) => key.startsWith('bonumark-autosave:')).map((key) => JSON.parse(localStorage.getItem(key)).markdown)];
  });
  await step('Two editors that autosave', async () => {
    // An autosave each second in place of each half minute.
    const own = await newContext();
    await own.context.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); });
    const older = own.page; const newer = await own.context.newPage();
    const state = (on, text) => on.locator('[data-editor-save-state]', {hasText: text}).waitFor();
    for (const [name, script] of [['post', 'edit'], ['Page', 'page-edit']]) {
      const url = '/admin/' + script + '.php?id=' + ids[name === 'post' ? 'autosaved' : 'autosavedPage'];
      await open(url, older); await open(url, newer);
      await mode('markdown', newer); await newer.fill('#body_markdown', 'Saved in the newer tab.'); await save('.publish-main-button', newer);
      await newer.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
      await mode('markdown', newer); await newer.fill('#body_markdown', 'Going on in the newer tab.'); await state(newer, 'Autosaved to server');
      await mode('markdown', older); await older.fill('#body_markdown', 'Going on in the older tab.');
      await state(older, 'This ' + name + ' changed elsewhere since you opened it. Your text is kept in this browser only.');
      await newer.fill('#body_markdown', 'Going on in the newer tab, still.'); await state(newer, 'Autosaved to server'); await newer.waitForTimeout(1500);
      const kept = await newer.evaluate(async () => { const key = document.querySelector('input[name=autosave_key]').value; const answer = await fetch(document.querySelector('[data-autosave-url]').getAttribute('data-autosave-url') + '?key=' + encodeURIComponent(key)); return [(await answer.json()).autosave.markdown, Object.keys(localStorage).filter((name) => name.startsWith(key)).map((name) => JSON.parse(localStorage.getItem(name)).markdown)]; });
      same(kept, ['Going on in the newer tab, still.', ['Going on in the older tab.']], name + ': the server keeps the newer tab\'s text, and the browser the older one\'s');
      // The older one's save is refused, a while after the other tab was
      // closed. Its form comes back, and autosaves again.
      await newer.goto('about:blank'); await older.waitForTimeout(2000);
      await save('.publish-main-button', older);
      await state(older, 'This ' + name + ' changed elsewhere since you opened it. Your text is kept in this browser only.');
      await older.fill('#body_markdown', 'Going on in the older tab, longer.'); await older.waitForTimeout(1500);
      await older.goto('about:blank');
      // Discard takes away the text the banner offers, wherever it is kept,
      // and the other editor's comes next.
      await open(url, newer); await newer.locator('[data-autosave-restore]').waitFor();
      const first = [await banner(newer), ...await left(newer)];
      await newer.dblclick('[data-autosave-discard]'); await newer.locator('[data-autosave-banner][data-autosave-source="server"]').waitFor(); await newer.waitForTimeout(500);
      const second = [await banner(newer), ...await left(newer)];
      await newer.click('[data-autosave-restore]');
      const restored = await read(newer);
      await newer.goto('about:blank'); await open(url, newer); await newer.locator('[data-autosave-restore]').waitFor(); await newer.click('[data-autosave-discard]'); await newer.waitForTimeout(500);
      const third = [await newer.locator('[data-autosave-banner]').isVisible(), ...await left(newer)];
      same([/^Autosave found a local browser backup\. This backup only exists in this browser\. It was written over an older version than the one saved now\. You can restore it, or discard it to see another text of this (post|Page), kept at .+\. Restore/.test(first[0]), first[1], first[2].includes('Going on in the older tab, longer.')], [true, 'Going on in the newer tab, still.', true], name + ': opened again, the newest text is offered first, and the banner says that there is another');
      same([second[0].startsWith('Autosave found a newer server copy. This server copy follows your account. You can restore it or keep the saved version.'), second[1], second[2], restored], [true, 'Going on in the newer tab, still.', [], 'Going on in the newer tab, still.'], name + ': discarded, also with a double-click, the other one is offered, and can be restored');
      same(third, [false, '', []], name + ': discarded too, nothing is left');
      await newer.goto('about:blank');
    }
    await own.context.close();
  });

  await step('Three editors, and a browser whose clock is slow', async () => {
    const own = await newContext(); const other = await newContext();
    for (const {context: at} of [own, other]) { await at.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); }); }
    // Ten minutes behind the server's.
    await own.context.addInitScript(() => {
      const Clock = Date;
      window.Date = class extends Clock {
        constructor(...given) { if (given.length) { super(...given); } else { super(Clock.now() - 600000); } }
        static now() { return Clock.now() - 600000; }
      };
    });
    const third = await own.context.newPage();
    for (const [name, script] of [['post', 'edit'], ['Page', 'page-edit']]) {
      const url = '/admin/' + script + '.php?id=' + ids[name === 'post' ? 'autosaved' : 'autosavedPage'];
      const state = (on, text) => on.locator('[data-editor-save-state]', {hasText: text}).waitFor();
      await open(url, own.page); await open(url, third); await open(url, other.page);
      await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Saved in the other browser.'); await save('.publish-main-button', other.page);
      await other.page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await other.page.waitForTimeout(2000);
      await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Going on there.'); await state(other.page, 'Autosaved to server');
      for (const [on, text] of [[own.page, 'The first tab.\n\nLonger.'], [third, 'The second tab.']]) {
        await on.bringToFront(); await mode('markdown', on); await on.fill('#body_markdown', text); await state(on, 'Your text is kept in this browser only.');
      }
      await own.page.waitForTimeout(1500);
      for (const on of [own.page, third, other.page]) { await on.goto('about:blank'); }
      await open(url, own.page);
      const seen = [];
      for (let number = 0; number < 4; number += 1) {
        await own.page.waitForTimeout(500);
        if (!await own.page.locator('[data-autosave-banner]').isVisible()) { break; }
        const shown = await left(own.page);
        await own.page.click('[data-autosave-discard]'); await own.page.waitForTimeout(300);
        const after = await left(own.page);
        seen.push([shown[0], ...shown[1]].filter((text) => ![after[0], ...after[1]].includes(text)).join(' + '));
      }
      same([seen.slice().sort(), await left(own.page)], [['Going on there.', 'The first tab.\n\nLonger.', 'The second tab.'], ['', []]], name + ': each of three texts is offered, one after another');
      // The last words of a text are in this browser alone.
      await own.page.goto('about:blank'); await open(url, own.page); await open(url, other.page);
      await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Saved there again, for the ' + name + '.'); await save('.publish-main-button', other.page); await other.page.goto('about:blank');
      await mode('markdown', own.page); await own.page.fill('#body_markdown', 'First words.'); await state(own.page, 'Autosaved to server');
      const none = (route) => route.request().method() === 'POST' ? route.abort() : route.fallback();
      await own.context.route('**/admin/autosave.php', none);
      await own.page.fill('#body_markdown', 'First words.\n\nLast words.'); await state(own.page, 'Local backup kept');
      await own.page.goto('about:blank'); await own.context.unroute('**/admin/autosave.php', none);
      await open(url, own.page); await own.page.locator('[data-autosave-restore]').waitFor(); await own.page.click('[data-autosave-restore]');
      same(await read(own.page), 'First words.\n\nLast words.', name + ': the last words are offered, though the server has none of them');
      await save('.publish-main-button', own.page); await own.page.waitForTimeout(1000);
      same(await left(own.page), ['', []], name + ': saved, none of its copies is left');
      await own.page.goto('about:blank');
    }
    // New Page: a save of it is refused, and the text goes on.
    await open('/admin/page-new.php', own.page); await mode('markdown', own.page);
    await own.page.fill('#body_markdown', 'A new Page.\n\nIts start.'); await own.page.locator('[data-editor-save-state]', {hasText: 'Autosaved to server'}).waitFor();
    await own.page.context().route('**/admin/autosave.php', (route) => route.request().method() === 'POST' && route.request().postData().includes('Its end.') && !route.request().postData().includes('\r\ndelete\r\n') ? route.abort() : route.fallback());
    await own.page.fill('#body_markdown', 'A new Page.\n\nIts start.\n\nIts end.'); await own.page.locator('[data-editor-save-state]', {hasText: 'Local backup kept'}).waitFor();
    await own.page.goto('about:blank'); await open('/admin/page-new.php', own.page); await own.page.locator('[data-autosave-restore]').waitFor();
    const [text, kept] = [await banner(own.page), await left(own.page)];
    await own.page.click('[data-autosave-discard]'); await own.page.waitForTimeout(500);
    same([kept, text.includes('another text'), await own.page.locator('[data-autosave-banner]').isVisible(), await left(own.page)], [['A new Page.\n\nIts start.', ['A new Page.\n\nIts start.\n\nIts end.']], false, false, ['', []]], 'New Page: an earlier state of one text is no other text, and one Discard takes both');
    await own.context.close(); await other.context.close();
  });

  await step('A browser whose clock is fast', async () => {
    const own = await newContext(); const other = await newContext();
    for (const {context: at} of [own, other]) { await at.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); }); }
    await own.context.addInitScript(() => {
      const Clock = Date;
      window.Date = class extends Clock {
        constructor(...given) { if (given.length) { super(...given); } else { super(Clock.now() + 60000); } }
        static now() { return Clock.now() + 60000; }
      };
    });
    const state = (on, text) => on.locator('[data-editor-save-state]', {hasText: text}).waitFor();
    const none = (route) => route.request().method() === 'POST' && !route.request().postData().includes('\r\ncheck\r\n') ? route.abort() : route.fallback();
    for (const [name, script] of [['post', 'edit'], ['Page', 'page-edit']]) {
      const url = '/admin/' + script + '.php?id=' + ids[name === 'post' ? 'autosaved' : 'autosavedPage'];
      for (const refused of [false, true]) {
        await open(url, own.page); await open(url, other.page);
        await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Saved there, ' + name + ', ' + refused + '.'); await save('.publish-main-button', other.page);
        await other.page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
        await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Going on there.'); await state(other.page, 'Autosaved to server');
        // It goes on autosaving while it is open, and would be the newest.
        await other.page.goto('about:blank');
        await own.context.route('**/admin/autosave.php', none);
        await mode('markdown', own.page);
        if (refused) {
          // Its form comes back.
          await own.page.fill('#body_markdown', 'First words here.'); await save('.publish-main-button', own.page);
          await own.page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await own.page.waitForTimeout(500);
        }
        await own.page.fill('#body_markdown', 'First words here. More.'); await state(own.page, 'Local backup kept');
        await own.context.unroute('**/admin/autosave.php', none);
        await own.page.fill('#body_markdown', 'First words here. More. The last.'); await state(own.page, 'Your text is kept in this browser only.');
        await own.page.goto('about:blank');
        await open(url, own.page); await own.page.locator('[data-autosave-restore]').waitFor(); await own.page.click('[data-autosave-restore]');
        same(await read(own.page), 'First words here. More. The last.', name + ': the last words come first' + (refused ? ', also after a refused save' : ''));
        await save('.publish-main-button', own.page); await own.page.waitForTimeout(1000); await own.page.goto('about:blank');
      }
    }
    await own.context.close(); await other.context.close();
  });

  await step('One editor whose post changes elsewhere', async () => {
    const own = await newContext();
    await own.context.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); });
    const other = await newContext();
    for (const [name, script] of [['post', 'edit'], ['Page', 'page-edit']]) {
      const url = '/admin/' + script + '.php?id=' + ids[name === 'post' ? 'autosaved' : 'autosavedPage'];
      const state = (text) => own.page.locator('[data-editor-save-state]', {hasText: text}).waitFor();
      const act = (action) => other.page.evaluate(async ([to, id]) => {
        const data = new URLSearchParams({csrf_token: document.querySelector('input[name=csrf_token]').value, post_id: id});
        return (await fetch(to, {method: 'POST', body: data})).ok;
      }, ['/admin/' + (name === 'post' ? '' : 'page-') + action + '.php', String(url.split('=')[1])]);
      for (const saves of [false, true]) {
        // It goes out, as at its time, or another browser saves it.
        await open(url, own.page); await open(url, other.page);
        await mode('markdown', own.page); await own.page.fill('#body_markdown', 'First part.'); await state('Autosaved to server');
        if (saves) {
          await mode('markdown', other.page); await other.page.fill('#body_markdown', 'A small fix.'); await save('.publish-main-button', other.page);
        } else {
          await act('publish');
        }
        // With a line break, which a form sends as two characters.
        const last = 'First part.\n\nSecond part.' + (saves ? '\n\nThe end.' : '');
        await own.page.fill('#body_markdown', 'First part.\n\nSecond part.');
        await state('This ' + name + ' changed elsewhere since you opened it.');
        if (saves) { await save('.publish-main-button', own.page); await own.page.fill('#body_markdown', last); }
        await own.page.waitForTimeout(2500);
        await own.page.goto('about:blank'); await open(url, own.page); await own.page.locator('[data-autosave-restore]').waitFor();
        const seen = await banner(own.page);
        await own.page.click('[data-autosave-restore]');
        same([await read(own.page), seen.startsWith('Autosave found a newer server copy.'), seen.includes('another text')], [last, true, false], name + ': ' + (saves ? 'its save refused and typed on' : 'it went out meanwhile, and typed on') + ', the last text is offered, and no other');
        // The server has it too, for another browser.
        same((await left(own.page))[0], last, name + ': the server keeps that text');
        await own.page.waitForTimeout(1500);
        await own.page.goto('about:blank'); await open(url, own.page); await own.page.locator('[data-autosave-restore]').waitFor();
        const again = await banner(own.page);
        await own.page.click('[data-autosave-restore]');
        same([await read(own.page), again.includes('another text')], [last, false], name + ': restored, kept and opened again, it is offered as one text');
        await save('.publish-main-button', own.page);
        await own.page.goto('about:blank'); await open(url, own.page); await own.page.waitForTimeout(500);
        same([await read(own.page), await own.page.locator('[data-autosave-banner]').isVisible(), ...await left(own.page)], [last + '\n', false, '', []], name + ': saved, it is what is stored, and no copy is left');
        await act('unpublish');
        await own.page.goto('about:blank'); await other.page.goto(base + '/admin/');
      }
    }
    await own.context.close(); await other.context.close();
  });

  // Work 94: Discard takes the copy the banner shows. One that another editor
  // kept in its place since stays, and is offered.
  await step('Discard, and a newer copy by then', async () => {
    const own = await newContext(); const other = await newContext();
    for (const {context: at} of [own, other]) { await at.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); }); }
    const state = (on, text) => on.locator('[data-editor-save-state]', {hasText: text}).waitFor();
    const offers = async (on) => { await on.locator('[data-autosave-discard]').waitFor(); await on.waitForTimeout(300); };
    const discard = async () => { await own.page.click('[data-autosave-discard]'); await own.page.waitForTimeout(700); return [await own.page.locator('[data-autosave-banner]').isVisible(), (await left(own.page))[0]]; };
    for (const [name, script] of [['post', 'edit'], ['Page', 'page-edit']]) {
      const url = '/admin/' + script + '.php?id=' + ids[name === 'post' ? 'typedon' : 'typedonPage'];
      // The desk is offered its own text. The phone takes that one up, and goes on.
      await open(url, own.page); await mode('markdown', own.page); await own.page.fill('#body_markdown', 'From the desk.'); await state(own.page, 'Autosaved to server');
      await own.page.goto('about:blank'); await open(url, own.page); await offers(own.page);
      await open(url, other.page); await offers(other.page); await other.page.click('[data-autosave-restore]'); await mode('markdown', other.page);
      await other.page.fill('#body_markdown', 'From the desk.\n\nAnd from the phone, much more.'); await other.page.waitForTimeout(1500); await other.page.goto('about:blank');
      same(await discard(), [true, 'From the desk.\n\nAnd from the phone, much more.'], name + ': Discard leaves the text the phone has kept since, and offers it');
      await own.page.click('[data-autosave-restore]');
      same(await read(own.page), 'From the desk.\n\nAnd from the phone, much more.', name + ': Restore brings that one back');
      await own.page.waitForTimeout(1500);
      // An editor left open keeps its text again and again: it is the same text.
      await own.page.goto('about:blank'); await open(url, own.page); await offers(own.page);
      await open(url, other.page); await offers(other.page); await other.page.click('[data-autosave-restore]'); await other.page.waitForTimeout(2500); await other.page.goto('about:blank');
      same(await discard(), [false, ''], name + ': the same text kept once more goes with one press');
      // Typed on beside the banner, this editor's own text is no other's.
      await open(url, other.page); await mode('markdown', other.page); await other.page.fill('#body_markdown', 'From the phone.'); await state(other.page, 'Autosaved to server'); await other.page.goto('about:blank');
      await own.page.goto('about:blank'); await open(url, own.page); await offers(own.page);
      await mode('markdown', own.page); await own.page.fill('#body_markdown', 'Typed here meanwhile.'); await state(own.page, 'Autosaved to server'); await own.page.waitForTimeout(1200);
      same([...await discard(), await field('#body_markdown', own.page), /Not saved|Autosav/.test(await own.page.textContent('[data-editor-save-state]'))], [false, 'Typed here meanwhile.', 'Typed here meanwhile.', true], name + ': what was typed here meanwhile stays, and is not offered to itself');
      // In the browser's own storage too, where another tab keeps a newer one.
      await own.page.fill('#body_markdown', 'Kept once more.'); await own.page.waitForTimeout(1500); await own.page.goto('about:blank'); await open(url, own.page); await offers(own.page); await own.page.click('[data-autosave-discard]'); await own.page.waitForTimeout(500);
      const put = (text, minutes) => own.page.evaluate(([text, minutes]) => {
        const form = document.querySelector('#stream-editor-form');
        localStorage.setItem(form.elements.autosave_key.value, JSON.stringify({markdown: text, title: '', slug: '', editor: text.length + 'abc', postCreated: form.getAttribute('data-editor-post-created'), savedAt: new Date(Date.now() + minutes * 60000).toISOString()}));
      }, [text, minutes]);
      await put('A text of one tab.', 1); await own.page.goto('about:blank'); await open(url, own.page); await offers(own.page);
      await put('A longer text of another tab.', 2); await own.page.click('[data-autosave-discard]'); await own.page.waitForTimeout(500);
      const kept = (await left(own.page))[1]; await own.page.click('[data-autosave-restore]');
      same([kept, await read(own.page)], [['A longer text of another tab.'], 'A longer text of another tab.'], name + ': the same in this browser, when another tab has kept a newer one');
      await own.page.waitForTimeout(1500); await own.page.goto('about:blank'); await open(url, own.page); await offers(own.page); await own.page.click('[data-autosave-discard]'); await own.page.waitForTimeout(500);
      same(await left(own.page), ['', []], name + ': and nothing is left in the end');
      await own.page.goto('about:blank');
    }
    await own.context.close(); await other.context.close();
  });

  // Work 94: what is typed after a refused save, and kept, is offered when the
  // form is opened again, and nothing writes over it until the owner has chosen.
  await step('Typed on after a refused save', async () => {
    const own = await newContext(); const other = await newContext();
    await own.context.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); });
    const state = (text) => own.page.locator('[data-editor-save-state]', {hasText: text}).waitFor();
    const again = async () => { const url = own.page.url().slice(base.length); await own.page.goto('about:blank'); await open(url, own.page); await mode('markdown', own.page); };
    const offered = async (inBrowser) => { await own.page.locator('[data-autosave-restore]').waitFor(); return (await banner(own.page)).startsWith((inBrowser ? 'Autosave found a local browser backup. This backup only exists in this browser.' : 'Autosave found a newer server copy. This server copy follows your account.') + ' It has what you typed after the save that was refused.'); };
    // Each is refused in its way: over a version saved elsewhere, and a Page
    // and New Page without a title.
    // Over a version saved elsewhere, this browser keeps the text as well.
    for (const [name, url, inBrowser, refuse] of [
      ['A post that changed elsewhere', '/admin/edit.php?id=' + ids.typedon, true, async () => { await open('/admin/edit.php?id=' + ids.typedon, other.page); await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Saved elsewhere.'); await save('.publish-main-button', other.page); }],
      ['A Page whose title is gone', '/admin/page-edit.php?id=' + ids.typedonPage, false, () => own.page.fill('#page_title', '')],
      ['New Page without a title', '/admin/page-new.php', false, () => null],
    ]) {
      await open(url, own.page); await refuse(); await mode('markdown', own.page);
      await own.page.fill('#body_markdown', 'What was sent.'); await save('.publish-main-button', own.page);
      same([/[?&]typed=[0-9a-f]{16}$/.test(own.page.url()), await field('#body_markdown', own.page)], [true, 'What was sent.'], name + ': the save is refused, and its form comes back');
      const longer = 'What was sent.\n\nAnd a paragraph after it.';
      await own.page.fill('#body_markdown', longer); await state('Autosaved to server');
      await again();
      same([await offered(), await field('#body_markdown', own.page)], [true, 'What was sent.'], name + ': opened again it has what was sent, and what was typed after that is offered');
      await own.page.waitForTimeout(2500);
      same([(await left(own.page))[0], await own.page.textContent('[data-editor-save-state]')], [longer, 'Not saved. Your changes are here.'], name + ': until the owner chooses, nothing is written over it');
      await own.page.click('[data-autosave-restore]');
      same(await field('#body_markdown', own.page), longer, name + ': Restore brings it back');
      await own.page.fill('#body_markdown', longer + ' More.'); await state('Autosaved to server'); await own.page.waitForTimeout(1200);
      // The server can't be asked what it keeps.
      const none = (route) => route.request().method() === 'GET' ? route.abort() : route.fallback();
      await own.context.route('**/admin/autosave.php*', none);
      await again(); await own.page.waitForTimeout(2500);
      const seen = await own.page.locator('[data-autosave-banner]').isVisible();
      await own.context.unroute('**/admin/autosave.php*', none);
      same([seen, await offered(inBrowser), (await left(own.page))[0]], [inBrowser, true, longer + ' More.'], name + ': while the server can\'t say what it keeps, nothing is written there, and it is asked again');
      // Discarded, the text that was sent is kept as before.
      await own.page.click('[data-autosave-discard]'); await state('Not saved. Your changes are here.'); await state('Autosaved to server');
      same([(await left(own.page))[0], await field('#body_markdown', own.page)], ['What was sent.', 'What was sent.'], name + ': discarded, the text that was sent stays, and is autosaved');
      // Kept in this browser alone, by a clock that is an hour slow.
      const failed = (route) => route.abort();
      await own.context.route('**/admin/autosave.php*', failed);
      await again(); await own.page.evaluate(() => { const now = Date.now; Date.now = () => now() - 3600000; });
      await own.page.fill('#body_markdown', 'What was sent, and typed on offline.'); await state('Local backup kept');
      await own.context.unroute('**/admin/autosave.php*', failed);
      await again(); await own.page.locator('[data-autosave-restore]').waitFor(); await own.page.waitForTimeout(1500);
      same([(await banner(own.page)).startsWith('Autosave found a local browser backup.'), (await left(own.page))[1].includes('What was sent, and typed on offline.')], [true, true], name + ': what this browser alone kept is offered too, by a slow clock as well');
      // The text that was sent is sent again as it is, and refused again.
      if (!inBrowser) {
        await save('.publish-main-button', own.page); await own.page.locator('[data-autosave-restore]').waitFor(); await own.page.waitForTimeout(1500);
        same((await left(own.page))[1].includes('What was sent, and typed on offline.'), true, name + ': and it is still when the text that was sent is sent once more');
      }
      await own.page.click('[data-autosave-restore]');
      same(await read(own.page), 'What was sent, and typed on offline.', name + ': Restore brings it back too');
      // Typed on, the hold ends as in any editor.
      // The text that was restored can be on its way to the server still.
      await own.page.fill('#body_markdown', 'The last word.');
      let last = ''; for (let tries = 0; tries < 20 && last !== 'The last word.'; tries += 1) { await own.page.waitForTimeout(500); last = (await left(own.page))[0]; }
      same(last, 'The last word.', name + ': and what is typed is autosaved');
      await own.page.goto('about:blank');
    }
    await own.context.close(); await other.context.close();
  });

  // Work 95: an editor that nobody typed in since its last autosave sends
  // nothing, and none writes over a text another editor has kept since.
  await step('One text on two devices', async () => {
    const own = await newContext(); const other = await newContext();
    for (const {context: at} of [own, other]) { await at.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); }); }
    const [desk, phone] = [own.page, other.page];
    const state = (on, text) => on.locator('[data-editor-save-state]', {hasText: text}).waitFor();
    // A copy from the second after a save is none that was typed since: an editor
    // autosaves after 30 seconds, and here after one.
    const saved = async (on) => { await save('.publish-main-button', on); await on.waitForTimeout(2300); };
    const offers = async (on) => { await on.locator('[data-autosave-discard]').waitFor(); await on.waitForTimeout(300); };
    let sent = 0;
    desk.on('request', (request) => { if (request.method() === 'POST' && request.url().includes('/admin/autosave.php') && String(request.postData()).includes('\r\nsave\r\n')) { sent += 1; } });
    const back = async (on) => { await on.waitForTimeout(5000); await on.evaluate(() => window.dispatchEvent(new Event('focus'))); await on.waitForTimeout(700); };
    for (const [name, script] of [['post', 'edit'], ['Page', 'page-edit']]) {
      const url = '/admin/' + script + '.php?id=' + ids[name === 'post' ? 'devices' : 'devicesPage'];
      await open(url, desk); await mode('markdown', desk); await desk.fill('#body_markdown', 'A few words from the desk.'); await state(desk, 'Autosaved to server');
      await open(url, phone); await offers(phone); await phone.click('[data-autosave-restore]'); await mode('markdown', phone);
      await phone.fill('#body_markdown', 'A whole evening on the phone.'); await phone.waitForTimeout(1800);
      const before = sent; await desk.waitForTimeout(3500);
      same([sent - before, await left(desk)], [0, ['A whole evening on the phone.', ['A few words from the desk.']]], name + ': the editor that was left sends nothing, the text of the phone stays on the server, and its own in its browser');
      await back(desk);
      same([(await banner(desk)).startsWith('Autosave found a newer server copy. This server copy follows your account. You can restore it, or discard it and keep the text shown here.'), await field('#body_markdown', desk)], [true, 'A few words from the desk.'], name + ': back at the desk, that text is offered, and its own is there still');
      // Typed on without a choice.
      await desk.fill('#body_markdown', 'More words from the desk.'); await state(desk, 'A text of this ' + name + ' was kept elsewhere since you opened it. Your text is kept in this browser only, until you restore or discard that one.');
      same(await left(desk), ['A whole evening on the phone.', ['More words from the desk.']], name + ': typed on, it doesn\'t write over it, and this browser keeps what was typed');
      await desk.click('[data-autosave-restore]');
      same([await field('#body_markdown', desk), /^Restored server autosave from [^.]+M\. What was here is kept in this browser\.$/.test(await desk.textContent('[data-editor-save-state]'))], ['A whole evening on the phone.', true], name + ': restored, it takes the place of what was typed, which this browser keeps');
      await saved(desk);
      await open(url, desk); await offers(desk);
      same([await field('#body_markdown', desk), (await banner(desk)).startsWith('Autosave found a local browser backup.')], ['A whole evening on the phone.\n', true], name + ': and offers once the other one is saved');
      await desk.click('[data-autosave-restore]');
      same(await field('#body_markdown', desk), 'More words from the desk.', name + ': it comes back whole');
      // Discarded, the other one makes room for it.
      await state(desk, 'Autosaved to server'); await desk.goto('about:blank');
      await open(url, phone); await open(url, desk); await offers(desk); await desk.click('[data-autosave-restore]'); await mode('markdown', desk);
      await offers(phone); await phone.click('[data-autosave-discard]'); await mode('markdown', phone); await phone.fill('#body_markdown', 'The phone again.'); await state(phone, 'Autosaved to server');
      await desk.fill('#body_markdown', 'The desk again.'); await state(desk, 'was kept elsewhere since you opened it'); await desk.click('[data-autosave-discard]'); await state(desk, 'Autosaved to server'); await desk.waitForTimeout(1200);
      same([(await left(desk))[0], await desk.locator('[data-autosave-banner]').isVisible(), await field('#body_markdown', desk)], ['The desk again.', false, 'The desk again.'], name + ': discarded there, the text typed beside it is kept in its place');
      // An offer that stood there before anything was typed says so too.
      const third = await own.context.newPage(); third.setDefaultTimeout(15000); third.on('dialog', (dialog) => dialog.accept()); await open(url, third); await offers(third); await third.click('[data-autosave-discard]'); await third.waitForTimeout(300);
      await phone.fill('#body_markdown', 'The phone, late.'); await state(phone, 'Autosaved to server'); await back(third); const first = await banner(third);
      await mode('markdown', third); await third.fill('#body_markdown', 'Typed since.'); await state(third, 'was kept elsewhere since you opened it');
      same([first.includes('You can restore it or keep the saved version.'), (await banner(third)).includes('You can restore it, or discard it and keep the text shown here.')], [true, true], name + ': an offer says that what was typed since stays');
      await third.click('[data-autosave-discard]'); await third.goto('about:blank'); await third.close(); await desk.reload(); await desk.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await mode('markdown', desk); await desk.waitForTimeout(500); if (await desk.locator('[data-autosave-banner]').isVisible()) { await desk.click('[data-autosave-discard]'); } await desk.fill('#body_markdown', 'The desk again.'); await state(desk, 'Autosaved to server');
      // The phone, which hasn't seen it, saves its own.
      await phone.fill('#body_markdown', 'Saved on the phone.'); await saved(phone); await phone.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await offers(phone);
      same([(await banner(phone)).startsWith('Autosave found a newer server copy.') && (await banner(phone)).includes('It was written over an older version than the one saved now.'), (await left(phone))[0]], [true, 'The desk again.'], name + ': a save on the phone leaves it too, and offers it');
      // Reloaded, the desk has both: what is on the server, and what was in it.
      await phone.click('[data-autosave-discard]'); await phone.waitForTimeout(500); await mode('markdown', phone); await phone.fill('#body_markdown', 'The last from the phone.'); await phone.waitForTimeout(1800);
      await desk.reload(); await desk.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await offers(desk);
      const seen = [];
      for (let number = 0; number < 3 && await desk.locator('[data-autosave-banner]').isVisible(); number += 1) { await desk.click('[data-autosave-restore]'); seen.push(await field('#body_markdown', desk)); await desk.reload(); await desk.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await desk.waitForTimeout(700); if (number === 0) { await desk.click('[data-autosave-discard]'); await desk.waitForTimeout(500); } }
      same([...new Set(seen)].sort(), ['The desk again.', 'The last from the phone.'], name + ': after a reload the desk offers both, one after the other');
      const empty = async () => { for (const on of [desk, phone]) { await on.goto(base + '/admin/tools.php'); await on.evaluate(() => localStorage.clear()); await open(url, on); await on.waitForTimeout(500); if (await on.locator('[data-autosave-banner]').isVisible()) { await on.click('[data-autosave-discard]'); await on.waitForTimeout(500); } await on.goto('about:blank'); } };
      const begin = async (text) => { await empty(); await open(url, desk); await mode('markdown', desk); await desk.fill('#body_markdown', text); await state(desk, 'Autosaved to server'); await desk.waitForTimeout(1200); await open(url, phone); await offers(phone); };
      const none = (route) => route.request().method() === 'POST' ? route.abort() : route.fallback();
      // The phone is offered the text of the desk, goes on without it and saves.
      // That text goes to the server once more, and stands in nobody's way.
      await begin('Left at the desk.'); await mode('markdown', phone); await phone.fill('#body_markdown', 'Written on the phone instead.');
      const away = (route) => route.abort(); await desk.route('**/admin/autosave.php*', away); await saved(phone); await desk.unroute('**/admin/autosave.php*', away);
      await state(desk, 'This ' + name + ' changed elsewhere since you opened it.'); const twice = await left(desk);
      await mode('markdown', phone); await phone.fill('#body_markdown', 'Written on the phone, and on.'); await state(phone, 'Autosaved to server'); await state(desk, 'was kept elsewhere since you opened it');
      same([twice, await left(desk), await phone.locator('[data-autosave-banner]').isVisible()], [['Left at the desk.', ['Left at the desk.']], ['Written on the phone, and on.', ['Left at the desk.']], false], name + ': saved over on the phone, the text of the desk goes to the server once more, and gives way to what is typed on the phone');
      // So it does after each save there, and not once it is discarded.
      await desk.route('**/admin/autosave.php*', away); await saved(phone); await desk.unroute('**/admin/autosave.php*', away); await state(desk, 'This ' + name + ' changed elsewhere since you opened it.'); const thrice = (await left(desk))[0];
      await open(url, phone); await offers(phone); await phone.click('[data-autosave-discard]'); await phone.waitForTimeout(500); await phone.goto('about:blank');
      await state(desk, 'The server does not have your last autosave any more: it was saved over or discarded elsewhere. Your text is kept in this browser only.');
      const still = await left(desk); await desk.goto('about:blank'); await open(url, desk); await offers(desk); const again = await banner(desk); await desk.click('[data-autosave-restore]');
      same([thrice, still, again.startsWith('Autosave found a local browser backup.') && again.includes('It was written over an older version than the one saved now.'), await field('#body_markdown', desk)], ['Left at the desk.', ['', ['Left at the desk.']], true, 'Left at the desk.'], name + ': saved over again, it goes there again, and discarded there, it is kept in the browser of the desk, which says so and offers it');
      await saved(desk); await open(url, desk); await desk.waitForTimeout(600);
      same([await desk.locator('[data-autosave-banner]').isVisible(), (await left(desk))[1]], [false, []], name + ': and once it is saved, nothing of it is left');
      // Taken up on the phone, saved there, and written on: the desk has nothing of its own left.
      await begin('Begun at the desk.'); await phone.click('[data-autosave-restore]'); await saved(phone);
      await state(desk, 'This ' + name + ' was saved elsewhere since you opened it, with your text in it.'); const nothing = (await left(desk))[1]; await desk.goto('about:blank');
      await mode('markdown', phone); await phone.fill('#body_markdown', 'Ended on the phone.'); await saved(phone); await open(url, desk); await desk.waitForTimeout(700);
      same([nothing, await desk.locator('[data-autosave-banner]').isVisible(), await left(desk)], [[], false, ['', []]], name + ': taken up on the phone and saved there, a text is not offered at the desk again');
      // The rest is the same for a Page.
      if (name === 'post') {
        // Discarded on the phone, while the desk writes on.
        const noSave = (route) => route.request().method() === 'POST' && route.request().postData().includes('\r\nsave\r\n') ? route.abort() : route.fallback();
        await begin('One.'); await phone.route('**/admin/autosave.php', noSave); await mode('markdown', phone); await phone.fill('#body_markdown', 'From the phone.'); await desk.fill('#body_markdown', 'One. Two.'); await desk.waitForTimeout(2500); await desk.goto('about:blank');
        await phone.click('[data-autosave-discard]'); await phone.waitForTimeout(500); await phone.unroute('**/admin/autosave.php', noSave); await phone.fill('#body_markdown', 'From the phone, and on.'); await state(phone, 'was kept elsewhere since you opened it');
        same([(await left(phone))[0], await phone.locator('[data-autosave-banner]').isVisible()], ['One. Two.', true], name + ': discarded while its editor wrote on, what came since is offered, and stays until the owner has chosen');
        // Cut at the desk, and written on at the phone: the post has each word of it, and not the cut.
        await begin('Ended'); await mode('markdown', phone); await phone.fill('#body_markdown', 'Ended on the phone. And on.'); await saved(phone); await state(desk, 'This post changed elsewhere since you opened it.');
        same(await left(desk), ['Ended', ['Ended']], 'post: a text that was only cut is kept as any other');
        // One device, reloaded with more than its last autosave has.
        await empty(); await open(url, desk); await mode('markdown', desk); await desk.fill('#body_markdown', 'First.'); await state(desk, 'Autosaved to server'); await desk.waitForTimeout(1200);
        await desk.route('**/admin/autosave.php', none); await desk.fill('#body_markdown', 'First. Second.'); await state(desk, 'Autosave failed'); await desk.unroute('**/admin/autosave.php', none);
        await desk.reload(); await desk.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await offers(desk); await desk.click('[data-autosave-restore]'); await mode('markdown', desk); await desk.fill('#body_markdown', 'First. Second. Third.'); await state(desk, 'Autosaved to server');
        same([(await left(desk))[0], await desk.locator('[data-autosave-banner]').isVisible()], ['First. Second. Third.', false], name + ': reloaded and restored, an editor goes on autosaving over its own last one');
        // Typed on the phone last, and not autosaved before the desk's was.
        await empty(); await open(url, desk); await open(url, phone); await mode('markdown', phone); await mode('markdown', desk);
        await phone.route('**/admin/autosave.php', none); await desk.fill('#body_markdown', 'Typed at the desk.'); await state(desk, 'Autosaved to server'); await desk.waitForTimeout(1200); await desk.goto('about:blank');
        await phone.fill('#body_markdown', 'Typed on the phone, later.'); await state(phone, 'Autosave failed'); await phone.unroute('**/admin/autosave.php', none); await state(phone, 'was kept elsewhere since you opened it'); await phone.goto('about:blank');
        await open(url, phone); await offers(phone); const first2 = await banner(phone); await phone.click('[data-autosave-restore]'); await mode('markdown', phone); const restored = await field('#body_markdown', phone);
        await phone.fill('#body_markdown', 'Typed on the phone, and on.'); await state(phone, 'was kept elsewhere since you opened it');
        const both = await left(phone);
        same([first2.includes('discard it to see another text of this ' + name), restored, both[0], both[1].includes('Typed on the phone, and on.'), (await banner(phone)).startsWith('Autosave found a newer server copy.')], [true, 'Typed on the phone, later.', 'Typed at the desk.', true, true], name + ': of two texts the one typed last is offered first, and what is typed on in it doesn\'t write over the other one');
      }
      // What is offered until the owner chooses doesn't go on to the Page.
      await empty();
    }
    await own.context.close(); await other.context.close();
  });

  // Work 95: Back shows the editor as it was left, also the Visual pane, which
  // the browser does not put back, and nothing is written over what was typed.
  await step('Back to the editor', async () => {
    const own = await newContext(); const other = await newContext(); const off = await newContext();
    await own.context.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); });
    // Where the site's autosave is off.
    await off.context.route(/\/admin\/(edit|page-edit|page-new)\.php/, async (route) => {
      if (route.request().method() !== 'GET') { await route.fallback(); return; }
      const response = await route.fetch(); await route.fulfill({response, body: (await response.text()).replace('data-autosave-enabled="1"', 'data-autosave-enabled="0"')});
    });
    let on = own.page; const state = (text) => on.locator('[data-editor-save-state]', {hasText: text}).waitFor();
    const ready = async () => { await on.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await on.waitForTimeout(400); };
    const back = async () => { await on.goto(base + '/admin/tools.php'); await on.goBack(); await ready(); };
    const shown = async () => [(await on.innerText('#visual-editor')).trim(), (await on.inputValue('#body_markdown')).trim(), await on.locator('[data-autosave-banner]').isVisible(), await on.textContent('[data-editor-save-state]')];
    const type = async (text) => { await on.click('#visual-editor'); await on.keyboard.press('Control+End'); await on.keyboard.type(text); };
    for (const [name, script, title] of [['post', 'edit', '#stream_title'], ['Page', 'page-edit', '#page_title']]) {
      const url = '/admin/' + script + '.php?id=' + ids[name === 'post' ? 'backed' : 'backedPage'];
      const here = (text) => [text, text, false, 'Not saved. Your changes are here.'];
      // Before any autosave: these two do it every half minute, and never.
      for (const [when, at] of [['before any autosave', other.page], ['where autosave is off', off.page]]) {
        on = at; await open(url, on); await mode('visual', on); await type(' And what I typed.'); await on.fill(title, 'A title of my own');
        await back();
        same([...await shown(), await field(title, on), (await left(on))[0]], [...here('Some text. And what I typed.'), 'A title of my own', ''], name + ': what was typed in the Visual pane is there after Back, ' + when);
        if (at === other.page) { await on.goto('about:blank'); } else { await on.goto(base + '/admin/tools.php'); }
      }
      on = own.page; await open(url, on); await mode('visual', on); await type(' And what I typed.'); await back(); await type(' And on.'); await state('Autosaved to server'); await on.waitForTimeout(1500);
      same((await left(on))[0].trim(), 'Some text. And what I typed. And on.', name + ': and is autosaved with what is typed after it');
      // More than the autosave has.
      const none = (route) => route.request().method() === 'POST' ? route.abort() : route.fallback();
      await own.context.route('**/admin/autosave.php', none);
      await type(' And more.'); await back();
      same(await shown(), here('Some text. And what I typed. And on. And more.'), name + ': after an autosave too, with what was typed since');
      await on.goto(base + '/admin/tools.php'); await on.goBack(); await ready(); await on.goBack(); await on.goForward(); await ready();
      same(await shown(), here('Some text. And what I typed. And on. And more.'), name + ': also when it is left again, and with Forward');
      await mode('markdown', on); await on.fill('#body_markdown', 'In the Markdown box.'); await back(); 
      same([await shown(), await on.getAttribute('[data-bonumark-editor]', 'data-current-mode')], [here('In the Markdown box.'), 'markdown'], name + ': typed in the Markdown box, both have it');
      // A reload offers it, as an autosave.
      await on.reload(); await ready();
      const offered = [await banner(on), (await on.inputValue('#body_markdown')).trim()];
      same([offered[0].startsWith('Autosave found a local browser backup.'), offered[1]], [true, 'Some text.'], name + ': after a reload it is offered');
      await on.click('[data-autosave-restore]');
      same(await read(on), 'In the Markdown box.', name + ': and Restore brings it back');
      await own.context.unroute('**/admin/autosave.php', none);
      // The post was saved elsewhere meanwhile.
      await on.goto(base + '/admin/tools.php');
      await open(url, other.page); await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Saved elsewhere.'); await save('.publish-main-button', other.page); await other.page.goto('about:blank');
      await on.goBack(); await ready();
      same([(await shown()).slice(0, 3), (await banner(on)).includes('It was written over an older version than the one saved now.')], [['Saved elsewhere.', 'Saved elsewhere.', true], true], name + ': saved elsewhere since, Back shows the stored text and offers what was typed');
      // Also where autosave is off, in a tab that was left with the same words before.
      on = off.page; await on.goBack(); await ready(); await back();
      const kept = await shown(); await type(' Typed past it.'); await back(); const past = await shown(); await on.click('[data-autosave-restore]');
      same([kept.slice(0, 3), past, (await field('#body_markdown', on)).trim()], [['Saved elsewhere.', 'Saved elsewhere.', true], ['Saved elsewhere. Typed past it.', 'Saved elsewhere. Typed past it.', true, 'Not saved. Your changes are here.'], 'Some text. And what I typed.'], name + ': also where autosave is off, until the owner has chosen, and beside what is typed past the offer');
      await on.goto(base + '/admin/tools.php'); await open(url, on); await ready(); const aside = await shown(); await on.click('[data-autosave-restore]');
      same([aside.slice(0, 3), (await field('#body_markdown', on)).trim()], [['Saved elsewhere.', 'Saved elsewhere.', true], 'Saved elsewhere. Typed past it.'], name + ': and what the one restored took the place of is offered when the editor opens again');
      await on.goto('about:blank'); on = own.page;
      await on.click('[data-autosave-discard]'); await on.waitForTimeout(500); await back();
      same((await shown()).slice(0, 3), ['Saved elsewhere.', 'Saved elsewhere.', false], name + ': once it is discarded, it does not come back');
      // A save that went through, and one that was refused.
      await mode('visual', on); await type(' Saved here.'); await save('.publish-main-button', on); await ready(); await on.goBack(); await ready();
      same((await shown()).slice(0, 3), ['Saved elsewhere. Saved here.', 'Saved elsewhere. Saved here.', false], name + ': after a save, Back shows what is stored');
      // The browser still has the fields of that page, with a text that is older by now.
      await on.goForward(); await ready(); await type(' And again.'); await save('.publish-main-button', on); await ready(); await on.goBack(); await ready(); await on.goBack(); await ready(); await on.waitForTimeout(1300);
      same([await shown(), (await left(on))[0]], [['Saved elsewhere. Saved here. And again.', 'Saved elsewhere. Saved here. And again.', false, 'Autosave ready. No unsaved changes.'], ''], name + ': and so it does further back, where nothing was left unsaved');
      await open(url, on); await on.fill(title, ''); await type(' Refused.');
      if (name === 'Page') {
        await save('.publish-main-button', on); await ready();
        same([/typed=/.test(on.url()), (await shown())[0]], [true, 'Saved elsewhere. Saved here. And again. Refused.'], name + ': a refused save comes back with what was sent');
        await type(' And after it.'); await back();
        same([/typed=/.test(on.url()), await shown()], [true, here('Saved elsewhere. Saved here. And again. Refused. And after it.')], name + ': and Back to it with what was typed after it');
      }
      await on.goto('about:blank');
    }
    // Autosaved by hand here, so that a page can be left before its next autosave.
    const hand = await newContext(); await hand.context.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => { if (time === 30000) { window.autosaveNow = run; return 0; } return every(run, time); }; });
    on = hand.page; const post = '/admin/edit.php?id=' + ids.backed; await open(post, on); await mode('visual', on); await type(' Autosaved.'); await on.evaluate(() => window.autosaveNow()); await state('Autosaved to server'); await on.waitForTimeout(1200); await type(' The last sentence.');
    await on.goto(base + '/admin/tools.php'); await open(post, on); await on.locator('[data-autosave-restore]').waitFor(); await on.click('[data-autosave-restore]'); const without = (await shown())[0]; await on.goBack(); await on.goBack(); await ready();
    same([without.endsWith(' Autosaved.'), (await shown())[0].endsWith(' Autosaved. The last sentence.'), (await shown())[3]], [true, true, 'Not saved. Your changes are here.'], 'Its last autosave restored on another page of the tab, Back shows what was typed after it');
    // Sent, and lost on its way, before another device saved.
    const gone = (route) => route.request().method() === 'POST' && route.request().isNavigationRequest() ? route.fulfill({status: 502, contentType: 'text/html', body: 'Bad gateway'}) : route.fallback();
    await mode('markdown', on); await on.fill('#body_markdown', 'Sent, and lost.'); await hand.context.route('**/admin/edit.php*', gone); await save('.publish-main-button', on); await hand.context.unroute('**/admin/edit.php*', gone); await on.waitForTimeout(2200);
    await open(post, other.page); await mode('markdown', other.page); await other.page.fill('#body_markdown', 'Saved elsewhere since.'); await save('.publish-main-button', other.page); await other.page.goto('about:blank'); await on.goBack(); await ready();
    const lostOne = await shown(); await on.click('[data-autosave-restore]'); same([lostOne.slice(0, 3), (await shown())[1]], [['Saved elsewhere since.', 'Saved elsewhere since.', true], 'Sent, and lost.'], 'A text whose save never arrived is offered after Back, also where another device has saved since');
    // More pages are left than the tab keeps the words of: the browser has the first one's.
    await on.goto(base + '/admin/tools.php'); await on.evaluate(() => { localStorage.clear(); sessionStorage.clear(); }); await open(post, on); await mode('markdown', on); await on.fill('#body_markdown', 'Left first.');
    const others = [ids.code, ids.paste, ids.intent, ids.other, ids.copies, ids.typedon]; for (const id of others) { await open('/admin/edit.php?id=' + id, on); await mode('markdown', on); await on.fill('#body_markdown', 'Left as well.'); }
    for (const id of others) { await on.goBack(); } await ready();
    same([(await shown())[1], (await shown())[3], await on.evaluate(() => Object.values(sessionStorage).filter((kept) => kept.includes('Left')).length <= 5)], ['Left first.', 'Not saved. Your changes are here.', true], 'Left before five others in one tab, a text is there after Back too');
    await hand.context.close(); on = own.page;
    // New Page: left, it is there again; made, it is not.
    await open('/admin/page-new.php', on); await on.fill('#page_title', 'A new one'); await mode('visual', on); await type('Its first words.'); await back();
    same([(await shown()).slice(0, 2), await field('#page_title', on), await field('#page_slug', on)], [['Its first words.', 'Its first words.'], 'A new one', 'a-new-one'], 'New Page: what was typed is there after Back');
    await on.click('#page_title'); await on.keyboard.press('End'); await on.keyboard.type(' too');
    same(await field('#page_slug', on), 'a-new-one-too', 'New Page: and its Slug still follows the title');
    await save('.publish-main-button', on); await ready(); await on.goBack(); await ready();
    same([await shown(), await field('#page_title', on)], [['', '', false, 'Autosave ready. No unsaved changes.'], ''], 'New Page: once the Page is made, Back shows an empty one');
    // Sent where autosave is off, so that no copy was kept, and lost on its way.
    on = off.page; await open('/admin/page-new.php', on); await on.fill('#page_title', 'Lost on its way'); await mode('visual', on); await type('Sent once.');
    const lost = (route) => route.request().method() === 'POST' ? route.fulfill({status: 502, contentType: 'text/html', body: 'Bad gateway'}) : route.fallback();
    await off.context.route('**/admin/page-new.php', lost); await save('.publish-main-button', on); await off.context.unroute('**/admin/page-new.php', lost); await on.goBack(); await ready();
    const sentOnce = await shown(); await on.click('[data-autosave-restore]');
    same([sentOnce.slice(0, 3), (await shown())[0], await field('#page_title', on)], [['', '', true], 'Sent once.', 'Lost on its way'], 'New Page: a text whose save never arrived is offered after Back, also where autosave is off');
    await save('.publish-main-button', on); await ready(); await on.goBack(); await ready();
    same([(await shown()).slice(0, 3), await field('#page_title', on)], [['', '', false], ''], 'New Page: and once it is saved, Back offers nothing');
    await own.context.close(); await other.context.close(); await off.context.close();
  });

  await step('A refused save', async () => {
    await open('/admin/page-new.php'); await mode('markdown'); await page.fill('#body_markdown', 'A long new Page.');
    await page.evaluate(() => { document.querySelector('#page_description').value = 'Typed.'; });
    await save();
    same([await notices(), await field('#body_markdown'), await field('#page_description')], ['!Needs attentionPage title is required.', 'A long new Page.', 'Typed.'], 'New Page without a title comes back with the text and the description');
    await page.fill('#page_title', 'Now It Has One'); await save();
    same([/page-edit\.php\?id=\d+$/.test(page.url()), await field('#page_slug'), await read()], [true, 'now-it-has-one', 'A long new Page.\n'], 'and is created with a title, its Slug made from it');
  });

  await step('A numbered Slug after a refused save', async () => {
    await open('/admin/page-edit.php?id=' + ids.numbered); await mode('markdown'); await page.fill('#body_markdown', ''); await save();
    await page.fill('#page_title', 'Harbor'); await page.locator('#page_title').press('End'); await page.keyboard.type(' two');
    same(await field('#page_slug'), 'harbor-two', 'A Slug the site numbered still follows its title once a refused save came back');
  });

  await step('New Page after Back', async () => {
    await open('/admin/page-new.php');
    await page.click('[data-screen-controls-toggle]'); await page.click('[data-side-cards-open]'); await page.click('[data-screen-controls-close]');
    await page.fill('#page_title', 'First name'); await page.fill('#page_slug', 'my-own');
    await page.goto(base + '/admin/pages.php'); await page.goBack();
    await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    same(await field('#page_slug'), 'my-own', 'The browser puts the Slug back');
    await page.click('#page_title'); await key('End'); await page.keyboard.type(' again');
    same(await field('#page_slug'), 'my-own', 'and it counts as typed: the title no longer writes over it');
    await open('/admin/page-new.php'); await page.fill('#page_title', 'Plain name');
    await page.goto(base + '/admin/pages.php'); await page.goBack();
    await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    await page.click('#page_title'); await key('End'); await page.keyboard.type(' two');
    same(await field('#page_slug'), 'plain-name-two', 'One made from the title still follows it');
  });

  await step('The kept copy', async () => {
    // What the browser keeps before a save, stopped here by a sign-in that ended.
    const own = await newContext();
    await open('/admin/page-edit.php?id=' + ids.keptPage, own.page);
    await own.page.click('[data-screen-controls-toggle]'); await own.page.click('[data-side-cards-open]'); await own.page.click('[data-screen-controls-close]');
    await own.page.fill('#page_title', 'Kept title'); await own.page.fill('#page_slug', 'kept-slug');
    await mode('markdown', own.page); await own.page.fill('#body_markdown', 'Kept text.');
    await own.context.clearCookies(); await own.page.locator('.publish-main-button').first().click();
    await own.page.locator('[data-editor-save-state]', {hasText: 'You are signed out'}).waitFor();
    await signIn(own.page); await open('/admin/page-edit.php?id=' + ids.keptPage, own.page);
    await own.page.click('[data-autosave-restore]');
    same([await field('#page_title', own.page), await field('#page_slug', own.page), await read(own.page)], ['Kept title', 'kept-slug', 'Kept text.'], "A Page's copy brings back its title and Slug with its text");
    const offered = async (savedAt) => {
      await own.page.evaluate(([key, savedAt]) => {
        const created = document.querySelector('#stream-editor-form').getAttribute('data-editor-post-created');
        localStorage.setItem(key, JSON.stringify({markdown: 'Another text.', savedAt: savedAt, postCreated: created}));
      }, [await own.page.getAttribute('input[name="autosave_key"]', 'value'), savedAt]);
      await own.page.goto('about:blank'); await open('/admin/page-edit.php?id=' + ids.keptPage, own.page);
      await own.page.waitForLoadState('networkidle');
      return own.page.locator('[data-autosave-banner]').isVisible();
    };
    same([await offered(new Date(Date.now() - 4 * 86400000).toISOString()), await offered(new Date().toISOString())], [false, true], 'A copy older than the last save is not offered, and a newer one is');
    await own.context.close();
  });

  const menu = (card, action) => card.locator('details summary').first().click().then(() => card.locator(action).first().click());
  of = 'composer';
  await step('Quick edit', async () => {
    await page.goto(base + '/stream/writing-quick/');
    const card = page.locator('[data-stream-card]').first();
    const box = card.locator('[data-stream-quick-edit-textarea]').first();
    // The box takes the focus a moment after it opens, with the caret at its
    // end: a text typed before that could be added to the one that is there.
    await menu(card, '[data-stream-quick-edit-open]'); await card.locator('[data-stream-quick-edit-textarea]:focus').first().waitFor();
    await box.fill('A long rewrite.'); await menu(card, '[data-stream-quick-edit-open]');
    same([await box.inputValue(), await box.evaluate((node) => document.activeElement === node)], ['A long rewrite.', true], 'Chosen again with the box open, Quick edit keeps what was typed and moves the focus to it');
    const other = await context.newPage();
    await open('/admin/edit.php?id=' + ids.quick, other); await mode('markdown', other); await other.fill('#body_markdown', 'From elsewhere.'); await save('.publish-main-button', other); await other.close();
    await card.locator('[data-stream-quick-edit-save]').first().click();
    await card.locator('[data-stream-quick-edit-status]', {hasText: 'this browser keeps it'}).first().waitFor();
    await page.reload();
    same(await box.inputValue(), 'A long rewrite.', 'Refused as the post changed, the edit is back after a reload');
    await box.press('End'); await page.keyboard.type(' More.'); await page.reload();
    same([await box.inputValue(), (await card.locator('[data-stream-quick-edit-status]').first().textContent()).includes('The post changed while you wrote it')], ['A long rewrite. More.', true], 'and after another, with what was typed since and the right reason');
    await card.locator('[data-stream-quick-edit-save]').first().click();
    await card.locator('[data-stream-quick-edit-content]', {hasText: 'A long rewrite. More.'}).first().waitFor();
    same(await page.evaluate(() => Object.keys(localStorage).filter((name) => name.includes('quick-edit'))), [], 'and a save then stores it, and the browser keeps it no longer');
  });

  await step('The composer', async () => {
    const compose = async (text) => { await page.goto(base + '/'); await page.locator('[data-stream-body]').first().fill(text); };
    const said = () => page.locator('.stream-compose-notice, .stream-public-notices').allTextContents().then((all) => all.join(' ').replace(/\s+/g, ' ').trim());
    await compose('Posted with Enter.');
    await page.locator('[data-stream-more-menu] summary').first().click(); await page.locator('[data-stream-advanced-toggle]').first().click();
    await Promise.all([page.waitForNavigation(), page.locator('#stream_title_front').press('Enter')]);
    same((await said()).includes('Posted to the stream.'), true, 'Enter in an Advanced field posts');
    await compose('For next week.');
    await page.locator('[data-stream-schedule-toggle]').first().click();
    await page.locator('[data-stream-scheduled-at]').first().fill(new Date(Date.now() + 6 * 86400000).toISOString().slice(0, 16));
    await Promise.all([page.waitForNavigation(), page.locator('[data-stream-scheduled-at]').first().press('Enter')]);
    same((await said()).includes('Stream post scheduled for'), true, 'Enter in the schedule time schedules');
    const asked = [];
    page.on('request', (request) => { if (request.url().includes('link-preview.php')) { asked.push(new URLSearchParams(request.postData() || '').get('url')); } });
    await compose("Read https://127.0.0.1/wiki/Bit_(horse)'s_day, today");
    await page.waitForRequest((request) => request.url().includes('link-preview.php'));
    same(asked, ["https://127.0.0.1/wiki/Bit_(horse)'s_day"], "A link's address keeps its brackets and apostrophe");
    asked.length = 0;
    for (const [text, address] of Object.entries(addresses)) {
      const request = page.waitForRequest((request) => request.url().includes('link-preview.php') && new URLSearchParams(request.postData() || '').get('url') === address, {timeout: 3000}).catch(() => null);
      await page.locator('[data-stream-body]').first().fill(text);
      await request;
    }
    same(asked, Object.values(addresses), 'Of addresses in bold and italics, the composer asks for each without the marks around it');
    // The card of an address stays while its bold is closed, a mark at a time,
    // and one that was removed doesn't come back.
    await page.route('**/link-preview.php', (route) => { const url = new URLSearchParams(route.request().postData()).get('url'); return route.fulfill({json: {ok: true, preview: {url, title: 'Card of ' + url}}}); });
    const card = () => page.locator('.stream-compose-link-preview-title').allTextContents();
    for (const pause of [80, 900]) {
      for (const removed of [false, true]) {
        await compose('');
        asked.length = 0;
        await page.locator('[data-stream-body]').first().pressSequentially('**see https://example.com/a');
        await page.locator('.stream-compose-link-preview-title').waitFor();
        if (removed) { await page.locator('.stream-compose-link-preview-dismiss').click(); }
        await page.locator('[data-stream-body]').first().press('*'); await page.waitForTimeout(pause);
        await page.locator('[data-stream-body]').first().press('*'); await page.waitForTimeout(900);
        same(await card(), removed ? [] : ['Card of https://example.com/a'], 'With ' + pause + ' ms between the two marks, the card ' + (removed ? 'that was removed stays away' : 'is of the address'));
      }
    }
    await page.unroute('**/link-preview.php');
    // One whose address is taken out while it is being fetched stays away,
    // and isn't posted with the text that is there by then.
    const answers = [];
    await page.route('**/link-preview.php', async (route) => { const url = new URLSearchParams(route.request().postData()).get('url'); await new Promise((resolve) => answers.push(resolve)); await route.fulfill({json: {ok: true, preview: {url, title: 'Card of ' + url}}}); });
    const composed = page.locator('[data-stream-body]').first();
    const late = async (text) => {
      const request = page.waitForRequest((request) => request.url().includes('link-preview.php'));
      await compose('See https://example.com/late here');
      await request; await composed.fill(text);
      const answered = page.waitForResponse((response) => response.url().includes('link-preview.php'));
      while (answers.length === 0) { await page.waitForTimeout(20); }
      answers.shift()(); await answered; await page.waitForTimeout(200);
    };
    const fields = () => page.locator('[data-link-preview-field], [data-link-preview-enabled]').evaluateAll((all) => all.map((field) => field.value).filter((value) => value !== '' && value !== '0'));
    for (const [text, how] of [['', 'the box was emptied'], ['No address here.', 'another text took its place']]) {
      await late(text);
      same([await card(), await page.locator('[data-link-preview]').first().isHidden(), await fields()], [[], true, []], 'No card comes for an address that went while it was being fetched, as ' + how);
    }
    await Promise.all([page.waitForNavigation(), page.locator('[data-stream-primary-submit]').first().click()]);
    const posted = page.locator('[data-stream-card]', {hasText: 'No address here.'});
    same([await posted.count(), (await posted.allTextContents()).join(' ').includes('Card of')], [1, false], 'and the text goes out without it');
    await late('See https://example.com/late here, still');
    same(await card(), ['Card of https://example.com/late'], 'The card of an address that stays comes, whatever else is typed meanwhile');
    // A post goes out with the card of the address in it, or with none (Work
    // 92). post() sends the composer at once and gives the text and the card
    // it sent.
    const post = async () => {
      const request = page.waitForRequest((request) => request.url().includes('quick-post.php'));
      await Promise.all([page.waitForNavigation(), composed.evaluate((box) => box.form.requestSubmit())]);
      const sent = (await request).postData() || '';
      const field = (name) => (sent.match(new RegExp('name="' + name + '"\\r\\n\\r\\n([^\\r]*)')) || ['', ''])[1];
      return [field('stream_body'), field('link_preview_enabled') === '1' ? field('link_preview_url') : ''];
    };
    // On a slow machine a page can ask for one more card as it is left: that
    // request is no longer waited for.
    const type = async (address) => { await compose(''); answers.length = 0; await composed.pressSequentially(address); };
    const erase = async (letters) => { for (let i = 0; i < letters; i += 1) { await composed.press('Backspace'); } };
    const come = async () => { while (answers.length === 0) { await page.waitForTimeout(20); } const answered = page.waitForResponse((response) => response.url().includes('link-preview.php')); answers.shift()(); await answered; };
    await type('https://example.com/one'); while (answers.length === 0) { await page.waitForTimeout(20); }
    await erase(3); await composed.pressSequentially('two'); await come(); await page.waitForTimeout(120);
    same([await card(), await post()], [[], ['https://example.com/two', '']], 'Changed to another address just as its card comes, and posted at once: no card shows, and none goes out');
    await type('https://example.com/one'); await come(); await page.locator('.stream-compose-link-preview-title').waitFor();
    await erase(3); await composed.pressSequentially('three');
    same([await card(), await post()], [[], ['https://example.com/three', '']], 'Changed after its card has loaded, and posted at once: the same');
    await type('https://example.com/one'); await come(); await page.locator('.stream-compose-link-preview-title').waitFor();
    same(await post(), ['https://example.com/one', 'https://example.com/one'], 'Posted the moment it comes, the right card goes out');
    await type('https://example.com/one'); await come(); await page.locator('.stream-compose-link-preview-title').waitFor();
    await erase(1); await composed.pressSequentially('e and more');
    same([await card(), await post()], [['Card of https://example.com/one'], ['https://example.com/one and more', 'https://example.com/one']], 'So does one whose address was changed and typed back');
    await type('https://example.com/one'); await come(); await page.locator('.stream-compose-link-preview-dismiss').click();
    await composed.pressSequentially(' and more'); await page.waitForTimeout(700);
    same([await card(), await post()], [[], ['https://example.com/one and more', '']], 'One the owner removed stays removed');
    await type('https://example.com/one'); await come(); await page.locator('.stream-compose-link-preview-title').waitFor();
    await composed.evaluate((box) => { box.value = 'https://example.com/four'; });
    same(await post(), ['https://example.com/four', ''], 'Where the text changed without a key press, as when a browser puts it back, the card of another address stays behind');
    await page.unroute('**/link-preview.php');
    await compose('Two photos.');
    let sent = 0;
    page.on('request', (request) => { sent += request.url().includes('quick-post.php') ? 1 : 0; });
    await page.locator('[data-stream-file]').first().setInputFiles(photos);
    await page.locator('[data-stream-primary-submit]').first().click();
    const large = await page.locator('[data-composer-error]').first().textContent();
    same([/^These files are too large together: \S+ \([\d.]+ MB\), \S+ \([\d.]+ MB\)\. This site takes 1 MB in one post\./.test(large), sent, await page.locator('[data-stream-body]').first().inputValue()], [true, 0, 'Two photos.'], 'Photos too large together are named before they are sent: ' + large);
  });

  await step('Discard, beside a text that came back', async () => {
    const own = await browser.newContext({viewport: {width: 1440, height: 900}});
    const tab = await own.newPage();
    tab.setDefaultTimeout(15000);
    tab.on('pageerror', (error) => result.errors.push(tab.url() + ': ' + error.message));
    const questions = []; let agree = false;
    tab.on('dialog', (dialog) => { questions.push(dialog.message()); return agree ? dialog.accept() : dialog.dismiss(); });
    await signIn(tab);
    const body = tab.locator('[data-stream-body]').first();
    const button = tab.locator('.stream-compose-discard');
    const notice = () => tab.locator('.stream-compose-kept-message').allTextContents();
    // The address "stream" is taken by the archive, so the site refuses it.
    const refuse = async (text) => {
      await tab.goto(base + '/'); await body.fill(text);
      await tab.locator('[data-stream-more-menu] summary').first().click(); await tab.locator('[data-stream-advanced-toggle]').first().click();
      await tab.fill('#stream_slug_front', 'stream');
      await tab.locator('[data-stream-primary-submit]').first().click();
      await tab.locator('[data-composer-error]', {hasText: 'stream'}).first().waitFor();
    };
    await tab.goto(base + '/');
    same(await button.count(), 0, 'An empty composer has no Discard button');
    await refuse('Refused, then discarded.');
    await tab.goto(base + '/');
    same([await body.inputValue(), await notice()], ['Refused, then discarded.', ['This text was not posted yet. Post it or discard it.']], 'A refused text that comes back has one');
    // This browser keeps the same text, and another, as it does while signed out.
    const key = await tab.evaluate(() => { const key = 'bonumark-autosave:' + new URL(window.BonumarkShared.assetBase()).pathname + ':composer'; localStorage.setItem(key, JSON.stringify([{body: 'Refused, then discarded.', savedAt: '2026-01-01T00:00:00.000Z'}, {body: 'Written while signed out.', savedAt: '2026-01-02T00:00:00.000Z'}])); return key; });
    await tab.reload();
    await button.click(); await tab.waitForTimeout(300);
    same([questions.length, /^Discard this text\?/.test(questions[0] || ''), await body.inputValue()], [1, true, 'Refused, then discarded.'], 'It asks first, and Cancel keeps the text');
    await body.fill('Refused, then discarded, and edited.');
    agree = true;
    await Promise.all([tab.waitForNavigation(), button.click()]);
    same([await body.inputValue(), await button.count(), (await tab.evaluate((key) => JSON.parse(localStorage.getItem(key)).map((copy) => copy.body), key))], ['Written while signed out.', 1, ['Written while signed out.']], 'Discarded, it is gone from the site and from this browser, and the other text the browser keeps is there, with a Discard button of its own');
    const line = () => tab.evaluate(() => { const box = (selector) => document.querySelector(selector).getBoundingClientRect(); const [row, press, form] = ['.stream-compose-kept', '.stream-compose-discard', '#stream-composer-form'].map(box); return [document.documentElement.scrollWidth <= window.innerWidth, press.right <= row.right && press.left >= row.left, press.height >= 36, row.top > form.bottom]; });
    const places = [await line()]; await tab.setViewportSize({width: 390, height: 844}); places.push(await line()); await tab.setViewportSize({width: 1440, height: 900});
    same(places, [[true, true, true, true], [true, true, true, true]], 'It stands where the site\'s own does, on a phone too');
    agree = false; await button.click(); await tab.waitForTimeout(200);
    same([await body.inputValue(), questions.length], ['Written while signed out.', 3], 'It asks too');
    agree = true; await button.click(); await tab.waitForTimeout(200);
    same([await body.inputValue(), await button.count(), await tab.evaluate((key) => localStorage.getItem(key), key)], ['', 0, null], 'and lets go of the text');
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      await tab.setViewportSize({width, height});
      await refuse('Refused at ' + width + '.');
      await tab.goto(base + '/');
      same(await tab.evaluate(() => { const box = (selector) => document.querySelector(selector).getBoundingClientRect(); const [row, press, form] = ['.stream-compose-kept', '.stream-compose-discard', '#stream-composer-form'].map(box); return [document.documentElement.scrollWidth <= window.innerWidth, press.right <= row.right && press.left >= row.left, press.height >= 36, row.top > form.bottom]; }), [true, true, true, true], 'At ' + width + ' pixels the button is in its line, under the composer');
      await Promise.all([tab.waitForNavigation(), button.click()]);
    }
    await own.close();
  });

  // Work 94: two tabs of one browser when the sign-in ends. Each keeps a copy
  // of its own, and each text comes back once, with Discard, and is posted once.
  await step('Signed out in two tabs', async () => {
    const own = await browser.newContext({viewport: {width: 1440, height: 900}});
    const tabs = [];
    const open = async (address) => { const tab = await own.newPage(); tab.setDefaultTimeout(15000); tab.on('dialog', (dialog) => dialog.accept()); tab.on('pageerror', (error) => result.errors.push(tab.url() + ': ' + error.message)); tabs.push(tab); if (address) { await tab.goto(base + address); } return tab; };
    const first = await open(); await signIn(first);
    const box = (tab) => tab.locator('[data-stream-body]').first();
    // Presses Post, and gives what the composer says, or 'posted'.
    const press = async (tab) => {
      await tab.evaluate(() => document.querySelectorAll('[data-composer-error]').forEach((line) => { line.textContent = ''; }));
      const answer = Promise.race([tab.waitForNavigation().then(() => 'posted'), tab.locator('[data-composer-error]:not(:empty)').first().waitFor().then(() => '')]);
      await tab.locator('[data-stream-primary-submit]').first().click();
      return await answer || (await tab.locator('[data-composer-error]').first().textContent()).split('.')[0];
    };
    const advanced = async (tab, slug) => { await tab.locator('[data-stream-more-menu] summary').first().click(); await tab.locator('[data-stream-advanced-toggle]').first().click(); await tab.fill('#stream_slug_front', slug); };
    const line = async (tab) => (await tab.locator('[data-composer-restored]').allTextContents()).join(' ');
    const kept = (tab, name) => tab.evaluate((name) => [].concat(JSON.parse(localStorage.getItem(Object.keys(localStorage).filter((key) => key.endsWith(name))[0]) || '[]')).map((copy) => copy.body), name);
    const inStream = (tab, start) => tab.evaluate(async (start) => { const page = new DOMParser().parseFromString(await (await fetch('/stream/')).text(), 'text/html'); return Array.from(page.querySelectorAll('[data-stream-quick-edit-content]')).map((card) => card.textContent.trim()).filter((text) => text.startsWith(start)).sort(); }, start);
    const signedOut = 'You are signed out, so this was not posted';

    await first.goto(base + '/'); const second = await open('/');
    await box(first).fill('Tab one.'); await box(second).fill('Tab two.');
    await own.clearCookies();
    same([await press(first), await press(second), await kept(first, ':composer')], [signedOut, signedOut, ['Tab one.', 'Tab two.']], 'Each of two tabs keeps its text');
    await signIn(await open());
    const third = await open('/'); const fourth = await open('/'); await fourth.waitForTimeout(800);
    same([await box(third).inputValue(), await line(third), await third.locator('.stream-compose-discard').count()], ['Tab one.', 'Restored the text you were writing when you were signed out. It has not been posted. Another one comes next.Discard', 1], 'Signed in again, the first one is back, with Discard');
    // One text, now in three tabs.
    const presses = [await press(third), await press(fourth), await press(first)];
    same([presses, await inStream(third, 'Tab one.')], [['posted', 'posted', 'posted'], ['Tab one.']], 'Posted from each of three tabs that show it, it is one post');
    same([await box(third).inputValue(), await line(third)], ['Tab two.', 'Restored the text you were writing when you were signed out. It has not been posted.Discard'], 'Then the second one comes');
    await third.locator('.stream-compose-discard').click(); await third.waitForTimeout(300);
    same([await box(third).inputValue(), await line(third), await kept(third, ':composer')], ['', '', []], 'Discarded, nothing is left of it');
    // The tab it was written in has it still, and the site refuses it from there: it is the site's then.
    await advanced(second, 'stream'); await press(second); await third.goto(base + '/');
    same([await kept(third, ':composer'), await box(third).inputValue(), await line(third), await third.locator('.stream-compose-kept-message').allTextContents()], [[], 'Tab two.', '', ['This text was not posted yet. Post it or discard it.']], 'A text the site keeps is not kept in this browser as well');

    // A text the site keeps, written on while signed out: it is one text.
    await box(third).fill('Tab two, and more.'); await own.clearCookies(); await press(third);
    await signIn(await open()); const fifth = await open('/');
    same([await box(fifth).inputValue(), await line(fifth), await fifth.locator('.stream-compose-discard').count()], ['Tab two, and more.', 'Restored what you wrote last, when you were signed out, with its advanced options. It has not been posted.', 1], 'What was written last takes the place of what the site keeps');
    await advanced(fifth, ''); await press(fifth);
    same([await box(fifth).inputValue(), await line(fifth), await kept(fifth, ':composer'), await inStream(fifth, 'Tab two')], ['', '', [], ['Tab two, and more.']], 'Posted, neither comes back');
    // Refused, written on in the same page, and signed out then: the site has the first words, and the browser the last.
    const written = await open('/'); await box(written).fill('We leave at six.\n\nBring a coat.'); await advanced(written, 'stream'); await press(written);
    await box(written).fill('We leave at six.\n\nBring a coat. No, at seven.'); await own.clearCookies(); await press(written);
    await signIn(await open()); const later = await open('/');
    same([await box(later).inputValue(), await line(later), await later.locator('.stream-compose-discard').count()], ['We leave at six.\n\nBring a coat. No, at seven.', 'Restored what you wrote last, when you were signed out, with its advanced options. It has not been posted.', 1], 'What is written on after a refused Post comes back as it was written last');
    await advanced(later, ''); await press(later);
    same([await box(later).inputValue(), await line(later), await kept(later, ':composer'), (await inStream(later, 'We leave at six.')).length], ['', '', [], 1], 'and is posted once');
    // Brought back in the composer that Admin opens, which hasn't what the site keeps for Home, it goes on from that text all the same.
    for (const [what, act, there] of [
      ['posted', async (tab) => { await advanced(tab, ''); return press(tab); }, ''],
      ['discarded', async (tab) => { await Promise.all([tab.waitForNavigation(), tab.locator('.stream-compose-discard').click()]); return (await tab.content()).includes('The text was discarded.') ? 'says so' : 'says nothing'; }, ''],
      ['refused', async (tab) => { await advanced(tab, 'stream'); return (await press(tab)).slice(0, 8); }, 'Friday, refused, at six.'],
    ]) {
      const home = await open('/'); await box(home).fill('Friday, ' + what + '.'); await advanced(home, 'stream'); await press(home);
      await box(home).fill('Friday, ' + what + ', at six.'); await own.clearCookies(); await press(home);
      await signIn(await open()); const admin = await open('/?compose=1'); await admin.waitForTimeout(800);
      const shown = [await box(admin).inputValue(), await act(admin)];
      const left = [await open('/'), await open('/?compose=1')];
      same([shown, [await box(left[0]).inputValue(), await box(left[1]).inputValue()], await kept(admin, ':composer'), await inStream(admin, 'Friday, ' + what)],
        [['Friday, ' + what + ', at six.', {posted: 'posted', discarded: 'says so', refused: 'The Slug'}[what]], ['', there], [], what === 'posted' ? ['Friday, posted, at six.'] : []], 'Brought back in another composer and ' + what + ' there, nothing older is left on Home');
      if (there) { await Promise.all([left[1].waitForNavigation(), left[1].locator('.stream-compose-discard').click()]); }
    }
    // Written on there once more, and signed out again: Home has what was written last.
    const twice = await open('/'); await box(twice).fill('Saturday.'); await advanced(twice, 'stream'); await press(twice);
    await box(twice).fill('Saturday, at six.'); await own.clearCookies(); await press(twice); await signIn(await open());
    const admin = await open('/?compose=1'); await admin.waitForTimeout(800); await box(admin).fill('Saturday, at six, by the pier.'); await own.clearCookies(); await press(admin); await signIn(await open());
    const lastly = await open('/');
    same([await box(lastly).inputValue(), await line(lastly)], ['Saturday, at six, by the pier.', 'Restored what you wrote last, when you were signed out, with its advanced options. It has not been posted.'], 'Written on in both, and signed out each time, it comes back on Home as it was written last');
    await advanced(lastly, ''); await press(lastly);
    same([await box(lastly).inputValue(), await line(lastly), await kept(lastly, ':composer'), await inStream(lastly, 'Saturday')], ['', '', [], ['Saturday, at six, by the pier.']], 'and it is posted once');
    // The same, and the answer to the refusal never arrived.
    const unheard = await open('/'); await box(unheard).fill('Nobody answers.'); await advanced(unheard, 'stream');
    await unheard.route('**/admin/quick-post.php', async (route) => { await route.fetch(); await route.abort(); }); await press(unheard); await unheard.unroute('**/admin/quick-post.php');
    await box(unheard).fill('Nobody answers, so I went home.'); await own.clearCookies(); await press(unheard);
    await signIn(await open()); const heard = await open('/'); const back = await box(heard).inputValue();
    await advanced(heard, 'stream'); await press(heard);
    same([back, await line(heard), await kept(heard, ':composer')], ['Nobody answers, so I went home.', '', []], 'So does what is written on after an answer that was lost, and once the site keeps it, this browser says no more of it');
    await heard.fill('#stream_slug_front', ''); await press(heard);
    same([await box(heard).inputValue(), await inStream(heard, 'Nobody answers')], ['', ['Nobody answers, so I went home.']], 'It is posted once too');

    // Quick edit of one post in both.
    const card = '/stream/writing-quick/';
    const edit = async (tab, text) => { await tab.goto(base + card); await tab.locator('[data-stream-card] details summary').first().click(); await tab.locator('[data-stream-quick-edit-open]').first().click(); await tab.locator('[data-stream-quick-edit-textarea]:focus').first().waitFor(); await tab.fill('[data-stream-quick-edit-textarea]', text); };
    const save = async (tab) => { await tab.locator('[data-stream-quick-edit-save]').first().click(); await tab.waitForTimeout(900); };
    await edit(first, 'Quick one.'); await edit(second, 'Quick two.');
    await own.clearCookies(); await save(first); await save(second);
    const both = await kept(first, ':quick-edit:' + ids.quick);
    await signIn(await open()); const sixth = await open(card); await sixth.waitForTimeout(400);
    const quick = (tab) => tab.evaluate(() => { const form = document.querySelector('[data-stream-quick-edit-form]'); return [form.hidden, form.hidden ? '' : form.querySelector('textarea').value, form.querySelector('[data-stream-quick-edit-status]').textContent]; });
    const restored = 'Restored the edit you were writing when you were signed out. It has not been saved.';
    same([both, await quick(sixth)], [['Quick one.', 'Quick two.'], [false, 'Quick one.', restored + ' This browser keeps another edit of this post. It comes back when you open the page again, once this one is saved or canceled.']], 'Quick edit of one post in two tabs: each keeps its edit, and the first is back');
    await sixth.locator('[data-stream-quick-edit-cancel]').first().click(); await sixth.reload(); await sixth.waitForTimeout(400);
    const next = await quick(sixth); await save(sixth); await sixth.reload(); await sixth.waitForTimeout(400);
    same([next, (await quick(sixth))[0], await kept(sixth, ':quick-edit:' + ids.quick)], [[false, 'Quick two.', restored], true, []], 'Canceled, the other one comes, and saved, nothing is left');
    await own.close();
  });

  // Work 95: a text that no answer accounts for is kept in the browser, which
  // asks the site for it before it comes back.
  await step('A site that does not answer', async () => {
    const own = await newContext(); const tab = own.page; const box = tab.locator('[data-stream-body]').first();
    const post = '**/admin/quick-post.php'; const said = tab.locator('[data-composer-error]:not(:empty)').first();
    const line = async () => (await tab.locator('[data-composer-restored]').allTextContents()).join(' ');
    const copies = () => tab.evaluate(() => [].concat(JSON.parse(localStorage.getItem(Object.keys(localStorage).filter((key) => key.endsWith(':composer'))[0]) || '[]')).map((copy) => copy.body));
    const inStream = (text) => tab.evaluate(async (text) => { const page = new DOMParser().parseFromString(await (await fetch('/stream/')).text(), 'text/html'); return Array.from(page.querySelectorAll('[data-stream-quick-edit-content]')).filter((card) => card.textContent.trim() === text).length; }, text);
    const keeps = ' This browser keeps your text too, until it is posted.'; const failed = 'The connection failed. Your text and attachments are preserved. Retry this submission to check its saved result.' + keeps;
    const database = {ok: false, message: 'The site\'s database can\'t be read.'};
    const answers = {status: 503, contentType: 'application/json', body: JSON.stringify(database)};
    // Whether the site has it, what the page says then, and what the next one shows.
    for (const [name, answer, says, shown, how] of [
      ['its answer was lost', async (route) => { await route.fetch(); await route.abort(); }, failed, '', ''],
      ['it was not reached', (route) => route.abort(), failed, 'text', 'Restored the text you were writing when this site did not answer. It has not been posted.Discard'],
      ['its database was away', (route) => route.fulfill(answers), database.message + keeps, 'text', 'Restored the text you were writing when this site did not answer. It has not been posted.Discard'],
    ]) {
      const text = 'Sent as ' + name + '.';
      await tab.goto(base + '/'); await box.fill(text); await tab.route(post, answer);
      await tab.locator('[data-stream-primary-submit]').first().click(); await said.waitFor();
      same([await said.textContent(), await copies(), await box.inputValue()], [says, [text], text], 'Sent as ' + name + ': the page says so, and this browser keeps the text');
      await tab.unroute(post, answer); await tab.goto(base + '/'); await tab.waitForTimeout(900);
      same([await box.inputValue(), await line(), await copies()], shown ? [text, how, [text]] : ['', '', []], 'Sent as ' + name + ': ' + (shown ? 'it comes back in the next composer, with Discard' : 'the next composer has asked, and brings back nothing'));
      if (shown) { await Promise.all([tab.waitForNavigation(), tab.locator('[data-stream-primary-submit]').first().click()]); }
      same([await inStream(text), await copies(), await box.inputValue()], [1, [], ''], 'Sent as ' + name + ': it is one post in the end');
    }
    // Saved, its answer lost, and the site can't be asked for it as the next page opens.
    const lost = async (route) => { await route.fetch(); await route.abort(); }; const away = (route) => route.fulfill(answers);
    await box.fill('Sent, and unknown.'); await tab.route(post, lost); await tab.locator('[data-stream-primary-submit]').first().click(); await said.waitFor(); await tab.unroute(post, lost);
    await tab.route(post, away); await tab.goto(base + '/'); await tab.waitForTimeout(900); await tab.unroute(post, away);
    same([await box.inputValue(), await line()], ['Sent, and unknown.', 'Restored the text you were writing when this site did not answer. It may be posted already: look at your Stream and Drafts first.Discard'], 'Where the site can\'t say either, the composer says that it may be posted');
    await Promise.all([tab.waitForNavigation(), tab.locator('[data-stream-primary-submit]').first().click()]);
    same([await inStream('Sent, and unknown.'), await copies(), await box.inputValue()], [1, [], ''], 'and sent again, it is one post still');
    await own.context.close();
  });

  // Work 95: a text this browser keeps comes back with its title, its place and
  // its time, and says what couldn't: a time that has passed, and photos.
  await step('What stood beside a kept text', async () => {
    const own = await newContext(); const tab = own.page; const box = tab.locator('[data-stream-body]').first();
    const said = tab.locator('[data-composer-error]:not(:empty)').first(); const line = async () => (await tab.locator('[data-composer-restored]').allTextContents()).join(' ').replace(/\s/g, ' ');
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
    const time = (Number(await tab.evaluate(() => new Date().getFullYear())) + 1) + '-03-05T09:30';
    // Written with all of it, and Schedule pressed once the sign-in has ended.
    const write = async (text, files) => {
      await tab.goto(base + '/'); await box.click(); await box.fill(text);
      await tab.locator('[data-stream-more-menu] summary').first().click(); await tab.locator('[data-stream-advanced-toggle]').first().click(); await tab.fill('#stream_title_front', 'Its title'); await tab.fill('#stream_seo_title_front', 'Its search title');
      await tab.locator('[data-local-places-toggle]').first().click(); await tab.locator('[data-place-select]').first().selectOption(String(ids.place)); await tab.locator('[data-place-display-mode]').first().selectOption('city');
      await tab.locator('[data-stream-schedule-toggle]').first().click(); await tab.fill('[data-stream-scheduled-at]', time);
      await tab.setInputFiles('[data-stream-file]', Array.from({length: files}, (none, index) => ({name: 'photo-' + index + '.png', mimeType: 'image/png', buffer: png})));
      await own.context.clearCookies(); await tab.locator('[data-stream-primary-submit]').first().click(); await said.waitFor();
    };
    const again = async (change) => { if (change) { await tab.evaluate(change); } const other = await own.context.newPage(); await signIn(other); await other.close(); await tab.goto(base + '/'); await tab.waitForTimeout(900); };
    const holds = () => tab.evaluate(() => { const form = document.querySelector('[data-stream-form]'); const value = (name) => form.elements[name].value; return [value('stream_body'), value('stream_title'), value('stream_seo_title'), value('stream_scheduled_at'), value('location_place_id') !== '', value('location_display_mode'),
      form.querySelector('[data-local-places]').offsetHeight > 0 ? form.querySelector('[data-place-selected-primary]').textContent : '', form.querySelector('[data-stream-primary-submit]').textContent.trim(), form.querySelector('[data-stream-file]').files.length]; });
    const restored = 'Restored the text you were writing when you were signed out, with its title, place';
    await write('Kept with all of it.', 2); await again();
    same([await holds(), await line()], [['Kept with all of it.', 'Its title', 'Its search title', time, true, 'city', 'Columbus', 'Schedule', 0], restored + ', time and advanced options. It has not been posted. Its 2 photos could not be kept. Attach them again.Discard'], 'A text kept while signed out comes back with its title, place and time, and says that its photos could not be kept');
    await Promise.all([tab.waitForNavigation(), tab.locator('[data-stream-primary-submit]').first().click()]);
    same([(await tab.content()).includes('Stream post scheduled for'), await line(), await holds()], [true, '', ['', '', '', '', false, 'exact', '', 'Post', 0]], 'Sent then, it is scheduled for its time, and nothing of it is left');
    // Its time has passed when it comes back.
    await write('Kept past its time.', 1); await again(() => { const key = Object.keys(localStorage).filter((name) => name.endsWith(':composer'))[0]; localStorage.setItem(key, localStorage.getItem(key).replace(/"stream_scheduled_at":"[^"]*"/, '"stream_scheduled_at":"2026-01-05T09:30"')); });
    same([await holds(), await line()], [['Kept past its time.', 'Its title', 'Its search title', '', true, 'city', 'Columbus', 'Schedule', 0], restored + ' and advanced options. It has not been posted. The time you had chosen, Jan 5, 2026, 9:30 AM, has passed. Choose another one, or cancel the schedule to post it now. Its photo could not be kept. Attach it again.Discard'], 'A time that has passed comes back empty, and the composer says so');
    await tab.locator('[data-stream-primary-submit]').first().click(); await tab.waitForTimeout(700);
    same([await box.inputValue(), await tab.evaluate(async () => (await (await fetch('/stream/')).text()).includes('Kept past its time.'))], ['Kept past its time.', false], 'and nothing goes out at once');
    await tab.locator('.stream-compose-discard').click(); await tab.waitForTimeout(300);
    same([await holds(), await line()], [['', '', '', '', false, 'exact', '', 'Post', 0], ''], 'Discarded, nothing beside it is left either');
    // Refused, so the site keeps it too, and given another time on another device since.
    const phone = await newContext(); const press = async (on) => { await on.evaluate(() => document.querySelectorAll('[data-composer-error]').forEach((said) => { said.textContent = ''; })); await on.locator('[data-stream-primary-submit]').first().click(); await on.locator('[data-composer-error]:not(:empty)').first().waitFor(); };
    const menu = async (on) => { await on.locator('[data-stream-more-menu] summary').first().click(); await on.locator('[data-stream-advanced-toggle]').first().click(); };
    await box.click(); await box.fill('Kept for the evening.'); await menu(tab); await tab.fill('#stream_slug_front', 'stream'); await tab.locator('[data-stream-schedule-toggle]').first().click(); await tab.fill('[data-stream-scheduled-at]', time); await press(tab);
    await tab.fill('#stream_title_front', 'Its title'); await own.context.clearCookies(); await press(tab);
    const later = time.replace('-03-05T09:30', '-03-05T19:30'); await phone.page.goto(base + '/'); await phone.page.fill('[data-stream-scheduled-at]', later); await press(phone.page); await phone.context.close();
    await again();
    same((await holds()).slice(0, 4), ['Kept for the evening.', 'Its title', '', later], 'Changed on another device since, a text has the time it was given there, and the title it was given here');
    await tab.locator('.stream-compose-discard').click(); await tab.waitForLoadState(); await tab.waitForTimeout(500);
    await own.context.close();
  });

  // Work 95: a page one account left open does nothing as another that signs in
  // there, says who that is, and has its words still. What this browser keeps
  // is shown to the account that wrote it.
  await step('Two accounts in one browser', async () => {
    const own = await newContext();
    await own.context.addInitScript(() => { const every = window.setInterval; window.setInterval = (run, time) => every(run, time === 30000 ? 1000 : time); });
    const open = async (address) => { const tab = await own.context.newPage(); tab.setDefaultTimeout(15000); tab.on('dialog', (dialog) => dialog.accept()); tab.on('pageerror', (error) => result.errors.push(tab.url() + ': ' + error.message)); await tab.goto(base + address); return tab; };
    const signInAs = async (name) => { await own.context.clearCookies(); const tab = await open('/account.php'); await tab.fill('form:has([name=password]) [name=username]', name); await tab.fill('[name=password]', password); await Promise.all([tab.waitForNavigation(), tab.locator('form:has([name=password]) button[type=submit]').first().click()]); await tab.close(); };
    const box = (tab) => tab.locator('[data-stream-body]').first();
    // How many posts at an address hold a text alone.
    const at = (tab, address, text) => tab.evaluate(async ([address, text]) => { const page = new DOMParser().parseFromString(await (await fetch(address)).text(), 'text/html'); return Array.from(page.querySelectorAll('.stream-card-content')).filter((card) => card.textContent.trim() === text).length; }, [address, text]);
    const says = (name) => 'This browser is signed in as “' + name + '” now. Another account opened this page, so nothing was posted or saved. What you typed is still here. To go on, sign in again in another tab as the account that wrote it.';
    const url = '/admin/edit.php?id=' + ids.stale;
    const composer = await open('/'); const card = await open('/stream/writing-quick/'); const editor = await open(url);
    await box(composer).fill('Written by the owner.');
    await card.locator('[data-stream-card] details summary').first().click(); await card.locator('[data-stream-quick-edit-open]').first().click(); await card.locator('[data-stream-quick-edit-textarea]:focus').first().waitFor(); const quick = card.locator('[data-stream-quick-edit-textarea]').first(); const before = await quick.inputValue();
    await quick.fill('Changed by the owner.');
    await editor.click('#editor-tab-markdown'); const stored = await editor.inputValue('#body_markdown'); await editor.fill('#body_markdown', 'Typed by the owner.'); await editor.locator('[data-editor-save-state]', {hasText: 'Autosaved to server'}).waitFor();
    // Left with words in it, an editor shows them to its account alone.
    const left = await open(url); await left.click('#editor-tab-markdown'); await left.locator('[data-autosave-discard]').waitFor(); await left.fill('#body_markdown', 'Left by the owner.'); await left.goto(base + '/admin/tools.php');
    const back = async () => { await left.goBack(); await left.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'}); await left.waitForTimeout(700); const text = (await left.inputValue('#body_markdown')).trim(); await left.goto(base + '/admin/tools.php'); return text; };
    const post = async (tab) => { const said = tab.locator('[data-composer-error]:not(:empty)').first(); await tab.locator('[data-stream-primary-submit]').first().click(); await said.waitFor(); return said.textContent(); };
    for (const name of ['second', 'guest']) {
      await signInAs(name);
      const status = card.locator('[data-stream-quick-edit-status]').first();
      const seen = [await post(composer), await box(composer).inputValue()];
      await card.locator('[data-stream-quick-edit-save]').first().click(); await status.filter({hasText: 'This browser'}).waitFor();
      seen.push(await status.textContent(), await quick.inputValue());
      await editor.fill('#body_markdown', 'Typed by the owner, more for ' + name + '.'); const state = editor.locator('[data-editor-save-state]'); await state.filter({hasText: 'This browser is signed in as'}).waitFor();
      // An autosave says it again, once the site has answered.
      const told = state.filter({hasText: 'This browser is signed in as'});
      seen.push(await told.textContent()); await editor.locator('.publish-main-button').first().click(); await editor.waitForTimeout(1200);
      seen.push(await told.textContent(), await editor.inputValue('#body_markdown'), editor.url() === base + url);
      same(seen, [says(name), 'Written by the owner.', says(name), 'Changed by the owner.', says(name), says(name), 'Typed by the owner, more for ' + name + '.', true], 'With ' + name + ' signed in, the composer, Quick edit, an autosave and a save each say so, and have what was typed');
      const theirs = await open('/'); await theirs.waitForTimeout(600);
      const shown = [await at(theirs, '/stream/', 'Written by the owner.'), await at(theirs, '/stream/writing-quick/', 'Changed by the owner.')];
      if (name === 'second') {
        same([await back()], [stored.trim()], 'Back to an editor the owner left shows ' + name + ' the stored text');
        await theirs.waitForTimeout(400); shown.push(await box(theirs).inputValue()); await theirs.goto(base + url); await theirs.waitForTimeout(900);
        shown.push(await theirs.locator('[data-autosave-banner]').isVisible(), (await theirs.inputValue('#body_markdown')).trim() === stored.trim());
        // An autosave of theirs deletes no copy of the owner's.
        await theirs.click('#editor-tab-markdown'); await theirs.fill('#body_markdown', 'Typed by second.'); await theirs.locator('[data-editor-save-state]', {hasText: 'Autosaved to server'}).waitFor();
        shown.push(await theirs.evaluate(() => Object.keys(localStorage).some((key) => /\/edit\.php:/.test(key) && JSON.parse(localStorage.getItem(key)).markdown === 'Typed by the owner, more for second.')));
      }
      same(shown, name === 'second' ? [0, 0, '', false, true, true] : [0, 0], 'Nothing was posted or saved, and ' + name + ' is shown nothing of it');
      await theirs.close();
    }
    // Signed out, this browser keeps the text for its account.
    await own.context.clearCookies(); await post(composer); await signInAs('second');
    const theirs = await open('/'); await theirs.waitForTimeout(600);
    const shown = [await box(theirs).inputValue(), await theirs.locator('[data-composer-restored]').count()]; await theirs.close();
    await signInAs('owner'); const mine = await open('/'); await mine.waitForTimeout(600);
    same([shown, await box(mine).inputValue(), await mine.locator('[data-composer-restored]').count()], [['', 0], 'Written by the owner.', 1], 'A text this browser kept while the owner was signed out comes back for the owner, and not for another account');
    await mine.close();
    same(await back(), 'Left by the owner.', 'and the owner, signed in again, the words that were left there'); await left.close();
    // The owner again: each page goes on.
    await Promise.all([composer.waitForNavigation(), composer.locator('[data-stream-primary-submit]').first().click()]);
    await card.locator('[data-stream-quick-edit-save]').first().click(); await card.locator('[data-stream-quick-edit-form]').first().waitFor({state: 'hidden'});
    await save('.publish-main-button', editor); await editor.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
    same([await at(composer, '/stream/', 'Written by the owner.'), await at(composer, '/stream/writing-quick/', 'Changed by the owner.'), (await editor.inputValue('#body_markdown')).trim()], [1, 1, 'Typed by the owner, more for guest.'], 'Signed in again as the owner, each page posts and saves');
    // As it was, for the steps after this one.
    await card.goto(base + '/stream/writing-quick/'); await card.locator('[data-stream-card] details summary').first().click(); await card.locator('[data-stream-quick-edit-open]').first().click(); await quick.fill(before); await card.locator('[data-stream-quick-edit-save]').first().click(); await card.locator('[data-stream-quick-edit-form]').first().waitFor({state: 'hidden'});
    await own.context.close();
  });

  // Work 94: what the composer keeps is with the account, in each of its
  // browsers, and is posted once. A page that comes too late says so, and has
  // the words still.
  await step('A kept text in two browsers', async () => {
    const at = async (width, height, remember) => {
      const context = await browser.newContext({viewport: {width, height}});
      const tab = await context.newPage();
      tab.setDefaultTimeout(15000);
      tab.on('dialog', (dialog) => dialog.accept());
      tab.on('pageerror', (error) => result.errors.push(tab.url() + ': ' + error.message));
      await tab.goto(base + '/admin/login.php'); await tab.fill('[name=username]', 'owner'); await tab.fill('[name=password]', password);
      if (remember) { await tab.check('[name=remember_me]'); }
      await Promise.all([tab.waitForNavigation(), tab.locator('button[type=submit]').first().click()]);
      const body = tab.locator('[data-stream-body]').first();
      return {
        context, tab, body,
        home: async () => { await tab.goto(base + '/'); return [await body.inputValue(), await tab.locator('.stream-compose-kept-message').allTextContents()]; },
        advanced: async (slug) => { await tab.locator('[data-stream-more-menu] summary').first().click(); await tab.locator('[data-stream-advanced-toggle]').first().click(); await tab.fill('#stream_slug_front', slug); },
        press: async () => {
          await tab.evaluate(() => document.querySelectorAll('[data-composer-error]').forEach((line) => { line.textContent = ''; }));
          const posted = Promise.race([tab.waitForNavigation().then(() => 'posted'), tab.locator('[data-composer-error]:not(:empty)').first().waitFor().then(() => '')]);
          await tab.locator('[data-stream-primary-submit]').first().click();
          return await posted || (await tab.locator('[data-composer-error]').first().textContent());
        },
      };
    };
    const desk = await at(1440, 900, false); const phone = await at(390, 844, true);
    const inStream = () => desk.tab.evaluate(async () => { const page = new DOMParser().parseFromString(await (await fetch('/stream/')).text(), 'text/html'); return Array.from(page.querySelectorAll('.stream-card-content, [data-stream-quick-edit-content]')).map((card) => card.textContent.trim()).filter((text) => text.startsWith('Kept')); });
    const keep = async (words) => {
      await desk.home(); await desk.body.fill(words); await desk.advanced('stream'); await desk.press();
      const seen = [await desk.home(), await phone.home()];
      await desk.advanced(''); await phone.advanced('');
      return seen;
    };
    const line = ['This text was not posted yet. Post it or discard it.'];
    same(await keep('Kept for both.'), [['Kept for both.', line], ['Kept for both.', line]], 'A refused text is in the composer of the other browser too');
    await desk.body.fill('Kept for both, and edited.');
    const first = [await desk.press(), await phone.press(), await phone.body.inputValue()];
    same(first, ['posted', 'This text was saved already, from another tab or browser. What you sent now was not. It is still here. Send it again to save it too.', 'Kept for both.'], 'Posted from one, the other says so, posts nothing and keeps the words');
    same([(await desk.home())[0], await inStream()], ['', ['Kept for both, and edited.']], 'and the text doesn\'t come back');
    same([await phone.press(), await inStream()], ['posted', ['Kept for both.', 'Kept for both, and edited.']], 'Pressed again there, they are posted');
    await keep('Kept, and discarded.');
    await Promise.all([desk.tab.waitForNavigation(), desk.tab.locator('.stream-compose-discard').click()]);
    const told = await phone.press();
    same([told, await phone.body.inputValue(), (await desk.home())[0]], ['This text was discarded in another tab or browser, so it was not posted. It is still here. Send it again to post it.', 'Kept, and discarded.', ''], 'Discarded in one, the other says so and keeps the words');
    await Promise.all([phone.tab.waitForNavigation(), phone.tab.locator('.stream-compose-discard').click()]);
    same([(await phone.home())[0], (await inStream()).length], ['', 2], 'Discard there lets go of them');
    // Changed on both pages: refused at the desk, posted from the phone, and then the desk goes on.
    await keep('Kept, and changed on both.');
    const slug = (words) => desk.tab.fill('#stream_slug_front', words);
    await slug('stream'); await desk.body.fill('Kept, and changed at the desk.'); await desk.press();
    same(await desk.tab.evaluate(() => Array.from(document.querySelectorAll('input[name=composer_from]')).map((field) => field.value)), Array(2).fill(crypto.createHash('sha256').update('Kept, and changed at the desk.').digest('hex')), 'After a refused Post, the page and its Discard go by the words that were sent');
    await phone.body.fill('Kept, and changed on the phone.'); const there = [await phone.press(), (await phone.home())[0]];
    await desk.body.fill('Kept, and changed at the desk again.'); await desk.press(); await slug('');
    same([there, await desk.press(), (await desk.home())[0], (await phone.home())[0], (await inStream()).filter((text) => /changed/.test(text)).sort()], [['posted', 'Kept, and changed at the desk.'], 'posted', '', '', ['Kept, and changed at the desk again.', 'Kept, and changed on the phone.']], 'Changed on both, each page keeps and posts its own');
    // The phone's sign-in ends, and its remembered device signs it in again with the next press.
    await keep('Kept past a sign-in.');
    const cookies = await phone.context.cookies();
    await phone.context.clearCookies({name: cookies.find((cookie) => cookie.name.startsWith('bms_session')).name});
    const late = [await desk.press(), await phone.press()];
    same([late, (await inStream()).filter((text) => text === 'Kept past a sign-in.').length], [['posted', 'posted'], 1], 'A page whose sign-in ended meanwhile doesn\'t post it a second time');
    same(/This text was saved already, from another tab or browser\./.test(await phone.tab.textContent('body')), true, 'and is told that it is saved');
    await desk.context.close(); await phone.context.close();
  });

  await step('On a phone', async () => {
    const phone = await browser.newContext({viewport: {width: 390, height: 844}, isMobile: true, hasTouch: true});
    const small = await phone.newPage();
    small.setDefaultTimeout(15000);
    await signIn(small);
    // How far to the right anything on the page goes, and how wide it is.
    const edges = (selector) => small.evaluate((selector) => [document.documentElement.scrollWidth, Math.max(...Array.from(document.querySelectorAll(selector + ', ' + selector + ' *')).map((node) => Math.round(node.getBoundingClientRect().right))) <= 390], selector);
    await small.goto(base + '/admin/media-edit.php?id=' + ids.media);
    await small.locator('.media-troubleshooting-details summary').click();
    same(await edges('.media-edit-layout'), [390, true], 'Edit Media fits the screen, with a long file name and its details open');
    await small.goto(base + '/?compose=1#stream-composer');
    await small.locator('[data-stream-body]').first().click();
    await small.locator('[data-local-places-toggle]').first().click();
    await small.locator('[data-place-select]').first().selectOption(String(ids.place));
    await small.locator('.local-places-selected.is-selected').first().waitFor();
    same(await edges('[data-stream-form] .local-places-picker'), [390, true], 'The composer fits the screen with a place chosen');
    same(await small.evaluate(() => Math.round(document.querySelector('[data-stream-form]').getBoundingClientRect().right) <= 390), true, 'and so does its whole form');
    await phone.close();
    // The narrowest phones (Work 87): the More menu, and a player in a post,
    // which has no size of its own here, so the browser's of 300 pixels.
    await page.goto(base + '/');
    await page.locator('[data-stream-body]').first().fill('A film.\n\n[A film](/media/2026/01/film.mp4)');
    await Promise.all([page.waitForNavigation(), page.locator('[data-stream-primary-submit]').first().click()]);
    for (const width of [320, 360]) {
      const narrow = await browser.newContext({viewport: {width, height: 640}, isMobile: true, hasTouch: true});
      const tiny = await narrow.newPage();
      tiny.setDefaultTimeout(15000);
      await signIn(tiny);
      await tiny.goto(base + '/?compose=1#stream-composer');
      await tiny.locator('[data-stream-body]').first().click();
      await tiny.locator('[data-stream-more-menu] summary').first().click();
      same(await tiny.evaluate(() => { const menu = document.querySelector('.stream-compose-more-menu').getBoundingClientRect(); return [menu.left >= 0, menu.right <= window.innerWidth, menu.width > 200]; }), [true, true, true], 'The More menu fits a screen of ' + width + ' pixels');
      same(await tiny.evaluate(() => { const film = document.querySelector('.stream-card video'); return film.getBoundingClientRect().right <= film.parentElement.getBoundingClientRect().right + 0.5; }), true, 'A film is no wider than its post on a screen of ' + width + ' pixels');
      await narrow.close();
    }
    same(await page.evaluate(() => Math.round(document.querySelector('.stream-card video').getBoundingClientRect().width)), 300, 'On a wide one it keeps its own size');
  });

  await browser.close();
  fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result));
})().catch((error) => { console.error(error); process.exitCode = 1; });
