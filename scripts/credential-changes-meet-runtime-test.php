<?php
/**
 * Two credential changes at once: HTTP regression test (Work 75).
 *
 * Sign out all other devices and a password change, on Account and on
 * Admin → Account, and a password reset in the account editor, each store
 * their change only while the account is still on the credential
 * generation the request was checked against. When two of them meet, both
 * checked before either is stored, the first to be stored applies: the
 * other changes nothing and answers "Your account could not be updated.
 * Sign in again and retry." on Account and Admin → Account, or "The account
 * could not be updated. Sign in again and retry." in the account editor
 * for another account, and its browser is signed out by the first. A reset
 * of another account in the editor holds to the generation of the session
 * that makes it as well, and changes no generation of its own: a change of
 * the owner's that comes after it applies.
 *
 * Each case holds the owner's and the commenter's rows from a database
 * connection of the test, sends the first change, which waits for the row
 * once it has been checked, and then the second, which a prepend file holds
 * right before its write once it has been checked. It lets the rows go, so
 * the first is stored, and then lets the second go. Each case runs in each
 * order. So each case runs the same way every time, with no timing.
 *
 * The account editor's reset of the owner's own password reads the
 * session's account once: a case holds it after that read, signs the
 * session out from another browser, and lets it go. It resets nothing,
 * with or without the current password.
 *
 * A reset of another account holds to that account as it stands once its
 * row is locked: a case holds the owner's reset of the commenter after it
 * reads the commenter, lets the commenter sign out every other device, and
 * lets it go. The reset stores its password and signs the commenter out.
 *
 * BMS_CREDENTIAL_CHANGES_MEET_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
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

$source = rtrim((string)getenv('BMS_CREDENTIAL_CHANGES_MEET_TEST_SOURCE') ?: dirname(__DIR__), '/');
const CM_COOKIE = 'bms_session_root';
const CM_YOURS = 'Your account could not be updated. Sign in again and retry.';
const CM_THE_ACCOUNT = 'The account could not be updated. Sign in again and retry.';

$work = bts_temp_dir('credential-changes-meet');
$hold = $work . '/hold';
$held = $work . '/held';

// The prepend file: a request whose X-Bonumark-Test-Hold header names a
// point, while $hold exists, writes $held and waits there until the test
// removes $hold. "write" is right before the first statement that writes
// the account's password or generation, or locks its row; "editor-read" is
// right before the account editor's reset reads the account it resets.
$prepend = $work . '/hold-at.php';
file_put_contents($prepend, str_replace(['CM_HOLD', 'CM_HELD'], [var_export($hold, true), var_export($held, true)], <<<'PHP'
    <?php
    // Written by scripts/credential-changes-meet-runtime-test.php.
    if (in_array((string)($_SERVER['HTTP_X_BONUMARK_TEST_HOLD'] ?? ''), ['write', 'editor-read'], true)) {
        $cmRoot = dirname((string)$_SERVER['SCRIPT_FILENAME']);
        while ($cmRoot !== dirname($cmRoot) && !is_file($cmRoot . '/_bonumark_stream/app/auth.php')) {
            $cmRoot = dirname($cmRoot);
        }
        require_once $cmRoot . '/_bonumark_stream/app/auth.php';
        final class CmHoldAt extends PDOStatement
        {
            private static int $seen = 0;
            private static bool $done = false;

            protected function __construct()
            {
            }

            public function execute(?array $params = null): bool
            {
                $point = (string)($_SERVER['HTTP_X_BONUMARK_TEST_HOLD'] ?? '');
                // The editor's page reads the account once before the reset
                // does: the reset's own read is the second.
                [$pattern, $occurrence] = $point === 'write'
                    ? ['/^(UPDATE \S+users SET (password_hash|session_version)|SELECT id, session_version FROM \S+users WHERE id IN)/', 1]
                    : ['/^SELECT \* FROM \S+users WHERE id = :id LIMIT 1$/', 2];
                if (!self::$done && preg_match($pattern, $this->queryString) === 1 && ++self::$seen >= $occurrence) {
                    self::$done = true;
                    clearstatcache();
                    if (is_file(CM_HOLD)) {
                        file_put_contents(CM_HELD, (string)getmypid());
                        $until = microtime(true) + 60;
                        while (is_file(CM_HOLD) && microtime(true) < $until) {
                            usleep(5000);
                            clearstatcache();
                        }
                    }
                }
                return parent::execute($params);
            }
        }
        // One connection for the whole request, the change in it too.
        if (function_exists('bms_db_wait_for_long_work')) {
            bms_db_wait_for_long_work();
        }
        bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CmHoldAt::class, []]);
    }
    PHP));

$site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter'], 'php_ini' => ['auto_prepend_file=' . $prepend]]);
$ids = [];
foreach (['owner', 'reader'] as $username) {
    $ids[$username] = (int)(bts_row($site, 'users', 'username = ?', [$username])['id'] ?? 0);
}

/** A site table's name, quoted. */
function cm_table(string $site, string $table): string
{
    return '`' . bts_site($site)['prefix'] . $table . '`';
}

