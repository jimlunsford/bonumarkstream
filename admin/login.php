<?php
// Signing in to reach Upgrade works while an upgrade that was stopped keeps
// the other pages waiting.
if (is_string($_POST['return_to'] ?? $_GET['return_to'] ?? null) && str_contains($_POST['return_to'] ?? $_GET['return_to'], '/admin/upgrade.php')) {
    require_once __DIR__ . '/../_bonumark_stream/app/upgrade-under-way.php';
}
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/appearance.php';
require_once __DIR__ . '/../_bonumark_stream/app/pwa.php';

bms_require_installed();

// Return to the page that asked for sign-in when it is a path on this site;
// otherwise, and by default, to the Dashboard.
$returnTo = bms_stream_safe_return_url(bms_request_text($_POST, 'return_to', bms_request_text($_GET, 'return_to')), bms_admin_url());
if (bms_is_logged_in()) {
    bms_redirect($returnTo);
}

$error = '';
$username = bms_request_text($_POST, 'username');
$rememberAvailable = bms_remember_login_enabled();
$remember = $rememberAvailable && !empty($_POST['remember_me']);
$signOutOthers = !empty($_POST['sign_out_others']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf('admin-login');
    try {
        if (bms_attempt_login($username, bms_request_text($_POST, 'password'), $remember, $signOutOthers)) {
            bms_note_admin_folder();
            bms_redirect($returnTo);
        }
        $error = bms_sign_in_could_not_finish() ? bms_sign_in_again_message() : 'That username and password did not work, or too many failed attempts were made.';
    } catch (Throwable $e) {
        // The database refused a step of the sign-in. The account page's
        // form says the same.
        bms_log_admin_exception('sign-in', $e);
        $error = bms_admin_exception_message($e, BMS_PUBLIC_FAILURE_NOTICE);
    }
}
$signOutScriptUrl = htmlspecialchars(bms_admin_asset_url('assets/sign-out.js'), ENT_QUOTES, 'UTF-8');
// Showing the form starts no session: it carries a signed token instead.
$csrfToken = bms_form_token('admin-login');
// The page header the installer shares, with the site's icon.
echo bms_sign_in_page_head('Bonumark Stream Login', bms_pwa_meta_tags(), '  <script src="' . $signOutScriptUrl . '"' . bms_sign_out_script_attribute() . ' defer></script>' . "\n");
?>
  <main class="admin-wrap narrow">
    <h1>Bonumark Stream Login</h1>
    <?php if ($error): ?><div class="flash error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if (bms_share_target_return_is_held($returnTo)): ?><div class="flash" role="status">Sign in to finish sharing. What you shared opens in a new post for you to edit, and is kept for 15 minutes.</div><?php endif; ?>
    <form method="post" class="panel">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnTo, ENT_QUOTES, 'UTF-8') ?>">
      <label for="username">Username</label>
      <input id="username" type="text" name="username" value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" required autofocus>
      <label for="password">Password</label>
      <input id="password" type="password" name="password" autocomplete="current-password" required>
      <?php if ($rememberAvailable): ?>
      <label class="checkbox-line" for="remember_me">
        <input id="remember_me" type="checkbox" name="remember_me" value="1" <?= $remember ? 'checked' : '' ?>>
        <span>Remember this device</span>
      </label>
      <p class="field-help">Keeps this browser signed in for <?= htmlspecialchars((string)bms_remember_login_days(), ENT_QUOTES, 'UTF-8') ?> days after it was last used, unless you log out, change or reset your password, or sign out other devices.</p>
      <?php endif; ?>
      <label class="checkbox-line" for="sign_out_others">
        <input id="sign_out_others" type="checkbox" name="sign_out_others" value="1" aria-describedby="sign_out_others_help" <?= $signOutOthers ? 'checked' : '' ?>>
        <span>Sign out every other device</span>
      </label>
      <p id="sign_out_others_help" class="field-help">Signs out every other browser and remembered device of this account as you sign in, and stops its unused password reset links.</p>
      <button type="submit">Log in</button>
      <p class="meta">The admin account is created during installation. There is no default password.</p>
      <p class="meta"><a href="<?= htmlspecialchars(bms_url_path('account.php?action=forgot'), ENT_QUOTES, 'UTF-8') ?>">Forgot your password?</a></p>
    </form>
  </main>
</body>
</html>
