/*
 * Bonumark Stream: what the public scripts and the Admin share. Pages load
 * this before the scripts that use it: assets/stream.js, and the scripts it
 * loads, assets/stream-owner.js and assets/local-places.js, and in Admin
 * assets/admin.js, assets/editor.js, assets/local-places.js,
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
 *   isSignInPage(response)      true when a fetch answer is Admin's sign-in
 *                               page, where a request that needs a sign-in
 *                               is sent while signed out
 *   adminPageToken(url, account)
 *                               the form token the Admin page at url carries
 *                               when it opens now: '' when signed out, null
 *                               when the page could not be read, and an object
 *                               with a message when another account than
 *                               account is signed in
 *   ofAnotherAccount(response)  what the server says to a page that another
 *                               account opened, as such an object, or null
 *   useToken(token)             gives every form on the page token, after the
 *                               browser has been signed in again
 *   loadScript(declared, path)  loads the core script at path, from the
 *                               address declared, once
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

  // Whether a fetch answer is Admin's sign-in page. A request that needs a
  // sign-in, sent while the browser is signed out, is sent on to it; a fetch
  // follows the redirect and answers with the page.
  function isSignInPage(response) {
    if (!response || !response.redirected || !response.url) {
      return false;
    }
    try {
      return /\/admin\/login\.php$/.test(new URL(response.url).pathname);
    } catch (error) {
      return false;
    }
  }

  // The form token the Admin page at url carries when it opens now, from its
  // body's data-scheduled-runner-csrf: after a remembered device has signed
  // this browser back in, or a sign-in in another tab, a page opened before
  // carries the earlier sign-in's token, which is refused. Resolves to ''
  // when the browser is signed out, and to null when the page could not be
  // read. Where another account has signed in since than the one that opened
  // this page, account, its token is not this page's: the promise resolves to
  // what the server says then (ofAnotherAccount()).
  function adminPageToken(url, account) {
    if (!window.fetch || !window.DOMParser) {
      return Promise.resolve(null);
    }
    var address = new URL(url, window.location.href);
    if (account) {
      address.searchParams.set('form_account', account);
    }
    return window.fetch(address.href, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (response) {
      if (isSignInPage(response)) {
        return '';
      }
      if (!response.ok) {
        return ofAnotherAccount(response);
      }
      return response.text().then(function (html) {
        var page = new window.DOMParser().parseFromString(html, 'text/html');
        var token = page.body ? page.body.getAttribute('data-scheduled-runner-csrf') || '' : '';
        return token !== '' ? token : null;
      });
    }).catch(function () {
      return null;
    });
  }

  // Resolves to { message } when response is the server's to a page that
  // another account opened (bms_refuse_page_of_another_account()), and to null
  // for any other.
  function ofAnotherAccount(response) {
    if (response.status !== 403) {
      return Promise.resolve(null);
    }
    return response.json().then(function (answer) {
      return answer && typeof answer.signed_in_as === 'string' ? { message: answer.message } : null;
    }).catch(function () {
      return null;
    });
  }

  // Gives every form on the page token, in its csrf_token field, and the
  // Admin heartbeat too (the body's data-scheduled-runner-csrf): after a
  // remembered device or a sign-in in another tab has signed the browser in
  // again, the server refuses the token the page opened with.
  function useToken(token) {
    document.querySelectorAll('input[name="csrf_token"]').forEach(function (field) {
      field.value = token;
    });
    if (document.body && document.body.hasAttribute('data-scheduled-runner-csrf')) {
      document.body.setAttribute('data-scheduled-runner-csrf', token);
    }
  }

  // Loads the core script at path below the Bonumark base, such as
  // 'assets/stream-owner.js', from the address a core element declares for
  // it: the same-origin address of that file, with the version query that
  // keeps browsers from using an older copy. Each script loads once: every
  // call for it gets the same promise, which resolves once the script has
  // run. It rejects when the declared address is not that file, and when
  // the script does not load, after which a later call tries again.
  var scriptLoads = {};
  function loadScript(declared, path) {
    if (scriptLoads[path]) {
      return scriptLoads[path];
    }
    var address = coreEndpoint(declared, [path]);
    if (!address) {
      return Promise.reject(new Error('Not the address of ' + path + '.'));
    }
    address += new URL(String(declared).trim(), window.location.href).search;
    scriptLoads[path] = new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.addEventListener('load', function () {
        resolve();
      });
      script.addEventListener('error', function () {
        delete scriptLoads[path];
        if (script.parentNode) {
          script.parentNode.removeChild(script);
        }
        reject(new Error(path + ' did not load.'));
      });
      script.src = address;
      (document.head || document.body).appendChild(script);
    });
    return scriptLoads[path];
  }

  window.BonumarkShared = {
    insideUserContent: insideUserContent,
    coreEndpoint: coreEndpoint,
    assetBase: assetBase,
    csrfToken: csrfToken,
    setStatus: setStatus,
    startHeartbeat: startHeartbeat,
    isSignInPage: isSignInPage,
    adminPageToken: adminPageToken,
    ofAnotherAccount: ofAnotherAccount,
    useToken: useToken,
    loadScript: loadScript
  };
}());
