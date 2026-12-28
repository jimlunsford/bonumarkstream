const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Signing out deletes the copies of a post this install kept in this
// browser (assets/sign-out.js), on the page the server sends the browser to
// once it has signed it out, whose address ends in #bonumark-signed-out=
// and the code this tab sent. An install keeps its copies under
// bonumark-autosave: keys: the editor's under the path of its Admin page,
// the composer's and Quick edit's under its base path. The script reads
// the base path from its own address.
//
// - At its base path, a sign-out deletes the install's own copies and
//   those an earlier version kept under keys with no path, and keeps
//   another install's copies and another application's keys.
// - Where the page marks the script data-every-copy, because the web
//   server runs the install from another folder than its base path names,
//   the editor's keys carry the server's path, not the base path: a
//   sign-out deletes every copy, as before copies carried a path, and
//   keeps another application's keys.
// - A page so marked, such as the root install's editor opened through a
//   second folder name, notes it for the install, and the next sign-out,
//   which lands at the base path, deletes every copy and the note. The
//   note is that install's alone. Left open in another tab, the page notes
//   it again when a sign-out deletes the note, so a copy its editor keeps
//   after that goes at the next sign-out.
// - Paths are compared in either letter case, as a server whose files
//   ignore it gives an Admin page the address it was asked for.
// - With a code this tab did not send, nothing is deleted.

const source = fs.readFileSync(path.join(__dirname, '..', 'assets', 'sign-out.js'), 'utf8');
const CODE = '0123456789abcdef0123456789abcdef';
const keys = {
  'bonumark-autosave:/blog/admin/edit.php:file:harbor.md': 'The /blog editor\'s copy.',
  'bonumark-autosave:/blog/:composer': 'The /blog composer\'s copy.',
  'bonumark-autosave:/blog/:quick-edit:7': 'The /blog Quick edit\'s copy.',
  'bonumark-autosave:/:composer': 'The root composer\'s copy.',
  'bonumark-autosave:/admin/edit.php:file:harbor.md': 'An editor\'s copy under the path the server gives its Admin page.',
  'bonumark-autosave:composer': 'An earlier version\'s copy.',
  'another-application:setting': 'keep me',
};

class Storage {
  constructor(entries) { this.entries = new Map(Object.entries(entries)); }
  get length() { return this.entries.size; }
  key(index) { const all = Array.from(this.entries.keys()); return index < all.length ? all[index] : null; }
  getItem(key) { return this.entries.has(key) ? this.entries.get(key) : null; }
  setItem(key, value) { this.entries.set(key, String(value)); }
  removeItem(key) { this.entries.delete(key); }
  sorted() { return Array.from(this.entries.keys()).sort(); }
}

// The window of the page load() ran the script on last. Its dispatch()
// sends the page an event, such as another tab's change to storage.
let lastWindow = null;

// Runs assets/sign-out.js on a page at pagePath, whose sign-out script is
// at src with attributes, with the browser's storage local. With code, the
// page is the one a sign-out lands on. Answers local.
function load(src, attributes, local, pagePath, code) {
  const script = {
    getAttribute: (name) => (name === 'src' ? src : (Object.prototype.hasOwnProperty.call(attributes, name) ? attributes[name] : null)),
    hasAttribute: (name) => name === 'src' || Object.prototype.hasOwnProperty.call(attributes, name),
  };
  const href = 'https://example.test' + pagePath + (code ? '#bonumark-signed-out=' + code : '');
  const listeners = {};
  const window = {
    addEventListener(type, listener) { (listeners[type] = listeners[type] || []).push(listener); },
    dispatch(type, event) { (listeners[type] || []).forEach((listener) => listener(event)); },
    location: {href, hash: new URL(href).hash, pathname: new URL(href).pathname, search: ''},
    localStorage: local,
    sessionStorage: new Storage({'bonumark-sign-out': CODE}),
    history: {state: null, replaceState() {}},
    crypto: {getRandomValues: (bytes) => bytes},
  };
  const document = {currentScript: script, querySelector: () => script, addEventListener() {}};
  vm.runInNewContext(source, {window, document, URL});
  lastWindow = window;
  return local;
}

// Runs assets/sign-out.js on the page a sign-out lands on, whose sign-out
// script is at src with attributes, and answers the keys left.
function signOut(src, attributes = {}, code = CODE, entries = keys) {
  return load(src, attributes, new Storage(entries), src.replace(/assets\/sign-out\.js$/, 'admin/login.php'), code).sorted();
}

let checks = 0;
let failures = 0;
function check(condition, label, detail) {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (condition ? '' : ' (' + detail + ')'));
  checks += 1;
  if (!condition) { failures += 1; }
}
const same = (left, right) => JSON.stringify(left) === JSON.stringify(right);

let left = signOut('/blog/assets/sign-out.js');
check(same(left, ['another-application:setting', 'bonumark-autosave:/:composer', 'bonumark-autosave:/admin/edit.php:file:harbor.md']),
  'At its base path, signing out of /blog deletes the copies /blog keeps and an earlier version\'s, and keeps the root\'s and another application\'s', left.join(', '));
