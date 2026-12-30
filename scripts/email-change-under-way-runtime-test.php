<?php
/**
 * An email change under way when a remedy lands: HTTP regression test
 * (Work 72).
 *
 * An email change checks the account's current password, then stores the
 * change. A password change, a reset by Admin or by a reset link, or Sign
 * out all other devices that lands in between ends the change too: it is
 * not stored, its answer says the account could not be updated, and no
 * confirmation link or notice is sent. The same holds for removing the
 * address on Account and for the owner changing their own address in the
 * account editor (Admin → Users). A change that no remedy meets is stored
 * as before. A new username is held to the same, and a save that changes
 * something else, or nothing, leaves a username that was changed while it was
 * under way (Work 93).
 *
 * Each case holds the change's request right before its write, or the
 * statement that takes the account's row for it, with a prepend file that wraps the site's database statements, while the test
 * makes the remedy from another browser and waits for its answer; then it
 * lets the request go. So each case runs the same way every time, with no
 * timing.
 *
 * BMS_EMAIL_CHANGE_UNDER_WAY_TEST_SOURCE optionally selects the application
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

$source = rtrim((string)getenv('BMS_EMAIL_CHANGE_UNDER_WAY_TEST_SOURCE') ?: dirname(__DIR__), '/');
const ECU_REFUSED = 'Your account could not be updated. Sign in again and retry.';
// The statements each case holds: the stored change of address on Account,
// from the statement that takes the account's row for it where there is
// one, the removal of the address there, and the account editor's update.
const ECU_STORE_CHANGE = '/^(SELECT status, session_version FROM \S+users WHERE id = :id FOR UPDATE|UPDATE \S+users SET pending_email = :pending_email)/';
// The last three take the account's row first, to know which address the
// sitemap lists: a remedy waits from there on until the change is made.
const ECU_TAKE_ACCOUNT = 'SELECT username, status, profile_visibility FROM \S+users WHERE id = \? FOR UPDATE';
const ECU_REMOVE_ADDRESS = '/^(' . ECU_TAKE_ACCOUNT . "|UPDATE \\S+users SET username = :?username, email = '')/";
const ECU_STORE_USERNAME = '/^(' . ECU_TAKE_ACCOUNT . '|UPDATE \S+users SET username = :?username, updated_at)/';
const ECU_EDITOR_UPDATE = '/^(' . ECU_TAKE_ACCOUNT . '|UPDATE \S+users SET username = :?username, display_name = :display_name, email = :email)/';

$work = bts_temp_dir('email-change-under-way');
$hold = $work . '/hold';
$held = $work . '/held';
$mail = $work . '/mail';
mkdir($mail, 0700);
$sendmail = $work . '/sendmail';
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($mail) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

// The prepend file: while $hold names a statement, a request that runs it
// writes $held and waits there until the test removes $hold.
$prepend = $work . '/hold-before-write.php';
file_put_contents($prepend, str_replace(['ECU_HOLD', 'ECU_HELD'], [var_export($hold, true), var_export($held, true)], <<<'PHP'
    <?php
    // Written by scripts/email-change-under-way-runtime-test.php.
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_file(ECU_HOLD)) {
        $ecuRoot = dirname((string)$_SERVER['SCRIPT_FILENAME']);
        while ($ecuRoot !== dirname($ecuRoot) && !is_file($ecuRoot . '/_bonumark_stream/app/auth.php')) {
            $ecuRoot = dirname($ecuRoot);
        }
        require_once $ecuRoot . '/_bonumark_stream/app/auth.php';
        final class EcuHoldBeforeWrite extends PDOStatement
        {
            protected function __construct()
            {
            }

            public function execute(?array $params = null): bool
            {
                clearstatcache();
                $pattern = is_file(ECU_HOLD) ? trim((string)@file_get_contents(ECU_HOLD)) : '';
                if ($pattern !== '' && preg_match($pattern, $this->queryString) === 1) {
                    file_put_contents(ECU_HELD, (string)getmypid());
                    $until = microtime(true) + 60;
                    while (is_file(ECU_HOLD) && microtime(true) < $until) {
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
        bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [EcuHoldBeforeWrite::class, []]);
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
function ecu_table(string $site, string $table): string
{
    return '`' . bts_site($site)['prefix'] . $table . '`';
}

/**
 * Put the accounts back as each case starts from: active, with the
 * password they were made with, their own addresses, no change waiting, no
 * limit counted and no mail sent.
 */
