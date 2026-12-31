<?php

/**
 * Folders and files: the site's paths, the folders it writes to, the files
 * a release package manages, and writing and deleting files.
 * functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

function bms_root_path(string $path = ''): string
{
    return dirname(__DIR__) . ($path ? '/' . ltrim($path, '/') : '');
}

function bms_public_path(string $path = ''): string
{
    $configured = trim((string)bms_setting_or_config('public_path'));
    $publicRoot = $configured !== '' ? rtrim($configured, '/\\') : dirname(dirname(__DIR__));
    return $publicRoot . ($path ? '/' . ltrim($path, '/') : '');
}

/**
 * A file or folder named for the owner by its place inside the site, such
 * as _bonumark_stream/backups/upgrades/20260101-120000, never by the server
 * folders around the site. A path outside the site, such as the system
 * temporary folder, is named by its last part only.
 */
function bms_site_path_label(string $path): string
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

function bms_content_path(string $path = ''): string
{
    return bms_root_path('content' . ($path ? '/' . ltrim($path, '/') : ''));
}

/**
 * Return the runtime directories Bonumark Stream expects the PHP process to
 * be able to create and write during normal operation.
 *
 * Installer provisioning and System Check diagnostics intentionally share
 * this definition so hosting requirements cannot silently drift apart.
 *
 * Earlier versions also created _bonumark_stream/content/versions/, which
 * no published release since v0.3.2 writes to, and tmp/static-site-exports/,
 * which exports no longer use. Neither is created now. A Markdown or Full
 * export still carries any files left in content/versions/, and the cleanup
 * of stale temporary files still clears old exports from
 * tmp/static-site-exports/.
 *
 * @return array<string,array{label:string,relative_path:string,path:string,purpose:string}>
 */
function bms_runtime_directory_definitions(): array
{
    return [
        'private_data' => [
            'label' => 'Private data writable',
            'relative_path' => '_bonumark_stream/data',
            'path' => bms_root_path('data'),
            'purpose' => 'Private application runtime data.',
        ],
        'private_tmp' => [
            'label' => 'Private temporary storage writable',
            'relative_path' => '_bonumark_stream/tmp',
            'path' => bms_root_path('tmp'),
            'purpose' => 'Locks, rate limits, theme staging, profile exports, and other temporary runtime files.',
        ],
        'temporary_exports' => [
            'label' => 'Temporary export storage writable',
            'relative_path' => '_bonumark_stream/tmp/exports',
            'path' => bms_root_path('tmp/exports'),
            'purpose' => 'Temporary package export files.',
        ],
        'upgrade_temp' => [
            'label' => 'Upgrade temp writable',
            'relative_path' => '_bonumark_stream/tmp/upgrades',
            'path' => bms_root_path('tmp/upgrades'),
            'purpose' => 'Admin ZIP upgrade extraction and validation.',
        ],
        'upgrade_backups' => [
            'label' => 'Upgrade backups writable',
            'relative_path' => '_bonumark_stream/backups/upgrades',
            'path' => bms_root_path('backups/upgrades'),
            'purpose' => 'Pre-upgrade software backups.',
        ],
        'import_staging' => [
            'label' => 'Import staging writable',
            'relative_path' => '_bonumark_stream/import-staging',
            'path' => bms_root_path('import-staging'),
            'purpose' => 'Private media and archive staging during imports.',
        ],
        'public_media' => [
            'label' => 'Public media writable',
            'relative_path' => 'media',
            'path' => bms_public_path('media'),
            'purpose' => 'Validated public uploads and generated media variants.',
        ],
    ];
}

/**
 * Report runtime-directory state without changing the filesystem.
 *
 * @return array<string,array{label:string,relative_path:string,path:string,purpose:string,exists:bool,writable:bool}>
 */
function bms_runtime_directory_status(): array
{
    $results = [];
    foreach (bms_runtime_directory_definitions() as $key => $definition) {
        $path = (string)$definition['path'];
        $exists = is_dir($path);
        $results[$key] = $definition + [
            'exists' => $exists,
            'writable' => $exists && is_writable($path),
        ];
    }
    return $results;
}

