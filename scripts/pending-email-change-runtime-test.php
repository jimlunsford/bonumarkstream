<?php
/**
 * Pending email changes: HTTP regression test (Work 71).
 *
 * On a disposable install with mail captured by a fake Sendmail program:
 *
 * - A change of email address that waits for its confirmation link is
 *   cancelled by every remedy: a password change on Account or in Admin →
 *   Account, the owner's own reset in the account editor, Sign out all
 *   other devices on Account or in Admin → Account, an Admin reset, and a
 *   reset by email. Its link then changes nothing.
 * - Every change of an account's status, from Accounts or from the account
 *   editor, cancels it and stops the account's unused password reset links,
 *   so neither works once the account is active again.
 * - Account and Admin → Account offer Cancel email change while a change
 *   waits, and the account editor shows the change.
 * - The account's current address is told when a change is asked for and
 *   when it is applied, when the address is removed on Account, and when
 *   the owner changes the owner's own address in the account editor. The
 *   notice says when, and what to do if it was not them, and never names the
 *   new address. A notice that cannot be sent is written to the error log,
 *   and the change still goes through.
 *
 * BMS_PENDING_EMAIL_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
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

$source = rtrim((string)getenv('BMS_PENDING_EMAIL_TEST_SOURCE') ?: dirname(__DIR__), '/');

const PEC_PASSWORD = 'Pending-Email-Passphrase-71';
const PEC_EXPIRED = 'Email confirmation link is invalid or expired.';
const PEC_SITE = 'Pending Fixture';

// A fake Sendmail program captures every message as a file. While the file
// "refuse" names an address, a message to that address fails instead.
$mail = bts_temp_dir('mail');
$sendmail = $mail . '/capture-sendmail';
$refuse = $mail . '/refuse';
file_put_contents($sendmail, "#!/bin/sh\nif [ -f " . escapeshellarg($refuse) . " ] && [ \"\$2\" = \"\$(cat " . escapeshellarg($refuse) . ")\" ]; then\n  cat > /dev/null\n  echo 'Mailbox unavailable.' >&2\n  exit 75\nfi\n"
    . "n=\$(date +%s%N)\ncat > " . escapeshellarg($mail) . "/message-\$n.eml\nexit 0\n");
chmod($sendmail, 0700);

/** Each message captured so far, oldest first: its recipient, subject and text. */
function pec_mail(): array
{
    global $mail;
    clearstatcache();
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    $messages = [];
    foreach ($files as $file) {
        $raw = (string)file_get_contents($file);
        $messages[] = [
            'to' => preg_match('/^To:\s*(.+)$/mi', $raw, $match) === 1 ? trim($match[1]) : '',
            'subject' => preg_match('/^Subject:\s*(.+)$/mi', $raw, $match) === 1 ? trim($match[1]) : '',
            'text' => stripos($raw, 'Content-Transfer-Encoding: quoted-printable') !== false ? quoted_printable_decode($raw) : $raw,
        ];
    }
    return $messages;
}

/** The messages captured after the first $before. */
function pec_mail_since(int $before): array
{
    return array_slice(pec_mail(), $before);
}

/** The messages after the first $before that went to $address. */
function pec_mail_to(int $before, string $address): array
{
    return array_values(array_filter(pec_mail_since($before), static fn(array $message): bool => $message['to'] === $address));
}

/** The token of the newest link for $action in the messages after the first $before, or ''. */
function pec_link(int $before, string $action): string
{
    $token = '';
    foreach (pec_mail_since($before) as $message) {
        if (preg_match('#/account\.php\?action=' . preg_quote($action, '#') . '&token=([a-f0-9]{64})#', $message['text'], $match) === 1) {
            $token = $match[1];
        }
    }
    return $token;
}

/** A visitor of its own: a cookie jar and the network its requests come from, behind the listed proxy. */
function pec_visitor(): array
{
    static $visitor = 0;
    $visitor++;
    return ['jar' => [], 'options' => ['headers' => ['X-Forwarded-For: 2001:db8:71:' . dechex(0x100 + $visitor) . '::1']]];
}

