<?php
/**
 * Signing in and setting a password: HTTP regression test (Work 66B).
 *
 * On a disposable install:
 *
 * - A password holding a NUL byte is refused the same way for every
 *   username, on the Admin sign-in page and on the account page, and the
 *   right password with a NUL byte and more text after it does not sign in.
 * - A sign-in costs the same work for an unknown username as for a known one
 *   with a wrong password, measured as each request's processor time. That
 *   holds for an account whose stored hash was made at a lower bcrypt cost
 *   than PHP's default, before it signs in again (Work 71).
 * - A sign-in stores a new hash of the password when the stored one was made
 *   with other settings than PHP's default, such as a lower bcrypt cost. The
 *   account's other sessions stay signed in, and from then on a wrong
 *   password for it costs what an unknown username does.
 * - A new password longer than 72 bytes is refused with a plain message on
 *   the account page and at registration, counting bytes, not characters,
 *   and one of 72 bytes is accepted. A new password holding a NUL byte is
 *   refused with a plain message.
 * - A password longer than 72 bytes that was set before still signs in.
 *
 * BMS_SIGN_IN_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires BMS_DB_HOST,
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

$source = rtrim((string)getenv('BMS_SIGN_IN_TEST_SOURCE') ?: dirname(__DIR__), '/');
const SI_PASSWORD = 'Sign-In-Passphrase-66b';
const SI_ADMIN_FAILURE = 'That username and password did not work';
const SI_ACCOUNT_FAILURE = 'Login failed. Check the username and password.';
const SI_TOO_LONG = 'Password must be 72 bytes or fewer.';
const SI_NUL = 'Password cannot contain a null character.';

// Each request a sign-in page answers writes the processor time it used.
$cpu = bts_temp_dir('cpu');
$cpuLog = $cpu . '/requests.log';
$cpuHook = $cpu . '/hook.php';
file_put_contents($cpuHook, '<?php' . "\n" . '$siStart = getrusage();' . "\n"
    . 'register_shutdown_function(static function () use ($siStart): void {' . "\n"
    . '    $end = getrusage();' . "\n"
    . '    $micro = static fn(array $usage): int => ((int)$usage[\'ru_utime.tv_sec\'] + (int)$usage[\'ru_stime.tv_sec\']) * 1000000 + (int)$usage[\'ru_utime.tv_usec\'] + (int)$usage[\'ru_stime.tv_usec\'];' . "\n"
    . '    file_put_contents(' . var_export($cpuLog, true) . ', ($_SERVER[\'REQUEST_METHOD\'] ?? \'\') . \' \' . ($micro($end) - $micro($siStart)) . "\n", FILE_APPEND | LOCK_EX);' . "\n"
    . '});' . "\n");

/** The processor time, in microseconds, of each POST a sign-in page answered so far. */
function si_post_times(): array
{
    global $cpuLog;
    clearstatcache();
    $times = [];
    foreach (is_file($cpuLog) ? (file($cpuLog, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        [$method, $micro] = explode(' ', $line, 2) + ['', '0'];
        if ($method === 'POST') {
            $times[] = (int)$micro;
        }
    }
    return $times;
}

/** Request options for a visitor at its own address, behind the listed proxy, so no sign-in limit is reached. */
function si_from(): array
{
    static $visitor = 0;
    $visitor++;
    return ['headers' => ['X-Forwarded-For: 198.51.' . intdiv($visitor, 250) . '.' . ($visitor % 250 + 1)]];
}

/** Submit a sign-in form; returns its response and the processor time its POST used. */
function si_sign_in(string $site, string $username, string $password, string $path = '/admin/login.php'): array
{
    $before = count(si_post_times());
    $signIn = bts_sign_in($site, $username, $password, ['path' => $path, 'request' => si_from()]);
    $times = si_post_times();
    return ['response' => $signIn['response'], 'cookies' => $signIn['cookies'], 'micro' => count($times) > $before ? (int)end($times) : 0];
}

/** The median of a list of numbers. */
function si_median(array $values): float
{
    sort($values);
    $count = count($values);
    return $count === 0 ? 0.0 : ($count % 2 === 1 ? (float)$values[intdiv($count, 2)] : ($values[$count / 2 - 1] + $values[$count / 2]) / 2);
}

/**
 * Sign in $rounds times each as an unknown username and as $username with a
 * wrong password, one after the other; returns the median processor time of
 * each, in milliseconds.
 */
function si_compare(string $site, string $username, int $rounds = 5): array
{
    // The first requests also load what later ones find ready.
    si_sign_in($site, 'warm-up-unknown', 'Wrong-Passphrase-66b');
    si_sign_in($site, $username, 'Wrong-Passphrase-66b');
    $unknown = [];
    $known = [];
    for ($round = 0; $round < $rounds; $round++) {
        $unknown[] = si_sign_in($site, 'nobody-' . $round, 'Wrong-Passphrase-66b')['micro'];
        $known[] = si_sign_in($site, $username, 'Wrong-Passphrase-66b')['micro'];
    }
    return ['unknown' => si_median($unknown) / 1000, 'known' => si_median($known) / 1000];
}

/** True when the two times are within a factor of two of each other. */
function si_alike(array $times): bool
{
    return $times['known'] > 0 && $times['unknown'] >= $times['known'] / 2 && $times['unknown'] <= $times['known'] * 2;
}

/** Add an active commenter whose stored password hash is $hash; returns its id. */
function si_account(string $site, string $username, string $hash): int
{
    return (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['username'] . '@example.test', $arguments['hash']]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['username' => $username, 'hash' => $hash]);
}

/** The stored password hash of $username. */
function si_hash(string $site, string $username): string
{
    return (string)(bts_row($site, 'users', 'username = ?', [$username])['password_hash'] ?? '');
}

/** True when the account page shows $jar's browser signed in. */
function si_signed_in(string $site, array $jar): bool
{
    $page = bts_request($site, '/account.php', $jar);
    return str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>');
}

/** The text of a page, in one line. */
function si_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Change $username's password on the account page; returns the page that answers. */
function si_change_password(string $site, string $username, string $current, string $new): string
{
    $jar = bts_login($site, $username, $current, ['path' => '/account.php', 'request' => si_from()]);
    $page = bts_request($site, '/account.php', $jar);
    $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'password'), 'action' => 'password', 'current_password' => $current, 'new_password' => $new, 'confirm_password' => $new]);
    return $response['status'] === 302 ? bts_request($site, '/account.php', $jar)['body'] : $response['body'];
}

