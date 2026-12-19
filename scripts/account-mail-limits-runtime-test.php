<?php
/**
 * Account mail limits: HTTP regression test (Work 66B).
 *
 * On a disposable install with mail captured by a fake Sendmail program,
 * every request comes through a listed proxy that names the visitor's
 * address, so each request can come from its own network.
 *
 * - Password reset requests and verification email resends are limited per
 *   account and per network: at most 5 an hour for one account, however a
 *   request names it (its username in another case, with a character
 *   around it, or its email address), and at most 5 an hour from one
 *   network, where every IPv6 address of one /64 is the same network. A
 *   refused password reset gets the usual answer and sends nothing; a
 *   refused resend gets the usual answer when the account's limit refuses
 *   it, and "try again later" when the network's does. A password reset
 *   request its limit refuses counts against its network, not the account.
 * - Registration creates at most 10 accounts a day from one network; a
 *   registration that fails takes none of them.
 * - The site sends at most 50 verification emails a day, at registration
 *   and on request together: past them, registration is refused before an
 *   account is created, and a resend sends nothing.
 * - Email address changes are limited to 5 a day for one account and 5 a
 *   day from one network, counted once the password is checked: a change
 *   to an address another account has counts, so an account cannot test
 *   addresses without limit. Registration still says when an address is in
 *   use. The owner's account has only its own limit (Work 71): Commenters
 *   who use up their network's changes do not refuse the owner's on it.
 * - A password reset request or a resend whose text holds an @ names that
 *   email address and finds an account by its address only; other text
 *   finds one by its username only. An address such as sam@example.test
 *   never reaches the account named sam-example.test (Work 66C).
 * - A verification email resend that cannot be sent gets the usual answer,
 *   is written to the error log, and leaves the link already sent working
 *   (Work 71).
 *
 * BMS_ACCOUNT_MAIL_LIMITS_TEST_SOURCE optionally selects the application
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

$source = rtrim((string)getenv('BMS_ACCOUNT_MAIL_LIMITS_TEST_SOURCE') ?: dirname(__DIR__), '/');

const AML_RESET_ANSWER = 'If an account matches that information, a password reset email has been sent.';
const AML_RESEND_ANSWER = 'If that account is pending email verification, a fresh verification link has been sent.';
const AML_RESEND_REFUSED = 'Too many verification email requests. Try again later.';
const AML_REGISTERED = 'Account created. Check your email to verify the account before signing in.';
const AML_IN_USE = 'That email address is already in use by another account.';
const AML_PASSWORD = 'Limits-Passphrase-66';

// A fake Sendmail program captures every message as a file. While the file
// "refuse" is in the mail folder, it takes each message and fails instead.
$mail = bts_temp_dir('mail');
$sendmail = $mail . '/capture-sendmail';
file_put_contents($sendmail, "#!/bin/sh\nif [ -f " . escapeshellarg($mail . '/refuse') . " ]; then\n  cat > /dev/null\n  echo 'Mail server refused the message.' >&2\n  exit 75\nfi\n"
    . "n=\$(date +%s%N)\ncat > " . escapeshellarg($mail) . "/message-\$n.eml\nexit 0\n");
chmod($sendmail, 0700);

/** The recipient of each message captured so far, oldest first. */
function aml_mail(): array
{
    global $mail;
    clearstatcache();
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    $recipients = [];
    foreach ($files as $file) {
        $recipients[] = preg_match('/^To:\s*(.+)$/mi', (string)file_get_contents($file), $match) === 1 ? trim($match[1]) : '';
    }
    return $recipients;
}

/** The text of each message captured so far, oldest first. */
function aml_messages(): array
{
    global $mail;
    clearstatcache();
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    return array_map(static fn(string $file): string => (string)file_get_contents($file), $files);
}

/** The recipients of the messages captured after the first $before. */
function aml_mail_since(int $before): array
{
    return array_slice(aml_mail(), $before);
}

/**
 * Post one account page form as a visitor at $client, through the listed
 * proxy that the test's requests come from. Returns the response.
 */
function aml_account(string $site, string $client, string $action, array $fields, string $view = ''): array
{
    $jar = [];
    $options = ['headers' => ['X-Forwarded-For: ' . $client]];
    $page = bts_request($site, '/account.php' . $view, $jar, null, $options);
    $token = in_array($action, ['register', 'resend_verification'], true) ? bts_token($page['body'], $action) : bts_token($page['body']);
    return bts_request($site, '/account.php', $jar, ['csrf_token' => $token, 'action' => $action] + $fields, $options);
}

