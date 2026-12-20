<?php
/**
 * A change of an account's status meets a reset or an email change: HTTP
 * regression test (Work 75).
 *
 * A password reset by email, an email change asked for on Account, and the
 * confirmation of an email change each take the account's row by its id
 * first, as a change of its status does, and check the account's status
 * and generation only once they hold it. So when the owner deactivates the
 * account as one of them is sent, the two wait for each other, and both
 * finish: the first to take the row applies, and the second goes on from
 * what the first left. Neither answers that it could not be completed.
 *
 * Each case holds the commenter's row from a database connection of the
 * test, sends the first, waits until it waits for the row, sends the
 * second, waits until it waits too, and lets the row go. Each case runs in
 * each order:
 *
 * - the deactivation first: it applies, and the reset answers that the
 *   link is invalid or expired, the email change that the account could
 *   not be updated, and the confirmation that the link is invalid or
 *   expired. The account is inactive, with its password and email address.
 * - the reset or the email change first: it applies, and the deactivation
 *   applies after it. The account is inactive.
 *
 * BMS_STATUS_CHANGE_MEETS_RESET_TEST_SOURCE optionally selects the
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

$source = rtrim((string)getenv('BMS_STATUS_CHANGE_MEETS_RESET_TEST_SOURCE') ?: dirname(__DIR__), '/');
const SMR_RESET_PASSWORD = 'Reset-Meets-Status-75!';
const SMR_NEW_EMAIL = 'reader-new@example.test';
const SMR_DEACTIVATED = 'Account status changed to inactive.';
const SMR_NOT_DONE = 'The requested account action could not be completed. Please try again.';

$work = bts_temp_dir('status-change-meets-reset');
$mailbox = $work . '/mailbox';
mkdir($mailbox, 0777, true);
$sendmail = $work . '/sendmail';
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($mailbox) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

$site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter'], 'config' => [
    'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test',
]]);
$readerId = (int)(bts_row($site, 'users', 'username = ?', ['reader'])['id'] ?? 0);

/** A site table's name, quoted. */
function smr_table(string $site, string $table): string
{
    return '`' . bts_site($site)['prefix'] . $table . '`';
}

/** Put the commenter back as each case starts from: active, verified, its first password and address, no link, no limit counted, no mail. */
function smr_reset(string $site, string $mailbox): void
{
    bts_pdo()->prepare('UPDATE ' . smr_table($site, 'users') . " SET status = 'active', password_hash = ?, email = 'reader@example.test', email_normalized = 'reader@example.test', email_verified_at = UTC_TIMESTAMP(),"
        . ' pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL WHERE username = ?')
        ->execute([password_hash(BTS_OWNER_PASSWORD, PASSWORD_DEFAULT), 'reader']);
    bts_pdo()->exec('DELETE FROM ' . smr_table($site, 'password_reset_tokens'));
    bts_pdo()->exec('DELETE FROM ' . smr_table($site, 'throttle_hits'));
    foreach (glob($mailbox . '/*.eml') ?: [] as $file) {
        unlink($file);
    }
}

/** The token of the newest link of $kind (reset or confirm_email) mailed to $to, or ''. */
function smr_mailed_token(string $mailbox, string $to, string $kind): string
{
    $token = '';
    $files = glob($mailbox . '/*.eml') ?: [];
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

/** The commenter's row. */
function smr_reader(string $site): array
{
    return bts_row($site, 'users', 'username = ?', ['reader']);
}

/**
 * Send one form without waiting for its answer, as a browser tab does while
 * another is busy.
 *
 * @return resource
 */
function smr_send(string $site, string $path, array $cookies, array $form)
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $body = http_build_query($form);
    $lines = ['POST ' . $path . ' HTTP/1.0', 'Host: ' . $address, 'User-Agent: Bonumark Disposable Site Regression', 'Connection: close',
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)];
    if ($cookies !== []) {
        $lines[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    return $socket;
}

/**
 * The answer to a form smr_send() sent. Its cookies are kept in $cookies.
 *
 * @return array{status:int,body:string}
 */
function smr_answer($socket, array &$cookies): array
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

/** How many connections other than $own wait on a statement that writes or locks the users table. */
function smr_waiting_on_users(string $site, array $own): int
{
    $waiting = 0;
    foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row = array_change_key_case($row, CASE_LOWER);
        $statement = (string)($row['info'] ?? '');
        if (in_array((int)($row['id'] ?? 0), $own, true) || !str_contains($statement, bts_site($site)['prefix'] . 'users')) {
            continue;
        }
        if (stripos(ltrim($statement), 'UPDATE') === 0 || stripos($statement, 'FOR UPDATE') !== false) {
            $waiting++;
        }
    }
    return $waiting;
}

