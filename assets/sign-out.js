// Signing out deletes every copy of a post the Admin editor kept in this
// browser (bonumark-autosave: keys; see assets/editor.js and assets/admin.js),
// once the server has signed this browser out. Nothing else in this browser's
// storage is touched.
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
        for (var index = window.localStorage.length - 1; index >= 0; index -= 1) {
          var key = window.localStorage.key(index);
          if (key && key.indexOf('bonumark-autosave:') === 0) {
            window.localStorage.removeItem(key);
          }
        }
      } catch (error) {}
    }
    try {
      window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
    } catch (error) {}
  }());
}());
