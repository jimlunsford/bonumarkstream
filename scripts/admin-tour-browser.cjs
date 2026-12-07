// Walks every Admin screen of a disposable install in Chrome, at 1440 x 900
// and 390 x 844, with its drawers, disclosures, dialogs, menus and editor
// modes open, and records what each state draws. Started by
// scripts/admin-css-runtime-test.php and scripts/admin-screenshot-compare.php,
// which seed the install (scripts/fixtures/admin-tour.php) and read the results.
//
//   node admin-tour-browser.cjs <configuration> <base URL> <report directory> [JSON arguments]
//
// Arguments: password, records (ids from bat_records()), packages (paths of
// ZIP files to upload), and modes:
//   coverage     the start line of every Admin stylesheet rule Chrome's CSS
//                coverage saw match, per file
//   screenshots  a full-page screenshot of every state at both sizes
//   styles       a fingerprint of every element's computed style per state
//   sentinels    the sentinel colors (rgb(1, g, b)) in any computed style
//                (seen) and those drawn on screen (drawn), each with the
//                first states: the runtime test gives every literal color its own
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [configuration, base, out, rawArguments] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = rawArguments ? JSON.parse(rawArguments) : {};
const modes = args.modes || {};
const records = args.records || {};
fs.mkdirSync(out, {recursive: true});
const result = {configuration, version: '', states: [], missing: [], coverage: {}, styles: {}, seen: {}, drawn: {}, errors: [], steps: []};
const VIEWPORTS = [['desktop', {width: 1440, height: 900}], ['phone', {width: 390, height: 844}]];
// The day of the page clock.
const TOUR_DAY = '2026-01-15';
const ADMIN_SHEET = /\/assets\/admin(?:-[a-z-]+)?\.css$/;

// Runs in the page: a fingerprint of the computed style of every element
// and its ::before and ::after, keyed by its place in the document.
function styleFingerprints() {
  const hash = (text) => {
    let value = 5381;
    for (let index = 0; index < text.length; index++) value = ((value * 33) ^ text.charCodeAt(index)) >>> 0;
    return value.toString(36);
  };
  const out = {};
  const walk = (element, key) => {
    if (['SCRIPT', 'STYLE', 'TEMPLATE', 'NOSCRIPT', 'META', 'LINK', 'TITLE', 'HEAD'].includes(element.tagName)) return;
    for (const pseudo of [null, '::before', '::after']) {
      const style = getComputedStyle(element, pseudo);
      if (pseudo && (style.content === 'none' || style.content === 'normal')) continue;
      // Chrome lists custom properties in no fixed order: sort by name.
      const names = [];
      for (let index = 0; index < style.length; index++) names.push(style[index]);
      names.sort();
      out[key + (pseudo || '')] = hash(names.map((name) => name + ':' + style.getPropertyValue(name)).join(';'));
    }
    const counts = {};
    for (const child of element.children) {
      const name = child.tagName.toLowerCase();
      counts[name] = (counts[name] || 0) + 1;
      walk(child, key + '>' + name + (child.id ? '#' + child.id : '') + ':' + counts[name]);
    }
  };
  walk(document.documentElement, 'html');
  return out;
}