/** Ask for a password reset as a visitor at $client. */
function aml_reset(string $site, string $client, string $identifier): array
{
    return aml_account($site, $client, 'forgot_password', ['username_or_email' => $identifier], '?action=forgot');
}

/** Ask for a new verification email as a visitor at $client. */
function aml_resend(string $site, string $client, string $identifier): array
{
    return aml_account($site, $client, 'resend_verification', ['username_or_email' => $identifier]);
}

/** Add an account that waits for email verification. */
function aml_pending(string $site, string $username): int
{
    return (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, NULL, ?, 'commenter', 'pending', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['username'] . '@example.test', password_hash('Pending-Passphrase-66', PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['username' => $username]);
}

/** The id of the newest hit so far. */
function aml_newest(string $site): int
{
    return (int)bts_run($site, 'bts_out((int)$pdo->query(\'SELECT COALESCE(MAX(id), 0) FROM `\' . $prefix . \'throttle_hits`\')->fetchColumn());');
}

/**
 * Moves the hits of $bucket up to id $upTo an hour and more into the past,
 * as if that hour had passed for them alone.
 */
function aml_age(string $site, string $bucket, int $upTo): void
{
    bts_run($site, '$pdo->prepare(\'UPDATE `\' . $prefix . \'throttle_hits` SET hit_at = hit_at - INTERVAL 3700 SECOND WHERE bucket = ? AND id <= ?\')->execute([$arguments[\'bucket\'], $arguments[\'id\']]); bts_out(true);', ['bucket' => $bucket, 'id' => $upTo]);
}

/** Removes every hit, so a section starts with no limit reached. */
function aml_clear(string $site): void
{
    bts_run($site, '$pdo->exec(\'DELETE FROM `\' . $prefix . \'throttle_hits`\'); bts_out(true);');
}

/** Register $username as a visitor at $client; $match false sends a confirmation that differs. */
function aml_register(string $site, string $client, string $username, bool $match = true, string $email = ''): array
{
    return aml_account($site, $client, 'register', ['company_url' => '', 'username' => $username, 'display_name' => ucfirst($username), 'email' => $email !== '' ? $email : $username . '@example.test',
        'password' => AML_PASSWORD, 'confirm_password' => $match ? AML_PASSWORD : 'Other-Passphrase-66']);
}

/** Add an account named $username with the address $email and the status $status. */
function aml_named(string $site, string $username, string $email, string $status): void
{
    bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, IF(? = 'active', UTC_TIMESTAMP(), NULL), ?, 'commenter', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['email'], $arguments['status'], password_hash('Named-Passphrase-66', PASSWORD_DEFAULT), $arguments['status']]);
        bts_out(true);
        PHP, ['username' => $username, 'email' => $email, 'status' => $status]);
}

/** The text of a page's notices, in one line. */
function aml_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Add an active commenter with the test's password; returns its id. */
function aml_commenter(string $site, string $username): int
{
    return (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['username'] . '@example.test', password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['username' => $username, 'password' => AML_PASSWORD]);
}

/**
 * Sign $username in on the account page as a visitor at $client and ask to
 * change its email address to $email. Returns the page that answers.
 */
function aml_change_email(string $site, string $client, string $username, string $password, string $email): string
{
    $options = ['headers' => ['X-Forwarded-For: ' . $client]];
    $jar = bts_login($site, $username, $password, ['path' => '/account.php', 'request' => $options]);
    $page = bts_request($site, '/account.php', $jar, null, $options);
    $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'account_details'), 'action' => 'account_details', 'username' => $username, 'email' => $email, 'current_password' => $password], $options);
    if ($response['status'] === 302) {
        $response = bts_request($site, '/account.php', $jar, null, $options);
    }
    return aml_text($response['body']);
}

$site = bts_site_start(['source' => $source, 'config' => [
    'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Limits Fixture',
    'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
    'trusted_proxies' => ['127.0.0.1'],
], 'accounts' => ['reader' => 'commenter', 'writer' => 'commenter']]);

