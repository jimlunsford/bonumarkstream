<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_settings');

$timezones = DateTimeZone::listIdentifiers();
// PHP still knows zones that were renamed since, such as Europe/Kiev, but
// leaves them out of its list. The site's own is a choice, and stays chosen,
// also when this server's PHP doesn't know it: a save of something else
// doesn't change it.
$storedTimezone = trim((string)bms_setting_or_config('timezone'));
if ($storedTimezone !== '' && !in_array($storedTimezone, $timezones, true)) {
    $timezones[] = $storedTimezone;
    sort($timezones, SORT_STRING);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    // Change the site's address from http to https: the form below, shown
    // while this page is open over HTTPS and the address says http.
    if (bms_request_text($_POST, 'action') === 'use_https') {
        try {
            if (bms_site_https_state() === 'ready') {
                bms_check_current_password(bms_current_user(), bms_request_text($_POST, 'current_password'), 'Enter your current password to change the site\'s address. Nothing was changed.');
            }
            $address = bms_use_https_site_address();
            bms_flash('The site\'s address is now ' . $address . '.', 'success');
        } catch (Throwable $e) {
            if (bms_bonumark_exception_message($e) === '') {
                bms_log_admin_exception('settings', $e);
            }
            bms_admin_flash_exception($e, 'Could not change the site\'s address. Please try again.');
        }
        bms_redirect(bms_admin_url('settings.php'));
    }
    // Change the site's address to the one this page is open at: the form
    // below, shown while the two differ.
    if (bms_request_text($_POST, 'action') === 'use_open_address') {
        try {
            if (bms_site_move() !== null) {
                bms_check_current_password(bms_current_user(), bms_request_text($_POST, 'current_password'), 'Enter your current password to change the site\'s address. Nothing was changed.');
            }
            $address = bms_use_open_site_address(bms_request_text($_POST, 'open_address'));
            bms_flash('The site\'s address is now ' . $address . '.', 'success');
        } catch (Throwable $e) {
            if (bms_bonumark_exception_message($e) === '') {
                bms_log_admin_exception('settings', $e);
            }
            bms_admin_flash_exception($e, 'Could not change the site\'s address. Please try again.');
        }
        bms_redirect(bms_admin_url('settings.php'));
    }
    $siteName = trim((string)($_POST['site_name'] ?? 'Bonumark Stream'));
    $tagline = bms_sanitize_site_identity_html((string)($_POST['site_tagline'] ?? ''));
    $timezone = (string)($_POST['timezone'] ?? 'UTC');
    $adminEmail = trim((string)($_POST['site_admin_email'] ?? ''));
    if ($siteName === '') {
        $siteName = 'Bonumark Stream';
    }
    if (!in_array($timezone, $timezones, true)) {
        $timezone = 'UTC';
    }
    // Only what was changed in this form is stored: a tab left open keeps
    // what another one saved since (bms_settings_field_changed()).
    $emailChanged = bms_settings_field_changed('site_admin_email');
    if ($emailChanged && $adminEmail !== '' && !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        bms_flash('Enter a valid admin email address or leave it blank.', 'error');
        bms_redirect(bms_admin_url('settings.php'));
    }
    // Mail is sent from the Admin email while Mail's From Email is blank
    // (bms_mail_settings()), so a new one needs the account's current
    // password, as a new From Email does. The saved one is the one this
    // page shows.
    if ($emailChanged && $adminEmail !== trim((string)bms_setting_or_config('site_admin_email', (string)(bms_current_user()['email'] ?? '')))) {
        try {
            bms_check_current_password(bms_current_user(), (string)($_POST['current_password'] ?? ''), 'Enter your current password to save a new Admin email. Nothing was changed.');
        } catch (Throwable $e) {
            if (!$e instanceof RuntimeException) {
                bms_log_admin_exception('settings', $e);
            }
            bms_admin_flash_exception($e, 'Your current password could not be checked. Nothing was changed.');
            bms_redirect(bms_admin_url('settings.php'));
        }
    }
    try {
        bms_set_changed_settings(['site_name' => $siteName, 'site_tagline' => $tagline, 'timezone' => $timezone, 'site_admin_email' => $adminEmail]);
        if (bms_settings_field_changed('timezone')) {
            bms_apply_site_timezone($timezone);
        }
        bms_flash('General settings saved. Site identity and timezone updates are active.', 'success');
        bms_redirect(bms_admin_url('settings.php'));
    } catch (Throwable $e) {
        bms_log_admin_exception('settings', $e);
        bms_admin_flash_exception($e, 'Could not save settings. Please try again.');
    }
}