/** Sign $username in as a new visitor, on the account page or in Admin. */
function pec_signed_in(string $site, string $username, string $password, string $path = '/account.php'): array
{
    $visitor = pec_visitor();
    $visitor['jar'] = bts_login($site, $username, $password, ['path' => $path, 'request' => $visitor['options']]);
    return $visitor;
}

/** One request as $visitor; a redirect after a form is followed to its page. */
function pec_request(string $site, array &$visitor, string $path, ?array $form = null): array
{
    $response = bts_request($site, $path, $visitor['jar'], $form, $visitor['options']);
    if ($form !== null && $response['status'] === 302) {
        $location = (string)parse_url(bts_header($response, 'Location'), PHP_URL_PATH);
        $query = (string)parse_url(bts_header($response, 'Location'), PHP_URL_QUERY);
        $response = bts_request($site, ($location !== '' ? $location : $path) . ($query !== '' ? '?' . $query : ''), $visitor['jar'], null, $visitor['options']);
    }
    return $response;
}

/** Post the form of $page that holds $marker, with $fields over its own. */
function pec_post(string $site, array &$visitor, string $path, string $marker, array $fields = []): array
{
    $page = pec_request($site, $visitor, $path);
    return pec_request($site, $visitor, $path, array_merge(bts_form_fields($page['body'], $marker), $fields));
}

/** The text of a page in one line. */
function pec_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Add an active commenter with the test's password; returns its id. */
function pec_commenter(string $site, string $username): int
{
    return (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['username'] . '@example.test', password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['username' => $username, 'password' => PEC_PASSWORD]);
}

/** The account row of $username. */
function pec_user(string $site, string $username): array
{
    return bts_row($site, 'users', 'username = ?', [$username]);
}

/** Removes every rate limit hit, so a section starts with no limit reached. */
function pec_clear(string $site): void
{
    bts_run($site, '$pdo->exec(\'DELETE FROM `\' . $prefix . \'throttle_hits`\'); bts_out(true);');
}

/**
 * Ask, signed in as $username, to change the address to $email: on the
 * account page, or in Admin → Account with $admin. Returns the token of the
 * confirmation link sent to $email, or ''.
 */
function pec_ask(string $site, string $username, string $password, string $email, bool $admin = false): string
{
    $before = count(pec_mail());
    $visitor = pec_signed_in($site, $username, $password, $admin ? '/admin/login.php' : '/account.php');
    pec_post($site, $visitor, $admin ? '/admin/user.php' : '/account.php', 'value="account_details"', ['email' => $email, 'current_password' => $password]);
    return pec_mail_to($before, $email) !== [] ? pec_link($before, 'confirm_email') : '';
}

/** Open a confirmation link signed out; returns the page's text. */
function pec_confirm(string $site, string $token): string
{
    $visitor = pec_visitor();
    return pec_text(pec_request($site, $visitor, '/account.php?action=confirm_email&token=' . $token)['body']);
}

/** True when the confirmation link $token moves $username to $email. */
function pec_moves(string $site, string $token, string $username, string $email): bool
{
    if ($token === '') {
        return false;
    }
    pec_confirm($site, $token);
    return (string)(pec_user($site, $username)['email'] ?? '') === $email;
}

/** Ask for a password reset link for $username signed out; returns its token, or ''. */
function pec_reset_link(string $site, string $username): string
{
    $before = count(pec_mail());
    $visitor = pec_visitor();
    pec_post($site, $visitor, '/account.php?action=forgot', 'value="forgot_password"', ['username_or_email' => $username]);
    return pec_link($before, 'reset');
}

