<?php
/**
 * Current password checks: HTTP regression test (Work 66B).
 *
 * On a disposable install whose requests come through a listed proxy that
 * names the visitor's address, accounts type their current password where a
 * change asks for it.
 *
 * - One account may type 5 wrong current passwords in 15 minutes, from any
 *   network. A sixth check is refused, even with the right password, with a
 *   message that says how long to wait, and changes nothing. The checks it
 *   refuses do not count: once the 5 wrong ones are 15 minutes old, the
 *   right password works again.
 * - One network may type 10 wrong current passwords in 15 minutes, for any
 *   accounts, where every IPv6 address of one /64 is the same network. Past
 *   them, a check from that network is refused for any Commenter; a check
 *   from another network is not.
 * - The owner's account has only its own limit (Work 71): Commenters who
 *   use up their network's checks do not refuse the owner's on it, and the
 *   owner's sixth check in 15 minutes is still refused.
 * - A right current password does not count.
 * - Every place that asks for the current password is limited: changing the
 *   password, the email address or the username on the account page and in
 *   Admin → Account, and changing your own email address or resetting your own
 *   password in the account editor.
 * - A new username needs the current password (Work 93): the form says so,
 *   without it nothing changes, and the form sent back as it came needs none.
 * - Before the rate limit store exists, the current password is still
 *   checked, without a limit.
 *
 * BMS_CURRENT_PASSWORD_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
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

$source = rtrim((string)getenv('BMS_CURRENT_PASSWORD_TEST_SOURCE') ?: dirname(__DIR__), '/');

const CP_PASSWORD = 'Current-Pass-Limit-66';
const CP_LIMITED = 'Too many wrong current passwords. Try again in about 15 minutes.';
const CP_WRONG = 'Current password did not match.';

/** The text of a page, in one line. */
function cp_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** The part of a page's text around the first notice it shows, for a check's label. */
function cp_excerpt(string $text, string ...$markers): string
{
    foreach ([...$markers, CP_LIMITED, CP_WRONG, 'Password updated.', 'Enter your current password', 'Account details'] as $marker) {
        $at = strpos($text, $marker);
        if ($at !== false) {
            return substr($text, $at, 90);
        }
    }
    return substr($text, 0, 90);
}

/** The text of the first Admin notice on a page, or ''. */
function cp_flash(string $html): string
{
    return preg_match('/<div class="flash notice (?:success|error|warning|info)"[^>]*>.*?<p>(.*?)<\/p>/s', $html, $match) === 1 ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8')) : '';
}

/** Request options for a visitor at $client, through the listed proxy. */
function cp_from(string $client): array
{
    return ['headers' => ['X-Forwarded-For: ' . $client]];
}

/** Add an active Commenter with the test's password; returns its id. */
function cp_commenter(string $site, string $username): int
{
    return (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], ucfirst((string)$arguments['username']), $arguments['username'] . '@example.test', password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['username' => $username, 'password' => CP_PASSWORD]);
}

/** The stored password hash, email address and username of an account. */
function cp_account(string $site, int $id): array
{
    $row = bts_row($site, 'users', 'id = ?', [$id]);
    return ['password_hash' => (string)($row['password_hash'] ?? ''), 'email' => (string)($row['email'] ?? ''), 'username' => (string)($row['username'] ?? '')];
}

/** Removes every hit, so a section starts with no limit reached. */
function cp_clear(string $site): void
{
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'throttle_hits`');
}

/** The id of the newest hit so far. */
function cp_newest(string $site): int
{
    return (int)bts_pdo()->query('SELECT COALESCE(MAX(id), 0) FROM `' . bts_site($site)['prefix'] . 'throttle_hits`')->fetchColumn();
}

/** Moves the current password checks up to id $upTo 16 minutes into the past, as if that time had passed for them alone. */
function cp_age(string $site, int $upTo): void
{
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "throttle_hits` SET hit_at = hit_at - INTERVAL 960 SECOND WHERE bucket = 'current_password' AND id <= ?")->execute([$upTo]);
}

/** Change the password on the account page; returns the text of the page that answers. */
function cp_account_password(string $site, array &$jar, string $client, string $current, string $new): string
{
    $page = bts_request($site, '/account.php', $jar, null, cp_from($client));
    $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => $current, 'new_password' => $new, 'confirm_password' => $new], cp_from($client));
    return cp_text($response['body']);
}

