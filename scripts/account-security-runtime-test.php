<?php
/**
 * Accounts, sessions, and abuse limits HTTP regression test against a
 * disposable install (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions, captured mail, and the loopback HTTP server
 * are temporary. Requests come from several loopback addresses (127.0.0.x),
 * so per-network behavior is exercised through real requests.
 *
 * Covers: sign-in throttling per username and network and per network, with
 * no lock on a username alone; sessions bound to credential changes and
 * "Sign out all other devices"; verification links limited to pending,
 * unverified accounts; password-gated, confirmed email changes with unique
 * addresses and a deterministic recovery lookup; comment rate limits and the
 * optional first-comment hold; resetting your own password in Admin needs the
 * current password; public sign-in shows one message for unknown, pending,
 * and inactive accounts and wrong passwords, and counts every attempt.
 *
 * Every check is reported, so a run against an older tree shows exactly
 * which protections are missing.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

// Every account, the owner the harness creates included, has this password.
const BMS_ACCT_PASSWORD = BTS_OWNER_PASSWORD;
$ownerPassword = BMS_ACCT_PASSWORD;

/**
 * Run one section; an unexpected exception is reported as one failure.
 * BMS_ACCOUNT_TEST_SECTIONS may name a comma-separated subset by key, so a
 * run against an older tree can test each protection on its own install.
 */
function bms_acct_section(string $key, string $label, callable $callback): void
{
    $selected = array_filter(array_map('trim', explode(',', (string)getenv('BMS_ACCOUNT_TEST_SECTIONS'))));
    if ($selected !== [] && !in_array($key, $selected, true)) {
        bts_skip($label, 'not named in BMS_ACCOUNT_TEST_SECTIONS');
        return;
    }
    bts_section($label, $callback);
}

/** Request options for a request from loopback address $ip, sent by $agent when given. */
function bms_acct_from(string $ip, ?string $agent = null): array
{
    return ['bind' => $ip] + ($agent === null ? [] : ['user_agent' => $agent]);
}

function bms_acct_admin_error(string $html): string
{
    return preg_match('/<div class="flash error">(.*?)<\/div>/s', $html, $match) ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8')) : '';
}

/** Sign in through Admin and return the cookie jar, or [] when refused. */
function bms_acct_admin_login(string $username, string $password, string $ip, bool $remember = false, ?string $agent = null): array
{
    global $site;
    $signIn = bts_sign_in($site, $username, $password, ['remember' => $remember, 'request' => bms_acct_from($ip, $agent)]);
    return $signIn['response']['status'] === 302 ? $signIn['cookies'] : [];
}

/** Sign in through the public Account page and return the jar, or []. */
function bms_acct_account_login(string $username, string $password, string $ip, bool $remember = false, ?string $agent = null): array
{
    global $site;
    $signIn = bts_sign_in($site, $username, $password, ['path' => '/account.php', 'remember' => $remember, 'request' => bms_acct_from($ip, $agent)]);
    return $signIn['response']['status'] === 302 ? $signIn['cookies'] : [];
}

function bms_acct_admin_signed_in(array $jar, string $ip = '127.0.0.1', ?string $agent = null): bool
{
    global $site;
    return bts_request($site, '/admin/index.php', $jar, null, bms_acct_from($ip, $agent))['status'] === 200;
}

function bms_acct_account_signed_in(array &$jar, string $ip = '127.0.0.1', ?string $agent = null): bool
{
    global $site;
    $page = bts_request($site, '/account.php', $jar, null, bms_acct_from($ip, $agent));
    return str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>');
}

/** @return list<string> mail files written since $before */
function bms_acct_new_mail(array $before): array
{
    global $mail;
    clearstatcache();
    $now = glob($mail . '/*.eml') ?: [];
    sort($now);
    return array_values(array_diff($now, $before));
}

function bms_acct_mail_files(): array
{
    global $mail;
    clearstatcache();
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    return $files;
}

function bms_acct_mail_text(string $file): string
{
    $raw = (string)file_get_contents($file);
    return stripos($raw, 'Content-Transfer-Encoding: quoted-printable') !== false ? quoted_printable_decode($raw) : $raw;
}

/** The first link in captured mail that matches an account action. */
function bms_acct_mail_link(array $files, string $action): string
{
    foreach ($files as $file) {
        if (preg_match('#https?://[^\s]+/account\.php\?action=' . preg_quote($action, '#') . '&token=([a-f0-9]{64})#', bms_acct_mail_text($file), $match)) {
            return $match[1];
        }
    }
    return '';
}

