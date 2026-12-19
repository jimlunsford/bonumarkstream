<?php
/**
 * The site's own session cookie: HTTP regression test (Work 73).
 *
 * The site sends its session cookie itself, with its own name and path,
 * Secure on HTTPS, HttpOnly and SameSite=Lax, whatever PHP's session cookie
 * settings are and whether the host locks them:
 *
 * - under PHP-FPM, behind Nginx with the shipped server block, with each of
 *   session.cookie_lifetime, session.cookie_path at PHP's default,
 *   session.cookie_secure off, session.cookie_httponly on and
 *   session.cookie_samesite locked (php_admin_value, php_admin_flag), then
 *   all of them with session.name and session.use_cookies, and all of them
 *   under session.auto_start, at the root and in a folder, over HTTPS from a
 *   trusted proxy: a visitor's page and the sign-in form set no cookie; a
 *   sign-in sets one session cookie, the site's; the Dashboard resumes it
 *   without a new one; Sign out all other devices and a remembered device
 *   set the site's cookie for the session's new ID; signing out removes the
 *   cookie by its name and path; a page asked for with the cookie, which
 *   names no session then, removes it at the site's path and at PHP's
 *   cookie path in a folder; System Check names each locked setting;
 * - on PHP's built-in server, with the same settings changed without a
 *   lock, session.use_cookies off and session.name changed included: the
 *   same, a password change too, and System Check names no lock;
 * - the idle hand-over to a remembered device sets the site's cookie, and
 *   a request sent on the session it left gets none;
 * - a sign-in whose cookie the site didn't send, as one kept from an
 *   earlier build, gets a new ID and the site's cookie, in place of the
 *   browser's, with a removal at PHP's cookie path in a folder, whether its
 *   first request is a page, a Stream composer post, Sign out all other
 *   devices or the idle hand-over; it stays signed in, and a copy of its
 *   earlier cookie no longer signs in and gets no cookie; sent first from
 *   another browser, the earlier cookie keeps the sign-in there, and no
 *   longer signs in from the browser it came from; signing out as its
 *   first request removes the cookie at both paths; a sign-in made over
 *   HTTP gets Secure the first time it comes over HTTPS;
 * - where PHP's cookie path is a longer one within the site's, each
 *   session cookie the site sends, and each removal, removes the one there
 *   too, so a cookie an earlier build left there never comes first;
 * - a request for a session PHP can't read sends no session cookie, and
 *   the session is signed in again once PHP can read it, under PHP-FPM
 *   with PHP's warnings shown on the page and no output buffer too;
 * - there, the site's session and remembered-device cookies sent in shapes
 *   PHP reads as a list, alone, together and beside a sign-in, show no PHP
 *   warning on any page, which keeps the site's headers, and System
 *   Check's PHP error messages row warns that display_errors is on, where
 *   in every other pool it passes (Work 74);
 * - each step of the installer that starts a session or changes its ID
 *   sets the site's cookie, and the new owner is signed in with it.
 *
 * BMS_SESSION_COOKIE_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit.
 * BMS_SESSION_COOKIE_TEST_REQUIRE=1 fails the part that needs PHP-FPM and
 * Nginx when either is missing, instead of skipping it. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SESSION_COOKIE_TEST_SOURCE') ?: dirname(__DIR__), '/');
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
const SCT_HTTPS = ['headers' => ['X-Forwarded-Proto: https']];

/** The session cookie name of a site in the folder $path, '' for the root. */
function sct_name(string $path): string
{
    return $path === '' ? 'bms_session_root' : 'bms_session_' . substr(hash('sha256', $path), 0, 16);
}

/** The path of the session cookie of a site in the folder $path. */
function sct_path(string $path): string
{
    return $path === '' ? '/' : $path . '/';
}

/**
 * Every Set-Cookie line of $response for the cookie $name, each as its
 * value under "value" and its attributes, lower-cased.
 *
 * @return list<array<string,string>>
 */
function sct_cookies(array $response, string $name): array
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
function sct_site_settings(array $cookie, string $path, bool $secure): bool
{
    return ($cookie['path'] ?? '') === strtolower($path) && array_key_exists('httponly', $cookie) && ($cookie['samesite'] ?? '') === 'lax'
        && array_key_exists('secure', $cookie) === $secure && !array_key_exists('domain', $cookie);
}

/** Whether $cookie removes its cookie. */
function sct_removal(array $cookie): bool
{
    return ($cookie['value'] ?? '') === 'deleted' && ($cookie['max-age'] ?? '') === '0';
}

/** The Set-Cookie lines of $response, for a label. */
function sct_lines(array $response): string
{
    return json_encode(bts_set_cookies($response), JSON_UNESCAPED_SLASHES);
}

/**
 * Check that $response sets the session cookie $name once, for $path, with
 * the site's settings and no expiry, and nothing else under that name but
 * removals at the paths $removedAt, before it. Returns the ID it sets.
 */
function sct_check_sets(array $response, string $name, string $path, bool $secure, string $label, array $removedAt = []): string
{
    $cookies = sct_cookies($response, $name);
    $set = array_values(array_filter($cookies, static fn(array $cookie): bool => !sct_removal($cookie)));
    $removals = array_values(array_filter($cookies, 'sct_removal'));
    $ok = count($set) === 1 && $set[0]['value'] !== '' && sct_site_settings($set[0], $path, $secure) && !isset($set[0]['expires']) && !isset($set[0]['max-age'])
        && end($cookies) === $set[0]
        && array_map(static fn(array $cookie): string => (string)($cookie['path'] ?? ''), $removals) === $removedAt
        && array_filter($removals, static fn(array $cookie): bool => !sct_site_settings($cookie, (string)($cookie['path'] ?? ''), $secure)) === [];
    bts_check($ok, $label . ' (' . sct_lines($response) . ')');
    return $ok ? (string)$set[0]['value'] : '';
}

