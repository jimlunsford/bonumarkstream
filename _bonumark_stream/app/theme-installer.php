<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/themes.php';
require_once __DIR__ . '/zip-entries.php';

function bms_theme_installer_remove_directory(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($path);
}

/**
 * Remove what was a theme's folder before an update, moved to $path, once the
 * new one is in its place. What can't be removed, such as a folder this
 * account can't read, stays there, and the error log names it: the update is
 * done.
 */
function bms_theme_installer_clear_replaced(string $path): void
{
    try {
        bms_theme_installer_remove_directory($path);
    } catch (Throwable $e) {
        bms_log_sanitized_exception('theme-install', $e);
    }
    clearstatcache(true, $path);
    if ($path !== '' && file_exists($path)) {
        error_log('Bonumark Stream updated a theme and could not remove all of its earlier files. Delete _bonumark_stream/tmp/' . basename($path) . ' by hand.');
    }
}

function bms_theme_installer_is_allowed_file(string $relative): bool
{
    $relative = str_replace('\\', '/', trim($relative));
    $basename = strtolower(basename($relative));
    if ($relative === '' || $basename === '') {
        return false;
    }

    if (str_starts_with($basename, '.') || $basename === '.htaccess' || str_starts_with($basename, '.user') || str_starts_with($basename, 'php.ini')) {
        return false;
    }

    if (preg_match('#(^|/)(templates?|views?|app|admin|vendor|node_modules|\.git)(/|$)#i', $relative) === 1) {
        return false;
    }

    // A name that holds a script extension anywhere, as x.php.css does.
    if (bms_path_has_script_extension($relative)) {
        return false;
    }

    if (in_array($basename, ['license', 'copying', 'notice'], true)) {
        return true;
    }

    $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
    $allowed = ['json', 'md', 'txt', 'css', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'woff', 'woff2', 'ico'];
    return in_array($extension, $allowed, true);
}

function bms_theme_installer_is_svg_file(string $relative): bool
{
    $relative = str_replace('\\', '/', trim($relative));
    return in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), ['svg', 'svgz'], true);
}

/**
 * Extract a theme package with the shared ZIP checks (zip-entries.php): at
 * most 250 entries, 5 MiB an entry and 15 MiB in all, names of at most 240
 * characters and 10 folders deep; no SVG, and only the files a theme may
 * hold, both before and after extraction.
 */
function bms_theme_installer_safe_extract(ZipArchive $zip, string $destination): void
{
    bms_zip_safe_extract($zip, $destination, [
        'max_entries' => 250,
        'max_entry_bytes' => 5 * 1024 * 1024,
        'max_total_bytes' => 15 * 1024 * 1024,
        'max_name_length' => 240,
        'max_depth' => 10,
        'messages' => [
            'count' => 'Theme package has an unsafe number of files.',
            'name' => 'Unsafe ZIP path detected.',
            'path' => 'Theme package contains paths that are too deep or too long.',
            'link' => 'Theme package contains a symbolic link, which is not allowed.',
            'entry_size' => 'Theme package contains a file larger than the allowed limit.',
            'total_size' => 'Theme package expands beyond the allowed size limit.',
            'extract' => 'Could not extract the theme package.',
            'extracted_link' => 'Theme package extracted a symbolic link, which is not allowed.',
        ],
    ], static function (string $name): void {
        if (str_ends_with($name, '/')) {
            return;
        }
        if (bms_theme_installer_is_svg_file($name)) {
            throw new RuntimeException(bms_theme_svg_not_allowed_message(trim($name, '/')));
        }
        if (!bms_theme_installer_is_allowed_file($name)) {
            throw new RuntimeException('Theme package contains a file type or path that is not allowed: ' . basename($name));
        }
    }, static function (string $relative): void {
        if (!bms_theme_installer_is_allowed_file($relative)) {
            throw new RuntimeException('Theme package extracted a file that is not allowed: ' . basename($relative));
        }
    });
}