function bms_acct_row(string $table, string $where, array $params = []): array
{
    global $pdo, $prefix;
    $stmt = $pdo->prepare('SELECT * FROM `' . $prefix . $table . '` WHERE ' . $where . ' LIMIT 1');
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

/** True when the row has the column and it holds SQL NULL. */
function bms_acct_is_null(array $row, string $column): bool
{
    return array_key_exists($column, $row) && $row[$column] === null;
}

function bms_acct_user(string $username): array
{
    return bms_acct_row('users', 'username = ?', [$username]);
}

function bms_acct_count(string $table, string $where, array $params = []): int
{
    global $pdo, $prefix;
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM `' . $prefix . $table . '` WHERE ' . $where);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * The sign-in attempts the throttle holds from $network: for $username, or
 * for every username when it is null. Only failures unless $failuresOnly is
 * false. The store keeps only salted hashes, so the keys are made as the
 * site makes them.
 */
function bms_acct_sign_in_attempts(string $network, ?string $username = null, bool $failuresOnly = true): int
{
    global $site;
    return (int)bts_run($site, <<<'PHP'
        require_once bms_root_path('app/throttle.php');
        $network = (string)$arguments['network'];
        [$column, $key] = $arguments['username'] === null
            ? ['key_one', bms_throttle_key('sign_in', 1, $network)]
            : ['key_two', bms_throttle_key('sign_in', 2, $network . "\0" . bms_normalize_username((string)$arguments['username']))];
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('throttle_hits') . " WHERE bucket = 'sign_in' AND " . $column . ' = :key' . ($arguments['failures_only'] ? ' AND succeeded = 0' : ''));
        $stmt->execute(['key' => $key]);
        bts_out((int)$stmt->fetchColumn());
        PHP, ['network' => $network, 'username' => $username, 'failures_only' => $failuresOnly]);
}

/** Post one comment as the session in $jar; returns the HTTP status. */
function bms_acct_comment(array &$jar, string $ip, string $body): array
{
    global $site;
    $panel = bts_request($site, '/comments.php?slug=limits-fixture', $jar, null, ['bind' => $ip]);
    return bts_request($site, '/comments.php', $jar, ['csrf_token' => bts_token($panel['body']), 'slug' => 'limits-fixture', 'body' => $body], ['bind' => $ip]);
}

// A fake Sendmail program captures every message as a file.
$mail = bts_temp_dir('mail');
$sendmail = $mail . '/capture-sendmail';
file_put_contents($sendmail, "#!/bin/sh\nn=\$(date +%s%N)\ncat > " . escapeshellarg($mail) . "/message-\$n.eml\nexit 0\n");
chmod($sendmail, 0700);

$site = bts_site_start(['config' => ['site_name' => 'Accounts Fixture', 'mail_sendmail_path' => $sendmail]]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
foreach ([
    'mail_transport' => 'sendmail', 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Accounts Fixture',
    'registration_mode' => 'open', 'registration_require_email_verification' => '1',
    'registration_require_admin_approval' => '0', 'registration_honeypot_enabled' => '1',
    'comments_enabled' => '1', 'comments_default_status' => 'approved',
] as $key => $value) {
    $insertSetting->execute([$key, $value]);
}

// Seed accounts the way an installed site holds them. The claim column is
// filled when it exists, so this also runs against an older tree.
$hasClaims = (bool)$pdo->query("SHOW COLUMNS FROM `{$prefix}users` LIKE 'email_normalized'")->fetch();
$hash = password_hash(BMS_ACCT_PASSWORD, PASSWORD_DEFAULT);
$seed = static function (string $username, string $role, string $email, bool $claim = true) use ($pdo, $prefix, $hasClaims, $hash): int {
    $columns = 'username,display_name,email,email_verified_at,password_hash,role,status,created_at,updated_at';
    $values = "?,?,?,UTC_TIMESTAMP(),?,?,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP()";
    $params = [$username, ucfirst($username), $email, $hash, $role];
    if ($hasClaims) {
        $columns .= ',email_normalized';
        $values .= ',?';
        $params[] = $claim ? strtolower($email) : null;
    }
    $pdo->prepare("INSERT INTO `{$prefix}users` ({$columns}) VALUES ({$values})")->execute($params);
    return (int)$pdo->lastInsertId();
};
// The harness created the owner; it claims its address like every seeded account.
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
if ($hasClaims) {
    $pdo->prepare("UPDATE `{$prefix}users` SET email_normalized = ? WHERE id = ?")->execute(['owner@example.test', $ownerId]);
}
foreach (['alice', 'bob', 'carol', 'dave', 'erin', 'frank', 'grace', 'heidi', 'ivan', 'judy', 'kate', 'leo', 'mia'] as $name) {
    $seed($name, 'commenter', $name . '@example.test');
}
// Two accounts an earlier version let share one address.
$sharedOldestId = $seed('shared-first', 'commenter', 'shared@example.test', false);
$seed('shared-second', 'commenter', 'Shared@Example.test', false);
$pdo->prepare("INSERT INTO `{$prefix}posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$ownerId, 'Limits fixture', 'limits-fixture', 'published', 'stream', 'Limits fixture', 'A post that accepts comments.', 'Stream', 'stream']);
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

// ------------------------------------------------------------------
bms_acct_section('throttle', 'Sign-in throttling', static function () use ($site, $ownerId): void {
    $networkA = '127.0.0.2';
    $networkB = '127.0.0.3';
    $attacker = [];
    $page = bts_request($site, '/admin/login.php', $attacker, null, ['bind' => $networkA]);
    $csrf = bts_token($page['body']);
    $wrongError = '';
    $guess = static function (int $i) use ($site, &$attacker, $csrf, $networkA, &$wrongError): void {
        $response = bts_request($site, '/admin/login.php', $attacker, ['csrf_token' => $csrf, 'username' => 'owner', 'password' => 'wrong-guess-' . $i], ['bind' => $networkA]);
        if ($i === 0) {
            $wrongError = bms_acct_admin_error($response['body']);
        }
    };
    // Twelve guesses: five free ones, two more after each doubling delay,
    // then five made while the next four-second delay runs.
    for ($i = 0; $i < 5; $i++) {
        $guess($i);
    }
    usleep(1_100_000);
    $guess(5);
    usleep(2_100_000);
    $guess(6);
    for ($i = 7; $i < 12; $i++) {
        $guess($i);
    }
    bts_check(bms_acct_sign_in_attempts($networkA, 'owner') === 7, 'Guesses made during a delay are refused without being checked');

    $owner = bms_acct_admin_login('owner', BMS_ACCT_PASSWORD, $networkB);
    bts_check($owner !== [] && bms_acct_admin_signed_in($owner, $networkB), 'Twelve failed sign-ins for the owner from one network do not block the correct password from another network');

    $throttled = bts_request($site, '/admin/login.php', $attacker, ['csrf_token' => $csrf, 'username' => 'owner', 'password' => BMS_ACCT_PASSWORD], ['bind' => $networkA]);
    bts_check($throttled['status'] !== 302, 'The network that made the failures is still slowed, even with the correct password');
    bts_check($wrongError !== '' && bms_acct_admin_error($throttled['body']) === $wrongError, 'A slowed attempt shows the same generic message as a wrong password');

    bts_check(bms_acct_admin_login('alice', BMS_ACCT_PASSWORD, $networkA) !== [], 'Another account signs in from that network: the owner failures alone do not slow it');

    // Growing delays for one username from one network.
    $networkC = '127.0.0.4';
    $jar = [];
    $csrf = bts_token(bts_request($site, '/admin/login.php', $jar, null, ['bind' => $networkC])['body']);
    $attempt = static function (string $password) use ($site, &$jar, &$csrf, $networkC): bool {
        $response = bts_request($site, '/admin/login.php', $jar, ['csrf_token' => $csrf, 'username' => 'judy', 'password' => $password], ['bind' => $networkC]);
        return $response['status'] === 302;
    };
    for ($i = 0; $i < 5; $i++) {
        $attempt('judy-wrong-' . $i);
    }
    usleep(1_100_000);
    $attempt('judy-wrong-5');
    usleep(2_100_000);
    $attempt('judy-wrong-6');
    $recorded = bms_acct_sign_in_attempts($networkC, 'judy');
    bts_check($recorded === 7, 'Failures after the free ones are accepted once each delay has passed (' . $recorded . ' recorded)');
    bts_check($attempt(BMS_ACCT_PASSWORD) === false, 'Right after seven failures, even the correct password waits for the next delay');
    bts_check(bms_acct_sign_in_attempts($networkC, 'judy', false) === 7, 'An attempt made during a delay is refused without being checked or recorded');
    usleep(4_100_000);
    bts_check($attempt(BMS_ACCT_PASSWORD) === true, 'Once the doubled delay has passed, the correct password signs in');

    // One network trying many usernames is slowed as a whole.
    $networkD = '127.0.0.5';
    $spray = [];
    $csrf = bts_token(bts_request($site, '/admin/login.php', $spray, null, ['bind' => $networkD])['body']);
    for ($i = 0; $i < 20; $i++) {
        bts_request($site, '/admin/login.php', $spray, ['csrf_token' => $csrf, 'username' => 'nobody-' . $i, 'password' => 'guess'], ['bind' => $networkD]);
    }
    usleep(1_100_000);
    bts_request($site, '/admin/login.php', $spray, ['csrf_token' => $csrf, 'username' => 'nobody-20', 'password' => 'guess'], ['bind' => $networkD]);
    usleep(2_100_000);
    bts_request($site, '/admin/login.php', $spray, ['csrf_token' => $csrf, 'username' => 'nobody-21', 'password' => 'guess'], ['bind' => $networkD]);
    $sprayed = bts_request($site, '/admin/login.php', $spray, ['csrf_token' => $csrf, 'username' => 'kate', 'password' => BMS_ACCT_PASSWORD], ['bind' => $networkD]);
    bts_check($sprayed['status'] !== 302, 'A network that failed across many usernames is slowed for every username');
    bts_check(bms_acct_admin_login('kate', BMS_ACCT_PASSWORD, $networkB) !== [], 'That network does not slow the same account elsewhere');

    // Remembered devices are never throttled.
    $phone = 'Owner Phone';
    $remembered = bms_acct_admin_login('owner', BMS_ACCT_PASSWORD, $networkB, true, $phone);
    $deviceCookie = $remembered['bms_remember'] ?? '';
    $returning = ['bms_remember' => $deviceCookie];
    bts_check($deviceCookie !== '' && bms_acct_admin_signed_in($returning, $networkA, $phone), 'A remembered device signs in from the slowed network without a password prompt');
});

// ------------------------------------------------------------------
bms_acct_section('sessions', 'Sessions follow credential changes', static function () use ($site): void {
    global $ownerPassword;
    // Owner: change the password in one session; the other is signed out.
    $first = bms_acct_admin_login('owner', BMS_ACCT_PASSWORD, '127.0.0.6');
    $second = bms_acct_admin_login('owner', BMS_ACCT_PASSWORD, '127.0.0.7');
    bts_check($first !== [] && $second !== [] && bms_acct_admin_signed_in($second, '127.0.0.7'), 'The owner is signed in in two sessions');
    $before = $first;
    $page = bts_request($site, '/admin/user.php', $first, null, ['bind' => '127.0.0.6']);
    $response = bts_request($site, '/admin/user.php', $first, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BMS_ACCT_PASSWORD, 'new_password' => 'Changed-Passphrase-44', 'confirm_password' => 'Changed-Passphrase-44'], ['bind' => '127.0.0.6']);
    bts_check($response['status'] === 302 && password_verify('Changed-Passphrase-44', (string)bms_acct_user('owner')['password_hash']), 'The owner changes the password in session A');
    $ownerPassword = 'Changed-Passphrase-44';
    bts_check(!bms_acct_admin_signed_in($second, '127.0.0.7'), 'Session B is signed out on its next request');
    bts_check(bms_acct_admin_signed_in($first, '127.0.0.6'), 'Session A, which made the change, stays signed in');
    bts_check(!bms_acct_admin_signed_in($before, '127.0.0.6'), 'An earlier copy of session A\'s cookie is signed out too');

    // Owner: sign out all other devices from Admin.
    $third = bms_acct_admin_login('owner', $ownerPassword, '127.0.0.7');
    $page = bts_request($site, '/admin/user.php', $first, null, ['bind' => '127.0.0.6']);
    $response = bts_request($site, '/admin/user.php', $first, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], ['bind' => '127.0.0.6']);
    bts_check($third !== [] && $response['status'] === 302 && !bms_acct_admin_signed_in($third, '127.0.0.7'), 'Admin "Sign out all other devices" signs out the other session');
    bts_check(bms_acct_admin_signed_in($first, '127.0.0.6'), 'The session that signed out other devices stays signed in');

    // Commenter: password change on the public Account page.
    $a = bms_acct_account_login('alice', BMS_ACCT_PASSWORD, '127.0.0.6');
    $b = bms_acct_account_login('alice', BMS_ACCT_PASSWORD, '127.0.0.7');
    $page = bts_request($site, '/account.php', $a, null, ['bind' => '127.0.0.6']);
    bts_request($site, '/account.php', $a, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BMS_ACCT_PASSWORD, 'new_password' => 'Alice-Changed-Pass-45', 'confirm_password' => 'Alice-Changed-Pass-45'], ['bind' => '127.0.0.6']);
    bts_check($a !== [] && $b !== [] && !bms_acct_account_signed_in($b, '127.0.0.7'), 'A commenter password change signs out their other session');
    bts_check(bms_acct_account_signed_in($a, '127.0.0.6'), 'The commenter session that changed the password stays signed in');

    // Password reset by email signs out every session.
    $bobSession = bms_acct_account_login('bob', BMS_ACCT_PASSWORD, '127.0.0.6');
    $visitor = [];
    $page = bts_request($site, '/account.php?action=forgot', $visitor, null, ['bind' => '127.0.0.8']);
    $before = bms_acct_mail_files();
    bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($page['body']), 'action' => 'forgot_password', 'username_or_email' => 'bob'], ['bind' => '127.0.0.8']);
    $token = bms_acct_mail_link(bms_acct_new_mail($before), 'reset');
    $resetPage = bts_request($site, '/account.php?action=reset&token=' . $token, $visitor, null, ['bind' => '127.0.0.8']);
    bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($resetPage['body']), 'action' => 'reset_password', 'token' => $token, 'new_password' => 'Bob-Reset-Passphrase-46', 'confirm_password' => 'Bob-Reset-Passphrase-46'], ['bind' => '127.0.0.8']);
    bts_check($token !== '' && password_verify('Bob-Reset-Passphrase-46', (string)bms_acct_user('bob')['password_hash']), 'A password reset link sets a new password');
    bts_check($bobSession !== [] && !bms_acct_account_signed_in($bobSession, '127.0.0.6'), 'A password reset signs out the account\'s existing session');

    // Admin reset of a commenter's password.
    $carol = bms_acct_account_login('carol', BMS_ACCT_PASSWORD, '127.0.0.7');
    $carolId = (int)bms_acct_user('carol')['id'];
    $page = bts_request($site, '/admin/user-edit.php?id=' . $carolId, $first, null, ['bind' => '127.0.0.6']);
    bts_request($site, '/admin/user-edit.php?id=' . $carolId, $first, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => $carolId, 'new_password' => 'Carol-Temporary-Pass-47', 'confirm_password' => 'Carol-Temporary-Pass-47'], ['bind' => '127.0.0.6']);
    bts_check($carol !== [] && !bms_acct_account_signed_in($carol, '127.0.0.7'), 'An Admin password reset signs out the commenter\'s session');
    bts_check(bms_acct_admin_signed_in($first, '127.0.0.6'), 'The owner who reset it stays signed in');

    // Commenter: sign out all other devices, including remembered ones.
    $laptop = bms_acct_account_login('dave', BMS_ACCT_PASSWORD, '127.0.0.6', true, 'Dave Laptop');
    $tablet = bms_acct_account_login('dave', BMS_ACCT_PASSWORD, '127.0.0.7', true, 'Dave Tablet');
    $tabletDevice = ['bms_remember' => $tablet['bms_remember'] ?? ''];
    $page = bts_request($site, '/account.php', $laptop, null, ['bind' => '127.0.0.6', 'user_agent' => 'Dave Laptop']);
    $response = bts_request($site, '/account.php', $laptop, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], ['bind' => '127.0.0.6', 'user_agent' => 'Dave Laptop']);
    bts_check(str_contains($response['body'], 'Every other device is signed out'), 'Account "Sign out all other devices" confirms the result');
    bts_check(!bms_acct_account_signed_in($tablet, '127.0.0.7', 'Dave Tablet'), 'The other device\'s session is signed out');
    bts_check(($tabletDevice['bms_remember'] ?? '') !== '' && !bms_acct_account_signed_in($tabletDevice, '127.0.0.7', 'Dave Tablet'), 'The other device\'s remembered sign-in no longer works');
    bts_check(bms_acct_account_signed_in($laptop, '127.0.0.6', 'Dave Laptop'), 'This browser stays signed in');
    $laptopDevice = ['bms_remember' => $laptop['bms_remember'] ?? ''];
    bts_check(($laptopDevice['bms_remember'] ?? '') !== '' && bms_acct_account_signed_in($laptopDevice, '127.0.0.6', 'Dave Laptop'), 'This browser keeps its own remembered sign-in');
});