/** Check that $response sets no cookie of the name $name. */
function sct_check_none(array $response, string $name, string $label): void
{
    bts_check(sct_cookies($response, $name) === [], $label . ' (' . sct_lines($response) . ')');
}

/** Check that $response only removes the cookie $name, at the paths $paths in order, with the site's settings. */
function sct_check_removes(array $response, string $name, array $paths, bool $secure, string $label): void
{
    $cookies = sct_cookies($response, $name);
    $ok = $cookies !== [] && array_map(static fn(array $cookie): string => (string)($cookie['path'] ?? ''), $cookies) === $paths
        && array_filter($cookies, static fn(array $cookie): bool => !sct_removal($cookie) || !sct_site_settings($cookie, (string)($cookie['path'] ?? ''), $secure)) === [];
    bts_check($ok, $label . ' (' . sct_lines($response) . ')');
}

/** Sign in on the Admin form, as a browser with the cookies in $cookies does. */
function sct_sign_in(string $site, array &$cookies, array $request, bool $remember = false): array
{
    $page = bts_request($site, '/admin/login.php', $cookies, null, $request);
    $form = ['csrf_token' => bts_token($page['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD];
    if ($remember) {
        $form['remember_me'] = '1';
    }
    return bts_request($site, '/admin/login.php', $cookies, $form, $request);
}

/** The status and message of System Check's row $label, PHP sessions by default. */
function sct_system_check_row(string $site, array $cookies, array $request, string $label = 'PHP sessions'): array
{
    $page = bts_request($site, '/admin/system-check.php', $cookies, null, $request);
    if (preg_match('#<span class="operation-risk-label [^"]*">([A-Z]+)</span>\s*<div><h3>' . preg_quote($label, '#') . '</h3><p>([^<]*)</p>#', $page['body'], $match) !== 1) {
        return ['', ''];
    }
    return [$match[1], html_entity_decode($match[2], ENT_QUOTES, 'UTF-8')];
}

/** The path of the session file of the session $id. */
function sct_session_file(string $sessions, string $id): string
{
    return $sessions . '/sess_' . $id;
}

/**
 * Make the session $id one whose cookie the site didn't send, as a sign-in
 * kept from a build that left the cookie to PHP: remove its record of the
 * cookie the site sent.
 */
function sct_forget_cookie(string $sessions, string $id): void
{
    $file = sct_session_file($sessions, $id);
    file_put_contents($file, (string)preg_replace('/bms_session_cookie\|s:\d+:"[^"]*";/', '', (string)file_get_contents($file)));
    bts_check(is_file($file) && !str_contains((string)file_get_contents($file), 'bms_session_cookie'), 'The session holds no record of its cookie');
}

/**
 * Sign in to $site, in the folder $path, over HTTPS, then ask for the
 * Dashboard once while PHP can't read the session, as when a session store
 * fails or times out: it isn't signed in and sends no session cookie, so
 * the browser keeps the site's, and once PHP can read the session again the
 * Dashboard answers the signed-in owner. With $warningShown, the host shows
 * PHP's warnings on the page, and the answer shows PHP's after the site's
 * headers.
 */
function sct_check_unreadable_session(string $site, string $path, bool $warningShown): void
{
    $where = $path !== '' ? ' in the folder ' . $path : ' at the root';
    $name = sct_name($path);
    $jar = [];
    $id = sct_check_sets(sct_sign_in($site, $jar, SCT_HTTPS), $name, sct_path($path), true, 'The owner signs in' . $where);
    // For one request the session's file is a folder, so PHP can't read it.
    $file = sct_session_file(bts_site($site)['root'] . '/sessions', $id);
    bts_expect(is_file($file) && rename($file, $file . '.kept') && mkdir($file, 0700), 'The session can\'t be read');
    try {
        $failed = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
    } finally {
        @rmdir($file);
        @rename($file . '.kept', $file);
    }
    bts_check($failed['status'] === 302, 'The Dashboard asked for then isn\'t signed in (' . $failed['status'] . ')');
    if ($warningShown) {
        bts_check(str_contains($failed['body'], 'session_start()'), 'The answer shows PHP\'s warning');
    }
    sct_check_none($failed, $name, 'It sends no session cookie, so the browser keeps the site\'s');
    $dashboard = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
    bts_check($dashboard['status'] === 200, 'Once PHP can read the session again, the Dashboard answers the signed-in owner (' . $dashboard['status'] . ')');
    sct_check_none($dashboard, $name, 'It sends no new session cookie');
}

/**
 * Whether $response shows none of PHP's warnings, and has the site's own
 * headers, as a page sent after one is printed without an output buffer
 * would not.
 */
function sct_clean_page(array $response): bool
{
    return !str_contains($response['body'], 'Warning') && !str_contains($response['body'], 'Array to string conversion')
        && str_contains(bts_header($response, 'Content-Security-Policy'), "default-src 'self'")
        && bts_header($response, 'X-Frame-Options') === 'DENY' && bts_header($response, 'X-Content-Type-Options') === 'nosniff';
}

/**
 * With PHP's warnings shown on the page and no output buffer, both locked,
 * send $site, in the folder $path, the site's session and remembered-device
 * cookies in shapes PHP reads as a list, such as bms_session_root[]=x,
 * alone, together and beside a sign-in: a visitor's page, the sign-in
 * form, the Dashboard, Account, the page after a sign-in idles out and
 * signing out each answer as for no such cookie, show no PHP warning, keep
 * the site's headers, and leave no session file. System Check's PHP error
 * messages row warns that display_errors is on.
 */
function sct_check_cookie_shapes(string $site, string $path): void
{
    $name = sct_name($path);
    $sessions = bts_site($site)['root'] . '/sessions';
    $shapes = [
        'the session cookie as a list' => [$name . '[]' => 'x'],
        'the session cookie with a key' => [$name . '[a]' => 'x'],
        'the remembered-device cookie as a list' => ['bms_remember[]' => 'x'],
        'both, with keys' => [$name . '[a]' => 'x', 'bms_remember[b]' => 'y'],
    ];
    foreach ($shapes as $label => $cookies) {
        $files = glob($sessions . '/sess_*') ?: [];
        foreach (['/' => 200, '/admin/login.php' => 200, '/admin/' => 302] as $page => $status) {
            $jar = $cookies;
            $response = bts_request($site, $page, $jar, null, SCT_HTTPS);
            bts_check($response['status'] === $status && sct_clean_page($response) && bts_set_cookies($response) === [], 'With ' . $label . ', ' . $page . ' answers as for no such cookie, shows no PHP warning, keeps the site\'s headers and sets no cookie (' . $response['status'] . ')');
        }
        bts_check_same(glob($sessions . '/sess_*') ?: [], $files, 'With ' . $label . ', the session files left');
    }

    $jar = [];
    bts_expect(sct_sign_in($site, $jar, SCT_HTTPS)['status'] === 302, 'The owner signs in');
    $id = (string)($jar[$name] ?? '');
    foreach (['/admin/' => 'The Dashboard', '/account.php' => 'Account', '/admin/user.php' => 'Admin, Account'] as $page => $pageLabel) {
        $signedIn = $jar + ['bms_remember[]' => 'x'];
        $response = bts_request($site, $page, $signedIn, null, SCT_HTTPS);
        bts_check($response['status'] === 200 && sct_clean_page($response), $pageLabel . ' answers the signed-in owner beside a remembered-device cookie as a list, shows no PHP warning and keeps the site\'s headers (' . $response['status'] . ')');
    }
    [$status, $message] = sct_system_check_row($site, $jar, SCT_HTTPS, 'PHP error messages');
    bts_check($status === 'WARN' && str_starts_with($message, 'display_errors is on: the host keeps it on'), 'System Check\'s PHP error messages row warns that display_errors is on: ' . $status . ' ' . $message);

    // The sign-in idles out: its session's last request is long past.
    $file = sct_session_file($sessions, $id);
    file_put_contents($file, (string)preg_replace('/bms_active_at\|i:\d+;/', 'bms_active_at|i:' . (time() - 86400) . ';', (string)file_get_contents($file)));
    $idle = $jar + ['bms_remember[]' => 'x'];
    $response = bts_request($site, '/admin/', $idle, null, SCT_HTTPS);
    bts_check($response['status'] === 302 && sct_clean_page($response), 'After the sign-in idles out, the Dashboard beside a remembered-device cookie as a list asks to sign in, shows no PHP warning and keeps the site\'s headers (' . $response['status'] . ')');

    $jar = [];
    bts_expect(sct_sign_in($site, $jar, SCT_HTTPS)['status'] === 302, 'The owner signs in again');
    $page = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
    $signOut = $jar + ['bms_remember[]' => 'x'];
    $response = bts_request($site, '/admin/logout.php', $signOut, ['csrf_token' => bts_token($page['body'])], SCT_HTTPS);
    bts_check($response['status'] === 302 && !str_contains($response['body'], 'Warning') && bts_header($response, 'X-Frame-Options') === 'DENY', 'Signing out beside a remembered-device cookie as a list shows no PHP warning and keeps the site\'s headers (' . $response['status'] . ')');
    sct_check_removes($response, $name, [sct_path($path)], true, 'Signing out removes the session cookie');
}

/**
 * Sign in, and check each step that keeps a session the way an owner meets
 * it: no cookie for a visitor's page or the sign-in form; the sign-in sets
 * the site's cookie; the Dashboard resumes it without a new one; Sign out
 * all other devices, a password change when $password, and a remembered
 * device's return set the site's cookie for the new ID; signing out removes
 * it by its name and path, and the old ID signs nobody in; a page asked for
 * with it, which names no session then, removes it at $removedAt, the
 * site's path and PHP's cookie path where that is another. $request carries the
 * HTTPS header when $secure. $phpName is PHP's session name, whose cookie
 * no response sets. Returns the signed-in cookie jar of the session the
 * steps kept, before it signs out, for System Check.
 */
function sct_check_session_steps(string $site, string $path, bool $secure, array $request, string $phpName, array $removedAt, bool $password, callable $systemCheck): void
{
    $name = sct_name($path);
    $cookiePath = sct_path($path);

    $visitor = [];
    $home = bts_request($site, '/', $visitor, null, $request);
    bts_check($home['status'] === 200 && bts_set_cookies($home) === [], 'A visitor\'s page sets no cookie (' . $home['status'] . ', ' . sct_lines($home) . ')');
    $form = bts_request($site, '/admin/login.php', $visitor, null, $request);
    bts_check($form['status'] === 200 && bts_set_cookies($form) === [], 'The sign-in form sets no cookie (' . $form['status'] . ', ' . sct_lines($form) . ')');

    $jar = [];
    $signIn = sct_sign_in($site, $jar, $request);
    bts_expect($signIn['status'] === 302, 'The owner signs in (' . $signIn['status'] . ')');
    $id = sct_check_sets($signIn, $name, $cookiePath, $secure, 'The sign-in sets the site\'s session cookie, once, with the site\'s settings');
    if ($phpName !== $name) {
        sct_check_none($signIn, $phpName, 'The sign-in sets no cookie of PHP\'s session name');
    }
    $dashboard = bts_request($site, '/admin/', $jar, null, $request);
    bts_check($dashboard['status'] === 200, 'The Dashboard answers the signed-in owner (' . $dashboard['status'] . ')');
    sct_check_none($dashboard, $name, 'The Dashboard resumes the session without a new session cookie');

    $other = [];
    $otherSignIn = sct_sign_in($site, $other, $request);
    bts_expect($otherSignIn['status'] === 302, 'The owner signs in on another device');
    $page = bts_request($site, '/admin/user.php', $jar, null, $request);
    $signOutOthers = bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], $request);
    $newId = sct_check_sets($signOutOthers, $name, $cookiePath, $secure, 'Sign out all other devices sets the site\'s cookie for the session\'s new ID');
    bts_check($newId !== '' && $newId !== $id, 'The session has a new ID');
    bts_check(bts_request($site, '/admin/', $jar, null, $request)['status'] === 200, 'This browser stays signed in with it');
    bts_check(bts_request($site, '/admin/', $other, null, $request)['status'] === 302, 'The other device is signed out');

    if ($password) {
        $page = bts_request($site, '/admin/user.php', $jar, null, $request);
        $change = bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD, 'new_password' => BTS_OWNER_PASSWORD . 'x', 'confirm_password' => BTS_OWNER_PASSWORD . 'x'], $request);
        $changedId = sct_check_sets($change, $name, $cookiePath, $secure, 'A password change sets the site\'s cookie for the session\'s new ID');
        bts_check($changedId !== '' && $changedId !== $newId && bts_request($site, '/admin/', $jar, null, $request)['status'] === 200, 'This browser stays signed in with it');
        $page = bts_request($site, '/admin/user.php', $jar, null, $request);
        bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD . 'x', 'new_password' => BTS_OWNER_PASSWORD, 'confirm_password' => BTS_OWNER_PASSWORD], $request);
    }

    $device = [];
    $remembered = sct_sign_in($site, $device, $request, true);
    bts_expect($remembered['status'] === 302 && (string)($device['bms_remember'] ?? '') !== '', 'The owner signs in with Remember this device');
    unset($device[$name]);
    $back = bts_request($site, '/admin/', $device, null, $request);
    bts_check($back['status'] === 200, 'The remembered device signs the owner back in (' . $back['status'] . ')');
    sct_check_sets($back, $name, $cookiePath, $secure, 'It sets the site\'s session cookie for the new session');

    $systemCheck($jar);

    $page = bts_request($site, '/admin/', $jar, null, $request);
    $kept = $jar;
    $signOut = bts_request($site, '/admin/logout.php', $jar, ['csrf_token' => bts_token($page['body'])], $request);
    bts_check($signOut['status'] === 302, 'The owner signs out (' . $signOut['status'] . ')');
    sct_check_removes($signOut, $name, [$cookiePath], $secure, 'Signing out removes the site\'s session cookie by its name and path');
    $stale = $kept;
    bts_check(bts_request($site, '/admin/', $kept, null, $request)['status'] === 302, 'The signed-out session\'s ID signs nobody in');
    $page = bts_request($site, '/', $stale, null, $request);
    sct_check_removes($page, $name, $removedAt, $secure, 'A page asked for with its cookie, which names no session now, removes the cookie at the site\'s path'
        . (count($removedAt) > 1 ? ' and at PHP\'s cookie path, /' : ''));
}

