// Installs the service worker of a disposable install in Chrome and records
// what it caches and serves. Started by scripts/service-worker-runtime-test.php,
// which edits the theme's stylesheet and a bundled app icon between the two
// phases.
//
//   node service-worker-browser.cjs <phase> <base URL> <report directory> <profile directory>
//
// Both phases use one Chrome profile, so the second finds what the first left
// in the worker's cache:
//   install  open the home page, wait for the worker to install and activate,
//            open the page again under its control, and fetch the manifest's
//            icons through it
//   edited   open the home page and fetch the icons again
//
// Each phase writes results-<phase>.json: the worker's state, whether it
// controls the page, the theme stylesheet the page links and the value of
// --bms-sw-probe it applies, each manifest icon with the SHA-256 of the bytes
// the page received, and the addresses in the worker's cache.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [phase, base, out, profile] = process.argv.slice(2);
if (!['install', 'edited'].includes(phase) || !/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || !out || !profile || process.env.BMS_DB_DANGER_RESET !== '1') {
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
    result.page = await page.evaluate(pageState);
    result.steps.push('page');
  } catch (error) {
    result.errors.push(String(error && error.stack || error));
  } finally {
    await context.close();
    fs.writeFileSync(path.join(out, 'results-' + phase + '.json'), JSON.stringify(result, null, 2));
  }
})();