function ecu_reset(string $site, string $mail): void
{
    $pdo = bts_pdo();
    $hash = password_hash(BTS_OWNER_PASSWORD, PASSWORD_DEFAULT);
    foreach (['owner', 'reader'] as $username) {
        $pdo->prepare('UPDATE ' . ecu_table($site, 'users') . ' SET status = \'active\', password_hash = ?, email = ?, email_normalized = ?, email_verified_at = UTC_TIMESTAMP(),'
            . ' pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL WHERE username = ?')
            ->execute([$hash, $username . '@example.test', $username . '@example.test', $username]);
    }
    $pdo->exec('DELETE FROM ' . ecu_table($site, 'throttle_hits'));
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        unlink($file);
    }
}

/** The mail sent since the case began: each message's recipient and subject. */
function ecu_messages(string $mail): array
{
    $messages = [];
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        $raw = (string)file_get_contents($file);
        preg_match('/^To:\s*(.+)$/mi', $raw, $to);
        preg_match('/^Subject:\s*(.+)$/mi', $raw, $subject);
        $messages[] = [trim((string)($to[1] ?? '')), trim((string)($subject[1] ?? '')), $raw];
    }
    return $messages;
}

/** The messages about a change of email address: a confirmation link or a notice. */
function ecu_email_change_mail(string $mail): array
{
    return array_values(array_filter(ecu_messages($mail), static fn(array $message): bool => preg_match('/email address/i', $message[1]) === 1));
}

/** An account's address and the change waiting for it. */
function ecu_address(string $site, string $username): array
{
    $row = bts_row($site, 'users', 'username = ?', [$username]);
    return ['email' => (string)($row['email'] ?? ''), 'pending' => (string)($row['pending_email'] ?? ''), 'token' => (string)($row['pending_email_token_hash'] ?? '')];
}

/**
 * Send a form without waiting for its answer, as a browser tab does while
 * the test works in another. ecu_answer() reads the answer.
 *
 * @return resource
 */
function ecu_send(string $site, string $path, array $cookies, array $form)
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
 * The answer to a form ecu_send() sent: its status, Location and body.
 *
 * @return array{status:int,location:string,body:string}
 */
function ecu_answer($socket): array
{
    stream_set_timeout($socket, 60);
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $status);
    preg_match('/^Location:\s*(.+)$/mi', $head, $location);
    return ['status' => (int)($status[1] ?? 0), 'location' => trim((string)($location[1] ?? '')), 'body' => $body];
}

/**
 * Send $form to $path from the browser $jar, hold it at the statement
 * $statement matches, make $remedy (a function that returns whether the
 * remedy said it was done) and let the request go. Returns the request's
 * answer, whether it was held, and whether the remedy was done.
 */
function ecu_race(string $site, string $hold, string $held, string $path, array $jar, array $form, string $statement, ?callable $remedy): array
{
    @unlink($held);
    file_put_contents($hold, $statement);
    $socket = ecu_send($site, $path, $jar, $form);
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
    $answer = ecu_answer($socket);
    @unlink($held);
    return ['answer' => $answer, 'held' => $wasHeld, 'done' => $done];
}

/** A form of $path as $jar's page shows it, by the value of its action. */
function ecu_form(string $site, array &$jar, string $path, string $action): array
{
    return bts_form_fields(bts_request($site, $path, $jar)['body'], 'name="action" value="' . $action . '"');
}

/** A new password the policy takes. */
function ecu_new_password(): string
{
    return 'Kept-' . bin2hex(random_bytes(5)) . '-Remedy-72';
}

/** Change the password from the browser $jar, on Account or with $admin on Admin → Account; $password is set to the new one. */
function ecu_change_password(string $site, array &$jar, bool $admin, string &$password = ''): bool
{
    $path = $admin ? '/admin/user.php' : '/account.php';
    $password = ecu_new_password();
    $form = array_merge(ecu_form($site, $jar, $path, 'password'), ['current_password' => BTS_OWNER_PASSWORD, 'new_password' => $password, 'confirm_password' => $password]);
    $answer = bts_request($site, $path, $jar, $form);
    if ($admin) {
        return $answer['status'] === 302 && str_contains(bts_request($site, '/admin/user.php', $jar)['body'], 'Password updated.');
    }
    return $answer['status'] === 200 && str_contains($answer['body'], 'Password updated.');
}

/**
 * Sign the owner in again in the browser $jar, whose sign-in a remedy
 * ended, and return the notices of the page Admin opens with: the answer
 * Admin kept for the request that was refused.
 */
