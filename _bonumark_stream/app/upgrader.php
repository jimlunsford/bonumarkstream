<?php
/**
 * Shared Bonumark Stream software-upgrade engine.
 *
 * Both Admin > Upgrade and the owner-run CLI deployment helper use this file.
 * The engine never elevates operating-system privileges. All filesystem changes
 * run with the permissions of the PHP process that invoked it.
 */

declare(strict_types=1);

if (!function_exists('bms_db')) {
    require_once __DIR__ . '/database.php';
}
require_once __DIR__ . '/server-rules.php';
require_once __DIR__ . '/release-files.php';
require_once __DIR__ . '/zip-entries.php';

/*
 * How an upgrade replaces the software.
 *
 * It holds the migration lock from before its first change, so that no other
 * upgrade or migration runs beside it. The package is unpacked in the private
 * folder and checked, and the software the site has is backed up. Then each
 * file that changes is copied beside the one it replaces, under a name of
 * its own (BMS_UPGRADE_STAGED_PREFIX), and the site goes on as it was. Only
 * once every copy is whole are they renamed into place, the two VERSION files
 * last, while visitors get a short notice (functions.php).
 *
 * The marker, _bonumark_stream/data/upgrade-recovery.json, is written before
 * the first copy and says which package it is, by its SHA-256, and how far the
 * upgrade came: "copy_in_progress" with the step "staging" while the copies
 * are made, "placing" once every one is made and checked, which its token then
 * names, or "putting_back"; then "migration_in_progress"; and
 * "recovery_required" once one failed. It goes when the upgrade is complete,
 * or when everything is back as it was. While it's there, the same package can
 * be run again, and goes on from there.
 *
 * The owner-run helper can load this file from the new release next to an
 * older site's functions. So it calls only functions that v0.6.0 has too, or
 * looks first whether the site has one.
 */

/** What a file's name begins with while it waits beside the one it replaces: this, the attempt's token and a hyphen. */
const BMS_UPGRADE_STAGED_PREFIX = '.bms-upgrade-';

/**
 * Extract an upgrade package with the shared ZIP checks (zip-entries.php):
 * at most 700 entries, 10 MiB an entry and 50 MiB in all, names of at most
 * 240 characters and 12 folders deep.
 */
function bms_upgrade_safe_extract(ZipArchive $zip, string $destination): void
{
    bms_zip_safe_extract($zip, $destination, [
        'max_entries' => 700,
        'max_entry_bytes' => 10 * 1024 * 1024,
        'max_total_bytes' => 50 * 1024 * 1024,
        'max_name_length' => 240,
        'max_depth' => 12,
        'messages' => [
            'count' => 'Upgrade package has an unsafe number of files.',
            'name' => 'Unsafe ZIP package path detected.',
            'path' => 'Upgrade package contains paths that are too deep or too long.',
            'link' => 'Upgrade package contains a symbolic link, which is not allowed.',
            'entry_size' => 'Upgrade package contains a file larger than the allowed limit.',
            'total_size' => 'Upgrade package expands beyond the allowed size limit.',
            'extract' => 'Could not extract the upgrade package.',
            'extracted_link' => 'Upgrade package extracted a symbolic link, which is not allowed.',
        ],
    ]);
}

function bms_upgrade_find_package_root(string $directory): string
{
    $directory = rtrim($directory, '/\\');
    if (is_file($directory . '/_bonumark_stream/VERSION') && is_file($directory . '/admin/index.php')) {
        return $directory;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        if (!$item->isDir()) {
            continue;
        }
        $path = $item->getPathname();
        if (is_file($path . '/_bonumark_stream/VERSION') && is_file($path . '/admin/index.php')) {
            return $path;
        }
    }

    throw new RuntimeException('This does not look like a Bonumark Stream release package.');
}

/**
 * Refuse a ZIP of the source repository, such as the "Source code" ZIP
 * GitHub offers beside a release: it holds files that no release package has.
 */
function bms_upgrade_refuse_repository_zip(ZipArchive $zip): void
{
    if (bms_zip_holds_entry($zip, '#^(?:[^/]+/)?(?:BUILDS\.json$|scripts/release/)#')) {
        throw new RuntimeException('This ZIP holds Bonumark Stream\'s source repository, not a release package. Use the file named bonumark-stream-v….zip.');
    }
}

function bms_upgrade_normalize_package_name(string $name): string
{
    $name = strtolower(trim($name));
    $name = preg_replace('/[^a-z0-9]+/', '-', $name) ?: '';
    return trim($name, '-');
}

function bms_upgrade_allowed_package_names(): array
{
    return ['bonumark-stream'];
}

function bms_upgrade_package_version(string $packageRoot): string
{
    $manifest = $packageRoot . '/_bonumark_stream/PACKAGE.json';
    if (is_file($manifest)) {
        $data = json_decode((string)file_get_contents($manifest), true);
        if (is_array($data) && in_array(bms_upgrade_normalize_package_name((string)($data['name'] ?? '')), bms_upgrade_allowed_package_names(), true) && !empty($data['version'])) {
            return trim((string)$data['version']);
        }
    }

    $versionFile = $packageRoot . '/_bonumark_stream/VERSION';
    if (is_file($versionFile)) {
        $version = trim((string)file_get_contents($versionFile));
        if ($version !== '') {
            return $version;
        }
    }

    throw new RuntimeException('The release package does not include a version marker.');
}


function bms_upgrade_package_file_paths(string $packageRoot): array
{
    $paths = [];
    $root = rtrim($packageRoot, '/\\');
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $item) {
        if (!$item->isFile()) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
        if ($relative === '_bonumark_stream/RELEASE-MANIFEST.json') {
            continue;
        }
        $paths[$relative] = true;
    }

    ksort($paths);
    return $paths;
}

function bms_upgrade_verify_manifest(string $packageRoot): void
{
    $manifestPath = $packageRoot . '/_bonumark_stream/RELEASE-MANIFEST.json';
    if (!is_file($manifestPath)) {
        throw new RuntimeException('Release package is missing _bonumark_stream/RELEASE-MANIFEST.json. Upgrade refused.');
    }

    $manifest = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($manifest) || !in_array(bms_upgrade_normalize_package_name((string)($manifest['name'] ?? '')), bms_upgrade_allowed_package_names(), true) || empty($manifest['files']) || !is_array($manifest['files'])) {
        throw new RuntimeException('Release manifest is invalid. Upgrade refused.');
    }

    $manifestFiles = [];
    foreach ($manifest['files'] as $entry) {
        if (!is_array($entry)) {
            throw new RuntimeException('Release manifest contains an invalid file entry.');
        }
        $relative = str_replace('\\', '/', (string)($entry['path'] ?? ''));
        $hash = strtolower(trim((string)($entry['sha256'] ?? '')));
        if ($relative === '' || $relative === '_bonumark_stream/RELEASE-MANIFEST.json' || str_starts_with($relative, '/') || preg_match('#(^|/)\.\.(/|$)#', $relative) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            throw new RuntimeException('Release manifest contains an unsafe file entry.');
        }
        if (isset($manifestFiles[$relative])) {
            throw new RuntimeException('Release manifest contains a duplicate file entry: ' . $relative);
        }

        $path = $packageRoot . '/' . $relative;
        if (!is_file($path)) {
            throw new RuntimeException('Release manifest references a missing file: ' . $relative);
        }
        if (!hash_equals($hash, hash_file('sha256', $path))) {
            throw new RuntimeException('Release manifest hash mismatch: ' . $relative);
        }
        $manifestFiles[$relative] = true;
    }

    $packageFiles = bms_upgrade_package_file_paths($packageRoot);
    foreach ($packageFiles as $relative => $_) {
        if (!isset($manifestFiles[$relative])) {
            throw new RuntimeException('Release package contains an unlisted file. Upgrade refused: ' . $relative);
        }
    }
}


function bms_upgrade_manifest_file_set(string $packageRoot): array
{
    $files = array_fill_keys(array_keys(bms_release_manifest_files($packageRoot . '/_bonumark_stream/RELEASE-MANIFEST.json')), true);
    if ($files !== []) {
        $files['_bonumark_stream/RELEASE-MANIFEST.json'] = true;
    }
    return $files;
}

/**
 * The files of a package that an upgrade puts in place, as path => SHA-256.
 * Nothing in media/ is among them: that folder holds the owner's uploads, and
 * the step that finishes an upgrade installs media/.htaccess, so a media
 * folder the upgrading account cannot write never stops an upgrade.
 *
 * @return array<string,string>
 */
function bms_upgrade_package_software(string $packageRoot): array
{
    $manifest = $packageRoot . '/_bonumark_stream/RELEASE-MANIFEST.json';
    $files = array_filter(bms_release_manifest_files($manifest), 'bms_release_software_path', ARRAY_FILTER_USE_KEY);
    // The manifest does not list itself.
    $files['_bonumark_stream/RELEASE-MANIFEST.json'] = (string)hash_file('sha256', $manifest);
    ksort($files, SORT_STRING);
    return $files;
}


function bms_upgrade_retired_bundled_theme_slugs(): array
{
    return [
        'microblog-stream' => true,
        'profile-editorial' => true,
        'profile-split' => true,
    ];
}

function bms_upgrade_installed_theme_manifest(string $publicRoot, string $slug): array
{
    $slug = trim($slug);
    if ($slug === '' || str_contains($slug, '/') || str_contains($slug, '\\')) {
        return [];
    }

    $path = rtrim(str_replace('\\', '/', $publicRoot), '/') . '/_bonumark_stream/themes/' . $slug . '/theme.json';
    if (!is_file($path)) {
        return [];
    }

    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function bms_upgrade_theme_marked_as_bundled(array $manifest): bool
{
    $package = strtolower(trim((string)($manifest['package'] ?? '')));
    if (in_array($package, ['bundled-theme', 'bundled-declarative-proof-theme', 'bundled', 'core'], true)) {
        return true;
    }

    return !empty($manifest['bundled']) || !empty($manifest['core_theme']);
}

function bms_upgrade_retired_bundled_theme_leftover(string $publicRoot, string $slug): bool
{
    static $cache = [];

    $publicRoot = rtrim(str_replace('\\', '/', $publicRoot), '/');
    $cacheKey = $publicRoot . '|' . $slug;
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $retiredThemeSlugs = bms_upgrade_retired_bundled_theme_slugs();
    if (!isset($retiredThemeSlugs[$slug])) {
        $cache[$cacheKey] = false;
        return false;
    }

    $manifest = bms_upgrade_installed_theme_manifest($publicRoot, $slug);
    if (!$manifest) {
        $cache[$cacheKey] = false;
        return false;
    }

    $cache[$cacheKey] = bms_upgrade_theme_marked_as_bundled($manifest);
    return $cache[$cacheKey];
}

/**
 * The site's files that this release drops: each file the installed release
 * or an earlier one shipped, and each file of a retired bundled theme, that
 * is still there and not in the new package. Any other file in the software
 * folders is the owner's and stays, as every custom theme does.
 *
 * @param array<string,mixed> $package the files the package holds
 * @param array<string,mixed> $installed the files the installed release's manifest lists
 * @return list<string>
 */
function bms_upgrade_obsolete_files(string $publicRoot, array $package, array $installed): array
{
    $shipped = $installed + array_fill_keys(bms_release_retired_files(), '');
    foreach (array_keys(bms_upgrade_retired_bundled_theme_slugs()) as $slug) {
        // The theme's own files say whether it is the bundled one: an owner's
        // theme that uses the same name is kept.
        if (!bms_upgrade_retired_bundled_theme_leftover($publicRoot, (string)$slug)) {
            continue;
        }
        foreach (['_bonumark_stream/themes/' . $slug, 'assets/themes/' . $slug] as $folder) {
            foreach (bms_upgrade_files_below($publicRoot . '/' . $folder) as $file) {
                $shipped[$folder . '/' . $file] = '';
            }
        }
    }
    $obsolete = [];
    foreach (array_keys($shipped) as $relative) {
        $relative = (string)$relative;
        $path = $publicRoot . '/' . $relative;
        if (isset($package[$relative]) || !bms_release_software_path($relative) || is_link($path) || !is_file($path)) {
            continue;
        }
        if (preg_match('#^(?:_bonumark_stream|assets)/themes/([^/]+)/#', $relative, $match) === 1
            && isset(bms_upgrade_retired_bundled_theme_slugs()[$match[1]])
            && !bms_upgrade_retired_bundled_theme_leftover($publicRoot, $match[1])) {
            continue;
        }
        $obsolete[] = $relative;
    }
    sort($obsolete, SORT_STRING);
    return $obsolete;
}

/** The files below a folder, by their paths in it. Symbolic links are neither followed nor listed, and a folder this account can't read is passed over. */
function bms_upgrade_files_below(string $folder): array
{
    if (!is_dir($folder) || is_link($folder)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD) as $item) {
        if ($item->isFile() && !$item->isLink()) {
            $files[] = str_replace('\\', '/', substr($item->getPathname(), strlen($folder) + 1));
        }
    }
    return $files;
}

/** Remove the folders of $relative that hold nothing any more, from its own upwards, inside the software folders. */
function bms_upgrade_remove_empty_folders(string $publicRoot, string $relative): void
{
    for ($folder = dirname($relative); str_contains($folder, '/') && bms_release_software_path($folder . '/'); $folder = dirname($folder)) {
        if ($folder . '/' === '_bonumark_stream/app/' || array_diff(@scandir($publicRoot . '/' . $folder) ?: ['x'], ['.', '..']) !== [] || !@rmdir($publicRoot . '/' . $folder)) {
            return;
        }
    }
}

function bms_upgrade_record_history(string $fromVersion, string $toVersion, array $ran, array $removed, string $note = ''): void
{
    if (!function_exists('bms_db')) {
        return;
    }

    $migrationNotes = $ran ? implode(', ', $ran) : 'none';
    $cleanupNotes = $removed ? implode(', ', array_slice($removed, 0, 25)) . (count($removed) > 25 ? ' +' . (count($removed) - 25) . ' more' : '') : 'none';
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('upgrade_history') . ' (from_version, to_version, status, notes, ran_at) VALUES (:from_version, :to_version, :status, :notes, NOW())');
    $stmt->execute([
        'from_version' => $fromVersion,
        'to_version' => $toVersion,
        'status' => 'complete',
        'notes' => 'Migrations: ' . $migrationNotes . '; obsolete software files removed: ' . $cleanupNotes . ($note !== '' ? '; ' . $note : ''),
    ]);
}

function bms_upgrade_marker_path(): string
{
    return bms_root_path('data/upgrade-recovery.json');
}

/**
 * What the marker says of an upgrade that has not finished, or [] when none
 * is recorded. The marker is read here, since an earlier database.php knows
 * neither an upgrade that stopped among the files nor the package's digest.
 *
 * @return array{status:string,phase:string,step:string,token:string,from_version:string,to_version:string,backup_path:string,started_at:string,updated_at:string,package_sha256:string}|array{}
 */
