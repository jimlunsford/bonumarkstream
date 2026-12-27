<?php
/**
 * Owner-run database migration helper for locked-down/manual deployments.
 *
 * This script never replaces application files or elevates privileges. It runs
 * only the migration files already present in the installed Bonumark release.
 * When --run completes, it also finishes the site files the upgraded release
 * manages: it brings media/.htaccess and assets/themes/.htaccess to this
 * release's copy unless they were edited on the site, installs NOTICE where
 * the site root has none, since the upgrader of an earlier version does not,
 * and removes CLAUDE.md and .gitattributes, which release packages no longer
 * include, from the site root. Always back up the database before using
 * --run.
 *
 * After an upgrade that stopped before all of its files were in place, --run
 * and --finish refuse: run the same package again with the workflow that ran
 * it. --run goes on once a manual deployment has put every file in place.
 *
 * --finish finishes an upgrade whose SQL migrations have run: it runs the
 * PHP steps of this release's migrations that are pending
 * (bms_finish_migration_steps()), then finishes the site files as --run
 * does. It runs no SQL migration. It does nothing while an upgrade recovery
 * is recorded, or while an SQL migration is pending and so is a PHP step.
 * When every pending migration is SQL only, it has no PHP step to run: it
 * lists the pending migrations, finishes the site files, and exits 0, and
 * --run applies them. The deployment check runs it at the end
 * of an upgrade by scripts/deploy-update.php, whose process runs the code of
 * the version it replaced, with --upgrade-backup naming that upgrade's
 * backup folder: a folder rules file the owner had edited, which the upgrade
 * replaced and kept there, is put back.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

$root = dirname(__DIR__);
require_once $root . '/_bonumark_stream/app/database.php';

$options = getopt('', ['check', 'run', 'finish', 'confirm-backup', 'from-version:', 'upgrade-backup:']);
$check = array_key_exists('check', $options);
$run = array_key_exists('run', $options);
$finish = array_key_exists('finish', $options);
$confirmedBackup = array_key_exists('confirm-backup', $options);
$fromVersion = trim((string)($options['from-version'] ?? ''));
$upgradeBackup = is_string($options['upgrade-backup'] ?? null) ? trim($options['upgrade-backup']) : '';
$targetVersion = trim((string)@file_get_contents($root . '/VERSION'));

if ((int)$check + (int)$run + (int)$finish !== 1 || (array_key_exists('upgrade-backup', $options) && !$finish)) {
    bms_manual_migration_usage();
    exit(1);
}

if (!is_file($root . '/_bonumark_stream/installed.lock')) {
    fwrite(STDERR, "This helper is for an installed Bonumark Stream site.\n");
    exit(1);
}

// A config.php that is gone or can't be read is said before anything else,
// and ends the command (bms_end_command_without_config()).
bms_config();

try {
    $pdo = bms_db();
    $databaseInfo = bms_database_require_supported($pdo);
    $pending = bms_pending_migration_names($pdo);
    $recovery = bms_upgrade_recovery_state();
} catch (Throwable $e) {
    fwrite(STDERR, 'Database migration check failed: ' . $e->getMessage() . "\n");
    exit(1);
}

// An upgrade that stopped among the files may have left some of the old
// release's, and no migration runs from such a mix. Once every file is one
// release's again, as after a manual deployment, its record is of no use.
if (($recovery['phase'] ?? '') === 'software_copy' && !$check) {
    require_once $root . '/_bonumark_stream/app/release-files.php';
    $files = bms_release_files_report();
    if ($run && $files['checked'] > 0 && $files['missing'] === [] && array_diff($files['different'], ['.htaccess']) === []) {
        $fromVersion = $fromVersion !== '' ? $fromVersion : (string)$recovery['from_version'];
        bms_clear_upgrade_recovery_state();
        $recovery = [];
    }
}
if (($recovery['phase'] ?? '') === 'software_copy' && !$check) {
    fwrite(STDERR, 'An upgrade to v' . ($recovery['to_version'] !== '' ? $recovery['to_version'] : 'unknown') . " stopped before all of its files were in place. Run the same package again, in Admin > Upgrade or with scripts/deploy-update.php: it goes on from there and runs the migrations.\n");
    exit(1);
}

$databaseLabel = (string)($databaseInfo['display'] ?? 'database server');
echo "Bonumark Stream manual migration workflow\n";
echo 'Target software version: ' . ($targetVersion !== '' ? $targetVersion : 'unknown') . "\n";
echo 'Database: ' . $databaseLabel . "\n";

if ($recovery !== []) {
    echo 'Recovery state: ' . (string)($recovery['status'] ?? 'unknown') . ' for v' . (string)($recovery['to_version'] ?? 'unknown') . "\n";
}

if ($finish) {
    if ($upgradeBackup !== '') {
        require_once $root . '/_bonumark_stream/app/upgrader.php';
        $upgradeBackup = bms_upgrade_finish_backup_root($upgradeBackup, false);
        if ($upgradeBackup === '') {
            fwrite(STDERR, "--upgrade-backup must name a folder in _bonumark_stream/backups/upgrades/.\n");
            exit(1);
        }
    }
    exit(bms_manual_migration_finish($root, $pending, $recovery, $upgradeBackup));
}

if ($pending === []) {
    echo "Pending migrations: 0\n";
    if ($check) {
        echo "Database migration state is current.\n";
        exit(0);
    }

    if ($recovery !== [] && (string)($recovery['to_version'] ?? '') === $targetVersion) {
        $resolvedFrom = trim((string)($recovery['from_version'] ?? $fromVersion));
        bms_record_manual_upgrade_history($resolvedFrom, $targetVersion, []);
        bms_clear_upgrade_recovery_state();
        echo "No migrations remain pending. Matching recovery state was cleared and manual upgrade history was recorded.\n";
    } else {
        echo "No migration work is required.\n";
    }
    // A release without pending migrations still needs its site files.
    bms_manual_migration_protect_secrets($root);
    bms_manual_migration_finish_site_files($root);
    exit(0);
}

printf("Pending migrations: %d\n", count($pending));
foreach ($pending as $migration) {
    echo '  - ' . $migration . "\n";
}

if ($check) {
    echo "A database backup and an explicit --run invocation are required before these migrations can be applied.\n";
    exit(0);
}

if (!$confirmedBackup) {
    fwrite(STDERR, "Refusing to run migrations. Back up the database, then rerun with --confirm-backup.\n");
    exit(1);
}

if ($targetVersion === '') {
    fwrite(STDERR, "Could not determine the installed target VERSION.\n");
    exit(1);
}

if ($recovery !== []) {
    $recoveryTarget = trim((string)($recovery['to_version'] ?? ''));
    if ($recoveryTarget !== '' && !hash_equals($recoveryTarget, $targetVersion)) {
        fwrite(STDERR, "Existing migration recovery state targets v{$recoveryTarget}, not the installed v{$targetVersion}. Resolve that recovery state before continuing.\n");
        exit(1);
    }
    if ($fromVersion === '') {
        $fromVersion = trim((string)($recovery['from_version'] ?? ''));
    }
}

if ($fromVersion === '') {
    fwrite(STDERR, "--from-version is required for a new manual migration run so upgrade history preserves the deployment boundary. Example: --from-version=0.6.5\n");
    exit(1);
}

if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9._-]+)?$/', $fromVersion) !== 1) {
    fwrite(STDERR, "--from-version must be a Bonumark semantic version such as 0.6.5.\n");
    exit(1);
}

$startedAt = gmdate('c');
bms_write_upgrade_recovery_state([
    'status' => 'migration_in_progress',
    'phase' => 'database_migration',
    'from_version' => $fromVersion,
    'to_version' => $targetVersion,
    'backup_path' => 'external-database-backup',
    'started_at' => $startedAt,
]);

try {
    $ran = bms_run_migrations($fromVersion);
    bms_record_manual_upgrade_history($fromVersion, $targetVersion, $ran);
    bms_clear_upgrade_recovery_state();
    bms_manual_migration_protect_secrets($root);
    bms_manual_migration_finish_site_files($root);
    echo 'Migrations completed: ' . count($ran) . "\n";
    foreach ($ran as $migration) {
        echo '  - ' . $migration . "\n";
    }
    echo "Manual database migration workflow completed successfully.\n";
    exit(0);
} catch (Throwable $e) {
    try {
        bms_write_upgrade_recovery_state([
            'status' => 'recovery_required',
            'phase' => 'database_migration',
            'from_version' => $fromVersion,
            'to_version' => $targetVersion,
            'backup_path' => 'external-database-backup',
            'started_at' => $startedAt,
        ]);
    } catch (Throwable $markerError) {
        fwrite(STDERR, 'WARNING: Could not persist migration recovery state: ' . $markerError->getMessage() . "\n");
    }
    fwrite(STDERR, 'Migration run stopped: ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Do not deploy older application files over a database that may contain committed DDL. Fix the cause and rerun this same target release.\n");
    exit(1);
}

/**
 * --finish: run the pending PHP steps, then finish the site files. Returns
 * the exit status: 0 when no step remains pending.
 *
 * @param list<string> $pending
 * @param string $upgradeBackup the backup folder of the upgrade being finished, or ''
 */
