// Checks in Chrome what the public pages of a public-tour site
// (scripts/fixtures/public-tour.php) draw, signed out, at 1440 x 900 and
// 390 x 844. Started by scripts/public-drawing-runtime-test.php.
//
//   node public-drawing-browser-test.cjs <base URL> <report directory> [<visits>]
//
// With <visits>, a file of pages to open, each {who, path, cookies}, it opens
// those alone and writes visits: each page with the addresses it asked
// https://pictures.example for, the names of the images of that site that
// show, and the body's cursor.
//
// Writes results.json, per size (desktop, phone):
//   code     per page (Home's card of the code-note post, the post's own
//            page, the colophon Page), the code element of its code block
//            and of its inline code: border widths, padding and background
//            color
//   pinned   on Home, the pinned card and the first card after it: the
//            color of each side of the border, and, at the middle of the
//            top border, the pixel Chrome drew, then the pixel it draws
//            there with the border made transparent; tokens, the theme's
//            line and accent line colors
//   gallery  per page (Home's card of the harbor-walk post, the post's own
//            page), the gallery's --bms-media-gallery-object-fit and, per
//            tile, whether its photo loaded, the photo's object-fit and
//            object-position, the tile's box and the part of it the photo
//            shows (its box, its size and its fit decide where it is drawn,
//            and the tile and the image clip it); under contain, each
//            photo's object-fit once the gallery sets the property to
//            contain
//   like     per page (Home's card of the harbor-walk post, the post's own
//            page), once the site refuses likes for too many like attempts:
//            the message it sent, then, before a click on the like button
//            and while the button shows its message, the like row's size,
//            each item's box in the row, the card's height, the text the
//            button shows, and the box of that text in the viewport beside
//            the boxes of the row's items there
//
//   errors   page errors and failed steps
const {chromium, request} = require('playwright-core');
const fs = require('fs');
const path = require('path');
const zlib = require('zlib');

const [base, out, visits] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
fs.mkdirSync(out, {recursive: true});
const result = {desktop: {}, phone: {}, errors: []};
const SIZES = [['desktop', {width: 1440, height: 900}], ['phone', {width: 390, height: 844}]];

// Runs in the page: the box a code element draws around its text.
const codeBox = (element) => {
  const style = getComputedStyle(element);
  return {
    border: ['top', 'right', 'bottom', 'left'].map((side) => style.getPropertyValue('border-' + side + '-width')),
    padding: ['top', 'right', 'bottom', 'left'].map((side) => style.getPropertyValue('padding-' + side)),
    background: style.backgroundColor,
  };
};

// The color Chrome drew at (x, y) of the viewport: [red, green, blue]. The
// image of one pixel has one row: a filter byte, then the pixel, which no
// PNG filter changes when no pixel lies before it.
const pixel = async (page, x, y) => {
  const png = await page.screenshot({clip: {x, y, width: 1, height: 1}});
  const data = [];
  for (let offset = 8; offset < png.length;) {
    const length = png.readUInt32BE(offset);
    if (png.toString('latin1', offset + 4, offset + 8) === 'IDAT') data.push(png.subarray(offset + 8, offset + 8 + length));
    offset += 12 + length;
  }
  return Array.from(zlib.inflateSync(Buffer.concat(data)).subarray(1, 4));
};

// Runs in the page: the computed color of each theme token.
const tokenColors = (names) => Object.fromEntries(names.map((name) => {
  const probe = document.createElement('span');
  probe.style.color = 'var(' + name + ')';
  document.body.appendChild(probe);
  const value = getComputedStyle(probe).color;
  probe.remove();
  return [name, value];
}));

// Runs in the page: each tile of a gallery, and where its photo shows.
const galleryTiles = (gallery) => Array.from(gallery.querySelectorAll('.stream-media-gallery-item')).map((tile) => {
  const image = tile.querySelector('.stream-media-gallery-image');
  const style = getComputedStyle(image);
  const box = image.getBoundingClientRect();
  const frame = tile.getBoundingClientRect();
  const across = box.width / image.naturalWidth;
  const down = box.height / image.naturalHeight;
  const scale = {cover: Math.max(across, down), contain: Math.min(across, down), none: 1, 'scale-down': Math.min(1, across, down)}[style.objectFit];
  const width = scale === undefined ? box.width : image.naturalWidth * scale;
  const height = scale === undefined ? box.height : image.naturalHeight * scale;
  const [x, y] = style.objectPosition.split(' ').map((value) => parseFloat(value) / 100);
  const left = Math.max(box.left + (box.width - width) * x, box.left, frame.left);
  const top = Math.max(box.top + (box.height - height) * y, box.top, frame.top);
  const right = Math.min(box.left + (box.width - width) * x + width, box.right, frame.right);
  const bottom = Math.min(box.top + (box.height - height) * y + height, box.bottom, frame.bottom);
  const round = (value) => Math.round(value * 10) / 10;
  return {
    loaded: image.complete && image.naturalWidth > 0,
    fit: style.objectFit,
    position: style.objectPosition,
    tile: [frame.left, frame.top, frame.width, frame.height].map(round),
    shown: [left, top, Math.max(0, right - left), Math.max(0, bottom - top)].map(round),
  };
});

