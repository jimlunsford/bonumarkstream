<?php
/**
 * Sessions where PHP's upload progress is on: HTTP regression test (Work 74).
 *
 * While session.upload_progress.enabled is on, PHP's current releases
 * refuse every change to a session setting at runtime. The site changes
 * none while it is on, and checks itself that each session the browser's
 * cookie names is one it made, whether PHP's strict mode is on, locked off,
 * or can't be set:
 *
 * - under PHP-FPM, behind Nginx with the shipped server block, over HTTPS
 *   from a trusted proxy, with session.upload_progress.enabled on, locked
 *   with php_admin_flag or set with php_value, and session.use_strict_mode
 *   locked off, at the root and in a folder, and with session.cache_limiter
 *   public and session.auto_start on as well: a visitor's page and the
 *   sign-in form answer and set no cookie; the owner signs in and gets the
 *   site's cookie; the Dashboard, Account, the home page and System Check
 *   answer the signed-in owner, with the headers that keep caches from
 *   storing them, and no new cookie; Sign out all other devices keeps this
 *   browser signed in under a new ID; a remembered device signs its browser
 *   back in; signing out removes the cookie; a made-up session cookie signs
 *   nobody in, is deleted, and leaves no session file; a cookie that names
 *   another application's session leaves it as it was; the site's cookie
 *   that names a session file PHP wrote for an upload that asked for its
 *   progress, under an ID the upload named in PHP's cookie or a form field,
 *   signs nobody in, is deleted, and leaves no session file; System
 *   Check's PHP sessions row warns that upload progress is on;
 * - the same under PHP-FPM with upload progress off and strict mode locked
 *   off, where System Check's row says nothing of upload progress;
 * - the installer, with upload progress locked on, in a folder, installs
 *   the site, and its server check shows that upload progress is on and
 *   what it means;
 * - on PHP's built-in server, with upload progress on and strict mode off
 *   and on, where PHP names the upload's file itself: the same steps and a
 *   password change; the idle hand-over to a remembered device; with the
 *   upload progress cleanup off, a file that keeps an upload's progress is
 *   left as it was and never resumed, and a sign-in with its ID gets a
 *   session of its own; the installer's server check;
 * - with a session store that has no ID check, a made-up session cookie
 *   leaves no session and gets none.
 *
 * It prints whether this PHP refuses a session setting change while upload
 * progress is on.
 *
 * BMS_SESSION_UPLOAD_PROGRESS_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
 * BMS_SESSION_UPLOAD_PROGRESS_TEST_REQUIRE=1 fails the part that needs
 * PHP-FPM and Nginx when either is missing, instead of skipping it.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SESSION_UPLOAD_PROGRESS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
const SUP_HTTPS = ['headers' => ['X-Forwarded-Proto: https']];
const SUP_NOTICE = 'session.upload_progress.enabled is on: for an upload that asks for its progress, PHP can write a session file';

/** The session cookie name of a site in the folder $path, '' for the root. */
function sup_name(string $path): string
{
    return $path === '' ? 'bms_session_root' : 'bms_session_' . substr(hash('sha256', $path), 0, 16);
}

/** The path of the session cookie of a site in the folder $path. */
function sup_path(string $path): string
{
    return $path === '' ? '/' : $path . '/';
}

/**
 * Every Set-Cookie line of $response for the cookie $name, each as its
 * value under "value" and its attributes, lower-cased.
 *
 * @return list<array<string,string>>
 */
function sup_cookies(array $response, string $name): array
{
    $cookies = [];
    foreach (bts_set_cookies($response) as $line) {
        if (preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=(.*)$/i', $line, $match) !== 1) {
            continue;
        }
        $parts = array_map('trim', explode(';', $match[1]));
        $cookie = ['value' => (string)array_shift($parts)];
        foreach ($parts as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $cookie[strtolower($key)] = strtolower($value);
        }
        $cookies[] = $cookie;
    }
    return $cookies;
}

/** Whether $cookie has the site's settings: the path $path, HttpOnly, SameSite=Lax, Secure when $secure, no domain. */
function sup_site_settings(array $cookie, string $path, bool $secure): bool
{
    return ($cookie['path'] ?? '') === strtolower($path) && array_key_exists('httponly', $cookie) && ($cookie['samesite'] ?? '') === 'lax'
        && array_key_exists('secure', $cookie) === $secure && !array_key_exists('domain', $cookie);
}

/** Whether $cookie removes its cookie. */
function sup_removal(array $cookie): bool
{
    return ($cookie['value'] ?? '') === 'deleted' && ($cookie['max-age'] ?? '') === '0';
}

/** The Set-Cookie lines of $response, for a label. */
function sup_lines(array $response): string
{
    return json_encode(bts_set_cookies($response), JSON_UNESCAPED_SLASHES);
}

/**
 * Check that $response sets the session cookie $name once, for $path, with
 * the site's settings and no expiry, and nothing else under that name but
 * removals at the paths $removedAt, before it. Returns the ID it sets.
 */
function sup_check_sets(array $response, string $name, string $path, bool $secure, string $label, array $removedAt = []): string
{
    $cookies = sup_cookies($response, $name);
    $set = array_values(array_filter($cookies, static fn(array $cookie): bool => !sup_removal($cookie)));
    $removals = array_values(array_filter($cookies, 'sup_removal'));
    $ok = count($set) === 1 && $set[0]['value'] !== '' && sup_site_settings($set[0], $path, $secure) && !isset($set[0]['expires']) && !isset($set[0]['max-age'])
        && end($cookies) === $set[0]
        && array_map(static fn(array $cookie): string => (string)($cookie['path'] ?? ''), $removals) === $removedAt
        && array_filter($removals, static fn(array $cookie): bool => !sup_site_settings($cookie, (string)($cookie['path'] ?? ''), $secure)) === [];
    bts_check($ok, $label . ' (' . sup_lines($response) . ')');
    return $ok ? (string)$set[0]['value'] : '';
}

