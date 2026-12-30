<?php
/**
 * A password reset under way when a remedy lands: HTTP regression test
 * (Work 74).
 *
 * A reset by email checks its link as the form arrives, then stores the
 * new password. Sign out all other devices, a password change, a reset in
 * the account editor, an email change asked for, a new reset link or a
 * deactivation that lands in between ends the reset: it answers that the
 * link is invalid or expired, the password it was given is not stored, its
 * link stays stopped, and what the remedy did stays: the password it set,
 * the browser it kept signed in, the email change waiting, the new link
 * and the account's status. The owner's own reset ends the same way. A
 * reset that no remedy meets stores its password as before.
 *
 * Each case holds the reset's request right before it takes the account's
 * row to write the password, with a prepend file that wraps the site's database statements, while the
 * test makes the remedy from another browser and waits for its answer; then
 * it lets the request go. So each case runs the same way every time, with
 * no timing.
 *
 * BMS_PASSWORD_RESET_UNDER_WAY_TEST_SOURCE optionally selects the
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

$source = rtrim((string)getenv('BMS_PASSWORD_RESET_UNDER_WAY_TEST_SOURCE') ?: dirname(__DIR__), '/');
const PRU_REFUSED = 'Password reset link is invalid or expired.';
const PRU_DONE = 'Password updated. You can sign in now.';
// The statement each case holds: the first of the reset's write, which
// takes the account's row, or the write of the password itself where the
// reset takes the row with it.
const PRU_WRITE = '/^(SELECT status FROM \S+users WHERE id = :id FOR UPDATE|UPDATE \S+users SET password_hash = :password_hash)/';

$work = bts_temp_dir('password-reset-under-way');
$hold = $work . '/hold';
$held = $work . '/held';
$mail = $work . '/mail';
mkdir($mail, 0700);
$sendmail = $work . '/sendmail';
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($mail) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

// The prepend file: while $hold names a statement, a reset by email that
// runs it writes $held and waits there until the test removes $hold. No
// other request is held, so each remedy runs as it does.
$prepend = $work . '/hold-before-write.php';
file_put_contents($prepend, str_replace(['PRU_HOLD', 'PRU_HELD'], [var_export($hold, true), var_export($held, true)], <<<'PHP'
    <?php
    // Written by scripts/password-reset-under-way-runtime-test.php.
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'reset_password' && isset($_POST['token'])
        && str_ends_with((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/account.php') && is_file(PRU_HOLD)) {
        $pruRoot = dirname((string)$_SERVER['SCRIPT_FILENAME']);
        while ($pruRoot !== dirname($pruRoot) && !is_file($pruRoot . '/_bonumark_stream/app/auth.php')) {
            $pruRoot = dirname($pruRoot);
        }
        require_once $pruRoot . '/_bonumark_stream/app/auth.php';
        final class PruHoldBeforeWrite extends PDOStatement
        {
            protected function __construct()
            {
            }

            public function execute(?array $params = null): bool
            {
                clearstatcache();
                $pattern = is_file(PRU_HOLD) ? trim((string)@file_get_contents(PRU_HOLD)) : '';
                if ($pattern !== '' && preg_match($pattern, $this->queryString) === 1) {
                    file_put_contents(PRU_HELD, (string)getmypid());
                    $until = microtime(true) + 60;
                    while (is_file(PRU_HOLD) && microtime(true) < $until) {
                        usleep(5000);
                        clearstatcache();
                    }
                }
                return parent::execute($params);
            }
        }
        // One connection for the whole request, the change in it too.
        if (function_exists('bms_db_wait_for_long_work')) {
            bms_db_wait_for_long_work();
        }
        bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PruHoldBeforeWrite::class, []]);
    }
    PHP));

$site = bts_site_start([
    'source' => $source,
    'accounts' => ['reader' => 'commenter'],
    'config' => ['mail_transport' => 'sendmail', 'mail_from_email' => 'sender@example.test', 'mail_sendmail_path' => $sendmail],
    'php_ini' => ['auto_prepend_file=' . $prepend],
]);
$ids = [];
foreach (['owner', 'reader'] as $username) {
    $ids[$username] = (int)(bts_row($site, 'users', 'username = ?', [$username])['id'] ?? 0);
}

/** A site table's name, quoted. */
function pru_table(string $site, string $table): string
{
    return '`' . bts_site($site)['prefix'] . $table . '`';
}