/** Use the reset link $token to set $password; true when it set it for $username. */
function pec_reset(string $site, string $token, string $username, string $password): bool
{
    if ($token === '') {
        return false;
    }
    $visitor = pec_visitor();
    $page = pec_request($site, $visitor, '/account.php?action=reset&token=' . $token);
    if (!str_contains($page['body'], 'name="new_password"')) {
        return false;
    }
    $before = (string)(pec_user($site, $username)['password_hash'] ?? '');
    pec_request($site, $visitor, '/account.php', array_merge(bts_form_fields($page['body'], 'value="reset_password"'), ['new_password' => $password, 'confirm_password' => $password]));
    return (string)(pec_user($site, $username)['password_hash'] ?? '') !== $before;
}

/**
 * Check that a change of $username's address to $email, asked for before
 * $remedy ran, is cancelled: nothing waits, its link changes nothing, and
 * the account keeps its address.
 */
function pec_cancelled(string $site, string $username, string $token, string $email, string $remedy): void
{
    $row = pec_user($site, $username);
    $address = (string)($row['email'] ?? '');
    bts_check($token !== '' && (string)($row['pending_email'] ?? '') === '' && (string)($row['pending_email_token_hash'] ?? '') === '', $remedy . ' cancels the email change waiting for confirmation');
    $answer = $token !== '' ? pec_confirm($site, $token) : '';
    bts_check($token !== '' && str_contains($answer, PEC_EXPIRED) && (string)(pec_user($site, $username)['email'] ?? '') === $address && $address !== $email,
        'After ' . lcfirst($remedy) . ', the change\'s link says "' . PEC_EXPIRED . '" and the account keeps its address');
}

/** The error log's text written since $offset bytes. */
function pec_log_since(string $site, int $offset): string
{
    $log = bts_site($site)['root'] . '/http.log';
    clearstatcache(true, $log);
    return substr((string)@file_get_contents($log), $offset);
}

/** The error log's size now. */
function pec_log_size(string $site): int
{
    $log = bts_site($site)['root'] . '/http.log';
    clearstatcache(true, $log);
    return (int)@filesize($log);
}

$site = bts_site_start(['source' => $source, 'config' => [
    'site_name' => PEC_SITE,
    'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Pending Fixture',
    'trusted_proxies' => ['127.0.0.1'],
]]);
$ownerId = (int)(pec_user($site, 'owner')['id'] ?? 0);
$GLOBALS['pec_owner_password'] = BTS_OWNER_PASSWORD;

/** The owner signed in to Admin as a new visitor. */
function pec_owner(string $site): array
{
    return pec_signed_in($site, 'owner', (string)$GLOBALS['pec_owner_password'], '/admin/login.php');
}

