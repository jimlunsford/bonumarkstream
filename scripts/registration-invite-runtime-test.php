<?php
/**
 * Invite codes and registrations sent at once: HTTP regression test
 * (Work 66B).
 *
 * On a disposable install where registration needs an invite code, two
 * visitors send the registration form with the same code at the same
 * moment. The test holds a lock that makes every new account wait, so both
 * registrations are under way together before either creates its account.
 *
 * - With a single-use code, one account is created. The other registration
 *   is told the code has already been used and creates no account, and the
 *   code shows one use.
 * - With a code for two uses, both accounts are created, and the code shows
 *   two uses.
 * - A registration that fails after its code is checked, such as one whose
 *   username is taken, leaves the code's use for the next registration.
 *
 * BMS_REGISTRATION_INVITE_TEST_SOURCE optionally selects the application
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

$source = rtrim((string)getenv('BMS_REGISTRATION_INVITE_TEST_SOURCE') ?: dirname(__DIR__), '/');
const RI_PASSWORD = 'Invite-Race-Passphrase-66';
const RI_USED = 'Invite code has already been used.';

/** A new active invite code with $uses uses; returns its id and code. */
function ri_invite(string $site, int $uses): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/registration.php';
        $code = bms_registration_generate_invite_code();
        $pdo->prepare('INSERT INTO `' . $prefix . "registration_invites` (code_hash, code_hint, label, max_uses, used_count, expires_at, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 0, NULL, 'active', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([bms_registration_invite_code_hash($code), bms_registration_invite_hint($code), 'Invite for ' . (int)$arguments['uses'], (int)$arguments['uses']]);
        bts_out(['id' => (int)$pdo->lastInsertId(), 'code' => $code]);
        PHP, ['uses' => $uses]);
}

/** How many times the invite $id has been used. */
function ri_used(string $site, int $id): int
{
    return (int)(bts_row($site, 'registration_invites', 'id = ?', [$id])['used_count'] ?? -1);
}