function ecu_admin_notices_after_sign_in(string $site, array &$jar, string $password): array
{
    $page = bts_request($site, '/admin/login.php', $jar);
    $answer = bts_request($site, '/admin/login.php', $jar, ['csrf_token' => bts_token($page['body']), 'username' => 'owner', 'password' => $password]);
    $location = (string)(parse_url($answer['location'], PHP_URL_PATH) ?? '/admin/index.php');
    $query = (string)(parse_url($answer['location'], PHP_URL_QUERY) ?? '');
    $path = substr($location, strlen(bts_site($site)['path'])) . ($query !== '' ? '?' . $query : '');
    $landing = bts_request($site, $answer['status'] === 302 ? $path : '/admin/index.php', $jar)['body'];
    preg_match_all('#<div class="flash notice ([a-z]+)" role="[a-z]+">.*?<p>(.*?)</p></div></div>#s', $landing, $matches, PREG_SET_ORDER);
    return array_map(static fn(array $match): array => [$match[1], trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES, 'UTF-8'))], $matches);
}

/** Sign out every other device from the browser $jar: on Account, or with $admin on Admin → Account. */
function ecu_sign_out_others(string $site, array &$jar, bool $admin): bool
{
    $path = $admin ? '/admin/user.php' : '/account.php';
    $answer = bts_request($site, $path, $jar, ecu_form($site, $jar, $path, 'sign_out_other_devices'));
    if ($admin) {
        return $answer['status'] === 302 && str_contains(bts_request($site, '/admin/user.php#signed-in-devices', $jar)['body'], 'Every other device is signed out');
    }
    return $answer['status'] === 200 && str_contains($answer['body'], 'Every other device is signed out');
}

/** Whether $jar still opens Account signed in, or with $admin, Admin. */
function ecu_signed_in(string $site, array $jar, bool $admin): bool
{
    if ($admin) {
        return bts_request($site, '/admin/index.php', $jar)['status'] === 200;
    }
    $page = bts_request($site, '/account.php', $jar);
    return $page['status'] === 200 && str_contains($page['body'], 'name="action" value="account_details"');
}

/**
 * The checks every case where a remedy met the change ends with: the
 * change was held and the remedy was done meanwhile, nothing was stored
 * or sent, and the account keeps its address.
 */
function ecu_after_remedy(string $site, string $mail, string $label, string $username, array $race, bool $answered): void
{
    bts_check($race['held'] && $race['done'], $label . ': the change was held before its write while the remedy was made');
    bts_check($answered, $label . ': its answer says the account could not be updated (HTTP ' . $race['answer']['status'] . ')');
    bts_check_same(ecu_address($site, $username), ['email' => $username . '@example.test', 'pending' => '', 'token' => ''], $label . ': the account keeps its address, with no change waiting');
    bts_check_same(array_map(static fn(array $message): array => [$message[0], $message[1]], ecu_email_change_mail($mail)), [], $label . ': no confirmation link or notice is sent');
}