bts_section('Every remedy cancels an email change waiting for confirmation', static function () use ($site, $ownerId): void {
    pec_clear($site);

    // A password change on Account, by a Commenter.
    pec_commenter($site, 'changer');
    $token = pec_ask($site, 'changer', PEC_PASSWORD, 'changer-new@example.test');
    $visitor = pec_signed_in($site, 'changer', PEC_PASSWORD);
    $page = pec_post($site, $visitor, '/account.php', 'value="password"', ['current_password' => PEC_PASSWORD, 'new_password' => 'Changer-New-Passphrase-71', 'confirm_password' => 'Changer-New-Passphrase-71']);
    bts_check(str_contains($page['body'], 'Password updated.') && !str_contains(pec_text($page['body']), 'Waiting for confirmation'), 'The Commenter changes the password on Account, and the page no longer shows a change waiting');
    pec_cancelled($site, 'changer', $token, 'changer-new@example.test', 'A password change on Account');

    // A password change in Admin → Account, by the owner.
    $token = pec_ask($site, 'owner', (string)$GLOBALS['pec_owner_password'], 'owner-first@example.test', true);
    $visitor = pec_owner($site);
    $page = pec_post($site, $visitor, '/admin/user.php', 'value="password"', ['current_password' => $GLOBALS['pec_owner_password'], 'new_password' => 'Owner-Second-Passphrase-71', 'confirm_password' => 'Owner-Second-Passphrase-71']);
    $GLOBALS['pec_owner_password'] = 'Owner-Second-Passphrase-71';
    bts_check(str_contains($page['body'], 'Password updated.') && !str_contains(pec_text($page['body']), 'Waiting for confirmation'), 'The owner changes the password in Admin → Account, and the page no longer shows a change waiting');
    pec_cancelled($site, 'owner', $token, 'owner-first@example.test', 'A password change in Admin → Account');

    // The owner's own reset in the account editor.
    $token = pec_ask($site, 'owner', (string)$GLOBALS['pec_owner_password'], 'owner-second@example.test', true);
    $visitor = pec_owner($site);
    $page = pec_post($site, $visitor, '/admin/user-edit.php?id=' . $ownerId, 'value="reset_password"', ['new_password' => 'Owner-Third-Passphrase-71', 'confirm_password' => 'Owner-Third-Passphrase-71', 'reset_current_password' => $GLOBALS['pec_owner_password']]);
    $GLOBALS['pec_owner_password'] = 'Owner-Third-Passphrase-71';
    bts_check(str_contains($page['body'], 'Password reset.'), 'The owner resets the owner\'s own password in the account editor');
    pec_cancelled($site, 'owner', $token, 'owner-second@example.test', 'The owner\'s own reset in the account editor');

    // Sign out all other devices on Account, by a Commenter.
    pec_commenter($site, 'leaver');
    $token = pec_ask($site, 'leaver', PEC_PASSWORD, 'leaver-new@example.test');
    $visitor = pec_signed_in($site, 'leaver', PEC_PASSWORD);
    $page = pec_post($site, $visitor, '/account.php', 'value="sign_out_other_devices"');
    bts_check(str_contains($page['body'], 'Every other device is signed out') && !str_contains(pec_text($page['body']), 'Waiting for confirmation'), 'The Commenter signs out all other devices on Account, and the page no longer shows a change waiting');
    pec_cancelled($site, 'leaver', $token, 'leaver-new@example.test', 'Sign out all other devices on Account');

    // Sign out all other devices in Admin → Account, by the owner.
    pec_clear($site);
    $token = pec_ask($site, 'owner', (string)$GLOBALS['pec_owner_password'], 'owner-third@example.test', true);
    $visitor = pec_owner($site);
    $page = pec_post($site, $visitor, '/admin/user.php', 'value="sign_out_other_devices"');
    bts_check(str_contains($page['body'], 'Every other device is signed out'), 'The owner signs out all other devices in Admin → Account');
    pec_cancelled($site, 'owner', $token, 'owner-third@example.test', 'Sign out all other devices in Admin → Account');

    // An Admin reset of a Commenter's password.
    $id = pec_commenter($site, 'reset');
    $token = pec_ask($site, 'reset', PEC_PASSWORD, 'reset-new@example.test');
    $visitor = pec_owner($site);
    $page = pec_post($site, $visitor, '/admin/user-edit.php?id=' . $id, 'value="reset_password"', ['new_password' => 'Reset-Temporary-Passphrase-71', 'confirm_password' => 'Reset-Temporary-Passphrase-71']);
    bts_check(str_contains($page['body'], 'Password reset.'), 'The owner resets the Commenter\'s password in the account editor');
    pec_cancelled($site, 'reset', $token, 'reset-new@example.test', 'An Admin reset');

    // A reset by email, for a Commenter and for the owner.
    pec_commenter($site, 'recover');
    $token = pec_ask($site, 'recover', PEC_PASSWORD, 'recover-new@example.test');
    bts_check(pec_reset($site, pec_reset_link($site, 'recover'), 'recover', 'Recover-New-Passphrase-71'), 'The Commenter resets the password by email');
    pec_cancelled($site, 'recover', $token, 'recover-new@example.test', 'A reset by email');

    $token = pec_ask($site, 'owner', (string)$GLOBALS['pec_owner_password'], 'owner-fourth@example.test', true);
    $reset = pec_reset($site, pec_reset_link($site, 'owner'), 'owner', 'Owner-Fourth-Passphrase-71');
    if ($reset) {
        $GLOBALS['pec_owner_password'] = 'Owner-Fourth-Passphrase-71';
    }
    bts_check($reset, 'The owner resets the owner\'s password by email');
    pec_cancelled($site, 'owner', $token, 'owner-fourth@example.test', 'The owner\'s reset by email');

    // Control: a change no remedy touched still goes through.
    pec_commenter($site, 'mover');
    $token = pec_ask($site, 'mover', PEC_PASSWORD, 'mover-new@example.test');
    bts_check(pec_moves($site, $token, 'mover', 'mover-new@example.test'), 'A change no remedy touched still moves the address when its link is opened');
});