function bms_upgrade_recovery_state_current(): array
{
    $path = bms_upgrade_marker_path();
    $marker = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
    if (!is_array($marker) || !in_array($marker['status'] ?? '', ['copy_in_progress', 'migration_in_progress', 'recovery_required'], true)) {
        return [];
    }
    $state = [];
    foreach (['status', 'phase', 'step', 'token', 'from_version', 'to_version', 'backup_path', 'started_at', 'updated_at', 'package_sha256'] as $field) {
        $state[$field] = is_scalar($marker[$field] ?? null) ? trim((string)$marker[$field]) : '';
    }
    $state['phase'] = $state['phase'] !== '' ? $state['phase'] : 'database_migration';
    $state['package_sha256'] = preg_match('/^[a-f0-9]{64}$/i', $state['package_sha256']) === 1 ? strtolower($state['package_sha256']) : '';
    return $state;
}

/**
 * Write the marker, in one step: a reader finds the earlier one or this one,
 * whole. On a disk without room for another file, it is written into the room
 * the earlier one has. Every page waits for as long as that one says that
 * files are being replaced.
 */
function bms_upgrade_write_recovery_marker(array $state): void
{
    $marker = ['status' => (string)($state['status'] ?? ''), 'phase' => (string)($state['phase'] ?? 'database_migration')];
    foreach (['step', 'token'] as $field) {
        if (($state[$field] ?? '') !== '') {
            $marker[$field] = (string)$state[$field];
        }
    }
    foreach (['from_version', 'to_version', 'backup_path'] as $field) {
        $marker[$field] = trim((string)($state[$field] ?? ''));
    }
    $marker['started_at'] = (string)($state['started_at'] ?? '') !== '' ? (string)$state['started_at'] : gmdate('c');
    $marker['updated_at'] = gmdate('c');
    $marker['package_sha256'] = strtolower(trim((string)($state['package_sha256'] ?? '')));
    $json = json_encode($marker, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    try {
        bms_upgrade_write_file(bms_upgrade_marker_path(), $json);
    } catch (RuntimeException $e) {
        if (!bms_upgrade_write_over(bms_upgrade_marker_path(), $json)) {
            throw $e;
        }
    }
}

/** Write $contents over what the file at $path holds, in the room it has, with spaces in the rest. False where that is too little. */
function bms_upgrade_write_over(string $path, string $contents): bool
{
    clearstatcache(true, $path);
    $room = is_file($path) && !is_link($path) ? (int)@filesize($path) : 0;
    $file = $room >= strlen($contents) ? @fopen($path, 'r+b') : false;
    if ($file === false) {
        return false;
    }
    $written = @fwrite($file, str_pad($contents, $room)) === $room && @fflush($file);
    fclose($file);
    clearstatcache(true, $path);
    return $written;
}

/** Remove the marker: the upgrade is complete, or the site is as it was before it. */
function bms_upgrade_clear_recovery_marker(): void
{
    $path = bms_upgrade_marker_path();
    if (is_file($path) && !@unlink($path)) {
        throw new RuntimeException('Could not remove ' . bms_upgrade_label($path) . '. Delete that file by hand.');
    }
}

/** Whether an unfinished upgrade stopped, or is, among the files, before its database migrations. */
function bms_upgrade_recovery_is_among_files(array $recovery): bool
{
    return $recovery !== [] && $recovery['phase'] === 'software_copy';
}

/** The package digest an interrupted upgrade recorded, or ''. */
function bms_upgrade_recovery_recorded_sha256(array $recovery): string
{
    return (string)($recovery['package_sha256'] ?? '');
}

/*
 * The migration lock, _bonumark_stream/tmp/migration.lock, which every
 * migration runner takes. An upgrade holds it from before its first change,
 * and lets it go just before it runs the migrations, whose runner takes it
 * itself. PHP gives it up when a request or a command ends, however it ends,
 * so while it is free no upgrade runs, whatever the marker says.
 */

/** Where this process keeps the lock while it holds it. */
function &bms_upgrade_held_lock(): mixed
{
    static $handle = null;
    return $handle;
}

/**
 * Take the lock, or throw before anything is changed. A lock file another
 * account made is opened for reading: a lock can be taken on a file one may
 * only read.
 */
function bms_upgrade_take_lock(): void
{
    $held = &bms_upgrade_held_lock();
    if (is_resource($held)) {
        return;
    }
    $path = bms_root_path('tmp/migration.lock');
    bms_upgrade_make_folder(dirname($path));
    $new = !file_exists($path);
    $handle = @fopen($path, 'c');
    if ($handle !== false && $new) {
        // Whichever account upgrades next may read it (bms_open_migration_lock()).
        $rights = bms_upgrade_new_file_rights($path);
        bms_upgrade_give_rights($path, ['mode' => $rights['mode'] | 0644] + $rights);
    }
    $handle = $handle !== false ? $handle : @fopen($path, 'r');
    if ($handle === false) {
        throw new RuntimeException('Another account made ' . bms_upgrade_label($path) . ', and this one cannot open it. Delete that file, then try again. Nothing was changed.');
    }
    // A look at the lock (bms_upgrade_another_is_running()) holds it for a
    // moment, so one refusal is not yet another upgrade.
    for ($try = 0; !flock($handle, LOCK_EX | LOCK_NB); $try++) {
        if ($try === 4) {
            fclose($handle);
            throw new RuntimeException('Another upgrade or database migration is running. Wait until it has finished, then try again. Nothing was changed.');
        }
        usleep(50000);
    }
    $held = $handle;
}

function bms_upgrade_release_lock(): void
{
    $held = &bms_upgrade_held_lock();
    if (is_resource($held)) {
        flock($held, LOCK_UN);
        fclose($held);
    }
    $held = null;
}

/** Whether another process holds the lock: an upgrade or a migration is running. */
function bms_upgrade_another_is_running(): bool
{
    $path = bms_root_path('tmp/migration.lock');
    if (is_resource(bms_upgrade_held_lock()) || !is_file($path)) {
        return false;
    }
    $handle = @fopen($path, 'r');
    if ($handle === false) {
        return false;
    }
    $free = flock($handle, LOCK_SH | LOCK_NB);
    if ($free) {
        flock($handle, LOCK_UN);
    }
    fclose($handle);
    return !$free;
}

/**
 * How a package relates to an interrupted upgrade:
 * 'none'      no upgrade needs recovery;
 * 'match'     the exact package that upgrade was run with (same version and SHA-256);
 * 'different' the recovery target version, but not provably the same package,
 *             so resuming needs the owner's explicit acknowledgement.
 * An upgrade that is still running, or a different version, throws.
 */
function bms_upgrade_recovery_package_status(string $packageVersion, string $packageSha256 = ''): string
{
    $recovery = bms_upgrade_recovery_state_current();
    if (!$recovery) {
        return 'none';
    }

    if ($recovery['status'] !== 'recovery_required' && bms_upgrade_another_is_running()) {
        throw new RuntimeException('An upgrade to v' . ($recovery['to_version'] !== '' ? $recovery['to_version'] : 'unknown') . ' is still running. Wait until it has finished, then open this page again.');
    }

    if ($packageVersion === '' || !hash_equals($recovery['to_version'], $packageVersion)) {
        throw new RuntimeException('A previous upgrade requires recovery for v' . ($recovery['to_version'] !== '' ? $recovery['to_version'] : 'unknown') . '. Retry that exact release package before starting another upgrade.');
    }

    $recorded = $recovery['package_sha256'];
    $packageSha256 = strtolower(trim($packageSha256));
    return $recorded !== '' && $packageSha256 !== '' && hash_equals($recorded, $packageSha256) ? 'match' : 'different';
}

/** A recovery that needs the owner's acknowledgement of a different package. */
class BmsUpgradeRecoveryPackageException extends RuntimeException
{
}

function bms_upgrade_recovery_different_package_message(): string
{
    return 'This package has the recovery target version, but it is not the package that started the interrupted upgrade. Upload that exact package, or confirm that you want to resume recovery with this one.';
}

/**
 * Allow a package only when no upgrade needs recovery, or when it is the
 * exact package an interrupted upgrade recorded. Another package with the
 * recovery target version needs the owner's explicit acknowledgement.
 * Returns true when the package resumes a recovery.
 */
function bms_upgrade_assert_recovery_allows_package(string $packageVersion, string $packageSha256 = '', bool $acknowledgeDifferentPackage = false): bool
{
    $status = bms_upgrade_recovery_package_status($packageVersion, $packageSha256);
    if ($status === 'none') {
        return false;
    }
    if ($status === 'match' || $acknowledgeDifferentPackage) {
        return true;
    }
    throw new BmsUpgradeRecoveryPackageException(bms_upgrade_recovery_different_package_message());
}

function bms_upgrade_record_recovery_required(string $fromVersion, string $toVersion, string $backupRoot): void
{
    if (!function_exists('bms_db')) {
        return;
    }

    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('upgrade_history') . ' (from_version, to_version, status, notes, ran_at) VALUES (:from_version, :to_version, :status, :notes, NOW())');
        $stmt->execute([
            'from_version' => $fromVersion,
            'to_version' => $toVersion,
            'status' => 'recovery_required',
            'notes' => 'Database migration phase began. New software files were retained because MySQL/MariaDB DDL may already be committed. Retry this exact release package to resume safely. Backup: ' . basename($backupRoot),
        ]);
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-recovery-history', $e);
    }
}

function bms_upgrade_recovery_message(array $recovery): string
{
    $toVersion = trim((string)($recovery['to_version'] ?? ''));
    $package = 'the same v' . ($toVersion !== '' ? $toVersion : 'release') . ' package';
    if (bms_upgrade_recovery_is_among_files($recovery)) {
        return 'An upgrade to v' . ($toVersion !== '' ? $toVersion : 'unknown') . ' stopped before all of its files were in place, so the site may hold files of both versions. The database was not changed. Upload ' . $package . ' again and run it: it goes on from there.';
    }
    if ((string)($recovery['status'] ?? '') === 'migration_in_progress') {
        return 'An upgrade was stopped while it changed the database. The new files are in place, and Bonumark will not restore older software over a possibly migrated database. Upload ' . $package . ' again and run it: the database changes it finished are kept, and it goes on from there.';
    }

    return 'A previous upgrade stopped after the database migration phase began. Bonumark kept the newer software files so they remain compatible with the database. Upload and retry ' . $package . ' to resume safely. ' . bms_upgrade_database_cause();
}

/**
 * What usually stops a database change, and where the server says it, for the
 * message of an upgrade one stopped: a full disk, where that is so now.
 */
function bms_upgrade_database_cause(): string
{
    if (!bms_upgrade_has_room()) {
        return 'The server\'s disk is full, or your hosting account has used all of its space. Free some first.';
    }
    return 'If it stops there again, the reason is in the server\'s PHP error log. The usual one is that the database user in _bonumark_stream/config.php lacks a right: it needs CREATE, ALTER, INDEX and DROP on the site\'s database.';
}


/**
 * The files and folders an upgrade backs up before it changes the software:
 * the top level of what the package holds, or, of a package without a file
 * list, of every release.
 */
function bms_upgrade_software_items(string $packageRoot): array
{
    $manifestFiles = bms_upgrade_manifest_file_set($packageRoot);
    $items = [];

    if ($manifestFiles) {
        $skipPrivate = ['config.php' => true, 'installed.lock' => true, 'data' => true, 'backups' => true, 'tmp' => true];
        $skipPublic = ['media' => true, 'uploads' => true];
        foreach (array_keys($manifestFiles) as $relative) {
            $relative = str_replace('\\', '/', ltrim((string)$relative, '/'));
            if (!bms_release_software_path($relative)) {
                continue;
            }
            if (str_starts_with($relative, '_bonumark_stream/')) {
                $parts = explode('/', $relative, 3);
                $privateItem = (string)($parts[1] ?? '');
                if ($privateItem === '' || isset($skipPrivate[$privateItem])) {
                    continue;
                }
                $items[] = '_bonumark_stream/' . $privateItem;
                continue;
            }
            $topLevel = explode('/', $relative, 2)[0];
            // The owner's uploads are no software (bms_upgrade_package_software()).
            if ($topLevel !== '' && !isset($skipPublic[$topLevel])) {
                $items[] = $topLevel;
            }
        }
    }

    if (!$items) {
        $items = [
            'admin',
            'api',
            'assets',
            '.htaccess',
            '.gitignore',
            'LICENSE',
            'README.md',
            'CONTRIBUTING.md',
            'SECURITY.md',
            'VERSION',
            'docs',
            'scripts',
            'install.php',
            'index.php',
            'page.php',
            'account.php',
            'profile.php',
            'profile-export.php',
            'comments.php',
            'search.php',
            'stream-like.php',
        ];

        $privateRoot = $packageRoot . '/_bonumark_stream';
        $skipPrivate = ['config.php' => true, 'installed.lock' => true, 'data' => true, 'backups' => true, 'tmp' => true];
        foreach (array_diff(scandir($privateRoot) ?: [], ['.', '..']) as $item) {
            if (isset($skipPrivate[$item])) {
                continue;
            }
            $items[] = '_bonumark_stream/' . $item;
        }
    }

    $items = array_values(array_unique($items));
    sort($items);
    return $items;
}

function bms_upgrade_runtime_cache_available(): bool
{
    if (!function_exists('opcache_invalidate')) {
        return false;
    }

    $enabled = ini_get('opcache.enable');
    return $enabled !== false && !in_array(strtolower(trim((string)$enabled)), ['', '0', 'off', 'false', 'no'], true);
}

function bms_upgrade_invalidate_php_runtime_file(string $path): bool
{
    if (!bms_upgrade_runtime_cache_available() || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
        return false;
    }

    clearstatcache(true, $path);
    try {
        return @opcache_invalidate($path, true);
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-opcache-invalidate', $e);
        return false;
    }
}

function bms_upgrade_reset_php_runtime_cache(): bool
{
    if (!function_exists('opcache_reset')) {
        return false;
    }

    $enabled = ini_get('opcache.enable');
    if ($enabled === false || in_array(strtolower(trim((string)$enabled)), ['', '0', 'off', 'false', 'no'], true)) {
        return false;
    }

    try {
        return @opcache_reset();
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-opcache-reset', $e);
        return false;
    }
}

/**
 * Have PHP drop the code it keeps compiled, once an upgrade's files are in
 * place, so that the next request runs them. Returns for how many seconds it
 * can go on running the old code, which is 0 unless the host lets no site
 * tell it (opcache.restrict_api or disable_functions). Then it looks whether
 * a file has changed every opcache.revalidate_freq seconds, or never, until it
 * is restarted, where opcache.validate_timestamps is off: -1.
 */
function bms_upgrade_drop_compiled_code(): int
{
    $on = static fn(string $setting): bool => !in_array(strtolower(trim((string)ini_get($setting))), ['', '0', 'off', 'false', 'no'], true);
    if (bms_upgrade_reset_php_runtime_cache() || !$on('opcache.enable') || bms_upgrade_invalidate_php_runtime_file(__FILE__)) {
        return 0;
    }
    return $on('opcache.validate_timestamps') ? max(0, (int)ini_get('opcache.revalidate_freq')) : -1;
}

/**
 * What Upgrade says about PHP going on with the old code for $seconds, as
 * bms_upgrade_drop_compiled_code() returned it, or '' when that is over by
 * the time the owner reads it.
 */
