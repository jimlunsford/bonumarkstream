<?php
/**
 * Rate limits share one database store: database regression test (Work 64A).
 *
 * Every rate limit keeps its hits in one table, throttle_hits; see
 * _bonumark_stream/app/throttle.php. On disposable installs this test checks:
 *
 * - Each limit trips where it always has, with the answer it has always
 *   given: sign-in on the account page, registration, verification email
 *   resends, password reset requests, comments, likes, and the Remote API
 *   per token and per client address. These checks use only HTTP and the
 *   tables earlier versions have, so BMS_THROTTLE_TEST_SOURCE can point at
 *   a checkout of an earlier commit to see the same answers there. Where
 *   Work 64A changed an answer, a tree with the shared store is checked for
 *   the new one and an earlier tree for the old: a like over the limit gets
 *   HTTP 429 with Retry-After, where it got HTTP 422, and every Remote API
 *   429 carries Retry-After. Mobile
 *   sharing, ActivityPub lookups and inbound ActivityPub activities trip in
 *   service-worker-runtime-test.php, activitypub-inbox-limits-test.php and
 *   api-database-smoke-test.php.
 * - The store: a limit of N lets N hits in; a refused hit is removed unless
 *   the limit counts refused requests; settled successes, windows, and key
 *   places count as each limit needs; keys are stored as salted hashes; no
 *   hit is counted inside a database transaction.
 * - Requests made at once, by separate processes, never get past a limit.
 * - A password reset request or a registration its limit refuses counts
 *   against its client address only, not against the username or email
 *   address it names.
 * - Search, a limit the shared store brought: 30 searches a minute per
 *   address, then HTTP 429 with Retry-After and a page asking the visitor to
 *   wait; the signed-in owner is not limited.
 * - Before migration 0039 has created the table: what each limit does, that
 *   the owner can sign in and open Admin to finish the upgrade, and that
 *   finishing it starts the limits again.
 * - No limit starts a session for a signed-out visitor.
 *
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

$source = rtrim((string)getenv('BMS_THROTTLE_TEST_SOURCE') ?: dirname(__DIR__), '/');
// The checks of the store need it; the checks of each limit's answers run
// against any tree.
$hasStore = is_file($source . '/_bonumark_stream/app/throttle.php');

// A fake Sendmail program captures every message as a file.
$mail = bts_temp_dir('mail');
$sendmail = $mail . '/capture-sendmail';
file_put_contents($sendmail, "#!/bin/sh\nn=\$(date +%s%N)\ncat > " . escapeshellarg($mail) . "/message-\$n.eml\nexit 0\n");
chmod($sendmail, 0700);

/** Messages captured so far. */
function th_mail_count(): int
{
    global $mail;
    clearstatcache();
    return count(glob($mail . '/*.eml') ?: []);
}

/** A site with mail, open registration, comments, the Remote API and mobile sharing. */
function th_site(string $source): string
{
    global $sendmail;
    $site = bts_site_start(['source' => $source, 'config' => [
        'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Limits Fixture',
        'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
        'comments_enabled' => '1', 'comments_default_status' => 'approved',
        'remote_posting_enabled' => '1', 'remote_posting_rate_limit_per_minute' => '5',
        'pwa_enabled' => '1', 'pwa_share_target_enabled' => '1',
    ], 'accounts' => ['reader' => 'commenter', 'writer' => 'commenter']]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())')
            ->execute([$owner, 'Limits fixture', 'limits-fixture', 'published', 'stream', 'Limits fixture', 'A post for the limits.', 'Stream', 'stream']);
        bts_out(true);
        PHP);
    return $site;
}

/** Two Remote API tokens that may read the status. */
function th_tokens(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once bms_root_path('app/api.php');
        $tokens = [];
        foreach (['first', 'second', 'third'] as $name) {
            $tokens[$name] = (string)bms_api_create_token('Limits ' . $name, ['status:read'], null)['plain_token'];
        }
        bts_out($tokens);
        PHP);
}

/** Post one account page form from $address; returns the response. */
function th_account(string $site, array &$jar, string $address, string $action, array $fields, string $view = ''): array
{
    $page = bts_request($site, '/account.php' . $view, $jar, null, ['bind' => $address]);
    $token = in_array($action, ['register', 'resend_verification'], true) ? bts_token($page['body'], $action) : bts_token($page['body']);
    return bts_request($site, '/account.php', $jar, ['csrf_token' => $token, 'action' => $action] + $fields, ['bind' => $address]);
}

/** Register from $address; $match false sends a confirmation that differs. */
function th_register(string $site, string $address, string $username, bool $match = true): array
{
    $jar = [];
    return th_account($site, $jar, $address, 'register', ['company_url' => '', 'username' => $username, 'display_name' => ucfirst($username), 'email' => $username . '@example.test',
        'password' => 'Limits-Passphrase-64', 'confirm_password' => $match ? 'Limits-Passphrase-64' : 'Other-Passphrase-64']);
}

/** Post one comment as the session in $jar. */
function th_comment(string $site, array &$jar, string $body): array
{
    $panel = bts_request($site, '/comments.php?slug=limits-fixture', $jar);
    return bts_request($site, '/comments.php', $jar, ['csrf_token' => bts_token($panel['body']), 'slug' => 'limits-fixture', 'body' => $body]);
}

/** One Remote API status request with $token, from $address. */
function th_api(string $site, string $token, string $address): array
{
    $jar = [];
    return bts_request($site, '/api/v1/status.php', $jar, null, ['bind' => $address, 'headers' => ['Authorization: Bearer ' . $token]]);
}

/** Like the fixture post with the cookie jar $jar, from $address. */
function th_like(string $site, array &$jar, string $address): array
{
    return bts_request($site, '/stream-like.php', $jar, ['slug' => 'limits-fixture'], ['bind' => $address]);
}

/** Share to the mobile share target as the session in $jar. */
function th_share(string $site, array &$jar): array
{
    return bts_request($site, '/admin/share-target.php', $jar, ['title' => 'Field notes', 'text' => 'Low tide.', 'url' => 'https://example.com/tide']);
}

/**
 * Run $code in $workers processes at once, inside the site's application
 * code as bts_run() does. Each process connects, then waits for one start
 * time, a tenth of a second into a second, so their requests reach the
 * database together and within one second of stored time. Returns what each
 * reported with bts_out(), and the spread of their start times in seconds.
 *
 * @return array{results:list<mixed>,spread:float}
 */