bts_section('Password reset requests are limited per account, however a request names it', static function () use ($site): void {
    aml_clear($site);
    $before = count(aml_mail());
    $names = ['owner', 'Owner', 'owner!', 'OWNER.', ' owner ', 'owner@example.test'];
    $answers = [];
    foreach ($names as $index => $name) {
        $answers[] = aml_reset($site, '198.51.100.' . ($index + 1), $name)['body'];
        if ($index === 4) {
            $taken = aml_newest($site);
        }
    }
    $sent = aml_mail_since($before);
    bts_check($sent === array_fill(0, 5, 'owner@example.test'), 'Five requests for the owner, each spelled its own way and from its own network, send five emails (' . count($sent) . ' sent)');
    bts_check(count(array_filter($answers, static fn(string $body): bool => str_contains($body, AML_RESET_ANSWER))) === 6, 'The sixth, as "owner@example.test", sends nothing and gets the same answer as the others');
    aml_reset($site, '198.51.100.6', 'reader');
    bts_check(aml_mail_since($before + 5) === ['reader@example.test'], 'Another account asked for from the sixth network gets its email');

    // A refused request counts against its network, not the account.
    for ($network = 10; $network < 20; $network++) {
        aml_reset($site, '198.51.100.' . $network, 'owner');
    }
    bts_check(count(aml_mail_since($before)) === 6, 'Ten more requests for the owner, from ten other networks, send nothing');
    aml_age($site, 'password_reset', $taken);
    aml_reset($site, '198.51.100.50', 'owner');
    bts_check(aml_mail_since($before + 6) === ['owner@example.test'], 'Once the first five are an hour old, a request for the owner sends its email: the ten it refused did not count against the account');
});

bts_section('Password reset requests are limited per network, an IPv6 /64 counting as one', static function () use ($site): void {
    aml_clear($site);
    $before = count(aml_mail());
    for ($address = 1; $address <= 5; $address++) {
        aml_reset($site, '2001:db8:66b:1::' . $address, 'nobody-' . $address);
    }
    $refused = aml_reset($site, '2001:db8:66b:1::6', 'writer');
    bts_check(aml_mail_since($before) === [] && str_contains($refused['body'], AML_RESET_ANSWER), 'After five requests from five addresses of one /64, a sixth from that /64 sends nothing and gets the same answer');
    aml_reset($site, '2001:db8:66b:2::1', 'writer');
    bts_check(aml_mail_since($before) === ['writer@example.test'], 'A request from another /64 sends its email');

    aml_clear($site);
    $before = count(aml_mail());
    for ($request = 1; $request <= 5; $request++) {
        aml_reset($site, '203.0.113.9', 'nobody-' . $request);
    }
    $taken = aml_newest($site);
    for ($request = 1; $request <= 6; $request++) {
        aml_reset($site, '203.0.113.9', 'writer');
    }
    aml_age($site, 'password_reset', $taken);
    aml_reset($site, '203.0.113.9', 'writer');
    bts_check(aml_mail_since($before) === [], 'A network that keeps asking stays refused once its first five requests are an hour old: the six it made since count against it');
    aml_reset($site, '203.0.113.10', 'writer');
    bts_check(aml_mail_since($before) === ['writer@example.test'], 'The account it named gets its email when another network asks');
});

bts_section('Verification email resends are limited per account, however a request names it', static function () use ($site): void {
    aml_clear($site);
    aml_pending($site, 'newcomer');
    $before = count(aml_mail());
    $names = ['newcomer', 'NewComer', 'newcomer!', '.newcomer', 'NEWCOMER@example.test', 'newcomer@example.test'];
    $answers = [];
    foreach ($names as $index => $name) {
        $answers[] = aml_resend($site, '192.0.2.' . ($index + 1), $name)['body'];
    }
    $sent = aml_mail_since($before);
    bts_check($sent === array_fill(0, 5, 'newcomer@example.test'), 'Five resends for a pending account, each spelled its own way and from its own network, send five emails (' . count($sent) . ' sent)');
    bts_check(count(array_filter($answers, static fn(string $body): bool => str_contains($body, AML_RESEND_ANSWER))) === 6, 'The sixth sends nothing and gets the usual answer');
    aml_pending($site, 'latecomer');
    aml_resend($site, '192.0.2.6', 'latecomer');
    bts_check(aml_mail_since($before + 5) === ['latecomer@example.test'], 'Another pending account asked for from the sixth network gets its email');
});

