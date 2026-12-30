<?php
/**
 * Signed-in sessions, their form token and their install: HTTP regression
 * test (Work 66B).
 *
 * On disposable installs:
 *
 * - A session that already holds a form token gets a new one when it signs
 *   in, on the Admin sign-in page and on the account page, and when a
 *   remembered device signs it back in. A form posted with the token it
 *   held before is refused.
 * - A password change gives the session that made it a new form token too.
 * - Two installs share PHP's session store. A session signed in on one is
 *   not signed in on the other, though the account ids and credential
 *   generations match, and the install that signed it in still accepts it.
 * - A session signed in before sessions carried the install's fingerprint
 *   is signed out once, and keeps the rest of what it holds: the owner who
 *   signs in again on the page Admin > Upgrade opened after an upgrade sees
 *   the upgrade complete. A remembered device signs such a session back in.
 * - A notice that waits for the next page is shown only to the account it was
 *   made for (Work 93): not to one that signs in in the same browser after
 *   the first was signed out from another device. The first, signing in
 *   again, has it.
 *
 * Each planted session is a session file written in the store, as a visitor
 * gets one from the site, with the record of the cookie the site sent for
 * it, or as an earlier version wrote it.
 *
 * BMS_SESSION_BINDING_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SESSION_BINDING_TEST_SOURCE') ?: dirname(__DIR__), '/');
const SB_COOKIE = 'bms_session_root';
const SB_PASSWORD = 'Session-Binding-Passphrase-66b';

/**
 * Write a session file holding $data in $site's session store; returns its
 * id. With $earlier, it is a session as an earlier version wrote it.
 * Without, it also holds the record of the cookie the site sent for it, as
 * a session the site gives a visitor over HTTP does.
 */
function sb_plant(string $site, array $data, bool $earlier = false): string
{
    if (!$earlier) {
        $data['bms_session_cookie'] = SB_COOKIE . '; path=/; HttpOnly; SameSite=Lax';
    }
    $id = bin2hex(random_bytes(16));
    $encoded = '';
    foreach ($data as $key => $value) {
        $encoded .= $key . '|' . serialize($value);
    }
    file_put_contents(bts_site($site)['root'] . '/sessions/sess_' . $id, $encoded);
    return $id;
}

/** What a session file holds, as stored, or '' when there is none. */
function sb_stored(string $site, string $id): string
{
    clearstatcache();
    $file = bts_site($site)['root'] . '/sessions/sess_' . $id;
    return is_file($file) ? (string)file_get_contents($file) : '';
}

/** The session a signed-in owner had before sessions carried an install fingerprint. */
function sb_earlier_owner_session(string $site, array $more = []): array
{
    return array_merge([
        'csrf_token' => bin2hex(random_bytes(32)),
        'bms_logged_in' => true,
        'bms_user_id' => (int)(bts_row($site, 'users', 'username = ?', ['owner'])['id'] ?? 0),
        'bms_session_version' => 1,
        'bms_signed_in_at' => time() - 60,
    ], $more);
}

/** The HTTP status of the Dashboard: 200 signed in, 302 to the sign-in page otherwise. */
function sb_dashboard(string $site, array &$jar): array
{
    return bts_request($site, '/admin/index.php', $jar);
}

/** The form token a page carries. */
function sb_token(array $page): string
{
    return bts_token($page['body']);
}

/** Post the Admin sign-out form with $token; true when it signs the session out. */
function sb_sign_out_with(string $site, array &$jar, string $token): bool
{
    $response = bts_request($site, '/admin/logout.php', $jar, ['csrf_token' => $token]);
    return $response['status'] === 302 && str_contains($response['location'], '/admin/login.php');
}

$site = bts_site_start(['source' => $source, 'accounts' => ['changer' => 'commenter'], 'config' => ['trusted_proxies' => ['127.0.0.1']]]);
$sharedStore = bts_site($site)['root'] . '/sessions';
$sibling = bts_site_start(['source' => $source, 'php_ini' => ['session.save_path=' . $sharedStore]]);

bts_section('Signing in gives the session a new form token', static function () use ($site): void {
    foreach (['/admin/login.php' => [], '/account.php' => ['action' => 'login']] as $path => $fields) {
        $planted = bin2hex(random_bytes(32));
        $jar = [SB_COOKIE => sb_plant($site, ['csrf_token' => $planted])];
        $form = bts_request($site, $path, $jar);
        bts_check(sb_token($form) === $planted, $path . ': the sign-in form carries the token the session held');
        $signIn = bts_request($site, $path, $jar, ['csrf_token' => $planted] + $fields + ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD]);
        bts_check($signIn['status'] === 302 && sb_dashboard($site, $jar)['status'] === 200, $path . ': the owner signs in');
        $token = sb_token(sb_dashboard($site, $jar));
        bts_check($token !== '' && $token !== $planted, $path . ': the signed-in session has a new form token');
        bts_check(!sb_sign_out_with($site, $jar, $planted) && sb_dashboard($site, $jar)['status'] === 200, $path . ': a form posted with the token the session held before is refused');
        bts_check(sb_sign_out_with($site, $jar, $token), $path . ': the new token is accepted');
    }
});