/**
 * Make the folder $folder, and those above it, where they aren't there yet;
 * whether it is there afterwards. Two requests can need one at the same
 * moment, and mkdir() then fails in the one that comes second, also when the
 * other has only made a folder above, and the last one isn't there yet. So it
 * is tried again, once for each folder on the way. The last try says in PHP's
 * log why it failed, unless the caller has put an @ before this function.
 */
function bms_make_folder(string $folder, int $mode = 0755): bool
{
    for ($tries = substr_count(str_replace('\\', '/', $folder), '/'); $tries > 0; $tries--) {
        clearstatcache(true, $folder);
        if (is_dir($folder) || @mkdir($folder, $mode, true)) {
            return true;
        }
    }
    clearstatcache(true, $folder);
    return is_dir($folder) || mkdir($folder, $mode, true) || is_dir($folder);
}

/**
 * Create missing runtime directories and report their current write state.
 *
 * @return array<string,array{label:string,relative_path:string,path:string,purpose:string,exists:bool,writable:bool,created:bool}>
 */
function bms_ensure_runtime_directories(): array
{
    $created = [];
    foreach (bms_runtime_directory_definitions() as $key => $definition) {
        $path = (string)$definition['path'];
        $created[$key] = false;
        if (!is_dir($path)) {
            $created[$key] = @bms_make_folder($path);
        }
    }

    $results = [];
    foreach (bms_runtime_directory_status() as $key => $status) {
        $results[$key] = $status + ['created' => !empty($created[$key])];
    }
    return $results;
}

/**
 * The extensions a web server may run a file by. A server that maps an
 * extension to a handler, as Apache's AddHandler does, runs a file whose
 * name holds one anywhere, so neither x.php.css nor report.php.pdf is ever
 * put in a theme's folders or in media/ (bms_path_has_script_extension()).
 * The shipped server rules for those folders name the same extensions.
 *
 * @return list<string>
 */