/** Put the accounts back as each case starts from: their first password, no device, no limit counted. */
function cm_reset(string $site): void
{
    bts_pdo()->prepare('UPDATE ' . cm_table($site, 'users') . ' SET password_hash = ?')->execute([password_hash(BTS_OWNER_PASSWORD, PASSWORD_DEFAULT)]);
    bts_pdo()->exec('DELETE FROM ' . cm_table($site, 'remember_tokens'));
    bts_pdo()->exec('DELETE FROM ' . cm_table($site, 'throttle_hits'));
}

/** Whether $password is the stored password of $username. */
function cm_password_is(string $site, string $username, string $password): bool
{
    return password_verify($password, (string)(bts_row($site, 'users', 'username = ?', [$username])['password_hash'] ?? ''));
}

/** Whether the browser $jar opens the Dashboard. A copy of the jar is sent. */
function cm_signed_in(string $site, array $jar): bool
{
    return bts_request($site, '/admin/', $jar)['status'] === 200;
}

/** A new password the policy takes. */
function cm_new_password(): string
{
    return 'Changed-' . bin2hex(random_bytes(5)) . '-Meet-75';
}

/**
 * The page and the form of a change, from the browser $jar: sign-out and
 * password on Account, admin-sign-out and admin-password on Admin →
 * Account, editor-own and editor-other in the account editor, for the
 * owner's account or the commenter's. A password change gets a new
 * password, returned in $password.
 *
 * @return array{0:string,1:array}
 */
function cm_form(string $site, array &$jar, string $kind, array $ids, string &$password): array
{
    $password = cm_new_password();
    [$path, $action] = match ($kind) {
        'sign-out' => ['/account.php', 'sign_out_other_devices'],
        'password' => ['/account.php', 'password'],
        'admin-sign-out' => ['/admin/user.php', 'sign_out_other_devices'],
        'admin-password' => ['/admin/user.php', 'password'],
        'editor-own' => ['/admin/user-edit.php?id=' . $ids['owner'], 'reset_password'],
        'editor-other' => ['/admin/user-edit.php?id=' . $ids['reader'], 'reset_password'],
    };
    $form = bts_form_fields(bts_request($site, $path, $jar)['body'], 'name="action" value="' . $action . '"');
    if ($kind === 'password' || $kind === 'admin-password') {
        $form = array_merge($form, ['current_password' => BTS_OWNER_PASSWORD, 'new_password' => $password, 'confirm_password' => $password]);
    } elseif ($kind === 'editor-own' || $kind === 'editor-other') {
        $form = array_merge($form, ['new_password' => $password, 'confirm_password' => $password, 'reset_current_password' => $kind === 'editor-own' ? BTS_OWNER_PASSWORD : '']);
    } else {
        $password = '';
    }
    return [$path, $form];
}

/**
 * Send one form without waiting for its answer, as a browser tab does while
 * another is busy, with $hold naming the point the prepend holds it at.
 *
 * @return resource
 */
function cm_send(string $site, string $path, array $cookies, array $form, string $hold = '')
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $body = http_build_query($form);
    $lines = ['POST ' . $path . ' HTTP/1.0', 'Host: ' . $address, 'User-Agent: Bonumark Disposable Site Regression', 'Connection: close',
        'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies)),
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)];
    if ($hold !== '') {
        $lines[] = 'X-Bonumark-Test-Hold: ' . $hold;
    }
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    return $socket;
}