function bms_manual_migration_finish(string $root, array $pending, array $recovery, string $upgradeBackup = ''): int
{
    printf("Pending migrations: %d\n", count($pending));
    foreach ($pending as $migration) {
        echo '  - ' . $migration . "\n";
    }
    if ($recovery !== []) {
        fwrite(STDERR, "An interrupted upgrade must be resumed first: retry the same release package with the upgrade workflow that started it, or run --run --confirm-backup.\n");
        return 1;
    }
    $result = bms_finish_migration_steps();
    if ($result['status'] === 'sql_pending') {
        fwrite(STDERR, "SQL migrations are pending, and --finish runs none. Back up the database, then run --run --confirm-backup --from-version=X.Y.Z.\n");
        return 1;
    }
    if ($result['status'] === 'busy') {
        fwrite(STDERR, "Another migration or upgrade appears to be running. Try again in a moment.\n");
        return 1;
    }
    echo 'PHP steps completed: ' . count($result['ran']) . "\n";
    foreach ($result['ran'] as $migration) {
        echo '  - ' . $migration . "\n";
    }
    bms_manual_migration_protect_secrets($root);
    bms_manual_migration_finish_site_files($root, $upgradeBackup);
    if ($result['status'] === 'failed') {
        $error = $result['error'] instanceof Throwable ? $result['error']->getMessage() : 'unknown error';
        fwrite(STDERR, 'A PHP step stopped: ' . $error . "\nIt is recorded only once it finishes, so it is safe to run --finish again once the cause is fixed.\n");
        return 1;
    }
    echo "The upgrade's PHP steps are complete.\n";
    return 0;
}

