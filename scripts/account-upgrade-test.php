<?php
/**
 * Upgrade regression test for migration 0029 (accounts, sessions, limits).
 *
 * Builds a disposable install (scripts/fixtures/disposable-site.php) whose
 * database is complete through 0028, seeds it the way earlier versions store
 * data (an owner, commenters, two accounts sharing one address, blank
 * addresses, signed-in sessions, remembered devices, comments, and the old
 * Sendmail setting), interrupts 0029 part way, then resumes it through the
 * owner-run migration helper. It verifies that no existing value changed,
 * that the new state is exactly as designed, that sessions signed in before
 * the upgrade sign in once more, and that remembered devices from before the
 * upgrade keep working until a credential change.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

const BMS_UP_MIGRATION = '0029_accounts_sessions_and_limits';
// 0039 removes login_attempts, which 0029 indexes, so it runs after 0029
// here too, as on every site.
const BMS_UP_LATER_MIGRATION = '0039_throttle_hits';
const BMS_UP_PASSWORD = 'Upgrade-Fixture-Pass-29';

/** All rows of a table, keyed by id, limited to the listed columns. */
function bms_up_rows(string $table, array $columns, string $key = 'id'): array
{
    global $pdo, $prefix;
    $rows = [];
    foreach ($pdo->query('SELECT * FROM `' . $prefix . $table . '` ORDER BY `' . $key . '`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(string)$row[$key]] = array_intersect_key($row, array_flip($columns));
    }
    return $rows;
}

function bms_up_columns(string $table): array
{
    global $pdo, $prefix;
    return array_column($pdo->query('SHOW COLUMNS FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC), 'Field');
}

function bms_up_index(string $table, string $name): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SHOW INDEX FROM `' . $prefix . $table . '` WHERE Key_name = ' . $pdo->quote($name))->fetchAll(PDO::FETCH_ASSOC);
    return $rows;
}

/** Write a PHP session file the way earlier versions signed accounts in. */
function bms_up_legacy_session(int $userId): string
{
    global $root;
    $id = bin2hex(random_bytes(16));
    $csrf = bin2hex(random_bytes(32));
    file_put_contents($root . '/sessions/sess_' . $id, 'bms_logged_in|b:1;bms_user_id|i:' . $userId . ';csrf_token|s:64:"' . $csrf . '";');
    return $id;
}

function bms_up_migrations_runner(string $root): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.5 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

// The test writes the configuration and builds the earlier database itself;
// the site is served once the upgrade has run.
$site = bts_site_start(['install' => false, 'serve' => false]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
$salt = bin2hex(random_bytes(24));
$config = [
    'site_name' => 'Upgrade Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
    'timezone' => 'UTC', 'base_url' => $base, 'base_path' => '', 'security_salt' => $salt,
    'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
    'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled',
    'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
        'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
];
file_put_contents($root . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
touch($root . '/_bonumark_stream/installed.lock');
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
bms_database_require_supported($pdo);
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

// A database complete through 0028: every earlier migration, recorded in
// the ledger, exactly as the installer and upgrades leave it. The later
// migrations that do not depend on 0029 have run too.
$migrationFiles = glob($root . '/_bonumark_stream/migrations/*.php') ?: [];
sort($migrationFiles);
$pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
foreach ($migrationFiles as $file) {
    $name = basename($file, '.php');
    if ($name === BMS_UP_MIGRATION || $name === BMS_UP_LATER_MIGRATION) {
        continue;
    }
    foreach (bms_migration_statements($name, $file) as $statement) {
        bms_exec_migration_statement($pdo, $statement, $prefix);
    }
    $ledger->execute([$name]);
}
// The PHP steps, which the runner runs after every SQL migration.
foreach (bms_migration_step_files() as $name => $file) {
    bms_run_migration_step($pdo, $prefix, $name, $file);
}
bts_check(!in_array('session_version', bms_up_columns('users'), true) && bms_pending_migration_names($pdo) === [BMS_UP_MIGRATION, BMS_UP_LATER_MIGRATION], 'The fixture starts complete through 0028 with only 0029 and 0039 pending');

// Seed data as earlier versions wrote it.
$setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
foreach ($config as $key => $value) {
    if (is_string($value)) {
        $setting->execute([$key, $value]);
    }
}
$setting->execute(['mail_sendmail_path', '/opt/legacy/sendmail']);
// An established site already has its timestamp cutover, so the runner's
// standard cutover repair leaves settings alone.
$setting->execute(['stream_published_at_utc_cutover', '2025-01-01 00:00:00']);
$hash = password_hash(BMS_UP_PASSWORD, PASSWORD_DEFAULT);
$user = $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, bio, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, '2026-01-02 03:04:05', ?, ?, ?, ?, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
$accounts = [
    ['owner', 'Owner Person', 'Owner@Example.test', 'Owner bio', 'admin', 'active'],
    ['reader', 'Reader', 'reader@example.test', '', 'commenter', 'active'],
    ['twin-old', 'Twin Old', 'twin@example.test', '', 'commenter', 'active'],
    ['twin-new', 'Twin New', 'TWIN@example.test', '', 'commenter', 'active'],
    ['blank-one', 'Blank One', '', '', 'commenter', 'active'],
    ['blank-two', 'Blank Two', '', '', 'commenter', 'active'],
    ['waiting', 'Waiting', 'waiting@example.test', '', 'commenter', 'pending'],
    ['retired', 'Retired', 'retired@example.test', '', 'commenter', 'inactive'],
];
$ids = [];
foreach ($accounts as [$username, $display, $email, $bio, $role, $status]) {
    $user->execute([$username, $display, $email, $bio, $hash, $role, $status]);
    $ids[$username] = (int)$pdo->lastInsertId();
}
$remember = $pdo->prepare('INSERT INTO `' . $prefix . 'remember_tokens` (user_id, selector, token_hash, user_agent_hash, expires_at, created_at) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 DAY), UTC_TIMESTAMP())');
$devices = [];
foreach (['owner' => 'Owner Desktop', 'reader' => 'Reader Phone'] as $username => $agent) {
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $remember->execute([$ids[$username], $selector, hash('sha256', $validator), hash('sha256', $agent . '|' . $salt)]);
    $devices[$username] = ['cookie' => $selector . ':' . $validator, 'agent' => $agent];
}
$pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at) VALUES (?, 'Upgrade post', 'upgrade-post', 'published', 'stream', 'Upgrade post', 'Body.', 'Stream', 'stream', '2026-01-03', '2026-01-03 00:00:00', '2026-01-03 00:00:00', '2026-01-03 00:00:00')")->execute([$ids['owner']]);
$postId = (int)$pdo->lastInsertId();
$comment = $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, body, status, ip_hash, user_agent_hash, created_at, updated_at, approved_at) VALUES ('upgrade-post', ?, ?, ?, 'approved', ?, ?, '2026-01-04 00:00:00', '2026-01-04 00:00:00', '2026-01-04 00:00:00')");
foreach (['reader', 'twin-old', 'twin-new'] as $username) {
    $comment->execute([$postId, $ids[$username], 'Comment by ' . $username, hash('sha256', 'ip'), hash('sha256', 'ua')]);
}
$pdo->prepare('INSERT INTO `' . $prefix . "login_attempts` (username, ip_hash, success, attempted_at) VALUES ('owner', ?, 0, '2026-01-05 00:00:00')")->execute([hash('sha256', 'old')]);

// Signed-in sessions from before the upgrade carry no credential version.
$sessions = [
    'owner-a' => bms_up_legacy_session($ids['owner']),
    'owner-b' => bms_up_legacy_session($ids['owner']),
    'reader' => bms_up_legacy_session($ids['reader']),
];

$userColumns = bms_up_columns('users');
$before = [
    'users' => bms_up_rows('users', $userColumns),
    'comments' => bms_up_rows('comments', bms_up_columns('comments')),
    'remember_tokens' => bms_up_rows('remember_tokens', bms_up_columns('remember_tokens')),
    'posts' => bms_up_rows('posts', bms_up_columns('posts')),
    'settings' => bms_up_rows('settings', ['setting_key', 'setting_value'], 'setting_key'),
];

// Interrupt 0029 after its columns exist, before the unique key, with a
// repeated claim written in between, as an interrupted upgrade could
// leave it. Then resume through the owner-run helper.
$statements = require $root . '/_bonumark_stream/migrations/' . BMS_UP_MIGRATION . '.php';
$uniqueAt = null;
foreach ($statements as $index => $statement) {
    if (str_contains($statement, 'ADD UNIQUE KEY `email_normalized`')) {
        $uniqueAt = $index;
        break;
    }
    if (!str_starts_with(ltrim($statement), 'UPDATE')) {
        bms_exec_migration_statement($pdo, $statement, $prefix);
    }
}
bts_check($uniqueAt !== null && in_array('email_normalized', bms_up_columns('users'), true) && bms_up_index('users', 'email_normalized') === [], 'The interrupted attempt stopped after adding columns and before the unique key');
$pdo->prepare('UPDATE `' . $prefix . "users` SET email_normalized = 'collision@example.test' WHERE username IN ('reader', 'blank-one')")->execute();

$run = bms_up_migrations_runner($root);
bts_check($run['code'] === 0 && str_contains($run['output'], BMS_UP_MIGRATION) && str_contains($run['output'], BMS_UP_LATER_MIGRATION), 'The owner-run migration helper resumes and completes 0029, then runs 0039');
if ($run['code'] !== 0) {
    fwrite(STDOUT, $run['output'] . "\n");
}
bts_check(bms_pending_migration_names($pdo) === [], 'No migration is pending afterwards');
$again = bms_up_migrations_runner($root);
bts_check($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0'), 'Running the helper again finds nothing to do');

// Every value that existed before is unchanged. Only the Sendmail row is gone.
$after = [
    'users' => bms_up_rows('users', $userColumns),
    'comments' => bms_up_rows('comments', array_keys(reset($before['comments']) ?: [])),
    'remember_tokens' => bms_up_rows('remember_tokens', array_keys(reset($before['remember_tokens']) ?: [])),
    'posts' => bms_up_rows('posts', array_keys(reset($before['posts']) ?: [])),
    'settings' => bms_up_rows('settings', ['setting_key', 'setting_value'], 'setting_key'),
];
foreach (['users', 'comments', 'remember_tokens', 'posts'] as $table) {
    bts_check($after[$table] === $before[$table], 'Every existing ' . $table . ' value is unchanged (' . count($before[$table]) . ' rows)');
}
$expectedSettings = $before['settings'];
unset($expectedSettings['mail_sendmail_path']);
$afterSettings = $after['settings'];
$hold = $afterSettings['comments_hold_first_comment']['setting_value'] ?? null;
unset($afterSettings['comments_hold_first_comment']);
bts_check($afterSettings === $expectedSettings && !isset($after['settings']['mail_sendmail_path']), 'Settings are unchanged except the removed Sendmail row');
bts_check($hold === '0', 'Holding first comments for review starts off');

// New state is exactly as designed.
$state = [];
foreach ($pdo->query('SELECT username, session_version, email_normalized, pending_email, pending_email_token_hash, pending_email_expires_at FROM `' . $prefix . 'users`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $state[$row['username']] = $row;
}
bts_check(array_unique(array_map('intval', array_column($state, 'session_version'))) === [1], 'Every account starts on credential generation 1');
$claims = array_map(static fn(array $row): ?string => $row['email_normalized'], $state);
bts_check($claims === [
    'owner' => 'owner@example.test', 'reader' => 'reader@example.test',
    'twin-old' => null, 'twin-new' => null, 'blank-one' => null, 'blank-two' => null,
    'waiting' => 'waiting@example.test', 'retired' => 'retired@example.test',
], 'Unique addresses are claimed in lowercase; the shared pair and blank addresses stay unclaimed; the repeated claim left by the interrupted attempt is cleared');
bts_check(count(array_filter($state, static fn(array $row): bool => $row['pending_email'] !== null || $row['pending_email_token_hash'] !== null || $row['pending_email_expires_at'] !== null)) === 0, 'No email change is pending');
$unique = bms_up_index('users', 'email_normalized');
bts_check($unique !== [] && (int)$unique[0]['Non_unique'] === 0, 'The normalized email claim is uniquely indexed');
foreach ([['comments', 'user_created'], ['comments', 'ip_created'], ['users', 'pending_email_token_hash'], ['throttle_hits', 'bucket_key_one']] as [$table, $index]) {
    bts_check(bms_up_index($table, $index) !== [], 'Index ' . $table . '.' . $index . ' exists');
}
bts_check($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix . 'login_attempts')))->fetch() === false, 'The sign-in attempts table that 0029 indexed is removed by 0039, its old attempt with it');

// The upgraded site, through HTTP.
bts_server_launch($site);

$ownerA = ['bms_session_root' => $sessions['owner-a']];
$ownerB = ['bms_session_root' => $sessions['owner-b']];
$reader = ['bms_session_root' => $sessions['reader']];
// Sessions signed in before the upgrade carry no install fingerprint, so
// each signs in once more.
bts_check(bts_request($site, '/admin/index.php', $ownerA)['status'] === 302 && bts_request($site, '/admin/index.php', $ownerB)['status'] === 302, 'Owner sessions signed in before the upgrade sign in once more');
$readerPage = bts_request($site, '/account.php', $reader);
bts_check($readerPage['status'] === 200 && !str_contains($readerPage['body'], 'Your account'), 'A commenter session signed in before the upgrade signs in once more');
foreach ($devices as $username => $device) {
    $jar = ['bms_remember' => $device['cookie']];
    $page = $username === 'owner' ? bts_request($site, '/admin/index.php', $jar, null, ['user_agent' => $device['agent']]) : bts_request($site, '/account.php', $jar, null, ['user_agent' => $device['agent']]);
    bts_check($username === 'owner' ? $page['status'] === 200 : str_contains($page['body'], 'Your account'), 'A device remembered before the upgrade still signs in: ' . $username);
}

// The owner signs in again, in two browsers.
$ownerA = bts_login($site, 'owner', BMS_UP_PASSWORD);
$ownerB = bts_login($site, 'owner', BMS_UP_PASSWORD);
bts_check(bts_request($site, '/admin/index.php', $ownerA)['status'] === 200 && bts_request($site, '/admin/index.php', $ownerB)['status'] === 200, 'The owner signs in again after the upgrade, in two browsers');

$check = bts_request($site, '/admin/system-check.php', $ownerA);
bts_check(str_contains($check['body'], 'Account email addresses') && str_contains($check['body'], 'twin-old, twin-new'), 'System Check lists the two accounts that share an address for the owner to resolve');

// The first credential change after the upgrade signs the other session
// out, and the owner can resolve the shared pair.
$page = bts_request($site, '/admin/user.php', $ownerA);
bts_request($site, '/admin/user.php', $ownerA, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BMS_UP_PASSWORD, 'new_password' => 'Upgraded-Owner-Pass-30', 'confirm_password' => 'Upgraded-Owner-Pass-30']);
bts_check(bts_request($site, '/admin/index.php', $ownerB)['status'] === 302, 'After a password change, the other session is signed out');
bts_check(bts_request($site, '/admin/index.php', $ownerA)['status'] === 200, 'The session that changed it stays signed in');
$ownerDevice = ['bms_remember' => $devices['owner']['cookie']];
bts_check(bts_request($site, '/admin/index.php', $ownerDevice, null, ['user_agent' => $devices['owner']['agent']])['status'] === 302, 'The remembered owner device is signed out by the password change');

