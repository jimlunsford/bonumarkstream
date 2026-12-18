<?php
/**
 * Upgrade regression test for migration 0044 (the version setting removed).
 *
 * Builds a disposable install whose database is complete through 0043 and
 * holds what the installer of v0.8.9 or earlier stored: the setting
 * `version`, the version that installed the site, beside
 * `fresh_install_baseline`, which holds the same value. It holds an
 * account and posts too. Then upgrades it through the owner-run migration
 * helper, and checks that 0044 is the only pending migration, and that it:
 *
 * - removes the setting `version`;
 * - keeps `fresh_install_baseline`, and every other setting, table and row,
 *   a setting whose value is a version included;
 * - runs on a site that has no `version` setting, and changes nothing there;
 * - finds nothing to do when the helper runs again.
 *
 * scripts/default-settings-runtime-test.php checks that the installer
 * stores no `version` setting.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_upgrade44_ci_* tables are created
 * and removed. The checks and the cleanup of the tables and the temporary
 * folder come from scripts/fixtures/disposable-site.php.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_VERSION_SETTING_TEST_SOURCE') ?: dirname(__DIR__);
$temporary = bts_temp_dir('upgrade44');
$prefix = 'bms_upgrade44_ci_' . bin2hex(random_bytes(4)) . '_';
bts_track('tables', $prefix);
$pdo = null;
const BMS_UP44_MIGRATION = '0044_remove_version_setting';
// What the installer of the site stored, v0.8.8 here.
const BMS_UP44_INSTALLED = '0.8.8';

/**
 * Every table but the upgrade's own records (the migrations ledger and the
 * upgrade history the helper writes), and every setting but `version`: its
 * definition and a digest of all its rows.
 *
 * @return array<string,array{definition:string,rows:int,digest:string}>
 */
function bms_up44_snapshot(): array
{
    global $pdo, $prefix;
    $snapshot = [];
    foreach ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $table = substr((string)$table, strlen($prefix));
        if (in_array($table, ['migrations', 'upgrade_history'], true)) {
            continue;
        }
        $definition = (string)$pdo->query('SHOW CREATE TABLE `' . $prefix . $table . '`')->fetchColumn(1);
        $definition = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition) ?? $definition;
        $rows = $pdo->query('SELECT * FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
        if ($table === 'settings') {
            $rows = array_values(array_filter($rows, static fn(array $row): bool => $row['setting_key'] !== 'version'));
        }
        $encoded = array_map(static fn(array $row): string => (string)json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $rows);
        sort($encoded);
        $snapshot[$table] = ['definition' => $definition, 'rows' => count($rows), 'digest' => hash('sha256', implode("\n", $encoded))];
    }
    ksort($snapshot);
    return $snapshot;
}

/** The stored setting $key; null when it is missing. */
function bms_up44_setting(string $key): ?string
{
    global $pdo, $prefix;
    $statement = $pdo->prepare('SELECT setting_value FROM `' . $prefix . 'settings` WHERE setting_key = ?');
    $statement->execute([$key]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string)$value;
}

/** Store the version setting (null removes it) and mark 0044 as not run. */
function bms_up44_store(?string $version): void
{
    global $pdo, $prefix;
    $pdo->prepare('DELETE FROM `' . $prefix . "settings` WHERE setting_key = 'version'")->execute();
    if ($version !== null) {
        $pdo->prepare('INSERT INTO `' . $prefix . "settings` (setting_key, setting_value, updated_at) VALUES ('version', ?, '2025-01-01 00:00:00')")->execute([$version]);
    }
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP44_MIGRATION]);
}

function bms_up44_helper(string $root): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=' . BMS_UP44_INSTALLED . ' 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