$site = bts_site_start(['source' => $source, 'config' => [
    'trusted_proxies' => ['127.0.0.1'],
    'registration_mode' => 'open', 'registration_require_email_verification' => '0', 'registration_require_admin_approval' => '0',
], 'php_ini' => ['auto_prepend_file=' . $cpuHook]]);

bts_section('A password holding a NUL byte is refused the same way for every username', static function () use ($site): void {
    foreach (['/admin/login.php' => SI_ADMIN_FAILURE, '/account.php' => SI_ACCOUNT_FAILURE] as $path => $failure) {
        $owner = si_sign_in($site, 'owner', "\0x", $path)['response'];
        $unknown = si_sign_in($site, 'nobody', "\0x", $path)['response'];
        bts_check($owner['status'] === 200 && $unknown['status'] === 200,
            $path . ': a password of a NUL byte and x is answered 200 for the owner and for an unknown username (' . $owner['status'] . ', ' . $unknown['status'] . ')');
        bts_check(str_contains(si_text($owner['body']), $failure) && str_contains(si_text($unknown['body']), $failure),
            $path . ': both show the page\'s usual sign-in failure');
        $withTail = si_sign_in($site, 'owner', BTS_OWNER_PASSWORD . "\0anything", $path);
        bts_check($withTail['response']['status'] === 200 && str_contains(si_text($withTail['response']['body']), $failure),
            $path . ': the owner\'s password with a NUL byte and more text after it does not sign in (HTTP ' . $withTail['response']['status'] . ')');
    }
    bts_check(bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['request' => si_from()])['response']['status'] === 302, 'The owner\'s password alone still signs in');
});

bts_section('An unknown username costs the same work as a known one with a wrong password', static function () use ($site): void {
    $times = si_compare($site, 'owner');
    bts_check(si_alike($times), sprintf('A sign-in as an unknown username uses about the processor time of one as the owner with a wrong password (median %.1f ms and %.1f ms)', $times['unknown'], $times['known']));
});

bts_section('A wrong password for a hash made at a lower cost fails no faster than an unknown username', static function () use ($site): void {
    // Accounts that have not signed in since their hash was made at a lower
    // bcrypt cost, as PHP made them before 8.4 raised the cost.
    $default = (int)(password_get_info(password_hash('x', PASSWORD_DEFAULT))['options']['cost'] ?? 10);
    foreach (array_unique([4, max(4, $default - 2)]) as $cost) {
        $username = 'cost' . $cost . 'holder';
        si_account($site, $username, password_hash(SI_PASSWORD, PASSWORD_BCRYPT, ['cost' => $cost]));
        $times = si_compare($site, $username);
        bts_check(si_alike($times), sprintf('A wrong password for an account whose hash has cost %d uses about the processor time of an unknown username (median %.1f ms and %.1f ms)', $cost, $times['known'], $times['unknown']));
        bts_check(password_get_info(si_hash($site, $username))['options']['cost'] === $cost, 'Its hash is still the one of cost ' . $cost . ': a wrong password stores no new one');
    }
});