/** Wait until $condition holds, for up to $seconds. */
function smr_wait(callable $condition, float $seconds = 20.0): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ($condition()) {
            return true;
        }
        usleep(5000);
    }
    return $condition();
}

/**
 * The owner deactivates the commenter as $kind is sent: reset (a password
 * reset by email), change (an email change asked for on Account) or
 * confirm (an email change's confirmation link). $statusFirst sends the
 * deactivation first.
 */
function smr_case(string $site, string $mailbox, int $readerId, string $kind, bool $statusFirst): void
{
    smr_reset($site, $mailbox);
    $owner = bts_login($site);
    $accounts = bts_request($site, '/admin/users.php', $owner);
    $statusForm = ['csrf_token' => bts_token($accounts['body']), 'action' => 'set_status', 'user_id' => (string)$readerId, 'status' => 'inactive', 'return_status' => 'all'];

    $browser = [];
    if ($kind === 'reset') {
        $forgot = bts_request($site, '/account.php?action=forgot', $browser);
        bts_request($site, '/account.php', $browser, array_merge(bts_form_fields($forgot['body'], 'name="action" value="forgot_password"'), ['username_or_email' => 'reader']));
        $token = smr_mailed_token($mailbox, 'reader@example.test', 'reset');
        bts_expect($token !== '', 'The reset link is mailed to the commenter');
        $path = '/account.php?action=reset&token=' . rawurlencode($token);
        $page = bts_request($site, $path, $browser);
        $form = array_merge(bts_form_fields($page['body'], 'name="action" value="reset_password"'), ['new_password' => SMR_RESET_PASSWORD, 'confirm_password' => SMR_RESET_PASSWORD]);
    } else {
        $browser = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
        $change = array_merge(bts_form_fields(bts_request($site, '/account.php', $browser)['body'], 'name="action" value="account_details"'), ['email' => SMR_NEW_EMAIL, 'current_password' => BTS_OWNER_PASSWORD]);
        if ($kind === 'change') {
            $path = '/account.php';
            $form = $change;
        } else {
            bts_request($site, '/account.php', $browser, $change);
            $token = smr_mailed_token($mailbox, SMR_NEW_EMAIL, 'confirm_email');
            bts_expect($token !== '', 'The confirmation link is mailed to the new address');
            $path = '/account.php?action=confirm_email&token=' . rawurlencode($token);
        }
    }

    $lock = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $own = [(int)bts_pdo()->query('SELECT CONNECTION_ID()')->fetchColumn(), (int)$lock->query('SELECT CONNECTION_ID()')->fetchColumn()];
    $lock->beginTransaction();
    $lock->prepare('SELECT id FROM ' . smr_table($site, 'users') . ' WHERE id = ? FOR UPDATE')->execute([$readerId]);
    $send = static function (bool $status) use ($site, $owner, $statusForm, $browser, $kind, $path, &$form) {
        if ($status) {
            return smr_send($site, '/admin/users.php', $owner, $statusForm);
        }
        if ($kind === 'confirm') {
            // The link is opened: a GET.
            $address = bts_site($site)['address'];
            $socket = stream_socket_client('tcp://' . $address, $errorNumber, $error, 10);
            if ($socket === false) {
                throw new RuntimeException('Could not connect to the test site: ' . $error);
            }
            fwrite($socket, 'GET ' . $path . " HTTP/1.0\r\nHost: " . $address . "\r\nUser-Agent: Bonumark Disposable Site Regression\r\nConnection: close\r\n"
                . ($browser !== [] ? 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($browser), $browser)) . "\r\n" : '') . "\r\n");
            return $socket;
        }
        return smr_send($site, $path, $browser, $form);
    };
    $firstSocket = $send($statusFirst);
    $firstWaits = smr_wait(static fn(): bool => smr_waiting_on_users($site, $own) >= 1);
    $secondSocket = $send(!$statusFirst);
    $bothWait = smr_wait(static fn(): bool => smr_waiting_on_users($site, $own) >= 2);
    $lock->commit();
    $lock = null;
    $statusAnswer = $statusFirst ? smr_answer($firstSocket, $owner) : null;
    $otherAnswer = smr_answer($statusFirst ? $secondSocket : $firstSocket, $browser);
    if (!$statusFirst) {
        $statusAnswer = smr_answer($secondSocket, $owner);
    }
    bts_check($firstWaits && $bothWait, 'Both waited for the held row');

    $flash = bts_request($site, '/admin/users.php', $owner)['body'];
    bts_check($statusAnswer['status'] === 302 && str_contains($flash, SMR_DEACTIVATED) && !str_contains($flash, SMR_NOT_DONE), 'The deactivation applies (HTTP ' . $statusAnswer['status'] . ')');
    $reader = smr_reader($site);
    bts_check((string)$reader['status'] === 'inactive', 'The account is inactive');
    $applies = !$statusFirst;
    if ($kind === 'reset') {
        $said = $applies ? 'Password updated. You can sign in now.' : 'Password reset link is invalid or expired.';
        bts_check($otherAnswer['status'] === 200 && str_contains($otherAnswer['body'], $said), 'The reset answers "' . $said . '" (HTTP ' . $otherAnswer['status'] . ')');
        bts_check(password_verify($applies ? SMR_RESET_PASSWORD : BTS_OWNER_PASSWORD, (string)$reader['password_hash']), 'The password is ' . ($applies ? 'the reset\'s' : 'the one it had'));
    } elseif ($kind === 'change') {
        if ($applies) {
            bts_check($otherAnswer['status'] === 302, 'The email change is saved (HTTP ' . $otherAnswer['status'] . ')');
            bts_check(smr_mailed_token($mailbox, SMR_NEW_EMAIL, 'confirm_email') !== '', 'Its confirmation link is mailed');
        } else {
            bts_check($otherAnswer['status'] === 200 && str_contains($otherAnswer['body'], 'Your account could not be updated. Sign in again and retry.'), 'The email change answers that the account could not be updated (HTTP ' . $otherAnswer['status'] . ')');
            bts_check(smr_mailed_token($mailbox, SMR_NEW_EMAIL, 'confirm_email') === '', 'No confirmation link is mailed');
        }
        bts_check((string)($reader['pending_email'] ?? '') === '' && (string)($reader['pending_email_token_hash'] ?? '') === '', 'No change waits: the deactivation cancelled it or none was stored');
        bts_check((string)$reader['email'] === 'reader@example.test', 'The address is the one it had');
    } else {
        $said = $applies ? 'Email address confirmed.' : 'Email confirmation link is invalid or expired.';
        $body = $otherAnswer['body'];
        if ($otherAnswer['status'] === 302) {
            $body = bts_request($site, '/account.php', $browser)['body'];
        }
        bts_check(str_contains($body, $said), 'The confirmation answers "' . $said . '" (HTTP ' . $otherAnswer['status'] . ')');
        bts_check((string)$reader['email'] === ($applies ? SMR_NEW_EMAIL : 'reader@example.test'), 'The address is ' . ($applies ? 'the new one' : 'the one it had'));
        bts_check((string)($reader['pending_email'] ?? '') === '', 'No change waits');
    }
}

foreach (['reset' => 'a password reset by email', 'change' => 'an email change asked for on Account', 'confirm' => 'the confirmation of an email change'] as $kind => $label) {
    foreach ([true, false] as $statusFirst) {
        bts_section('The owner deactivates the account as ' . $label . ' is sent, ' . ($statusFirst ? 'the deactivation first' : 'the deactivation second') . ', with the account\'s row held', static function () use ($site, $mailbox, $readerId, $kind, $statusFirst): void {
            smr_case($site, $mailbox, $readerId, $kind, $statusFirst);
        });
    }
}

bts_site_stop($site);
bts_finish('Status change meets reset HTTP regression test');