bts_section('Every change of status cancels the change and stops unused reset links', static function () use ($site): void {
    pec_clear($site);
    $cases = [
        ['Deactivating from Accounts', 'deactivated', 'accounts', 'inactive'],
        ['Moving to Pending from Accounts', 'parked', 'accounts', 'pending'],
        ['Deactivating in the account editor', 'switched', 'editor', 'inactive'],
        ['Moving to Pending in the account editor', 'held', 'editor', 'pending'],
    ];
    foreach ($cases as [$label, $username, $where, $status]) {
        $id = pec_commenter($site, $username);
        $token = pec_ask($site, $username, PEC_PASSWORD, $username . '-new@example.test');
        $reset = pec_reset_link($site, $username);
        $visitor = pec_owner($site);
        foreach ([$status, 'active'] as $next) {
            if ($where === 'accounts') {
                $page = pec_request($site, $visitor, '/admin/users.php');
                pec_request($site, $visitor, '/admin/users.php', ['csrf_token' => bts_token($page['body']), 'action' => 'set_status', 'user_id' => (string)$id, 'status' => $next, 'return_status' => '']);
            } else {
                pec_post($site, $visitor, '/admin/user-edit.php?id=' . $id, 'value="update_account"', ['status' => $next]);
            }
        }
        $row = pec_user($site, $username);
        bts_check((string)($row['status'] ?? '') === 'active' && (string)($row['pending_email'] ?? '') === '', $label . ', then activating again, cancels the email change');
        // The reset link first: opening the change's link, where it still
        // works, would stop the reset link on its own.
        bts_check($reset !== '' && !pec_reset($site, $reset, $username, 'Taken-Over-Passphrase-71'), $label . ': a reset link sent before no longer sets a password once the account is active again');
        bts_check($token !== '' && !pec_moves($site, $token, $username, $username . '-new@example.test'), $label . ': the change\'s link no longer moves the address once the account is active again');
    }
});

