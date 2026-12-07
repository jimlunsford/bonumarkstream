<?php
/**
 * Admin Dashboard states and security HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Dashboard Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test', 'stream_published_at_utc_cutover' => '2025-01-01 00:00:00'],
    'accounts' => ['commenter' => 'commenter'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
session_save_path($root . '/sessions');
require $root . '/_bonumark_stream/app/auth.php';
$pdo = bms_db();
bts_expect(!$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'Native PDO prepared statements remain enabled');
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$sessions = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}


$owner =& $sessions['owner'];
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$commenterId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='commenter'")->fetchColumn();
require_once $root . '/_bonumark_stream/app/dashboard.php';

// Ordinary scheduler lock contention holds saved records stable. No scheduler
// implementation, configuration or execution rule is bypassed or replaced.
$lockDir = $root . '/_bonumark_stream/tmp';
if (!is_dir($lockDir)) { mkdir($lockDir, 0700, true); }
$schedulerLock = fopen($lockDir . '/scheduled-tasks.lock', 'c');
bts_expect($schedulerLock !== false && flock($schedulerLock, LOCK_EX | LOCK_NB), 'Fixture holds the existing scheduler lock');
$snapshot = static function () use ($pdo, $prefix): array {
    $state = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (str_starts_with($table, $prefix)) {
            $rows = array_map('serialize', $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC));
            sort($rows);
            $state[$table] = hash('sha256', serialize($rows));
        }
    }
    ksort($state);
    return $state;
};
$dashboard = static function (string $label) use ($site, &$owner, $snapshot): string {
    $before = $snapshot();
    $response = bts_request($site, '/admin/index.php', $owner);
    bts_expect($response['status'] === 200, $label . ': Dashboard responds');
    bts_expect($before === $snapshot(), $label . ': no database rows changed');
    return $response['body'];
};
$noQuiet = static function (string $html, string $label): void {
    bts_expect(!str_contains($html, 'Nothing awaiting your review') && !str_contains($html, 'All clear'), $label . ': no false quiet or all-clear');
};
$html = $dashboard('All sources empty');
foreach (['Nothing awaiting your review', 'No comments awaiting review.', 'No commenter accounts awaiting approval.', 'No scheduled content.'] as $copy) {
    bts_expect(str_contains($html, $copy), 'Quiet includes ' . $copy);
}
foreach (['dashboard-metric-grid', 'Quick Actions', 'Publishing workspace', 'Recent Pages', 'Recent Stream Posts', 'System Status', 'Open Stream Composer'] as $removed) {
    bts_expect(!str_contains($html, $removed), 'Removed obsolete Dashboard component: ' . $removed);
}
bts_expect(substr_count($html, '<h1>') === 1 && str_contains($html, 'View site'), 'One heading and shared View site remain');
bts_expect(bms_dashboard_pending_review('comments') === ['state' => 'empty', 'count' => 0], 'Successful empty source has an explicit zero');

$commentSeed = $pdo->prepare("INSERT INTO `{$prefix}comments` (post_slug,user_id,body,status,created_at,updated_at) VALUES ('dashboard-fixture',?,'Pending fixture','pending',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$commentSeed->execute([$commenterId]);
$html = $dashboard('Pending comments only');
bts_expect(str_contains($html, '1 comment awaiting review') && !str_contains($html, 'awaiting your approval') && str_contains($html, 'comments.php?status=pending'), 'Comments independently link to moderation');
$noQuiet($html, 'Pending comments');
$pdo->exec("UPDATE `{$prefix}comments` SET status='approved'");
$pdo->exec("UPDATE `{$prefix}users` SET status='pending' WHERE id={$commenterId}");
$html = $dashboard('Pending approval only');
bts_expect(str_contains($html, '1 commenter awaiting your approval') && !str_contains($html, '1 comment awaiting review') && str_contains($html, 'users.php?status=pending'), 'Verified pending commenter is owner review work');
bts_expect(!str_contains($html, 'Approval needed'), 'Dashboard does not repeat the shared approval banner');
bts_expect(bms_dashboard_pending_review('accounts') === ['state' => 'populated', 'count' => 1], 'Dashboard approval source reports the verified pending account independently');
$otherScreen = bts_request($site, '/admin/media.php', $owner);
$sharedPending = bms_user_pending_counts();
bts_expect(str_contains($otherScreen['body'], 'Approval needed') === ($sharedPending['pending_approval'] > 0), 'Other Admin screens preserve the existing shared helper banner result');
if ($sharedPending['pending_approval'] === 0) {
    fwrite(STDOUT, "NOTE Existing shared helper reports zero for this verified-pending fixture; Dashboard independently reports one.\n");
}
$noQuiet($html, 'Pending approval');
$pdo->exec("UPDATE `{$prefix}comments` SET status='pending'");
$html = $dashboard('Both pending categories');
bts_expect(str_contains($html, '1 comment awaiting review') && str_contains($html, '1 commenter awaiting your approval'), 'Both review rows survive independently');
$pdo->exec("UPDATE `{$prefix}comments` SET status='trash'");
$pdo->exec("UPDATE `{$prefix}users` SET email_verified_at=NULL WHERE id={$commenterId}");
$html = $dashboard('Pending email verification only');
bts_expect(str_contains($html, 'Nothing awaiting your review') && !str_contains($html, 'awaiting your approval'), 'Pending email verification and Trash are not owner tasks');

$seedPost = static function (string $slug, string $title, ?string $due, string $body = 'Saved fixture body') use ($pdo, $prefix, $ownerId): void {
    bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'body' => $body, 'date' => '2026-01-01', 'scheduled_at' => $due ?? ''], 'scheduled', $slug . '.md', $ownerId);
};
$futureYear = (int)gmdate('Y') + 2;
$winter = $futureYear . '-01-15 14:00:00';
$summer = $futureYear . '-07-15 14:00:00';
$seedPost('later', 'Later scheduled record', $summer);
$html = $dashboard('One future record');
bts_expect(str_contains($html, 'Scheduled next') && str_contains($html, 'Later scheduled record') && str_contains($html, '10:00 AM') && str_contains($html, 'America/Indiana/Indianapolis (EDT)'), 'Future saved UTC time converts with summer EDT');
$noQuiet($html, 'Future record');
$seedPost('earlier', 'Earliest saved record', $winter);
// More records than the older preview cap make truncated reads observable.
for ($n = 0; $n < 25; $n++) { $seedPost('extra-' . $n, 'Later extra ' . $n, $summer); }
$scheduled = bms_dashboard_scheduled_content();
$html = $dashboard('Multiple future records');
bts_expect($scheduled['count'] === 27 && str_contains($html, 'Earliest saved record') && !str_contains($html, 'Later scheduled record'), 'Entire scheduled set is read and earliest timestamp wins, not insertion order');
bts_expect(str_contains($html, '9:00 AM') && str_contains($html, 'America/Indiana/Indianapolis (EST)') && str_contains($html, $futureYear . '-01-15T09:00:00-05:00'), 'Winter uses date-appropriate EST and machine-readable local offset');
bts_expect(str_contains($html, 'content.php?status=scheduled'), 'Scheduled work links to the existing content filter');
$past = gmdate('Y-m-d H:i:s', time() - 86400);
$seedPost('past-due', 'Past due saved record', $past);
$html = $dashboard('Past due with future records');
bts_expect(str_contains($html, 'Scheduled content needs review') && str_contains($html, 'Past due saved record') && !str_contains($html, '>Scheduled next<') && !str_contains($html, 'scheduler failed'), 'Overdue record takes precedence without diagnosing scheduler failure');
$noQuiet($html, 'Mixed past and future');
$pdo->exec("DELETE FROM `{$prefix}posts` WHERE slug <> 'past-due'");
$html = $dashboard('Past due only');
bts_expect(str_contains($html, 'Scheduled content needs review') && str_contains($html, 'Scheduled for'), 'Past-due-only set retains its saved due time');
$noQuiet($html, 'Past due only');
$pdo->exec("DELETE FROM `{$prefix}posts`");
$seedPost('missing-due', 'Record missing due time', null);
$html = $dashboard('Missing saved timestamp');
bts_expect(str_contains($html, 'Scheduled content needs review') && str_contains($html, 'missing or invalid'), 'Missing saved timestamp remains known review work');
$noQuiet($html, 'Missing timestamp');
$pdo->exec("DELETE FROM `{$prefix}posts`");
$seedPost('escaped', '<script>alert(1)</script> & saved', $winter);
$html = $dashboard('Escaped saved title');
bts_expect(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; saved') && !str_contains($html, '<script>alert(1)'), 'Saved title is escaped');
$pdo->exec("UPDATE `{$prefix}posts` SET title='',content_body='Stable excerpt fixture'");
$html = $dashboard('Untitled record');
bts_expect(str_contains($html, 'Stable excerpt fixture'), 'Untitled schedule uses the saved body excerpt');

// Deliberate real SQL failures, never empty tables or result stubs. Rename
// source-specific columns so authentication remains available independently.
$failures = [
    'comments' => ['comments', 'status', 'Comments unavailable'],
    'accounts' => ['users', 'email_verified_at', 'Commenter accounts unavailable'],
    'scheduled' => ['posts', 'scheduled_at', 'Scheduled content unavailable'],
];
foreach ($failures as $name => [$table, $column, $message]) {
    $pdo->exec("ALTER TABLE `{$prefix}{$table}` RENAME COLUMN `{$column}` TO `dashboard_unavailable_column`");
    try {
        $result = $name === 'scheduled' ? bms_dashboard_scheduled_content() : bms_dashboard_pending_review($name);
        bts_expect($result['state'] === 'unavailable' && $result['count'] === null, $name . ': SQL exception returns unavailable with null, never zero');
        $html = $dashboard($name . ' source unavailable');
        bts_expect(str_contains($html, $message), $name . ': failed source is identified');
        bts_expect(!str_contains($html, 'SQLSTATE') && !str_contains($html, 'dashboard_unavailable_column'), $name . ': query details are not disclosed');
        $noQuiet($html, $name . ' source failed');
    } finally {
        $pdo->exec("ALTER TABLE `{$prefix}{$table}` RENAME COLUMN `dashboard_unavailable_column` TO `{$column}`");
    }
}
$pdo->exec("UPDATE `{$prefix}comments` SET status='pending'");
$pdo->exec("UPDATE `{$prefix}users` SET email_verified_at=UTC_TIMESTAMP() WHERE id={$commenterId}");
$pdo->exec("ALTER TABLE `{$prefix}comments` RENAME COLUMN status TO dashboard_unavailable_column");
try {
    $html = $dashboard('Partial failure with known review work');
    bts_expect(str_contains($html, 'Comments unavailable') && str_contains($html, '1 commenter awaiting your approval') && str_contains($html, 'Scheduled next'), 'Failed comments retain independently known approval and future schedule');
    $pdo->exec("ALTER TABLE `{$prefix}posts` RENAME COLUMN scheduled_at TO dashboard_unavailable_column");
    try {
        $html = $dashboard('Multiple sources unavailable');
        bts_expect(str_contains($html, 'Comments unavailable') && str_contains($html, 'Scheduled content unavailable') && str_contains($html, '1 commenter awaiting your approval'), 'Multiple failures retain the remaining known task');
        $noQuiet($html, 'Multiple failed sources');
        $pdo->exec("ALTER TABLE `{$prefix}users` RENAME COLUMN email_verified_at TO dashboard_unavailable_column");
        try {
            $html = $dashboard('All included sources unavailable');
            bts_expect(str_contains($html, 'Commenter accounts unavailable'), 'All failed sources remain explicit');
            $noQuiet($html, 'All failed sources');
        } finally { $pdo->exec("ALTER TABLE `{$prefix}users` RENAME COLUMN dashboard_unavailable_column TO email_verified_at"); }
    } finally { $pdo->exec("ALTER TABLE `{$prefix}posts` RENAME COLUMN dashboard_unavailable_column TO scheduled_at"); }
} finally { $pdo->exec("ALTER TABLE `{$prefix}comments` RENAME COLUMN dashboard_unavailable_column TO status"); }

$pdo->exec("UPDATE `{$prefix}users` SET status='active' WHERE id={$commenterId}");
$before = $snapshot();
foreach (['GET', 'POST'] as $method) {
    foreach (['guest', 'commenter'] as $actor) {
        $cookies = $actor === 'guest' ? [] : $sessions['commenter'];
        $response = bts_request($site, '/admin/index.php', $cookies, $method === 'POST' ? ['action' => 'publish', 'id' => 1] : null);
        bts_expect($response['status'] === ($actor === 'guest' ? 302 : 403) && !str_contains($response['body'], 'Scheduled next'), $actor . ' cannot read or invoke Dashboard through ' . $method);
    }
}
bts_expect($snapshot() === $before, 'Unauthorized requests do not mutate the database');
$html = $dashboard('Restored sources');
bts_expect(str_contains($html, '1 comment awaiting review') && !str_contains($html, 'Comments unavailable'), 'Source recovery restores real results');
foreach (['/admin/comments.php?status=pending', '/admin/users.php?status=pending', '/admin/content.php?status=scheduled'] as $path) {
    $response = bts_request($site, $path, $owner);
    bts_expect($response['status'] === 200, 'Contextual destination responds: ' . $path);
}

// The unchanged scheduler still runs on Admin entry when the lock is free.
$pdo->exec("DELETE FROM `{$prefix}posts`");
$seedPost('automatic-publication', 'Automatic publication fixture', $past);
$pdo->exec("DELETE FROM `{$prefix}settings` WHERE setting_key='scheduled_tasks_last_run_at'");
flock($schedulerLock, LOCK_UN);
fclose($schedulerLock);
$schedulerLock = null;
$response = bts_request($site, '/admin/index.php', $owner);
bts_expect($response['status'] === 200 && $pdo->query("SELECT status FROM `{$prefix}posts` WHERE slug='automatic-publication'")->fetchColumn() === 'published', 'Existing header automatically publishes due content when its lock is free');
bts_expect(!str_contains($response['body'], 'Automatic publication fixture') && !str_contains($response['body'], 'Scheduled content needs review'), 'Dashboard reads after automatic publication, not a stale pre-header snapshot');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Dashboard introduces no migration');

bts_finish('Admin Dashboard runtime regression');
