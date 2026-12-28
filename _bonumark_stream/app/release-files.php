<?php
/**
 * What belongs to a release, and what in a release's folders does not: the
 * files its manifest lists, the ones earlier releases shipped, and the
 * owner's own. The upgrader, System Check and scripts/deployment-check.php
 * read it here.
 *
 * The owner-run helper loads this file from the new release next to an
 * earlier version's functions, so it uses only bms_root_path() and
 * bms_public_path(), which every supported version has.
 */

declare(strict_types=1);

if (!function_exists('bms_root_path')) {
    require_once __DIR__ . '/functions.php';
}

/**
 * The files a release manifest lists, as path => SHA-256 ('' where the entry
 * holds no valid one). The manifest does not list itself. Empty when the
 * file is missing or is no manifest.
 *
 * @return array<string,string>
 */
function bms_release_manifest_files(string $manifestPath): array
{
    $manifest = is_file($manifestPath) ? json_decode((string)@file_get_contents($manifestPath), true) : null;
    $files = [];
    foreach (is_array($manifest) && is_array($manifest['files'] ?? null) ? $manifest['files'] : [] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $relative = ltrim(trim(str_replace('\\', '/', (string)($entry['path'] ?? ''))), '/');
        $hash = strtolower(trim((string)($entry['sha256'] ?? '')));
        if ($relative !== '') {
            $files[$relative] = preg_match('/^[a-f0-9]{64}$/', $hash) === 1 ? $hash : '';
        }
    }
    return $files;
}

/** The folders that hold a release's software and nothing the site makes. */
function bms_release_software_folders(): array
{
    return ['admin/', 'api/', 'assets/', 'docs/', 'scripts/', '_bonumark_stream/app/', '_bonumark_stream/migrations/', '_bonumark_stream/themes/', '_bonumark_stream/tools/'];
}

/**
 * Whether an upgrade may install, replace or remove a release's file at
 * $relative: in the software folders, at the site root, or directly in
 * _bonumark_stream/. The site's own data never is: config.php,
 * installed.lock, media/ and uploads/ (media/.htaccess is brought by the
 * step that finishes an upgrade), and every other folder of
 * _bonumark_stream/. Nor are the repository files release packages once
 * held, which that step removes.
 */
function bms_release_software_path(string $relative): bool
{
    foreach (bms_release_software_folders() as $folder) {
        if (str_starts_with($relative, $folder)) {
            return true;
        }
    }
    $file = str_starts_with($relative, '_bonumark_stream/') ? substr($relative, strlen('_bonumark_stream/')) : $relative;
    return $file !== '' && !str_contains($file, '/')
        && !in_array($relative, ['_bonumark_stream/config.php', '_bonumark_stream/installed.lock', '_bonumark_stream/setup-key.php', 'CLAUDE.md', '.gitattributes'], true);
}

/**
 * The files a release from v0.5.0 on shipped in the software folders that
 * this one does not: every path the packages of the public releases and of
 * the delivered builds (BUILDS.json) held. A site can still have one where a
 * manual deployment only copied files over it. When a release drops a file,
 * its path goes here.
 *
 * @return list<string>
 */
