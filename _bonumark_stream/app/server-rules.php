<?php
/**
 * The server rules files a release package holds: each .htaccess file, with
 * a byte-identical copy in _bonumark_stream/app/server-rules/.
 *
 * Any of them that is missing from the site is installed from that copy:
 * when the owner opens an Admin page (bms_install_missing_server_rules_for_owner()
 * in auth.php), and when an upgrade finishes (bms_upgrade_finish_site_files()).
 * A file is only ever added where none is, in a folder the site has; a file
 * that is there is never changed here, and System Check reports one that
 * could not be installed. scripts/smoke-test.php checks the list and the
 * copies against the files a package holds.
 *
 * The owner-run helper loads this file from the new release next to an
 * earlier version's functions, so it uses only helpers every supported
 * version has.
 */

declare(strict_types=1);

if (!function_exists('bms_root_path')) {
    require_once __DIR__ . '/functions.php';
}

/**
 * Site path => the name of the release's copy in app/server-rules/.
 *
 * @return array<string,string>
 */
function bms_server_rules_files(): array
{
    return [
        '.htaccess' => 'root.htaccess',
        '_bonumark_stream/.htaccess' => 'private.htaccess',
        'admin/.htaccess' => 'admin.htaccess',
        'api/v1/media/.htaccess' => 'api-v1-media.htaccess',
        'assets/themes/.htaccess' => 'theme-assets.htaccess',
        'media/.htaccess' => 'media.htaccess',
        'scripts/.htaccess' => 'scripts.htaccess',
    ];
}

/** Where a server rules file belongs on this site. */
function bms_server_rules_target(string $relative): string
{
    return str_starts_with($relative, '_bonumark_stream/')
        ? bms_root_path(substr($relative, strlen('_bonumark_stream/')))
        : bms_public_path($relative);
}

/**
 * The server rules files missing from folders the site has. One file check
 * each, so every Admin page can afford it. A path that holds something other
 * than a regular file is not missing: it is left alone.
 *
 * @return list<string>
 */
function bms_server_rules_missing(): array
{
    $missing = [];
    foreach (array_keys(bms_server_rules_files()) as $relative) {
        $target = bms_server_rules_target($relative);
        if (is_file($target)) {
            continue;
        }
        clearstatcache(true, $target);
        if (!file_exists($target) && !is_link($target) && is_dir(dirname($target))) {
            $missing[] = $relative;
        }
    }
    return $missing;
}

/**
 * Install each missing server rules file from the release's copy, through a
 * temporary file renamed into place. A copy that does not match what the
 * installed release manifest records for the file is not used.
 *
 * @return array{installed:list<string>, failed:array<string,string>}
 *   failed: path => not_writable, or unavailable when the release's copy is
 *   missing or does not match the manifest
 */
function bms_server_rules_install_missing(): array
{
    $result = ['installed' => [], 'failed' => []];
    $missing = bms_server_rules_missing();
    if ($missing === []) {
        return $result;
    }

    $recorded = [];
    $manifestPath = bms_root_path('RELEASE-MANIFEST.json');
    $manifest = is_file($manifestPath) ? json_decode((string)@file_get_contents($manifestPath), true) : null;
    foreach ((is_array($manifest) && is_array($manifest['files'] ?? null)) ? $manifest['files'] : [] as $entry) {
        if (is_array($entry)) {
            // As bms_upgrade_installed_manifest_sha256() reads it.
            $hash = strtolower(trim((string)($entry['sha256'] ?? '')));
            $recorded[str_replace('\\', '/', (string)($entry['path'] ?? ''))] = preg_match('/^[a-f0-9]{64}$/', $hash) === 1 ? $hash : '';
        }
    }

    $copies = bms_server_rules_files();
    foreach ($missing as $relative) {
        $copy = bms_root_path('app/server-rules/' . $copies[$relative]);
        $bytes = is_file($copy) && !is_link($copy) ? @file_get_contents($copy) : false;
        if (!is_string($bytes) || $bytes === ''
            || (($recorded[$relative] ?? '') !== '' && !hash_equals($recorded[$relative], hash('sha256', $bytes)))) {
            $result['failed'][$relative] = 'unavailable';
            continue;
        }
        $target = bms_server_rules_target($relative);
        $temporary = dirname($target) . '/.htaccess.' . bin2hex(random_bytes(8)) . '.tmp';
        if (!is_writable(dirname($target)) || @file_put_contents($temporary, $bytes) !== strlen($bytes)) {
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

/** A list of paths for a sentence: a, b and c. */
function bms_server_rules_list(array $paths): string
{
    $paths = array_values($paths);
    $last = array_pop($paths);
    return $paths === [] ? (string)$last : implode(', ', $paths) . ' and ' . $last;
}
