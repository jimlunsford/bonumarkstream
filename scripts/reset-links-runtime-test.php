<?php
/**
 * Password reset links and credential changes: HTTP regression test
 * (Work 66B).
 *
 * On a disposable install with mail captured by a fake Sendmail program, an
 * account asks for a password reset link, then changes its credentials
 * before using it. The unused link stops working when the account:
 *
 * - changes its password on the account page or in Admin → Account;
 * - uses Sign out all other devices on the account page or in Admin →
 *   Account;
 * - asks to change its email address, confirms a change, or removes its
 *   address on the account page;
 * - has its email address changed by the owner in the account editor.
 *
 * A link the account did not act on still sets a new password.
 *
 * BMS_RESET_LINKS_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_RESET_LINKS_TEST_SOURCE') ?: dirname(__DIR__), '/');
const RL_PASSWORD = 'Reset-Links-Passphrase-66';

// A fake Sendmail program captures every message as a file.
$mail = bts_temp_dir('mail');
$sendmail = $mail . '/capture-sendmail';
file_put_contents($sendmail, "#!/bin/sh\nn=\$(date +%s%N)\ncat > " . escapeshellarg($mail) . "/message-\$n.eml\nexit 0\n");
chmod($sendmail, 0700);

/** The text of each message captured so far, oldest first. */
function rl_mail(): array
{
    global $mail;
    clearstatcache();
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    return array_map(static function (string $file): string {
        $raw = (string)file_get_contents($file);
        return stripos($raw, 'Content-Transfer-Encoding: quoted-printable') !== false ? quoted_printable_decode($raw) : $raw;
    }, $files);
}

/** The token of the newest link for $action in the captured mail, or ''. */
function rl_mail_token(string $action): string
{
    foreach (array_reverse(rl_mail()) as $text) {
        if (preg_match('#/account\.php\?action=' . preg_quote($action, '#') . '&token=([a-f0-9]{64})#', $text, $match) === 1) {
            return $match[1];
        }
    }
    return '';
}

/** A request option set for a visitor at its own address, behind the listed proxy. */
function rl_from(): array
{
    static $visitor = 0;
    $visitor++;
    return ['headers' => ['X-Forwarded-For: 198.51.100.' . $visitor]];
}

/** Ask for a password reset link for $username and return its token. */
function rl_link(string $site, string $username): string
{
    $jar = [];
    $options = rl_from();
    $page = bts_request($site, '/account.php?action=forgot', $jar, null, $options);
    $before = count(rl_mail());
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'forgot_password', 'username_or_email' => $username], $options);
    return count(rl_mail()) > $before ? rl_mail_token('reset') : '';
}

/** True when the reset link sets a new password for $username. */
function rl_link_works(string $site, string $token, string $username): bool
{
    if ($token === '') {
        return false;
    }
    $jar = [];
    $options = rl_from();
    $page = bts_request($site, '/account.php?action=reset&token=' . $token, $jar, null, $options);
    if (!str_contains($page['body'], 'name="new_password"')) {
        return false;
    }
    $before = (string)(bts_row($site, 'users', 'username = ?', [$username])['password_hash'] ?? '');
    $fields = array_merge(bts_form_fields($page['body'], 'value="reset_password"'), ['new_password' => 'Taken-Over-Passphrase-66', 'confirm_password' => 'Taken-Over-Passphrase-66']);
    bts_request($site, '/account.php', $jar, $fields, $options);
    return (string)(bts_row($site, 'users', 'username = ?', [$username])['password_hash'] ?? '') !== $before;
}

/** Add an active commenter with the test's password. */
function rl_commenter(string $site, string $username): void
{
    bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['username'] . '@example.test', password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out(true);
        PHP, ['username' => $username, 'password' => RL_PASSWORD]);
}

/** Post a form of the account page as $username, signed in there; returns the page that answers. */
function rl_account_post(string $site, string $username, string $password, array $fields, string $action): string
{
    $jar = bts_login($site, $username, $password, ['path' => '/account.php']);
    $page = bts_request($site, '/account.php', $jar);
    $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], $action), 'action' => $action] + $fields);
    if ($response['status'] === 302) {
        $response = bts_request($site, '/account.php', $jar);
    }
    return $response['body'];
}

/** Post a form of Admin → Account as the owner; returns the page that answers. */
function rl_admin_account_post(string $site, string $password, array $fields): string
{
    $jar = bts_login($site, 'owner', $password);
    $page = bts_request($site, '/admin/user.php', $jar);
    bts_request($site, '/admin/user.php', $jar, ['csrf_token' => bts_token($page['body'])] + $fields);
    return bts_request($site, '/admin/user.php', $jar)['body'];
}

$site = bts_site_start(['source' => $source, 'config' => [
    'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Reset Links Fixture',
    'trusted_proxies' => ['127.0.0.1'],
]]);

bts_section('A reset link the account did not act on still works', static function () use ($site): void {
    rl_commenter($site, 'untouched');
    $token = rl_link($site, 'untouched');
    bts_check($token !== '' && rl_link_works($site, $token, 'untouched'), 'A reset link sets a new password');
});

