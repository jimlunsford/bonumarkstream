<?php
/**
 * A credential change ends what is under way: HTTP regression test (Work 66H).
 *
 * A password change, a reset by Admin or by a reset link, Sign out all other
 * devices and a change of an account's status each end the account's
 * sign-ins and remembered devices. This test makes each change while
 * something that began before it is still running on a disposable install:
 *
 * - A sign-in with Remember this device ticked, still checking the earlier
 *   password, slowed by a costly password hash. It read the account before
 *   the change and finishes after it, so it remembers no device and sets
 *   no remembered-device cookie, and its session ends at its next page.
 *   One sign-in races each kind of change: Admin resetting a Commenter's
 *   password, the owner's reset link during an Admin sign-in, the owner's
 *   own change in Admin → Account, a Commenter's Sign out all other
 *   devices, and Admin deactivating a Commenter. One more races the owner
 *   turning Remember this device off, which forgets every device.
 * - A remembered device signing back in. When the change lands after the
 *   device is read and before its account is, or after both are read and
 *   before the device is renewed, the device signs nobody in.
 * - Two pages opened at once by one remembered device, both read before
 *   either renews it: only the page that renews it signs in. The other
 *   leaves the browser's cookie alone, so the device stays remembered.
 * - A reset link or a status change that cannot forget the account's
 *   remembered devices changes nothing and says it could not be completed.
 *
 * The test site notes each password check as it begins, so a change is made
 * once the sign-in has read its account, however long that took. The test
 * holds database locks and watches the database's process list to pace the
 * device's requests, so each case runs the same way every time.
 * It sends a request while another is under way only once that one is busy
 * in the site, so another worker of the test site's server takes it: a
 * worker serves the connections it took one after the other. When a wait
 * runs out, the test prints the site's server log, which names the worker
 * that took each connection, and the database's process list.
 *
 * BMS_CREDENTIAL_CHANGE_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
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

$source = (string)getenv('BMS_CREDENTIAL_CHANGE_TEST_SOURCE') ?: dirname(__DIR__);
const CU_READER_PASSWORD = 'Reader-Under-Way-Pass-66!';
const CU_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
// Checking a password stored at this cost takes over a second: the window
// a change lands in while a sign-in is still checking it.
const CU_SLOW_COST = 15;

/** A bcrypt hash of $password with the given cost, made once: checking it takes as long each time. */
function cu_hash(string $password, int $cost): string
{
    static $made = [];
    return $made[$password . "\0" . $cost] ??= password_hash($password, PASSWORD_BCRYPT, ['cost' => $cost]);
}

/**
 * A file the test site runs before every request. The site's PHP has its own
 * password_verify() turned off, and this one takes its place: it does the
 * same work, as PHP's checks a bcrypt hash with crypt(), and first notes
 * the hash it checks, in password-checks.log in the site.
 */
function cu_password_check_hook(): string
{
    static $hook = '';
    if ($hook === '') {
        $hook = bts_temp_file('password-check-hook', '.php');
        file_put_contents($hook, <<<'PHP'
            <?php
            function password_verify(string $password, string $hash): bool
            {
                file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/password-checks.log', $hash . "\n", FILE_APPEND | LOCK_EX);
                return hash_equals($hash, (string)crypt($password, $hash));
            }
            PHP);
    }
    return $hook;
}