bts_section('Verification email resends are limited per network, an IPv6 /64 counting as one', static function () use ($site): void {
    aml_clear($site);
    aml_pending($site, 'waiting');
    $before = count(aml_mail());
    $answers = [];
    for ($address = 1; $address <= 5; $address++) {
        $answers[] = aml_resend($site, '2001:db8:66b:3::' . $address, 'nobody-' . $address)['body'];
    }
    bts_check(count(array_filter($answers, static fn(string $body): bool => str_contains($body, AML_RESEND_ANSWER))) === 5, 'Five resends from five addresses of one /64 each get the usual answer');
    $refused = aml_resend($site, '2001:db8:66b:3::6', 'waiting');
    bts_check(str_contains($refused['body'], AML_RESEND_REFUSED) && aml_mail_since($before) === [], 'A sixth from that /64 is refused: ' . AML_RESEND_REFUSED);
    $other = aml_resend($site, '2001:db8:66b:4::1', 'waiting');
    bts_check(str_contains($other['body'], AML_RESEND_ANSWER) && aml_mail_since($before) === ['waiting@example.test'], 'A resend from another /64 sends its email');
});

bts_section('A verification email that cannot be sent leaves the link already sent working', static function () use ($site, $mail): void {
    aml_clear($site);
    $id = aml_pending($site, 'unsent');
    $before = count(aml_mail());
    aml_resend($site, '2001:db8:71:30::1', 'unsent');
    $first = aml_messages()[$before] ?? '';
    $link = preg_match('~account\.php\?action=verify&token=([a-f0-9]+)~', $first, $match) === 1 ? $match[1] : '';
    bts_check(aml_mail_since($before) === ['unsent@example.test'] && $link !== '', 'A resend sends a verification link');

    $root = bts_site($site)['root'];
    clearstatcache(true, $root . '/http.log');
    $logged = (int)@filesize($root . '/http.log');
    touch($mail . '/refuse');
    try {
        $failed = aml_resend($site, '2001:db8:71:31::1', 'unsent');
    } finally {
        unlink($mail . '/refuse');
    }
    $text = aml_text($failed['body']);
    bts_check(str_contains($text, AML_RESEND_ANSWER), 'A resend whose email cannot be sent gets the usual answer');
    bts_check(!str_contains($text, 'Sendmail') && !str_contains($text, 'exit code') && !str_contains($text, 'refused the message'), 'The answer does not show the mail error');
    bts_check(aml_mail_since($before) === ['unsent@example.test'], 'Nothing more is sent');
    clearstatcache(true, $root . '/http.log');
    $log = substr((string)@file_get_contents($root . '/http.log'), $logged);
    bts_check(preg_match('/Bonumark Stream mail error \[verification-resend\]: Sendmail failed/', $log) === 1, 'The failed send is written to the error log');

    $jar = [];
    $verified = bts_request($site, '/account.php?action=verify&token=' . $link, $jar);
    $row = bts_row($site, 'users', 'id = ?', [$id]);
    bts_check($verified['status'] < 500 && trim((string)($row['email_verified_at'] ?? '')) !== '', 'The link sent before the failed resend still verifies the account');
});

bts_section('Registration creates at most 10 accounts a day from one network', static function () use ($site): void {
    aml_clear($site);
    $failed = aml_register($site, '2001:db8:66b:5::1', 'mistyped', false);
    bts_check(!str_contains($failed['body'], AML_REGISTERED) && bts_row($site, 'users', 'username = ?', ['mistyped']) === [], 'A registration that fails creates no account');
    $created = 0;
    for ($account = 1; $account <= 10; $account++) {
        $created += str_contains(aml_register($site, '2001:db8:66b:5::' . ($account + 1), 'joiner' . $account)['body'], AML_REGISTERED) ? 1 : 0;
    }
    bts_check($created === 10, 'Ten registrations from addresses of one /64 each create an account, the failed one taking none of the ten (' . $created . ' created)');
    $refused = aml_register($site, '2001:db8:66b:5::99', 'joiner11');
    bts_check(str_contains(aml_text($refused['body']), 'Too many accounts were created from this network in the last day. Try again later.') && bts_row($site, 'users', 'username = ?', ['joiner11']) === [],
        'The eleventh from that /64 is refused and creates no account');
    $other = aml_register($site, '2001:db8:66b:6::1', 'joiner11');
    bts_check(str_contains($other['body'], AML_REGISTERED), 'A registration from another network creates its account');
    $inUse = aml_register($site, '2001:db8:66b:7::1', 'copycat', true, 'reader@example.test');
    bts_check(str_contains(aml_text($inUse['body']), AML_IN_USE), 'Registration still says when an email address is in use');
});