function bms_theme_installer_find_manifest_candidates(string $extractRoot): array
{
    $candidates = [];
    $extractRoot = rtrim($extractRoot, '/\\');

    if (is_file($extractRoot . '/theme.json')) {
        $candidates[] = [
            'manifest' => $extractRoot . '/theme.json',
            'private_root' => $extractRoot,
            'public_root' => $extractRoot,
            'package_root' => $extractRoot,
        ];
    }

    foreach (array_diff(scandir($extractRoot) ?: [], ['.', '..']) as $child) {
        $path = $extractRoot . '/' . $child;
        if (is_dir($path) && is_file($path . '/theme.json')) {
            $candidates[] = [
                'manifest' => $path . '/theme.json',
                'private_root' => $path,
                'public_root' => $path,
                'package_root' => $path,
            ];
        }
    }

    $privateThemesRoot = $extractRoot . '/_bonumark_stream/themes';
    if (is_dir($privateThemesRoot)) {
        foreach (array_diff(scandir($privateThemesRoot) ?: [], ['.', '..']) as $entry) {
            $privateRoot = $privateThemesRoot . '/' . $entry;
            if (!is_dir($privateRoot) || !is_file($privateRoot . '/theme.json')) {
                continue;
            }
            $candidates[] = [
                'manifest' => $privateRoot . '/theme.json',
                'private_root' => $privateRoot,
                'public_root' => $extractRoot . '/assets/themes/' . $entry,
                'package_root' => $extractRoot,
            ];
        }
    }

    return $candidates;
}

function bms_theme_installer_asset_source_candidates(string $packageRoot, string $privateRoot, string $publicRoot, string $asset): array
{
    $asset = ltrim(str_replace('\\', '/', $asset), '/');
    return array_values(array_unique([
        rtrim($publicRoot, '/\\') . '/' . $asset,
        rtrim($privateRoot, '/\\') . '/assets/' . $asset,
        rtrim($privateRoot, '/\\') . '/' . $asset,
        rtrim($packageRoot, '/\\') . '/assets/' . $asset,
        rtrim($packageRoot, '/\\') . '/' . $asset,
    ]));
}

function bms_theme_installer_copy_file(string $source, string $destination): void
{
    if (!is_file($source)) {
        throw new RuntimeException('Theme package is missing a required file: ' . basename($destination));
    }
    $dir = dirname($destination);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Could not create a theme install directory for ' . basename($destination) . '.');
    }
    if (!copy($source, $destination)) {
        throw new RuntimeException('Could not copy theme file: ' . basename($source));
    }
}

function bms_theme_installer_copy_optional_doc_files(string $sourceRoot, string $destinationRoot): void
{
    foreach (['README.md', 'README.txt', 'LICENSE', 'LICENSE.txt', 'CHANGELOG.md'] as $file) {
        $source = rtrim($sourceRoot, '/\\') . '/' . $file;
        if (is_file($source)) {
            bms_theme_installer_copy_file($source, rtrim($destinationRoot, '/\\') . '/' . $file);
        }
    }
}

function bms_theme_installer_manifest_asset_refs(array $manifest): array
{
    $refs = [];
    $assets = is_array($manifest['assets'] ?? null) ? $manifest['assets'] : [];
    foreach (['css', 'images', 'fonts'] as $type) {
        foreach ((array)($assets[$type] ?? []) as $asset) {
            $asset = bms_theme_asset_reference((string)$asset);
            if ($asset !== '') {
                $refs[] = $asset;
            }
        }
    }
    $screenshot = bms_theme_asset_reference((string)($manifest['screenshot'] ?? ''));
    if ($screenshot !== '') {
        $refs[] = $screenshot;
    }
    return array_values(array_unique($refs));
}

function bms_theme_installer_manifest_layout_refs(array $manifest): array
{
    $refs = [];
    foreach ((array)($manifest['layouts'] ?? []) as $surface => $layout) {
        $surface = strtolower(trim((string)$surface));
        $layout = bms_theme_layout_reference((string)$layout);
        if ($surface !== '' && $layout !== '') {
            $refs[$surface] = $layout;
        }
    }
    return $refs;
}