/** A disposable site with the owner and one Commenter, and their IDs. */
function cu_site(string $source): array
{
    $site = bts_site_start(['source' => $source, 'config' => ['remember_login_enabled' => '1', 'remember_login_days' => '30'],
        'php_ini' => ['disable_functions=password_verify'], 'request_hook' => cu_password_check_hook()]);
    $readerId = (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('reader', 'Reader', 'reader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['password' => CU_READER_PASSWORD]);
    $ownerId = (int)(bts_row($site, 'users', 'username = ?', ['owner'])['id'] ?? 0);
    return [$site, $ownerId, $readerId];
}

/** A site table's name, quoted. */
function cu_table(string $site, string $table): string
{
    return '`' . bts_site($site)['prefix'] . $table . '`';
}

/** Store a hash as an account's password. */
function cu_store_hash(string $site, int $userId, string $hash): void
{
    bts_pdo()->prepare('UPDATE ' . cu_table($site, 'users') . ' SET password_hash = ? WHERE id = ?')->execute([$hash, $userId]);
}

/** The selectors of an account's remembered devices. */
function cu_devices(string $site, int $userId): array
{
    $statement = bts_pdo()->prepare('SELECT selector FROM ' . cu_table($site, 'remember_tokens') . ' WHERE user_id = ? ORDER BY id');
    $statement->execute([$userId]);
    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/** The selector half of a remembered-device cookie, which PHP sends URL-encoded. */
function cu_selector(array $jar): string
{
    return explode(':', rawurldecode((string)($jar['bms_remember'] ?? '')), 2)[0];
}

/** How many checks of a password stored at CU_SLOW_COST the site has begun. */
function cu_slow_checks(string $site): int
{
    $log = (string)@file_get_contents(bts_site($site)['docroot'] . '/password-checks.log');
    return preg_match_all('/^\$2y\$' . CU_SLOW_COST . '\$/m', $log);
}

/**
 * Wait until $condition() holds, checking every 5 ms for at most $seconds.
 * When the wait runs out, print what the site was doing: $what names what
 * was waited for.
 */
function cu_wait(string $site, string $what, callable $condition, float $seconds = 20.0): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ($condition()) {
            return true;
        }
        usleep(5000);
    }
    if ($condition()) {
        return true;
    }
    cu_report_wait($site, $what, $seconds);
    return false;
}

/**
 * Print what a wait that ran out needs to be understood: the test site's
 * server log, which names the worker that took each connection and when,
 * and the database's process list.
 */
function cu_report_wait(string $site, string $what, float $seconds): void
{
    $log = (string)@file_get_contents(bts_site($site)['root'] . '/http.log');
    $lines = array_slice(explode("\n", rtrim($log, "\n")), -200);
    fwrite(STDOUT, 'The wait for ' . $what . ' ran out after ' . $seconds . " s.\n");
    fwrite(STDOUT, "The test site's server log (its last 200 lines):\n" . ($log === '' ? "(empty)\n" : implode("\n", $lines) . "\n"));
    fwrite(STDOUT, "The database's process list:\n");
    try {
        foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            fwrite(STDOUT, sprintf("  %s %s %s %ss %s: %s\n", (string)($row['id'] ?? ''), (string)($row['command'] ?? ''), (string)($row['db'] ?? ''), (string)($row['time'] ?? ''), (string)($row['state'] ?? ''), (string)($row['info'] ?? '')));
        }
    } catch (Throwable $e) {
        fwrite(STDOUT, '  (could not be read: ' . bts_describe($e) . ")\n");
    }
}

/**
 * Wait until $count connections other than the test's are running a
 * statement that names every one of $needles, such as a request's
 * statement waiting for a lock the test holds.
 */
function cu_wait_for_statements(string $site, string $what, array $needles, int $count = 1, float $seconds = 20.0): bool
{
    $pdo = bts_pdo();
    $own = [(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn()];
    foreach ($GLOBALS['cu_connections'] ?? [] as $connection) {
        $own[] = (int)$connection->query('SELECT CONNECTION_ID()')->fetchColumn();
    }
    return cu_wait($site, $what, static function () use ($pdo, $own, $needles, $count): bool {
        $running = 0;
        foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $statement = (string)($row['info'] ?? '');
            if ($statement === '' || in_array((int)($row['id'] ?? 0), $own, true)) {
                continue;
            }
            $matches = true;
            foreach ($needles as $needle) {
                $matches = $matches && stripos($statement, $needle) !== false;
            }
            $running += $matches ? 1 : 0;
        }
        return $running >= $count;
    }, $seconds);
}

/** A second database connection of the test, to hold locks while bts_pdo() works. */
function cu_connection(): PDO
{
    $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+00:00'");
    $GLOBALS['cu_connections'][] = $pdo;
    return $pdo;
}

/**
 * Send one request without waiting for its answer, as a browser tab does
 * while another is busy. cu_answer() reads the answer.
 *
 * @return resource
 */
