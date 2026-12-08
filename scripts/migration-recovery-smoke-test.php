<?php
/**
 * Migration recovery against a disposable install
 * (scripts/fixtures/disposable-site.php), through the command an owner runs,
 * scripts/run-migrations.php, and so through the migration runner itself.
 *
 * The test adds a migration of its own after the install's: it adds a column,
 * drops an index, then changes a table that does not exist yet, so the first
 * run stops there. MySQL and MariaDB commit DDL as it runs, so the first two
 * changes stay, and the migration is not recorded. Once the missing table
 * exists, the next run repeats the migration, passes over the two changes
 * already made, finishes it and records it once.
 *
 * Also checked: --run without --confirm-backup refuses and changes nothing;
 * a new install records the time of the install, not 1970, as the start of
 * UTC publication times (migration 0011); and before it migrates, each run
 * repairs that time when it is 1970 or missing: from a run that starts
 * before 0.5.23 it takes the time of the run, and otherwise the time of the
 * recorded upgrade to 0.5.23. A migration that only changes data runs in a
 * transaction: when it stops, none of its changes stay, and the next run
 * makes them once.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start(['serve' => false]);
$root = bts_site($site)['root'];
$prefix = bts_site($site)['prefix'];
$pdo = bts_pdo();
$version = trim((string)file_get_contents($root . '/VERSION'));
$name = '9999_recovery_probe';
// The owner migrates from a version before 0.5.23, which first stored
// publication times in UTC.
$fromVersion = '0.5.22';
$setting = static function (string $key) use ($pdo, $prefix): string {
    $value = $pdo->query("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key = " . $pdo->quote($key))->fetchColumn();
    return $value === false ? '' : (string)$value;
};
// Within five minutes of the database's UTC time.
$nearNow = static fn(string $time): bool => preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $time) === 1
    && abs((int)strtotime($time . ' UTC') - (int)strtotime((string)$pdo->query("SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s')")->fetchColumn() . ' UTC')) <= 300;
$cutover = static fn(): string => $setting('stream_published_at_utc_cutover') . ' (' . $setting('stream_published_at_utc_cutover_source') . ')';

// Migration 0010 records 1970 as the start of UTC publication times when no
// upgrade to 0.5.23 is recorded, and 0011 repairs that to the time it runs.
bts_check($nearNow($setting('stream_published_at_utc_cutover')) && $setting('stream_published_at_utc_cutover_source') === 'migration_default_utc_now',
    'A new install records the time of the install, not 1970, as the start of UTC publication times: ' . $cutover());

$pdo->exec("CREATE TABLE `{$prefix}recovery_probe` (id INT NOT NULL PRIMARY KEY, old_value INT NULL, KEY recovery_probe_old (old_value)) ENGINE=InnoDB");
file_put_contents($root . '/_bonumark_stream/migrations/' . $name . '.php', <<<'PHP'
    <?php
    return [
        'ALTER TABLE `{{prefix}}recovery_probe` ADD COLUMN `first_change` INT NULL',
        'DROP INDEX `recovery_probe_old` ON `{{prefix}}recovery_probe`',
        'ALTER TABLE `{{prefix}}recovery_gate` ADD COLUMN `second_change` INT NULL',
        'CREATE INDEX `recovery_probe_first` ON `{{prefix}}recovery_probe` (`first_change`)',
    ];
    PHP);

/** Run scripts/run-migrations.php in the install with $arguments. */
function migration_recovery_command(string $root, array $arguments): array
{
    $log = bts_temp_file('migration-recovery', '.log');
    $run = bts_command(array_merge([PHP_BINARY, $root . '/scripts/run-migrations.php'], $arguments), $log, 120, null, $root);
    return ['status' => $run['status'], 'output' => (string)file_get_contents($log)];
}

/** $label, with the command's output when $passed is false. */
function migration_recovery_label(string $label, bool $passed, array $run): string
{
    return $passed ? $label : $label . ":\n" . trim($run['output']);
}