$page = bts_request($site, '/admin/user-edit.php?id=' . $ids['twin-new'], $ownerA);
bts_request($site, '/admin/user-edit.php?id=' . $ids['twin-new'], $ownerA, ['csrf_token' => bts_token($page['body']), 'action' => 'update_account', 'user_id' => $ids['twin-new'], 'username' => 'twin-new', 'display_name' => 'Twin New', 'email' => 'twin-new@example.test', 'status' => 'active', 'profile_visibility' => 'public', 'email_verified' => '1']);
$resolved = [];
foreach ($pdo->query('SELECT username, email, email_normalized FROM `' . $prefix . "users` WHERE username IN ('twin-old', 'twin-new') ORDER BY username")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $resolved[$row['username']] = [$row['email'], $row['email_normalized']];
}
bts_check($resolved === ['twin-new' => ['twin-new@example.test', 'twin-new@example.test'], 'twin-old' => ['twin@example.test', 'twin@example.test']], 'Changing one address of the pair claims both addresses');
$check = bts_request($site, '/admin/system-check.php', $ownerA);
bts_check(str_contains($check['body'], 'Each account email address belongs to one account.'), 'System Check then reports no shared address');

if (bts_failed() && is_file($root . '/http.log')) {
    fwrite(STDERR, "HTTP server log (tail):\n" . substr((string)file_get_contents($root . '/http.log'), -3000) . "\n");
}
bts_finish('Migration 0029 upgrade test');
