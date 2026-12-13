const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

// stream.js reads several request endpoints from markup: Like buttons, the
// comments mount and its form, and, through assets/stream-owner.js, the
// composer's link preview, Local Places picker, and scheduled-task
// heartbeat. Each request carries the visitor's cookies, and several carry
// the CSRF token. A loader must only ever request the same-origin core
// endpoint at its exact path below the Bonumark base, and must ignore markup
// inside rendered post, Page, Profile, comment, or Following content. The
// Stream Post editor's Local Places picker is held to the same rules.
//
// The scripts the public scripts load themselves are held to them too:
// stream.js loads the owner's tools, assets/stream-owner.js, only for a
// composer, Quick edit or Move to trash outside user content, and the
// composer loads assets/local-places.js when it opens, each only from the
// same-origin core address of that file.
//
// Each page's scripts run in one fake page, in the order the page loads
// them; scripts/script-loading-runtime-test.php checks that the pages load
// them. BMS_STREAM_ENDPOINT_TEST_SOURCE optionally selects the application
// tree to test, for example a checkout of an earlier commit; a script that
// tree does not have is left out.

const treeRoot = process.env.BMS_STREAM_ENDPOINT_TEST_SOURCE ? path.resolve(process.env.BMS_STREAM_ENDPOINT_TEST_SOURCE) : path.join(__dirname, '..');
const PAGE_SCRIPTS = {
  // A public page with the composer, once it has opened.
  public: ['assets/shared.js', 'assets/stream.js', 'assets/stream-owner.js', 'assets/local-places.js'],
  // A public page as it loads: stream.js loads the rest.
  visitor: ['assets/shared.js', 'assets/stream.js'],
  // The owner's public page before the composer opens.
  owner: ['assets/shared.js', 'assets/stream.js', 'assets/stream-owner.js'],
  // The Stream Post editor, admin/edit.php: the scripts that can set up its
  // Local Places picker.
  editor: ['assets/shared.js', 'assets/editor.js', 'assets/local-places.js'],
};

class FakeElement {
  constructor(tagName, attrs = {}, options = {}) {
    this.tagName = String(tagName).toUpperCase();
    this.attrs = Object.assign({}, attrs);
    this.dataset = {};
    this.style = {};
    this.listeners = {};
    this.children = options.children || {};
    this.lists = options.lists || {};
    this.parentElement = options.parent || null;
    this.hidden = false;
    this.disabled = false;
    this.value = options.value || '';
    this.textContent = '';
    this.isConnected = true;
    this.scrollHeight = 0;
    this.options = [];
    this.selectedIndex = 0;
    const classes = new Set(options.classes || []);
    this.classList = {
      add: (...names) => names.forEach((name) => classes.add(name)),
      remove: (...names) => names.forEach((name) => classes.delete(name)),
      contains: (name) => classes.has(name),
      toggle: (name, on) => { if (on === undefined ? !classes.has(name) : on) { classes.add(name); } else { classes.delete(name); } },
    };
    this.html = '';
  }
  set innerHTML(value) { this.html = String(value); if (this.onHtml) { this.onHtml(this.html); } }
  get innerHTML() { return this.html; }
  getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null; }
  setAttribute(name, value) { this.attrs[name] = String(value); }
  hasAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name); }
  removeAttribute(name) { delete this.attrs[name]; }
  querySelector(selector) { return this.children[selector] || null; }
  querySelectorAll(selector) { return this.lists[selector] || []; }
  addEventListener(type, listener) { (this.listeners[type] ||= []).push(listener); }
  removeEventListener(type, listener) { this.listeners[type] = (this.listeners[type] || []).filter((added) => added !== listener); }
  fire(type, event = {}) {
    (this.listeners[type] || []).forEach((listener) => listener(Object.assign({preventDefault() {}, stopPropagation() {}, target: this}, event)));
  }
  matches(selector) {
    return selector.split(',').map((part) => part.trim()).some((part) => {
      const attr = part.match(/^\[([a-z-]+)\]$/);
      if (attr) { return this.hasAttribute(attr[1]); }
      const cls = part.match(/^\.([a-z-]+)$/);
      if (cls) { return this.classList.contains(cls[1]); }
      return /^[a-z]+$/.test(part) && this.tagName === part.toUpperCase();
    });
  }
  closest(selector) {
    for (let node = this; node; node = node.parentElement) {
      if (node.matches(selector)) { return node; }
    }
    return null;
  }
  contains(other) { return other === this; }
  focus() {}
  appendChild(child) { return child; }
  insertAdjacentElement(position, element) { this.adjacent = element; }
}