bts_section('A password change gives the session a new form token', static function () use ($site): void {
    $jar = bts_login($site, 'changer', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $before = bts_token(bts_request($site, '/account.php', $jar)['body'], 'password');
    bts_request($site, '/account.php', $jar, ['csrf_token' => $before, 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD, 'new_password' => SB_PASSWORD, 'confirm_password' => SB_PASSWORD]);
    bts_check(password_verify(SB_PASSWORD, (string)(bts_row($site, 'users', 'username = ?', ['changer'])['password_hash'] ?? '')), 'The password changes');
    $after = bts_token(bts_request($site, '/account.php', $jar)['body'], 'password');
    bts_check($after !== $before, 'The session that changed it has a new form token');
    $refused = bts_request($site, '/account.php', $jar, ['csrf_token' => $before, 'action' => 'logout']);
    bts_check($refused['status'] === 403 && str_contains(bts_request($site, '/account.php', $jar)['body'], 'Your account'), 'A form posted with the token from before the change is refused, and the session stays signed in');
});

bts_section('A remembered device that signs a session back in gives it a new form token', static function () use ($site): void {
    $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    $planted = bin2hex(random_bytes(32));
    $jar = [SB_COOKIE => sb_plant($site, ['csrf_token' => $planted]), 'bms_remember' => (string)$remembered['bms_remember']];
    $page = sb_dashboard($site, $jar);
    bts_check($page['status'] === 200, 'The remembered device signs the session in');
    bts_check(sb_token($page) !== $planted && !sb_sign_out_with($site, $jar, $planted), 'The session has a new form token, and the one it held is refused');
});

bts_section('A session signed in on another install is not signed in here', static function () use ($site, $sibling): void {
    bts_check(bts_row($site, 'users', 'username = ?', ['owner'])['id'] === bts_row($sibling, 'users', 'username = ?', ['owner'])['id'], 'Both installs\' owners have the same account id');
    $here = bts_login($site);
    $id = (string)$here[SB_COOKIE];
    bts_check(sb_dashboard($site, $here)['status'] === 200, 'The install that signed the session in accepts it');
    $there = [SB_COOKIE => $id];
    $response = sb_dashboard($sibling, $there);
    bts_check($response['status'] === 302 && str_contains($response['location'], '/admin/login.php'), 'The other install, reading the same session from the shared store, sends it to sign in (HTTP ' . $response['status'] . ')');
    $back = bts_login($sibling);
    $copy = [SB_COOKIE => (string)$back[SB_COOKIE]];
    bts_check(sb_dashboard($sibling, $back)['status'] === 200 && sb_dashboard($site, $copy)['status'] === 302, 'The same holds the other way round');
});

bts_section('A session signed in before sessions carried the install fingerprint ends once', static function () use ($site): void {
    $version = trim((string)file_get_contents(bts_site($site)['root'] . '/VERSION'));
    $completed = ['from' => '0.8.7', 'to' => $version, 'migrations' => [], 'backup' => ''];
    $id = sb_plant($site, sb_earlier_owner_session($site, ['completed_upgrade' => $completed]), true);
    $jar = [SB_COOKIE => $id];
    $finish = bts_request($site, '/admin/upgrade.php?post_upgrade=1', $jar);
    bts_check($finish['status'] === 302 && str_contains($finish['location'], '/admin/login.php?return_to='), 'The page an upgrade opens sends the earlier session to sign in, and back afterwards');
    // A sign-in from before the site recorded its session cookie gets a new
    // ID at its next visit.
    $renewed = (string)($jar[SB_COOKIE] ?? '');
    bts_check($renewed !== '' && $renewed !== $id, 'The earlier session gets a new ID');
    bts_check(str_contains(sb_stored($site, $renewed), 'completed_upgrade|') && !str_contains(sb_stored($site, $renewed), 'bms_logged_in|'), 'The session is signed out and keeps the rest of what it holds');
    $form = bts_request($site, '/admin/login.php?return_to=' . rawurlencode('/admin/upgrade.php?post_upgrade=1'), $jar);
    $signIn = bts_request($site, '/admin/login.php', $jar, array_merge(bts_form_fields($form['body'], 'name="username"'), ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD]));
    bts_check($signIn['status'] === 302 && str_contains($signIn['location'], '/admin/upgrade.php?post_upgrade=1'), 'Signing in again returns the owner to that page');
    $done = bts_request($site, '/admin/upgrade.php?post_upgrade=1', $jar);
    $dashboard = sb_dashboard($site, $jar);
    bts_check($done['status'] === 302 && $dashboard['status'] === 200 && str_contains($dashboard['body'], 'Upgrade complete. Bonumark Stream moved from v0.8.7 to v' . $version . '.'), 'The owner sees the upgrade complete');
    bts_check(sb_dashboard($site, $jar)['status'] === 200, 'The session stays signed in afterwards');

    $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    $id = sb_plant($site, sb_earlier_owner_session($site), true);
    $jar = [SB_COOKIE => $id, 'bms_remember' => (string)$remembered['bms_remember']];
    bts_check(sb_dashboard($site, $jar)['status'] === 200, 'A remembered device signs an earlier session back in');
    bts_check(sb_dashboard($site, $jar)['status'] === 200 && str_contains(sb_stored($site, (string)$jar[SB_COOKIE]), 'bms_install|'), 'From then on the session carries the install fingerprint');
});