/**
 * The answer to a form cm_send() sent. Its cookies are kept in $cookies, or
 * removed when it deletes them.
 *
 * @return array{status:int,body:string}
 */
function cm_answer($socket, array &$cookies): array
{
    stream_set_timeout($socket, 60);
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    $lines = explode("\r\n", $head);
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $lines[0] ?? '', $status);
    foreach ($lines as $line) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $match)) {
            if ($match[2] === '' || $match[2] === 'deleted') {
                unset($cookies[$match[1]]);
            } else {
                $cookies[$match[1]] = $match[2];
            }
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'body' => $body];
}

/** Wait until $condition holds, for up to $seconds. */
function cm_wait(callable $condition, float $seconds = 20.0): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ($condition()) {
            return true;
        }
        usleep(5000);
        clearstatcache();
    }
    return $condition();
}

/** Whether a connection other than $own is waiting on a statement that writes or locks the users table. */
function cm_waiting_on_users(string $site, array $own): bool
{
    foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row = array_change_key_case($row, CASE_LOWER);
        $statement = (string)($row['info'] ?? '');
        if (in_array((int)($row['id'] ?? 0), $own, true) || !str_contains($statement, bts_site($site)['prefix'] . 'users')) {
            continue;
        }
        if (stripos(ltrim($statement), 'UPDATE') === 0 || stripos($statement, 'FOR UPDATE') !== false) {
            return true;
        }
    }
    return false;
}

/** Whether the session of $jar holds $text, as a message the next page shows. */
function cm_session_holds(string $site, array $jar, string $text): bool
{
    $file = bts_site($site)['root'] . '/sessions/sess_' . (string)($jar[CM_COOKIE] ?? '');
    return is_file($file) && str_contains((string)file_get_contents($file), $text);
}

/** Whether a change of this kind applies to the owner's account, and so moves its generation. */
function cm_owners(string $kind): bool
{
    return $kind !== 'editor-other';
}

/**
 * Two changes meet: $first, from one browser of the owner, then $second,
 * from another, both checked before either is stored.
 */