// Run a page's scripts against a fake page and return the handlers of
// stream.js and stream-owner.js, every request the scripts made, the script
// elements they added, and the page's DOMContentLoaded. fetch rejects unless
// a scenario resolves it, so the Like loader walks every candidate endpoint
// it is willing to request. base is the address of the folder that holds
// assets/, as the page names it, such as / or /blog/; ownerScript is the
// address stream.js's element names for the owner's tools.
function loadPage(kind, base, pageHref, ownerScript = base + 'assets/stream-owner.js?v=1') {
  const requests = [];
  const timers = [];
  const loaded = [];
  const errors = [];
  const added = [];
  let pickers = [];
  const files = PAGE_SCRIPTS[kind].filter((file) => fs.existsSync(path.join(treeRoot, file)));
  const scriptElements = files.map((file) => new FakeElement('script', Object.assign({src: base + file + '?v=1'}, file === 'assets/stream.js' ? {'data-stream-owner-script': ownerScript} : {})));
  const body = new FakeElement('body');
  body.appendChild = (child) => { added.push(child); return child; };
  const document = {
    readyState: 'loading', hidden: false, activeElement: null,
    body,
    addEventListener(type, listener) { if (type === 'DOMContentLoaded') { loaded.push(listener); } },
    dispatchEvent() {},
    querySelector(selector) {
      return selector === 'script[data-stream-owner-script]' ? scriptElements.find((element) => element.hasAttribute('data-stream-owner-script')) || null : null;
    },
    querySelectorAll(selector) {
      if (selector === 'script[src]') { return scriptElements; }
      if (selector === '[data-local-places]') { return pickers; }
      return [];
    },
    createElement(tag) { return new FakeElement(tag); },
  };
  const page = new URL(pageHref);
  const window = {
    location: {href: page.href, origin: page.origin, pathname: page.pathname, search: page.search},
    addEventListener() {},
    setTimeout(callback) { timers.push(callback); return timers.length; },
    clearTimeout() {},
    setInterval() { return 0; },
    matchMedia() { return {matches: false, addEventListener() {}}; },
    fetch: undefined,
  };
  const fetch = (url, options = {}) => {
    const request = {url: String(url), options};
    requests.push(request);
    return new Promise((resolve, reject) => { request.resolve = resolve; request.reject = reject; })
      .catch((error) => { throw error; });
  };
  window.fetch = fetch;
  const navigator = {geolocation: {getCurrentPosition(success) { success({coords: {latitude: 39.7684, longitude: -86.1581, accuracy: 12}}); }}};
  const context = vm.createContext({
    document, window, navigator, URL, URLSearchParams, Promise, Date, console, setImmediate,
    CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } },
    FormData: class { append() {} },
    fetch,
  });
  for (const file of files) {
    let source = fs.readFileSync(path.join(treeRoot, file), 'utf8');
    if (file === 'assets/stream.js') {
      source = source.replace(/\}\(\)\);\s*$/, 'window.testHooks = {setupLikes, hydrateLikes, setupComments, setupComposer: typeof setupComposer === "function" ? setupComposer : null, setupOwnerTools: typeof setupOwnerTools === "function" ? setupOwnerTools : null, coreEndpoint: typeof coreEndpoint === "function" ? coreEndpoint : null}; }());');
    }
    if (file === 'assets/stream-owner.js') {
      source = source.replace(/\}\(\)\);\s*$/, 'window.ownerHooks = {setupComposer}; }());');
    }
    vm.runInContext(source, context, {filename: file});
  }
  // A script element a script added: run its file, as the browser does, and
  // say it loaded.
  const runAdded = (element) => {
    const file = new URL(element.src).pathname.replace(/^.*\/(assets\/[^/]+)$/, '$1');
    vm.runInContext(fs.readFileSync(path.join(treeRoot, file), 'utf8'), context, {filename: file});
    element.fire('load');
  };
  const runTimers = () => { while (timers.length) { timers.shift()(); } };
  // The page has loaded: run each DOMContentLoaded listener, as the browser
  // does. An editor listener that needs more of a page than this fake has
  // is recorded, not fatal: only the Local Places picker is checked here.
  const ready = () => {
    loaded.splice(0).forEach((listener) => {
      try { listener(); } catch (error) { errors.push(String(error && error.message || error)); }
    });
  };
  return {hooks: Object.assign({}, window.testHooks || {}, window.ownerHooks || {}), window, requests, runTimers, document, files, errors, ready, added, runAdded, setPickers(list) { pickers = list; }};
}

