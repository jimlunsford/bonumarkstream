// Opens pages of a disposable install in Chrome at the sizes given and
// records how they are laid out: for each probe, the computed style of the
// first element its selector matches and that element's box. Started by the
// runtime tests that check layout, such as scripts/theme-css-runtime-test.php
// and scripts/admin-css-runtime-test.php, which seed the install and check
// the values.
//
//   node layout-probe-browser.cjs <base URL> <report directory> <pages>
//
// <pages> is a JSON array, or the path of a file that holds one. Each page:
//
//   {name, url, width, height, cookies, javascript, geolocation, actions, probes}
//
// - cookies: an object of name and value, for a page a signed-in reader sees.
// - javascript: false opens the page with JavaScript turned off.
// - geolocation: {latitude, longitude}, the device location the page may read.
// - actions: steps taken, in order, after the page loads and before it is
//   measured, each {click|hover|focus|wait|press|fill|check|select|reveal|
//   place|scroll: selector}, {pause: milliseconds}, {zoom: scale} or
//   {scrollBy: pixels}, with value for fill and select, key for press, y for
//   scroll and place, and block (start, center or end) for reveal, which
//   scrolls the element there. place scrolls the window so that the
//   element's top, or its bottom with edge: 'bottom', is y pixels below the
//   top of the window. wait waits for the selector to be visible, or for the
//   state given (attached, detached, hidden). zoom zooms the page as a pinch
//   does, so the visual viewport is smaller than the layout viewport.
//   scrollBy scrolls the window down by that many pixels, or up when
//   negative.
// - probes: a probe's name and {selector, properties, attributes, all, each,
//   pseudo, textBox, at}. properties are computed style properties, of the
//   pseudo element when pseudo is given (such as '::before'); attributes are
//   read from the element; all also records the box of every element that
//   matches, and each the classes, text, property values, box and visibility
//   of every element that matches, in items. textBox also records the box of
//   the element's text, and of each item's; at, a selector, records in
//   onTopAt whether the element is the topmost one at the center of the
//   first element that selector matches.
//
// Writes layout-results.json: for each page, its HTTP status, its final
// URL, the document's scroll and window sizes and the window's scroll
// position (scrollX, scrollY), the errors of its actions
// and, for each probe, null when nothing matches, or the number of elements
// that match and, for the first one, its classes, text, attributes, the
// values of the properties asked, its box in page coordinates, whether it is
// visible, its scroll and client sizes, and whether it is the topmost element
// at its center.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, out, rawPages] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || !out || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const pages = JSON.parse(/^\s*\[/.test(rawPages || '') ? rawPages : fs.readFileSync(rawPages || '', 'utf8'));
fs.mkdirSync(out, {recursive: true});
const result = {pages: {}, errors: []};

// Runs in the page: the probes' values.
function measure(probes) {
  const pageBox = (element) => {
    const box = element.getBoundingClientRect();
    return {top: box.top + window.scrollY, bottom: box.bottom + window.scrollY, left: box.left + window.scrollX, right: box.right + window.scrollX, width: box.width, height: box.height};
  };
  const textRange = (element) => {
    const range = document.createRange();
    range.selectNodeContents(element);
    return range;
  };
  const values = {};
  for (const [name, probe] of Object.entries(probes)) {
    const elements = document.querySelectorAll(probe.selector);
    if (elements.length === 0) {
      values[name] = null;
      continue;
    }
    const element = elements[0];
    const style = getComputedStyle(element, probe.pseudo || null);
    const properties = {};
    for (const property of probe.properties || []) properties[property] = style.getPropertyValue(property).trim();
    const attributes = {};
    for (const attribute of probe.attributes || []) attributes[attribute] = element.getAttribute(attribute);
    const box = element.getBoundingClientRect();
    const own = getComputedStyle(element);
    const centerX = box.left + box.width / 2;
    const centerY = box.top + box.height / 2;
    const inView = centerX >= 0 && centerY >= 0 && centerX < window.innerWidth && centerY < window.innerHeight;
    const topmost = inView ? document.elementFromPoint(centerX, centerY) : null;
    const other = probe.at ? document.querySelector(probe.at) : null;
    const otherBox = other ? other.getBoundingClientRect() : null;
    const otherX = otherBox ? otherBox.left + otherBox.width / 2 : -1;
    const otherY = otherBox ? otherBox.top + otherBox.height / 2 : -1;
    const topmostThere = otherX >= 0 && otherY >= 0 && otherX < window.innerWidth && otherY < window.innerHeight ? document.elementFromPoint(otherX, otherY) : null;
    values[name] = {
      count: elements.length,
      classes: String(element.getAttribute('class') || ''),
      text: String(element.innerText || element.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 300),
      attributes,
      values: properties,
      box: pageBox(element),
      visible: box.width > 0 && box.height > 0 && own.visibility !== 'hidden' && own.display !== 'none',
      scroll: {width: element.scrollWidth, height: element.scrollHeight, clientWidth: element.clientWidth, clientHeight: element.clientHeight},
      onTop: topmost === null ? null : (topmost === element || element.contains(topmost)),
      onTopAt: probe.at ? (topmostThere === null ? null : (topmostThere === element || element.contains(topmostThere))) : undefined,
      textBox: probe.textBox ? pageBox(textRange(element)) : undefined,
      boxes: probe.all ? Array.from(elements).slice(0, 60).map(pageBox) : undefined,
      items: probe.each ? Array.from(elements).slice(0, 60).map((item) => {
        const itemStyle = getComputedStyle(item, probe.pseudo || null);
        const itemOwn = getComputedStyle(item);
        const itemBox = item.getBoundingClientRect();
        const itemValues = {};
        for (const property of probe.properties || []) itemValues[property] = itemStyle.getPropertyValue(property).trim();
        return {
          classes: String(item.getAttribute('class') || ''),
          text: String(item.innerText || item.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 120),
          values: itemValues,
          box: pageBox(item),
          visible: itemBox.width > 0 && itemBox.height > 0 && itemOwn.visibility !== 'hidden' && itemOwn.display !== 'none',
          textBox: probe.textBox ? pageBox(textRange(item)) : undefined,
        };
      }) : undefined,
    };
  }
  return {
    document: {scrollWidth: document.documentElement.scrollWidth, scrollHeight: document.documentElement.scrollHeight, innerWidth: window.innerWidth, innerHeight: window.innerHeight, scrollX: window.scrollX, scrollY: window.scrollY},
    values,
  };
}