function th_parallel(string $site, string $code, int $workers, array $arguments = []): array
{
    $info = bts_site($site);
    $file = $info['root'] . '/bts-parallel-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($file, "<?php\ndeclare(strict_types=1);\nif (PHP_SAPI !== 'cli') { exit; }\n"
        . "require __DIR__ . '/_bonumark_stream/app/database.php';\n"
        . "\$arguments = json_decode((string)(\$argv[1] ?? '[]'), true) ?: [];\n"
        . "\$pdo = bms_db();\n\$prefix = bms_table_prefix();\n"
        . "function bts_out(mixed \$value): void { echo json_encode(['value' => \$value, 'started' => \$GLOBALS['started']], JSON_UNESCAPED_SLASHES); }\n"
        . "while (microtime(true) < (float)\$arguments['start']) { usleep(100); }\n\$GLOBALS['started'] = microtime(true);\n"
        . $code . "\n");
    // A tenth of a second into a second, so requests spread over less than
    // half a second share the second their hits are stored with.
    $start = ceil(microtime(true) + 3.0 + $workers * 0.05) + 0.1;
    $running = [];
    try {
        for ($worker = 0; $worker < $workers; $worker++) {
            $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $file, json_encode($arguments + ['start' => $start, 'worker' => $worker])], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $info['root']);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start a parallel worker.');
            }
            fclose($pipes[0]);
            $running[] = [$process, $pipes[1], $pipes[2]];
        }
        $results = [];
        $started = [];
        foreach ($running as [$process, $out, $errors]) {
            $output = (string)stream_get_contents($out);
            $error = (string)stream_get_contents($errors);
            fclose($out);
            fclose($errors);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('A parallel worker failed: ' . trim($error . ' ' . $output));
            }
            $decoded = (array)json_decode($output, true);
            $results[] = $decoded['value'] ?? null;
            $started[] = (float)($decoded['started'] ?? 0);
        }
    } finally {
        @unlink($file);
    }
    return ['results' => $results, 'spread' => $started === [] ? 0.0 : max($started) - min($started)];
}

/** The number of hits of $bucket in the site's store. */
function th_hits(string $site, string $bucket): int
{
    $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'throttle_hits` WHERE bucket = ?');
    $statement->execute([$bucket]);
    return (int)$statement->fetchColumn();
}

/** Whether the site has its throttle_hits table. */
function th_table_exists(string $site): bool
{
    $statement = bts_pdo()->query('SHOW TABLES LIKE ' . bts_pdo()->quote(str_replace('_', '\\_', bts_site($site)['prefix'] . 'throttle_hits')));
    return $statement !== false && $statement->fetch() !== false;
}

/** The flash message on a page, as the share target leaves it. */
function th_flash(string $html): string
{
    preg_match_all('#<(?:div|p)\b[^>]*class="[^"]*(?:flash|notice)[^"]*"[^>]*>(.*?)</(?:div|p)>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', strip_tags(implode(' ', $matches[1]))) ?? '');
}

const TH_REGISTRATION_REFUSED = 'Too many registration attempts. Try again later.';
const TH_RESEND_REFUSED = 'Too many verification email requests. Try again later.';
const TH_RESEND_ANSWER = 'If that account is pending email verification, a fresh verification link has been sent.';
const TH_RESET_ANSWER = 'If an account matches that information, a password reset email has been sent.';
const TH_COMMENTS_REFUSED = 'You have posted several comments in a short time. Try again in about';
const TH_COMMENT_FAILED = 'Comment could not be saved. Check the form and try again.';
const TH_LIKES_REFUSED = 'Too many like attempts. Try again in a moment.';

$site = th_site($source);
fwrite(STDOUT, 'Source: ' . ($source === dirname(__DIR__) ? 'this tree' : $source) . ' / ' . bts_pdo()->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

bts_section('Sign-in on the account page trips where it always has', static function () use ($site): void {
    $jar = [];
    $address = '127.0.0.31';
    $wrong = '';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        if ($attempt === 4) {
            // Attempts are stored to the second, as they always were: the
            // fifth starts just after a second begins, so the next attempt
            // follows it within the one-second delay.
            usleep((int)((1 - fmod(microtime(true), 1)) * 1_000_000) + 20_000);
        }
        $response = th_account($site, $jar, $address, 'login', ['username' => 'writer', 'password' => 'not-the-password-' . $attempt]);
        $wrong = $wrong === '' ? th_flash($response['body']) : $wrong;
    }
    $refused = th_account($site, $jar, $address, 'login', ['username' => 'writer', 'password' => BTS_OWNER_PASSWORD]);
    bts_check($refused['status'] === 200 && $wrong !== '' && th_flash($refused['body']) === $wrong, 'After five wrong passwords, the right one is refused at once with the same answer as a wrong one');
    usleep(1_200_000);
    $accepted = th_account($site, $jar, $address, 'login', ['username' => 'writer', 'password' => BTS_OWNER_PASSWORD]);
    bts_check($accepted['status'] === 302, 'Once the first delay has passed, the right password signs in');
});

bts_section('Registration trips where it always has', static function () use ($site): void {
    $answers = [];
    for ($attempt = 1; $attempt <= 8; $attempt++) {
        $answers[] = th_flash(th_register($site, '127.0.0.32', 'mismatch' . $attempt, false)['body']);
    }
    bts_check(count(array_unique($answers)) === 1 && str_contains($answers[0], 'Password and confirmation do not match.'), 'Eight failed registrations from one address are each checked (' . bts_show(array_unique($answers)) . ')');
    $refused = th_register($site, '127.0.0.32', 'patient');
    bts_check(str_contains($refused['body'], TH_REGISTRATION_REFUSED) && bts_row($site, 'users', 'username = ?', ['patient']) === [], 'The ninth from that address is refused: ' . TH_REGISTRATION_REFUSED);
    // Eight failures for one username, each from its own address and with
    // its own email address.
    $register = static function (string $address, string $email, bool $match) use ($site): array {
        $jar = [];
        return th_account($site, $jar, $address, 'register', ['company_url' => '', 'username' => 'contested', 'display_name' => 'Contested', 'email' => $email,
            'password' => 'Limits-Passphrase-64', 'confirm_password' => $match ? 'Limits-Passphrase-64' : 'Other-Passphrase-64']);
    };
    for ($attempt = 1; $attempt <= 8; $attempt++) {
        $register('127.0.1.' . $attempt, 'contested' . $attempt . '@example.test', false);
    }
    $refused = $register('127.0.1.9', 'contested9@example.test', true);
    bts_check(str_contains($refused['body'], TH_REGISTRATION_REFUSED) && bts_row($site, 'users', 'username = ?', ['contested']) === [], 'After eight failures for one username from eight addresses, that username is refused from a ninth');
    th_register($site, '127.0.0.33', 'newcomer');
    bts_check(bts_row($site, 'users', 'username = ?', ['newcomer']) !== [], 'Another address registers another username');
});