/**
 * Put the accounts back as each case starts from: active, with the
 * password they were made with, their own addresses, no change waiting, no
 * reset link, no limit counted and no mail sent.
 */
function pru_reset(string $site, string $mail): void
{
    $pdo = bts_pdo();
    $hash = password_hash(BTS_OWNER_PASSWORD, PASSWORD_DEFAULT);
    foreach (['owner', 'reader'] as $username) {
        $pdo->prepare('UPDATE ' . pru_table($site, 'users') . ' SET status = \'active\', password_hash = ?, email = ?, email_normalized = ?, email_verified_at = UTC_TIMESTAMP(),'
            . ' pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL WHERE username = ?')
            ->execute([$hash, $username . '@example.test', $username . '@example.test', $username]);
    }
    $pdo->exec('DELETE FROM ' . pru_table($site, 'password_reset_tokens'));
    $pdo->exec('DELETE FROM ' . pru_table($site, 'throttle_hits'));
    pru_clear_mail($mail);
}

/** Remove the mail sent so far. */
function pru_clear_mail(string $mail): void
{
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        unlink($file);
    }
}

/**
 * Ask for a reset link for $username on the sign-in page's form, as anyone
 * can, and return the link's token from the email sent to the account.
 */
function pru_reset_link(string $site, string $mail, string $username): string
{
    pru_clear_mail($mail);
    $stranger = [];
    $forgot = bts_form_fields(bts_request($site, '/account.php?action=forgot', $stranger)['body'], 'name="action" value="forgot_password"');
    bts_request($site, '/account.php', $stranger, array_merge($forgot, ['username_or_email' => $username]));
    $token = '';
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        $raw = (string)file_get_contents($file);
        if (preg_match('/^To:\s*' . preg_quote($username, '/') . '@example\.test\s*$/mi', $raw) === 1 && preg_match('#account\.php\?action=reset&token=([A-Za-z0-9%]+)#', $raw, $match) === 1) {
            $token = rawurldecode($match[1]);
        }
    }
    pru_clear_mail($mail);
    return $token;
}

/** Whether the reset link $token still opens its form. */
function pru_link_works(string $site, string $token): bool
{
    $browser = [];
    $page = bts_request($site, '/account.php?action=reset&token=' . rawurlencode($token), $browser);
    return $page['status'] === 200 && str_contains($page['body'], 'name="action" value="reset_password"') && !str_contains($page['body'], PRU_REFUSED);
}

/** Whether $password is the one stored for $username. */
function pru_password_is(string $site, string $username, string $password): bool
{
    return password_verify($password, (string)(bts_row($site, 'users', 'username = ?', [$username])['password_hash'] ?? ''));
}

/**
 * Send a form without waiting for its answer, as a browser tab does while
 * the test works in another. pru_answer() reads the answer.
 *
 * @return resource
 */
function pru_send(string $site, string $path, array $cookies, array $form)
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $body = http_build_query($form);
    $lines = ['POST ' . bts_site($site)['path'] . $path . ' HTTP/1.0', 'Host: ' . $address, 'User-Agent: Bonumark Disposable Site Regression', 'Connection: close',
        'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies)),
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)];
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    return $socket;
}

/**
 * The answer to a form pru_send() sent: its status and body.
 *
 * @return array{status:int,body:string}
 */
function pru_answer($socket): array
{
    stream_set_timeout($socket, 60);
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $status);
    return ['status' => (int)($status[1] ?? 0), 'body' => $body];
}

/** A new password the policy takes. */
function pru_new_password(): string
{
    return 'Reset-' . bin2hex(random_bytes(5)) . '-Remedy-74';
}

