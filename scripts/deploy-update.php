<?php
/**
 * Owner-run Bonumark Stream software upgrade workflow.
 *
 * Run this as the operating-system account that owns/deploys the Bonumark
 * application tree. The script does not use sudo, setuid helpers, daemons, or
 * any other privilege-escalation mechanism.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

$toolRoot = dirname(__DIR__);

$args = array_slice($_SERVER['argv'] ?? [], 1);
$options = [
    'check' => false,
    'yes' => false,
    'confirm_db_backup' => false,
    'allow_root' => false,
    'site_root' => '',
    'accept_different_recovery_package' => false,
];
$zipArgument = '';

foreach ($args as $arg) {
    if ($arg === '--check') {
        $options['check'] = true;
        continue;
    }
    if ($arg === '--yes') {
        $options['yes'] = true;
        continue;
    }
    if ($arg === '--confirm-db-backup') {
        $options['confirm_db_backup'] = true;
        continue;
    }
    if ($arg === '--allow-root') {
        $options['allow_root'] = true;
        continue;
    }
    if ($arg === '--accept-different-recovery-package') {
        $options['accept_different_recovery_package'] = true;
        continue;
    }
    if (str_starts_with($arg, '--site-root=')) {
        $options['site_root'] = trim(substr($arg, strlen('--site-root=')));
        continue;
    }
    if ($arg === '--help' || $arg === '-h') {
        bms_owner_upgrade_usage(0);
    }
    if (str_starts_with($arg, '-')) {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        bms_owner_upgrade_usage(1);
    }
    if ($zipArgument !== '') {
        fwrite(STDERR, "Only one release ZIP may be supplied.\n");
        bms_owner_upgrade_usage(1);
    }
    $zipArgument = $arg;
}

if ($zipArgument === '') {
    bms_owner_upgrade_usage(1);
}

$rootCandidate = $options['site_root'] !== '' ? $options['site_root'] : $toolRoot;
$root = realpath($rootCandidate);
if ($root === false || !is_dir($root)) {
    fwrite(STDERR, "Bonumark site root is missing or not readable: {$rootCandidate}\n");
    exit(1);
}
$root = rtrim($root, '/\\');

if (!is_file($root . '/_bonumark_stream/installed.lock')) {
    fwrite(STDERR, "Target is not an installed Bonumark Stream site: {$root}\n");
    fwrite(STDERR, "For the first upgrade from a release that does not yet contain this helper, extract the new release and pass --site-root=/path/to/live/site.\n");
    exit(1);
}

// The site's own code, loaded below, may be an older release's that takes a
// missing config.php for a new site, so a config.php that is gone is said
// here, before anything is changed.
if (!is_file($root . '/_bonumark_stream/config.php')) {
    error_log('Bonumark Stream: configuration can\'t be read, the file is not there: ' . $root . '/_bonumark_stream/config.php');
    fwrite(STDERR, "_bonumark_stream/config.php can't be read: the file is not there.\n");
    fwrite(STDERR, "Nothing was changed. Put it back, then run this command again.\n");
    exit(1);
}

$identity = bms_owner_upgrade_identity();
if (!empty($identity['is_root']) && !$options['allow_root']) {
    fwrite(STDERR, "Refusing to run as root by default. Run the upgrade as the application owner. If root execution is intentional, rerun with --allow-root.\n");
    exit(1);
}

// Where an upgrade was stopped while it put its files in place, some of the
// site's files are the old release's and some the new one's, and may not run
// together. The rest of them are put in place first, as Admin → Upgrade does.
if (bms_owner_upgrade_marker($root, 'step') === 'placing') {
    if ($options['check']) {
        fwrite(STDERR, "An upgrade was stopped while it put its files in place, or is doing so now. If none is running, run the same package again, without --check: it goes on from there. Nothing was changed.\n");
        exit(1);
    }
    define('BMS_UPGRADE_UNDER_WAY_SITE', $root);
    require_once $toolRoot . '/_bonumark_stream/app/upgrade-under-way.php';
    if (bms_owner_upgrade_marker($root, 'step') === 'placing') {
        fwrite(STDERR, "An upgrade was stopped while it put its files in place, and this account could not put the rest of them in place. Run this command as the account that owns the application files. If an upgrade is running now, wait until it has finished.\n");
        exit(1);
    }
    if (bms_owner_upgrade_marker($root, 'status') !== 'recovery_required') {
        fwrite(STDERR, "Another upgrade was running, and has put its files in place. Wait until it has finished, look at Admin > Upgrade, and run this command again if it is still needed.\n");
        exit(1);
    }
    echo "An upgrade was stopped while it put its files in place. The rest of them are in place now.\n";
    if ($toolRoot === $root) {
        // This script, already loaded, may be the old release's.
        echo "Run the same command again to finish the upgrade.\n";
        exit(1);
    }
}

// Load the target installation's runtime/database functions first. When this
// helper is being run from an extracted newer release, the shared upgrade
// engine then operates on the target site's config, paths, database, and data.
require_once $root . '/_bonumark_stream/app/database.php';
require_once $toolRoot . '/_bonumark_stream/app/upgrader.php';

// A config.php that can't be read is said before anything else, and ends the
// command (bms_end_command_without_config()).
bms_config();

$zipPath = realpath($zipArgument);
if ($zipPath === false || !is_file($zipPath) || !is_readable($zipPath)) {
    fwrite(STDERR, "Release ZIP is missing or not readable: {$zipArgument}\n");
    exit(1);
}

try {
    $plan = bms_upgrade_inspect_package($zipPath);
} catch (Throwable $e) {
    fwrite(STDERR, 'Upgrade precheck failed: ' . $e->getMessage() . "\n");
    exit(1);
}

bms_owner_upgrade_print_plan($plan, $identity, $zipPath);

// Everything in the upgrade's way is named, not only the first of it.
$blocked = bms_owner_upgrade_blocked($plan);
if ($blocked !== []) {
    foreach (array_slice($blocked, 0, 20) as $path => $reason) {
        fwrite(STDERR, "BLOCKED: {$path}: {$reason}\n");
    }
    if (count($blocked) > 20) {
        fwrite(STDERR, 'BLOCKED: ' . (count($blocked) - 20) . " more.\n");
    }
    fwrite(STDERR, "The upgrade would stop there. Nothing was changed. Run this command as the account that owns the application files, and give it the rights docs/INSTALL.md lists for a locked-down application tree. Do not make the PHP-FPM/web process own the application just to enable upgrades.\n");
    exit(1);
}

if ($options['check']) {
    echo "\nPrecheck passed. No files were changed.\n";
    exit(0);
}

$pendingMigrations = is_array($plan['pending_migrations'] ?? null) ? $plan['pending_migrations'] : [];
$interactive = bms_owner_upgrade_interactive();

if (!$options['yes']) {
    if (!$interactive) {
        fwrite(STDERR, "Non-interactive execution requires --yes after you review the plan.\n");
        exit(1);
    }
    echo "\nType UPGRADE to replace package-managed software (capitalization does not matter): ";
    $answer = trim((string)fgets(STDIN));
    if (!hash_equals('UPGRADE', strtoupper($answer))) {
        fwrite(STDERR, "Upgrade cancelled.\n");
        exit(1);
    }
}

// An interrupted upgrade resumes with the exact package that started it.
// Another package with the same version needs explicit acknowledgement.
$acceptDifferentPackage = false;
if ((string)($plan['recovery_package'] ?? '') === 'different') {
    $recorded = trim((string)($plan['recovery_package_sha256'] ?? ''));
    echo "\nThis package has the recovery target version, but it is not the package that started the interrupted upgrade.\n";
    echo 'Recorded package SHA-256: ' . ($recorded !== '' ? $recorded : 'not recorded (written by an earlier version or the manual migration workflow)') . "\n";
    echo 'This package SHA-256:     ' . (string)($plan['zip_sha256'] ?? '') . "\n";
    if ($options['accept_different_recovery_package']) {
        $acceptDifferentPackage = true;
    } elseif ($interactive) {
        echo "Type DIFFERENT PACKAGE to resume recovery with this package: ";
        $answer = trim((string)fgets(STDIN));
        if (!hash_equals('DIFFERENT PACKAGE', $answer)) {
            fwrite(STDERR, "Upgrade cancelled. Retry with the package that started the interrupted upgrade.\n");
            exit(1);
        }
        $acceptDifferentPackage = true;
    } else {
        fwrite(STDERR, "Retry with the package that started the interrupted upgrade, or rerun with --accept-different-recovery-package to resume with this one.\n");
        exit(1);
    }
}

$expectedZipHash = trim((string)($plan['zip_sha256'] ?? ''));
$actualZipHash = hash_file('sha256', $zipPath) ?: '';
if ($expectedZipHash === '' || $actualZipHash === '' || !hash_equals($expectedZipHash, $actualZipHash)) {
    fwrite(STDERR, "Upgrade ZIP changed after precheck. Refusing to continue.\n");
    exit(1);
}

if ($pendingMigrations !== [] && !$options['confirm_db_backup']) {
    if (!$interactive) {
        fwrite(STDERR, "This release has pending database migrations. Back up the database and rerun with --confirm-db-backup.\n");
        exit(1);
    }
    echo "\nThis release has pending database migrations. Confirm that a current external database backup exists.\n";
    echo "Type BACKUP CONFIRMED to continue: ";
    $answer = trim((string)fgets(STDIN));
    if (!hash_equals('BACKUP CONFIRMED', $answer)) {
        fwrite(STDERR, "Upgrade cancelled before software replacement.\n");
        exit(1);
    }
}

try {
    $result = bms_upgrade_install($zipPath, ['acknowledge_different_recovery_package' => $acceptDifferentPackage]);
} catch (Throwable $e) {
    fwrite(STDERR, "\nUpgrade failed: " . $e->getMessage() . "\n");
    exit(1);
}

$migrations = is_array($result['migrations'] ?? null) ? $result['migrations'] : [];
$removed = is_array($result['removed'] ?? null) ? $result['removed'] : [];

echo "\nBonumark Stream upgrade completed.\n";
echo 'Version: v' . (string)($result['from'] ?? 'unknown') . ' -> v' . (string)($result['to'] ?? 'unknown') . "\n";
echo 'Software backup: ' . (string)($result['backup'] ?? 'unknown') . "\n";
echo 'Database migrations: ' . count($migrations) . "\n";
echo 'Obsolete package files removed: ' . count($removed) . "\n";

// The upgraded release encrypts an SMTP password an earlier version saved
// without encryption.
if (is_file($root . '/_bonumark_stream/app/mail.php')) {
    require_once $root . '/_bonumark_stream/app/mail.php';
}
if (function_exists('bms_mail_protect_stored_smtp_password') && bms_mail_protect_stored_smtp_password() === 'plaintext') {
    echo "WARNING: The saved SMTP password is not encrypted. Add a security_salt of at least 32 characters to config.php.\n";
}
// Bring the folder rules files to this release's copy unless they were edited
// on the site, and remove repository files that release packages no longer
// include. Uploaded media is never changed.
$siteFiles = bms_upgrade_finish_site_files((string)($result['backup'] ?? ''));
echo 'media/.htaccess: ' . (string)($siteFiles['media_rules']['status'] ?? 'unknown') . "\n";
echo 'assets/themes/.htaccess: ' . (string)($siteFiles['theme_rules']['status'] ?? 'unknown') . "\n";
foreach (bms_upgrade_finish_site_files_notices($siteFiles) as $notice) {
    echo ($notice['type'] === 'warning' ? 'WARNING: ' : '') . $notice['message'] . "\n";
}
echo "\nRunning installed-site deployment verification...\n\n";

// Load the just-deployed verification helper. It finishes the upgrade and
// runs the check in new processes, which run the new release's code, and
// exits with a non-zero status if package/database state is incomplete.
require $root . '/scripts/deployment-check.php';

function bms_owner_upgrade_usage(int $status): never
{
    $script = basename(__FILE__);
    $message = <<<TXT
Usage:
  php scripts/{$script} /path/to/bonumark-stream-vX.Y.Z.zip
  php scripts/{$script} --check /path/to/bonumark-stream-vX.Y.Z.zip
  php /path/to/extracted-release/scripts/{$script} --site-root=/path/to/live/site /path/to/bonumark-stream-vX.Y.Z.zip

Options:
  --check                Validate the package, and every file, folder and lock the upgrade needs, only.
  --yes                  Non-interactive confirmation of software replacement.
  --confirm-db-backup    Confirm an external database backup exists when migrations are pending.
  --allow-root           Allow an intentionally root-run deployment. Application-owner execution is preferred.
  --site-root=PATH       Upgrade a different installed Bonumark root. Useful to bootstrap this workflow from an extracted newer release.
  --accept-different-recovery-package
                         Resume an interrupted upgrade with a package other than the one that started it.
  --help, -h             Show this help.

The helper never invokes sudo or elevates privileges. Run it as the operating-system account that owns/deploys the Bonumark application tree.
TXT;
    fwrite($status === 0 ? STDOUT : STDERR, $message);
    exit($status);
}

/** What the marker of an upgrade that is under way, or was stopped, says of $field, or ''. It uses no other file of the site. */
function bms_owner_upgrade_marker(string $root, string $field): string
{
    $marker = $root . '/_bonumark_stream/data/upgrade-recovery.json';
    clearstatcache(true, $marker);
    $state = is_file($marker) ? json_decode((string)@file_get_contents($marker), true) : null;
    return is_array($state) && is_string($state[$field] ?? null) ? $state[$field] : '';
}

