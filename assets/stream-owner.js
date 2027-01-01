/*
 * Bonumark Stream: the owner's tools on public pages: the Stream composer,
 * and Quick edit and Move to trash on a post's card. assets/stream.js loads
 * this script when a page shows one of them, which only the owner's pages
 * do; it needs assets/shared.js, loaded before both.
 *
 * window.BonumarkStreamOwner:
 *   setupComposer(root)     sets up the composers in root
 *   setupPostActions(root)  sets up Quick edit and Move to trash in root
 *
 * The composer's Local Places picker needs assets/local-places.js, which
 * loads when the composer opens: the first time focus or a press lands in
 * it, not when the page loads.
 */
(function () {
  var shared = window.BonumarkShared;
  if (!shared) {
    return;
  }
  var insideUserContent = shared.insideUserContent;
  var coreEndpoint = shared.coreEndpoint;

  // Loads the picker's script, and sets up the picker in form. Resolves to
  // window.BonumarkLocalPlaces.
  function loadPlaces(form) {
    var picker = form.querySelector('[data-local-places]');
    return shared.loadScript(picker ? picker.getAttribute('data-local-places-script') : '', 'assets/local-places.js').then(function () {
      window.BonumarkLocalPlaces.setup(form);
      return window.BonumarkLocalPlaces;
    });
  }

  // The composer's Local Places picker. assets/local-places.js loads when
  // the composer opens, the first time focus or a press lands in the form,
  // from the address the picker names in data-local-places-script. Add
  // location, pressed before the script has loaded, opens the picker once
  // it has. A script that does not load is tried again the next time.
  function setupPlacesWhenOpened(form) {
    var picker = form.querySelector('[data-local-places]');
    if (!picker) {
      return;
    }
    if (window.BonumarkLocalPlaces) {
      window.BonumarkLocalPlaces.setup(form);
      return;
    }
    var toggle = form.querySelector('[data-local-places-toggle]');
    var loading = false;
    var toggled = false;

    function holdToggle() {
      toggled = !toggled;
    }

    function open() {
      if (loading) {
        return;
      }
      loading = true;
      loadPlaces(form).then(function () {
        form.removeEventListener('focusin', open);
        form.removeEventListener('pointerdown', open);
        if (toggle) {
          toggle.removeEventListener('click', holdToggle);
          toggle.removeEventListener('click', open);
        }
        if (toggle && toggled) {
          toggled = false;
          toggle.click();
        }
      }, function () {
        loading = false;
        toggled = false;
      });
    }

    form.addEventListener('focusin', open);
    form.addEventListener('pointerdown', open);
    if (toggle) {
      toggle.addEventListener('click', holdToggle);
      toggle.addEventListener('click', open);
    }
  }

  var connectionFailed = 'The connection failed. Your text and attachments are preserved. Retry this submission to check its saved result.';

  // This install's base path, such as / or /blog/: the path of the
  // Bonumark base assets/shared.js reads from the page, or '' without one.
  // The copies the composer and Quick edit keep in this browser carry it, as
  // the editor's carry the path of its Admin page, so two installs at one
  // address each keep their own, and signing out of one deletes only its
  // own (assets/sign-out.js).
  function installPath() {
    var base = shared.assetBase();
    try {
      return base ? new URL(base).pathname : '';
    } catch (error) {
      return '';
    }
  }

  // Before these keys carried the install's base path, the composer and
  // Quick edit kept their copies under keys with none, such as
  // bonumark-autosave:composer. A copy an earlier version kept there before
  // the upgrade cannot be told apart from another install's: the first
  // install at the address that looks for its own copy and finds none takes
  // it over, under its own key, so the upgrade does not lose the text.
  function adoptEarlierCopy(key, earlierKey) {
    try {
      if (!key || window.localStorage.getItem(key) !== null) {
        return;
      }
      var earlier = window.localStorage.getItem(earlierKey);
      if (earlier === null) {
        return;
      }
      window.localStorage.setItem(key, earlier);
      window.localStorage.removeItem(earlierKey);
    } catch (error) {}
  }

  // A composer's copy, named within its install: composer for the Stream's
  // composer, composer:reply:<address> for a reply.
  function composerCopyName(form) {
    var reply = form.querySelector('input[name="activitypub_reply_object_uri"]');
    return 'composer' + (reply && reply.value ? ':reply:' + reply.value : '');
  }

  // The key this browser keeps a composer's text under while the browser is
  // signed out: one for the Stream's composer, one for each reply, under
  // this install's base path. The bonumark-autosave: prefix is the editor's.
  // '' when the page gives no base path: then no copy is kept.
  function composerCopyKey(form) {
    var path = installPath();
    return path ? 'bonumark-autosave:' + path + ':' + composerCopyName(form) : '';
  }

  // The texts kept under key, the oldest first, one for each tab that was
  // signed out. An earlier version kept one, not a list.
  function keptCopies(key) {
    try {
      var saved = key ? JSON.parse(window.localStorage.getItem(key) || 'null') : null;
      return (Array.isArray(saved) ? saved : [saved]).filter(function (copy) {
        return copy && typeof copy.body === 'string';
      });
    } catch (error) {
      return [];
    }
  }

  function storeCopies(key, copies) {
    if (copies.length) {
      window.localStorage.setItem(key, JSON.stringify(copies));
    } else {
      window.localStorage.removeItem(key);
    }
  }

  // The time a copy is kept at, by which its tab knows it: another one than
  // any of copies has.
  function copyTime(copies) {
    var time = Date.now();
    var taken = copies.map(function (copy) { return copy.savedAt; });
    while (taken.indexOf(new Date(time).toISOString()) !== -1) { time += 1; }
    return new Date(time).toISOString();
  }

  // Whether a copy is of the account that opened form's page: one from an
  // earlier version doesn't say whose it is.
  function isOfThisAccount(form, copy) {
    return !copy.account || copy.account === composerField(form, 'form_account');
  }

  // The texts this browser keeps for form's account.
  function composerCopies(form) {
    return keptCopies(composerCopyKey(form)).filter(function (copy) { return copy.body !== '' && isOfThisAccount(form, copy); });
  }

  // This composer's own copy, which it knows by the time it was kept
  // (data-composer-copy), or null.
  function ownComposerCopy(form) {
    return composerCopies(form).filter(function (copy) { return copy.savedAt === form.dataset.composerCopy; })[0] || null;
  }

  // Whether a copy is not of this composer's text.
  function isAnotherText(form, copy) {
    var body = form.querySelector('[data-stream-body]');
    var own = form.dataset.composerCopy;
    return !(own && copy.savedAt === own) && !(body && copy.body === body.value);
  }

  // The copies that are not of this composer's text.
  function otherComposerCopies(form) {
    return composerCopies(form).filter(function (copy) { return isAnotherText(form, copy); });
  }

  // All that is kept but the copies of this composer's text: another
  // account's stay too.
  function copiesToLeave(form) {
    return keptCopies(composerCopyKey(form)).filter(function (copy) { return copy.body !== '' && (!isOfThisAccount(form, copy) || isAnotherText(form, copy)); });
  }

  function sameText(one, other) {
    return typeof one === 'string' && one.replace(/\r\n?/g, '\n').trim() === other.replace(/\r\n?/g, '\n').trim();
  }

  // Whether the copy was written on from the text that the site has filled this
  // composer with: its page sent that text before (data-composer-pages), was
  // opened with it, or went on from it in another composer (had).
  function isWrittenOnFrom(form, textarea, copy) {
    var page = form.querySelector('input[name="composer_page"]');
    var pages = page ? (page.getAttribute('data-composer-pages') || '').split(' ') : [];
    return Boolean(copy.page && pages.indexOf(copy.page) !== -1)
      || Boolean(copy.key && copy.key === requestKey(form) && (sameText(copy.from, textarea.defaultValue) || (copy.had && copy.had === composerField(form, 'composer_from'))));
  }

  // What stands in a composer beside its words, for the copy this browser
  // keeps: the fields that are filled in, by name, the chosen place as the
  // picker shows it, and how many files are attached, which can't be kept.
  function besideWords(form) {
    var fields = {};
    ['stream_title', 'stream_slug', 'stream_description', 'stream_seo_title', 'stream_robots', 'stream_scheduled_at', 'location_place_id', 'location_display_mode'].forEach(function (name) {
      var field = form.querySelector('[name="' + name + '"]');
      if (field && field.value !== '') { fields[name] = field.value; }
    });
    var chosen = form.querySelector('[data-place-selected]');
    var place = null;
    if (chosen && parseInt(fields.location_place_id, 10) > 0) {
      var part = function (name) { return chosen.getAttribute('data-place-' + name) || ''; };
      place = { id: parseInt(fields.location_place_id, 10), name: part('name'), area_label: part('area'), locality: part('locality'), region: part('region'), country: part('country') };
    } else {
      delete fields.location_display_mode;
    }
    var files = form.querySelector('[data-stream-file]');
    files = files ? Array.prototype.slice.call(files.files || []) : [];
    return { fields: fields, place: place, files: files.length, photos: files.length > 0 && files.every(function (file) { return /^image\//.test(file.type || ''); }) };
  }

  // What besideWords() found, but for files, as one text to compare it by.
  function besideAsText(beside) {
    return JSON.stringify(Object.keys(beside.fields).sort().map(function (name) { return [name, beside.fields[name]]; }));
  }

  // What the site can have beside the words of this form's text, as far as its
  // page knows: what the form had as it opened, and has each time it is sent.
  function siteBeside(form) {
    return JSON.parse(form.dataset.composerSiteBeside || '[]');
  }

  function noteSiteBeside(form) {
    form.dataset.composerSiteBeside = JSON.stringify(siteBeside(form).concat([besideAsText(besideWords(form))]));
  }

  // What comes back beside the words of copy, in a composer that the site has
  // filled with that text. It is what the copy has, where the copy's page knew
  // what the site has (siteBeside()). Otherwise another device has changed that
  // since: it stays, such as the time it is meant for, and the copy only adds
  // what it lacks.
  function besideOfBoth(form, copy) {
    var there = besideWords(form);
    if (!copy.beside || (copy.site || []).indexOf(besideAsText(there)) !== -1) {
      return copy.beside;
    }
    var fields = Object.assign({}, copy.beside.fields);
    if (there.place) { delete fields.location_display_mode; }
    return Object.assign({}, copy.beside, { fields: Object.assign(fields, there.fields), place: there.place || copy.beside.place });
  }

  // Keeps the composer's text in this browser, with the name of its page, the
  // key the site knows the form by, the text the composer opened with, which
  // text the site keeps of it (had, as composer_from says it), its account, and
  // what stands beside the words (besideWords()), here and with the site
  // (siteBeside()). unanswered says that no answer told what became of it: it
  // can be posted all the same.
  function keepComposerCopy(form, unanswered) {
    var body = form.querySelector('[data-stream-body]');
    var key = composerCopyKey(form);
    try {
      if (!key || !body || body.value.trim() === '') {
        return false;
      }
      var others = copiesToLeave(form);
      var before = ownComposerCopy(form);
      var copy = { body: body.value, savedAt: copyTime(others), key: requestKey(form), from: body.defaultValue, page: composerField(form, 'composer_page'), had: composerField(form, 'composer_from'), account: composerField(form, 'form_account'), beside: besideWords(form), site: siteBeside(form), unanswered: unanswered === true || Boolean(before && before.unanswered) };
      storeCopies(key, others.concat([copy]));
      form.dataset.composerCopy = copy.savedAt;
      return true;
    } catch (error) {
      return false;
    }
  }

  // Deletes this composer's own copy once its text is saved, or the site
  // keeps it. Another text the browser keeps stays for the next composer.
  function forgetComposerCopy(form) {
    var key = composerCopyKey(form);
    try {
      if (key) {
        storeCopies(key, copiesToLeave(form));
      }
    } catch (error) {}
    delete form.dataset.composerCopy;
  }

  // Whether the site has saved the copy's text, whose answer never came.
  // Resolves to null when it can't say.
  function wasSaved(form, copy) {
    var data = new FormData();
    [['csrf_token', shared.csrfToken(form)], ['composer_saved', copy.key || ''], ['stream_body', copy.body]].forEach(function (field) { data.append(field[0], field[1]); });
    return fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } }).then(function (response) {
      return response.json();
    }).then(function (answer) {
      return answer && typeof answer.saved === 'boolean' ? answer.saved : null;
    }).catch(function () {
      return null;
    });
  }

  // Forgets the copies whose text the site has saved after all, and then calls
  // done, at once where there is none to ask about.
  function forgetSavedCopies(form, done) {
    var key = composerCopyKey(form);
    var unsure = composerCopies(form).filter(function (copy) { return copy.unanswered === true && copy.key; });
    if (!unsure.length || !window.fetch) {
      done();
      return;
    }
    Promise.all(unsure.map(function (copy) { return wasSaved(form, copy); })).then(function (saved) {
      var is = function (copy, answer) { return unsure.some(function (other, index) { return saved[index] === answer && other.savedAt === copy.savedAt && other.body === copy.body; }); };
      try {
        storeCopies(key, keptCopies(key).filter(function (copy) { return !is(copy, true); }));
      } catch (error) {}
      done(function (copy) { return is(copy, null); });
    });
  }

  // Puts the text kept while the browser was signed out, or while the site
  // didn't answer, back in an empty composer, and says so beside a Discard
  // button. Where the site has filled the composer with the text that one was
  // written on from, it takes its place: it is what was written last. The site
  // can keep that text for the composer at another address too: this form then
  // goes on from it, so nothing older is left there once this one is posted or
  // discarded. A composer that holds another text says that one is kept.
  // unknown tells of a copy that the site couldn't say whether it is posted.
  // fill puts back what stood beside its words, and tells what to say of that.
  function restoreComposerCopy(form, textarea, fill, unknown) {
    var key = composerCopyKey(form);
    adoptEarlierCopy(key, 'bonumark-autosave:' + composerCopyName(form));
    if (!textarea) {
      return;
    }
    var empty = textarea.value.trim() === '';
    var copies = composerCopies(form);
    // A composer that the site filled with a kept text has that copy as its own.
    var own = copies.filter(function (copy) { return copy.body === textarea.value; }).pop();
    var later = own || empty ? null : copies.filter(function (copy) { return isWrittenOnFrom(form, textarea, copy); }).pop();
    if (own && !empty && own.beside && besideAsText(besideOfBoth(form, own)) !== besideAsText(besideWords(form))) {
      // The same words, with another title, place or time since.
      later = own;
    }
    if (own || later) {
      form.dataset.composerCopy = (own || later).savedAt;
    }
    if (later) {
      textarea.value = later.body;
      var had = fill(besideOfBoth(form, later));
      composerCopyLine(form, 'Restored what you wrote last, ' + keptWhen(later) + had.what + '. ' + isPosted(later, unknown) + had.also);
    }
    var others = otherComposerCopies(form);
    if (!others.length) {
      return;
    }
    if (empty) {
      var copy = others[0];
      textarea.value = copy.body;
      var came = fill(copy.beside);
      form.dataset.composerCopy = copy.savedAt;
      setComposerFields(form, 'composer_from', 'composer_from', copy.had || '');
      shareCopyKey(form, copy);
      composerCopyLine(form, 'Restored the text you were writing ' + keptWhen(copy) + came.what + '. ' + isPosted(copy, unknown) + came.also + (others.length > 1 ? ' Another one comes next.' : ''), function () {
        if (!window.confirm(discardQuestion)) {
          return false;
        }
        forgetComposerCopy(form);
        if (copy.had && copy.key === requestKey(form)) {
          discardKeptText(form);
          return false;
        }
        textarea.value = '';
        fill(null);
        setComposerFields(form, 'composer_from', 'composer_from', '');
        restoreComposerCopy(form, textarea, fill);
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        textarea.focus();
        return true;
      });
    } else if (!later) {
      composerCopyLine(form, 'This browser still keeps a text you wrote ' + (others[0].unanswered ? keptWhen(others[0]) : 'while you were signed out') + '. It comes back once this one is posted or discarded.');
    }
  }

  function isPosted(copy, unknown) {
    return unknown && unknown(copy) ? 'It may be posted already: look at your Stream and Drafts first.' : 'It has not been posted.';
  }

  // When the copy was kept, as the composer says it.
  function keptWhen(copy) {
    return copy.unanswered ? 'when this site did not answer' : 'when you were signed out';
  }

  // Discards the text of this form that the site keeps, as the button beside
  // one the site has put in a composer does: the page opens again without it.
  function discardKeptText(form) {
    var discard = document.createElement('form');
    discard.method = 'post';
    discard.action = form.action;
    discard.hidden = true;
    [['csrf_token', shared.csrfToken(form)], ['composer_discard', requestKey(form)]].concat(['form_account', 'return_to', 'composer_page', 'composer_from'].map(function (name) {
      return [name, composerField(form, name)];
    })).forEach(function (field) {
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = field[0];
      input.value = field[1];
      discard.appendChild(input);
    });
    document.body.appendChild(discard);
    discard.submit();
  }

  // What the composer says of a text this browser kept, in place of what it
  // said before: above it, or, with a Discard button, under it, as the site
  // says it of a text it keeps. discard says whether it was.
  function composerCopyLine(form, text, discard) {
    var composer = form.parentNode;
    composer.querySelectorAll('[data-composer-restored]').forEach(function (line) { line.remove(); });
    var line = document.createElement(discard ? 'div' : 'p');
    line.className = 'stream-compose-notice is-warning' + (discard ? ' stream-notice stream-notice-warning stream-compose-kept' : '');
    line.setAttribute('role', 'status');
    line.setAttribute('data-composer-restored', '');
    if (!discard) {
      line.textContent = text;
      form.insertBefore(line, form.firstChild);
      return;
    }
    var message = document.createElement('span');
    message.className = 'stream-compose-kept-message';
    message.textContent = text;
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'stream-compose-schedule-cancel stream-compose-discard';
    button.textContent = 'Discard';
    button.addEventListener('click', function () {
      if (discard()) { line.remove(); }
    });
    line.appendChild(message);
    line.appendChild(button);
    composer.insertBefore(line, form.nextSibling);
  }

  // The key the site knows this composer's form by. A text it keeps goes by
  // its form's key in every browser (bms_composer_kept()), so Discard names it
  // too, and so does a copy this browser keeps: tabs that show the same copy
  // send it by one key, and it is posted once.
  function requestKey(form) {
    return composerField(form, 'composer_request_key');
  }

  function composerField(form, name) {
    var field = form.querySelector('input[name="' + name + '"]');
    return field ? field.value : '';
  }

  // Sets a hidden field of the composer's form and of its Discard form.
  function setComposerFields(form, name, discardName, value) {
    var composer = form.closest('.stream-compose');
    [form.querySelector('input[name="' + name + '"]'), composer ? composer.querySelector('[data-stream-discard-form] input[name="' + discardName + '"]') : null].forEach(function (field) {
      if (field) { field.value = value; }
    });
  }

  function useRequestKey(form, key) {
    if (!key) {
      return;
    }
    setComposerFields(form, 'composer_request_key', 'composer_discard', key);
    var copyKey = composerCopyKey(form);
    var own = ownComposerCopy(form);
    if (own && own.key !== key) {
      try {
        storeCopies(copyKey, keptCopies(copyKey).map(function (copy) {
          if (copy.savedAt === own.savedAt) { copy.key = key; }
          return copy;
        }));
      } catch (error) {}
    }
  }

  // The key that every tab with this copy sends it by: the copy's own, while
  // the site knows it, or a new one, which the copy keeps for the others.
  function shareCopyKey(form, copy) {
    askComposer(form, copy.key || '').then(function (answer) {
      if (answer && answer.key && form.dataset.composerCopy === copy.savedAt && form.dataset.composerSubmitting === undefined) {
        useRequestKey(form, answer.key);
      }
    });
  }

  // Asks the composer endpoint for the composer as it opens now, for a form
  // that has key. Resolves to its form token and its request key, which is
  // key while the site knows it; to signedOut when the browser is signed out;
  // to what to say (shared.ofAnotherAccount()) when another account is signed
  // in; and to null when it can't be told. Only the token and the key are read,
  // so it asks with renew=1: shared text and notices stay for a composer that
  // is shown.
  function askComposer(form, key) {
    var endpoint = coreEndpoint(form.getAttribute('data-stream-composer-endpoint'), ['admin/stream-composer.php']);
    var returnTo = form.querySelector('input[name="return_to"]');
    if (!endpoint || !window.fetch || !window.DOMParser) {
      return Promise.resolve(null);
    }
    var account = composerField(form, 'form_account');
    var url = endpoint + (endpoint.indexOf('?') === -1 ? '?' : '&') + 'renew=1' + (key ? '&key=' + encodeURIComponent(key) : '') + (account ? '&form_account=' + encodeURIComponent(account) : '') + '&return_to=' + encodeURIComponent(returnTo && returnTo.value ? returnTo.value : '/');
    return fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (response) {
      if (response.status === 204 || shared.isSignInPage(response)) {
        return { signedOut: true };
      }
      if (!response.ok) {
        return shared.ofAnotherAccount(response);
      }
      return response.text().then(function (html) {
        var opened = new window.DOMParser().parseFromString(html, 'text/html').querySelector('[data-stream-form]');
        return opened ? { token: shared.csrfToken(opened), key: requestKey(opened) } : null;
      });
    }).catch(function () {
      return null;
    });
  }

  // Resolves to 'signed-out' when the browser is signed out; to 'renewed' when
  // the browser has been signed in again since this page opened, by a
  // remembered device or in another tab, with the new sign-in's form token
  // given to every form on the page and the form's request key replaced,
  // unless the site knows it still; to what to say when that was another
  // account; and to '' otherwise.
  function renewComposer(form) {
    var own = ownComposerCopy(form);
    return askComposer(form, own && own.key ? own.key : requestKey(form)).then(function (answer) {
      if (!answer) {
        return '';
      }
      if (answer.signedOut) {
        return 'signed-out';
      }
      if (answer.message) {
        return answer;
      }
      if (answer.token === '' || answer.token === shared.csrfToken(form)) {
        return '';
      }
      shared.useToken(answer.token);
      useRequestKey(form, answer.key);
      return 'renewed';
    });
  }

  // Sends the composer. Resolves to the response and the server's answer, or
  // null for an answer that is not the composer's: the sign-in page, a
  // refused form token, or an error page.
  function sendComposer(form) {
    return fetch(form.getAttribute('action'), {
      method: 'POST', body: new FormData(form), credentials: 'same-origin', cache: 'no-store',
      headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (response) {
      return response.json().then(function (result) {
        return { response: response, result: result };
      }, function () {
        return { response: response, result: null };
      });
    });
  }

  // The composer's own line for what went wrong.
  function composerNotice(form, text) {
    var notice = form.querySelector('[data-composer-error]');
    if (!notice) {
      notice = document.createElement('p');
      notice.setAttribute('data-composer-error', '');
      notice.setAttribute('role', 'alert');
      notice.className = 'stream-compose-notice is-error';
      form.appendChild(notice);
    }
    notice.textContent = text;
    return notice;
  }

  function fileSize(bytes) {
    return Math.max(0.1, Math.round(bytes / 104857.6) / 10) + ' MB';
  }

  // What to say of files that together pass what the server takes in one
  // request, limit bytes (0 for no limit), or ''. The other fields and the
  // request's own lines need some of it too.
  function filesTooLarge(files, limit) {
    var total = files.reduce(function (sum, file) { return sum + (file.size || 0); }, 0);
    if (!limit || total + 65536 <= limit) {
      return '';
    }
    var names = files.map(function (file) { return file.name + ' (' + fileSize(file.size || 0) + ')'; }).join(', ');
    return files.length > 1
      ? 'These files are too large together: ' + names + '. This site takes ' + fileSize(limit) + ' in one post. Remove one or more, or post them separately.'
      : names + ' is too large. This site takes ' + fileSize(limit) + ' in one post.';
  }

  function submitComposer(form, button, readyLabel) {
    var notice = composerNotice(form, '');
    // A copy this browser keeps of this text has what is sent now: should the
    // answer be lost, it isn't older than what the site has.
    var own = ownComposerCopy(form);
    if (own && own.body !== form.querySelector('[data-stream-body]').value) { keepComposerCopy(form); }
    noteSiteBeside(form);
    // Whether an answer says what became of the text.
    var told = false;
    return sendComposer(form).then(function (answer) {
      if (answer.result !== null) {
        return answer;
      }
      // When the browser has been signed in again since this page opened,
      // the composer is sent once more with the new sign-in's token. While
      // the browser is signed out, the text stays here and in this browser.
      return renewComposer(form).then(function (state) {
        if (state === 'renewed') {
          return sendComposer(form);
        }
        if (state.message) {
          told = true;
          throw new Error(state.message);
        }
        if (state === 'signed-out') {
          told = true;
          var signedOut = new Error('You are signed out, so this was not posted. Your text and attachments are still here' + (keepComposerCopy(form) ? ', and this browser keeps your text' : '') + '. Sign in again in another tab, then try again.');
          signedOut.composerNotice = true;
          throw signedOut;
        }
        return answer;
      });
    }).then(function (answer) {
      var response = answer.response;
      var result = answer.result;
      if (result === null) {
        var failed = new Error(connectionFailed);
        failed.composerNotice = true;
        throw failed;
      }
      told = !!result && (result.ok === true || typeof result.kept === 'boolean' || response.status < 500);
      if (!response.ok || !result || result.ok !== true) {
        // What this page has goes by another key from here on, when the text
        // it opened with was posted or discarded elsewhere. Once the site
        // keeps it, this browser needn't.
        useRequestKey(form, result && typeof result.request_key === 'string' ? result.request_key : '');
        if (result && typeof result.from === 'string') {
          // What the page sent stands for what it has now, not what it was opened with.
          setComposerFields(form, 'composer_from', 'composer_from', result.from);
        }
        if (result && result.kept === true) {
          forgetComposerCopy(form);
          form.parentNode.querySelectorAll('[data-composer-restored]').forEach(function (line) { line.remove(); });
        }
        throw new Error(result && result.message ? result.message : 'The post could not be saved. Your text is preserved.');
      }
      if (!result.redirect) { throw new Error('The save result could not be confirmed. Check your Stream and Drafts before starting another post.'); }
      forgetComposerCopy(form);
      window.location.href = result.redirect;
    }).catch(function (error) {
      // Where the site can't have kept the text, or didn't say, this browser does.
      notice.textContent = (error && (error.composerNotice || (error.name !== 'SyntaxError' && error.name !== 'TypeError')) && error.message ? error.message : connectionFailed)
        + (!told && keepComposerCopy(form, true) ? ' This browser keeps your text too, until it is posted.' : '');
    }).finally(function () {
      form.dataset.composerSubmitting = '0';
      if (button) { button.disabled = false; button.textContent = readyLabel; button.classList.remove('is-busy'); }
    });
  }

  var discardQuestion = 'Discard this text? It can’t be brought back.';

  // Discard, beside a text the composer brought back. It asks first: the
  // text is gone then, from this browser too.
  function setupDiscards(scope) {
    scope.querySelectorAll('[data-stream-discard-form]').forEach(function (discard) {
      if (discard.dataset.discardInitialized === '1' || insideUserContent(discard)) {
        return;
      }
      discard.dataset.discardInitialized = '1';
      discard.addEventListener('submit', function (event) {
        if (!window.confirm(discardQuestion)) {
          event.preventDefault();
          return;
        }
        var composer = discard.closest('.stream-compose');
        composer = composer ? composer.querySelector('[data-stream-form]') : null;
        if (composer) {
          forgetComposerCopy(composer);
        }
      });
    });
  }

  function setupComposer(root) {
    var scope = root || document;
    setupDiscards(scope);
    var forms = scope.querySelectorAll('[data-stream-form]');

    forms.forEach(function (form) {
      if (form.dataset.streamInitialized === '1' || insideUserContent(form)) {
        return;
      }
      form.dataset.streamInitialized = '1';
      setupPlacesWhenOpened(form);

      var input = form.querySelector('[data-stream-file]');
      var preview = form.querySelector('[data-stream-preview]');
      var textarea = form.querySelector('[data-stream-body]');
      var submit = form.querySelector('[data-stream-submit]');
      var submitButtons = form.querySelectorAll('[data-stream-action]');
      var scheduleToggle = form.querySelector('[data-stream-schedule-toggle]');
      var schedulePanel = form.querySelector('[data-stream-schedule-panel]');
      var scheduleInput = form.querySelector('[data-stream-scheduled-at]');
      var scheduleCancel = form.querySelector('[data-stream-schedule-cancel]');
      var submitActionInput = form.querySelector('[data-stream-submit-action]');
      var scheduleEnabledInput = form.querySelector('[data-stream-schedule-enabled]');
      var scheduledRunnerUrl = coreEndpoint(form.getAttribute('data-stream-scheduled-runner-url'), ['admin/scheduled-runner.php']);
      var linkPreview = form.querySelector('[data-link-preview]');
      var linkPreviewEnabled = form.querySelector('[data-link-preview-enabled]');
      var linkPreviewFields = form.querySelectorAll('[data-link-preview-field]');
      var linkPreviewEndpoint = linkPreview ? coreEndpoint(linkPreview.getAttribute('data-link-preview-endpoint'), ['admin/link-preview.php']) : '';
      var linkPreviewTimer = null;
      // The address of the card that is there, as firstUrl() finds it, or of
      // the one that was removed; the address whose card is on its way; and
      // the cards this composer has had, by address.
      var linkPreviewLastUrl = '';
      var linkPreviewAskedUrl = '';
      var linkPreviewCards = {};
      var linkPreviewRemovedUrl = '';
      var linkPreviewRequestId = 0;
      var moreMenu = form.querySelector('[data-stream-more-menu]');
      var advancedToggle = form.querySelector('[data-stream-advanced-toggle]');
      var advancedPanel = form.querySelector('[data-stream-advanced-panel]');
      var advancedClose = form.querySelector('[data-stream-advanced-close]');

      function setAdvancedOpen(isOpen, shouldFocus) {
        if (!advancedPanel) {
          return;
        }
        advancedPanel.hidden = !isOpen;
        form.classList.toggle('has-advanced-options', isOpen);
        if (advancedToggle) {
          advancedToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        }
        if (moreMenu) {
          moreMenu.open = false;
        }
        if (shouldFocus) {
          if (isOpen) {
            var firstField = advancedPanel.querySelector('input, textarea, select');
            if (firstField) {
              firstField.focus();
            }
          } else if (textarea) {
            textarea.focus();
          }
        }
      }

      if (advancedToggle && advancedPanel) {
        advancedToggle.addEventListener('click', function (event) {
          event.preventDefault();
          setAdvancedOpen(advancedPanel.hidden, true);
        });
      }

      if (advancedClose && advancedPanel) {
        advancedClose.addEventListener('click', function (event) {
          event.preventDefault();
          setAdvancedOpen(false, true);
        });
      }

      document.addEventListener('click', function (event) {
        if (moreMenu && moreMenu.open && !moreMenu.contains(event.target)) {
          moreMenu.open = false;
        }
      });

      form.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
          if (moreMenu && moreMenu.open) {
            moreMenu.open = false;
            var moreSummary = moreMenu.querySelector('summary');
            if (moreSummary) {
              moreSummary.focus();
            }
            return;
          }
          if (advancedPanel && !advancedPanel.hidden) {
            setAdvancedOpen(false, true);
          }
        }
      });

      function autoGrow() {
        if (!textarea) {
          return;
        }
        textarea.style.height = 'auto';
        textarea.style.height = Math.min(textarea.scrollHeight, 260) + 'px';
      }

      var selectedFiles = [];
      var previewObjectUrls = [];
      var uploadLimit = input ? parseInt(input.getAttribute('data-stream-max-bytes') || '0', 10) || 0 : 0;

      function revokePreviewObjectUrls() {
        if (!window.URL || !window.URL.revokeObjectURL) {
          previewObjectUrls = [];
          return;
        }
        previewObjectUrls.forEach(function (objectUrl) {
          window.URL.revokeObjectURL(objectUrl);
        });
        previewObjectUrls = [];
      }

      function typeLabel(file) {
        var type = file && file.type ? file.type : '';
        if (type.indexOf('image/') === 0) {
          return 'Photo';
        }
        if (type.indexOf('video/') === 0) {
          return 'Video attachment';
        }
        if (type.indexOf('audio/') === 0) {
          return 'Audio attachment';
        }
        return 'Document attachment';
      }

      function syncInputFiles() {
        if (!input || typeof DataTransfer === 'undefined') {
          return false;
        }
        var transfer = new DataTransfer();
        selectedFiles.forEach(function (file) {
          transfer.items.add(file);
        });
        input.files = transfer.files;
        return true;
      }

      function previewMessage(message, isError) {
        revokePreviewObjectUrls();
        if (!preview) {
          return;
        }
        preview.innerHTML = '';
        var note = document.createElement('p');
        note.className = 'stream-compose-preview-message';
        note.textContent = message;
        preview.appendChild(note);
        preview.hidden = false;
        preview.classList.add('is-visible');
        preview.classList.toggle('has-error', !!isError);
      }

      function removeSelectedFile(index) {
        selectedFiles.splice(index, 1);
        if (!syncInputFiles()) {
          selectedFiles = [];
          if (input) input.value = '';
        }
        renderSelectedFiles();
      }

      function moveSelectedFile(index, direction) {
        var target = index + direction;
        if (target < 0 || target >= selectedFiles.length) {
          return;
        }
        var moved = selectedFiles.splice(index, 1)[0];
        selectedFiles.splice(target, 0, moved);
        syncInputFiles();
        renderSelectedFiles();
      }

      function buildPreviewNode(file, index) {
        var wrapper = document.createElement('div');
        wrapper.className = 'stream-compose-preview-item';

        if (file && file.type && file.type.indexOf('image/') === 0 && window.URL && window.URL.createObjectURL) {
          var thumb = document.createElement('div');
          thumb.className = 'stream-compose-preview-thumb';
          var img = document.createElement('img');
          img.alt = '';
          var objectUrl = window.URL.createObjectURL(file);
          previewObjectUrls.push(objectUrl);
          img.src = objectUrl;
          thumb.appendChild(img);
          wrapper.appendChild(thumb);
        } else {
          var icon = document.createElement('div');
          icon.className = 'stream-compose-preview-icon';
          icon.setAttribute('aria-hidden', 'true');
          icon.textContent = '📎';
          wrapper.appendChild(icon);
        }

        var metaWrap = document.createElement('div');
        metaWrap.className = 'stream-compose-preview-meta';
        var name = document.createElement('div');
        name.className = 'stream-compose-preview-name';
        name.textContent = file && file.name ? file.name : 'Attached media';
        metaWrap.appendChild(name);
        var meta = document.createElement('div');
        meta.className = 'stream-compose-preview-type';
        meta.textContent = typeLabel(file) + (selectedFiles.length > 1 ? ' ' + (index + 1) + ' of ' + selectedFiles.length : '');
        metaWrap.appendChild(meta);

        var actions = document.createElement('div');
        actions.className = 'stream-compose-preview-actions';
        if (selectedFiles.length > 1) {
          var left = document.createElement('button');
          left.type = 'button';
          left.className = 'stream-compose-preview-move';
          left.textContent = '←';
          left.disabled = index === 0;
          left.setAttribute('aria-label', 'Move photo left');
          left.addEventListener('click', function (event) {
            event.preventDefault();
            moveSelectedFile(index, -1);
          });
          actions.appendChild(left);

          var right = document.createElement('button');
          right.type = 'button';
          right.className = 'stream-compose-preview-move';
          right.textContent = '→';
          right.disabled = index === selectedFiles.length - 1;
          right.setAttribute('aria-label', 'Move photo right');
          right.addEventListener('click', function (event) {
            event.preventDefault();
            moveSelectedFile(index, 1);
          });
          actions.appendChild(right);
        }

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'stream-compose-preview-remove';
        remove.textContent = 'Remove';
        remove.setAttribute('aria-label', 'Remove ' + (file && file.name ? file.name : 'attachment'));
        remove.addEventListener('click', function (event) {
          event.preventDefault();
          event.stopPropagation();
          removeSelectedFile(index);
          if (input) input.focus();
        });
        actions.appendChild(remove);
        metaWrap.appendChild(actions);
        wrapper.appendChild(metaWrap);
        return wrapper;
      }

      var saidTooLarge = false;

      function renderSelectedFiles() {
        revokePreviewObjectUrls();
        var tooLarge = filesTooLarge(selectedFiles, uploadLimit);
        if (tooLarge || saidTooLarge) {
          composerNotice(form, tooLarge);
        }
        saidTooLarge = tooLarge !== '';
        if (!preview) {
          return;
        }
        preview.innerHTML = '';
        preview.classList.remove('has-error');
        if (!selectedFiles.length) {
          preview.classList.remove('is-visible');
          return;
        }
        var wrapper = document.createElement('div');
        wrapper.className = 'stream-compose-preview-inner' + (selectedFiles.length > 1 ? ' is-gallery' : '');
        selectedFiles.forEach(function (file, index) {
          wrapper.appendChild(buildPreviewNode(file, index));
        });
        preview.appendChild(wrapper);
        preview.hidden = false;
        preview.classList.add('is-visible');
      }

      function setSelectedFiles(files) {
        var maxFiles = input ? parseInt(input.getAttribute('data-stream-max-files') || '4', 10) : 4;
        maxFiles = Math.max(1, Math.min(4, isNaN(maxFiles) ? 4 : maxFiles));
        var next = Array.prototype.slice.call(files || []);
        if (next.length > maxFiles) {
          selectedFiles = [];
          if (input) input.value = '';
          previewMessage('Choose no more than ' + maxFiles + ' photos.', true);
          return;
        }
        if (next.length > 1 && next.some(function (file) { return !file.type || file.type.indexOf('image/') !== 0; })) {
          selectedFiles = [];
          if (input) input.value = '';
          previewMessage('Multiple attachments must all be photos. Choose one file for audio, video, or documents.', true);
          return;
        }
        selectedFiles = next;
        syncInputFiles();
        renderSelectedFiles();
      }

      // url, which starts at start in text, without the marks that close bold
      // or italics around it, as in **see https://example.com/a**: marks that
      // open before it in its paragraph, at its end or before a letter outside
      // ASCII. Of several underscores the last close, as in Foo_-_Bar_, and
      // of asterisks those that leave the ones after them in pairs. Where the
      // next ones after it close, those in it are its own, as in
      // *see https://example.com/* now*.
      // bms_link_preview_without_marks() reads the same.
      function withoutMarks(text, start, url) {
        if (!/[*_]/.test(url)) {
          return url;
        }
        // Marks in code, and underscores inside a word, are text.
        function plain(part) {
          return part.replace(/(`[^`]*`)|([\p{L}\p{N}]\p{M}*)(_+)(?=[\p{L}\p{N}])/gu, function (whole, code, letter, marks) {
            return code ? 'x'.repeat(code.length) : letter + 'x'.repeat(marks.length);
          });
        }
        var rest = plain(text.slice(start + url.length).split(/\n[ \t\r]*\n/)[0]);
        var before = plain(text.slice(0, start).split(/\n[ \t\r]*\n/).pop());
        before = before.replace(/\*\*([^*]+)\*\*/g, '$1').replace(/__([^_]+)__/g, '$1')
          .replace(/(^|[^*])\*([^*]+)\*(?!\*)/g, '$1$2').replace(/(^|[^_])_([^_]+)_(?!_)/g, '$1$2');
        // 1 for italics, 2 for bold and 3 for both, by their mark.
        var open = { '*': 0, '_': 0 };
        before.replace(/\*+|_+/g, function (marks, offset) {
          if (!/[A-Za-z0-9@#\/\\=]/.test(before.charAt(offset - 1)) && !/\s/.test(before.charAt(offset + marks.length))) {
            open[marks.charAt(0)] |= Math.min(marks.length, 3);
          }
          return marks;
        });
        function closesLater(mark, bold) {
          var marks = mark === '*' ? /\*+/g : /_+/g;
          for (var next = marks.exec(rest); next; next = marks.exec(rest)) {
            var last = rest.charAt(next.index - 1);
            if ((bold || next[0].length === 1) && last !== '/' && last !== '=') {
              return (!bold || next[0].length > 1) && /\S/.test(last) && !/[A-Za-z0-9]/.test(rest.charAt(next.index + next[0].length));
            }
          }
          return false;
        }
        var marks = /\*+|_+/g;
        var held = plain(url);
        var ends = { '*': url.length, '_': url.length };
        for (var run = marks.exec(held); run; run = marks.exec(held)) {
          var mark = run[0].charAt(0);
          var length = run[0].length;
          var closing = open[mark] === 3 && length < 3 ? 2 : open[mark];
          var after = held.slice(run.index + length).replace(/^[.,;:!?)\]}'~|*_-]+/, '');
          if (closing === 0 || length < closing || run.index < 9) {
            continue;
          }
          if (/^https?:\/\//i.test(after)) {
            return url.slice(0, run.index);
          }
          if ((after !== '' && !/^[^\x00-\x7F]/.test(after)) || closesLater(mark, closing > 1)) {
            continue;
          }
          var pairs = (held.slice(run.index + length).match(/\*+/g) || []).filter(function (other) { return other.length >= closing; }).length % 2 === 0;
          if (mark === '_' || (pairs && ends[mark] === url.length)) {
            ends[mark] = run.index + (after === '' ? length - closing : 0);
          }
        }
        return url.slice(0, Math.min(ends['*'], ends['_']));
      }

      // The first address in the text, as bms_link_preview_first_url() finds
      // it: a bracket belongs to it while its pair does, as in
      // /wiki/Bit_(horse), and an apostrophe inside it does too. Punctuation
      // after it does not, nor do the marks of bold or italics around it.
      function firstUrl(text) {
        text = String(text || '');
        var match = text.match(/\bhttps?:\/\/[^\s<>"]+/i);
        if (!match) {
          return '';
        }
        var url = match[0];
        var pairs = { '(': ')', '[': ']', '{': '}' };
        var open = [];
        var end = 0;
        for (; end < url.length; end += 1) {
          var character = url.charAt(end);
          if (pairs[character]) {
            open.push([end, pairs[character]]);
          } else if (character === ')' || character === ']' || character === '}') {
            if (!open.length || open[open.length - 1][1] !== character) {
              break;
            }
            open.pop();
          }
        }
        return withoutMarks(text, match.index, url.slice(0, open.length ? open[0][0] : end)).replace(/[.,;:!?']+$/, '');
      }

      function setLinkPreviewFields(previewData, enabled) {
        if (linkPreviewEnabled) {
          linkPreviewEnabled.value = enabled ? '1' : '0';
        }
        var data = previewData || {};
        linkPreviewFields.forEach(function (field) {
          var key = field.getAttribute('data-link-preview-field') || '';
          field.value = enabled ? String(data[key] || '') : '';
        });
      }

      function clearLinkPreview(rememberUrl) {
        if (linkPreview) {
          linkPreview.innerHTML = '';
          linkPreview.hidden = true;
          linkPreview.classList.remove('is-visible', 'is-loading', 'has-error');
        }
        setLinkPreviewFields({}, false);
        if (rememberUrl && linkPreviewLastUrl) {
          linkPreviewRemovedUrl = linkPreviewLastUrl;
        }
      }

      function buildLinkPreviewNode(data) {
        var wrapper = document.createElement('div');
        wrapper.className = 'stream-compose-link-preview-inner';

        var dismiss = document.createElement('button');
        dismiss.type = 'button';
        dismiss.className = 'stream-compose-link-preview-dismiss';
        dismiss.textContent = '×';
        dismiss.setAttribute('aria-label', 'Remove link preview and post as a plain link');
        dismiss.setAttribute('title', 'Post as link only');
        dismiss.addEventListener('click', function (event) {
          event.preventDefault();
          event.stopPropagation();
          clearLinkPreview(true);
          if (textarea) {
            textarea.focus();
          }
        });
        wrapper.appendChild(dismiss);

        if (data.image) {
          wrapper.classList.add('has-image');
          var media = document.createElement('div');
          media.className = 'stream-compose-link-preview-image';
          var img = document.createElement('img');
          img.alt = '';
          img.src = data.image;
          img.addEventListener('error', function () {
            media.remove();
            wrapper.classList.remove('has-image');
            wrapper.classList.add('no-image');
          });
          media.appendChild(img);
          wrapper.appendChild(media);
        } else {
          wrapper.classList.add('no-image');
        }

        var body = document.createElement('div');
        body.className = 'stream-compose-link-preview-body';

        if (data.site_name) {
          var site = document.createElement('div');
          site.className = 'stream-compose-link-preview-site';
          site.textContent = data.site_name;
          body.appendChild(site);
        }

        var title = document.createElement('div');
        title.className = 'stream-compose-link-preview-title';
        title.textContent = data.title || data.url || 'Link preview';
        body.appendChild(title);

        if (data.description) {
          var description = document.createElement('div');
          description.className = 'stream-compose-link-preview-description';
          description.textContent = data.description;
          body.appendChild(description);
        }

        wrapper.appendChild(body);
        return wrapper;
      }

      function showLinkPreview(data, url) {
        if (!linkPreview || !data || !data.url) {
          return;
        }
        linkPreviewCards[url] = data;
        linkPreview.innerHTML = '';
        linkPreview.appendChild(buildLinkPreviewNode(data));
        linkPreview.hidden = false;
        linkPreview.classList.add('is-visible');
        linkPreview.classList.remove('is-loading', 'has-error');
        linkPreviewLastUrl = url;
        setLinkPreviewFields(data, true);
      }

      // A card is for the first address in the text, or it doesn't go out.
      // Each change of the text sees to it (scheduleLinkPreview()), and this
      // does once more as the text is sent.
      function dropCardOfAnotherUrl() {
        var url = textarea ? firstUrl(textarea.value) : '';
        if (linkPreviewEnabled && linkPreviewEnabled.value === '1' && (!url || (url !== linkPreviewLastUrl && url !== linkPreviewFieldUrl()))) {
          linkPreviewLastUrl = '';
          clearLinkPreview(false);
        }
      }

      function linkPreviewFieldUrl() {
        var field = form.querySelector('[data-link-preview-field="url"]');
        return field ? field.value : '';
      }

      function fetchLinkPreview(url) {
        if (!linkPreview || !linkPreviewEndpoint || typeof fetch !== 'function') {
          return;
        }
        if (!url || url === linkPreviewRemovedUrl || url === linkPreviewLastUrl) {
          return;
        }
        var token = shared.csrfToken(form);
        var body = new URLSearchParams();
        body.set('url', url);
        if (token) {
          body.set('csrf_token', token);
        }
        var requestId = ++linkPreviewRequestId;
        linkPreviewAskedUrl = url;
        linkPreview.hidden = false;
        linkPreview.innerHTML = '<div class="stream-compose-link-preview-loading">Loading link preview…</div>';
        linkPreview.classList.add('is-visible', 'is-loading');
        linkPreview.classList.remove('has-error');
        fetch(linkPreviewEndpoint, {
          method: 'POST',
          credentials: 'same-origin',
          cache: 'no-store',
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: body.toString()
        }).then(function (response) {
          return response.json().then(function (json) {
            if (!response.ok || !json || json.ok !== true) {
              throw new Error(json && json.message ? json.message : 'Preview unavailable.');
            }
            return json.preview || null;
          });
        }).then(function (previewData) {
          if (requestId !== linkPreviewRequestId) {
            return;
          }
          linkPreviewAskedUrl = '';
          showLinkPreview(previewData, url);
        }).catch(function () {
          if (requestId !== linkPreviewRequestId) {
            return;
          }
          linkPreviewAskedUrl = '';
          clearLinkPreview(false);
        });
      }

      function scheduleLinkPreview() {
        if (!textarea || !linkPreview) {
          return;
        }
        var url = firstUrl(textarea.value);
        // One that waits is for the text as it was a moment ago, as before the
        // second mark of the ** that closes bold.
        if (linkPreviewTimer) {
          window.clearTimeout(linkPreviewTimer);
          linkPreviewTimer = null;
        }
        if (!url) {
          // A card that is still being fetched is for a text that is gone.
          linkPreviewRequestId += 1;
          linkPreviewAskedUrl = '';
          linkPreviewLastUrl = '';
          linkPreviewRemovedUrl = '';
          clearLinkPreview(false);
          return;
        }
        if (url === linkPreviewRemovedUrl && url !== linkPreviewLastUrl) {
          // Back at the address whose card was removed, from another one.
          linkPreviewRequestId += 1;
          linkPreviewAskedUrl = '';
          linkPreviewLastUrl = url;
          clearLinkPreview(false);
        }
        if (url === linkPreviewRemovedUrl || url === linkPreviewLastUrl) {
          return;
        }
        if (url !== linkPreviewAskedUrl) {
          // The card that is there, or on its way, is for an address that is
          // no longer the first one in the text.
          linkPreviewRequestId += 1;
          linkPreviewAskedUrl = '';
          linkPreviewLastUrl = '';
          clearLinkPreview(false);
          if (Object.prototype.hasOwnProperty.call(linkPreviewCards, url)) {
            showLinkPreview(linkPreviewCards[url], url);
            return;
          }
        }
        linkPreviewTimer = window.setTimeout(function () {
          fetchLinkPreview(url);
        }, 550);
      }

      function scheduleSubmitLabel(isScheduling) {
        if (!submit) {
          return;
        }
        var readyLabel = isScheduling
          ? (submit.getAttribute('data-schedule-label') || 'Schedule')
          : (submit.getAttribute('data-publish-label') || submit.getAttribute('data-ready-label') || 'Post');
        var busyLabel = isScheduling
          ? (submit.getAttribute('data-schedule-busy-label') || 'Scheduling...')
          : (submit.getAttribute('data-publish-busy-label') || submit.getAttribute('data-busy-label') || 'Posting...');
        if (submitActionInput) {
          submitActionInput.value = isScheduling ? 'schedule' : 'publish';
        }
        if (scheduleEnabledInput) {
          scheduleEnabledInput.value = isScheduling ? '1' : '0';
        }
        submit.textContent = readyLabel;
        submit.setAttribute('data-ready-label', readyLabel);
        submit.setAttribute('data-busy-label', busyLabel);
      }

      function setScheduleActive(isActive, shouldFocus) {
        form.classList.toggle('is-scheduling', isActive);
        if (schedulePanel) {
          schedulePanel.hidden = !isActive;
        }
        if (scheduleToggle) {
          scheduleToggle.classList.toggle('is-active', isActive);
          scheduleToggle.setAttribute('aria-expanded', isActive ? 'true' : 'false');
          scheduleToggle.setAttribute('aria-label', isActive ? 'Cancel scheduling' : 'Schedule post');
          scheduleToggle.setAttribute('title', isActive ? 'Cancel scheduling' : 'Schedule post');
        }
        if (scheduleInput) {
          if (isActive) {
            scheduleInput.setAttribute('required', 'required');
          } else {
            scheduleInput.removeAttribute('required');
            scheduleInput.value = '';
          }
        }
        scheduleSubmitLabel(isActive);
        if (isActive && shouldFocus && scheduleInput) {
          scheduleInput.focus();
        } else if (!isActive && shouldFocus && textarea) {
          textarea.focus();
        }
      }

      // Puts back what stood beside the words of a kept copy, or takes it out
      // again (null). A time that has passed comes back empty, and the text
      // waits for another one. An earlier version's copy says nothing of it,
      // and changes nothing. Returns what the composer says: what came back,
      // and what could not.
      function fillBeside(beside) {
        if (beside === undefined) {
          return { what: '', also: '' };
        }
        var fields = beside ? beside.fields || {} : {};
        var also = '';
        var advanced = ['stream_slug', 'stream_description', 'stream_seo_title', 'stream_robots'];
        ['stream_title'].concat(advanced).forEach(function (name) {
          var field = form.querySelector('[name="' + name + '"]');
          if (field) { field.value = fields[name] || ''; }
        });
        var time = scheduleInput ? fields.stream_scheduled_at || '' : '';
        var passed = time !== '' && time <= (scheduleInput.getAttribute('data-stream-now') || '');
        setScheduleActive(time !== '', false);
        if (time !== '' && !passed) {
          scheduleInput.value = time;
        } else if (passed) {
          also += ' The time you had chosen, ' + new Date(time).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) + ', has passed. Choose another one, or cancel the schedule to post it now.';
        }
        var place = beside ? beside.place : null;
        if (place || composerField(form, 'location_place_id') !== '') {
          loadPlaces(form).then(function (places) { places.choose(form, place, fields.location_display_mode || ''); }).catch(function () {
            if (place) { composerNotice(form, 'The place of this text, ' + place.name + ', could not be brought back. Choose it again before you post.'); }
          });
        }
        if (beside && beside.files > 0) {
          also += ' ' + (beside.files > 1 ? 'Its ' + beside.files + (beside.photos ? ' photos' : ' files') : 'Its ' + (beside.photos ? 'photo' : 'file')) + ' could not be kept. Attach ' + (beside.files > 1 ? 'them' : 'it') + ' again.';
        }
        var what = [fields.stream_title ? 'title' : '', place ? 'place' : '', time !== '' && !passed ? 'time' : '', advanced.some(function (name) { return fields[name]; }) ? 'advanced options' : ''].filter(Boolean);
        var last = what.pop();
        return { what: last ? ', with its ' + (what.length ? what.join(', ') + ' and ' : '') + last : '', also: also };
      }

      if (scheduleToggle && schedulePanel) {
        scheduleToggle.addEventListener('click', function (event) {
          event.preventDefault();
          setScheduleActive(!form.classList.contains('is-scheduling'), true);
        });
      }

      if (scheduleCancel) {
        scheduleCancel.addEventListener('click', function (event) {
          event.preventDefault();
          setScheduleActive(false, true);
        });
      }

      setScheduleActive(!!(scheduleInput && scheduleInput.value), false);
      shared.startHeartbeat(scheduledRunnerUrl, function () {
        return shared.csrfToken(form);
      });

      if (linkPreviewEnabled && linkPreviewEnabled.value === '1') {
        // The card that came back with a text that wasn't posted.
        var recoveredCard = {};
        linkPreviewFields.forEach(function (field) { recoveredCard[field.getAttribute('data-link-preview-field') || ''] = field.value; });
        linkPreviewCards[recoveredCard.url] = recoveredCard;
      }

      if (textarea) {
        noteSiteBeside(form);
        forgetSavedCopies(form, function (unknown) {
          restoreComposerCopy(form, textarea, fillBeside, unknown);
          // Once the site has answered; what is here before that is seen to below.
          if (unknown) {
            autoGrow();
            scheduleLinkPreview();
          }
        });
        // Another tab has restored the copy of this one, and goes by its key.
        window.addEventListener('storage', function (event) {
          var own = event.key === composerCopyKey(form) ? ownComposerCopy(form) : null;
          if (own && own.key && form.dataset.composerSubmitting !== '1') {
            useRequestKey(form, own.key);
          }
        });
        textarea.addEventListener('input', function () {
          autoGrow();
          scheduleLinkPreview();
          if (textarea.value.trim() === '') {
            forgetComposerCopy(form);
          }
        });
        autoGrow();
        scheduleLinkPreview();
      }

      if (submitButtons.length) {
        form.addEventListener('submit', function (event) {
          if (form.dataset.composerSubmitting === '1') { event.preventDefault(); return; }
          dropCardOfAnotherUrl();
          var isScheduling = form.classList.contains('is-scheduling');
          var activeSubmit = event.submitter && event.submitter.getAttribute ? event.submitter : submit;
          if (!activeSubmit || !activeSubmit.getAttribute) {
            activeSubmit = submit;
          }
          // Enter in a field presses the main button.
          if (activeSubmit && activeSubmit.hasAttribute('data-stream-enter-submit') && submit) {
            activeSubmit = submit;
          }
          var tooLarge = filesTooLarge(selectedFiles, uploadLimit);
          if (tooLarge) {
            event.preventDefault();
            composerNotice(form, tooLarge);
            return;
          }
          var requestedAction = activeSubmit ? (activeSubmit.getAttribute('data-stream-action') || '') : '';
          if (activeSubmit && activeSubmit.hasAttribute('data-stream-primary-submit') && isScheduling) {
            requestedAction = 'schedule';
          }
          if (!requestedAction) {
            requestedAction = isScheduling ? 'schedule' : 'publish';
          }
          if (submitActionInput) {
            submitActionInput.value = requestedAction;
          }
          if (scheduleEnabledInput) {
            scheduleEnabledInput.value = requestedAction === 'schedule' ? '1' : '0';
          }
          if (requestedAction === 'schedule' && scheduleInput && !scheduleInput.value) {
            return;
          }
          var readyLabel = activeSubmit ? activeSubmit.textContent : '';
          if (activeSubmit) {
            activeSubmit.disabled = true;
            activeSubmit.textContent = activeSubmit.getAttribute('data-busy-label') || (requestedAction === 'schedule' ? 'Scheduling...' : (requestedAction === 'continue' ? 'Opening editor...' : 'Saving...'));
            activeSubmit.classList.add('is-busy');
          }
          if (typeof fetch === 'function') {
            event.preventDefault();
            form.dataset.composerSubmitting = '1';
            submitComposer(form, activeSubmit, readyLabel);
          }
        });
      }

      if (input && preview) {
        input.addEventListener('change', function () {
          setSelectedFiles(input.files || []);
        });
      }


      if (window.location && /(?:^|[?&])compose=1(?:&|$)/.test(window.location.search || '')) {
        window.setTimeout(function () {
          if (form.scrollIntoView) {
            try {
              form.scrollIntoView({ behavior: 'smooth', block: 'start' });
            } catch (error) {
              form.scrollIntoView();
            }
          }
          if (textarea) {
            textarea.focus();
          }
        }, 80);
      }
    });
  }


  // A Quick edit's copy, named within its install: quick-edit:<id>, or ''
  // without a post.
  function quickEditCopyName(form) {
    var id = form.querySelector('input[name="post_id"]');
    return id && /^[0-9]+$/.test(id.value) ? 'quick-edit:' + id.value : '';
  }

  // The key this browser keeps a Quick edit's text under while the browser
  // is signed out, one for each post, under this install's base path
  // (installPath()). The bonumark-autosave: prefix is the editor's. '' when
  // the page gives no base path or post: then no copy is kept.
  function quickEditCopyKey(form) {
    var path = installPath();
    var name = quickEditCopyName(form);
    return path && name ? 'bonumark-autosave:' + path + ':' + name : '';
  }

  // Keeps the text in this browser, with the version of the post it edits,
  // and whether the post has changed since (changed). Each tab keeps its own,
  // which it knows by the time it was first kept (data-quick-edit-copy). Says
  // whether it could.
  function keepQuickEditCopy(form, textarea, hashInput, changed) {
    var key = quickEditCopyKey(form);
    try {
      if (!key) {
        return false;
      }
      var copies = keptCopies(key);
      var account = form.querySelector('input[name="form_account"]');
      var copy = { body: textarea.value, account: account ? account.value : '', contentHash: hashInput ? hashInput.value : '', changed: changed === true, savedAt: form.dataset.quickEditCopy || copyTime(copies) };
      storeCopies(key, copies.filter(function (other) { return other.savedAt !== copy.savedAt; }).concat([copy]));
      form.dataset.quickEditCopy = copy.savedAt;
      return true;
    } catch (error) {
      return false;
    }
  }

  // Deletes the form's own copy. Another tab's edit of the post stays.
  function forgetQuickEditCopy(form) {
    var key = quickEditCopyKey(form);
    var own = form.dataset.quickEditCopy;
    try {
      if (key && own) {
        storeCopies(key, keptCopies(key).filter(function (copy) { return copy.savedAt !== own; }));
      }
    } catch (error) {}
    delete form.dataset.quickEditCopy;
  }

  // The edits this browser kept of the form's post, the oldest first, but for
  // those that say what the post has now (body): they were saved.
  function quickEditCopies(form, body) {
    var key = quickEditCopyKey(form);
    adoptEarlierCopy(key, 'bonumark-autosave:' + quickEditCopyName(form));
    var account = form.querySelector('input[name="form_account"]');
    var isOurs = function (copy) { return !copy.account || !account || copy.account === account.value; };
    var copies = keptCopies(key);
    var left = copies.filter(function (copy) { return copy.body !== body || !isOurs(copy); });
    try {
      if (left.length !== copies.length) { storeCopies(key, left); }
    } catch (error) {}
    return left.filter(isOurs).map(function (copy) {
      return { body: copy.body, contentHash: typeof copy.contentHash === 'string' ? copy.contentHash : '', changed: copy.changed === true, savedAt: copy.savedAt };
    });
  }

  // Asks for the Admin page of the post being edited (admin/quick-edit.php,
  // beside Quick edit's endpoint) as it opens now, for the form token it
  // carries. Resolves to 'signed-out' when the browser is signed out; to
  // 'renewed' when the browser has been signed in again since this page
  // opened, by a remembered device or in another tab, with the new sign-in's
  // form token given to every form on the page; to what to say when that was
  // another account; and to '' otherwise.
  function renewQuickEdit(form) {
    var endpoint = coreEndpoint(form.getAttribute('action'), ['admin/stream-quick-edit.php']);
    var id = form.querySelector('input[name="post_id"]');
    if (!endpoint || !id || !/^[0-9]+$/.test(id.value)) {
      return Promise.resolve('');
    }
    var current = shared.csrfToken(form);
    var account = form.querySelector('input[name="form_account"]');
    return shared.adminPageToken(new URL('quick-edit.php', endpoint).href + '?id=' + id.value, account ? account.value : '').then(function (token) {
      if (token === '') {
        return 'signed-out';
      }
      if (token && token.message) {
        return token;
      }
      if (token && token !== current) {
        shared.useToken(token);
        return 'renewed';
      }
      return '';
    });
  }

  // Sends Quick edit. Resolves to the response and its JSON, or null for an
  // answer that is not JSON, such as a refused form token or an error page.
  function sendQuickEdit(form) {
    return fetch(form.action, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: new FormData(form)
    }).then(function (response) {
      return response.json().then(function (json) {
        return { response: response, json: json };
      }, function () {
        return { response: response, json: null };
      });
    });
  }

  // The posts whose kept text went back into a form on this page: into one
  // form only, where a post shows twice.
  var restoredQuickEdits = {};

  function setupQuickEdits(root) {
    var scope = root || document;
    var forms = scope.querySelectorAll('[data-stream-quick-edit-form]');
    if (forms.length && document.body) {
      document.body.classList.add('stream-quick-edit-enhanced');
    }
    forms.forEach(function (form) {
      if (form.dataset.quickEditInitialized === '1') {
        return;
      }
      form.dataset.quickEditInitialized = '1';

      var card = form.closest('[data-stream-card]');
      var content = card ? card.querySelector('[data-stream-quick-edit-content]') : null;
      var openButton = card ? card.querySelector('[data-stream-quick-edit-open]') : null;
      var cancelButton = form.querySelector('[data-stream-quick-edit-cancel]');
      var saveButton = form.querySelector('[data-stream-quick-edit-save]');
      var textarea = form.querySelector('[data-stream-quick-edit-textarea]');
      var status = form.querySelector('[data-stream-quick-edit-status]');
      var hashInput = form.querySelector('[data-stream-quick-edit-hash]');
      var currentBody = textarea ? textarea.value : '';
      var currentHash = hashInput ? hashInput.value : '';
      // Whether this browser keeps the text: from the save that found the
      // browser signed out or the post changed, or the page that put a kept
      // text back, until it is saved or cancelled.
      var keepingCopy = false;
      // Whether a save found that the post has changed since this page opened.
      var postChanged = false;

      if (!card || !content || !openButton || !textarea) {
        return;
      }

      var setStatus = shared.setStatus.bind(null, status);

      function sizeTextarea() {
        textarea.style.height = 'auto';
        textarea.style.height = Math.min(Math.max(textarea.scrollHeight, 112), Math.max(window.innerHeight * 0.65, 240)) + 'px';
      }

      function closeEditor(restoreValue) {
        if (restoreValue) {
          textarea.value = currentBody;
          if (hashInput) {
            hashInput.value = currentHash;
          }
          // Cancelled: this browser keeps the text no longer.
          forgetQuickEditCopy(form);
          keepingCopy = false;
        }
        form.hidden = true;
        content.hidden = false;
        card.classList.remove('is-quick-editing');
        setStatus('', false);
      }

      // Focus goes back to Quick edit, or, while the post actions menu that
      // holds it is closed, to the menu's toggle, as the button cannot take
      // focus in a closed menu.
      function returnFocus() {
        var menu = openButton.closest('details');
        var toggle = menu && !menu.open ? menu.querySelector('summary') : null;
        (toggle || openButton).focus();
      }

      // Opens the box with text, or the post's text, and moves focus into it
      // unless focus is false.
      function openEditor(text, focus) {
        var menu = openButton.closest('details');
        if (menu) {
          menu.open = false;
        }
        content.hidden = true;
        form.hidden = false;
        card.classList.add('is-quick-editing');
        textarea.value = typeof text === 'string' ? text : currentBody;
        sizeTextarea();
        if (focus === false) {
          return;
        }
        window.setTimeout(function () {
          textarea.focus();
          textarea.setSelectionRange(textarea.value.length, textarea.value.length);
        }, 0);
      }

      openButton.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        // The box is open already: what is typed in it stays.
        if (!form.hidden) {
          var menu = openButton.closest('details');
          if (menu) {
            menu.open = false;
          }
          textarea.focus();
          return;
        }
        openEditor();
      });

      if (cancelButton) {
        cancelButton.addEventListener('click', function (event) {
          event.preventDefault();
          closeEditor(true);
          returnFocus();
        });
      }

      textarea.addEventListener('input', function () {
        sizeTextarea();
        if (keepingCopy) {
          keepQuickEditCopy(form, textarea, hashInput, postChanged);
        }
      });
      textarea.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
          event.preventDefault();
          closeEditor(true);
          returnFocus();
        }
      });

      // The text this browser kept while it was signed out goes back into
      // the box, open, with the version of the post it edits: a save is
      // refused, as any Quick edit's is, when the post has changed since.
      // One kept because the post had changed goes back over the post as
      // this page shows it, as the owner was told.
      // Another tab's comes back once this one is saved or cancelled, when
      // the page is opened again.
      var copyKey = quickEditCopyKey(form);
      var copies = copyKey && !restoredQuickEdits[copyKey] && !insideUserContent(form) ? quickEditCopies(form, currentBody) : [];
      var kept = copies[0];
      if (kept) {
        restoredQuickEdits[copyKey] = true;
        form.dataset.quickEditCopy = kept.savedAt || '';
        openEditor(kept.body, false);
        if (hashInput && kept.contentHash !== '' && !kept.changed) {
          hashInput.value = kept.contentHash;
        }
        keepingCopy = true;
        postChanged = kept.changed;
        setStatus((kept.changed
          ? 'Your edit is back. It has not been saved. The post changed while you wrote it: Cancel shows the post as it is now, and Save puts your edit over it.'
          : 'Restored the edit you were writing when you were signed out. It has not been saved.')
          + (copies.length > 1 ? ' This browser keeps another edit of this post. It comes back when you open the page again, once this one is saved or canceled.' : ''), false);
      }

      form.addEventListener('submit', function (event) {
        event.preventDefault();
        event.stopPropagation();
        if (typeof fetch !== 'function' || form.dataset.saving === '1') {
          return;
        }

        form.dataset.saving = '1';
        if (saveButton) {
          saveButton.disabled = true;
          saveButton.textContent = 'Saving…';
        }
        if (cancelButton) {
          cancelButton.disabled = true;
        }
        setStatus('Saving…', false);

        sendQuickEdit(form).then(function (answer) {
          if (answer.json !== null && answer.response.status !== 401) {
            return answer;
          }
          // An answer that is not Quick edit's, or one that says the sign-in
          // has ended. When the browser has been signed in again since this
          // page opened, Quick edit is sent once more with the new
          // sign-in's token. While the browser is signed out, the text stays
          // here and in this browser.
          return renewQuickEdit(form).then(function (state) {
            if (state === 'renewed') {
              return sendQuickEdit(form);
            }
            if (state.message) {
              throw new Error(state.message);
            }
            if (state === 'signed-out') {
              keepingCopy = keepQuickEditCopy(form, textarea, hashInput);
              throw new Error('You are signed out, so your edit was not saved. It is still here' + (keepingCopy ? ', and this browser keeps it' : '') + '. Sign in again in another tab, then save.');
            }
            return answer;
          });
        }).then(function (answer) {
          var response = answer.response;
          var json = answer.json || { ok: false, message: 'Quick edit returned an invalid response.' };
          if (response.status === 409) {
            postChanged = true;
            keepingCopy = keepQuickEditCopy(form, textarea, hashInput, true);
            throw new Error('This post changed after the page loaded, so your edit was not saved. It is still here' + (keepingCopy ? ', and this browser keeps it. Reload the page: it shows the post as it is now, with your edit in the box.' : '. Copy it before you reload the page.'));
          }
          if (!response.ok || json.ok !== true) {
            var error = new Error(json.message ? json.message : 'Quick edit could not be saved.');
            error.status = response.status;
            throw error;
          }
          return json;
        }).then(function (json) {
          currentBody = typeof json.body === 'string' ? json.body : textarea.value;
          textarea.value = currentBody;
          content.innerHTML = typeof json.body_html === 'string' ? json.body_html : '';
          if (hashInput && json.content_hash) {
            hashInput.value = json.content_hash;
          }
          currentHash = hashInput ? hashInput.value : currentHash;
          card.classList.toggle('has-no-text', content.innerHTML.trim() === '');
          // The post's link card goes with its link.
          if (json.link_preview === false) {
            card.querySelectorAll('.stream-link-preview').forEach(function (preview) {
              if (!insideUserContent(preview)) {
                preview.remove();
              }
            });
          }
          // Saved: this browser keeps the text no longer.
          forgetQuickEditCopy(form);
          keepingCopy = false;
          closeEditor(false);
          returnFocus();
        }).catch(function (error) {
          setStatus(error && error.message ? error.message : 'Quick edit could not be saved. Please try again.', true);
        }).finally(function () {
          form.dataset.saving = '0';
          if (saveButton) {
            saveButton.disabled = false;
            saveButton.textContent = 'Save';
          }
          if (cancelButton) {
            cancelButton.disabled = false;
          }
        });
      });
    });
  }


  function setupStreamTrash(root) {
    var scope = root || document;
    var forms = scope.querySelectorAll('[data-stream-trash-form]');
    forms.forEach(function (form) {
      if (form.dataset.streamTrashInitialized === '1') {
        return;
      }
      form.dataset.streamTrashInitialized = '1';

      var submitButton = form.querySelector('[data-stream-trash-submit]');
      var idInput = form.querySelector('input[name="post_id"]');
      var postId = idInput ? idInput.value : '';

      form.addEventListener('submit', function (event) {
        if (!window.confirm('Move this post to Trash? You can restore it from Admin.')) {
          event.preventDefault();
          event.stopPropagation();
          return;
        }

        if (typeof fetch !== 'function' || form.dataset.trashing === '1') {
          return;
        }

        event.preventDefault();
        event.stopPropagation();
        form.dataset.trashing = '1';
        var originalLabel = submitButton ? submitButton.textContent : 'Move to trash';
        if (submitButton) {
          submitButton.disabled = true;
          submitButton.textContent = 'Moving…';
        }
        var menu = form.closest('details');
        if (menu) {
          menu.open = false;
        }

        fetch(form.action, {
          method: 'POST',
          credentials: 'same-origin',
          cache: 'no-store',
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: new FormData(form)
        }).then(function (response) {
          return response.json().catch(function () {
            return { ok: false, message: 'Move to Trash returned an invalid response.' };
          }).then(function (json) {
            if (!response.ok || !json || json.ok !== true) {
              var error = new Error(json && json.message ? json.message : 'Post could not be moved to Trash.');
              error.status = response.status;
              throw error;
            }
            return json;
          });
        }).then(function (json) {
          if (form.dataset.streamTrashSingle === '1') {
            window.location.href = json.redirect_url || form.querySelector('input[name="return_to"]').value || '/';
            return;
          }

          document.querySelectorAll('[data-stream-trash-form]').forEach(function (matchingForm) {
            var matchingId = matchingForm.querySelector('input[name="post_id"]');
            if (!matchingId || matchingId.value !== postId) {
              return;
            }
            var matchingCard = matchingForm.closest('[data-stream-card]');
            if (matchingCard) {
              matchingCard.remove();
            }
          });

          var announcement = document.querySelector('[data-stream-trash-announcement]');
          if (!announcement) {
            announcement = document.createElement('p');
            announcement.className = 'screen-reader-text';
            announcement.setAttribute('role', 'status');
            announcement.setAttribute('aria-live', 'polite');
            announcement.setAttribute('data-stream-trash-announcement', '');
            document.body.appendChild(announcement);
          }
          announcement.textContent = 'Post moved to Trash.';
        }).catch(function (error) {
          window.alert(error && error.message ? error.message : 'Post could not be moved to Trash. Please try again.');
          form.dataset.trashing = '0';
          if (submitButton) {
            submitButton.disabled = false;
            submitButton.textContent = originalLabel;
          }
        });
      });
    });
  }

  window.BonumarkStreamOwner = {
    setupComposer: setupComposer,
    setupPostActions: function (root) {
      setupQuickEdits(root);
      setupStreamTrash(root);
    }
  };
}());
