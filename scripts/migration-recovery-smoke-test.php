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

// The first run stops at the table that does not exist.
$first = migration_recovery_command($root, ['--run', '--confirm-backup', '--from-version=' . $version]);
$passed = $first['status'] === 1 && str_contains($first['output'], 'Migration run stopped:') && str_contains($first['output'], 'recovery_gate');
bts_expect($passed, migration_recovery_label('The first run stops at the failing statement', $passed, $first));
bts_expect(in_array('first_change', $columns('recovery_probe'), true) && !in_array('recovery_probe_old', $indexes(), true), 'The changes made before the failure stay, as MySQL and MariaDB commit DDL as it runs');
bts_expect($recorded() === 0, 'A migration that stopped is not recorded');
bts_expect(($recovery()['status'] ?? '') === 'recovery_required' && ($recovery()['from_version'] ?? '') === $version, 'The stopped run records that recovery is required, with the version it started from');

// The cause is fixed, and the same command runs again, without a version:
// the recovery record has it.
$pdo->exec("CREATE TABLE `{$prefix}recovery_gate` (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
$second = migration_recovery_command($root, ['--run', '--confirm-backup']);
$passed = $second['status'] === 0 && str_contains($second['output'], "Migrations completed: 1\n  - {$name}\n");
bts_expect($passed, migration_recovery_label('The next run repeats the migration and finishes it', $passed, $second));
bts_expect(in_array('first_change', $columns('recovery_probe'), true) && in_array('second_change', $columns('recovery_gate'), true), 'The repeated migration passes over the column it added before and adds the rest');
bts_expect(in_array('recovery_probe_first', $indexes(), true) && !in_array('recovery_probe_old', $indexes(), true), 'The repeated migration passes over the index it dropped before and creates the new one');
bts_expect($recorded() === 1, 'The finished migration is recorded once');
bts_expect($recovery() === [], 'The finished run clears the recovery record');
$history = $pdo->query("SELECT from_version, to_version, status, notes FROM `{$prefix}upgrade_history` ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
bts_expect(($history['from_version'] ?? '') === $version && ($history['to_version'] ?? '') === $version && ($history['status'] ?? '') === 'complete' && str_contains((string)($history['notes'] ?? ''), $name), 'The upgrade history records the finished run and its migration');

$current = migration_recovery_command($root, ['--check']);
$passed = $current['status'] === 0 && str_contains($current['output'], 'Database migration state is current.');
bts_expect($passed, migration_recovery_label('No migration is pending afterwards', $passed, $current));

bts_finish('Migration recovery test');
