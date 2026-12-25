// Installs the service worker of a disposable install in Chrome and records
// what it caches and serves. Started by scripts/service-worker-runtime-test.php,
// which edits the theme's stylesheet and a bundled app icon between the two
// phases.
//
//   node service-worker-browser.cjs <phase> <base URL> <report directory> <profile directory>
//
// The phases use one Chrome profile, so each finds what the one before left
// in the worker's cache:
//   install  open the home page, wait for the worker to install and activate,
//            record the addresses in its cache (precached), open the page
//            again under its control, and fetch the manifest's icons through
//            it; with BMS_SW_INSTALL_HOLD set, each request the page makes
//            for an address that contains it waits in Chrome until the worker
//            controls the page, at most 15 seconds; with BMS_SW_INSTALL_WAIT
//            set, first wait for the request Chrome makes for an address that
//            contains it, answered by the worker, then until the worker's
//            cache holds that address, read each time Chrome reports a change
//            to the site's caches; at most 15 seconds in all
//   edited   open the home page and fetch the icons again
//   private  as the owner, whose session cookies BMS_SW_COOKIES holds: from
//            the home page, fetch the addresses BMS_SW_VISITS names under
//            "fetch" (a JSON list), open the pages it names under "pages",
//            and record what the worker's cache then holds
//   clear    as the owner, whose session cookies BMS_SW_COOKIES holds (a JSON
//            object of name and value): open the home page and plant probes,
//            an entry in the worker's cache at an address no page fetches, a
//            second cache named as the worker names its caches, and a cache
//            that is not Bonumark's; then open Admin > Reading and follow its
//            link that clears the app's caches, and wait, at most 10 seconds,
//            until the worker's probes are gone
//   reload   serve the install's sw.js, with four files it precaches, from a
//            server that lets the browser keep them for a year: a first
//            version of each, then, once the worker of that version is
//            installed and the files changed with the worker's cache name, a
//            second; record what the new worker's cache holds (stored)
//   stream   as the owner, whose session cookies BMS_SW_COOKIES holds, on a
//            site without the app metadata: in a 1440 by 900 window, use the
//            Stream cards of the posts BMS_SW_STREAM names (a JSON object of
//            menu, edit, like, trash and keep, each a post's slug) as a
//            person does: open a card's Post options menu, Quick edit a post
//            and save it, like a post, and move a post to Trash, first
//            cancelling and then accepting the question that asks first
//
// Each phase writes results-<phase>.json: the worker's state, whether it
// controls the page, the theme stylesheet the page links and the value of
// --bms-sw-probe it applies, each manifest icon with the SHA-256 of the bytes
// the page received, and the addresses in the worker's cache; the install
// phase also writes the addresses in the worker's cache as soon as it is
// active (precached), the addresses it held (held) and whether the worker
// controlled the page when they went on (controlled), and whether the address
// it waited for came (awaited); the
// private phase writes each fetch and page with its status and whether the
// worker controlled it, and the addresses in the worker's cache (visits); the
// clear phase writes the link it followed and the probes before and after
// instead; the stream phase writes what each step showed (stream), with the
// error of a step that failed, and goes on to the next step.
const {chromium} = require('playwright-core');
const fs = require('fs');
const http = require('http');
const path = require('path');

const [phase, base, out, profile] = process.argv.slice(2);
if (!['install', 'edited', 'private', 'clear', 'stream', 'reload'].includes(phase) || !/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || !out || !profile || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A phase and a disposable loopback install are required.');
}
fs.mkdirSync(out, {recursive: true});
const result = {phase, steps: [], errors: [], worker: {}, page: {}};

// Runs in the page: wait for an active worker, at most 15 seconds.
async function workerState() {
  if (!('serviceWorker' in navigator)) return {state: 'unsupported'};
  const timeout = new Promise((resolve) => setTimeout(() => resolve(null), 15000));
  const registration = await Promise.race([navigator.serviceWorker.ready, timeout]);
  if (!registration) {
    const registrations = await navigator.serviceWorker.getRegistrations();
    return {state: registrations.length ? 'registered, never activated' : 'not registered'};
  }
  // ready resolves while the new worker is still activating.
  const active = registration.active;
  if (active && active.state === 'activating') {
    await new Promise((resolve) => {
      active.addEventListener('statechange', resolve, {once: true});
      setTimeout(resolve, 15000);
    });
  }
  return {state: active ? active.state : 'no active worker', script: active ? active.scriptURL : ''};
}