/** Change the email address on the account page; returns the text of the page that answers. */
function cp_account_email(string $site, array &$jar, string $client, string $username, string $current, string $email): string
{
    $page = bts_request($site, '/account.php', $jar, null, cp_from($client));
    $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'account_details'), 'action' => 'account_details', 'username' => $username, 'email' => $email, 'current_password' => $current], cp_from($client));
    if ($response['status'] === 302) {
        $response = bts_request($site, '/account.php', $jar, null, cp_from($client));
    }
    return cp_text($response['body']);
}

/**
 * Post an Admin form on the screen at $path, with the fields of its form
 * that holds $marker, when given, and $fields over them. Returns the notice
 * of the page that answers.
 */
function cp_admin(string $site, array &$jar, string $client, string $path, array $fields, string $marker = ''): string
{
    $page = bts_request($site, $path, $jar, null, cp_from($client));
    $form = ($marker !== '' ? bts_form_fields($page['body'], $marker) : []);
    $form = array_merge($form, ['csrf_token' => bts_token($page['body'])], $fields);
    $response = bts_request($site, $path, $jar, $form, cp_from($client));
    if ($response['status'] === 302) {
        $response = bts_request($site, $path, $jar, null, cp_from($client));
    }
    return cp_flash($response['body']);
}

$site = bts_site_start(['source' => $source, 'config' => ['trusted_proxies' => ['127.0.0.1']]]);
$ownerId = (int)(bts_row($site, 'users', 'username = ?', ['owner'])['id'] ?? 0);

bts_section('One account may type five wrong current passwords in 15 minutes', static function () use ($site): void {
    cp_clear($site);
    $id = cp_commenter($site, 'alice');
    $before = cp_account($site, $id);
    $here = '198.51.100.1';
    $elsewhere = '203.0.113.9';
    $jar = bts_login($site, 'alice', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from($here)]);
    $other = bts_login($site, 'alice', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from($elsewhere)]);

    $answers = [];
    for ($try = 1; $try <= 5; $try++) {
        $answers[] = cp_account_password($site, $jar, $here, 'Wrong-Guess-' . $try . '-66', 'Alice-New-Pass-66');
    }
    $taken = cp_newest($site);
    bts_check(count(array_filter($answers, static fn(string $text): bool => str_contains($text, CP_WRONG))) === 5, 'Five wrong current passwords are each told they did not match');

    $refused = cp_account_password($site, $jar, $here, CP_PASSWORD, 'Alice-New-Pass-66');
    bts_check(str_contains($refused, CP_LIMITED), 'The sixth check, with the right password, is refused and says to wait about 15 minutes (' . cp_excerpt($refused) . ')');
    bts_check(cp_account($site, $id) === $before, 'The refused check leaves the password as it was');
    $fromElsewhere = cp_account_password($site, $other, $elsewhere, CP_PASSWORD, 'Alice-New-Pass-66');
    bts_check(str_contains($fromElsewhere, CP_LIMITED), 'The account is refused from another network too (' . cp_excerpt($fromElsewhere) . ')');
    for ($try = 1; $try <= 4; $try++) {
        cp_account_password($site, $jar, $here, 'Wrong-Again-' . $try . '-66', 'Alice-New-Pass-66');
    }
    bts_check(cp_account($site, $id) === $before, 'Five more refused checks leave the password as it was');

    cp_commenter($site, 'bob');
    $bob = bts_login($site, 'bob', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from($here)]);
    $bobAnswer = cp_account_password($site, $bob, $here, CP_PASSWORD, 'Bob-New-Pass-66');
    bts_check(str_contains($bobAnswer, 'Password updated.'), 'Another account on the same network changes its password (' . cp_excerpt($bobAnswer) . ')');

    // The refused checks are newer than the five wrong ones. Had they
    // counted, five of them would still be in the window.
    cp_age($site, $taken);
    $later = cp_account_password($site, $jar, $here, CP_PASSWORD, 'Alice-New-Pass-66');
    bts_check(str_contains($later, 'Password updated.'), 'Once the five wrong checks are 15 minutes old, the right password changes the password: the refused checks did not count (' . cp_excerpt($later) . ')');
});