$columns = static fn(string $table): array => $pdo->query("SHOW COLUMNS FROM `{$prefix}{$table}`")->fetchAll(PDO::FETCH_COLUMN);
$indexes = static fn(): array => array_values(array_unique($pdo->query("SHOW INDEX FROM `{$prefix}recovery_probe`")->fetchAll(PDO::FETCH_COLUMN, 2)));
$recorded = static function () use ($pdo, $prefix, $name): int {
    $statement = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}migrations` WHERE migration = ?");
    $statement->execute([$name]);
    return (int)$statement->fetchColumn();
};
$recovery = static fn(): array => json_decode((string)@file_get_contents($root . '/_bonumark_stream/data/upgrade-recovery.json'), true) ?: [];

$check = migration_recovery_command($root, ['--check']);
$passed = $check['status'] === 0 && str_contains($check['output'], "Pending migrations: 1\n  - {$name}\n");
bts_expect($passed, migration_recovery_label('The install has run every migration but the test migration', $passed, $check));

// Without --confirm-backup, --run refuses before it changes anything.
$refused = migration_recovery_command($root, ['--run', '--from-version=' . $fromVersion]);
$passed = $refused['status'] === 1 && str_contains($refused['output'], 'Refusing to run migrations. Back up the database, then rerun with --confirm-backup.');
bts_expect($passed, migration_recovery_label('--run without --confirm-backup refuses', $passed, $refused));
bts_expect(!in_array('first_change', $columns('recovery_probe'), true) && $recorded() === 0 && $recovery() === [], 'The refused run changes nothing: no column is added, no migration is recorded, no recovery is recorded');

// A site upgraded from before 0.5.23 can still hold 1970 there.
$pdo->exec("UPDATE `{$prefix}settings` SET setting_value = '1970-01-01 00:00:00' WHERE setting_key = 'stream_published_at_utc_cutover'");

// The first run stops at the table that does not exist.
$first = migration_recovery_command($root, ['--run', '--confirm-backup', '--from-version=' . $fromVersion]);
$passed = $first['status'] === 1 && str_contains($first['output'], 'Migration run stopped:') && str_contains($first['output'], 'recovery_gate');
bts_expect($passed, migration_recovery_label('The first run stops at the failing statement', $passed, $first));
bts_check($nearNow($setting('stream_published_at_utc_cutover')) && $setting('stream_published_at_utc_cutover_source') === 'direct_legacy_upgrade',
    'Before it migrates, a run from ' . $fromVersion . ' replaces 1970 with the time of the run: ' . $cutover());
bts_expect(in_array('first_change', $columns('recovery_probe'), true) && !in_array('recovery_probe_old', $indexes(), true), 'The changes made before the failure stay, as MySQL and MariaDB commit DDL as it runs');
bts_expect($recorded() === 0, 'A migration that stopped is not recorded');
bts_expect(($recovery()['status'] ?? '') === 'recovery_required' && ($recovery()['from_version'] ?? '') === $fromVersion, 'The stopped run records that recovery is required, with the version it started from');

// The time is missing, and an upgrade to 0.5.23 is recorded.
$pdo->exec("DELETE FROM `{$prefix}settings` WHERE setting_key = 'stream_published_at_utc_cutover'");
$pdo->exec("INSERT INTO `{$prefix}upgrade_history` (from_version, to_version, status, notes, ran_at) VALUES ('0.5.22', '0.5.23', 'complete', 'Recorded by the migration recovery test', '2024-05-06 07:08:09')");

// The cause is fixed, and the same command runs again, without a version:
// the recovery record has it.
$pdo->exec("CREATE TABLE `{$prefix}recovery_gate` (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
$second = migration_recovery_command($root, ['--run', '--confirm-backup']);
$passed = $second['status'] === 0 && str_contains($second['output'], "Migrations completed: 1\n  - {$name}\n");
bts_expect($passed, migration_recovery_label('The next run repeats the migration and finishes it', $passed, $second));
bts_check($setting('stream_published_at_utc_cutover') === '2024-05-06 07:08:09' && $setting('stream_published_at_utc_cutover_source') === 'upgrade_history',
    'Before it migrates, a run that finds the time missing takes the time of the recorded upgrade to 0.5.23: ' . $cutover());
bts_expect(in_array('first_change', $columns('recovery_probe'), true) && in_array('second_change', $columns('recovery_gate'), true), 'The repeated migration passes over the column it added before and adds the rest');
bts_expect(in_array('recovery_probe_first', $indexes(), true) && !in_array('recovery_probe_old', $indexes(), true), 'The repeated migration passes over the index it dropped before and creates the new one');
bts_expect($recorded() === 1, 'The finished migration is recorded once');
bts_expect($recovery() === [], 'The finished run clears the recovery record');
$history = $pdo->query("SELECT from_version, to_version, status, notes FROM `{$prefix}upgrade_history` ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
bts_expect(($history['from_version'] ?? '') === $fromVersion && ($history['to_version'] ?? '') === $version && ($history['status'] ?? '') === 'complete' && str_contains((string)($history['notes'] ?? ''), $name), 'The upgrade history records the finished run and its migration');

$current = migration_recovery_command($root, ['--check']);
$passed = $current['status'] === 0 && str_contains($current['output'], 'Database migration state is current.');
bts_expect($passed, migration_recovery_label('No migration is pending afterwards', $passed, $current));

// A migration that only changes data runs in a transaction: when it stops,
// none of its changes stay, and the next run makes them once.
$rows = '9999_recovery_rows';
file_put_contents($root . '/_bonumark_stream/migrations/' . $rows . '.php', <<<'PHP'
    <?php
    return [
        'INSERT INTO `{{prefix}}recovery_probe` (id, old_value) VALUES (7, 70)',
        'INSERT INTO `{{prefix}}recovery_rows_gate` (id) VALUES (7)',
    ];
    PHP);
$probeRows = static fn(): array => array_map('intval', $pdo->query("SELECT id FROM `{$prefix}recovery_probe` WHERE id = 7")->fetchAll(PDO::FETCH_COLUMN));
$stopped = migration_recovery_command($root, ['--run', '--confirm-backup', '--from-version=' . $version]);
$passed = $stopped['status'] === 1 && str_contains($stopped['output'], 'recovery_rows_gate') && $probeRows() === [];
bts_expect($passed, migration_recovery_label('A migration that only changes data, and stops, leaves none of its changes', $passed, $stopped));
$pdo->exec("CREATE TABLE `{$prefix}recovery_rows_gate` (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
$finished = migration_recovery_command($root, ['--run', '--confirm-backup']);
$passed = $finished['status'] === 0 && str_contains($finished['output'], "Migrations completed: 1\n  - {$rows}\n") && $probeRows() === [7];
bts_expect($passed, migration_recovery_label('Run again, it makes its changes once', $passed, $finished));

bts_finish('Migration recovery test');