// Runs in the page: the addresses in the caches the worker names.
async function cachedAddresses() {
  const cached = [];
  for (const name of await caches.keys()) {
    if (name.indexOf('bonumark-stream-static-') !== 0) continue;
    const cache = await caches.open(name);
    for (const request of await cache.keys()) cached.push(request.url);
  }
  return cached;
}

// Runs in the page: whether a worker controls it, waiting at most 15 seconds.
async function controlled() {
  if (!('serviceWorker' in navigator)) return false;
  if (navigator.serviceWorker.controller) return true;
  return new Promise((resolve) => {
    navigator.serviceWorker.addEventListener('controllerchange', () => resolve(true), {once: true});
    setTimeout(() => resolve(Boolean(navigator.serviceWorker.controller)), 15000);
  });
}

// The install phase with BMS_SW_INSTALL_HOLD, set up before the first page
// opens: each request the page makes for an address that contains text waits
// in Chrome, before it reaches the server, until release(), which lets every
// one held go on and stops holding. held lists the addresses held.
async function holdRequests(context, page, text) {
  const cdp = await context.newCDPSession(page);
  const held = [];
  const waiting = [];
  let holding = true;
  cdp.on('Fetch.requestPaused', (event) => {
    if (holding) {
      held.push(event.request.url);
      waiting.push(event.requestId);
    } else {
      cdp.send('Fetch.continueRequest', {requestId: event.requestId}).catch(() => {});
    }
  });
  await cdp.send('Fetch.enable', {patterns: [{urlPattern: '*' + text.replace(/[*?\\]/g, '\\$&') + '*', requestStage: 'Request'}]});
  return {
    held,
    async release() {
      holding = false;
      for (const requestId of waiting.splice(0)) await cdp.send('Fetch.continueRequest', {requestId});
      await cdp.send('Fetch.disable');
    },
  };
}

// Resolves with what promise gives, or with false after ms.
function within(promise, ms) {
  let timer;
  return Promise.race([promise, new Promise((resolve) => { timer = setTimeout(() => resolve(false), ms); })]).finally(() => clearTimeout(timer));
}

// The install phase with BMS_SW_INSTALL_WAIT, set up before the first page
// opens: the first request Chrome makes for an address that contains text
// and the worker answers, and each change Chrome reports to a cache the
// worker names. wait() then resolves true once the worker's cache holds
// the address of that request, and false when 15 seconds pass first.
async function watchCached(context, page, text) {
  const answered = new Promise((resolve) => {
    page.on('requestfinished', async (request) => {
      if (request.url().indexOf(text) === -1) return;
      const response = await request.response();
      if (response && response.fromServiceWorker()) resolve(request.url());
    });
  });
  let waiting = [];
  const cdp = await context.newCDPSession(page);
  cdp.on('Storage.cacheStorageContentUpdated', (event) => {
    if (event.cacheName.indexOf('bonumark-stream-static-') !== 0) return;
    const changed = waiting;
    waiting = [];
    changed.forEach((resolve) => resolve(true));
  });
  await cdp.send('Storage.trackCacheStorageForOrigin', {origin: base});
  return {
    async wait() {
      const deadline = Date.now() + 15000;
      const address = await within(answered, 15000);
      if (!address) return false;
      for (;;) {
        // The worker stores what it fetched after answering: the next change
        // is awaited from before the read, so none is missed.
        const change = new Promise((resolve) => waiting.push(resolve));
        if ((await page.evaluate(cachedAddresses)).includes(address)) return true;
        if (!await within(change, deadline - Date.now())) return false;
      }
    },
  };
}

