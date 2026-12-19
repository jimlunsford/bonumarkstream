<?php
/**
 * A session PHP starts on its own: HTTP regression test (Work 72).
 *
 * With session.auto_start on, PHP starts a session on every request before
 * the site's code runs. The site ends it without saving it and takes back
 * its cookie, so each request runs as it does with session.auto_start off:
 *
 * - a request without a session cookie leaves no session file and gets
 *   the same cookies and cache headers as without session.auto_start: a
 *   visitor's page, the sign-in form, a feed, robots.txt and the Remote
 *   API's status, under session.cache_limiter nocache, public and private;
 * - a PHP session cookie that names a session another application keeps
 *   leaves that session as it was, byte for byte and with its time, and a
 *   sign-in made with it gets a session of the site's own;
 * - a made-up PHP session cookie, or a made-up cookie of the site's own,
 *   leaves no session file, with session.use_strict_mode off and on;
 * - where the host gives PHP's sessions the site's cookie name, the site's
 *   session is kept from one request to the next, and a sign-in kept from
 *   before the site recorded its cookie gets a new ID and stays signed in,
 *   while a copy of its earlier cookie no longer signs in (Work 74);
 * - a sign-in gets the site's own cookie, with its name, path, HttpOnly
 *   and SameSite, Secure on HTTPS behind a trusted proxy, and in a site in
 *   a folder that folder's name and path;
 * - a sign-in made in PHP's session before ends once: PHP's session is
 *   removed, so its ID signs nobody in under any cookie name, the sign-in
 *   form answers, and a remembered device signs the browser back in under
 *   the site's own session;
 * - System Check says that session.auto_start is on and what it means, and
 *   passes the same row without it.
 *
 * BMS_SESSION_AUTO_START_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit. Requires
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

$source = rtrim((string)getenv('BMS_SESSION_AUTO_START_TEST_SOURCE') ?: dirname(__DIR__), '/');
$phpName = (string)ini_get('session.name') ?: 'PHPSESSID';

/** The session files of a site's session folder, file name => contents. */
function sas_session_files(string $site): array
{
    $files = [];
    foreach (glob(bts_site($site)['root'] . '/sessions/sess_*') ?: [] as $file) {
        $files[basename($file)] = (string)file_get_contents($file);
    }
    ksort($files);
    return $files;
}

/** The path of the session file of the session $id. */
function sas_session_file(string $site, string $id): string
{
    return bts_site($site)['root'] . '/sessions/sess_' . $id;
}

/** Whether the site's session folder holds the session $id. */
function sas_has_session(string $site, string $id): bool
{
    clearstatcache();
    return is_file(sas_session_file($site, $id));
}

/**
 * What a cache and a browser keep of a response: its status, the names of
 * the cookies it sets, its Cache-Control and Pragma, whether Expires is in
 * the past or the future, and whether it sends Last-Modified.
 */
function sas_profile(array $response): array
{
    $expires = bts_header($response, 'Expires');
    $time = $expires === '' ? false : strtotime($expires);
    return [
        'status' => $response['status'],
        'cookies' => array_map(static fn(string $line): string => (string)preg_replace('/^Set-Cookie:\s*([^=;]*)=.*$/i', '$1', $line), bts_set_cookies($response)),
        'cache-control' => bts_header($response, 'Cache-Control'),
        'pragma' => bts_header($response, 'Pragma'),
        'expires' => $expires === '' ? 'none' : ($time !== false && $time > time() ? 'future' : 'past'),
        'last-modified' => bts_header($response, 'Last-Modified') === '' ? 'none' : 'sent',
    ];
}

/**
 * The attributes of the cookie $name a response sets, lower-cased, with
 * its value under "value", or [] when it sets none.
 */
