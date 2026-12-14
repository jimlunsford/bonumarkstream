// Walks the public pages of a disposable install in Chrome, at 1440 x 900 and
// 390 x 844, signed out, as a commenter and as the owner, with menus, the
// composer's panels and notices open, and records what each state draws.
// Started by scripts/theme-css-runtime-test.php and
// scripts/public-screenshot-compare.php, which seed the install
// (scripts/fixtures/public-tour.php) and read the results.
//
//   node public-tour-browser.cjs <configuration> <base URL> <report directory> [JSON arguments]
//
// Arguments: password (the owner's), commenter_password, and modes:
//   coverage     the start line of every stylesheet rule Chrome's CSS
//                coverage saw match, per file, with every user-action
//                pseudo-class of the theme's rules forced on in turn
//   screenshots  a full-page screenshot of every state at both sizes
//   styles       a fingerprint of every element's computed style per state
//   focus        every control Tab can reach, focused from the keyboard:
//                whether it matches :focus-visible and its outline; and,
//                once for each kind of control at each size, the pixels of
//                the outline beside the pixels just outside and just inside
//                it (see measureFocus)
//
// With screenshots, the text of every state is recorded too (texts).
//
// The page clock is fixed and every record the install holds has a fixed
// date, so a state draws the same pixels on any day the tour runs.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');
const zlib = require('zlib');

const [configuration, base, out, rawArguments] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = rawArguments ? JSON.parse(rawArguments) : {};
const modes = args.modes || {};
fs.mkdirSync(out, {recursive: true});
const result = {configuration, version: '', states: [], missing: [], coverage: {}, styles: {}, stylesheets: {}, texts: {}, focus: {}, focusPixels: {}, errors: [], steps: []};
const VIEWPORTS = [['desktop', {width: 1440, height: 900}], ['phone', {width: 390, height: 844}]];
const THEME_SHEET = /\/assets\/themes\/[a-z0-9-]+\/assets\/css\/[A-Za-z0-9._-]+\.css$/;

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

// Runs in the page: for each user-action pseudo-class, the selectors of the
// elements it applies to in the theme's stylesheets: the compound selector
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
    if (!/\/assets\/themes\//.test(sheet.href || '')) continue;
    try { visit(sheet.cssRules); } catch (error) { /* Another origin. */ }
  }
  return Object.fromEntries(Object.entries(out).map(([name, set]) => [name, Array.from(set)]));
}

// Runs in the page: every control Tab can reach, in document order, kept
// in window.bmsTourControls for focusControl. Returns how many there are.
function focusControls() {
  const selector = 'a[href], area[href], button, input, select, textarea, summary, iframe, audio[controls], video[controls], [tabindex], [contenteditable]';
  window.bmsTourControls = Array.from(document.querySelectorAll(selector)).filter((element) => element.tabIndex >= 0
    && !element.disabled && !(element.matches('input') && element.type === 'hidden') && !element.closest('[inert]')
    && element.getClientRects().length > 0 && element.checkVisibility({visibilityProperty: true}));
  return window.bmsTourControls.length;
}

// Runs in the page: focuses control index in the middle of the viewport and
// returns what its focus draws. key names its kind: its element, type and
// classes, and those of its three nearest ancestors. A field that is hidden,
// such as a file field inside the button that opens it, shows its focus on
// its label: then shown is 'label', and the outline and the measurements
// are the label's.
function focusControl(index) {
  const control = (window.bmsTourControls || [])[index];
  if (!control || !control.isConnected || control.getClientRects().length === 0) return null;
  control.scrollIntoView({block: 'center', inline: 'nearest'});
  control.focus({preventScroll: true});
  const controlBox = control.getBoundingClientRect();
  const hidden = controlBox.width <= 2 || controlBox.height <= 2 || getComputedStyle(control).opacity === '0';
  const element = hidden && control.closest('label') ? control.closest('label') : control;
  window.bmsTourShown = element;
  const name = (node) => node.tagName.toLowerCase() + (node.type && node.matches('input, button') ? '[' + node.type + ']' : '')
    + Array.from(node.classList).sort().map((item) => '.' + item).join('');
  const chain = [];
  for (let node = control.parentElement; node && chain.length < 3; node = node.parentElement) chain.push(name(node));
  const style = getComputedStyle(element);
  const text = (control.getAttribute('aria-label') || control.textContent || control.getAttribute('placeholder') || control.getAttribute('name') || element.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 40);
  return {
    key: name(control) + (element === control ? '' : ' (label)') + ' < ' + chain.join(' < '),
    label: name(control) + (text ? ' "' + text + '"' : ''),
    shown: element === control ? (hidden ? 'hidden' : 'itself') : 'label',
    focused: document.activeElement === control,
    visible: control.matches(':focus-visible'),
    outline: {style: style.outlineStyle, width: style.outlineWidth, color: style.outlineColor, offset: style.outlineOffset},
  };
}

