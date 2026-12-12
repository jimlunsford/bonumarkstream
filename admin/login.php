<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/appearance.php';
require_once __DIR__ . '/../_bonumark_stream/app/pwa.php';

bms_require_installed();

// Return to the page that asked for sign-in when it is a path on this site;
// otherwise, and by default, to the Dashboard.
$returnTo = bms_stream_safe_return_url((string)($_POST['return_to'] ?? $_GET['return_to'] ?? ''), bms_admin_url());
if (bms_is_logged_in()) {
    bms_redirect($returnTo);
}

$error = '';
$username = (string)($_POST['username'] ?? '');
$rememberAvailable = bms_remember_login_enabled();
$remember = $rememberAvailable && !empty($_POST['remember_me']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf('admin-login');
    if (bms_attempt_login($username, $_POST['password'] ?? '', $remember)) {
        bms_redirect($returnTo);
    }
    $error = 'That username and password did not work, or too many failed attempts were made.';
}
$styleUrl = htmlspecialchars(bms_asset_url('assets/style.css'), ENT_QUOTES, 'UTF-8');
$adminStyleUrl = htmlspecialchars(bms_asset_url('assets/admin.css'), ENT_QUOTES, 'UTF-8');
$adminShellStyleUrl = htmlspecialchars(bms_asset_url('assets/admin-shell.css'), ENT_QUOTES, 'UTF-8');
$signOutScriptUrl = htmlspecialchars(bms_asset_url('assets/sign-out.js'), ENT_QUOTES, 'UTF-8');
// The site's icon, or the empty icon other pages name when it has none
// (bms_site_favicon_tags()).
$faviconTags = bms_site_favicon_tags();
$pwaTags = bms_pwa_meta_tags();
// Showing the form starts no session: it carries a signed token instead.
$csrfToken = bms_form_token('admin-login');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Bonumark Stream Login</title>
<?= $faviconTags ?><?= $pwaTags ?>  <link rel="stylesheet" href="<?= $styleUrl ?>">
  <link rel="stylesheet" href="<?= $adminStyleUrl ?>">
  <link rel="stylesheet" href="<?= $adminShellStyleUrl ?>">
  <script src="<?= $signOutScriptUrl ?>" defer></script>
</head>
<body class="bonumark-admin-login">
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
      <p class="field-help">Keeps this browser signed in for up to <?= htmlspecialchars((string)bms_remember_login_days(), ENT_QUOTES, 'UTF-8') ?> days unless you log out, change or reset your password, or sign out other devices.</p>
      <?php endif; ?>
      <button type="submit">Log in</button>
      <p class="meta">The admin account is created during installation. There is no default password.</p>
      <p class="meta"><a href="<?= htmlspecialchars(bms_url_path('account.php?action=forgot'), ENT_QUOTES, 'UTF-8') ?>">Forgot your password?</a></p>
    </form>
  </main>
</body>
</html>
