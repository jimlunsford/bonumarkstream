<?php
/**
 * A session PHP can't give a new ID: HTTP regression test (Work 75).
 *
 * Where PHP can't give a session a new ID, as once a page has begun its
 * output, a sign-in, a remembered device's return, a password change and
 * Sign out all other devices keep nothing under the session's ID: the
 * session ends, and this browser signs in again. The change itself still
 * applies. A copy of the session's cookie, and a session ID the site made
 * that another browser holds, sign nobody in afterwards.
 *
 * Under PHP-FPM behind Nginx with the shipped server block, with
 * display_errors locked on and output_buffering 0, for the owner and a
 * commenter:
 *
 * - Sign out all other devices and a password change on the account page,
 *   at /account.php?return_to[]=x, the address its forms post back to,
 *   and with a line printed as the page begins or right before the change
 *   is stored: a copy of the browser's cookie is signed out; so is the
 *   other browser; the new password signs in and the old one doesn't; the
 *   browser stays signed in only under a new ID, and where it got none,
 *   the page asks it to sign in again;
 * - the owner signing in on the account page and on the Admin's sign-in
 *   page, in a browser that holds a session ID the site made, signed out,
 *   with a line printed as the page begins or right before the account is
 *   read: a browser holding only that ID is not signed in, and the
 *   browser that signed in is signed in only under a new ID, or asked to
 *   sign in again;
 * - the owner's remembered device returning on those pages in such a
 *   browser, at ?return_to[]=x, with a line printed as the page begins or
 *   right before the device is renewed: a browser holding only that ID is
 *   not signed in, and the device signs its browser back in on its next
 *   request where its cookie was left as it was.
 *
 * A line is printed by a test prepend file, at the point a request's
 * X-Bonumark-Test-Output header names, as a warning printed where
 * display_errors is on would be.
 *
 * BMS_SESSION_NEW_ID_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit.
 * BMS_SESSION_NEW_ID_TEST_REQUIRE=1 fails the test when PHP-FPM or Nginx
 * is missing, instead of skipping it. Requires BMS_DB_HOST, BMS_DB_NAME,
 * BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only random bms_t*
 * tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SESSION_NEW_ID_TEST_SOURCE') ?: dirname(__DIR__), '/');
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
const SNI_COOKIE = 'bms_session_root';
const SNI_NEW_PASSWORD = 'Another-Owner-Pass-75!';
const SNI_SIGN_IN_AGAIN = 'Signing in could not be finished on this page. Sign in again.';
const SNI_SIGNED_OUT_HERE = 'Every other device is signed out, including remembered devices. Sign in again on this browser.';
const SNI_PASSWORD_SIGN_IN_AGAIN = 'Password updated. Sign in again with your new password.';

/** A program on PATH or in the usual system folders, or ''. */
function sni_binary(array $names): string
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
function sni_php_fpm(): string
{
    foreach (array_unique(['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm', 'php-fpm8.5', 'php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1']) as $name) {
        $binary = sni_binary([$name]);
        if ($binary !== '' && str_contains((string)shell_exec(escapeshellarg($binary) . ' -m 2>/dev/null'), 'pdo_mysql')) {
            return $binary;
        }
    }
    return '';
}

/** fastcgi_params from the system's Nginx, or the parameters PHP needs. */
function sni_fastcgi_params(string $directory): void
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

/** The request options that print a line at $point, or none for ''. */
function sni_printing(string $point): array
{
    return $point === '' ? [] : ['headers' => ['X-Bonumark-Test-Output: ' . $point]];
}

/** Whether $response sets a new session cookie, other than a removal. */
function sni_sets_session(array $response): string
{
    foreach (bts_set_cookies($response) as $line) {
        if (preg_match('/^Set-Cookie:\s*' . SNI_COOKIE . '=([^;]*)/i', $line, $match) === 1 && $match[1] !== '' && $match[1] !== 'deleted') {
            return $match[1];
        }
    }
    return '';
}

/** Whether the browser with $cookies is signed in, by the account page. A copy of the jar is sent. */
function sni_signed_in(string $site, array $cookies): bool
{
    $page = bts_request($site, '/account.php', $cookies);
    return $page['status'] === 200 && str_contains($page['body'], 'value="sign_out_other_devices"');
}

/** Whether a browser holding only the session ID $id opens the Dashboard. */
function sni_id_opens_admin(string $site, string $id): bool
{
    $cookies = [SNI_COOKIE => $id];
    return bts_request($site, '/admin/', $cookies)['status'] === 200;
}