// Runs in the page: where the focused control's outline is drawn, once its
// transitions have run: its box in the viewport, the outline's width and
// offset, and the corner radius its outline follows.
async function focusGeometry() {
  const element = window.bmsTourShown || document.activeElement;
  await Promise.race([
    Promise.all(element.getAnimations().map((animation) => animation.finished.catch(() => null))),
    new Promise((resolve) => setTimeout(resolve, 600)),
  ]);
  await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
  const style = getComputedStyle(element);
  const box = element.getBoundingClientRect();
  const radius = Math.max(...['borderTopLeftRadius', 'borderTopRightRadius', 'borderBottomRightRadius', 'borderBottomLeftRadius'].map((property) => {
    const value = style[property].split(' ')[0];
    return value.endsWith('%') ? parseFloat(value) / 100 * Math.max(box.width, box.height) : parseFloat(value) || 0;
  }));
  return {
    box: {left: box.left, top: box.top, right: box.right, bottom: box.bottom},
    width: parseFloat(style.outlineWidth) || 0,
    offset: parseFloat(style.outlineOffset) || 0,
    radius: Math.min(radius, box.width / 2, box.height / 2),
    viewport: {width: window.innerWidth, height: window.innerHeight},
  };
}

// The pixels of an 8-bit RGB or RGBA PNG without interlacing, as Chrome
// writes screenshots: {width, height, rgb(x, y)}.
function decodePng(png) {
  let offset = 8;
  let width = 0;
  let height = 0;
  let channels = 0;
  const data = [];
  while (offset < png.length) {
    const length = png.readUInt32BE(offset);
    const type = png.toString('latin1', offset + 4, offset + 8);
    if (type === 'IHDR') {
      width = png.readUInt32BE(offset + 8);
      height = png.readUInt32BE(offset + 12);
      if (png[offset + 16] !== 8 || png[offset + 20] !== 0 || ![2, 6].includes(png[offset + 17])) throw Error('Unexpected PNG format');
      channels = png[offset + 17] === 6 ? 4 : 3;
    } else if (type === 'IDAT') {
      data.push(png.subarray(offset + 8, offset + 8 + length));
    }
    offset += 12 + length;
  }
  const raw = zlib.inflateSync(Buffer.concat(data));
  const stride = width * channels;
  const pixels = Buffer.alloc(height * stride);
  for (let y = 0; y < height; y++) {
    const filter = raw[y * (stride + 1)];
    for (let x = 0; x < stride; x++) {
      const value = raw[y * (stride + 1) + 1 + x];
      const left = x >= channels ? pixels[y * stride + x - channels] : 0;
      const up = y > 0 ? pixels[(y - 1) * stride + x] : 0;
      const corner = x >= channels && y > 0 ? pixels[(y - 1) * stride + x - channels] : 0;
      let predicted = 0;
      if (filter === 1) predicted = left;
      else if (filter === 2) predicted = up;
      else if (filter === 3) predicted = (left + up) >> 1;
      else if (filter === 4) {
        const estimate = left + up - corner;
        const [a, b, c] = [Math.abs(estimate - left), Math.abs(estimate - up), Math.abs(estimate - corner)];
        predicted = a <= b && a <= c ? left : (b <= c ? up : corner);
      }
      pixels[y * stride + x] = (value + predicted) & 255;
    }
  }
  return {width, height, rgb: (x, y) => (x < 0 || y < 0 || x >= width || y >= height ? null : Array.from(pixels.subarray(y * stride + x * channels, y * stride + x * channels + 3)))};
}