function bms_release_retired_files(): array
{
    return [
        '_bonumark_stream/themes/default/assets/css/theme.css',
        '_bonumark_stream/themes/default/assets/images/screenshot.png',
        '_bonumark_stream/themes/default/assets/images/screenshot.svg',
        'assets/sitemap.css',
        'assets/stream.css',
        'assets/themes/default/assets/images/screenshot.svg',
        'docs/HISTORY.md',
        'docs/PAGE-CREATION-ATOMICITY.md',
        'docs/WORK-33-KNOWN-ISSUES.md',
        'docs/WORK-35-CACHE-CLEANUP-CONTRACT.md',
        'docs/WORK-36-REVOCATION-CONFIRMATION.md',
        'docs/WORK-37-PAGE-RESTORATION.md',
        'docs/development/next-release-core.md',
        'docs/releases/v0.8.0.md',
        'docs/releases/v0.8.4.md',
        'docs/releases/v0.8.5.md',
        'docs/releases/v0.8.6.md',
        'scripts/account-security-runtime-test.php',
        'scripts/account-security-test.php',
        'scripts/account-upgrade-test.php',
        'scripts/activitypub-admin-ui-test.php',
        'scripts/activitypub-cache-cleanup-test.php',
        'scripts/activitypub-following-test.php',
        'scripts/activitypub-foundation-test.php',
        'scripts/activitypub-inbox-limits-test.php',
        'scripts/activitypub-interactions-test.php',
        'scripts/activitypub-owner-test.php',
        'scripts/activitypub-read-only-test.php',
        'scripts/activitypub-security-test.php',
        'scripts/admin-comments-management-runtime-test.php',
        'scripts/admin-comments-runtime-test.php',
        'scripts/admin-content-runtime-test.php',
        'scripts/admin-dashboard-runtime-test.php',
        'scripts/admin-media-runtime-test.php',
        'scripts/admin-navigation-runtime-test.php',
        'scripts/admin-pages-runtime-test.php',
        'scripts/admin-revocation-browser-test.cjs',
        'scripts/admin-revocation-runtime-test.php',
        'scripts/admin-settings-detail-runtime-test.php',
        'scripts/admin-settings-runtime-test.php',
        'scripts/admin-system-browser-test.cjs',
        'scripts/admin-system-runtime-test.php',
        'scripts/api-database-smoke-test.php',
        'scripts/api-test-server-integration-test.php',
        'scripts/api-test-server-negative-test.php',
        'scripts/api-test-server-test.php',
        'scripts/api-test-server.php',
        'scripts/composer-mount-test.js',
        'scripts/content-portability-test.php',
        'scripts/database-smoke-test.php',
        'scripts/export-archive-runtime-test.php',
        'scripts/export-import-roundtrip-runtime-test.php',
        'scripts/fixtures/activitypub-cache-cleanup-baseline.php',
        'scripts/fixtures/api-server-baseline.php',
        'scripts/fixtures/declarative-themes/profile-editorial/README.md',
        'scripts/fixtures/declarative-themes/profile-editorial/assets/css/theme.css',
        'scripts/fixtures/declarative-themes/profile-editorial/assets/images/screenshot.png',
        'scripts/fixtures/declarative-themes/profile-editorial/assets/images/screenshot.svg',
        'scripts/fixtures/declarative-themes/profile-editorial/layouts/home.json',
        'scripts/fixtures/declarative-themes/profile-editorial/layouts/profile.json',
        'scripts/fixtures/declarative-themes/profile-editorial/layouts/site-header.json',
        'scripts/fixtures/declarative-themes/profile-editorial/layouts/stream-card.json',
        'scripts/fixtures/declarative-themes/profile-editorial/theme.json',
        'scripts/fixtures/declarative-themes/profile-split/README.md',
        'scripts/fixtures/declarative-themes/profile-split/assets/css/theme.css',
        'scripts/fixtures/declarative-themes/profile-split/assets/images/screenshot.png',
        'scripts/fixtures/declarative-themes/profile-split/assets/images/screenshot.svg',
        'scripts/fixtures/declarative-themes/profile-split/layouts/home.json',
        'scripts/fixtures/declarative-themes/profile-split/layouts/profile.json',
        'scripts/fixtures/declarative-themes/profile-split/layouts/site-header.json',
        'scripts/fixtures/declarative-themes/profile-split/layouts/stream-card.json',
        'scripts/fixtures/declarative-themes/profile-split/theme.json',
        'scripts/fixtures/page-creation-test-support.php',
        'scripts/fixtures/page-restore-test-support.php',
        'scripts/fixtures/revocation-state.php',
        'scripts/fixtures/v0.4.x-initial-schema.php',
        'scripts/installer-setup-key-runtime-test.php',
        'scripts/markdown-link-test.js',
        'scripts/migration-recovery-smoke-test.php',
        'scripts/page-creation-browser-test.cjs',
        'scripts/page-creation-runtime-test.php',
        'scripts/page-lifecycle-runtime-test.php',
        'scripts/page-restore-runtime-test.php',
        'scripts/public-interactions-test.js',
        'scripts/public-semantics-test.php',
        'scripts/publishing-safety-scenario.php',
        'scripts/security-hardening-runtime-test.php',
        'scripts/security-hardening-test.php',
        'scripts/smoke-test.php',
        'scripts/stream-endpoint-test.js',
        'scripts/timestamp-regression-test.php',
        'scripts/unicode-metadata-test.php',
        'scripts/upgrade-finish-runtime-test.php',
    ];
}