// Runs in the page: a like row's size, each item's box in the row, the
// height of its card, and the text the like button shows: what it says and
// where it is drawn, beside where the row's items are drawn.
const likeRow = (row) => {
  const round = (value) => Math.round(value * 10) / 10;
  const frame = row.getBoundingClientRect();
  const items = Array.from(row.children).map((item) => (item.matches('details') ? item.querySelector('summary') : item).getBoundingClientRect());
  const text = row.querySelector('.stream-like-text');
  const drawn = text.getBoundingClientRect();
  return {
    size: [frame.width, frame.height].map(round),
    items: items.map((box) => [box.left - frame.left, box.top - frame.top, box.width, box.height].map(round)),
    cardHeight: round(row.closest('.stream-card').getBoundingClientRect().height),
    text: text.textContent,
    textDrawn: [drawn.left, drawn.top, drawn.right, drawn.bottom].map(round),
    itemsDrawn: items.map((box) => [box.left, box.top, box.right, box.bottom].map(round)),
    viewport: innerWidth,
  };
};

// Opens each page of the file visits, and answers what it asks of
// https://pictures.example with an image of one pixel.
const openVisits = async () => {
  const picture = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  const seen = {visits: [], errors: []};
  for (const {who, path: address, cookies} of JSON.parse(fs.readFileSync(visits, 'utf8'))) {
    const context = await browser.newContext({viewport: SIZES[0][1]});
    await context.addCookies(Object.entries(cookies).map(([name, value]) => ({name, value: decodeURIComponent(value), url: base})));
    const asked = new Set();
    await context.route('**/*', (route) => {
      const url = new URL(route.request().url());
      if (url.origin === 'https://pictures.example') {
        asked.add(url.pathname);
        return route.fulfill({contentType: 'image/png', body: picture});
      }
      return url.origin === base ? route.continue() : route.abort();
    });
    const page = await context.newPage();
    try {
      await page.goto(base + address, {waitUntil: 'networkidle'});
      // An image that loads when it comes into view.
      await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
      await page.waitForLoadState('networkidle');
      await page.waitForTimeout(150);
      const [shown, cursor] = await page.evaluate(() => [
        Array.from(document.images).filter((image) => image.src.startsWith('https://pictures.example/') && image.complete && image.naturalWidth > 0).map((image) => image.src.split('/').pop()).sort(),
        getComputedStyle(document.body).cursor,
      ]);
      seen.visits.push({who, path: address, asked: Array.from(asked).sort(), shown, cursor});
    } catch (error) {
      seen.errors.push(address + ': ' + String(error.message || error).split('\n')[0]);
    }
    await context.close();
  }
  await browser.close();
  fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(seen));
};