$siteName = (string)bms_setting_or_config('site_name');
$tagline = bms_site_identity_field_text((string)bms_setting_or_config('site_tagline'));
$timezone = in_array($storedTimezone, $timezones, true) ? $storedTimezone : 'UTC';
$unknownTimezone = bms_unknown_site_timezone();
$adminEmail = (string)bms_setting_or_config('site_admin_email', (string)(bms_current_user()['email'] ?? ''));
$baseUrl = (string)bms_setting_or_config('base_url');
$basePath = (string)bms_setting_or_config('base_path');
$move = bms_site_move();
$httpsState = $move === null ? bms_site_https_state() : '';
$httpsUrl = $httpsState === 'ready' ? 'https' . substr($baseUrl, 4) : '';

bms_admin_header('General settings');
?>
<div class="settings-general">
  <?php if ($move !== null): ?>
  <section class="panel settings-attention-panel is-warning settings-site-address" aria-labelledby="site-address-heading">
    <h2 id="site-address-heading" class="heading-flush">Admin is open at another address than the site's.</h2>
    <p>This page is open at <strong><?= htmlspecialchars($move['open'], ENT_QUOTES, 'UTF-8') ?></strong>, and the site's address is <strong><?= htmlspecialchars($move['stored'] !== '' ? $move['stored'] : 'not set', ENT_QUOTES, 'UTF-8') ?></strong>. If the site moved here, change its address. If it didn't, open Admin at the site's own address, and nothing needs to change.</p>
    <p>When you change it:</p>
    <ul>
      <li>The site's links, canonical and share addresses, the feeds, the sitemap and robots.txt use the new address.</li>
      <li>So do the links the site emails, such as password resets.</li>
      <li>Feed readers may show existing posts as new once, because the feeds use a post's full address as its ID.</li>
      <li>Links you wrote in posts and Pages with the old address in full, or with its folder, stay as you wrote them.</li>
    </ul>
    <?php if (!str_starts_with($move['open'], 'https://')): ?>
    <p>This page isn't open over HTTPS, so the new address starts with http. If the site has HTTPS here, open Admin over HTTPS first.</p>
    <?php endif; ?>
    <?php if (bms_activitypub_enabled()): ?>
    <p><strong>ActivityPub is on.</strong> Followers on other servers follow the site at its old address, and keep it: they don't move with the site, and have to follow it again at the new one. ActivityPub needs an https address at the top of its domain, not in a folder.</p>
    <p><strong>What you want taken down or changed on other servers, do first,</strong> and wait until it is sent. After the change, nothing here can take down or change what your old followers' servers hold, and new posts reach only those who follow the new address.</p>
    <?php endif; ?>
    <form method="post" class="settings-general-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="use_open_address">
      <input type="hidden" name="open_address" value="<?= htmlspecialchars($move['open'], ENT_QUOTES, 'UTF-8') ?>">
      <div class="settings-general-field">
        <label for="site_address_current_password">Your current password</label>
        <input type="password" id="site_address_current_password" name="current_password" autocomplete="current-password" required>
      </div>
      <div class="settings-general-actions">
        <button type="submit">Use this address</button>
      </div>
    </form>
  </section>
  <?php elseif ($httpsState === 'ready'): ?>
  <section class="panel settings-attention-panel is-warning settings-site-https" aria-labelledby="site-https-heading">
    <h2 id="site-https-heading" class="heading-flush">The site's address still says http.</h2>
    <p>This page is open over HTTPS, and the site's address is <strong><?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?></strong>. Links the site emails, such as password resets, already say https. Its public addresses say http until you change the address to <strong><?= htmlspecialchars($httpsUrl, ENT_QUOTES, 'UTF-8') ?></strong>.</p>
    <p>When you do:</p>
    <ul>
      <li>Canonical and share addresses, the feeds, the sitemap and robots.txt change to https.</li>
      <li>Feed readers may show existing posts as new once, because the feeds use a post's full address as its ID.</li>
      <li>ActivityPub, which needs an https address, can be turned on after.</li>
    </ul>
    <p>Nothing else about the address changes.</p>
    <form method="post" class="settings-general-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="use_https">
      <div class="settings-general-field">
        <label for="site_https_current_password">Your current password</label>
        <input type="password" id="site_https_current_password" name="current_password" autocomplete="current-password" required>
      </div>
      <div class="settings-general-actions">
        <button type="submit">Change the address to https</button>
      </div>
    </form>
  </section>
  <?php elseif ($httpsState !== ''): ?>
  <section class="panel settings-attention-panel is-warning settings-site-https" aria-labelledby="site-https-heading">
    <h2 id="site-https-heading" class="heading-flush">The site's address still says http.</h2>
    <p><?= htmlspecialchars(bms_site_https_notice(), ENT_QUOTES, 'UTF-8') ?></p>
  </section>
  <?php endif; ?>
  <form method="post" class="settings-general-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <?= bms_settings_shown_inputs(['site_name' => $siteName, 'site_tagline' => $tagline, 'site_admin_email' => $adminEmail, 'timezone' => $timezone]) ?>
    <div class="settings-general-field">
      <label for="site_name">Site name</label>
      <input type="text" id="site_name" name="site_name" value="<?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?>" maxlength="160" required>
    </div>
    <div class="settings-general-field">
      <label for="site_tagline">Tagline</label>
      <input type="text" id="site_tagline" name="site_tagline" value="<?= htmlspecialchars($tagline, ENT_QUOTES, 'UTF-8') ?>" maxlength="500" aria-describedby="site-tagline-help">
      <p class="field-help" id="site-tagline-help">Plain text and safe links are allowed.</p>
    </div>
    <div class="settings-general-field">
      <label for="site_admin_email">Admin email</label>
      <input type="email" id="site_admin_email" name="site_admin_email" value="<?= htmlspecialchars($adminEmail, ENT_QUOTES, 'UTF-8') ?>" maxlength="190" aria-describedby="site-admin-email-help">
      <p class="field-help" id="site-admin-email-help">Default contact and fallback for Mail. Optional.</p>
    </div>
    <div class="settings-general-field">
      <label for="general_current_password">Your current password</label>
      <input type="password" id="general_current_password" name="current_password" autocomplete="current-password" aria-describedby="general-current-password-help">
      <p class="field-help" id="general-current-password-help">Needed only to save a new Admin email.</p>
    </div>
    <div class="settings-general-field">
      <label for="timezone">Timezone</label>
      <select id="timezone" name="timezone" aria-describedby="timezone-identifier<?= $unknownTimezone !== '' ? ' timezone-unknown' : '' ?> timezone-help" data-settings-timezone>
        <?php foreach ($timezones as $tz): ?>
          <option value="<?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?>" <?= $tz === $timezone ? 'selected' : '' ?>><?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?></option>
        <?php endforeach; ?>
      </select>
      <p class="field-help settings-timezone-identifier" id="timezone-identifier"><span data-settings-timezone-label>Saved timezone: </span><span data-settings-timezone-value><?= htmlspecialchars($timezone, ENT_QUOTES, 'UTF-8') ?></span></p>
      <?php if ($unknownTimezone !== ''): ?><p class="field-help settings-timezone-unknown" id="timezone-unknown"><strong><?= htmlspecialchars(bms_unknown_timezone_text($unknownTimezone), ENT_QUOTES, 'UTF-8') ?></strong></p><?php endif; ?>
      <p class="field-help" id="timezone-help">Used for public dates, scheduled content and Admin timestamps.</p>
    </div>
    <div class="settings-general-actions">
      <p class="settings-timezone-warning">Timezone changes take effect immediately after saving.</p>
      <button type="submit">Save changes</button>
    </div>
  </form>

  <details class="settings-installation-details">
    <summary>Installation details<span>Site URL and base path. Read only.</span></summary>
    <dl>
      <div><dt>Site URL</dt><dd><?= htmlspecialchars($baseUrl !== '' ? $baseUrl : 'Auto-detected during install', ENT_QUOTES, 'UTF-8') ?></dd></div>
      <div><dt>Base path</dt><dd><?= htmlspecialchars($basePath !== '' ? $basePath : '/', ENT_QUOTES, 'UTF-8') ?></dd></div>
    </dl>
  </details>
  <p class="settings-general-identity"><a href="<?= htmlspecialchars(bms_admin_url('site-identity.php'), ENT_QUOTES, 'UTF-8') ?>">Open Site identity</a></p>
</div>
<?php bms_admin_footer(); ?>