/** Check that $response sets no cookie of the name $name. */
function sup_check_none(array $response, string $name, string $label): void
{
    bts_check(sup_cookies($response, $name) === [], $label . ' (' . sup_lines($response) . ')');
}

/** Check that $response only removes the cookie $name, at the paths $paths in order, with the site's settings. */
function sup_check_removes(array $response, string $name, array $paths, bool $secure, string $label): void
{
    $cookies = sup_cookies($response, $name);
    $ok = $cookies !== [] && array_map(static fn(array $cookie): string => (string)($cookie['path'] ?? ''), $cookies) === $paths
        && array_filter($cookies, static fn(array $cookie): bool => !sup_removal($cookie) || !sup_site_settings($cookie, (string)($cookie['path'] ?? ''), $secure)) === [];
    bts_check($ok, $label . ' (' . sup_lines($response) . ')');
}

/** Whether $response has the headers that keep shared caches and the browser from storing it. */
function sup_not_stored(array $response): bool
{
    return str_contains(strtolower(bts_header($response, 'Cache-Control')), 'no-store');
}

/** Sign in on the Admin form, as a browser with the cookies in $cookies does. */
function sup_sign_in(string $site, array &$cookies, array $request, bool $remember = false): array
{
    $page = bts_request($site, '/admin/login.php', $cookies, null, $request);
    $form = ['csrf_token' => bts_token($page['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD];
    if ($remember) {
        $form['remember_me'] = '1';
    }
    return bts_request($site, '/admin/login.php', $cookies, $form, $request);
}

/** The status and message of System Check's PHP sessions row. */
function sup_system_check_row(string $site, array $cookies, array $request): array
{
    $page = bts_request($site, '/admin/system-check.php', $cookies, null, $request);
    if (preg_match('#<span class="operation-risk-label [^"]*">([A-Z]+)</span>\s*<div><h3>PHP sessions</h3><p>([^<]*)</p>#', $page['body'], $match) !== 1) {
        return ['', ''];
    }
    return [$match[1], html_entity_decode($match[2], ENT_QUOTES, 'UTF-8')];
}

/** The names of the session files in the site's session folder. */
function sup_session_files(string $site): array
{
    $files = array_map('basename', glob(bts_site($site)['root'] . '/sessions/sess_*') ?: []);
    sort($files);
    return $files;
}

/**
 * Send $site uploads that ask for their progress, as any visitor can, and
 * check that the site never resumes a session file PHP writes for one. Each
 * names a session ID, in PHP's own session cookie and in a form field of
 * its name. $written says what PHP's session folder holds after each:
 * 'named', a file under the ID the upload names; 'own', a file under an ID
 * PHP makes, as with strict mode on, which PHP sends back in a cookie of
 * its own; 'none', no file, as with upload progress off, where an empty
 * file is then made under the ID, as PHP leaves one where upload progress
 * is on, or was before; 'auto start', as
 * with session.auto_start on, where the site removes the empty session PHP
 * starts under the ID PHP's cookie names, and a file under the ID a field
 * names stays. The site sends no cookie for the upload. Its cookie that
 * names the file's ID then signs nobody in, is deleted, and leaves no
 * session file. Where PHP writes no file for the upload, as some releases
 * don't, the test makes the empty file others leave and checks the site
 * with it the same way.
 */
function sup_check_upload_files(string $site, string $path, array $request, string $written): void
{
    $secure = $request !== [];
    $name = sup_name($path);
    $removedAt = $path !== '' ? [sup_path($path), '/'] : ['/'];
    $folder = bts_site($site)['root'] . '/sessions';
    foreach (['cookie', 'field'] as $by) {
        $before = sup_session_files($site);
        $chosen = 'upload' . bin2hex(random_bytes(10));
        $jar = $by === 'cookie' ? ['PHPSESSID' => $chosen] : [];
        $fields = ($by === 'field' ? ['PHPSESSID' => $chosen] : []) + ['PHP_SESSION_UPLOAD_PROGRESS' => 'probe'];
        $upload = bts_request($site, '/', $jar, $fields, $request + ['files' => ['file' => ['probe.txt', 'text/plain', str_repeat('upload ', 4096)]]]);
        $phpCookie = sup_cookies($upload, 'PHPSESSID');
        $others = array_values(array_filter(bts_set_cookies($upload), static fn(string $line): bool => !str_starts_with(substr($line, strlen('Set-Cookie: ')), 'PHPSESSID=')));
        bts_check($upload['status'] > 0 && $upload['status'] < 500 && $others === [], 'An upload that asks for its progress, naming a session ID by ' . $by . ', gets an answer, and no cookie from the site (' . $upload['status'] . ', ' . sup_lines($upload) . ')');
        $after = sup_session_files($site);
        $new = array_values(array_diff($after, $before));
        clearstatcache();
        $id = $chosen;
        $expected = $written === 'auto start' ? ($by === 'cookie' ? 'none' : 'named') : $written;
        if (($expected === 'named' || $expected === 'own') && $new === [] && $phpCookie === []) {
            // Not every PHP release writes a file for such an upload: some
            // take its session ID from a cookie only, and some write none.
            // The test then makes the empty file others leave, under the ID
            // the upload named or one as PHP makes them, and checks the
            // site with it the same way.
            fwrite(STDOUT, 'PHP wrote no session file for the upload, which named its session ID by ' . $by . ': the test makes the empty file other PHP releases leave, and checks the site with it.' . "\n");
            if ($expected === 'own') {
                $id = bin2hex(random_bytes(16));
            }
            file_put_contents($folder . '/sess_' . $id, '');
            $expected = 'made';
        }
        if ($expected === 'own') {
            $id = (string)($phpCookie[0]['value'] ?? '');
            bts_check($id !== '' && $id !== $chosen && $new === ['sess_' . $id] && count($phpCookie) === 1, 'PHP writes a session file for it under an ID it makes, and sends that ID back in its own cookie (' . implode(', ', $new) . ')');
        } else {
            bts_check($phpCookie === [], 'PHP sends no cookie of its own for it');
            if ($expected === 'named') {
                bts_check($new === ['sess_' . $chosen] && (string)file_get_contents($folder . '/sess_' . $chosen) === '', 'PHP writes a session file for it under the ID it names, empty once the upload ends (' . implode(', ', $new) . ')');
            } elseif ($expected !== 'made') {
                bts_check_same($new, [], 'The session files the upload leaves');
                if ($written === 'none') {
                    // An empty file, as PHP leaves one for such an upload
                    // where upload progress is on, or was before.
                    file_put_contents($folder . '/sess_' . $chosen, '');
                }
            }
        }
        $stranger = [$name => $id];
        $answer = bts_request($site, $by === 'cookie' ? '/admin/' : '/', $stranger, null, $request);
        bts_check($answer['status'] === ($by === 'cookie' ? 302 : 200), 'The site\'s cookie naming that ID ' . ($by === 'cookie' ? 'signs nobody in' : 'gets the home page') . ' (' . $answer['status'] . ')');
        sup_check_removes($answer, $name, $removedAt, $secure, 'It is deleted');
        bts_check_same(sup_session_files($site), $before, 'The session files left after it');
    }
}

/**
 * Check each step the way an owner meets it, on $site in the folder $path:
 * a visitor's page and the sign-in form, the sign-in, the pages a signed-in
 * owner opens, Sign out all other devices, a password change when
 * $password, a remembered device's return, System Check's PHP sessions row
 * ($uploadProgress: whether it should warn of upload progress; $warn: its
 * status), a made-up session cookie, a cookie naming another application's
 * session, uploads that ask for their progress (sup_check_upload_files(),
 * with $written), and signing out.
 */
function sup_check_steps(string $site, string $path, array $request, bool $uploadProgress, bool $warn, bool $password, string $written): void
{
    $secure = $request !== [];
    $name = sup_name($path);
    $cookiePath = sup_path($path);
    // PHP's session.cookie_path is /, as by default, in every setup here.
    $removedAt = $path !== '' ? [$cookiePath, '/'] : ['/'];

    $visitor = [];
    $home = bts_request($site, '/', $visitor, null, $request);
    bts_check($home['status'] === 200 && bts_set_cookies($home) === [], 'A visitor\'s page answers and sets no cookie (' . $home['status'] . ', ' . sup_lines($home) . ')');
    $form = bts_request($site, '/admin/login.php', $visitor, null, $request);
    bts_check($form['status'] === 200 && bts_set_cookies($form) === [], 'The sign-in form answers and sets no cookie (' . $form['status'] . ', ' . sup_lines($form) . ')');
    bts_check_same(sup_session_files($site), [], 'The session files a visitor leaves');

    $jar = [];
    $signIn = sup_sign_in($site, $jar, $request);
    bts_expect($signIn['status'] === 302, 'The owner signs in (' . $signIn['status'] . ')');
    $id = sup_check_sets($signIn, $name, $cookiePath, $secure, 'The sign-in sets the site\'s session cookie, once, with the site\'s settings');
    foreach (['/admin/' => 'The Dashboard', '/account.php' => 'Account', '/' => 'The home page', '/admin/system-check.php' => 'System Check'] as $page => $label) {
        $response = bts_request($site, $page, $jar, null, $request);
        bts_check($response['status'] === 200, $label . ' answers the signed-in owner (' . $response['status'] . ')');
        sup_check_none($response, $name, $label . ' resumes the session without a new session cookie');
        bts_check(sup_not_stored($response), $label . ' is sent with the headers that keep caches from storing it (' . bts_header($response, 'Cache-Control') . ')');
    }

    $other = [];
    bts_expect(sup_sign_in($site, $other, $request)['status'] === 302, 'The owner signs in on another device');
    $page = bts_request($site, '/admin/user.php', $jar, null, $request);
    $signOutOthers = bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], $request);
    $newId = sup_check_sets($signOutOthers, $name, $cookiePath, $secure, 'Sign out all other devices sets the site\'s cookie for the session\'s new ID');
    bts_check($newId !== '' && $newId !== $id, 'The session has a new ID');
    bts_check(bts_request($site, '/admin/', $jar, null, $request)['status'] === 200, 'This browser stays signed in with it');
    bts_check(bts_request($site, '/admin/', $other, null, $request)['status'] === 302, 'The other device is signed out');

    if ($password) {
        $page = bts_request($site, '/admin/user.php', $jar, null, $request);
        $change = bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD, 'new_password' => BTS_OWNER_PASSWORD . 'x', 'confirm_password' => BTS_OWNER_PASSWORD . 'x'], $request);
        $changedId = sup_check_sets($change, $name, $cookiePath, $secure, 'A password change sets the site\'s cookie for the session\'s new ID');
        bts_check($changedId !== '' && $changedId !== $newId && bts_request($site, '/admin/', $jar, null, $request)['status'] === 200, 'This browser stays signed in with it');
        $page = bts_request($site, '/admin/user.php', $jar, null, $request);
        bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD . 'x', 'new_password' => BTS_OWNER_PASSWORD, 'confirm_password' => BTS_OWNER_PASSWORD], $request);
    }

    $device = [];
    $remembered = sup_sign_in($site, $device, $request, true);
    bts_expect($remembered['status'] === 302 && (string)($device['bms_remember'] ?? '') !== '', 'The owner signs in with Remember this device (' . $remembered['status'] . ')');
    unset($device[$name]);
    $back = bts_request($site, '/admin/', $device, null, $request);
    bts_check($back['status'] === 200, 'The remembered device signs the owner back in (' . $back['status'] . ')');
    sup_check_sets($back, $name, $cookiePath, $secure, 'It sets the site\'s session cookie for the new session');

    [$status, $message] = sup_system_check_row($site, $jar, $request);
    bts_check($status === ($warn ? 'WARN' : 'PASS') && str_contains($message, SUP_NOTICE) === $uploadProgress,
        'System Check\'s PHP sessions row ' . ($uploadProgress ? 'warns that upload progress is on, and says what it means' : 'says nothing of upload progress') . ': ' . $status . ' ' . $message);

    // A made-up cookie names a session the site never made.
    $files = sup_session_files($site);
    $madeUp = bin2hex(random_bytes(13));
    $stranger = [$name => $madeUp];
    $answer = bts_request($site, '/admin/', $stranger, null, $request);
    bts_check($answer['status'] === 302, 'A made-up session cookie signs nobody in (' . $answer['status'] . ')');
    sup_check_removes($answer, $name, $removedAt, $secure, 'It is deleted');
    $stranger = [$name => $madeUp];
    $home = bts_request($site, '/', $stranger, null, $request);
    bts_check($home['status'] === 200, 'The home page answers with it (' . $home['status'] . ')');
    sup_check_removes($home, $name, $removedAt, $secure, 'The home page deletes it too');
    bts_check_same(sup_session_files($site), $files, 'The session files left after a made-up session cookie');

    // Another application's session on the same server, which the site's
    // cookie names: nothing of it carries over, and it is left as it was.
    $otherApp = 'otherapp' . bin2hex(random_bytes(9));
    $file = bts_site($site)['root'] . '/sessions/sess_' . $otherApp;
    $kept = 'other_app|s:7:"keep me";bms_logged_in|b:0;';
    file_put_contents($file, $kept);
    $time = time() - 120;
    touch($file, $time);
    $files = sup_session_files($site);
    $stranger = [$name => $otherApp];
    $answer = bts_request($site, '/admin/', $stranger, null, $request);
    bts_check($answer['status'] === 302, 'A cookie that names another application\'s session signs nobody in (' . $answer['status'] . ')');
    sup_check_removes($answer, $name, $removedAt, $secure, 'It is deleted');
    clearstatcache();
    bts_check(is_file($file) && file_get_contents($file) === $kept && filemtime($file) === $time, 'The other application\'s session is left as it was, with its time');
    bts_check_same(sup_session_files($site), $files, 'The session files left after it');

    sup_check_upload_files($site, $path, $request, $written);

    $page = bts_request($site, '/admin/', $jar, null, $request);
    $kept = $jar;
    $signOut = bts_request($site, '/admin/logout.php', $jar, ['csrf_token' => bts_token($page['body'])], $request);
    bts_check($signOut['status'] === 302, 'The owner signs out (' . $signOut['status'] . ')');
    sup_check_removes($signOut, $name, [$cookiePath], $secure, 'Signing out removes the site\'s session cookie by its name and path');
    bts_check(bts_request($site, '/admin/', $kept, null, $request)['status'] === 302, 'The signed-out session\'s ID signs nobody in');
}

