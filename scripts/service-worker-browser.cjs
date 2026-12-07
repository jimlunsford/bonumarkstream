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
//            open the page again under its control, and fetch the manifest's
//            icons through it
//   edited   open the home page and fetch the icons again
//   clear    as the owner, whose session cookies BMS_SW_COOKIES holds (a JSON
//            object of name and value): open the home page and plant probes,
//            an entry in the worker's cache at an address no page fetches, a
//            second cache named as the worker names its caches, and a cache
//            that is not Bonumark's; then open Admin > Reading and follow its
//            link that clears the app's caches, and wait, at most 10 seconds,
//            until the worker's probes are gone
//
// Each phase writes results-<phase>.json: the worker's state, whether it
// controls the page, the theme stylesheet the page links and the value of
// --bms-sw-probe it applies, each manifest icon with the SHA-256 of the bytes
// the page received, and the addresses in the worker's cache; the clear phase
// writes the link it followed and the probes before and after instead.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [phase, base, out, profile] = process.argv.slice(2);
if (!['install', 'edited', 'clear'].includes(phase) || !/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || !out || !profile || process.env.BMS_DB_DANGER_RESET !== '1') {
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
    if (phase === 'clear') {
      const cookies = JSON.parse(process.env.BMS_SW_COOKIES || '{}');
      await context.addCookies(Object.entries(cookies).map(([name, value]) => ({name, value: String(value), url: base})));
    }
    await page.goto(base + '/', {waitUntil: 'load'});
    result.steps.push('home');
    result.worker = await page.evaluate(workerState);
    result.steps.push('worker ' + result.worker.state);
    if (phase === 'install') {
      // The page that registered the worker loaded its files before the
      // worker existed: open it again under the worker's control.
      await page.reload({waitUntil: 'load'});
      result.steps.push('reload');
    }
    if (phase === 'clear') {
      result.clear = await clearCaches(page);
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