function sas_cookie(array $response, string $name): array
{
    $line = bts_set_cookie($response, $name);
    if ($line === '') {
        return [];
    }
    $parts = array_map('trim', explode(';', $line));
    $cookie = ['value' => (string)array_shift($parts)];
    foreach ($parts as $part) {
        [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
        $cookie[strtolower($key)] = strtolower($value);
    }
    return $cookie;
}

/** Check that $cookie is the site's own session cookie, set for $path, with Secure when $secure. */
function sas_check_site_cookie(array $cookie, string $path, bool $secure, string $label): void
{
    $ok = $cookie !== [] && ($cookie['path'] ?? '') === strtolower($path) && array_key_exists('httponly', $cookie)
        && ($cookie['samesite'] ?? '') === 'lax' && array_key_exists('secure', $cookie) === $secure && !array_key_exists('expires', $cookie);
    bts_check($ok, $label . ' (' . json_encode($cookie) . ')');
}

/** The status and message of System Check's row $label. */
function sas_system_check_row(string $html, string $label): array
{
    if (preg_match('#<span class="operation-risk-label [^"]*">([A-Z]+)</span>\s*<div><h3>' . preg_quote($label, '#') . '</h3><p>([^<]*)</p>#', $html, $match) !== 1) {
        return ['', ''];
    }
    return [$match[1], html_entity_decode($match[2], ENT_QUOTES, 'UTF-8')];
}

/** Sign in on the Admin form with the cookies in $cookies, as a browser that has them does. */
function sas_sign_in(string $site, array &$cookies, bool $remember = false, array $request = []): array
{
    $page = bts_request($site, '/admin/login.php', $cookies, null, $request);
    $form = ['csrf_token' => bts_token($page['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD];
    if ($remember) {
        $form['remember_me'] = '1';
    }
    return bts_request($site, '/admin/login.php', $cookies, $form, $request);
}

// The answers a request without a session gets, under each of the
// session.cache_limiter values whose headers differ, with and without
// session.auto_start.
foreach (['nocache', 'public', 'private'] as $limiter) {
    bts_section('With session.auto_start and session.cache_limiter ' . $limiter . ', a request without a session leaves none behind and gets the answer it gets without session.auto_start', static function () use ($source, $limiter, $phpName): void {
        $reference = bts_site_start(['source' => $source, 'php_ini' => ['session.cache_limiter=' . $limiter]]);
        $site = bts_site_start(['source' => $source, 'php_ini' => ['session.auto_start=1', 'session.cache_limiter=' . $limiter]]);
        try {
            foreach (['/' => 'A visitor\'s home page', '/admin/login.php' => 'The sign-in form', '/feed.xml' => 'A feed', '/robots.txt' => 'robots.txt', '/api/v1/status' => 'The Remote API\'s status', '/search.php?q=test' => 'Search'] as $path => $label) {
                $none = [];
                $expected = sas_profile(bts_request($reference, $path, $none));
                $none = [];
                $response = bts_request($site, $path, $none);
                bts_check(bts_set_cookie($response, $phpName) === '', $label . ' sets no PHP session cookie');
                bts_check_same(sas_profile($response), $expected, $label . '\'s cookies and cache headers');
            }
            bts_check_same(sas_session_files($site), [], 'The session files those requests leave');
        } finally {
            bts_site_stop($site);
            bts_site_stop($reference);
        }
    });
}

bts_section('With session.auto_start, a PHP session cookie of another application leaves its session as it was', static function () use ($source, $phpName): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => ['session.auto_start=1']]);
    try {
        $other = 'otherapp' . bin2hex(random_bytes(9));
        $file = sas_session_file($site, $other);
        $kept = 'other_app|s:7:"keep me";';
        file_put_contents($file, $kept);
        $time = time() - 120;
        touch($file, $time);

        $cookies = [$phpName => $other];
        $home = bts_request($site, '/', $cookies);
        bts_check($home['status'] === 200 && bts_set_cookies($home) === [], 'The home page answers and sets no cookie (' . json_encode(bts_set_cookies($home)) . ')');
        clearstatcache();
        bts_check(is_file($file) && file_get_contents($file) === $kept && filemtime($file) === $time, 'The other application\'s session is left as it was, with its time');

        $signIn = sas_sign_in($site, $cookies);
        bts_expect($signIn['status'] === 302, 'The owner signs in with that cookie in the browser');
        bts_check(bts_set_cookie($signIn, $phpName) === '', 'The sign-in sets no PHP session cookie');
        $cookie = sas_cookie($signIn, 'bms_session_root');
        sas_check_site_cookie($cookie, '/', false, 'The sign-in sets the site\'s own session cookie');
        $id = (string)($cookie['value'] ?? '');
        bts_check($id !== '' && $id !== $other, 'The site\'s session has an ID of its own');
        clearstatcache();
        bts_check(file_get_contents($file) === $kept && filemtime($file) === $time, 'The other application\'s session is still as it was after the sign-in');
        bts_check(sas_has_session($site, $id) && str_contains((string)file_get_contents(sas_session_file($site, $id)), 'bms_user_id'), 'The sign-in is kept in the site\'s own session');
        $dashboard = bts_request($site, '/admin/', $cookies);
        bts_check($dashboard['status'] === 200 && bts_set_cookie($dashboard, $phpName) === '', 'The Dashboard answers the signed-in owner, with no PHP session cookie');
        clearstatcache();
        bts_check(file_get_contents($file) === $kept && filemtime($file) === $time, 'The other application\'s session is still as it was after the Dashboard');

        // Only the site's cookie names the site's session. Named by PHP's
        // cookie, a session with a sign-in is one PHP resumed, and it ends.
        $jar = [$phpName => $id];
        $page = bts_request($site, '/admin/', $jar);
        bts_check($page['status'] === 302 && str_contains($page['location'], 'login.php'), 'The site\'s session ID in a PHP session cookie signs nobody in (' . $page['status'] . ')');
        bts_check(!sas_has_session($site, $id), 'That session, which holds a sign-in, is removed');
        clearstatcache();
        bts_check(file_get_contents($file) === $kept && filemtime($file) === $time, 'The other application\'s session is still as it was at the end');
    } finally {
        bts_site_stop($site);
    }
});

foreach (['0' => 'off', '1' => 'on'] as $strict => $state) {
    bts_section('With session.auto_start and session.use_strict_mode ' . $state . ', a made-up session cookie leaves no session file', static function () use ($source, $phpName, $strict): void {
        $site = bts_site_start(['source' => $source, 'php_ini' => ['session.auto_start=1', 'session.use_strict_mode=' . $strict]]);
        try {
            $madeUp = 'madeup' . bin2hex(random_bytes(10));
            $cookies = [$phpName => $madeUp];
            $home = bts_request($site, '/', $cookies);
            bts_check($home['status'] === 200 && bts_set_cookie($home, $phpName) === '', 'A made-up PHP session cookie: the home page answers and sets no PHP session cookie');
            $signInForm = bts_request($site, '/admin/login.php', $cookies);
            bts_check($signInForm['status'] === 200 && bts_set_cookie($signInForm, $phpName) === '', 'A made-up PHP session cookie: the sign-in form answers and sets no PHP session cookie');
            bts_check_same(sas_session_files($site), [], 'The session files a made-up PHP session cookie leaves');

            $madeUp = 'madeup' . bin2hex(random_bytes(10));
            $cookies = ['bms_session_root' => $madeUp];
            $home = bts_request($site, '/admin/', $cookies);
            bts_check($home['status'] === 302 && bts_set_cookie($home, $phpName) === '' && !isset($cookies['bms_session_root']), 'A made-up session cookie of the site\'s own signs nobody in, and is deleted');
            bts_check_same(sas_session_files($site), [], 'The session files a made-up session cookie of the site\'s own leaves');
        } finally {
            bts_site_stop($site);
        }
    });
}

bts_section('With session.auto_start and PHP\'s sessions given the site\'s cookie name, the site\'s session is kept', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => ['session.auto_start=1', 'session.name=bms_session_root']]);
    try {
        $cookies = [];
        $signIn = sas_sign_in($site, $cookies);
        bts_expect($signIn['status'] === 302, 'The owner signs in');
        sas_check_site_cookie(sas_cookie($signIn, 'bms_session_root'), '/', false, 'The sign-in sets the site\'s session cookie');
        foreach ([1, 2] as $visit) {
            $page = bts_request($site, '/admin/', $cookies);
            bts_check($page['status'] === 200 && bts_set_cookies($page) === [], 'The Dashboard answers the signed-in owner, request ' . $visit);
        }
        $none = [];
        $home = bts_request($site, '/', $none);
        bts_check(bts_set_cookies($home) === [] && count(sas_session_files($site)) === 1, 'A visitor\'s page sets no cookie, and the sign-in\'s session is the one session file');

        // A sign-in kept from before the upgrade: its session holds no
        // record of the cookie the site sent.
        $id = (string)($cookies['bms_session_root'] ?? '');
        $file = sas_session_file($site, $id);
        file_put_contents($file, (string)preg_replace('/bms_session_cookie\|s:\d+:"[^"]*";/', '', (string)file_get_contents($file)));
        bts_expect($id !== '' && is_file($file) && !str_contains((string)file_get_contents($file), 'bms_session_cookie'), 'The sign-in\'s session holds no record of its cookie');
        $page = bts_request($site, '/admin/', $cookies);
        $renewed = (string)(sas_cookie($page, 'bms_session_root')['value'] ?? '');
        bts_check($page['status'] === 200 && $renewed !== '' && $renewed !== $id, 'The sign-in kept from before the upgrade gets a new session ID, and the Dashboard answers');
        sas_check_site_cookie(sas_cookie($page, 'bms_session_root'), '/', false, 'Its new cookie is the site\'s');
        bts_check(bts_request($site, '/admin/', $cookies)['status'] === 200, 'The browser stays signed in');
        $copy = ['bms_session_root' => $id];
        bts_check(bts_request($site, '/admin/', $copy)['status'] === 302, 'A copy of the earlier cookie no longer signs in');
    } finally {
        bts_site_stop($site);
    }
});

