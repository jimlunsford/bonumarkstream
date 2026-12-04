/*
 * Bonumark Stream: what the public scripts and the Admin share. Pages load
 * this before the scripts that use it: assets/stream.js and
 * assets/local-places.js.
 *
 * window.BonumarkShared:
 *   insideUserContent(element)  true inside rendered post, Page, Profile,
 *                               comment, or Following content
 *   coreEndpoint(declared, corePaths)
 *                               the same-origin core endpoint at one of
 *                               corePaths below the Bonumark base, or ''
 *   assetBase()                 the Bonumark base, from this script's address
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

  window.BonumarkShared = {
    insideUserContent: insideUserContent,
    coreEndpoint: coreEndpoint,
    assetBase: assetBase
  };
}());