bts_section('Verification email resends trip where they always have', static function () use ($site): void {
    $answers = [];
    for ($attempt = 1; $attempt <= 6; $attempt++) {
        $jar = [];
        $answers[] = th_account($site, $jar, '127.0.0.34', 'resend_verification', ['username_or_email' => 'nobody-' . $attempt])['body'];
    }
    bts_check(count(array_filter($answers, static fn(string $body): bool => str_contains($body, TH_RESEND_ANSWER))) === 6, 'Six resends from one address each get the usual answer');
    $jar = [];
    $refused = th_account($site, $jar, '127.0.0.34', 'resend_verification', ['username_or_email' => 'nobody-7']);
    bts_check(str_contains($refused['body'], TH_RESEND_REFUSED), 'The seventh is refused: ' . TH_RESEND_REFUSED);
    $jar = [];
    $other = th_account($site, $jar, '127.0.0.35', 'resend_verification', ['username_or_email' => 'nobody-8']);
    bts_check(str_contains($other['body'], TH_RESEND_ANSWER), 'Another address gets the usual answer');
});

bts_section('Password reset requests trip where they always have', static function () use ($site): void {
    $before = th_mail_count();
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $jar = [];
        th_account($site, $jar, '127.0.0.36', 'forgot_password', ['username_or_email' => 'reader'], '?action=forgot');
    }
    bts_check(th_mail_count() === $before + 5, 'Five requests for one account each send an email (' . (th_mail_count() - $before) . ' sent)');
    $jar = [];
    $refused = th_account($site, $jar, '127.0.0.36', 'forgot_password', ['username_or_email' => 'reader'], '?action=forgot');
    bts_check(th_mail_count() === $before + 5 && str_contains($refused['body'], TH_RESET_ANSWER), 'The sixth sends nothing and gets the same answer');
    $jar = [];
    th_account($site, $jar, '127.0.0.37', 'forgot_password', ['username_or_email' => 'reader'], '?action=forgot');
    bts_check(th_mail_count() === $before + 5, 'That account gets no email from another address either');
    $jar = [];
    th_account($site, $jar, '127.0.0.37', 'forgot_password', ['username_or_email' => 'writer'], '?action=forgot');
    bts_check(th_mail_count() === $before + 6, 'Another account from another address gets its email');
});

bts_section('Comments trip where they always have', static function () use ($site): void {
    $reader = bts_login($site, 'reader');
    $statuses = [];
    for ($comment = 1; $comment <= 5; $comment++) {
        $statuses[] = th_comment($site, $reader, 'Reader comment ' . $comment)['status'];
    }
    $refused = th_comment($site, $reader, 'Reader comment 6');
    $retry = bts_header($refused, 'Retry-After');
    bts_check(count(array_filter($statuses, static fn(int $status): bool => $status !== 429)) === 5, 'Five comments in ten minutes are taken (' . bts_show($statuses) . ')');
    bts_check($refused['status'] === 429 && str_contains($refused['body'], TH_COMMENTS_REFUSED . ' 10 minutes.') && ctype_digit($retry) && (int)$retry >= 590 && (int)$retry <= 600,
        'The sixth gets HTTP 429, Retry-After ' . $retry . ' and asks to wait about 10 minutes');
    bts_check(bts_row($site, 'comments', 'body = ?', ['Reader comment 6']) === [], 'The refused comment is not stored');
    $owner = bts_login($site);
    $ownerStatuses = [];
    for ($comment = 1; $comment <= 7; $comment++) {
        $ownerStatuses[] = th_comment($site, $owner, 'Owner comment ' . $comment)['status'];
    }
    bts_check(!in_array(429, $ownerStatuses, true) && bts_row($site, 'comments', 'body = ?', ['Owner comment 7']) !== [], 'The owner, who moderates comments, is not limited');
});

bts_section('Likes trip where they always have', static function () use ($site, $hasStore): void {
    $jar = [];
    $statuses = [];
    $retries = [];
    for ($like = 1; $like <= 30; $like++) {
        $taken = th_like($site, $jar, '127.0.0.38');
        $statuses[] = $taken['status'];
        $retries[] = bts_header($taken, 'Retry-After');
    }
    $refused = th_like($site, $jar, '127.0.0.38');
    bts_check(array_unique($statuses) === [200] && array_unique($retries) === [''], 'Thirty like requests in a minute are taken, without Retry-After (' . bts_show(array_count_values($statuses)) . ')');
    $retry = bts_header($refused, 'Retry-After');
    $message = (string)(json_decode($refused['body'], true)['message'] ?? '');
    if ($hasStore) {
        bts_check($refused['status'] === 429 && $message === TH_LIKES_REFUSED && ctype_digit($retry) && (int)$retry >= 40 && (int)$retry <= 61,
            'The 31st gets HTTP 429, Retry-After ' . $retry . ': ' . $message . ' (HTTP ' . $refused['status'] . ')');
    } else {
        // Before Work 64A a like over the limit got the like endpoint's
        // general answer.
        bts_check($refused['status'] === 422 && $message === 'Could not process like request.' && $retry === '', 'The 31st gets HTTP 422: Could not process like request. (HTTP ' . $refused['status'] . ')');
    }
    $fresh = [];
    $refusedAddress = th_like($site, $fresh, '127.0.0.38');
    bts_check($refusedAddress['status'] === ($hasStore ? 429 : 422), 'A new browser at that address is refused too (HTTP ' . $refusedAddress['status'] . ')');
    $other = [];
    bts_check(th_like($site, $other, '127.0.0.39')['status'] === 200, 'Another address is taken');
});