/** A program on PATH or in the usual system folders, or ''. */
function sct_binary(array $names): string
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
function sct_php_fpm(): string
{
    foreach (array_unique(['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm', 'php-fpm8.5', 'php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1']) as $name) {
        $binary = sct_binary([$name]);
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
function sct_nginx_server(string $example, string $docroot, string $path, int $port, string $socket): string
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
function sct_fastcgi_params(string $directory): void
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

// The settings the host locks in each PHP-FPM pool, as the pool's lines,
// and the folders its sites are in.
$lockedSettings = [
    'lifetime' => ['php_admin_value[session.cookie_lifetime] = 0'],
    'path' => ['php_admin_value[session.cookie_path] = /'],
    'secure' => ['php_admin_flag[session.cookie_secure] = off'],
    'httponly' => ['php_admin_flag[session.cookie_httponly] = on'],
    'samesite' => ['php_admin_value[session.cookie_samesite] = Strict'],
];
$lockedSettings['all'] = array_merge(...array_values($lockedSettings));
$lockedSettings['all'][] = 'php_admin_value[session.name] = PHPSESSID';
$lockedSettings['all'][] = 'php_admin_flag[session.use_cookies] = off';
$lockedSettings['auto start'] = array_merge($lockedSettings['all'], ['php_admin_flag[session.auto_start] = on']);
$lockedSettings['php_value'] = ['php_value[session.cookie_path] = /'];
// Not a session cookie setting: PHP's warnings shown on the page, with no
// output buffer, which the site can't change either.
$lockedSettings['display errors'] = ['php_admin_flag[display_errors] = on', 'php_admin_value[output_buffering] = 0', 'php_admin_value[error_reporting] = ' . E_WARNING];
$lockedNames = [
    'lifetime' => ['session.cookie_lifetime'],
    'path' => ['session.cookie_path'],
    'secure' => ['session.cookie_secure'],
    'httponly' => ['session.cookie_httponly'],
    'samesite' => ['session.cookie_samesite'],
    'all' => ['session.name', 'session.use_cookies', 'session.cookie_lifetime', 'session.cookie_path', 'session.cookie_secure', 'session.cookie_httponly', 'session.cookie_samesite'],
    'php_value' => [],
    'display errors' => [],
];
$lockedNames['auto start'] = $lockedNames['all'];
$fpmSites = [
    ['lifetime', ''], ['path', ''], ['path', '/blog'], ['secure', ''], ['httponly', ''], ['samesite', ''],
    ['all', ''], ['all', '/blog'], ['auto start', '/blog'], ['php_value', ''], ['php_value', '/blog'], ['display errors', ''],
];

bts_section('Under PHP-FPM behind Nginx, with PHP\'s session cookie settings locked, the site sends its own session cookie', static function () use ($source, $isRoot, $lockedSettings, $lockedNames, $fpmSites): void {
    $fpm = sct_php_fpm();
    $nginx = sct_binary(['nginx']);
    if ($fpm === '' || $nginx === '') {
        $missing = $fpm === '' ? 'PHP-FPM with pdo_mysql' : 'Nginx';
        if (getenv('BMS_SESSION_COOKIE_TEST_REQUIRE') === '1') {
            bts_check(false, $missing . ' is installed');
        } else {
            bts_skip('The locked settings under PHP-FPM', $missing . ' is not installed');
        }
        return;
    }
    $directory = bts_temp_dir('session-cookie-servers');
    chmod($directory, 0755);
    $example = (string)file_get_contents($source . '/docs/server/bonumark-stream-nginx.conf');
    $sites = [];
    $pools = "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n";
    $servers = '';
    $processes = [];
    try {
        foreach ($fpmSites as $index => [$lock, $path]) {
            $address = bts_free_address();
            $site = bts_site_start(['source' => $source, 'path' => $path, 'address' => $address, 'serve' => false, 'config' => ['trusted_proxies' => ['127.0.0.1']]]);
            $socket = $directory . '/pool' . $index . '.sock';
            $sessions = bts_site($site)['root'] . '/sessions';
            $pools .= "\n[pool{$index}]\n" . ($isRoot ? "user = root\ngroup = root\n" : '')
                . "listen = {$socket}\nlisten.mode = 0666\npm = ondemand\npm.max_children = 3\npm.process_idle_timeout = 30s\ncatch_workers_output = yes\nclear_env = no\n"
                . "php_admin_value[session.save_path] = {$sessions}\nphp_admin_value[error_log] = {$directory}/pool{$index}-php-error.log\nphp_admin_flag[log_errors] = on\n"
                // Upload progress off, as PHP's current releases have it: some
                // have it on by default, and System Check's row warns of it.
                . "php_value[session.upload_progress.enabled] = off\n"
                . implode("\n", $lockedSettings[$lock]) . "\n";
            $servers .= sct_nginx_server($example, bts_site($site)['docroot'], $path, (int)substr($address, strrpos($address, ':') + 1), $socket) . "\n";
            $sites[] = ['id' => $site, 'lock' => $lock, 'path' => $path, 'address' => $address];
        }
        file_put_contents($directory . '/php-fpm.conf', $pools);
        $processes[] = bts_start(array_merge([$fpm, '-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory, null, $directory . '/php-fpm.conf');
        sct_fastcgi_params($directory);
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
            bts_expect(bts_wait_for_address($site['address'], 10.0), 'Nginx serves the site with session cookie settings ' . $site['lock']);
        }

        foreach ($sites as $site) {
            if ($site['lock'] === 'display errors') {
                fwrite(STDOUT, "\n== Under PHP-FPM, with PHP's warnings shown on the page and no output buffer, both locked, at the root, over HTTPS\n");
                try {
                    sct_check_unreadable_session($site['id'], $site['path'], true);
                    sct_check_cookie_shapes($site['id'], $site['path']);
                } catch (Throwable $e) {
                    bts_check(false, 'The steps ran without error (' . bts_describe($e) . ')');
                }
                continue;
            }
            $label = $site['lock'] === 'php_value' ? 'session.cookie_path set with php_value, which locks nothing' : 'PHP\'s ' . implode(', ', $lockedNames[$site['lock']]) . ' locked' . ($site['lock'] === 'auto start' ? ', with session.auto_start on' : '');
            fwrite(STDOUT, "\n== Under PHP-FPM, " . $label . ($site['path'] !== '' ? ', in the folder ' . $site['path'] : ', at the root') . ", over HTTPS\n");
            $path = $site['path'];
            $removedAt = $path !== '' ? [sct_path($path), '/'] : ['/'];
            $phpName = $lockedNames[$site['lock']] !== [] && in_array('session.name', $lockedNames[$site['lock']], true) ? 'PHPSESSID' : sct_name($path);
            $names = $lockedNames[$site['lock']];
            try {
                sct_check_session_steps($site['id'], $path, true, SCT_HTTPS, $phpName, $removedAt, false, static function (array $jar) use ($site, $names): void {
                [$status, $message] = sct_system_check_row($site['id'], $jar, SCT_HTTPS, 'PHP error messages');
                bts_check($status === 'PASS' && str_starts_with($message, 'display_errors is off'), 'System Check\'s PHP error messages row passes where the site turns display_errors off: ' . $status . ' ' . $message);
                [$status, $message] = sct_system_check_row($site['id'], $jar, SCT_HTTPS);
                if ($names === []) {
                    bts_check($status === 'PASS' && !str_contains($message, 'locks'), 'System Check\'s PHP sessions row names no locked setting: ' . $status . ' ' . $message);
                    return;
                }
                $expected = 'The host locks ' . (count($names) === 1 ? $names[0] : implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names)) . ' in PHP\'s settings, so no site can change ' . (count($names) === 1 ? 'it' : 'them') . '. Bonumark Stream sends its own session cookie anyway, in place of PHP\'s, with its own name and path, Secure on HTTPS, HttpOnly and SameSite=Lax.';
                bts_check(str_ends_with($message, ' ' . $expected) && $status === ($site['lock'] === 'auto start' ? 'WARN' : 'PASS'), 'System Check\'s PHP sessions row names the locked settings and says the site sends its own cookie anyway: ' . $status . ' ' . $message);
                });
            } catch (Throwable $e) {
                // The next site's steps still run.
                bts_check(false, 'The steps ran without error (' . bts_describe($e) . ')');
            }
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

// The same settings changed without a lock: as the host sets them in
// php.ini or with php_value, or as a site sets them itself.
$changed = ['session.cookie_lifetime=3600', 'session.cookie_path=/', 'session.cookie_secure=0', 'session.cookie_httponly=0', 'session.cookie_samesite=Strict', 'session.name=OTHERSESS'];
$builtinSites = [
    ['PHP\'s session cookie settings changed', $changed, '/blog', true],
    ['session.use_cookies off', ['session.use_cookies=0'], '', true],
    ['session.use_cookies off, over HTTP', ['session.use_cookies=0'], '', false],
    ['all of them changed, with session.use_cookies off', array_merge($changed, ['session.use_cookies=0']), '/blog', true],
    ['all of them changed, under session.auto_start', array_merge($changed, ['session.use_cookies=0', 'session.auto_start=1']), '/blog', true],
];
foreach ($builtinSites as [$label, $ini, $path, $secure]) {
    bts_section('On PHP\'s built-in server, with ' . $label . ($path !== '' ? ', in the folder ' . $path : ', at the root') . ', the site sends its own session cookie', static function () use ($source, $label, $ini, $path, $secure): void {
        // Upload progress off, as PHP's current releases have it: some have
        // it on by default, and System Check's row warns of it.
        $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => ['trusted_proxies' => ['127.0.0.1']], 'php_ini' => array_merge($ini, ['session.upload_progress.enabled=0'])]);
        try {
            $phpName = in_array('session.name=OTHERSESS', $ini, true) ? 'OTHERSESS' : sct_name($path);
            // PHP's cookie path is /, as by default, in every setup here.
            $removedAt = $path !== '' ? [sct_path($path), '/'] : ['/'];
            $request = $secure ? SCT_HTTPS : [];
            sct_check_session_steps($site, $path, $secure, $request, $phpName, $removedAt, true, static function (array $jar) use ($site, $request, $ini): void {
                [$status, $message] = sct_system_check_row($site, $jar, $request);
                $autoStart = in_array('session.auto_start=1', $ini, true);
                bts_check($status === ($autoStart ? 'WARN' : 'PASS') && str_starts_with($message, $autoStart ? 'session.auto_start is on' : 'session.auto_start is off.') && !str_contains($message, 'locks'),
                    'System Check\'s PHP sessions row names no locked setting: ' . $status . ' ' . $message);
            });
        } finally {
            bts_site_stop($site);
        }
    });
}

bts_section('After an idle sign-in hands over to a remembered device, the site sends its own session cookie', static function () use ($source, $changed): void {
    $path = '/blog';
    $name = sct_name($path);
    $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => ['trusted_proxies' => ['127.0.0.1']],
        'php_ini' => array_merge($changed, ['session.use_cookies=0', 'session.gc_maxlifetime=1', 'session.gc_probability=0'])]);
    try {
        $jar = [];
        $signIn = sct_sign_in($site, $jar, SCT_HTTPS, true);
        bts_expect($signIn['status'] === 302 && (string)($jar['bms_remember'] ?? '') !== '', 'The owner signs in with Remember this device');
        $first = sct_check_sets($signIn, $name, sct_path($path), true, 'The sign-in sets the site\'s session cookie');
        $earlier = $jar;
        sleep(2);
        $back = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
        bts_check($back['status'] === 200, 'After the sign-in idles out, the remembered device signs the owner back in (' . $back['status'] . ')');
        $handed = sct_check_sets($back, $name, sct_path($path), true, 'It sets the site\'s session cookie for the new session, once');
        bts_check($handed !== '' && $handed !== $first, 'The new session has a new ID');
        $stale = bts_request($site, '/admin/', $earlier, null, SCT_HTTPS);
        bts_check($stale['status'] === 302, 'A request sent on the session the sign-in left is not signed in (' . $stale['status'] . ')');
        sct_check_none($stale, $name, 'It gets no session cookie, so the browser keeps the new one');
        bts_check(bts_request($site, '/admin/', $jar, null, SCT_HTTPS)['status'] === 200, 'The new session is still signed in');

        // The same hand-over as the first request of a session whose cookie
        // the site didn't send, which PHP's cookie path, /, could hold.
        $jar = [];
        $first = sct_check_sets(sct_sign_in($site, $jar, SCT_HTTPS, true), $name, sct_path($path), true, 'The owner signs in again with Remember this device');
        sct_forget_cookie(bts_site($site)['root'] . '/sessions', $first);
        sleep(2);
        $back = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
        bts_check($back['status'] === 200, 'After that sign-in idles out, the remembered device signs the owner back in (' . $back['status'] . ')');
        $handed = sct_check_sets($back, $name, sct_path($path), true, 'It sets the site\'s session cookie for the new session, after removing one at PHP\'s cookie path, /', ['/']);
        bts_check($handed !== '' && $handed !== $first, 'The new session has a new ID');
    } finally {
        bts_site_stop($site);
    }
});

bts_section('Where PHP\'s cookie path is a longer one within the site\'s, each session cookie the site sends removes the one there', static function () use ($source): void {
    $name = 'bms_session_root';
    $site = bts_site_start(['source' => $source, 'config' => ['trusted_proxies' => ['127.0.0.1']], 'php_ini' => ['session.cookie_path=/admin/']]);
    try {
        $jar = [];
        $signIn = sct_sign_in($site, $jar, SCT_HTTPS, true);
        bts_expect($signIn['status'] === 302 && (string)($jar['bms_remember'] ?? '') !== '', 'The owner signs in with Remember this device');
        $id = sct_check_sets($signIn, $name, '/', true, 'The sign-in sets the site\'s session cookie, after removing one at PHP\'s cookie path, /admin/', ['/admin/']);
        sct_check_none(bts_request($site, '/admin/', $jar, null, SCT_HTTPS), $name, 'The Dashboard resumes the session without a new session cookie');
        // A cookie an earlier build left at /admin/, which names no session
        // now, comes first in the browser's requests for the Admin.
        $jar[$name] = bin2hex(random_bytes(13));
        $back = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
        bts_check($back['status'] === 200, 'The remembered device signs the owner back in (' . $back['status'] . ')');
        $newId = sct_check_sets($back, $name, '/', true, 'It sets the site\'s session cookie for the new session, after removing the one at /admin/', ['/admin/']);
        bts_check($newId !== '' && $newId !== $id, 'The new session has a new ID');
        $page = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
        bts_check($page['status'] === 200, 'The next Admin page answers the signed-in owner');
        sct_check_none($page, $name, 'It sends no session cookie');
        $signOut = bts_request($site, '/admin/logout.php', $jar, ['csrf_token' => bts_token($page['body'])], SCT_HTTPS);
        bts_check($signOut['status'] === 302, 'The owner signs out (' . $signOut['status'] . ')');
        sct_check_removes($signOut, $name, ['/', '/admin/'], true, 'Signing out removes the cookie at the site\'s path and at /admin/');
    } finally {
        bts_site_stop($site);
    }
});

bts_section('A session PHP can\'t read gets no session cookie, and the browser keeps the site\'s', static function () use ($source): void {
    foreach (['', '/blog'] as $path) {
        $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => ['trusted_proxies' => ['127.0.0.1']], 'php_ini' => ['display_errors=0', 'log_errors=1']]);
        try {
            sct_check_unreadable_session($site, $path, false);
        } finally {
            bts_site_stop($site);
        }
    }
});

bts_section('A sign-in whose cookie the site didn\'t send gets a new ID and the site\'s cookie, in place of the browser\'s', static function () use ($source): void {
    foreach (['' => [], '/blog' => ['/']] as $path => $removedAt) {
        $site = bts_site_start(['source' => $source, 'path' => (string)$path, 'config' => ['trusted_proxies' => ['127.0.0.1']]]);
        try {
            $path = (string)$path;
            $where = $path !== '' ? ' in the folder ' . $path : ' at the root';
            $name = sct_name($path);
            $sessions = bts_site($site)['root'] . '/sessions';
            $jar = [];
            $signIn = sct_sign_in($site, $jar, SCT_HTTPS);
            bts_expect($signIn['status'] === 302, 'The owner signs in' . $where);
            $id = sct_check_sets($signIn, $name, sct_path($path), true, 'The sign-in sets the site\'s session cookie');
            // A sign-in kept from a build that left the cookie to PHP: its
            // session holds no record of the cookie the site sent.
            sct_forget_cookie($sessions, $id);
            $dashboard = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
            bts_check($dashboard['status'] === 200, 'The Dashboard answers the signed-in owner (' . $dashboard['status'] . ')');
            $again = sct_check_sets($dashboard, $name, sct_path($path), true, 'It sends the site\'s cookie, with the site\'s settings' . ($removedAt !== [] ? ', after removing one at PHP\'s cookie path, /' : ''), $removedAt);
            bts_check($again !== '' && $again !== $id, 'For a new ID of the session');
            $next = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
            bts_check($next['status'] === 200, 'The next page answers the signed-in owner');
            sct_check_none($next, $name, 'It sends no session cookie: the site sent this session\'s cookie');
            $copy = [$name => $id];
            $copied = bts_request($site, '/admin/', $copy, null, SCT_HTTPS);
            bts_check($copied['status'] === 302, 'A copy of the earlier cookie no longer signs in (' . $copied['status'] . ')');
            sct_check_none($copied, $name, 'It gets no session cookie');
            bts_check(!str_contains((string)@file_get_contents(sct_session_file($sessions, $id)), 'bms_user_id'), 'The session under the earlier ID holds no sign-in');
            bts_check(bts_request($site, '/admin/', $jar, null, SCT_HTTPS)['status'] === 200, 'The browser stays signed in');

            $replaced = $removedAt !== [] ? ', after removing one at PHP\'s cookie path, /' : '';
            // The first request that brings the earlier cookie keeps the
            // sign-in, whichever browser sends it.
            $jar = [];
            $id = sct_check_sets(sct_sign_in($site, $jar, SCT_HTTPS), $name, sct_path($path), true, 'The owner signs in again' . $where);
            sct_forget_cookie($sessions, $id);
            $other = [$name => $id];
            $first = bts_request($site, '/admin/', $other, null, SCT_HTTPS);
            $moved = sct_check_sets($first, $name, sct_path($path), true, 'Sent first from another browser, the earlier cookie gets the site\'s cookie' . $replaced, $removedAt);
            bts_check($first['status'] === 200 && $moved !== '' && $moved !== $id, 'It opens the Dashboard under a new ID (' . $first['status'] . ')');
            bts_check(bts_request($site, '/admin/', $jar, null, SCT_HTTPS)['status'] === 302, 'After it, the earlier cookie no longer signs in from the browser it came from');
            bts_check(bts_request($site, '/admin/', $other, null, SCT_HTTPS)['status'] === 200, 'The browser that sent it first stays signed in');
            // The Stream composer's post closes the session and starts it
            // again before it saves.
            $jar = [];
            $id = sct_check_sets(sct_sign_in($site, $jar, SCT_HTTPS), $name, sct_path($path), true, 'The owner signs in again' . $where);
            $composer = bts_request($site, '/admin/stream-composer.php', $jar, null, SCT_HTTPS);
            $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
            bts_expect($key !== '', 'The Stream composer has its request key');
            sct_forget_cookie($sessions, $id);
            $posted = bts_request($site, '/admin/quick-post.php', $jar, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => 'A draft from the composer.', 'stream_slug' => 'composer-first', 'stream_submit_action' => 'draft'], SCT_HTTPS);
            bts_check($posted['status'] === 302 && (bts_row($site, 'posts', 'slug = ?', ['composer-first'])['status'] ?? '') === 'draft', 'A Stream composer post as the first request saves its draft (' . $posted['status'] . ')');
            $renewed = sct_check_sets($posted, $name, sct_path($path), true, 'It sends the site\'s cookie, with the site\'s settings' . $replaced, $removedAt);
            bts_check($renewed !== '' && $renewed !== $id, 'For a new ID of the session');
            $copy = [$name => $id];
            bts_check(bts_request($site, '/admin/', $copy, null, SCT_HTTPS)['status'] === 302, 'A copy of the earlier cookie no longer signs in');
            sct_check_none(bts_request($site, '/admin/', $jar, null, SCT_HTTPS), $name, 'The next page sends no session cookie');

            // A first request that gives the session a new ID.
            $jar = [];
            $id = sct_check_sets(sct_sign_in($site, $jar, SCT_HTTPS), $name, sct_path($path), true, 'The owner signs in again' . $where);
            $page = bts_request($site, '/admin/user.php', $jar, null, SCT_HTTPS);
            sct_forget_cookie($sessions, $id);
            $others = bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], SCT_HTTPS);
            $newId = sct_check_sets($others, $name, sct_path($path), true, 'Sign out all other devices as the first request sets the site\'s cookie for the session\'s new ID' . $replaced, $removedAt);
            bts_check($newId !== '' && $newId !== $id && bts_request($site, '/admin/', $jar, null, SCT_HTTPS)['status'] === 200, 'The session has a new ID, and this browser stays signed in with it');

            // A first request that signs out.
            $page = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
            sct_forget_cookie($sessions, $newId);
            $signOut = bts_request($site, '/admin/logout.php', $jar, ['csrf_token' => bts_token($page['body'])], SCT_HTTPS);
            bts_check($signOut['status'] === 302, 'The owner signs out as the first request (' . $signOut['status'] . ')');
            sct_check_removes($signOut, $name, array_merge([sct_path($path)], $removedAt), true, 'Signing out removes the cookie at the site\'s path' . ($removedAt !== [] ? ' and at PHP\'s cookie path, /' : ''));
        } finally {
            bts_site_stop($site);
        }
    }

    $site = bts_site_start(['source' => $source, 'config' => ['trusted_proxies' => ['127.0.0.1']]]);
    try {
        $jar = [];
        $signIn = sct_sign_in($site, $jar, []);
        bts_expect($signIn['status'] === 302, 'The owner signs in over HTTP');
        $id = sct_check_sets($signIn, 'bms_session_root', '/', false, 'The HTTP sign-in sets the site\'s session cookie, without Secure');
        $https = bts_request($site, '/admin/', $jar, null, SCT_HTTPS);
        bts_check($https['status'] === 200, 'The Dashboard over HTTPS answers the signed-in owner');
        bts_check(sct_check_sets($https, 'bms_session_root', '/', true, 'It sends the site\'s cookie again, with Secure') === $id, 'For the same session');
        sct_check_none(bts_request($site, '/admin/', $jar, null, SCT_HTTPS), 'bms_session_root', 'The next HTTPS page sends no session cookie');
    } finally {
        bts_site_stop($site);
    }
});