// ------------------------------------------------------------------
bms_acct_section('verification', 'Verification links', static function () use ($site, $ownerId): void {
    global $ownerPassword;
    $owner = bms_acct_admin_login('owner', $ownerPassword, '127.0.0.9');
    $register = static function (string $username) use ($site) {
        $visitor = [];
        $page = bts_request($site, '/account.php', $visitor, null, ['bind' => '127.0.0.10']);
        $before = bms_acct_mail_files();
        bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($page['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => $username, 'display_name' => ucfirst($username), 'email' => $username . '@example.test', 'password' => 'Reader-Passphrase-48', 'confirm_password' => 'Reader-Passphrase-48'], ['bind' => '127.0.0.10']);
        return bms_acct_mail_link(bms_acct_new_mail($before), 'verify');
    };

    $token = $register('latereader');
    $userId = (int)(bms_acct_user('latereader')['id'] ?? 0);
    $page = bts_request($site, '/admin/users.php', $owner, null, ['bind' => '127.0.0.9']);
    bts_request($site, '/admin/users.php', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'deactivate', 'user_id' => $userId], ['bind' => '127.0.0.9']);
    $deactivated = bms_acct_user('latereader');
    bts_check($token !== '' && ($deactivated['status'] ?? '') === 'inactive', 'The owner deactivates a pending account before it verifies');
    bts_check(bms_acct_is_null($deactivated, 'verification_token_hash'), 'Deactivating an account clears its verification link');
    $visitor = [];
    $response = bts_request($site, '/account.php?action=verify&token=' . $token, $visitor, null, ['bind' => '127.0.0.10']);
    bts_check((bms_acct_user('latereader')['status'] ?? '') === 'inactive', 'The old verification link does not reactivate a deactivated account');
    bts_check(str_contains($response['body'], 'Verification link is invalid or expired'), 'The visitor sees that the link is invalid');

    // A link an older version left on a deactivated account is refused too.
    $staleToken = bin2hex(random_bytes(32));
    global $pdo, $prefix;
    $pdo->prepare("UPDATE `{$prefix}users` SET status = 'inactive', email_verified_at = NULL, verification_token_hash = ?, verification_token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE username = 'leo'")
        ->execute([hash('sha256', $staleToken)]);
    bts_request($site, '/account.php?action=verify&token=' . $staleToken, $visitor, null, ['bind' => '127.0.0.10']);
    bts_check((bms_acct_user('leo')['status'] ?? '') === 'inactive', 'A verification link left on an inactive account does not activate it');
    $pdo->prepare("UPDATE `{$prefix}users` SET status = 'active', email_verified_at = NULL, verification_token_hash = ?, verification_token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE username = 'leo'")
        ->execute([hash('sha256', $staleToken)]);
    bts_request($site, '/account.php?action=verify&token=' . $staleToken, $visitor, null, ['bind' => '127.0.0.10']);
    bts_check((bms_acct_user('leo')['email_verified_at'] ?? null) === null, 'A verification link never applies to an account that is not pending');

    $token = $register('goodreader');
    bts_request($site, '/account.php?action=verify&token=' . $token, $visitor, null, ['bind' => '127.0.0.10']);
    $verified = bms_acct_user('goodreader');
    bts_check($token !== '' && ($verified['status'] ?? '') === 'active' && ($verified['email_verified_at'] ?? null) !== null, 'A pending account still verifies normally');
});

// ------------------------------------------------------------------
bms_acct_section('email', 'Email changes and unique addresses', static function () use ($site, $hasClaims, $sharedOldestId): void {
    global $ownerPassword;
    global $pdo, $prefix;
    $mia = bms_acct_account_login('mia', BMS_ACCT_PASSWORD, '127.0.0.11');
    $submit = static function (array $fields) use ($site, &$mia): array {
        $page = bts_request($site, '/account.php', $mia, null, ['bind' => '127.0.0.11']);
        return bts_request($site, '/account.php', $mia, ['csrf_token' => bts_token($page['body']), 'action' => 'account_details', 'username' => 'mia'] + $fields, ['bind' => '127.0.0.11']);
    };
    $submit(['email' => 'mia-new@example.test']);
    bts_check((bms_acct_user('mia')['email'] ?? '') === 'mia@example.test', 'An email change without the current password is refused');
    $submit(['email' => 'mia-new@example.test', 'current_password' => 'not-the-password']);
    bts_check((bms_acct_user('mia')['email'] ?? '') === 'mia@example.test', 'An email change with a wrong password is refused');

    $before = bms_acct_mail_files();
    $submit(['email' => 'mia-new@example.test', 'current_password' => BMS_ACCT_PASSWORD]);
    $pending = bms_acct_user('mia');
    $newMail = bms_acct_new_mail($before);
    $token = bms_acct_mail_link($newMail, 'confirm_email');
    bts_check(($pending['email'] ?? '') === 'mia@example.test' && ($pending['pending_email'] ?? '') === 'mia-new@example.test', 'With the password, the new address waits for confirmation and the current one stays');
    bts_check($token !== '' && str_contains(bms_acct_mail_text($newMail[0] ?? ''), 'To: mia-new@example.test'), 'The confirmation link goes to the new address');
    $visitor = [];
    bts_request($site, '/account.php?action=confirm_email&token=' . $token, $visitor, null, ['bind' => '127.0.0.12']);
    $confirmed = bms_acct_user('mia');
    bts_check(($confirmed['email'] ?? '') === 'mia-new@example.test' && ($confirmed['email_verified_at'] ?? null) !== null && ($confirmed['email_normalized'] ?? '') === 'mia-new@example.test' && bms_acct_is_null($confirmed, 'pending_email'), 'Opening the link applies the verified address and its unique claim');
    bts_request($site, '/account.php?action=confirm_email&token=' . $token, $visitor, null, ['bind' => '127.0.0.12']);
    bts_check((bms_acct_user('mia')['email'] ?? '') === 'mia-new@example.test', 'A used confirmation link does nothing');

    $before = bms_acct_mail_files();
    $response = $submit(['email' => 'OWNER@example.test', 'current_password' => BMS_ACCT_PASSWORD]);
    $after = bts_request($site, '/account.php', $mia, null, ['bind' => '127.0.0.11']);
    bts_check((bms_acct_user('mia')['email'] ?? '') === 'mia-new@example.test' && (bms_acct_user('mia')['pending_email'] ?? null) === null && bms_acct_new_mail($before) === [], 'An address another account uses cannot be requested, in any letter case');
    bts_check(str_contains($response['body'] . $after['body'], 'already in use by another account'), 'The person is told the address is already in use');

    // Registration with an address that is already in use.
    $visitor = [];
    $page = bts_request($site, '/account.php', $visitor, null, ['bind' => '127.0.0.13']);
    bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($page['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'copycat', 'display_name' => 'Copycat', 'email' => 'Owner@Example.test', 'password' => 'Copycat-Passphrase-49', 'confirm_password' => 'Copycat-Passphrase-49'], ['bind' => '127.0.0.13']);
    bts_check(bms_acct_user('copycat') === [], 'Registration refuses an address another account uses');

    // Admin edits.
    $owner = bms_acct_admin_login('owner', $ownerPassword, '127.0.0.14');
    $carol = bms_acct_user('carol');
    $page = bts_request($site, '/admin/user-edit.php?id=' . $carol['id'], $owner, null, ['bind' => '127.0.0.14']);
    $edit = ['csrf_token' => bts_token($page['body']), 'action' => 'update_account', 'user_id' => $carol['id'], 'username' => 'carol', 'display_name' => 'Carol', 'status' => 'active', 'profile_visibility' => 'public', 'email_verified' => '1'];
    bts_request($site, '/admin/user-edit.php?id=' . $carol['id'], $owner, $edit + ['email' => 'mia-new@example.test'], ['bind' => '127.0.0.14']);
    bts_check((bms_acct_user('carol')['email'] ?? '') === 'carol@example.test', 'Admin cannot give an account an address another account uses');
    bts_request($site, '/admin/user-edit.php?id=' . $carol['id'], $owner, $edit + ['email' => 'carol-new@example.test'], ['bind' => '127.0.0.14']);
    bts_check((bms_acct_user('carol')['email'] ?? '') === 'carol-new@example.test', 'Admin still changes another account\'s address directly');

    $self = ['csrf_token' => $edit['csrf_token'], 'action' => 'update_account', 'user_id' => bms_acct_user('owner')['id'], 'username' => 'owner', 'display_name' => 'Owner', 'status' => 'active', 'profile_visibility' => 'public', 'email_verified' => '1'];
    $selfPath = '/admin/user-edit.php?id=' . bms_acct_user('owner')['id'];
    bts_request($site, $selfPath, $owner, $self + ['email' => 'owner-moved@example.test'], ['bind' => '127.0.0.14']);
    bts_check((bms_acct_user('owner')['email'] ?? '') === 'owner@example.test', 'The owner\'s own address cannot be changed in Admin without the current password');
    bts_request($site, $selfPath, $owner, $self + ['email' => 'owner-moved@example.test', 'current_password' => $ownerPassword], ['bind' => '127.0.0.14']);
    bts_check((bms_acct_user('owner')['email'] ?? '') === 'owner-moved@example.test', 'With the current password the owner changes it');

    $page = bts_request($site, '/admin/user.php', $owner, null, ['bind' => '127.0.0.14']);
    bts_request($site, '/admin/user.php', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'account_details', 'username' => 'owner', 'email' => 'owner-again@example.test'], ['bind' => '127.0.0.14']);
    bts_check((bms_acct_user('owner')['email'] ?? '') === 'owner-moved@example.test' && (bms_acct_user('owner')['pending_email'] ?? null) === null, 'Admin Account details refuses an email change without the current password');

    // Legacy shared addresses: deterministic recovery and System Check.
    $visitor = [];
    $page = bts_request($site, '/account.php?action=forgot', $visitor, null, ['bind' => '127.0.0.15']);
    $before = bms_acct_mail_files();
    bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($page['body']), 'action' => 'forgot_password', 'username_or_email' => 'shared@example.test'], ['bind' => '127.0.0.15']);
    $resetFor = bms_acct_row('password_reset_tokens', 'used_at IS NULL ORDER BY id DESC');
    bts_check(bms_acct_new_mail($before) !== [] && (int)($resetFor['user_id'] ?? 0) === $sharedOldestId, 'Recovery by a shared address reaches the oldest active account');
    $check = bts_request($site, '/admin/system-check.php', $owner, null, ['bind' => '127.0.0.14']);
    bts_check(str_contains($check['body'], 'Account email addresses') && str_contains($check['body'], 'shared-first, shared-second'), 'System Check names the accounts that share an address');
    $shared = [bms_acct_user('shared-first'), bms_acct_user('shared-second')];
    bts_check(($shared[0]['email'] ?? '') === 'shared@example.test' && ($shared[1]['email'] ?? '') === 'Shared@Example.test', 'Shared addresses are left exactly as stored');

    // The database refuses a second claim on one address.
    $refused = false;
    if ($hasClaims) {
        try {
            $pdo->prepare("UPDATE `{$prefix}users` SET email_normalized = 'mia-new@example.test' WHERE username = 'bob'")->execute();
        } catch (PDOException $e) {
            $refused = true;
        }
    }
    bts_check($refused, 'A unique index holds one claim per normalized address');
});

