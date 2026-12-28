<?php
/**
 * Read-only installed-site deployment check.
 *
 * This CLI-only helper validates version markers, package-managed file hashes,
 * obsolete package leftovers, the owner's own files among them, which it
 * names and leaves, required runtime-directory presence, database
 * compatibility, pending migrations, and migration recovery state.
 * Run directly, it does not change files, database records, permissions, or
 * settings.
 *
 * scripts/deploy-update.php loads this file at the end of an upgrade, in its
 * own process, as the helper of every version since v0.7.2 does. That
 * process loaded the code of the version the upgrade replaced, and this
 * release's code cannot be loaded beside it. So this file then finishes the
 * upgrade, and runs the check, in new PHP processes that run this release:
 * first scripts/run-migrations.php --finish, which runs the PHP steps the
 * upgrader left and finishes the site files, then this check on its own.
 * Only where PHP cannot start a process does the check run in the helper's
 * process, as before; Admin then finishes the upgrade when the owner opens it.
 *
 * Admin > System Check remains authoritative for capabilities that depend on
 * the web/PHP runtime identity, web-server routing, or HTTP access controls.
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
if (realpath((string)(get_included_files()[0] ?? '')) !== realpath(__FILE__)) {
    bms_deployment_check_in_new_processes($root);
}
require_once $root . '/_bonumark_stream/app/database.php';

$failures = [];
$notes = [];
$rootVersion = trim((string)@file_get_contents($root . '/VERSION'));
$privateVersion = trim((string)@file_get_contents($root . '/_bonumark_stream/VERSION'));

echo "Bonumark Stream deployment check\n";
echo "Application version: " . ($rootVersion !== '' ? $rootVersion : 'unknown') . "\n";

if ($rootVersion === '' || $privateVersion === '' || $rootVersion !== $privateVersion) {
    $failures[] = 'Root and private VERSION markers are missing or do not match.';
} else {
    echo "Version markers: PASS ({$rootVersion})\n";
}

if (!is_file($root . '/_bonumark_stream/config.php') || !is_file($root . '/_bonumark_stream/installed.lock')) {
    $failures[] = 'Installed config or installed.lock is missing. This helper is for installed sites.';
}

$manifestPath = $root . '/_bonumark_stream/RELEASE-MANIFEST.json';
$manifest = is_file($manifestPath) ? json_decode((string)file_get_contents($manifestPath), true) : null;
$manifestFileSet = [];
if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
    $failures[] = 'Installed release manifest is missing or invalid.';
} else {
    $manifestVersion = trim((string)($manifest['version'] ?? ''));
    if ($rootVersion !== '' && $manifestVersion !== $rootVersion) {
        $failures[] = 'Release manifest version does not match the installed VERSION marker.';
    }
    foreach ($manifest['files'] as $entry) {
        $relative = str_replace('\\', '/', trim((string)($entry['path'] ?? '')));
        $expected = strtolower(trim((string)($entry['sha256'] ?? '')));
        if ($relative === '' || preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
            $failures[] = 'Release manifest contains an invalid file entry.';
            continue;
        }
        $manifestFileSet[$relative] = true;

        // Older release manifests also covered repository-only source metadata
        // such as .github/. Installed-site integrity intentionally checks only
        // the paths Bonumark deploys and manages as application software.
        // media/.htaccess is always checked: the owner-run helper of v0.8.5 or
        // earlier loads this file with its own, older list of managed paths.
        if ($relative !== 'media/.htaccess' && !bms_package_managed_software_path($relative)) {
            continue;
        }

        $path = $root . '/' . $relative;
        // An upgrader of an earlier version never writes inside media/.
        $repair = $relative === 'media/.htaccess'
            ? '. Run php scripts/run-migrations.php --run to install it from this release, or copy it from the release ZIP into the media folder'
            : '';
        if (!is_file($path)) {
            $failures[] = 'Package-managed file is missing: ' . $relative . $repair;
            continue;
        }
        $actual = hash_file('sha256', $path);
        if (!is_string($actual) || !hash_equals($expected, strtolower($actual))) {
            if ($relative === '.htaccess' && bms_deployment_root_rules_status($root) === 'own_lines') {
                $notes[] = "The main .htaccess holds this release's rules, with lines of your own above or below them, which upgrades keep.";
                continue;
            }
            $failures[] = 'Package-managed file hash mismatch: ' . $relative . bms_deployment_folder_rules_repair($root, $relative, $repair);
        }
    }
    $manifestFileSet['_bonumark_stream/RELEASE-MANIFEST.json'] = true;
    if (!array_filter($failures, static fn(string $failure): bool => str_contains($failure, 'Package-managed file') || str_contains($failure, 'Release manifest'))) {
        echo "Package-managed file integrity: PASS\n";
    }

    // A file no release shipped is the owner's: upgrades keep it, and this
    // check names it.
    $unread = [];
    $obsoleteFiles = bms_deployment_obsolete_package_files($root, $manifestFileSet, $unread);
    if ($unread !== []) {
        $notes[] = "Folders this account can't read were passed over, so files in them are not checked: "
            . implode(', ', array_slice($unread, 0, 25))
            . (count($unread) > 25 ? ' (+' . (count($unread) - 25) . ' more)' : '') . '.';
    }
    $ownFiles = array_values(array_filter($obsoleteFiles, static fn(string $relative): bool => bms_deployment_own_file($root, $relative)));
    $obsoleteFiles = array_values(array_diff($obsoleteFiles, $ownFiles));
    if ($ownFiles !== []) {
        $notes[] = "Files in the release's folders that no release shipped, kept by upgrades as yours: "
            . implode(', ', array_slice($ownFiles, 0, 25))
            . (count($ownFiles) > 25 ? ' (+' . (count($ownFiles) - 25) . ' more)' : '')
            . '. Delete any you did not put there.';
    }
    if ($obsoleteFiles !== []) {
        $failures[] = 'Obsolete package-managed files remain from an older release: '
            . implode(', ', array_slice($obsoleteFiles, 0, 25))
            . (count($obsoleteFiles) > 25 ? ' (+' . (count($obsoleteFiles) - 25) . ' more)' : '');
    } else {
        echo "Obsolete package files: PASS (0 found)\n";
    }
}

foreach (bms_runtime_directory_definitions() as $directory) {
    $path = (string)($directory['path'] ?? '');
    $relative = (string)($directory['relative_path'] ?? 'runtime storage');
    if ($path === '' || !is_dir($path)) {
        $failures[] = 'Required runtime directory is missing: ' . $relative;
    }
}
if (!array_filter($failures, static fn(string $failure): bool => str_contains($failure, 'runtime directory'))) {
    echo "Runtime directory presence: PASS\n";
}

if (bms_has_database_config()) {
    try {
        $pdo = bms_db();
        $pdo->query('SELECT 1');
        $databaseInfo = bms_database_server_compatibility($pdo);
        $databaseLabel = (string)($databaseInfo['display'] ?? 'database server');
        if (!empty($databaseInfo['supported'])) {
            echo "Database compatibility: PASS {$databaseLabel}\n";
        } else {
            $failures[] = (string)($databaseInfo['message'] ?? 'Database server is below the documented compatibility floor.');
        }

        $recoveryState = bms_upgrade_recovery_state();
        if (($recoveryState['phase'] ?? '') === 'software_copy') {
            $failures[] = 'An upgrade to v' . ((string)($recoveryState['to_version'] ?? '') ?: 'unknown')
                . ' stopped before all of its files were in place. Run the same package again, in Admin > Upgrade or with scripts/deploy-update.php: it goes on from there.';
        } elseif ($recoveryState !== []) {
            $failures[] = 'Database migration recovery is still required for v'
                . (string)($recoveryState['to_version'] ?? 'unknown')
                . '. Use scripts/run-migrations.php with the same installed target release.';
        }

        $pendingMigrations = bms_pending_migration_names($pdo);
        $knowsSteps = function_exists('bms_migration_step_files');
        if ($pendingMigrations !== []) {
            $sqlPending = array_diff($pendingMigrations, $knowsSteps ? array_keys(bms_migration_step_files()) : []);
            $failures[] = 'Pending database migrations: ' . implode(', ', $pendingMigrations)
                . ($sqlPending === []
                    ? '. They are PHP steps an upgrade left: open Admin, or run php scripts/run-migrations.php --finish.'
                    : '. Run php scripts/run-migrations.php --check and complete the owner-run migration workflow.');
        } elseif (!$knowsSteps) {
            // The helper's own code, loaded before the upgrade, lists no PHP step.
            $failures[] = "This check ran with the code of the version the upgrade replaced, which cannot tell whether the upgrade's PHP steps have run. Open Admin, or run php scripts/run-migrations.php --finish, then run php scripts/deployment-check.php.";
        } else {
            echo "Pending database migrations: PASS (0)\n";
        }
    } catch (Throwable $e) {
        $failures[] = 'Database check failed: ' . $e->getMessage();
    }
} else {
    $failures[] = 'Database configuration is incomplete.';
}

foreach ($notes as $note) {
    echo "NOTE: {$note}\n";
}
if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    fwrite(STDERR, "Admin > System Check remains authoritative for PHP runtime writability, private HTTP protection, web-based upgrades, and theme ZIP installation.\n");
    exit(1);
}

echo "Deployment check passed.\n";
echo "Next: open Admin > System Check for PHP runtime writability, private HTTP protection, web-based upgrade capability, and theme ZIP installation capability.\n";
exit(0);

/**
 * Whether a file the release does not hold is the owner's: one in the
 * software's folders that no release shipped. A retired bundled theme's files
 * are not. The code of an earlier
 * version, which this check runs with where PHP cannot start a process, may
 * not have release-files.php loaded.
 */