function cu_send(string $site, string $path, array $cookies, ?array $form = null)
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $body = $form === null ? '' : http_build_query($form);
    $lines = [($form === null ? 'GET ' : 'POST ') . bts_site($site)['path'] . $path . ' HTTP/1.0', 'Host: ' . $address, 'User-Agent: ' . CU_AGENT, 'Connection: close'];
    if ($cookies !== []) {
        $lines[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    if ($form !== null) {
        $lines[] = 'Content-Type: application/x-www-form-urlencoded';
        $lines[] = 'Content-Length: ' . strlen($body);
    }
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    return $socket;
}

/** True when a request cu_send() sent has begun to answer. */
function cu_answered($socket): bool
{
    $read = [$socket];
    $write = null;
    $except = null;
    return stream_select($read, $write, $except, 0, 0) === 1;
}

/**
 * The answer to a request cu_send() sent. Its cookies are kept in $cookies,
 * or removed when it deletes them, as bts_http() keeps them.
 *
 * @return array{status:int,headers:list<string>,body:string,location:string}
 */
function cu_answer($socket, array &$cookies): array
{
    stream_set_timeout($socket, 60);
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    $lines = explode("\r\n", $head);
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $lines[0] ?? '', $status);
    $location = '';
    foreach ($lines as $line) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $match)) {
            if ($match[2] === '' || $match[2] === 'deleted') {
                unset($cookies[$match[1]]);
            } else {
                $cookies[$match[1]] = $match[2];
            }
        }
        if (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'headers' => $lines, 'body' => $body, 'location' => $location];
}

/** True when an account page shows the signed-in account, not the sign-in form. */
function cu_account_page_signed_in(array $page): bool
{
    return $page['status'] === 200 && str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>');
}

/** True when $jar opens the account page signed in, or with $admin, opens Admin. */
function cu_signed_in(string $site, array $jar, bool $admin): bool
{
    if ($admin) {
        return bts_request($site, '/admin/index.php', $jar, null, ['user_agent' => CU_AGENT])['status'] === 200;
    }
    return cu_account_page_signed_in(bts_request($site, '/account.php', $jar, null, ['user_agent' => CU_AGENT]));
}

/** A browser signed in with Remember this device ticked: its cookie jar. */
function cu_remembered(string $site, string $username, string $password, bool $admin): array
{
    return bts_login($site, $username, $password, ['path' => $admin ? '/admin/login.php' : '/account.php', 'remember' => true, 'request' => ['user_agent' => CU_AGENT]]);
}

/**
 * Open a sign-in form and send it with Remember this device ticked,
 * without waiting for the answer. Returns the open request and the
 * browser's cookie jar.
 */
function cu_start_sign_in(string $site, string $username, string $password, bool $admin): array
{
    $path = $admin ? '/admin/login.php' : '/account.php';
    $jar = [];
    $page = bts_request($site, $path, $jar, null, ['user_agent' => CU_AGENT]);
    $form = ['csrf_token' => bts_token($page['body'])];
    if (!$admin) {
        $form['action'] = 'login';
    }
    $form += ['username' => $username, 'password' => $password, 'remember_me' => '1'];
    return [cu_send($site, $path, $jar, $form), $jar];
}

/**
 * Wait until a sign-in cu_start_sign_in() sent has read its account and has
 * begun to check the password it read: $checksBefore is how many slow
 * checks the site had begun before the sign-in was sent.
 */
function cu_wait_for_sign_in(string $site, int $checksBefore): bool
{
    return cu_wait($site, 'the sign-in to check the password of the account it read', static fn(): bool => cu_slow_checks($site) > $checksBefore);
}

/**
 * The checks every sign-in race ends with. $underWay says the sign-in had
 * not answered when the change was done; the sign-in's own answer says it
 * signed in with the earlier password, so it read the account before the
 * change.
 */