// ------------------------------------------------------------------
bms_acct_section('comments', 'Comment limits', static function () use ($site): void {
    global $ownerPassword;
    $heidi = bms_acct_account_login('heidi', BMS_ACCT_PASSWORD, '127.0.0.16');
    $statuses = [];
    for ($i = 1; $i <= 6; $i++) {
        $statuses[] = bms_acct_comment($heidi, '127.0.0.16', 'Heidi comment ' . $i)['status'];
    }
    $last = bms_acct_comment($heidi, '127.0.0.16', 'Heidi comment 7');
    bts_check(array_slice($statuses, 0, 5) === [200, 200, 200, 200, 200], 'A commenter can post several comments in a row');
    bts_check($statuses[5] === 429 && $last['status'] === 429 && str_contains($last['body'], 'Try again in about'), 'The sixth comment in ten minutes is refused with a clear message');
    $heidiId = (int)bms_acct_user('heidi')['id'];
    bts_check(bms_acct_count('comments', 'user_id = ?', [$heidiId]) === 5, 'Refused comments are not stored');

    $network = '127.0.0.17';
    foreach (['erin', 'frank'] as $name) {
        $jar = bms_acct_account_login($name, BMS_ACCT_PASSWORD, $network);
        for ($i = 1; $i <= 5; $i++) {
            bms_acct_comment($jar, $network, ucfirst($name) . ' comment ' . $i);
        }
    }
    $grace = bms_acct_account_login('grace', BMS_ACCT_PASSWORD, $network);
    bts_check(bms_acct_comment($grace, $network, 'Grace from the same network')['status'] === 429, 'Ten comments from one network in ten minutes stop further comments from it');
    $graceElsewhere = bms_acct_account_login('grace', BMS_ACCT_PASSWORD, '127.0.0.18');
    bts_check(bms_acct_comment($graceElsewhere, '127.0.0.18', 'Grace from another network')['status'] === 200, 'The same commenter can comment from another network');

    $owner = bms_acct_admin_login('owner', $ownerPassword, $network);
    $ownerStatuses = [];
    for ($i = 1; $i <= 7; $i++) {
        $ownerStatuses[] = bms_acct_comment($owner, $network, 'Owner reply ' . $i)['status'];
    }
    bts_check($ownerStatuses === array_fill(0, 7, 200), 'The site owner is not limited');
});