function bms_upgrade_old_code_text(int $seconds): string
{
    if ($seconds >= 0 && $seconds <= 10) {
        return '';
    }
    if ($seconds < 0) {
        return ' PHP on this server still runs the code from before, because it keeps it in memory and lets no site tell it to read the files again. Restart PHP now, in your hosting control panel or by asking your host. Until then, the site runs old code on the new version\'s files.';
    }
    $minutes = (int)ceil($seconds / 60);
    return ' PHP on this server can run the code from before for up to ' . ($seconds < 60 ? $seconds . ' seconds' : $minutes . ' minute' . ($minutes === 1 ? '' : 's')) . ', because it keeps it in memory, looks for changed files only that often, and lets no site tell it to look now. Until then, the site can run old code on the new version\'s files. To end that sooner, restart PHP in your hosting control panel, or ask your host.';
}

/** A file or folder named for the owner by its place in the site, never by the server folders around it. */
function bms_upgrade_label(string $path): string
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    foreach ([dirname(bms_root_path()), bms_public_path()] as $root) {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if ($root !== '' && str_starts_with($path, $root . '/')) {
            return substr($path, strlen($root) + 1);
        }
    }
    return basename($path);
}

/** Who owns $path and what they and others may do with it, or null when it isn't there. */
function bms_upgrade_rights(string $path): ?array
{
    clearstatcache(true, $path);
    $stat = @stat($path);
    return $stat === false ? null : ['mode' => $stat['mode'] & 07777, 'owner' => $stat['uid'], 'group' => $stat['gid']];
}

/**
 * Give $path these rights, as far as this account may: only root gives a file
 * to another owner, and other accounts only a group they are in.
 */
function bms_upgrade_give_rights(string $path, array $rights): void
{
    $now = bms_upgrade_rights($path);
    if ($now === null) {
        return;
    }
    if ($now['group'] !== $rights['group']) {
        @chgrp($path, $rights['group']);
    }
    if ($now['owner'] !== $rights['owner'] && function_exists('posix_geteuid') && posix_geteuid() === 0) {
        @chown($path, $rights['owner']);
    }
    @chmod($path, $rights['mode']);
}

/**
 * The rights most of $neighbours have, or null without any.
 *
 * @param list<string> $neighbours
 */
function bms_upgrade_usual_rights(array $neighbours): ?array
{
    $seen = [];
    foreach ($neighbours as $path) {
        $rights = bms_upgrade_rights($path);
        if ($rights !== null) {
            $key = implode(' ', $rights);
            $seen[$key] = ['rights' => $rights, 'count' => ($seen[$key]['count'] ?? 0) + 1];
        }
    }
    usort($seen, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
    return $seen[0]['rights'] ?? null;
}

/**
 * The rights of a file that is new in $path's folder, whatever the umask:
 * those most of the release's files beside it have, or what the folder's own
 * rights come to for a file, 0644 in a folder at 0755.
 */
function bms_upgrade_new_file_rights(string $path): array
{
    $folder = dirname($path);
    $neighbours = [];
    foreach (@scandir($folder) ?: [] as $name) {
        $neighbour = $folder . '/' . $name;
        if (!str_starts_with($name, '.bms-') && bms_release_software_path(bms_upgrade_label($neighbour)) && is_file($neighbour) && !is_link($neighbour)) {
            $neighbours[] = $neighbour;
        }
    }
    $rights = bms_upgrade_usual_rights($neighbours) ?? bms_upgrade_rights($folder) ?? ['mode' => 0755, 'owner' => -1, 'group' => -1];
    $rights['mode'] = ($rights['mode'] & 0666) | 0600;
    return $rights;
}

/**
 * Create a folder and those above it that are missing. Each gets the rights
 * most of the release's folders beside it have, or its parent's.
 */
function bms_upgrade_make_folder(string $folder): void
{
    clearstatcache(true, $folder);
    if (is_dir($folder)) {
        return;
    }
    $parent = dirname($folder);
    if ($parent !== $folder) {
        bms_upgrade_make_folder($parent);
    }
    $neighbours = [];
    foreach (@scandir($parent) ?: [] as $name) {
        $neighbour = $parent . '/' . $name;
        if ($name !== '.' && $name !== '..' && bms_release_software_path(bms_upgrade_label($folder) . '/') && bms_release_software_path(bms_upgrade_label($neighbour) . '/') && is_dir($neighbour) && !is_link($neighbour)) {
            $neighbours[] = $neighbour;
        }
    }
    $rights = bms_upgrade_usual_rights($neighbours) ?? bms_upgrade_rights($parent);
    if (!@mkdir($folder, 0755) && !is_dir($folder)) {
        throw new RuntimeException('Could not create the folder ' . bms_upgrade_label($folder) . '.');
    }
    if ($rights !== null) {
        bms_upgrade_give_rights($folder, $rights);
    }
}

/**
 * Copy $source beside $destination, under a name of its own, with the rights
 * of the file it is to replace, and check that every byte arrived. Returns
 * the copy's path, for bms_upgrade_put_in_place(). Where this account can
 * write the file but not its folder, there is no copy, and $source itself
 * is returned.
 */
function bms_upgrade_stage_file(string $source, string $destination, string $token): string
{
    $folder = dirname($destination);
    bms_upgrade_make_folder($folder);
    clearstatcache(true, $destination);
    if (!is_writable($folder) && is_file($destination) && is_writable($destination)) {
        return $source;
    }
    $rights = bms_upgrade_rights($destination) ?? bms_upgrade_new_file_rights($destination);
    $staged = $folder . '/' . BMS_UPGRADE_STAGED_PREFIX . $token . '-' . basename($destination);
    if (!@copy($source, $staged) || @hash_file('sha256', $staged) !== @hash_file('sha256', $source)) {
        @unlink($staged);
        throw new RuntimeException('Could not write a new copy of ' . bms_upgrade_label($destination) . '.');
    }
    bms_upgrade_give_rights($staged, $rights);
    return $staged;
}

/** Rename a file bms_upgrade_stage_file() copied to the place it is for: there it is the old file, or the new one, whole. */
function bms_upgrade_put_in_place(string $staged, string $destination): void
{
    $beside = str_starts_with(basename($staged), BMS_UPGRADE_STAGED_PREFIX) && dirname($staged) === dirname($destination);
    if (!($beside ? @rename($staged, $destination) : @copy($staged, $destination))) {
        throw new RuntimeException('Could not replace ' . bms_upgrade_label($destination) . '.');
    }
    clearstatcache(true, $destination);
    bms_upgrade_invalidate_php_runtime_file($destination);
}

/** Replace, or add, one file of the site with a copy of $source. */
function bms_upgrade_replace_file(string $source, string $destination): void
{
    $staged = bms_upgrade_stage_file($source, $destination, bin2hex(random_bytes(8)));
    try {
        bms_upgrade_put_in_place($staged, $destination);
    } catch (Throwable $e) {
        if ($staged !== $source) {
            @unlink($staged);
        }
        throw $e;
    }
}

/** Write $contents to the file at $path, and say whether all of it is there. */
function bms_upgrade_put_bytes(string $path, string $contents): bool
{
    return @file_put_contents($path, $contents) === strlen($contents);
}

/** Write $contents to $path in one step: whatever is there stays whole until it is replaced. */
function bms_upgrade_write_file(string $path, string $contents, ?array $rights = null): void
{
    bms_upgrade_make_folder(dirname($path));
    $rights ??= bms_upgrade_rights($path) ?? bms_upgrade_new_file_rights($path);
    $temporary = @tempnam(dirname($path), '.bms-');
    // tempnam() makes the file in the system's temporary folder when it
    // cannot make it beside $path. Such a file is not used.
    if ($temporary === false || realpath(dirname($temporary)) !== realpath(dirname($path))
        || !bms_upgrade_put_bytes($temporary, $contents)) {
        if ($temporary !== false) {
            @unlink($temporary);
        }
        throw new RuntimeException('Could not write ' . bms_upgrade_label($path) . '. Check that its folder is writable and the server has free space.');
    }
    bms_upgrade_give_rights($temporary, $rights);
    if (is_dir($path) || !@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('Could not write ' . bms_upgrade_label($path) . '. Check that its folder is writable and the server has free space.');
    }
    clearstatcache(true, $path);
}

/**
 * Copy a file, or a folder and what is in it, into the private backup, but
 * for the files $leaveOut has as keys, by their whole paths. A folder is made
 * for the files in it.
 *
 * With $shipped, the files releases ship as keys, by their whole paths, a
 * symbolic link is not followed: one that stands for a folder gives the
 * shipped files in it, each by its name, and nothing for a folder no release
 * ships, so what else it leads to, the site itself included, is left alone.
 *
 * @param array<string,true> $leaveOut
 * @param ?array<string,true> $shipped
 */
function bms_upgrade_copy_recursive(string $source, string $destination, array $leaveOut = [], ?array $shipped = null): void
{
    if (isset($leaveOut[$source])) {
        return;
    }
    if ($shipped !== null && is_link($source) && is_dir($source)) {
        foreach ($shipped as $file => $_) {
            if (str_starts_with((string)$file, $source . '/') && is_file((string)$file)) {
                bms_upgrade_copy_recursive((string)$file, $destination . substr((string)$file, strlen($source)));
            }
        }
        return;
    }
    if (is_file($source)) {
        bms_upgrade_make_folder(dirname($destination));
        if (!@copy($source, $destination)) {
            throw new RuntimeException('Could not copy a file to ' . bms_upgrade_label($destination) . '.');
        }
        return;
    }
    if (!is_dir($source)) {
        return;
    }
    foreach (array_diff(@scandir($source) ?: [], ['.', '..']) as $item) {
        // What an upgrade that was stopped left beside the files is no software.
        if (preg_match('/^' . preg_quote(BMS_UPGRADE_STAGED_PREFIX, '/') . '[a-f0-9]{16}-/', (string)$item) !== 1) {
            bms_upgrade_copy_recursive($source . '/' . $item, $destination . '/' . $item, $leaveOut, $shipped);
        }
    }
}

/**
 * The files in the software folders that no release shipped, and that the new
 * package, whose files are $package, doesn't bring either: an upgrade doesn't
 * touch them, so its backup leaves them out. Symbolic links to files are among
 * them, those in a custom theme too. None when the installed release's
 * manifest, whose files are $installed, can't be read.
 *
 * @param array<string,mixed> $installed
 * @param array<string,mixed> $package
 * @return list<string>
 */
function bms_upgrade_own_files(string $publicRoot, array $installed, array $package = []): array
{
    if ($installed === []) {
        return [];
    }
    $shipped = $installed + $package + array_fill_keys(bms_release_retired_files(), '');
    $own = bms_release_other_files($publicRoot, $installed + $package)['other'];
    foreach (bms_release_software_folders() as $folder) {
        $path = $publicRoot . '/' . rtrim($folder, '/');
        if (!is_dir($path) || is_link($path)) {
            continue;
        }
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($items as $item) {
            $relative = substr(str_replace('\\', '/', $item->getPathname()), strlen($publicRoot) + 1);
            if ($item->isLink() && is_file($item->getPathname()) && !isset($shipped[$relative])) {
                $own[] = $relative;
            }
        }
    }
    sort($own);
    return $own;
}

/**
 * Back up the software in $items, without the files in $leaveOut, and
 * config.php. Through a symbolic link to a folder, only the files $shipped
 * names, those releases ship, are backed up.
 *
 * @param list<string> $items
 * @param list<string> $leaveOut
 * @param list<string> $shipped
 */
function bms_upgrade_backup_existing(array $items, string $backupRoot, string $publicRoot, array $leaveOut = [], array $shipped = []): void
{
    $paths = static fn(array $files): array => array_fill_keys(array_map(static fn(string $relative): string => $publicRoot . '/' . $relative, $files), true);
    $leaveOut = $paths($leaveOut);
    $shipped = $paths($shipped);
    // Public media and upload directories are owner data preserved in place.
    // The release package contains media/.gitkeep, but that must not cause a
    // full media library copy inside every private upgrade backup.
    $preservedRuntimeItems = ['media' => true, 'uploads' => true];

    foreach ($items as $item) {
        if (isset($preservedRuntimeItems[$item])) {
            continue;
        }
        $source = $publicRoot . '/' . $item;
        if (!file_exists($source)) {
            continue;
        }
        bms_upgrade_copy_recursive($source, $backupRoot . '/' . $item, $leaveOut, $shipped);
    }

    $config = $publicRoot . '/_bonumark_stream/config.php';
    if (is_file($config)) {
        bms_upgrade_backup_config($config, $backupRoot . '/_bonumark_stream/config.php');
    }
}

/**
 * Copy config.php into an upgrade backup. The copy gets the live file's mode
 * within 0640, the mode the installer gives config.php: only accounts that
 * may read both the live file and a file at 0640 may read the copy. A live
 * file at 0600 gives a copy at 0600, one at 0640 or 0644 a copy at 0640.
 * The copy is written as the installer writes config.php: into a new file in
 * the same folder, made at 0600 (tempnam()), which gets that mode once
 * written and is then renamed into place.
 * So no file that holds the copy, or will, is ever readable by more
 * accounts than that mode allows. A file system that keeps no modes leaves
 * the copy as it makes it.
 */
function bms_upgrade_backup_config(string $source, string $destination): void
{
    $mode = bms_upgrade_backup_config_mode($source);
    $contents = @file_get_contents($source);
    if ($contents === false) {
        throw new RuntimeException('Could not copy a file to ' . bms_upgrade_label($destination) . '.');
    }
    $rights = bms_upgrade_rights($source) ?? bms_upgrade_new_file_rights($destination);
    bms_upgrade_write_file($destination, $contents, ['mode' => $mode] + $rights);
}

/**
 * The mode of an upgrade backup's copy of the config.php at $source: its
 * permissions that 0640 also gives, so the copy is never readable by more
 * accounts than the live file, nor by accounts outside its owner and group.
 * 0640 when the live file's mode cannot be read.
 */
function bms_upgrade_backup_config_mode(string $source): int
{
    clearstatcache(true, $source);
    $permissions = @fileperms($source);
    return $permissions === false ? 0640 : ($permissions & 0640);
}

/**
 * Put back what an attempt changed: each file of $files as the backup holds
 * it, and none where the backup has none, since the upgrade added it; and
 * each file the upgrade removed. A file that can't be put back doesn't stop
 * the others.
 *
 * @param list<string> $files
 * @return array{restored:int, removed_new:int, restored_obsolete:int, failed:list<string>}
 */
function bms_upgrade_put_back(array $files, array $removed, string $backupRoot, string $publicRoot): array
{
    $result = ['restored' => 0, 'removed_new' => 0, 'restored_obsolete' => 0, 'failed' => []];
    foreach ($files as $relative) {
        $path = $publicRoot . '/' . $relative;
        $backup = $backupRoot . '/' . $relative;
        clearstatcache(true, $path);
        try {
            if (is_file($backup)) {
                if (!is_file($path) || @hash_file('sha256', $path) !== @hash_file('sha256', $backup)) {
                    bms_upgrade_replace_file($backup, $path);
                    $result['restored']++;
                }
            } elseif (is_file($path)) {
                if (!@unlink($path)) {
                    throw new RuntimeException('Could not remove ' . $relative . '.');
                }
                bms_upgrade_remove_empty_folders($publicRoot, $relative);
                $result['removed_new']++;
            }
        } catch (Throwable $e) {
            bms_log_admin_exception('upgrade-rollback', $e);
            $result['failed'][] = $relative;
        }
    }
    foreach ($removed as $relative) {
        try {
            if (!is_file($publicRoot . '/' . $relative)) {
                bms_upgrade_replace_file($backupRoot . '/_removed-software/' . $relative, $publicRoot . '/' . $relative);
                $result['restored_obsolete']++;
            }
        } catch (Throwable $e) {
            bms_log_admin_exception('upgrade-rollback', $e);
            $result['failed'][] = $relative;
        }
    }
    return $result;
}

/**
 * The copies an attempt made beside the site's files and has not put in place,
 * as the copy's path => the path of the file it is for: those of $token, or
 * of every attempt. A file whose name only begins like one's is not one. A
 * folder that is a symbolic link isn't gone through, since more of the owner's
 * can be behind it: of such a one, the folders are looked in that hold files
 * of the release here, or of the one on its way.
 *
 * @return array<string,string>
 */
function bms_upgrade_waiting_copies(string $publicRoot, string $token = ''): array
{
    $pattern = '/^' . preg_quote(BMS_UPGRADE_STAGED_PREFIX, '/') . ($token !== '' ? preg_quote($token, '/') : '[a-f0-9]{16}') . '-(.+)$/';
    $folders = [$publicRoot, $publicRoot . '/_bonumark_stream'];
    foreach (bms_release_software_folders() as $folder) {
        $path = $publicRoot . '/' . rtrim($folder, '/');
        if (!is_dir($path) || is_link($path)) {
            continue;
        }
        $folders[] = $path;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD) as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $folders[] = $item->getPathname();
            }
        }
    }
    $private = $publicRoot . '/_bonumark_stream';
    foreach (array_filter(@scandir($private) ?: [], static fn(string $name): bool => str_ends_with($name, 'RELEASE-MANIFEST.json')) as $name) {
        foreach (array_keys(bms_release_manifest_files($private . '/' . $name)) as $relative) {
            $folders[] = rtrim($publicRoot . '/' . dirname((string)$relative), '/.');
        }
    }
    $copies = [];
    foreach (array_unique($folders) as $folder) {
        foreach (@scandir($folder) ?: [] as $name) {
            if (preg_match($pattern, $name, $match) === 1 && is_file($folder . '/' . $name) && !is_link($folder . '/' . $name)) {
                $copies[$folder . '/' . $name] = $folder . '/' . $match[1];
            }
        }
    }
    return $copies;
}

