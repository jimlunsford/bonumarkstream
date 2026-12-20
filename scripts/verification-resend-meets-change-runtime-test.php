<?php
/**
 * A verification email resent while its account changes: HTTP regression
 * test (Work 75).
 *
 * A resend stores its new link once the email is sent, and only while the
 * account is still the one it mailed: waiting for verification, its address
 * not yet verified and still the one the email went to. This test holds
 * the email in a local sendmail while the owner changes the account:
 *
 * - The owner deactivates the account: no link is stored, the link mailed
 *   does not work, and it does not work once the owner moves the account
 *   back to Pending either.
 * - The owner gives the account another address in the account editor: no
 *   link is stored, and the link mailed to the earlier address verifies
 *   nothing.
 * - With no change, the resend stores its link, which verifies the account.
 *
 * Each case holds the mail until the owner's change is done, then lets it
 * go, so it runs the same way every time.
 *
 * BMS_VERIFICATION_RESEND_TEST_SOURCE optionally selects the application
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

$source = rtrim((string)getenv('BMS_VERIFICATION_RESEND_TEST_SOURCE') ?: dirname(__DIR__), '/');
const VR_INVALID = 'Verification link is invalid or expired.';
const VR_VERIFIED = 'Email verified. You can sign in now.';

$work = bts_temp_dir('verification-resend');
$mail = $work . '/mail';
mkdir($mail, 0700);
$hold = $work . '/hold';
$held = $work . '/held';
// The local sendmail: while $hold exists, it writes $held and waits until
// the test removes $hold, then keeps the message.
$sendmail = $work . '/sendmail';
file_put_contents($sendmail, "#!/bin/sh\nif [ -f " . escapeshellarg($hold) . " ]; then\n  : > " . escapeshellarg($held) . "\n  i=0\n  while [ -f " . escapeshellarg($hold) . " ] && [ \$i -lt 3000 ]; do sleep 0.02; i=\$((i+1)); done\nfi\n"
    . "cat > " . escapeshellarg($mail) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

$site = bts_site_start(['source' => $source, 'config' => [
    'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test',
    'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
]]);
$owner = bts_login($site);

/** Add an account that waits for email verification, with no link stored. */
function vr_pending(string $site, string $username): int
{
    return (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, NULL, ?, 'commenter', 'pending', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['username'] . '@example.test', password_hash('Pending-Passphrase-75', PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['username' => $username]);
}

/** The account's row. */
function vr_account(string $site, int $id): array
{
    return bts_row($site, 'users', 'id = ?', [$id]);
}

/** Remove the mail kept so far. */
function vr_clear_mail(string $mail): void
{
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        unlink($file);
    }
}

/** The verification link's token in the newest email to $address, or ''. */
function vr_mailed_token(string $mail, string $address): string
{
    clearstatcache();
    $files = glob($mail . '/message-*.eml') ?: [];
    sort($files);
    $token = '';
    foreach ($files as $file) {
        $raw = (string)file_get_contents($file);
        // A long line may be folded, as quoted-printable does.
        $raw = str_replace(["=\r\n", "=\n"], '', $raw);
        if (preg_match('/^To:\s*' . preg_quote($address, '/') . '\s*$/mi', $raw) === 1 && preg_match('#account\.php\?action=verify(?:&|&amp;|=3D|&amp;)token(?:=|=3D)([A-Za-z0-9%]+)#', $raw, $match) === 1) {
            $token = rawurldecode($match[1]);
        }
    }
    return $token;
}

/** What the verification link $token answers, opened in a new browser. */
function vr_open(string $site, string $token): string
{
    $browser = [];
    $page = bts_request($site, '/account.php?action=verify&token=' . rawurlencode($token), $browser);
    if (str_contains($page['body'], VR_VERIFIED)) {
        return VR_VERIFIED;
    }
    return str_contains($page['body'], VR_INVALID) ? VR_INVALID : 'another answer (HTTP ' . $page['status'] . ')';
}

/**
 * Ask for a new verification email for $username as a visitor would, hold
 * its mail, run $change while it is held, then let it go. Returns the
 * resend's answer and whether the mail was held.
 */
function vr_resend_during(string $site, string $hold, string $held, string $username, ?callable $change): array
{
    $visitor = [];
    $page = bts_request($site, '/account.php', $visitor);
    $form = ['csrf_token' => bts_token($page['body'], 'resend_verification'), 'action' => 'resend_verification', 'username_or_email' => $username];
    @unlink($held);
    file_put_contents($hold, '');
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $body = http_build_query($form);
    fwrite($socket, implode("\r\n", ['POST /account.php HTTP/1.0', 'Host: ' . $address, 'User-Agent: Bonumark Disposable Site Regression', 'Connection: close',
        'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($visitor), $visitor)),
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)]) . "\r\n\r\n" . $body);
    $until = microtime(true) + 20;
    clearstatcache();
    while (!is_file($held) && microtime(true) < $until) {
        usleep(5000);
        clearstatcache();
    }
    $wasHeld = is_file($held);
    try {
        if ($wasHeld && $change !== null) {
            $change();
        }
    } finally {
        @unlink($hold);
    }
    stream_set_timeout($socket, 60);
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    @unlink($held);
    return ['answer' => $raw, 'held' => $wasHeld];
}