/**
 * Compare the site's files with the installed release's manifest. Reads
 * only.
 *
 * media/.htaccess and assets/themes/.htaccess have System Check rows of
 * their own and are left out, and so are the custom themes, which upgrades
 * keep. The site's main .htaccess counts as in place while it holds this
 * release's rules whole, with lines of the owner's or the host's above or
 * below them (bms_server_rules_root_status()).
 *
 * @return array{checked:int, missing:list<string>, different:list<string>, earlier:list<string>, other:list<string>}
 *   earlier: files only an earlier release shipped; other: files no release
 *   shipped. checked is 0 when the manifest is missing or lists nothing.
 */
function bms_release_files_report(): array
{
    require_once __DIR__ . '/server-rules.php';
    $root = rtrim(str_replace('\\', '/', bms_public_path()), '/');
    $report = ['checked' => 0, 'missing' => [], 'different' => [], 'earlier' => [], 'other' => []];
    $files = bms_release_manifest_files(bms_root_path('RELEASE-MANIFEST.json'));
    if ($files === []) {
        return $report;
    }
    foreach ($files as $relative => $sha256) {
        if (!bms_release_software_path($relative) || in_array($relative, bms_server_rules_folder_files(), true)) {
            continue;
        }
        $report['checked']++;
        $path = $root . '/' . $relative;
        clearstatcache(true, $path);
        if (!is_file($path)) {
            $report['missing'][] = $relative;
        } elseif (!hash_equals($sha256, (string)@hash_file('sha256', $path))
            && ($relative !== '.htaccess' || bms_server_rules_root_status((string)@file_get_contents($path)) !== 'own_lines')) {
            $report['different'][] = $relative;
        }
    }
    return array_merge($report, bms_release_other_files($root, $files));
}

/**
 * The files in a release's software folders that $files, its manifest's
 * list, does not name, apart from custom themes: those an earlier release
 * shipped, and the others, such as the owner's own. A symbolic link is
 * neither followed nor listed.
 *
 * @param array<string,mixed> $files
 * @return array{earlier:list<string>, other:list<string>}
 */
function bms_release_other_files(string $root, array $files): array
{
    $retired = array_fill_keys(bms_release_retired_files(), true);
    $found = ['earlier' => [], 'other' => []];
    foreach (bms_release_software_folders() as $folder) {
        if (!is_dir($root . '/' . rtrim($folder, '/')) || is_link($root . '/' . rtrim($folder, '/'))) {
            continue;
        }
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . rtrim($folder, '/'), FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($items as $item) {
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $item->getPathname()), strlen($root) + 1);
            if (isset($files[$relative]) || bms_release_custom_theme_path($relative, $files)) {
                continue;
            }
            $found[isset($retired[$relative]) ? 'earlier' : 'other'][] = $relative;
        }
    }
    sort($found['earlier']);
    sort($found['other']);
    return $found;
}

/**
 * Whether $relative lies in the folder of a theme that $files, a release
 * manifest's list, does not hold: an installed custom theme.
 *
 * @param array<string,mixed> $files
 */
function bms_release_custom_theme_path(string $relative, array $files): bool
{
    if (preg_match('#^(_bonumark_stream/themes|assets/themes)/([^/]+)/#', $relative, $match) !== 1) {
        return false;
    }
    foreach ($files as $file => $_) {
        if (str_starts_with((string)$file, $match[0])) {
            return false;
        }
    }
    return true;
}

/**
 * The largest release ZIP Admin → Upgrade takes on this server, in bytes:
 * 20 MB, or less where PHP's upload_max_filesize or post_max_size is. 0 where
 * PHP takes no uploads.
 */
function bms_release_upload_limit(): int
{
    if (!filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN)) {
        return 0;
    }
    $limits = [20 * 1024 * 1024];
    foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
        $bytes = bms_php_ini_bytes(trim((string)ini_get($setting)));
        if ($bytes !== null && $bytes > 0) {
            $limits[] = $bytes;
        }
    }
    return min($limits);
}

/**
 * The upload size a release ZIP needs room in. The packages are just under
 * 2 MB today and grow with each release.
 */
function bms_release_upload_room(): int
{
    return 3 * 1024 * 1024;
}

/** Up to $limit paths for a sentence, and how many more there are: a, b, c and 4 more. */
function bms_release_file_list(array $paths, int $limit = 5): string
{
    $more = count($paths) - $limit;
    $shown = array_slice(array_values($paths), 0, $limit);
    if ($more > 0) {
        return implode(', ', $shown) . ' and ' . $more . ' more';
    }
    $last = array_pop($shown);
    return $shown === [] ? (string)$last : implode(', ', $shown) . ' and ' . $last;
}