function bms_theme_installer_install_candidate(array $candidate, bool $replaceExisting = false, bool $activate = false): array
{
    $manifest = bms_read_theme_manifest_file((string)$candidate['manifest']);
    if (!is_array($manifest)) {
        throw new RuntimeException('The uploaded theme has an invalid theme.json manifest.');
    }

    $slug = bms_theme_slug_or_empty((string)($manifest['slug'] ?? ''));
    if ($slug === '' || !preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $slug)) {
        throw new RuntimeException('The uploaded theme slug is missing or invalid.');
    }

    if (bms_public_theme_is_bundled($slug)) {
        throw new RuntimeException('Protected themes cannot be replaced through the theme uploader. Use a different theme slug.');
    }

    bms_public_theme_cleanup_retired_bundled_leftovers();

    $privateRoot = rtrim((string)$candidate['private_root'], '/\\');
    $publicRoot = rtrim((string)$candidate['public_root'], '/\\');
    $packageRoot = rtrim((string)$candidate['package_root'], '/\\');

    $assetStage = bms_root_path('tmp/theme-install-assets-' . bin2hex(random_bytes(4)));
    $privateStage = bms_root_path('tmp/theme-install-private-' . bin2hex(random_bytes(4)));
    $targetPrivate = bms_themes_path($slug);
    $targetAssets = bms_public_theme_asset_path($slug);
    $backupPrivate = '';
    $backupAssets = '';
    $installedPrivate = false;
    $installedAssets = false;

    try {
        $svgAssets = bms_theme_manifest_svg_assets($manifest);
        if ($svgAssets) {
            throw new RuntimeException(bms_theme_svg_not_allowed_message($svgAssets[0]));
        }
        $manifestErrors = is_array($manifest['manifest_errors'] ?? null) ? $manifest['manifest_errors'] : [];
        if ($manifestErrors) {
            throw new RuntimeException('Theme manifest did not pass validation: ' . implode(' ', $manifestErrors));
        }
        $layoutErrors = bms_theme_layout_file_errors($manifest, $privateRoot);
        if ($layoutErrors) {
            throw new RuntimeException('Theme layout did not pass validation: ' . implode(' ', $layoutErrors));
        }

        if (!is_dir($privateStage) && !mkdir($privateStage, 0755, true)) {
            throw new RuntimeException('Could not prepare theme install staging area.');
        }
        if (!is_dir($assetStage) && !mkdir($assetStage, 0755, true)) {
            throw new RuntimeException('Could not prepare theme asset staging area.');
        }

        bms_theme_installer_copy_file($privateRoot . '/theme.json', $privateStage . '/theme.json');
        bms_theme_installer_copy_optional_doc_files($privateRoot, $privateStage);

        foreach (bms_theme_installer_manifest_layout_refs($manifest) as $layout) {
            bms_theme_installer_copy_file($privateRoot . '/' . $layout, $privateStage . '/' . $layout);
        }

        foreach (bms_theme_installer_manifest_asset_refs($manifest) as $asset) {
            $source = '';
            foreach (bms_theme_installer_asset_source_candidates($packageRoot, $privateRoot, $publicRoot, $asset) as $candidatePath) {
                if (is_file($candidatePath)) {
                    $source = $candidatePath;
                    break;
                }
            }
            if ($source === '') {
                throw new RuntimeException('Theme package is missing a declared asset: ' . $asset);
            }
            bms_theme_installer_copy_file($source, $assetStage . '/' . $asset);
        }

        $health = bms_public_theme_package_health_at_paths($manifest, $privateStage, $assetStage);
        if (empty($health['valid'])) {
            $errors = is_array($health['errors'] ?? null) ? $health['errors'] : ['Theme did not pass validation.'];
            throw new RuntimeException('Theme did not pass validation: ' . implode(' ', $errors));
        }

        if ((file_exists($targetPrivate) || file_exists($targetAssets)) && !$replaceExisting) {
            throw new RuntimeException('A theme with this slug already exists. Check Update this theme if it already exists to install an update.');
        }

        if ($replaceExisting) {
            if (is_dir($targetPrivate)) {
                $backupPrivate = bms_root_path('tmp/theme-backup-private-' . $slug . '-' . bin2hex(random_bytes(4)));
                if (!rename($targetPrivate, $backupPrivate)) {
                    throw new RuntimeException('Could not prepare existing theme metadata backup.');
                }
            }
            if (is_dir($targetAssets)) {
                $backupAssets = bms_root_path('tmp/theme-backup-assets-' . $slug . '-' . bin2hex(random_bytes(4)));
                if (!rename($targetAssets, $backupAssets)) {
                    throw new RuntimeException('Could not prepare existing theme asset backup.');
                }
            }
        }

        if (!is_dir(dirname($targetPrivate)) && !mkdir(dirname($targetPrivate), 0755, true)) {
            throw new RuntimeException('Could not create theme directory.');
        }
        if (!is_dir(dirname($targetAssets)) && !mkdir(dirname($targetAssets), 0755, true)) {
            throw new RuntimeException('Could not create public theme asset directory.');
        }

        if (!rename($privateStage, $targetPrivate)) {
            throw new RuntimeException('Could not install theme metadata.');
        }
        $installedPrivate = true;
        if (!rename($assetStage, $targetAssets)) {
            throw new RuntimeException('Could not install theme assets.');
        }
        $installedAssets = true;

        $installed = bms_read_theme_manifest($slug);
        if (!is_array($installed)) {
            throw new RuntimeException('Installed theme manifest could not be read.');
        }
        $installedHealth = bms_public_theme_package_health($installed);
        if (empty($installedHealth['valid'])) {
            throw new RuntimeException('Installed theme did not pass final validation.');
        }

        bms_theme_installer_clear_replaced($backupPrivate);
        bms_theme_installer_clear_replaced($backupAssets);

        if ($activate) {
            bms_set_setting('active_public_theme', $slug);
        }

        return [
            'slug' => $slug,
            'name' => (string)($installed['name'] ?? $slug),
            'version' => (string)$installed['version'],
            'activated' => $activate,
        ];
    } catch (Throwable $e) {
        bms_theme_installer_remove_directory($privateStage);
        bms_theme_installer_remove_directory($assetStage);
        if ($installedPrivate) {
            bms_theme_installer_remove_directory($targetPrivate);
        }
        if ($installedAssets) {
            bms_theme_installer_remove_directory($targetAssets);
        }
        if ($backupPrivate !== '' && is_dir($backupPrivate) && !is_dir($targetPrivate)) {
            @rename($backupPrivate, $targetPrivate);
        }
        if ($backupAssets !== '' && is_dir($backupAssets) && !is_dir($targetAssets)) {
            @rename($backupAssets, $targetAssets);
        }
        throw $e;
    } finally {
        bms_public_theme_files_changed();
    }
}

