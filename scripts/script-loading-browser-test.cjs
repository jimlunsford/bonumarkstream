// Checks in Chrome, under the site's Content Security Policy, the behavior
// that moved between scripts in Work 59B and the interactions the Admin and
// public scripts provide. Started by scripts/script-loading-runtime-test.php
// against a disposable install.
//
//   node script-loading-browser-test.cjs <base URL> <JSON arguments> <report directory>
//
// Arguments: suite ("admin", the default, "public" or "more"), password (the
// owner's), and files (a directory of files to choose). For the admin suite,
// the records: media (id), revision (id), slug (the revised post), post and
// page (the editors' file names), place (id), waiting (the path of the
// Markdown Folders file at the Stream Post's place, which the last step
// writes); Chrome reports the device at the saved place. For the public suite, on a public-tour site
// (scripts/fixtures/public-tour.php), commenterPassword (Robin's). For the
// more suite, change: a PHP file that publishes and removes posts while a page
// is open. Writes
// results.json:
//
// admin suite
//   copy         per screen and button, the text Chrome copied, the field's
//                value, and the button's label once it copied
//   mediaPicker  per editor and Add Media button (label and toolbar or
//                card), whether the picker opened and its title, the control
//                that had focus once it opened and whether that is the
//                picker's selected tab, and whether Escape, then Close,
//                closed it and gave focus back to the button; under
//                <editor>-library, the same for the first button when the
//                picker opens again after Media Library was chosen
//   media        Media's first card as its checkbox is checked and cleared
//                (is-selected, background and border colors), every card's
//                is-selected after Select all shown and after clearing it,
//                and the details dialog (modal, name, focus, Escape)
//   pageUrl      the Page URL card (hidden, its Screen Options toggle), its
//                previews, whether the script shows the live URL warning and
//                whether Chrome draws it, as the slug changes and back, and
//                on a new Page as the title is typed
//   confirm      per screen, the question its data-confirm form asked, and
//                whether declining it kept the screen
//   heartbeat    the Admin's scheduled-post heartbeat: its first request's
//                method, whether it sent the screen's CSRF token, and the
//                HTTP status of the runner's answer
//   gallery      the Stream Post editor's gallery count line after adding a
//                photo, then after adding it again (text and is-error); the
//                upload status and gallery after uploading a text file, then
//                a photo, from the gallery's picker; under held-only.png and
//                held-insert.png, an upload the server holds: the upload
//                buttons while it is held and after, the uploads sent while
//                it was held and in all, the images it inserted, whether the
//                picker closed, and the picker's selected tab
//   places       Local Places' Find nearby (feedback, results), its layout
//                at 1440 and 390 pixels, and Find nearby where the device
//                refuses location, there and in the Stream Post editor's
//                picker (refusedPicker); the place editor (its preview empty,
//                with a typed name and cleared, the nearby check's status and
//                results, and its layout); the Stream Post editor's picker
//                (status, a nearby result's style, the place it selected);
//                the add-place dialog (fields, style, the saved place)
//   waitingFile  after Update Post at 390 by 844 pixels, with a newer
//                Markdown file waiting at the Stream Post's place: each
//                notice's text and left and right edges, the window's width
//                and the page's scroll width
//   tokens       the Admin color tokens the checks compare with
//
// public suite
//   visitor      per page a signed-out visitor opens (home, post, page), the
//                scripts it loaded, path and size in bytes, once the page
//                and Home's composer mount have loaded
//   places       the owner's Home: the scripts it loaded (load), then, after
//                a first press of Add location, the scripts that followed,
//                whether the picker shows, Add location's aria-expanded and
//                where focus is (opened); on a
//                second visit, the Local Places script elements and whether
//                its code ran, before and after focus moves into the
//                composer's text box (focused)
//   feed         Home's cards before and after Load More, Quick edit on a
//                loaded card, and Escape and Cancel on a first-page card
//                (and, for each, where focus went after it), and Move to
//                trash declined and confirmed
//   menu         where a click inside an open post actions menu, then on a
//                blank part of the card, leaves the page
//   profile      the Profile editor's links, Featured work and photos
//                editors (with where focus is after a photo moves to the
//                top, back, and to the bottom), and Robin's blank starter
//                rows; under saving, for the owner and for Robin, each save
//                with no Featured work, with an address and no title, the
//                same after another page and Back, with the address taken
//                out again and with both: whether Chrome
//                sent the form, the field it asked for, and the headline and
//                the number of items the page then has; and whether the title
//                is required as the row changes
//   viewer       the Profile's photos in their grid, and the photo viewer
//                on them and on a post's gallery: what it shows, keys and
//                buttons, focus, its boxes, the open class and overflow of
//                the body and the root element, where the mouse wheel
//                leaves the page with the viewer open and once it is closed
//                (scroll), and a second load of assets/stream.js
//   composer     Home's composer: its photo input, five photos refused,
//                three previewed, one removed and one moved, image sources
//                the policy allows, and the post it published
//
// more suite
//   per step, a page with Load More: the cards as it opened (opened), then
//   after each press (pressed), with the link's label and what the page said
//
//   violations   Content Security Policy reports
//   errors       page errors and failed steps
const {chromium} = require('playwright-core');
const {execFileSync} = require('child_process');
const fs = require('fs');
const path = require('path');