(async () => {
  if (visits) {
    await openVisits();
    return;
  }
  // Likes from a client of its own, to reach the site's limit: the
  // browser's like is then refused too, as the limit counts the address.
  const likes = await request.newContext({baseURL: base});
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    for (const [size, viewport] of SIZES) {
      const context = await browser.newContext({viewport, deviceScaleFactor: 1});
      await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
      const page = await context.newPage();
      page.setDefaultTimeout(15000);
      page.on('pageerror', (error) => result.errors.push(size + ' ' + page.url() + ': ' + error.message));
      const step = async (label, callback) => {
        process.stdout.write(new Date().toISOString() + ' ' + size + ' ' + label + '\n');
        try {
          await callback();
        } catch (error) {
          result.errors.push(size + ' ' + label + ': ' + String(error.message || error).split('\n')[0]);
        }
      };
      const record = result[size];

      // A code block's lines, in a Stream Post on Home and on its own page,
      // and in a Page.
      record.code = {};
      for (const [name, address, content] of [['home', '/', '[data-stream-url="/stream/code-note/"] .stream-card-content'], ['post', '/stream/code-note/', '.stream-card-content'], ['page', '/pages/colophon/', '.site-page-content']]) {
        await step('Code on ' + name, async () => {
          await page.goto(base + address);
          const first = async (selector) => {
            const element = await page.$(content + ' ' + selector);
            return element ? element.evaluate(codeBox) : null;
          };
          record.code[name] = {block: await first('pre > code'), inline: await first('p > code')};
        });
      }

      // The pinned card's border beside the next card's, as drawn: nothing
      // is hovered, and both cards are in view at the top of Home.
      await step('Pinned card', async () => {
        await page.goto(base + '/');
        record.tokens = await page.evaluate(tokenColors, ['--ledger-line', '--ledger-accent-line']);
        record.pinned = {};
        for (const [name, selector] of [['pinned', '.stream-card.stream-card-pinned'], ['next', '.stream-feed .stream-card:not(.stream-card-pinned)']]) {
          const card = await page.locator(selector).first().evaluate((element) => {
            const style = getComputedStyle(element);
            const box = element.getBoundingClientRect();
            return {
              colors: ['top', 'right', 'bottom', 'left'].map((side) => style.getPropertyValue('border-' + side + '-color')),
              x: Math.round(box.left + box.width / 2),
              y: Math.round(box.top),
              inView: box.top >= 4 && box.top + 4 <= innerHeight,
            };
          });
          if (card.inView) {
            card.drawn = await pixel(page, card.x, card.y);
            // What Chrome draws there without the border.
            await page.locator(selector).first().evaluate((element) => element.style.setProperty('border-color', 'transparent', 'important'));
            card.under = await pixel(page, card.x, card.y);
            await page.locator(selector).first().evaluate((element) => element.style.removeProperty('border-color'));
          }
          record.pinned[name] = card;
        }
      });

      // A post's gallery, on Home and on the post's own page.
      record.gallery = {};
      for (const [name, address, selector] of [['home', '/', '[data-stream-url="/stream/harbor-walk/"] .stream-media-gallery'], ['post', '/stream/harbor-walk/', '.stream-media-gallery']]) {
        await step('Gallery on ' + name, async () => {
          await page.goto(base + address);
          const gallery = page.locator(selector).first();
          await gallery.scrollIntoViewIfNeeded();
          await gallery.evaluate((element) => Promise.race([
            Promise.all(Array.from(element.querySelectorAll('img')).map((image) => image.decode().catch(() => null))),
            new Promise((resolve) => setTimeout(resolve, 5000)),
          ]));
          const state = {property: await gallery.evaluate((element) => getComputedStyle(element).getPropertyValue('--bms-media-gallery-object-fit').trim()), tiles: await gallery.evaluate(galleryTiles)};
          await gallery.evaluate((element) => element.style.setProperty('--bms-media-gallery-object-fit', 'contain'));
          state.contain = (await gallery.evaluate(galleryTiles)).map((tile) => tile.fit);
          await gallery.evaluate((element) => element.style.removeProperty('--bms-media-gallery-object-fit'));
          record.gallery[name] = state;
        });
      }

      // A like the site refuses for too many like attempts, on Home and on
      // the post's own page: the row while the like button shows the
      // message, beside the row before the click.
      record.like = {};
      for (const [name, address] of [['home', '/'], ['post', '/stream/harbor-walk/']]) {
        await step('Refused like on ' + name, async () => {
          await page.goto(base + address);
          const row = page.locator('[data-stream-url="/stream/harbor-walk/"] .stream-card-actions').first();
          await row.scrollIntoViewIfNeeded();
          const before = await row.evaluate(likeRow);
          let refused = null;
          for (let attempt = 0; attempt < 40 && refused === null; attempt++) {
            const response = await likes.post('/stream-like.php', {multipart: {slug: 'harbor-walk'}});
            if (response.status() === 429) refused = (await response.json()).message;
          }
          await row.locator('[data-stream-like]').click();
          await row.locator('[data-stream-like].has-like-error').waitFor();
          record.like[name] = {refused, before, during: await row.evaluate(likeRow)};
        });
      }
      await context.close();
    }
  } catch (error) {
    result.errors.push(String(error && error.stack || error));
  } finally {
    await browser.close();
    await likes.dispose();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})();
