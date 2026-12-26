const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

// A small DOM adapter exercises the shipped asynchronous handlers, without a browser dependency.
// It also starts the whole script on pages marked as previews: the photo viewer starts, the live
// interactions (Like, cards, Quick edit, Trash, comments, refresh, Load More) do not. The owner's
// tools are in assets/stream-owner.js, which stream.js loads only on a page that shows one: a
// visitor's page loads no other script.
class Element {
  constructor(attrs = {}) {
    this.attrs = attrs; this.dataset = {}; this.listeners = {}; this.disabled = false;
    this.textContent = ''; this.isConnected = true; this.children = {};
    const classes = new Set();
    this.classList = {add: x => classes.add(x), remove: x => classes.delete(x),
      contains: x => classes.has(x), toggle: (x, on) => on ? classes.add(x) : classes.delete(x)};
  }
  getAttribute(k) { return this.attrs[k] || null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  querySelector(k) { return this.children[k] || null; }
  addEventListener(k, f) { this.listeners[k] = f; }
  contains(x) { return x === this || Object.values(this.children).includes(x); }
  focus() { document.activeElement = this; }
  insertAdjacentElement(position, e) { this.adjacent = e; }
  appendChild(e) { this.children['[data-composer-error]'] = e; }
  fire(k) { this.listeners[k]({preventDefault() {}, stopPropagation() {}}); }
}
function button(slug) {
  const e = new Element({'data-like-slug': slug, 'data-like-count': '0'});
  e.children['.stream-like-text'] = new Element(); e.children['.stream-like-sr-text'] = new Element();
  return e;
}
function commentLink(slug) {
  const e = new Element({'data-public-comments': slug});
  e.children['[data-public-comment-label]'] = new Element(); return e;
}
class CommentMount extends Element {
  set innerHTML(html) {
    this.html = html;
    const match = html.match(/data-public-comment-count="(\d+)"/);
    this.children = {};
    if (!match) return;
    this.panel = new Element({'data-public-comment-count': match[1]});
    this.heading = new Element(); this.heading.textContent = match[1] + ' Comments';
    this.list = new Element(); this.list.innerHTML = 'comments:' + match[1];
    this.form = new Element({action: '/comments.php'});
    this.textarea = new Element(); this.textarea.value = '';
    this.submit = new Element(); this.submit.textContent = 'Post Comment';
    this.form.children = {'textarea': this.textarea, 'button[type="submit"]': this.submit};
    this.children = {'[data-public-comment-count]': this.panel, '[data-public-comment-heading]': this.heading,
      '[data-public-comment-list]': this.list, '[data-comment-form]': this.form, textarea: this.textarea};
  }
  get innerHTML() { return this.html; }
}
const buttons = [button('post'), button('post'), button('other')];
const links = [commentLink('post'), commentLink('post'), commentLink('other')];
const mount = new CommentMount({'data-comments-endpoint': '/comments.php', 'data-comments-slug': 'post'});
// The page loads stream.js from the site root, as core renders it, naming the owner's script.
const streamScript = new Element({src: '/assets/stream.js?v=0.8.5', 'data-stream-owner-script': '/assets/stream-owner.js?v=0.8.5'});
const events = {}; const windowEvents = {}; const requests = []; let interval;
const document = {
  readyState: 'loading', hidden: false, activeElement: null,
  addEventListener(k, f) { (events[k] ||= []).push(f); },
  dispatchEvent(e) { (events[e.type] || []).forEach(f => f(e)); },
  querySelector() { return null; },
  querySelectorAll(k) { return ({'[data-stream-like]': buttons, '[data-public-comments]': links,
    '[data-comments-mount]': [mount], 'script[src]': [streamScript]})[k] || []; },
  createElement() { return new CommentMount(); }
};
const window = {location: {href: 'https://example.test/'},
  addEventListener(k, f) { windowEvents[k] = f; },
  setInterval(f, ms) { assert.equal(ms, 30000); interval = f; }, setTimeout() {}};
const context = {document, window, URL, Promise, Date, console,
  CustomEvent: class {constructor(type, init) {this.type = type; this.detail = init.detail;}},
  FormData: class {append() {}},
  fetch(url, options) { return new Promise((resolve, reject) => requests.push({url, options, resolve, reject})); }
};
let source = fs.readFileSync(path.join(__dirname, '../assets/stream.js'), 'utf8');
source = source.replace(/\}\(\)\);\s*$/, 'window.testHooks = {hydrateLikes, setupLikes, setupComments, setupPublicInteractionRefresh, setupCards}; }());');
// The composer's submit, from the owner's script.
let ownerSource = fs.readFileSync(path.join(__dirname, '../assets/stream-owner.js'), 'utf8');
ownerSource = ownerSource.replace(/\}\(\)\);\s*$/, 'window.ownerHooks = {submitComposer}; }());');
// Public pages load assets/shared.js before stream.js.
vm.createContext(context);
vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/shared.js'), 'utf8'), context);
vm.runInContext(source, context);
vm.runInContext(ownerSource, context);
const api = Object.assign({}, window.testHooks, window.ownerHooks);
const tick = () => new Promise(resolve => setImmediate(resolve));
// Starts shared.js and stream.js, as a page does, on a page whose body has bodyClass, and reports
// which live interactions started. The owner's page shows Quick edit and Move to trash; when
// stream.js adds a script element for assets/stream-owner.js, the script runs and the element
// reports it loaded, as a browser does. A visitor's page shows neither.
class PageElement extends Element {
  closest() { return null; }
  removeAttribute(k) { delete this.attrs[k]; }
  appendChild(e) { (this.appended ||= []).push(e); return e; }
}
async function startPage(bodyClass, owner = true) {
  const like = button('post'); const card = new PageElement({'data-stream-url': '/post/'});
  const quickEdit = new PageElement(); const trash = new PageElement();
  const comments = new CommentMount({'data-comments-endpoint': '/comments.php', 'data-comments-slug': 'post'});
  const pagination = new PageElement(); const more = new PageElement({href: '/page/2/'}); const feed = new PageElement();
  const body = new PageElement(); if (bodyClass) body.classList.add(bodyClass);
  const seen = {requests: 0, intervals: 0, documentEvents: [], windowEvents: []};
  const pageDocument = {readyState: 'complete', hidden: false, activeElement: null, body,
    addEventListener(k) { seen.documentEvents.push(k); }, getElementById() { return null; },
    querySelector(k) { return ({'.pagination-load-more': pagination, '.pagination-load-more .pagination-older a': more, '.stream-feed': feed, 'script[data-stream-owner-script]': streamScript})[k] || null; },
    querySelectorAll(k) { return ({'[data-stream-like]': [like], '[data-stream-card]': [card], '[data-stream-quick-edit-form]': owner ? [quickEdit] : [],
      '[data-stream-trash-form]': owner ? [trash] : [], '[data-stream-quick-edit-form], [data-stream-trash-form]': owner ? [quickEdit, trash] : [],
      '[data-comments-mount]': [comments], 'script[src]': [streamScript]})[k] || []; },
    createElement() { return new PageElement(); }};
  const pageWindow = {location: {href: 'https://example.test/'}, addEventListener(k) { seen.windowEvents.push(k); },
    setInterval() { seen.intervals++; }, setTimeout() {}};
  const page = vm.createContext({document: pageDocument, window: pageWindow, URL, Promise, Date, console,
    CustomEvent: context.CustomEvent, FormData: context.FormData, fetch() { seen.requests++; return new Promise(() => {}); }});
  for (const script of ['shared.js', 'stream.js']) vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/' + script), 'utf8'), page);
  await tick();
  const loaded = (body.appended || []).filter(e => typeof e.src === 'string').map(e => e.src);
  for (const element of (body.appended || []).filter(e => typeof e.src === 'string' && /\/assets\/stream-owner\.js\?/.test(e.src))) {
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/stream-owner.js'), 'utf8'), page);
    element.listeners.load();
  }
  await tick();
  return {
    scripts: loaded,
    viewer: (body.appended || []).some(e => 'data-stream-media-viewer-modal' in e.attrs) && seen.documentEvents.includes('keydown'),
    live: {like: Object.keys(like.listeners), card: Object.keys(card.listeners).includes('click'),
      quickEdit: quickEdit.dataset.quickEditInitialized === '1' || body.classList.contains('stream-quick-edit-enhanced'),
      trash: Object.keys(trash.listeners), comments: comments.dataset.commentsInitialized === '1', loadMore: Object.keys(more.listeners),
      refresh: seen.intervals + seen.windowEvents.length + seen.documentEvents.filter(k => k === 'visibilitychange').length, requests: seen.requests}
  };
}
// A page with more posts than the like-status endpoint answers at once (100) asks about them in
// turns: one request at a time, each naming at most 100 posts, until every button is current.
async function hydrateLongPage(total) {
  const pageButtons = Array.from({length: total}, (_, i) => button('post-' + i));
  const sent = [];
  const pageDocument = {readyState: 'loading', hidden: false, activeElement: null,
    addEventListener() {}, dispatchEvent() {}, querySelector() { return null; },
    querySelectorAll(k) { return ({'[data-stream-like]': pageButtons, 'script[src]': [streamScript]})[k] || []; }};
  const pageWindow = {location: {href: 'https://example.test/'}, addEventListener() {}, setInterval() {}, setTimeout() {}};
  const page = vm.createContext({document: pageDocument, window: pageWindow, URL, Promise, Date, console,
    CustomEvent: context.CustomEvent, FormData: context.FormData,
    fetch(url, options) { return new Promise((resolve, reject) => sent.push({url, options, resolve, reject})); }});
  vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/shared.js'), 'utf8'), page);
  vm.runInContext(source, page);
  const done = pageWindow.testHooks.hydrateLikes(pageDocument);
  const batches = [];
  for (let round = 0; round < 10; round++) {
    await tick();
    if (sent.length === 0) break;
    assert.equal(sent.length, 1, 'The page sends one like-status request at a time');
    const req = sent.shift();
    const slugs = new URL(req.url).searchParams.get('slugs').split(',');
    batches.push(slugs.length);
    const data = {};
    for (const slug of slugs) data[slug] = {count: 7, comments: 1, liked: false};
    respond(req, {ok: true, data});
  }
  await done;
  return {batches, current: pageButtons.filter(b => b.dataset.likeCount === '7').length};
}
// A Like on a page of its own: the button is pressed, and the first endpoint
// answers with the status given. Reports the endpoints the Like was posted
// to and the button's error message.
async function likeAnswered(status, value) {
  const like = button('post');
  const sent = [];
  const pageDocument = {readyState: 'loading', hidden: false, activeElement: null,
    addEventListener() {}, dispatchEvent() {}, querySelector() { return null; },
    querySelectorAll(k) { return ({'[data-stream-like]': [like], 'script[src]': [streamScript]})[k] || []; }};
  const pageWindow = {location: {href: 'https://example.test/'}, addEventListener() {}, setInterval() {}, setTimeout() {}};
  const page = vm.createContext({document: pageDocument, window: pageWindow, URL, Promise, Date, console,
    CustomEvent: context.CustomEvent, FormData: context.FormData,
    fetch(url, options) { return new Promise((resolve, reject) => sent.push({url, options, resolve, reject})); }});
  vm.runInContext(fs.readFileSync(path.join(__dirname, '../assets/shared.js'), 'utf8'), page);
  vm.runInContext(source, page);
  pageWindow.testHooks.setupLikes(pageDocument);
  await tick();
  respond(sent.shift(), {ok: true, data: {post: {count: 0, comments: 0, liked: false}}});
  await tick();
  like.fire('click');
  const posted = [];
  for (let round = 0; round < 5; round++) {
    await tick();
    const req = sent.shift();
    if (!req) break;
    posted.push(new URL(req.url, 'https://example.test/').pathname);
    const answer = posted.length === 1 ? {status, value} : {status: 200, value: {ok: true, data: {count: 1, comments: 0, liked: true}}};
    req.resolve({ok: answer.status >= 200 && answer.status < 300, status: answer.status, headers: {get: () => 'application/json'},
      json: () => Promise.resolve(answer.value), text: () => Promise.resolve(JSON.stringify(answer.value))});
  }
  await tick();
  return {posted, error: like.classList.contains('has-like-error'), liked: like.getAttribute('aria-pressed'), disabled: like.disabled};
}
function respond(req, value, ok = true) {
  req.resolve({ok, status: ok ? 200 : 422, headers: {get: () => 'application/json'},
    json: () => Promise.resolve(value), text: () => Promise.resolve(typeof value === 'string' ? value : JSON.stringify(value))});
}
const state = (count, comments, liked = false) => ({ok: true, data: {post: {count, comments, liked}}});
const html = count => '<section data-public-comment-count="' + count + '"></section>';
function counts(likes, comments) {
  for (const e of buttons.slice(0, 2)) assert.equal(e.dataset.likeCount, String(likes));
  for (const e of links.slice(0, 2)) assert.equal(e.children['[data-public-comment-label]'].textContent,
    comments + (comments === 1 ? ' Comment' : ' Comments'));
}
(async () => {
  const first = api.hydrateLikes(document); await tick();
  assert.equal(new URL(requests[0].url).searchParams.get('slugs'), 'post,other');
  assert.equal(requests[0].options.cache, 'no-store');
  respond(requests.shift(), state(2, 3)); await first; counts(2, 3);
  assert.equal(buttons[2].dataset.likeCount, undefined);

  const old = api.hydrateLikes(document); await tick(); const oldRequest = requests.shift();
  const recent = api.hydrateLikes(document); await tick();
  respond(requests.shift(), state(1, 2)); await recent;
  respond(oldRequest, state(9, 9)); await old; counts(1, 2);

  api.setupLikes(document); await tick(); const beforeClick = requests.shift();
  buttons[0].fire('click'); await tick();
  assert.equal(requests[0].options.method, 'POST');
  respond(requests.shift(), {ok: true, data: {count: 2, comments: 2, liked: true}});
  await tick(); counts(2, 2);
  respond(beforeClick, state(0, 0)); await tick(); counts(2, 2);
  assert.equal(buttons[0].disabled, false);
  assert.equal(buttons[1].getAttribute('aria-pressed'), 'true');

  api.setupComments(document);
  assert.equal(mount.getAttribute('aria-busy'), 'true');
  assert.equal(mount.adjacent.getAttribute('role'), 'status');
  assert.equal(mount.adjacent.textContent, 'Loading comments.');
  respond(requests.shift(), html(2)); await tick();
  assert.equal(mount.getAttribute('aria-busy'), 'false');
  mount.textarea.value = 'Keep my unsent draft';
  const preservedForm = mount.form;
  document.dispatchEvent({type: 'bms:public-interactions', detail: {slug: 'post', comments: 3}});
  respond(requests.shift(), html(3)); await tick();
  assert.equal(mount.form, preservedForm);
  assert.equal(mount.textarea.value, 'Keep my unsent draft');
  counts(2, 3);
  assert.equal(mount.panel.getAttribute('data-public-comment-count'), '3');

  document.activeElement = mount.textarea;
  mount.form.fire('submit');
  assert.equal(mount.submit.disabled, true);
  mount.form.fire('submit'); assert.equal(requests.length, 1);
  respond(requests.shift(), html(4)); await tick();
  assert.equal(mount.textarea.value, '');
  assert.equal(document.activeElement, mount.textarea);
  assert.match(mount.adjacent.textContent, /Comment submitted/);
  counts(2, 4);
  respond(requests.shift(), state(2, 4, true)); await tick(); counts(2, 4);

  assert.equal(mount.getAttribute('aria-busy'), 'false');
  mount.textarea.value = 'Retain rejected comment';
  document.activeElement = mount.textarea;
  mount.form.fire('submit'); respond(requests.shift(), html(4), false); await tick();
  assert.equal(mount.textarea.value, 'Retain rejected comment');
  assert.equal(document.activeElement, mount.textarea);
  respond(requests.shift(), state(2, 4, true)); await tick();

  api.setupPublicInteractionRefresh();
  document.hidden = true; interval(); await tick(); assert.equal(requests.length, 0);
  document.hidden = false; windowEvents.focus(); windowEvents.focus(); await tick();
  assert.equal(requests.length, 1);
  respond(requests.shift(), state(1, 3, true)); await tick();
  assert.equal(requests.length, 1); // Remote removal updates the visible conversation without replacing its form.
  respond(requests.shift(), html(3)); await tick(); counts(1, 3);
  assert.equal(mount.textarea.value, 'Retain rejected comment');
  const composer = new Element({action: '/admin/quick-post.php'});
  composer.body = 'Keep this post 🌅'; composer.attachments = ['selected-photo.png'];
  const publishButton = button('composer'); publishButton.disabled = true;
  const rejected = api.submitComposer(composer, publishButton, 'Post');
  respond(requests.shift(), {ok: false, message: 'Correct the scheduled date.'}, false); await rejected;
  assert.equal(composer.body, 'Keep this post 🌅');
  assert.deepEqual(composer.attachments, ['selected-photo.png']);
  assert.match(composer.querySelector('[data-composer-error]').textContent, /scheduled date/);
  assert.equal(publishButton.disabled, false);
  const offline = api.submitComposer(composer, publishButton, 'Post');
  requests.shift().reject(new Error('Connection interrupted')); await offline;
  assert.equal(composer.body, 'Keep this post 🌅');
  const corrected = api.submitComposer(composer, publishButton, 'Post');
  respond(requests.shift(), {ok: true, redirect: '/?saved=1'}); await corrected;
  assert.equal(window.location.href, '/?saved=1');
  // A browser resolves that redirect to an absolute page URL.
  window.location.href = 'https://example.test/?saved=1';
  // A Post the server doesn't answer as the composer's makes it ask for a new
  // form token, with renew=1: that answer is shown to no one.
  window.fetch = context.fetch;
  window.DOMParser = class {};
  composer.setAttribute('data-stream-composer-endpoint', '/admin/stream-composer.php');
  const refusedPost = api.submitComposer(composer, publishButton, 'Post');
  requests.shift().resolve({ok: false, status: 403, json: () => Promise.reject(new SyntaxError('not JSON'))});
  await tick();
  const renewal = requests.shift();
  assert.equal(renewal.url, 'https://example.test/admin/stream-composer.php?renew=1&return_to=%2F');
  renewal.resolve({ok: true, status: 204}); await refusedPost;
  assert.match(composer.querySelector('[data-composer-error]').textContent, /signed out/);
  delete window.DOMParser; delete window.fetch;
  const failedMount = new CommentMount({'data-comments-endpoint':'/comments.php','data-comments-slug':'failed'});
  api.setupComments({querySelectorAll:()=>[failedMount]});
  respond(requests.shift(), '', false); await tick();
  assert.match(failedMount.innerHTML, /role="alert"/);
  assert.equal(failedMount.getAttribute('aria-busy'), 'false');
  const card = new Element({'data-stream-url':'/post/'});
  api.setupCards({querySelectorAll:()=>[card]});
  window.location.href = 'https://example.test/';
  let selected = true;
  window.getSelection = () => ({isCollapsed:!selected});
  const click = overrides => card.listeners.click({target:{closest:()=>null}, button:0, ...overrides});
  click(); assert.equal(window.location.href, 'https://example.test/');
  selected=false;
  card.listeners.pointerdown({clientX:0,clientY:0}); card.listeners.pointermove({clientX:30,clientY:0});
  click(); assert.equal(window.location.href, 'https://example.test/');
  card.listeners.pointerdown({clientX:0,clientY:0});
  click({target:{closest:()=>({})}}); assert.equal(window.location.href, 'https://example.test/');
  click({ctrlKey:true}); assert.equal(window.location.href, 'https://example.test/');
  click(); assert.equal(window.location.href, 'https://example.test/post/');
  window.location.href = 'https://example.test/post/#comments';
  click(); assert.equal(window.location.href, 'https://example.test/post/#comments');
  assert.equal(buttons[0].children['.stream-like-sr-text'].textContent, 'Liked');
  assert.equal(buttons[0].children['.stream-like-text'].textContent, '1');
  // Preview mode: both preview body classes leave every live interaction out.
  const started = await startPage('');
  assert.equal(started.viewer, true);
  assert.deepEqual(started.scripts, ['https://example.test/assets/stream-owner.js?v=0.8.5'], "The owner's page loads the owner's script, once, from the address stream.js's element names.");
  assert.deepEqual(started.live, {like: ['click'], card: true, quickEdit: true, trash: ['submit'], comments: true, loadMore: ['click'], refresh: 3, requests: 2});
  const visitor = await startPage('', false);
  assert.deepEqual(visitor.scripts, [], "A visitor's page, with no composer, Quick edit or Move to trash, loads no other script.");
  assert.deepEqual(visitor.live, {like: ['click'], card: true, quickEdit: false, trash: [], comments: true, loadMore: ['click'], refresh: 3, requests: 2});
  for (const previewClass of ['is-preview-mode', 'bonumark-preview-mode']) {
    const preview = await startPage(previewClass);
    assert.equal(preview.viewer, true, previewClass + ': the photo viewer starts');
    assert.deepEqual(preview.scripts, [], previewClass + ": a preview loads no owner's script for Quick edit or Move to trash");
    assert.deepEqual(preview.live, {like: [], card: false, quickEdit: false, trash: [], comments: false, loadMore: [], refresh: 0, requests: 0}, previewClass);
  }
  assert.deepEqual(await hydrateLongPage(205), {batches: [100, 100, 5], current: 205}, 'A page of 205 posts asks about 100, 100, then 5');
  assert.deepEqual(await hydrateLongPage(100), {batches: [100], current: 100}, 'A page of 100 posts asks once');
  console.log('PASS like status: a page of more than 100 posts asks about them 100 at a time, one request after another');
  const refused = await likeAnswered(429, {ok: false, message: 'Too many likes from this network. Try again later.'});
  assert.deepEqual(refused.posted, ['/stream-like.php'], 'A Like the site refuses is posted once, not again to the second endpoint (' + refused.posted.join(', ') + ')');
  assert.equal(refused.error, true, 'A refused Like shows its message');
  assert.equal(refused.disabled, false, 'A refused Like leaves the button ready');
  const missing = await likeAnswered(404, {ok: false, message: 'Not found.'});
  assert.deepEqual(missing.posted, ['/stream-like.php', '/admin/stream-like.php'], 'A Like whose first endpoint is missing is posted to the second (' + missing.posted.join(', ') + ')');
  assert.equal(missing.liked, 'true', 'The second endpoint records the Like');
  console.log('PASS like: a Like the site refuses (429) is posted once; one whose first endpoint is missing (404) goes to the second');
  console.log('PASS card selection, pointer drag, child control, modified click, blank-space and self-navigation guards; comment busy/focus contract');
  console.log('PASS composer: rejected input, interrupted response, retained attachments, corrected retry');
  console.log('PASS public interactions: initial/duplicate surfaces, ordering, local Like, async comment, draft retention, remote removal and visible-only polling');
  console.log("PASS owner's tools: the owner's page loads assets/stream-owner.js once, which starts Quick edit and Trash; a visitor's page loads no other script");
  console.log('PASS preview mode: is-preview-mode and bonumark-preview-mode pages start the photo viewer and no Like, card, Quick edit, Trash, comment, refresh or Load More handler, and send no request');
})().catch(error => {console.error(error); process.exitCode = 1;});
