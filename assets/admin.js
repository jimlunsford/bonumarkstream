(function () {
  'use strict';

  document.documentElement.classList.add('admin-js-ready');

  // When autosave fails, the editor keeps a full copy of the post in this
  // browser under a bonumark-autosave: key. Once the server has saved the
  // post, the next Admin page names that copy, and it is deleted here, before
  // the editor script runs. A successful sign-out deletes every such copy
  // (assets/sign-out.js). Nothing else in this browser's storage is touched.
  function removeEditorCopies(test) {
    try {
      for (let index = window.localStorage.length - 1; index >= 0; index -= 1) {
        const key = window.localStorage.key(index);
        if (key && key.indexOf('bonumark-autosave:') === 0 && test(key)) {
          window.localStorage.removeItem(key);
        }
      }
    } catch (error) {}
  }

  (function removeSavedEditorCopies() {
    const listed = document.body ? document.body.getAttribute('data-saved-editor-copies') : null;
    let keys = [];
    try {
      keys = listed ? JSON.parse(listed) : [];
    } catch (error) {
      keys = [];
    }
    if (Array.isArray(keys) && keys.length) {
      removeEditorCopies(function (key) { return keys.indexOf(key) !== -1; });
    }
  }());

  function setGroupState(control, boxes) {
    const total = boxes.length;
    const checked = boxes.filter(function (box) { return box.checked; }).length;
    control.checked = total > 0 && checked === total;
    control.indeterminate = checked > 0 && checked < total;
  }

  function attachSelectAllControls() {
    document.querySelectorAll('[data-select-all]').forEach(function (control) {
      if (control.getAttribute('data-select-all-bound') === '1') {
        return;
      }
      control.setAttribute('data-select-all-bound', '1');
      const selector = control.getAttribute('data-select-scope') || '';
      let scope = null;
      if (selector) {
        try {
          scope = document.querySelector(selector);
        } catch (error) {
          scope = null;
        }
      }
      if (!scope) {
        scope = control.closest('table');
      }
      if (!scope) {
        return;
      }
      const boxes = Array.prototype.slice.call(scope.querySelectorAll('input[type="checkbox"][name="selected[]"], tbody input[type="checkbox"]'));
      control.addEventListener('change', function () {
        boxes.forEach(function (box) {
          box.checked = control.checked;
        });
        setGroupState(control, boxes);
      });
      boxes.forEach(function (box) {
        box.addEventListener('change', function () {
          setGroupState(control, boxes);
        });
      });
      setGroupState(control, boxes);
    });
  }

  function attachMediaSelectAllControls() {
    document.querySelectorAll('[data-media-select-all]').forEach(function (control) {
      if (control.getAttribute('data-media-select-all-bound') === '1') {
        return;
      }
      control.setAttribute('data-media-select-all-bound', '1');
      const form = control.closest('form');
      if (!form) {
        return;
      }
      const boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="media_ids[]"]'));
      const bulkAction = form.querySelector('[name="bulk_action"]');
      if (bulkAction) {
        function updateMediaConfirmation() {
          const messages = {
            trash: 'Move selected media to Trash? Files remain recoverable.',
            restore: 'Restore selected media to the active library?',
            delete_permanently: 'Permanently delete selected media, including original files and generated variants? This cannot be undone.'
          };
          form.setAttribute('data-confirm', messages[bulkAction.value] || 'Apply this media bulk action?');
        }
        bulkAction.addEventListener('change', updateMediaConfirmation);
        // Refresh before the shared confirmation listener, including restored form state.
        form.addEventListener('submit', updateMediaConfirmation, true);
        updateMediaConfirmation();
      }
      function syncCardState(box) {
        const card = box.closest('[data-media-item]');
        if (card) {
          card.classList.toggle('is-selected', box.checked);
        }
      }
      control.addEventListener('change', function () {
        boxes.forEach(function (box) {
          box.checked = control.checked;
          syncCardState(box);
        });
        setGroupState(control, boxes);
      });
      boxes.forEach(function (box) {
        box.addEventListener('change', function () {
          syncCardState(box);
          setGroupState(control, boxes);
        });
        syncCardState(box);
      });
      setGroupState(control, boxes);
    });
  }


  function attachContentActionMenus() {
    const menus = Array.prototype.slice.call(document.querySelectorAll('[data-content-actions]'));
    if (!menus.length) {
      return;
    }

    menus.forEach(function (menu) {
      if (menu.getAttribute('data-content-actions-bound') === '1') {
        return;
      }
      menu.setAttribute('data-content-actions-bound', '1');
      const summary = menu.querySelector('summary');
      if (summary) {
        summary.addEventListener('click', function () {
          menus.forEach(function (other) {
            if (other !== menu) {
              other.removeAttribute('open');
            }
          });
        });
      }
      menu.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
          return;
        }
        event.preventDefault();
        menu.removeAttribute('open');
        if (summary) {
          summary.focus();
        }
      });
    });

    if (document.documentElement.getAttribute('data-content-actions-document-bound') !== '1') {
      document.documentElement.setAttribute('data-content-actions-document-bound', '1');
      document.addEventListener('click', function (event) {
        if (event.target.closest('[data-content-actions]')) {
          return;
        }
        document.querySelectorAll('[data-content-actions][open]').forEach(function (menu) {
          menu.removeAttribute('open');
        });
      });
    }
  }


  function attachMediaDetailsDialog() {
    const dialog = document.querySelector('[data-media-details-dialog]');
    const triggers = Array.prototype.slice.call(document.querySelectorAll('[data-media-details-open]'));
    if (!dialog || !triggers.length || dialog.getAttribute('data-media-details-bound') === '1') {
      return;
    }

    dialog.setAttribute('data-media-details-bound', '1');
    const name = dialog.querySelector('[data-media-detail-name]');
    const kind = dialog.querySelector('[data-media-detail-kind]');
    const meta = dialog.querySelector('[data-media-detail-meta]');
    const alt = dialog.querySelector('[data-media-detail-alt]');
    const status = dialog.querySelector('[data-media-detail-status]');
    const note = dialog.querySelector('[data-media-detail-note]');
    const captionRow = dialog.querySelector('[data-media-detail-caption-row]');
    const caption = dialog.querySelector('[data-media-detail-caption]');
    const markdownRow = dialog.querySelector('[data-media-detail-markdown-row]');
    const markdown = dialog.querySelector('[data-media-detail-markdown]');
    const trashedRow = dialog.querySelector('[data-media-detail-trashed-row]');
    const trashed = dialog.querySelector('[data-media-detail-trashed]');
    const image = dialog.querySelector('[data-media-detail-image]');
    const fileBadge = dialog.querySelector('[data-media-detail-file-badge]');
    const editLink = dialog.querySelector('[data-media-detail-edit]');
    const viewLink = dialog.querySelector('[data-media-detail-view]');
    const copyControl = dialog.querySelector('[data-media-detail-copy]');
    const scrollRegion = dialog.querySelector('[data-media-details-scroll]');
    const closeControls = Array.prototype.slice.call(dialog.querySelectorAll('[data-media-details-close]'));
    let returnFocus = null;
    let lockedScrollY = 0;

    function setOptionalText(element, row, value) {
      const text = String(value || '').trim();
      if (element) {
        element.textContent = text;
      }
      if (row) {
        row.hidden = text === '';
      }
    }

    function populate(card) {
      const data = card.dataset;
      if (name) { name.textContent = data.mediaName || 'Media item'; }
      if (kind) { kind.textContent = data.mediaKind || 'Media'; }
      if (meta) { meta.textContent = data.mediaMeta || ''; }
      if (alt) { alt.textContent = data.mediaAlt || 'Not set'; }
      if (status) {
        const safeClass = String(data.mediaStatusClass || 'draft').replace(/[^a-z0-9_-]/gi, '') || 'draft';
        status.className = 'status-pill ' + safeClass;
        status.textContent = data.mediaStatusLabel || 'Not checked';
      }
      setOptionalText(note, note, data.mediaNote || '');
      setOptionalText(caption, captionRow, data.mediaCaption || '');
      setOptionalText(trashed, trashedRow, data.mediaTrashedAt || '');

      const markdownValue = String(data.mediaMarkdown || '');
      if (markdown) { markdown.value = markdownValue; }
      if (markdownRow) { markdownRow.hidden = markdownValue === ''; }
      if (copyControl) { copyControl.hidden = markdownValue === ''; }

      const imageUrl = String(data.mediaImageUrl || '');
      if (image) {
        image.hidden = imageUrl === '';
        image.src = imageUrl;
        image.alt = data.mediaAlt || data.mediaName || '';
      }
      if (fileBadge) {
        fileBadge.hidden = imageUrl !== '';
        fileBadge.textContent = data.mediaKind || 'Media';
      }
      if (editLink) { editLink.href = data.mediaEditUrl || '#'; }
      if (viewLink) { viewLink.href = data.mediaViewUrl || '#'; }
    }

    function closeDialog() {
      if (typeof dialog.close === 'function' && dialog.open) {
        dialog.close();
      }
    }

    triggers.forEach(function (trigger) {
      if (typeof dialog.showModal === 'function') {
        trigger.setAttribute('aria-haspopup', 'dialog');
        if (dialog.id) { trigger.setAttribute('aria-controls', dialog.id); }
      }
      trigger.addEventListener('click', function (event) {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
          return;
        }
        const card = trigger.closest('[data-media-item]');
        if (!card) {
          return;
        }
        event.preventDefault();
        populate(card);
        returnFocus = trigger;
        if (typeof dialog.showModal === 'function') {
          lockedScrollY = window.scrollY || window.pageYOffset || 0;
          document.body.style.setProperty('--media-details-scroll-y', '-' + lockedScrollY + 'px');
          dialog.showModal();
          dialog.scrollTop = 0;
          document.body.classList.add('media-details-open');
          if (scrollRegion) { scrollRegion.scrollTop = 0; }
          const closeButton = dialog.querySelector('[data-media-details-close]');
          if (closeButton) {
            window.setTimeout(function () { closeButton.focus(); }, 0);
          }
        } else {
          window.location.href = card.dataset.mediaEditUrl || '#';
        }
      });
    });

    closeControls.forEach(function (control) {
      control.addEventListener('click', closeDialog);
    });

    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) {
        closeDialog();
      }
    });

    dialog.addEventListener('close', function () {
      document.body.classList.remove('media-details-open');
      document.body.style.removeProperty('--media-details-scroll-y');
      if (window.matchMedia('(max-width: 640px)').matches) {
        window.scrollTo(0, lockedScrollY);
      }
      if (image) {
        image.removeAttribute('src');
      }
      if (returnFocus && typeof returnFocus.focus === 'function') {
        returnFocus.focus();
      }
      returnFocus = null;
    });
  }


  function attachPlaceCurrentLocationControl() {
    const button = document.querySelector('[data-place-admin-current]');
    if (!button || button.getAttribute('data-place-admin-current-bound') === '1') {
      return;
    }

    button.setAttribute('data-place-admin-current-bound', '1');
    const latitude = document.querySelector('[data-place-admin-latitude]');
    const longitude = document.querySelector('[data-place-admin-longitude]');
    const status = document.querySelector('[data-place-admin-status]');

    if (!latitude || !longitude || !status) {
      return;
    }

    function finish(message) {
      status.textContent = message;
      button.disabled = false;
    }

    button.addEventListener('click', function () {
      if (!window.isSecureContext) {
        finish('Location access requires HTTPS. Enter coordinates manually or open this page over HTTPS.');
        return;
      }

      if (!navigator.geolocation) {
        finish('This browser does not provide location access. Enter coordinates manually.');
        return;
      }

      button.disabled = true;
      status.textContent = 'Finding your current location…';

      navigator.geolocation.getCurrentPosition(function (position) {
        latitude.value = Number(position.coords.latitude).toFixed(7);
        longitude.value = Number(position.coords.longitude).toFixed(7);
        latitude.dispatchEvent(new Event('input', { bubbles: true }));
        longitude.dispatchEvent(new Event('input', { bubbles: true }));
        finish('Current coordinates added. Review the place details, then save.');
      }, function (error) {
        let message = 'The device could not provide a location. Enter coordinates manually.';
        if (error && error.code === 1) {
          message = 'Location permission was denied. Allow location access for this site, then try again.';
        } else if (error && error.code === 2) {
          message = 'Your current location is unavailable. Check the device location setting, then try again.';
        } else if (error && error.code === 3) {
          message = 'The location request timed out. Try again or enter coordinates manually.';
        }
        finish(message);
      }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 });
    });
  }


  function attachAdminNavigation() {
    const body = document.body;
    const sidebar = document.getElementById('admin-sidebar');
    const openButton = document.querySelector('[data-admin-nav-open]');
    const closeControls = Array.prototype.slice.call(document.querySelectorAll('[data-admin-nav-close]'));
    const backdrop = document.querySelector('.admin-sidebar-backdrop');
    const mobileQuery = window.matchMedia ? window.matchMedia('(max-width: 900px)') : null;
    const main = document.querySelector('.admin-main');
    const mobileBar = document.querySelector('.admin-mobile-bar');
    const skipLink = document.querySelector('.admin-skip-link');
    let returnFocus = null;

    if (!body || !sidebar || !openButton || !backdrop) {
      return;
    }

    function isMobile() {
      return mobileQuery ? mobileQuery.matches : window.innerWidth <= 900;
    }

    function setOpen(open) {
      const shouldOpen = Boolean(open && isMobile());
      if (shouldOpen) {
        returnFocus = document.activeElement;
      }
      body.classList.toggle('admin-nav-open', shouldOpen);
      openButton.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
      sidebar.setAttribute('aria-hidden', shouldOpen || !isMobile() ? 'false' : 'true');
      backdrop.hidden = !shouldOpen;
      if ('inert' in sidebar) {
        sidebar.inert = isMobile() && !shouldOpen;
      }
      [main, mobileBar, skipLink].forEach(function (element) {
        if (element && 'inert' in element) {
          element.inert = shouldOpen;
        }
      });
      if (shouldOpen) {
        sidebar.setAttribute('role', 'dialog');
        sidebar.setAttribute('aria-modal', 'true');
        const firstTarget = sidebar.querySelector('a, button, summary');
        if (firstTarget) {
          window.setTimeout(function () { firstTarget.focus(); }, 0);
        }
      } else {
        sidebar.removeAttribute('role');
        sidebar.removeAttribute('aria-modal');
        if (returnFocus && typeof returnFocus.focus === 'function') {
          returnFocus.focus();
          returnFocus = null;
        }
      }
    }

    openButton.addEventListener('click', function () {
      setOpen(!body.classList.contains('admin-nav-open'));
    });

    closeControls.forEach(function (control) {
      control.addEventListener('click', function () {
        setOpen(false);
      });
    });

    sidebar.querySelectorAll('a').forEach(function (link) {
      link.addEventListener('click', function () {
        if (isMobile()) {
          setOpen(false);
        }
      });
    });

    document.addEventListener('keydown', function (event) {
      if (!body.classList.contains('admin-nav-open')) {
        return;
      }
      if (event.key === 'Escape') {
        setOpen(false);
        return;
      }
      if (event.key !== 'Tab') {
        return;
      }
      const focusable = Array.prototype.slice.call(sidebar.querySelectorAll('a[href], button:not([disabled]), summary, input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')).filter(function (element) {
        return element.offsetParent !== null;
      });
      if (!focusable.length) {
        return;
      }
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    });

    if (mobileQuery && typeof mobileQuery.addEventListener === 'function') {
      mobileQuery.addEventListener('change', function () {
        if (!mobileQuery.matches) {
          setOpen(false);
          sidebar.setAttribute('aria-hidden', 'false');
        } else if (!body.classList.contains('admin-nav-open')) {
          setOpen(false);
        }
      });
    }

    setOpen(false);
  }


  // Publishes due scheduled posts while an Admin screen is open, with the
  // heartbeat of assets/shared.js.
  function runScheduledPostsHeartbeat() {
    const body = document.body;
    if (!body) {
      return;
    }
    const csrf = body.getAttribute('data-scheduled-runner-csrf') || '';
    window.BonumarkShared.startHeartbeat(body.getAttribute('data-scheduled-runner-url') || '', function () {
      return csrf;
    });
  }

  function attachAltTextValidation() {
    document.querySelectorAll('[data-alt-text-limit]').forEach(function (input) {
      function validate() {
        const limit = Number(input.getAttribute('data-alt-text-limit'));
        input.setCustomValidity(Array.from(input.value.trim()).length > limit
          ? 'Alt text must be ' + limit + ' characters or fewer. Shorten the description and try again.' : '');
      }
      input.addEventListener('input', validate);
      validate();
    });
  }

  // Say before uploading when an import file is larger than this server
  // accepts in a browser upload, instead of sending it only to be refused.
  function attachImportUploadLimit() {
    document.querySelectorAll('[data-import-upload-form]').forEach(function (form) {
      const input = form.querySelector('input[type="file"]');
      const message = form.querySelector('[data-import-upload-message]');
      const limit = Number(form.getAttribute('data-import-upload-limit')) || 0;
      if (!input || !message || limit <= 0) {
        return;
      }
      function check() {
        const file = input.files && input.files[0];
        const tooLarge = Boolean(file) && file.size > limit;
        const text = tooLarge
          ? 'This file is larger than this server accepts in a browser upload (' + form.getAttribute('data-import-upload-limit-label') + '). To import it, put it in the import folder, ' + form.getAttribute('data-import-folder') + ', with FTP or SFTP, and choose it under From the import folder.'
          : '';
        input.setCustomValidity(text);
        message.textContent = text;
        message.hidden = !tooLarge;
      }
      input.addEventListener('change', check);
      check();
    });
  }

  // Echo the exact IANA value below the native select so narrow controls do not
  // hide its full identifier. This does not change option values or submission.
  function attachSettingsTimezoneLabel() {
    const select = document.querySelector('[data-settings-timezone]');
    const label = document.querySelector('[data-settings-timezone-label]');
    const value = document.querySelector('[data-settings-timezone-value]');
    if (!select || !label || !value) {
      return;
    }
    function updateLabel() {
      label.textContent = 'Selected timezone: ';
      value.textContent = select.value;
    }
    select.addEventListener('change', updateLabel);
    updateLabel();
  }

  // A form that needs the owner's confirmation names the question in
  // data-confirm. One listener serves every Admin screen, including forms
  // added after the page loads, and reads the question when the form is
  // sent, so a form can change it first.
  function attachConfirmations() {
    document.addEventListener('submit', function (event) {
      const form = event.target;
      if (!form || typeof form.hasAttribute !== 'function' || !form.hasAttribute('data-confirm')) {
        return;
      }
      if (!window.confirm(form.getAttribute('data-confirm') || 'Continue?')) {
        event.preventDefault();
      }
    });
  }

  // A control with data-auto-submit sends its form when its value changes.
  // The Content Security Policy blocks inline onchange handlers.
  function attachAutoSubmit() {
    document.addEventListener('change', function (event) {
      const control = event.target && event.target.closest ? event.target.closest('[data-auto-submit]') : null;
      const form = control ? control.form : null;
      if (!form) {
        return;
      }
      if (typeof form.requestSubmit === 'function') {
        form.requestSubmit();
      } else {
        form.submit();
      }
    });
  }

  // A button with data-copy-target copies the value, or the text, of the
  // element with that id and says Copied for a moment.
  function attachCopyButtons() {
    document.querySelectorAll('[data-copy-target]').forEach(function (button) {
      button.addEventListener('click', function () {
        const target = document.getElementById(button.getAttribute('data-copy-target'));
        if (!target) {
          return;
        }
        const value = typeof target.value === 'string' ? target.value : target.textContent;
        if (target.select) {
          target.focus();
          target.select();
        }
        const original = button.textContent;
        function copied() {
          button.textContent = 'Copied';
          setTimeout(function () { button.textContent = original; }, 1400);
        }
        try {
          if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(copied).catch(function () {
              document.execCommand('copy');
              copied();
            });
          } else {
            document.execCommand('copy');
            copied();
          }
        } catch (error) {
          try { document.execCommand('copy'); copied(); } catch (innerError) {}
        }
      });
    });
  }

  // An Add Media button (data-open-media-picker) asks the editor of its form,
  // or of the screen, to open its media picker (assets/editor.js).
  function attachOpenMediaButtons() {
    document.querySelectorAll('[data-open-media-picker]').forEach(function (button) {
      if (button.getAttribute('data-media-open-bound') === '1') { return; }
      button.setAttribute('data-media-open-bound', '1');
      button.addEventListener('click', function () {
        const form = button.closest('form');
        const root = form ? form.querySelector('[data-bonumark-editor]') : document.querySelector('[data-bonumark-editor]');
        if (root) {
          root.dispatchEvent(new CustomEvent('bonumark:open-media-picker', { detail: { trigger: button } }));
        }
      });
    });
  }

  // An export or an import runs in steps of about ten seconds. On a screen
  // with data-step-run, its form (data-step-form) sends one step; without
  // JavaScript, the owner sends each one. Here one click sends them all:
  // each step asks for its result as JSON (bms_admin_step_json()), and the
  // next follows until the export downloads or the import opens its result.
  // The status line (role="status") says how far it has come. Pause stops
  // after the current step and the form's button goes on; a step that fails
  // stops the run and shows why.
  function attachSteppedOperations() {
    if (!window.fetch || !window.BonumarkShared) {
      return;
    }
    const shared = window.BonumarkShared;
    document.querySelectorAll('[data-step-run]').forEach(function (run) {
      const kind = run.getAttribute('data-step-run');
      const form = run.querySelector('form[data-step-form]');
      const status = run.querySelector('[data-step-status]');
      const error = run.querySelector('[data-step-error]');
      const errorMessage = run.querySelector('[data-step-error-message]');
      const continueButton = run.querySelector('[data-step-continue]');
      const pauseButton = run.querySelector('[data-step-pause]');
      const cancelForm = run.querySelector('[data-step-cancel]');
      if (!form || !status || !error || !errorMessage || !continueButton || !pauseButton) {
        return;
      }
      const continueLabel = kind === 'import' ? 'Continue Import' : 'Continue Export';
      let running = false;
      let pausing = false;
      let progress = status.textContent.trim();

      function showStatus(text) {
        shared.setStatus(status, text, false);
      }

      // Shows Pause while the steps run, and the form's button otherwise.
      function setRunning(on) {
        const moveFocus = document.activeElement === (on ? continueButton : pauseButton);
        running = on;
        pausing = false;
        continueButton.hidden = on;
        pauseButton.hidden = !on;
        pauseButton.removeAttribute('aria-disabled');
        pauseButton.textContent = 'Pause';
        if (moveFocus) {
          (on ? pauseButton : continueButton).focus();
        }
      }

      // Stops the run. Continue sends the next step again, unless the
      // server says nothing is left to continue.
      function stop(message, canContinue) {
        errorMessage.textContent = message;
        error.hidden = false;
        continueButton.textContent = continueLabel;
        setRunning(false);
        if (!canContinue) {
          continueButton.hidden = true;
          if (cancelForm) {
            cancelForm.hidden = true;
          }
        }
      }

      function failed(reason) {
        stop('This step did not finish: ' + reason + ' Select ' + continueLabel + ' to try it again, or reload this page to see where it stopped.', true);
      }

      function sameOrigin(url) {
        try {
          return new URL(url, window.location.href).origin === window.location.origin;
        } catch (problem) {
          return false;
        }
      }

      function answer(result) {
        const state = result && typeof result === 'object' ? result.state : '';
        if (state === 'continue') {
          progress = String(result.progress || '');
          showStatus(progress);
          const start = form.querySelector('[name="range_start"]');
          if (start && result.next) {
            start.value = String(result.next);
          }
          if (pausing) {
            setRunning(false);
            continueButton.textContent = continueLabel;
            showStatus('Paused. ' + progress);
          } else {
            sendStep();
          }
        } else if (state === 'ready') {
          // The finished export downloads with the form itself, which the
          // server answers with the ZIP; this page stays.
          showStatus(String(result.progress || ''));
          setRunning(false);
          continueButton.hidden = true;
          if (cancelForm) {
            cancelForm.hidden = true;
          }
          form.submit();
        } else if (state === 'done' && sameOrigin(String(result.url || ''))) {
          // A page that differs from this one only in its fragment would
          // only scroll this one, so it is opened without the fragment.
          const target = new URL(String(result.url), window.location.href);
          if (target.href.split('#')[0] === window.location.href.split('#')[0]) {
            target.hash = '';
          }
          window.location.assign(target.href);
        } else if (state === 'stopped') {
          stop(String(result.message || ''), result.can_continue !== false);
        } else {
          failed('the server\'s answer could not be read.');
        }
      }

      function sendStep() {
        window.fetch(form.action, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
          body: new URLSearchParams(new FormData(form))
        }).then(function (response) {
          if (!response.ok) {
            failed('the server answered with HTTP ' + response.status + '.');
            return;
          }
          if (response.redirected) {
            failed('the server\'s answer could not be read.');
            return;
          }
          return response.json().then(answer, function () {
            failed('the server\'s answer could not be read.');
          });
        }, function () {
          failed('the connection to the server was lost.');
        });
      }

      function start() {
        error.hidden = true;
        setRunning(true);
        showStatus(progress !== '' ? progress : 'Working on the next step…');
        sendStep();
      }

      pauseButton.addEventListener('click', function () {
        if (!running || pausing) {
          return;
        }
        pausing = true;
        pauseButton.setAttribute('aria-disabled', 'true');
        pauseButton.textContent = 'Pausing…';
      });

      // After the confirmations of attachConfirmations(), which can stop a
      // form. An import in batches the owner chose sends one batch, as
      // without JavaScript.
      document.addEventListener('submit', function (event) {
        if (event.target !== form || event.defaultPrevented) {
          return;
        }
        if (running) {
          event.preventDefault();
          return;
        }
        const batch = form.querySelector('[name="batch_size"]');
        if (batch && Number(batch.value) > 0) {
          return;
        }
        event.preventDefault();
        start();
      });

      // An export started on this screen opens it with continue=auto.
      const query = new URLSearchParams(window.location.search);
      if (kind === 'export' && query.get('continue') === 'auto') {
        start();
      }
    });

    if (new URLSearchParams(window.location.search).get('continue') === 'auto') {
      window.history.replaceState(null, '', window.location.pathname + window.location.hash);
    }

    // A new export marks its request, so the server opens Export with
    // continue=auto when it takes more than one step.
    document.addEventListener('submit', function (event) {
      const form = event.target;
      if (event.defaultPrevented || !form || typeof form.hasAttribute !== 'function' || !form.hasAttribute('data-export-start') || form.querySelector('input[name="export_auto"]')) {
        return;
      }
      const marker = document.createElement('input');
      marker.type = 'hidden';
      marker.name = 'export_auto';
      marker.value = '1';
      form.appendChild(marker);
    });
  }

  attachAdminNavigation();
  attachConfirmations();
  attachAutoSubmit();

  document.addEventListener('DOMContentLoaded', function () {
    attachSettingsTimezoneLabel();
    attachAltTextValidation();
    attachImportUploadLimit();
    attachSelectAllControls();
    attachMediaSelectAllControls();
    attachMediaDetailsDialog();
    attachContentActionMenus();
    attachPlaceCurrentLocationControl();
    attachCopyButtons();
    attachOpenMediaButtons();
    attachSteppedOperations();
    runScheduledPostsHeartbeat();
  });
}());
