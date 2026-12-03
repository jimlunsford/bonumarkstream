<?php
/**
 * Old sign-in and verification-resend attempts are pruned: HTTP regression
 * test (Work 55B).
 *
 * A disposable install holds sign-in and verification-resend attempts from
 * a week ago, a day ago, and two hours ago. A sign-in on the account page,
 * a sign-in through Admin, and a verification resend each remove the
 * attempts older than a day, as password reset attempts already are, and
 * keep the recent ones and the attempt they record.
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

/** Add attempts a week, a day and a bit, and two hours old to a table, in the site's own time. */
function ap_seed(string $site, string $table): void
{
    bts_run($site, <<<'PHP'
        $table = $prefix . (string)$arguments['table'];
        foreach (['seed-week' => '7 DAY', 'seed-day' => '25 HOUR', 'seed-recent' => '2 HOUR'] as $marker => $age) {
            if ($arguments['table'] === 'login_attempts') {
                $pdo->exec('INSERT INTO `' . $table . "` (username, ip_hash, success, attempted_at) VALUES ('" . $marker . "', '" . $marker . "', 0, NOW() - INTERVAL " . $age . ')');
            } else {
                $pdo->exec('INSERT INTO `' . $table . "` (identifier_hash, ip_hash, mail_sent, attempted_at) VALUES ('" . $marker . "', '" . $marker . "', 0, NOW() - INTERVAL " . $age . ')');
            }
        }
        PHP, ['table' => $table]);
}

/** Rows of a table with one of the given ip_hash markers. */
function ap_count(string $site, string $table, array $markers): int
{
    $placeholders = implode(', ', array_fill(0, count($markers), '?'));
    $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . $table . '` WHERE ip_hash IN (' . $placeholders . ')');
    $statement->execute($markers);
    return (int)$statement->fetchColumn();
}

/** Rows of a table recorded by requests, not seeded by this test. */
function ap_recorded(string $site, string $table): int
{
    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . $table . "` WHERE ip_hash NOT LIKE 'seed-%'")->fetchColumn();
}

$sendmail = sys_get_temp_dir() . '/bms-attempt-pruning-sendmail-' . bin2hex(random_bytes(4));
file_put_contents($sendmail, "#!/bin/sh\ncat > /dev/null\nexit 0\n");
chmod($sendmail, 0700);

try {
    $site = bts_site_start(['source' => $source, 'config' => [
        'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Pruning Fixture',
        'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
    ]]);

    bts_section('A sign-in on the account page removes sign-in attempts older than a day', static function () use ($site): void {
        ap_seed($site, 'login_attempts');
        $jar = [];
        $page = bts_request($site, '/account.php', $jar);
        bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => 'owner', 'password' => 'not-the-password']);
        bts_check(ap_recorded($site, 'login_attempts') === 1, 'The wrong password is recorded as an attempt');
        bts_check(ap_count($site, 'login_attempts', ['seed-week', 'seed-day']) === 0, 'Attempts a week and a day old are removed');
        bts_check(ap_count($site, 'login_attempts', ['seed-recent']) === 1, 'An attempt from two hours ago is kept');
    });

    bts_section('A sign-in through Admin removes sign-in attempts older than a day', static function () use ($site): void {
        ap_seed($site, 'login_attempts');
        bts_check(ap_count($site, 'login_attempts', ['seed-week', 'seed-day']) >= 2, 'Old attempts are in place before the sign-in');
        bts_login($site);
        bts_check(ap_recorded($site, 'login_attempts') === 2, 'The sign-in is recorded as an attempt');
        bts_check(ap_count($site, 'login_attempts', ['seed-week', 'seed-day']) === 0, 'Attempts a week and a day old are removed');
        bts_check(ap_count($site, 'login_attempts', ['seed-recent']) === 2, 'Attempts from two hours ago are kept');
    });

    bts_section('A verification resend removes resend attempts older than a day', static function () use ($site): void {
        ap_seed($site, 'email_verification_attempts');
        $jar = [];
        $page = bts_request($site, '/account.php', $jar);
        $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'resend_verification'), 'action' => 'resend_verification', 'username_or_email' => 'nobody-here']);
        bts_check($response['status'] === 200, 'The resend form answers');
        bts_check(ap_recorded($site, 'email_verification_attempts') === 1, 'The resend is recorded as an attempt');
        bts_check(ap_count($site, 'email_verification_attempts', ['seed-week', 'seed-day']) === 0, 'Attempts a week and a day old are removed');
        bts_check(ap_count($site, 'email_verification_attempts', ['seed-recent']) === 1, 'An attempt from two hours ago is kept');
    });
} finally {
    @unlink($sendmail);
}

bts_finish('Attempt pruning test');