function bms_deployment_own_file(string $root, string $relative): bool
{
    if (!function_exists('bms_release_retired_files')) {
        require_once $root . '/_bonumark_stream/app/release-files.php';
    }
    $theme = preg_match('#^(?:_bonumark_stream|assets)/themes/([^/]+)/#', $relative, $match) === 1 ? $match[1] : '';
    return bms_release_software_path($relative) && str_contains($relative, '/') && !in_array($relative, bms_release_retired_files(), true)
        && (!in_array($theme, ['microblog-stream', 'profile-editorial', 'profile-split'], true) || !bms_deployment_retired_bundled_theme($root, $theme));
}

/** What the main .htaccess holds (bms_server_rules_root_status()), or '' where this process's code can't tell. */
function bms_deployment_root_rules_status(string $root): string
{
    if (!function_exists('bms_server_rules_files')) {
        require_once $root . '/_bonumark_stream/app/server-rules.php';
    }
    return function_exists('bms_server_rules_root_status') ? bms_server_rules_root_status((string)@file_get_contents($root . '/.htaccess')) : '';
}

/**
 * What to do about a folder rules file that is not this release's copy: an
 * earlier release's copy, which finishing an upgrade replaces, or one edited
 * on the site, which upgrades leave as it is. Any other file keeps $repair.
 * The code of an earlier version, which this check runs with where PHP
 * cannot start a process, cannot tell them apart, so it keeps $repair too.
 */