function loadStream(scriptSrc, pageHref) {
  return loadPage('public', scriptSrc.replace(/assets\/stream\.js.*$/, ''), pageHref);
}

const tick = () => new Promise((resolve) => setImmediate(resolve));
const scope = (selector, elements) => ({querySelectorAll: (requested) => (requested === selector ? elements : [])});
const rejectAll = async (requests) => {
  for (let round = 0; round < 20; round++) {
    const pending = requests.filter((request) => !request.settled);
    if (!pending.length) { return; }
    pending.forEach((request) => { request.settled = true; request.reject(new Error('unreachable')); });
    await tick();
  }
};

function likeButton(attrs, parent = null) {
  const button = new FakeElement('button', Object.assign({'data-stream-like': '', 'data-like-slug': 'post', 'data-like-count': '0'}, attrs), {parent});
  button.children = {'.stream-like-text': new FakeElement('span'), '.stream-like-sr-text': new FakeElement('span')};
  return button;
}

function commentsMount(attrs, parent = null) {
  return new FakeElement('section', Object.assign({'data-comments-mount': '', 'data-comments-slug': 'post'}, attrs), {classes: ['stream-comments-mount'], parent});
}

function composerForm(endpoints, parent = null) {
  const form = new FakeElement('form', {'data-stream-form': '', 'data-stream-scheduled-runner-url': endpoints.runner || ''}, {parent});
  const textarea = new FakeElement('textarea', {'data-stream-body': ''}, {value: 'Worth reading https://example.com/article', parent: form});
  const csrf = new FakeElement('input', {name: 'csrf_token'}, {value: 'csrf-secret', parent: form});
  const preview = new FakeElement('div', {'data-link-preview': '', 'data-link-preview-endpoint': endpoints.preview || ''}, {parent: form});
  const picker = new FakeElement('div', {'data-local-places': '', 'data-nearby-endpoint': endpoints.nearby || '', 'data-save-endpoint': endpoints.save || '', 'data-local-places-script': endpoints.places === undefined ? '/assets/local-places.js?v=1' : endpoints.places}, {parent: form});
  const nearby = new FakeElement('button', {'data-place-nearby': ''}, {parent: picker});
  const save = new FakeElement('button', {'data-place-save': ''}, {parent: picker});
  picker.children = {
    '[data-place-nearby]': nearby, '[data-place-save]': save,
    '[data-place-new-name]': new FakeElement('input', {}, {value: 'Corner cafe'}),
    '[data-place-new-latitude]': new FakeElement('input', {}, {value: '39.7684000'}),
    '[data-place-new-longitude]': new FakeElement('input', {}, {value: '-86.1581000'}),
    '[data-place-status]': new FakeElement('p'), '[data-place-create-status]': new FakeElement('p'),
  };
  form.children = {'[data-stream-body]': textarea, 'input[name="csrf_token"]': csrf, '[data-link-preview]': preview, '[data-local-places]': picker};
  form.lists = {'[data-local-places]': [picker]};
  return {form, nearby, save};
}