/**
 * Remove every copy that waits beside the site's files. No other process runs
 * an upgrade: the caller holds the lock.
 */
function bms_upgrade_remove_staged(string $publicRoot): void
{
    foreach (bms_upgrade_waiting_copies($publicRoot) as $copy => $path) {
        if (@unlink($copy)) {
            // A folder the attempt added holds nothing else.
            bms_upgrade_remove_empty_folders($publicRoot, bms_upgrade_label($path));
        }
    }
}

function bms_upgrade_remove_temp(string $path): void
{
    if (is_dir($path)) {
        bms_upgrade_remove_backup_folder($path);
    }
}

/*
 * What an upgrade needs before it starts: free disk space, and an account
 * that may change what it changes.
 */

/**
 * The bytes of free disk space an upgrade needs, given the package's ZIP and
 * whether the software is still to be backed up: the unpacked package, the
 * backup, and 2 MB for the copy it is making and what the site writes
 * meanwhile. The unpacked files go as their copies are made beside the
 * site's files, so those take no more.
 */
function bms_upgrade_space_needed(ZipArchive $zip, bool $withBackup): int
{
    $bytes = 2 * 1024 * 1024 + bms_zip_extracted_bytes($zip);
    if ($withBackup) {
        $publicRoot = rtrim(bms_public_path(), '/\\');
        $own = array_fill_keys(bms_upgrade_own_files($publicRoot, bms_release_manifest_files(bms_root_path('RELEASE-MANIFEST.json'))), true);
        foreach (array_merge(bms_release_software_folders(), ['', '_bonumark_stream/']) as $folder) {
            $path = rtrim($publicRoot . '/' . $folder, '/');
            foreach (in_array($folder, ['', '_bonumark_stream/'], true) ? array_filter(@scandir($path) ?: [], static fn(string $name): bool => is_file($path . '/' . $name)) : bms_upgrade_files_below($path) as $file) {
                $bytes += isset($own[$folder . $file]) ? 0 : (int)(ceil((int)@filesize($path . '/' . $file) / 4096) * 4096);
            }
        }
    }
    return $bytes;
}

/** Whether another file of 64 KB can be written beside the marker: false on a full disk, or once a hosting account's own limit is reached. */
function bms_upgrade_has_room(): bool
{
    $folder = dirname(bms_upgrade_marker_path());
    $path = @tempnam($folder, '.bms-');
    if ($path === false || realpath(dirname($path)) !== realpath($folder)) {
        // That is for another reason.
        if ($path !== false) {
            @unlink($path);
        }
        return true;
    }
    $has = bms_upgrade_put_bytes($path, str_repeat("\0", 65536));
    @unlink($path);
    return $has;
}

/** Free disk space where the site keeps its private files, or null where PHP can't tell. A hosting account's quota is not in it. */
function bms_upgrade_free_space(): ?int
{
    $free = function_exists('disk_free_space') ? @disk_free_space(bms_root_path()) : false;
    return is_float($free) ? (int)$free : null;
}

/** Refuse an upgrade that would run out of disk space, before anything is unpacked. */
function bms_upgrade_require_space(int $needed): void
{
    $free = bms_upgrade_free_space();
    if ($free !== null && $free < $needed) {
        throw new RuntimeException('There is too little free disk space for this upgrade. It needs about ' . bms_upgrade_megabytes($needed) . ', and the server has ' . bms_upgrade_megabytes($free) . '. Free some space, then try again. Nothing was changed.');
    }
}

function bms_upgrade_megabytes(int $bytes): string
{
    return max(0, (int)round($bytes / 1048576)) . ' MB';
}

/**
 * Whether this process can do everything an upgrade does, and what is in its
 * way: files and folders of the software it may not replace, the private
 * folders the upgrade writes to, and the migration lock. It only looks.
 *
 * @param list<string> $relativePaths the files the upgrade replaces, adds or removes
 * @return array{status:string,available:bool,checked:int,blocked:list<array{relative_path:string,reason:string}>}
 */
function bms_upgrade_capability(array $relativePaths): array
{
    $blocked = [];
    foreach (['_bonumark_stream/tmp/upgrades', '_bonumark_stream/backups/upgrades', '_bonumark_stream/data'] as $relative) {
        $folder = bms_root_path(substr($relative, strlen('_bonumark_stream/')));
        clearstatcache(true, $folder);
        while (!file_exists($folder) && dirname($folder) !== $folder) {
            $folder = dirname($folder);
        }
        if (!is_dir($folder) || !is_writable($folder)) {
            $blocked[] = ['relative_path' => bms_upgrade_label($folder), 'reason' => 'The upgrade writes to ' . $relative . ', and this account cannot write there.'];
        }
    }
    $lock = bms_root_path('tmp/migration.lock');
    clearstatcache(true, $lock);
    if (file_exists($lock)) {
        // A release before this file was new opens the lock only for writing.
        $opens = function_exists('bms_open_migration_lock') ? is_writable($lock) || is_readable($lock) : is_writable($lock);
        if (!$opens) {
            $blocked[] = ['relative_path' => bms_upgrade_label($lock), 'reason' => 'Another account made this lock file, and this one cannot open it. Delete it while no upgrade runs.'];
        }
    } elseif (is_dir(dirname($lock)) && !is_writable(dirname($lock))) {
        $blocked[] = ['relative_path' => bms_upgrade_label(dirname($lock)), 'reason' => 'The upgrade makes its lock file here, and this account cannot write there.'];
    }

    $publicRoot = bms_public_path();
    $paths = array_values(array_filter($relativePaths, 'bms_release_software_path'));
    foreach ($paths as $relative) {
        // A folder in a file's place, or a file in a folder's.
        for ($folder = dirname($publicRoot . '/' . $relative); !file_exists($folder) && dirname($folder) !== $folder;) {
            $folder = dirname($folder);
        }
        if (!is_dir($folder)) {
            $blocked[] = ['relative_path' => bms_upgrade_label($folder), 'reason' => 'The release has a folder where the site has a file.'];
        } elseif (is_dir($publicRoot . '/' . $relative)) {
            $blocked[] = ['relative_path' => $relative, 'reason' => 'The release has a file where the site has a folder.'];
        } elseif (!function_exists('bms_automatic_upgrade_capability')
            && (is_link($publicRoot . '/' . $relative) || !is_writable($folder) || (is_file($publicRoot . '/' . $relative) && !is_writable($publicRoot . '/' . $relative)))) {
            $blocked[] = ['relative_path' => $relative, 'reason' => 'This account cannot replace this file.'];
        }
    }
    if (function_exists('bms_automatic_upgrade_capability')) {
        $blocked = array_merge($blocked, bms_automatic_upgrade_capability($paths)['blocked']);
    }
    // Each path once, with the first reason found.
    $blocked = array_reverse(array_values(array_column(array_reverse($blocked), null, 'relative_path')));
    return ['status' => $blocked === [] ? 'available' : 'unavailable', 'available' => $blocked === [], 'checked' => count($paths), 'blocked' => $blocked];
}

/** The files an upgrade with this package replaces, adds or removes: the package's and the installed release's. */
function bms_upgrade_paths_touched(string $packageRoot): array
{
    return array_values(array_unique(array_merge(
        array_keys(bms_upgrade_package_software($packageRoot)),
        array_filter(array_keys(bms_release_manifest_files(bms_root_path('RELEASE-MANIFEST.json'))), 'bms_release_software_path')
    )));
}


/** The package's SQL migrations, then its PHP steps, that the ledger does not record. */
function bms_upgrade_pending_migrations_from_package(string $packageRoot): array
{
    $packageMigrations = [];
    foreach (['migrations/*.php', 'migrations/php/*.php'] as $pattern) {
        $names = array_map(fn($file) => basename($file, '.php'), glob($packageRoot . '/_bonumark_stream/' . $pattern) ?: []);
        sort($names);
        $packageMigrations = array_merge($packageMigrations, $names);
    }

    $done = [];
    try {
        if (function_exists('bms_has_database_config') && bms_has_database_config()) {
            $table = bms_table_prefix() . 'migrations';
            $stmt = bms_db()->query('SELECT migration FROM `' . $table . '`');
            foreach ($stmt->fetchAll() as $row) {
                $done[(string)$row['migration']] = true;
            }
        }
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-pending-migrations', $e);
        return ['Could not check pending migrations safely.'];
    }

    return array_values(array_filter($packageMigrations, fn($migration) => !isset($done[$migration])));
}


function bms_upgrade_assert_supported_current_version(string $currentVersion): void
{
    if ($currentVersion !== 'unknown' && version_compare($currentVersion, '0.5.0', '<')) {
        throw new RuntimeException('Bonumark Stream supports software upgrades from v0.5.0 and newer only. Upgrade an older site with the manual deployment, which installs every file: docs/server/MANUAL-DEPLOYMENT.md.');
    }
}

/**
 * Inspect and validate a release ZIP without changing the installed software.
 *
 * This is used by the owner-run CLI workflow. The package is extracted into a
 * temporary directory outside the live application tree, validated against its
 * release manifest, then removed before returning the plan.
 *
 * @return array<string,mixed>
 */
function bms_upgrade_inspect_package(string $zipPath): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP ZipArchive extension is required for ZIP-based upgrades.');
    }
    if (!is_file($zipPath) || !is_readable($zipPath)) {
        throw new RuntimeException('The upgrade ZIP is missing or could not be read. Upload the package again.');
    }

    $currentVersion = bms_version();
    bms_upgrade_assert_supported_current_version($currentVersion);
    $token = bin2hex(random_bytes(12));
    $base = rtrim((string)sys_get_temp_dir(), '/\\');
    if ($base === '' || !is_dir($base) || !is_writable($base)) {
        throw new RuntimeException('The system temporary directory is not writable by the current CLI user.');
    }
    $extractRoot = $base . '/bonumark-upgrade-precheck-' . $token;
    if (!mkdir($extractRoot, 0700, true)) {
        throw new RuntimeException('Could not create the temporary upgrade precheck directory.');
    }

    $zip = new ZipArchive();
    $opened = $zip->open($zipPath);
    if ($opened !== true) {
        bms_upgrade_remove_temp($extractRoot);
        throw new RuntimeException('Could not open the upgrade ZIP package.');
    }

    // A package the checks refuse, from its first entry on, leaves no
    // precheck folder behind. The ZIP itself is the owner's and stays.
    try {
        try {
            bms_upgrade_refuse_repository_zip($zip);
            $spaceNeeded = bms_upgrade_space_needed($zip, true);
            bms_upgrade_safe_extract($zip, $extractRoot);
        } finally {
            $zip->close();
        }

        $packageRoot = bms_upgrade_find_package_root($extractRoot);
        $packageVersion = bms_upgrade_package_version($packageRoot);
        bms_upgrade_verify_manifest($packageRoot);
        $manifestFiles = bms_upgrade_manifest_file_set($packageRoot);
        $zipSha256 = hash_file('sha256', $zipPath) ?: '';
        $recoveryPackage = bms_upgrade_recovery_package_status($packageVersion, $zipSha256);
        $recoveryResume = $recoveryPackage !== 'none';
        if ($currentVersion !== 'unknown' && version_compare($packageVersion, $currentVersion, '<=') && !$recoveryResume) {
            throw new RuntimeException('This package is not newer than the installed version. Installed: ' . $currentVersion . '. Package: ' . $packageVersion . '.');
        }

        $packageMeta = is_file($packageRoot . '/_bonumark_stream/PACKAGE.json')
            ? json_decode((string)file_get_contents($packageRoot . '/_bonumark_stream/PACKAGE.json'), true)
            : [];
        $releaseNotes = is_array($packageMeta)
            ? trim((string)($packageMeta['release_name'] ?? $packageMeta['description'] ?? ''))
            : '';

        $deploymentCapability = bms_upgrade_capability(bms_upgrade_paths_touched($packageRoot));
        $pendingMigrations = bms_upgrade_pending_migrations_from_package($packageRoot);
        if ($pendingMigrations === ['Could not check pending migrations safely.']) {
            throw new RuntimeException('Could not check pending database migrations safely.');
        }

        $software = array_keys(bms_upgrade_package_software($packageRoot));
        $newFiles = count(array_filter($software, static fn(string $relative): bool => !is_file(bms_public_path($relative))));

        return [
            'current_version' => $currentVersion,
            'package_version' => $packageVersion,
            'release_notes' => $releaseNotes,
            'manifest_file_count' => count($manifestFiles),
            'managed_file_count' => count($software),
            'new_file_count' => $newFiles,
            'pending_migrations' => $pendingMigrations,
            'deployment_capability' => $deploymentCapability,
            'space_needed' => $spaceNeeded,
            'space_free' => bms_upgrade_free_space(),
            'recovery_resume' => $recoveryResume,
            'recovery_package' => $recoveryResume ? $recoveryPackage : '',
            'recovery_package_sha256' => $recoveryResume ? bms_upgrade_recovery_recorded_sha256(bms_upgrade_recovery_state_current()) : '',
            'zip_sha256' => $zipSha256,
        ];
    } finally {
        bms_upgrade_remove_temp($extractRoot);
    }
}