bts_section('A notice waits for the account it was made for', static function () use ($site): void {
    bts_run($site, "bms_set_setting('registration_mode', 'invite');\nbts_out(true);");
    // The owner makes an invite code, whose notice the next Admin page shows,
    // and is signed out from another device before it opens. $then signs in.
    $waiting = static function (string $username, string $password, string $signInPath) use ($site): array {
        $jar = bts_login($site);
        $page = bts_request($site, '/admin/registration.php', $jar);
        $made = bts_request($site, '/admin/registration.php', $jar, ['csrf_token' => sb_token($page), 'action' => 'create_invite', 'label' => 'For a friend', 'max_uses' => '1', 'expires_at' => '']);
        $other = bts_login($site);
        $account = bts_request($site, '/admin/user.php', $other);
        bts_request($site, '/admin/user.php', $other, ['csrf_token' => sb_token($account), 'action' => 'sign_out_other_devices']);
        $form = bts_form_fields(bts_request($site, $signInPath, $jar)['body'], 'name="password"');
        $signIn = bts_request($site, $signInPath, $jar, array_merge($form, ['username' => $username, 'password' => $password]));
        $seen = '';
        foreach (['/account.php', '/', '/admin/index.php', '/admin/registration.php'] as $path) {
            $seen .= bts_request($site, $path, $jar)['body'];
        }
        return [$made['status'], $signIn['status'], substr_count($seen, 'Invite code created:')];
    };
    foreach (['/account.php', '/admin/login.php'] as $path) {
        bts_check_same($waiting('owner', BTS_OWNER_PASSWORD, $path), [302, 302, 1], 'The owner signs in again at ' . $path . ': the notice is there, once');
        bts_check_same($waiting('changer', SB_PASSWORD, $path), [302, 302, 0], 'A commenter signs in there in the owner\'s place: no page has it');
    }

    // The account page's own: the answer to its form waits, and the browser
    // is signed out from another device before the next page.
    foreach (['changer' => [SB_PASSWORD, 1], 'owner' => [BTS_OWNER_PASSWORD, 0]] as $username => [$password, $times]) {
        $jar = bts_login($site, 'changer', SB_PASSWORD, ['path' => '/account.php']);
        $form = bts_form_fields(bts_request($site, '/account.php', $jar)['body'], 'value="account_details"');
        $saved = bts_request($site, '/account.php', $jar, $form)['status'];
        $other = bts_login($site, 'changer', SB_PASSWORD, ['path' => '/account.php']);
        bts_request($site, '/account.php', $other, bts_form_fields(bts_request($site, '/account.php', $other)['body'], 'value="sign_out_other_devices"'));
        $signedOut = bts_request($site, '/account.php', $jar)['body'];
        bts_check($saved === 302 && str_contains($signedOut, 'name="password"') && !str_contains($signedOut, 'Account details saved.'), 'The sign-in form it is left with doesn\'t say what became of the account\'s form');
        bts_request($site, '/account.php', $jar, array_merge(bts_form_fields($signedOut, 'name="password"'), ['username' => $username, 'password' => $password]));
        $seen = bts_request($site, '/account.php', $jar)['body'] . bts_request($site, '/account.php', $jar)['body'];
        bts_check_same(substr_count($seen, 'Account details saved.'), $times, $times === 1 ? 'Signed in again, that account has the notice, once:' : 'Another account signed in there doesn\'t get it:');
    }
    // Nor does one that a device it was remembered on signs in, as the page that would show it opens.
    $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    $jar = [SB_COOKIE => sb_plant($site, ['csrf_token' => bin2hex(random_bytes(32)), 'bms_session_was_of' => (int)bts_row($site, 'users', "username = 'changer'")['id'], 'bms_account_notice' => ['message' => 'Account details saved.', 'type' => 'success']]), 'bms_remember' => (string)$remembered['bms_remember']];
    $page = bts_request($site, '/account.php', $jar)['body'];
    bts_check(str_contains($page, 'Signed in as') && !str_contains($page, 'Account details saved.'), 'Nor does one that a remembered device signs in as the page opens');
});

bts_finish('Session binding runtime test');
