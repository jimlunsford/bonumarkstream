<?php
/**
 * An email change stops the account's reset links with the change: HTTP
 * regression test (Work 75).
 *
 * An email change asked for on Account stops the account's unused
 * password reset links in the same step that stores the waiting address,
 * before its confirmation and notice are mailed. Its confirmation stops
 * them in the same step that stores the new address. So a reset sent while
 * either is under way stores nothing: it answers that the link is invalid
 * or expired, and the change goes on as usual.
 *
 * - The commenter asks for a new address while the mail is held, and a
 *   reset by email, its form opened before, is sent: it stores nothing.
 *   The change is saved, the commenter stays signed in, and the new
 *   address waits for its link.
 * - The commenter opens the confirmation link, held between storing the
 *   new address and stopping the links, and a reset by email, asked for
 *   while the change waited, is sent: it stores nothing. The new address
 *   is the account's.
 *
 * A reset link is stored, and mailed, only while the account is active and
 * still has the address it goes to (Work 93). A request held between finding
 * the account and storing its link, while the address is confirmed, changed in
 * the account editor or removed, or the account is deactivated, stores and
 * mails nothing. One that comes while a confirmation is under way waits for
 * it, and does the same.
 *
 * The mail is held by a local sendmail, the confirmation by a prepend file
 * that wraps the site's database statements, so each case runs the same
 * way every time, with no timing.
 *
 * BMS_EMAIL_CHANGE_STOPS_RESET_LINKS_TEST_SOURCE optionally selects the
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

$source = rtrim((string)getenv('BMS_EMAIL_CHANGE_STOPS_RESET_LINKS_TEST_SOURCE') ?: dirname(__DIR__), '/');
const ESR_NEW_EMAIL = 'reader-new@example.test';
const ESR_RESET_PASSWORD = 'Reset-During-Change-75!';
const ESR_REFUSED = 'Password reset link is invalid or expired.';

$work = bts_temp_dir('email-change-stops-reset-links');
$mail = $work . '/mail';
mkdir($mail, 0700);
$mailHold = $work . '/mail-hold';
$mailHeld = $work . '/mail-held';
$hold = $work . '/hold';
$held = $work . '/held';
// The local sendmail: while $mailHold exists, it writes $mailHeld and waits
// until the test removes $mailHold, then keeps the message.
$sendmail = $work . '/sendmail';
file_put_contents($sendmail, "#!/bin/sh\nif [ -f " . escapeshellarg($mailHold) . " ]; then\n  : > " . escapeshellarg($mailHeld) . "\n  i=0\n  while [ -f " . escapeshellarg($mailHold) . " ] && [ \$i -lt 3000 ]; do sleep 0.02; i=\$((i+1)); done\nfi\n"
    . "cat > " . escapeshellarg($mail) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

// The prepend file: a request whose X-Bonumark-Test-Hold header says
// "links", while $hold exists, writes $held and waits there, right before
// the statement that stops the account's reset links, until the test
// removes $hold. One whose header says "store" waits before the statement
// that stores a reset link.
$prepend = $work . '/hold-before-links.php';
file_put_contents($prepend, str_replace(['ESR_HOLD', 'ESR_HELD'], [var_export($hold, true), var_export($held, true)], <<<'PHP'
    <?php
    // Written by scripts/email-change-stops-reset-links-runtime-test.php.
    if (in_array((string)($_SERVER['HTTP_X_BONUMARK_TEST_HOLD'] ?? ''), ['links', 'store'], true)) {
        $esrRoot = dirname((string)$_SERVER['SCRIPT_FILENAME']);
        while ($esrRoot !== dirname($esrRoot) && !is_file($esrRoot . '/_bonumark_stream/app/auth.php')) {
            $esrRoot = dirname($esrRoot);
        }
        require_once $esrRoot . '/_bonumark_stream/app/auth.php';
        final class EsrHoldBeforeLinks extends PDOStatement
        {
            private static bool $done = false;

            protected function __construct()
            {
            }

            public function execute(?array $params = null): bool
            {
                if (!self::$done && preg_match($_SERVER['HTTP_X_BONUMARK_TEST_HOLD'] === 'store' ? '/^INSERT INTO \S+password_reset_tokens /' : '/^UPDATE \S+password_reset_tokens SET used_at = NOW\(\) WHERE user_id = :user_id AND used_at IS NULL$/', $this->queryString) === 1) {
                    self::$done = true;
                    clearstatcache();
                    if (is_file(ESR_HOLD)) {
                        file_put_contents(ESR_HELD, (string)getmypid());
                        $until = microtime(true) + 60;
                        while (is_file(ESR_HOLD) && microtime(true) < $until) {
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
        bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [EsrHoldBeforeLinks::class, []]);
    }
    PHP));

$site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter'], 'php_ini' => ['auto_prepend_file=' . $prepend], 'config' => [
    'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test',
]]);

/** A site table's name, quoted. */
function esr_table(string $site, string $table): string
{
    return '`' . bts_site($site)['prefix'] . $table . '`';
}