function bms_deployment_folder_rules_repair(string $root, string $relative, string $repair): string
{
    if (!in_array($relative, ['media/.htaccess', 'assets/themes/.htaccess'], true)) {
        return $repair;
    }
    if (!function_exists('bms_server_rules_files')) {
        require_once $root . '/_bonumark_stream/app/server-rules.php';
    }
    if (!function_exists('bms_server_rules_file_state')) {
        return $repair;
    }
    $folder = dirname($relative);
    return match ((string)(bms_server_rules_file_state($relative)['status'] ?? '')) {
        'earlier' => '. It is not this release\'s copy and was not edited on this site: run php scripts/run-migrations.php --run to update it, or copy it from the release ZIP into the ' . $folder . ' folder',
        'edited' => '. It was edited on this site, so upgrades keep it: compare it with _bonumark_stream/app/server-rules/' . (bms_server_rules_files()[$relative] ?? '') . ' and add the rules it lacks, or replace it with that copy',
        default => $repair,
    };
}

/**
 * Finish the upgrade, then run this check, each in a new PHP process that
 * runs this release's code, with their output passed through, and exit with
 * the check's status. Returns only when PHP cannot start a process, so the
 * check runs in this one.
 */
function bms_deployment_check_in_new_processes(string $root): void
{
    echo "Finishing the upgrade with this release's code:\n";
    $arguments = ['scripts/run-migrations.php', '--finish'];
    $backup = bms_deployment_helper_upgrade_backup($root);
    if ($backup !== '') {
        $arguments[] = '--upgrade-backup=' . $backup;
    }
    $finish = bms_deployment_run_php($root, $arguments);
    if ($finish === null) {
        echo "PHP could not start a new process. Open Admin to finish the upgrade, or run php scripts/run-migrations.php --finish.\n"
            . "The check below runs with the code of the version the upgrade replaced.\n\n";
        return;
    }
    echo "\n";
    $check = bms_deployment_run_php($root, ['scripts/deployment-check.php']);
    if ($check === null) {
        echo "PHP could not start a new process for the check, so it runs with the code of the version the upgrade replaced.\n\n";
        return;
    }
    exit($check);
}

