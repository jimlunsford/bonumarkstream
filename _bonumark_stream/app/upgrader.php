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
require_once __DIR__ . '/zip-entries.php';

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
    $manifestPath = $packageRoot . '/_bonumark_stream/RELEASE-MANIFEST.json';
    $manifest = json_decode((string)file_get_contents($manifestPath), true);
    $files = [];
    if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
        return $files;
    }

    foreach ($manifest['files'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $relative = str_replace('\\', '/', (string)($entry['path'] ?? ''));
        if ($relative !== '') {
            $files[$relative] = true;
        }
    }

    $files['_bonumark_stream/RELEASE-MANIFEST.json'] = true;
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

function bms_upgrade_package_theme_slugs(array $manifestFiles, string $prefix): array
{
    $slugs = [];
    foreach (array_keys($manifestFiles) as $relative) {
        if (preg_match('#^' . preg_quote($prefix, '#') . '/([^/]+)/#', $relative, $matches)) {
            $slug = (string)$matches[1];
            if ($slug !== '') {
                $slugs[$slug] = true;
            }
        }
    }
    return $slugs;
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

function bms_upgrade_theme_path_preserved(string $publicRoot, string $slug, array $packageThemeSlugs): bool
{
    if ($slug === '') {
        return false;
    }

    if (isset($packageThemeSlugs[$slug])) {
        return false;
    }

    if (bms_upgrade_retired_bundled_theme_leftover($publicRoot, $slug)) {
        return false;
    }

    return true;
}

function bms_upgrade_cleanup_preserved_path(string $publicRoot, string $relative, array $privateThemeSlugs, array $publicThemeSlugs): bool
{
    $relative = str_replace('\\', '/', ltrim($relative, '/'));

    $preserveExact = [
        '_bonumark_stream/config.php' => true,
        '_bonumark_stream/installed.lock' => true,
        '_bonumark_stream/RELEASE-MANIFEST.json' => true,
    ];
    if (isset($preserveExact[$relative])) {
        return true;
    }

    foreach (['_bonumark_stream/data/', '_bonumark_stream/backups/', '_bonumark_stream/tmp/', 'media/', 'uploads/'] as $prefix) {
        if (str_starts_with($relative, $prefix)) {
            return true;
        }
    }

    if (preg_match('#^_bonumark_stream/themes/([^/]+)/#', $relative, $matches)) {
        return bms_upgrade_theme_path_preserved($publicRoot, (string)$matches[1], $privateThemeSlugs);
    }

    if (preg_match('#^assets/themes/([^/]+)/#', $relative, $matches)) {
        return bms_upgrade_theme_path_preserved($publicRoot, (string)$matches[1], $publicThemeSlugs);
    }

    return false;
}

function bms_upgrade_cleanup_managed_path(string $relative): bool
{
    return bms_package_managed_software_path($relative);
}

function bms_upgrade_remove_empty_directories(string $root, array $privateThemeSlugs, array $publicThemeSlugs): void
{
    if (!is_dir($root)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if (!$item->isDir() || $item->isLink()) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
        if ($relative === '' || bms_upgrade_cleanup_preserved_path($root, $relative . '/', $privateThemeSlugs, $publicThemeSlugs)) {
            continue;
        }
        if (!bms_upgrade_cleanup_managed_path($relative . '/') && !bms_upgrade_cleanup_managed_path($relative)) {
            continue;
        }
        $contents = array_diff(scandir($item->getPathname()) ?: [], ['.', '..']);
        if (!$contents) {
            @rmdir($item->getPathname());
        }
    }
}

function bms_upgrade_cleanup_obsolete_files(string $publicRoot, array $manifestFiles, string $backupRoot = '', ?array &$removedTracker = null): array
{
    $privateThemeSlugs = bms_upgrade_package_theme_slugs($manifestFiles, '_bonumark_stream/themes');
    $publicThemeSlugs = bms_upgrade_package_theme_slugs($manifestFiles, 'assets/themes');
    $removed = [];

    // Warm retired bundled-theme detection before obsolete-file removal starts.
    // Once a bundled manifest is removed, public asset cleanup still needs to
    // know that the matching retired theme was package-owned. Custom themes
    // using the same slug remain preserved because they do not carry a bundled
    // package marker.
    foreach (array_keys(bms_upgrade_retired_bundled_theme_slugs()) as $retiredThemeSlug) {
        bms_upgrade_retired_bundled_theme_leftover($publicRoot, (string)$retiredThemeSlug);
    }

    if (!is_dir($publicRoot)) {
        return $removed;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($publicRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $item) {
        if (!$item->isFile() || $item->isLink()) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($publicRoot) + 1));
        if (isset($manifestFiles[$relative]) || bms_upgrade_cleanup_preserved_path($publicRoot, $relative, $privateThemeSlugs, $publicThemeSlugs) || !bms_upgrade_cleanup_managed_path($relative)) {
            continue;
        }
        if ($backupRoot !== '') {
            bms_upgrade_copy_recursive($item->getPathname(), rtrim($backupRoot, '/\\') . '/_removed-software/' . $relative);
        }
        if (@unlink($item->getPathname())) {
            $removed[] = $relative;
            if ($removedTracker !== null) {
                $removedTracker[$relative] = true;
            }
        } else {
            throw new RuntimeException('Could not remove obsolete software file: ' . $relative);
        }
    }

    bms_upgrade_remove_empty_directories($publicRoot, $privateThemeSlugs, $publicThemeSlugs);
    sort($removed);
    return $removed;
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

function bms_upgrade_recovery_state_current(): array
{
    return function_exists('bms_upgrade_recovery_state') ? bms_upgrade_recovery_state() : [];
}

/** The package digest an interrupted upgrade recorded, or ''. */
function bms_upgrade_recovery_recorded_sha256(array $recovery): string
{
    $recorded = strtolower(trim((string)($recovery['package_sha256'] ?? '')));
    if ($recorded === '' && function_exists('bms_upgrade_recovery_marker_path')) {
        // An earlier database.php drops fields it does not know; read the
        // marker itself.
        $raw = json_decode((string)@file_get_contents(bms_upgrade_recovery_marker_path()), true);
        $recorded = is_array($raw) ? strtolower(trim((string)($raw['package_sha256'] ?? ''))) : '';
    }
    return preg_match('/^[a-f0-9]{64}$/', $recorded) === 1 ? $recorded : '';
}

/**
 * How a package relates to an interrupted upgrade:
 * 'none'      no upgrade needs recovery;
 * 'match'     the exact package whose migrations started (same version and SHA-256);
 * 'different' the recovery target version, but not provably the same package,
 *             so resuming needs the owner's explicit acknowledgement.
 * A migration still marked in progress, or a different version, throws.
 */
function bms_upgrade_recovery_package_status(string $packageVersion, string $packageSha256 = ''): string
{
    $recovery = bms_upgrade_recovery_state_current();
    if (!$recovery) {
        return 'none';
    }

    if ((string)($recovery['status'] ?? '') === 'migration_in_progress') {
        throw new RuntimeException('A previous upgrade entered the database migration phase and did not report completion. The installation is protected from an unsafe rollback. Review the private upgrade backup and server error log before starting another upgrade.');
    }

    if ($packageVersion === '' || !hash_equals((string)($recovery['to_version'] ?? ''), $packageVersion)) {
        throw new RuntimeException('A previous upgrade requires recovery for v' . (string)($recovery['to_version'] ?? 'unknown') . '. Retry that exact release package before starting another upgrade.');
    }

    $recorded = bms_upgrade_recovery_recorded_sha256($recovery);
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

/**
 * Write the recovery marker with the package digest, also when an earlier
 * database.php, which does not know the digest field, is loaded.
 */
function bms_upgrade_write_recovery_marker(array $state): void
{
    bms_write_upgrade_recovery_state($state);
    $digest = strtolower(trim((string)($state['package_sha256'] ?? '')));
    if (preg_match('/^[a-f0-9]{64}$/', $digest) !== 1 || !function_exists('bms_upgrade_recovery_marker_path')) {
        return;
    }
    $path = bms_upgrade_recovery_marker_path();
    $current = json_decode((string)@file_get_contents($path), true);
    if (is_array($current) && (string)($current['package_sha256'] ?? '') !== $digest) {
        $current['package_sha256'] = $digest;
        bms_write_file($path, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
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
    if ((string)($recovery['status'] ?? '') === 'migration_in_progress') {
        return 'An upgrade entered the database migration phase and did not report completion. Bonumark will not restore older software over a possibly migrated database. Review the private upgrade backup and server error log before starting another upgrade.';
    }

    return 'A previous upgrade stopped after the database migration phase began. Bonumark kept the newer software files so they remain compatible with the database. Upload and retry the same v' . ($toVersion !== '' ? $toVersion : 'release') . ' package to resume safely.';
}


function bms_upgrade_software_items(string $packageRoot): array
{
    $manifestFiles = bms_upgrade_manifest_file_set($packageRoot);
    $items = [];

    if ($manifestFiles) {
        $skipPrivate = ['config.php' => true, 'installed.lock' => true, 'data' => true, 'backups' => true, 'tmp' => true];
        $skipPublic = ['media' => true, 'uploads' => true];
        foreach (array_keys($manifestFiles) as $relative) {
            $relative = str_replace('\\', '/', ltrim((string)$relative, '/'));
            if ($relative === '' || !bms_package_managed_software_path($relative)) {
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
            // The copy never writes inside media/, which holds owner uploads.
            // The post-upgrade step installs media/.htaccess, so a media
            // folder the upgrading account cannot write never stops an upgrade.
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

function bms_upgrade_copy_recursive(string $source, string $destination, ?array &$copiedFiles = null, string $trackingRoot = ''): void
{
    if (is_file($source)) {
        $dir = dirname($destination);
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new RuntimeException('Could not create the folder ' . bms_site_path_label($dir) . '.');
        }
        if (!copy($source, $destination)) {
            throw new RuntimeException('Could not copy a file to ' . bms_site_path_label($destination) . '.');
        }
        clearstatcache(true, $destination);
        bms_upgrade_invalidate_php_runtime_file($destination);
        if ($copiedFiles !== null) {
            $tracked = str_replace('\\', '/', $destination);
            $root = str_replace('\\', '/', rtrim($trackingRoot, '/\\'));
            if ($root !== '' && str_starts_with($tracked, $root . '/')) {
                $tracked = substr($tracked, strlen($root) + 1);
            }
            $copiedFiles[$tracked] = true;
        }
        return;
    }

    if (!is_dir($source)) {
        return;
    }

    if (!is_dir($destination) && !mkdir($destination, 0755, true)) {
        throw new RuntimeException('Could not create the folder ' . bms_site_path_label($destination) . '.');
    }

    $items = array_diff(scandir($source) ?: [], ['.', '..']);
    foreach ($items as $item) {
        bms_upgrade_copy_recursive($source . '/' . $item, $destination . '/' . $item, $copiedFiles, $trackingRoot);
    }
}

function bms_upgrade_backup_existing(array $items, string $backupRoot, string $publicRoot): void
{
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
        bms_upgrade_copy_recursive($source, $backupRoot . '/' . $item);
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
 * The copy is written as the installer writes config.php
 * (bms_write_private_file()): into a new file in the same folder, made at
 * 0600, which gets that mode once written and is then renamed into place.
 * So no file that holds the copy, or will, is ever readable by more
 * accounts than that mode allows. A file system that keeps no modes leaves
 * the copy as it makes it.
 */
function bms_upgrade_backup_config(string $source, string $destination): void
{
    $mode = bms_upgrade_backup_config_mode($source);
    $contents = @file_get_contents($source);
    if ($contents === false) {
        throw new RuntimeException('Could not copy a file to ' . bms_site_path_label($destination) . '.');
    }
    bms_write_private_file($destination, $contents, $mode);
    bms_upgrade_invalidate_php_runtime_file($destination);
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

function bms_upgrade_existing_manifest_file_set(string $publicRoot, array $manifestFiles): array
{
    $existing = [];
    foreach (array_keys($manifestFiles) as $relative) {
        $relative = str_replace('\\', '/', ltrim((string)$relative, '/'));
        if ($relative === '') {
            continue;
        }
        $existing[$relative] = is_file($publicRoot . '/' . $relative);
    }
    return $existing;
}

function bms_upgrade_restore_changed_software(array $changedFiles, array $removedObsolete, string $backupRoot, string $publicRoot, array $existingBefore, array $manifestFiles): array
{
    $restored = [];
    $removedNew = [];
    $restoredObsolete = [];

    $changedPaths = array_keys($changedFiles);
    usort($changedPaths, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

    foreach ($changedPaths as $relative) {
        $relative = str_replace('\\', '/', ltrim($relative, '/'));
        if ($relative === '') {
            continue;
        }
        $destination = rtrim($publicRoot, '/\\') . '/' . $relative;
        if (!empty($existingBefore[$relative])) {
            $backup = rtrim($backupRoot, '/\\') . '/' . $relative;
            if (!is_file($backup)) {
                throw new RuntimeException('Rollback backup is missing for changed software file: ' . $relative);
            }
            bms_upgrade_copy_recursive($backup, $destination);
            $restored[] = $relative;
            continue;
        }
        if (is_file($destination) && !@unlink($destination)) {
            throw new RuntimeException('Could not remove newly copied upgrade file during rollback: ' . $relative);
        }
        if (!file_exists($destination)) {
            $removedNew[] = $relative;
        }
    }

    foreach (array_keys($removedObsolete) as $relative) {
        $relative = str_replace('\\', '/', ltrim($relative, '/'));
        $backup = rtrim($backupRoot, '/\\') . '/_removed-software/' . $relative;
        if (!is_file($backup)) {
            throw new RuntimeException('Rollback backup is missing for removed obsolete software file: ' . $relative);
        }
        bms_upgrade_copy_recursive($backup, rtrim($publicRoot, '/\\') . '/' . $relative);
        $restoredObsolete[] = $relative;
    }

    $privateThemeSlugs = bms_upgrade_package_theme_slugs($manifestFiles, '_bonumark_stream/themes');
    $publicThemeSlugs = bms_upgrade_package_theme_slugs($manifestFiles, 'assets/themes');
    bms_upgrade_remove_empty_directories($publicRoot, $privateThemeSlugs, $publicThemeSlugs);

    sort($restored);
    sort($removedNew);
    sort($restoredObsolete);
    return [
        'restored' => $restored,
        'removed_new' => $removedNew,
        'restored_obsolete' => $restoredObsolete,
    ];
}

function bms_upgrade_remove_temp(string $path): void
{
    if (is_dir($path)) {
        bms_delete_directory($path);
    }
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

        $candidateSoftwarePaths = array_values(array_unique(array_merge(
            array_keys($manifestFiles),
            bms_installed_release_manifest_paths()
        )));
        $deploymentCapability = bms_automatic_upgrade_capability($candidateSoftwarePaths);
        $pendingMigrations = bms_upgrade_pending_migrations_from_package($packageRoot);
        if ($pendingMigrations === ['Could not check pending migrations safely.']) {
            throw new RuntimeException('Could not check pending database migrations safely.');
        }

        $managedManifestFiles = array_filter(
            $manifestFiles,
            static fn(bool $_, string $relative): bool => bms_package_managed_software_path($relative),
            ARRAY_FILTER_USE_BOTH
        );
        $existingBefore = bms_upgrade_existing_manifest_file_set(bms_public_path(), $managedManifestFiles);
        $newFiles = 0;
        foreach ($existingBefore as $exists) {
            if (!$exists) {
                $newFiles++;
            }
        }

        $backupBase = bms_root_path('backups/upgrades');
        $backupReady = is_dir($backupBase)
            ? is_writable($backupBase)
            : (($parent = bms_nearest_existing_parent_directory($backupBase)) !== '' && is_writable($parent));

        return [
            'current_version' => $currentVersion,
            'package_version' => $packageVersion,
            'release_notes' => $releaseNotes,
            'manifest_file_count' => count($manifestFiles),
            'managed_file_count' => count($managedManifestFiles),
            'new_file_count' => $newFiles,
            'pending_migrations' => $pendingMigrations,
            'deployment_capability' => $deploymentCapability,
            'backup_ready' => $backupReady,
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
    if (!is_dir($pendingDir) && !mkdir($pendingDir, 0755, true)) {
        throw new RuntimeException('Could not create the pending upgrade folder.');
    }
    if (!is_dir($extractRoot) && !mkdir($extractRoot, 0755, true)) {
        throw new RuntimeException('Could not create the upgrade precheck folder.');
    }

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
        if (!is_dir($backupBase)) {
            @mkdir($backupBase, 0755, true);
        }
        $backupReady = is_dir($backupBase) && is_writable($backupBase);
        $candidateSoftwarePaths = array_values(array_unique(array_merge(
            array_keys(bms_upgrade_manifest_file_set($packageRoot)),
            bms_installed_release_manifest_paths()
        )));
        $automaticUpgrade = bms_automatic_upgrade_capability($candidateSoftwarePaths);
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
 * Install a release ZIP. While an interrupted upgrade waits for recovery,
 * only the exact package it recorded may resume it, unless $options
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
    $publicRoot = bms_public_path();
    $timestamp = date('Ymd-His');
    $tmpRoot = bms_root_path('tmp/upgrades/' . $timestamp . '-' . bin2hex(random_bytes(4)));

    if (!is_dir($tmpRoot) && !mkdir($tmpRoot, 0755, true)) {
        throw new RuntimeException('Could not create upgrade temp directory.');
    }

    // The digest of the exact bytes being installed. It is recorded when
    // migrations start, so a recovery can require the same package.
    $packageSha256 = is_file($zipPath) ? (hash_file('sha256', $zipPath) ?: '') : '';
    $acknowledgeDifferentPackage = !empty($options['acknowledge_different_recovery_package']);

    $zip = new ZipArchive();
    $opened = $zip->open($zipPath);
    if ($opened !== true) {
        bms_upgrade_remove_temp($tmpRoot);
        throw new RuntimeException('Could not open the uploaded ZIP package.');
    }

    try {
        bms_upgrade_safe_extract($zip, $tmpRoot);
    } finally {
        $zip->close();
    }

    $packageRoot = bms_upgrade_find_package_root($tmpRoot);
    $packageVersion = bms_upgrade_package_version($packageRoot);
    bms_upgrade_verify_manifest($packageRoot);
    $manifestFiles = bms_upgrade_manifest_file_set($packageRoot);
    $recovery = bms_upgrade_recovery_state_current();
    try {
        $recoveryPackage = bms_upgrade_recovery_package_status($packageVersion, $packageSha256);
        $recoveryResume = bms_upgrade_assert_recovery_allows_package($packageVersion, $packageSha256, $acknowledgeDifferentPackage);
    } catch (Throwable $e) {
        bms_upgrade_remove_temp($tmpRoot);
        throw $e;
    }
    $historyNote = $recoveryResume && $recoveryPackage === 'different'
        ? 'recovery resumed with a different package than the one recorded, acknowledged by the owner (SHA-256 ' . $packageSha256 . ')'
        : '';
    $historyFromVersion = $recoveryResume && trim((string)($recovery['from_version'] ?? '')) !== ''
        ? trim((string)$recovery['from_version'])
        : $currentVersion;

    if ($currentVersion !== 'unknown' && version_compare($packageVersion, $currentVersion, '<=') && !$recoveryResume) {
        bms_upgrade_remove_temp($tmpRoot);
        throw new RuntimeException('This package is not newer than the installed version. Installed: ' . $currentVersion . '. Package: ' . $packageVersion . '.');
    }

    $softwareItems = bms_upgrade_software_items($packageRoot);
    $existingManifestFiles = bms_upgrade_existing_manifest_file_set($publicRoot, $manifestFiles);
    $candidateSoftwarePaths = array_values(array_unique(array_merge(
        array_keys($manifestFiles),
        bms_installed_release_manifest_paths()
    )));
    $automaticUpgrade = bms_automatic_upgrade_capability($candidateSoftwarePaths);
    if (empty($automaticUpgrade['available'])) {
        $blocked = $automaticUpgrade['blocked'] ?? [];
        $firstPath = (string)($blocked[0]['relative_path'] ?? 'package-managed application files');
        bms_upgrade_remove_temp($tmpRoot);
        throw new RuntimeException('This PHP process cannot safely replace package-managed application files. First blocked path: ' . $firstPath . '. If this is the web/PHP-FPM process, keep the application tree locked and use php scripts/deploy-update.php as the application owner.');
    }

    // A folder of its own, never one an earlier backup made in the same
    // second already holds.
    $backupRoot = bms_upgrade_create_backup_folder();
    if ($backupRoot === '') {
        bms_upgrade_remove_temp($tmpRoot);
        throw new RuntimeException('Could not create upgrade backup directory.');
    }

    bms_upgrade_backup_existing($softwareItems, $backupRoot, $publicRoot);

    $ran = [];
    $removed = [];
    $changedPackageFiles = [];
    $removedDuringInstall = [];
    $migrationPhaseStarted = false;
    $migrationStartedAt = '';

    try {
        foreach ($softwareItems as $item) {
            $source = $packageRoot . '/' . $item;
            if (!file_exists($source)) {
                continue;
            }
            bms_upgrade_copy_recursive($source, $publicRoot . '/' . $item, $changedPackageFiles, $publicRoot);
        }

        $removed = bms_upgrade_cleanup_obsolete_files($publicRoot, $manifestFiles, $backupRoot, $removedDuringInstall);

        // A host may keep old compiled PHP in OPcache after files on disk are
        // replaced. Invalidate individual copied PHP files during copy, then
        // reset the shared opcode cache once software replacement is complete.
        // The current request continues safely; subsequent requests compile
        // from the upgraded files now present on disk.
        $runtimeCacheReset = bms_upgrade_reset_php_runtime_cache();

        $log = "Bonumark Stream upgrade\n" .
            "From: {$historyFromVersion}\n" .
            "To: {$packageVersion}\n" .
            "Date: " . gmdate('c') . "\n" .
            "Preserved: _bonumark_stream/config.php, _bonumark_stream/installed.lock, _bonumark_stream/data/, _bonumark_stream/backups/, _bonumark_stream/tmp/, media/, uploads/, and future code-free theme assets. Upgrade support starts at v0.5.0.\n" .
            "Obsolete package-managed files removed: " . count($removed) . "\n" .
            "PHP runtime cache reset requested: " . ($runtimeCacheReset ? "yes" : "no or unavailable") . "\n";
        bms_write_file($backupRoot . '/UPGRADE.txt', $log);

        if (function_exists('bms_run_migrations')) {
            $migrationStartedAt = gmdate('c');
            bms_upgrade_write_recovery_marker([
                'status' => 'migration_in_progress',
                'phase' => 'database_migration',
                'from_version' => $historyFromVersion,
                'to_version' => $packageVersion,
                'backup_path' => $backupRoot,
                'started_at' => $migrationStartedAt,
                'package_sha256' => $packageSha256,
            ]);
            $migrationPhaseStarted = true;
            // The SQL migrations only: this process loaded the code of the
            // version it replaces. The first request or process that runs the
            // new code finishes the PHP steps (bms_finish_migration_steps()).
            $ran = bms_run_migrations($historyFromVersion, false);
        }

        bms_upgrade_record_history($historyFromVersion, $packageVersion, $ran, $removed, $historyNote);
        if (function_exists('bms_clear_upgrade_recovery_state')) {
            bms_clear_upgrade_recovery_state();
        }
    } catch (Throwable $e) {
        if ($migrationPhaseStarted) {
            try {
                bms_upgrade_write_recovery_marker([
                    'status' => 'recovery_required',
                    'phase' => 'database_migration',
                    'from_version' => $historyFromVersion,
                    'to_version' => $packageVersion,
                    'backup_path' => $backupRoot,
                    'started_at' => $migrationStartedAt !== '' ? $migrationStartedAt : gmdate('c'),
                    'package_sha256' => $packageSha256,
                ]);
                bms_upgrade_record_recovery_required($historyFromVersion, $packageVersion, $backupRoot);
            } catch (Throwable $recoveryError) {
                bms_log_admin_exception('upgrade-recovery-marker', $recoveryError);
            }

            bms_upgrade_remove_temp($tmpRoot);
            bms_log_admin_exception('upgrade-install', $e);
            throw new RuntimeException('Upgrade stopped after the database migration phase began. New software files were kept so they remain compatible with the database. Retry this exact release package using the same upgrade workflow to resume safely.');
        }

        if ($changedPackageFiles === [] && $removedDuringInstall === []) {
            bms_upgrade_remove_temp($tmpRoot);
            bms_log_admin_exception('upgrade-install', $e);
            throw new RuntimeException('Upgrade stopped before any package-managed software files were changed. No rollback was necessary. Review System Check. On a locked application tree, run php scripts/deploy-update.php as the application owner instead of broadening web/PHP write access.');
        }

        try {
            $rollback = bms_upgrade_restore_changed_software(
                $changedPackageFiles,
                $removedDuringInstall,
                $backupRoot,
                $publicRoot,
                $existingManifestFiles,
                $manifestFiles
            );
        } catch (Throwable $rollbackError) {
            bms_upgrade_remove_temp($tmpRoot);
            bms_log_admin_exception('upgrade-install', $e);
            bms_log_admin_exception('upgrade-rollback', $rollbackError);
            throw new RuntimeException('Upgrade failed before database migration began and recovery of changed software could not complete. Restore the upgrade backup before trying again.');
        }
        bms_upgrade_remove_temp($tmpRoot);
        bms_log_admin_exception('upgrade-install', $e);
        throw new RuntimeException(
            'Upgrade failed before database migration began. Bonumark Stream restored only the software changed during this attempt: '
            . count($rollback['restored'] ?? []) . ' previous file(s), '
            . count($rollback['removed_new'] ?? []) . ' newly copied file(s) removed, and '
            . count($rollback['restored_obsolete'] ?? []) . ' obsolete file(s) restored.'
        );
    }

    bms_upgrade_remove_temp($tmpRoot);

    return [
        'from' => $historyFromVersion,
        'to' => $packageVersion,
        'backup' => $backupRoot,
        'migrations' => $ran,
        'removed' => $removed,
    ];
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
    if (!is_dir($upgrades) && !@mkdir($upgrades, 0755, true) && !is_dir($upgrades)) {
        return '';
    }
    [$fraction, $seconds] = explode(' ', microtime());
    $seconds = (int)$seconds;
    $micro = (int)substr($fraction, 2, 6);
    for ($attempt = 0; $attempt < 1000; $attempt++) {
        $path = $upgrades . '/' . date('Ymd-His', $seconds) . '-' . sprintf('%06d', $micro) . $suffix;
        // mkdir() fails when the folder exists, so only one backup gets it.
        if (@mkdir($path, 0755)) {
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
 * left alone. The folders named in $keep, such as the backup of the upgrade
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
    foreach (array_slice($names, bms_upgrade_backups_kept()) as $name) {
        if (isset($protected[$name])) {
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
 * where the site has none, remove repository files that release packages no
 * longer include, and keep only the newest upgrade backups.
 *
 * @return array{media_rules:array{status:string,backup:string}, theme_rules:array{status:string,backup:string}, server_rules:array{installed:list<string>,failed:array<string,string>}, root_files:array{installed:list<string>,failed:array<string,string>}, repository_only:array{removed:list<string>,failed:list<string>,backup:string}, backups:array{removed:list<string>,failed:list<string>}}
 */
function bms_upgrade_finish_site_files(string $backupRoot = ''): array
{
    $result = ['media_rules' => ['status' => 'unavailable', 'backup' => ''], 'theme_rules' => ['status' => 'unavailable', 'backup' => ''], 'server_rules' => ['installed' => [], 'failed' => []], 'root_files' => ['installed' => [], 'failed' => []], 'repository_only' => ['removed' => [], 'failed' => [], 'backup' => ''], 'backups' => ['removed' => [], 'failed' => []]];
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