/** Put the commenter back: active, verified, its first password and address, no change waiting, no link, no limit counted, no mail. */
function esr_reset(string $site, string $mail): void
{
    bts_pdo()->prepare('UPDATE ' . esr_table($site, 'users') . " SET status = 'active', password_hash = ?, email = 'reader@example.test', email_normalized = 'reader@example.test', email_verified_at = UTC_TIMESTAMP(),"
        . ' pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL WHERE username = ?')
        ->execute([password_hash(BTS_OWNER_PASSWORD, PASSWORD_DEFAULT), 'reader']);
    bts_pdo()->exec('DELETE FROM ' . esr_table($site, 'password_reset_tokens'));
    bts_pdo()->exec('DELETE FROM ' . esr_table($site, 'throttle_hits'));
    foreach (glob($mail . '/*.eml') ?: [] as $file) {
        unlink($file);
    }
}

/** The token of the newest link of $kind (reset or confirm_email) mailed to $to, or ''. */
function esr_mailed_token(string $mail, string $to, string $kind): string
{
    $token = '';
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    foreach ($files as $file) {
        $raw = (string)file_get_contents($file);
        if (preg_match('/^To:\s*(.+)$/mi', $raw, $match) === 1 && trim($match[1]) === $to
            && preg_match('#account\.php\?action=' . $kind . '&token=([A-Za-z0-9%]+)#', $raw, $link) === 1) {
            $token = rawurldecode($link[1]);
        }
    }
    return $token;
}

/** Ask for a reset link for the commenter and open it: the reset's address and its form, ready to send. */
function esr_reset_form(string $site, string $mail, array &$visitor): array
{
    $forgot = bts_request($site, '/account.php?action=forgot', $visitor);
    bts_request($site, '/account.php', $visitor, array_merge(bts_form_fields($forgot['body'], 'name="action" value="forgot_password"'), ['username_or_email' => 'reader']));
    $token = esr_mailed_token($mail, 'reader@example.test', 'reset');
    bts_expect($token !== '', 'A reset link is mailed to the commenter\'s current address');
    $path = '/account.php?action=reset&token=' . rawurlencode($token);
    $form = bts_form_fields(bts_request($site, $path, $visitor)['body'], 'name="action" value="reset_password"');
    return [$path, array_merge($form, ['new_password' => ESR_RESET_PASSWORD, 'confirm_password' => ESR_RESET_PASSWORD])];
}

/**
 * Send one request without waiting for its answer, as a browser tab does
 * while another is busy.
 *
 * @return resource
 */
function esr_send(string $site, string $path, array $cookies, ?array $form, array $headers = [])
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $body = $form === null ? '' : http_build_query($form);
    $lines = [($form === null ? 'GET ' : 'POST ') . $path . ' HTTP/1.0', 'Host: ' . $address, 'User-Agent: Bonumark Disposable Site Regression', 'Connection: close'];
    if ($cookies !== []) {
        $lines[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    if ($form !== null) {
        $lines[] = 'Content-Type: application/x-www-form-urlencoded';
        $lines[] = 'Content-Length: ' . strlen($body);
    }
    fwrite($socket, implode("\r\n", array_merge($lines, $headers)) . "\r\n\r\n" . $body);
    return $socket;
}

/**
 * The answer to a request esr_send() sent. Its cookies are kept in $cookies.
 *
 * @return array{status:int,body:string}
 */
function esr_answer($socket, array &$cookies): array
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
function esr_wait(callable $condition, float $seconds = 20.0): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        clearstatcache();
        if ($condition()) {
            return true;
        }
        usleep(5000);
    }
    clearstatcache();
    return $condition();
}