function cu_after_sign_in_race(string $site, string $label, int $userId, bool $underWay, array $answer, array $jar, bool $admin): void
{
    bts_check($underWay && $answer['status'] === 302, $label . ': the sign-in with the earlier password was still checking it when the change was made, and signed in (HTTP ' . $answer['status'] . ')');
    bts_check(cu_devices($site, $userId) === [], $label . ': the sign-in remembers no device (' . count(cu_devices($site, $userId)) . ' remembered)');
    bts_check((string)($jar['bms_remember'] ?? '') === '', $label . ': the browser is given no remembered-device cookie');
    $device = ['bms_remember' => (string)($jar['bms_remember'] ?? '')];
    bts_check($device['bms_remember'] === '' || !cu_signed_in($site, $device, $admin), $label . ': the browser\'s remembered-device cookie signs nobody in' . ($admin ? ' to Admin' : ''));
    $session = $jar;
    unset($session['bms_remember']);
    bts_check(!cu_signed_in($site, $session, $admin), $label . ': the sign-in\'s session ends at its next page');
}

bts_section('Admin resets a Commenter\'s password while the Commenter signs in', static function () use ($source): void {
    [$site, , $readerId] = cu_site($source);
    $admin = bts_login($site);
    $editor = '/admin/user-edit.php?id=' . $readerId;
    $page = bts_request($site, $editor, $admin);
    cu_store_hash($site, $readerId, cu_hash(CU_READER_PASSWORD, CU_SLOW_COST));

    $checks = cu_slow_checks($site);
    [$signIn, $jar] = cu_start_sign_in($site, 'reader', CU_READER_PASSWORD, false);
    $started = cu_wait_for_sign_in($site, $checks);
    $reset = 'Reader-Reset-By-Admin-66!';
    bts_request($site, $editor, $admin, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => (string)$readerId, 'new_password' => $reset, 'confirm_password' => $reset]);
    $underWay = $started && !cu_answered($signIn);
    $answer = cu_answer($signIn, $jar);
    bts_check(password_verify($reset, (string)(bts_row($site, 'users', 'id = ?', [$readerId])['password_hash'] ?? '')), 'Admin reset: the new password is stored');
    cu_after_sign_in_race($site, 'Admin reset', $readerId, $underWay, $answer, $jar, false);
});

bts_section('A reset link is used while the owner signs in to Admin', static function () use ($source): void {
    [$site, $ownerId] = cu_site($source);
    $token = bin2hex(random_bytes(32));
    bts_pdo()->prepare('INSERT INTO ' . cu_table($site, 'password_reset_tokens') . " (user_id, token_hash, requested_ip_hash, expires_at, used_at, created_at) VALUES (?, ?, '', DATE_ADD(NOW(), INTERVAL 1 HOUR), NULL, NOW())")
        ->execute([$ownerId, hash('sha256', $token)]);
    $link = [];
    $page = bts_request($site, '/account.php?action=reset&token=' . $token, $link, null, ['user_agent' => CU_AGENT]);
    cu_store_hash($site, $ownerId, cu_hash(BTS_OWNER_PASSWORD, CU_SLOW_COST));

    $checks = cu_slow_checks($site);
    [$signIn, $jar] = cu_start_sign_in($site, 'owner', BTS_OWNER_PASSWORD, true);
    $started = cu_wait_for_sign_in($site, $checks);
    $reset = 'Owner-Reset-By-Link-66!';
    $done = bts_request($site, '/account.php', $link, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'token' => $token, 'new_password' => $reset, 'confirm_password' => $reset], ['user_agent' => CU_AGENT]);
    $underWay = $started && !cu_answered($signIn);
    $answer = cu_answer($signIn, $jar);
    bts_check(str_contains($done['body'], 'Password updated.'), 'Reset link: the password is changed');
    cu_after_sign_in_race($site, 'Reset link', $ownerId, $underWay, $answer, $jar, true);
});