// The Stream Post editor's form and its Location card picker.
function editorPicker(endpoints, parent = null) {
  const form = new FakeElement('form', {id: 'stream-editor-form'}, {parent});
  const csrf = new FakeElement('input', {name: 'csrf_token'}, {value: 'csrf-secret', parent: form});
  const picker = new FakeElement('div', {'data-local-places': '', 'data-nearby-endpoint': endpoints.nearby || '', 'data-save-endpoint': endpoints.save || ''}, {classes: ['local-places-picker'], parent: form});
  const nearby = new FakeElement('button', {'data-place-nearby': ''}, {parent: picker});
  const save = new FakeElement('button', {'data-place-save': ''}, {parent: picker});
  picker.children = {
    '[data-place-nearby]': nearby, '[data-place-save]': save,
    '[data-place-new-name]': new FakeElement('input', {}, {value: 'Corner cafe'}),
    '[data-place-new-latitude]': new FakeElement('input', {}, {value: '39.7684000'}),
    '[data-place-new-longitude]': new FakeElement('input', {}, {value: '-86.1581000'}),
    '[data-place-status]': new FakeElement('p'), '[data-place-create-status]': new FakeElement('p'),
  };
  form.children = {'input[name="csrf_token"]': csrf};
  return {picker, nearby, save};
}

// Open the editor with its picker, then use Nearby and Save place.
function editorRequests(endpoints, options = {}) {
  const page = loadPage('editor', options.base || '/', options.href || 'https://example.test/admin/edit.php?type=published&file=post.md');
  const {picker, nearby, save} = editorPicker(endpoints, options.parent || null);
  page.setPickers([picker]);
  page.ready();
  nearby.fire('click');
  save.fire('click');
  return page.requests.map((request) => ({url: request.url, body: String(request.options.body || '')}));
}

// Exercise the composer: link preview, Nearby, Save place, and the heartbeat.
function composerRequests(endpoints, options = {}) {
  const page = loadStream(options.script || '/assets/stream.js?v=1', options.href || 'https://example.test/stream/');
  const {form, nearby, save} = composerForm(endpoints, options.parent || null);
  page.hooks.setupComposer(scope('[data-stream-form]', [form]));
  page.runTimers();
  nearby.fire('click');
  save.fire('click');
  return page.requests.map((request) => ({url: request.url, body: String(request.options.body || '')}));
}