bts_section('A change that no remedy meets is stored and sent, held as the other cases are', static function () use ($site, $mail, $hold, $held): void {
    ecu_reset($site, $mail);
    $owner = bts_login($site);
    $form = array_merge(ecu_form($site, $owner, '/admin/user.php', 'account_details'), ['email' => 'owner-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/admin/user.php', $owner, $form, ECU_STORE_CHANGE, null);
    bts_check($race['held'] && $race['answer']['status'] === 302, 'The owner\'s change on Admin → Account was held before its write and answered (HTTP ' . $race['answer']['status'] . ')');
    $address = ecu_address($site, 'owner');
    bts_check($address['email'] === 'owner@example.test' && $address['pending'] === 'owner-new@example.test' && $address['token'] !== '', 'The change waits for its confirmation link');
    $sent = array_map(static fn(array $message): string => $message[0], ecu_email_change_mail($mail));
    sort($sent);
    bts_check_same($sent, ['owner-new@example.test', 'owner@example.test'], 'The link goes to the new address and the notice to the current one');
});

bts_section('The owner changes the password in another browser while their change on Admin → Account is checked', static function () use ($site, $mail, $hold, $held): void {
    ecu_reset($site, $mail);
    $owner = bts_login($site);
    $other = bts_login($site);
    $form = array_merge(ecu_form($site, $owner, '/admin/user.php', 'account_details'), ['email' => 'owner-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $password = '';
    $race = ecu_race($site, $hold, $held, '/admin/user.php', $owner, $form, ECU_STORE_CHANGE, static function () use ($site, &$other, &$password): bool {
        return ecu_change_password($site, $other, true, $password);
    });
    bts_check(!ecu_signed_in($site, $owner, true), 'Password change on Admin → Account: the browser that asked for the change is signed out');
    $notices = ecu_admin_notices_after_sign_in($site, $owner, $password);
    ecu_after_remedy($site, $mail, 'Password change on Admin → Account', 'owner', $race, $race['answer']['status'] === 302 && in_array(['error', ECU_REFUSED], $notices, true));
});

bts_section('Sign out all other devices while the owner\'s change on Admin → Account is checked', static function () use ($site, $mail, $hold, $held): void {
    ecu_reset($site, $mail);
    $owner = bts_login($site);
    $other = bts_login($site);
    $form = array_merge(ecu_form($site, $owner, '/admin/user.php', 'account_details'), ['email' => 'owner-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/admin/user.php', $owner, $form, ECU_STORE_CHANGE, static fn(): bool => ecu_sign_out_others($site, $other, true));
    $notices = ecu_admin_notices_after_sign_in($site, $owner, BTS_OWNER_PASSWORD);
    ecu_after_remedy($site, $mail, 'Sign out all other devices on Admin → Account', 'owner', $race, $race['answer']['status'] === 302 && in_array(['error', ECU_REFUSED], $notices, true));
    bts_check(bts_row($site, 'throttle_hits', "bucket = 'email_change'") === [], 'Sign out all other devices on Admin → Account: the change takes none of the account\'s email changes for the day');
});

bts_section('Admin resets a Commenter\'s password while the Commenter\'s change on Account is checked', static function () use ($site, $mail, $hold, $held, $ids): void {
    ecu_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $admin = bts_login($site);
    $form = array_merge(ecu_form($site, $reader, '/account.php', 'account_details'), ['email' => 'reader-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/account.php', $reader, $form, ECU_STORE_CHANGE, static function () use ($site, &$admin, $ids): bool {
        $password = ecu_new_password();
        $form = array_merge(bts_form_fields(bts_request($site, '/admin/user-edit.php?id=' . $ids['reader'], $admin)['body'], 'name="action" value="reset_password"'),
            ['new_password' => $password, 'confirm_password' => $password]);
        $answer = bts_request($site, '/admin/user-edit.php', $admin, $form);
        return $answer['status'] === 302 && str_contains(bts_request($site, '/admin/user-edit.php?id=' . $ids['reader'], $admin)['body'], 'Password reset.');
    });
    ecu_after_remedy($site, $mail, 'Admin reset', 'reader', $race, $race['answer']['status'] === 200 && str_contains($race['answer']['body'], ECU_REFUSED));
    bts_check(!ecu_signed_in($site, $reader, false), 'Admin reset: the Commenter\'s browser is signed out');
});

bts_section('A reset by email while the Commenter\'s change on Account is checked', static function () use ($site, $mail, $hold, $held): void {
    ecu_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $form = array_merge(ecu_form($site, $reader, '/account.php', 'account_details'), ['email' => 'reader-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    // The reset link is asked for and mailed first; the change is held while it is used.
    $stranger = [];
    $forgot = bts_form_fields(bts_request($site, '/account.php?action=forgot', $stranger)['body'], 'name="action" value="forgot_password"');
    bts_request($site, '/account.php', $stranger, array_merge($forgot, ['username_or_email' => 'reader']));
    $link = '';
    foreach (ecu_messages($mail) as [$to, $subject, $raw]) {
        if ($to === 'reader@example.test' && str_starts_with($subject, 'Reset your') && preg_match('#account\.php\?action=reset&token=([A-Za-z0-9%]+)#', $raw, $match) === 1) {
            $link = rawurldecode($match[1]);
        }
    }
    bts_check($link !== '', 'A reset by email: the reset link is mailed to the Commenter');
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        unlink($file);
    }
    $race = ecu_race($site, $hold, $held, '/account.php', $reader, $form, ECU_STORE_CHANGE, static function () use ($site, $link): bool {
        $browser = [];
        $page = bts_request($site, '/account.php?action=reset&token=' . rawurlencode($link), $browser);
        $password = ecu_new_password();
        $answer = bts_request($site, '/account.php', $browser, array_merge(bts_form_fields($page['body'], 'name="action" value="reset_password"'), ['new_password' => $password, 'confirm_password' => $password]));
        return $answer['status'] === 200 && str_contains($answer['body'], 'Password updated. You can sign in now.');
    });
    ecu_after_remedy($site, $mail, 'A reset by email', 'reader', $race, $race['answer']['status'] === 200 && str_contains($race['answer']['body'], ECU_REFUSED));
});

bts_section('The Commenter changes the password in another browser while their change on Account is checked', static function () use ($site, $mail, $hold, $held): void {
    ecu_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $other = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $form = array_merge(ecu_form($site, $reader, '/account.php', 'account_details'), ['email' => 'reader-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/account.php', $reader, $form, ECU_STORE_CHANGE, static fn(): bool => ecu_change_password($site, $other, false));
    ecu_after_remedy($site, $mail, 'Password change on Account', 'reader', $race, $race['answer']['status'] === 200 && str_contains($race['answer']['body'], ECU_REFUSED));
});

bts_section('Sign out all other devices while the Commenter removes their address on Account', static function () use ($site, $mail, $hold, $held): void {
    ecu_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $other = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $form = array_merge(ecu_form($site, $reader, '/account.php', 'account_details'), ['email' => '', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/account.php', $reader, $form, ECU_REMOVE_ADDRESS, static fn(): bool => ecu_sign_out_others($site, $other, false));
    ecu_after_remedy($site, $mail, 'Sign out all other devices on Account, removing the address', 'reader', $race, $race['answer']['status'] === 200 && str_contains($race['answer']['body'], ECU_REFUSED));
});

bts_section('Sign out all other devices while a new username is checked (Work 93)', static function () use ($site, $mail, $hold, $held): void {
    ecu_reset($site, $mail);
    foreach (['Account' => ['reader', '/account.php', false], 'Admin → Account' => ['owner', '/admin/user.php', true]] as $place => [$username, $path, $admin]) {
        $browser = bts_login($site, $username, BTS_OWNER_PASSWORD, $admin ? [] : ['path' => $path]);
        $other = bts_login($site, $username, BTS_OWNER_PASSWORD, $admin ? [] : ['path' => $path]);
        $form = array_merge(ecu_form($site, $browser, $path, 'account_details'), ['username' => 'renamed', 'current_password' => BTS_OWNER_PASSWORD]);
        $race = ecu_race($site, $hold, $held, $path, $browser, $form, ECU_STORE_USERNAME, static fn(): bool => ecu_sign_out_others($site, $other, $admin));
        bts_check($race['held'] && $race['done'] && bts_row($site, 'users', 'username = ?', ['renamed']) === [] && bts_row($site, 'users', 'username = ?', [$username]) !== [],
            $place . ': held before its write while the other browser signs it out, the change is not stored');
    }
});

bts_section('A username that changes while another save is under way (Work 93)', static function () use ($site, $mail, $hold, $held, $ids): void {
    $rename = static fn(string $from, string $to): bool => bts_pdo()->exec('UPDATE ' . ecu_table($site, 'users') . " SET username = '{$to}' WHERE username = '{$from}'") === 1;
    foreach (['Account' => ['/account.php', 'account_details', 'reader', ECU_STORE_USERNAME], 'Admin → Account' => ['/admin/user.php', 'account_details', 'owner', ECU_STORE_USERNAME], 'the account editor' => ['/admin/user-edit.php?id=' . $ids['owner'], 'update_account', 'owner', ECU_EDITOR_UPDATE]] as $place => [$path, $action, $username, $statement]) {
        ecu_reset($site, $mail);
        $browser = bts_login($site, $username, BTS_OWNER_PASSWORD);
        $form = ecu_form($site, $browser, $path, $action);
        $race = ecu_race($site, $hold, $held, $path, $browser, $form, $statement, static fn(): bool => $rename($username, $username . '-new'));
        bts_check($race['held'] && $race['done'] && $race['answer']['status'] === 302, 'On ' . $place . ', the form as it came was held before its write, and answered (HTTP ' . $race['answer']['status'] . ')');
        bts_check_same((string)(bts_row($site, 'users', 'id = ?', [$ids[$username]])['username'] ?? ''), $username . '-new', 'The name it got from another browser meanwhile stays:');
        $rename($username . '-new', $username);
    }
});

bts_section('The owner deactivates the Commenter and activates the account again while the Commenter\'s change on Account is checked', static function () use ($site, $mail, $hold, $held, $ids): void {
    ecu_reset($site, $mail);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $admin = bts_login($site);
    $form = array_merge(ecu_form($site, $reader, '/account.php', 'account_details'), ['email' => 'reader-new@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/account.php', $reader, $form, ECU_STORE_CHANGE, static function () use ($site, &$admin, $ids): bool {
        $statuses = [];
        foreach (['deactivate', 'approve'] as $action) {
            $page = bts_request($site, '/admin/users.php', $admin);
            $answer = bts_request($site, '/admin/users.php', $admin, ['csrf_token' => bts_token($page['body']), 'action' => $action, 'user_id' => (string)$ids['reader']]);
            $statuses[] = $answer['status'] === 302 ? (string)(bts_row($site, 'users', 'username = ?', ['reader'])['status'] ?? '') : '';
        }
        return $statuses === ['inactive', 'active'];
    });
    ecu_after_remedy($site, $mail, 'Two status changes', 'reader', $race, $race['answer']['status'] === 200 && str_contains($race['answer']['body'], ECU_REFUSED));
});

bts_section('The account editor: a change of the owner\'s own address that no remedy meets is made', static function () use ($site, $mail, $hold, $held, $ids): void {
    ecu_reset($site, $mail);
    $owner = bts_login($site);
    $form = array_merge(ecu_form($site, $owner, '/admin/user-edit.php?id=' . $ids['owner'], 'update_account'), ['email' => 'owner-editor@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/admin/user-edit.php', $owner, $form, ECU_EDITOR_UPDATE, null);
    bts_check($race['held'] && $race['answer']['status'] === 302 && ecu_address($site, 'owner')['email'] === 'owner-editor@example.test', 'The editor\'s change was held before its write, then made (HTTP ' . $race['answer']['status'] . ')');
    bts_check_same(array_map(static fn(array $message): string => $message[0], ecu_email_change_mail($mail)), ['owner@example.test'], 'The address it had is told');
});

bts_section('The account editor: Sign out all other devices while the owner\'s own address change is checked', static function () use ($site, $mail, $hold, $held, $ids): void {
    ecu_reset($site, $mail);
    $owner = bts_login($site);
    $other = bts_login($site);
    $form = array_merge(ecu_form($site, $owner, '/admin/user-edit.php?id=' . $ids['owner'], 'update_account'), ['email' => 'owner-editor@example.test', 'display_name' => 'Owner Renamed', 'current_password' => BTS_OWNER_PASSWORD]);
    $race = ecu_race($site, $hold, $held, '/admin/user-edit.php', $owner, $form, ECU_EDITOR_UPDATE, static fn(): bool => ecu_sign_out_others($site, $other, true));
    $notices = ecu_admin_notices_after_sign_in($site, $owner, BTS_OWNER_PASSWORD);
    ecu_after_remedy($site, $mail, 'The editor, Sign out all other devices', 'owner', $race, $race['answer']['status'] === 302 && in_array(['error', ECU_REFUSED], $notices, true));
    bts_check((string)bts_row($site, 'users', 'username = ?', ['owner'])['display_name'] === 'Owner', 'The editor, Sign out all other devices: nothing else on the form is saved either');
});

bts_section('The account editor: the owner resets their own password in another browser while their own address change is checked', static function () use ($site, $mail, $hold, $held, $ids): void {
    ecu_reset($site, $mail);
    $owner = bts_login($site);
    $other = bts_login($site);
    $form = array_merge(ecu_form($site, $owner, '/admin/user-edit.php?id=' . $ids['owner'], 'update_account'), ['email' => 'owner-editor@example.test', 'current_password' => BTS_OWNER_PASSWORD]);
    $password = '';
    $race = ecu_race($site, $hold, $held, '/admin/user-edit.php', $owner, $form, ECU_EDITOR_UPDATE, static function () use ($site, &$other, $ids, &$password): bool {
        $password = ecu_new_password();
        $form = array_merge(bts_form_fields(bts_request($site, '/admin/user-edit.php?id=' . $ids['owner'], $other)['body'], 'name="action" value="reset_password"'),
            ['new_password' => $password, 'confirm_password' => $password, 'reset_current_password' => BTS_OWNER_PASSWORD]);
        $answer = bts_request($site, '/admin/user-edit.php', $other, $form);
        return $answer['status'] === 302 && str_contains(bts_request($site, '/admin/user-edit.php?id=' . $ids['owner'], $other)['body'], 'Password reset.');
    });
    $notices = ecu_admin_notices_after_sign_in($site, $owner, $password);
    ecu_after_remedy($site, $mail, 'The editor, the owner\'s own reset in Admin', 'owner', $race, $race['answer']['status'] === 302 && in_array(['error', ECU_REFUSED], $notices, true));
});

bts_finish('Email change under way runtime test');