// The reload phase: the install's own sw.js in front of files this server
// lets the browser keep for a year, as the shipped server rules do.
async function reloadCheck(context) {
  const script = await (await fetch(base + '/sw.js')).text();
  const assets = ['assets/style.css', 'assets/shared.js', 'assets/stream.js', 'assets/pwa.js'];
  let version = 1;
  const server = http.createServer((request, response) => {
    const address = request.url.slice(1);
    if (address === 'sw.js') {
      response.writeHead(200, {'Content-Type': 'text/javascript', 'Cache-Control': 'no-cache'});
      response.end(script.replace(/const BMS_CACHE_NAME = '([^']+)'/, (match, name) => "const BMS_CACHE_NAME = '" + name + '-' + version + "'"));
      return;
    }
    if (assets.includes(address)) {
      response.writeHead(200, {'Content-Type': address.endsWith('.css') ? 'text/css' : 'text/javascript', 'Cache-Control': 'public, max-age=31536000, immutable'});
      response.end('/* version ' + version + ' */');
      return;
    }
    response.writeHead(200, {'Content-Type': 'text/html', 'Cache-Control': 'no-cache'});
    response.end('<!doctype html><title>Reload</title><link rel="stylesheet" href="assets/style.css">' + assets.slice(1).map((file) => '<script src="' + file + '"></script>').join(''));
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  try {
    const page = await context.newPage();
    const address = 'http://127.0.0.1:' + server.address().port + '/';
    await page.goto(address, {waitUntil: 'load'});
    await page.evaluate(() => navigator.serviceWorker.register('sw.js').then(() => navigator.serviceWorker.ready));
    await page.evaluate(controlled);
    version = 2;
    await page.evaluate(async () => {
      const registration = await navigator.serviceWorker.getRegistration();
      const replaced = new Promise((resolve) => navigator.serviceWorker.addEventListener('controllerchange', resolve, {once: true}));
      await registration.update();
      await Promise.race([replaced, new Promise((resolve) => setTimeout(resolve, 15000))]);
    });
    result.page.stored = await page.evaluate(async () => {
      const stored = {};
      for (const name of await caches.keys()) {
        if (!name.endsWith('-2')) continue;
        const cache = await caches.open(name);
        for (const request of await cache.keys()) stored[new URL(request.url).pathname.slice(1)] = await (await cache.match(request)).text();
      }
      return stored;
    });
  } finally {
    server.close();
  }
}

// The private phase, after the home page: fetch the addresses through the
// worker, open the pages, then read the worker's cache.
async function privateVisits(page) {
  const visits = JSON.parse(process.env.BMS_SW_VISITS || '{}');
  const fetched = await page.evaluate(async (addresses) => {
    const out = [];
    for (const address of addresses) {
      try {
        const response = await fetch(address, {credentials: 'same-origin'});
        await response.arrayBuffer();
        out.push({address, status: response.status});
      } catch (error) {
        out.push({address, status: 0});
      }
    }
    return {controlled: Boolean(navigator.serviceWorker && navigator.serviceWorker.controller), fetched: out};
  }, (visits.fetch || []).map((address) => base + address));
  result.steps.push('fetched');
  const pages = [];
  for (const address of visits.pages || []) {
    const response = await page.goto(base + address, {waitUntil: 'load', timeout: 15000});
    pages.push({address, status: response ? response.status() : 0, controlled: await page.evaluate(() => Boolean(navigator.serviceWorker && navigator.serviceWorker.controller))});
  }
  result.steps.push('pages');
  // The worker stores what it fetched after answering: give it a moment.
  await page.waitForTimeout(1000);
  return {fetchedFrom: fetched, pages, cached: await page.evaluate(cachedAddresses)};
}

// Runs in the page: what it links and applies, the manifest icons as the page
// receives them, and the worker's cache.
async function pageState() {
  const digest = async (response) => {
    const hash = await crypto.subtle.digest('SHA-256', await response.arrayBuffer());
    return Array.from(new Uint8Array(hash)).map((byte) => byte.toString(16).padStart(2, '0')).join('');
  };
  const sheet = document.querySelector('link[rel="stylesheet"][href*="/assets/themes/"]');
  const manifestLink = document.querySelector('link[rel="manifest"]');
  const icons = [];
  if (manifestLink) {
    const manifest = await (await fetch(manifestLink.href)).json();
    for (const icon of manifest.icons || []) {
      const src = new URL(icon.src, manifestLink.href).href;
      const response = await fetch(src);
      icons.push({sizes: icon.sizes || '', src, status: response.status, sha256: response.ok ? await digest(response) : ''});
    }
  }
  // The worker stores what it fetched after answering: give it a moment.
  await new Promise((resolve) => setTimeout(resolve, 1000));
  const cached = [];
  const cacheNames = await caches.keys();
  for (const name of cacheNames) {
    if (name.indexOf('bonumark-stream-static-') !== 0) continue;
    const cache = await caches.open(name);
    for (const request of await cache.keys()) cached.push(request.url);
  }
  return {
    controlled: Boolean(navigator.serviceWorker && navigator.serviceWorker.controller),
    stylesheet: sheet ? sheet.href : '',
    probe: getComputedStyle(document.documentElement).getPropertyValue('--bms-sw-probe').trim(),
    icons,
    cacheNames,
    cached,
  };
}

// Runs in the page: the probes of the clear phase. With plant, put them in
// place first. Then report, every 250 ms for at most 10 seconds until the
// worker's probes are gone when wait is set: whether the worker's cache holds
// its probe, whether the second cache of the worker's naming is there, and
// whether the cache that is not Bonumark's is. Reading a cache that is gone
// must not make it again, so this asks caches.has() first.
async function probes([base, address, plant, wait]) {
  const url = base + address;
  const report = async () => {
    const names = await caches.keys();
    const worker = names.filter((name) => name.indexOf('bonumark-stream-static-v') === 0);
    let probe = false;
    for (const name of worker) {
      if (await caches.has(name) && await (await caches.open(name)).match(url)) probe = true;
    }
    return {caches: names, probe, prefixed: await caches.has('bonumark-stream-static-probe'), other: await caches.has('bms-test-other-cache')};
  };
  if (plant) {
    for (const name of (await caches.keys()).filter((name) => name.indexOf('bonumark-stream-static-v') === 0)) {
      await (await caches.open(name)).put(url, new Response('probe'));
    }
    await (await caches.open('bonumark-stream-static-probe')).put(url, new Response('probe'));
    await (await caches.open('bms-test-other-cache')).put(url, new Response('probe'));
  }
  let state = await report();
  for (let waited = 0; wait && (state.probe || state.prefixed) && waited < 10000; waited += 250) {
    await new Promise((resolve) => setTimeout(resolve, 250));
    state = await report();
  }
  return state;
}

// The clear phase, after the home page: plant the probes, then follow Admin >
// Reading's link that clears the caches.
async function clearCaches(page) {
  const address = '/assets/bms-clear-probe.css';
  const clear = {before: await page.evaluate(probes, [base, address, true, false])};
  result.steps.push('probes');
  await page.goto(base + '/admin/settings-reading.php', {waitUntil: 'load', timeout: 15000});
  const link = page.locator('a[href*="bms-pwa-clear"]').first();
  if (await link.count() === 0) throw Error('Admin > Reading shows no link that clears the caches (' + page.url() + ').');
  clear.link = await link.getAttribute('href');
  clear.label = (await link.textContent() || '').trim();
  await Promise.all([page.waitForURL(/bms-pwa-clear/, {timeout: 15000}), link.click()]);
  await page.waitForLoadState('load', {timeout: 15000});
  result.steps.push('followed the link');
  clear.url = page.url();
  clear.script = await page.evaluate(() => Boolean(document.querySelector('script[src*="assets/pwa.js"]')));
  clear.after = await page.evaluate(probes, [base, address, false, true]);
  result.steps.push('waited');
  return clear;
}

// The stream phase, on the home page: the Stream cards as a person uses
// them. What each step shows goes into out as the step ends; a step that
// fails records its error there and the next step still runs.
async function streamCard(page, out) {
  const slugs = JSON.parse(process.env.BMS_SW_STREAM || '{}');
  const card = (slug) => page.locator('[data-stream-card][data-stream-url*="/' + slug + '/"]').first();
  // The parts are found by their structure, role and words, so that what
  // the Stream's classes and script hooks do is what the steps observe.
  const menuOf = (cardLocator) => cardLocator.locator('details:has([role="group"])');
  // Open a card's Post options menu, unless it is open.
  const openMenu = async (cardLocator) => {
    const details = menuOf(cardLocator);
    if (!(await details.evaluate((element) => element.open))) await details.locator('summary').click();
  };
  const style = (locator, properties, pseudo) => locator.evaluate((element, args) => {
    const style = getComputedStyle(element, args[1] || null);
    const out = {};
    for (const property of args[0]) out[property] = style.getPropertyValue(property);
    return out;
  }, [properties, pseudo || null]);
  const step = async (name, run) => {
    out[name] = {};
    try {
      await run(out[name]);
    } catch (error) {
      out[name].error = String(error && error.message || error).split('\n')[0];
    }
    result.steps.push(name);
  };

  // The Post options menu, closed and then open.
  await step('menu', async (menuOut) => {
    const menu = menuOf(card(slugs.menu));
    const toggle = menu.locator('summary');
    const popover = menu.locator('[role="group"]');
    menuOut.closed = {open: await menu.evaluate((element) => element.open), popoverVisible: await popover.isVisible()};
    menuOut.toggle = {box: await toggle.boundingBox(), style: await style(toggle, ['display', 'border-top-left-radius', 'list-style-type', 'cursor']), marker: await style(toggle, ['content'], '::marker')};
    await toggle.click();
    await popover.waitFor({state: 'visible', timeout: 5000});
    await popover.scrollIntoViewIfNeeded();
    menuOut.opened = {
      open: await menu.evaluate((element) => element.open),
      menuBox: await menu.boundingBox(),
      toggleBox: await toggle.boundingBox(),
      popoverBox: await popover.boundingBox(),
      cardBox: await card(slugs.menu).boundingBox(),
      popover: await style(popover, ['position', 'z-index']),
      popoverInner: await popover.evaluate((element) => element.clientWidth),
      items: await popover.locator('a, button').evaluateAll((items) => items.map((item) => {
        const box = item.getBoundingClientRect();
        const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
        return {
          text: item.textContent.trim(),
          width: box.width,
          height: box.height,
          display: getComputedStyle(item).display,
          textAlign: getComputedStyle(item).textAlign,
          reached: hit !== null && item.contains(hit),
        };
      })),
    };
    await toggle.click();
    menuOut.closedAgain = {open: await menu.evaluate((element) => element.open), popoverVisible: await popover.isVisible()};
  });

  // Quick edit: open the card's form from its menu, change the text, save.
  await step('quickEdit', async (quickOut) => {
    const edit = card(slugs.edit);
    const form = edit.locator('form:has(textarea[name="body"])');
    const content = edit.locator('.stream-card-content');
    const textarea = form.locator('textarea[name="body"]');
    await openMenu(edit);
    await edit.getByRole('button', {name: 'Quick edit', exact: true}).click();
    await form.waitFor({state: 'visible', timeout: 5000});
    quickOut.opened = {
      formVisible: await form.isVisible(),
      contentVisible: await content.isVisible(),
      menuOpen: await menuOf(edit).evaluate((element) => element.open),
      text: await textarea.inputValue(),
      // The script focuses the text after showing the form, in a timeout.
      focused: await page.waitForFunction((element) => document.activeElement === element, await textarea.elementHandle(), {timeout: 3000}).then(() => true, () => false),
    };
    await textarea.fill('Saved from the card in Chrome.');
    await form.getByRole('button', {name: 'Save', exact: true}).click();
    await form.waitFor({state: 'hidden', timeout: 10000});
    quickOut.saved = {contentVisible: await content.isVisible(), content: (await content.innerText()).trim(), url: page.url()};
  });

  // Like: the button records the like and shows it.
  await step('like', async (likeOut) => {
    const like = card(slugs.like).locator('button[data-like-endpoint]');
    likeOut.before = {pressed: await like.getAttribute('aria-pressed'), count: (await like.locator('.stream-like-text').innerText()).trim()};
    await like.click();
    await page.waitForFunction((element) => element.getAttribute('aria-pressed') === 'true' && !element.classList.contains('is-busy'), await like.elementHandle(), {timeout: 10000});
    likeOut.after = {pressed: await like.getAttribute('aria-pressed'), count: (await like.locator('.stream-like-text').innerText()).trim()};
  });

  // Move to trash: cancel the question first, then accept it.
  await step('trash', async (trashOut) => {
    const trashCard = card(slugs.trash);
    const trash = async (accept) => {
      const questions = [];
      const answer = async (dialog) => {
        questions.push(dialog.message());
        if (accept) await dialog.accept(); else await dialog.dismiss();
      };
      page.once('dialog', answer);
      await openMenu(trashCard);
      await trashCard.getByRole('button', {name: 'Move to trash', exact: true}).click();
      return questions;
    };
    const sent = [];
    page.on('request', (request) => {
      if (request.url().indexOf('/admin/stream-trash.php') !== -1) sent.push(request.method());
    });
    trashOut.cancelled = {questions: await trash(false)};
    await page.waitForTimeout(500);
    trashOut.cancelled.cardShown = await trashCard.count() === 1;
    trashOut.cancelled.requests = sent.length;
    trashOut.cancelled.url = page.url();
    trashOut.accepted = {questions: await trash(true)};
    await trashCard.waitFor({state: 'detached', timeout: 10000});
    trashOut.accepted.requests = sent.slice(trashOut.cancelled.requests);
    trashOut.accepted.cardShown = await trashCard.count() === 1;
    trashOut.accepted.keepShown = await card(slugs.keep).count() === 1;
    trashOut.accepted.announcement = await page.locator('[data-stream-trash-announcement]').textContent().catch(() => '');
    trashOut.accepted.url = page.url();
  });
}

(async () => {
  const context = await chromium.launchPersistentContext(profile, {
    headless: true,
    executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome',
    args: ['--no-sandbox'],
    serviceWorkers: 'allow',
  });
  try {
    const page = context.pages()[0] || await context.newPage();
    page.on('pageerror', (error) => result.errors.push(String(error)));
    if (phase === 'clear' || phase === 'private' || phase === 'stream') {
      const cookies = JSON.parse(process.env.BMS_SW_COOKIES || '{}');
      await context.addCookies(Object.entries(cookies).map(([name, value]) => ({name, value: String(value), url: base})));
    }
    if (phase === 'reload') {
      await reloadCheck(context);
      return;
    }
    if (phase === 'stream') {
      await page.setViewportSize({width: 1440, height: 900});
      await page.goto(base + '/', {waitUntil: 'load'});
      result.steps.push('home');
      result.stream = {};
      await streamCard(page, result.stream);
      return;
    }
    const cachedWatch = phase === 'install' && process.env.BMS_SW_INSTALL_WAIT ? await watchCached(context, page, process.env.BMS_SW_INSTALL_WAIT) : null;
    const hold = phase === 'install' && process.env.BMS_SW_INSTALL_HOLD ? await holdRequests(context, page, process.env.BMS_SW_INSTALL_HOLD) : null;
    await page.goto(base + '/', {waitUntil: 'load'});
    result.steps.push('home');
    result.worker = await page.evaluate(workerState);
    result.steps.push('worker ' + result.worker.state);
    if (hold) {
      // The worker takes control of the page as it activates: what Chrome
      // asked for meanwhile goes on now, and reaches it after that.
      result.controlled = await page.evaluate(controlled);
      await hold.release();
      result.held = hold.held;
      result.steps.push('released');
    }
    if (phase === 'install') {
      // What the worker's cache holds as soon as it is active: what its
      // install stored, and anything a page or Chrome itself fetched through
      // it since it took control, such as the manifest's icons.
      if (cachedWatch) {
        result.awaited = await cachedWatch.wait();
        result.steps.push('awaited');
      }
      result.precached = await page.evaluate(cachedAddresses);
      result.steps.push('precached');
      // The page that registered the worker loaded its files before the
      // worker existed: open it again under the worker's control.
      await page.reload({waitUntil: 'load'});
      result.steps.push('reload');
    }
    if (phase === 'clear') {
      result.clear = await clearCaches(page);
    } else if (phase === 'private') {
      result.visits = await privateVisits(page);
    } else {
      result.page = await page.evaluate(pageState);
      result.steps.push('page');
    }
  } catch (error) {
    result.errors.push(String(error && error.stack || error));
  } finally {
    await context.close();
    fs.writeFileSync(path.join(out, 'results-' + phase + '.json'), JSON.stringify(result, null, 2));
  }
})();