(async () => {
  const root = 'https://example.test/';

  // Like buttons: a foreign or non-core endpoint is never requested; the core
  // endpoints are.
  let page = loadStream('/assets/stream.js?v=1', 'https://example.test/stream/');
  page.hooks.hydrateLikes(scope('[data-stream-like]', [likeButton({'data-like-endpoint': 'https://evil.example/collect', 'data-like-endpoint-alt': '/admin/users.php?delete=1'})]));
  await tick(); await rejectAll(page.requests);
  let urls = page.requests.map((request) => new URL(request.url));
  assert.ok(urls.length > 0, 'Like hydration still requests the core endpoints.');
  for (const url of urls) {
    assert.equal(url.origin, 'https://example.test', 'A Like request left the site origin: ' + url.href);
    assert.ok(['/stream-like.php', '/admin/stream-like.php'].includes(url.pathname), 'A Like request used a non-core path: ' + url.href);
  }
  assert.deepEqual([...new Set(urls.map((url) => url.pathname))], ['/stream-like.php', '/admin/stream-like.php']);

  page = loadStream('/assets/stream.js?v=1', 'https://example.test/stream/');
  const clicked = likeButton({'data-like-endpoint': 'https://evil.example/collect'});
  page.hooks.setupLikes(scope('[data-stream-like]', [clicked]));
  await tick(); await rejectAll(page.requests);
  page.requests.length = 0;
  clicked.fire('click');
  await tick(); await rejectAll(page.requests);
  assert.ok(page.requests.length > 0 && page.requests.every((request) => request.url.startsWith(root) && /\/(admin\/)?stream-like\.php$/.test(new URL(request.url).pathname)), 'A Like click posts only to the core endpoints.');
  assert.ok(page.requests.every((request) => request.options.method === 'POST'));

  const card = new FakeElement('div', {'data-stream-quick-edit-content': ''}, {classes: ['stream-card-content']});
  page = loadStream('/assets/stream.js?v=1', 'https://example.test/stream/');
  const injected = likeButton({'data-like-endpoint': '/stream-like.php'}, card);
  page.hooks.setupLikes(scope('[data-stream-like]', [injected]));
  await tick();
  injected.fire('click');
  await tick();
  assert.equal(page.requests.length, 0, 'A Like button inside post content is ignored.');

  // Comments mount and comment form.
  for (const declared of ['https://evil.example/comments.php', '/admin/users.php', '/comments.php.evil', '//evil.example/comments.php']) {
    page = loadStream('/assets/stream.js?v=1', 'https://example.test/stream/');
    page.hooks.setupComments(scope('[data-comments-mount]', [commentsMount({'data-comments-endpoint': declared})]));
    assert.equal(page.requests.length, 0, 'A comments mount pointing to ' + declared + ' loads nothing.');
  }
  page = loadStream('/assets/stream.js?v=1', 'https://example.test/stream/');
  page.hooks.setupComments(scope('[data-comments-mount]', [commentsMount({'data-comments-endpoint': '/comments.php'}, card)]));
  assert.equal(page.requests.length, 0, 'A comments mount inside post content loads nothing.');

  page = loadStream('/assets/stream.js?v=1', 'https://example.test/stream/');
  const mount = commentsMount({'data-comments-endpoint': '/comments.php?x=1#frag'});
  const commentForm = new FakeElement('form', {'data-comment-form': '', action: 'https://evil.example/steal'}, {parent: mount});
  commentForm.children = {textarea: new FakeElement('textarea', {}, {value: 'Hello'}), 'button[type="submit"]': new FakeElement('button')};
  mount.onHtml = (html) => { mount.children = html.includes('panel') ? {'[data-comment-form]': commentForm} : {}; };
  page.hooks.setupComments(scope('[data-comments-mount]', [mount]));
  assert.equal(page.requests.length, 1);
  assert.equal(page.requests[0].url, 'https://example.test/comments.php?slug=post', 'The comments mount loads the core endpoint without the declared query or fragment.');
  page.requests[0].resolve({ok: true, status: 200, text: () => Promise.resolve('<section class="panel"></section>')});
  await tick(); await tick();
  commentForm.fire('submit');
  assert.equal(page.requests.length, 2);
  assert.equal(page.requests[1].url, 'https://example.test/comments.php', 'A comment form never posts to a foreign action.');

  // Composer: link preview, Local Places, and the scheduled-task heartbeat.
  const core = {preview: '/admin/link-preview.php', nearby: '/admin/places-nearby.php', save: '/admin/places-save.php', runner: '/admin/scheduled-runner.php'};
  let made = composerRequests(core);
  assert.deepEqual(made.map((request) => request.url).sort(), [
    'https://example.test/admin/link-preview.php',
    'https://example.test/admin/places-nearby.php',
    'https://example.test/admin/places-save.php',
    'https://example.test/admin/scheduled-runner.php',
  ], 'The composer reaches each core endpoint.');
  assert.ok(made.every((request) => request.body.includes('csrf_token=csrf-secret')), 'Each composer request carries the CSRF token.');

  for (const [label, foreign] of [
    ['another origin', {preview: 'https://evil.example/admin/link-preview.php', nearby: 'https://evil.example/admin/places-nearby.php', save: 'https://evil.example/admin/places-save.php', runner: 'https://evil.example/admin/scheduled-runner.php'}],
    ['another core path', {preview: '/admin/users.php', nearby: '/admin/places-save.php', save: '/admin/places-nearby.php', runner: '/admin/link-preview.php'}],
    ['a lookalike path', {preview: '/admin/link-preview.php/x', nearby: '/x/admin/places-nearby.php', save: '/admin/places-save.phps', runner: '/admin/scheduled-runner.php.bak'}],
  ]) {
    made = composerRequests(foreign);
    assert.deepEqual(made, [], 'Composer endpoints on ' + label + ' are never requested, so the CSRF token never leaves: ' + JSON.stringify(made));
  }

  made = composerRequests(core, {parent: card});
  assert.deepEqual(made, [], 'A composer form inside post content is ignored.');

  // A subdirectory install keeps working with its own core paths only.
  made = composerRequests({preview: '/blog/admin/link-preview.php', nearby: '/blog/admin/places-nearby.php', save: '/blog/admin/places-save.php', runner: '/blog/admin/scheduled-runner.php'}, {script: '/blog/assets/stream.js?v=1', href: 'https://example.test/blog/'});
  assert.equal(made.length, 4, 'A subdirectory install reaches its core composer endpoints.');
  assert.ok(made.every((request) => request.url.startsWith('https://example.test/blog/admin/')));
  made = composerRequests(core, {script: '/blog/assets/stream.js?v=1', href: 'https://example.test/blog/'});
  assert.deepEqual(made, [], 'A subdirectory install never requests root paths outside its base.');

  page = loadStream('/blog/assets/stream.js?v=1', 'https://example.test/blog/');
  page.hooks.setupComments(scope('[data-comments-mount]', [commentsMount({'data-comments-endpoint': '/blog/comments.php'})]));
  assert.equal(page.requests.length, 1);
  assert.equal(page.requests[0].url, 'https://example.test/blog/comments.php?slug=post');

  // The owner's tools: stream.js loads assets/stream-owner.js for a
  // composer, Quick edit or Move to trash outside user content, from the
  // core address of that file only, and once.
  const ownerLoads = (ownerScript, found, options = {}) => {
    const loaded = loadPage('visitor', options.base || '/', options.href || 'https://example.test/', ownerScript);
    assert.equal(typeof loaded.hooks.setupOwnerTools, 'function', 'stream.js sets up the owner\'s tools (setupOwnerTools).');
    const root = {querySelectorAll: (selector) => found[selector] || []};
    loaded.hooks.setupOwnerTools(root);
    loaded.hooks.setupOwnerTools(root);
    return loaded.added.map((element) => element.src);
  };
  const ownerForm = (attribute, parent = null) => new FakeElement('form', {[attribute]: ''}, {parent});
  const composerFound = (parent = null) => ({'[data-stream-form]': [ownerForm('data-stream-form', parent)]});
  const actionsFound = (parent = null) => ({'[data-stream-quick-edit-form], [data-stream-trash-form]': [ownerForm('data-stream-quick-edit-form', parent), ownerForm('data-stream-trash-form', parent)]});
  assert.deepEqual(ownerLoads('/assets/stream-owner.js?v=1', {}), [], "A page without the owner's tools loads no other script.");
  assert.deepEqual(ownerLoads('/assets/stream-owner.js?v=1', composerFound()), ['https://example.test/assets/stream-owner.js?v=1'], "A composer loads the owner's script once, at its versioned core address.");
  assert.deepEqual(ownerLoads('/assets/stream-owner.js?v=1', actionsFound()), ['https://example.test/assets/stream-owner.js?v=1'], "Quick edit and Move to trash load the owner's script once.");
  assert.deepEqual(ownerLoads('/assets/stream-owner.js?v=1', Object.assign(composerFound(card), actionsFound(card))), [], "A composer, Quick edit or Move to trash form inside post content loads nothing.");
  for (const declared of ['https://evil.example/assets/stream-owner.js', '//evil.example/assets/stream-owner.js', '/assets/stream-owner.js.bak', '/x/assets/stream-owner.js', '/assets/editor.js', '']) {
    assert.deepEqual(ownerLoads(declared, composerFound()), [], "The owner's script declared at " + JSON.stringify(declared) + ' is not loaded.');
  }
  assert.deepEqual(ownerLoads('/blog/assets/stream-owner.js?v=1', composerFound(), {base: '/blog/', href: 'https://example.test/blog/'}), ['https://example.test/blog/assets/stream-owner.js?v=1'], "A subdirectory install loads its owner's script.");
  assert.deepEqual(ownerLoads('/assets/stream-owner.js?v=1', composerFound(), {base: '/blog/', href: 'https://example.test/blog/'}), [], "A subdirectory install loads no owner's script outside its base.");

  // The composer's Local Places picker: assets/local-places.js loads when
  // the composer opens, the first time focus lands in it, from the core
  // address the picker names, and only that.
  const placesOpen = (places, options = {}) => {
    const opened = loadPage('owner', options.base || '/', options.href || 'https://example.test/');
    const composer = composerForm(Object.assign({}, core, places === undefined ? {} : {places}), options.parent || null);
    opened.hooks.setupComposer(scope('[data-stream-form]', [composer.form]));
    const before = opened.added.length;
    composer.form.fire('focusin');
    composer.form.fire('focusin');
    return Object.assign({page: opened, before, added: opened.added.map((element) => element.src)}, composer);
  };
  let opened = placesOpen();
  assert.equal(opened.before, 0, 'The composer loads no Local Places script before it opens.');
  assert.deepEqual(opened.added, ['https://example.test/assets/local-places.js?v=1'], 'Opening the composer loads assets/local-places.js once, at its versioned core address.');
  opened.page.runAdded(opened.page.added[0]);
  await tick(); await tick();
  opened.nearby.fire('click');
  assert.deepEqual(opened.page.requests.map((request) => request.url).filter((url) => url.includes('places')), ['https://example.test/admin/places-nearby.php'], 'Once it has loaded, the picker reaches its core endpoint.');
  for (const declared of ['https://evil.example/assets/local-places.js', '/assets/local-places.js.bak', '/x/assets/local-places.js', '/assets/stream-owner.js', '']) {
    assert.deepEqual(placesOpen(declared).added, [], 'The Local Places script declared at ' + JSON.stringify(declared) + ' is not loaded.');
  }
  assert.deepEqual(placesOpen(undefined, {parent: card}).added, [], 'A composer inside post content loads no Local Places script.');
  assert.deepEqual(placesOpen('/blog/assets/local-places.js?v=1', {base: '/blog/', href: 'https://example.test/blog/'}).added, ['https://example.test/blog/assets/local-places.js?v=1'], 'A subdirectory install loads its Local Places script.');
  // Add location, pressed before the script has loaded, opens the picker
  // once it has.
  const early = loadPage('owner', '/', 'https://example.test/');
  const pressed = composerForm(core);
  const picker = pressed.form.lists['[data-local-places]'][0];
  const toggle = new FakeElement('button', {'data-local-places-toggle': '', 'aria-expanded': 'false'}, {parent: pressed.form});
  toggle.click = () => toggle.fire('click');
  pressed.form.children['[data-local-places-toggle]'] = toggle;
  picker.children['[data-place-id]'] = new FakeElement('input', {}, {value: ''});
  picker.hidden = true;
  early.hooks.setupComposer(scope('[data-stream-form]', [pressed.form]));
  toggle.fire('click');
  assert.equal(picker.hidden, true, 'Add location pressed before the Local Places script has loaded waits for it.');
  assert.deepEqual(early.added.map((element) => element.src), ['https://example.test/assets/local-places.js?v=1'], 'Add location pressed first loads assets/local-places.js.');
  early.runAdded(early.added[0]);
  await tick(); await tick();
  assert.equal(picker.hidden, false, 'Once the script has loaded, the picker opens for the Add location pressed before.');
  assert.equal(toggle.getAttribute('aria-expanded'), 'true');
  toggle.fire('click');
  assert.equal(picker.hidden, true, 'Then Add location closes the picker, as Local Places does.');

  // The Stream Post editor's Local Places picker: the same rules.
  made = editorRequests(core);
  assert.deepEqual(made.map((request) => request.url).sort(), [
    'https://example.test/admin/places-nearby.php',
    'https://example.test/admin/places-save.php',
  ], "The editor's picker reaches each core endpoint.");
  assert.ok(made.every((request) => request.body.includes('csrf_token=csrf-secret')), "Each of the editor picker's requests carries the CSRF token.");

  for (const [label, foreign] of [
    ['another origin', {nearby: 'https://evil.example/admin/places-nearby.php', save: 'https://evil.example/admin/places-save.php'}],
    ['another core path', {nearby: '/admin/places-save.php', save: '/admin/places-nearby.php'}],
    ['a lookalike path', {nearby: '/x/admin/places-nearby.php', save: '/admin/places-save.phps'}],
  ]) {
    made = editorRequests(foreign);
    assert.deepEqual(made, [], "The editor picker's endpoints on " + label + ' are never requested, so the CSRF token never leaves: ' + JSON.stringify(made));
  }

  made = editorRequests(core, {parent: card});
  assert.deepEqual(made, [], 'An editor picker inside post content is ignored.');

  made = editorRequests({nearby: '/blog/admin/places-nearby.php', save: '/blog/admin/places-save.php'}, {base: '/blog/', href: 'https://example.test/blog/admin/edit.php'});
  assert.equal(made.length, 2, "A subdirectory install's editor picker reaches its core endpoints.");
  assert.ok(made.every((request) => request.url.startsWith('https://example.test/blog/admin/')));
  made = editorRequests(core, {base: '/blog/', href: 'https://example.test/blog/admin/edit.php'});
  assert.deepEqual(made, [], "A subdirectory install's editor picker never requests root paths outside its base.");

  // The shared check, directly.
  page = loadStream('/assets/stream.js?v=1', 'https://example.test/stream/');
  assert.equal(page.hooks.coreEndpoint('/comments.php', ['comments.php']), 'https://example.test/comments.php');
  assert.equal(page.hooks.coreEndpoint('https://example.test/comments.php', ['comments.php']), 'https://example.test/comments.php');
  assert.equal(page.hooks.coreEndpoint('http://example.test/comments.php', ['comments.php']), '', 'A scheme change is another origin.');
  assert.equal(page.hooks.coreEndpoint('https://example.test:8443/comments.php', ['comments.php']), '', 'A port change is another origin.');
  assert.equal(page.hooks.coreEndpoint('javascript:alert(1)', ['comments.php']), '');
  assert.equal(page.hooks.coreEndpoint('', ['comments.php']), '');

  console.log("PASS stream endpoints: Like, comments, link preview, Local Places (the composer's and the editor's), and heartbeat loaders request only same-origin core endpoints and ignore user content");
  console.log("PASS script loads: stream.js loads the owner's tools, and the composer loads Local Places when it opens, only from their same-origin core addresses and never for user content");
})().catch((error) => { console.error(error); process.exitCode = 1; });