bts_section('A password change stops the unused reset links', static function () use ($site): void {
    rl_commenter($site, 'changer');
    $token = rl_link($site, 'changer');
    $page = rl_account_post($site, 'changer', RL_PASSWORD, ['current_password' => RL_PASSWORD, 'new_password' => 'Changer-New-Pass-66', 'confirm_password' => 'Changer-New-Pass-66'], 'password');
    bts_check(str_contains($page, 'Password updated.'), 'The Commenter changes the password on the account page');
    bts_check($token !== '' && !rl_link_works($site, $token, 'changer'), 'The reset link asked for before the change no longer works');

    $token = rl_link($site, 'owner');
    $page = rl_admin_account_post($site, BTS_OWNER_PASSWORD, ['action' => 'password', 'current_password' => BTS_OWNER_PASSWORD, 'new_password' => 'Owner-New-Pass-66!', 'confirm_password' => 'Owner-New-Pass-66!']);
    bts_check(str_contains($page, 'Password updated.'), 'The owner changes the password in Admin → Account');
    bts_check($token !== '' && !rl_link_works($site, $token, 'owner'), 'The owner\'s reset link asked for before the change no longer works');
});

bts_section('Sign out all other devices stops the unused reset links', static function () use ($site): void {
    rl_commenter($site, 'leaver');
    $token = rl_link($site, 'leaver');
    $page = rl_account_post($site, 'leaver', RL_PASSWORD, [], 'sign_out_other_devices');
    bts_check(str_contains($page, 'Every other device is signed out'), 'The Commenter signs out all other devices on the account page');
    bts_check($token !== '' && !rl_link_works($site, $token, 'leaver'), 'The reset link asked for before no longer works');

    $token = rl_link($site, 'owner');
    $page = rl_admin_account_post($site, 'Owner-New-Pass-66!', ['action' => 'sign_out_other_devices']);
    bts_check(str_contains($page, 'Every other device is signed out'), 'The owner signs out all other devices in Admin → Account');
    bts_check($token !== '' && !rl_link_works($site, $token, 'owner'), 'The owner\'s reset link asked for before no longer works');
});

bts_section('An email address change stops the unused reset links', static function () use ($site): void {
    // Asking for a change.
    rl_commenter($site, 'asker');
    $token = rl_link($site, 'asker');
    $page = rl_account_post($site, 'asker', RL_PASSWORD, ['username' => 'asker', 'email' => 'asker-new@example.test', 'current_password' => RL_PASSWORD], 'account_details');
    bts_check(str_contains($page, 'to confirm your new email address'), 'The Commenter asks to change the email address');
    bts_check($token !== '' && !rl_link_works($site, $token, 'asker'), 'The reset link asked for before no longer works');

    // Confirming it: a link asked for while the change waits stops when it is confirmed.
    $before = count(rl_mail());
    $token = rl_link($site, 'asker');
    $confirm = '';
    foreach (array_slice(rl_mail(), 0, $before) as $text) {
        if (preg_match('#/account\.php\?action=confirm_email&token=([a-f0-9]{64})#', $text, $match) === 1) {
            $confirm = $match[1];
        }
    }
    $jar = [];
    $confirmed = bts_request($site, '/account.php?action=confirm_email&token=' . $confirm, $jar);
    bts_check($confirm !== '' && ($confirmed['status'] === 200 || $confirmed['status'] === 302) && (string)(bts_row($site, 'users', 'username = ?', ['asker'])['email'] ?? '') === 'asker-new@example.test', 'Opening the confirmation link changes the address');
    bts_check($token !== '' && !rl_link_works($site, $token, 'asker'), 'A reset link asked for while the change waited no longer works');

    // Removing the address.
    rl_commenter($site, 'remover');
    $token = rl_link($site, 'remover');
    $page = rl_account_post($site, 'remover', RL_PASSWORD, ['username' => 'remover', 'email' => '', 'current_password' => RL_PASSWORD], 'account_details');
    bts_check(str_contains($page, 'no longer has an email address'), 'The Commenter removes the email address');
    bts_check($token !== '' && !rl_link_works($site, $token, 'remover'), 'The reset link asked for before no longer works');

    // The owner changing a Commenter's address in the account editor.
    rl_commenter($site, 'edited');
    $token = rl_link($site, 'edited');
    $id = (int)(bts_row($site, 'users', 'username = ?', ['edited'])['id'] ?? 0);
    $owner = bts_login($site, 'owner', 'Owner-New-Pass-66!');
    $editor = '/admin/user-edit.php?id=' . $id;
    $page = bts_request($site, $editor, $owner);
    $fields = array_merge(bts_form_fields($page['body'], 'value="update_account"'), ['email' => 'edited-new@example.test']);
    bts_request($site, $editor, $owner, $fields);
    bts_check((string)(bts_row($site, 'users', 'id = ?', [$id])['email'] ?? '') === 'edited-new@example.test', 'The owner changes the Commenter\'s address in the account editor');
    bts_check($token !== '' && !rl_link_works($site, $token, 'edited'), 'The reset link sent to the earlier address no longer works');
});

bts_finish('Reset links runtime test');
