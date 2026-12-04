// Runs exports and imports in steps in Chrome, under the Admin's Content
// Security Policy. Started by scripts/stepped-operations-runtime-test.php
// against a disposable install whose steps do one unit of work each, take
// at least 0.4 seconds, and can be made to fail.
//
//   node stepped-operations-browser-test.cjs <base URL> <JSON arguments> <report directory>
//
// Arguments: password; root, the install's folder, where the switches go:
// step-fault.txt makes the next step fail in Bonumark, http-fault.txt makes
// the server answer HTTP 500, slow-steps.txt holds each step 2 seconds;
// files, the JSON files to import: oneClick, pause, notes, noScript, shots.
// Writes results.json, with per scenario the owner's clicks, the step
// requests (action, and whether it asked for JSON), what the screen showed,
// and the downloads it saved; the colors and contrast of the controls; and
// page errors and Content Security Policy reports.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, rawArguments, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = JSON.parse(rawArguments || '{}');
fs.mkdirSync(out, {recursive: true});
const result = {export: {}, import: {}, noScript: {}, shots: {}, violations: [], errors: []};
const switchFile = (name) => path.join(args.root, name);
const setSwitch = (name, on) => {
  if (on) fs.writeFileSync(switchFile(name), '1');
  else if (fs.existsSync(switchFile(name))) fs.unlinkSync(switchFile(name));
};

