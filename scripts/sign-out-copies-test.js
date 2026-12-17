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

// Runs assets/sign-out.js on the page a sign-out lands on, whose sign-out
// script is at src with attributes, and answers the keys left.
function signOut(src, attributes = {}, code = CODE) {
  const script = {
    getAttribute: (name) => (name === 'src' ? src : (Object.prototype.hasOwnProperty.call(attributes, name) ? attributes[name] : null)),
    hasAttribute: (name) => name === 'src' || Object.prototype.hasOwnProperty.call(attributes, name),
  };
  const href = 'https://example.test' + src.replace(/assets\/sign-out\.js$/, 'admin/login.php') + '#bonumark-signed-out=' + code;
  const local = new Storage(keys);
  const window = {
    location: {href, hash: new URL(href).hash, pathname: new URL(href).pathname, search: ''},
    localStorage: local,
    sessionStorage: new Storage({'bonumark-sign-out': CODE}),
    history: {state: null, replaceState() {}},
    crypto: {getRandomValues: (bytes) => bytes},
  };
  const document = {currentScript: script, querySelector: () => script, addEventListener() {}};
  vm.runInNewContext(source, {window, document, URL});
  return local.sorted();
}

let failures = 0;
function check(condition, label, detail) {
  console.log((condition ? 'PASS ' : 'FAIL ') + label + (condition ? '' : ' (' + detail + ')'));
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
left = signOut('/blog/assets/sign-out.js', {'data-every-copy': ''}, 'ffffffffffffffffffffffffffffffff');
check(same(left, Object.keys(keys).sort()), 'With a code this tab did not send, nothing is deleted', left.join(', '));

console.log('Sign-out copies test: ' + (4 - failures) + ' passed, ' + failures + ' failed.');
process.exit(failures === 0 ? 0 : 1);