function cm_case(string $site, array $ids, string $hold, string $held, string $first, string $second): void
{
    cm_reset($site);
    $one = bts_login($site);
    $two = bts_login($site);
    $firstPassword = '';
    $secondPassword = '';
    [$firstPath, $firstForm] = cm_form($site, $one, $first, $ids, $firstPassword);
    [$secondPath, $secondForm] = cm_form($site, $two, $second, $ids, $secondPassword);

    $lock = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $own = [(int)bts_pdo()->query('SELECT CONNECTION_ID()')->fetchColumn(), (int)$lock->query('SELECT CONNECTION_ID()')->fetchColumn()];
    $lock->beginTransaction();
    $lock->prepare('SELECT id FROM ' . cm_table($site, 'users') . ' WHERE id IN (?, ?) FOR UPDATE')->execute([$ids['owner'], $ids['reader']]);
    $firstSocket = cm_send($site, $firstPath, $one, $firstForm);
    $queued = cm_wait(static fn(): bool => cm_waiting_on_users($site, $own));
    @unlink($held);
    file_put_contents($hold, '');
    $secondSocket = cm_send($site, $secondPath, $two, $secondForm, 'write');
    $wasHeld = cm_wait(static fn(): bool => is_file($held));
    $lock->commit();
    $firstAnswer = cm_answer($firstSocket, $one);
    unlink($hold);
    $secondAnswer = cm_answer($secondSocket, $two);
    @unlink($held);
    bts_check($queued && $wasHeld, 'The first change waited for the held row once it was checked, and the second was held before its write once it was checked');

    $secondApplies = !cm_owners($first);
    $refusal = $second === 'editor-other' ? CM_THE_ACCOUNT : CM_YOURS;
    $onAccount = $second === 'sign-out' || $second === 'password';
    // The first applies.
    if ($first === 'sign-out' || $first === 'password') {
        bts_check($firstAnswer['status'] === 200 && str_contains($firstAnswer['body'], $first === 'password' ? 'Password updated.' : 'Every other device is signed out'), 'The first says it is done');
    } else {
        bts_check($firstAnswer['status'] === 302 && !cm_session_holds($site, $one, 'could not be updated'), 'The first says it is done (HTTP ' . $firstAnswer['status'] . ')');
    }
    if ($secondApplies) {
        bts_check($onAccount ? str_contains($secondAnswer['body'], $second === 'password' ? 'Password updated.' : 'Every other device is signed out') : $secondAnswer['status'] === 302 && !cm_session_holds($site, $two, 'could not be updated'),
            'The second applies too: the first changed nothing of the owner\'s (HTTP ' . $secondAnswer['status'] . ')');
        bts_check(cm_signed_in($site, $two), 'The second\'s browser stays signed in');
        bts_check(!cm_signed_in($site, $one), 'The first\'s browser is signed out by the second');
    } else {
        bts_check($onAccount ? $secondAnswer['status'] === 200 && str_contains($secondAnswer['body'], $refusal) : $secondAnswer['status'] === 302 && cm_session_holds($site, $two, $refusal),
            'The second answers "' . $refusal . '" (HTTP ' . $secondAnswer['status'] . ')');
        bts_check(cm_signed_in($site, $one), 'The first\'s browser stays signed in');
        bts_check(!cm_signed_in($site, $two), 'The second\'s browser is signed out');
    }
    // Whose password stands.
    $owner = BTS_OWNER_PASSWORD;
    $reader = BTS_OWNER_PASSWORD;
    foreach ([[$first, $firstPassword, true], [$second, $secondPassword, $secondApplies]] as [$kind, $password, $applies]) {
        if ($applies && $password !== '') {
            if ($kind === 'editor-other') {
                $reader = $password;
            } else {
                $owner = $password;
            }
        }
    }
    bts_check(cm_password_is($site, 'owner', $owner), 'The owner\'s password is ' . ($owner === BTS_OWNER_PASSWORD ? 'the one it had' : ($owner === $firstPassword ? 'the first\'s' : 'the second\'s')));
    bts_check(cm_password_is($site, 'reader', $reader), 'The commenter\'s password is ' . ($reader === BTS_OWNER_PASSWORD ? 'the one it had' : 'the one the editor set'));
}