/**
 * Ask for a reset link for $username, open it in a new browser, send the
 * form with a new password and hold it right before it writes the password,
 * make $remedy (a function that returns whether the remedy said it was
 * done) and let the reset go. Returns the reset's answer, whether it was
 * held, whether the remedy was done, the link's token and the password the
 * reset was given.
 */
function pru_race(string $site, string $mail, string $hold, string $held, string $username, ?callable $remedy): array
{
    $token = pru_reset_link($site, $mail, $username);
    bts_expect($token !== '', 'The reset link is mailed to ' . $username);
    $browser = [];
    $page = bts_request($site, '/account.php?action=reset&token=' . rawurlencode($token), $browser);
    $password = pru_new_password();
    $form = array_merge(bts_form_fields($page['body'], 'name="action" value="reset_password"'), ['new_password' => $password, 'confirm_password' => $password]);
    @unlink($held);
    file_put_contents($hold, PRU_WRITE);
    $socket = pru_send($site, '/account.php', $browser, $form);
    $until = microtime(true) + 30;
    clearstatcache();
    while (!is_file($held) && microtime(true) < $until) {
        usleep(5000);
        clearstatcache();
    }
    $wasHeld = is_file($held);
    try {
        $done = $wasHeld && ($remedy === null || $remedy());
    } finally {
        unlink($hold);
    }
    $answer = pru_answer($socket);
    @unlink($held);
    return ['answer' => $answer, 'held' => $wasHeld, 'done' => $done, 'token' => $token, 'password' => $password];
}

/** A form of $path as $jar's page shows it, by the value of its action. */
function pru_form(string $site, array &$jar, string $path, string $action): array
{
    return bts_form_fields(bts_request($site, $path, $jar)['body'], 'name="action" value="' . $action . '"');
}

/** Change the password from the browser $jar, on Account or with $admin on Admin → Account; $password is set to the new one. */
function pru_change_password(string $site, array &$jar, bool $admin, string &$password): bool
{
    $path = $admin ? '/admin/user.php' : '/account.php';
    $password = pru_new_password();
    $form = array_merge(pru_form($site, $jar, $path, 'password'), ['current_password' => BTS_OWNER_PASSWORD, 'new_password' => $password, 'confirm_password' => $password]);
    $answer = bts_request($site, $path, $jar, $form);
    if ($admin) {
        return $answer['status'] === 302 && str_contains(bts_request($site, '/admin/user.php', $jar)['body'], 'Password updated.');
    }
    return $answer['status'] === 200 && str_contains($answer['body'], 'Password updated.');
}

/** Sign out every other device from the browser $jar: on Account, or with $admin on Admin → Account. */
function pru_sign_out_others(string $site, array &$jar, bool $admin): bool
{
    $path = $admin ? '/admin/user.php' : '/account.php';
    $answer = bts_request($site, $path, $jar, pru_form($site, $jar, $path, 'sign_out_other_devices'));
    if ($admin) {
        return $answer['status'] === 302 && str_contains(bts_request($site, '/admin/user.php#signed-in-devices', $jar)['body'], 'Every other device is signed out');
    }
    return $answer['status'] === 200 && str_contains($answer['body'], 'Every other device is signed out');
}

/** Whether $jar still opens Account signed in, or with $admin, Admin. */
function pru_signed_in(string $site, array $jar, bool $admin): bool
{
    if ($admin) {
        return bts_request($site, '/admin/index.php', $jar)['status'] === 200;
    }
    $page = bts_request($site, '/account.php', $jar);
    return $page['status'] === 200 && str_contains($page['body'], 'name="action" value="account_details"');
}

/**
 * The checks every case where a remedy met the reset ends with: the reset
 * was held and the remedy was done meanwhile, the reset answers that the
 * link is invalid or expired, the password it was given is not stored, and
 * its link stays stopped.
 */
function pru_after_remedy(string $site, string $label, string $username, array $race): void
{
    bts_check($race['held'] && $race['done'], $label . ': the reset was held before its write while the remedy was made');
    bts_check($race['answer']['status'] === 200 && str_contains($race['answer']['body'], PRU_REFUSED) && !str_contains($race['answer']['body'], PRU_DONE),
        $label . ': the reset answers that the link is invalid or expired (HTTP ' . $race['answer']['status'] . ')');
    bts_check(!pru_password_is($site, $username, $race['password']), $label . ': the password the reset was given is not stored');
    bts_check(!pru_link_works($site, $race['token']), $label . ': the reset link stays stopped');
}

