// Opens the screens of a disposable install in Chrome and records the colors
// they render. Started by scripts/palette-runtime-test.php, which seeds the
// install and checks the results.
//
//   node palette-browser-test.cjs <scenario> <base URL> <report directory> [JSON arguments]
//
// For every state a scenario opens, it records each color that a visible
// element or pseudo-element renders (text, background, borders, outline,
// shadows, gradients) which is not the value of an --admin-* token at that
// element, and saves a screenshot at 1440 x 900 and at 390 x 844.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [scenario, base, out, rawArguments] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = rawArguments ? JSON.parse(rawArguments) : {};
fs.mkdirSync(out, {recursive: true});
const result = {scenario, version: '', states: {}, values: {}, steps: []};
const step = (label) => { result.steps.push(label); console.log('STEP ' + label); };
const VIEWPORTS = [['desktop', {width: 1440, height: 900}], ['phone', {width: 390, height: 844}]];
const SCALE = Number(process.env.BMS_PALETTE_SCREENSHOT_SCALE || 1);

// Runs in the page. Lists every rendered color inside `scope` that no
// --admin-* token resolves to at that element. Token names come from the
// page's own stylesheets, and each is resolved where it is used, so a token
// that the page does not define allows nothing.
function paletteScan({scope, ignore}) {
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
  // The colors the tokens resolve to at `element`: a color token directly,
  // and the color inside a shadow token. Custom properties inherit, so a
  // probe inside the element sees the element's own token values.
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
  const skip = ignore ? Array.from(document.querySelectorAll(ignore)) : [];
  const violations = [];
  let checked = 0;
  const elements = [root, ...root.querySelectorAll('*')];
  for (const element of elements) {
    if (skip.some((ignored) => ignored === element || ignored.contains(element))) continue;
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

// Runs in the page. The computed layout and look of every element in each
// region, keyed by its tag, its classes, and its place among elements with
// the same tag and classes. Elements inside `skip` are left out.
function layoutOf({regions, skip}) {
  const properties = ['display', 'position', 'float', 'box-sizing', 'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'align-content',
    'row-gap', 'column-gap', 'grid-template-columns', 'grid-template-rows', 'width', 'max-width', 'min-height',
    'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
    'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'border-radius', 'background-color', 'background-image', 'box-shadow',
    'color', 'font-family', 'font-size', 'font-weight', 'line-height', 'letter-spacing', 'text-align', 'text-transform', 'text-decoration-line',
    'list-style-type', 'overflow-x', 'overflow-y', 'visibility', 'opacity'];
  const out = {};
  for (const [name, selector] of Object.entries(regions)) {
    const root = document.querySelector(selector);
    if (!root) { out[name] = null; continue; }
    const map = {};
    const counts = {};
    for (const element of [root, ...root.querySelectorAll('*')]) {
      if (skip && element.closest(skip)) continue;
      if (['SCRIPT', 'STYLE', 'TEMPLATE', 'NOSCRIPT', 'LINK', 'META'].includes(element.tagName)) continue;
      const classes = Array.from(element.classList).filter((name) => name !== 'is-preview-mode').sort().join('.');
      const base = element.tagName.toLowerCase() + (classes ? '.' + classes : '');
      counts[base] = (counts[base] || 0) + 1;
      const style = getComputedStyle(element);
      map[base + ':' + counts[base]] = Object.fromEntries(properties.map((property) => [property, style.getPropertyValue(property)]));
    }
    out[name] = map;
  }
  return out;
}

// Runs in the page. The preview bar's computed look.
function previewBarStyles() {
  const pick = (selector, properties) => {
    const element = document.querySelector(selector);
    if (!element) return null;
    const style = getComputedStyle(element);
    return Object.fromEntries(properties.map((property) => [property, style.getPropertyValue(property)]));
  };
  const box = ['display', 'position', 'top', 'z-index', 'box-sizing', 'align-items', 'justify-content', 'flex-direction', 'row-gap', 'column-gap',
    'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'margin-top', 'margin-bottom', 'background-color', 'color',
    'border-top-width', 'border-bottom-width', 'border-bottom-style', 'border-bottom-color', 'font-family', 'font-size', 'line-height', 'font-weight'];
  const bar = document.querySelector('.bonumark-preview-bar');
  return {
    bar: pick('.bonumark-preview-bar', box),
    strong: pick('.bonumark-preview-bar strong', ['color', 'font-weight', 'font-size', 'letter-spacing', 'font-family']),
    label: pick('.bonumark-preview-bar span', ['color', 'font-size', 'font-family']),
    link: pick('.bonumark-preview-bar a', ['color', 'background-color', 'text-decoration-line', 'border-top-width', 'border-top-style', 'border-top-color',
      'border-top-left-radius', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'font-size', 'font-weight', 'font-family', 'display']),
    height: bar ? Math.round(bar.getBoundingClientRect().height * 100) / 100 : 0,
  };
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  result.version = browser.version();
  try {
    const context = await browser.newContext({viewport: VIEWPORTS[0][1], deviceScaleFactor: SCALE});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    // Leave a page with unsaved changes when asked; dismiss any other dialog.
    page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));

    const signIn = async () => {
      await page.goto(base + '/admin/login.php');
      await page.locator('[name=username]').fill('owner');
      await page.locator('[name=password]').fill(args.password);
      await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
    };

    // Records the colors of one state at both sizes and saves a screenshot of each.
    const record = async (name, options = {}) => {
      const scope = options.scope || 'body';
      const entry = {url: page.url(), sizes: {}};
      for (const [size, viewport] of VIEWPORTS) {
        await page.setViewportSize(viewport);
        if (options.prepare) await options.prepare(size);
        await page.waitForTimeout(80);
        // A public theme page has no Admin palette to check: only its screenshot is kept.
        entry.sizes[size] = options.scan === false ? null : await page.evaluate(paletteScan, {scope, ignore: options.ignore || ''});
        await page.screenshot({path: path.join(out, name + '-' + size + '.png'), fullPage: Boolean(options.fullPage)});
      }
      await page.setViewportSize(VIEWPORTS[0][1]);
      result.states[name] = entry;
      step(name);
    };

    if (scenario === 'installer') {
      // A wrong key, the key, the database step with a failed and a working
      // connection, and the site setup, which installs the site.
      await page.goto(base + '/install.php');
      await record('installer-setup-key');
      await page.locator('#field_setup_key').fill('AAAA-AAAA-AAAA-AAAA-AAAA-AAAA');
      await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
      await record('installer-setup-key-error');
      await page.locator('#field_setup_key').fill(args.key);
      await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
      await record('installer-welcome');
      await page.goto(base + '/install.php?step=database');
      const database = async (password) => {
        await page.locator('#field_db_name').fill(args.db.name);
        await page.locator('#field_db_user').fill(args.db.user);
        await page.locator('#field_db_password').fill(password);
        await page.locator('#field_db_host').fill(args.db.host);
        await page.locator('#field_table_prefix').fill(args.db.prefix);
        await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
      };
      await record('installer-database');
      await database(args.db.password + '-wrong');
      await record('installer-database-error');
      await database(args.db.password);
      await page.locator('#field_username').waitFor();
      await record('installer-setup', {fullPage: true});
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
      result.values.installedUrl = page.url();
      step('installed');
    } else if (scenario === 'installer-error') {
      // The installer's own error page.
      const response = await page.goto(base + '/install.php');
      result.values.status = response ? response.status() : 0;
      await record('installer-error-page');
    } else if (scenario === 'editor') {
      await signIn();
      const open = async (url) => {
        await page.goto(base + url);
        // The editor script marks its root with the current mode once it runs.
        await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
      };
      const mode = async (name) => {
        await page.locator('#editor-tab-' + name).click();
        await page.locator('#editor-tab-' + name + '[aria-selected="true"]').waitFor();
      };
      await open('/admin/edit.php?type=published&file=' + args.post + '.md');
      await mode('visual');
      // The fonts of the Admin body and of the text in the Visual pane.
      result.values.fonts = await page.evaluate(() => {
        const family = (node) => getComputedStyle(node).fontFamily;
        const pane = document.querySelector('#visual-editor');
        return {
          admin: family(document.body),
          visual: pane ? family(pane) : '',
          visualText: pane ? Array.from(pane.querySelectorAll('p, li')).map(family) : [],
        };
      });
      await record('editor-visual', {scope: '.dual-editor'});
      await mode('markdown');
      await record('editor-markdown', {scope: '.dual-editor'});
      await mode('preview');
      await record('editor-preview', {scope: '.dual-editor'});
      await mode('visual');
      if (args.states) {
        const visible = (selector) => page.locator(selector).locator('visible=true').first();
        // The media picker, on its Upload Files tab.
        await visible('[data-open-media-picker]').click();
        await page.locator('.media-picker:not([hidden])').waitFor();
        await record('editor-media-picker', {scope: '.media-picker'});
        await page.keyboard.press('Escape');
        await page.locator('.media-picker[hidden]').waitFor({state: 'attached'});
        // The keyboard shortcuts dialog.
        await visible('[data-shortcuts-toggle]').click();
        await page.locator('#editor-shortcuts-panel:not([hidden])').waitFor();
        await record('editor-shortcuts', {scope: '#editor-shortcuts-panel'});
        await page.keyboard.press('Escape');
        await page.locator('#editor-shortcuts-panel[hidden]').waitFor({state: 'attached'});
        // Screen Controls, opened at each size.
        await record('editor-screen-controls', {
          scope: '#editor-screen-controls-panel',
          prepare: async () => {
            if (await page.locator('#editor-screen-controls-panel[hidden]').count()) {
              await visible('[data-screen-controls-toggle]').click();
            }
            await page.locator('#editor-screen-controls-panel:not([hidden])').waitFor();
          },
        });
        await visible('[data-screen-controls-toggle]').click();
        // A saved place chosen in Location, then the Add a place dialog. The
        // Location card starts collapsed.
        if (await page.locator('.editor-location-card.is-collapsed').count()) {
          await page.locator('.editor-location-card [data-side-card-toggle]').click();
        }
        const select = page.locator('.editor-location-card [data-place-select]');
        await select.selectOption({index: 1});
        await page.locator('.editor-location-card .local-places-selected.is-selected').waitFor();
        await record('editor-place-selected', {scope: '.editor-location-card .local-places-selected', prepare: async () => {
          await page.locator('.editor-location-card .local-places-selected').evaluate((element) => element.scrollIntoView({block: 'center'}));
        }});
        await page.locator('.editor-location-card [data-place-change]').click();
        await page.locator('.editor-location-card [data-place-create-open]').click();
        await page.locator('.editor-location-card [data-place-create-modal]:not([hidden])').waitFor();
        await record('editor-place-dialog', {scope: '.editor-location-card .local-places-create-modal'});
        // The area behind the dialog: the backdrop's color with the pointer on
        // the dialog and on the backdrop, the --admin-overlay value there, and
        // a screenshot of each.
        result.values.placeBackdrop = {scale: SCALE};
        for (const [size, viewport] of VIEWPORTS) {
          await page.setViewportSize(viewport);
          await page.waitForTimeout(80);
          const dialog = await page.locator('.editor-location-card .local-places-create-dialog').boundingBox();
          const entry = {dialog};
          for (const [state, point] of [['rest', {x: dialog.x + dialog.width / 2, y: dialog.y + dialog.height / 2}], ['hover', {x: 4, y: 4}]]) {
            await page.mouse.move(point.x, point.y);
            await page.waitForTimeout(80);
            entry[state] = await page.locator('.editor-location-card .local-places-create-backdrop').evaluate((element) => {
              const probe = document.createElement('span');
              probe.style.backgroundColor = 'var(--admin-overlay)';
              element.parentElement.appendChild(probe);
              const overlay = getComputedStyle(probe).backgroundColor;
              probe.remove();
              return {background: getComputedStyle(element).backgroundColor, overlay};
            });
            entry[state].screenshot = 'editor-place-dialog-' + state + '-' + size + '.png';
            await page.screenshot({path: path.join(out, entry[state].screenshot)});
          }
          result.values.placeBackdrop[size] = entry;
        }
        await page.setViewportSize(VIEWPORTS[0][1]);
        await page.locator('.editor-location-card .local-places-create-close').click();
        // A local browser backup newer than the saved post offers recovery.
        const key = await page.locator('input[name="autosave_key"]').inputValue();
        result.values.autosaveKey = key;
        await page.evaluate((entry) => localStorage.setItem(entry.key, JSON.stringify({title: 'Palette Post', slug: 'palette-post', markdown: 'A recovered paragraph.', savedAt: new Date().toISOString()})), {key});
        // Choosing a place left unsaved changes, so the editor asks before leaving.
        await open('/admin/edit.php?type=published&file=' + args.post + '.md');
        await page.locator('[data-autosave-banner]:not([hidden])').waitFor();
        await record('editor-autosave-banner', {scope: '[data-autosave-banner]', prepare: async () => {
          await page.locator('[data-autosave-banner]').evaluate((element) => element.scrollIntoView({block: 'center'}));
        }});
      }
    } else if (scenario === 'preview') {
      // Each target's saved preview and its live page: a published Stream Post
      // and a published Page.
      await signIn();
      result.values.layout = {};
      result.values.bodyClasses = {};
      result.values.bar = {};
      for (const target of args.targets) {
        const regions = {header: '.public-site-header', footer: '.site-footer', content: target.content, page: 'body'};
        // The body classes the server sends, before any script adds its own.
        const servedClasses = async (url) => {
          const html = await (await page.request.get(base + url)).text();
          return ((/<body\b[^>]*\bclass="([^"]*)"/.exec(html) || [])[1] || '').split(/\s+/).filter(Boolean).sort();
        };
        result.values.layout[target.name] = {};
        for (const [size, viewport] of VIEWPORTS) {
          await page.setViewportSize(viewport);
          await page.goto(base + target.permalink);
          const live = await page.evaluate(layoutOf, {regions, skip: ''});
          const liveStylesheets = await page.evaluate(() => Array.from(document.querySelectorAll('link[rel="stylesheet"]')).map((link) => new URL(link.href).pathname));
          await page.goto(base + target.preview);
          const preview = await page.evaluate(layoutOf, {regions, skip: '.bonumark-preview-bar'});
          const stylesheets = await page.evaluate(() => Array.from(document.querySelectorAll('link[rel="stylesheet"]')).map((link) => new URL(link.href).pathname));
          if (target.name === 'post') {
            result.values.liveStylesheets = liveStylesheets;
            result.values.stylesheets = stylesheets;
          }
          result.values.bodyClasses[target.name] = {live: await servedClasses(target.permalink), preview: await servedClasses(target.preview)};
          // The same preview without the stylesheets the preview adds for its bar.
          const added = stylesheets.filter((sheet) => !liveStylesheets.includes(sheet));
          await page.evaluate((sheets) => document.querySelectorAll('link[rel="stylesheet"]').forEach((link) => {
            if (sheets.includes(new URL(link.href).pathname)) link.remove();
          }), added);
          const bare = await page.evaluate(layoutOf, {regions: {page: 'body'}, skip: '.bonumark-preview-bar'});
          result.values.layout[target.name][size] = {live, preview, bare};
          if (target.name === 'post') {
            await page.reload();
            result.values.bar[size] = await page.evaluate(previewBarStyles);
          }
        }
        await page.setViewportSize(VIEWPORTS[0][1]);
        await page.goto(base + target.preview);
        await record(target.record, {scope: '.bonumark-preview-bar', fullPage: true});
        await page.goto(base + target.permalink);
        await record(target.record + '-live', {scan: false, fullPage: true});
      }
    } else if (scenario === 'dropzones') {
      // The upload drop zone of the media picker in the Stream Post editor and
      // in the Page editor: its border, the --admin-border-strong value there,
      // and the color behind the border, composed from the drop zone's own
      // background and its ancestors'.
      await signIn();
      result.values.dropzones = {};
      for (const target of args.targets) {
        await page.goto(base + target.url);
        await page.locator('[data-bonumark-editor][data-current-mode]').waitFor({state: 'attached'});
        await page.locator('[data-open-media-picker]').locator('visible=true').first().click();
        await page.locator('.media-picker:not([hidden]) .media-upload-dropzone').waitFor();
        result.values.dropzones[target.name] = await page.locator('.media-picker:not([hidden]) .media-upload-dropzone').evaluate((element) => {
          const parse = (value) => {
            const match = /rgba?\(([^)]+)\)/.exec(value || '');
            if (!match) return null;
            const parts = match[1].split(/[\s,\/]+/).filter(Boolean).map(Number);
            return {r: parts[0], g: parts[1], b: parts[2], a: parts.length > 3 ? parts[3] : 1};
          };
          const layers = [];
          for (let node = element; node; node = node.parentElement) {
            const color = parse(getComputedStyle(node).backgroundColor);
            if (color && color.a > 0) layers.push(color);
          }
          let behind = {r: 255, g: 255, b: 255};
          for (const layer of layers.reverse()) {
            behind = {r: layer.r * layer.a + behind.r * (1 - layer.a), g: layer.g * layer.a + behind.g * (1 - layer.a), b: layer.b * layer.a + behind.b * (1 - layer.a)};
          }
          const probe = document.createElement('span');
          probe.style.color = 'var(--admin-border-strong)';
          element.appendChild(probe);
          const token = getComputedStyle(probe).color;
          probe.remove();
          const style = getComputedStyle(element);
          return {
            border: ['top', 'right', 'bottom', 'left'].map((side) => style.getPropertyValue('border-' + side + '-color')),
            style: style.borderTopStyle,
            width: style.borderTopWidth,
            background: 'rgb(' + [behind.r, behind.g, behind.b].map(Math.round).join(', ') + ')',
            token,
          };
        });
        await record(target.record, {scope: '.media-picker'});
        await page.keyboard.press('Escape');
      }
    } else if (scenario === 'profile') {
      // The public Profile, signed out: the color --ledger-text-strong resolves
      // to, and the color of each element that uses it, with the background it
      // sits on, composed from the element's own and its ancestors' backgrounds.
      await page.goto(base + args.profile);
      result.values.profile = await page.evaluate(() => {
        const parse = (value) => {
          const match = /rgba?\(([^)]+)\)/.exec(value || '');
          if (!match) return null;
          const parts = match[1].split(/[\s,\/]+/).filter(Boolean).map(Number);
          return {r: parts[0], g: parts[1], b: parts[2], a: parts.length > 3 ? parts[3] : 1};
        };
        const backdrop = (element) => {
          const layers = [];
          for (let node = element; node; node = node.parentElement) {
            const color = parse(getComputedStyle(node).backgroundColor);
            if (color && color.a > 0) layers.push(color);
          }
          let base = {r: 255, g: 255, b: 255};
          for (const layer of layers.reverse()) {
            base = {r: layer.r * layer.a + base.r * (1 - layer.a), g: layer.g * layer.a + base.g * (1 - layer.a), b: layer.b * layer.a + base.b * (1 - layer.a)};
          }
          return 'rgb(' + [base.r, base.g, base.b].map(Math.round).join(', ') + ')';
        };
        const probe = document.createElement('span');
        probe.style.color = 'var(--ledger-text-strong, rgb(1, 2, 3))';
        document.body.appendChild(probe);
        const token = getComputedStyle(probe).color;
        probe.remove();
        const describe = (selector) => Array.from(document.querySelectorAll(selector)).map((element) => ({
          color: getComputedStyle(element).color,
          parent: getComputedStyle(element.parentElement).color,
          background: backdrop(element),
        }));
        return {
          defined: getComputedStyle(document.body).getPropertyValue('--ledger-text-strong').trim(),
          token,
          headline: describe('.profile-headline'),
          featured: describe('.profile-featured-title'),
        };
      });
      await record('profile', {scan: false, fullPage: true});
    } else if (scenario === 'notices') {
      // Admin notices: each page's warning, then an info message after a bulk
      // action with no action chosen.
      await signIn();
      const describe = (selector) => page.locator(selector).first().evaluate((notice) => {
        const style = getComputedStyle(notice);
        const title = notice.querySelector('.notice-copy strong');
        return {
          classes: notice.className,
          title: title ? title.textContent.trim() : '',
          text: notice.textContent.replace(/\s+/g, ' ').trim(),
          borderLeft: style.borderLeftWidth + ' ' + style.borderLeftStyle + ' ' + style.borderLeftColor,
          background: style.backgroundColor,
          padding: style.padding,
        };
      });
      result.values.notices = {};
      for (const notice of args.notices) {
        await page.goto(base + notice.url);
        const selector = notice.selector || '.flash.notice';
        await page.locator(selector).first().waitFor();
        result.values.notices[notice.name] = await describe(selector);
        await record(notice.name, {scope: selector, fullPage: Boolean(notice.fullPage), prepare: async () => {
          await page.locator(selector).first().evaluate((element) => element.scrollIntoView({block: 'center'}));
        }});
      }
      await page.goto(base + '/admin/content.php');
      await page.locator('#content_bulk_action').selectOption('');
      await Promise.all([page.waitForNavigation(), page.locator('#content_bulk_action').locator('xpath=ancestor::form[1]').locator('button[type=submit]').click()]);
      await page.locator('.flash.notice.info').waitFor();
      result.values.notices['notice-info'] = await describe('.flash.notice.info');
      await record('notice-info', {scope: '.flash.notice.info'});
    } else if (scenario === 'records') {
      // The record lists at 1440 x 900: what Select all and an Actions menu
      // do, where the open menu sits, and how each status filter lays out
      // its label and its count.
      await signIn();
      result.values.lists = {};
      for (const list of args.lists) {
        await page.goto(base + list.url);
        const records = page.locator('[role="list"][aria-label="' + list.list + '"] > [role="listitem"]');
        const entry = {records: await records.count(), before: null, all: null, none: null};
        // A list without bulk actions, such as Pages, has no Select all.
        if (list.selectAll) {
          const boxes = records.locator('input[type="checkbox"][name="selected[]"]');
          const checked = () => boxes.evaluateAll((inputs) => inputs.map((input) => input.checked));
          const selectAll = page.getByLabel(list.selectAll, {exact: true});
          entry.before = await checked();
          await selectAll.click();
          entry.all = await checked();
          await selectAll.click();
          entry.none = await checked();
        }
        const menu = (index) => records.nth(index).locator('details:has(> summary)').first();
        const summary = (index) => menu(index).locator('xpath=./summary');
        // The menu's boxes, and what is drawn in the open panel's lower part,
        // where it reaches over the next record.
        const geometry = (index) => menu(index).evaluate((details) => {
          const box = (element) => {
            const rect = element.getBoundingClientRect();
            return {top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right, width: rect.width, height: rect.height};
          };
          const button = details.querySelector(':scope > summary');
          const panel = button.nextElementSibling;
          const record = details.closest('[role="listitem"]');
          const next = record.nextElementSibling;
          // A closed menu's panel is skipped content: checkVisibility() is false.
          const shown = panel.checkVisibility({visibilityProperty: true});
          const entry = {open: details.open, shown, position: getComputedStyle(panel).position, details: box(details), summary: box(button), panel: box(panel), record: box(record), front: null};
          if (shown && next) {
            const below = next.getBoundingClientRect();
            const top = Math.max(entry.panel.top, below.top);
            const bottom = Math.min(entry.panel.bottom, below.bottom);
            const hit = bottom - top > 4 ? document.elementFromPoint(entry.panel.left + entry.panel.width / 2, (top + bottom) / 2) : null;
            entry.front = {overNext: bottom - top > 4, inPanel: Boolean(hit && panel.contains(hit))};
          }
          return entry;
        });
        await records.nth(0).evaluate((element) => element.scrollIntoView({block: 'start'}));
        await page.evaluate(() => window.scrollBy(0, -120));
        entry.closed = await geometry(0);
        await summary(0).click();
        entry.opened = await geometry(0);
        await page.locator('h1').first().click();
        entry.outside = await menu(0).evaluate((details) => details.open);
        // The second record's menu first: the first record's open menu
        // covers the next record's button, as it is drawn in front of it.
        await summary(1).click();
        await summary(0).click();
        entry.other = {opened: await menu(0).evaluate((details) => details.open), before: await menu(1).evaluate((details) => details.open)};
        await menu(0).locator('xpath=./summary/following-sibling::*[1]').locator('a, button').first().focus();
        await page.keyboard.press('Escape');
        entry.escape = await menu(0).evaluate((details) => ({open: details.open, focus: document.activeElement === details.querySelector(':scope > summary')}));
        result.values.lists[list.name] = entry;
        step('list ' + list.name);
      }
      result.values.filters = {};
      for (const filter of args.filters) {
        await page.goto(base + filter.url);
        result.values.filters[filter.name] = await page.locator('nav[aria-label="' + filter.nav + '"] a').evaluateAll((links) => links.map((link) => {
          const [label, count] = Array.from(link.children);
          if (!label || !count) return {label: link.textContent.trim().replace(/\s+/g, ' '), parts: link.children.length};
          const first = label.getBoundingClientRect();
          const second = count.getBoundingClientRect();
          const row = getComputedStyle(link);
          return {
            label: label.textContent.trim(),
            count: count.textContent.trim(),
            parts: link.children.length,
            display: row.display,
            rowGap: parseFloat(row.columnGap) || 0,
            height: Math.round(link.getBoundingClientRect().height * 10) / 10,
            gap: Math.round((second.left - first.right) * 10) / 10,
            line: Math.round(Math.abs((first.top + first.bottom) / 2 - (second.top + second.bottom) / 2) * 10) / 10,
            labelWeight: getComputedStyle(label).fontWeight,
            countWeight: getComputedStyle(count).fontWeight,
            numeric: getComputedStyle(count).fontVariantNumeric,
          };
        }));
        step('filters ' + filter.name);
      }
    } else {
      throw Error('Unknown scenario ' + scenario);
    }
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results-' + scenario + '.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