bts_section('The site sends at most 50 verification emails a day', static function () use ($site): void {
    aml_clear($site);
    // 48 verification emails were sent today.
    bts_run($site, "require_once bms_root_path('app/throttle.php');\nfor (\$i = 0; \$i < 48; \$i++) {\n    bms_throttle_record('verification_mail', ['site'], 86400);\n}\nbts_out(true);");
    $before = count(aml_mail());
    $first = aml_register($site, '198.51.100.101', 'fortyninth');
    $second = aml_register($site, '198.51.100.102', 'fiftieth');
    bts_check(str_contains($first['body'], AML_REGISTERED) && str_contains($second['body'], AML_REGISTERED) && aml_mail_since($before) === ['fortyninth@example.test', 'fiftieth@example.test'],
        'The 49th and 50th verification emails of the day are sent at registration');
    $refused = aml_register($site, '198.51.100.103', 'fiftyfirst');
    bts_check(str_contains(aml_text($refused['body']), 'The site has sent as many verification emails as it can in a day. Try again later.') && bts_row($site, 'users', 'username = ?', ['fiftyfirst']) === [] && count(aml_mail_since($before)) === 2,
        'The next registration is refused before it creates an account');
    $resend = aml_resend($site, '198.51.100.104', 'fiftieth');
    bts_check(str_contains($resend['body'], AML_RESEND_ANSWER) && count(aml_mail_since($before)) === 2, 'A resend gets the usual answer and sends nothing');
});

bts_section('Email address changes are limited per account and per network, 5 a day each', static function () use ($site): void {
    aml_clear($site);
    aml_commenter($site, 'mover');
    $before = count(aml_mail());
    $answers = [];
    for ($change = 1; $change <= 5; $change++) {
        $answers[] = aml_change_email($site, '198.51.100.' . (110 + $change), 'mover', AML_PASSWORD, 'mover' . $change . '@example.test');
    }
    // Each change also tells the current address (Work 71), so confirmations
    // are counted by the new addresses they go to.
    $confirmations = count(array_filter($answers, static fn(string $text): bool => str_contains($text, 'to confirm your new email address')));
    $sent = array_values(array_filter(aml_mail_since($before), static fn(string $to): bool => $to !== 'mover@example.test'));
    bts_check($confirmations === 5 && $sent === ['mover1@example.test', 'mover2@example.test', 'mover3@example.test', 'mover4@example.test', 'mover5@example.test'], 'Five email changes for one account, from five networks, each send a confirmation (' . $confirmations . ')');
    $afterFive = count(aml_mail());
    $refused = aml_change_email($site, '198.51.100.120', 'mover', AML_PASSWORD, 'mover6@example.test');
    bts_check(str_contains($refused, 'Too many email address changes in the last day. Try again later.') && count(aml_mail()) === $afterFive, 'The sixth for that account is refused and sends nothing');

    // An account testing which addresses have accounts.
    aml_commenter($site, 'prober');
    $probes = [];
    foreach (['owner@example.test', 'reader@example.test', 'writer@example.test', 'mover@example.test', 'newcomer@example.test'] as $index => $address) {
        $probes[] = aml_change_email($site, '198.51.100.' . (130 + $index), 'prober', AML_PASSWORD, $address);
    }
    bts_check(count(array_filter($probes, static fn(string $text): bool => str_contains($text, AML_IN_USE))) === 5, 'Five changes to addresses other accounts have each say the address is in use');
    $sixth = aml_change_email($site, '198.51.100.140', 'prober', AML_PASSWORD, 'joiner1@example.test');
    bts_check(str_contains($sixth, 'Too many email address changes in the last day. Try again later.') && !str_contains($sixth, AML_IN_USE), 'The sixth is refused without saying whether the address is in use');

    // Five accounts behind one network.
    $before = count(aml_mail());
    for ($account = 1; $account <= 6; $account++) {
        aml_commenter($site, 'neighbor' . $account);
    }
    $answers = [];
    for ($account = 1; $account <= 6; $account++) {
        $answers[] = aml_change_email($site, '2001:db8:66b:8::' . $account, 'neighbor' . $account, AML_PASSWORD, 'neighbor' . $account . '-new@example.test');
    }
    $sent = array_values(array_filter(aml_mail_since($before), static fn(string $to): bool => str_ends_with($to, '-new@example.test')));
    bts_check(count($sent) === 5 && str_contains($answers[5], 'Too many email address changes in the last day. Try again later.'), 'Of six accounts changing their address from one /64, five send a confirmation and the sixth is refused (' . count($sent) . ' sent)');
});

