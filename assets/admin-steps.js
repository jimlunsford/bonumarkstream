/*
 * Bonumark Stream: exports and imports that run in steps. Export
 * (admin/export.php) and Import (admin/import.php) load this after
 * assets/shared.js and assets/admin.js; no other screen loads it.
 */
(function () {
  'use strict';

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

      // After the confirmations of assets/admin.js (attachConfirmations()),
      // which loads first and can stop a form. An import in batches the
      // owner chose sends one batch, as without JavaScript.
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

  document.addEventListener('DOMContentLoaded', attachSteppedOperations);
}());
