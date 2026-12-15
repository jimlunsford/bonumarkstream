<?php
/**
 * How long a sign-in lasts (Work 66F): HTTP regression test.
 *
 * A sign-in ends when its session has gone longer than PHP's
 * session.gc_maxlifetime without a request, whether or not PHP's session
 * cleanup runs. On a disposable install whose PHP never runs that cleanup
 * (session.gc_probability=0), with the limit set on each request by a hook,
 * as a host's own setting would set it:
 *
 * - the owner's sign-in ends after the limit without a request, as a
 *   sign-out does: the next page is the sign-in page, the session cookie is
 *   deleted and the session's file is gone, and signing in again works;
 * - requests within the limit keep it, however long it lasts: Admin pages,
 *   the editor's autosave, and the check every Admin page and the composer
 *   send every 30 seconds;
 * - the limit is read on each request: a session that has gone longer than a
 *   new limit without a request ends at its next request;
 * - after the limit, a remembered device signs the owner back in, under a
 *   new session and a new form token, and stays remembered; a request sent
 *   on the old session meanwhile is not signed in, and leaves the device
 *   remembered;
 * - a commenter's sign-in ends the same way.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

const SL_COOKIE = 'bms_session_root';
// The limit the hook sets while a check waits it out, in seconds: long enough
// for the requests of one step, short enough to wait.
const SL_LIMIT = 4;

// The hook sets session.gc_maxlifetime from a file before each request
// starts its session, as a host's setting would; without the file the
// host's own value applies.
$limitFile = bts_temp_file('sign-in-limit', '.txt');
$hook = bts_temp_file('sign-in-limit-hook', '.php');
file_put_contents($hook, "<?php\n\$seconds = @file_get_contents(" . var_export($limitFile, true) . ");\n"
    . "if (is_string(\$seconds) && trim(\$seconds) !== '') {\n    ini_set('session.gc_maxlifetime', trim(\$seconds));\n}\n");

$site = bts_site_start([
    'config' => ['site_name' => 'Sign-In Lifetime Fixture', 'site_tagline' => 'Sign-in lifetime'],
    'accounts' => ['reader' => 'commenter'],
    'php_ini' => ['session.gc_probability=0'],
    'request_hook' => $hook,
]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');

/** Set the limit the next requests read; '' leaves the host's value. */
$limit = static function (string $seconds) use ($limitFile): void {
    file_put_contents($limitFile, $seconds);
};
$limit((string)SL_LIMIT);

/** Wait longer than $seconds, without a request. */
$idle = static function (float $seconds): void {
    usleep((int)(($seconds + 1.5) * 1000000));
};

/** Whether $site's session store holds a session with this id. */
$stored = static function (string $id) use ($site): string {
    clearstatcache();
    $file = bts_site($site)['root'] . '/sessions/sess_' . $id;
    return is_file($file) ? (string)file_get_contents($file) : '';
};

/** The form token of the Admin page $path, as the page carries it. */
$pageToken = static function (string $path, array &$jar) use ($site): string {
    $page = bts_request($site, $path, $jar);
    return $page['status'] === 200 ? bts_token($page['body']) : '';
};

/** The remembered devices of an account, by selector. */
$devices = static function (string $username) use ($site): array {
    $statement = bts_pdo()->prepare('SELECT r.selector FROM `' . bts_site($site)['prefix'] . 'remember_tokens` r JOIN `' . bts_site($site)['prefix'] . 'users` u ON u.id = r.user_id WHERE u.username = ? ORDER BY r.id');
    $statement->execute([$username]);
    return $statement->fetchAll(PDO::FETCH_COLUMN) ?: [];
};

/** Whether a deletion of the session cookie is among $response's headers. */
$deletesSessionCookie = static function (array $response): bool {
    foreach ($response['headers'] as $header) {
        if (preg_match('/^Set-Cookie:\s*' . preg_quote(SL_COOKIE, '/') . '=(?:deleted)?;/i', $header) === 1 && stripos($header, 'expires=') !== false) {
            return true;
        }
    }
    return false;
};