bts_section('The owner\'s email changes are limited for the owner\'s account only', static function () use ($site): void {
    aml_clear($site);
    $before = count(aml_mail());
    for ($account = 1; $account <= 5; $account++) {
        aml_commenter($site, 'resident' . $account);
        aml_change_email($site, '2001:db8:71:9::' . $account, 'resident' . $account, AML_PASSWORD, 'resident' . $account . '-new@example.test');
    }
    $sent = aml_mail_since($before);
    bts_check(count(array_filter($sent, static fn(string $to): bool => str_ends_with($to, '-new@example.test'))) === 5, 'Five Commenters on one /64 change their address, and each is sent a confirmation');
    aml_commenter($site, 'resident6');
    $refused = aml_change_email($site, '2001:db8:71:9::6', 'resident6', AML_PASSWORD, 'resident6-new@example.test');
    bts_check(str_contains($refused, 'Too many email address changes in the last day. Try again later.'), 'A sixth Commenter on that /64 is refused: Commenters keep the network\'s limit');

    $confirmations = 0;
    for ($change = 1; $change <= 5; $change++) {
        $before = count(aml_mail());
        $answer = aml_change_email($site, '2001:db8:71:9::' . (10 + $change), 'owner', BTS_OWNER_PASSWORD, 'owner' . $change . '@example.test');
        if (str_contains($answer, 'to confirm your new email address') && in_array('owner' . $change . '@example.test', aml_mail_since($before), true)) {
            $confirmations++;
        }
    }
    bts_check($confirmations === 5, 'The owner, on the same /64, changes the owner\'s address five times, and each is sent a confirmation: the network\'s changes are not the owner\'s (' . $confirmations . ')');
    $before = count(aml_mail());
    $sixth = aml_change_email($site, '2001:db8:71:9::20', 'owner', BTS_OWNER_PASSWORD, 'owner6@example.test');
    bts_check(str_contains($sixth, 'Too many email address changes in the last day. Try again later.') && !in_array('owner6@example.test', aml_mail_since($before), true), 'The owner\'s sixth change in a day is refused by the owner\'s own limit and sends nothing');
});

bts_section('Text with an @ names an email address only; other text, a username only', static function () use ($site): void {
    aml_clear($site);
    // Usernames that an address turns into when it is read as a username.
    aml_named($site, 'sam-example.test', 'sam-elsewhere@example.test', 'active');
    aml_named($site, 'sam', 'sam@example.test', 'active');
    aml_named($site, 'kim-example.test', 'kim-elsewhere@example.test', 'active');
    aml_named($site, 'dana-example.test', 'dana-elsewhere@example.test', 'pending');
    aml_named($site, 'dana', 'dana@example.test', 'pending');
    aml_named($site, 'lee-example.test', 'lee-elsewhere@example.test', 'pending');

    $before = count(aml_mail());
    aml_reset($site, '198.51.100.201', 'sam@example.test');
    bts_check_same(aml_mail_since($before), ['sam@example.test'], 'A password reset for sam@example.test reaches the account with that address, not the one named sam-example.test');
    $before = count(aml_mail());
    $answer = aml_reset($site, '198.51.100.202', 'kim@example.test');
    bts_check(aml_mail_since($before) === [] && str_contains($answer['body'], AML_RESET_ANSWER), 'A password reset for kim@example.test, which no account has, sends nothing, though an account is named kim-example.test');
    $before = count(aml_mail());
    aml_reset($site, '198.51.100.203', 'sam-example.test');
    bts_check_same(aml_mail_since($before), ['sam-elsewhere@example.test'], 'A password reset for the username sam-example.test reaches that account');
    $before = count(aml_mail());
    aml_reset($site, '198.51.100.204', 'example.test');
    bts_check(aml_mail_since($before) === [], 'Text without an @ is not matched against addresses');

    $before = count(aml_mail());
    aml_resend($site, '198.51.100.205', 'dana@example.test');
    bts_check_same(aml_mail_since($before), ['dana@example.test'], 'A resend for dana@example.test reaches the pending account with that address, not the one named dana-example.test');
    $before = count(aml_mail());
    $answer = aml_resend($site, '198.51.100.206', 'lee@example.test');
    bts_check(aml_mail_since($before) === [] && str_contains($answer['body'], AML_RESEND_ANSWER), 'A resend for lee@example.test, which no account has, sends nothing, though a pending account is named lee-example.test');
    $before = count(aml_mail());
    aml_resend($site, '198.51.100.207', 'Lee-Example.Test');
    bts_check_same(aml_mail_since($before), ['lee-elsewhere@example.test'], 'A resend for the username lee-example.test, in another case, reaches that account');
});

bts_finish('Account mail limits runtime test');