/**
 * Install $site, in the folder $path, through the installer, as an owner
 * does: each step that starts a session or changes its ID sets the site's
 * cookie, its server check says whether upload progress is on, with the
 * notice when it is, and the new owner is signed in.
 */
function sup_check_installer(string $site, string $path, array $request, bool $uploadProgress): void
{
    $secure = $request !== [];
    $name = sup_name($path);
    $cookiePath = sup_path($path);
    $root = bts_site($site)['root'];
    $jar = [];
    $first = bts_request($site, '/install.php', $jar, null, $request);
    bts_expect($first['status'] === 200, 'The installer answers (' . $first['status'] . ')');
    $started = sup_check_sets($first, $name, $cookiePath, $secure, 'The installer\'s first page sets the site\'s session cookie');
    preg_match('/Setup key: ([A-Z0-9-]+)/', (string)@file_get_contents($root . '/_bonumark_stream/setup-key.php'), $key);
    $entered = bts_request($site, '/install.php?step=key', $jar, ['install_token' => bts_token($first['body'], '', 'install_token'), 'setup_key' => (string)($key[1] ?? '')], $request);
    bts_expect($entered['status'] === 302, 'The installer accepts the setup key (' . $entered['status'] . ')');
    $keyed = sup_check_sets($entered, $name, $cookiePath, $secure, 'The accepted setup key sets the site\'s cookie for the session\'s new ID');
    bts_check($keyed !== '' && $keyed !== $started, 'The session has a new ID');
    $welcome = bts_request($site, '/install.php', $jar, null, $request);
    bts_check($welcome['status'] === 200 && str_contains($welcome['body'], 'Server check'), 'The installer\'s server check answers (' . $welcome['status'] . ')');
    bts_check(str_contains($welcome['body'], '<li>PHP upload progress: ' . ($uploadProgress ? 'on' : 'off')), 'Its server check says upload progress is ' . ($uploadProgress ? 'on' : 'off'));
    bts_check(str_contains($welcome['body'], SUP_NOTICE) === $uploadProgress, $uploadProgress ? 'It says what upload progress being on means' : 'It shows no notice of upload progress');
    $page = bts_request($site, '/install.php?step=database', $jar, null, $request);
    $database = bts_request($site, '/install.php?step=database', $jar, [
        'install_token' => bts_token($page['body'], '', 'install_token'), 'db_name' => (string)getenv('BMS_DB_NAME'), 'db_user' => (string)getenv('BMS_DB_USER'),
        'db_password' => (string)getenv('BMS_DB_PASS'), 'db_host' => (string)getenv('BMS_DB_HOST'), 'table_prefix' => bts_site($site)['prefix'],
    ], $request);
    bts_expect($database['status'] === 302, 'The installer accepts the database (' . $database['status'] . ')');
    sup_check_none($database, $name, 'The database step sends no new session cookie');
    $page = bts_request($site, '/install.php?step=setup', $jar, null, $request);
    $setup = bts_request($site, '/install.php?step=setup', $jar, [
        'install_token' => bts_token($page['body'], '', 'install_token'), 'site_name' => 'Upload Progress Site', 'site_tagline' => 'Disposable', 'timezone' => 'UTC',
        'display_name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test', 'password' => BTS_OWNER_PASSWORD, 'confirm_password' => BTS_OWNER_PASSWORD, 'private_storage_verified' => '1',
    ], $request);
    bts_expect($setup['status'] === 302 && is_file($root . '/_bonumark_stream/installed.lock'), 'The installer installs the site (' . $setup['status'] . ')');
    $owner = sup_check_sets($setup, $name, $cookiePath, $secure, 'Installing sets the site\'s cookie for the signed-in owner\'s new session ID');
    bts_check($owner !== '' && $owner !== $keyed, 'The owner\'s session has a new ID');
    $dashboard = bts_request($site, '/admin/', $jar, null, $request);
    bts_check($dashboard['status'] === 200, 'The new owner is signed in with it (' . $dashboard['status'] . ')');
    sup_check_none($dashboard, $name, 'The Dashboard sends no new session cookie');
}