bts_section('The owner\'s sign-in ends after the limit without a request', static function () use ($site, $idle, $stored, $deletesSessionCookie): void {
    $jar = bts_login($site);
    $session = (string)($jar[SL_COOKIE] ?? '');
    $dashboard = bts_request($site, '/admin/index.php', $jar);
    bts_expect($dashboard['status'] === 200 && $session !== '', 'The owner is signed in (HTTP ' . $dashboard['status'] . ')');

    $idle(SL_LIMIT);
    $after = bts_request($site, '/admin/index.php', $jar);
    bts_check($after['status'] === 302 && str_contains($after['location'], '/admin/login.php'),
        'After ' . SL_LIMIT . ' seconds without a request, the Dashboard sends the owner to sign in (HTTP ' . $after['status'] . ' ' . $after['location'] . ')');
    bts_check($deletesSessionCookie($after) && !isset($jar[SL_COOKIE]), 'That answer deletes the session cookie, as signing out does');
    bts_check($stored($session) === '', 'The session is removed from the session store');
    $content = bts_request($site, '/admin/content.php', $jar);
    bts_check($content['status'] === 302 && str_contains($content['location'], 'return_to='), 'A later page is signed out too, and the sign-in page returns to it (HTTP ' . $content['status'] . ' ' . $content['location'] . ')');

    $again = bts_login($site);
    $dashboard = bts_request($site, '/admin/index.php', $again);
    bts_check($dashboard['status'] === 200, 'Signing in again works (HTTP ' . $dashboard['status'] . ')');
});

bts_section('Requests within the limit keep the sign-in', static function () use ($site, $pageToken): void {
    $jar = bts_login($site);
    $token = $pageToken('/admin/index.php', $jar);
    bts_expect($token !== '', 'An Admin page opens with its form token');
    $started = microtime(true);
    // Each request comes within the limit of the one before; together they
    // last more than twice the limit.
    $steps = [
        'the check every Admin page sends' => static fn(): array => bts_request($site, '/admin/scheduled-runner.php', $jar, ['csrf_token' => $token]),
        'the editor\'s autosave' => static fn(): array => bts_request($site, '/admin/autosave.php', $jar, ['csrf_token' => $token, 'action' => 'save', 'key' => 'bonumark-autosave:lifetime-probe', 'title' => 'Lifetime probe', 'markdown' => 'Kept while the editor is open.', 'section' => 'drafts']),
        'the check again' => static fn(): array => bts_request($site, '/admin/scheduled-runner.php', $jar, ['csrf_token' => $token]),
        'the autosave again' => static fn(): array => bts_request($site, '/admin/autosave.php', $jar, ['csrf_token' => $token, 'action' => 'save', 'key' => 'bonumark-autosave:lifetime-probe', 'title' => 'Lifetime probe', 'markdown' => 'Still kept.', 'section' => 'drafts']),
    ];
    foreach ($steps as $label => $step) {
        usleep((int)(SL_LIMIT * 0.6 * 1000000));
        $answer = $step();
        $json = json_decode((string)$answer['body'], true);
        bts_check($answer['status'] === 200 && is_array($json) && array_key_exists('ok', $json), ucfirst($label) . ' is answered while signed in (HTTP ' . $answer['status'] . ', ' . trim((string)$answer['body']) . ')');
    }
    $dashboard = bts_request($site, '/admin/index.php', $jar);
    $lasted = microtime(true) - $started;
    bts_check($dashboard['status'] === 200 && $lasted > 2 * SL_LIMIT, sprintf('After %.1f seconds of such requests, more than twice the limit, the owner is still signed in (HTTP %d)', $lasted, $dashboard['status']));
});

bts_section('The limit is read on each request', static function () use ($site, $limit, $idle): void {
    $limit('3600');
    $jar = bts_login($site);
    $idle(SL_LIMIT);
    $dashboard = bts_request($site, '/admin/index.php', $jar);
    bts_check($dashboard['status'] === 200, 'With a limit of an hour, ' . SL_LIMIT . ' seconds without a request keep the sign-in (HTTP ' . $dashboard['status'] . ')');
    $limit((string)SL_LIMIT);
    $idle(SL_LIMIT);
    $after = bts_request($site, '/admin/index.php', $jar);
    bts_check($after['status'] === 302 && str_contains($after['location'], '/admin/login.php'), 'Once the limit is ' . SL_LIMIT . ' seconds, the same wait ends it at the next request (HTTP ' . $after['status'] . ')');
});