bts_section('The Remote API trips where it always has', static function () use ($site, $hasStore): void {
    // Before Work 64A an API 429 had no Retry-After; now every one has it,
    // in whole seconds of at most the minute the limit counts.
    $waits = static fn(array $response): bool => $hasStore
        ? ctype_digit(bts_header($response, 'Retry-After')) && (int)bts_header($response, 'Retry-After') >= 1 && (int)bts_header($response, 'Retry-After') <= 60
        : bts_header($response, 'Retry-After') === '';
    $tokens = th_tokens($site);
    $statuses = [];
    for ($request = 1; $request <= 5; $request++) {
        $statuses[] = th_api($site, $tokens['first'], '127.0.0.40')['status'];
    }
    $refused = th_api($site, $tokens['first'], '127.0.0.40');
    bts_check($statuses === [200, 200, 200, 200, 200], 'A token makes the five requests a minute the setting allows (' . bts_show($statuses) . ')');
    bts_check($refused['status'] === 429 && str_contains($refused['body'], 'API rate limit exceeded.') && $waits($refused) && (!$hasStore || (int)bts_header($refused, 'Retry-After') >= 40),
        'The sixth gets HTTP 429: API rate limit exceeded., ' . ($hasStore ? 'with Retry-After ' . bts_header($refused, 'Retry-After') : 'without Retry-After'));
    $elsewhere = th_api($site, $tokens['first'], '127.0.0.41');
    bts_check($elsewhere['status'] === 429 && $waits($elsewhere), 'The token stays limited from another address');
    $failed = [];
    for ($request = 1; $request <= 5; $request++) {
        $failed[] = th_api($site, 'bms_not_a_token_' . $request, '127.0.0.42')['status'];
    }
    bts_check($failed === [401, 401, 401, 401, 401], 'Five requests with a token that is not valid each get HTTP 401 (' . bts_show($failed) . ')');
    $blocked = th_api($site, $tokens['second'], '127.0.0.42');
    bts_check($blocked['status'] === 429 && str_contains($blocked['body'], 'API rate limit exceeded.') && $waits($blocked), 'Then a valid token from that address gets HTTP 429' . ($hasStore ? ', with Retry-After ' . bts_header($blocked, 'Retry-After') : ''));
    bts_check(th_api($site, $tokens['second'], '127.0.0.43')['status'] === 200, 'The same token from another address is taken');
    $jar = [];
    $unsigned = bts_request($site, '/api/v1/status.php', $jar, null, ['bind' => '127.0.0.42']);
    bts_check($unsigned['status'] === 200, 'A status request without a token is not limited');
});