/** A program on PATH or in the usual system folders, or ''. */
function sup_binary(array $names): string
{
    $folders = array_unique(array_merge(array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH'))), ['/usr/sbin', '/usr/local/sbin', '/sbin', '/usr/bin', '/usr/local/bin']));
    foreach ($names as $name) {
        foreach ($folders as $folder) {
            $path = rtrim($folder, '/') . '/' . $name;
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
    }
    return '';
}

/** A PHP-FPM that loads pdo_mysql, this PHP's version first, or ''. */
function sup_php_fpm(): string
{
    foreach (array_unique(['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm', 'php-fpm8.5', 'php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1']) as $name) {
        $binary = sup_binary([$name]);
        if ($binary !== '' && str_contains((string)shell_exec(escapeshellarg($binary) . ' -m 2>/dev/null'), 'pdo_mysql')) {
            return $binary;
        }
    }
    return '';
}

/**
 * The shipped Nginx server block for a site at $port, in the folder $path
 * of $docroot, passing PHP to $socket. In a folder, its locations and
 * routes start with the folder, as docs/server/NGINX.md describes.
 */
function sup_nginx_server(string $example, string $docroot, string $path, int $port, string $socket): string
{
    if (preg_match('/^server \{.*^\}/ms', $example, $block) !== 1) {
        throw new RuntimeException('The shipped Nginx example has no server block.');
    }
    $server = str_replace(['listen 80;', 'server_name example.com;', 'root /var/www/example.com;', 'fastcgi_pass unix:/run/php/php8.3-fpm.sock;'],
        ['listen 127.0.0.1:' . $port . ';', 'server_name 127.0.0.1;', 'root ' . $docroot . ';', 'fastcgi_pass unix:' . $socket . ';'], $block[0]);
    if ($path !== '') {
        $server = str_replace(['rewrite ^/', 'rewrite "^/', ' /index.php?', 'location / {', 'location ^~ /_bonumark_stream/', 'location ^~ /scripts/', 'location ~* ^/media/', 'location ~* ^/assets/themes/', 'location ~ ^/assets/themes/', 'location ~ ^/media/', 'location = /admin/import.php', 'error_page 413 /admin/import.php', 'location ~ ^/admin/_'],
            ['rewrite ^' . $path . '/', 'rewrite "^' . $path . '/', ' ' . $path . '/index.php?', 'location ' . $path . '/ {', 'location ^~ ' . $path . '/_bonumark_stream/', 'location ^~ ' . $path . '/scripts/', 'location ~* ^' . $path . '/media/', 'location ~* ^' . $path . '/assets/themes/', 'location ~ ^' . $path . '/assets/themes/', 'location ~ ^' . $path . '/media/', 'location = ' . $path . '/admin/import.php', 'error_page 413 ' . $path . '/admin/import.php', 'location ~ ^' . $path . '/admin/_'], $server);
    }
    return $server;
}

/** fastcgi_params from the system's Nginx, or the parameters PHP needs. */
function sup_fastcgi_params(string $directory): void
{
    if (is_file('/etc/nginx/fastcgi_params')) {
        copy('/etc/nginx/fastcgi_params', $directory . '/fastcgi_params');
        return;
    }
    $params = '';
    foreach (['QUERY_STRING' => '$query_string', 'REQUEST_METHOD' => '$request_method', 'CONTENT_TYPE' => '$content_type', 'CONTENT_LENGTH' => '$content_length', 'SCRIPT_NAME' => '$fastcgi_script_name', 'REQUEST_URI' => '$request_uri', 'DOCUMENT_URI' => '$document_uri', 'DOCUMENT_ROOT' => '$document_root', 'SERVER_PROTOCOL' => '$server_protocol', 'REQUEST_SCHEME' => '$scheme', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_SOFTWARE' => 'nginx', 'REMOTE_ADDR' => '$remote_addr', 'REMOTE_PORT' => '$remote_port', 'SERVER_ADDR' => '$server_addr', 'SERVER_PORT' => '$server_port', 'SERVER_NAME' => '$server_name', 'REDIRECT_STATUS' => '200'] as $key => $value) {
        $params .= "fastcgi_param {$key} {$value};\n";
    }
    file_put_contents($directory . '/fastcgi_params', $params);
}

/**
 * Whether the PHP $binary refuses a change to a session setting at runtime
 * while upload progress is on: 'refuses', 'accepts', or '' when it can't
 * be told.
 */
function sup_php_refuses(string $binary): string
{
    $code = 'try { ob_start(); $changed = ini_set("session.use_strict_mode", "1"); ob_end_clean(); echo "accepts"; } catch (Error $e) { echo "refuses"; }';
    $answer = trim((string)shell_exec(escapeshellarg($binary) . ' -d session.upload_progress.enabled=1 -r ' . escapeshellarg($code) . ' 2>/dev/null'));
    return in_array($answer, ['refuses', 'accepts'], true) ? $answer : '';
}

$refuses = sup_php_refuses(PHP_BINARY);
// Whether upload progress is on in this PHP's own settings, where no test
// sets it.
$settings = filter_var(ini_get('session.upload_progress.enabled'), FILTER_VALIDATE_BOOLEAN) ? 'on' : 'off';
fwrite(STDOUT, "\nThis PHP, " . PHP_VERSION . ', has upload progress ' . $settings . ' in its settings, and ' . ($refuses === 'refuses' ? 'refuses every change to a session setting at runtime while upload progress is on.' : ($refuses === 'accepts' ? 'accepts a change to a session setting at runtime while upload progress is on.' : 'could not be asked whether it refuses a change to a session setting while upload progress is on.')) . "\n");

// Each PHP-FPM pool's lines, its site's folder, whether upload progress is
// on and whether System Check's row warns.
$fpmSites = [
    'locked, at the root' => ['', ['php_admin_flag[session.upload_progress.enabled] = on', 'php_admin_flag[session.use_strict_mode] = off'], true, true],
    'locked, in the folder /blog' => ['/blog', ['php_admin_flag[session.upload_progress.enabled] = on', 'php_admin_flag[session.use_strict_mode] = off'], true, true],
    'locked, with session.cache_limiter public and session.auto_start on, in the folder /blog' => ['/blog', ['php_admin_flag[session.upload_progress.enabled] = on', 'php_admin_flag[session.use_strict_mode] = off', 'php_admin_value[session.cache_limiter] = public', 'php_admin_flag[session.auto_start] = on'], true, true],
    'set with php_value, at the root' => ['', ['php_value[session.upload_progress.enabled] = on'], true, true],
    'off, with session.use_strict_mode locked off, at the root' => ['', ['php_admin_flag[session.upload_progress.enabled] = off', 'php_admin_flag[session.use_strict_mode] = off'], false, false],
    'locked, for the installer, in the folder /blog' => ['/blog', ['php_admin_flag[session.upload_progress.enabled] = on', 'php_admin_flag[session.use_strict_mode] = off'], true, true],
];

bts_section('Under PHP-FPM behind Nginx, with PHP\'s upload progress on, sign-in and every page work, and only a session the site made is resumed', static function () use ($source, $isRoot, $fpmSites): void {
    $fpm = sup_php_fpm();
    $nginx = sup_binary(['nginx']);
    if ($fpm === '' || $nginx === '') {
        $missing = $fpm === '' ? 'PHP-FPM with pdo_mysql' : 'Nginx';
        if (getenv('BMS_SESSION_UPLOAD_PROGRESS_TEST_REQUIRE') === '1') {
            bts_check(false, $missing . ' is installed');
        } else {
            bts_skip('Upload progress under PHP-FPM', $missing . ' is not installed');
        }
        return;
    }
    fwrite(STDOUT, 'PHP-FPM is ' . $fpm . ', ' . trim((string)strtok((string)shell_exec(escapeshellarg($fpm) . ' -v 2>/dev/null'), "\n")) . ".\n");
    $directory = bts_temp_dir('session-upload-progress-servers');
    chmod($directory, 0755);
    $example = (string)file_get_contents($source . '/docs/server/bonumark-stream-nginx.conf');
    $sites = [];
    $pools = "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n";
    $servers = '';
    $processes = [];
    try {
        $index = 0;
        foreach ($fpmSites as $label => [$path, $lines, $uploadProgress, $warn]) {
            $address = bts_free_address();
            $installer = str_contains($label, 'installer');
            $site = bts_site_start(['source' => $source, 'path' => $path, 'address' => $address, 'serve' => false, 'install' => !$installer, 'config' => ['trusted_proxies' => ['127.0.0.1']]]);
            $socket = $directory . '/pool' . $index . '.sock';
            $sessions = bts_site($site)['root'] . '/sessions';
            $pools .= "\n[pool{$index}]\n" . ($isRoot ? "user = root\ngroup = root\n" : '')
                . "listen = {$socket}\nlisten.mode = 0666\npm = ondemand\npm.max_children = 3\npm.process_idle_timeout = 30s\ncatch_workers_output = yes\nclear_env = no\n"
                . "php_admin_value[session.save_path] = {$sessions}\nphp_admin_value[error_log] = {$directory}/pool{$index}-php-error.log\nphp_admin_flag[log_errors] = on\nphp_admin_flag[display_errors] = off\n"
                . implode("\n", $lines) . "\n";
            $servers .= sup_nginx_server($example, bts_site($site)['docroot'], $path, (int)substr($address, strrpos($address, ':') + 1), $socket) . "\n";
            $sites[] = ['id' => $site, 'label' => $label, 'path' => $path, 'address' => $address, 'upload' => $uploadProgress, 'warn' => $warn, 'installer' => $installer, 'log' => $directory . '/pool' . $index . '-php-error.log'];
            $index++;
        }
        file_put_contents($directory . '/php-fpm.conf', $pools);
        $processes[] = bts_start(array_merge([$fpm, '-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory, null, $directory . '/php-fpm.conf');
        sup_fastcgi_params($directory);
        $temp = '';
        foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $kind) {
            @mkdir($directory . '/nginx-' . $kind, 0777, true);
            $temp .= "{$kind}_temp_path {$directory}/nginx-{$kind};\n";
        }
        $types = is_file('/etc/nginx/mime.types') ? "include /etc/nginx/mime.types;\n" : "types { text/html html; text/css css; text/javascript js; }\n";
        file_put_contents($directory . '/nginx.conf', ($isRoot ? "user root;\n" : '') . "worker_processes 1;\ndaemon off;\npid {$directory}/nginx.pid;\nerror_log {$directory}/nginx-error.log warn;\n"
            . "events { worker_connections 256; }\nhttp {\n{$types}default_type application/octet-stream;\naccess_log {$directory}/nginx-access.log;\n{$temp}{$servers}\n}\n");
        $test = [];
        $code = 0;
        exec(escapeshellarg($nginx) . ' -t -e ' . escapeshellarg($directory . '/nginx-startup.log') . ' -c ' . escapeshellarg($directory . '/nginx.conf') . ' -p ' . escapeshellarg($directory) . ' 2>&1', $test, $code);
        bts_expect($code === 0, 'Nginx accepts the shipped server blocks (' . implode(' ', $test) . ')');
        $processes[] = bts_start([$nginx, '-e', $directory . '/nginx-startup.log', '-c', $directory . '/nginx.conf', '-p', $directory], $directory . '/nginx.out', $directory, null, $directory . '/nginx.conf');
        for ($attempt = 0; $attempt < 100 && count(glob($directory . '/pool*.sock') ?: []) < count($sites); $attempt++) {
            usleep(100000);
        }
        foreach ($sites as $site) {
            bts_expect(bts_wait_for_address($site['address'], 10.0), 'Nginx serves the site with upload progress ' . $site['label']);
        }

        foreach ($sites as $site) {
            fwrite(STDOUT, "\n== Under PHP-FPM, upload progress " . $site['label'] . ($site['installer'] ? '' : ', over HTTPS') . "\n");
            try {
                if ($site['installer']) {
                    // Before the site is installed, it has no proxy to trust.
                    sup_check_installer($site['id'], $site['path'], [], $site['upload']);
                } else {
                    sup_check_steps($site['id'], $site['path'], SUP_HTTPS, $site['upload'], $site['warn'], false, !$site['upload'] ? 'none' : (str_contains($site['label'], 'auto_start') ? 'auto start' : 'named'));
                }
            } catch (Throwable $e) {
                // The next site's steps still run.
                bts_check(false, 'The steps ran without error (' . bts_describe($e) . ')');
            }
            $errors = is_file($site['log']) ? (string)file_get_contents($site['log']) : '';
            bts_check(!str_contains($errors, 'Fatal error') && !str_contains($errors, 'Uncaught'), 'PHP logged no error for the site' . ($errors !== '' ? ' (' . trim(substr($errors, 0, 400)) . ')' : ''));
        }
    } finally {
        foreach (array_reverse($processes) as $process) {
            bts_stop($process);
        }
        foreach ($sites as $site) {
            bts_site_stop($site['id']);
        }
    }
});

// The same on PHP's built-in server, where the settings are given to PHP
// as it starts, as php.ini sets them.
$builtinSites = [
    ['strict mode off, as by PHP\'s default', ['session.upload_progress.enabled=1', 'session.use_strict_mode=0'], '', [], 'named'],
    ['strict mode on', ['session.upload_progress.enabled=1', 'session.use_strict_mode=1'], '/blog', SUP_HTTPS, 'own'],
];
foreach ($builtinSites as [$label, $ini, $path, $request, $written]) {
    bts_section('On PHP\'s built-in server, with upload progress on and ' . $label . ($path !== '' ? ', in the folder ' . $path : ', at the root') . ', sign-in and every page work', static function () use ($source, $ini, $path, $request, $written): void {
        $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => ['trusted_proxies' => ['127.0.0.1']], 'php_ini' => array_merge($ini, ['display_errors=0', 'log_errors=1'])]);
        try {
            sup_check_steps($site, $path, $request, true, true, true, $written);
        } finally {
            bts_site_stop($site);
        }
    });
}

bts_section('On PHP\'s built-in server, with upload progress on, an idle sign-in hands over to a remembered device', static function () use ($source): void {
    $path = '/blog';
    $name = sup_name($path);
    $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => ['trusted_proxies' => ['127.0.0.1']],
        'php_ini' => ['session.upload_progress.enabled=1', 'session.gc_maxlifetime=1', 'session.gc_probability=0']]);
    try {
        $jar = [];
        $signIn = sup_sign_in($site, $jar, SUP_HTTPS, true);
        bts_expect($signIn['status'] === 302 && (string)($jar['bms_remember'] ?? '') !== '', 'The owner signs in with Remember this device (' . $signIn['status'] . ')');
        $first = sup_check_sets($signIn, $name, sup_path($path), true, 'The sign-in sets the site\'s session cookie');
        $earlier = $jar;
        sleep(2);
        $back = bts_request($site, '/admin/', $jar, null, SUP_HTTPS);
        bts_check($back['status'] === 200, 'After the sign-in idles out, the remembered device signs the owner back in (' . $back['status'] . ')');
        $handed = sup_check_sets($back, $name, sup_path($path), true, 'It sets the site\'s session cookie for the new session, once');
        bts_check($handed !== '' && $handed !== $first, 'The new session has a new ID');
        $stale = bts_request($site, '/admin/', $earlier, null, SUP_HTTPS);
        bts_check($stale['status'] === 302, 'A request sent on the session the sign-in left is not signed in (' . $stale['status'] . ')');
        sup_check_none($stale, $name, 'It gets no session cookie, so the browser keeps the new one');
        bts_check(bts_request($site, '/admin/', $jar, null, SUP_HTTPS)['status'] === 200, 'The new session is still signed in');
    } finally {
        bts_site_stop($site);
    }
});

bts_section('On PHP\'s built-in server, with upload progress on and its cleanup off, a session file that keeps an upload\'s progress is never resumed', static function () use ($source): void {
    foreach (['' => [], '/blog' => SUP_HTTPS] as $path => $request) {
        $path = (string)$path;
        $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => ['trusted_proxies' => ['127.0.0.1']], 'php_ini' => ['session.upload_progress.enabled=1', 'session.upload_progress.cleanup=0']]);
        try {
            $name = sup_name($path);
            $removedAt = $path !== '' ? [sup_path($path), '/'] : ['/'];
            $chosen = 'upload' . bin2hex(random_bytes(10));
            $jar = ['PHPSESSID' => $chosen];
            $upload = bts_request($site, '/', $jar, ['PHP_SESSION_UPLOAD_PROGRESS' => 'probe'], $request + ['files' => ['file' => ['probe.txt', 'text/plain', str_repeat('upload ', 4096)]]]);
            bts_check($upload['status'] > 0 && $upload['status'] < 500 && bts_set_cookies($upload) === [], 'An upload that asks for its progress gets an answer and no cookie' . ($path !== '' ? ' in the folder ' . $path : ' at the root') . ' (' . $upload['status'] . ')');
            $file = bts_site($site)['root'] . '/sessions/sess_' . $chosen;
            clearstatcache();
            if (!is_file($file) && sup_session_files($site) === []) {
                // Not every PHP release writes a file for such an upload.
                // The test then writes the one others keep, holding the
                // upload's progress as PHP stores it, and checks the site
                // with it the same way.
                fwrite(STDOUT, 'PHP kept no session file for the upload: the test writes the one other PHP releases keep, and checks the site with it.' . "\n");
                $started = time() - 5;
                file_put_contents($file, 'upload_progress_probe|' . serialize(['start_time' => $started, 'content_length' => 28962, 'bytes_processed' => 28962, 'done' => true,
                    'files' => [['field_name' => 'file', 'name' => 'probe.txt', 'tmp_name' => 'phpprobe', 'error' => 0, 'done' => true, 'start_time' => $started, 'bytes_processed' => 28672]]]));
            }
            $kept = is_file($file) ? (string)file_get_contents($file) : '';
            bts_expect(str_starts_with($kept, 'upload_progress_probe|'), 'The session file under the ID the upload names keeps its progress');
            $time = time() - 120;
            touch($file, $time);
            $files = sup_session_files($site);
            $stranger = [$name => $chosen];
            $answer = bts_request($site, '/admin/', $stranger, null, $request);
            bts_check($answer['status'] === 302, 'The site\'s cookie naming that ID signs nobody in (' . $answer['status'] . ')');
            sup_check_removes($answer, $name, $removedAt, $request !== [], 'It is deleted');
            clearstatcache();
            bts_check(is_file($file) && file_get_contents($file) === $kept && filemtime($file) === $time, 'PHP\'s file is left as it was, with its time');
            bts_check_same(sup_session_files($site), $files, 'The session files left after it');
            $signIn = sup_sign_in($site, $stranger, $request);
            bts_expect($signIn['status'] === 302, 'The owner signs in with that cookie (' . $signIn['status'] . ')');
            $id = sup_check_sets($signIn, $name, sup_path($path), $request !== [], 'The sign-in sets the site\'s session cookie');
            clearstatcache();
            bts_check($id !== '' && $id !== $chosen && !str_contains((string)@file_get_contents(bts_site($site)['root'] . '/sessions/sess_' . $id), 'upload_progress'), 'For a session of its own, which holds nothing of the upload\'s');
            bts_check(file_get_contents($file) === $kept, 'PHP\'s file is still as it was');
        } finally {
            bts_site_stop($site);
        }
    }
});