$pairs = [
    ['sign-out', 'sign-out'],
    ['password', 'password'],
    ['sign-out', 'password'],
    ['password', 'sign-out'],
    ['admin-password', 'sign-out'],
    ['sign-out', 'admin-password'],
    ['admin-sign-out', 'password'],
    ['password', 'admin-sign-out'],
    ['editor-own', 'sign-out'],
    ['sign-out', 'editor-own'],
    ['editor-own', 'admin-password'],
    ['admin-password', 'editor-own'],
    ['sign-out', 'editor-other'],
    ['editor-other', 'sign-out'],
];
$names = [
    'sign-out' => 'Sign out all other devices on Account',
    'password' => 'a password change on Account',
    'admin-sign-out' => 'Sign out all other devices on Admin → Account',
    'admin-password' => 'a password change on Admin → Account',
    'editor-own' => 'the owner\'s own reset in the account editor',
    'editor-other' => 'a reset of the commenter\'s password in the account editor',
];
try {
    foreach ($pairs as [$first, $second]) {
        bts_section(ucfirst($names[$first]) . ', then ' . $names[$second] . ', both checked before either is stored', static function () use ($site, $ids, $hold, $held, $first, $second): void {
            cm_case($site, $ids, $hold, $held, $first, $second);
        });
    }

    bts_section('The account editor\'s own reset, with the session signed out from another browser after it reads the session\'s account, resets nothing', static function () use ($site, $ids, $hold, $held): void {
        foreach (['' => 'without the current password', BTS_OWNER_PASSWORD => 'with the current password'] as $current => $label) {
            cm_reset($site);
            $editor = bts_login($site);
            $other = bts_login($site);
            $password = cm_new_password();
            $form = array_merge(bts_form_fields(bts_request($site, '/admin/user-edit.php?id=' . $ids['owner'], $editor)['body'], 'name="action" value="reset_password"'),
                ['new_password' => $password, 'confirm_password' => $password, 'reset_current_password' => (string)$current]);
            @unlink($held);
            file_put_contents($hold, '');
            $socket = cm_send($site, '/admin/user-edit.php', $editor, $form, 'editor-read');
            $wasHeld = cm_wait(static fn(): bool => is_file($held));
            $page = bts_request($site, '/account.php', $other);
            $done = bts_request($site, '/account.php', $other, bts_form_fields($page['body'], 'name="action" value="sign_out_other_devices"'));
            unlink($hold);
            $answer = cm_answer($socket, $editor);
            @unlink($held);
            bts_check($wasHeld && str_contains($done['body'], 'Every other device is signed out'), 'The reset was held after it read the session\'s account, and Sign out all other devices was done from another browser');
            bts_check($answer['status'] === 302 && !cm_password_is($site, 'owner', $password) && cm_password_is($site, 'owner', BTS_OWNER_PASSWORD), 'The reset ' . $label . ' stores nothing (HTTP ' . $answer['status'] . ')');
            bts_check(cm_session_holds($site, $editor, $current === '' ? 'Enter your current password to reset your own password.' : CM_YOURS), 'It answers ' . ($current === '' ? 'that it needs the current password' : '"' . CM_YOURS . '"'));
            bts_check(!cm_signed_in($site, $editor) && cm_signed_in($site, $other), 'The editor\'s browser is signed out, and the other stays signed in');
        }
    });

    bts_section('The account editor\'s reset of the commenter, with the commenter\'s own Sign out all other devices done after it reads the commenter, stores its password', static function () use ($site, $ids, $hold, $held): void {
        cm_reset($site);
        $editor = bts_login($site);
        $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
        $password = '';
        [$path, $form] = cm_form($site, $editor, 'editor-other', $ids, $password);
        @unlink($held);
        file_put_contents($hold, '');
        $socket = cm_send($site, $path, $editor, $form, 'write');
        $wasHeld = cm_wait(static fn(): bool => is_file($held));
        $page = bts_request($site, '/account.php', $reader);
        $done = bts_request($site, '/account.php', $reader, bts_form_fields($page['body'], 'name="action" value="sign_out_other_devices"'));
        unlink($hold);
        $answer = cm_answer($socket, $editor);
        @unlink($held);
        bts_check($wasHeld && str_contains($done['body'], 'Every other device is signed out'), 'The reset was held after it read the commenter, and the commenter signed out every other device');
        bts_check($answer['status'] === 302 && !cm_session_holds($site, $editor, 'could not be updated') && cm_password_is($site, 'reader', $password), 'The reset says it is done and stores the commenter\'s new password (HTTP ' . $answer['status'] . ')');
        bts_check(!str_contains(bts_request($site, '/account.php', $reader)['body'], 'value="sign_out_other_devices"'), 'The commenter\'s browser is signed out');
        bts_check(cm_signed_in($site, $editor), 'The editor\'s browser stays signed in');
    });

    bts_section('Without another change, each change applies as before', static function () use ($site, $ids): void {
        foreach (['sign-out', 'password', 'admin-sign-out', 'admin-password', 'editor-own', 'editor-other'] as $kind) {
            cm_reset($site);
            $jar = bts_login($site);
            $other = bts_login($site);
            $password = '';
            [$path, $form] = cm_form($site, $jar, $kind, $ids, $password);
            $answer = bts_request($site, $path, $jar, $form);
            $owners = cm_owners($kind);
            bts_check(in_array($answer['status'], [200, 302], true) && !cm_session_holds($site, $jar, 'could not be updated') && !str_contains($answer['body'], 'could not be updated'),
                ucfirst($GLOBALS['names'][$kind]) . ' says it is done (HTTP ' . $answer['status'] . ')');
            bts_check(cm_signed_in($site, $jar) && cm_signed_in($site, $other) === !$owners, 'Its browser stays signed in' . ($owners ? ', and the other is signed out' : ', and so does the other'));
            if ($password !== '') {
                bts_check(cm_password_is($site, $kind === 'editor-other' ? 'reader' : 'owner', $password), 'The new password is stored');
            }
        }
    });
} finally {
    bts_site_stop($site);
}

bts_finish('Credential changes meet HTTP regression test');
