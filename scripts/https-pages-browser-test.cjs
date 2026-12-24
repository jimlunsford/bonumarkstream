// Drives a disposable install in Chrome over HTTPS, at https://stream.example
// without a port, while the site's address still says http. Chrome reaches
// it through a server this script starts, which ends TLS, as a proxy in
// front of a site does, and passes each request on with X-Forwarded-Proto.
// Started by scripts/https-pages-runtime-test.php, which seeds the posts and
// checks the results. Every wait has a time limit, and a wait that runs out
// says what it was waiting for.
const {chromium} = require('playwright-core');
const fs = require('fs');
const http = require('http');
const https = require('https');
const path = require('path');

const [base, password, out, certificate, key, editPath] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
const LIMIT = 15000;
const HOST = 'stream.example';
const SITE = 'https://' + HOST;
const result = {steps: {}};

const within = async (what, promise) => {
  promise.catch(() => {});
  let timer;
  const late = new Promise((resolve, reject) => {
    timer = setTimeout(() => reject(Error('nothing happened for ' + LIMIT / 1000 + ' seconds')), LIMIT);
  });
  try {
    return await Promise.race([promise, late]);
  } catch (error) {
    throw Error('Waiting for ' + what + ': ' + String(error.message).split('\n')[0]);
  } finally {
    clearTimeout(timer);
  }
};

(async () => {
  // What a proxy that ends HTTPS does: pass the request on over http, with
  // the host the browser asked for and the scheme it used.
  const front = https.createServer({cert: fs.readFileSync(certificate), key: fs.readFileSync(key)}, (request, response) => {
    const onward = http.request(base + request.url, {method: request.method, headers: {...request.headers, 'x-forwarded-proto': 'https'}}, (answer) => {
      response.writeHead(answer.statusCode, answer.rawHeaders);
      answer.pipe(response);
    });
    onward.on('error', () => response.destroy());
    request.pipe(onward);
  });
  await new Promise((resolve) => front.listen(0, '127.0.0.1', resolve));

  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome',
    args: ['--no-sandbox', '--no-proxy-server', '--host-resolver-rules=MAP ' + HOST + ':443 127.0.0.1:' + front.address().port + ', MAP ' + HOST + ':80 ' + new URL(base).host]});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}, ignoreHTTPSErrors: true});
    context.setDefaultTimeout(LIMIT);
    context.setDefaultNavigationTimeout(LIMIT);
    await context.route('**/*', (route) => (new URL(route.request().url()).hostname === HOST ? route.continue() : route.abort()));
    const page = await context.newPage();
    const refused = [];
    page.on('console', (message) => {
      if (/Content Security Policy|Mixed Content/i.test(message.text())) {
        refused.push(message.text().split('\n')[0]);
      }
    });
    page.on('pageerror', (error) => console.error('PAGE ERROR ' + error.message));

    // How the first player on the page stands once Chrome has read its file.
    const player = async () => {
      const audio = page.locator('audio').first();
      if ((await audio.count()) === 0) {
        return {found: false};
      }
      const read = await within('the player to read its file', audio.evaluate((element) => new Promise((resolve) => {
        const done = () => resolve({ready: element.readyState > 0, error: element.error ? element.error.code : 0});
        if (element.readyState > 0 || element.error) { done(); return; }
        element.addEventListener('loadedmetadata', done);
        element.addEventListener('error', done);
      })));
      return {found: true, src: await audio.getAttribute('src'), ...read};
    };

    await within('the sign-in page', page.goto(SITE + '/admin/login.php'));
    await page.locator('#username').fill('owner');
    await page.locator('#password').fill(password);
    await within('the page after signing in', Promise.all([page.waitForNavigation(), page.locator('form.panel button[type=submit]').click()]));
    await within('General', page.goto(SITE + '/admin/settings.php'));
    const notice = page.locator('.settings-site-https');
    result.steps.offer = {address: page.url(), shown: await notice.isVisible(), text: await notice.innerText()};

    // Without the password the browser itself keeps the form from being sent.
    await notice.locator('button[type=submit]').click();
    result.steps.empty = {address: page.url(), shown: await notice.isVisible()};
    await notice.locator('input[name=current_password]').fill(password);
    await within('General, after the change', Promise.all([page.waitForNavigation(), notice.locator('button[type=submit]').click()]));
    result.steps.changed = {flash: await page.locator('.notice.success').innerText(), shown: (await notice.count()) > 0,
      details: await page.locator('.settings-installation-details dd').first().textContent()};

    await within('the post', page.goto(SITE + '/stream/own-player/'));
    result.steps.page = {player: await player(), refused: refused.splice(0)};

    // The editor's Visual pane, an edit to another paragraph, and a save.
    await within('the editor', page.goto(SITE + editPath));
    const visual = page.locator('[data-visual-editor], .visual-editor, [contenteditable=true]').first();
    await within('the Visual pane', visual.waitFor({state: 'visible'}));
    result.steps.editor = {player: await player(), refused: refused.splice(0)};
    await visual.locator('p').first().click();
    await page.keyboard.press('End');
    await page.keyboard.type(' Edited.');
    await within('the save', Promise.all([page.waitForNavigation(), page.locator('button:has-text("Update Post")').first().click()]));
    result.steps.saved = {address: page.url()};
  } catch (error) {
    result.error = String(error.message).split('\n')[0];
    console.error(error.stack);
  } finally {
    await browser.close();
    front.close();
    front.closeAllConnections();
    fs.writeFileSync(path.join(out, 'result.json'), JSON.stringify(result, null, 2));
  }
  process.exit(result.error ? 1 : 0);
})();
