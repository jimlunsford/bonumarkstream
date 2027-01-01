/*
 * Bonumark Stream: the Local Places picker, the Location control of the
 * public composer and of the Stream Post editor. It requests only the core
 * places endpoints and ignores pickers inside rendered user content. Needs
 * assets/shared.js, loaded before it.
 *
 * The Stream Post editor loads it with the page. On public pages,
 * assets/stream-owner.js loads it when the composer opens.
 *
 * It sets up every picker on the page once the page has loaded, or at once
 * when it loads later. window.BonumarkLocalPlaces.setup(root) sets up the
 * pickers in root, such as those of a composer shown later.
 */
(function () {
  var shared = window.BonumarkShared;
  if (!shared) {
    return;
  }
  var insideUserContent = shared.insideUserContent;
  var coreEndpoint = shared.coreEndpoint;

  function setupLocalPlaces(root) {
    var scope = root || document;
    var pickers = scope.querySelectorAll('[data-local-places]');

    pickers.forEach(function (picker) {
      if (picker.dataset.localPlacesInitialized === '1' || insideUserContent(picker)) {
        return;
      }
      picker.dataset.localPlacesInitialized = '1';

      var form = picker.closest('form');
      if (!form) {
        return;
      }
      var toggle = form.querySelector('[data-local-places-toggle]');
      var placeId = picker.querySelector('[data-place-id]');
      var modeInput = picker.querySelector('[data-place-display-mode]');
      var pickedInput = picker.querySelector('[data-place-picked]');
      var showAs = picker.querySelector('[data-place-show-as]');
      var select = picker.querySelector('[data-place-select]');
      var pickerBody = picker.querySelector('[data-place-picker-body]');
      var selected = picker.querySelector('[data-place-selected]');
      var selectedPrimary = picker.querySelector('[data-place-selected-primary]');
      var selectedSecondary = picker.querySelector('[data-place-selected-secondary]');
      var change = picker.querySelector('[data-place-change]');
      var remove = picker.querySelector('[data-place-remove]');
      var nearbyButton = picker.querySelector('[data-place-nearby]');
      var nearbyResults = picker.querySelector('[data-place-nearby-results]');
      var status = picker.querySelector('[data-place-status]');
      var search = picker.querySelector('[data-place-search]');
      var searchTimer = null;
      var searchId = 0;
      var createOpen = picker.querySelector('[data-place-create-open]');
      var createModal = picker.querySelector('[data-place-create-modal]');
      var createCloseButtons = picker.querySelectorAll('[data-place-create-close]');
      var saveButton = picker.querySelector('[data-place-save]');
      var createStatus = picker.querySelector('[data-place-create-status]');
      var newName = picker.querySelector('[data-place-new-name]');
      var newPublicLabel = picker.querySelector('[data-place-new-public-label]');
      var nearbyEndpoint = coreEndpoint(picker.getAttribute('data-nearby-endpoint'), ['admin/places-nearby.php']);
      var saveEndpoint = coreEndpoint(picker.getAttribute('data-save-endpoint'), ['admin/places-save.php']);
      var lastFocused = null;
      // The place attached to the post, as the post holds it: its own copy,
      // until a place is picked here.
      var current = selected && selected.hasAttribute('data-place-name') ? {
        name: selected.getAttribute('data-place-name'),
        area_label: selected.getAttribute('data-place-area') || '',
        locality: selected.getAttribute('data-place-locality') || '',
        region: selected.getAttribute('data-place-region') || '',
        country: selected.getAttribute('data-place-country') || ''
      } : null;
      var saving = false;

      var setStatus = shared.setStatus.bind(null, status);
      var setCreateStatus = shared.setStatus.bind(null, createStatus);

      function locationLine(place) {
        var parts = [];
        if (place.locality) parts.push(place.locality);
        if (place.region && parts.indexOf(place.region) === -1) parts.push(place.region);
        if (!parts.length && place.country) parts.push(place.country);
        return parts.join(', ');
      }

      function labelsFor(place, mode) {
        mode = mode || place.default_display_mode || 'exact';
        var primary = '';
        var secondary = '';
        if (mode === 'city') {
          // Never the place's name (bms_place_public_labels()).
          primary = place.locality || place.region || place.country || '';
          secondary = place.locality && place.region ? place.region : ((place.country || '') !== primary ? (place.country || '') : '');
        } else if (mode === 'area') {
          // Never the place's name (bms_place_public_labels()).
          primary = place.area_label || place.locality || place.region || place.country || '';
          var fromRegion = !place.area_label && !place.locality && !!place.region;
          var parts = [];
          if (place.locality && place.locality !== primary) parts.push(place.locality);
          if (place.region && !fromRegion && parts.indexOf(place.region) === -1) parts.push(place.region);
          secondary = parts.join(', ');
          if (!secondary && place.country && place.country !== primary) secondary = place.country;
        } else {
          primary = place.name || '';
          secondary = locationLine(place);
        }
        return { primary: primary, secondary: secondary, mode: mode };
      }

      function optionToPlace(option) {
        if (!option || !option.value) {
          return null;
        }
        return {
          id: parseInt(option.value, 10) || 0,
          name: option.getAttribute('data-place-name') || '',
          area_label: option.getAttribute('data-place-area') || '',
          locality: option.getAttribute('data-place-locality') || '',
          region: option.getAttribute('data-place-region') || '',
          country: option.getAttribute('data-place-country') || '',
          default_display_mode: option.getAttribute('data-place-mode') || 'exact'
        };
      }

      function ensureOption(place) {
        if (!select || !place || !place.id) {
          return null;
        }
        var option = select.querySelector('option[value="' + String(place.id) + '"]');
        if (!option) {
          option = document.createElement('option');
          option.value = String(place.id);
          select.appendChild(option);
        }
        option.setAttribute('data-place-name', place.name || '');
        option.setAttribute('data-place-area', place.area_label || '');
        option.setAttribute('data-place-locality', place.locality || '');
        option.setAttribute('data-place-region', place.region || '');
        option.setAttribute('data-place-country', place.country || '');
        option.setAttribute('data-place-mode', place.default_display_mode || 'exact');
        var labels = labelsFor(place, place.default_display_mode || 'exact');
        option.textContent = labels.primary + (labels.secondary ? ' · ' + labels.secondary : '');
        return option;
      }

      function closeCreateModal() {
        if (!createModal || createModal.hidden) {
          return;
        }
        createModal.hidden = true;
        document.body.classList.remove('local-places-modal-open');
        if (lastFocused && typeof lastFocused.focus === 'function') {
          lastFocused.focus();
        }
      }

      function openCreateModal() {
        if (!createModal) {
          return;
        }
        lastFocused = document.activeElement;
        createModal.hidden = false;
        setCreateStatus('', false);
        document.body.classList.add('local-places-modal-open');
        window.setTimeout(function () {
          if (newName) newName.focus();
        }, 0);
      }

      function showLabels(place, mode) {
        var labels = labelsFor(place, mode);
        if (!labels.primary) {
          // The post shows nothing of it this way, but it has a place.
          labels = { primary: place.name || place.area_label || locationLine(place) || 'Saved place', secondary: 'Not shown in the post this way' };
        }
        if (selectedPrimary) selectedPrimary.textContent = labels.primary;
        if (selectedSecondary) selectedSecondary.textContent = labels.secondary;
      }

      // The element that shows the chosen place says all of it, for the
      // composer's script, which keeps it in the browser with a text.
      function describe(place) {
        if (!selected) return;
        [['name', 'name'], ['area', 'area_label'], ['locality', 'locality'], ['region', 'region'], ['country', 'country']].forEach(function (part) {
          if (place) { selected.setAttribute('data-place-' + part[0], place[part[1]] || ''); } else { selected.removeAttribute('data-place-' + part[0]); }
        });
      }

      // A place picked here: the post takes a new copy of it when saved, and
      // shows it as the place's own setting says until Show as changes it.
      function setSelected(place, mode) {
        if (!place || !place.id) {
          clearSelected();
          return;
        }
        mode = mode || place.default_display_mode || 'exact';
        if (placeId) placeId.value = String(place.id);
        if (modeInput) modeInput.value = mode;
        if (pickedInput) pickedInput.value = '1';
        current = place;
        describe(place);
        showLabels(place, mode);
        if (showAs) showAs.hidden = false;
        if (selected) selected.classList.add('is-selected');
        if (change) change.hidden = false;
        if (remove) remove.hidden = false;
        if (pickerBody) pickerBody.hidden = true;
        if (search) search.value = '';
        clearPlaces();
        var option = ensureOption(place);
        if (select && option) select.value = String(place.id);
        if (toggle) {
          toggle.classList.add('is-active');
          toggle.setAttribute('aria-label', 'Change location');
          toggle.setAttribute('title', 'Change location');
        }
        closeCreateModal();
      }

      function clearSelected() {
        if (placeId) placeId.value = '';
        if (modeInput) modeInput.value = 'exact';
        if (pickedInput) pickedInput.value = '0';
        current = null;
        describe(null);
        if (showAs) showAs.hidden = true;
        if (select) select.value = '';
        if (selectedPrimary) selectedPrimary.textContent = '';
        if (selectedSecondary) selectedSecondary.textContent = '';
        if (selected) selected.classList.remove('is-selected');
        if (change) change.hidden = true;
        if (remove) remove.hidden = true;
        if (pickerBody) pickerBody.hidden = false;
        if (toggle) {
          toggle.classList.remove('is-active');
          toggle.setAttribute('aria-label', 'Add location');
          toggle.setAttribute('title', 'Add location');
        }
      }

      // Calls callback with the device's position, or onFailure, if given,
      // when there is none, after saying why.
      function requestPosition(callback, forCreate, onFailure) {
        var notify = forCreate ? setCreateStatus : setStatus;
        var failed = function (message) {
          notify(message, true);
          if (onFailure) onFailure();
        };
        if (!navigator.geolocation) {
          failed('This browser does not provide location access. You can still choose a saved place.');
          return;
        }
        notify('Finding your current location…', false);
        navigator.geolocation.getCurrentPosition(function (position) {
          var latitude = Number(position.coords.latitude);
          var longitude = Number(position.coords.longitude);
          var accuracy = Number(position.coords.accuracy || 0);
          callback(latitude, longitude, accuracy);
        }, function () {
          failed('Location permission was denied or the device could not provide a location.');
        }, { enableHighAccuracy: false, timeout: 10000, maximumAge: forCreate ? 0 : 60000 });
      }

      function clearPlaces() {
        if (nearbyResults) {
          nearbyResults.innerHTML = '';
          nearbyResults.hidden = true;
        }
      }

      // Lists places to choose from under title, or says none when there are
      // none; said is what the status line says beside them.
      function renderPlaces(places, title, none, said) {
        clearPlaces();
        if (!nearbyResults) {
          return;
        }
        if (!places || !places.length) {
          setStatus(none, false);
          return;
        }
        var heading = document.createElement('strong');
        heading.textContent = title;
        nearbyResults.appendChild(heading);
        places.forEach(function (place) {
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'local-places-nearby-result';
          var distance = typeof place.distance_meters === 'number' ? ' · ' + place.distance_meters + ' m' : '';
          button.textContent = (place.name || 'Saved place') + (locationLine(place) ? ' · ' + locationLine(place) : '') + distance;
          button.addEventListener('click', function () {
            setSelected(place, place.default_display_mode || 'exact');
            setStatus('Location attached to this post.', false);
            // As choosing from the list does, this changes the post.
            if (placeId) placeId.dispatchEvent(new Event('change', { bubbles: true }));
          });
          nearbyResults.appendChild(button);
        });
        nearbyResults.hidden = false;
        setStatus(said, false);
      }

      function renderNearby(places) {
        renderPlaces(places, 'Nearby saved places', 'No saved places were found nearby. Add a new place if needed.', 'Choose a nearby saved place.');
      }

      // Asks the places endpoint, with fields beside the form's token.
      function askPlaces(fields) {
        var body = new URLSearchParams();
        body.set('csrf_token', shared.csrfToken(form));
        Object.keys(fields).forEach(function (name) { body.set(name, fields[name]); });
        return window.fetch(nearbyEndpoint, {
          method: 'POST',
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
          body: body.toString()
        }).then(function (response) {
          return response.json().then(function (json) {
            if (!response.ok || !json || json.ok !== true) {
              throw new Error(json && json.message ? json.message : 'Saved places could not be loaded.');
            }
            return json;
          });
        });
      }

      // The saved places with what is typed in their name, all of them, not
      // only those the list above has.
      function findByName() {
        window.clearTimeout(searchTimer);
        var name = search.value.trim();
        var id = ++searchId;
        if (name === '' || !nearbyEndpoint || !window.fetch) {
          clearPlaces();
          setStatus('', false);
          return;
        }
        askPlaces({ name: name }).then(function (json) {
          if (id !== searchId) {
            return;
          }
          var places = json.places || [];
          renderPlaces(places, 'Saved places', 'No saved place has this in its name.', json.total > places.length ? 'The first ' + places.length + ' of ' + json.total + '. Type more of the name to find the others.' : 'Choose a saved place.');
        }).catch(function (error) {
          if (id === searchId) {
            setStatus(error && error.message ? error.message : 'Saved places could not be loaded.', true);
          }
        });
      }

      function findNearby() {
        if (!nearbyEndpoint || !window.fetch) {
          setStatus('Nearby search is unavailable in this browser. You can still choose a saved place.', true);
          return;
        }
        if (nearbyButton) nearbyButton.disabled = true;
        var nearbyReady = function () {
          if (nearbyButton) nearbyButton.disabled = false;
        };
        requestPosition(function (latitude, longitude, accuracy) {
          askPlaces({ latitude: String(latitude), longitude: String(longitude), accuracy: String(accuracy) }).then(function (json) {
            renderNearby(json.places || []);
          }).catch(function (error) {
            setStatus(error && error.message ? error.message : 'Nearby places could not be loaded.', true);
          }).finally(nearbyReady);
        }, false, nearbyReady);
      }

      // A new place gets the position of the moment it is saved.
      function saveCurrentPlace() {
        if (!saveEndpoint || !window.fetch) {
          setStatus('Saving places is unavailable in this browser.', true);
          return;
        }
        if (saving) {
          return;
        }
        var nameMissing = function () {
          if (newName && newName.value.trim()) {
            return false;
          }
          setCreateStatus('Enter a place name before saving.', true);
          if (newName) newName.focus();
          return true;
        };
        if (nameMissing()) {
          return;
        }
        saving = true;
        if (saveButton) saveButton.disabled = true;
        var done = function () {
          saving = false;
          if (saveButton) saveButton.disabled = false;
        };
        var saveWithCoordinates = function (latitude, longitude) {
          // Closed while the position was found, or the name taken out.
          if ((createModal && createModal.hidden) || nameMissing()) {
            done();
            return;
          }
          var name = newName.value.trim();
          var publicLabel = newPublicLabel ? newPublicLabel.value.trim() : '';
          setCreateStatus('Saving this place locally…', false);
          var body = new URLSearchParams();
          body.set('csrf_token', shared.csrfToken(form));
          body.set('name', name);
          body.set('category', 'other');
          body.set('area_label', '');
          body.set('locality', publicLabel);
          body.set('region', '');
          body.set('country', '');
          body.set('default_display_mode', 'exact');
          body.set('latitude', String(latitude));
          body.set('longitude', String(longitude));
          window.fetch(saveEndpoint, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
            body: body.toString()
          }).then(function (response) {
            return response.json().then(function (json) {
              if (!response.ok || !json || json.ok !== true) {
                throw new Error(json && json.message ? json.message : 'The place could not be saved.');
              }
              return json.place;
            });
          }).then(function (place) {
            setSelected(place, place.default_display_mode || 'exact');
            setStatus('Place saved locally and attached to this post.', false);
            if (newName) newName.value = '';
            if (newPublicLabel) newPublicLabel.value = '';
          }).catch(function (error) {
            setCreateStatus(error && error.message ? error.message : 'The place could not be saved.', true);
          }).finally(done);
        };
        requestPosition(saveWithCoordinates, true, done);
      }

      function setOpen(isOpen) {
        picker.hidden = !isOpen;
        if (toggle) toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      }
      if (toggle) {
        toggle.addEventListener('click', function (event) {
          event.preventDefault();
          setOpen(picker.hidden);
        });
      }
      picker.bonumarkChoose = function (place, mode) {
        setSelected(place, mode);
        setOpen(!!place);
      };
      if (select) {
        select.addEventListener('change', function () {
          var place = optionToPlace(select.options[select.selectedIndex]);
          if (!place) {
            clearSelected();
            return;
          }
          setSelected(place, place.default_display_mode || 'exact');
          setStatus('Location attached to this post.', false);
        });
      }
      if (modeInput) {
        modeInput.addEventListener('change', function () {
          if (current) showLabels(current, modeInput.value);
        });
      }
      if (change) {
        change.addEventListener('click', function () {
          if (pickerBody) pickerBody.hidden = false;
          if (select) {
            // So that choosing the same place again is a choice too.
            select.value = '';
            select.focus();
          }
        });
      }
      if (remove) {
        remove.addEventListener('click', function () {
          clearSelected();
          setStatus('Location removed from this post.', false);
        });
      }
      if (search) {
        search.addEventListener('input', function () {
          window.clearTimeout(searchTimer);
          searchTimer = window.setTimeout(findByName, 250);
        });
        search.addEventListener('keydown', function (event) {
          if (event.key === 'Enter') {
            event.preventDefault();
            findByName();
          }
        });
      }
      if (nearbyButton) nearbyButton.addEventListener('click', findNearby);
      if (createOpen) createOpen.addEventListener('click', openCreateModal);
      createCloseButtons.forEach(function (button) {
        button.addEventListener('click', closeCreateModal);
      });
      if (saveButton) saveButton.addEventListener('click', saveCurrentPlace);
      if (createModal) {
        createModal.addEventListener('keydown', function (event) {
          if (event.key === 'Enter' && event.target && event.target.tagName === 'INPUT') {
            event.preventDefault();
            saveCurrentPlace();
          }
        });
      }
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && createModal && !createModal.hidden) {
          closeCreateModal();
        }
      });
    });
  }

  // Chooses place in form's picker, shown as mode, or none.
  function choosePlace(form, place, mode) {
    var picker = form.querySelector('[data-local-places]');
    if (picker && picker.bonumarkChoose) {
      picker.bonumarkChoose(place, mode);
    }
  }

  window.BonumarkLocalPlaces = { setup: setupLocalPlaces, choose: choosePlace };

  function setupDocument() {
    setupLocalPlaces(document);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', setupDocument);
  } else {
    setupDocument();
  }
}());