function bms_upgrade_precheck_package(string $uploadedPath, string $uploadedName): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP ZipArchive extension is not available on this server. Ask the host to enable it before using admin ZIP upgrades.');
    }

    $currentVersion = bms_version();
    bms_upgrade_assert_supported_current_version($currentVersion);
    $token = bin2hex(random_bytes(16));
    $pendingDir = bms_root_path('tmp/upgrades/pending');
    $extractRoot = bms_root_path('tmp/upgrades/precheck-' . $token);
    bms_upgrade_make_folder($pendingDir);
    bms_upgrade_make_folder($extractRoot);

    $pendingZip = $pendingDir . '/' . $token . '.zip';
    $copied = is_uploaded_file($uploadedPath) ? move_uploaded_file($uploadedPath, $pendingZip) : copy($uploadedPath, $pendingZip);
    if (!$copied) {
        bms_upgrade_remove_temp($extractRoot);
        throw new RuntimeException('Could not store the uploaded upgrade package for checking.');
    }

    $zip = new ZipArchive();
    $opened = $zip->open($pendingZip);
    if ($opened !== true) {
        @unlink($pendingZip);
        bms_upgrade_remove_temp($extractRoot);
        throw new RuntimeException('Could not open the uploaded ZIP package.');
    }

    // A package the checks refuse, from its first entry on, leaves neither
    // the uploaded ZIP in pending/ nor the precheck folder behind.
    try {
        try {
            bms_upgrade_refuse_repository_zip($zip);
            bms_upgrade_require_space(bms_upgrade_space_needed($zip, true));
            bms_upgrade_safe_extract($zip, $extractRoot);
        } finally {
            $zip->close();
        }

        $packageRoot = bms_upgrade_find_package_root($extractRoot);
        $packageVersion = bms_upgrade_package_version($packageRoot);
        bms_upgrade_verify_manifest($packageRoot);
        $packageMeta = is_file($packageRoot . '/_bonumark_stream/PACKAGE.json') ? json_decode((string)file_get_contents($packageRoot . '/_bonumark_stream/PACKAGE.json'), true) : [];
        $releaseNotes = is_array($packageMeta) ? trim((string)($packageMeta['release_name'] ?? $packageMeta['description'] ?? '')) : '';

        $zipSha256 = hash_file('sha256', $pendingZip) ?: '';
        $recoveryPackage = bms_upgrade_recovery_package_status($packageVersion, $zipSha256);
        $recoveryResume = $recoveryPackage !== 'none';
        if ($currentVersion !== 'unknown' && version_compare($packageVersion, $currentVersion, '<=') && !$recoveryResume) {
            throw new RuntimeException('This package is not newer than the installed version. Installed: ' . $currentVersion . '. Package: ' . $packageVersion . '.');
        }

        $backupBase = bms_root_path('backups/upgrades');
        try {
            bms_upgrade_make_folder($backupBase);
        } catch (Throwable $e) {
            bms_log_admin_exception('upgrade', $e);
        }
        $backupReady = is_dir($backupBase) && is_writable($backupBase);
        $automaticUpgrade = bms_upgrade_capability(bms_upgrade_paths_touched($packageRoot));
        $pendingMigrations = bms_upgrade_pending_migrations_from_package($packageRoot);
        $publishedCount = bms_stream_query_count(['statuses' => ['published']]);

        $precheck = [
            'token' => $token,
            'zip_path' => $pendingZip,
            'uploaded_name' => basename($uploadedName),
            'current_version' => $currentVersion,
            'package_version' => $packageVersion,
            'backup_ready' => $backupReady,
            'automatic_upgrade' => $automaticUpgrade,
            'pending_migrations' => $pendingMigrations,
            'published_count' => $publishedCount,
            'release_notes' => $releaseNotes,
            'recovery_resume' => $recoveryResume,
            'recovery_package' => $recoveryResume ? $recoveryPackage : '',
            'recovery_package_sha256' => $recoveryResume ? bms_upgrade_recovery_recorded_sha256(bms_upgrade_recovery_state_current()) : '',
            'zip_sha256' => $zipSha256,
            'checked_at' => gmdate('c'),
        ];
        $_SESSION['pending_upgrade'] = $precheck;
        return $precheck;
    } catch (Throwable $e) {
        @unlink($pendingZip);
        throw $e;
    } finally {
        bms_upgrade_remove_temp($extractRoot);
    }
}

function bms_upgrade_clear_pending(): void
{
    $pending = $_SESSION['pending_upgrade'] ?? null;
    if (is_array($pending) && !empty($pending['zip_path']) && is_file((string)$pending['zip_path'])) {
        @unlink((string)$pending['zip_path']);
    }
    unset($_SESSION['pending_upgrade']);
}

/**
 * Install a release ZIP, as the comment at the top of this file says. While
 * an interrupted upgrade waits for recovery, only the exact package it
 * recorded may resume it, unless $options
 * ['acknowledge_different_recovery_package'] carries the owner's explicit
 * acknowledgement of a different package with the same target version.
 */
function bms_upgrade_install(string $zipPath, array $options = []): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP ZipArchive extension is not available on this server. Ask the host to enable it before using admin ZIP upgrades.');
    }

    $currentVersion = bms_version();
    bms_upgrade_assert_supported_current_version($currentVersion);
    bms_upgrade_take_lock();
    try {
        return bms_upgrade_install_package($zipPath, $currentVersion, !empty($options['acknowledge_different_recovery_package']));
    } finally {
        bms_upgrade_release_lock();
    }
}

