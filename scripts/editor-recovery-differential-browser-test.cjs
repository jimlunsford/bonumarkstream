// Runs a build's own editor in Chrome (Work 59E, M17). Started by
// scripts/editor-recovery-differential-test.php against a disposable install
// of v0.8.7 (2e25085), v0.8.5 (52607fd), v0.5.42 (800ee4d) or v0.5.0
// (237c12a), whose default editor mode is Markdown. Their editor pages work
// alike for everything this script does.
//
//   node editor-recovery-differential-browser-test.cjs <base URL> <arguments file> <report directory>
//
// The arguments file holds JSON: password; converts, the file names of
// published Stream Posts to open; and saves, each a file name and the mode
// (markdown or visual) to save that post from.
//
// For each post in converts, the editor page is opened as the owner would
// open it, and the Markdown the editor would send is read from its form:
// first as it stands once the page has started (a save from Markdown or
// Preview mode), then after a switch to the Visual pane (a save from Visual
// mode), then after each of two switches to Markdown mode and back to the
// Visual pane. A save is read by sending the form's submit event, which runs
// the editor's own submit handler without sending the form. Each post is
// opened in a fresh page with nothing stored from the one before: each of
// the four pages open at a time has a browser context of its own.
//
// For each post in saves, the post is opened, the pane is chosen, and the
// post's main Update button is clicked, so the build itself stores what its
// editor sent.
//
// Writes results.json: converts (file name => list of the texts read),
// saves (file name => true once the save came back), and errors.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, argumentsFile, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = JSON.parse(fs.readFileSync(argumentsFile, 'utf8'));
fs.mkdirSync(out, {recursive: true});
const result = {converts: {}, saves: {}, errors: []};

async function openEditor(context, file) {
  const page = await context.newPage();
  page.setDefaultTimeout(20000);
  page.on('pageerror', (error) => result.errors.push(file + ': ' + error.message));
  page.on('dialog', (dialog) => dialog.accept());
  const response = await page.goto(base + '/admin/edit.php?type=published&file=' + encodeURIComponent(file));
  if (!response || response.status() !== 200) {
    throw Error(file + ': the editor page answered ' + (response ? response.status() : 'nothing'));
  }
  await page.waitForSelector('[data-bonumark-editor][data-current-mode]', {state: 'attached'});
  return page;
}

async function convert(context, file) {
  const page = await openEditor(context, file);
  try {
    return await page.evaluate(() => {
      const root = document.querySelector('[data-bonumark-editor]');
      const textarea = root.querySelector('#body_markdown');
      const form = textarea.form;
      const mode = (name) => root.querySelector('[data-editor-mode="' + name + '"]').click();
      const submit = () => form.dispatchEvent(new Event('submit', {cancelable: true}));
      if (root.getAttribute('data-current-mode') !== 'markdown') {
        throw Error('The editor did not start in Markdown mode.');
      }
      const texts = [textarea.value];
      mode('visual');
      submit();
      texts.push(textarea.value);
      for (let round = 0; round < 2; round += 1) {
        mode('markdown');
        mode('visual');
        submit();
        texts.push(textarea.value);
      }
      return texts;
    });
  } finally {
    await page.close();
  }
}

async function save(context, file, mode) {
  const page = await openEditor(context, file);
  try {
    if (mode === 'visual') {
      await page.evaluate(() => document.querySelector('[data-bonumark-editor] [data-editor-mode="visual"]').click());
    }
    await Promise.all([
      page.waitForNavigation({waitUntil: 'load'}),
      // Update Post: the main button of a published post, which sends no action.
      page.evaluate(() => document.querySelector('button.publish-main-button[form="stream-editor-form"]').click()),
    ]);
    return true;
  } finally {
    await page.close();
  }
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    // Each page starts with nothing stored: no remembered mode, no browser autosave.
    const newContext = async (storageState) => {
      const context = await browser.newContext({viewport: {width: 1440, height: 900}, storageState});
      await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
      await context.addInitScript(() => {
        try { window.localStorage.clear(); window.sessionStorage.clear(); } catch (error) { /* storage unavailable */ }
      });
      return context;
    };
    const context = await newContext(undefined);
    const login = await context.newPage();
    await login.goto(base + '/admin/login.php');
    await login.fill('input[name="username"]', 'owner');
    await login.fill('input[name="password"]', args.password);
    await Promise.all([login.waitForNavigation(), login.click('button[type="submit"]')]);
    if (/\/login\.php/.test(login.url())) {
      throw Error('The owner could not sign in.');
    }
    await login.close();
    // The other contexts share the sign-in cookie, and nothing else.
    const cookies = await context.cookies();

    const queue = (args.converts || []).slice();
    const workers = [];
    for (let worker = 0; worker < 4; worker += 1) {
      workers.push((async () => {
        const own = await newContext({cookies, origins: []});
        try {
          while (queue.length) {
            const file = queue.shift();
            try {
              result.converts[file] = await convert(own, file);
            } catch (error) {
              result.errors.push(file + ': ' + error.message);
            }
          }
        } finally {
          await own.close();
        }
      })());
    }
    await Promise.all(workers);

    for (const item of args.saves || []) {
      try {
        result.saves[item.file] = await save(context, item.file, item.mode);
      } catch (error) {
        result.errors.push(item.file + ' (' + item.mode + ' save): ' + error.message);
      }
    }
  } catch (error) {
    result.errors.push(error.message);
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result));
  }
})();