bts_section('A reset that no remedy meets stores its password, held as the other cases are', static function () use ($site, $mail, $hold, $held): void {
    pru_reset($site, $mail);
    $race = pru_race($site, $mail, $hold, $held, 'reader', null);
    bts_check($race['held'] && $race['answer']['status'] === 200 && str_contains($race['answer']['body'], PRU_DONE), 'The reset was held before its write, then answered that the password is updated (HTTP ' . $race['answer']['status'] . ')');
    bts_check(pru_password_is($site, 'reader', $race['password']), 'Its password is stored');
    bts_check(!pru_link_works($site, $race['token']), 'Its link no longer works');
    $signIn = bts_sign_in($site, 'reader', $race['password'], ['path' => '/account.php']);
    bts_check($signIn['response']['status'] === 302, 'The Commenter signs in with it (HTTP ' . $signIn['response']['status'] . ')');
});

bts_section('A Commenter signs out all other devices while a reset of their account is checked', static function () use ($site, $mail, $hold, $held): void {
    pru_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $race = pru_race($site, $mail, $hold, $held, 'reader', static function () use ($site, &$reader): bool {
        return pru_sign_out_others($site, $reader, false);
    });
    pru_after_remedy($site, 'Sign out all other devices on Account', 'reader', $race);
    bts_check(pru_password_is($site, 'reader', BTS_OWNER_PASSWORD), 'Sign out all other devices on Account: the account keeps its password');
    bts_check(pru_signed_in($site, $reader, false), 'Sign out all other devices on Account: the browser that used it stays signed in');
});

bts_section('A Commenter changes their password while a reset of their account is checked', static function () use ($site, $mail, $hold, $held): void {
    pru_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $password = '';
    $race = pru_race($site, $mail, $hold, $held, 'reader', static function () use ($site, &$reader, &$password): bool {
        return pru_change_password($site, $reader, false, $password);
    });
    pru_after_remedy($site, 'Password change on Account', 'reader', $race);
    bts_check($password !== '' && pru_password_is($site, 'reader', $password), 'Password change on Account: the password it set is stored');
    bts_check(pru_signed_in($site, $reader, false), 'Password change on Account: the browser that changed it stays signed in');
});

bts_section('Admin resets a Commenter\'s password in the account editor while a reset of the account by email is checked', static function () use ($site, $mail, $hold, $held, $ids): void {
    pru_reset($site, $mail);
    $admin = bts_login($site);
    $password = '';
    $race = pru_race($site, $mail, $hold, $held, 'reader', static function () use ($site, &$admin, $ids, &$password): bool {
        $password = pru_new_password();
        $form = array_merge(bts_form_fields(bts_request($site, '/admin/user-edit.php?id=' . $ids['reader'], $admin)['body'], 'name="action" value="reset_password"'),
            ['new_password' => $password, 'confirm_password' => $password]);
        $answer = bts_request($site, '/admin/user-edit.php', $admin, $form);
        return $answer['status'] === 302 && str_contains(bts_request($site, '/admin/user-edit.php?id=' . $ids['reader'], $admin)['body'], 'Password reset.');
    });
    pru_after_remedy($site, 'Admin reset', 'reader', $race);
    bts_check($password !== '' && pru_password_is($site, 'reader', $password), 'Admin reset: the password Admin set is stored');
});

