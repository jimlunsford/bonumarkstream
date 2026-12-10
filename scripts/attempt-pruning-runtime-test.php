<?php
/**
 * Old rate limit hits are pruned: HTTP regression test (Work 55B, Work 64A).
 *
 * Every rate limit keeps its hits in one table, throttle_hits, and each hit
 * keeps the time after which no limit reads it. A disposable install holds
 * hits whose time ran out a week ago, a day ago, and a minute ago, and hits
 * that a limit still reads. A sign-in on the account page, a sign-in through
 * Admin, and a verification resend each record their own hit, remove the
 * hits whose time ran out, of every limit, and keep the hits still read.
 * One request removes at most 100, oldest first; the next removes the rest.
 *
 * BMS_ATTEMPT_PRUNING_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_ATTEMPT_PRUNING_TEST_SOURCE') ?: dirname(__DIR__);

/**
 * Add hits of $bucket whose time ran out a week ago, a day ago, and a
 * minute ago, and one a limit still reads, in the database's own time.
 * Each has its marker as its first key.
 */
function ap_seed(string $site, string $bucket): void
{
    bts_run($site, <<<'PHP'
        $table = $prefix . 'throttle_hits';
        $seeds = [
            'seed-week' => ['8 DAY', '- INTERVAL 7 DAY'],
            'seed-day' => ['25 HOUR', '- INTERVAL 1 DAY'],
            'seed-minute' => ['61 MINUTE', '- INTERVAL 1 MINUTE'],
            'seed-current' => ['10 MINUTE', '+ INTERVAL 50 MINUTE'],
        ];
        foreach ($seeds as $marker => [$age, $expires]) {
            $pdo->prepare('INSERT INTO `' . $table . "` (bucket, key_one, hit_at, expires_at) VALUES (:bucket, :marker, UTC_TIMESTAMP() - INTERVAL " . $age . ', UTC_TIMESTAMP() ' . $expires . ')')
                ->execute(['bucket' => (string)$arguments['bucket'], 'marker' => $marker]);
        }
        PHP, ['bucket' => $bucket]);
}

/** Hits whose first key is one of the given markers. */
function ap_count(string $site, array $markers): int
{
    $placeholders = implode(', ', array_fill(0, count($markers), '?'));
    $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'throttle_hits` WHERE key_one IN (' . $placeholders . ')');
    $statement->execute($markers);
    return (int)$statement->fetchColumn();
}

/** Hits of $bucket recorded by requests, not seeded by this test. */
function ap_recorded(string $site, string $bucket): int
{
    $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "throttle_hits` WHERE bucket = ? AND key_one NOT LIKE 'seed-%'");
    $statement->execute([$bucket]);
    return (int)$statement->fetchColumn();
}

$sendmail = sys_get_temp_dir() . '/bms-attempt-pruning-sendmail-' . bin2hex(random_bytes(4));
file_put_contents($sendmail, "#!/bin/sh\ncat > /dev/null\nexit 0\n");
chmod($sendmail, 0700);

try {
    $site = bts_site_start(['source' => $source, 'config' => [
        'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Pruning Fixture',
        'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
    ]]);

    bts_section('A sign-in on the account page removes the hits no limit reads', static function () use ($site): void {
        ap_seed($site, 'sign_in');
        ap_seed($site, 'like');
        $jar = [];
        $page = bts_request($site, '/account.php', $jar);
        bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => 'owner', 'password' => 'not-the-password']);
        bts_check(ap_recorded($site, 'sign_in') === 1, 'The wrong password is recorded as a hit');
        bts_check(ap_count($site, ['seed-week', 'seed-day', 'seed-minute']) === 0, 'Hits whose time ran out a week, a day, and a minute ago are removed, whatever their limit');
        bts_check(ap_count($site, ['seed-current']) === 2, 'Hits a limit still reads are kept');
    });

    bts_section('A sign-in through Admin removes the hits no limit reads', static function () use ($site): void {
        ap_seed($site, 'sign_in');
        bts_check(ap_count($site, ['seed-week', 'seed-day', 'seed-minute']) === 3, 'Old hits are in place before the sign-in');
        bts_login($site);
        bts_check(ap_recorded($site, 'sign_in') === 2, 'The sign-in is recorded as a hit');
        bts_check(ap_count($site, ['seed-week', 'seed-day', 'seed-minute']) === 0, 'Hits whose time ran out are removed');
        bts_check(ap_count($site, ['seed-current']) === 3, 'Hits a limit still reads are kept');
    });

    bts_section('A verification resend removes the hits no limit reads', static function () use ($site): void {
        ap_seed($site, 'verification_resend');
        $jar = [];
        $page = bts_request($site, '/account.php', $jar);
        $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'resend_verification'), 'action' => 'resend_verification', 'username_or_email' => 'nobody-here']);
        bts_check($response['status'] === 200, 'The resend form answers');
        bts_check(ap_recorded($site, 'verification_resend') === 1, 'The resend is recorded as a hit');
        bts_check(ap_count($site, ['seed-week', 'seed-day', 'seed-minute']) === 0, 'Hits whose time ran out are removed');
        bts_check(ap_count($site, ['seed-current']) === 4, 'Hits a limit still reads are kept');
    });

    bts_section('One request removes at most 100 hits, oldest first', static function () use ($site): void {
        bts_run($site, <<<'PHP'
            $insert = $pdo->prepare('INSERT INTO `' . $prefix . "throttle_hits` (bucket, key_one, hit_at, expires_at) VALUES ('comment', :marker, UTC_TIMESTAMP() - INTERVAL 2 DAY, UTC_TIMESTAMP() - INTERVAL :minutes MINUTE)");
            for ($i = 0; $i < 130; $i++) {
                // The first 30 ran out last: the request after next removes them.
                $insert->execute(['marker' => $i < 30 ? 'seed-last' : 'seed-first', 'minutes' => $i < 30 ? 5 : 600]);
            }
            PHP);
        $jar = [];
        $page = bts_request($site, '/account.php', $jar);
        bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => 'nobody-here', 'password' => 'not-the-password']);
        bts_check(ap_count($site, ['seed-first']) === 0 && ap_count($site, ['seed-last']) === 30, 'The first request removes the 100 hits whose time ran out first');
        $page = bts_request($site, '/account.php', $jar);
        bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => 'nobody-here', 'password' => 'not-the-password']);
        bts_check(ap_count($site, ['seed-last']) === 0, 'The next request removes the rest');
        bts_check(ap_count($site, ['seed-current']) === 4, 'Hits a limit still reads are still kept');
    });
} finally {
    @unlink($sendmail);
}

bts_finish('Attempt pruning test');