/** Whether a connection other than $own waits on a statement that locks or writes the users table. */
function esr_waiting_on_users(string $site, int $own): bool
{
    foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row = array_change_key_case($row, CASE_LOWER);
        $statement = (string)($row['info'] ?? '');
        if ((int)($row['id'] ?? 0) !== $own && str_contains($statement, bts_site($site)['prefix'] . 'users')
            && (stripos(ltrim($statement), 'UPDATE') === 0 || stripos($statement, 'FOR UPDATE') !== false || stripos($statement, 'LOCK IN SHARE MODE') !== false)) {
            return true;
        }
    }
    return false;
}

/** Whether $socket has an answer to read. */
function esr_answered($socket): bool
{
    $read = [$socket];
    $write = null;
    $except = null;
    return stream_select($read, $write, $except, 0) > 0;
}

bts_section('A reset sent while an email change\'s mail goes out stores nothing', static function () use ($site, $mail, $mailHold, $mailHeld): void {
    esr_reset($site, $mail);
    $visitor = [];
    [$resetPath, $resetForm] = esr_reset_form($site, $mail, $visitor);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $change = array_merge(bts_form_fields(bts_request($site, '/account.php', $reader)['body'], 'name="action" value="account_details"'), ['email' => ESR_NEW_EMAIL, 'current_password' => BTS_OWNER_PASSWORD]);

    @unlink($mailHeld);
    file_put_contents($mailHold, '');
    $changeSocket = esr_send($site, '/account.php', $reader, $change);
    $mailWaits = esr_wait(static fn(): bool => is_file($mailHeld));
    $reset = bts_request($site, $resetPath, $visitor, $resetForm);
    unlink($mailHold);
    $changeAnswer = esr_answer($changeSocket, $reader);
    bts_check($mailWaits, 'The change\'s mail was held while the reset was sent');

    bts_check($reset['status'] === 200 && str_contains($reset['body'], ESR_REFUSED), 'The reset answers "' . ESR_REFUSED . '" (HTTP ' . $reset['status'] . ')');
    $account = bts_row($site, 'users', 'username = ?', ['reader']);
    bts_check(password_verify(BTS_OWNER_PASSWORD, (string)$account['password_hash']), 'The reset stored no password');
    bts_check($changeAnswer['status'] === 302, 'The change is saved (HTTP ' . $changeAnswer['status'] . ')');
    $page = bts_request($site, '/account.php', $reader)['body'];
    bts_check(str_contains($page, 'Open the link sent to ' . ESR_NEW_EMAIL), 'The next page says to open the link sent to the new address');
    bts_check(str_contains($page, 'value="sign_out_other_devices"'), 'The commenter stays signed in');
    bts_check((string)($account['pending_email'] ?? '') === ESR_NEW_EMAIL && (string)$account['email'] === 'reader@example.test', 'The new address waits for its link, and the account keeps its address');
    bts_check(esr_mailed_token($mail, ESR_NEW_EMAIL, 'confirm_email') !== '', 'The confirmation link is mailed to the new address');
});