/** @return array{label:string,is_root:bool} */
function bms_owner_upgrade_identity(): array
{
    $label = '';
    $isRoot = false;
    if (function_exists('posix_geteuid')) {
        $uid = (int)posix_geteuid();
        $isRoot = $uid === 0;
        if (function_exists('posix_getpwuid')) {
            $pw = posix_getpwuid($uid);
            if (is_array($pw) && !empty($pw['name'])) {
                $label = (string)$pw['name'] . ' (uid ' . $uid . ')';
            }
        }
        if ($label === '') {
            $label = 'uid ' . $uid;
        }
    }
    if ($label === '') {
        $envUser = trim((string)(getenv('USER') ?: getenv('USERNAME') ?: ''));
        $label = $envUser !== '' ? $envUser : 'current CLI user';
        $isRoot = strtolower($envUser) === 'root';
    }
    return ['label' => $label, 'is_root' => $isRoot];
}

function bms_owner_upgrade_interactive(): bool
{
    if (function_exists('stream_isatty')) {
        return @stream_isatty(STDIN);
    }
    if (function_exists('posix_isatty')) {
        return @posix_isatty(STDIN);
    }
    return false;
}

/**
 * What keeps this account from running the upgrade, as path => reason.
 *
 * @param array<string,mixed> $plan
 * @return array<string,string>
 */