bts_section('The installer sends the site\'s own session cookie, with PHP\'s session cookie settings changed', static function () use ($source, $changed): void {
    $path = '/blog';
    $name = sct_name($path);
    $cookiePath = sct_path($path);
    $site = bts_site_start(['source' => $source, 'path' => $path, 'install' => false, 'php_ini' => array_merge($changed, ['session.use_cookies=0'])]);
    try {
        $root = bts_site($site)['root'];
        $jar = [];
        $first = bts_request($site, '/install.php', $jar);
        bts_expect($first['status'] === 200, 'The installer answers');
        $started = sct_check_sets($first, $name, $cookiePath, false, 'The installer\'s first page sets the site\'s session cookie, for the folder');
        sct_check_none($first, 'OTHERSESS', 'It sets no cookie of PHP\'s session name');
        $page = bts_request($site, '/install.php', $jar);
        sct_check_none($page, $name, 'The next page resumes the installer\'s session without a new cookie');
        preg_match('/Setup key: ([A-Z0-9-]+)/', (string)@file_get_contents($root . '/_bonumark_stream/setup-key.php'), $key);
        $token = bts_token($page['body'], '', 'install_token');
        $entered = bts_request($site, '/install.php?step=key', $jar, ['install_token' => $token, 'setup_key' => (string)($key[1] ?? '')]);
        bts_expect($entered['status'] === 302, 'The installer accepts the setup key');
        $keyed = sct_check_sets($entered, $name, $cookiePath, false, 'The accepted setup key sets the site\'s cookie for the session\'s new ID');
        bts_check($keyed !== '' && $keyed !== $started, 'The session has a new ID');
        $page = bts_request($site, '/install.php?step=database', $jar);
        $database = bts_request($site, '/install.php?step=database', $jar, [
            'install_token' => bts_token($page['body'], '', 'install_token'), 'db_name' => (string)getenv('BMS_DB_NAME'), 'db_user' => (string)getenv('BMS_DB_USER'),
            'db_password' => (string)getenv('BMS_DB_PASS'), 'db_host' => (string)getenv('BMS_DB_HOST'), 'table_prefix' => bts_site($site)['prefix'],
        ]);
        bts_expect($database['status'] === 302, 'The installer accepts the database (' . $database['status'] . ')');
        sct_check_none($database, $name, 'The database step sends no new session cookie');
        $page = bts_request($site, '/install.php?step=setup', $jar);
        $setup = bts_request($site, '/install.php?step=setup', $jar, [
            'install_token' => bts_token($page['body'], '', 'install_token'), 'site_name' => 'Session Cookie Site', 'site_tagline' => 'Disposable', 'timezone' => 'UTC',
            'display_name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test', 'password' => BTS_OWNER_PASSWORD, 'confirm_password' => BTS_OWNER_PASSWORD, 'private_storage_verified' => '1',
        ]);
        bts_expect($setup['status'] === 302 && is_file($root . '/_bonumark_stream/installed.lock'), 'The installer installs the site (' . $setup['status'] . ')');
        $owner = sct_check_sets($setup, $name, $cookiePath, false, 'Installing sets the site\'s cookie for the signed-in owner\'s new session ID');
        bts_check($owner !== '' && $owner !== $keyed, 'The owner\'s session has a new ID');
        $dashboard = bts_request($site, '/admin/', $jar);
        bts_check($dashboard['status'] === 200, 'The new owner is signed in with it (' . $dashboard['status'] . ')');
        sct_check_none($dashboard, $name, 'The Dashboard sends no new session cookie');
    } finally {
        bts_site_stop($site);
    }
});

bts_finish('Session cookie runtime test');