bts_section('A reset sent while an email change is confirmed stores nothing', static function () use ($site, $mail, $hold, $held): void {
    esr_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $change = array_merge(bts_form_fields(bts_request($site, '/account.php', $reader)['body'], 'name="action" value="account_details"'), ['email' => ESR_NEW_EMAIL, 'current_password' => BTS_OWNER_PASSWORD]);
    bts_request($site, '/account.php', $reader, $change);
    $confirm = esr_mailed_token($mail, ESR_NEW_EMAIL, 'confirm_email');
    bts_expect($confirm !== '', 'The confirmation link is mailed to the new address');
    // A reset link asked for while the change waits works until it is
    // confirmed.
    $visitor = [];
    [$resetPath, $resetForm] = esr_reset_form($site, $mail, $visitor);

    $own = (int)bts_pdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
    @unlink($held);
    file_put_contents($hold, '');
    $confirmSocket = esr_send($site, '/account.php?action=confirm_email&token=' . rawurlencode($confirm), $reader, null, ['X-Bonumark-Test-Hold: links']);
    $confirmWaits = esr_wait(static fn(): bool => is_file($held));
    $resetSocket = esr_send($site, $resetPath, $visitor, $resetForm);
    // The reset either waits for the account's row, or has its answer.
    $resetWent = esr_wait(static fn(): bool => esr_waiting_on_users($site, $own) || esr_answered($resetSocket));
    unlink($hold);
    $confirmAnswer = esr_answer($confirmSocket, $reader);
    $reset = esr_answer($resetSocket, $visitor);
    @unlink($held);
    bts_check($confirmWaits && $resetWent, 'The confirmation was held after storing the new address while the reset was sent');

    bts_check($reset['status'] === 200 && str_contains($reset['body'], ESR_REFUSED), 'The reset answers "' . ESR_REFUSED . '" (HTTP ' . $reset['status'] . ')');
    $account = bts_row($site, 'users', 'username = ?', ['reader']);
    bts_check(password_verify(BTS_OWNER_PASSWORD, (string)$account['password_hash']), 'The reset stored no password');
    bts_check($confirmAnswer['status'] === 200 && str_contains($confirmAnswer['body'], 'Email address confirmed.'), 'The confirmation answers "Email address confirmed." (HTTP ' . $confirmAnswer['status'] . ')');
    bts_check((string)$account['email'] === ESR_NEW_EMAIL && (string)($account['pending_email'] ?? '') === '', 'The new address is the account\'s');
    bts_check(str_contains(bts_request($site, '/account.php', $reader)['body'], 'value="sign_out_other_devices"'), 'The commenter stays signed in');
});

/** The commenter's reset links that still work, and to whom one was mailed. */
function esr_links(string $site, string $mail): array
{
    $live = (int)bts_pdo()->query('SELECT COUNT(*) FROM ' . esr_table($site, 'password_reset_tokens') . ' WHERE used_at IS NULL AND expires_at >= NOW()')->fetchColumn();
    return [$live, array_values(array_filter(['reader@example.test', ESR_NEW_EMAIL], static fn(string $to): bool => esr_mailed_token($mail, $to, 'reset') !== ''))];
}