/** Encrypt an SMTP password an earlier version saved without encryption. */
function bms_manual_migration_protect_secrets(string $root): void
{
    $mail = $root . '/_bonumark_stream/app/mail.php';
    if (is_file($mail)) {
        require_once $mail;
    }
    if (function_exists('bms_mail_protect_stored_smtp_password') && bms_mail_protect_stored_smtp_password() === 'plaintext') {
        echo "WARNING: The saved SMTP password is not encrypted. Add a security_salt of at least 32 characters to config.php.\n";
    }
}

/**
 * Bring the folder rules files to this release's copy unless they were
 * edited on the site, install the root files an earlier upgrader does not,
 * and remove repository files that release packages no longer include.
 * Uploaded media is never changed.
 */
function bms_manual_migration_finish_site_files(string $root, string $upgradeBackup = ''): void
{
    require_once $root . '/_bonumark_stream/app/upgrader.php';
    foreach (bms_upgrade_make_runtime_folders() as $missing) {
        echo 'WARNING: The runtime folder ' . $missing . " is missing and could not be created.\n";
    }
    $siteFiles = bms_upgrade_finish_site_files($upgradeBackup !== '' ? $upgradeBackup : (string)(bms_upgrade_waiting_finish()['backup'] ?? ''));
    bms_upgrade_clear_waiting_finish();
    echo 'media/.htaccess: ' . (string)($siteFiles['media_rules']['status'] ?? 'unknown') . "\n";
    echo 'assets/themes/.htaccess: ' . (string)($siteFiles['theme_rules']['status'] ?? 'unknown') . "\n";
    foreach (bms_upgrade_finish_site_files_notices($siteFiles) as $notice) {
        echo ($notice['type'] === 'warning' ? 'WARNING: ' : '') . $notice['message'] . "\n";
    }
}

function bms_manual_migration_usage(): void
{
    $script = basename(__FILE__);
    fwrite(STDERR, "Usage:\n");
    fwrite(STDERR, "  php scripts/{$script} --check\n");
    fwrite(STDERR, "  php scripts/{$script} --run --confirm-backup --from-version=X.Y.Z\n");
    fwrite(STDERR, "  php scripts/{$script} --finish [--upgrade-backup=PATH]\n");
}