/** bms_upgrade_install(), once this process holds the lock. */
function bms_upgrade_install_package(string $zipPath, string $currentVersion, bool $acknowledgeDifferentPackage): array
{
    $publicRoot = rtrim(bms_public_path(), '/\\');
    $token = bin2hex(random_bytes(8));
    $tmpRoot = '';
    $backupRoot = '';
    $ownBackup = false;
    $marked = false;
    $staging = false;
    $recovery = bms_upgrade_recovery_state_current();

    // Until the first file is put in place, nothing on the site has changed,
    // and a failure takes away everything this attempt made.
    try {
        // The unpacked package an attempt that was stopped left behind.
        foreach (glob(bms_root_path('tmp/upgrades') . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $left) {
            if (preg_match('/^\d{8}-\d{6}-[a-f0-9]{8}$/', basename($left)) === 1) {
                bms_upgrade_remove_temp($left);
            }
        }

        $tmpRoot = bms_root_path('tmp/upgrades/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)));
        bms_upgrade_make_folder($tmpRoot);

        // The digest of the exact bytes being installed. The marker records
        // it, so a recovery can require the same package.
        $packageSha256 = is_file($zipPath) ? (hash_file('sha256', $zipPath) ?: '') : '';

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Could not open the uploaded ZIP package.');
        }
        // An upgrade that goes on from an interrupted one keeps the backup
        // that one made: the software as it was before either of them.
        $keptBackup = $recovery ? bms_upgrade_whole_backup((string)$recovery['backup_path']) : '';
        try {
            bms_upgrade_refuse_repository_zip($zip);
            $spaceNeeded = bms_upgrade_space_needed($zip, $keptBackup === '');
            bms_upgrade_require_space($spaceNeeded);
            bms_upgrade_safe_extract($zip, $tmpRoot);
        } finally {
            $zip->close();
        }

        $packageRoot = bms_upgrade_find_package_root($tmpRoot);
        $packageVersion = bms_upgrade_package_version($packageRoot);
        bms_upgrade_verify_manifest($packageRoot);
        $recoveryPackage = bms_upgrade_recovery_package_status($packageVersion, $packageSha256);
        $recoveryResume = bms_upgrade_assert_recovery_allows_package($packageVersion, $packageSha256, $acknowledgeDifferentPackage);
        if ($currentVersion !== 'unknown' && version_compare($packageVersion, $currentVersion, '<=') && !$recoveryResume) {
            throw new RuntimeException('This package is not newer than the installed version. Installed: ' . $currentVersion . '. Package: ' . $packageVersion . '.');
        }

        $automaticUpgrade = bms_upgrade_capability(bms_upgrade_paths_touched($packageRoot));
        if (!$automaticUpgrade['available']) {
            throw new RuntimeException('This PHP process cannot safely replace package-managed application files. First blocked path: ' . $automaticUpgrade['blocked'][0]['relative_path'] . '. If this is the web/PHP-FPM process, keep the application tree locked and use php scripts/deploy-update.php as the application owner.');
        }

        $historyNote = $recoveryResume && $recoveryPackage === 'different'
            ? 'recovery resumed with a different package than the one recorded, acknowledged by the owner (SHA-256 ' . $packageSha256 . ')'
            : '';
        $historyFromVersion = $recoveryResume && $recovery['from_version'] !== '' ? $recovery['from_version'] : $currentVersion;

        $software = bms_upgrade_package_software($packageRoot);
        $backupRoot = $keptBackup;
        if ($backupRoot === '') {
            // A folder of its own, never one an earlier backup made in the
            // same second already holds.
            $backupRoot = bms_upgrade_create_backup_folder();
            if ($backupRoot === '') {
                throw new RuntimeException('Could not create upgrade backup directory.');
            }
            $ownBackup = true;
            $softwareItems = bms_upgrade_software_items($packageRoot);
            bms_upgrade_make_backup($softwareItems, $software, $backupRoot, $publicRoot, $historyFromVersion, $packageVersion);
        } else {
            bms_upgrade_add_to_backup($software, $backupRoot, $publicRoot);
        }

        // Which files the installed release shipped is in the backup's
        // manifest: the site's may be the new one's already.
        $installed = bms_release_manifest_files($backupRoot . '/_bonumark_stream/RELEASE-MANIFEST.json');
        $obsolete = bms_upgrade_obsolete_files($publicRoot, $software, $installed);
        foreach ($obsolete as $relative) {
            bms_upgrade_copy_recursive($publicRoot . '/' . $relative, $backupRoot . '/_removed-software/' . $relative);
        }

        // Where the first attempt stopped while it put its files in place, the
        // rest of its copies go there now: the site is one version again while
        // new copies are made.
        $amongFiles = bms_upgrade_recovery_is_among_files($recovery);
        if ($amongFiles && $recovery['step'] === 'placing' && $recovery['token'] !== '') {
            foreach (bms_upgrade_waiting_copies($publicRoot, $recovery['token']) as $copy => $path) {
                bms_upgrade_put_in_place($copy, $path);
            }
        }
        $marker = [
            'status' => 'copy_in_progress',
            'phase' => 'software_copy',
            // A stop while files were put back left a mix: the pages wait on.
            'step' => $amongFiles && $recovery['step'] === 'putting_back' ? 'putting_back' : 'staging',
            'from_version' => $historyFromVersion,
            'to_version' => $packageVersion,
            'backup_path' => $backupRoot,
            'started_at' => $recoveryResume ? $recovery['started_at'] : gmdate('c'),
            'package_sha256' => $packageSha256,
        ];
        $databaseMayHaveChanged = $recoveryResume && !$amongFiles;
        if (!$databaseMayHaveChanged) {
            $marked = true;
            bms_upgrade_write_recovery_marker($marker);
        }
        $staging = true;
        // The copies of an attempt that was stopped may be cut short.
        bms_upgrade_remove_staged($publicRoot);
        $staged = bms_upgrade_stage_software($packageRoot, $publicRoot, $software, $installed, $token);
    } catch (Throwable $e) {
        if ($staging) {
            bms_upgrade_remove_staged($publicRoot);
        }
        if ($tmpRoot !== '') {
            bms_upgrade_remove_temp($tmpRoot);
        }
        if ($ownBackup) {
            bms_upgrade_remove_backup_folder($backupRoot);
        }
        if ($marked) {
            $recovery ? bms_upgrade_write_recovery_marker(['status' => 'recovery_required', 'step' => '', 'token' => ''] + $recovery) : bms_upgrade_clear_recovery_marker();
        }
        if ($backupRoot !== '') {
            bms_log_admin_exception('upgrade-install', $e);
            throw new RuntimeException(bms_upgrade_message_of($e, 'The upgrade could not get its files ready.') . ' The upgrade stopped before it changed any' . ($recovery ? ' more' : '') . ' of the site\'s files. It needs about ' . bms_upgrade_megabytes($spaceNeeded) . ' of free disk space, a hosting account\'s own limit included.');
        }
        throw $e;
    }

    // From here on the site's files change. What the attempt touched is noted
    // before it is touched, so that all of it can be put back.
    $touched = [];
    $removed = [];
    try {
        if (!$databaseMayHaveChanged) {
            bms_upgrade_write_recovery_marker(['step' => 'placing', 'token' => $token] + $marker);
            // Requests that began before the marker finish on the old files.
            usleep(300000);
        }
        $last = [];
        foreach ($staged as $relative => $copy) {
            if (in_array($relative, bms_upgrade_files_placed_last(), true)) {
                $last[$relative] = $copy;
                continue;
            }
            $touched[] = $relative;
            bms_upgrade_put_in_place($copy, $publicRoot . '/' . $relative);
        }
        foreach ($obsolete as $relative) {
            $removed[] = $relative;
            if (!@unlink($publicRoot . '/' . $relative)) {
                throw new RuntimeException('Could not remove obsolete software file: ' . $relative);
            }
            bms_upgrade_remove_empty_folders($publicRoot, $relative);
        }
        foreach (bms_upgrade_files_placed_last() as $relative) {
            if (isset($last[$relative])) {
                $touched[] = $relative;
                bms_upgrade_put_in_place($last[$relative], $publicRoot . '/' . $relative);
            }
        }

        // A host may keep old compiled PHP in OPcache after files on disk are
        // replaced. Each PHP file was invalidated as it was put in place; the
        // shared opcode cache is reset once all are there. The current request
        // continues safely; subsequent requests compile the upgraded files.
        $keepsOldCode = bms_upgrade_drop_compiled_code();
    } catch (Throwable $e) {
        // The unpacked package goes first: putting files back needs room. The
        // marker comes before the copies go: from then on they are no longer
        // the whole set.
        bms_upgrade_remove_temp($tmpRoot);
        bms_log_admin_exception('upgrade-install', $e);
        if (!$databaseMayHaveChanged) {
            try {
                bms_upgrade_write_recovery_marker(['step' => 'putting_back'] + $marker);
            } catch (Throwable $markerError) {
                bms_log_admin_exception('upgrade-recovery-marker', $markerError);
            }
        }
        bms_upgrade_remove_staged($publicRoot);
        if ($databaseMayHaveChanged) {
            throw new RuntimeException('The upgrade stopped while it put its files in place. The files it replaced are the new release\'s, which the database may need already. Upload the same package again and run it: it goes on from there.');
        }
        if ($recoveryResume) {
            // An upgrade that went on from another puts back what both
            // changed. Lines the owner added to .htaccess since stay.
            $edited = bms_upgrade_root_rules_are_edited($publicRoot . '/.htaccess', $installed);
            $touched = array_values(array_diff(array_keys($software), $edited ? ['.htaccess'] : []));
            $removed = bms_upgrade_files_below($backupRoot . '/_removed-software');
        }
        $back = bms_upgrade_put_back($touched, $removed, $backupRoot, $publicRoot);
        bms_upgrade_reset_php_runtime_cache();
        if ($recoveryResume && $keptBackup === '') {
            // This attempt's own backup is of the mix it found.
            bms_upgrade_write_recovery_marker(['status' => 'recovery_required', 'step' => ''] + $marker);
            throw new RuntimeException('The upgrade stopped while it put its files in place, and the backup of the software before it is gone. Upload the same package again and run it: it goes on from there.');
        }
        if ($back['failed'] !== []) {
            bms_upgrade_write_recovery_marker(['status' => 'recovery_required', 'step' => ''] + $marker);
            throw new RuntimeException('Upgrade failed before database migration began, and ' . count($back['failed']) . ' file(s) could not be put back: ' . bms_release_file_list($back['failed']) . '. The site may hold files of both versions. Upload the same package again and run it: it goes on from there. The software as it was is in _bonumark_stream/backups/upgrades/' . basename($backupRoot) . '.');
        }
        bms_upgrade_clear_recovery_marker();
        throw new RuntimeException(
            'Upgrade failed before database migration began. Bonumark Stream restored only the software changed during this attempt: '
            . $back['restored'] . ' previous file(s), '
            . $back['removed_new'] . ' newly copied file(s) removed, and '
            . $back['restored_obsolete'] . ' obsolete file(s) restored. The reason: '
            . bms_upgrade_message_of($e, 'the server\'s PHP error log has it.')
        );
    }
    bms_upgrade_remove_temp($tmpRoot);

    // MySQL and MariaDB commit most schema changes at once, so from here on
    // the new files stay, whatever happens.
    $ran = [];
    try {
        $marker = ['status' => 'migration_in_progress', 'phase' => 'database_migration', 'step' => '', 'started_at' => gmdate('c')] + $marker;
        bms_upgrade_write_recovery_marker($marker);
        // The runner takes the lock itself.
        bms_upgrade_release_lock();
        // The SQL migrations only: this process loaded the code of the
        // version it replaces. The first request or process that runs the
        // new code finishes the PHP steps (bms_finish_migration_steps()).
        $ran = bms_upgrade_run_migrations($historyFromVersion);
        bms_upgrade_record_history($historyFromVersion, $packageVersion, $ran, $removed, $historyNote);
        $result = [
            'from' => $historyFromVersion,
            'to' => $packageVersion,
            'backup' => $backupRoot,
            'migrations' => $ran,
            'removed' => $removed,
            'keeps_old_code' => $keepsOldCode,
        ];
        $result['recorded'] = bms_upgrade_write_waiting_finish($result);
        bms_upgrade_clear_recovery_marker();
        return $result;
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-install', $e);
        try {
            bms_upgrade_write_recovery_marker(['status' => 'recovery_required'] + $marker);
            bms_upgrade_record_recovery_required($historyFromVersion, $packageVersion, $backupRoot);
        } catch (Throwable $recoveryError) {
            bms_log_admin_exception('upgrade-recovery-marker', $recoveryError);
        }
        throw new RuntimeException('Upgrade stopped after the database migration phase began. New software files were kept so they remain compatible with the database. Retry this exact release package using the same upgrade workflow to resume safely. ' . bms_upgrade_database_cause());
    }
}

/**
 * bms_run_migrations() for the SQL migrations. Its runner gives up at once
 * when it can't have the lock, and a page that looks whether an upgrade runs
 * holds it for a moment, so one refusal is tried again, for two seconds.
 */
function bms_upgrade_run_migrations(string $fromVersion): array
{
    for ($try = 0;; $try++) {
        try {
            return bms_run_migrations($fromVersion, false);
        } catch (RuntimeException $e) {
            // An older site's runner throws a plain RuntimeException.
            $locked = get_class($e) === 'BmsMigrationLockedException' || str_starts_with(bms_upgrade_message_of($e, ''), 'Another migration or upgrade appears to be running.');
            if (!$locked || $try === 40) {
                throw $e;
            }
        }
        usleep(50000);
    }
}

/** The files put in place after all others, in this order: what says which version the site runs comes last. */
function bms_upgrade_files_placed_last(): array
{
    return ['_bonumark_stream/PACKAGE.json', '_bonumark_stream/RELEASE-MANIFEST.json', '_bonumark_stream/VERSION', 'VERSION'];
}

/** The message of a failure Bonumark wrote for the owner, or $fallback for any other. */
function bms_upgrade_message_of(Throwable $e, string $fallback): string
{
    return get_class($e) === RuntimeException::class ? $e->getMessage() : $fallback;
}

/**
 * Back up the software into $backupRoot. UPGRADE.txt is written last: a
 * backup that has it is whole.
 */
function bms_upgrade_make_backup(array $softwareItems, array $software, string $backupRoot, string $publicRoot, string $fromVersion, string $toVersion): void
{
    $installed = bms_release_manifest_files($publicRoot . '/_bonumark_stream/RELEASE-MANIFEST.json');
    $ownFiles = bms_upgrade_own_files($publicRoot, $installed, $software);
    bms_upgrade_backup_existing($softwareItems, $backupRoot, $publicRoot, $ownFiles, array_map('strval', array_keys($installed + $software)));
    if ($ownFiles !== []) {
        bms_upgrade_write_file($backupRoot . '/own-files.json', json_encode($ownFiles, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
    }
    bms_upgrade_write_file($backupRoot . '/UPGRADE.txt', "Bonumark Stream upgrade\n" .
        "From: {$fromVersion}\n" .
        "To: {$toVersion}\n" .
        "Date: " . gmdate('c') . "\n" .
        "This folder holds the software as it was before that upgrade. Files the upgrade removed are in _removed-software/ too.\n" .
        "Not in it, since upgrades leave them in place: _bonumark_stream/installed.lock, _bonumark_stream/data/, _bonumark_stream/backups/, _bonumark_stream/tmp/, media/, uploads/, files in the software's folders that no release shipped" . ($ownFiles !== [] ? ', which own-files.json names' : '') . ", and what symbolic links lead to, but for the files releases ship.\n");
}

/**
 * An upgrade that goes on from a stopped one keeps its backup, which left out
 * the owner's own files but for names the package that made it brings. Where
 * this package, whose files are $software, brings the name of another of
 * them, that one is backed up now.
 */
function bms_upgrade_add_to_backup(array $software, string $backupRoot, string $publicRoot): void
{
    $ownFiles = is_file($backupRoot . '/own-files.json') ? json_decode((string)@file_get_contents($backupRoot . '/own-files.json'), true) : null;
    foreach (is_array($ownFiles) ? $ownFiles : [] as $relative) {
        if (is_string($relative) && isset($software[$relative]) && is_file($publicRoot . '/' . $relative) && !file_exists($backupRoot . '/' . $relative)) {
            bms_upgrade_replace_file($publicRoot . '/' . $relative, $backupRoot . '/' . $relative);
        }
    }
}

/** The upgrade backup at $path when it is one, and whole, or ''. */
function bms_upgrade_whole_backup(string $path): string
{
    $backup = $path !== '' ? bms_upgrade_finish_backup_root($path, false) : '';
    return $backup !== '' && is_file($backup . '/UPGRADE.txt') && is_file($backup . '/_bonumark_stream/RELEASE-MANIFEST.json') ? $backup : '';
}

/**
 * Copy each file of the package that differs from the site's beside its
 * place, the files the site doesn't have yet first, and remove it from the
 * unpacked package. Returns the copies, as path => where the copy is, in the
 * order they are to be put in place.
 *
 * The main .htaccess is left out where the site's holds lines of the owner's
 * or the host's: the site goes on with it until the step that finishes the
 * upgrade has brought the new rules and those lines together, so it's never
 * without them.
 *
 * @param array<string,string> $software
 * @param array<string,string> $installed
 * @return array<string,string>
 */
function bms_upgrade_stage_software(string $packageRoot, string $publicRoot, array $software, array $installed, string $token): array
{
    $new = [];
    $changed = [];
    foreach ($software as $relative => $sha256) {
        $path = $publicRoot . '/' . $relative;
        clearstatcache(true, $path);
        if (!is_file($path)) {
            $new[] = $relative;
        } elseif (!hash_equals($sha256, (string)@hash_file('sha256', $path)) && ($relative !== '.htaccess' || !bms_upgrade_root_rules_are_edited($path, $installed))) {
            $changed[] = $relative;
        }
    }
    $staged = [];
    foreach (array_merge($new, $changed) as $relative) {
        $source = $packageRoot . '/' . $relative;
        $staged[$relative] = bms_upgrade_stage_file($source, $publicRoot . '/' . $relative, $token);
        if ($staged[$relative] !== $source) {
            @unlink($source);
        }
    }
    return $staged;
}

/** Whether the main .htaccess at $path is neither the copy the installed release shipped nor another release's. */
function bms_upgrade_root_rules_are_edited(string $path, array $installed): bool
{
    $bytes = (string)@file_get_contents($path);
    return !hash_equals((string)($installed['.htaccess'] ?? ''), hash('sha256', $bytes))
        && !in_array(bms_server_rules_root_status($bytes), ['current', 'earlier'], true);
}

/*
 * What an upgrade that is complete leaves for the step that finishes it, in
 * _bonumark_stream/data/upgrade-finish.json: the new release's code runs that
 * step, and the browser or the terminal that ran the upgrade may be gone by
 * then. The owner's next Admin page runs it (bms_finish_upgrade_for_owner()),
 * or scripts/run-migrations.php does.
 */

function bms_upgrade_waiting_finish_path(): string
{
    return bms_root_path('data/upgrade-finish.json');
}

/** Record that the step waits. False where it can't be recorded: the browser that ran the upgrade goes on to it all the same. */
function bms_upgrade_write_waiting_finish(array $result): bool
{
    try {
        bms_upgrade_write_file(bms_upgrade_waiting_finish_path(), json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        return true;
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-finish-record', $e);
        return false;
    }
}

/** The result of a complete upgrade whose last step has not run, or []. */
function bms_upgrade_waiting_finish(): array
{
    $path = bms_upgrade_waiting_finish_path();
    $result = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
    return is_array($result) && is_string($result['to'] ?? null) ? $result : [];
}

/**
 * Count a try of the step before it runs. The record stays until the step is
 * done, so that one that is stopped runs again, but for its third try: a step
 * that fails each time must not keep the owner out of Admin. False when the
 * record is there and can't be changed.
 */
function bms_upgrade_try_waiting_finish(): bool
{
    $result = bms_upgrade_waiting_finish();
    if ($result === []) {
        return true;
    }
    $result['tries'] = (int)($result['tries'] ?? 0) + 1;
    if ($result['tries'] < 3 && bms_upgrade_write_waiting_finish($result)) {
        return true;
    }
    bms_upgrade_clear_waiting_finish();
    clearstatcache(true, bms_upgrade_waiting_finish_path());
    return !is_file(bms_upgrade_waiting_finish_path());
}

function bms_upgrade_clear_waiting_finish(): void
{
    $path = bms_upgrade_waiting_finish_path();
    if (is_file($path)) {
        @unlink($path);
    }
}

/*
 * Finishing an upgrade.
 *
 * No upgrader writes inside media/ while it copies package files: the
 * upgraders of v0.8.5 and earlier skip media/ entirely, and later ones leave
 * media/.htaccess to this step, so a media folder the upgrading account
 * cannot write never stops an upgrade. The upgraded code finishes the site
 * files itself when the upgrade completes: Admin → Upgrade after its
 * redirect, the owner-run helper, and the manual migration helper all call
 * bms_upgrade_finish_site_files(). These functions use only helpers that
 * every supported version has, because the owner-run helper may load them
 * next to an older site's functions.
 *
 * So this step also mends what an earlier version's upgrader does, on the
 * way to this release already: it puts back the lines the owner or the host
 * had added to the main .htaccess, and the owner's own files in the
 * software folders, both from the backup that upgrader made.
 */

/**
 * A private folder for files this step replaces or removes: the upgrade's own
 * backup when it is one, otherwise a new one created on first use.
 */
function bms_upgrade_finish_backup_root(string $backupRoot, bool $create): string
{
    $upgrades = realpath(bms_root_path('backups/upgrades'));
    $candidate = $backupRoot !== '' ? realpath($backupRoot) : false;
    if ($upgrades !== false && $candidate !== false && is_dir($candidate)
        && str_starts_with(str_replace('\\', '/', $candidate) . '/', str_replace('\\', '/', $upgrades) . '/')
        && $candidate !== $upgrades) {
        return $candidate;
    }
    if (!$create) {
        return '';
    }
    return bms_upgrade_create_backup_folder('-finish');
}

/**
 * Create a new upgrade backup folder in backups/upgrades/ and return its
 * path, or '' when it cannot be created. It is named with the time it is
 * made, to the microsecond, then $suffix: 20261202-063000-123456, so the
 * names sort by age. A folder is never shared: when the name is taken, by a
 * backup made at the same moment, the next microsecond's name is used.
 */
function bms_upgrade_create_backup_folder(string $suffix = ''): string
{
    $upgrades = bms_root_path('backups/upgrades');
    try {
        bms_upgrade_make_folder($upgrades);
    } catch (Throwable $e) {
        return '';
    }
    [$fraction, $seconds] = explode(' ', microtime());
    $seconds = (int)$seconds;
    $micro = (int)substr($fraction, 2, 6);
    for ($attempt = 0; $attempt < 1000; $attempt++) {
        $path = $upgrades . '/' . date('Ymd-His', $seconds) . '-' . sprintf('%06d', $micro) . $suffix;
        // mkdir() fails when the folder exists, so only one backup gets it.
        if (@mkdir($path, 0755)) {
            $rights = bms_upgrade_rights($upgrades);
            if ($rights !== null) {
                bms_upgrade_give_rights($path, $rights);
            }
            return $path;
        }
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return '';
        }
        if (++$micro > 999999) {
            $micro = 0;
            $seconds++;
        }
    }
    return '';
}

/** Copy one file into the backup folder. True when the copy exists. */
function bms_upgrade_finish_backup_file(string $source, string &$backupRoot, string $relative): bool
{
    $backupRoot = bms_upgrade_finish_backup_root($backupRoot, true);
    if ($backupRoot === '') {
        return false;
    }
    $destination = $backupRoot . '/' . $relative;
    if (is_file($destination)) {
        return true;
    }
    if (!is_dir(dirname($destination)) && !@mkdir(dirname($destination), 0755, true)) {
        return false;
    }
    return @copy($source, $destination);
}

/**
 * Bring a folder rules file (bms_server_rules_folder_files()) to this
 * release's copy: install it where it is missing, and replace a copy an
 * earlier release shipped. A file the owner edited is left as it is, and
 * System Check reports it. Writes only that one file, through a temporary
 * file renamed into place; never reads, moves, or changes any other file in
 * its folder.
 *
 * Every upgrade copies the package's assets/themes/.htaccess over the
 * site's, and the finish step of the helper of v0.8.7 replaced a
 * media/.htaccess that was not its release's copy, keeping each in the
 * upgrade's backup ($backupRoot). Where the copy kept there is one the owner
 * edited, it is put back.
 *
 * @return array{status:string, backup:string}
 *   status: current, installed, updated, edited, not_writable, not_file,
 *   unavailable; backup is always ''
 */
function bms_upgrade_update_folder_rules(string $relative, string $backupRoot = ''): array
{
    $state = bms_server_rules_file_state($relative);
    $bytes = $state['source_bytes'];
    $status = $state['status'];
    if ($bytes === null) {
        return ['status' => $status, 'backup' => ''];
    }
    $upgradeBackup = bms_upgrade_finish_backup_root($backupRoot, false);
    if ($upgradeBackup !== '' && in_array($status, ['current', 'earlier'], true)) {
        $saved = $upgradeBackup . '/' . $relative;
        $savedBytes = is_file($saved) && !is_link($saved) ? @file_get_contents($saved) : false;
        if (is_string($savedBytes) && $savedBytes !== ''
            && bms_server_rules_bytes_status($relative, $savedBytes, $state['expected_sha256']) === 'edited') {
            $bytes = $savedBytes;
            $status = 'edited';
        }
    }
    if (!in_array($status, ['missing', 'earlier'], true) && $bytes === $state['source_bytes']) {
        return ['status' => $status, 'backup' => ''];
    }

    $target = bms_server_rules_target($relative);
    $directory = dirname($target);
    if (!is_dir($directory) && !@mkdir($directory, 0755, true)) {
        return ['status' => 'not_writable', 'backup' => ''];
    }
    clearstatcache(true, $directory);
    if (!is_writable($directory) || (file_exists($target) && !is_writable($target))) {
        return ['status' => 'not_writable', 'backup' => ''];
    }
    $temporary = $directory . '/.htaccess.' . bin2hex(random_bytes(8)) . '.tmp';
    if (@file_put_contents($temporary, $bytes) !== strlen($bytes)) {
        @unlink($temporary);
        return ['status' => 'not_writable', 'backup' => ''];
    }
    @chmod($temporary, 0644);
    if (!@rename($temporary, $target)) {
        @unlink($temporary);
        return ['status' => 'not_writable', 'backup' => ''];
    }
    clearstatcache(true, $target);
    $written = @file_get_contents($target);
    if ($written !== $bytes) {
        return ['status' => 'not_writable', 'backup' => ''];
    }
    return ['status' => match ($status) {
        'missing' => 'installed',
        'earlier' => 'updated',
        default => $status,
    }, 'backup' => ''];
}

/** Repository files that release packages once included and no longer do. */
function bms_upgrade_repository_only_leftovers(): array
{
    return ['CLAUDE.md', '.gitattributes'];
}

/**
 * Remove those repository files from the site root. Only these exact paths,
 * only regular files, only when the installed release does not list them,
 * and never in a Git checkout, where they belong. Each file is copied into
 * the private upgrade backup first.
 *
 * @return array{removed:list<string>, failed:list<string>, backup:string}
 */
function bms_upgrade_remove_repository_only_leftovers(string $backupRoot = ''): array
{
    $result = ['removed' => [], 'failed' => [], 'backup' => ''];
    $publicRoot = rtrim(bms_public_path(), '/\\');
    if (file_exists($publicRoot . '/.git')) {
        return $result;
    }
    $manifestPath = bms_root_path('RELEASE-MANIFEST.json');
    $manifest = is_file($manifestPath) ? json_decode((string)@file_get_contents($manifestPath), true) : null;
    if (!is_array($manifest) || !is_array($manifest['files'] ?? null) || $manifest['files'] === []) {
        // Without the installed manifest, whether a file still belongs to the
        // release is unknown, so nothing is removed.
        return $result;
    }
    $listed = [];
    foreach ($manifest['files'] as $entry) {
        if (is_array($entry)) {
            $listed[str_replace('\\', '/', (string)($entry['path'] ?? ''))] = true;
        }
    }

    foreach (bms_upgrade_repository_only_leftovers() as $relative) {
        $path = $publicRoot . '/' . $relative;
        clearstatcache(true, $path);
        if (isset($listed[$relative]) || is_link($path) || !is_file($path)) {
            continue;
        }
        if (!bms_upgrade_finish_backup_file($path, $backupRoot, '_removed-software/' . $relative) || !@unlink($path)) {
            $result['failed'][] = $relative;
            continue;
        }
        $result['removed'][] = $relative;
        $result['backup'] = $backupRoot;
    }
    return $result;
}

/**
 * Root files a release package holds that the upgrader of an earlier
 * version does not install, since they are not in its own list of
 * package-managed files: site path => the name of the release's copy in
 * app/root-files/, which every upgrader copies with the rest of app/.
 * scripts/smoke-test.php checks that each copy is byte-identical to its
 * file.
 *
 * @return array<string,string>
 */
function bms_upgrade_late_root_files(): array
{
    return ['NOTICE' => 'NOTICE'];
}

/**
 * Install each of those files the site root is missing, from the release's
 * copy, through a temporary file renamed into place. A file that is there
 * is never changed here, and a copy that does not match what the installed
 * release manifest records for the file is not used.
 *
 * @return array{installed:list<string>, failed:array<string,string>}
 *   failed: path => not_writable, or unavailable when the release's copy is
 *   missing or does not match the manifest
 */
function bms_upgrade_install_missing_root_files(): array
{
    $result = ['installed' => [], 'failed' => []];
    $publicRoot = rtrim(bms_public_path(), '/\\');
    $recorded = null;
    foreach (bms_upgrade_late_root_files() as $relative => $copyName) {
        $target = $publicRoot . '/' . $relative;
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target)) {
            continue;
        }
        $recorded ??= bms_server_rules_manifest_hashes();
        $copy = bms_root_path('app/root-files/' . $copyName);
        $bytes = is_file($copy) && !is_link($copy) ? @file_get_contents($copy) : false;
        if (!is_string($bytes) || $bytes === ''
            || (($recorded[$relative] ?? '') !== '' && !hash_equals($recorded[$relative], hash('sha256', $bytes)))) {
            $result['failed'][$relative] = 'unavailable';
            continue;
        }
        $temporary = $publicRoot . '/.' . $copyName . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (!is_writable($publicRoot) || @file_put_contents($temporary, $bytes) !== strlen($bytes)) {
            @unlink($temporary);
            $result['failed'][$relative] = 'not_writable';
            continue;
        }
        @chmod($temporary, 0644);
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target)) {
            // Something was put there meanwhile, so it is left as it is.
            @unlink($temporary);
            continue;
        }
        if (!@rename($temporary, $target)) {
            @unlink($temporary);
            $result['failed'][$relative] = 'not_writable';
            continue;
        }
        $result['installed'][] = $relative;
    }
    return $result;
}