// Runs in the page: the sentinel colors (rgb(1, g, b), any alpha) in the
// computed style of any element or pseudo-element (seen), and those the page
// draws (drawn): on a rendered element, in its text color, background,
// visible borders and outline, shadows, decoration, form accents and SVG
// paint. A sentinel's id is g * 256 + b.
function sentinelScan() {
  const pattern = /rgba?\(1, (\d+), (\d+)/g;
  const seen = new Set();
  const drawn = new Set();
  const ids = (value) => {
    const found = [];
    if (value && value.includes('(1, ')) for (const match of value.matchAll(pattern)) found.push(Number(match[1]) * 256 + Number(match[2]));
    return found;
  };
  const properties = ['color', 'background-color', 'background-image', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
    'outline-color', 'box-shadow', 'text-shadow', 'text-decoration-color', 'caret-color', 'accent-color', 'fill', 'stroke', '-webkit-text-fill-color',
    '-webkit-text-stroke-color', 'column-rule-color', 'filter', 'border-image-source', 'scrollbar-color', '-webkit-tap-highlight-color', 'text-emphasis-color'];
  const drawnProperties = (style, element) => {
    const out = ['color', 'background-color', 'background-image', 'box-shadow', 'text-shadow', 'filter', '-webkit-text-fill-color', 'caret-color', 'accent-color', 'scrollbar-color'];
    for (const side of ['top', 'right', 'bottom', 'left']) {
      if (parseFloat(style.getPropertyValue('border-' + side + '-width')) > 0 && !['none', 'hidden'].includes(style.getPropertyValue('border-' + side + '-style'))) out.push('border-' + side + '-color');
    }
    if (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0) out.push('outline-color');
    if (style.textDecorationLine && style.textDecorationLine !== 'none') out.push('text-decoration-color');
    if (element instanceof SVGElement) out.push('fill', 'stroke');
    return out;
  };
  const scan = (element, pseudo, rendered) => {
    const style = getComputedStyle(element, pseudo);
    if (pseudo === '::before' || pseudo === '::after' || pseudo === '::marker') {
      if (style.content === 'none' || (pseudo !== '::marker' && style.content === 'normal')) return;
    }
    for (const property of properties) for (const id of ids(style.getPropertyValue(property))) seen.add(id);
    if (!rendered || style.display === 'none' || style.visibility === 'hidden') return;
    for (const property of drawnProperties(style, element)) for (const id of ids(style.getPropertyValue(property))) drawn.add(id);
  };
  for (const element of document.querySelectorAll('*')) {
    if (['SCRIPT', 'STYLE', 'TEMPLATE', 'NOSCRIPT', 'META', 'LINK', 'TITLE', 'HEAD'].includes(element.tagName)) continue;
    const rendered = element.getClientRects().length > 0;
    scan(element, null, rendered);
    scan(element, '::before', rendered);
    scan(element, '::after', rendered);
    if (element.tagName === 'LI' || element.tagName === 'SUMMARY') scan(element, '::marker', rendered);
    if ((element.tagName === 'INPUT' || element.tagName === 'TEXTAREA') && element.placeholder && !element.value) scan(element, '::placeholder', rendered);
    if (element.tagName === 'INPUT' && element.type === 'file') scan(element, '::file-selector-button', rendered);
    if (element.tagName === 'DIALOG' && element.open && element.matches(':modal')) scan(element, '::backdrop', true);
    scan(element, '::selection', false);
  }
  return {seen: Array.from(seen), drawn: Array.from(drawn)};
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox', '--font-render-hinting=none', '--disable-gpu', '--disable-partial-raster', '--force-color-profile=srgb', '--disable-lcd-text', '--disable-skia-runtime-opts']});
  result.version = browser.version();
  const context = await browser.newContext({viewport: VIEWPORTS[0][1], deviceScaleFactor: 1, reducedMotion: 'reduce', timezoneId: 'UTC', locale: 'en-US'});
  await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
  // The same page clock on every run, and the editor's 30-second server
  // autosave held until the tour runs it (window.bmsTourAutosave), so what a
  // state shows does not depend on how long the tour took to reach it.
  await context.clock.setFixedTime(new Date(TOUR_DAY + 'T12:00:00Z'));
  await context.addInitScript(() => {
    const schedule = window.setInterval;
    window.bmsTourAutosave = [];
    window.setInterval = function (callback, delay, ...rest) {
      if (delay === 30000) {
        window.bmsTourAutosave.push(callback);
        return 0;
      }
      return schedule.call(window, callback, delay, ...rest);
    };
  });
  const page = await context.newPage();
  page.setDefaultTimeout(15000);
  page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
  page.on('pageerror', (error) => result.errors.push('page error on ' + page.url() + ': ' + error.message));

  // Chrome's CSS rule usage: which rules matched an element, by stylesheet.
  const cdp = await context.newCDPSession(page);
  const sheetUrls = {};
  const sheetTexts = {};
  const used = {};
  if (modes.coverage || modes.sentinels) {
    cdp.on('CSS.styleSheetAdded', ({header}) => { sheetUrls[header.styleSheetId] = header.sourceURL; });
    await cdp.send('DOM.enable');
    await cdp.send('CSS.enable');
    await cdp.send('CSS.startRuleUsageTracking');
  }
  const flushCoverage = async () => {
    if (!modes.coverage) return;
    const {coverage} = await cdp.send('CSS.takeCoverageDelta');
    for (const rule of coverage) {
      if (!rule.used || !sheetUrls[rule.styleSheetId]) continue;
      const file = new URL(sheetUrls[rule.styleSheetId]).pathname.replace(/^.*\/assets\//, 'assets/');
      if (!ADMIN_SHEET.test('/' + file)) continue;
      if (sheetTexts[rule.styleSheetId] === undefined) {
        sheetTexts[rule.styleSheetId] = (await cdp.send('CSS.getStyleSheetText', {styleSheetId: rule.styleSheetId})).text;
      }
      const text = sheetTexts[rule.styleSheetId];
      let line = 1;
      for (let index = text.indexOf('\n'); index !== -1 && index < rule.startOffset; index = text.indexOf('\n', index + 1)) line++;
      (used[file] = used[file] || new Set()).add(line);
    }
  };
  const go = async (url) => {
    await flushCoverage();
    const response = await page.goto(base + url, {waitUntil: 'load'});
    await page.waitForTimeout(60);
    return response;
  };
  const step = (label) => { result.steps.push(label); console.log('STEP ' + label); };
  const attempt = async (label, callback) => {
    try {
      await callback();
      return true;
    } catch (error) {
      result.errors.push(label + ': ' + String(error.message || error).split('\n')[0]);
      result.missing.push(label);
      console.log('MISSING ' + label + ': ' + String(error.message || error).split('\n')[0]);
      return false;
    }
  };

  // Record one state at both sizes (or the sizes given): prepare runs after
  // each resize, so a state that a resize closes is opened again.
  const record = async (name, options = {}) => {
    const sizes = options.sizes || ['desktop', 'phone'];
    for (const [size, viewport] of VIEWPORTS) {
      if (!sizes.includes(size)) continue;
      await page.setViewportSize(viewport);
      await page.waitForTimeout(40);
      // Start from the top of the page with the pointer off it, so where an
      // earlier step scrolled or clicked does not move fixed elements or
      // leave a hover state behind.
      await page.mouse.move(-1, -1);
      await page.evaluate(() => window.scrollTo(0, 0));
      if (options.prepare) await options.prepare(size);
      await page.evaluate(() => document.fonts && document.fonts.ready);
      // Load and decode every image, lazy ones too, so a full-page capture
      // never catches one still loading or not yet painted: the application
      // marks its images decoding="async".
      await page.evaluate(() => Promise.race([
        Promise.all(Array.from(document.images).map(async (image) => {
          if (image.loading === 'lazy') image.loading = 'eager';
          if (!image.complete) {
            await new Promise((resolve) => {
              image.addEventListener('load', resolve, {once: true});
              image.addEventListener('error', resolve, {once: true});
            });
          }
          if (image.naturalWidth > 0) await image.decode().catch(() => null);
        })),
        new Promise((resolve) => setTimeout(resolve, 5000)),
      ]));
      await page.evaluate(() => Promise.race([
        new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
        new Promise((resolve) => setTimeout(resolve, 1000)),
      ]));
      // Let audio and video finish reading their source, or fail to.
      await page.waitForFunction(() => Array.from(document.querySelectorAll('audio, video')).every((media) => media.error || media.readyState >= 1 || media.networkState === 3), null, {timeout: 5000}).catch(() => null);
      // Let transitions and finite animations finish.
      await page.evaluate(() => Promise.race([
        Promise.all(document.getAnimations().filter((animation) => animation.effect && animation.effect.getComputedTiming().endTime !== Infinity).map((animation) => animation.finished.catch(() => null))),
        new Promise((resolve) => setTimeout(resolve, 3000)),
      ]));
      await page.waitForTimeout(80);
      // Native audio and video controls show a loading spinner for a moment
      // after the source settles: wait until two captures match.
      if (modes.screenshots && await page.locator('audio, video').count()) {
        let previous = '';
        for (const until = Date.now() + 6000; Date.now() < until;) {
          const capture = (await page.screenshot({fullPage: true, animations: 'disabled', caret: 'hide'})).toString('base64');
          if (capture === previous) break;
          previous = capture;
          await page.waitForTimeout(250);
        }
      }
      if (modes.styles) result.styles[name + '@' + size] = await page.evaluate(styleFingerprints);
      // Coverage counts a rule once an element's style uses it: style every
      // element, the ones in hidden subtrees included.
      else if (modes.coverage) await page.evaluate(styleFingerprints);
      if (modes.sentinels) {
        const found = await page.evaluate(sentinelScan);
        for (const kind of ['seen', 'drawn']) {
          for (const id of found[kind]) {
            const list = (result[kind][id] = result[kind][id] || []);
            if (list.length < 3) list.push(name + '@' + size);
          }
        }
      }
      if (modes.screenshots) await page.screenshot({path: path.join(out, name + '@' + size + '.png'), fullPage: true, animations: 'disabled', caret: 'hide'});
      await flushCoverage();
    }
    await page.setViewportSize(VIEWPORTS[0][1]);
    result.states.push(name);
    step(name);
  };

  // Runs in the page: for each user-action pseudo-class, the selectors of the
// elements it applies to in the Admin stylesheets: the compound selector
// that carries it, with the user-action pseudo-classes removed.
function forcedTargets() {
  const out = {hover: new Set(), focus: new Set(), 'focus-visible': new Set(), 'focus-within': new Set(), active: new Set()};
  const pseudo = /:(hover|focus-visible|focus-within|focus|active)\b/g;
  const visit = (rules) => {
    for (const rule of rules) {
      if (rule.cssRules) visit(rule.cssRules);
      if (!rule.selectorText || !/:(hover|focus|active)/.test(rule.selectorText)) continue;
      for (const selector of rule.selectorText.split(/,(?![^(]*\))/)) {
        for (const match of selector.matchAll(pseudo)) {
          // The end of the compound selector that holds this pseudo-class.
          let end = match.index + match[0].length;
          let depth = 0;
          while (end < selector.length) {
            const char = selector[end];
            if (char === '(') depth++;
            else if (char === ')') depth--;
            else if (depth === 0 && /[\s>+~]/.test(char)) break;
            end++;
          }
          const target = selector.slice(0, end).replace(pseudo, '').replace(/::?[a-z-]+$/i, '').trim();
          if (target) out[match[1]].add(target);
        }
      }
    }
  };
  for (const sheet of document.styleSheets) {
    if (!/\/assets\/admin/.test(sheet.href || '')) continue;
    try { visit(sheet.cssRules); } catch (error) { /* Another origin. */ }
  }
  return Object.fromEntries(Object.entries(out).map(([name, set]) => [name, Array.from(set)]));
}

// The states every screen shares: its disclosures open, the first action
  // menu open, the pointer on its first primary action, keyboard focus on
  // its first field, and on a phone the navigation drawer.
  const extras = async (name, options = {}) => {
    const scope = options.scope || '.admin-content';
    const closed = await page.locator(scope + ' details:not([open])').count();
    if (closed > 0) {
      await record(name + '--details', {prepare: async () => {
        await page.evaluate((selector) => document.querySelectorAll(selector + ' details').forEach((details) => { details.open = true; }), scope);
      }});
      await page.evaluate((selector) => document.querySelectorAll(selector + ' details').forEach((details) => { details.open = false; }), scope);
    }
    const primary = page.locator(scope + ' .primary-button:visible, ' + scope + ' button[type="submit"]:visible').first();
    if (await primary.count()) {
      await record(name + '--hover', {prepare: async () => {
        await primary.scrollIntoViewIfNeeded();
        await primary.hover({force: true});
      }});
      await page.mouse.move(0, 0);
    }
    const field = page.locator(scope + ' input:not([type="hidden"]):not([type="file"]):visible, ' + scope + ' select:visible, ' + scope + ' textarea:visible').first();
    if (await field.count()) {
      await record(name + '--focus', {prepare: async () => {
        await page.keyboard.press('Shift');
        await field.focus();
      }});
      await page.evaluate(() => document.activeElement && document.activeElement.blur());
    }
    if (options.drawer) {
      await record(name + '--drawer', {sizes: ['phone'], prepare: async () => {
        await page.locator('[data-admin-nav-open]').click();
        await page.locator('.admin-sidebar-backdrop:not([hidden])').waitFor();
        // The drawer opens under the pointer: move it off.
        await page.mouse.move(-1, -1);
      }});
      await page.keyboard.press('Escape');
    }
  };

  // In the analysis modes: every user-action pseudo-class forced on each
  // element an Admin rule styles with it, one kind at a time, so hover,
  // focus and active styles are matched and drawn.
  const forcedStates = async (name) => {
    if (modes.screenshots || modes.styles || !(modes.coverage || modes.sentinels)) return;
    const targets = await page.evaluate(forcedTargets);
    for (const kinds of [['hover'], ['focus', 'focus-visible', 'focus-within'], ['active', 'hover']]) {
      const forced = new Map();
      const {root} = await cdp.send('DOM.getDocument', {depth: 0});
      for (const kind of kinds) {
        for (const selector of targets[kind] || []) {
          let nodeIds = [];
          try { ({nodeIds} = await cdp.send('DOM.querySelectorAll', {nodeId: root.nodeId, selector})); } catch (error) { continue; }
          for (const nodeId of nodeIds) {
            if (!forced.has(nodeId)) forced.set(nodeId, new Set());
            forced.get(nodeId).add(kind);
          }
        }
      }
      if (forced.size === 0) continue;
      await record(name + '--forced-' + kinds[0], {sizes: ['desktop'], prepare: async () => {
        for (const [nodeId, set] of forced) {
          try { await cdp.send('CSS.forcePseudoState', {nodeId, forcedPseudoClasses: Array.from(set)}); } catch (error) { /* Node gone. */ }
        }
      }});
      for (const nodeId of forced.keys()) {
        try { await cdp.send('CSS.forcePseudoState', {nodeId, forcedPseudoClasses: []}); } catch (error) { /* Node gone. */ }
      }
    }
  };

  // Analytics reports end on the site's day. Every date on the page moves by
  // the days from that day to the page clock's, so a report reads the same
  // on any date (the tour's records are the same every day).
  const tourDates = () => page.evaluate((tourDay) => {
    const end = /through (\d{4}-\d{2}-\d{2})/.exec(document.body.innerText);
    if (!end) throw Error('The Analytics report shows no end date.');
    const shift = Date.parse(tourDay + 'T00:00:00Z') - Date.parse(end[1] + 'T00:00:00Z');
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      node.nodeValue = node.nodeValue.replace(/\b\d{4}-\d{2}-\d{2}\b/g, (date) => new Date(Date.parse(date + 'T00:00:00Z') + shift).toISOString().slice(0, 10));
    }
  }, TOUR_DAY);

  // A screen: open it, record it and its shared states.
  const screen = async (name, url, options = {}) => {
    await attempt(name, async () => {
      const response = await go(url);
      if (options.status && response && response.status() !== options.status) throw Error('HTTP ' + response.status());
      if (options.wait) await page.locator(options.wait).first().waitFor({state: 'attached'});
      if (options.setup) await options.setup();
      await record(name, {prepare: options.prepare});
      if (options.extras !== false) await extras(name, options);
      await forcedStates(name);
    });
  };

  const signIn = async () => {
    await go('/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(args.password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
  };
  const submit = async (formLocator) => {
    await Promise.all([page.waitForNavigation(), formLocator.locator('button[type=submit], input[type=submit]').first().click()]);
  };

  try {
    if (configuration === 'installer') {
      await attempt('installer', async () => {
        await go('/install.php');
        await record('installer-setup-key');
        await page.locator('#field_setup_key').fill('AAAA-AAAA-AAAA-AAAA-AAAA-AAAA');
        await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
        await record('installer-setup-key-error');
        await page.locator('#field_setup_key').fill(args.key);
        await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
        await record('installer-welcome');
        await go('/install.php?step=database');
        const database = async (password) => {
          await page.locator('#field_db_name').fill(args.db.name);
          await page.locator('#field_db_user').fill(args.db.user);
          await page.locator('#field_db_password').fill(password);
          await page.locator('#field_db_host').fill(args.db.host);
          await page.locator('#field_table_prefix').fill(args.db.prefix);
          await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
        };
        await record('installer-database');
        await extras('installer-database', {scope: 'main'});
        await forcedStates('installer-database');
        await database(args.db.password + '-wrong');
        await record('installer-database-error');
        await database(args.db.password);
        await page.locator('#field_username').waitFor();
        await record('installer-setup');
        await page.locator('#field_username').fill('owner');
        await page.locator('#field_display_name').fill('Owner');
        await page.locator('#field_password').fill(args.password);
        await page.locator('#field_confirm_password').fill(args.password + '-mismatch');
        await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
        await record('installer-setup-error');
        await page.locator('#field_username').fill('owner');
        await page.locator('#field_display_name').fill('Owner');
        await page.locator('#field_password').fill(args.password);
        await page.locator('#field_confirm_password').fill(args.password);
        await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
        await record('installer-done');
      });
    } else if (configuration === 'installer-error') {
      await attempt('installer-error', async () => {
        await go('/install.php');
        await record('installer-error-page');
      });
    } else {
      // Signed out: the sign-in screen, and a failed sign-in.
      await attempt('login', async () => {
        await go('/admin/login.php');
        await record('login');
        await forcedStates('login');
        await extras('login', {scope: 'main'});
        await page.locator('[name=username]').fill('owner');
        await page.locator('[name=password]').fill('not-the-password');
        await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
        await record('login-error');
      });
      await signIn();
      const r = records;
      const all = configuration === 'admin';
      if (all) {
        await screen('dashboard', '/admin/', {drawer: true});
        await screen('welcome', '/admin/welcome.php');
        // Stream Posts.
        for (const status of ['', 'draft', 'scheduled', 'published', 'pinned', 'trash']) {
          await screen('content' + (status ? '-' + status : ''), '/admin/content.php' + (status ? '?status=' + status : ''), {drawer: status === ''});
        }
        await screen('content-search-empty', '/admin/content.php?q=no-such-words');
        await screen('content-sorted', '/admin/content.php?sort=oldest', {extras: false});
        // Pages.
        for (const status of ['', 'draft', 'published', 'trash']) {
          await screen('pages' + (status ? '-' + status : ''), '/admin/pages.php' + (status ? '?status=' + status : ''));
        }
        await screen('pages-search-empty', '/admin/pages.php?q=no-such-words', {extras: false});
      } else {
        await screen('dashboard', '/admin/', {extras: false});
        await screen('content', '/admin/content.php', {extras: false});
      }

      // The editor: each mode, the media picker, keyboard shortcuts, Screen
      // Controls, side cards, the Location card and its Add a place dialog.
      const editor = async (name, url, full) => {
        await attempt(name, async () => {
          await go(url);
          await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
          const mode = async (which) => {
            await page.locator('#editor-tab-' + which).click();
            await page.locator('#editor-tab-' + which + '[aria-selected="true"]').waitFor();
          };
          await record(name + '-visual');
          await forcedStates(name + '-visual');
          if (!full) return;
          await extras(name, {scope: '.admin-content', drawer: true});
          await mode('markdown');
          await record(name + '-markdown');
          await mode('preview');
          await page.waitForTimeout(300);
          await record(name + '-preview');
          await mode('visual');
          const visible = (selector) => page.locator(selector).locator('visible=true').first();
          await attempt(name + '-media-picker', async () => {
            await visible('[data-open-media-picker]').click();
            await page.locator('.media-picker:not([hidden])').waitFor();
            await record(name + '-media-picker');
            const library = page.locator('.media-picker:not([hidden]) [role=tab], .media-picker:not([hidden]) .media-picker-tab').filter({hasText: /library/i}).first();
            if (await library.count()) {
              await library.click();
              await page.locator('.media-picker:not([hidden]) .media-picker-item').first().waitFor();
              await record(name + '-media-picker-library');
              await forcedStates(name + '-media-picker-library');
            }
            // Back on the upload tab, a file dragged over the upload area.
            const upload = page.locator('.media-picker:not([hidden]) [data-media-tab="upload"]').first();
            if (await upload.count()) await upload.click();
            const dropzone = page.locator('.media-picker:not([hidden]) .media-upload-dropzone').first();
            if (await dropzone.count()) {
              await dropzone.waitFor();
              await record(name + '-media-picker-dragging', {prepare: async () => {
                await dropzone.evaluate((zone) => zone.dispatchEvent(new DragEvent('dragenter', {bubbles: true, cancelable: true})));
              }});
            }
            await page.keyboard.press('Escape');
            await page.locator('.media-picker[hidden]').waitFor({state: 'attached'});
          });
          await attempt(name + '-shortcuts', async () => {
            await visible('[data-shortcuts-toggle]').click();
            await page.locator('#editor-shortcuts-panel:not([hidden])').waitFor();
            await record(name + '-shortcuts');
            await page.keyboard.press('Escape');
          });
          await attempt(name + '-screen-controls', async () => {
            await record(name + '-screen-controls', {prepare: async () => {
              if (await page.locator('#editor-screen-controls-panel[hidden]').count()) await visible('[data-screen-controls-toggle]').click();
              await page.locator('#editor-screen-controls-panel:not([hidden])').waitFor();
            }});
            await visible('[data-screen-controls-toggle]').click();
          });
          // Screen Controls: each density and layout, and a sidebar that does
          // not stick, each set in the panel and recorded with it closed.
          const screenControl = async (change) => {
            if (await page.locator('#editor-screen-controls-panel[hidden]').count()) await visible('[data-screen-controls-toggle]').click();
            await page.locator('#editor-screen-controls-panel:not([hidden])').waitFor();
            await change();
            await visible('[data-screen-controls-toggle]').click();
            await page.locator('#editor-screen-controls-panel[hidden]').waitFor({state: 'attached'});
          };
          for (const [control, value] of [['density', 'compact'], ['density', 'spacious'], ['layout', 'wide'], ['layout', 'single']]) {
            await attempt(name + '-' + control + '-' + value, async () => {
              await screenControl(() => page.locator('[data-screen-' + control + ']').selectOption(value));
              await record(name + '-' + control + '-' + value);
            });
          }
          await attempt(name + '-sidebar-not-sticky', async () => {
            await screenControl(() => page.locator('[data-screen-toggle="stickySidebar"]').setChecked(false));
            await record(name + '-sidebar-not-sticky', {sizes: ['desktop']});
          });
          await attempt(name + '-screen-reset', async () => {
            await screenControl(() => page.locator('[data-screen-controls-reset]').click());
          });
          await attempt(name + '-cards', async () => {
            const open = page.locator('[data-side-cards-open]').locator('visible=true').first();
            if (await open.count()) await open.click();
            await record(name + '-cards');
          });
          await attempt(name + '-focus-mode', async () => {
            const focus = visible('[data-editor-focus-toggle]');
            await focus.click();
            await record(name + '-focus-mode');
            await focus.click();
          });
          // The server autosave: one that fails and keeps a browser backup, then one that saves.
          if (await page.locator('[data-bonumark-editor][data-autosave-enabled="1"]').count()) await attempt(name + '-autosave-states', async () => {
            await page.locator('#stream_title, #page_title, input[name="title"]').first().fill('A walk by the harbor, edited');
            await page.locator('[data-save-state="dirty"]').waitFor({state: 'attached'});
            await record(name + '-unsaved');
            // Hold the autosave request while it is saving, then fail it.
            let release;
            const held = new Promise((resolve) => { release = resolve; });
            await page.route('**/admin/*autosave*', async (route) => { await held; await route.fulfill({status: 500, body: ''}); });
            await page.evaluate(() => window.bmsTourAutosave.forEach((callback) => callback()));
            await page.locator('[data-save-state="saving"]').waitFor({state: 'attached'});
            await record(name + '-autosaving');
            release();
            await page.locator('[data-save-state="warning"]').waitFor({state: 'attached'});
            await record(name + '-autosave-failed');
            await page.unroute('**/admin/*autosave*');
            await page.evaluate(() => window.bmsTourAutosave.forEach((callback) => callback()));
            await page.locator('[data-save-state="saved"]').waitFor({state: 'attached'});
            await record(name + '-autosaved');
          });
          if (await page.locator('.editor-location-card').count()) {
            await attempt(name + '-place', async () => {
              if (await page.locator('.editor-location-card.is-collapsed').count()) await page.locator('.editor-location-card [data-side-card-toggle]').click();
              const select = page.locator('.editor-location-card [data-place-select]');
              if (await page.locator('.editor-location-card [data-place-change]:visible').count()) await page.locator('.editor-location-card [data-place-change]').click();
              await select.selectOption({index: 1});
              await page.locator('.editor-location-card .local-places-selected.is-selected').waitFor();
              await record(name + '-place');
              await page.locator('.editor-location-card [data-place-change]').click();
              // Nearby search without location access reports an error.
              await page.locator('.editor-location-card [data-place-nearby]').click();
              await page.locator('.editor-location-card .local-places-status.is-error').waitFor();
              await record(name + '-place-nearby-error');
              await page.locator('.editor-location-card [data-place-create-open]').click();
              await page.locator('.editor-location-card [data-place-create-modal]:not([hidden])').waitFor();
              await record(name + '-place-dialog');
              // Saving the new place without location access reports an error.
              await page.locator('.editor-location-card [data-place-save]').click();
              await page.locator('.editor-location-card .local-places-create-status.is-error').waitFor();
              await record(name + '-place-dialog-error');
              await page.locator('.editor-location-card .local-places-create-close').click();
            });
          }
        });
      };
      if (all) {
        await editor('editor-published', '/admin/edit.php?type=published&file=harbor-walk.md', true);
        // A captioned image inserted from the media picker into the Visual
        // pane, and the warning for a new slug of a published post.
        await attempt('editor-media-inserted', async () => {
          await go('/admin/edit.php?type=published&file=harbor-walk.md');
          await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
          await page.locator('[data-open-media-picker]').locator('visible=true').first().click();
          await page.locator('.media-picker:not([hidden])').waitFor();
          const library = page.locator('.media-picker:not([hidden]) [role=tab], .media-picker:not([hidden]) .media-picker-tab').filter({hasText: /library/i}).first();
          if (await library.count()) await library.click();
          await page.locator('.media-picker:not([hidden]) .media-picker-item[data-media-caption]:not([data-media-caption=""])').first().click();
          await page.locator('#visual-editor figure').first().waitFor();
          await record('editor-media-inserted');
        });
        await attempt('editor-slug-change', async () => {
          await go('/admin/edit.php?type=published&file=harbor-walk.md');
          await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
          const card = '[data-editor-card="post-url"]';
          if (await page.locator(card + '.is-collapsed').count()) await page.locator(card + ' [data-side-card-toggle]').click();
          await page.locator('#stream_slug').fill('harbor-walk-renamed');
          await page.locator('[data-slug-change-warning]:not([hidden])').waitFor();
          await record('editor-slug-change');
          await page.locator(card + ' [data-side-card-toggle]').click();
        });
        await editor('editor-draft', '/admin/edit.php?type=drafts&file=draft-idea.md', false);
        await editor('editor-scheduled', '/admin/edit.php?type=scheduled&file=scheduled-post.md', false);
        // A browser autosave newer than the saved draft offers recovery.
        await attempt('editor-autosave', async () => {
          await go('/admin/edit.php?type=drafts&file=draft-untitled.md');
          await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
          const key = await page.locator('input[name="autosave_key"]').first().inputValue();
          await page.evaluate((entry) => localStorage.setItem(entry, JSON.stringify({title: 'Recovered', slug: 'draft-untitled', markdown: 'A recovered paragraph.', savedAt: '2030-01-01T00:00:00.000Z'})), key);
          await go('/admin/edit.php?type=drafts&file=draft-untitled.md');
          await page.locator('[data-autosave-banner]:not([hidden])').waitFor();
          await record('editor-autosave');
          await page.evaluate((entry) => localStorage.removeItem(entry), key);
        });
        await editor('page-editor', '/admin/page-edit.php?type=published&file=about.md', true);
        await editor('page-new', '/admin/page-new.php', false);
        await screen('quick-edit', '/admin/quick-edit.php?type=published&file=first-light.md');
        await screen('revisions', '/admin/revisions.php?slug=first-light');
        await screen('revision-view', '/admin/revisions.php?slug=first-light&view=' + (r.revisions || [0])[0], {extras: false});
        await screen('revision-missing', '/admin/revisions.php?slug=first-light&view=' + (r.revisions || [0, 0])[1], {extras: false});
        await screen('revision-compare', '/admin/compare-revision.php?id=' + (r.revisions || [0])[0], {extras: false});
        await screen('revision-compare-missing', '/admin/compare-revision.php?id=' + (r.revisions || [0, 0])[1], {extras: false});
        await screen('preview-post', '/admin/preview.php?type=published&file=harbor-walk.md', {extras: false});
        await screen('error-page', '/admin/edit.php?type=published&file=no-such-post.md', {extras: false});

        // Media.
        await screen('media', '/admin/media.php');
        await screen('media-trash', '/admin/media.php?status=trash', {extras: false});
        await screen('media-search-empty', '/admin/media.php?s=no-such-file', {extras: false});
        await attempt('media-details', async () => {
          await go('/admin/media.php');
          await record('media-details', {prepare: async () => {
            if (!(await page.locator('[data-media-details-dialog][open]').count())) await page.locator('[data-media-details-open]').first().click();
            await page.locator('[data-media-details-dialog][open]').waitFor();
          }});
          await page.keyboard.press('Escape');
        });
        await screen('media-edit', '/admin/media-edit.php?id=' + r.media);
        await screen('media-edit-warning', '/admin/media-edit.php?id=' + r.mediaWarning, {extras: false});
        await screen('media-edit-trashed', '/admin/media-edit.php?id=' + r.mediaTrashed, {extras: false});
        await screen('media-upload', '/admin/media-upload.php');
        await screen('media-regenerate', '/admin/media-regenerate.php');
        await attempt('media-regenerate-result', async () => {
          await go('/admin/media-regenerate.php');
          await submit(page.locator('form.media-regen-card').first());
          await page.locator('.media-regen-result-list').waitFor({state: 'attached'});
          await record('media-regenerate-result');
        });

        // Comments and accounts.
        for (const status of ['', 'pending', 'approved', 'spam', 'trash']) {
          await screen('comments' + (status ? '-' + status : ''), '/admin/comments.php' + (status ? '?status=' + status : ''), {extras: status === ''});
        }
        await screen('comments-search-empty', '/admin/comments.php?q=no-such-words', {extras: false});
        for (const status of ['', 'pending', 'active', 'inactive']) {
          await screen('users' + (status ? '-' + status : ''), '/admin/users.php' + (status ? '?status=' + status : ''), {extras: status === ''});
        }
        await screen('user-edit-owner', '/admin/user-edit.php?id=' + r.owner);
        await screen('user-edit-commenter', '/admin/user-edit.php?id=' + r.commenter);
        await screen('user-new', '/admin/user-new.php');
        await screen('account', '/admin/user.php');
        await screen('registration', '/admin/registration.php');

        // Design.
        await screen('theme', '/admin/theme.php');
        await screen('theme-details', '/admin/theme-details.php?slug=default');
        await screen('theme-settings', '/admin/theme-settings.php');
        await screen('theme-install', '/admin/theme-install.php');
        await screen('theme-delete', '/admin/theme-delete.php?slug=default', {extras: false});
        await screen('site-identity', '/admin/site-identity.php');
        await screen('navigation', '/admin/navigation.php');

        // Settings.
        for (const route of ['settings-index', 'settings', 'settings-reading', 'settings-writing', 'security', 'mail', 'remote-posting', 'scheduled-tasks', 'activitypub']) {
          await screen(route, '/admin/' + route + '.php');
        }
        // Local Places.
        await screen('places', '/admin/places.php');
        await screen('places-search-empty', '/admin/places.php?q=no-such-place', {extras: false});
        await screen('place-edit', '/admin/place-edit.php?id=' + r.place);
        await screen('place-new', '/admin/place-edit.php');
        await screen('place-delete', '/admin/place-delete.php?id=' + r.place, {extras: false});

        // System.
        for (const route of ['tools', 'system-check', 'export', 'import-markdown', 'analytics', 'help']) {
          await screen(route, '/admin/' + route + '.php', route === 'analytics' ? {setup: tourDates} : {});
        }
        await screen('analytics-week', '/admin/analytics.php?range=7d', {extras: false, setup: tourDates});
        await screen('import', '/admin/import.php');
        // An import preview from a staged Markdown file.
        if (args.packages && args.packages.import) {
          await attempt('import-preview', async () => {
            await go('/admin/import.php');
            const form = page.locator('form:has(input[name="import_file"])').first();
            await form.locator('input[name="import_file"]').setInputFiles(args.packages.import);
            await submit(form);
            await page.locator('[name="preview_token"]').first().waitFor({state: 'attached'});
            await record('import-preview');
            await extras('import-preview');
          });
        }
        // An import preview of a WordPress export whose posts carry warnings.
        if (args.packages && args.packages.importWordPress) {
          await attempt('import-preview-wordpress', async () => {
            await go('/admin/import.php');
            const form = page.locator('form:has(input[name="import_file"])').first();
            await form.locator('input[name="import_file"]').setInputFiles(args.packages.importWordPress);
            await submit(form);
            await page.locator('.warning-text').first().waitFor({state: 'attached'});
            await record('import-preview-wordpress');
          });
        }
        await screen('link-recovery', '/admin/link-recovery.php');
        await screen('editor-recovery', '/admin/editor-recovery.php');
        await screen('upgrade', '/admin/upgrade.php');
        // The upgrade review of a newer package, and a refused older one.
        const upload = async (file) => {
          await go('/admin/upgrade.php');
          const form = page.locator('form:has(input[name="upgrade_zip"])').first();
          await form.locator('input[name="upgrade_zip"]').setInputFiles(file);
          await submit(form);
        };
        if (args.packages && args.packages.older) {
          await attempt('upgrade-refused', async () => {
            await upload(args.packages.older);
            await record('upgrade-refused');
          });
        }
        if (args.packages && args.packages.newer) {
          await attempt('upgrade-review', async () => {
            await upload(args.packages.newer);
            await page.locator('[name="confirm_upgrade"]').first().waitFor({state: 'attached'});
            await record('upgrade-review');
            await extras('upgrade-review');
            const cancel = page.locator('form:has([name="cancel_upgrade"])').first();
            await Promise.all([page.waitForNavigation(), cancel.locator('[name="cancel_upgrade"]').click()]);
          });
        }
        // Notices: an info, a success, an error, and a warning.
        await attempt('notice-info', async () => {
          await go('/admin/content.php');
          await page.locator('#content_bulk_action').selectOption('');
          await submit(page.locator('#content_bulk_action').locator('xpath=ancestor::form[1]'));
          await page.locator('.flash.notice.info').waitFor();
          await record('notice-info');
        });
        await attempt('notice-success', async () => {
          await go('/admin/welcome.php');
          await submit(page.locator('.admin-content form').last());
          await page.locator('.flash.notice.success').waitFor();
          await record('notice-success');
        });
        await attempt('notice-error', async () => {
          await go('/admin/theme-install.php');
          const form = page.locator('form:has(input[name="theme_zip"])').first();
          await form.locator('input[name="theme_zip"]').setInputFiles(args.packages.older);
          await submit(form);
          await page.locator('.flash.notice.error').waitFor();
          await record('notice-error');
        });
      } else if (configuration === 'activitypub') {
        await screen('activitypub', '/admin/activitypub.php');
        await screen('ap-content', '/admin/content.php', {extras: false});
        await screen('ap-settings-index', '/admin/settings-index.php', {extras: false});
        await screen('ap-scheduled-tasks', '/admin/scheduled-tasks.php', {extras: false});
        await screen('ap-system-check', '/admin/system-check.php', {extras: false});
        await screen('ap-comments', '/admin/comments.php', {extras: false});
        await editor('ap-editor', '/admin/edit.php?type=published&file=harbor-walk.md', false);
        await editor('ap-editor-draft', '/admin/edit.php?type=drafts&file=draft-idea.md', false);
      } else if (configuration === 'recovery') {
        // An upgrade that stopped part way, and a package to resume it with
        // that is not the one that started it.
        await screen('recovery-dashboard', '/admin/', {extras: false});
        await screen('recovery-upgrade', '/admin/upgrade.php');
        await attempt('recovery-review', async () => {
          await go('/admin/upgrade.php');
          const form = page.locator('form:has(input[name="upgrade_zip"])').first();
          await form.locator('input[name="upgrade_zip"]').setInputFiles(args.packages.newer);
          await submit(form);
          await page.locator('[name="acknowledge_different_package"]').waitFor({state: 'attached'});
          await record('recovery-review');
          await extras('recovery-review');
        });
      } else if (configuration === 'mail') {
        await screen('mail-configured', '/admin/mail.php');
        await screen('mail-users', '/admin/users.php?status=pending', {extras: false});
        await screen('mail-user-edit', '/admin/user-edit.php?id=' + r.commenter, {extras: false});
        await screen('mail-registration', '/admin/registration.php', {extras: false});
        await screen('mail-security', '/admin/security.php', {extras: false});
        await screen('mail-settings-index', '/admin/settings-index.php', {extras: false});
      }
    }
    await flushCoverage();
  } finally {
    for (const [file, lines] of Object.entries(used)) result.coverage[file] = Array.from(lines).sort((a, b) => a - b);
    await browser.close();
    fs.writeFileSync(path.join(out, 'results-' + configuration + '.json'), JSON.stringify(result));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