bts_section('One network may type ten wrong current passwords in 15 minutes, an IPv6 /64 counting as one', static function () use ($site): void {
    cp_clear($site);
    $wrong = [];
    foreach (['carol' => '2001:db8:66b:10::1', 'dave' => '2001:db8:66b:10::2'] as $username => $client) {
        cp_commenter($site, $username);
        $jar = bts_login($site, $username, CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from($client)]);
        for ($try = 1; $try <= 5; $try++) {
            $wrong[] = cp_account_password($site, $jar, $client, 'Wrong-Guess-' . $try . '-66', ucfirst($username) . '-New-Pass-66');
        }
    }
    bts_check(count(array_filter($wrong, static fn(string $text): bool => str_contains($text, CP_WRONG))) === 10, 'Two accounts type five wrong current passwords each, from two addresses of one /64, and each is told it did not match');

    $erinId = cp_commenter($site, 'erin');
    $before = cp_account($site, $erinId);
    $sameNetwork = bts_login($site, 'erin', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from('2001:db8:66b:10::3')]);
    $otherNetwork = bts_login($site, 'erin', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from('2001:db8:66b:11::1')]);
    $refused = cp_account_password($site, $sameNetwork, '2001:db8:66b:10::3', CP_PASSWORD, 'Erin-New-Pass-66');
    bts_check(str_contains($refused, CP_LIMITED), 'A third account, from a third address of that /64, is refused even with the right password (' . cp_excerpt($refused) . ')');
    bts_check(cp_account($site, $erinId) === $before, 'The refused check leaves its password as it was');
    $allowed = cp_account_password($site, $otherNetwork, '2001:db8:66b:11::1', CP_PASSWORD, 'Erin-New-Pass-66');
    bts_check(str_contains($allowed, 'Password updated.'), 'The same account, from another /64, changes its password (' . cp_excerpt($allowed) . ')');
});

bts_section('The owner\'s checks are limited for the owner\'s account only', static function () use ($site, $ownerId): void {
    cp_clear($site);
    $wrong = [];
    foreach (['henry' => '2001:db8:71:20::1', 'iris' => '2001:db8:71:20::2'] as $username => $client) {
        cp_commenter($site, $username);
        $jar = bts_login($site, $username, CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from($client)]);
        for ($try = 1; $try <= 5; $try++) {
            $wrong[] = cp_account_password($site, $jar, $client, 'Wrong-Guess-' . $try . '-71', ucfirst($username) . '-New-Pass-71');
        }
    }
    bts_check(count(array_filter($wrong, static fn(string $text): bool => str_contains($text, CP_WRONG))) === 10, 'Two Commenters type five wrong current passwords each, from one /64');
    cp_commenter($site, 'jack');
    $neighbor = bts_login($site, 'jack', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from('2001:db8:71:20::3')]);
    $refused = cp_account_password($site, $neighbor, '2001:db8:71:20::3', CP_PASSWORD, 'Jack-New-Pass-71');
    bts_check(str_contains($refused, CP_LIMITED), 'A third Commenter on that /64 is refused: Commenters keep the network\'s limit (' . cp_excerpt($refused) . ')');

    $here = '2001:db8:71:20::4';
    $stored = cp_account($site, $ownerId);
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => cp_from($here)]);
    $change = static fn(string $current): string => cp_admin($site, $owner, $here, '/admin/user.php', ['action' => 'password', 'current_password' => $current, 'new_password' => 'Owner-New-Pass-71', 'confirm_password' => 'Owner-New-Pass-71']);
    $answers = [];
    for ($try = 1; $try <= 5; $try++) {
        $answers[] = $change('Wrong-Guess-' . $try . '-71');
    }
    $told = count(array_filter($answers, static fn(string $text): bool => str_contains($text, CP_WRONG)));
    bts_check($told === 5, 'The owner, on the same /64, types five wrong current passwords in Admin → Account, and each is told it did not match: the network\'s checks are not the owner\'s (' . $told . ' were)');
    $limited = $change(BTS_OWNER_PASSWORD);
    bts_check(str_contains($limited, CP_LIMITED), 'The owner\'s sixth check, with the right password, is refused by the owner\'s own limit (' . cp_excerpt($limited) . ')');
    bts_check(cp_account($site, $ownerId) === $stored, 'The owner\'s password is as it was');
});

bts_section('A right current password does not count', static function () use ($site): void {
    cp_clear($site);
    cp_commenter($site, 'frank');
    $here = '198.51.100.20';
    $jar = bts_login($site, 'frank', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from($here)]);
    $password = CP_PASSWORD;
    $changed = 0;
    for ($change = 1; $change <= 6; $change++) {
        $next = 'Frank-Pass-' . $change . '-66';
        if (str_contains(cp_account_password($site, $jar, $here, $password, $next), 'Password updated.')) {
            $changed++;
            $password = $next;
        }
    }
    bts_check($changed === 6, 'Six password changes in a row, each with the right current password, all succeed (' . $changed . ' did)');
    $answers = [];
    for ($try = 1; $try <= 5; $try++) {
        $answers[] = cp_account_password($site, $jar, $here, 'Wrong-Guess-' . $try . '-66', 'Frank-Pass-9-66');
    }
    bts_check(count(array_filter($answers, static fn(string $text): bool => str_contains($text, CP_WRONG))) === 5, 'After them, five wrong current passwords are each told they did not match: the right ones did not count');
});