/**
 * Bring this release's rules to the main .htaccess, and keep the lines the
 * owner or the host added above or below Bonumark Stream's own, such as a
 * redirect to https or the PHP version a hosting panel sets.
 *
 * The upgraders up to v0.8.11 replaced the file, so the one with those lines
 * is in the backup they made; later ones leave a file with such lines in
 * place, for this step. A line changed inside Bonumark Stream's rules is not
 * put back: the result names it. Once the file is written, the site's own
 * address is asked: where the site answered before and doesn't now, this
 * release's file goes in alone, and where that fails too, the file as it was.
 *
 * Only after an upgrade, whose backup is given. System Check says when the
 * file is not this release's otherwise.
 *
 * @return array{status:string, above:int, below:int, added:list<string>, removed:list<string>, backup:string}
 *   status: current, updated, own_lines, unrecognised, release_only,
 *   as_it_was, not_writable or skipped
 */
function bms_upgrade_finish_root_rules(string $backupRoot): array
{
    $result = ['status' => 'skipped', 'above' => 0, 'below' => 0, 'added' => [], 'removed' => [], 'backup' => ''];
    $backup = bms_upgrade_finish_backup_root($backupRoot, false);
    $path = bms_server_rules_target('.htaccess');
    $rules = (string)@file_get_contents(bms_root_path('app/server-rules/root.htaccess'));
    // Next to an older site's functions the new release's own process, which
    // follows, does it.
    if ($backup === '' || $rules === '' || !is_file($path) || is_link($path) || !function_exists('bms_readonly_http_probe')) {
        return $result;
    }
    $result['backup'] = basename($backup);
    $now = (string)@file_get_contents($path);
    $status = bms_server_rules_root_status($now);
    $file = $now;
    if ($status === 'current') {
        // The upgrader put this release's file there. What it replaced is in
        // the backup.
        $file = is_file($backup . '/.htaccess') ? (string)@file_get_contents($backup . '/.htaccess') : '';
        if ($file === '' || in_array(bms_server_rules_root_status($file), ['current', 'earlier'], true)) {
            return ['status' => 'current'] + $result;
        }
    } elseif ($status === 'edited' && $now !== (string)@file_get_contents($backup . '/.htaccess')) {
        // Edited since the backup was made: this one is kept as well.
        if (is_file($backup . '/.htaccess')) {
            bms_upgrade_copy_recursive($backup . '/.htaccess', $backup . '/.htaccess.earlier');
        }
        bms_upgrade_write_file($backup . '/.htaccess', $now);
    }

    $shipped = (string)@file_get_contents($backup . '/_bonumark_stream/app/server-rules/root.htaccess');
    $found = bms_server_rules_find_closest($file, array_merge($shipped !== '' ? [$shipped] : [], array_reverse(array_values(bms_server_rules_earlier_root_copies())), [$rules]));
    $lines = static fn(string $text): int => count(array_filter(explode("\n", $text), static fn(string $line): bool => trim($line) !== ''));
    $wanted = $rules;
    $status = 'unrecognised';
    if ($found !== null) {
        $wanted = bms_server_rules_with_own_lines($rules, $found['above'], $found['below']);
        $result = ['above' => $lines($found['above']), 'below' => $lines($found['below']), 'added' => $found['added'], 'removed' => $found['removed']] + $result;
        $status = $result['above'] + $result['below'] > 0 ? 'own_lines' : 'updated';
    }
    if ($wanted === $now) {
        return ['status' => $status] + $result;
    }

    try {
        $answered = bms_upgrade_site_answers();
        foreach ([$status => $wanted, 'release_only' => $rules, 'as_it_was' => $now] as $status => $bytes) {
            bms_upgrade_write_file($path, $bytes);
            if (!$answered || $bytes === $now || bms_upgrade_site_answers()) {
                break;
            }
        }
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-root-rules', $e);
        $status = 'not_writable';
    }
    return ['status' => $status] + $result;
}

/**
 * Whether the site's own address answers with anything but HTTP 500, what a
 * server answers when it can't work with .htaccess, three times in a row a
 * second apart. Any other answer will do: lines there may well ask for a
 * password, keep this server's own address out, close the site for a while
 * with a 503, or send the request elsewhere. So will none: a server that is
 * busy, or can't reach its own address, says nothing about the lines.
 */
function bms_upgrade_site_answers(): bool
{
    for ($asked = 1; ; $asked++) {
        $response = bms_readonly_http_probe(rtrim((string)bms_setting_or_config('base_url'), '/') . '/api/v1/status');
        if ((int)($response['status'] ?? 0) !== 500) {
            return true;
        }
        if ($asked === 3) {
            return false;
        }
        sleep(1);
    }
}

/**
 * Put back the owner's own files that an earlier version's upgrader took out
 * of the public software folders, from the backup it kept them in: those that
 * neither the release it replaced nor an earlier one had shipped. Later
 * upgraders leave them in place (bms_upgrade_obsolete_files()). Such a file
 * from the private folders, where nothing of the owner's is expected, is
 * named and stays in the backup.
 *
 * @return array{restored:list<string>, failed:list<string>, left_out:list<string>}
 */
function bms_upgrade_return_own_files(string $backupRoot): array
{
    $result = ['restored' => [], 'failed' => [], 'left_out' => []];
    $backup = bms_upgrade_finish_backup_root($backupRoot, false);
    $replaced = $backup !== '' ? bms_release_manifest_files($backup . '/_bonumark_stream/RELEASE-MANIFEST.json') : [];
    if ($replaced === []) {
        return $result;
    }
    $shipped = $replaced + bms_release_manifest_files(bms_root_path('RELEASE-MANIFEST.json')) + array_fill_keys(bms_release_retired_files(), '');
    foreach (bms_upgrade_files_below($backup . '/_removed-software') as $relative) {
        $path = bms_public_path($relative);
        $theme = preg_match('#^(?:_bonumark_stream|assets)/themes/([^/]+)/#', $relative, $match) === 1 ? $match[1] : '';
        if (isset($shipped[$relative]) || isset(bms_upgrade_retired_bundled_theme_slugs()[$theme]) || !str_contains($relative, '/') || file_exists($path) || is_link($path)) {
            continue;
        }
        if (str_starts_with($relative, '_bonumark_stream/')) {
            $result['left_out'][] = $relative;
            continue;
        }
        try {
            bms_upgrade_replace_file($backup . '/_removed-software/' . $relative, $path);
            $result['restored'][] = $relative;
        } catch (Throwable $e) {
            bms_log_admin_exception('upgrade-own-files', $e);
            $result['failed'][] = $relative;
        }
    }
    return $result;
}

/**
 * Create the runtime folders a later release than the site's came to need,
 * for an upgrade from the command line; Admin → Upgrade creates them itself.
 * Each gets the rights of _bonumark_stream/data/, which the site's PHP writes
 * to, whichever account runs the upgrade.
 *
 * @return list<string> the folders that are still missing
 */
function bms_upgrade_make_runtime_folders(): array
{
    $missing = [];
    $rights = bms_upgrade_rights(bms_root_path('data'));
    foreach (bms_runtime_directory_definitions() as $folder) {
        if (is_dir($folder['path'])) {
            continue;
        }
        try {
            bms_upgrade_make_folder($folder['path']);
            if ($rights !== null) {
                bms_upgrade_give_rights($folder['path'], $rights);
            }
        } catch (Throwable $e) {
            bms_log_admin_exception('upgrade-runtime-folders', $e);
            $missing[] = $folder['relative_path'];
        }
    }
    return $missing;
}

/** How many upgrade backups are kept in backups/upgrades/. */
function bms_upgrade_backups_kept(): int
{
    return 3;
}

/**
 * A folder name the upgrader gives a backup: 20261202-063000-123456, or
 * 20261202-063000-123456-finish for a folder the finish step made itself.
 * Earlier versions named them 20261202-063000 and
 * 20261202-063000-finish-1a2b3c.
 */
function bms_upgrade_is_backup_folder_name(string $name): bool
{
    return preg_match('/^\d{8}-\d{6}(?:-\d{6}(?:-finish)?|-finish-[0-9a-f]{6})?$/D', $name) === 1;
}

/**
 * Remove one backup folder and everything in it. A symbolic link inside is
 * removed itself and never followed. True when the folder is gone.
 */
function bms_upgrade_remove_backup_folder(string $path): bool
{
    clearstatcache(true, $path);
    if (is_link($path) || !is_dir($path)) {
        return false;
    }
    try {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    } catch (Throwable $e) {
        // A folder that cannot be read is reported as not removed.
    }
    @rmdir($path);
    clearstatcache(true, $path);
    return !file_exists($path) && !is_link($path);
}

/**
 * Keep the newest upgrade backups and remove older ones, after an upgrade
 * completes. Only folders the upgrader names, directly in backups/upgrades/,
 * are counted or removed; any other file, folder, or symbolic link there is
 * left alone. A backup that was never finished has no UPGRADE.txt: it doesn't
 * count, and goes once as many newer whole ones exist. The folders named in $keep, such as the backup of the upgrade
 * that just ran, and the backup an interrupted upgrade's recovery marker
 * names are always kept. While a recovery marker cannot be read, nothing is
 * removed.
 *
 * @param list<string> $keep
 * @return array{removed:list<string>, failed:list<string>}
 */