// The same scan as scripts/palette-browser-test.cjs: every rendered color
// inside `scope` that no --admin-* token resolves to at that element.
function paletteScan({scope}) {
  const names = new Set();
  const collect = (rules) => {
    for (const rule of rules) {
      if (rule.style) {
        for (let index = 0; index < rule.style.length; index++) {
          if (rule.style[index].startsWith('--admin-')) names.add(rule.style[index]);
        }
      }
      if (rule.cssRules) collect(rule.cssRules);
    }
  };
  for (const sheet of document.styleSheets) {
    try { collect(sheet.cssRules); } catch (error) { /* A sheet from another origin. */ }
  }
  const colorPattern = /rgba?\([^)]*\)/g;
  const normalize = (value) => {
    const match = /^rgba?\(\s*([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?\s*\)$/.exec(value.trim());
    if (!match) return value.trim();
    const alpha = match[4] === undefined ? 1 : Number(match[4]);
    if (alpha === 0) return 'transparent';
    return 'rgba(' + [match[1], match[2], match[3]].map((part) => Math.round(Number(part))).join(', ') + ', ' + Math.round(alpha * 1000) / 1000 + ')';
  };
  const allowedCache = new Map();
  const tokenNames = Array.from(names);
  const voidElements = ['INPUT', 'IMG', 'TEXTAREA', 'SELECT', 'HR', 'IFRAME', 'VIDEO', 'AUDIO', 'CANVAS', 'svg'];
  const allowedAt = (element) => {
    const host = voidElements.includes(element.tagName) && element.parentElement ? element.parentElement : element;
    const computed = getComputedStyle(host);
    const signature = tokenNames.map((name) => computed.getPropertyValue(name)).join('|');
    if (allowedCache.has(signature)) return allowedCache.get(signature);
    const allowed = new Set(['transparent']);
    const holder = document.createElement('span');
    holder.style.cssText = 'color: rgb(1, 2, 3) !important; display: none !important;';
    const probe = document.createElement('span');
    holder.appendChild(probe);
    host.appendChild(holder);
    for (const name of tokenNames) {
      probe.style.color = 'var(' + name + ')';
      const color = getComputedStyle(probe).color;
      if (color !== 'rgb(1, 2, 3)') allowed.add(normalize(color));
      probe.style.color = '';
      probe.style.boxShadow = 'var(' + name + ')';
      for (const found of getComputedStyle(probe).boxShadow.match(colorPattern) || []) allowed.add(normalize(found));
      probe.style.boxShadow = '';
    }
    holder.remove();
    allowedCache.set(signature, allowed);
    return allowed;
  };
  const describe = (element) => {
    const parts = [];
    for (let node = element; node && node.nodeType === 1 && parts.length < 4; node = node.parentElement) {
      let part = node.tagName.toLowerCase();
      if (node.id) part += '#' + node.id;
      else if (node.classList.length) part += '.' + Array.from(node.classList).slice(0, 3).join('.');
      parts.unshift(part);
      if (node.id) break;
    }
    return parts.join(' > ');
  };
  const colorsOf = (style) => {
    const found = [];
    if (style.display === 'none' || style.visibility === 'hidden') return found;
    found.push(['color', style.color]);
    found.push(['background-color', style.backgroundColor]);
    for (const color of (style.backgroundImage || '').match(colorPattern) || []) found.push(['background-image', color]);
    for (const side of ['Top', 'Right', 'Bottom', 'Left']) {
      if (parseFloat(style['border' + side + 'Width']) > 0 && !['none', 'hidden'].includes(style['border' + side + 'Style'])) {
        found.push(['border-' + side.toLowerCase() + '-color', style['border' + side + 'Color']]);
      }
    }
    if (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0) found.push(['outline-color', style.outlineColor]);
    for (const color of (style.boxShadow || '').match(colorPattern) || []) found.push(['box-shadow', color]);
    if (style.textDecorationLine && style.textDecorationLine !== 'none') found.push(['text-decoration-color', style.textDecorationColor]);
    return found;
  };
  const root = document.querySelector(scope);
  if (!root) return {missing: scope, violations: [], checked: 0};
  const violations = [];
  let checked = 0;
  for (const element of [root, ...root.querySelectorAll('*')]) {
    if (['SCRIPT', 'STYLE', 'TEMPLATE', 'NOSCRIPT', 'BR', 'OPTION'].includes(element.tagName)) continue;
    if (element.getClientRects().length === 0) continue;
    const allowed = allowedAt(element);
    checked++;
    for (const pseudo of [null, '::before', '::after']) {
      const style = getComputedStyle(element, pseudo);
      if (pseudo && (style.content === 'none' || style.content === 'normal')) continue;
      for (const [property, value] of colorsOf(style)) {
        const color = normalize(value);
        if (!allowed.has(color)) violations.push(describe(element) + (pseudo || '') + ' ' + property + ': ' + color);
      }
    }
  }
  return {violations: Array.from(new Set(violations)), checked};
}

// The WCAG contrast of each visible step control's text against the
// background it is drawn on.
function stepContrast(scope) {
  const parse = (value) => {
    const match = /rgba?\(\s*([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?/.exec(value);
    return match ? {rgb: [Number(match[1]), Number(match[2]), Number(match[3])], alpha: match[4] === undefined ? 1 : Number(match[4])} : null;
  };
  const background = (element) => {
    for (let node = element; node; node = node.parentElement) {
      const color = parse(getComputedStyle(node).backgroundColor);
      if (color && color.alpha > 0) return color.rgb;
    }
    return [0, 0, 0];
  };
  const luminance = (rgb) => {
    const [r, g, b] = rgb.map((part) => {
      const channel = part / 255;
      return channel <= 0.03928 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
  };
  const found = [];
  const root = document.querySelector(scope);
  const selector = '[data-step-status], [data-step-error] strong, [data-step-error-message], [data-step-continue], [data-step-pause], [data-step-cancel] button';
  for (const element of root ? root.querySelectorAll(selector) : []) {
    if (element.getClientRects().length === 0 || (element.textContent || '').trim() === '') continue;
    const text = parse(getComputedStyle(element).color);
    const behind = background(element);
    const [light, dark] = [luminance(text.rgb), luminance(behind)].sort((a, b) => b - a);
    found.push({control: element.getAttribute('data-step-pause') !== null ? 'Pause' : (element.matches('[data-step-status]') ? 'status' : (element.textContent || '').trim().slice(0, 40)), ratio: Math.round(((light + 0.05) / (dark + 0.05)) * 100) / 100, color: getComputedStyle(element).color, background: 'rgb(' + behind.join(', ') + ')'});
  }
  return found;
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  // Runs one scenario; a failure is recorded with a screenshot of `shown`,
  // the page the scenario works on.
  let shown = null;
  let failures = 0;
  const step = async (label, callback) => {
    process.stdout.write(new Date().toISOString() + ' ' + label + '\n');
    try {
      await callback();
    } catch (error) {
      failures++;
      result.errors.push(label + ': ' + String(error.message || error).split('\n')[0] + (shown ? ' (on ' + shown.url() + '; failure-' + failures + '.png)' : ''));
      process.stdout.write(String(error.stack || error) + '\n');
      if (shown) await shown.screenshot({path: path.join(out, 'failure-' + failures + '.png'), fullPage: true}).catch(() => {});
    }
    for (const name of ['step-fault.txt', 'http-fault.txt', 'slow-steps.txt']) setSwitch(name, false);
  };
  // The steps each scenario sends: export.php and import.php requests that
  // run one (start, continue, import), and whether they asked for JSON.
  let scenario = '';
  const requests = [];
  const watch = (page) => {
    page.setDefaultTimeout(20000);
    page.on('pageerror', (error) => result.errors.push(page.url() + ': ' + error.message));
    page.on('console', (message) => {
      if (/Content Security Policy|Refused to (execute|load)/i.test(message.text())) result.violations.push(page.url() + ': ' + message.text());
    });
    page.on('request', (request) => {
      const address = new URL(request.url());
      if (request.method() !== 'POST' || !/\/admin\/(export|import)\.php$/.test(address.pathname)) return;
      const fields = new URLSearchParams(request.postData() || '');
      const action = fields.get('export_kind') ? 'start' : (fields.get('export_action') || fields.get('import_action') || '');
      if (!['start', 'continue', 'import'].includes(action)) return;
      requests.push({scenario, action, json: /application\/json/.test(request.headers().accept || ''), at: Date.now()});
    });
  };
  const stepsOf = (name) => requests.filter((request) => request.scenario === name);
  const signIn = async (context) => {
    const page = await context.newPage();
    watch(page);
    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(args.password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
    return page;
  };
  const visible = async (locator) => (await locator.count()) > 0 && await locator.first().isVisible();
  const text = async (locator) => (await locator.count()) > 0 ? ((await locator.first().textContent()) || '').trim() : '';
  const exportStart = (page) => page.locator('form:has(input[name="export_kind"][value="markdown"]) button[type="submit"]');
  const exportContinue = (page) => page.locator('#export-progress button[type="submit"]:has-text("Continue Export")');
  const importConfirm = (page) => page.locator('#import-confirm button[type="submit"]');
  const pauseButton = (scope) => scope.locator('button:has-text("Pause"), button:has-text("Pausing")');
  const isStepRequest = (request) => request.method() === 'POST' && /\/admin\/(export|import)\.php$/.test(new URL(request.url()).pathname) && /application\/json/.test(request.headers().accept || '');
  const screenState = async (page, scope) => {
    const region = page.locator(scope);
    return {
      status: await text(region.locator('[role="status"]').last()),
      pauseVisible: await visible(pauseButton(region)),
      continueVisible: await visible(region.locator('button[type="submit"]').first()),
      continueText: await text(region.locator('button[type="submit"]').first()),
      errorVisible: await visible(region.locator('[role="alert"]')),
      error: await text(region.locator('[role="alert"] p')),
      cancelVisible: await visible(region.locator('button:has-text("Cancel Export")')),
      focused: await page.evaluate(() => document.activeElement ? (document.activeElement.textContent || '').trim() : ''),
    };
  };
  // Starts a run with one click and selects Pause while its first step that
  // asked for JSON is running; resolves once the screen says it paused.
  const startAndPause = async (page, click, scope, name) => {
    const first = page.waitForRequest(isStepRequest, {timeout: 20000});
    await click();
    const running = await first;
    const pause = pauseButton(page.locator(scope));
    await pause.click();
    const pausing = {text: await text(pause), disabled: await pause.first().getAttribute('aria-disabled')};
    const response = await running.response();
    await page.locator(scope + ' button[type="submit"]').first().waitFor({state: 'visible'});
    const atPause = stepsOf(name).length;
    await page.waitForTimeout(1500);
    return {pausing, answer: response ? response.status() : 0, stepsAtPause: atPause, stepsAfterWait: stepsOf(name).length, screen: await screenState(page, scope)};
  };
  const saveDownload = async (download, name) => {
    const saved = path.join(out, name);
    await download.saveAs(saved);
    return saved;
  };
  const createPreview = async (page, file) => {
    await page.goto(base + '/admin/import.php');
    await page.locator('form[data-import-upload-form] input[type="file"]').setInputFiles(file);
    await Promise.all([page.waitForNavigation(), page.locator('form[data-import-upload-form] button[type="submit"]').click()]);
  };
  const flashes = async (page) => (await page.locator('.notice-stack .flash.notice p').allTextContents()).map((value) => value.trim());

  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}, acceptDownloads: true});
    // Only the install answers; while refuseDownload is set, so does not the
    // request that downloads a finished export (the Continue Export form
    // itself, which asks for no JSON).
    const isDownload = (request) => request.method() === 'POST' && /\/admin\/export\.php$/.test(new URL(request.url()).pathname) && !/application\/json/.test(request.headers().accept || '') && /(^|&)export_action=continue(&|$)/.test(request.postData() || '');
    let refuseDownload = false;
    await context.route('**/*', (route) => (new URL(route.request().url()).origin === base && !(refuseDownload && isDownload(route.request())) ? route.continue() : route.abort()).catch(() => {}));
    const page = await signIn(context);
    shown = page;

    await step('Export: one click', async () => {
      scenario = 'export-one-click';
      await page.goto(base + '/admin/export.php');
      const download = page.waitForEvent('download', {timeout: 30000});
      await exportStart(page).click();
      const file = await download;
      result.export.oneClick = {clicks: 1, steps: stepsOf(scenario), zip: await saveDownload(file, 'export-one-click.zip'), url: page.url(), screen: await screenState(page, '#export-progress')};
    });

    await step('Export: Pause and Continue', async () => {
      scenario = 'export-pause';
      await page.goto(base + '/admin/export.php');
      const paused = await startAndPause(page, () => exportStart(page).click(), '#export-progress', scenario);
      const download = page.waitForEvent('download', {timeout: 30000});
      await exportContinue(page).click();
      const file = await download;
      result.export.pause = {...paused, steps: stepsOf(scenario), zip: await saveDownload(file, 'export-pause.zip')};
    });

    await step('Export: a step that fails', async () => {
      scenario = 'export-failure';
      await page.goto(base + '/admin/export.php');
      const paused = await startAndPause(page, () => exportStart(page).click(), '#export-progress', scenario);
      setSwitch('step-fault.txt', true);
      const before = stepsOf(scenario).length;
      await exportContinue(page).click();
      await page.locator('#export-progress [role="alert"]').waitFor({state: 'visible'});
      const failed = await screenState(page, '#export-progress');
      await page.waitForTimeout(1500);
      const after = stepsOf(scenario).length;
      await page.goto(base + '/admin/export.php');
      result.export.failure = {paused: paused.screen, failed, stepsSent: after - before, progressAfterReload: await page.locator('#export-progress').count()};
    });

    await step('Export: a step the server cannot answer', async () => {
      scenario = 'export-http-failure';
      await page.goto(base + '/admin/export.php');
      await startAndPause(page, () => exportStart(page).click(), '#export-progress', scenario);
      setSwitch('http-fault.txt', true);
      await exportContinue(page).click();
      await page.locator('#export-progress [role="alert"]').waitFor({state: 'visible'});
      const failed = await screenState(page, '#export-progress');
      setSwitch('http-fault.txt', false);
      const download = page.waitForEvent('download', {timeout: 30000});
      await exportContinue(page).click();
      const file = await download;
      result.export.httpFailure = {failed, zip: await saveDownload(file, 'export-http-failure.zip')};
    });

    // The download a finished export starts is refused; Export keeps the
    // export, which Download Export then downloads.
    await step('Export: a finished export waits for its download', async () => {
      scenario = 'export-ready';
      await page.goto(base + '/admin/export.php');
      refuseDownload = true;
      const held = page.waitForRequest(isDownload, {timeout: 30000});
      await exportStart(page).click();
      await held;
      refuseDownload = false;
      await page.goto(base + '/admin/export.php');
      const waiting = {heading: await text(page.locator('#export-progress h2')), button: await text(page.locator('#export-progress [data-step-continue]')), status: await text(page.locator('#export-progress [role="status"]'))};
      const download = page.waitForEvent('download', {timeout: 30000});
      await page.locator('#export-progress button[type="submit"]:has-text("Download Export")').click();
      const file = await download;
      result.export.ready = {waiting, steps: stepsOf(scenario), zip: await saveDownload(file, 'export-ready.zip')};
    });

    await step('Import: one click', async () => {
      await createPreview(page, args.files.oneClick);
      scenario = 'import-one-click';
      // The status line, a live region, is in the page before the first step.
      const statusLine = await page.locator('#import-confirm [role="status"]').evaluate((element) => ({hidden: element.hidden, display: getComputedStyle(element).display, height: element.getBoundingClientRect().height, text: element.textContent}));
      await Promise.all([page.waitForURL(/\/admin\/content\.php/, {timeout: 30000}), importConfirm(page).click()]);
      result.import.oneClick = {clicks: 1, statusLine, steps: stepsOf(scenario), url: page.url(), flashes: await flashes(page)};
    });

    await step('Import: Pause, a step that fails, and Continue', async () => {
      await createPreview(page, args.files.pause);
      scenario = 'import-pause';
      const paused = await startAndPause(page, () => importConfirm(page).click(), '#import-confirm', scenario);
      paused.start = await page.locator('#import-confirm [name="range_start"]').inputValue();
      scenario = 'import-failure';
      setSwitch('step-fault.txt', true);
      await importConfirm(page).click();
      await page.locator('#import-confirm [role="alert"]').waitFor({state: 'visible'});
      const failed = await screenState(page, '#import-confirm');
      await page.waitForTimeout(1500);
      const failedSteps = stepsOf(scenario).length;
      setSwitch('step-fault.txt', false);
      scenario = 'import-resume';
      await Promise.all([page.waitForURL(/\/admin\/content\.php/, {timeout: 30000}), importConfirm(page).click()]);
      result.import.pause = {...paused, failed, failedSteps, resumeSteps: stepsOf(scenario), url: page.url(), flashes: await flashes(page)};
    });

    // Each item of this import is a scheduled post with no time, which a
    // step reports as imported as a draft; the last step reports them all.
    await step('Import: what every step reports', async () => {
      await createPreview(page, args.files.notes);
      scenario = 'import-notes';
      await page.locator('#import-confirm select[name="target_status"]').selectOption('original');
      await Promise.all([page.waitForURL(/\/admin\/content\.php/, {timeout: 30000}), importConfirm(page).click()]);
      result.import.notes = {steps: stepsOf(scenario), url: page.url(), flashes: await flashes(page)};
    });

    // The controls while running, paused and stopped, at 1440 x 900 and
    // 390 x 844, with their colors and contrast.
    const capture = async (name, scope) => {
      const shots = {};
      for (const [viewport, size] of [['desktop', {width: 1440, height: 900}], ['phone', {width: 390, height: 844}]]) {
        await page.setViewportSize(size);
        await page.locator(scope + ' [role="status"]').last().evaluate((element) => element.scrollIntoView({block: 'center'}));
        const file = path.join(out, name + '-' + viewport + '.png');
        await page.screenshot({path: file});
        // Where the visible step buttons are: their tops, and the space
        // between the status line and the first of them.
        const layout = await page.evaluate((selector) => {
          const root = document.querySelector(selector);
          const buttons = Array.from(root.querySelectorAll('[data-step-continue], [data-step-pause], [data-step-cancel] button')).filter((button) => button.getClientRects().length > 0);
          const status = root.querySelector('[data-step-status]').getBoundingClientRect();
          return {tops: buttons.map((button) => Math.round(button.getBoundingClientRect().top)), gap: buttons.length ? Math.round(buttons[0].getBoundingClientRect().top - status.bottom) : null};
        }, scope);
        shots[viewport] = {file, palette: await page.evaluate(paletteScan, {scope}), contrast: await page.evaluate(stepContrast, scope), overflow: await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), layout};
      }
      await page.setViewportSize({width: 1440, height: 900});
      result.shots[name] = shots;
    };
    await step('Controls: export', async () => {
      scenario = 'shots-export';
      await page.goto(base + '/admin/export.php');
      setSwitch('slow-steps.txt', true);
      const first = page.waitForRequest(isStepRequest, {timeout: 20000});
      await exportStart(page).click();
      await first;
      await capture('export-running', '#export-progress');
      await pauseButton(page.locator('#export-progress')).click();
      await exportContinue(page).waitFor({state: 'visible', timeout: 20000});
      await capture('export-paused', '#export-progress');
      setSwitch('slow-steps.txt', false);
      setSwitch('http-fault.txt', true);
      await exportContinue(page).click();
      await page.locator('#export-progress [role="alert"]').waitFor({state: 'visible'});
      await capture('export-stopped', '#export-progress');
    });
    await step('Controls: import', async () => {
      await createPreview(page, args.files.shots);
      scenario = 'shots-import';
      setSwitch('slow-steps.txt', true);
      const first = page.waitForRequest(isStepRequest, {timeout: 20000});
      await importConfirm(page).click();
      await first;
      await capture('import-running', '#import-confirm');
      await pauseButton(page.locator('#import-confirm')).click();
      await importConfirm(page).waitFor({state: 'visible', timeout: 20000});
      await capture('import-paused', '#import-confirm');
      setSwitch('slow-steps.txt', false);
      setSwitch('step-fault.txt', true);
      await importConfirm(page).click();
      await page.locator('#import-confirm [role="alert"]').waitFor({state: 'visible'});
      await capture('import-stopped', '#import-confirm');
    });
    await context.close();

    // Without JavaScript, each step is one click, as before.
    const noScript = await browser.newContext({viewport: {width: 1440, height: 900}, acceptDownloads: true, javaScriptEnabled: false});
    await noScript.route('**/*', (route) => (new URL(route.request().url()).origin === base ? route.continue() : route.abort()).catch(() => {}));
    const plain = await signIn(noScript);
    shown = plain;
    await step('Without JavaScript: export', async () => {
      scenario = 'no-script-export';
      await plain.goto(base + '/admin/export.php');
      let clicks = 0;
      let file = null;
      const pages = [];
      let button = exportStart(plain);
      while (!file && clicks < 40) {
        // A step either opens Export again or, the last one, downloads the
        // export; a download only aborts the navigation, and loads nothing.
        const outcome = await new Promise((resolve, reject) => {
          const done = (value, problem) => {
            clearTimeout(timer);
            plain.off('download', onDownload);
            plain.off('load', onLoad);
            if (problem) reject(problem);
            else resolve(value);
          };
          const onDownload = (download) => done({download});
          const onLoad = () => done({opened: true});
          const timer = setTimeout(() => done(null, Error('The click opened no page and downloaded nothing.')), 30000);
          plain.on('download', onDownload);
          plain.on('load', onLoad);
          button.click().catch((problem) => done(null, problem));
        });
        clicks++;
        if (outcome.download) {
          file = outcome.download;
          break;
        }
        pages.push({flashes: await flashes(plain), pauseVisible: await visible(pauseButton(plain.locator('#export-progress'))), continueVisible: await visible(exportContinue(plain))});
        button = exportContinue(plain);
      }
      result.noScript.export = {clicks, steps: stepsOf(scenario), pages, zip: file ? await saveDownload(file, 'export-no-script.zip') : ''};
    });
    await step('Without JavaScript: import', async () => {
      await createPreview(plain, args.files.noScript);
      scenario = 'no-script-import';
      let clicks = 0;
      const pages = [];
      while (!/\/admin\/content\.php/.test(plain.url()) && clicks < 20) {
        await Promise.all([plain.waitForNavigation(), importConfirm(plain).click()]);
        clicks++;
        pages.push({url: plain.url(), flashes: await flashes(plain), pauseVisible: await visible(pauseButton(plain.locator('#import-confirm')))});
      }
      result.noScript.import = {clicks, steps: stepsOf(scenario), pages};
    });
    await noScript.close();
  } catch (error) {
    result.errors.push('setup: ' + String(error.message || error).split('\n')[0]);
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})();