bts_section('The owner changes the password in Admin → Account while signing in elsewhere', static function () use ($source): void {
    [$site, $ownerId] = cu_site($source);
    $admin = bts_login($site);
    $page = bts_request($site, '/admin/user.php', $admin);
    // The test holds the owner's row, so the change, once it has checked
    // the current password, waits to store the new one. The sign-in starts
    // then, and the change is let go while the sign-in is still checking
    // the earlier password: the change's own check, which takes as long,
    // is over by then.
    cu_store_hash($site, $ownerId, cu_hash(BTS_OWNER_PASSWORD, CU_SLOW_COST));
    $lock = cu_connection();
    $lock->beginTransaction();
    $lock->prepare('SELECT id FROM ' . cu_table($site, 'users') . ' WHERE id = ? FOR UPDATE')->execute([$ownerId]);
    $changed = 'Owner-Changed-Own-66!';
    $change = cu_send($site, '/admin/user.php', $admin, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD, 'new_password' => $changed, 'confirm_password' => $changed]);
    $checking = cu_wait_for_statements($site, 'the change to wait to store the new password', ['UPDATE', bts_site($site)['prefix'] . 'users', 'password_hash']);
    $checks = cu_slow_checks($site);
    [$signIn, $jar] = cu_start_sign_in($site, 'owner', BTS_OWNER_PASSWORD, true);
    $started = cu_wait_for_sign_in($site, $checks);
    $lock->commit();
    $done = cu_answer($change, $admin);
    $underWay = $checking && $started && !cu_answered($signIn);
    $answer = cu_answer($signIn, $jar);
    bts_check($done['status'] === 302 && password_verify($changed, (string)(bts_row($site, 'users', 'id = ?', [$ownerId])['password_hash'] ?? '')), 'Admin → Account: the new password is stored');
    cu_after_sign_in_race($site, 'Admin → Account', $ownerId, $underWay, $answer, $jar, true);
});

bts_section('A Commenter signs out all other devices while a sign-in is under way', static function () use ($source): void {
    [$site, , $readerId] = cu_site($source);
    $here = bts_login($site, 'reader', CU_READER_PASSWORD, ['path' => '/account.php', 'request' => ['user_agent' => CU_AGENT]]);
    $page = bts_request($site, '/account.php', $here, null, ['user_agent' => CU_AGENT]);
    cu_store_hash($site, $readerId, cu_hash(CU_READER_PASSWORD, CU_SLOW_COST));

    $checks = cu_slow_checks($site);
    [$signIn, $jar] = cu_start_sign_in($site, 'reader', CU_READER_PASSWORD, false);
    $started = cu_wait_for_sign_in($site, $checks);
    $done = bts_request($site, '/account.php', $here, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], ['user_agent' => CU_AGENT]);
    $underWay = $started && !cu_answered($signIn);
    $answer = cu_answer($signIn, $jar);
    bts_check(str_contains($done['body'], 'Every other device is signed out'), 'Sign out all other devices: the other devices are signed out');
    cu_after_sign_in_race($site, 'Sign out all other devices', $readerId, $underWay, $answer, $jar, false);
    bts_check(cu_signed_in($site, $here, false), 'Sign out all other devices: the browser that signed the others out stays signed in');
});

bts_section('Admin deactivates a Commenter while the Commenter signs in', static function () use ($source): void {
    [$site, , $readerId] = cu_site($source);
    $admin = bts_login($site);
    $editor = '/admin/user-edit.php?id=' . $readerId;
    $page = bts_request($site, $editor, $admin);
    $edit = ['csrf_token' => bts_token($page['body']), 'action' => 'update_account', 'user_id' => (string)$readerId, 'username' => 'reader', 'display_name' => 'Reader', 'email' => 'reader@example.test', 'profile_visibility' => 'public', 'email_verified' => '1'];
    cu_store_hash($site, $readerId, cu_hash(CU_READER_PASSWORD, CU_SLOW_COST));

    $checks = cu_slow_checks($site);
    [$signIn, $jar] = cu_start_sign_in($site, 'reader', CU_READER_PASSWORD, false);
    $started = cu_wait_for_sign_in($site, $checks);
    bts_request($site, $editor, $admin, $edit + ['status' => 'inactive']);
    $underWay = $started && !cu_answered($signIn);
    $answer = cu_answer($signIn, $jar);
    bts_check((string)(bts_row($site, 'users', 'id = ?', [$readerId])['status'] ?? '') === 'inactive', 'Deactivation: the account is inactive');
    cu_after_sign_in_race($site, 'Deactivation', $readerId, $underWay, $answer, $jar, false);
});