left = signOut('/assets/sign-out.js');
check(same(left, ['another-application:setting', 'bonumark-autosave:/blog/:composer', 'bonumark-autosave:/blog/:quick-edit:7', 'bonumark-autosave:/blog/admin/edit.php:file:harbor.md']),
  'At its base path, signing out of the root deletes the root\'s copies and an earlier version\'s, and keeps the copies /blog keeps', left.join(', '));
left = signOut('/blog/assets/sign-out.js', {'data-every-copy': ''});
check(same(left, ['another-application:setting']),
  'Marked data-every-copy, signing out deletes every copy, the editor\'s under the path the server gives its Admin page included, and keeps another application\'s key', left.join(', '));
left = signOut('/blog/assets/sign-out.js', {'data-every-copy': ''}, 'ffffffffffffffffffffffffffffffff').filter((key) => key.indexOf('bonumark-sign-out-every-copy:') !== 0);
check(same(left, Object.keys(keys).sort()), 'With a code this tab did not send, nothing is deleted', left.join(', '));

// The root install's editor opened through a second folder name, /alias.
const ALIAS = 'bonumark-autosave:/alias/admin/edit.php:file:harbor.md';
const NOTE = 'bonumark-sign-out-every-copy:/';
const local = load('/assets/sign-out.js', {'data-every-copy': ''}, new Storage(Object.assign({}, keys, {[ALIAS]: 'The root editor\'s copy, opened through /alias.'})), '/alias/admin/edit.php', null);
check(local.getItem(NOTE) === '1' && same(local.sorted().filter((key) => key !== NOTE), Object.keys(keys).concat([ALIAS]).sort()),
  'Opened through a second folder name and marked data-every-copy, the root\'s editor page notes that the next sign-out deletes every copy, and deletes nothing', local.sorted().join(', '));
const relative = load('../assets/sign-out.js?v=1', {'data-every-copy': '/'}, new Storage(keys), '/alias/admin/edit.php', null);
check(relative.getItem(NOTE) === '1', 'So does a page that loads the script from that folder, and names the site\'s own in data-every-copy', relative.sorted().join(', '));
load('/assets/sign-out.js', {}, local, '/admin/login.php', CODE);
left = local.sorted();
check(same(left, ['another-application:setting']),
  'The next sign-out, which lands at the root\'s base path, deletes every copy, the one kept under the second folder\'s path included, and the note', left.join(', '));
left = signOut('/blog/assets/sign-out.js', {}, CODE, Object.assign({}, keys, {[NOTE]: '1'}));
check(same(left, ['another-application:setting', 'bonumark-autosave:/:composer', 'bonumark-autosave:/admin/edit.php:file:harbor.md', NOTE]),
  'The note is the root\'s: signing out of /blog at its base path still deletes only the copies /blog keeps, and leaves the note', left.join(', '));

// That page left open in another tab while the root is signed out in this
// one, whose sign-out deletes every copy and the note.
const open = new Storage(Object.assign({}, keys, {[ALIAS]: 'The root editor\'s copy, opened through /alias.'}));
load('/assets/sign-out.js', {'data-every-copy': ''}, open, '/alias/admin/edit.php', null);
const aliasTab = lastWindow;
load('/assets/sign-out.js', {}, open, '/admin/login.php', CODE);
aliasTab.dispatch('storage', {key: NOTE, oldValue: '1', newValue: null});
check(same(open.sorted(), ['another-application:setting', NOTE]),
  'Left open in another tab, the page opened through the second folder name notes it again once a sign-out in this tab has deleted every copy and the note', open.sorted().join(', '));
open.setItem(ALIAS, 'The copy that page\'s editor keeps once the browser is signed out.');
load('/assets/sign-out.js', {}, open, '/admin/login.php', CODE);
left = open.sorted();
check(same(left, ['another-application:setting']),
  'So the next sign-out at the root\'s base path deletes the copy that page\'s editor kept after the first, and the note', left.join(', '));

// The /blog editor opened at an address in other letters, as a server
// whose files ignore letter case answers.
left = signOut('/blog/assets/sign-out.js', {}, CODE, Object.assign({}, keys, {
  'bonumark-autosave:/blog/ADMIN/edit.php:file:harbor.md': 'The /blog editor\'s copy, opened at /blog/ADMIN/edit.php.',
  'bonumark-autosave:/BLOG/admin/edit.php:file:harbor.md': 'The /blog editor\'s copy, opened at /BLOG/admin/edit.php.',
}));
check(same(left, ['another-application:setting', 'bonumark-autosave:/:composer', 'bonumark-autosave:/admin/edit.php:file:harbor.md']),
  'Signing out of /blog also deletes the copies its editor kept at an address in other letters, such as /blog/ADMIN/edit.php, and keeps the root\'s', left.join(', '));

console.log('Sign-out copies test: ' + (checks - failures) + ' passed, ' + failures + ' failed.');
process.exit(failures === 0 ? 0 : 1);