bts_section('A remembered device signs the owner back in after the limit', static function () use ($site, $idle, $stored, $pageToken, $devices): void {
    $jar = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    $devicesBefore = $devices('owner');
    $oldToken = $pageToken('/admin/index.php', $jar);
    $oldSession = (string)($jar[SL_COOKIE] ?? '');
    $oldDevice = (string)($jar['bms_remember'] ?? '');
    bts_expect($oldToken !== '' && $oldSession !== '' && $oldDevice !== '' && count($devicesBefore) >= 1, 'The owner signs in on a remembered device');

    $idle(SL_LIMIT);
    // The editor's check and its autosave, sent together after the wait: the
    // first ends the idle sign-in, the second was sent on the old session.
    $earlier = $jar;
    $check = bts_request($site, '/admin/scheduled-runner.php', $jar, ['csrf_token' => $oldToken]);
    $newSession = (string)($jar[SL_COOKIE] ?? '');
    bts_check($newSession !== '' && $newSession !== $oldSession && (string)($jar['bms_remember'] ?? '') !== $oldDevice && (string)($jar['bms_remember'] ?? '') !== '',
        'The first request after the limit gets a new session and a renewed device cookie');
    bts_check($check['status'] === 403 && trim((string)$check['body']) === 'Invalid request token.', 'It is refused with the form token of the page opened before (HTTP ' . $check['status'] . ' ' . trim((string)$check['body']) . ')');
    $oldStored = $stored($oldSession);
    bts_check($oldStored !== '' && !str_contains($oldStored, 'bms_logged_in') && !str_contains($oldStored, 'bms_user_id') && !str_contains($oldStored, 'csrf_token'),
        'The old session holds no sign-in and no form token (' . $oldStored . ')');

    $autosave = bts_request($site, '/admin/autosave.php', $earlier, ['csrf_token' => $oldToken, 'action' => 'save', 'key' => 'bonumark-autosave:lifetime-probe', 'title' => 'Lifetime probe', 'markdown' => 'Sent on the old session.', 'section' => 'drafts']);
    bts_check($autosave['status'] === 302 && str_contains($autosave['location'], '/admin/login.php') && isset($earlier['bms_remember']),
        'A request sent on the old session meanwhile is not signed in, and keeps its device cookie (HTTP ' . $autosave['status'] . ')');
    bts_check($devices('owner') === $devicesBefore, 'The device is still remembered');

    $dashboard = bts_request($site, '/admin/index.php', $jar);
    bts_check($dashboard['status'] === 200, 'With the new session, the owner is signed in (HTTP ' . $dashboard['status'] . ')');
    $newToken = $pageToken('/admin/index.php', $jar);
    bts_check($newToken !== '' && $newToken !== $oldToken, 'The new session has a new form token');
    $refused = bts_request($site, '/admin/scheduled-runner.php', $jar, ['csrf_token' => $oldToken]);
    $accepted = bts_request($site, '/admin/scheduled-runner.php', $jar, ['csrf_token' => $newToken]);
    bts_check($refused['status'] === 403 && $accepted['status'] === 200, 'The old token is refused and the new one accepted (HTTP ' . $refused['status'] . ', ' . $accepted['status'] . ')');

    $idle(SL_LIMIT);
    $dashboard = bts_request($site, '/admin/index.php', $jar);
    bts_check($dashboard['status'] === 200, 'After the limit again, the device signs the owner back in again (HTTP ' . $dashboard['status'] . ')');
    bts_check(count($devices('owner')) === count($devicesBefore), 'The device is still remembered');
});

bts_section('A commenter\'s sign-in ends after the limit', static function () use ($site, $idle): void {
    $signedIn = static function (array &$jar) use ($site): bool {
        $page = bts_request($site, '/account.php', $jar);
        return str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>');
    };
    $jar = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    bts_expect($signedIn($jar), 'The commenter is signed in');
    $idle(SL_LIMIT);
    bts_check(!$signedIn($jar), 'After ' . SL_LIMIT . ' seconds without a request, the account page asks the commenter to sign in');
    $remembered = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php', 'remember' => true]);
    $idle(SL_LIMIT);
    bts_check($signedIn($remembered), 'A remembered commenter is signed back in after the limit');
});

bts_site_stop($site);
bts_finish('Sign-in lifetime test');