/**
 * The backup folder of the upgrade the owner-run helper that loaded this
 * file has just run, or '' when there is none. The helper of every version
 * since v0.7.2 keeps the upgrade's result in $result.
 */
function bms_deployment_helper_upgrade_backup(string $root): string
{
    $result = $GLOBALS['result'] ?? null;
    $backup = is_array($result) && is_string($result['backup'] ?? null) ? $result['backup'] : '';
    $upgrades = realpath($root . '/_bonumark_stream/backups/upgrades');
    $candidate = $backup !== '' ? realpath($backup) : false;
    if ($upgrades === false || $candidate === false || !is_dir($candidate) || $candidate === $upgrades
        || !str_starts_with(str_replace('\\', '/', $candidate) . '/', str_replace('\\', '/', $upgrades) . '/')) {
        return '';
    }
    return $candidate;
}

/**
 * Run a PHP script of this site with $arguments in a new process, which
 * writes to this one's output and reports PHP errors as this one does.
 * Returns its exit status, or null when it could not start.
 *
 * @param list<string> $arguments the script, relative to the site root, then its arguments
 */
function bms_deployment_run_php(string $root, array $arguments): ?int
{
    if (PHP_BINARY === '' || !is_executable(PHP_BINARY) || !function_exists('proc_open')) {
        return null;
    }
    $command = [PHP_BINARY];
    foreach (['error_reporting', 'display_errors', 'log_errors', 'error_log'] as $setting) {
        $value = ini_get($setting);
        if (is_string($value)) {
            array_push($command, '-d', $setting . '=' . $value);
        }
    }
    $arguments[0] = $root . '/' . $arguments[0];
    $process = @proc_open(array_merge($command, $arguments), [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root);
    return is_resource($process) ? proc_close($process) : null;
}

/**
 * Report package-managed files that are no longer present in the installed
 * release manifest while preserving runtime data and custom themes. A folder
 * this account can't read is passed over, and $unread gets its path.
 *
 * @param array<string,bool> $manifestFiles
 * @param list<string> $unread
 * @return list<string>
 */
function bms_deployment_obsolete_package_files(string $root, array $manifestFiles, array &$unread = []): array
{
    if (!is_dir($root)) {
        return [];
    }

    $privateThemeSlugs = bms_deployment_manifest_theme_slugs($manifestFiles, '_bonumark_stream/themes');
    $publicThemeSlugs = bms_deployment_manifest_theme_slugs($manifestFiles, 'assets/themes');
    $obsolete = [];

    foreach (bms_deployment_files_below(rtrim(str_replace('\\', '/', $root), '/'), '', $unread) as $relative) {
        if (isset($manifestFiles[$relative])) {
            continue;
        }

        if (preg_match('#^_bonumark_stream/themes/([^/]+)/#', $relative, $matches) === 1) {
            $slug = (string)$matches[1];
            if (isset($privateThemeSlugs[$slug]) || bms_deployment_retired_bundled_theme($root, $slug)) {
                $obsolete[] = $relative;
            }
            continue;
        }

        if (preg_match('#^assets/themes/([^/]+)/#', $relative, $matches) === 1) {
            $slug = (string)$matches[1];
            if (isset($publicThemeSlugs[$slug]) || bms_deployment_retired_bundled_theme($root, $slug)) {
                $obsolete[] = $relative;
            }
            continue;
        }

        if (bms_package_managed_software_path($relative)) {
            $obsolete[] = $relative;
        }
    }

    $obsolete = array_values(array_unique($obsolete));
    sort($obsolete);
    return $obsolete;
}

/**
 * The files below $root/$folder, by their paths in $root, but for the site's
 * own data. Symbolic links are neither followed nor listed. $unread gets each
 * folder this account can't read, or can list and not enter.
 *
 * @param list<string> $unread
 * @return list<string>
 */
function bms_deployment_files_below(string $root, string $folder, array &$unread): array
{
    $names = @scandir(rtrim($root . '/' . $folder, '/'));
    if ($names === false) {
        $unread[] = $folder;
        return [];
    }
    $names = array_diff($names, ['.', '..']);
    if ($names !== [] && !file_exists(rtrim($root . '/' . $folder, '/') . '/.')) {
        // Its names can be read, and nothing in it: it can't be entered.
        $unread[] = $folder;
        return [];
    }
    $files = [];
    foreach ($names as $name) {
        $relative = ltrim($folder . '/' . $name, '/');
        $path = $root . '/' . $relative;
        if (is_link($path)) {
            continue;
        }
        if (is_dir($path)) {
            array_push($files, ...bms_deployment_files_below($root, $relative, $unread));
        } elseif (is_file($path) && !bms_deployment_persistent_path($relative)) {
            $files[] = $relative;
        }
    }
    return $files;
}

/** @param array<string,bool> $manifestFiles */
function bms_deployment_manifest_theme_slugs(array $manifestFiles, string $prefix): array
{
    $slugs = [];
    foreach (array_keys($manifestFiles) as $relative) {
        if (preg_match('#^' . preg_quote($prefix, '#') . '/([^/]+)/#', $relative, $matches) === 1) {
            $slugs[(string)$matches[1]] = true;
        }
    }
    return $slugs;
}

function bms_deployment_persistent_path(string $relative): bool
{
    $relative = str_replace('\\', '/', ltrim($relative, '/'));
    if (isset([
        '_bonumark_stream/config.php' => true,
        '_bonumark_stream/installed.lock' => true,
    ][$relative])) {
        return true;
    }
    foreach ([
        '_bonumark_stream/data/',
        '_bonumark_stream/tmp/',
        '_bonumark_stream/backups/',
        '_bonumark_stream/content/',
        '_bonumark_stream/import-staging/',
        'media/',
        'uploads/',
    ] as $prefix) {
        if (str_starts_with($relative, $prefix)) {
            return true;
        }
    }
    return false;
}

function bms_deployment_retired_bundled_theme(string $root, string $slug): bool
{
    if ($slug === '') {
        return false;
    }
    $manifestPath = rtrim($root, '/\\') . '/_bonumark_stream/themes/' . $slug . '/theme.json';
    if (is_file($manifestPath)) {
        $theme = json_decode((string)@file_get_contents($manifestPath), true);
        if (is_array($theme)) {
            $package = strtolower(trim((string)($theme['package'] ?? '')));
            if (in_array($package, ['bundled-theme', 'bundled-declarative-proof-theme', 'bundled', 'core'], true)
                || !empty($theme['bundled'])
                || !empty($theme['core_theme'])) {
                return true;
            }
            return false;
        }
    }

    return in_array($slug, ['microblog-stream', 'profile-editorial', 'profile-split'], true);
}