/** Whether the site's session store holds a sign-in under $id. */
function sni_stored_sign_in(string $site, string $id): bool
{
    $file = bts_site($site)['root'] . '/sessions/sess_' . $id;
    clearstatcache();
    return $id !== '' && is_file($file) && str_contains((string)file_get_contents($file), 'bms_logged_in|b:1');
}

/** Put the accounts back as each case starts from: their first password, no device, no limit counted. */
function sni_reset(string $site): void
{
    $prefix = bts_site($site)['prefix'];
    $pdo = bts_pdo();
    $pdo->prepare('UPDATE `' . $prefix . 'users` SET password_hash = ?')->execute([password_hash(BTS_OWNER_PASSWORD, PASSWORD_DEFAULT)]);
    $pdo->exec('DELETE FROM `' . $prefix . 'remember_tokens`');
    $pdo->exec('DELETE FROM `' . $prefix . 'throttle_hits`');
}

/**
 * A session ID the site made that holds no sign-in, as a neighbour could
 * plant in the owner's browser: the commenter signs in on two browsers,
 * uses Sign out all other devices on one, and the other is signed out on
 * its next request, under the ID it had.
 */
function sni_planted_id(string $site): string
{
    $first = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $second = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $page = bts_request($site, '/account.php', $first);
    bts_request($site, '/account.php', $first, bts_form_fields($page['body'], 'value="sign_out_other_devices"'));
    $id = (string)($second[SNI_COOKIE] ?? '');
    $page = bts_request($site, '/account.php', $second);
    bts_expect($id !== '' && ($second[SNI_COOKIE] ?? '') === $id && !str_contains($page['body'], 'value="sign_out_other_devices"') && is_file(bts_site($site)['root'] . '/sessions/sess_' . $id),
        'The second browser is signed out and keeps the session ID the site made');
    bts_expect(!sni_stored_sign_in($site, $id), 'That session holds no sign-in');
    return $id;
}

/**
 * A remedy on the account page: $remedy is sign_out_other_devices or
 * password, for $username, at ?return_to[]=x when $point is '', or with a
 * line printed at $point (start or remedy).
 */