bts_section('Every place that asks for the current password is limited', static function () use ($site, $ownerId): void {
    $here = '198.51.100.30';
    $editor = '/admin/user-edit.php?id=' . $ownerId;
    $places = [
        'Changing the password on the account page' => [CP_WRONG, static fn(array &$jar, string $password): string => cp_account_password($site, $jar, $here, $password, 'Owner-New-Pass-66')],
        'Changing the email address on the account page' => ['Enter your current password to change your email address.', static fn(array &$jar, string $password): string => cp_account_email($site, $jar, $here, 'owner', $password, 'owner-new@example.test')],
        'Changing the username on the account page' => ['Enter your current password to change your username.', static fn(array &$jar, string $password): string => cp_account_email($site, $jar, $here, 'renamed', $password, 'owner@example.test')],
        'Changing the username in Admin → Account' => ['Enter your current password to change your username.', static fn(array &$jar, string $password): string => cp_admin($site, $jar, $here, '/admin/user.php', ['username' => 'renamed', 'current_password' => $password], 'value="account_details"')],
        'Changing the password in Admin → Account' => [CP_WRONG, static fn(array &$jar, string $password): string => cp_admin($site, $jar, $here, '/admin/user.php', ['action' => 'password', 'current_password' => $password, 'new_password' => 'Owner-New-Pass-66', 'confirm_password' => 'Owner-New-Pass-66'])],
        'Changing the email address in Admin → Account' => ['Enter your current password to change your email address.', static fn(array &$jar, string $password): string => cp_admin($site, $jar, $here, '/admin/user.php', ['action' => 'account_details', 'username' => 'owner', 'email' => 'owner-new@example.test', 'current_password' => $password])],
        'Changing your own email address in the account editor' => ['Enter your current password to change your own email address.', static fn(array &$jar, string $password): string => cp_admin($site, $jar, $here, $editor, ['action' => 'update_account', 'email' => 'owner-new@example.test', 'current_password' => $password], 'value="update_account"')],
        'Resetting your own password in the account editor' => ['Enter your current password to reset your own password.', static fn(array &$jar, string $password): string => cp_admin($site, $jar, $here, $editor, ['action' => 'reset_password', 'new_password' => 'Owner-New-Pass-66', 'confirm_password' => 'Owner-New-Pass-66', 'reset_current_password' => $password], 'value="reset_password"')],
    ];
    $stored = cp_account($site, $ownerId);
    foreach ($places as $place => [$wrongAnswer, $submit]) {
        cp_clear($site);
        $jar = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => cp_from($here)]);
        $answers = [];
        for ($try = 1; $try <= 5; $try++) {
            $answers[] = $submit($jar, 'Wrong-Guess-' . $try . '-66');
        }
        $told = count(array_filter($answers, static fn(string $text): bool => str_contains($text, $wrongAnswer)));
        bts_check($told === 5, $place . ': five wrong current passwords are each refused with "' . $wrongAnswer . '" (' . $told . ' were)');
        $refused = $submit($jar, BTS_OWNER_PASSWORD);
        bts_check(str_contains($refused, CP_LIMITED), $place . ': the sixth check, with the right password, is refused and says to wait (' . cp_excerpt($refused) . ')');
        $after = cp_account($site, $ownerId);
        bts_check($after === $stored, $place . ': the refused check changes nothing of the account');
        if ($after !== $stored) {
            // Put the owner back as they were, so the next place starts the same way.
            bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'users` SET password_hash = ?, email = ?, username = ? WHERE id = ?')->execute([$stored['password_hash'], $stored['email'], $stored['username'], $ownerId]);
        }
    }
});