// WCAG 2 contrast of two sRGB colors.
function contrast(first, second) {
  const luminance = (rgb) => {
    const [r, g, b] = rgb.map((part) => {
      const channel = part / 255;
      return channel <= 0.03928 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
  };
  const [light, dark] = [luminance(first), luminance(second)].sort((a, b) => b - a);
  return (light + 0.05) / (dark + 0.05);
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox', '--font-render-hinting=none', '--disable-gpu', '--disable-partial-raster', '--force-color-profile=srgb', '--disable-lcd-text', '--disable-skia-runtime-opts']});
  result.version = browser.version();
  const context = await browser.newContext({viewport: VIEWPORTS[0][1], deviceScaleFactor: 1, reducedMotion: 'reduce', timezoneId: 'UTC', locale: 'en-US', serviceWorkers: 'block'});
  // Only the install itself: remote images and links never load.
  await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
  // The same page clock on every run.
  await context.clock.setFixedTime(new Date('2026-01-15T12:00:00Z'));
  const page = await context.newPage();
  page.setDefaultTimeout(15000);
  page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()));
  page.on('pageerror', (error) => result.errors.push('page error on ' + page.url() + ': ' + error.message));

  // Chrome's CSS rule usage: which rules matched an element, by stylesheet.
  const cdp = await context.newCDPSession(page);
  const sheetUrls = {};
  const sheetTexts = {};
  const used = {};
  if (modes.coverage) {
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
      const file = new URL(sheetUrls[rule.styleSheetId]).pathname.replace(/^.*?\/assets\//, 'assets/');
      if (!file.startsWith('assets/')) continue;
      if (sheetTexts[rule.styleSheetId] === undefined) {
        sheetTexts[rule.styleSheetId] = (await cdp.send('CSS.getStyleSheetText', {styleSheetId: rule.styleSheetId})).text;
      }
      const text = sheetTexts[rule.styleSheetId];
      let line = 1;
      for (let index = text.indexOf('\n'); index !== -1 && index < rule.startOffset; index = text.indexOf('\n', index + 1)) line++;
      (used[file] = used[file] || new Set()).add(line);
    }
  };
  // The stylesheets a page links, by address, so a caller can see the URLs.
  const noteStylesheets = async (name) => {
    result.stylesheets[name] = await page.evaluate(() => Array.from(document.querySelectorAll('link[rel="stylesheet"]')).map((link) => link.getAttribute('href')));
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

  // A wait that must never stall the tour: after ms it is given up and noted
  // as an error of the state, so the caller sees the state as unreliable.
  const settle = async (state, label, promise, ms = 10000) => {
    let timer;
    const outcome = await Promise.race([
      promise.then(() => 'settled', () => 'settled'),
      new Promise((resolve) => { timer = setTimeout(() => resolve('timed out'), ms); }),
    ]);
    clearTimeout(timer);
    if (outcome === 'timed out') {
      result.errors.push(state + ': waiting for ' + label + ' timed out');
      console.log('TIMEOUT ' + state + ' ' + label);
    }
  };

  // In focus mode: each control Tab can reach in the state, focused from the
  // keyboard. A Tab first gives the page keyboard focus, so a control the
  // test then focuses matches :focus-visible as one reached by Tab does.
  // Once for each kind of control at each size, the outline is measured in
  // a screenshot, at every third point along each straight side, or at the
  // middle of a round side. At each point: the outline's pixel, of the three
  // across its middle the one nearest its colour, as a curve's edges are
  // blended; the pixel 1.5 pixels past its outer edge; and the pixel 1 past
  // its inner edge, in the gap an outline offset by 2 pixels leaves. drawn
  // counts the points whose outline pixel is within 8 of its colour in each
  // channel; the others are hidden, under another element or past the edge
  // of what clips it. At each drawn point the
  // contrast is the lower of the outline against the pixel outside and
  // against the pixel inside; contrast is its median over the drawn points,
  // and lowest its lowest, which a letter next to a link can set.
  const measured = new Set();
  const measureFocus = async (name, size) => {
    await page.keyboard.press('Tab');
    const count = await page.evaluate(focusControls);
    const controls = [];
    for (let index = 0; index < count; index++) {
      const control = await page.evaluate(focusControl, index);
      if (!control) continue;
      controls.push(control);
      const width = parseFloat(control.outline.width) || 0;
      if (!control.focused || control.outline.style === 'none' || width <= 0 || measured.has(size + ' ' + control.key)) continue;
      measured.add(size + ' ' + control.key);
      const geometry = await page.evaluate(focusGeometry);
      const {box, offset, radius, viewport} = geometry;
      const reach = Math.abs(offset) + geometry.width + 3;
      const clip = {x: Math.max(0, Math.floor(box.left - reach)), y: Math.max(0, Math.floor(box.top - reach))};
      clip.width = Math.min(viewport.width, Math.ceil(box.right + reach)) - clip.x;
      clip.height = Math.min(viewport.height, Math.ceil(box.bottom + reach)) - clip.y;
      if (clip.width < 1 || clip.height < 1) continue;
      const image = decodePng(await page.screenshot({clip, animations: 'disabled', caret: 'hide'}));
      const at = (x, y) => image.rgb(x - clip.x, y - clip.y);
      const color = (/rgba?\(([^)]+)\)/.exec(control.outline.color) || [null, '0, 0, 0'])[1].split(',').slice(0, 3).map((part) => Math.round(parseFloat(part)));
      const samples = [];
      // Each side: [from, to] along it; the outline's outer and inner edges
      // across it; and +1 where inward is the growing coordinate, -1 where
      // it is the shrinking one.
      const inset = radius + 2;
      const sides = [
        ['x', box.left + inset, box.right - inset, box.top - offset - geometry.width, box.top - offset, 1],
        ['x', box.left + inset, box.right - inset, box.bottom + offset + geometry.width, box.bottom + offset, -1],
        ['y', box.top + inset, box.bottom - inset, box.left - offset - geometry.width, box.left - offset, 1],
        ['y', box.top + inset, box.bottom - inset, box.right + offset + geometry.width, box.right + offset, -1],
      ];
      const distance = (pixel) => Math.max(...pixel.map((part, channel) => Math.abs(part - color[channel])));
      for (const [axis, from, to, outerEdge, innerEdge, inward] of sides) {
        // A round side has no straight part: its middle point is measured.
        const [first, last] = Math.ceil(from) <= Math.floor(to) ? [Math.ceil(from), Math.floor(to)] : Array(2).fill(Math.floor((from + to) / 2));
        const middle = (outerEdge + innerEdge) / 2;
        for (let along = first; along <= last; along += 3) {
          const point = (across) => (axis === 'x' ? at(along, Math.floor(across)) : at(Math.floor(across), along));
          const line = [point(middle - 1), point(middle), point(middle + 1)].filter(Boolean).sort((a, b) => distance(a) - distance(b))[0];
          const [outside, inside] = [point(outerEdge - inward * 1.5), point(innerEdge + inward)];
          if (line && outside && inside) samples.push({line, outside, inside});
        }
      }
      const drawn = samples.filter((sample) => distance(sample.line) <= 8);
      const ratios = drawn.map((sample) => Math.min(contrast(sample.line, sample.outside), contrast(sample.line, sample.inside))).sort((a, b) => a - b);
      const common = (which) => {
        const counts = {};
        for (const sample of drawn) counts[sample[which].join(',')] = (counts[sample[which].join(',')] || 0) + 1;
        return (Object.entries(counts).sort((a, b) => b[1] - a[1])[0] || [''])[0];
      };
      const round = (value) => Math.round(value * 100) / 100;
      result.focusPixels[size + ' ' + control.key] = {
        label: control.label, state: name, samples: samples.length, drawn: drawn.length,
        contrast: ratios.length ? round(ratios[Math.floor((ratios.length - 1) / 2)]) : null, lowest: ratios.length ? round(ratios[0]) : null,
        outside: common('outside'), inside: common('inside'),
      };
    }
    await page.evaluate(() => { if (document.activeElement && document.activeElement.blur) document.activeElement.blur(); window.scrollTo(0, 0); });
    return controls;
  };

  // Record one state at both sizes (or the sizes given): prepare runs after
  // each resize, so a state that a resize closes is opened again.
  const record = async (name, options = {}) => {
    const sizes = options.sizes || ['desktop', 'phone'];
    for (const [size, viewport] of VIEWPORTS) {
      if (!sizes.includes(size)) continue;
      await page.setViewportSize(viewport);
      await page.waitForTimeout(40);
      // Start from the top of the page with the pointer off it.
      await page.mouse.move(-1, -1);
      await page.evaluate(() => window.scrollTo(0, 0));
      if (options.prepare) await options.prepare(size);
      const state = name + '@' + size;
      await settle(state, 'fonts', page.evaluate(() => (document.fonts ? document.fonts.ready.then(() => true) : true)));
      // Load and decode every image, lazy ones too, so a full-page capture
      // never catches one still loading or not yet painted.
      await settle(state, 'images', page.evaluate(() => Promise.race([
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
      ])));
      await settle(state, 'two frames', page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)))));
      // Let audio and video finish reading their source, or fail to.
      await page.waitForFunction(() => Array.from(document.querySelectorAll('audio, video')).every((media) => media.error || media.readyState >= 1 || media.networkState === 3), null, {timeout: 5000}).catch(() => null);
      // Let transitions and finite animations finish.
      await settle(state, 'animations', page.evaluate(() => Promise.race([
        Promise.all(document.getAnimations().filter((animation) => animation.effect && animation.effect.getComputedTiming().endTime !== Infinity).map((animation) => animation.finished.catch(() => null))),
        new Promise((resolve) => setTimeout(resolve, 3000)),
      ])));
      await page.waitForTimeout(80);
      // Native video controls show a loading spinner for a moment after the
      // source settles: wait until two captures match.
      if (modes.screenshots && await page.locator('audio, video').count()) {
        let previous = '';
        for (const until = Date.now() + 6000; Date.now() < until;) {
          const capture = (await page.screenshot({fullPage: true, animations: 'disabled', caret: 'hide'})).toString('base64');
          if (capture === previous) break;
          previous = capture;
          await page.waitForTimeout(250);
        }
      }
      if (modes.focus) result.focus[name + '@' + size] = await measureFocus(name, size);
      if (modes.styles) result.styles[name + '@' + size] = await page.evaluate(styleFingerprints);
      // Coverage counts a rule once an element's style uses it: style every
      // element, the ones in hidden subtrees included.
      else if (modes.coverage) await page.evaluate(styleFingerprints);
      if (modes.screenshots) {
        await page.screenshot({path: path.join(out, name + '@' + size + '.png'), fullPage: true, animations: 'disabled', caret: 'hide'});
        // The text a state shows, so a caller can check that none of it
        // depends on the day the tour ran.
        if (size === 'desktop') result.texts[name] = await page.evaluate(() => document.body.innerText);
      }
      await flushCoverage();
    }
    await page.setViewportSize(VIEWPORTS[0][1]);
    result.states.push(name);
    step(name);
  };

  // In coverage mode: every user-action pseudo-class forced on each element
  // a theme rule styles with it, one kind at a time, so hover, focus and
  // active styles are matched.
  const forcedStates = async (name) => {
    if (!modes.coverage || modes.screenshots || modes.styles) return;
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

  // The phone menu: open on a phone, where the header collapses into it.
  const phoneMenu = async (name) => {
    if (!(await page.locator('[data-stream-menu-toggle]').count())) return;
    await record(name + '--menu', {sizes: ['phone'], prepare: async () => {
      const toggle = page.locator('[data-stream-menu-toggle]').first();
      if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
      await page.mouse.move(-1, -1);
    }});
    await page.keyboard.press('Escape');
  };

  // A page: open it, record it, its phone menu when asked, and its forced states.
  const screen = async (name, url, options = {}) => {
    await attempt(name, async () => {
      const response = await go(url);
      const status = response ? response.status() : 0;
      if (status !== (options.status || 200)) throw Error('HTTP ' + status);
      if (options.wait) await page.locator(options.wait).first().waitFor({state: 'attached'});
      await noteStylesheets(name);
      await record(name, {prepare: options.prepare});
      if (options.menu) await phoneMenu(name);
      await forcedStates(name);
    });
  };

  const signOut = async () => {
    await context.clearCookies();
  };
  const signInCommenter = async () => {
    await signOut();
    await go('/account/');
    const form = page.locator('form.account-form:has(input[name="action"][value="login"])');
    await form.locator('input[name="username"]').fill('robin');
    await form.locator('input[name="password"]').fill(args.commenter_password);
    await Promise.all([page.waitForNavigation(), form.locator('button[type="submit"]').click()]);
  };
  const signInOwner = async () => {
    await signOut();
    await go('/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(args.password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
  };

  // The pages every reader sees.
  const readerPages = async (prefix, all) => {
    await screen(prefix + 'home', '/', {menu: true});
    await screen(prefix + 'archive', '/stream/');
    await screen(prefix + 'post-image', '/stream/harbor-walk/');
    await screen(prefix + 'page', '/pages/about/');
    await screen(prefix + 'profile', '/profile/owner/');
    await screen(prefix + 'search-results', '/search/?q=harbor');
    await screen(prefix + 'sign-in', '/account/');
    if (!all) return;
    await screen(prefix + 'archive-page-2', '/stream/page/2/');
    await screen(prefix + 'post-video', '/stream/video-note/');
    await screen(prefix + 'post-quote', '/stream/quote-note/');
    await screen(prefix + 'post-code', '/stream/code-note/');
    await screen(prefix + 'post-list', '/stream/first-light/');
    await screen(prefix + 'post-untitled', '/stream/plain-note/');
    await screen(prefix + 'post-long', '/stream/long-read/');
    await screen(prefix + 'post-nested-lists', '/stream/trail-lists/');
    await screen(prefix + 'post-pinned', '/stream/pinned-note/');
    await screen(prefix + 'page-colophon', '/pages/colophon/');
    await screen(prefix + 'profile-commenter', '/profile/robin/');
    await screen(prefix + 'search', '/search/');
    await screen(prefix + 'search-empty', '/search/?q=no-such-words');
    await screen(prefix + 'not-found-post', '/stream/no-such-post/', {status: 404});
    await screen(prefix + 'not-found-page', '/pages/no-such-page/', {status: 404});
    await screen(prefix + 'not-found-profile', '/profile/', {status: 404});
    await screen(prefix + 'forgot-password', '/account.php?action=forgot');
    await screen(prefix + 'register', '/account.php?action=register');
    await attempt(prefix + 'sign-in-error', async () => {
      await go('/account/');
      const form = page.locator('form.account-form:has(input[name="action"][value="login"])');
      await form.locator('input[name="username"]').fill('robin');
      await form.locator('input[name="password"]').fill('not-the-password');
      await Promise.all([page.waitForNavigation(), form.locator('button[type="submit"]').click()]);
      await record(prefix + 'sign-in-error');
    });
  };

  // The commenter's pages: the comment form, the account and the Profile editor.
  const commenterPages = async (prefix, all) => {
    await signInCommenter();
    await screen(prefix + 'commenter-post', '/stream/harbor-walk/');
    if (!all) return;
    await attempt(prefix + 'commenter-post--focus', async () => {
      await go('/stream/harbor-walk/');
      await record(prefix + 'commenter-post--focus', {prepare: async () => {
        await page.keyboard.press('Shift');
        const field = page.locator('.comment-form textarea').first();
        await field.scrollIntoViewIfNeeded();
        await field.focus();
      }});
    });
    await screen(prefix + 'commenter-home', '/');
    await screen(prefix + 'commenter-account', '/account/');
    await screen(prefix + 'commenter-profile-edit', '/account/?section=profile');
  };

  // The owner's pages: the composer and its panels, a post's menu and quick
  // edit, the account, the Profile editor, and the public notices.
  const ownerPages = async (prefix, all) => {
    await signInOwner();
    await screen(prefix + 'owner-home', '/', {menu: all});
    if (!all) return;
    await attempt(prefix + 'owner-post-menu', async () => {
      await go('/');
      await record(prefix + 'owner-post-menu', {prepare: async () => {
        await page.evaluate(() => document.querySelectorAll('[data-stream-actions-menu]').forEach((menu) => { menu.open = false; }));
        const menu = page.locator('.stream-feed [data-stream-actions-menu], [data-stream-actions-menu]').first();
        await menu.scrollIntoViewIfNeeded();
        await menu.locator('summary').click();
        await page.mouse.move(-1, -1);
      }});
    });
    await attempt(prefix + 'owner-quick-edit', async () => {
      await go('/');
      await record(prefix + 'owner-quick-edit', {prepare: async () => {
        const card = page.locator('.stream-card:has([data-stream-quick-edit-open])').first();
        if (!(await card.locator('[data-stream-quick-edit-form]:visible').count())) {
          await card.locator('[data-stream-actions-menu] summary').click();
          await card.locator('[data-stream-quick-edit-open]').click();
        }
        await card.locator('[data-stream-quick-edit-form]').first().waitFor();
        await page.mouse.move(-1, -1);
      }});
    });
    for (const [panel, toggle, wait] of [['schedule', '[data-stream-schedule-toggle]', '[data-stream-schedule-panel]:not([hidden])'],
      // Add location opens the picker once its script, which the composer
      // loads when it opens, has loaded.
      ['location', '[data-local-places-toggle]', '[data-stream-form] [data-local-places]:not([hidden])'], ['more', '[data-stream-more-menu] > summary', '[data-stream-more-menu][open]'],
      ['advanced', '[data-stream-advanced-toggle]', '[data-stream-advanced-panel]:not([hidden])']]) {
      await attempt(prefix + 'owner-composer-' + panel, async () => {
        await go('/');
        await record(prefix + 'owner-composer-' + panel, {prepare: async () => {
          // Advanced options is in the More menu. Once open, the panel stays
          // open at the next size, and the menu stays closed.
          if (!wait || !(await page.locator(wait).count())) {
            if (panel === 'advanced') await page.locator('[data-stream-more-menu] > summary').click();
            await page.locator(toggle).first().click();
          }
          if (wait) await page.locator(wait).first().waitFor();
          await page.mouse.move(-1, -1);
        }});
      });
    }
    await screen(prefix + 'owner-post', '/stream/harbor-walk/');
    await screen(prefix + 'owner-profile', '/profile/');
    await screen(prefix + 'owner-account', '/account/');
    await screen(prefix + 'owner-profile-edit', '/account/?section=profile');
    // Public notices: a refused pin (an error), then a pin of the pinned
    // post (a success that changes nothing a page shows).
    const pinForm = async (change) => {
      await go('/');
      const form = page.locator('form.stream-pin-form').first();
      await form.waitFor({state: 'attached'});
      await form.evaluate(change);
      await Promise.all([page.waitForNavigation(), form.evaluate((element) => element.submit())]);
    };
    await attempt(prefix + 'notice-error', async () => {
      // The form names its post by its id; a tree from before names its file.
      await pinForm((form) => {
        const field = form.querySelector('input[name="post_id"]') || form.querySelector('input[name="file"]');
        field.value = field.name === 'post_id' ? '999999999' : 'no-such-post.md';
      });
      await page.locator('.stream-public-notice.is-error').waitFor();
      await record(prefix + 'notice-error');
    });
    await attempt(prefix + 'notice-success', async () => {
      await go('/');
      const pinned = page.locator('.stream-pinned-posts form.stream-pin-form').first();
      await pinned.waitFor({state: 'attached'});
      await pinned.evaluate((form) => { form.querySelector('input[name="action"]').value = 'pin'; });
      await Promise.all([page.waitForNavigation(), pinned.evaluate((element) => element.submit())]);
      await page.locator('.stream-public-notice.is-success').waitFor();
      await record(prefix + 'notice-success');
    });
  };

  try {
    if (configuration === 'public') {
      await readerPages('', true);
      await commenterPages('', true);
      await ownerPages('', true);
    } else if (configuration === 'closed') {
      await screen('closed-post', '/stream/harbor-walk/');
      await screen('closed-home', '/');
      await screen('closed-sign-in', '/account/');
      await screen('closed-register', '/account.php?action=register');
      await signInCommenter();
      await screen('closed-commenter-post', '/stream/harbor-walk/');
    } else if (configuration === 'following') {
      await screen('ap-post', '/stream/harbor-walk/');
      await screen('ap-profile', '/profile/owner/');
      await signInOwner();
      await screen('ap-following', '/following/', {menu: true});
      await screen('ap-following-conversation', '/following/conversation/?object=' + encodeURIComponent('https://alpha.fixture.test/users/ann/statuses/1'));
      await screen('ap-owner-home', '/');
      await screen('ap-owner-post', '/stream/harbor-walk/');
    } else if (configuration === 'indigo' || configuration === 'forest') {
      await readerPages(configuration + '-', false);
      await commenterPages(configuration + '-', false);
      await ownerPages(configuration + '-', false);
    } else {
      throw Error('Unknown configuration ' + configuration);
    }
    await flushCoverage();
  } finally {
    for (const [file, lines] of Object.entries(used)) result.coverage[file] = Array.from(lines).sort((a, b) => a - b);
    await browser.close();
    fs.writeFileSync(path.join(out, 'results-' + configuration + '.json'), JSON.stringify(result));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