/** The owner sets the account $id's status on Admin → Comments → Commenter accounts. */
function vr_set_status(string $site, array &$owner, int $id, string $status): string
{
    $page = bts_request($site, '/admin/users.php', $owner);
    $answer = bts_request($site, '/admin/users.php', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'set_status', 'user_id' => (string)$id, 'status' => $status, 'return_status' => 'all']);
    return (string)vr_account($site, $id)['status'] . ' (HTTP ' . $answer['status'] . ')';
}

bts_section('A resend whose account is deactivated while its email is sent stores no link', static function () use ($site, $mail, $hold, $held, &$owner): void {
    vr_clear_mail($mail);
    $id = vr_pending($site, 'leaving');
    $status = '';
    $race = vr_resend_during($site, $hold, $held, 'leaving', static function () use ($site, &$owner, $id, &$status): void {
        $status = vr_set_status($site, $owner, $id, 'inactive');
    });
    bts_check($race['held'] && str_starts_with($status, 'inactive'), 'The owner deactivated the account while the resend\'s email was held (' . $status . ')');
    $token = vr_mailed_token($mail, 'leaving@example.test');
    bts_check($token !== '', 'The email went out with its link');
    bts_check((string)(vr_account($site, $id)['verification_token_hash'] ?? '') === '', 'No link is stored for the account');
    bts_check(vr_open($site, $token) === VR_INVALID, 'The link mailed answers "' . VR_INVALID . '"');
    $status = vr_set_status($site, $owner, $id, 'pending');
    bts_check(str_starts_with($status, 'pending'), 'The owner moves the account back to Pending (' . $status . ')');
    bts_check(vr_open($site, $token) === VR_INVALID, 'The link mailed still answers "' . VR_INVALID . '"');
    $account = vr_account($site, $id);
    bts_check((string)$account['status'] === 'pending' && (string)($account['email_verified_at'] ?? '') === '', 'The account still waits for verification');
});

bts_section('A resend whose account gets another address while its email is sent stores no link', static function () use ($site, $mail, $hold, $held, &$owner): void {
    vr_clear_mail($mail);
    $id = vr_pending($site, 'moving');
    $saved = '';
    $race = vr_resend_during($site, $hold, $held, 'moving', static function () use ($site, &$owner, $id, &$saved): void {
        $editor = '/admin/user-edit.php?id=' . $id;
        $form = array_merge(bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="action" value="update_account"'), ['email' => 'moved@example.test']);
        $answer = bts_request($site, $editor, $owner, $form);
        $saved = (string)vr_account($site, $id)['email'] . ' (HTTP ' . $answer['status'] . ')';
    });
    bts_check($race['held'] && str_starts_with($saved, 'moved@example.test'), 'The owner saved another address in the account editor while the resend\'s email was held (' . $saved . ')');
    $token = vr_mailed_token($mail, 'moving@example.test');
    bts_check($token !== '', 'The email went to the address the account had, with its link');
    bts_check((string)(vr_account($site, $id)['verification_token_hash'] ?? '') === '', 'No link is stored for the account');
    bts_check(vr_open($site, $token) === VR_INVALID, 'The link mailed to the earlier address answers "' . VR_INVALID . '"');
    $account = vr_account($site, $id);
    bts_check((string)$account['status'] === 'pending' && (string)($account['email_verified_at'] ?? '') === '', 'The account still waits for verification, at its new address');
});

bts_section('A resend with no change stores its link, which verifies the account', static function () use ($site, $mail, $hold, $held): void {
    vr_clear_mail($mail);
    $id = vr_pending($site, 'staying');
    $race = vr_resend_during($site, $hold, $held, 'staying', null);
    $token = vr_mailed_token($mail, 'staying@example.test');
    bts_check($race['held'] && $token !== '' && (string)(vr_account($site, $id)['verification_token_hash'] ?? '') !== '', 'The email went out and its link is stored');
    bts_check(vr_open($site, $token) === VR_VERIFIED, 'The link answers "' . VR_VERIFIED . '"');
    $account = vr_account($site, $id);
    bts_check((string)$account['status'] === 'active' && (string)($account['email_verified_at'] ?? '') !== '', 'The account is verified and active');
});

bts_site_stop($site);
bts_finish('Verification resend meets a change HTTP regression test');
