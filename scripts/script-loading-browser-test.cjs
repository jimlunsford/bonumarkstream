// Checks in Chrome, under the Admin's Content Security Policy, the behavior
// that moved between scripts in Work 59B. Started by
// scripts/script-loading-runtime-test.php against a disposable install.
//
//   node script-loading-browser-test.cjs <base URL> <JSON arguments> <report directory>
//
// Arguments: password, and the records: media (id), revision (id), slug (the
// revised post), post and page (the editors' file names), place (id). Chrome
// reports the device at the saved place. Writes results.json:
//   copy         per screen and button, the text Chrome copied, the field's
//                value, and the button's label once it copied
//   mediaPicker  per editor and Add Media button (label and toolbar or
//                card), whether the picker opened and its title, the control
//                that had focus once it opened and whether that is the
//                picker's selected tab, and whether Escape, then Close,
//                closed it and gave focus back to the button; under
//                <editor>-library, the same for the first button when the
//                picker opens again after Media Library was chosen
//   confirm      per screen, the question its data-confirm form asked, and
//                whether declining it kept the screen
//   heartbeat    the Admin's scheduled-post heartbeat: its first request's
//                method, whether it sent the screen's CSRF token, and the
//                HTTP status of the runner's answer
//   gallery      the Stream Post editor's gallery count line after adding a
//                photo, then after adding it again (text and is-error)
//   places       Local Places' Find nearby (feedback, results), the place
//                editor (the preview of a typed name, then the nearby check's
//                status and results), and the Stream Post editor's picker
//                (status, the place it selected)
//   violations   Content Security Policy reports
//   errors       page errors and failed steps
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, rawArguments, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = JSON.parse(rawArguments || '{}');
fs.mkdirSync(out, {recursive: true});
const result = {copy: {}, mediaPicker: {}, confirm: {}, heartbeat: {}, gallery: {}, places: {}, violations: [], errors: []};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    // The device stands at the saved place, Loading Cafe.
    const context = await browser.newContext({viewport: {width: 1440, height: 900}, geolocation: {latitude: 33.4484, longitude: -112.074}});
    await context.grantPermissions(['clipboard-read', 'clipboard-write', 'geolocation'], {origin: base});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.on('pageerror', (error) => result.errors.push(page.url() + ': ' + error.message));
    page.on('console', (message) => {
      if (/Content Security Policy|Refused to (execute|load)/i.test(message.text())) {
        result.violations.push(page.url() + ': ' + message.text());
      }
    });
    let question = '';
    page.on('dialog', async (dialog) => {
      if (dialog.type() === 'confirm') question = dialog.message();
      await dialog.dismiss();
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
    for (const [screen, url, field] of [['edit.php', '/admin/edit.php?type=published&file=' + args.post, 'stream_final_url'], ['page-edit.php', '/admin/page-edit.php?type=published&file=' + args.page, 'page_final_url']]) {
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

    // The gallery's count line: a photo added from the library, then the same
    // photo again.
    await step('edit.php gallery', async () => {
      await page.goto(base + '/admin/edit.php?type=published&file=' + args.post);
      await page.locator('[data-side-card-toggle]').first().waitFor({state: 'attached'});
      const add = page.locator('[data-open-media-picker][data-media-picker-mode="gallery"]');
      const count = page.locator('[data-editor-photo-gallery-count]');
      const line = async () => ({text: (await count.textContent()).trim(), error: await count.evaluate((element) => element.classList.contains('is-error'))});
      await reveal(add);
      result.gallery.initial = await line();
      for (const attempt of ['added', 'again']) {
        await add.click();
        await page.locator('.media-picker:not([hidden]) [data-media-tab="library"]').click();
        await page.locator('.media-picker:not([hidden]) [data-insert-media]').first().click();
        await page.waitForTimeout(300);
        result.gallery[attempt] = await line();
      }
      await page.locator('.media-picker:not([hidden]) .media-picker-panel [data-close-media-picker]').click();
    });

    // Confirmations on the revision screens.
    for (const [screen, url] of [['revisions.php', '/admin/revisions.php?slug=' + args.slug + '&view=' + args.revision], ['compare-revision.php', '/admin/compare-revision.php?id=' + args.revision]]) {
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
    const settled = (selector, busy) => page.waitForFunction(([selector, busy]) => {
      const element = document.querySelector(selector);
      return element && element.textContent.trim() !== '' && !new RegExp(busy).test(element.textContent);
    }, [selector, busy], {timeout: 10000});
    await step('places.php Find nearby', async () => {
      await page.goto(base + '/admin/places.php');
      await page.locator('[data-places-nearby-find]').click();
      await settled('[data-places-nearby-feedback]', 'Finding|Checking');
      result.places.directory = {
        feedback: (await page.locator('[data-places-nearby-feedback]').textContent()).trim(),
        results: (await page.locator('[data-places-nearby-results]').textContent()).replace(/\s+/g, ' ').trim(),
      };
    });
    await step('place-edit.php', async () => {
      await page.goto(base + '/admin/place-edit.php');
      await page.locator('#place_name').fill('Loading Bakery');
      result.places.editor = {preview: (await page.locator('[data-place-preview-primary]').textContent()).trim()};
      await page.locator('#place_latitude').fill('33.4485');
      await page.locator('#place_longitude').fill('-112.0741');
      await page.locator('[data-place-editor-nearby]').click();
      await settled('[data-place-admin-status]', 'Checking');
      result.places.editor.status = (await page.locator('[data-place-admin-status]').textContent()).trim();
      result.places.editor.results = (await page.locator('[data-place-editor-nearby-results]').textContent()).replace(/\s+/g, ' ').trim();
    });
    await step('edit.php Local Places picker', async () => {
      await page.goto(base + '/admin/edit.php?type=published&file=' + args.post);
      await page.locator('.editor-location-card [data-side-card-toggle]').waitFor({state: 'attached'});
      if (await page.locator('.editor-location-card.is-collapsed').count()) {
        await page.locator('.editor-location-card [data-side-card-toggle]').click();
      }
      await page.locator('.editor-location-card [data-place-nearby]').click();
      await settled('.editor-location-card [data-place-status]', 'Finding');
      result.places.picker = {status: (await page.locator('.editor-location-card [data-place-status]').textContent()).trim()};
      await page.locator('.editor-location-card .local-places-nearby-result').first().click();
      result.places.picker.selected = (await page.locator('.editor-location-card [data-place-selected-primary]').textContent()).trim();
    });
    await context.close();
  } catch (error) {
    result.errors.push(String(error && error.stack || error));
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})();