const [base, rawArguments, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = JSON.parse(rawArguments || '{}');
const suite = ['public', 'more'].includes(args.suite) ? args.suite : 'admin';
fs.mkdirSync(out, {recursive: true});
const result = suite === 'more' ? {steps: {}, violations: [], errors: []} : suite === 'public'
  ? {visitor: {}, places: {}, feed: {}, menu: {}, profile: {}, viewer: {}, composer: {}, violations: [], errors: []}
  : {copy: {}, mediaPicker: {}, media: {}, pageUrl: {}, confirm: {}, heartbeat: {}, gallery: {}, places: {}, waitingFile: {}, tokens: {}, violations: [], errors: []};

// Runs in the page: the computed color of each Admin color token.
const tokenColors = (names) => Object.fromEntries(names.map((name) => {
  const probe = document.createElement('span');
  probe.style.color = 'var(' + name + ')';
  document.body.appendChild(probe);
  const value = getComputedStyle(probe).color;
  probe.remove();
  return [name, value];
}));

// Runs in the page: a list editor's rows (those not hidden), whether its Add
// button is disabled and whether Chrome draws it, the limit message it shows,
// and where focus is.
const editorState = (element, selectors) => {
  const holder = element.hasAttribute(selectors.max) ? element : element.querySelector('[' + selectors.max + ']');
  const rows = Array.from(element.querySelectorAll(selectors.row)).filter((row) => !row.hidden);
  const add = element.querySelector(selectors.add);
  const limit = element.querySelector(selectors.limit);
  const active = document.activeElement;
  const row = active ? active.closest(selectors.row) : null;
  return {
    max: holder ? holder.getAttribute(selectors.max) : null,
    rows: rows.length,
    disabled: add ? add.disabled : null,
    addShown: add ? Boolean(add.getClientRects().length && getComputedStyle(add).visibility !== 'hidden') : null,
    limit: limit && limit.getClientRects().length && getComputedStyle(limit).visibility !== 'hidden' ? limit.textContent.trim() : '',
    focus: row ? 'row ' + (rows.indexOf(row) + 1) + ' ' + (active.name || active.tagName.toLowerCase()) : (active === add ? 'add' : (active ? active.tagName.toLowerCase() : '')),
  };
};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    // The device stands at the saved place, Loading Cafe.
    const context = await browser.newContext({viewport: {width: 1440, height: 900}, geolocation: {latitude: 33.4484, longitude: -112.074}});
    await context.grantPermissions(['clipboard-read', 'clipboard-write', 'geolocation'], {origin: base});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const watch = (target) => {
      target.setDefaultTimeout(15000);
      target.on('pageerror', (error) => result.errors.push(target.url() + ': ' + error.message));
      target.on('console', (message) => {
        if (/Content Security Policy|Refused to (execute|load)/i.test(message.text())) {
          result.violations.push(target.url() + ': ' + message.text());
        }
      });
    };
    const page = await context.newPage();
    watch(page);
    // Confirmations are declined unless a step accepts them; leaving an
    // edited form is allowed.
    let question = '';
    let acceptConfirm = false;
    page.on('dialog', async (dialog) => {
      if (dialog.type() === 'confirm') question = dialog.message();
      if (dialog.type() === 'beforeunload' || (dialog.type() === 'confirm' && acceptConfirm)) {
        await dialog.accept();
      } else {
        await dialog.dismiss();
      }
    });
    const step = async (label, callback) => {
      process.stdout.write(new Date().toISOString() + ' ' + label + '\n');
      try {
        await callback();
      } catch (error) {
        result.errors.push(label + ': ' + String(error.message || error).split('\n')[0]);
      }
    };
    const login = async (target) => {
      await target.goto(base + '/admin/login.php');
      await target.locator('[name=username]').fill('owner');
      await target.locator('[name=password]').fill(args.password);
      await Promise.all([target.waitForNavigation(), target.locator('button[type=submit]').click()]);
    };
    if (suite === 'more') {
      await moreSuite();
      await context.close();
      return;
    }
    await login(page);
    if (suite === 'public') {
      await publicSuite();
      await context.close();
      return;
    }
    result.tokens = await page.evaluate(tokenColors, ['--admin-selected', '--admin-accent', '--admin-surface-2', '--admin-border', '--admin-border-strong', '--admin-muted', '--admin-text', '--admin-danger']);

    // The heartbeat asks the scheduled-post runner 5 seconds after an Admin
    // screen opens, with the screen's CSRF token. The runner answers 400 to a
    // token it refuses. (The page never reads the answer's body, so neither
    // does this check: Chrome keeps it unread.)
    await step('Admin heartbeat', async () => {
      const answer = page.waitForResponse((response) => new URL(response.url()).pathname.endsWith('/admin/scheduled-runner.php'), {timeout: 12000});
      await page.goto(base + '/admin/index.php');
      const token = await page.locator('body').getAttribute('data-scheduled-runner-csrf');
      const response = await answer;
      const sent = new URLSearchParams(response.request().postData() || '').get('csrf_token');
      result.heartbeat = {status: response.status(), method: response.request().method(), token: token !== '' && sent === token};
    });

    // Copy buttons: click, then read what Chrome copied.
    const copy = async (screen, button, field) => {
      await page.evaluate(() => navigator.clipboard.writeText('(nothing copied)'));
      const label = (await button.textContent()).trim();
      await button.click();
      await page.waitForFunction((element) => element.textContent.trim() === 'Copied', await button.elementHandle(), {timeout: 3000}).catch(() => null);
      (result.copy[screen] = result.copy[screen] || {})[label] = {
        copied: await page.evaluate(() => navigator.clipboard.readText()),
        value: await field.inputValue(),
        label: (await button.textContent()).trim(),
      };
    };
    await step('media.php copy', async () => {
      await page.goto(base + '/admin/media.php');
      await page.locator('[data-media-details-open]').first().click();
      await page.locator('[data-media-details-dialog][open]').waitFor();
      await copy('media.php', page.locator('[data-media-details-dialog] [data-copy-target="media_detail_markdown"]'), page.locator('#media_detail_markdown'));
    });
    // Media's selection: a card follows its checkbox and Select all shown;
    // the details dialog is modal.
    await step('media.php selection', async () => {
      await page.goto(base + '/admin/media.php');
      const card = page.locator('[data-media-item]').first();
      const state = () => card.evaluate((element) => ({
        checked: element.querySelector('input[name="media_ids[]"]').checked,
        selected: element.classList.contains('is-selected'),
        background: getComputedStyle(element).backgroundColor,
        border: getComputedStyle(element).borderTopColor,
      }));
      const all = () => page.locator('[data-media-item]').evaluateAll((cards) => cards.map((element) => element.classList.contains('is-selected')));
      result.media.initial = await state();
      await card.locator('.media-library-select').click();
      result.media.checked = await state();
      await card.locator('.media-library-select').click();
      result.media.cleared = await state();
      await page.locator('[data-media-select-all]').check();
      result.media.all = await all();
      await page.locator('[data-media-select-all]').uncheck();
      result.media.none = await all();
      const trigger = card.locator('[data-media-details-open]');
      await trigger.click();
      await page.locator('[data-media-details-dialog][open]').waitFor({timeout: 3000});
      await page.waitForFunction(() => document.activeElement && document.activeElement.closest('[data-media-details-dialog]'), null, {timeout: 3000}).catch(() => null);
      result.media.dialog = await page.evaluate(() => {
        const dialog = document.querySelector('[data-media-details-dialog]');
        return {
          modal: dialog.matches(':modal'),
          name: (dialog.querySelector('[data-media-detail-name]') || {}).textContent || '',
          focus: Boolean(document.activeElement && document.activeElement.closest('[data-media-details-dialog]')),
        };
      });
      result.media.dialog.expected = await card.getAttribute('data-media-name');
      await page.keyboard.press('Escape');
      result.media.dialog.closed = await page.waitForFunction(() => !document.querySelector('[data-media-details-dialog]').open, null, {timeout: 3000}).then(() => true, () => false);
      result.media.dialog.returned = await trigger.evaluate((element) => document.activeElement === element);
    });
    await step('media-edit.php copy', async () => {
      await page.goto(base + '/admin/media-edit.php?id=' + args.media);
      await copy('media-edit.php', page.locator('[data-copy-target="media_markdown"]'), page.locator('#media_markdown'));
      await copy('media-edit.php', page.locator('[data-copy-target="media_url"]'), page.locator('#media_url'));
    });

    // Runs in the page: the control that has focus in the open media picker,
    // and whether it is the picker's selected tab.
    const focusInPicker = () => {
      const panel = document.querySelector('.media-picker:not([hidden]) .media-picker-panel');
      const active = document.activeElement;
      const name = (node) => !node || node === document.body ? 'the page' : (node.getAttribute('aria-label') || node.textContent || node.tagName).trim().replace(/\s+/g, ' ');
      return {
        focused: (panel && panel.contains(active) ? 'in the picker: ' : 'outside the picker: ') + name(active),
        selected: Boolean(panel && panel.contains(active) && active.matches('[role="tab"][data-media-tab][aria-selected="true"]')),
      };
    };

    // In the editors: the address Copy button, and each Add Media button opens
    // the editor's media picker. A button in a closed sidebar card is clicked
    // after opening the card, and the Markdown toolbar's in Markdown mode, as
    // the owner would.
    const reveal = async (button) => {
      const card = button.locator('xpath=ancestor::section[contains(concat(" ", normalize-space(@class), " "), " side-card ")][1]');
      if (await card.count() && await card.evaluate((element) => element.classList.contains('is-collapsed'))) {
        await card.locator('[data-side-card-toggle]').click();
      }
      if (!await button.isVisible()) {
        const mode = await button.evaluate((element) => element.closest('.markdown-toolbar') ? 'markdown' : element.closest('.visual-toolbar') ? 'visual' : '');
        if (mode) await page.locator('[data-editor-mode="' + mode + '"]').click();
      }
    };
    for (const [screen, url, field] of [['edit.php', '/admin/edit.php?id=' + args.postId, 'stream_final_url'], ['page-edit.php', '/admin/page-edit.php?id=' + args.pageId, 'page_final_url']]) {
      await step(screen + ' Copy', async () => {
        await page.goto(base + url);
        await page.locator('[data-side-card-toggle]').first().waitFor({state: 'attached'});
        const button = page.locator('[data-copy-target="' + field + '"]');
        await reveal(button);
        await copy(screen, button, page.locator('#' + field));
      });
      await step(screen + ' Add Media', async () => {
        await page.goto(base + url);
        await page.locator('[data-side-card-toggle]').first().waitFor({state: 'attached'});
        const count = await page.locator('[data-open-media-picker]').count();
        result.mediaPicker[screen] = [];
        for (let index = 0; index < count; index++) {
          const button = page.locator('[data-open-media-picker]').nth(index);
          await reveal(button);
          await button.click();
          const opened = await page.locator('.media-picker:not([hidden])').waitFor({timeout: 3000}).then(() => true, () => false);
          const entry = {
            button: (await button.textContent()).trim(),
            place: await button.evaluate((element) => element.closest('.markdown-toolbar') ? 'Markdown toolbar' : element.closest('.visual-toolbar') ? 'Visual toolbar' : 'Media tools card'),
            opened,
            title: opened ? (await page.locator('.media-picker:not([hidden]) #media-picker-title').textContent()).trim() : '',
            focused: '',
            selected: false,
            escape: false,
            focus: false,
            close: false,
            closeFocus: false,
          };
          result.mediaPicker[screen].push(entry);
          if (opened) {
            // Focus is on the picker's selected tab.
            Object.assign(entry, await page.evaluate(focusInPicker));
            // Escape closes the picker and gives focus back to the button.
            await page.keyboard.press('Escape');
            entry.escape = await page.locator('.media-picker[hidden]').waitFor({state: 'attached', timeout: 3000}).then(() => true, () => false);
            entry.focus = entry.escape && await button.evaluate((element) => document.activeElement === element);
            if (!entry.escape) {
              await page.locator('.media-picker:not([hidden]) .media-picker-panel [data-close-media-picker]').click();
              await page.locator('.media-picker[hidden]').waitFor({state: 'attached', timeout: 3000});
            }
            // So does its Close button.
            await button.click();
            await page.locator('.media-picker:not([hidden])').waitFor({timeout: 3000});
            await page.locator('.media-picker:not([hidden]) .media-picker-panel [data-close-media-picker]').click();
            entry.close = await page.locator('.media-picker[hidden]').waitFor({state: 'attached', timeout: 3000}).then(() => true, () => false);
            entry.closeFocus = entry.close && await button.evaluate((element) => document.activeElement === element);
          }
        }
        // The picker keeps the tab chosen last: opened again after Media
        // Library was chosen, focus is on Media Library.
        const button = page.locator('[data-open-media-picker]').first();
        await reveal(button);
        await button.click();
        await page.locator('.media-picker:not([hidden]) [data-media-tab="library"]').click();
        await page.locator('.media-picker:not([hidden]) .media-picker-panel [data-close-media-picker]').click();
        await page.locator('.media-picker[hidden]').waitFor({state: 'attached', timeout: 3000});
        await button.click();
        const opened = await page.locator('.media-picker:not([hidden])').waitFor({timeout: 3000}).then(() => true, () => false);
        result.mediaPicker[screen + '-library'] = Object.assign({button: (await button.textContent()).trim(), opened}, opened ? await page.evaluate(focusInPicker) : {});
        if (opened) {
          await page.keyboard.press('Escape');
          await page.locator('.media-picker[hidden]').waitFor({state: 'attached', timeout: 3000});
          result.mediaPicker[screen + '-library'].focus = await button.evaluate((element) => document.activeElement === element);
        }
      });
    }

    // The Page URL card: shown by default, its previews follow the slug,
    // and a new Page's follow its title.
    await step('page-edit.php Page URL', async () => {
      await page.goto(base + '/admin/page-edit.php?id=' + args.pageId);
      const card = page.locator('[data-editor-card="page-url"]');
      await card.waitFor({state: 'attached'});
      const previews = () => page.evaluate(() => {
        const warning = document.querySelector('[data-page-slug-warning]');
        return {
          slug: document.querySelector('[data-page-slug-input]').value,
          permalink: document.querySelector('[data-page-permalink-preview]').textContent.trim(),
          finalUrl: document.querySelector('[data-page-final-url-input]').value,
          warning: Boolean(warning && !warning.hidden),
          warningShown: Boolean(warning && warning.getClientRects().length && getComputedStyle(warning).visibility !== 'hidden'),
        };
      });
      result.pageUrl.card = {
        hidden: await card.evaluate((element) => element.hidden),
        toggle: await page.locator('[data-screen-card-toggle="page-url"]').evaluate((element) => element.checked),
      };
      const slug = page.locator('[data-page-slug-input]');
      await reveal(slug);
      result.pageUrl.initial = await previews();
      await slug.fill('loading-page-moved');
      result.pageUrl.moved = await previews();
      await slug.fill('loading-page');
      result.pageUrl.restored = await previews();
      await page.goto(base + '/admin/page-new.php');
      await page.locator('#page_title').fill('Fresh Page Title');
      result.pageUrl.fresh = await previews();
    });

    // The gallery's count line: a photo added from the library, then the same
    // photo again.
    const galleryAdd = page.locator('[data-open-media-picker][data-media-picker-mode="gallery"]');
    const galleryCount = page.locator('[data-editor-photo-gallery-count]');
    const galleryLine = async () => ({text: (await galleryCount.textContent()).trim(), error: await galleryCount.evaluate((element) => element.classList.contains('is-error'))});
    const galleryPaths = () => page.locator('[data-editor-photo-gallery-fields] input[name="media_gallery[]"]').evaluateAll((inputs) => inputs.map((input) => input.value));
    await step('edit.php gallery', async () => {
      await page.goto(base + '/admin/edit.php?id=' + args.postId);
      await page.locator('[data-side-card-toggle]').first().waitFor({state: 'attached'});
      await reveal(galleryAdd);
      result.gallery.initial = await galleryLine();
      for (const attempt of ['added', 'again']) {
        await galleryAdd.click();
        await page.locator('.media-picker:not([hidden]) [data-media-tab="library"]').click();
        await page.locator('.media-picker:not([hidden]) [data-insert-media]').first().click();
        await page.waitForTimeout(300);
        result.gallery[attempt] = await galleryLine();
      }
      await page.locator('.media-picker:not([hidden]) .media-picker-panel [data-close-media-picker]').click();
    });
    // The gallery's picker uploads only images: a text file is refused, a
    // photo is uploaded and added.
    await step('edit.php gallery upload', async () => {
      const status = page.locator('.media-picker:not([hidden]) [data-media-upload-status]');
      const upload = async (name) => {
        await page.locator('.media-picker:not([hidden]) input[name="media_file"]').setInputFiles(path.join(args.files, name));
        await page.locator('.media-picker:not([hidden]) [data-media-upload-insert]').click();
      };
      await galleryAdd.click();
      await page.locator('.media-picker:not([hidden]) [data-media-tab="upload"]').click();
      await upload('gallery-note.txt');
      await page.waitForFunction(() => {
        const element = document.querySelector('.media-picker:not([hidden]) [data-media-upload-status]');
        return element && element.textContent.trim() !== '' && !/^Uploading/.test(element.textContent.trim());
      }, null, {timeout: 10000});
      result.gallery.text = {status: (await status.textContent()).trim(), line: await galleryLine(), paths: await galleryPaths()};
      await upload('gallery-photo.png');
      const closed = await page.locator('.media-picker[hidden]').waitFor({state: 'attached', timeout: 10000}).then(() => true, () => false);
      result.gallery.photo = {closed, line: await galleryLine(), paths: await galleryPaths()};
    });
    // An upload in progress (Work 66D): the server holds each upload until
    // the step lets it through. While one is held, both upload buttons are
    // disabled, and the other button, pressed during it, sends nothing. The
    // upload inserts its file only if it started with Upload and Insert:
    // Upload Only, then Upload and Insert during it, stores the file once and
    // inserts nothing; Upload and Insert, then Upload Only during it, stores
    // and inserts it once.
    for (const [name, first, second] of [['held-only.png', 'data-media-upload-only', 'data-media-upload-insert'], ['held-insert.png', 'data-media-upload-insert', 'data-media-upload-only']]) {
      await step('edit.php upload in progress (' + name + ')', async () => {
        await page.goto(base + '/admin/edit.php?id=' + args.postId);
        await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
        const posts = [];
        let release;
        const held = new Promise((resolve) => { release = resolve; });
        await page.route('**/admin/media-picker.php*', async (route) => {
          if (route.request().method() === 'POST') {
            posts.push(route.request().url());
            await held;
          }
          await route.continue();
        });
        // Images in the editor: in the visual editor and in the Markdown.
        const images = () => page.evaluate(() => {
          const visual = document.querySelector('#visual-editor');
          const textarea = document.querySelector('#body_markdown');
          return (visual ? visual.querySelectorAll('img').length : 0) + (textarea ? (textarea.value.match(/!\[/g) || []).length : 0);
        });
        const buttons = () => page.evaluate(() => {
          const picker = document.querySelector('[data-media-picker]');
          return {insert: picker.querySelector('[data-media-upload-insert]').disabled, only: picker.querySelector('[data-media-upload-only]').disabled};
        });
        const opener = page.locator('[data-open-media-picker]').first();
        await reveal(opener);
        const before = await images();
        await opener.click();
        await page.locator('.media-picker:not([hidden]) [data-media-tab="upload"]').click();
        await page.locator('.media-picker:not([hidden]) input[name="media_file"]').setInputFiles(path.join(args.files, name));
        await page.locator('.media-picker:not([hidden]) [' + first + ']').click();
        for (let waited = 0; posts.length === 0 && waited < 10000; waited += 50) {
          await page.waitForTimeout(50);
        }
        const during = await buttons();
        // The other button, pressed as a person would, without waiting for it.
        await page.locator('.media-picker:not([hidden]) [' + second + ']').evaluate((button) => button.click());
        await page.waitForTimeout(500);
        const sentWhileHeld = posts.length;
        release();
        // Every upload sent has its answer.
        await page.waitForFunction(() => {
          const status = document.querySelector('[data-media-upload-status]');
          return status && !/^Uploading/.test(status.textContent.trim());
        }, null, {timeout: 10000});
        await page.waitForTimeout(1500);
        result.gallery[name] = {
          during,
          sentWhileHeld,
          sent: posts.length,
          inserted: (await images()) - before,
          closed: await page.locator('[data-media-picker][hidden]').count() === 1,
          after: await buttons(),
          tab: await page.evaluate(() => ((document.querySelector('[data-media-picker] [role="tab"][aria-selected="true"]') || {}).textContent || '').trim()),
        };
        await page.unroute('**/admin/media-picker.php*');
        if (!result.gallery[name].closed) {
          await page.locator('.media-picker:not([hidden]) .media-picker-panel [data-close-media-picker]').click();
        }
      });
    }

    // Confirmations on the revision screens.
    for (const [screen, url] of [['revisions.php', '/admin/revisions.php?post_id=' + args.postId + '&view=' + args.revision], ['compare-revision.php', '/admin/compare-revision.php?id=' + args.revision]]) {
      await step(screen + ' confirmation', async () => {
        await page.goto(base + url);
        const form = page.locator('form[data-confirm]').first();
        question = '';
        await form.locator('button[type=submit]').first().click();
        await page.waitForTimeout(500);
        result.confirm[screen] = {question, expected: await form.getAttribute('data-confirm'), kept: page.url() === base + url};
      });
    }
    // Local Places (assets/admin-places.js) and the Stream Post editor's
    // picker (assets/local-places.js).
    const settled = (selector, busy, target = page) => target.waitForFunction(([selector, busy]) => {
      const element = document.querySelector(selector);
      return element && element.textContent.trim() !== '' && !new RegExp(busy).test(element.textContent);
    }, [selector, busy], {timeout: 10000});
    // Measures at 1440 by 900 pixels, then at 390 by 844.
    const atSizes = async (measure) => {
      const sizes = {desktop: await measure()};
      await page.setViewportSize({width: 390, height: 844});
      sizes.phone = await measure();
      await page.setViewportSize({width: 1440, height: 900});
      return sizes;
    };
    await step('places.php Find nearby', async () => {
      await page.goto(base + '/admin/places.php');
      await page.locator('[data-places-nearby-find]').click();
      await settled('[data-places-nearby-feedback]', 'Finding|Checking');
      result.places.directory = {
        feedback: (await page.locator('[data-places-nearby-feedback]').textContent()).trim(),
        results: (await page.locator('[data-places-nearby-results]').textContent()).replace(/\s+/g, ' ').trim(),
      };
    });
    // The directory's records and search form at both sizes.
    await step('places.php layout', async () => {
      await page.goto(base + '/admin/places.php');
      result.places.layout = await atSizes(() => page.evaluate(() => {
        const box = (element) => {
          const r = element.getBoundingClientRect();
          return {left: Math.round(r.left), top: Math.round(r.top), right: Math.round(r.right), bottom: Math.round(r.bottom), width: Math.round(r.width)};
        };
        const records = Array.from(document.querySelectorAll('.places-record'));
        const record = records[0];
        const form = document.getElementById('places_q').form;
        return {
          records: records.length,
          parts: ['.places-record-main', '.places-record-category', '.places-record-display', '.places-record-actions'].map((selector) => box(record.querySelector(selector))),
          gap: records.length > 1 ? Math.round(records[1].getBoundingClientRect().top - records[0].getBoundingClientRect().bottom) : null,
          radius: getComputedStyle(record).borderTopLeftRadius,
          header: getComputedStyle(document.querySelector('.places-record-header')).display,
          label: getComputedStyle(record.querySelector('.places-mobile-label')).display,
          fields: ['input[name="q"]', 'select[name="category"]', 'button[type="submit"]'].map((selector) => box(form.querySelector(selector))),
        };
      }));
    });
    // Find nearby where the device refuses location: a context without the
    // permission.
    await step('places.php location refused', async () => {
      const refused = await browser.newContext({viewport: {width: 1440, height: 900}});
      await refused.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
      const other = await refused.newPage();
      watch(other);
      await login(other);
      await other.goto(base + '/admin/places.php');
      await other.locator('[data-places-nearby-find]').click();
      await settled('[data-places-nearby-feedback]', 'Finding|Checking', other);
      result.places.refused = await other.evaluate(() => {
        const feedback = document.querySelector('[data-places-nearby-feedback]');
        return {
          text: feedback.textContent.trim(),
          error: feedback.classList.contains('is-error'),
          color: getComputedStyle(feedback).color,
          border: getComputedStyle(feedback).borderTopColor,
          results: document.querySelector('[data-places-nearby-results]').hidden,
          ready: !document.querySelector('[data-places-nearby-find]').disabled,
        };
      });
      // The Stream Post editor's picker (assets/local-places.js): its Find
      // nearby can be pressed again after the refusal (Work 66D).
      await other.goto(base + '/admin/edit.php?id=' + args.postId);
      await other.locator('.editor-location-card [data-side-card-toggle]').waitFor({state: 'attached'});
      if (await other.locator('.editor-location-card.is-collapsed').count()) {
        await other.locator('.editor-location-card [data-side-card-toggle]').click();
      }
      await other.locator('.editor-location-card [data-place-nearby]').click();
      await settled('.editor-location-card [data-place-status]', 'Finding', other);
      result.places.refusedPicker = await other.evaluate(() => ({
        text: document.querySelector('.editor-location-card [data-place-status]').textContent.trim(),
        ready: !document.querySelector('.editor-location-card [data-place-nearby]').disabled,
      }));
      await refused.close();
    });
    await step('place-edit.php', async () => {
      await page.goto(base + '/admin/place-edit.php');
      const preview = () => page.evaluate(() => {
        const shown = (element) => Boolean(element.getClientRects().length && getComputedStyle(element).visibility !== 'hidden');
        const container = document.querySelector('[data-place-preview-container]');
        const marker = container.querySelector('svg').parentElement;
        const primary = container.querySelector('strong');
        const icon = marker.querySelector('svg').getBoundingClientRect();
        return {
          text: primary.textContent.trim(),
          placeholder: primary.classList.contains('is-placeholder'),
          color: getComputedStyle(primary).color,
          weight: getComputedStyle(primary).fontWeight,
          empty: container.classList.contains('is-empty'),
          border: getComputedStyle(container).borderTopColor,
          markerHidden: marker.hidden,
          markerShown: shown(marker),
          secondaryHidden: container.querySelector('[data-place-preview-secondary]').hidden,
          secondaryShown: shown(container.querySelector('[data-place-preview-secondary]')),
          icon: {width: Math.round(icon.width), height: Math.round(icon.height), fill: getComputedStyle(marker.querySelector('svg')).fill, stroke: getComputedStyle(marker.querySelector('svg')).strokeWidth},
        };
      });
      result.places.editor = {empty: await preview()};
      await page.locator('#place_name').fill('Loading Bakery');
      result.places.editor.filled = await preview();
      result.places.editor.preview = result.places.editor.filled.text;
      await page.locator('#place_latitude').fill('33.4485');
      await page.locator('#place_longitude').fill('-112.0741');
      await page.getByRole('button', {name: 'Check for nearby saved places'}).click();
      await settled('[data-place-admin-status]', 'Checking');
      result.places.editor.status = (await page.locator('[data-place-admin-status]').textContent()).trim();
      result.places.editor.results = (await page.locator('[data-place-editor-nearby-results]').textContent()).replace(/\s+/g, ' ').trim();
      await page.locator('#place_name').fill('');
      result.places.editor.cleared = await preview();
      // The form and the preview rail, side by side or one after the other.
      result.places.editor.layout = await atSizes(() => page.evaluate(() => {
        const box = (element) => {
          const r = element.getBoundingClientRect();
          return {left: Math.round(r.left), top: Math.round(r.top), right: Math.round(r.right), bottom: Math.round(r.bottom), width: Math.round(r.width)};
        };
        return {main: box(document.querySelector('.places-editor-main')), rail: box(document.querySelector('.places-editor-rail'))};
      }));
    });
    await step('edit.php Local Places picker', async () => {
      await page.goto(base + '/admin/edit.php?id=' + args.postId);
      await page.locator('.editor-location-card [data-side-card-toggle]').waitFor({state: 'attached'});
      if (await page.locator('.editor-location-card.is-collapsed').count()) {
        await page.locator('.editor-location-card [data-side-card-toggle]').click();
      }
      await page.locator('.editor-location-card [data-place-nearby]').click();
      await settled('.editor-location-card [data-place-status]', 'Finding');
      result.places.picker = {status: (await page.locator('.editor-location-card [data-place-status]').textContent()).trim()};
      const nearby = page.locator('.editor-location-card .local-places-nearby-result').first();
      result.places.picker.result = await nearby.evaluate((element) => {
        const style = getComputedStyle(element);
        return {minHeight: style.minHeight, padding: style.padding, radius: style.borderTopLeftRadius, background: style.backgroundColor};
      });
      await nearby.click();
      result.places.picker.selected = (await page.locator('.editor-location-card [data-place-selected-primary]').textContent()).trim();
    });
    // Last, as it saves a place at the device's location: the picker's
    // add-place dialog.
    await step('edit.php add place', async () => {
      await page.goto(base + '/admin/edit.php?id=' + args.postId);
      await page.locator('.editor-location-card [data-side-card-toggle]').waitFor({state: 'attached'});
      if (await page.locator('.editor-location-card.is-collapsed').count()) {
        await page.locator('.editor-location-card [data-side-card-toggle]').click();
      }
      await page.locator('.editor-location-card').getByRole('button', {name: 'Add a new place'}).click();
      const modal = page.locator('.editor-location-card').getByRole('dialog', {name: 'Add a place'});
      await modal.waitFor({timeout: 3000});
      await page.waitForFunction(() => document.activeElement && document.activeElement.matches('[data-place-new-name]'), null, {timeout: 3000}).catch(() => null);
      result.places.create = await modal.evaluate((element) => ({
        fields: Array.from(element.querySelectorAll('input:not([type="hidden"]), select, textarea')).map((field) => {
          const label = field.closest('label');
          return field.tagName.toLowerCase() + ': ' + (label ? label.textContent.replace(/\s+/g, ' ').trim() : '');
        }),
        radius: getComputedStyle(element).borderTopLeftRadius,
        focus: Boolean(document.activeElement && document.activeElement.matches('[data-place-new-name]')),
      }));
      await modal.getByLabel('Place name').fill('Loading Kiosk');
      await modal.getByLabel('Public location label').fill('Loading Corner');
      await modal.getByRole('button', {name: 'Save and use'}).click();
      await page.waitForFunction(() => {
        const element = document.querySelector('.editor-location-card [data-place-selected-primary]');
        return element && element.textContent.trim() !== '';
      }, null, {timeout: 10000});
      result.places.create.selected = {
        primary: (await page.locator('.editor-location-card [data-place-selected-primary]').textContent()).trim(),
        secondary: (await page.locator('.editor-location-card [data-place-selected-secondary]').textContent()).trim(),
        status: (await page.locator('.editor-location-card [data-place-status]').textContent()).trim(),
        closed: await modal.isHidden(),
      };
    });
    // Work 65C: Update Post on a phone, with a newer Markdown file waiting at
    // the Stream Post's place. The editor names where the file went, a path
    // too long for one line at this width, and its notices stay inside the
    // page.
    await step('edit.php waiting Markdown file', async () => {
      await page.setViewportSize({width: 390, height: 844});
      fs.writeFileSync(args.waiting, '---\ntitle: Loading post\nslug: loading-post\nstatus: published\n---\n\nA newer file, waiting to be imported.\n');
      await page.goto(base + '/admin/edit.php?id=' + args.postId);
      await Promise.all([page.waitForNavigation(), page.locator('.publish-main-button').first().click()]);
      result.waitingFile = await page.evaluate(() => ({
        notices: Array.from(document.querySelectorAll('.notice-stack .flash.notice')).map((notice) => {
          const box = notice.getBoundingClientRect();
          return {text: notice.querySelector('.notice-copy p').textContent.trim(), left: Math.round(box.left), right: Math.round(box.right)};
        }),
        width: window.innerWidth,
        scrollWidth: document.documentElement.scrollWidth,
      }));
      await page.setViewportSize({width: 1440, height: 900});
    });
    await context.close();

    async function moreSuite() {
      const change = (changes) => execFileSync('php', [args.change, JSON.stringify(changes)]);
      const link = page.locator('.pagination-load-more .pagination-older a');
      // The cards in the order they are shown, a pinned one outside the feed too.
      const cards = () => page.locator('[data-stream-card]').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-stream-url').replace(/^.*\/stream\/|\/$/g, '')));
      const press = async (into) => {
        await link.click();
        await page.waitForFunction(() => !document.querySelector('.stream-feed').hasAttribute('aria-busy'), null, {timeout: 10000});
        into.pressed.push({cards: await cards(), label: (await link.textContent()).trim(), said: (await page.locator('#stream-load-status').textContent()).trim()});
      };
      const open = async (name, address) => {
        await page.goto(base + address);
        return (result.steps[name] = {opened: await cards(), pressed: []});
      };
      const toTheEnd = async (into) => {
        for (let count = 0; count < 12 && await link.getAttribute('href') !== null; count++) await press(into);
      };
      await step('Nothing changes', async () => {
        await toTheEnd(await open('still', '/'));
      });
      await step('Posts are removed', async () => {
        const into = await open('removed', '/');
        // The page's last post is deleted for good.
        change({trash: ['more-02', 'more-03', 'more-04'], delete: ['more-05']});
        await toTheEnd(into);
      });
      await step('Posts are published', async () => {
        const into = await open('published', '/');
        change({publish: ['new-1', 'new-2', 'new-3', 'new-4', 'new-5']});
        await toTheEnd(into);
      });
      await step('A page that asks by number', async () => {
        const into = await open('numbered', '/');
        change({publish: ['new-6', 'new-7', 'new-8', 'new-9', 'new-10']});
        await link.evaluate((element) => element.setAttribute('data-load-more-url', element.getAttribute('href')));
        await press(into);
      });
      await step('A page of a network', async () => {
        const into = await open('network', '/');
        await page.route('**/index.php?**', (route) => route.fulfill({status: 200, contentType: 'text/html', body: '<!doctype html><title>Sign in</title><form><input name="room"></form>'}));
        await press(into);
        await page.unroute('**/index.php?**');
        await press(into);
      });
      await step('Pinned posts beside the feed', async () => {
        const into = await open('beside', '/');
        // As a layout with a place of their own for them has it.
        await page.evaluate(() => {
          const feed = document.querySelector('.stream-feed');
          feed.querySelectorAll('[data-stream-url$="/more-07/"], [data-stream-url$="/more-12/"]').forEach((card) => feed.parentNode.insertBefore(card, feed));
        });
        await toTheEnd(into);
      });
      await step('A search', async () => {
        const into = await open('search', '/search.php?q=harbor');
        change({trash: ['new-10', 'new-8']});
        await toTheEnd(into);
      });
      await step('Many of the same second', async () => {
        const into = await open('second', '/');
        while ((await cards()).filter((slug) => slug.startsWith('same-')).length < 2) await press(into);
        const same = (await cards()).filter((slug) => slug.startsWith('same-'));
        change({delete: same.slice(-1)});
        await toTheEnd(into);
      });
    }

    async function publicSuite() {
      // Home: Load More, then Quick edit and Move to trash on a card it added
      // and on a first-page card.
      const card = (url) => page.locator('.stream-feed [data-stream-card][data-stream-url="' + url + '"]');
      const cards = () => page.locator('.stream-feed [data-stream-card]').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-stream-url')));
      // Where focus is, named for the card: its post actions toggle or its
      // Quick edit button, or the focused element's tag.
      const focusIn = (target) => target.evaluate((element) => {
        const active = document.activeElement;
        if (active && active === element.querySelector('summary.stream-post-actions-toggle')) return 'actions toggle';
        if (active && active === element.querySelector('[data-stream-quick-edit-open]')) return 'Quick edit';
        return active ? active.tagName.toLowerCase() : '';
      });
      const openMenu = async (target) => {
        if (!await target.locator('details[data-stream-actions-menu]').evaluate((menu) => menu.open)) {
          await target.locator('summary.stream-post-actions-toggle').click();
        }
      };
      // The assets/… path of a script address.
      const scriptPath = (url) => new URL(url).pathname.replace(/^.*?\/(assets\/[^/]+\.js)$/, '$1');
      // A signed-out visitor's Home, a Stream Post and a Page: the scripts
      // each loads, with their sizes (Work 65G).
      await step('Visitor scripts', async () => {
        const visitor = await browser.newContext({viewport: {width: 1440, height: 900}});
        await visitor.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        try {
          for (const [label, address] of [['home', '/'], ['post', '/stream/harbor-walk/'], ['page', '/pages/about/']]) {
            const target = await visitor.newPage();
            watch(target);
            const responses = [];
            target.on('response', (response) => {
              if (response.request().resourceType() === 'script') responses.push(response);
            });
            await target.goto(base + address);
            // Home's composer mount asks the server once the page has loaded.
            await target.waitForLoadState('networkidle');
            result.visitor[label] = await Promise.all(responses.map(async (response) => ({path: scriptPath(response.url()), bytes: (await response.body()).length})));
            await target.close();
          }
        } finally {
          await visitor.close();
        }
      });
      // The owner's Home: the composer's Local Places picker loads when the
      // composer opens (Work 65G).
      await step('Local Places when the composer opens', async () => {
        const requested = [];
        const listener = (request) => {
          if (request.resourceType() === 'script') requested.push(scriptPath(request.url()));
        };
        const placesState = () => page.evaluate(() => ({
          elements: document.querySelectorAll('script[src*="assets/local-places.js"]').length,
          ran: typeof window.BonumarkLocalPlaces === 'object',
        }));
        page.on('request', listener);
        try {
          await page.goto(base + '/');
          await page.waitForLoadState('networkidle');
          result.places.load = requested.splice(0);
          const form = page.locator('[data-stream-form]').first();
          await form.locator('[data-local-places-toggle]').click();
          await page.waitForFunction(() => {
            const picker = document.querySelector('[data-stream-form] [data-local-places]');
            return Boolean(picker && !picker.hidden);
          }, null, {timeout: 5000}).catch(() => null);
          result.places.opened = await form.evaluate((element) => {
            const picker = element.querySelector('[data-local-places]');
            const toggle = element.querySelector('[data-local-places-toggle]');
            return {
              shown: Boolean(picker && !picker.hidden),
              expanded: toggle ? toggle.getAttribute('aria-expanded') : null,
              focus: document.activeElement === toggle ? 'Add location' : (picker && document.activeElement === picker.querySelector('[data-place-select]') ? 'place list' : (document.activeElement ? document.activeElement.tagName.toLowerCase() : '')),
            };
          });
          result.places.opened.scripts = requested.splice(0);
          // A second visit: focus moving into the composer opens it.
          await page.goto(base + '/');
          await page.waitForLoadState('networkidle');
          const before = await placesState();
          await page.locator('[data-stream-form] [data-stream-body]').first().focus();
          await page.waitForFunction(() => typeof window.BonumarkLocalPlaces === 'object', null, {timeout: 5000}).catch(() => null);
          result.places.focused = {before, after: await placesState()};
        } finally {
          page.off('request', listener);
        }
      });
      await step('Home Load More', async () => {
        await page.goto(base + '/');
        result.feed.first = await cards();
        await page.locator('.pagination-load-more .pagination-older a').click();
        await page.waitForFunction(() => /more posts? loaded/.test((document.getElementById('stream-load-status') || {}).textContent || ''), null, {timeout: 10000});
        result.feed.loaded = await cards();
      });
      await step('Quick edit on a loaded card', async () => {
        const target = card('/stream/plain-note/');
        await openMenu(target);
        await target.locator('[data-stream-quick-edit-open]').click();
        const form = target.locator('[data-stream-quick-edit-form]');
        const textarea = form.locator('[data-stream-quick-edit-textarea]');
        result.feed.quickEdit = {opened: await form.waitFor({timeout: 3000}).then(() => true, () => false)};
        if (!result.feed.quickEdit.opened) return;
        result.feed.quickEdit.focused = await page.waitForFunction((element) => document.activeElement === element, await textarea.elementHandle(), {timeout: 3000}).then(() => true, () => false);
        result.feed.quickEdit.contentHidden = await target.locator('[data-stream-quick-edit-content]').isHidden();
        await textarea.fill('Edited after Load More.');
        await form.locator('[data-stream-quick-edit-save]').click();
        result.feed.quickEdit.closed = await form.waitFor({state: 'hidden', timeout: 10000}).then(() => true, () => false);
        result.feed.quickEdit.text = (await target.locator('[data-stream-quick-edit-content]').textContent()).trim();
        result.feed.quickEdit.focus = await focusIn(target);
      });
      await step('Quick edit Escape on a first-page card', async () => {
        const target = card('/stream/quote-note/');
        const content = target.locator('[data-stream-quick-edit-content]');
        const before = (await content.textContent()).trim();
        await openMenu(target);
        const open = target.locator('[data-stream-quick-edit-open]');
        await open.click();
        const form = target.locator('[data-stream-quick-edit-form]');
        const textarea = form.locator('[data-stream-quick-edit-textarea]');
        result.feed.escape = {opened: await form.waitFor({timeout: 3000}).then(() => true, () => false)};
        if (!result.feed.escape.opened) return;
        // The box takes the focus a moment after it opens, with the caret at its end.
        await form.locator('[data-stream-quick-edit-textarea]:focus').waitFor({timeout: 3000});
        const saved = await textarea.inputValue();
        await textarea.fill('Not saved.');
        await textarea.press('Escape');
        result.feed.escape.closed = await form.isHidden();
        result.feed.escape.kept = (await content.textContent()).trim() === before && await content.isVisible();
        result.feed.escape.restored = await textarea.inputValue() === saved;
        result.feed.escape.focus = await focusIn(target);
      });
      await step('Quick edit Cancel on a first-page card', async () => {
        const target = card('/stream/quote-note/');
        const content = target.locator('[data-stream-quick-edit-content]');
        const before = (await content.textContent()).trim();
        await openMenu(target);
        await target.locator('[data-stream-quick-edit-open]').click();
        const form = target.locator('[data-stream-quick-edit-form]');
        result.feed.cancel = {opened: await form.waitFor({timeout: 3000}).then(() => true, () => false)};
        if (!result.feed.cancel.opened) return;
        await form.locator('[data-stream-quick-edit-textarea]:focus').waitFor({timeout: 3000});
        await form.locator('[data-stream-quick-edit-textarea]').fill('Not saved either.');
        await form.locator('[data-stream-quick-edit-cancel]').click();
        result.feed.cancel.closed = await form.isHidden();
        result.feed.cancel.kept = (await content.textContent()).trim() === before && await content.isVisible();
        result.feed.cancel.focus = await focusIn(target);
      });
      await step('Move to trash on a loaded card', async () => {
        const target = card('/stream/long-read/');
        const submit = target.locator('[data-stream-trash-submit]');
        const url = page.url();
        await openMenu(target);
        question = '';
        await submit.click();
        await page.waitForTimeout(500);
        result.feed.trash = {question, kept: await target.count() === 1 && page.url() === url};
        if (!result.feed.trash.kept) return;
        await openMenu(target);
        question = '';
        acceptConfirm = true;
        await submit.click();
        const removed = await target.waitFor({state: 'detached', timeout: 10000}).then(() => true, () => false);
        acceptConfirm = false;
        result.feed.trash.confirmed = {
          question,
          removed,
          stayed: page.url() === url,
          announcement: removed ? ((await page.locator('[data-stream-trash-announcement]').textContent().catch(() => '')) || '').trim() : '',
        };
      });
      await step('Move to trash on a first-page card', async () => {
        const target = card('/stream/quote-note/');
        await openMenu(target);
        question = '';
        await target.locator('[data-stream-trash-submit]').click();
        await page.waitForTimeout(500);
        result.feed.firstTrash = {question, kept: await target.count() === 1};
      });
      // A click inside the open actions menu stays on the page; a click on
      // a blank part of the card opens the post.
      await step('Post actions menu click', async () => {
        const target = card('/stream/quote-note/');
        await openMenu(target);
        const url = page.url();
        await target.locator('.stream-post-actions-popover').dispatchEvent('click');
        await page.waitForTimeout(700);
        result.menu.popover = page.url() === url ? 'stayed' : new URL(page.url()).pathname;
        await target.dispatchEvent('click');
        await page.waitForURL((address) => address.pathname === '/stream/quote-note/', {timeout: 5000}).catch(() => null);
        result.menu.blank = new URL(page.url()).pathname;
      });

      // The Profile editor: links, Featured work and photos.
      const linkEditor = {row: '[data-profile-link-row]', add: '[data-profile-link-add]', limit: '[data-profile-link-limit]', max: 'data-max-links'};
      const featuredEditor = {row: '[data-profile-featured-row]', add: '[data-profile-featured-add]', limit: '[data-profile-featured-limit]', max: 'data-max-featured'};
      const photoEditor = {row: '[data-profile-photo-row]', add: '[data-profile-photo-add]', limit: '[data-profile-photo-limit]', max: 'data-max-photos'};
      // Save Edit Profile with no Featured work, then with a row filled in part.
      const savingFeatured = async (view, who) => {
        const open = async () => {
          await view.goto(base + '/account.php?section=profile');
          return view.getByRole('heading', {name: 'Featured work', exact: true}).locator('xpath=ancestor::section[1]').locator('[data-profile-featured-row]');
        };
        const field = (rows, name) => rows.first().locator('[name="featured_items[' + name + '][]"]');
        const save = async () => {
          // The page asks whether it is still signed in before it sends the form.
          const posted = view.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('/account.php'), {timeout: 5000}).then(() => true, () => false);
          await view.locator('form.profile-edit-form button[type="submit"]', {hasText: 'Save Profile'}).click();
          if (!await posted) {
            return {sent: false, missing: await view.evaluate(() => (document.querySelector('form.profile-edit-form input:invalid') || {}).name || '')};
          }
          const rows = await open();
          return {sent: true, missing: '', headline: await view.locator('[name="headline"]').inputValue(), items: (await rows.locator('[name="featured_items[title][]"]').evaluateAll((inputs) => inputs.filter((input) => input.value !== '').length))};
        };
        const saved = {};
        let rows = await open();
        while (await rows.count() > 0) {
          await rows.first().locator('[data-profile-featured-remove]').click();
        }
        await view.locator('[name="headline"]').fill('No row, ' + who);
        await save();
        // The page now has its one empty row.
        rows = await open();
        await view.locator('[name="headline"]').fill('Saved with no Featured work, ' + who);
        saved.headline = await save();
        rows = await open();
        await field(rows, 'target').fill('https://example.org/work');
        saved.address = await save();
        // Another page, then Back: Chrome puts back what was typed.
        await view.goto(base + '/');
        await view.goBack();
        rows = view.getByRole('heading', {name: 'Featured work', exact: true}).locator('xpath=ancestor::section[1]').locator('[data-profile-featured-row]');
        const typed = await field(rows, 'target').inputValue();
        saved.back = Object.assign({typed}, await save());
        rows = await open();
        const required = () => field(rows, 'title').evaluate((title) => title.required);
        await field(rows, 'target').fill('');
        await field(rows, 'description').fill('Why it matters.');
        saved.required = {description: await required()};
        await field(rows, 'description').fill(' ');
        saved.required.spaces = await required();
        await field(rows, 'target').fill('https://example.org/work');
        await field(rows, 'type').selectOption('stream');
        saved.required.stream = await required();
        await field(rows, 'type').selectOption('external');
        saved.required.external = await required();
        await field(rows, 'target').fill('');
        saved.required.cleared = await required();
        saved.cleared = await save();
        rows = await open();
        await field(rows, 'target').fill('https://example.org/work');
        await field(rows, 'title').fill('Work elsewhere');
        saved.titled = await save();
        return saved;
      };
      await step('Profile links editor', async () => {
        await page.goto(base + '/account.php?section=profile');
        // The form's Links section, found by its heading.
        const editor = page.getByRole('heading', {name: 'Links', exact: true}).locator('xpath=ancestor::section[1]');
        // Hidden at the limit, and still read there.
        const add = editor.getByRole('button', {name: 'Add Link', exact: true, includeHidden: true});
        const state = () => editor.evaluate(editorState, linkEditor);
        result.profile.links = {initial: await state()};
        await add.click();
        result.profile.links.added = await state();
        for (let clicks = 0; clicks < 10 && !await add.isDisabled(); clicks++) {
          await add.click();
        }
        result.profile.links.full = await state();
        await editor.locator('[data-profile-link-row]').last().locator('[data-profile-link-remove]').click();
        result.profile.links.removed = await state();
      });
      await step('Profile Featured work editor', async () => {
        // The form's Featured work section, found by its heading.
        const editor = page.getByRole('heading', {name: 'Featured work', exact: true}).locator('xpath=ancestor::section[1]');
        const add = editor.getByRole('button', {name: 'Add featured item', exact: true});
        const row = (index) => editor.locator('[data-profile-featured-row]').nth(index);
        const fields = (target) => target.evaluate((element) => {
          const input = element.querySelector('[data-profile-featured-target]');
          const title = element.querySelector('[data-profile-featured-title]');
          return {type: element.querySelector('[data-profile-featured-type]').value, list: input.getAttribute('list') || '', placeholder: input.getAttribute('placeholder'), titleRequired: title.required, titlePlaceholder: title.getAttribute('placeholder')};
        });
        const state = () => editor.evaluate(editorState, featuredEditor);
        result.profile.featured = {initial: await state(), rows: []};
        for (let index = 0; index < result.profile.featured.initial.rows; index++) {
          result.profile.featured.rows.push(await fields(row(index)));
        }
        result.profile.featured.changed = {};
        for (const type of ['stream', 'page', 'external']) {
          await row(2).locator('[data-profile-featured-type]').selectOption(type);
          result.profile.featured.changed[type] = await fields(row(2));
        }
        await add.click();
        result.profile.featured.added = await state();
        result.profile.featured.added.fields = await fields(row(3));
        await row(3).locator('[data-profile-featured-remove]').click();
        result.profile.featured.removed = await state();
      });
      // Robin's Profile has no links or Featured work: one blank row each.
      await step('Profile starter rows', async () => {
        const robinContext = await browser.newContext({viewport: {width: 1440, height: 900}});
        await robinContext.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        const robin = await robinContext.newPage();
        watch(robin);
        await robin.goto(base + '/account.php');
        const form = robin.locator('form:has(input[name="action"][value="login"])');
        await form.locator('[name=username]').fill('robin');
        await form.locator('[name=password]').fill(args.commenterPassword);
        await Promise.all([robin.waitForNavigation(), form.locator('button[type=submit]').click()]);
        await robin.goto(base + '/account.php?section=profile');
        const focused = () => robin.evaluate(() => document.activeElement ? document.activeElement.name || '' : '');
        const links = robin.getByRole('heading', {name: 'Links', exact: true}).locator('xpath=ancestor::section[1]');
        const linkRows = links.locator('[data-profile-link-row]');
        result.profile.starter = {links: {rows: await linkRows.count(), blank: await linkRows.first().locator('input').evaluateAll((inputs) => inputs.every((input) => input.value === ''))}};
        await links.getByRole('button', {name: 'Add Link', exact: true}).click();
        result.profile.starter.links.afterAdd = await linkRows.count();
        result.profile.starter.links.focus = await focused();
        await linkRows.first().locator('input').first().fill('Notes');
        await links.getByRole('button', {name: 'Add Link', exact: true}).click();
        result.profile.starter.links.afterFilled = await linkRows.count();
        const featured = robin.getByRole('heading', {name: 'Featured work', exact: true}).locator('xpath=ancestor::section[1]');
        const featuredRows = featured.locator('[data-profile-featured-row]');
        result.profile.starter.featured = {rows: await featuredRows.count()};
        await featured.getByRole('button', {name: 'Add featured item', exact: true}).click();
        result.profile.starter.featured.afterAdd = await featuredRows.count();
        result.profile.starter.featured.focus = await focused();
        await featuredRows.first().locator('[data-profile-featured-target]').fill('https://example.org/notes');
        await featured.getByRole('button', {name: 'Add featured item', exact: true}).click();
        result.profile.starter.featured.afterFilled = await featuredRows.count();
        result.profile.saving = {robin: await savingFeatured(robin, 'robin')};
        await robinContext.close();
      });

      // The photo viewer, on the Profile's photos.
      const viewerState = () => page.evaluate(() => {
        const viewer = document.querySelector('[role="dialog"][aria-label="Photo viewer"]');
        if (!viewer) return null;
        const image = viewer.querySelector('[data-stream-media-viewer-image]');
        const close = viewer.querySelector('[data-stream-media-viewer-close]');
        const frame = viewer.getBoundingClientRect();
        const button = close.getBoundingClientRect();
        const active = document.activeElement;
        const at = (x, y, selector) => {
          const element = document.elementFromPoint(x, y);
          return Boolean(element && element.closest(selector));
        };
        return {
          hidden: viewer.hidden,
          status: viewer.querySelector('[data-stream-media-viewer-status]').textContent,
          src: image.getAttribute('src') || '',
          alt: image.alt,
          loaded: image.complete && image.naturalWidth > 0,
          focus: active ? (active.getAttribute('aria-label') || active.textContent.trim()) : '',
          open: document.body.classList.contains('stream-media-viewer-open'),
          overflow: getComputedStyle(document.body).overflow,
          rootOpen: document.documentElement.classList.contains('stream-media-viewer-open'),
          rootOverflow: getComputedStyle(document.documentElement).overflow,
          position: getComputedStyle(viewer).position,
          box: [frame.left, frame.top, frame.width, frame.height].map(Math.round),
          viewport: [innerWidth, innerHeight],
          covers: at(innerWidth / 2, 8, '[aria-label="Photo viewer"]') && at(8, innerHeight - 8, '[aria-label="Photo viewer"]'),
          close: {name: close.getAttribute('aria-label'), box: [button.left, button.top, button.width, button.height].map(Math.round), onTop: at(button.left + button.width / 2, button.top + button.height / 2, '[data-stream-media-viewer-close]')},
        };
      });
      await step('Profile photo viewer', async () => {
        await page.goto(base + '/profile/owner/');
        const links = page.getByRole('group', {name: 'Profile photos'}).getByRole('link');
        const viewer = page.getByRole('dialog', {name: 'Photo viewer', includeHidden: true});
        result.viewer.links = await links.evaluateAll((nodes) => nodes.map((node) => ({href: node.href, alt: (node.querySelector('img') || {}).alt || ''})));
        // Where the photos sit on the Profile before one is opened.
        result.viewer.grid = await links.evaluateAll((nodes) => nodes.map((node) => {
          const box = node.getBoundingClientRect();
          return {left: Math.round(box.left), top: Math.round(box.top), width: Math.round(box.width), height: Math.round(box.height)};
        }));
        await links.nth(1).click();
        if (!await viewer.waitFor({timeout: 3000}).then(() => true, () => false)) {
          result.viewer.opened = {hidden: true, url: page.url()};
          return;
        }
        await page.waitForFunction(() => { const image = document.querySelector('[data-stream-media-viewer-image]'); return image && image.complete && image.naturalWidth > 0; }, null, {timeout: 5000}).catch(() => null);
        result.viewer.opened = await viewerState();
        await page.keyboard.press('ArrowRight');
        result.viewer.next = await viewerState();
        await page.keyboard.press('ArrowRight');
        result.viewer.wrapped = await viewerState();
        await page.keyboard.press('ArrowLeft');
        result.viewer.back = await viewerState();
        await page.getByRole('button', {name: 'Previous photo'}).click({timeout: 3000});
        result.viewer.previous = await viewerState();
        await page.keyboard.press('Escape');
        result.viewer.escaped = Object.assign(await viewerState(), {returned: await links.nth(1).evaluate((element) => document.activeElement === element)});
        await links.nth(0).click();
        await viewer.waitFor({timeout: 3000});
        await page.getByRole('button', {name: 'Close photo viewer'}).click({timeout: 3000});
        result.viewer.closed = Object.assign(await viewerState(), {returned: await links.nth(0).evaluate((element) => document.activeElement === element)});
        // A second copy of assets/stream.js adds no second viewer or
        // controller: the Close button keeps one click listener.
        const session = await context.newCDPSession(page);
        const listeners = async () => {
          const {result: handle} = await session.send('Runtime.evaluate', {expression: 'document.querySelector("[data-stream-media-viewer-close]")'});
          const {listeners: found} = await session.send('DOMDebugger.getEventListeners', {objectId: handle.objectId});
          await session.send('Runtime.releaseObject', {objectId: handle.objectId});
          return found.filter((listener) => listener.type === 'click').length;
        };
        result.viewer.controllers = {before: await listeners()};
        const script = await page.evaluate(() => (Array.from(document.scripts).map((element) => element.src).find((src) => /\/assets\/stream\.js(\?|$)/.test(src))) || '');
        await page.addScriptTag({url: script});
        result.viewer.controllers.after = await listeners();
        result.viewer.controllers.viewers = await viewer.count();
        await session.detach();
      });
      await step('Post gallery viewer', async () => {
        await page.goto(base + '/stream/harbor-walk/');
        await page.getByRole('group', {name: /^Photo gallery with/}).getByRole('link').first().click();
        await page.getByRole('dialog', {name: 'Photo viewer'}).waitFor({timeout: 3000});
        result.viewer.post = await viewerState();
        // The mouse wheel over the open viewer leaves the page where it is,
        // and scrolls it again once the viewer is closed.
        const wheel = async () => {
          const before = await page.evaluate(() => scrollY);
          await page.mouse.move(720, 450);
          await page.mouse.wheel(0, 240);
          await page.waitForTimeout(600);
          return {before, after: await page.evaluate(() => scrollY), room: await page.evaluate(() => document.documentElement.scrollHeight - innerHeight - scrollY)};
        };
        result.viewer.scroll = {open: await wheel()};
        await page.keyboard.press('Escape');
        result.viewer.scroll.closed = await wheel();
      });

      // The photos editor: reorder, remove and add, then save.
      await step('Profile photos editor', async () => {
        await page.goto(base + '/account.php?section=profile');
        // The form's Photos section, found by its heading, and its buttons by
        // their names.
        const editor = page.getByRole('heading', {name: 'Photos', exact: true}).locator('xpath=ancestor::section[1]');
        const rows = editor.locator('[data-profile-photo-row]:not([hidden])');
        const add = editor.getByRole('button', {name: 'Add Photo', exact: true});
        const state = async () => Object.assign(await editor.evaluate(editorState, photoEditor), await editor.evaluate((element) => {
          const active = Array.from(element.querySelectorAll('[data-profile-photo-row]')).filter((row) => !row.hidden);
          const button = (row, name) => Array.from(row.querySelectorAll('button')).find((control) => control.textContent.trim() === name) || {};
          return {
            photos: active.map((row) => row.querySelector('[data-profile-photo-alt]').value || '(new)'),
            up: active.map((row) => button(row, 'Move up').disabled),
            down: active.map((row) => button(row, 'Move down').disabled),
            removals: Array.from(element.querySelectorAll('[data-profile-photo-removals] input')).map((input) => input.value.replace(/^.*\//, '')),
          };
        }));
        result.profile.photos = {initial: await state()};
        // Focus after a move (Work 66D): the button pressed keeps it, unless
        // the move disabled it at the top or the bottom; then the row's other
        // move button takes it. Each move is undone, so the order below is
        // the order the page opened with.
        const focused = () => editor.evaluate((element) => {
          const active = document.activeElement;
          const list = Array.from(element.querySelectorAll('[data-profile-photo-row]')).filter((row) => !row.hidden);
          const row = active && active.closest ? active.closest('[data-profile-photo-row]') : null;
          return {
            control: active && active.tagName === 'BUTTON' ? active.textContent.trim() : (active ? active.tagName.toLowerCase() : ''),
            row: list.indexOf(row),
            photo: row ? (row.querySelector('[data-profile-photo-alt]').value || '(new)') : '',
            disabled: Boolean(active && active.disabled),
          };
        });
        result.profile.photos.focus = {};
        await rows.nth(1).getByRole('button', {name: 'Move up', exact: true}).click();
        result.profile.photos.focus.top = await focused();
        await rows.nth(0).getByRole('button', {name: 'Move down', exact: true}).click();
        result.profile.photos.focus.back = await focused();
        await rows.nth(1).getByRole('button', {name: 'Move down', exact: true}).click();
        result.profile.photos.focus.bottom = await focused();
        await rows.nth(2).getByRole('button', {name: 'Move up', exact: true}).click();
        result.profile.photos.focus.order = (await state()).photos;
        await rows.nth(0).getByRole('button', {name: 'Move down', exact: true}).click();
        result.profile.photos.down = await state();
        await rows.nth(2).getByRole('button', {name: 'Move up', exact: true}).click();
        result.profile.photos.up = await state();
        await rows.nth(2).getByRole('button', {name: 'Remove', exact: true}).click();
        result.profile.photos.removed = await state();
        await add.click();
        result.profile.photos.added = await state();
        if (!await add.isDisabled()) await add.click();
        result.profile.photos.full = await state();
        // The new rows stay empty: take them away before saving.
        for (let tries = 0; tries < 4 && await rows.count() > 2; tries++) {
          await rows.last().getByRole('button', {name: 'Remove', exact: true}).click();
        }
        result.profile.photos.saving = await state();
        await Promise.all([page.waitForNavigation(), page.locator('form.profile-edit-form button[type="submit"]', {hasText: 'Save Profile'}).click()]);
      });

      await step('Profile saved with no Featured work', async () => {
        result.profile.saving = Object.assign(result.profile.saving || {}, {owner: await savingFeatured(page, 'owner')});
      });

      // Last, as it publishes a post: Home's composer and its photos.
      await step('Composer photos', async () => {
        await page.goto(base + '/');
        const form = page.locator('[data-stream-form]').first();
        await form.waitFor({state: 'attached'});
        const input = form.locator('[data-stream-file]');
        const preview = form.locator('[data-stream-preview]');
        const file = (n) => path.join(args.files, 'composer-photo-' + n + '.png');
        const chosen = () => input.evaluate((element) => Array.from(element.files).map((item) => item.name));
        const items = () => preview.evaluate((element) => Array.from(element.querySelectorAll('.stream-compose-preview-item')).map((item) => {
          const image = item.querySelector('img');
          return {
            src: image ? image.getAttribute('src') : '',
            loaded: Boolean(image && image.complete && image.naturalWidth > 0),
            name: item.querySelector('.stream-compose-preview-name').textContent,
            type: item.querySelector('.stream-compose-preview-type').textContent,
          };
        }));
        const loadedAll = async (count) => page.waitForFunction(([element, count]) => {
          const images = element.querySelectorAll('img');
          return images.length === count && Array.from(images).every((image) => image.complete);
        }, [await preview.elementHandle(), count], {timeout: 5000}).catch(() => null);
        result.composer.input = await input.evaluate((element) => ({name: element.name, multiple: element.multiple, max: element.getAttribute('data-stream-max-files')}));
        await input.setInputFiles([1, 2, 3, 4, 5].map(file));
        result.composer.five = {
          text: (await preview.textContent()).trim(),
          error: await preview.evaluate((element) => element.classList.contains('has-error')),
          files: (await chosen()).length,
        };
        await input.setInputFiles([1, 2, 3].map(file));
        await loadedAll(3);
        result.composer.three = await items();
        await preview.locator('.stream-compose-preview-item').nth(1).locator('.stream-compose-preview-remove').click();
        await loadedAll(2);
        result.composer.removed = {items: await items(), files: await chosen(), focus: await input.evaluate((element) => document.activeElement === element)};
        // The previews' earlier blob: URLs no longer load once revoked.
        result.composer.earlier = await page.evaluate((urls) => Promise.all(urls.map((url) => new Promise((resolve) => {
          const image = new Image();
          image.onload = () => resolve('loads');
          image.onerror = () => resolve('revoked');
          image.src = url;
        }))), result.composer.three.map((item) => item.src));
        await preview.locator('.stream-compose-preview-item').nth(0).getByRole('button', {name: 'Move photo right'}).click();
        await loadedAll(2);
        result.composer.moved = {items: await items(), files: await chosen()};
        // Image sources the page's policy allows: data:, and https: and
        // http: addresses (whose requests this test then stops).
        result.composer.sources = await page.evaluate(async () => {
          const refused = [];
          const listener = (event) => refused.push(event.violatedDirective + ' ' + event.blockedURI);
          document.addEventListener('securitypolicyviolation', listener);
          const probe = (url) => new Promise((resolve) => {
            const image = new Image();
            image.onload = () => resolve('loads');
            image.onerror = () => resolve('fails');
            image.src = url;
          });
          const data = await probe('data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
          await probe('https://images.fixture.test/probe.png');
          await probe('http://images.fixture.test/probe.png');
          await new Promise((resolve) => setTimeout(resolve, 300));
          document.removeEventListener('securitypolicyviolation', listener);
          return {data, refused};
        });
        await form.locator('[data-stream-body]').fill('Two photos from the composer.');
        await Promise.all([page.waitForNavigation({timeout: 15000}), form.locator('[data-stream-submit]').click()]);
        result.composer.after = new URL(page.url()).pathname;
      });
    }
  } catch (error) {
    result.errors.push(String(error && error.stack || error));
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})();