bts_section('Remembered devices are turned off while a Commenter signs in', static function () use ($source): void {
    [$site, , $readerId] = cu_site($source);
    $admin = bts_login($site);
    $page = bts_request($site, '/admin/settings-reading.php', $admin);
    $fields = bts_form_fields($page['body'], 'name="remember_login_enabled"');
    unset($fields['remember_login_enabled']);
    cu_store_hash($site, $readerId, cu_hash(CU_READER_PASSWORD, CU_SLOW_COST));

    $checks = cu_slow_checks($site);
    [$signIn, $jar] = cu_start_sign_in($site, 'reader', CU_READER_PASSWORD, false);
    $started = cu_wait_for_sign_in($site, $checks);
    bts_request($site, '/admin/settings-reading.php', $admin, $fields);
    $underWay = $started && !cu_answered($signIn);
    $answer = cu_answer($signIn, $jar);
    bts_check((string)(bts_row($site, 'settings', 'setting_key = ?', ['remember_login_enabled'], 'setting_key ASC')['setting_value'] ?? '') === '0', 'Turned off: Remember this device is saved off');
    bts_check($underWay && $answer['status'] === 302, 'Turned off: the sign-in was still checking the password when the setting was saved, and signed in (HTTP ' . $answer['status'] . ')');
    bts_check(cu_devices($site, $readerId) === [], 'Turned off: the sign-in remembers no device (' . count(cu_devices($site, $readerId)) . ' remembered)');
    bts_check((string)($jar['bms_remember'] ?? '') === '', 'Turned off: the browser is given no remembered-device cookie');

    $page = bts_request($site, '/admin/settings-reading.php', $admin);
    $fields = bts_form_fields($page['body'], 'name="remember_login_enabled"');
    $fields['remember_login_enabled'] = '1';
    bts_request($site, '/admin/settings-reading.php', $admin, $fields);
    $device = ['bms_remember' => (string)($jar['bms_remember'] ?? '')];
    bts_check($device['bms_remember'] === '' || !cu_signed_in($site, $device, false), 'Turned on again: the browser\'s remembered-device cookie signs nobody in');
});

bts_section('A remembered device signs back in while its account changes', static function () use ($source): void {
    [$site, , $readerId] = cu_site($source);
    $users = cu_table($site, 'users');
    $devices = cu_table($site, 'remember_tokens');
    $newHash = password_hash('Reader-Changed-Under-Way-66!', PASSWORD_DEFAULT);

    // The change lands after the device is read and before its account is:
    // the account's table is held until the change is made.
    $device = ['bms_remember' => (string)cu_remembered($site, 'reader', CU_READER_PASSWORD, false)['bms_remember']];
    $lock = cu_connection();
    $lock->exec('LOCK TABLES ' . $users . ' WRITE');
    try {
        $restore = cu_send($site, '/account.php', $device);
        $waiting = cu_wait_for_statements($site, 'the device\'s request to read the account', [bts_site($site)['prefix'] . 'users']);
        // The change, as each credential change makes it: a new password
        // and a new generation on the account, and its devices forgotten.
        $lock->prepare('UPDATE ' . $users . ' SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')->execute([$newHash, $readerId]);
        bts_pdo()->prepare('DELETE FROM ' . $devices . ' WHERE user_id = ?')->execute([$readerId]);
    } finally {
        $lock->exec('UNLOCK TABLES');
    }
    $jar = $device;
    $answer = cu_answer($restore, $jar);
    bts_check($waiting, 'Before the account is read: the device\'s request was reading the account when the change was made');
    bts_check(!cu_account_page_signed_in($answer), 'Before the account is read: the device the change forgot signs nobody in');
    unset($jar['bms_remember']);
    bts_check(!cu_signed_in($site, $jar, false), 'Before the account is read: the browser is not signed in at its next page');

    // The change lands after the device and its account are read and
    // before the device is renewed: the device's row is held.
    $device = ['bms_remember' => (string)cu_remembered($site, 'reader', 'Reader-Changed-Under-Way-66!', false)['bms_remember']];
    $lock->beginTransaction();
    $lock->prepare('SELECT id FROM ' . $devices . ' WHERE selector = ? FOR UPDATE')->execute([cu_selector($device)]);
    $restore = cu_send($site, '/account.php', $device);
    $waiting = cu_wait_for_statements($site, 'the device\'s request to renew the device', ['UPDATE', bts_site($site)['prefix'] . 'remember_tokens']);
    $lock->prepare('UPDATE ' . $users . ' SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')->execute([password_hash(CU_READER_PASSWORD, PASSWORD_DEFAULT), $readerId]);
    $lock->prepare('DELETE FROM ' . $devices . ' WHERE user_id = ?')->execute([$readerId]);
    $lock->commit();
    $jar = $device;
    $answer = cu_answer($restore, $jar);
    bts_check($waiting, 'Before the device is renewed: the device\'s request was renewing the device when the change was made');
    bts_check(!cu_account_page_signed_in($answer), 'Before the device is renewed: the device the change forgot signs nobody in');
    unset($jar['bms_remember']);
    bts_check(!cu_signed_in($site, $jar, false), 'Before the device is renewed: the browser is not signed in at its next page');
    bts_check(cu_devices($site, $readerId) === [], 'The account has no remembered device after either change');
});