bts_section('A new username needs the current password', static function () use ($site, $ownerId): void {
    cp_clear($site);
    $here = '198.51.100.35';
    $commenter = cp_commenter($site, 'nora');
    $editor = '/admin/user-edit.php?id=';
    foreach (['the account page' => ['/account.php', $commenter, 'nora', CP_PASSWORD], 'Admin → Account' => ['/admin/user.php', $ownerId, 'owner', BTS_OWNER_PASSWORD], 'the account editor' => [$editor . $ownerId, $ownerId, 'owner', BTS_OWNER_PASSWORD]] as $place => [$path, $id, $username, $password]) {
        [$action, $own] = $place === 'the account editor' ? ['update_account', 'your own username'] : ['account_details', 'your username'];
        $jar = bts_login($site, $username, $password, ['request' => cp_from($here)] + ($path === '/account.php' ? ['path' => $path] : []));
        $send = static function (array $fields) use ($site, &$jar, $here, $path, $action): string {
            $form = bts_form_fields(bts_request($site, $path, $jar, null, cp_from($here))['body'], 'value="' . $action . '"');
            $response = bts_request($site, $path, $jar, $fields + $form, cp_from($here));
            return cp_text($response['status'] === 302 ? bts_request($site, $path, $jar, null, cp_from($here))['body'] : $response['body']);
        };
        $is = static fn(): array => array_intersect_key(cp_account($site, $id), ['username' => 1, 'email' => 1]);
        $was = $is();
        bts_check(preg_match('/Needed only to change (?:your|the|your own) username or (?:(?:your|the) )?email address\./', cp_text(bts_request($site, $path, $jar, null, cp_from($here))['body'])) === 1, 'On ' . $place . ', the form says what the password is needed for');
        bts_check(preg_match('/Account (?:details|updated)/', $send([])) === 1 && $is() === $was, 'On ' . $place . ', the form sent as it came needs no password');
        $answer = $send(['username' => $username . '-two']);
        bts_check(str_contains($answer, 'Enter your current password to change ' . $own . '.') && $is() === $was, 'On ' . $place . ', a new username without the password is refused, and nothing changes');
        $answer = $send(['username' => $username . '-two', 'email' => '']);
        bts_check(str_contains($answer, 'Enter your current password to change ' . $own . ($action === 'update_account' ? ' and email address.' : ' and your email address.')) && $is() === $was, 'On ' . $place . ', a refusal of both names both');
        $send(['username' => ucfirst($username) . '-Two', 'current_password' => $password]);
        bts_check_same($is(), ['email' => $was['email'], 'username' => $username . '-two'], 'On ' . $place . ', with the password it is the new one, and the address');
        $send(['username' => $username, 'current_password' => $password]);
        bts_check_same($is(), $was, 'On ' . $place . ', it can be changed back, and the address');
    }
    // A name stored in another form is put right by a save, as before.
    $reader = bts_login($site, 'nora', CP_PASSWORD, ['request' => cp_from($here), 'path' => '/account.php']);
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "users` SET username = 'Nora Four' WHERE id = ?")->execute([$commenter]);
    bts_request($site, '/account.php', $reader, bts_form_fields(bts_request($site, '/account.php', $reader, null, cp_from($here))['body'], 'value="account_details"'), cp_from($here));
    bts_check_same(cp_account($site, $commenter)['username'], 'nora-four', 'A name stored as “Nora Four” is the one to sign in with after a save:');
    // Another account's name, in the account editor.
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => cp_from($here)]);
    $page = bts_request($site, $editor . $commenter, $owner, null, cp_from($here))['body'];
    bts_request($site, $editor . $commenter, $owner, ['username' => 'nora-three'] + bts_form_fields($page, 'value="update_account"'), cp_from($here));
    bts_check(!str_contains($page, 'name="current_password"') && cp_account($site, $commenter)['username'] === 'nora-three', 'The owner changes a commenter\'s in the account editor without one, as before');
});

bts_section('Before the rate limit store exists, the current password is still checked', static function () use ($site): void {
    cp_clear($site);
    $id = cp_commenter($site, 'grace');
    $prefix = bts_site($site)['prefix'];
    $here = '198.51.100.40';
    $jar = bts_login($site, 'grace', CP_PASSWORD, ['path' => '/account.php', 'request' => cp_from($here)]);
    $before = cp_account($site, $id);
    bts_pdo()->exec('RENAME TABLE `' . $prefix . 'throttle_hits` TO `' . $prefix . 'throttle_hits_away`');
    try {
        $answers = [];
        for ($try = 1; $try <= 6; $try++) {
            $answers[] = cp_account_password($site, $jar, $here, 'Wrong-Guess-' . $try . '-66', 'Grace-New-Pass-66');
        }
        $told = count(array_filter($answers, static fn(string $text): bool => str_contains($text, CP_WRONG)));
        bts_check($told === 6 && cp_account($site, $id) === $before, 'Six wrong current passwords are each told they did not match, and change nothing (' . $told . ' were)');
        $right = cp_account_password($site, $jar, $here, CP_PASSWORD, 'Grace-New-Pass-66');
        bts_check(str_contains($right, 'Password updated.'), 'The right current password changes the password (' . cp_excerpt($right) . ')');
    } finally {
        bts_pdo()->exec('RENAME TABLE `' . $prefix . 'throttle_hits_away` TO `' . $prefix . 'throttle_hits`');
    }
});

bts_finish('Current password limit regression');