bts_section('On PHP\'s built-in server, the installer\'s server check says whether upload progress is on', static function () use ($source): void {
    foreach (['1' => true, '0' => false] as $value => $on) {
        $site = bts_site_start(['source' => $source, 'install' => false, 'php_ini' => ['session.upload_progress.enabled=' . $value]]);
        try {
            sup_check_installer($site, '', [], $on);
        } finally {
            bts_site_stop($site);
        }
    }
});

bts_section('With a session store that has no ID check, a made-up session cookie leaves no session and gets none', static function () use ($source): void {
    // A session store of PHP's user handlers that, like many, has no ID
    // check of its own (validateId), so strict mode finds every ID.
    $hook = bts_temp_file('session-store', '.php');
    file_put_contents($hook, <<<'PHP'
        <?php
        if (!class_exists('BtsUncheckedSessionStore', false)) {
            final class BtsUncheckedSessionStore implements SessionHandlerInterface
            {
                private string $folder = '';
                public function open(string $path, string $name): bool { $this->folder = $path; return true; }
                public function close(): bool { return true; }
                public function read(string $id): string|false { return (string)@file_get_contents($this->folder . '/sess_' . $id); }
                public function write(string $id, string $data): bool { return file_put_contents($this->folder . '/sess_' . $id, $data) !== false; }
                public function destroy(string $id): bool { @unlink($this->folder . '/sess_' . $id); return true; }
                public function gc(int $max_lifetime): int|false { return 0; }
            }
            session_set_save_handler(new BtsUncheckedSessionStore(), true);
        }
        PHP);
    foreach (['' => [], '/blog' => SUP_HTTPS] as $path => $request) {
        $path = (string)$path;
        $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => ['trusted_proxies' => ['127.0.0.1']], 'request_hook' => $hook, 'php_ini' => ['session.use_strict_mode=1']]);
        try {
            $name = sup_name($path);
            $removedAt = $path !== '' ? [sup_path($path), '/'] : ['/'];
            $jar = [];
            $signIn = sup_sign_in($site, $jar, $request);
            bts_expect($signIn['status'] === 302, 'The owner signs in with that store' . ($path !== '' ? ' in the folder ' . $path : ' at the root') . ' (' . $signIn['status'] . ')');
            $id = sup_check_sets($signIn, $name, sup_path($path), $request !== [], 'The sign-in sets the site\'s session cookie');
            bts_check(bts_request($site, '/admin/', $jar, null, $request)['status'] === 200, 'The Dashboard answers the signed-in owner');
            $files = sup_session_files($site);
            bts_check(in_array('sess_' . $id, $files, true), 'The sign-in is kept in the store');
            $madeUp = bin2hex(random_bytes(13));
            $stranger = [$name => $madeUp];
            $answer = bts_request($site, '/admin/', $stranger, null, $request);
            bts_check($answer['status'] === 302, 'A made-up session cookie signs nobody in (' . $answer['status'] . ')');
            sup_check_removes($answer, $name, $removedAt, $request !== [], 'It is deleted');
            bts_check_same(sup_session_files($site), $files, 'The session files left after a made-up session cookie');
        } finally {
            bts_site_stop($site);
        }
    }
});

bts_finish('Session upload progress runtime test');