function bms_upgrade_prune_backups(array $keep = []): array
{
    $result = ['removed' => [], 'failed' => []];
    $upgrades = bms_root_path('backups/upgrades');
    clearstatcache(true, $upgrades);
    if (!is_dir($upgrades)) {
        return $result;
    }

    $marker = function_exists('bms_upgrade_recovery_marker_path') ? bms_upgrade_recovery_marker_path() : bms_root_path('data/upgrade-recovery.json');
    if (file_exists($marker)) {
        $recovery = json_decode((string)@file_get_contents($marker), true);
        if (!is_array($recovery)) {
            return $result;
        }
        $keep[] = (string)($recovery['backup_path'] ?? '');
    }
    $protected = [];
    foreach ($keep as $path) {
        $name = basename(str_replace('\\', '/', trim((string)$path)));
        if (bms_upgrade_is_backup_folder_name($name)) {
            $protected[$name] = true;
        }
    }

    $names = [];
    foreach (scandir($upgrades) ?: [] as $name) {
        $path = $upgrades . '/' . $name;
        if (bms_upgrade_is_backup_folder_name($name) && !is_link($path) && is_dir($path)) {
            $names[] = $name;
        }
    }
    // The name starts with the time the backup was made, so it sorts by age.
    rsort($names, SORT_STRING);
    $whole = 0;
    foreach ($names as $name) {
        $older = $whole >= bms_upgrade_backups_kept();
        if (str_contains($name, '-finish') || is_file($upgrades . '/' . $name . '/UPGRADE.txt')) {
            $whole++;
        }
        if (!$older || isset($protected[$name])) {
            continue;
        }
        if (bms_upgrade_remove_backup_folder($upgrades . '/' . $name)) {
            $result['removed'][] = $name;
        } else {
            $result['failed'][] = $name;
        }
    }
    sort($result['removed']);
    sort($result['failed']);
    return $result;
}

/**
 * Finish the site files after an upgrade: bring media/.htaccess and
 * assets/themes/.htaccess to this release's copy unless the owner edited
 * them, install any other server rules file missing from the site, install
 * the root files an earlier upgrader does not (bms_upgrade_late_root_files())
 * where the site has none, bring the main .htaccess to this release's rules
 * with the owner's lines around them, put back the owner's own files an
 * earlier upgrader removed, remove repository files that release packages no
 * longer include, and keep only the newest upgrade backups.
 *
 * @return array{media_rules:array{status:string,backup:string}, theme_rules:array{status:string,backup:string}, root_rules:array<string,mixed>, own_files:array{restored:list<string>,failed:list<string>,left_out:list<string>,kept:list<string>}, server_rules:array{installed:list<string>,failed:array<string,string>}, root_files:array{installed:list<string>,failed:array<string,string>}, repository_only:array{removed:list<string>,failed:list<string>,backup:string}, backups:array{removed:list<string>,failed:list<string>}}
 */
function bms_upgrade_finish_site_files(string $backupRoot = ''): array
{
    $result = ['media_rules' => ['status' => 'unavailable', 'backup' => ''], 'theme_rules' => ['status' => 'unavailable', 'backup' => ''], 'server_rules' => ['installed' => [], 'failed' => []], 'root_files' => ['installed' => [], 'failed' => []], 'repository_only' => ['removed' => [], 'failed' => [], 'backup' => ''], 'backups' => ['removed' => [], 'failed' => []]];
    $result['root_rules'] = ['status' => 'skipped'];
    $result['own_files'] = ['restored' => [], 'failed' => [], 'left_out' => [], 'kept' => []];
    $upgradeBackup = $backupRoot;
    foreach (['media_rules' => 'media/.htaccess', 'theme_rules' => 'assets/themes/.htaccess'] as $key => $relative) {
        try {
            $result[$key] = bms_upgrade_update_folder_rules($relative, $backupRoot);
        } catch (Throwable $e) {
            $result[$key] = ['status' => 'not_writable', 'backup' => ''];
        }
    }
    try {
        $result['server_rules'] = bms_server_rules_install_missing();
    } catch (Throwable $e) {
        $result['server_rules'] = ['installed' => [], 'failed' => array_fill_keys(bms_server_rules_missing(), 'not_writable')];
    }
    // The folder rules files have their own results above.
    foreach (bms_server_rules_folder_files() as $relative) {
        unset($result['server_rules']['failed'][$relative]);
    }
    $result['server_rules']['installed'] = array_values(array_diff($result['server_rules']['installed'], bms_server_rules_folder_files()));
    try {
        $result['root_files'] = bms_upgrade_install_missing_root_files();
    } catch (Throwable $e) {
        foreach (array_keys(bms_upgrade_late_root_files()) as $relative) {
            if (!file_exists(rtrim(bms_public_path(), '/\\') . '/' . $relative)) {
                $result['root_files']['failed'][$relative] = 'not_writable';
            }
        }
    }
    try {
        $result['root_rules'] = bms_upgrade_finish_root_rules($backupRoot);
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-root-rules', $e);
        $result['root_rules'] = ['status' => 'not_writable', 'backup' => basename($backupRoot)];
    }
    try {
        // System Check and the deployment check name the files that are kept;
        // so does this step, once, for an upgrade.
        $result['own_files'] = bms_upgrade_return_own_files($backupRoot)
            + ['kept' => bms_upgrade_finish_backup_root($backupRoot, false) === '' ? [] : bms_release_other_files(rtrim(bms_public_path(), '/\\'), bms_release_manifest_files(bms_root_path('RELEASE-MANIFEST.json')))['other']];
    } catch (Throwable $e) {
        bms_log_admin_exception('upgrade-own-files', $e);
    }
    try {
        $result['repository_only'] = bms_upgrade_remove_repository_only_leftovers($backupRoot);
    } catch (Throwable $e) {
        $result['repository_only']['failed'] = bms_upgrade_repository_only_leftovers();
    }
    try {
        $result['backups'] = bms_upgrade_prune_backups([$upgradeBackup, $backupRoot, (string)($result['repository_only']['backup'] ?? '')]);
    } catch (Throwable $e) {
        $result['backups'] = ['removed' => [], 'failed' => []];
    }
    return $result;
}

/**
 * Owner-facing notices for a finish result, as type (success, info, warning)
 * and message. A current folder rules file needs no notice.
 *
 * @return list<array{type:string,message:string}>
 */
function bms_upgrade_finish_site_files_notices(array $result): array
{
    $notices = [];
    $folders = [
        'media_rules' => ['media/.htaccess', 'media', 'media.htaccess', ' Uploaded media was not changed.'],
        'theme_rules' => ['assets/themes/.htaccess', 'assets/themes', 'theme-assets.htaccess', ''],
    ];
    foreach ($folders as $key => [$file, $folder, $copy, $unchanged]) {
        $copyFromZip = ' Copy ' . $file . ' from the release ZIP into the site\'s ' . $folder . ' folder.';
        switch ((string)($result[$key]['status'] ?? '')) {
            case 'installed':
                $notices[] = ['type' => 'success', 'message' => 'Installed ' . $file . ' from this release.'];
                break;
            case 'updated':
                $notices[] = ['type' => 'success', 'message' => 'Updated ' . $file . ' to this release\'s copy.'];
                break;
            case 'edited':
                $notices[] = ['type' => 'warning', 'message' => $file . ' was edited on this site, so the upgrade kept it. This release\'s copy may hold rules it lacks: compare it with _bonumark_stream/app/server-rules/' . $copy . '. System Check reports it until the two match.'];
                break;
            case 'not_writable':
                $notices[] = ['type' => 'warning', 'message' => $file . ' was not installed because the account running the upgrade cannot write to the ' . $folder . ' folder.' . $unchanged . $copyFromZip];
                break;
            case 'not_file':
                $notices[] = ['type' => 'warning', 'message' => $file . ' is not a regular file, so it was left unchanged.' . $copyFromZip];
                break;
            case 'unavailable':
                $notices[] = ['type' => 'warning', 'message' => $file . ' could not be checked because this release\'s copy of it is missing or does not match the release manifest.' . $copyFromZip];
                break;
        }
    }
    $notices = array_merge($notices, bms_upgrade_finish_root_rules_notices((array)($result['root_rules'] ?? [])));
    $kept = array_values((array)($result['own_files']['kept'] ?? []));
    $failed = array_values((array)($result['own_files']['failed'] ?? []));
    if ($kept !== []) {
        $notices[] = ['type' => 'info', 'message' => 'Files in the release\'s folders that no release shipped were kept as yours: ' . bms_release_file_list($kept, 10) . '. System Check goes on naming them.'];
    }
    if ($failed !== []) {
        $notices[] = ['type' => 'warning', 'message' => 'The upgrade took out files of yours and could not put them back: ' . bms_release_file_list($failed, 10) . '. They are in _removed-software in the newest folder of _bonumark_stream/backups/upgrades/.'];
    }
    $leftOut = array_values((array)($result['own_files']['left_out'] ?? []));
    if ($leftOut !== []) {
        $notices[] = ['type' => 'info', 'message' => 'The upgrade took files that no release shipped out of the software\'s private folders: ' . bms_release_file_list($leftOut, 10) . '. They are in _removed-software in its backup, in _bonumark_stream/backups/upgrades/.'];
    }
    $installedRules = array_values((array)($result['server_rules']['installed'] ?? []));
    $failedRules = array_keys((array)($result['server_rules']['failed'] ?? []));
    if ($installedRules !== []) {
        $notices[] = ['type' => 'success', 'message' => 'Installed ' . bms_server_rules_list($installedRules) . ' from this release. ' . (count($installedRules) === 1 ? 'It was' : 'They were') . ' missing from the site.'];
    }
    if ($failedRules !== []) {
        $notices[] = ['type' => 'warning', 'message' => bms_server_rules_list($failedRules) . (count($failedRules) === 1 ? ' is' : ' are') . ' missing from the site and could not be installed. Copy ' . (count($failedRules) === 1 ? 'it' : 'them') . ' from the release ZIP.'];
    }
    $installedRoot = array_values((array)($result['root_files']['installed'] ?? []));
    $failedRoot = array_keys((array)($result['root_files']['failed'] ?? []));
    if ($installedRoot !== []) {
        $notices[] = ['type' => 'success', 'message' => 'Installed ' . implode(' and ', $installedRoot) . ' from this release. ' . (count($installedRoot) === 1 ? 'It was' : 'They were') . ' missing from the site root.'];
    }
    if ($failedRoot !== []) {
        $notices[] = ['type' => 'warning', 'message' => implode(' and ', $failedRoot) . (count($failedRoot) === 1 ? ' is' : ' are') . ' missing from the site root and could not be installed. Copy ' . (count($failedRoot) === 1 ? 'it' : 'them') . ' from the release ZIP into the site root.'];
    }
    $removed = array_values((array)($result['repository_only']['removed'] ?? []));
    $failed = array_values((array)($result['repository_only']['failed'] ?? []));
    if ($removed !== []) {
        $notices[] = ['type' => 'info', 'message' => 'Removed ' . implode(' and ', $removed) . ' from the site root. Release packages no longer include ' . (count($removed) === 1 ? 'this repository file' : 'these repository files') . '; a copy is in the private upgrade backup.'];
    }
    if ($failed !== []) {
        $notices[] = ['type' => 'warning', 'message' => 'Could not remove ' . implode(' and ', $failed) . ' from the site root. Release packages no longer include ' . (count($failed) === 1 ? 'it' : 'them') . '; delete ' . (count($failed) === 1 ? 'it' : 'them') . ' by hand.'];
    }
    $kept = bms_upgrade_backups_kept();
    $removedBackups = array_values((array)($result['backups']['removed'] ?? []));
    $failedBackups = array_values((array)($result['backups']['failed'] ?? []));
    if ($removedBackups !== []) {
        $notices[] = ['type' => 'info', 'message' => 'Removed ' . count($removedBackups) . ' older upgrade backup' . (count($removedBackups) === 1 ? '' : 's') . ' from _bonumark_stream/backups/upgrades/: ' . implode(', ', $removedBackups) . '. The ' . $kept . ' newest are kept.'];
    }
    if ($failedBackups !== []) {
        $notices[] = ['type' => 'warning', 'message' => 'Could not remove ' . count($failedBackups) . ' older upgrade backup' . (count($failedBackups) === 1 ? '' : 's') . ' from _bonumark_stream/backups/upgrades/: ' . implode(', ', $failedBackups) . '. Delete ' . (count($failedBackups) === 1 ? 'it' : 'them') . ' by hand when no longer needed.'];
    }
    return $notices;
}

/** The owner-facing notices for what became of the main .htaccess (bms_upgrade_finish_root_rules()). */
function bms_upgrade_finish_root_rules_notices(array $rules): array
{
    $notices = [];
    $was = 'The file as it was is .htaccess in _bonumark_stream/backups/upgrades/' . (string)($rules['backup'] ?? '') . '.';
    $where = ' Put lines of your own above or below Bonumark Stream\'s rules, where upgrades keep them.';
    switch ((string)($rules['status'] ?? '')) {
        case 'own_lines':
            $parts = array_filter([
                (int)$rules['above'] > 0 ? (int)$rules['above'] . ' above' : '',
                (int)$rules['below'] > 0 ? (int)$rules['below'] . ' below' : '',
            ]);
            $one = (int)$rules['above'] + (int)$rules['below'] === 1;
            $notices[] = ['type' => 'success', 'message' => 'Kept the line' . ($one ? '' : 's') . ' you or your host added to the main .htaccess: ' . implode(' and ', $parts) . ' Bonumark Stream\'s own rules, which are this release\'s.'];
            break;
        case 'unrecognised':
            $notices[] = ['type' => 'warning', 'message' => 'The main .htaccess was changed so much that your lines could not be told from Bonumark Stream\'s rules, so this release\'s file replaced it. ' . $was . $where];
            break;
        case 'release_only':
            $notices[] = ['type' => 'warning', 'message' => 'With the lines you or your host had added to the main .htaccess, the site stopped answering, so this release\'s file is in place without them. ' . $was . $where];
            break;
        case 'as_it_was':
            $notices[] = ['type' => 'warning', 'message' => 'With this release\'s rules in the main .htaccess the site stopped answering, so the file as it was before is back. Compare it with _bonumark_stream/app/server-rules/root.htaccess, and add the rules it lacks.'];
            break;
        case 'not_writable':
            $notices[] = ['type' => 'warning', 'message' => 'The main .htaccess could not be written, so check it: it should hold the rules in _bonumark_stream/app/server-rules/root.htaccess, with your own lines above or below them. ' . $was];
            break;
    }
    if (in_array((string)($rules['status'] ?? ''), ['own_lines', 'updated'], true)) {
        $quote = static fn(array $lines): string => implode(' | ', array_slice($lines, 0, 5)) . (count($lines) > 5 ? ' and ' . (count($lines) - 5) . ' more' : '');
        if (($rules['added'] ?? []) !== []) {
            $notices[] = ['type' => 'warning', 'message' => 'Lines changed inside Bonumark Stream\'s own rules in the main .htaccess were not put back: ' . $quote($rules['added']) . '. ' . $was . $where];
        }
        if (($rules['removed'] ?? []) !== []) {
            $notices[] = ['type' => 'warning', 'message' => 'Lines that had been taken out of Bonumark Stream\'s own rules in the main .htaccess are back: ' . $quote($rules['removed']) . '. ' . $was];
        }
    }
    return $notices;
}
