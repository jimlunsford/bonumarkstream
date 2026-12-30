/*
 * Bonumark Stream: what public pages do for every visitor: the menu, Like,
 * Load More, comments, the photo viewer, link preview images, and opening a
 * post from its card. Needs assets/shared.js, loaded before it.
 *
 * The owner's tools, the composer and a card's Quick edit and Move to
 * trash, are in assets/stream-owner.js, which this script loads only on a
 * page that shows one of them, from the address its own element names in
 * data-stream-owner-script. A visitor's page shows none, so a visitor never
 * downloads it. The Profile editor's script, assets/profile-editor.js, loads
 * with the Account page's Profile editor.
 */
(function () {
  // The helpers of assets/shared.js, which pages load first. Without it,
  // request nothing: every endpoint is refused, all markup counts as user
  // content, no status is shown, and no script is loaded.
  var shared = window.BonumarkShared || {
    insideUserContent: function () { return true; },
    coreEndpoint: function () { return ''; },
    assetBase: function () { return ''; },
    setStatus: function () {},
    loadScript: function () { return Promise.reject(new Error('assets/shared.js is not loaded.')); }
  };
  var insideUserContent = shared.insideUserContent;
  var coreEndpoint = shared.coreEndpoint;

  function onReady(callback) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', callback);
      return;
    }
    callback();
  }


  function isPreviewMode() {
    return document.body && (document.body.classList.contains('bonumark-preview-mode') || document.body.classList.contains('is-preview-mode'));
  }

  function setupMenu() {
    var navToggle = document.querySelector('[data-stream-menu-toggle], .site-nav-toggle');
    var siteNav = document.getElementById('site-primary-nav');

    if (!navToggle || !siteNav) {
      return;
    }

    document.body.classList.add('nav-enhanced');

    function setMenuState(isOpen) {
      siteNav.classList.toggle('is-open', isOpen);
      navToggle.classList.toggle('is-active', isOpen);
      document.body.classList.toggle('stream-menu-open', isOpen);
      navToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      navToggle.setAttribute('aria-label', isOpen ? 'Close menu' : 'Open menu');
    }

    navToggle.addEventListener('click', function (event) {
      event.stopPropagation();
      setMenuState(!siteNav.classList.contains('is-open'));
    });

    document.addEventListener('click', function (event) {
      if (!siteNav.classList.contains('is-open')) {
        return;
      }
      if (navToggle.contains(event.target) || siteNav.contains(event.target)) {
        return;
      }
      setMenuState(false);
    });

    document.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape' || !siteNav.classList.contains('is-open')) {
        return;
      }
      setMenuState(false);
      navToggle.focus();
    });
  }

  // Whether root holds an element that matches selector outside rendered
  // post, Page, Profile, comment, or Following content.
  function holdsOutsideUserContent(root, selector) {
    return Array.prototype.some.call(root.querySelectorAll(selector), function (element) {
      return !insideUserContent(element);
    });
  }

  // The owner's tools in root: the composer, and Quick edit and Move to
  // trash on a post's card, which a preview leaves out. Their script,
  // assets/stream-owner.js, loads the first time a page shows one, from the
  // address this script's element names.
  function setupOwnerTools(root) {
    var scope = root || document;
    var composer = holdsOutsideUserContent(scope, '[data-stream-form]');
    var postActions = !isPreviewMode() && holdsOutsideUserContent(scope, '[data-stream-quick-edit-form], [data-stream-trash-form]');
    if (!composer && !postActions) {
      return;
    }
    var script = document.querySelector('script[data-stream-owner-script]');
    var loaded = window.BonumarkStreamOwner ? Promise.resolve() : shared.loadScript(script ? script.getAttribute('data-stream-owner-script') : '', 'assets/stream-owner.js');
    loaded.then(function () {
      var owner = window.BonumarkStreamOwner;
      if (owner && composer) {
        owner.setupComposer(scope);
      }
      if (owner && postActions) {
        owner.setupPostActions(scope);
      }
    }).catch(function () {});
  }

  // Return the core composer endpoint for a core-rendered mount, or '' when
  // the mount or its endpoint is not the one core renders.
  function composerMountEndpoint(mount) {
    if (!mount || mount.tagName !== 'SECTION' || !mount.classList.contains('stream-composer-mount')) {
      return '';
    }
    if (insideUserContent(mount)) {
      return '';
    }
    return coreEndpoint(mount.getAttribute('data-stream-composer-endpoint'), ['admin/stream-composer.php']);
  }

  function loadComposerMounts() {
    var mounts = document.querySelectorAll('section.stream-composer-mount[data-stream-composer-mount]');
    if (!mounts.length || typeof fetch !== 'function') {
      return;
    }

    mounts.forEach(function (mount) {
      if (mount.dataset.streamComposerLoaded === '1') {
        return;
      }

      var endpoint = composerMountEndpoint(mount);
      if (!endpoint) {
        return;
      }

      mount.dataset.streamComposerLoaded = '1';
      var returnTo = window.location.pathname + window.location.search;
      var separator = endpoint.indexOf('?') === -1 ? '?' : '&';
      var url = endpoint + separator + 'return_to=' + encodeURIComponent(returnTo || '/');

      fetch(url, {
        credentials: 'same-origin',
        headers: {
          'X-Requested-With': 'XMLHttpRequest'
        }
      }).then(function (response) {
        if (response.status === 204 || !response.ok) {
          return '';
        }
        return response.text();
      }).then(function (html) {
        if (!html || !html.trim()) {
          return;
        }
        mount.innerHTML = html;
        setupOwnerTools(mount);
        setupLikes(mount);
        setupLinkPreviewImages(mount);
      }).catch(function () {
        mount.dataset.streamComposerLoaded = '0';
      });
    });
  }


  var knownLikeEndpoint = '';

  function parseLikeCount(text) {
    var match = String(text || '').match(/([\d,]+)/);
    if (!match || !match[1]) {
      return 0;
    }
    var value = parseInt(match[1].replace(/,/g, ''), 10);
    return isNaN(value) ? 0 : value;
  }

  var likeEndpointPaths = ['stream-like.php', 'admin/stream-like.php'];

  // Only the same-origin core Like endpoints are ever requested.
  function addUniqueEndpoint(list, endpoint) {
    endpoint = coreEndpoint(endpoint, likeEndpointPaths);
    if (endpoint && list.indexOf(endpoint) === -1) {
      list.push(endpoint);
    }
  }

  function likeEndpointCandidates(button) {
    var list = [];
    var assetBase = shared.assetBase();

    addUniqueEndpoint(list, knownLikeEndpoint);

    if (button) {
      addUniqueEndpoint(list, button.getAttribute('data-like-endpoint'));
      addUniqueEndpoint(list, button.getAttribute('data-like-endpoint-alt'));
    }

    if (assetBase) {
      addUniqueEndpoint(list, new URL('stream-like.php', assetBase).href);
      addUniqueEndpoint(list, new URL('admin/stream-like.php', assetBase).href);
    }

    addUniqueEndpoint(list, '/stream-like.php');
    addUniqueEndpoint(list, '/admin/stream-like.php');

    return list;
  }

  function endpointUrl(endpoint, params) {
    var url = new URL(endpoint, window.location.href);
    if (params) {
      Object.keys(params).forEach(function (key) {
        url.searchParams.set(key, params[key]);
      });
    }
    return url.href;
  }

  function jsonFetch(url, options) {
    options = options || {};
    options.credentials = 'same-origin';
    options.cache = 'no-store';
    options.headers = options.headers || {};
    options.headers['X-Requested-With'] = 'XMLHttpRequest';
    options.headers['Accept'] = 'application/json';

    return fetch(url, options).then(function (response) {
      var contentType = response.headers.get('content-type') || '';

      return response.text().then(function (text) {
        var trimmed = String(text || '').trim();
        var first = trimmed.charAt(0);
        var json = null;

        if (!trimmed) {
          var emptyError = new Error('Like endpoint returned an empty response.');
          emptyError.endpointRecoverable = true;
          emptyError.status = response.status;
          throw emptyError;
        }

        if (contentType.indexOf('application/json') === -1 && first !== '{' && first !== '[') {
          var htmlError = new Error('Like endpoint returned HTML instead of JSON.');
          htmlError.endpointRecoverable = true;
          htmlError.status = response.status;
          throw htmlError;
        }

        try {
          json = JSON.parse(trimmed);
        } catch (error) {
          var parseError = new Error('Like endpoint returned invalid JSON.');
          parseError.endpointRecoverable = true;
          parseError.status = response.status;
          throw parseError;
        }

        if (!response.ok || !json || json.ok !== true) {
          var message = json && json.message ? json.message : 'Like failed.';
          var appError = new Error(message);
          appError.status = response.status;
          appError.endpointRecoverable = response.status === 404 || response.status === 405 || response.status >= 500;
          throw appError;
        }

        return json;
      });
    });
  }

  function tryLikeEndpoints(candidates, urlFactory, optionsFactory) {
    var index = 0;
    var lastError = null;

    function next() {
      if (index >= candidates.length) {
        throw lastError || new Error('Like endpoint unavailable.');
      }

      var endpoint = candidates[index++];
      var url = urlFactory(endpoint);
      var options = optionsFactory ? optionsFactory(endpoint) : {};

      return jsonFetch(url, options).then(function (json) {
        knownLikeEndpoint = endpoint;
        return json;
      }).catch(function (error) {
        // An endpoint that answered and refused, such as a limit or a
        // missing form token, has spoken for the site: the next endpoint
        // is tried only when this one is missing, broken or unreachable.
        if (error && error.endpointRecoverable === false) {
          throw error;
        }
        lastError = error;
        return next();
      });
    }

    return Promise.resolve().then(next);
  }

  function updateLikeButton(button, data) {
    if (!button || !data) {
      return;
    }

    var label = button.querySelector('.stream-like-text');
    var srText = button.querySelector('.stream-like-sr-text');
    var count = typeof data.count === 'number' ? data.count : parseLikeCount(data.label || (label ? label.textContent : ''));
    var liked = !!data.liked;
    var text = count.toLocaleString() + ' ' + (count === 1 ? 'like' : 'likes');
    var actionText = liked ? 'Post liked.' : 'Like this post.';

    button.dataset.likeCount = String(count);
    button.setAttribute('aria-pressed', liked ? 'true' : 'false');
    button.setAttribute('aria-label', actionText + ' ' + text);
    button.classList.toggle('is-liked', liked);
    button.classList.remove('has-like-error');

    if (label) {
      label.textContent = count.toLocaleString();
    }
    if (srText) {
      srText.textContent = liked ? 'Liked' : 'Like';
    }
  }

  function cleanLikeErrorMessage(error) {
    var message = error && error.message ? error.message : '';
    if (!message || message.indexOf('Unexpected token') !== -1 || message.indexOf('<!DOCTYPE') !== -1 || message.indexOf('HTML instead of JSON') !== -1 || message.indexOf('invalid JSON') !== -1) {
      return 'Like endpoint unavailable';
    }
    return message;
  }

  function showLikeError(button, message, previousText) {
    var label = button ? button.querySelector('.stream-like-text') : null;
    if (!button || !label) {
      return;
    }

    button.classList.add('has-like-error');
    button.setAttribute('aria-label', message || 'Like failed.');
    label.textContent = message || 'Like failed';

    window.setTimeout(function () {
      if (label) {
        label.textContent = previousText || label.textContent;
      }
      button.classList.remove('has-like-error');
    }, 2200);
  }

  var publicInteractionEpoch = 0;
  var publicInteractionRequest = 0;
  var publicInteractionRefreshPending = false;
  // The like-status endpoint answers at most 100 posts a request, so a longer page asks in turns.
  var likeStatusBatchSize = 100;

  function syncPublicCommentCount(slug, count) {
    if (typeof count !== 'number' || count < 0) { return; }
    document.querySelectorAll('[data-public-comments]').forEach(function (link) {
      if (link.getAttribute('data-public-comments') !== slug) { return; }
      var label = link.querySelector('[data-public-comment-label]');
      if (label) { label.textContent = count + (count === 1 ? ' Comment' : ' Comments'); }
    });
  }

  function syncPublicInteractions(slug, data) {
    document.querySelectorAll('[data-stream-like]').forEach(function (button) {
      if (button.getAttribute('data-like-slug') === slug && !button.disabled) {
        updateLikeButton(button, data);
      }
    });
    syncPublicCommentCount(slug, data.comments);
    document.dispatchEvent(new CustomEvent('bms:public-interactions', { detail: { slug: slug, comments: data.comments } }));
  }

  function hydrateLikes(root) {
    var scope = root || document;
    var buttons = Array.prototype.slice.call(scope.querySelectorAll('[data-stream-like]')).filter(function (button) {
      return !insideUserContent(button);
    });
    if (!buttons.length || typeof fetch !== 'function') {
      return;
    }

    var unique = [];
    var seen = {};
    buttons.forEach(function (button) {
      var slug = button.getAttribute('data-like-slug') || '';
      if (!slug || seen[slug]) {
        return;
      }
      seen[slug] = true;
      unique.push(slug);
    });

    if (!unique.length) {
      return;
    }

    var epoch = publicInteractionEpoch;
    var request = ++publicInteractionRequest;
    function current() {
      return epoch === publicInteractionEpoch && request === publicInteractionRequest;
    }
    function ask(start) {
      if (start >= unique.length || !current()) { return; }
      var batch = unique.slice(start, start + likeStatusBatchSize);
      return tryLikeEndpoints(likeEndpointCandidates(buttons[0]), function (endpoint) {
        return endpointUrl(endpoint, {
          slugs: batch.join(','),
          _: Date.now()
        });
      }, function () {
        return { method: 'GET' };
      }).then(function (json) {
        if (!current()) { return; }
        var data = json.data || {};
        Object.keys(data).forEach(function (slug) { syncPublicInteractions(slug, data[slug]); });
        return ask(start + likeStatusBatchSize);
      });
    }
    return Promise.resolve(ask(0)).catch(function () {
      // Like status hydration is progressive enhancement. If every endpoint check fails,
      // keep the baked-in count visible and avoid changing the public card layout.
    });
  }

  function setupLikes(root) {
    var scope = root || document;
    scope.querySelectorAll('[data-stream-like]').forEach(function (button) {
      if (button.dataset.likeInitialized === '1' || insideUserContent(button)) {
        return;
      }
      button.dataset.likeInitialized = '1';

      updateLikeButton(button, {
        liked: button.getAttribute('aria-pressed') === 'true',
        count: parseLikeCount(button.getAttribute('data-like-count') || (button.querySelector('.stream-like-text') || {}).textContent || ''),
        label: (button.querySelector('.stream-like-text') || {}).textContent || ''
      });

      button.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();

        var slug = button.getAttribute('data-like-slug') || '';
        var label = button.querySelector('.stream-like-text');
        if (!slug || button.disabled || typeof fetch !== 'function') {
          return;
        }

        if (button.classList.contains('is-liked') || button.getAttribute('aria-pressed') === 'true') {
          updateLikeButton(button, {
            liked: true,
            count: parseLikeCount(button.getAttribute('data-like-count') || (label ? label.textContent : '')),
            label: label ? label.textContent : ''
          });
          return;
        }

        var previousText = label ? label.textContent : '';
        button.disabled = true;
        button.classList.add('is-busy');
        if (label) {
          label.textContent = 'Liking...';
        }

        var candidates = likeEndpointCandidates(button);

        tryLikeEndpoints(candidates, function (endpoint) {
          return endpoint;
        }, function () {
          var body = new FormData();
          body.append('slug', slug);
          return {
            method: 'POST',
            body: body
          };
        }).then(function (json) {
          publicInteractionEpoch++;
          updateLikeButton(button, json.data || {});
          syncPublicInteractions(slug, json.data || {});
        }).catch(function (error) {
          showLikeError(button, cleanLikeErrorMessage(error), previousText);
        }).finally(function () {
          button.disabled = false;
          button.classList.remove('is-busy');
        });
      });
    });

    hydrateLikes(scope);
  }

  // How many pages one press of Load More reads while none has a post this
  // page doesn't show yet.
  var LOAD_MORE_PAGES = 10;

  function setupLoadMore() {
    var paginationContainer = document.querySelector('.pagination-load-more');
    var loadMoreLink = document.querySelector('.pagination-load-more .pagination-older a');
    var feed = document.querySelector('.stream-feed');
    var loadStatus = document.getElementById('stream-load-status');

    if (!paginationContainer || !loadMoreLink || !feed || typeof fetch !== 'function') {
      return;
    }

    var isLoading = false;
    var originalLabel = loadMoreLink.textContent;

    var setStatus = shared.setStatus.bind(null, loadStatus);

    function disableLoadMore(message) {
      loadMoreLink.textContent = message || 'No more posts';
      loadMoreLink.classList.add('is-disabled');
      loadMoreLink.removeAttribute('href');
      loadMoreLink.setAttribute('aria-disabled', 'true');
      setStatus(message || 'No more posts');
    }

    /** Add the posts of the page at url that this one doesn't show, and go on while there are none. */
    function loadPage(url, pagesLeft) {
      return fetch(url, {
        credentials: 'same-origin',
        headers: {
          'X-Requested-With': 'XMLHttpRequest'
        }
      })
        .then(function (response) {
          if (!response.ok) {
            throw new Error('Load more request failed.');
          }
          return response.text();
        })
        .then(function (html) {
          var parser = new DOMParser();
          var doc = parser.parseFromString(html, 'text/html');
          if (!doc.querySelector('.stream-feed')) {
            // Not the site's page, such as the sign-in page of a network.
            throw new Error('The answer has no posts.');
          }
          var newPosts = Array.prototype.slice.call(doc.querySelectorAll('.stream-feed [data-stream-card], .stream-feed .stream-card'));

          // The pinned posts too, which a layout can show outside the feed.
          var existingUrls = {};
          Array.prototype.slice.call(document.querySelectorAll('[data-stream-card]')).forEach(function (post) {
            var url = post.getAttribute('data-stream-url') || '';
            if (url) {
              existingUrls[url] = true;
            }
          });

          newPosts = newPosts.filter(function (post) {
            var url = post.getAttribute('data-stream-url') || '';
            if (!url || !existingUrls[url]) {
              if (url) {
                existingUrls[url] = true;
              }
              return true;
            }
            return false;
          });

          newPosts.forEach(function (post) {
            feed.appendChild(post);
          });

          if (newPosts.length) {
            setupCards(feed);
            setupOwnerTools(feed);
            setupComments(feed);
            setupLikes(feed);
            setupLinkPreviewImages(feed);
          }

          var newMoreLink = doc.querySelector('.pagination-load-more .pagination-older a');
          var nextHref = newMoreLink ? newMoreLink.getAttribute('href') || '' : '';

          if (!nextHref) {
            disableLoadMore('No more posts');
            return;
          }

          var nextUrl = newMoreLink.getAttribute('data-load-more-url') || nextHref;
          loadMoreLink.setAttribute('href', nextHref);
          loadMoreLink.setAttribute('data-load-more-url', nextUrl);
          if (!newPosts.length && pagesLeft > 1) {
            return loadPage(nextUrl, pagesLeft - 1);
          }
          loadMoreLink.textContent = originalLabel;
          setStatus(!newPosts.length ? 'These posts are shown already. Load more to go on.' : newPosts.length + (newPosts.length === 1 ? ' more post loaded.' : ' more posts loaded.'));
        });
    }

    loadMoreLink.addEventListener('click', function (event) {
      event.preventDefault();

      if (isLoading || loadMoreLink.classList.contains('is-disabled')) {
        return;
      }

      var url = loadMoreLink.getAttribute('data-load-more-url') || loadMoreLink.getAttribute('href') || '';
      if (!url) {
        return;
      }

      isLoading = true;
      feed.setAttribute('aria-busy', 'true');
      loadMoreLink.textContent = 'Loading...';
      setStatus('Loading...');

      loadPage(url, LOAD_MORE_PAGES)
        .catch(function () {
          loadMoreLink.textContent = originalLabel;
          setStatus('Unable to load more posts right now.');
        })
        .finally(function () {
          isLoading = false;
          feed.removeAttribute('aria-busy');
        });
    });
  }

  function setupComments(root) {
    var scope = root || document;
    scope.querySelectorAll('[data-comments-mount]').forEach(function (mount) {
      if (mount.dataset.commentsInitialized === '1' || insideUserContent(mount)) { return; }
      mount.dataset.commentsInitialized = '1';
      var endpoint = coreEndpoint(mount.getAttribute('data-comments-endpoint'), ['comments.php']);
      var slug = mount.getAttribute('data-comments-slug') || '';
      if (!endpoint || !slug) { return; }
      var requestVersion = 0;
      var submitting = false;
      var refreshing = false;
      var status = document.createElement('p');
      status.className = 'screen-reader-text';
      status.setAttribute('role', 'status');
      status.setAttribute('aria-atomic', 'true');
      mount.insertAdjacentElement('beforebegin', status);
      function announce(message) { status.textContent = message; }

      function syncRenderedCount() {
        var panel = mount.querySelector('[data-public-comment-count]');
        if (panel) { syncPublicCommentCount(slug, Number(panel.getAttribute('data-public-comment-count'))); }
      }

      function loadComments(background) {
        if (submitting || refreshing) { return; }
        refreshing = true;
        if (!background) { mount.setAttribute('aria-busy', 'true'); announce('Loading comments.'); }
        var version = ++requestVersion;
        var url = endpoint + (endpoint.indexOf('?') === -1 ? '?' : '&') + 'slug=' + encodeURIComponent(slug);
        return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
          .then(function (response) {
            if (!response.ok) { throw new Error('Comments could not be loaded.'); }
            return response.text();
          }).then(function (html) {
            if (version !== requestVersion || submitting) { return; }
            var currentPanel = mount.querySelector('[data-public-comment-count]');
            if (background && currentPanel) {
              var incoming = document.createElement('div');
              incoming.innerHTML = html;
              var list = mount.querySelector('[data-public-comment-list]');
              var nextList = incoming.querySelector('[data-public-comment-list]');
              var heading = mount.querySelector('[data-public-comment-heading]');
              var nextHeading = incoming.querySelector('[data-public-comment-heading]');
              var nextPanel = incoming.querySelector('[data-public-comment-count]');
              // Never replace the form, its draft, or a focused comment link during polling.
              if (!list || !nextList || !heading || !nextHeading || !nextPanel || list.contains(document.activeElement)) { return; }
              list.innerHTML = nextList.innerHTML;
              heading.textContent = nextHeading.textContent;
              currentPanel.setAttribute('data-public-comment-count', nextPanel.getAttribute('data-public-comment-count'));
            } else {
              mount.innerHTML = html;
              bindCommentForm();
            }
            syncRenderedCount();
            var loadedHeading = mount.querySelector('[data-public-comment-heading]');
            announce((loadedHeading ? loadedHeading.textContent : 'Comments') + (background ? '. Conversation updated.' : '. Comments loaded.'));
          }).catch(function () {
            if (!background && version === requestVersion) {
              mount.innerHTML = '<p class="comment-note" role="alert">Comments could not be loaded. Reload the page to try again.</p>';
              announce('');
            }
          }).finally(function () { refreshing = false; if (!background) { mount.setAttribute('aria-busy', 'false'); } });
      }

      // What the form says when no answer tells whether its comment was
      // posted. It can be, and the site knows the form it came from.
      var unsureNotice = 'The site gave no clear answer: your comment may be posted already. It is still here. Post it again to be sure: it won\'t be there twice.';

      // Says, above the form, why the comment in it was not posted.
      function commentNotice(form, message) {
        mount.querySelectorAll('[data-comment-kept]').forEach(function (earlier) { earlier.remove(); });
        var note = document.createElement('p');
        note.className = 'comment-notice';
        note.setAttribute('role', 'alert');
        note.setAttribute('data-comment-kept', '');
        note.textContent = message;
        form.insertAdjacentElement('beforebegin', note);
      }

      // A comment the server refused with an answer that is not the comments
      // panel (a refused form token, or an error page) keeps its form and its
      // text. The panel is read as it opens now: when the browser has been
      // signed in again since it opened, by a remembered device or in another
      // tab, the panel opens again with the new sign-in's token and its form
      // holds the text. Signed in to the account the form posted as, the
      // promise resolves to that form, to send once more. Signed in to
      // another account, the form says so, and the comment is sent only when
      // it is posted again. Signed out, the commenter is told so. After an
      // answer that the site or its server failed (status), the comment can
      // be posted all the same.
      function keepRefusedComment(form, savedBody, status) {
        var url = endpoint + (endpoint.indexOf('?') === -1 ? '?' : '&') + 'slug=' + encodeURIComponent(slug);
        return fetch(url, { credentials: 'same-origin', cache: 'no-store' }).then(function (response) {
          return response.ok ? response.text() : '';
        }).catch(function () {
          return '';
        }).then(function (html) {
          var panel = html && window.DOMParser ? new window.DOMParser().parseFromString(html, 'text/html') : null;
          var openedForm = panel ? panel.querySelector('[data-comment-form]') : null;
          var openedToken = shared.csrfToken(openedForm);
          if (openedToken !== '' && openedToken !== shared.csrfToken(form)) {
            var account = form.getAttribute('data-comment-account') || '';
            var sameAccount = /^[1-9][0-9]*$/.test(account) && openedForm.getAttribute('data-comment-account') === account;
            mount.innerHTML = html;
            bindCommentForm();
            var nextForm = mount.querySelector('[data-comment-form]');
            var nextBody = nextForm ? nextForm.querySelector('textarea') : null;
            if (nextBody) { nextBody.value = savedBody; }
            syncRenderedCount();
            if (sameAccount || !nextForm) { return nextForm; }
            commentNotice(nextForm, 'This browser is now signed in to another account, so your comment was not posted. It is still here. Post it again only if this account should post it.');
            announce('');
            return null;
          }
          var signedOut = !!(panel && !openedForm && panel.querySelector('[data-public-comment-count] .comment-note a'));
          commentNotice(form, status >= 500 ? unsureNotice : signedOut
            ? 'You are signed out, so your comment was not posted. It is still here. Sign in again in another tab, then post it.'
            : 'Comment could not be posted right now. It is still here.');
          announce('');
          return null;
        });
      }

      function bindCommentForm() {
        var form = mount.querySelector('[data-comment-form]');
        if (!form || form.dataset.commentFormInitialized === '1') { return; }
        form.dataset.commentFormInitialized = '1';
        form.addEventListener('submit', function (event) {
          event.preventDefault();
          if (submitting) { return; }
          submitting = true;
          requestVersion++;
          publicInteractionEpoch++;
          var textarea = form.querySelector('textarea');
          var savedBody = textarea ? textarea.value : '';
          var submit = form.querySelector('button[type="submit"]');
          var original = submit ? submit.textContent : '';
          var sendAgain = null;
          mount.setAttribute('aria-busy', 'true'); announce('Posting comment.');
          if (submit) { submit.disabled = true; submit.textContent = 'Posting...'; }
          fetch(coreEndpoint(form.getAttribute('action'), ['comments.php']) || endpoint, {
            method: 'POST', body: new FormData(form), credentials: 'same-origin'
          }).then(function (response) {
            return response.text().then(function (html) { return { html: html, ok: response.ok, status: response.status }; });
          }).then(function (result) {
            // The comments panel always carries data-public-comment-count.
            if (!result.ok && result.html.indexOf('data-public-comment-count') === -1) {
              return keepRefusedComment(form, savedBody, result.status).then(function (nextForm) { sendAgain = nextForm; });
            }
            publicInteractionEpoch++;
            var restoreFocus = form.contains(document.activeElement);
            mount.innerHTML = result.html;
            bindCommentForm();
            var nextBody = mount.querySelector('textarea');
            if (!result.ok && nextBody) { nextBody.value = savedBody; }
            if (restoreFocus && nextBody) { nextBody.focus({ preventScroll: true }); }
            var notice = mount.querySelector('.comment-notice');
            announce(notice ? notice.textContent : (result.ok ? 'Comment submitted. Conversation updated.' : 'Comment was not posted. Review your text and try again.'));
            syncRenderedCount();
            hydrateLikes(document);
          }).catch(function () {
            announce('');
            commentNotice(form, unsureNotice);
          }).finally(function () {
            submitting = false;
            mount.setAttribute('aria-busy', 'false');
            if (submit) { submit.disabled = false; submit.textContent = original || 'Post Comment'; }
            if (sendAgain && sendAgain.isConnected) {
              if (sendAgain.requestSubmit) { sendAgain.requestSubmit(); } else { sendAgain.dispatchEvent(new Event('submit', { cancelable: true })); }
            }
          });
        });
      }
      document.addEventListener('bms:public-interactions', function (event) {
        if (!mount.isConnected || event.detail.slug !== slug || typeof event.detail.comments !== 'number') { return; }
        var panel = mount.querySelector('[data-public-comment-count]');
        if (panel && Number(panel.getAttribute('data-public-comment-count')) !== event.detail.comments) { loadComments(true); }
      });
      loadComments(false);
    });
  }

  function setupPublicInteractionRefresh() {
    function refresh() {
      if (document.hidden || publicInteractionRefreshPending) { return; }
      publicInteractionRefreshPending = true;
      Promise.resolve(hydrateLikes(document)).finally(function () { publicInteractionRefreshPending = false; });
    }
    window.setInterval(refresh, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
    window.addEventListener('focus', refresh);
  }

  function setupLinkPreviewImages(root) {
    var scope = root || document;
    scope.querySelectorAll('.stream-link-preview-image img, .stream-compose-link-preview-image img').forEach(function (img) {
      if (img.dataset.linkPreviewImageInitialized === '1') {
        return;
      }
      img.dataset.linkPreviewImageInitialized = '1';

      function removeBrokenImage() {
        var imageWrap = img.closest('.stream-link-preview-image, .stream-compose-link-preview-image');
        var card = img.closest('.stream-link-preview, .stream-compose-link-preview-inner');
        if (imageWrap) {
          imageWrap.remove();
        }
        if (card) {
          card.classList.remove('has-image');
          card.classList.add('no-image');
        }
      }

      img.addEventListener('error', removeBrokenImage);
      if (img.complete && img.naturalWidth === 0) {
        removeBrokenImage();
      }
    });
  }


  function setupMediaViewer() {
    var viewer = document.querySelector('[data-stream-media-viewer-modal]');
    if (viewer && viewer.dataset.mediaViewerControllerInitialized === '1') {
      return;
    }

    var viewerImage;
    var closeButton;
    var previousButton;
    var nextButton;
    var status;
    var currentItems = [];
    var currentIndex = 0;
    var previousFocus = null;

    if (!viewer) {
      viewer = document.createElement('div');
      viewer.className = 'stream-media-viewer';
      viewer.hidden = true;
      viewer.setAttribute('data-stream-media-viewer-modal', '');
      viewer.setAttribute('role', 'dialog');
      viewer.setAttribute('aria-modal', 'true');
      viewer.setAttribute('aria-label', 'Photo viewer');

      var stage = document.createElement('div');
      stage.className = 'stream-media-viewer-stage';

      viewerImage = document.createElement('img');
      viewerImage.className = 'stream-media-viewer-image';
      viewerImage.setAttribute('data-stream-media-viewer-image', '');
      viewerImage.alt = '';
      stage.appendChild(viewerImage);
      viewer.appendChild(stage);

      closeButton = document.createElement('button');
      closeButton.type = 'button';
      closeButton.className = 'stream-media-viewer-close';
      closeButton.setAttribute('data-stream-media-viewer-close', '');
      closeButton.setAttribute('aria-label', 'Close photo viewer');
      closeButton.textContent = '×';
      viewer.appendChild(closeButton);

      previousButton = document.createElement('button');
      previousButton.type = 'button';
      previousButton.className = 'stream-media-viewer-previous';
      previousButton.setAttribute('data-stream-media-viewer-previous', '');
      previousButton.setAttribute('aria-label', 'Previous photo');
      previousButton.textContent = '‹';
      viewer.appendChild(previousButton);

      nextButton = document.createElement('button');
      nextButton.type = 'button';
      nextButton.className = 'stream-media-viewer-next';
      nextButton.setAttribute('data-stream-media-viewer-next', '');
      nextButton.setAttribute('aria-label', 'Next photo');
      nextButton.textContent = '›';
      viewer.appendChild(nextButton);

      status = document.createElement('div');
      status.className = 'stream-media-viewer-status';
      status.setAttribute('data-stream-media-viewer-status', '');
      status.setAttribute('aria-live', 'polite');
      viewer.appendChild(status);

      document.body.appendChild(viewer);
    } else {
      viewerImage = viewer.querySelector('[data-stream-media-viewer-image]');
      closeButton = viewer.querySelector('[data-stream-media-viewer-close]');
      previousButton = viewer.querySelector('[data-stream-media-viewer-previous]');
      nextButton = viewer.querySelector('[data-stream-media-viewer-next]');
      status = viewer.querySelector('[data-stream-media-viewer-status]');
    }

    if (!viewerImage || !closeButton || !previousButton || !nextButton || !status) {
      return;
    }
    viewer.dataset.mediaViewerControllerInitialized = '1';

    function itemLinks(link) {
      var gallery = link.closest('.stream-media-gallery, .profile-photo-gallery');
      if (!gallery) {
        return [link];
      }
      return Array.prototype.slice.call(gallery.querySelectorAll('[data-stream-media-viewer], .stream-media-gallery-item')).filter(function (item) {
        return !!(item && item.getAttribute('href') && item.querySelector('img'));
      });
    }

    function showItem(index) {
      if (!currentItems.length) {
        return;
      }
      if (index < 0) {
        index = currentItems.length - 1;
      }
      if (index >= currentItems.length) {
        index = 0;
      }
      currentIndex = index;
      var item = currentItems[currentIndex];
      var thumbnail = item.querySelector('img');
      viewerImage.src = item.href;
      viewerImage.alt = thumbnail ? thumbnail.alt : '';
      var hasMultiple = currentItems.length > 1;
      previousButton.hidden = !hasMultiple;
      nextButton.hidden = !hasMultiple;
      status.textContent = hasMultiple ? ('Photo ' + (currentIndex + 1) + ' of ' + currentItems.length) : 'Photo';
    }

    function openViewer(link) {
      currentItems = itemLinks(link);
      currentIndex = Math.max(0, currentItems.indexOf(link));
      previousFocus = document.activeElement;
      showItem(currentIndex);
      viewer.hidden = false;
      // The page behind stays still: a theme may make the root element the
      // page's scroller, so it is marked as well as the body.
      document.documentElement.classList.add('stream-media-viewer-open');
      document.body.classList.add('stream-media-viewer-open');
      closeButton.focus();
    }

    function closeViewer() {
      if (viewer.hidden) {
        return;
      }
      viewer.hidden = true;
      viewerImage.removeAttribute('src');
      viewerImage.alt = '';
      document.documentElement.classList.remove('stream-media-viewer-open');
      document.body.classList.remove('stream-media-viewer-open');
      currentItems = [];
      currentIndex = 0;
      if (previousFocus && typeof previousFocus.focus === 'function') {
        previousFocus.focus();
      }
      previousFocus = null;
    }

    closeButton.addEventListener('click', closeViewer);
    previousButton.addEventListener('click', function () {
      showItem(currentIndex - 1);
    });
    nextButton.addEventListener('click', function () {
      showItem(currentIndex + 1);
    });
    viewer.addEventListener('click', function (event) {
      if (event.target === viewer || (event.target.classList && event.target.classList.contains('stream-media-viewer-stage'))) {
        closeViewer();
      }
    });
    viewerImage.addEventListener('click', function (event) {
      event.stopPropagation();
    });

    document.addEventListener('click', function (event) {
      var target = event.target && event.target.closest ? event.target.closest('a') : null;
      if (!target || !target.matches('[data-stream-media-viewer], .stream-media-gallery-item, .stream-card-media > a') || !target.querySelector('img')) {
        return;
      }
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      event.preventDefault();
      event.stopPropagation();
      openViewer(target);
    });

    document.addEventListener('keydown', function (event) {
      if (viewer.hidden) {
        return;
      }
      if (event.key === 'Escape') {
        event.preventDefault();
        closeViewer();
        return;
      }
      if (event.key === 'ArrowLeft' && currentItems.length > 1) {
        event.preventDefault();
        showItem(currentIndex - 1);
        return;
      }
      if (event.key === 'ArrowRight' && currentItems.length > 1) {
        event.preventDefault();
        showItem(currentIndex + 1);
        return;
      }
      if (event.key === 'Tab') {
        var focusable = [closeButton];
        if (!previousButton.hidden) {
          focusable.push(previousButton, nextButton);
        }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault();
          last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      }
    });
  }

  function setupCards(root) {
    var scope = root || document;
    scope.querySelectorAll('[data-stream-card]').forEach(function (card) {
      if (card.dataset.cardInitialized === '1') {
        return;
      }
      card.dataset.cardInitialized = '1';

      var pointerStart = null;
      var dragged = false;
      card.addEventListener('pointerdown', function (event) {
        pointerStart = { x: event.clientX, y: event.clientY };
        dragged = false;
      });
      card.addEventListener('pointermove', function (event) {
        if (pointerStart && Math.hypot(event.clientX - pointerStart.x, event.clientY - pointerStart.y) > 8) { dragged = true; }
      });
      card.addEventListener('pointerup', function () { pointerStart = null; });
      card.addEventListener('pointercancel', function () { dragged = true; pointerStart = null; });
      card.addEventListener('click', function (event) {
        var selection = window.getSelection ? window.getSelection() : null;
        if (event.defaultPrevented || dragged || (selection && !selection.isCollapsed) ||
            event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
          return;
        }
        if (event.target.closest('a, button, input, textarea, label, select, summary, details, img, video, audio, iframe, [contenteditable], [role=button], [data-stream-actions-menu]')) {
          return;
        }
        var url = card.getAttribute('data-stream-url');
        if (url) {
          var destination = new URL(url, window.location.href);
          var current = new URL(window.location.href);
          if (destination.origin === current.origin && destination.pathname === current.pathname && destination.search === current.search) { return; }
          window.location.href = destination.href;
        }
      });
    });
  }

  onReady(function () {
    setupMenu();
    setupOwnerTools(document);
    loadComposerMounts();
    setupLinkPreviewImages(document);
    setupMediaViewer(document);
    if (!isPreviewMode()) {
      setupLikes(document);
      setupCards(document);
      setupComments(document);
      setupPublicInteractionRefresh();
      setupLoadMore();
    }
  });
}());