/** Which of $usernames have an account. */
function ri_accounts(string $site, array $usernames): array
{
    $statement = bts_pdo()->prepare('SELECT username FROM `' . bts_site($site)['prefix'] . 'users` WHERE username IN (' . implode(',', array_fill(0, count($usernames), '?')) . ') ORDER BY username');
    $statement->execute(array_values($usernames));
    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/** The registration form of a new visitor, filled in for $username with $code: the visitor's cookies and the form. */
function ri_form(string $site, string $username, string $code): array
{
    $jar = [];
    $page = bts_request($site, '/account.php', $jar);
    return [$jar, ['csrf_token' => bts_token($page['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => $username,
        'display_name' => ucfirst($username), 'email' => $username . '@example.test', 'password' => RI_PASSWORD, 'confirm_password' => RI_PASSWORD, 'invite_code' => $code]];
}

/** The text of a page, in one line. */
function ri_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/**
 * Send the registration forms so that all of them are under way at the same
 * moment, while a lock makes every new account wait, and let them go once
 * all of them are waiting: for the lock, or for each other. Each form is
 * sent once the ones before it wait, so a server process busy with one
 * never holds the next unread. Returns whether all of them waited, and each
 * answer's status and text.
 *
 * @param list<array{0:array,1:array}> $registrations
 * @return array{waited:bool,answers:list<array{status:int,text:string}>}
 */
function ri_at_once(string $site, array $registrations): array
{
    $info = bts_site($site);
    $lock = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // A locking read of the whole table, at REPEATABLE READ, also locks the
    // gap a new account goes in: each new account waits.
    $lock->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $lock->beginTransaction();
    $lock->query('SELECT id FROM `' . $info['prefix'] . 'users` FOR UPDATE')->fetchAll();

    // A registration waits to create its account, or to count a use of the code.
    $waiting = '/^\s*(?:INSERT\s+INTO\s+`?' . preg_quote($info['prefix'] . 'users', '/') . '`?\s*\(|UPDATE\s+`?' . preg_quote($info['prefix'] . 'registration_invites', '/') . '`?\s)/i';
    $sockets = [];
    $waited = true;
    try {
        foreach ($registrations as [$jar, $form]) {
            $socket = stream_socket_client('tcp://' . $info['address'], $error, $message, 5);
            if ($socket === false) {
                throw new RuntimeException('Cannot reach the test site: ' . $message);
            }
            $body = http_build_query($form);
            $cookie = implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($jar), $jar));
            fwrite($socket, "POST {$info['path']}/account.php HTTP/1.0\r\nHost: {$info['address']}\r\nCookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
            $sockets[] = $socket;
            $all = false;
            for ($deadline = microtime(true) + 30; !$all && microtime(true) < $deadline;) {
                $count = 0;
                foreach ($lock->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $count += preg_match($waiting, (string)($row['Info'] ?? '')) === 1 ? 1 : 0;
                }
                $all = $count >= count($sockets);
                if (!$all) {
                    usleep(20000);
                }
            }
            $waited = $waited && $all;
        }
    } finally {
        $lock->rollBack();
    }
    $answers = [];
    foreach ($sockets as $socket) {
        stream_set_timeout($socket, 60);
        $raw = (string)stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $answers[] = ['status' => preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $match) === 1 ? (int)$match[1] : 0, 'text' => ri_text($body)];
    }
    return ['waited' => $waited, 'answers' => $answers];
}

$site = bts_site_start(['source' => $source, 'config' => [
    'registration_mode' => 'invite', 'registration_require_email_verification' => '0', 'registration_require_admin_approval' => '0',
]]);

bts_section('A single-use invite code lets in one of two registrations sent at once', static function () use ($site): void {
    $invite = ri_invite($site, 1);
    $usernames = ['racer-one', 'racer-two'];
    $result = ri_at_once($site, [ri_form($site, $usernames[0], $invite['code']), ri_form($site, $usernames[1], $invite['code'])]);
    bts_check($result['waited'], 'Both registrations are under way at the same moment');
    $created = ri_accounts($site, $usernames);
    bts_check(count($created) === 1, 'One account is created (' . count($created) . ' were: ' . implode(', ', $created) . ')');
    $told = array_values(array_filter($result['answers'], static fn(array $answer): bool => str_contains($answer['text'], RI_USED)));
    bts_check(count($told) === 1, 'The other registration is told the code has already been used');
    $signedIn = array_values(array_filter($result['answers'], static fn(array $answer): bool => $answer['status'] === 302));
    bts_check(count($signedIn) === 1, 'The registration that got the code signs its new account in');
    bts_check(ri_used($site, $invite['id']) === 1, 'The code shows one use (' . ri_used($site, $invite['id']) . ')');
});

bts_section('An invite code with two uses lets in both registrations sent at once', static function () use ($site): void {
    $invite = ri_invite($site, 2);
    $usernames = ['pair-one', 'pair-two'];
    $result = ri_at_once($site, [ri_form($site, $usernames[0], $invite['code']), ri_form($site, $usernames[1], $invite['code'])]);
    bts_check($result['waited'], 'Both registrations are under way at the same moment');
    bts_check(ri_accounts($site, $usernames) === $usernames, 'Both accounts are created');
    bts_check(ri_used($site, $invite['id']) === 2, 'The code shows two uses (' . ri_used($site, $invite['id']) . ')');
    $form = ri_form($site, 'pair-three', $invite['code']);
    $third = bts_request($site, '/account.php', $form[0], $form[1]);
    bts_check(str_contains(ri_text($third['body']), RI_USED) && ri_accounts($site, ['pair-three']) === [], 'A third registration with the code is told it has already been used');
});

bts_section('A registration that fails after its code is checked leaves the code\'s use', static function () use ($site): void {
    $invite = ri_invite($site, 1);
    $form = ri_form($site, 'owner', $invite['code']);
    $form[1]['email'] = 'someone-else@example.test';
    $taken = bts_request($site, '/account.php', $form[0], $form[1]);
    bts_check(str_contains(ri_text($taken['body']), 'That username is already taken.'), 'A registration for a username that is taken is refused');
    bts_check(ri_used($site, $invite['id']) === 0, 'The code shows no use (' . ri_used($site, $invite['id']) . ')');
    $form = ri_form($site, 'latecomer', $invite['code']);
    $next = bts_request($site, '/account.php', $form[0], $form[1]);
    bts_check($next['status'] === 302 && ri_accounts($site, ['latecomer']) === ['latecomer'], 'The next registration with the code creates its account');
    bts_check(ri_used($site, $invite['id']) === 1, 'The code then shows one use (' . ri_used($site, $invite['id']) . ')');
});

bts_finish('Registration invite regression');