bts_section('With session.auto_start, a sign-in gets the site\'s own session cookie, on HTTPS behind a trusted proxy and in a folder', static function () use ($source, $phpName): void {
    $site = bts_site_start(['source' => $source, 'path' => '/blog', 'config' => ['trusted_proxies' => ['127.0.0.1']], 'php_ini' => ['session.auto_start=1']]);
    try {
        $name = 'bms_session_' . substr(hash('sha256', '/blog'), 0, 16);
        $https = ['headers' => ['X-Forwarded-Proto: https']];
        $cookies = [];
        $signIn = sas_sign_in($site, $cookies, false, $https);
        bts_expect($signIn['status'] === 302, 'The owner signs in over HTTPS through the proxy');
        bts_check(bts_set_cookie($signIn, $phpName) === '', 'The HTTPS sign-in sets no PHP session cookie');
        sas_check_site_cookie(sas_cookie($signIn, $name), '/blog/', true, 'The HTTPS sign-in sets the site\'s Secure session cookie for its folder');
        $dashboard = bts_request($site, '/admin/', $cookies, null, $https);
        bts_check($dashboard['status'] === 200 && bts_set_cookies($dashboard) === [], 'The Dashboard answers over HTTPS, and sets no cookie');

        $cookies = [];
        $signIn = sas_sign_in($site, $cookies);
        bts_expect($signIn['status'] === 302, 'The owner signs in over HTTP');
        bts_check(bts_set_cookie($signIn, $phpName) === '', 'The HTTP sign-in sets no PHP session cookie');
        sas_check_site_cookie(sas_cookie($signIn, $name), '/blog/', false, 'The HTTP sign-in sets the site\'s session cookie for its folder, without Secure');
    } finally {
        bts_site_stop($site);
    }
});