bts_section('A reset link asked for as the account changes is neither stored nor mailed', static function () use ($site, $mail, $hold, $held): void {
    $reader = (int)bts_row($site, 'users', 'username = ?', ['reader'])['id'];
    $ask = static function (array $headers) use ($site): array {
        $visitor = [];
        $form = bts_form_fields(bts_request($site, '/account.php?action=forgot', $visitor)['body'], 'name="action" value="forgot_password"');
        return [esr_send($site, '/account.php', $visitor, array_merge($form, ['username_or_email' => 'reader']), $headers), $visitor];
    };
    $usual = 'If an account matches that information, a password reset email has been sent.';
    $changes = [
        'its new address is confirmed' => static function () use ($site, $mail): bool {
            $jar = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
            $form = bts_form_fields(bts_request($site, '/account.php', $jar)['body'], 'name="action" value="account_details"');
            bts_request($site, '/account.php', $jar, array_merge($form, ['email' => ESR_NEW_EMAIL, 'current_password' => BTS_OWNER_PASSWORD]));
            return str_contains(bts_request($site, '/account.php?action=confirm_email&token=' . rawurlencode(esr_mailed_token($mail, ESR_NEW_EMAIL, 'confirm_email')), $jar)['body'], 'Email address confirmed.');
        },
        'the owner gives it another address' => static function () use ($site, $reader): bool {
            $owner = bts_login($site);
            $form = bts_form_fields(bts_request($site, '/admin/user-edit.php?id=' . $reader, $owner)['body'], 'value="update_account"');
            return bts_request($site, '/admin/user-edit.php?id=' . $reader, $owner, array_merge($form, ['email' => ESR_NEW_EMAIL]))['status'] === 302;
        },
        'it removes its address' => static function () use ($site): bool {
            $jar = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
            $form = bts_form_fields(bts_request($site, '/account.php', $jar)['body'], 'name="action" value="account_details"');
            return bts_request($site, '/account.php', $jar, array_merge($form, ['email' => '', 'current_password' => BTS_OWNER_PASSWORD]))['status'] === 302;
        },
        'the owner deactivates it' => static function () use ($site, $reader): bool {
            $owner = bts_login($site);
            $page = bts_request($site, '/admin/users.php', $owner);
            return bts_request($site, '/admin/users.php', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'deactivate', 'user_id' => (string)$reader])['status'] === 302;
        },
        '' => static fn(): bool => true,
    ];
    foreach ($changes as $what => $change) {
        esr_reset($site, $mail);
        @unlink($held);
        file_put_contents($hold, '');
        [$socket, $visitor] = $ask(['X-Bonumark-Test-Hold: store']);
        $wasHeld = esr_wait(static fn(): bool => is_file($held));
        $changed = $change();
        unlink($hold);
        $answer = esr_answer($socket, $visitor);
        $label = $what === '' ? 'Held the same way with no change' : 'Asked for just before ' . $what;
        bts_check($wasHeld && $changed && $answer['status'] === 200 && str_contains($answer['body'], $usual), $label . ', the request answers as always');
        bts_check_same(esr_links($site, $mail), $what === '' ? [1, ['reader@example.test']] : [0, []], $label . ': the links that work, and where one was mailed');
    }

    // The confirmation has stored the new address, and isn't finished yet.
    esr_reset($site, $mail);
    $jar = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $form = bts_form_fields(bts_request($site, '/account.php', $jar)['body'], 'name="action" value="account_details"');
    bts_request($site, '/account.php', $jar, array_merge($form, ['email' => ESR_NEW_EMAIL, 'current_password' => BTS_OWNER_PASSWORD]));
    $own = (int)bts_pdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
    @unlink($held);
    file_put_contents($hold, '');
    $confirm = esr_send($site, '/account.php?action=confirm_email&token=' . rawurlencode(esr_mailed_token($mail, ESR_NEW_EMAIL, 'confirm_email')), $jar, null, ['X-Bonumark-Test-Hold: links']);
    $wasHeld = esr_wait(static fn(): bool => is_file($held));
    [$socket, $visitor] = $ask([]);
    $went = esr_wait(static fn(): bool => esr_waiting_on_users($site, $own) || esr_answered($socket));
    unlink($hold);
    $confirmed = esr_answer($confirm, $jar);
    $answer = esr_answer($socket, $visitor);
    bts_check($wasHeld && $went && str_contains($confirmed['body'], 'Email address confirmed.') && str_contains($answer['body'], $usual), 'Asked for while the confirmation is under way, the request answers as always');
    bts_check_same(esr_links($site, $mail), [0, []], 'Asked for while the confirmation is under way: the links that work, and where one was mailed');
});

bts_section('Without an email change, a reset by email stores its password', static function () use ($site, $mail): void {
    esr_reset($site, $mail);
    $visitor = [];
    [$resetPath, $resetForm] = esr_reset_form($site, $mail, $visitor);
    $reset = bts_request($site, $resetPath, $visitor, $resetForm);
    bts_check($reset['status'] === 200 && str_contains($reset['body'], 'Password updated. You can sign in now.'), 'The reset answers that the password is updated (HTTP ' . $reset['status'] . ')');
    bts_check(password_verify(ESR_RESET_PASSWORD, (string)bts_row($site, 'users', 'username = ?', ['reader'])['password_hash']), 'The reset\'s password is stored');
});

bts_site_stop($site);
bts_finish('Email change stops reset links HTTP regression test');
