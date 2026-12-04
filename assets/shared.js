/*
 * Bonumark Stream: what the public scripts and the Admin share. Pages load
 * this before the scripts that use it: assets/stream.js,
 * assets/local-places.js, and in Admin assets/admin.js, assets/editor.js,
 * assets/admin-places.js and assets/admin-steps.js.
 *
 * window.BonumarkShared:
 *   insideUserContent(element)  true inside rendered post, Page, Profile,
 *                               comment, or Following content
 *   coreEndpoint(declared, corePaths)
 *                               the same-origin core endpoint at one of
 *                               corePaths below the Bonumark base, or ''
 *   assetBase()                 the Bonumark base, from this script's address
 *   csrfToken(form)             the value of form's csrf_token field, or ''
 *   setStatus(element, message, isError)
 *                               shows message in a status element, marked
 *                               is-error when isError
 *   startHeartbeat(endpoint, token)
 *                               asks the scheduled-post runner at endpoint to
 *                               publish what is due, every 30 seconds
 */
(function () {
  // Rendered post, Page, Profile, comment, and Following content. Markup
  // inside these containers is never treated as a core composer mount.
  var userContentSelector = '.stream-card-content, [data-stream-quick-edit-content], .site-page-content, .profile-about-content, .comment-federated-content, .following-content, .comment-body';

  function insideUserContent(element) {
    return !!(element && element.parentElement && element.parentElement.closest(userContentSelector));
  }

  // The Bonumark base: the address of the folder that holds assets/, from
  // this script, assets/stream.js, or the public stylesheet.
  function assetBase() {
    var source = '';
    var scripts = document.querySelectorAll('script[src]');

    scripts.forEach(function (script) {
      var src = script.getAttribute('src') || '';
      if (!source && (src.indexOf('assets/shared.js') !== -1 || src.indexOf('assets/stream.js') !== -1)) {
        source = src;
      }
    });

    if (!source) {
      var stylesheet = document.querySelector('link[href*="assets/style.css"]');
      source = stylesheet ? stylesheet.getAttribute('href') || '' : '';
    }

    if (source) {
      try {
        var url = new URL(source, window.location.href);
        url.search = '';
        url.hash = '';
        return url.href.replace(/assets\/(shared\.js|stream\.js|style\.css)$/i, '');
      } catch (error) {
        return '';
      }
    }

    return '';
  }

  // Endpoints read from markup are used only when they are the same-origin
  // core endpoint at one of the given paths below the Bonumark base. Return
  // that endpoint without query or fragment, or '' for anything else.
  function coreEndpoint(declared, corePaths) {
    declared = String(declared || '').trim();
    var base = assetBase();
    if (!declared || !base) {
      return '';
    }

    try {
      var pageOrigin = new URL(window.location.href).origin;
      var url = new URL(declared, window.location.href);
      if (url.origin !== pageOrigin) {
        return '';
      }
      for (var i = 0; i < corePaths.length; i++) {
        var expected = new URL(corePaths[i], base);
        if (expected.origin === pageOrigin && url.pathname === expected.pathname) {
          return expected.origin + expected.pathname;
        }
      }
    } catch (error) {
      return '';
    }
    return '';
  }

  // The CSRF token a form carries in its csrf_token field, or ''.
  function csrfToken(form) {
    var token = form ? form.querySelector('input[name="csrf_token"]') : null;
    return token ? token.value || '' : '';
  }

  // Shows message in a status element, marked as an error when isError.
  function setStatus(element, message, isError) {
    if (!element) {
      return;
    }
    element.textContent = message || '';
    element.classList.toggle('is-error', !!isError);
  }

  // Asks the scheduled-post runner at endpoint to publish the posts that are
  // due: 5 seconds after the page opens, then every 30 seconds, one request
  // at a time. token() gives the CSRF token each request sends; without one,
  // nothing is asked.
  function startHeartbeat(endpoint, token) {
    if (!endpoint || !token() || !window.fetch) {
      return;
    }
    var busy = false;
    var ping = function () {
      var csrf = token();
      if (busy || !csrf) {
        return;
      }
      busy = true;
      var payload = new URLSearchParams();
      payload.set('csrf_token', csrf);
      window.fetch(endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
        body: payload.toString()
      }).catch(function () {}).finally(function () {
        busy = false;
      });
    };
    window.setTimeout(ping, 5000);
    window.setInterval(ping, 30000);
  }

  window.BonumarkShared = {
    insideUserContent: insideUserContent,
    coreEndpoint: coreEndpoint,
    assetBase: assetBase,
    csrfToken: csrfToken,
    setStatus: setStatus,
    startHeartbeat: startHeartbeat
  };
}());