bts_section('With session.auto_start, a sign-in made in PHP\'s session before ends once', static function () use ($source, $phpName): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => ['session.auto_start=1']]);
    try {
        // A sign-in kept in PHP's session, as it was when PHP's session was
        // the site's: the session the sign-in made, named by PHP's cookie.
        $cookies = [];
        $signIn = sas_sign_in($site, $cookies);
        bts_expect($signIn['status'] === 302, 'The owner signs in');
        $id = (string)($cookies['bms_session_root'] ?? $cookies[$phpName] ?? '');
        bts_expect($id !== '' && sas_has_session($site, $id), 'The sign-in is kept in a session file');
        $old = [$phpName => $id];
        $page = bts_request($site, '/admin/', $old);
        bts_check($page['status'] === 302 && str_contains($page['location'], 'login.php'), 'The Dashboard with that sign-in in PHP\'s session cookie sends the owner to sign in (' . $page['status'] . ')');
        bts_check(!sas_has_session($site, $id), 'PHP\'s session with the sign-in is removed');
        bts_check(bts_set_cookie($page, $phpName) === '', 'It sets no PHP session cookie');
        $again = ['bms_session_root' => $id];
        $page = bts_request($site, '/admin/', $again);
        bts_check($page['status'] === 302, 'The ended session\'s ID signs nobody in under the site\'s cookie either (' . $page['status'] . ')');
        $form = bts_request($site, '/admin/login.php', $old);
        bts_check($form['status'] === 200 && str_contains($form['body'], 'name="password"'), 'The sign-in form answers');
        $signIn = sas_sign_in($site, $old);
        bts_check($signIn['status'] === 302 && sas_cookie($signIn, 'bms_session_root') !== [] && bts_request($site, '/admin/', $old)['status'] === 200, 'The owner signs in again, in the site\'s own session');

        // With a remembered device, the device signs the browser back in.
        $cookies = [];
        $signIn = sas_sign_in($site, $cookies, true);
        bts_expect($signIn['status'] === 302 && (string)($cookies['bms_remember'] ?? '') !== '', 'The owner signs in with Remember this device');
        $id = (string)($cookies['bms_session_root'] ?? $cookies[$phpName] ?? '');
        $old = [$phpName => $id, 'bms_remember' => (string)$cookies['bms_remember']];
        $page = bts_request($site, '/admin/', $old);
        $cookie = sas_cookie($page, 'bms_session_root');
        bts_check($page['status'] === 200, 'The remembered device signs the owner back in (' . $page['status'] . ')');
        sas_check_site_cookie($cookie, '/', false, 'It does so in a session of the site\'s own');
        bts_check(($cookie['value'] ?? $id) !== $id && !sas_has_session($site, $id), 'PHP\'s session with the earlier sign-in is removed');
        bts_check(bts_set_cookie($page, $phpName) === '', 'It sets no PHP session cookie');
    } finally {
        bts_site_stop($site);
    }
});

bts_section('System Check says when session.auto_start is on, and what it means', static function () use ($source): void {
    foreach ([['1', 'WARN', 'session.auto_start is on: PHP starts a session of its own on every request'], ['0', 'PASS', 'session.auto_start is off.']] as [$value, $status, $message]) {
        // Upload progress off, as PHP's current releases have it: some have
        // it on by default, and the row warns of it too.
        $site = bts_site_start(['source' => $source, 'php_ini' => ['session.auto_start=' . $value, 'session.upload_progress.enabled=0']]);
        try {
            $cookies = [];
            $signIn = sas_sign_in($site, $cookies);
            bts_expect($signIn['status'] === 302, 'The owner signs in');
            $page = bts_request($site, '/admin/system-check.php', $cookies);
            [$shown, $text] = sas_system_check_row($page['body'], 'PHP sessions');
            bts_check($page['status'] === 200 && $shown === $status && str_starts_with($text, $message), 'With session.auto_start ' . ($value === '1' ? 'on' : 'off') . ', System Check\'s PHP sessions row: ' . $shown . ' ' . $text);
        } finally {
            bts_site_stop($site);
        }
    }
});

bts_finish('Session auto start runtime test');