function bms_owner_upgrade_blocked(array $plan): array
{
    $blocked = array_column((array)($plan['deployment_capability']['blocked'] ?? []), 'reason', 'relative_path');
    $free = $plan['space_free'] ?? null;
    if ($free !== null && (int)$free < (int)($plan['space_needed'] ?? 0)) {
        $blocked['the disk'] = 'The upgrade needs about ' . bms_upgrade_megabytes((int)$plan['space_needed']) . ' of free space, and there is ' . bms_upgrade_megabytes((int)$free) . '.';
    }
    return $blocked;
}

/** @param array<string,mixed> $plan @param array{label:string,is_root:bool} $identity */
function bms_owner_upgrade_print_plan(array $plan, array $identity, string $zipPath): void
{
    $migrations = is_array($plan['pending_migrations'] ?? null) ? $plan['pending_migrations'] : [];

    echo "Bonumark Stream owner-run upgrade\n";
    echo 'CLI identity: ' . $identity['label'] . "\n";
    echo 'Target site: ' . bms_public_path() . "\n";
    echo 'Release ZIP: ' . $zipPath . "\n";
    echo 'Current version: v' . (string)($plan['current_version'] ?? 'unknown') . "\n";
    echo 'Target version:  v' . (string)($plan['package_version'] ?? 'unknown') . "\n";
    if (trim((string)($plan['release_notes'] ?? '')) !== '') {
        echo 'Release: ' . trim((string)$plan['release_notes']) . "\n";
    }
    echo 'Release manifest files: ' . (int)($plan['manifest_file_count'] ?? 0) . "\n";
    echo 'Package-managed files: ' . (int)($plan['managed_file_count'] ?? 0) . "\n";
    echo 'New package-managed files: ' . (int)($plan['new_file_count'] ?? 0) . "\n";
    echo 'Pending migrations: ' . count($migrations) . "\n";
    echo 'Free disk space needed: about ' . bms_upgrade_megabytes((int)($plan['space_needed'] ?? 0)) . (isset($plan['space_free']) ? ' (' . bms_upgrade_megabytes((int)$plan['space_free']) . ' free)' : '') . "\n";
    echo 'Current user can run this upgrade: ' . (bms_owner_upgrade_blocked($plan) === [] ? 'YES' : 'NO') . "\n";
    echo "Preserved owner/runtime data: config, install lock, runtime data, backups, content/import staging, media/uploads, non-package custom themes, files of your own in the release's folders, and your own lines above or below Bonumark's rules in the main .htaccess.\n";
    echo "Privilege escalation: NONE\n";
}