bts_section('Signing in stores a new hash when PHP would make a different one', static function () use ($site): void {
    $id = si_account($site, 'veteran', password_hash(SI_PASSWORD, PASSWORD_DEFAULT));
    $other = bts_login($site, 'veteran', SI_PASSWORD, ['path' => '/account.php', 'request' => si_from()]);
    // A hash made with a lower bcrypt cost, as an earlier PHP made them.
    $old = password_hash(SI_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
    bts_run($site, <<<'PHP'
        $pdo->prepare('UPDATE `' . $prefix . 'users` SET password_hash = ? WHERE id = ?')->execute([$arguments['hash'], $arguments['id']]);
        bts_out(true);
        PHP, ['hash' => $old, 'id' => $id]);
    $version = (int)(bts_row($site, 'users', 'id = ?', [$id])['session_version'] ?? 0);
    $signIn = si_sign_in($site, 'veteran', SI_PASSWORD, '/account.php');
    bts_check($signIn['response']['status'] === 302, 'The password signs in with the older hash');
    $new = si_hash($site, 'veteran');
    bts_check($new !== $old && !password_needs_rehash($new, PASSWORD_DEFAULT) && password_verify(SI_PASSWORD, $new),
        'The stored hash is now one PHP\'s default makes, of the same password (' . (string)(password_get_info($new)['options']['cost'] ?? '?') . ')');
    bts_check((int)(bts_row($site, 'users', 'id = ?', [$id])['session_version'] ?? 0) === $version && si_signed_in($site, $other),
        'The account\'s other session stays signed in');
    bts_check(si_sign_in($site, 'veteran', SI_PASSWORD, '/account.php')['response']['status'] === 302 && si_hash($site, 'veteran') === $new,
        'The next sign-in keeps the new hash');

    bts_run($site, <<<'PHP'
        $pdo->prepare('UPDATE `' . $prefix . 'users` SET password_hash = ? WHERE id = ?')->execute([$arguments['hash'], $arguments['id']]);
        bts_out(true);
        PHP, ['hash' => password_hash(SI_PASSWORD, PASSWORD_BCRYPT, ['cost' => max(4, (int)(password_get_info(password_hash('x', PASSWORD_DEFAULT))['options']['cost'] ?? 10) - 2)]), 'id' => $id]);
    bts_check(si_sign_in($site, 'veteran', SI_PASSWORD, '/account.php')['response']['status'] === 302, 'The password signs in with a hash two cost steps below PHP\'s default');
    $times = si_compare($site, 'veteran');
    bts_check(si_alike($times), sprintf('From then on, a wrong password for the account uses about the processor time of an unknown username (median %.1f ms and %.1f ms)', $times['known'], $times['unknown']));
});

bts_section('A new password longer than 72 bytes is refused with a plain message', static function () use ($site): void {
    si_account($site, 'changer', password_hash(SI_PASSWORD, PASSWORD_DEFAULT));
    // 73 bytes, and 39 characters with 35 two-byte letters.
    foreach (['Aa1!' . str_repeat('x', 69), 'Aa1!' . str_repeat("\u{00E9}", 35)] as $tooLong) {
        $page = si_change_password($site, 'changer', SI_PASSWORD, $tooLong);
        bts_check(str_contains(si_text($page), SI_TOO_LONG) && password_verify(SI_PASSWORD, si_hash($site, 'changer')),
            'The account page refuses a new password of ' . strlen($tooLong) . ' bytes and ' . mb_strlen($tooLong) . ' characters and keeps the old one');
    }
    $page = si_change_password($site, 'changer', SI_PASSWORD, "Aa1!\0" . str_repeat('x', 20));
    bts_check(str_contains(si_text($page), SI_NUL) && password_verify(SI_PASSWORD, si_hash($site, 'changer')),
        'The account page refuses a new password holding a NUL byte with a plain message');
    $longest = 'Aa1!' . str_repeat('x', 68);
    si_change_password($site, 'changer', SI_PASSWORD, $longest);
    bts_check(password_verify($longest, si_hash($site, 'changer')), 'A new password of 72 bytes is accepted');
    bts_check(si_sign_in($site, 'changer', $longest, '/account.php')['response']['status'] === 302, 'It signs in');

    $jar = [];
    $options = si_from();
    $form = bts_request($site, '/account.php', $jar, null, $options);
    $tooLong = 'Aa1!' . str_repeat('y', 69);
    $page = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($form['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'joiner', 'display_name' => 'Joiner',
        'email' => 'joiner@example.test', 'password' => $tooLong, 'confirm_password' => $tooLong], $options);
    bts_check(str_contains(si_text($page['body']), SI_TOO_LONG) && bts_row($site, 'users', 'username = ?', ['joiner']) === [],
        'Registration refuses a password of 73 bytes and creates no account');
});

bts_section('A password longer than 72 bytes set before still signs in', static function () use ($site): void {
    $long = 'Long-Standing-Passphrase-66b ' . str_repeat('and more words ', 5);
    si_account($site, 'longtimer', password_hash($long, PASSWORD_DEFAULT));
    bts_check(strlen($long) > 72 && si_sign_in($site, 'longtimer', $long, '/account.php')['response']['status'] === 302,
        'A stored password of ' . strlen($long) . ' bytes signs in');
    bts_check(si_sign_in($site, 'longtimer', $long)['response']['status'] === 302, 'It signs in again on the Admin sign-in page');
});

bts_finish('Sign-in runtime test');