if (!$hasStore) {
    bts_skip('The shared store', 'the tree has no app/throttle.php');
    bts_finish('Throttle test');
    }

    bts_section('The store counts as each limit needs', static function () use ($site): void {
        $result = (array)bts_run($site, <<<'PHP'
            require_once bms_root_path('app/throttle.php');
            $out = [];
            $allowed = [];
            for ($i = 0; $i < 4; $i++) {
                $allowed[] = bms_throttle_take('store_test', ['alpha'], 3, 60)['allowed'];
            }
            $out['limit'] = $allowed;
            $count = static fn(string $bucket): int => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'throttle_hits` WHERE bucket = ' . $pdo->quote($bucket))->fetchColumn();
            $out['refused_removed'] = $count('store_test');
            $refused = bms_throttle_take('store_test', ['alpha'], 3, 60);
            $out['retry_after'] = $refused['retry_after'];
            for ($i = 0; $i < 4; $i++) {
                bms_throttle_take('store_kept', ['alpha'], 3, 60, ['keep_refused' => true]);
            }
            $out['refused_kept'] = $count('store_kept');
            // A refused request learns when a request is taken again. Hits
            // are stored to the second: start just after a second begins, so
            // the checks below run within it.
            usleep((int)((1 - fmod(microtime(true), 1)) * 1_000_000) + 20_000);
            $made = static function (string $bucket, array $ages) use ($pdo, $prefix): void {
                foreach ($ages as $age) {
                    $pdo->exec('INSERT INTO `' . $prefix . 'throttle_hits` (bucket, key_one, hit_at, expires_at) VALUES (' . $pdo->quote($bucket) . ', ' . $pdo->quote(bms_throttle_key($bucket, 1, 'alpha')) . ', UTC_TIMESTAMP() - INTERVAL ' . (int)$age . ' SECOND, UTC_TIMESTAMP() + INTERVAL 1 HOUR)');
                }
            };
            // Whether a request would be taken after $seconds more: the hits
            // still counted then leave a place for it.
            $takenAfter = static function (string $bucket, int $seconds) use ($pdo, $prefix): bool {
                $pdo->exec('UPDATE `' . $prefix . 'throttle_hits` SET hit_at = hit_at - INTERVAL ' . $seconds . ' SECOND WHERE bucket = ' . $pdo->quote($bucket));
                $taken = bms_throttle_count($bucket, ['alpha'], 60)['hits'] <= 2;
                $pdo->exec('UPDATE `' . $prefix . 'throttle_hits` SET hit_at = hit_at + INTERVAL ' . $seconds . ' SECOND WHERE bucket = ' . $pdo->quote($bucket));
                return $taken;
            };
            foreach (['removed' => [], 'kept' => ['keep_refused' => true]] as $kind => $options) {
                $made('store_wait_' . $kind, $kind === 'removed' ? [50, 40, 30] : [50, 40, 30, 20, 10]);
                $wait = bms_throttle_take('store_wait_' . $kind, ['alpha'], 3, 60, $options)['retry_after'];
                $out['wait_' . $kind] = [$wait, $takenAfter('store_wait_' . $kind, $wait - 1), $takenAfter('store_wait_' . $kind, $wait)];
            }
            // Settled successes do not count where only failures do.
            for ($i = 0; $i < 3; $i++) {
                bms_throttle_settle(bms_throttle_take('store_settled', ['alpha'], 2, 60, ['failures_only' => true])['id'], true);
            }
            $out['successes'] = bms_throttle_take('store_settled', ['alpha'], 2, 60, ['failures_only' => true])['allowed'];
            // Keys in different places, or of different limits, do not meet.
            bms_throttle_record('store_places', ['shared', 'one'], 60);
            $out['place'] = bms_throttle_count('store_places', [null, 'shared'], 60)['hits'];
            $out['first_place'] = bms_throttle_count('store_places', ['shared'], 60)['hits'];
            $out['other_bucket'] = bms_throttle_count('store_test', ['shared'], 60)['hits'];
            // A hit sharing two keys with the request counts once.
            bms_throttle_record('store_union', ['a', 'b', 'c'], 60);
            $out['union'] = bms_throttle_count('store_union', ['a', 'b', 'c'], 60)['hits'];
            $out['union_some'] = bms_throttle_count('store_union', ['x', 'b', null], 60)['hits'];
            // A window counts a hit made exactly its length ago only when inclusive.
            $pdo->exec('INSERT INTO `' . $prefix . "throttle_hits` (bucket, key_one, hit_at, expires_at) VALUES ('store_window', " . $pdo->quote(bms_throttle_key('store_window', 1, 'alpha')) . ', UTC_TIMESTAMP() - INTERVAL 30 SECOND, UTC_TIMESTAMP() + INTERVAL 60 SECOND)');
            $out['strict'] = bms_throttle_count('store_window', ['alpha'], 30)['hits'];
            $out['inclusive'] = bms_throttle_count('store_window', ['alpha'], 30, ['inclusive' => true])['hits'];
            $out['older'] = bms_throttle_count('store_window', ['alpha'], 29, ['inclusive' => true])['hits'];
            // The stored keys are salted hashes of the values.
            $keys = $pdo->query('SELECT key_one, key_two, key_three FROM `' . $prefix . 'throttle_hits`')->fetchAll(PDO::FETCH_NUM);
            $out['keys'] = array_values(array_unique(array_merge(...$keys)));
            $out['expected_key'] = bms_throttle_key('store_union', 1, 'a');
            $out['plain_key'] = hash('sha256', 'a');
            // Nothing is counted inside a transaction.
            $pdo->beginTransaction();
            try {
                bms_throttle_take('store_test', ['beta'], 3, 60);
                $out['transaction'] = 'counted';
            } catch (LogicException $e) {
                $out['transaction'] = 'refused';
            }
            $pdo->rollBack();
            bts_out($out);
            PHP);
        bts_check(($result['limit'] ?? []) === [true, true, true, false], 'A limit of 3 lets three hits in and refuses the fourth (' . bts_show($result['limit'] ?? []) . ')');
        bts_check(($result['refused_removed'] ?? 0) === 3, 'A refused hit is removed');
        bts_check(($result['retry_after'] ?? 0) >= 58 && ($result['retry_after'] ?? 0) <= 60, 'A refused request learns when the oldest hit leaves the window (' . ($result['retry_after'] ?? '-') . ' seconds)');
        bts_check(($result['refused_kept'] ?? 0) === 4, 'A limit that counts refused requests keeps their hits');
        bts_check(($result['wait_removed'] ?? []) === [10, false, true], 'With hits 50, 40 and 30 seconds old under a limit of 3 a minute, a refused request waits 10 seconds, until the oldest leaves, and not a second less (' . bts_show($result['wait_removed'] ?? []) . ')');
        bts_check(($result['wait_kept'] ?? []) === [40, false, true], 'Where refused requests count, with hits 50, 40, 30, 20 and 10 seconds old, it waits 40 seconds, until four have left, and not a second less (' . bts_show($result['wait_kept'] ?? []) . ')');
        bts_check(($result['successes'] ?? false) === true, 'Hits settled as successes leave a limit that counts failures');
        bts_check(($result['place'] ?? -1) === 0 && ($result['first_place'] ?? 0) === 1 && ($result['other_bucket'] ?? -1) === 0, 'A key counts only in its own place, and only for its own limit');
        bts_check(($result['union'] ?? 0) === 1 && ($result['union_some'] ?? 0) === 1, 'A hit that shares several keys with a request counts once');
        bts_check(($result['strict'] ?? -1) === 0 && ($result['inclusive'] ?? 0) === 1 && ($result['older'] ?? -1) === 0, 'A hit exactly a window old counts only in an inclusive window');
        $keys = array_values(array_filter((array)($result['keys'] ?? []), static fn(string $key): bool => $key !== ''));
        bts_check($keys !== [] && array_filter($keys, static fn(string $key): bool => preg_match('/^[a-f0-9]{64}$/D', $key) !== 1) === [] && in_array($result['expected_key'] ?? '', $keys, true) && !in_array($result['plain_key'] ?? '', $keys, true),
            'Every stored key is a salted hash, never a value or its plain hash');
        bts_check(($result['transaction'] ?? '') === 'refused', 'A limit refuses to count inside a database transaction');
    });

    bts_section('Requests made at once never get past a limit', static function () use ($site): void {
    // Each request records its hit, then counts every hit it can see, its
    // own included, so of requests that arrive together for the last place
    // at most one gets it. Requests that all arrive within a few milliseconds can each
    // see the others and all be refused: a burst never gets more than the
    // limit through, and may get fewer.
    $take = "require_once bms_root_path('app/throttle.php');\nusleep((int)\$arguments['worker'] * (int)\$arguments['stagger']);\n";
    $cases = [
        'a limit that removes refused hits' => ['code' => $take . "bts_out(bms_throttle_take('parallel_removed', ['same'], 10, 60)['allowed']);", 'workers' => 30, 'limit' => 10, 'bucket' => 'parallel_removed', 'kept' => false],
        'a limit that keeps refused hits' => ['code' => $take . "bts_out(bms_throttle_take('parallel_kept', ['same'], 10, 60, ['keep_refused' => true])['allowed']);", 'workers' => 30, 'limit' => 10, 'bucket' => 'parallel_kept', 'kept' => true],
        'password reset requests' => ['code' => $take . "require_once bms_root_path('app/password-recovery.php');\n\$_SERVER['REMOTE_ADDR'] = '198.51.100.7';\nbts_out(bms_password_recovery_allowed('same-account'));", 'workers' => 20, 'limit' => 5, 'bucket' => 'password_reset', 'kept' => true],
        'registration' => ['code' => $take . "require_once bms_root_path('app/registration.php');\n\$_SERVER['REMOTE_ADDR'] = '198.51.100.8';\ntry { bms_registration_throttle_reserve('racer' . \$arguments['worker'], 'racer' . \$arguments['worker'] . '@example.test'); bts_out(true); } catch (RuntimeException \$e) { bts_out(false); }", 'workers' => 20, 'limit' => 8, 'bucket' => 'registration', 'kept' => true],
        'sign-in' => ['code' => $take . "require_once bms_root_path('app/auth.php');\n\$_SERVER['REMOTE_ADDR'] = '198.51.100.9';\n\$state = bms_login_throttle_reserve('racer');\nbms_login_throttle_finish(\$state['id'], false);\nbts_out(!\$state['limited']);", 'workers' => 20, 'limit' => 5, 'bucket' => 'sign_in', 'kept' => false],
    ];
    foreach (['at the same moment' => 0, 'a few milliseconds apart' => 3000] as $timing => $stagger) {
        foreach ($cases as $label => $case) {
            bts_run($site, '$pdo->exec(\'DELETE FROM `\' . $prefix . \'throttle_hits`\'); bts_out(true);');
            $run = th_parallel($site, $case['code'], $case['workers'], ['stagger' => $stagger]);
            $allowed = count(array_filter($run['results'], static fn(mixed $value): bool => $value === true));
            $stored = th_hits($site, $case['bucket']);
            bts_check($allowed <= $case['limit'], 'Of ' . $case['workers'] . ' requests for ' . $label . ' made ' . $timing . ', at most ' . $case['limit'] . ' get through (' . $allowed . ' did; they started within ' . round($run['spread'] * 1000) . ' ms)');
            bts_check($stored === ($case['kept'] ? $case['workers'] : $allowed), 'For ' . $label . ' made ' . $timing . ', the store keeps ' . ($case['kept'] ? 'every hit' : 'only the hits that got through') . ' (' . $stored . ')');
        }
    }
    // A burst whose refused hits were removed leaves the places it did not
    // take for the requests after it.
    bts_run($site, '$pdo->exec(\'DELETE FROM `\' . $prefix . \'throttle_hits`\'); bts_out(true);');
    $burst = th_parallel($site, $cases['a limit that removes refused hits']['code'], 30, ['stagger' => 0]);
    $taken = count(array_filter($burst['results'], static fn(mixed $value): bool => $value === true));
    $after = (array)bts_run($site, <<<'PHP'
        require_once bms_root_path('app/throttle.php');
        $allowed = [];
        for ($i = 0; $i < 12; $i++) {
            $allowed[] = bms_throttle_take('parallel_removed', ['same'], 10, 60)['allowed'];
        }
        bts_out($allowed);
        PHP);
    bts_check(count(array_filter($after)) === 10 - $taken, 'After a burst that took ' . $taken . ' places, the next requests take the other ' . (10 - $taken) . ' (' . count(array_filter($after)) . ' did)');
});