bts_section('Two pages opened at once by one remembered device', static function () use ($source): void {
    [$site, , $readerId] = cu_site($source);
    $devices = cu_table($site, 'remember_tokens');
    $renewing = ['UPDATE', bts_site($site)['prefix'] . 'remember_tokens'];
    $device = ['bms_remember' => (string)cu_remembered($site, 'reader', CU_READER_PASSWORD, false)['bms_remember']];

    // Both pages read the device before either renews it: its row is held
    // until both are waiting to renew it. The second page is sent once the
    // first is waiting, so another worker of the test site's server takes
    // it. Sent together, both could go to one worker, which would serve the
    // second only after the first, held here, had renewed the device.
    $lock = cu_connection();
    $lock->beginTransaction();
    $lock->prepare('SELECT id FROM ' . $devices . ' WHERE selector = ? FOR UPDATE')->execute([cu_selector($device)]);
    $first = cu_send($site, '/account.php', $device);
    $waiting = cu_wait_for_statements($site, 'the first page to wait to renew the device', $renewing);
    $second = cu_send($site, '/account.php', $device);
    $waiting = $waiting && cu_wait_for_statements($site, 'both pages to wait to renew the device', $renewing, 2);
    $lock->commit();
    $firstJar = $device;
    $secondJar = $device;
    $answers = [cu_answer($first, $firstJar), cu_answer($second, $secondJar)];
    bts_check($waiting, 'Both pages read the device before either renewed it');
    $signedIn = array_values(array_filter([0, 1], static fn(int $index): bool => cu_account_page_signed_in($answers[$index])));
    bts_check(count($signedIn) === 1, 'Only the page that renews the device signs in (' . count($signedIn) . ' of 2 signed in)');
    $other = $signedIn === [0] ? 1 : 0;
    bts_check(bts_set_cookie($answers[$other], 'bms_remember') === '', 'The other page leaves the browser\'s remembered-device cookie as it is');
    bts_check(count(cu_devices($site, $readerId)) === 1, 'The device stays remembered');
    // The browser keeps the cookie the page that renewed the device gave it,
    // whichever answer came last.
    $browser = ['bms_remember' => (string)(($signedIn === [1] ? $secondJar : $firstJar)['bms_remember'] ?? '')];
    bts_check(cu_signed_in($site, $browser, false), 'The browser\'s remembered device signs in again');
});