bts_section('A Commenter asks for an email change while a reset of their account is checked', static function () use ($site, $mail, $hold, $held): void {
    pru_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $race = pru_race($site, $mail, $hold, $held, 'reader', static function () use ($site, &$reader): bool {
        $form = array_merge(pru_form($site, $reader, '/account.php', 'account_details'), ['email' => 'reader-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
        $answer = bts_request($site, '/account.php', $reader, $form);
        return $answer['status'] === 302 && (string)(bts_row($site, 'users', 'username = ?', ['reader'])['pending_email'] ?? '') === 'reader-new@example.test';
    });
    pru_after_remedy($site, 'Email change asked for', 'reader', $race);
    bts_check(pru_password_is($site, 'reader', BTS_OWNER_PASSWORD), 'Email change asked for: the account keeps its password');
    $row = bts_row($site, 'users', 'username = ?', ['reader']);
    bts_check((string)($row['pending_email'] ?? '') === 'reader-new@example.test' && (string)($row['pending_email_token_hash'] ?? '') !== '', 'Email change asked for: the change still waits for its confirmation');
    bts_check(pru_signed_in($site, $reader, false), 'Email change asked for: the browser that asked stays signed in');
});

bts_section('A new reset link is asked for while a reset with the earlier link is checked', static function () use ($site, $mail, $hold, $held): void {
    pru_reset($site, $mail);
    $newer = '';
    $race = pru_race($site, $mail, $hold, $held, 'reader', static function () use ($site, $mail, &$newer): bool {
        $newer = pru_reset_link($site, $mail, 'reader');
        return $newer !== '';
    });
    pru_after_remedy($site, 'A new reset link', 'reader', $race);
    bts_check(pru_password_is($site, 'reader', BTS_OWNER_PASSWORD), 'A new reset link: the account keeps its password');
    bts_check($newer !== '' && pru_link_works($site, $newer), 'A new reset link: the new link still works');
});

bts_section('Admin deactivates a Commenter while a reset of the account is checked', static function () use ($site, $mail, $hold, $held, $ids): void {
    pru_reset($site, $mail);
    $admin = bts_login($site);
    $race = pru_race($site, $mail, $hold, $held, 'reader', static function () use ($site, &$admin, $ids): bool {
        $page = bts_request($site, '/admin/users.php', $admin);
        $answer = bts_request($site, '/admin/users.php', $admin, ['csrf_token' => bts_token($page['body']), 'action' => 'deactivate', 'user_id' => (string)$ids['reader']]);
        return $answer['status'] === 302 && (string)(bts_row($site, 'users', 'username = ?', ['reader'])['status'] ?? '') === 'inactive';
    });
    pru_after_remedy($site, 'A deactivation', 'reader', $race);
    bts_check((string)(bts_row($site, 'users', 'username = ?', ['reader'])['status'] ?? '') === 'inactive', 'A deactivation: the account stays inactive');
});

bts_section('The owner signs out all other devices on Admin → Account while a reset of the owner\'s account is checked', static function () use ($site, $mail, $hold, $held): void {
    pru_reset($site, $mail);
    $owner = bts_login($site);
    $race = pru_race($site, $mail, $hold, $held, 'owner', static function () use ($site, &$owner): bool {
        return pru_sign_out_others($site, $owner, true);
    });
    pru_after_remedy($site, 'The owner\'s Sign out all other devices', 'owner', $race);
    bts_check(pru_password_is($site, 'owner', BTS_OWNER_PASSWORD), 'The owner\'s Sign out all other devices: the account keeps its password');
    bts_check(pru_signed_in($site, $owner, true), 'The owner\'s Sign out all other devices: the owner\'s browser stays signed in to Admin');
});

bts_section('The owner changes their password on Admin → Account while a reset of the owner\'s account is checked', static function () use ($site, $mail, $hold, $held): void {
    pru_reset($site, $mail);
    $owner = bts_login($site);
    $password = '';
    $race = pru_race($site, $mail, $hold, $held, 'owner', static function () use ($site, &$owner, &$password): bool {
        return pru_change_password($site, $owner, true, $password);
    });
    pru_after_remedy($site, 'The owner\'s password change', 'owner', $race);
    bts_check($password !== '' && pru_password_is($site, 'owner', $password), 'The owner\'s password change: the password it set is stored');
    bts_check(pru_signed_in($site, $owner, true), 'The owner\'s password change: the owner\'s browser stays signed in to Admin');
});

bts_finish('Password reset under way runtime test');
