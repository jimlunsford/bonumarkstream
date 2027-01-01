// Signing out deletes every copy of a post this install kept in this
// browser (bonumark-autosave: keys; see assets/editor.js, assets/admin.js and
// assets/stream-owner.js), once the server has signed this browser out.
// Another install at the same address keeps its copies, and nothing else in
// this browser's storage is touched but this script's own note (below).
//
// A sign-out form (data-sign-out) sends a random code, also kept in this
// tab's sessionStorage. Only after a successful sign-out does the server send
// the browser on to a page whose address ends in #bonumark-signed-out=<code>
// (bms_signed_out_fragment()). That page deletes the copies when the code is
// the one this tab sent. A sign-out that fails or is refused never gets
// there, and a link that carries a code cannot match one this tab sent.
(function () {
  'use strict';

  var STORE = 'bonumark-sign-out';
  var FRAGMENT = '#bonumark-signed-out=';
  var COPY = 'bonumark-autosave:';
  var NOTE = 'bonumark-sign-out-every-copy:';

  var script = document.currentScript || document.querySelector('script[src*="assets/sign-out.js"]');
  // Whether the page says the web server runs this install from another
  // folder than its base path (data-every-copy), as when the base path was
  // changed by hand or the page was opened through a second folder name:
  // the editor's keys then carry the server's path, not the base path, and
  // cannot be told apart from another install's.
  var everyCopy = !!(script && script.hasAttribute('data-every-copy'));

  // This install's base path, such as / or /blog/: the folder that holds
  // assets/, read from this script's own address, or the one data-every-copy
  // names, where Admin is open in another folder and loads the script from
  // there. It is read in both of the
  // forms a path can take, as sent and with its %-escapes decoded, as the
  // editor's keys can carry either. null when it cannot be read.
  var basePaths = (function () {
    try {
      var named = script.getAttribute('data-every-copy');
      var match = /^(\/(?:.*\/)?)assets\/sign-out\.js$/.exec(new URL(named ? named + 'assets/sign-out.js' : script.getAttribute('src'), window.location.href).pathname);
      if (!match) { return null; }
      var paths = [match[1]];
      try {
        var decoded = decodeURIComponent(match[1]);
        if (decoded !== match[1]) { paths.push(decoded); }
      } catch (error) {}
      return paths;
    } catch (error) {
      return null;
    }
  }());

  // The paths this install's copies are told by: null, so that every copy
  // goes, when the base path cannot be read or the page is marked
  // data-every-copy.
  var installPaths = everyCopy ? null : basePaths;

  // A page so marked notes, for this install, that the next sign-out in
  // this browser deletes every copy: one opened through a second folder
  // name keeps the editor's copies under that folder's path, and the page a
  // sign-out lands on, at the base path, cannot see them. A sign-out in
  // another tab deletes the note while this page stays open, and its
  // editor can keep a copy after that, so the page notes it again.
  function noteEveryCopy() {
    try {
      window.localStorage.setItem(NOTE + basePaths[0], '1');
    } catch (error) {}
  }
  if (everyCopy && basePaths !== null) {
    noteEveryCopy();
    window.addEventListener('storage', function (event) {
      if ((event.key === null || event.key === NOTE + basePaths[0]) && event.newValue === null) {
        noteEveryCopy();
      }
    });
  }

  // Whether key is a copy this install keeps: the editor's, under the path
  // of an Admin page of this install (<path>admin/...), or the composer's or
  // Quick edit's, under the base path itself (<path>:composer and
  // <path>:quick-edit:<id>). A copy whose key carries no path, from a build
  // before these keys carried one, cannot be told apart and is deleted, as
  // it always was. So is every copy when the base path cannot be read, or
  // the page, or one opened since the last sign-out, says the editor's keys
  // do not carry it (every). Paths are compared in either letter case: a
  // server whose files ignore it runs an Admin page from an address written
  // in another, and its editor's key carries that address.
  function isThisInstallsCopy(key, every) {
    if (!key || key.indexOf(COPY) !== 0) { return false; }
    var rest = key.slice(COPY.length);
    if (rest.charAt(0) !== '/' || installPaths === null || every) { return true; }
    rest = rest.toLowerCase();
    return installPaths.some(function (path) {
      path = path.toLowerCase();
      return rest.indexOf(path + 'admin/') === 0 || rest.indexOf(path + ':') === 0;
    });
  }

  function newCode() {
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    return Array.prototype.map.call(bytes, function (value) {
      return ('0' + value.toString(16)).slice(-2);
    }).join('');
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (event.defaultPrevented || !form || !form.hasAttribute || !form.hasAttribute('data-sign-out')) { return; }
    var code;
    try {
      code = newCode();
      window.sessionStorage.setItem(STORE, code);
    } catch (error) {
      return;
    }
    var field = form.querySelector('input[name="sign_out_code"]');
    if (!field) {
      field = document.createElement('input');
      field.type = 'hidden';
      field.name = 'sign_out_code';
      form.appendChild(field);
    }
    field.value = code;
  });

  (function afterSignOut() {
    var hash = window.location.hash || '';
    if (hash.indexOf(FRAGMENT) !== 0) { return; }
    var code = hash.slice(FRAGMENT.length);
    var sent = null;
    try {
      sent = window.sessionStorage.getItem(STORE);
      window.sessionStorage.removeItem(STORE);
    } catch (error) {}
    if (sent !== null && /^[0-9a-f]{32}$/.test(code) && code === sent) {
      try {
        var every = basePaths !== null && basePaths.some(function (path) {
          return window.localStorage.getItem(NOTE + path) !== null;
        });
        // What the editor keeps of the pages this tab left goes too.
        [window.localStorage, window.sessionStorage].forEach(function (storage) {
          for (var index = storage.length - 1; index >= 0; index -= 1) {
            var key = storage.key(index);
            if (isThisInstallsCopy(key, every)) {
              storage.removeItem(key);
            }
          }
        });
        if (basePaths !== null) {
          basePaths.forEach(function (path) {
            window.localStorage.removeItem(NOTE + path);
          });
        }
      } catch (error) {}
    }
    try {
      window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
    } catch (error) {}
  }());
}());
