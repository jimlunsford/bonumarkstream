<?php
/**
 * Pending account counts (Work 64B): bms_user_pending_counts() counts the
 * accounts waiting for email verification and those waiting for an
 * admin's approval, on MySQL with strict SQL modes as on MariaDB, and
 * Admin shows the counts and lowers them when the owner approves.
 *
 * A disposable site gets pending accounts, some with a verified email
 * address and some without, and active and inactive ones that are not
 * counted. The test reads the counts, Admin → Users and Registration,
 * and the "Approval needed" notice another Admin page shows, then
 * approves the waiting accounts one at a time through Admin → Users. It
 * also checks that no SQL of the application compares a DATETIME column
 * with an empty string, which strict SQL modes refuse.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files, sessions and the loopback HTTP server are
 * temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start(['config' => ['site_name' => 'Pending Accounts Fixture', 'site_tagline' => 'Pending accounts']]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
$pdo = bts_pdo();
$serverMode = (string)$pdo->query('SELECT @@GLOBAL.sql_mode')->fetchColumn();
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ', sql_mode ' . ($serverMode !== '' ? $serverMode : '(none)') . "\n");

// Three accounts wait for approval, two for email verification; one is active and one inactive.
$insert = $pdo->prepare("INSERT INTO `{$prefix}users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'commenter', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$hash = password_hash('pending-account-password', PASSWORD_DEFAULT);
$accounts = ['ada' => ['2026-12-01 10:00:00', 'pending'], 'ben' => ['2026-12-02 11:00:00', 'pending'], 'cleo' => ['2026-12-03 12:00:00', 'pending'],
    'dan' => [null, 'pending'], 'eve' => [null, 'pending'], 'fay' => ['2026-12-04 13:00:00', 'active'], 'gus' => [null, 'inactive']];
$ids = [];
foreach ($accounts as $name => [$verified, $status]) {
    $insert->execute([$name, ucfirst($name), $name . '@example.test', $verified, $hash, $status]);
    $ids[$name] = (int)$pdo->lastInsertId();
}

/** The counts as the site makes them, in a process of its own with the site's database session. */
$counts = static function () use ($site): array {
    return (array)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/auth.php';\nbts_out(bms_user_pending_counts());");
};
$owner = bts_login($site);
/** Check the counts, Users, Registration, and the notice on another Admin page. */
$expect = static function (int $verification, int $approval, string $when) use ($site, &$owner, $counts): void {
    $made = $counts();
    bts_check($made === ['pending_verification' => $verification, 'pending_approval' => $approval], $when . ': the counts are ' . $verification . ' waiting for verification and ' . $approval . ' for approval (' . bts_show($made) . ')');
    $users = bts_request($site, '/admin/users.php', $owner);
    bts_check($users['status'] === 200 && str_contains($users['body'], 'Pending verification <strong>' . $verification . '</strong>') && str_contains($users['body'], 'Pending approval <strong>' . $approval . '</strong>'), $when . ': Admin → Users shows both counts');
    $registration = bts_request($site, '/admin/registration.php', $owner);
    $summary = $verification . ' waiting for email verification and ' . $approval . ' waiting for admin approval.';
    bts_check($registration['status'] === 200 && ($verification + $approval === 0 ? !str_contains($registration['body'], 'waiting for admin approval.') : str_contains($registration['body'], $summary)), $when . ': Admin → Registration ' . ($verification + $approval === 0 ? 'shows no pending accounts' : 'says "' . $summary . '"'));
    $other = bts_request($site, '/admin/settings.php', $owner);
    $notice = $approval === 1 ? '1 account is waiting for admin approval.' : $approval . ' accounts are waiting for admin approval.';
    bts_check($other['status'] === 200 && ($approval === 0 ? !str_contains($other['body'], 'Approval needed') : str_contains($other['body'], 'Approval needed') && str_contains($other['body'], $notice)), $when . ': another Admin page ' . ($approval === 0 ? 'shows no approval notice' : 'says "' . $notice . '"'));
};

bts_section('The counts', static function () use ($expect): void {
    $expect(2, 3, 'Before any approval');
});

bts_section('Approve lowers the count', static function () use ($site, &$owner, $ids, $expect, $pdo, $prefix): void {
    foreach (['ada' => [2, 2], 'ben' => [2, 1], 'cleo' => [2, 0]] as $name => [$verification, $approval]) {
        $page = bts_request($site, '/admin/users.php?status=pending', $owner);
        $response = bts_request($site, '/admin/users.php?status=pending', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'approve', 'user_id' => (string)$ids[$name]]);
        $status = (string)$pdo->query("SELECT status FROM `{$prefix}users` WHERE id = " . (int)$ids[$name])->fetchColumn();
        bts_check($response['status'] === 302 && $status === 'active', 'Approving ' . $name . ' makes the account active (HTTP ' . $response['status'] . ', ' . $status . ')');
        $expect($verification, $approval, 'After approving ' . $name);
    }
});

bts_section('An account verifies its email address', static function () use ($pdo, $prefix, $ids, $expect): void {
    $pdo->exec("UPDATE `{$prefix}users` SET email_verified_at = UTC_TIMESTAMP() WHERE id = " . (int)$ids['dan']);
    $expect(1, 1, 'After dan verifies');
});

bts_section('No SQL compares a DATETIME with an empty string', static function () use ($root): void {
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $relative = substr((string)$file, strlen($root) + 1);
        if (!str_ends_with($relative, '.php') || preg_match('#^(scripts|media|sessions)/#', $relative) === 1) {
            continue;
        }
        foreach (token_get_all((string)file_get_contents((string)$file)) as $token) {
            // A column that holds a date or time: *_at, or date_published.
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                && preg_match("/\\b(?:\\w+_at|date_published)`?\\s*(?:=|<>|!=)\\s*(?:''|\\\\'\\\\')/", $token[1]) === 1) {
                $found[] = $relative . ':' . $token[2];
            }
        }
    }
    bts_check($found === [], 'No SQL of the application compares a date column with \'\' (' . implode(', ', $found) . ')');
});

bts_finish('Pending account counts test');