bts_section('A change that cannot forget the account\'s devices is not made', static function () use ($source): void {
    [$site, , $readerId] = cu_site($source);
    $devices = cu_table($site, 'remember_tokens');
    $held = cu_table($site, 'remember_tokens_held');
    $device = ['bms_remember' => (string)cu_remembered($site, 'reader', CU_READER_PASSWORD, false)['bms_remember']];
    $before = bts_row($site, 'users', 'id = ?', [$readerId]);

    // A reset link.
    $token = bin2hex(random_bytes(32));
    bts_pdo()->prepare('INSERT INTO ' . cu_table($site, 'password_reset_tokens') . " (user_id, token_hash, requested_ip_hash, expires_at, used_at, created_at) VALUES (?, ?, '', DATE_ADD(NOW(), INTERVAL 1 HOUR), NULL, NOW())")
        ->execute([$readerId, hash('sha256', $token)]);
    $link = [];
    $page = bts_request($site, '/account.php?action=reset&token=' . $token, $link, null, ['user_agent' => CU_AGENT]);
    $reset = 'Reader-Reset-Not-Made-66!';
    $form = ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'token' => $token, 'new_password' => $reset, 'confirm_password' => $reset];
    // The devices' table is out of reach while the change is made.
    bts_pdo()->exec('RENAME TABLE ' . $devices . ' TO ' . $held);
    try {
        $refused = bts_request($site, '/account.php', $link, $form, ['user_agent' => CU_AGENT]);
    } finally {
        bts_pdo()->exec('RENAME TABLE ' . $held . ' TO ' . $devices);
    }
    $after = bts_row($site, 'users', 'id = ?', [$readerId]);
    bts_check(!str_contains($refused['body'], 'Password updated.') && str_contains($refused['body'], 'could not be completed'), 'Reset link: the page says the change could not be completed');
    bts_check($after['password_hash'] === $before['password_hash'] && (int)$after['session_version'] === (int)$before['session_version'], 'Reset link: the password and the account\'s sign-ins are as they were');
    bts_check(bts_row($site, 'password_reset_tokens', 'token_hash = ?', [hash('sha256', $token)])['used_at'] === null, 'Reset link: the link still works');
    $page = bts_request($site, '/account.php?action=reset&token=' . $token, $link, null, ['user_agent' => CU_AGENT]);
    $done = bts_request($site, '/account.php', $link, ['csrf_token' => bts_token($page['body'])] + $form, ['user_agent' => CU_AGENT]);
    bts_check(str_contains($done['body'], 'Password updated.') && cu_devices($site, $readerId) === [], 'Reset link: used again once the devices can be forgotten, it changes the password and forgets them');

    // A change of status.
    $device = ['bms_remember' => (string)cu_remembered($site, 'reader', $reset, false)['bms_remember']];
    $admin = bts_login($site);
    $editor = '/admin/user-edit.php?id=' . $readerId;
    $page = bts_request($site, $editor, $admin);
    $edit = ['csrf_token' => bts_token($page['body']), 'action' => 'update_account', 'user_id' => (string)$readerId, 'username' => 'reader', 'display_name' => 'Reader', 'email' => 'reader@example.test', 'profile_visibility' => 'public', 'email_verified' => '1', 'status' => 'inactive'];
    $before = bts_row($site, 'users', 'id = ?', [$readerId]);
    bts_pdo()->exec('RENAME TABLE ' . $devices . ' TO ' . $held);
    try {
        bts_request($site, $editor, $admin, $edit);
    } finally {
        bts_pdo()->exec('RENAME TABLE ' . $held . ' TO ' . $devices);
    }
    $after = bts_row($site, 'users', 'id = ?', [$readerId]);
    $flash = bts_request($site, $editor, $admin);
    bts_check(!str_contains($flash['body'], 'Account updated.') && str_contains($flash['body'], 'could not be completed'), 'Status change: Admin says the change could not be completed');
    bts_check($after['status'] === 'active' && (int)$after['session_version'] === (int)$before['session_version'], 'Status change: the account stays active, with its sign-ins as they were');
    bts_check(cu_signed_in($site, $device, false), 'Status change: the account\'s remembered device still signs in');
    $page = bts_request($site, $editor, $admin);
    bts_request($site, $editor, $admin, ['csrf_token' => bts_token($page['body'])] + $edit);
    bts_check((string)(bts_row($site, 'users', 'id = ?', [$readerId])['status'] ?? '') === 'inactive' && cu_devices($site, $readerId) === [], 'Status change: made again once the devices can be forgotten, it deactivates the account and forgets them');
});

bts_finish('Credential changes under way');