bts_section('Account and Admin → Account cancel a change; the account editor shows it', static function () use ($site): void {
    pec_clear($site);

    // A Commenter on Account.
    $id = pec_commenter($site, 'cancels');
    $token = pec_ask($site, 'cancels', PEC_PASSWORD, 'cancels-new@example.test');
    $visitor = pec_signed_in($site, 'cancels', PEC_PASSWORD);
    $page = pec_request($site, $visitor, '/account.php');
    bts_check(str_contains(pec_text($page['body']), 'Waiting for confirmation: cancels-new@example.test') && str_contains($page['body'], 'value="cancel_email_change"'),
        'Account shows the change waiting for confirmation, with Cancel email change');

    $owner = pec_owner($site);
    $editor = pec_request($site, $owner, '/admin/user-edit.php?id=' . $id);
    bts_check(str_contains(pec_text($editor['body']), 'Waiting for confirmation: cancels-new@example.test'), 'The account editor shows the change waiting for confirmation');

    $answer = pec_post($site, $visitor, '/account.php', 'value="cancel_email_change"');
    $text = pec_text($answer['body']);
    bts_check(str_contains($text, 'Email change cancelled.') && !str_contains($text, 'Waiting for confirmation'), 'Cancel email change on Account says the change is cancelled, and no change waits');
    pec_cancelled($site, 'cancels', $token, 'cancels-new@example.test', 'Cancel email change on Account');
    $editor = pec_request($site, $owner, '/admin/user-edit.php?id=' . $id);
    bts_check(!str_contains(pec_text($editor['body']), 'Waiting for confirmation'), 'The account editor no longer shows a change');

    $page = pec_request($site, $visitor, '/account.php');
    bts_check(!str_contains($page['body'], 'value="cancel_email_change"'), 'Account offers Cancel email change only while a change waits');
    $again = pec_request($site, $visitor, '/account.php', ['csrf_token' => bts_token($page['body'], 'account_details'), 'action' => 'cancel_email_change']);
    bts_check(str_contains(pec_text($again['body']), 'No email change is waiting for confirmation.'), 'Cancelling with no change waiting says so');

    // The owner in Admin → Account.
    $token = pec_ask($site, 'owner', (string)$GLOBALS['pec_owner_password'], 'owner-cancel@example.test', true);
    $owner = pec_owner($site);
    $page = pec_request($site, $owner, '/admin/user.php');
    bts_check(str_contains(pec_text($page['body']), 'Waiting for confirmation: owner-cancel@example.test') && str_contains($page['body'], 'value="cancel_email_change"'),
        'Admin → Account shows the change waiting for confirmation, with Cancel email change');
    $answer = pec_post($site, $owner, '/admin/user.php', 'value="cancel_email_change"');
    $text = pec_text($answer['body']);
    bts_check(str_contains($text, 'Email change cancelled.') && !str_contains($text, 'Waiting for confirmation'), 'Cancel email change in Admin → Account says the change is cancelled, and no change waits');
    pec_cancelled($site, 'owner', $token, 'owner-cancel@example.test', 'Cancel email change in Admin → Account');
    $page = pec_request($site, $owner, '/admin/user.php');
    $again = pec_request($site, $owner, '/admin/user.php', ['csrf_token' => bts_token($page['body']), 'action' => 'cancel_email_change']);
    bts_check(preg_match('/<div class="flash notice info"[^>]*>.*?<strong>Note<\/strong><p>No email change is waiting for confirmation\.<\/p>/s', $again['body']) === 1,
        'Cancelling in Admin → Account with no change waiting says so in a note, not as done');
});