bts_section('Hits no limit reads are removed as hits are recorded', static function () use ($site): void {
        $result = (array)bts_run($site, <<<'PHP'
            require_once bms_root_path('app/throttle.php');
            $pdo->exec('DELETE FROM `' . $prefix . 'throttle_hits`');
            $insert = $pdo->prepare('INSERT INTO `' . $prefix . "throttle_hits` (bucket, key_one, hit_at, expires_at) VALUES ('prune_test', :key, UTC_TIMESTAMP() - INTERVAL 1 DAY, UTC_TIMESTAMP() + INTERVAL :seconds SECOND)");
            for ($i = 0; $i < 150; $i++) {
                $insert->execute(['key' => 'expired', 'seconds' => -1 - $i]);
            }
            $insert->execute(['key' => 'current', 'seconds' => 120]);
            $count = static fn(string $key): int => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . "throttle_hits` WHERE key_one = " . $pdo->quote($key))->fetchColumn();
            bms_throttle_record('prune_test', ['new'], 60);
            $first = $count('expired');
            bms_throttle_record('prune_test', ['new'], 60);
            bts_out(['first' => $first, 'second' => $count('expired'), 'current' => $count('current')]);
            PHP);
        bts_check(($result['first'] ?? 0) === 50, 'Recording a hit removes 100 hits past their time (' . ($result['first'] ?? '-') . ' of 150 left)');
        bts_check(($result['second'] ?? -1) === 0 && ($result['current'] ?? 0) === 1, 'The next removes the rest and keeps the hits a limit still reads');
    });

    bts_section('A refused password reset request or registration counts against its address only', static function () use ($site): void {
        // The id of the newest hit so far.
        $newest = static fn(): int => (int)bts_run($site, 'bts_out((int)$pdo->query(\'SELECT COALESCE(MAX(id), 0) FROM `\' . $prefix . \'throttle_hits`\')->fetchColumn());');
        // Moves the hits of $bucket up to $id an hour and more into the past,
        // as if that hour had passed for them alone.
        $age = static function (string $bucket, int $id) use ($site): void {
            bts_run($site, '$pdo->prepare(\'UPDATE `\' . $prefix . \'throttle_hits` SET hit_at = hit_at - INTERVAL 3700 SECOND WHERE bucket = ? AND id <= ?\')->execute([$arguments[\'bucket\'], $arguments[\'id\']]); bts_out(true);', ['bucket' => $bucket, 'id' => $id]);
        };
        // The hits $bucket counts in the hour for these keys.
        $counted = static fn(string $bucket, array $values, array $options = []): int => (int)bts_run($site, "require_once bms_root_path('app/throttle.php');\nbts_out(bms_throttle_count(\$arguments['bucket'], \$arguments['values'], 3600, \$arguments['options'])['hits']);", ['bucket' => $bucket, 'values' => $values, 'options' => $options]);
        bts_run($site, '$pdo->exec(\'DELETE FROM `\' . $prefix . "throttle_hits` WHERE bucket IN (\'password_reset\', \'registration\')"); bts_out(true);');

        $reset = static function (string $address, string $identifier) use ($site): void {
            $jar = [];
            th_account($site, $jar, $address, 'forgot_password', ['username_or_email' => $identifier], '?action=forgot');
        };
        $before = th_mail_count();
        for ($request = 1; $request <= 5; $request++) {
            $reset('127.0.2.1', 'owner');
        }
        $taken = $newest();
        for ($address = 1; $address <= 10; $address++) {
            $reset('127.0.3.' . $address, 'owner');
        }
        bts_check(th_mail_count() === $before + 5, 'Five password reset requests for the owner send five emails, and ten more for the owner from ten other addresses send none (' . (th_mail_count() - $before) . ' sent)');
        bts_check($counted('password_reset', [null, 'owner']) === 5 && $counted('password_reset', ['127.0.3.1']) === 1, 'The ten refused requests count against their addresses, not against the username they name');
        $age('password_reset', $taken);
        $reset('127.0.3.50', 'owner');
        bts_check(th_mail_count() === $before + 6, 'Once the first five are an hour old, a request for the owner from another address sends its email');
        for ($request = 1; $request <= 5; $request++) {
            $reset('127.0.4.1', 'nobody-' . $request);
        }
        $taken = $newest();
        for ($request = 1; $request <= 6; $request++) {
            $reset('127.0.4.1', 'writer');
        }
        $age('password_reset', $taken);
        $mails = th_mail_count();
        $reset('127.0.4.1', 'writer');
        bts_check(th_mail_count() === $mails, 'An address that keeps requesting stays refused once its first five requests are an hour old: the six it made since count against it');
        $reset('127.0.4.2', 'writer');
        bts_check(th_mail_count() === $mails + 1, 'The account it named gets its email when another address asks');

        for ($attempt = 1; $attempt <= 8; $attempt++) {
            th_register($site, '127.0.5.' . $attempt, 'contested2', false);
        }
        $failed = $newest();
        $refused = [];
        for ($address = 1; $address <= 10; $address++) {
            $refused[] = str_contains(th_register($site, '127.0.6.' . $address, 'contested2')['body'], TH_REGISTRATION_REFUSED);
        }
        bts_check(array_unique($refused) === [true] && bts_row($site, 'users', 'username = ?', ['contested2']) === [], 'After eight failed registrations naming one username, ten more from ten other addresses are refused');
        $failures = ['failures_only' => true, 'inclusive' => true];
        bts_check($counted('registration', [null, 'contested2'], $failures) === 8 && $counted('registration', [null, null, 'contested2@example.test'], $failures) === 8 && $counted('registration', ['127.0.6.1'], $failures) === 1,
            'The ten refused registrations count against their addresses, not against the username or email address they name');
        $age('registration', $failed);
        th_register($site, '127.0.6.50', 'contested2');
        bts_check(bts_row($site, 'users', 'username = ?', ['contested2']) !== [], 'Once the eight failures are an hour old, the username registers from another address');
        for ($attempt = 1; $attempt <= 8; $attempt++) {
            th_register($site, '127.0.7.1', 'tries' . $attempt, false);
        }
        $failed = $newest();
        for ($attempt = 1; $attempt <= 9; $attempt++) {
            th_register($site, '127.0.7.1', 'keeps' . $attempt);
        }
        $age('registration', $failed);
        $again = th_register($site, '127.0.7.1', 'finally');
        bts_check(str_contains($again['body'], TH_REGISTRATION_REFUSED) && bts_row($site, 'users', 'username = ?', ['finally']) === [], 'An address that keeps trying stays refused once its eight failures are an hour old: the nine refused attempts it made since count against it');
        th_register($site, '127.0.7.2', 'finally');
        bts_check(bts_row($site, 'users', 'username = ?', ['finally']) !== [], 'The username it named registers from another address');
    });

    bts_section('Search has a rate limit', static function () use ($site): void {
        $search = static function (array &$jar, string $address, string $path = '/search.php?q=limits') use ($site): array {
            return bts_request($site, $path, $jar, null, ['bind' => $address]);
        };
        $stylesheets = static function (string $html): array {
            preg_match_all('#<link\b[^>]*rel="stylesheet"[^>]*>#i', $html, $links);
            return $links[0];
        };
        $jar = [];
        $statuses = [];
        $found = 0;
        for ($request = 1; $request <= 30; $request++) {
            $answer = $search($jar, '127.0.0.70');
            $statuses[] = $answer['status'];
            $found += str_contains($answer['body'], 'limits-fixture') ? 1 : 0;
        }
        $first = $search($jar, '127.0.0.71');
        bts_check(array_unique($statuses) === [200] && $found === 30, 'Thirty searches in a minute run and find the post (' . bts_show(array_count_values($statuses)) . ')');
        $refused = $search($jar, '127.0.0.70');
        $retry = bts_header($refused, 'Retry-After');
        bts_check($refused['status'] === 429 && preg_match('/^[0-9]+$/', $retry) === 1 && (int)$retry >= 1 && (int)$retry <= 60, 'The 31st gets HTTP 429 with Retry-After (' . $refused['status'] . ', Retry-After: ' . $retry . ')');
        bts_check(str_contains($refused['body'], 'Too many searches right now.') && str_contains($refused['body'], 'Wait a moment, then search again.'), 'It asks the visitor to wait a moment, then search again');
        bts_check(!str_contains($refused['body'], 'limits-fixture') && !str_contains($refused['body'], 'result for') && !str_contains($refused['body'], 'aria-label="Search results"'), 'It shows no results and no result count');
        bts_check(str_contains($refused['body'], 'value="limits"') && str_contains($refused['body'], 'Search the stream'), 'The search form keeps the search, ready to send again');
        bts_check($stylesheets($refused['body']) !== [] && $stylesheets($refused['body']) === $stylesheets($first['body']) && str_contains($refused['body'], 'search-page'), 'It is the search page in the site\'s theme, with the same stylesheets');
        bts_check(preg_match('#<script\b(?![^>]*\bsrc=)[^>]*>#i', $refused['body']) !== 1 && preg_match('#<[a-z][^>]*\son[a-z]+\s*=#i', $refused['body']) !== 1, 'It has no inline script and no inline event handler');
        bts_check(bts_header($refused, 'Content-Security-Policy') === bts_header($first, 'Content-Security-Policy') && bts_header($refused, 'Content-Security-Policy') !== '', 'It is sent with the same Content Security Policy');
        $more = bts_request($site, '/search.php?q=limits&page=2', $jar, null, ['bind' => '127.0.0.70', 'headers' => ['X-Requested-With: XMLHttpRequest']]);
        bts_check($more['status'] === 429, 'A page of results that Load More fetches is a search too (HTTP ' . $more['status'] . ')');
        $page = $search($jar, '127.0.0.70', '/search.php');
        bts_check($page['status'] === 200 && str_contains($page['body'], 'Search the stream'), 'The search page without a query is not limited');
        bts_check(th_hits($site, 'search') === 31, 'A refused search is not counted (' . th_hits($site, 'search') . ' searches stored: 30 from one address, 1 from another)');
        bts_check(!isset($jar['bms_session_root']), 'Signed out, searching and being refused start no session');
        $other = [];
        bts_check($search($other, '127.0.0.72')['status'] === 200, 'Another address searches');

        $owner = bts_login($site);
        $ownerStatuses = [];
        for ($request = 1; $request <= 3; $request++) {
            $answer = $search($owner, '127.0.0.70');
            $ownerStatuses[] = $answer['status'] === 200 && str_contains($answer['body'], 'limits-fixture') ? 200 : $answer['status'];
        }
        bts_check($ownerStatuses === [200, 200, 200] && th_hits($site, 'search') === 32, 'The signed-in owner searches from that address, and is not counted (' . bts_show($ownerStatuses) . ')');
        $reader = bts_login($site, 'reader');
        bts_check($search($reader, '127.0.0.70')['status'] === 429, 'A signed-in commenter at that address is limited');

        bts_run($site, <<<'PHP'
            $pdo->exec('UPDATE `' . $prefix . "throttle_hits` SET hit_at = hit_at - INTERVAL 61 SECOND WHERE bucket = 'search'");
            bts_out(true);
            PHP);
        $later = $search($jar, '127.0.0.70');
        bts_check($later['status'] === 200 && str_contains($later['body'], 'limits-fixture'), 'A minute later the address searches again');
    });

    bts_section('No limit starts a session for a signed-out visitor', static function () use ($site, $source): void {
        $requests = [
            'a like' => static fn(array &$jar): array => th_like($site, $jar, '127.0.0.50'),
            'a Remote API request with a token that is not valid' => static fn(array &$jar): array => bts_request($site, '/api/v1/status.php', $jar, null, ['bind' => '127.0.0.51', 'headers' => ['Authorization: Bearer bms_not_a_token']]),
            'a password reset request' => static fn(array &$jar): array => th_account($site, $jar, '127.0.0.52', 'forgot_password', ['username_or_email' => 'nobody'], '?action=forgot'),
            'a verification email resend' => static fn(array &$jar): array => th_account($site, $jar, '127.0.0.53', 'resend_verification', ['username_or_email' => 'nobody']),
            'a registration' => static fn(array &$jar): array => th_account($site, $jar, '127.0.0.54', 'register', ['company_url' => '', 'username' => 'sessionless', 'display_name' => 'Sessionless', 'email' => 'sessionless@example.test', 'password' => 'Limits-Passphrase-64', 'confirm_password' => 'Other-Passphrase-64']),
        ];
        foreach ($requests as $label => $request) {
            $jar = [];
            $request($jar);
            bts_check(!isset($jar['bms_session_root']), 'Signed out, ' . $label . ' starts no session');
        }
        $code = (string)file_get_contents($source . '/_bonumark_stream/app/throttle.php');
        bts_check(preg_match('/\bsession_|bms_(?:start|resume)_session|\$_SESSION/', $code) !== 1, 'The store itself never touches the session');
    });

    bts_section('Before migration 0039 has created the table', static function () use ($source): void {
        $site = th_site($source);
        $tokens = th_tokens($site);
        bts_run($site, <<<'PHP'
            $pdo->exec('DROP TABLE `' . $prefix . 'throttle_hits`');
            $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute(['0039_throttle_hits']);
            bts_out(true);
            PHP);
        bts_check(!th_table_exists($site) && (array)bts_run($site, 'bts_out(bms_pending_migration_names($pdo));') === ['0039_throttle_hits'], 'The site has the new files and 0039 waits to run');

        // The owner signs in, whatever came before, and reaches Admin.
        for ($attempt = 0; $attempt < 8; $attempt++) {
            bts_sign_in($site, 'owner', 'not-the-password-' . $attempt);
        }
        $owner = bts_login($site);
        $dashboard = bts_request($site, '/admin/', $owner);
        $check = bts_request($site, '/admin/system-check.php', $owner);
        $upgrade = bts_request($site, '/admin/upgrade.php', $owner);
        bts_check($owner !== [] && $dashboard['status'] === 200 && $upgrade['status'] === 200, 'After eight wrong passwords the owner signs in and opens Admin and Admin → Upgrade');
        bts_check($check['status'] === 200 && str_contains($check['body'], 'Pending database migrations: 0039_throttle_hits'), 'System Check names the pending migration');

        // What each limit does meanwhile.
        $jar = [];
        bts_check(str_contains(th_account($site, $jar, '127.0.0.60', 'resend_verification', ['username_or_email' => 'nobody'])['body'], TH_RESEND_ANSWER), 'A verification email resend gets the usual answer');
        bts_check(str_contains(th_register($site, '127.0.0.61', 'waiting')['body'], TH_REGISTRATION_REFUSED) && bts_row($site, 'users', 'username = ?', ['waiting']) === [], 'Registration is refused: ' . TH_REGISTRATION_REFUSED);
        $before = th_mail_count();
        $jar = [];
        $reset = th_account($site, $jar, '127.0.0.62', 'forgot_password', ['username_or_email' => 'reader'], '?action=forgot');
        bts_check(str_contains($reset['body'], TH_RESET_ANSWER) && th_mail_count() === $before, 'A password reset request gets the usual answer and sends nothing');
        $reader = bts_login($site, 'reader');
        $refused = th_comment($site, $reader, 'Waiting reader comment');
        bts_check($refused['status'] === 400 && str_contains($refused['body'], TH_COMMENT_FAILED) && bts_row($site, 'comments', 'body = ?', ['Waiting reader comment']) === [], 'A commenter\'s comment is refused: ' . TH_COMMENT_FAILED);
        th_comment($site, $owner, 'Waiting owner comment');
        bts_check(bts_row($site, 'comments', 'body = ?', ['Waiting owner comment']) !== [], 'The owner\'s comment is saved');
        $jar = [];
        bts_check(th_like($site, $jar, '127.0.0.63')['status'] === 200, 'A like is taken');
        $jar = [];
        $found = bts_request($site, '/search.php?q=limits', $jar, null, ['bind' => '127.0.0.63']);
        bts_check($found['status'] === 200 && str_contains($found['body'], 'limits-fixture'), 'A search runs');
        $share = th_share($site, $owner);
        $home = bts_request($site, '/', $owner);
        bts_check($share['status'] === 302 && !str_ends_with($share['location'], '/?bms-shared=1') && str_contains(th_flash($home['body']), 'Too many mobile share attempts.'), 'A mobile share is refused and says so');
        $api = th_api($site, $tokens['first'], '127.0.0.64');
        bts_check($api['status'] === 429 && bts_header($api, 'Retry-After') === '60', 'A Remote API request with a token gets HTTP 429 with Retry-After: 60 (' . bts_header($api, 'Retry-After') . ')');
        $federation = (array)bts_run($site, <<<'PHP'
            require_once bms_root_path('app/activitypub-inbox.php');
            $out = [];
            foreach ([
                'activity' => static fn() => bms_activitypub_enforce_stage5_rate_limit('https://remote.example/users/a', 'Create'),
                'lookup' => static fn() => bms_activitypub_reserve_actor_discovery('https://remote.example/users/a', '198.51.100.70'),
            ] as $name => $call) {
                try {
                    $call();
                    $out[$name] = 'allowed';
                } catch (BmsThrottleUnavailableException $e) {
                    $out[$name] = $e->tableMissing() ? 'waits' : 'unavailable';
                }
            }
            bts_out($out);
            PHP);
        bts_check($federation === ['activity' => 'waits', 'lookup' => 'waits'], 'ActivityPub inbound activities and actor lookups stop, so the inbox answers 503 and senders retry (' . bts_show($federation) . ')');
        bts_check(!th_table_exists($site), 'No limit creates the table');

        // Finishing the upgrade starts the limits again.
        $run = bts_capture([PHP_BINARY, bts_site($site)['root'] . '/scripts/run-migrations.php', '--run', '--confirm-backup', '--from-version=0.8.7'], null, 300, null, bts_site($site)['root']);
        bts_check($run['status'] === 0 && th_table_exists($site) && (array)bts_run($site, 'bts_out(bms_pending_migration_names($pdo));') === [], 'The migration helper runs 0039 and creates the table' . ($run['status'] === 0 ? '' : ': ' . trim($run['stdout'] . ' ' . $run['stderr'])));
        $jar = [];
        th_account($site, $jar, '127.0.0.65', 'login', ['username' => 'writer', 'password' => 'not-the-password']);
        bts_check(th_hits($site, 'sign_in') === 1, 'Sign-in counts again');
    });

bts_finish('Throttle test');