async function act(page, action) {
  const options = {timeout: 5000};
  if (action.click) return page.locator(action.click).first().click(options);
  if (action.hover) return page.locator(action.hover).first().hover(options);
  if (action.focus) return page.locator(action.focus).first().focus(options);
  if (action.wait) return page.locator(action.wait).first().waitFor({state: action.state || 'visible', timeout: 5000});
  if (action.press) return page.locator(action.press).first().press(String(action.key || 'Enter'), options);
  if (action.fill) return page.locator(action.fill).first().fill(String(action.value ?? ''), options);
  if (action.check) return page.locator(action.check).first().check(options);
  if (action.select) return page.locator(action.select).first().selectOption(String(action.value ?? ''), options);
  if (action.reveal) return page.locator(action.reveal).first().evaluate((element, block) => element.scrollIntoView({block, inline: 'nearest'}), String(action.block || 'center'));
  if (action.place) return page.locator(action.place).first().evaluate((element, [edge, y]) => window.scrollBy(0, element.getBoundingClientRect()[edge === 'bottom' ? 'bottom' : 'top'] - y), [String(action.edge || 'top'), Number(action.y ?? 0)]);
  if (action.pause !== undefined) return page.waitForTimeout(Number(action.pause));
  if (action.zoom !== undefined) return (await page.context().newCDPSession(page)).send('Emulation.setPageScaleFactor', {pageScaleFactor: Number(action.zoom)});
  if (action.scrollBy !== undefined) return page.evaluate((y) => window.scrollBy(0, y), Number(action.scrollBy));
  if (action.scroll !== undefined) return page.evaluate((y) => window.scrollTo(0, y), Number(action.y ?? action.scroll ?? 0));
  throw Error('Unknown action ' + JSON.stringify(action));
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    for (const entry of pages) {
      const context = await browser.newContext({viewport: {width: entry.width, height: entry.height}, deviceScaleFactor: 1, reducedMotion: 'reduce', serviceWorkers: 'block', javaScriptEnabled: entry.javascript !== false,
        ...(entry.geolocation ? {geolocation: entry.geolocation, permissions: ['geolocation']} : {})});
      try {
        // Only the install itself: remote images and links never load.
        await context.route('**/*', (route) => (new URL(route.request().url()).origin === base ? route.continue() : route.abort()));
        await context.addCookies(Object.entries(entry.cookies || {}).map(([name, value]) => ({name, value: String(value), url: base})));
        const page = await context.newPage();
        page.on('pageerror', (error) => result.errors.push(entry.name + ': ' + error.message));
        const response = await page.goto(base + entry.url, {waitUntil: 'load', timeout: 15000});
        await page.evaluate(() => (document.fonts ? document.fonts.ready.then(() => true) : true));
        const actionErrors = [];
        for (const action of entry.actions || []) {
          try {
            await act(page, action);
          } catch (error) {
            actionErrors.push(JSON.stringify(action) + ': ' + String((error && error.message) || error).split('\n')[0]);
          }
        }
        // Animation frames never run in a page with JavaScript turned off.
        if (entry.javascript !== false) await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        const measured = await page.evaluate(measure, entry.probes || {});
        result.pages[entry.name] = {status: response ? response.status() : 0, url: page.url().slice(base.length), document: measured.document, actionErrors, values: measured.values};
      } catch (error) {
        result.errors.push(entry.name + ': ' + String((error && error.message) || error).split('\n')[0]);
      } finally {
        await context.close();
      }
    }
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'layout-results.json'), JSON.stringify(result, null, 2));
  }
})();