function bms_script_file_extensions(): array
{
    return ['php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'cgi', 'pl'];
}

/**
 * Whether a name in $path, a file's or a folder's, holds one of
 * bms_script_file_extensions() anywhere after its first dot, in any letter
 * case: x.php.css, images/logo.PHP.png and a.phtml/b.css all do.
 */
function bms_path_has_script_extension(string $path): bool
{
    $extensions = array_flip(bms_script_file_extensions());
    foreach (explode('/', str_replace('\\', '/', $path)) as $name) {
        $parts = explode('.', strtolower($name));
        array_shift($parts);
        foreach ($parts as $part) {
            if (isset($extensions[$part])) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Return true when a relative path is package-managed application software.
 * Runtime/owner data and public uploads are intentionally outside this set.
 */
function bms_package_managed_software_path(string $relative): bool
{
    $relative = str_replace('\\', '/', ltrim(trim($relative), '/'));
    if ($relative === '') {
        return false;
    }

    foreach (['admin/', 'api/', 'assets/', 'docs/', 'scripts/', '_bonumark_stream/app/', '_bonumark_stream/migrations/', '_bonumark_stream/themes/', '_bonumark_stream/tools/'] as $prefix) {
        if (str_starts_with($relative, $prefix)) {
            return true;
        }
    }

    return isset(bms_package_managed_files()[$relative]);
}

/**
 * The package-managed files outside the folders above: each file at the
 * root and directly in _bonumark_stream/ that a release package holds, and
 * media/.htaccess. scripts/smoke-test.php checks this list against the files
 * a package holds, both ways.
 *
 * @return array<string,true>
 */
function bms_package_managed_files(): array
{
    return [
        '.htaccess' => true,
        '.gitignore' => true,
        'CHANGELOG.md' => true,
        'CONTRIBUTING.md' => true,
        'LICENSE' => true,
        'NOTICE' => true,
        'README.md' => true,
        'SECURITY.md' => true,
        'VERSION' => true,
        'account.php' => true,
        'analytics.php' => true,
        'comments.php' => true,
        'index.php' => true,
        'install.php' => true,
        'manifest.php' => true,
        // The media folder is owner data. Only its server rules file is package-managed.
        'media/.htaccess' => true,
        'page.php' => true,
        'pwa-icon.php' => true,
        'profile.php' => true,
        'profile-export.php' => true,
        'search.php' => true,
        'stream-like.php' => true,
        'sw.js' => true,
        '_bonumark_stream/.htaccess' => true,
        '_bonumark_stream/CHANGELOG.md' => true,
        '_bonumark_stream/PACKAGE.json' => true,
        '_bonumark_stream/RELEASE-MANIFEST.json' => true,
        '_bonumark_stream/VERSION' => true,
        '_bonumark_stream/config.sample.php' => true,
        '_bonumark_stream/migrations/README.md' => true,
        '_bonumark_stream/themes/README.md' => true,
    ];
}

/**
 * Return package-managed file paths recorded by the installed release manifest.
 *
 * @return list<string>
 */
function bms_installed_release_manifest_paths(): array
{
    $manifestPath = bms_root_path('RELEASE-MANIFEST.json');
    if (!is_file($manifestPath)) {
        return [];
    }

    $manifest = json_decode((string)@file_get_contents($manifestPath), true);
    if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
        return [];
    }

    $paths = [];
    foreach ($manifest['files'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $relative = str_replace('\\', '/', ltrim(trim((string)($entry['path'] ?? '')), '/'));
        if ($relative !== '' && bms_package_managed_software_path($relative)) {
            $paths[$relative] = true;
        }
    }

    // The manifest validates the package but is intentionally not self-listed.
    $paths['_bonumark_stream/RELEASE-MANIFEST.json'] = true;
    $paths = array_keys($paths);
    sort($paths);
    return $paths;
}

function bms_nearest_existing_parent_directory(string $path): string
{
    $candidate = dirname($path);
    while ($candidate !== '' && $candidate !== '.' && !is_dir($candidate)) {
        $parent = dirname($candidate);
        if ($parent === $candidate) {
            break;
        }
        $candidate = $parent;
    }
    return is_dir($candidate) ? $candidate : '';
}

function bms_write_file(string $path, string $contents): void
{
    $dir = dirname($path);
    if (!bms_make_folder($dir)) {
        throw new RuntimeException('Could not create the folder ' . bms_site_path_label($dir) . '. Check that its parent folder is writable.');
    }
    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException('Could not write ' . bms_site_path_label($path) . '. Check that its folder is writable and the server has free space.');
    }
}

/**
 * Write $contents to $path, a file that only some accounts may read, such as
 * config.php, so that it is never readable by more accounts than $mode
 * allows, not even while it is written. A new file takes the umask's mode,
 * often 0644, until its mode is changed, and an account that opens it in
 * that moment keeps reading what is written into it afterwards. So the
 * contents go into a new file in the same folder, made at 0600 (tempnam()),
 * which gets $mode once written and is then renamed to $path, replacing any
 * file there in one step. Nothing else ever exists at $path. A file system
 * that keeps no modes leaves the file as it makes it.
 */
function bms_write_private_file(string $path, string $contents, int $mode): void
{
    $dir = dirname($path);
    if (!bms_make_folder($dir)) {
        throw new RuntimeException('Could not create the folder ' . bms_site_path_label($dir) . '. Check that its parent folder is writable.');
    }
    $failed = 'Could not write ' . bms_site_path_label($path) . '. Check that its folder is writable and the server has free space.';
    $temporary = @tempnam($dir, '.bms-');
    if ($temporary === false) {
        throw new RuntimeException($failed);
    }
    // tempnam() makes the file in the system's temporary folder when it
    // cannot make it in $dir. Such a file is not used: renamed across file
    // systems, it would be copied into a new file at the umask's mode.
    $folder = realpath($dir);
    if ($folder === false || realpath(dirname($temporary)) !== $folder) {
        @unlink($temporary);
        throw new RuntimeException($failed);
    }
    try {
        if (@file_put_contents($temporary, $contents) !== strlen($contents)) {
            throw new RuntimeException($failed);
        }
        @chmod($temporary, $mode);
        if (!@rename($temporary, $path)) {
            throw new RuntimeException($failed);
        }
    } catch (Throwable $e) {
        @unlink($temporary);
        throw $e;
    }
}