bts_section('The current address is told of a change, without the new address', static function () use ($site, $ownerId): void {
    pec_clear($site);
    $when = '/\bOn [A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M /';

    // Asked for.
    pec_commenter($site, 'noticed');
    $before = count(pec_mail());
    $token = pec_ask($site, 'noticed', PEC_PASSWORD, 'noticed-new@example.test');
    $notices = pec_mail_to($before, 'noticed@example.test');
    $notice = $notices[0] ?? ['subject' => '', 'text' => ''];
    bts_check($token !== '' && count($notices) === 1, 'Asking for a change sends the confirmation to the new address and one notice to the current address (' . count($notices) . ')');
    bts_check($notice['subject'] === 'A change to your ' . PEC_SITE . ' email address' && preg_match($when, $notice['text']) === 1
        && str_contains($notice['text'], 'asked to change its email address') && str_contains($notice['text'], 'If this was not you') && str_contains($notice['text'], 'cancel the change'),
        'The notice says a change was asked for, and when, and what to do if it was not them');
    bts_check(!str_contains($notice['text'], 'noticed-new') && !str_contains($notice['text'], $token), 'The notice does not show the new address or its link');

    // Applied.
    $before = count(pec_mail());
    bts_check(pec_moves($site, $token, 'noticed', 'noticed-new@example.test'), 'Opening the link moves the address');
    $notices = pec_mail_to($before, 'noticed@example.test');
    $notice = $notices[0] ?? ['subject' => '', 'text' => ''];
    bts_check(count($notices) === 1 && pec_mail_to($before, 'noticed-new@example.test') === [], 'Applying the change sends one notice, to the address it replaced');
    bts_check($notice['subject'] === 'Your ' . PEC_SITE . ' email address was changed' && preg_match($when, $notice['text']) === 1 && str_contains($notice['text'], 'was changed') && str_contains($notice['text'], 'If this was not you'),
        'The notice says the address was changed, and when, and what to do if it was not them');
    bts_check(!str_contains($notice['text'], 'noticed-new'), 'The notice does not show the new address');

    // Removed on Account.
    pec_commenter($site, 'bare');
    $before = count(pec_mail());
    $visitor = pec_signed_in($site, 'bare', PEC_PASSWORD);
    pec_post($site, $visitor, '/account.php', 'value="account_details"', ['email' => '', 'current_password' => PEC_PASSWORD]);
    $notices = pec_mail_to($before, 'bare@example.test');
    bts_check((string)(pec_user($site, 'bare')['email'] ?? 'x') === '' && count($notices) === 1 && ($notices[0]['subject'] ?? '') === 'Your ' . PEC_SITE . ' email address was removed' && preg_match($when, $notices[0]['text'] ?? '') === 1,
        'Removing the address on Account sends a notice to the address removed');

    // The owner's own address, changed in the account editor.
    $before = count(pec_mail());
    $owner = pec_owner($site);
    pec_post($site, $owner, '/admin/user-edit.php?id=' . $ownerId, 'value="update_account"', ['email' => 'owner-edited@example.test', 'current_password' => $GLOBALS['pec_owner_password']]);
    $notices = pec_mail_to($before, 'owner@example.test');
    bts_check((string)(pec_user($site, 'owner')['email'] ?? '') === 'owner-edited@example.test' && count($notices) === 1 && ($notices[0]['subject'] ?? '') === 'Your ' . PEC_SITE . ' email address was changed'
        && !str_contains($notices[0]['text'] ?? '', 'owner-edited'), 'Changing the owner\'s own address in the account editor sends a notice to the address it replaced, without the new one');
    pec_post($site, $owner, '/admin/user-edit.php?id=' . $ownerId, 'value="update_account"', ['email' => 'owner@example.test', 'current_password' => $GLOBALS['pec_owner_password']]);

    // A Commenter's address changed by the owner in the account editor sends nothing, as before.
    $id = pec_commenter($site, 'edited');
    $before = count(pec_mail());
    pec_post($site, $owner, '/admin/user-edit.php?id=' . $id, 'value="update_account"', ['email' => 'edited-new@example.test']);
    bts_check((string)(pec_user($site, 'edited')['email'] ?? '') === 'edited-new@example.test' && pec_mail_since($before) === [], 'The owner changing a Commenter\'s address in the account editor sends nothing, as before');
});

bts_section('A notice that cannot be sent is logged and stops nothing', static function () use ($site, $refuse): void {
    pec_clear($site);
    pec_commenter($site, 'unreachable');
    file_put_contents($refuse, 'unreachable@example.test');
    try {
        $offset = pec_log_size($site);
        $before = count(pec_mail());
        $token = pec_ask($site, 'unreachable', PEC_PASSWORD, 'unreachable-new@example.test');
        bts_check($token !== '' && (string)(pec_user($site, 'unreachable')['pending_email'] ?? '') === 'unreachable-new@example.test' && pec_mail_to($before, 'unreachable@example.test') === [],
            'With the current address refusing mail, a change is still asked for and its confirmation sent');
        bts_check(preg_match('/Bonumark Stream mail error \[email-change-notice\]/', pec_log_since($site, $offset)) === 1, 'The notice that could not be sent is written to the error log');

        $offset = pec_log_size($site);
        bts_check(pec_moves($site, $token, 'unreachable', 'unreachable-new@example.test'), 'Opening the link still moves the address');
        bts_check(preg_match('/Bonumark Stream mail error \[email-change-notice\]/', pec_log_since($site, $offset)) === 1, 'The notice of the applied change that could not be sent is written to the error log');
    } finally {
        @unlink($refuse);
    }
});

bts_site_stop($site);
bts_finish('Pending email change runtime test');