// ------------------------------------------------------------------
bms_acct_section('first-comment', 'First comment hold', static function () use ($site): void {
    global $ownerPassword;
    $ivan = bms_acct_account_login('ivan', BMS_ACCT_PASSWORD, '127.0.0.19');
    bms_acct_comment($ivan, '127.0.0.19', 'Ivan first comment');
    bts_check((bms_acct_row('comments', "body = 'Ivan first comment'")['status'] ?? '') === 'approved', 'By default a first comment follows the normal approval setting');

    $owner = bms_acct_admin_login('owner', $ownerPassword, '127.0.0.20');
    $page = bts_request($site, '/admin/registration.php', $owner, null, ['bind' => '127.0.0.20']);
    bts_check(str_contains($page['body'], 'name="comments_hold_first_comment"'), 'Registration settings offer the first-comment hold');
    bts_request($site, '/admin/registration.php', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'save_settings', 'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_honeypot_enabled' => '1', 'comments_hold_first_comment' => '1'], ['bind' => '127.0.0.20']);
    bts_check((bms_acct_row('settings', "setting_key = 'comments_hold_first_comment'")['setting_value'] ?? '') === '1', 'The owner turns the hold on');

    $kate = bms_acct_account_login('kate', BMS_ACCT_PASSWORD, '127.0.0.21');
    $response = bms_acct_comment($kate, '127.0.0.21', 'Kate first comment');
    bms_acct_comment($kate, '127.0.0.21', 'Kate second comment');
    bts_check((bms_acct_row('comments', "body = 'Kate first comment'")['status'] ?? '') === 'pending' && str_contains($response['body'], 'Comment saved for review.'), 'A new commenter\'s first comment waits for review');
    bts_check((bms_acct_row('comments', "body = 'Kate second comment'")['status'] ?? '') === 'pending', 'Their comments keep waiting until one is approved');
    bms_acct_comment($ivan, '127.0.0.19', 'Ivan later comment');
    bts_check((bms_acct_row('comments', "body = 'Ivan later comment'")['status'] ?? '') === 'approved', 'A commenter with an approved comment is not held');

    $commentId = (int)(bms_acct_row('comments', "body = 'Kate first comment'")['id'] ?? 0);
    $page = bts_request($site, '/admin/comments.php?status=pending', $owner, null, ['bind' => '127.0.0.20']);
    bts_request($site, '/admin/comments.php?status=pending', $owner, ['csrf_token' => bts_token($page['body']), 'moderation_action' => 'approve', 'comment_id' => $commentId], ['bind' => '127.0.0.20']);
    bms_acct_comment($kate, '127.0.0.21', 'Kate third comment');
    bts_check((bms_acct_row('comments', "body = 'Kate third comment'")['status'] ?? '') === 'approved', 'After the owner approves one, the commenter\'s comments show right away');
    bts_check(str_contains(bts_request($site, '/admin/registration.php', $owner, null, ['bind' => '127.0.0.20'])['body'], 'After that, their comments show right away.'), 'The Registration screen says so too');
});