try {
    bts_copy_tree($source, $temporary);
    // The package under test ends at 0044.
    foreach (array_merge(glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [], glob($temporary . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(BMS_UP44_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    foreach (['media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    $config = [
        'version' => BMS_UP44_INSTALLED,
        'site_name' => 'Upgrade 0044 Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'America/Phoenix', 'base_url' => 'https://upgrade44.example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'mail_transport' => 'disabled',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');
    require $temporary . '/_bonumark_stream/app/database.php';
    $pdo = bms_db();
    bms_database_require_supported($pdo);
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    // A database complete through 0043, recorded in the ledger as the
    // installer and earlier upgrades leave it.
    $migrationFiles = glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [];
    sort($migrationFiles);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
    $found = false;
    foreach ($migrationFiles as $file) {
        $name = basename($file, '.php');
        if ($name === BMS_UP44_MIGRATION) {
            $found = true;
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
    bts_check($found && bms_pending_migration_names($pdo) === [BMS_UP44_MIGRATION], 'The fixture starts complete through 0043 with only 0044 pending');

    // The site's content: what the installer stored, the owner, and a few posts.
    $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($config as $key => $value) {
        if (is_string($value) && $key !== 'version') {
            $setting->execute([$key, $value]);
        }
    }
    $setting->execute(['fresh_install_baseline', BMS_UP44_INSTALLED]);
    // Settings that hold a version, or the word, keep it.
    $setting->execute(['homepage_eyebrow', 'version']);
    $setting->execute(['site_footer_text', 'Version ' . BMS_UP44_INSTALLED]);
    $pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', 'unused', 'admin', 'active', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    $ownerId = (int)$pdo->lastInsertId();
    $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, '2025-01-02', 'x', '2025-01-02 00:00:00', '2025-01-02 00:00:00', '2025-01-02 00:00:00')");
    for ($index = 1; $index <= 3; $index++) {
        $insert->execute([$ownerId, 'Post ' . $index, 'post-' . $index, 'Written on version ' . BMS_UP44_INSTALLED . '.', 'content/published/post-' . $index . '.md']);
    }
    bms_stream_sort_keys_fill_missing();

    // The site as the installer of v0.8.8 left it.
    bms_up44_store(BMS_UP44_INSTALLED);
    $before = bms_up44_snapshot();
    $run = bms_up44_helper($temporary);
    bts_check($run['code'] === 0 && str_contains($run['output'], BMS_UP44_MIGRATION) && bms_pending_migration_names($pdo) === [],
        'The helper runs 0044, and nothing is left pending' . ($run['code'] === 0 ? '' : ' — helper: ' . $run['output']));
    bts_check(bms_up44_setting('version') === null, 'The version setting is removed (found ' . json_encode(bms_up44_setting('version')) . ')');
    bts_check(bms_up44_setting('fresh_install_baseline') === BMS_UP44_INSTALLED, 'fresh_install_baseline still names the version that installed the site (' . json_encode(bms_up44_setting('fresh_install_baseline')) . ')');
    $after = bms_up44_snapshot();
    $changed = array_keys(array_filter($before, static fn(array $table, string $name): bool => ($after[$name] ?? null) !== $table, ARRAY_FILTER_USE_BOTH));
    bts_check($after === $before, 'Every other setting, table, and row is unchanged (' . count($after) . ' tables, ' . array_sum(array_column($after, 'rows')) . ' rows)' . ($changed === [] ? '' : ' — changed: ' . implode(', ', $changed)));

    // A site that has no version setting.
    bms_up44_store(null);
    $run = bms_up44_helper($temporary);
    bts_check($run['code'] === 0 && str_contains($run['output'], BMS_UP44_MIGRATION) && bms_pending_migration_names($pdo) === [] && bms_up44_snapshot() === $before,
        'On a site with no version setting, 0044 runs and changes nothing' . ($run['code'] === 0 ? '' : ' — helper: ' . $run['output']));

    $again = bms_up44_helper($temporary);
    bts_check($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0') && bms_up44_setting('version') === null && bms_up44_snapshot() === $before, 'Running the helper again finds nothing to do');
} catch (Throwable $e) {
    bts_check(false, 'The 0044 upgrade test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

bts_finish('Migration 0044 upgrade test');
