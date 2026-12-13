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
//
// With screenshots, the text of every state is recorded too (texts).
//
// The page clock is fixed and every record the install holds has a fixed
// date, so a state draws the same pixels on any day the tour runs.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [configuration, base, out, rawArguments] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const args = rawArguments ? JSON.parse(rawArguments) : {};
const modes = args.modes || {};
fs.mkdirSync(out, {recursive: true});
const result = {configuration, version: '', states: [], missing: [], coverage: {}, styles: {}, stylesheets: {}, texts: {}, errors: [], steps: []};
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
          if (panel === 'advanced') {
            await page.locator('[data-stream-more-menu] > summary').click();
          }
          if (!wait || !(await page.locator(wait).count())) await page.locator(toggle).first().click();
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