// ------------------------------------------------------------------
bms_acct_section('own-reset', 'Resetting your own password in Admin', static function () use ($site, $ownerId): void {
    global $ownerPassword;
    $session = bms_acct_admin_login('owner', $ownerPassword, '127.0.0.50');
    $other = bms_acct_admin_login('owner', $ownerPassword, '127.0.0.51');
    bts_check($session !== [] && $other !== [], 'The owner is signed in in two sessions');
    $page = bts_request($site, '/admin/user-edit.php?id=' . $ownerId, $session, null, ['bind' => '127.0.0.50']);
    bts_check(str_contains($page['body'], 'name="reset_current_password"'), 'Admin → Accounts asks for your current password when you reset your own');
    $before = (string)bms_acct_user('owner')['password_hash'];
    $form = ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => $ownerId, 'new_password' => 'Owner-Reset-Passphrase-48', 'confirm_password' => 'Owner-Reset-Passphrase-48'];
    bts_request($site, '/admin/user-edit.php?id=' . $ownerId, $session, $form, ['bind' => '127.0.0.50']);
    $result = bts_request($site, '/admin/user-edit.php?id=' . $ownerId, $session, null, ['bind' => '127.0.0.50']);
    bts_check((string)bms_acct_user('owner')['password_hash'] === $before && str_contains($result['body'], 'Enter your current password to reset your own password.'), 'Your own reset without the current password changes nothing');
    bts_request($site, '/admin/user-edit.php?id=' . $ownerId, $session, $form + ['reset_current_password' => 'Not-The-Owner-Password-1'], ['bind' => '127.0.0.50']);
    bts_check((string)bms_acct_user('owner')['password_hash'] === $before, 'Your own reset with a wrong current password changes nothing');
    bts_check(bms_acct_admin_signed_in($other, '127.0.0.51'), 'Refused resets leave other sessions signed in');
    bts_request($site, '/admin/user-edit.php?id=' . $ownerId, $session, $form + ['reset_current_password' => $ownerPassword], ['bind' => '127.0.0.50']);
    bts_check(password_verify('Owner-Reset-Passphrase-48', (string)bms_acct_user('owner')['password_hash']), 'Your own reset with the current password sets the new password');
    $ownerPassword = 'Owner-Reset-Passphrase-48';
    bts_check(bms_acct_admin_signed_in($session, '127.0.0.50') && !bms_acct_admin_signed_in($other, '127.0.0.51'), 'The reset keeps this session and signs out the other one');

    // Resetting another account's password still needs no current password.
    $erinId = (int)bms_acct_user('erin')['id'];
    $page = bts_request($site, '/admin/user-edit.php?id=' . $erinId, $session, null, ['bind' => '127.0.0.50']);
    bts_check(!str_contains($page['body'], 'name="reset_current_password"'), 'Resetting another account does not ask for your password');
    bts_request($site, '/admin/user-edit.php?id=' . $erinId, $session, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => $erinId, 'new_password' => 'Erin-Temporary-Pass-48', 'confirm_password' => 'Erin-Temporary-Pass-48'], ['bind' => '127.0.0.50']);
    bts_check(password_verify('Erin-Temporary-Pass-48', (string)bms_acct_user('erin')['password_hash']), 'The owner can still reset another account\'s password');
});