function bms_install_public_theme_zip(array $file, bool $replaceExisting = false, bool $activate = false): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Theme ZIP installation requires the PHP Zip extension.');
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Theme upload failed.');
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    $name = (string)($file['name'] ?? 'theme.zip');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Theme upload is missing.');
    }
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
        throw new RuntimeException('Theme packages must be uploaded as ZIP files.');
    }

    $extractRoot = bms_root_path('tmp/theme-upload-' . bin2hex(random_bytes(6)));
    if (!mkdir($extractRoot, 0755, true)) {
        throw new RuntimeException('Could not prepare theme upload directory.');
    }

    $zip = new ZipArchive();
    $zipOpen = false;
    try {
        if ($zip->open($tmp) !== true) {
            throw new RuntimeException('Could not open the uploaded theme ZIP.');
        }
        $zipOpen = true;
        bms_theme_installer_safe_extract($zip, $extractRoot);
        // Close exactly once. A second close throws and would replace the
        // validation error the owner needs to see.
        $zipOpen = false;
        $zip->close();

        $candidates = bms_theme_installer_find_manifest_candidates($extractRoot);
        if (!$candidates) {
            throw new RuntimeException('Theme package must contain a theme.json manifest.');
        }
        if (count($candidates) > 1) {
            throw new RuntimeException('Theme package contains multiple theme.json manifests. Upload one theme at a time.');
        }

        return bms_theme_installer_install_candidate($candidates[0], $replaceExisting, $activate);
    } finally {
        if ($zipOpen) {
            $zip->close();
        }
        bms_theme_installer_remove_directory($extractRoot);
    }
}