function sni_check_remedy(string $site, string $username, string $remedy, string $point): void
{
    sni_reset($site);
    $browser = bts_login($site, $username, BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $copy = $browser;
    $other = bts_login($site, $username, BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $id = (string)($browser[SNI_COOKIE] ?? '');
    bts_expect($id !== '' && sni_signed_in($site, $copy) && sni_signed_in($site, $other), 'Two browsers are signed in, and a copy of the first one\'s cookie works');
    $fields = bts_form_fields(bts_request($site, '/account.php', $browser)['body'], 'value="' . $remedy . '"');
    if ($remedy === 'password') {
        $fields = array_merge($fields, ['current_password' => BTS_OWNER_PASSWORD, 'new_password' => SNI_NEW_PASSWORD, 'confirm_password' => SNI_NEW_PASSWORD]);
    }
    $answer = bts_request($site, $point === '' ? '/account.php?return_to[]=x' : '/account.php', $browser, $fields, sni_printing($point));
    $newId = sni_sets_session($answer);
    $done = $remedy === 'password' ? 'Password updated.' : 'Every other device is signed out, including remembered devices.';
    bts_check(str_contains($answer['body'], $done), 'The page says the change is done (HTTP ' . $answer['status'] . ')');
    bts_check(!sni_stored_sign_in($site, $id), 'The session store holds no sign-in under the ID the browser had');
    bts_check(!sni_signed_in($site, $copy), 'A copy of the browser\'s cookie is signed out');
    if ($username === 'owner') {
        bts_check(!sni_id_opens_admin($site, $id), 'A browser holding only the ID the browser had does not open the Dashboard');
    }
    bts_check(!sni_signed_in($site, $other), 'The other browser is signed out');
    if ($newId !== '') {
        bts_check($newId !== $id && sni_signed_in($site, $browser), 'The browser stays signed in, under a new ID');
    } else {
        bts_check(str_contains($answer['body'], $remedy === 'password' ? SNI_PASSWORD_SIGN_IN_AGAIN : SNI_SIGNED_OUT_HERE), 'The page asks to sign in again on this browser');
        bts_check(!sni_signed_in($site, $browser), 'PHP gave the session no new ID, and the browser is signed out');
    }
    if ($point !== '') {
        bts_check($newId === '', 'With a line printed first, PHP gives the session no new ID');
    }
    if ($remedy === 'password') {
        bts_check(bts_sign_in($site, $username, SNI_NEW_PASSWORD, ['path' => '/account.php'])['response']['status'] === 302, 'The new password signs in');
        bts_check(bts_sign_in($site, $username, BTS_OWNER_PASSWORD, ['path' => '/account.php'])['response']['status'] !== 302, 'The old password does not');
    }
}

/**
 * The owner signs in on $form (account or admin), in a browser that holds
 * a session ID the site made, at ?return_to[]=x when $point is '', or with
 * a line printed at $point (start or sign-in).
 */
function sni_check_sign_in(string $site, string $form, string $point): void
{
    sni_reset($site);
    $planted = sni_planted_id($site);
    $browser = [SNI_COOKIE => $planted];
    $path = $form === 'account' ? '/account.php' : '/admin/login.php';
    $page = bts_request($site, $path, $browser);
    bts_expect(($browser[SNI_COOKIE] ?? '') === $planted, 'The sign-in form keeps the session ID the browser holds');
    $fields = bts_form_fields($page['body'], 'name="password"');
    $fields['username'] = 'owner';
    $fields['password'] = BTS_OWNER_PASSWORD;
    $answer = bts_request($site, $point === '' ? $path . '?return_to[]=x' : $path, $browser, $fields, sni_printing($point));
    $newId = sni_sets_session($answer);
    bts_check(!sni_stored_sign_in($site, $planted), 'The session store holds no sign-in under the ID the browser held');
    bts_check(!sni_id_opens_admin($site, $planted), 'A browser holding only that ID does not open the Dashboard');
    if ($newId !== '') {
        bts_check($newId !== $planted && sni_id_opens_admin($site, $newId), 'The owner is signed in, under a new ID');
    } else {
        bts_check(str_contains($answer['body'], SNI_SIGN_IN_AGAIN), 'The page asks to sign in again (HTTP ' . $answer['status'] . ')');
        bts_check(!sni_signed_in($site, $browser), 'PHP gave the session no new ID, and the browser is not signed in');
        $again = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['path' => $path]);
        bts_check($again['response']['status'] === 302, 'Signing in again works (HTTP ' . $again['response']['status'] . ')');
    }
    if ($point !== '') {
        bts_check($newId === '', 'With a line printed first, PHP gives the session no new ID');
    }
}

/**
 * The owner's remembered device returns on $page (/account.php or
 * /admin/login.php), in a browser that holds a session ID the site made,
 * at ?return_to[]=x when $point is '', or with a line printed at $point
 * (start or renewal).
 */
function sni_check_device(string $site, string $page, string $point): void
{
    sni_reset($site);
    $planted = sni_planted_id($site);
    $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    $browser = [SNI_COOKIE => $planted, 'bms_remember' => (string)$remembered['bms_remember']];
    $answer = bts_request($site, $point === '' ? $page . '?return_to[]=x' : $page, $browser, null, sni_printing($point));
    $newId = sni_sets_session($answer);
    bts_check(!sni_stored_sign_in($site, $planted), 'The session store holds no sign-in under the ID the browser held (HTTP ' . $answer['status'] . ')');
    bts_check(!sni_id_opens_admin($site, $planted), 'A browser holding only that ID does not open the Dashboard');
    if ($newId !== '') {
        bts_check($newId !== $planted && sni_id_opens_admin($site, $newId), 'The device signed the owner in, under a new ID');
    } elseif ($point !== 'renewal') {
        bts_check(($browser['bms_remember'] ?? '') === (string)$remembered['bms_remember'], 'The device\'s cookie is left as it was');
        $next = bts_request($site, '/admin/', $browser);
        bts_check($next['status'] === 200 && ($browser[SNI_COOKIE] ?? '') !== $planted, 'On its next request, the device signs its browser back in under a new ID (HTTP ' . $next['status'] . ')');
    }
    if ($point !== '') {
        bts_check($newId === '', 'With a line printed first, PHP gives the session no new ID');
    }
    bts_check(!sni_stored_sign_in($site, $planted) && !sni_id_opens_admin($site, $planted), 'The ID the browser held still holds no sign-in');
}

bts_section('Under PHP-FPM behind Nginx, with display_errors locked on and output_buffering 0, a session PHP can\'t give a new ID keeps nothing', static function () use ($source, $isRoot): void {
    $fpm = sni_php_fpm();
    $nginx = sni_binary(['nginx']);
    if ($fpm === '' || $nginx === '') {
        $missing = $fpm === '' ? 'PHP-FPM with pdo_mysql' : 'Nginx';
        if (getenv('BMS_SESSION_NEW_ID_TEST_REQUIRE') === '1') {
            bts_check(false, $missing . ' is installed');
        } else {
            bts_skip('Sessions under PHP-FPM', $missing . ' is not installed');
        }
        return;
    }
    fwrite(STDOUT, 'PHP-FPM is ' . $fpm . ', ' . trim((string)strtok((string)shell_exec(escapeshellarg($fpm) . ' -v 2>/dev/null'), "\n")) . ".\n");
    $directory = bts_temp_dir('session-new-id-servers');
    chmod($directory, 0755);

    // The prepend file prints a line at the point the request's
    // X-Bonumark-Test-Output header names: as the page begins, once its
    // session is resumed, or right before the statement that reads the
    // account to sign in, stores a credential change, or renews a device.
    $prepend = $directory . '/print-at.php';
    file_put_contents($prepend, <<<'PHP'
        <?php
        // Written by scripts/session-new-id-runtime-test.php.
        $sniPoint = (string)($_SERVER['HTTP_X_BONUMARK_TEST_OUTPUT'] ?? '');
        if ($sniPoint !== '') {
            $sniRoot = dirname((string)$_SERVER['SCRIPT_FILENAME']);
            while ($sniRoot !== dirname($sniRoot) && !is_file($sniRoot . '/_bonumark_stream/app/auth.php')) {
                $sniRoot = dirname($sniRoot);
            }
            require_once $sniRoot . '/_bonumark_stream/app/auth.php';
            if ($sniPoint === 'start') {
                echo "<p>A line printed as the page begins.</p>\n";
            } else {
                final class SniPrintBefore extends PDOStatement
                {
                    private const POINTS = [
                        'sign-in' => '/^SELECT \* FROM \S+users WHERE username = :username/',
                        'remedy' => '/^UPDATE \S+users SET .*session_version = session_version \+ 1/s',
                        'renewal' => '/^UPDATE \S+remember_tokens SET token_hash = /',
                    ];
                    private static bool $printed = false;

                    protected function __construct()
                    {
                    }

                    public function execute(?array $params = null): bool
                    {
                        $pattern = self::POINTS[(string)($_SERVER['HTTP_X_BONUMARK_TEST_OUTPUT'] ?? '')] ?? '';
                        if (!self::$printed && $pattern !== '' && preg_match($pattern, $this->queryString) === 1) {
                            self::$printed = true;
                            echo "<p>A line printed before a statement.</p>\n";
                        }
                        return parent::execute($params);
                    }
                }
                // One connection for the whole request, the change in it too.
                if (function_exists('bms_db_wait_for_long_work')) {
                    bms_db_wait_for_long_work();
                }
                bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SniPrintBefore::class, []]);
            }
        }
        PHP);

    $address = bts_free_address();
    $site = bts_site_start(['source' => $source, 'address' => $address, 'serve' => false, 'accounts' => ['reader' => 'commenter']]);
    $socket = $directory . '/pool.sock';
    $sessions = bts_site($site)['root'] . '/sessions';
    $log = $directory . '/pool-php-error.log';
    file_put_contents($directory . '/php-fpm.conf', "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n"
        . "\n[pool]\n" . ($isRoot ? "user = root\ngroup = root\n" : '')
        . "listen = {$socket}\nlisten.mode = 0666\npm = ondemand\npm.max_children = 4\npm.process_idle_timeout = 30s\ncatch_workers_output = yes\nclear_env = no\n"
        . "php_admin_value[session.save_path] = {$sessions}\nphp_admin_value[error_log] = {$log}\nphp_admin_flag[log_errors] = on\n"
        . "php_admin_flag[display_errors] = on\nphp_admin_value[output_buffering] = 0\nphp_admin_value[auto_prepend_file] = {$prepend}\n");
    $example = (string)file_get_contents($source . '/docs/server/bonumark-stream-nginx.conf');
    if (preg_match('/^server \{.*^\}/ms', $example, $block) !== 1) {
        throw new RuntimeException('The shipped Nginx example has no server block.');
    }
    $server = str_replace(['listen 80;', 'server_name example.com;', 'root /var/www/example.com;', 'fastcgi_pass unix:/run/php/php8.3-fpm.sock;'],
        ['listen ' . $address . ';', 'server_name 127.0.0.1;', 'root ' . bts_site($site)['docroot'] . ';', 'fastcgi_pass unix:' . $socket . ';'], $block[0]);
    sni_fastcgi_params($directory);
    $temp = '';
    foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $kind) {
        @mkdir($directory . '/nginx-' . $kind, 0777, true);
        $temp .= "{$kind}_temp_path {$directory}/nginx-{$kind};\n";
    }
    $types = is_file('/etc/nginx/mime.types') ? "include /etc/nginx/mime.types;\n" : "types { text/html html; text/css css; text/javascript js; }\n";
    file_put_contents($directory . '/nginx.conf', ($isRoot ? "user root;\n" : '') . "worker_processes 1;\ndaemon off;\npid {$directory}/nginx.pid;\nerror_log {$directory}/nginx-error.log warn;\n"
        . "events { worker_connections 256; }\nhttp {\n{$types}default_type application/octet-stream;\naccess_log {$directory}/nginx-access.log;\n{$temp}{$server}\n}\n");
    $processes = [];
    try {
        $processes[] = bts_start(array_merge([$fpm, '-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory, null, $directory . '/php-fpm.conf');
        $processes[] = bts_start([$nginx, '-e', $directory . '/nginx-startup.log', '-c', $directory . '/nginx.conf', '-p', $directory], $directory . '/nginx.out', $directory, null, $directory . '/nginx.conf');
        for ($attempt = 0; $attempt < 100 && !file_exists($socket); $attempt++) {
            usleep(100000);
        }
        bts_expect(bts_wait_for_address($address, 10.0), 'Nginx serves the site');
        $probe = [];
        $shown = bts_request($site, '/account.php?return_to[]=x', $probe);
        fwrite(STDOUT, '/account.php?return_to[]=x ' . (str_contains($shown['body'], 'Array to string conversion') ? 'shows PHP\'s warning' : 'shows no PHP warning') . " here.\n");

        $cases = [];
        foreach (['owner', 'reader'] as $username) {
            foreach (['sign_out_other_devices', 'password'] as $remedy) {
                foreach (['', 'start', 'remedy'] as $point) {
                    $cases[] = ['remedy', $username, $remedy, $point];
                }
            }
        }
        foreach ([['account', ''], ['account', 'start'], ['account', 'sign-in'], ['admin', 'start'], ['admin', 'sign-in']] as [$form, $point]) {
            $cases[] = ['sign-in', $form, $point];
        }
        foreach ([['/account.php', ''], ['/account.php', 'start'], ['/account.php', 'renewal'], ['/admin/login.php', ''], ['/admin/login.php', 'start']] as [$page, $point]) {
            $cases[] = ['device', $page, $point];
        }
        foreach ($cases as $case) {
            $kind = array_shift($case);
            $point = (string)end($case);
            $where = $point === '' ? 'at ?return_to[]=x' : ($point === 'start' ? 'with a line printed as the page begins' : 'with a line printed before the ' . ($point === 'remedy' ? 'change is stored' : ($point === 'sign-in' ? 'account is read' : 'device is renewed')));
            if ($kind === 'remedy') {
                [$username, $remedy] = $case;
                fwrite(STDOUT, "\n== " . ($remedy === 'password' ? 'A password change' : 'Sign out all other devices') . ' on the account page, for ' . ($username === 'owner' ? 'the owner' : 'a commenter') . ', ' . $where . "\n");
            } elseif ($kind === 'sign-in') {
                fwrite(STDOUT, "\n== The owner signs in on " . ($case[0] === 'account' ? 'the account page' : 'the Admin\'s sign-in page') . ' in a browser holding a session ID the site made, ' . $where . "\n");
            } else {
                fwrite(STDOUT, "\n== The owner's remembered device returns on " . $case[0] . ' in a browser holding a session ID the site made, ' . $where . "\n");
            }
            try {
                match ($kind) {
                    'remedy' => sni_check_remedy($site, $case[0], $case[1], $point),
                    'sign-in' => sni_check_sign_in($site, $case[0], $point),
                    'device' => sni_check_device($site, $case[0], $point),
                };
            } catch (Throwable $e) {
                // The next case still runs.
                bts_check(false, 'The steps ran without error (' . bts_describe($e) . ')');
            }
        }
        $errors = is_file($log) ? (string)file_get_contents($log) : '';
        bts_check(!str_contains($errors, 'Fatal error') && !str_contains($errors, 'Uncaught'), 'PHP logged no error' . ($errors !== '' && (str_contains($errors, 'Fatal error') || str_contains($errors, 'Uncaught')) ? ' (' . trim(substr($errors, 0, 400)) . ')' : ''));
    } finally {
        foreach (array_reverse($processes) as $process) {
            bts_stop($process);
        }
        bts_site_stop($site);
    }
});

bts_finish('Session new ID HTTP regression test');