// ------------------------------------------------------------------
bms_acct_section('sign-in-messages', 'Public sign-in reveals no account state', static function () use ($site, $pdo, $prefix, $hash): void {
    $seedState = $pdo->prepare("INSERT INTO `{$prefix}users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'commenter', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $seedState->execute(['pendingnew', 'Pending New', 'pendingnew@example.test', null, $hash, 'pending']);
    $seedState->execute(['pendingowner', 'Pending Owner', 'pendingowner@example.test', gmdate('Y-m-d H:i:s'), $hash, 'pending']);
    $seedState->execute(['retired', 'Retired', 'retired@example.test', gmdate('Y-m-d H:i:s'), $hash, 'inactive']);
    $notice = static function (string $html): string {
        return preg_match('/<div class="account-notice[^"]*"[^>]*>(.*?)<\/div>/s', $html, $match) === 1 ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    };
    $attempt = static function (string $username, string $password, string $ip) use ($site, $notice): array {
        $jar = [];
        $page = bts_request($site, '/account.php', $jar, null, ['bind' => $ip]);
        $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => $username, 'password' => $password], ['bind' => $ip]);
        return ['status' => $response['status'], 'notice' => $notice($response['body'])];
    };
    $cases = [
        'an unknown username' => ['nobody-here', BMS_ACCT_PASSWORD],
        'a wrong password' => ['frank', 'Not-Franks-Password-1'],
        'a pending, unverified account' => ['pendingnew', BMS_ACCT_PASSWORD],
        'a pending account awaiting approval' => ['pendingowner', BMS_ACCT_PASSWORD],
        'an inactive account' => ['retired', BMS_ACCT_PASSWORD],
    ];
    $messages = [];
    $network = 60;
    foreach ($cases as $label => [$username, $password]) {
        $address = '127.0.0.' . $network++;
        $before = bms_acct_sign_in_attempts($address, $username);
        $result = $attempt($username, $password, $address);
        $messages[$label] = $result['notice'];
        bts_check($result['status'] === 200 && $result['notice'] !== '', 'Sign-in with ' . $label . ' fails');
        bts_check(bms_acct_sign_in_attempts($address, $username) === $before + 1, 'Sign-in with ' . $label . ' counts as a failed attempt');
        bts_check(preg_match('/pending|awaiting|waiting for|verify the account|inactive|that account/i', $result['notice']) !== 1, 'Sign-in with ' . $label . ' says nothing about the account\'s state');
    }
    bts_check(count(array_unique($messages)) === 1, 'Every failed sign-in shows the same message (' . implode(' | ', array_map(static fn(string $label, string $message): string => $label . ': ' . $message, array_keys($messages), $messages)) . ')');
    bts_check(str_contains((string)reset($messages), 'request a new verification link'), 'The shared message points new accounts to the verification link');

    // Attempts with pending and inactive usernames count toward the
    // network limit: past it, even a correct password waits.
    // Twenty failures from one network are free; the next ones wait one
    // and then two seconds, so these are spaced to be counted. Six
    // usernames keep each one under its own per-username limit.
    $ip = '127.0.0.70';
    $rotation = ['pendingnew', 'pendingowner', 'retired', 'ghost-one', 'ghost-two', 'ghost-three'];
    $recordedBefore = bms_acct_sign_in_attempts($ip);
    for ($i = 0; $i < 22; $i++) {
        if ($i === 20) {
            usleep(1200000);
        } elseif ($i === 21) {
            usleep(2200000);
        }
        $attempt($rotation[$i % count($rotation)], BMS_ACCT_PASSWORD, $ip);
    }
    bts_check(bms_acct_sign_in_attempts($ip) === $recordedBefore + 22, 'Every pending, inactive, and unknown attempt is recorded by the throttle');
    bts_check(bms_acct_account_login('grace', BMS_ACCT_PASSWORD, $ip) === [], 'After many pending, inactive, and unknown attempts, the network is slowed for every username');
    bts_check(bms_acct_account_login('grace', BMS_ACCT_PASSWORD, '127.0.0.71') !== [], 'The same account still signs in from another network');

    // A pending account holder still has a path: the resend form, which
    // answers the same way for every username.
    $before = bms_acct_mail_files();
    $visitor = [];
    $page = bts_request($site, '/account.php', $visitor, null, ['bind' => '127.0.0.72']);
    bts_check(str_contains($page['body'], 'name="action" value="resend_verification"'), 'The sign-in page offers the verification resend form');
    $pending = bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($page['body'], 'resend_verification'), 'action' => 'resend_verification', 'username_or_email' => 'pendingnew'], ['bind' => '127.0.0.72']);
    $unknown = bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($page['body'], 'resend_verification'), 'action' => 'resend_verification', 'username_or_email' => 'nobody-here'], ['bind' => '127.0.0.73']);
    $sent = bms_acct_new_mail($before);
    bts_check($notice($pending['body']) !== '' && $notice($pending['body']) === $notice($unknown['body']), 'The resend form answers the same for a pending and an unknown username');
    bts_check(count($sent) === 1 && str_contains(bms_acct_mail_text($sent[0]), 'pendingnew@example.test') && bms_acct_mail_link($sent, 'verify') !== '', 'The pending account receives a fresh verification link');
});

if (bts_failed() && is_file($root . '/http.log')) {
    fwrite(STDERR, "HTTP server log (tail):\n" . substr((string)file_get_contents($root . '/http.log'), -3000) . "\n");
}
bts_finish('Accounts runtime test');
