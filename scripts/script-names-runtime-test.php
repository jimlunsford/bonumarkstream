<?php
/**
 * Script names in themes and media: HTTP regression test (Work 66A).
 *
 * A file whose name holds a script extension anywhere (.php, .php3 to .php8,
 * .phtml, .pht, .phps, .phar, .cgi, .pl), such as style.php.css or
 * report.php.pdf, never enters a theme or the media folder:
 *
 * - Admin → Install Theme refuses a theme ZIP that holds such a name, for
 *   each of those extensions and as a folder's name, names the file, and
 *   installs nothing. The same theme without it installs.
 * - Theme Health lists such a file in an installed theme as an error. An
 *   active theme that holds one is not used while it does: public pages
 *   use Midnight Ledger, Admin → Themes shows Midnight Ledger as active,
 *   and the site keeps the theme as its choice, so public pages use it
 *   again once the file is gone, as docs/THEMING.md says (Work 66H).
 * - Install Theme refuses a package that holds a file of a type a theme
 *   cannot hold, such as a .ttf font, and leaves out an undeclared file of
 *   a type it can hold, as docs/THEMING.md says (Work 66H).
 * - A Full export whose media library holds such files, as a site of an
 *   earlier version may, imports through Admin → Import with every other
 *   file of its library. The preview names each such file as skipped, and
 *   none of them reaches media/. The step that restores a library file
 *   refuses such a name on its own too.
 *
 * BMS_SCRIPT_NAMES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_SCRIPT_NAMES_TEST_SOURCE') ?: dirname(__DIR__);
const SN_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'cgi', 'pl'];
const SN_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII=';

/** A ZIP of name => bytes, as bytes. */
function sn_zip(array $files): string
{
    $path = bts_temp_file('script-names-zip', '.zip');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build a test ZIP.');
    }
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    @unlink($path);
    return $bytes;
}

/** A valid theme package for $slug, with $extra files added. */
function sn_theme(string $slug, array $extra = []): string
{
    return sn_zip(array_merge([
        $slug . '/theme.json' => (string)json_encode([
            'name' => 'Script Names ' . $slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'Bonumark test',
            'description' => 'Disposable theme for the script names test.', 'screenshot' => 'assets/images/screenshot.png',
            'assets' => ['css' => ['assets/css/theme.css'], 'images' => ['assets/images/screenshot.png'], 'fonts' => []],
        ], JSON_UNESCAPED_SLASHES),
        $slug . '/assets/css/theme.css' => "body { color: #000; }\n",
        $slug . '/assets/images/screenshot.png' => (string)base64_decode(SN_PNG),
    ], $extra));
}

/** Upload a theme ZIP through Install Theme; returns the response and the Install Theme page after it. */
function sn_install(string $site, array &$owner, string $slug, string $zip): array
{
    $page = bts_request($site, '/admin/theme-install.php', $owner);
    $upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => bts_token($page['body'])], ['files' => ['theme_zip' => [$slug . '.zip', 'application/zip', $zip]]]);
    $after = bts_request($site, '/admin/theme-install.php', $owner);
    return [$upload, html_entity_decode($after['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8')];
}

/** Every file under $folder whose name holds a script extension, relative to it. */
function sn_script_files(string $folder): array
{
    $found = [];
    if (!is_dir($folder)) {
        return $found;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen(rtrim($folder, '/')) + 1);
        foreach (explode('/', $relative) as $name) {
            $parts = explode('.', strtolower($name));
            array_shift($parts);
            if (array_intersect($parts, SN_EXTENSIONS) !== []) {
                $found[] = $relative;
                break;
            }
        }
    }
    sort($found);
    return $found;
}

$site = bts_site_start(['source' => $source]);
$root = bts_site($site)['root'];
$owner = bts_login($site);

bts_section('Install Theme refuses a script name anywhere in a package', static function () use ($site, $root, &$owner): void {
    $cases = [];
    foreach (SN_EXTENSIONS as $extension) {
        $cases[] = 'assets/css/style.' . $extension . '.css';
    }
    $cases[] = 'assets/images/logo.php.png';
    $cases[] = 'assets/fonts/body.php.woff2';
    $cases[] = 'notes.phtml.txt';
    $cases[] = 'assets/old.php/extra.css';
    $installed = [];
    foreach ($cases as $index => $path) {
        $slug = 'script-name-' . $index;
        [$upload, $after] = sn_install($site, $owner, $slug, sn_theme($slug, [$slug . '/' . $path => "body { color: #111; }\n"]));
        clearstatcache();
        $refused = $upload['status'] === 302 && str_contains($upload['location'], 'theme-install.php')
            && str_contains($after, 'Theme install failed. Theme package contains a file type or path that is not allowed: ' . basename($path));
        if (!$refused || is_dir($root . '/_bonumark_stream/themes/' . $slug) || is_dir($root . '/assets/themes/' . $slug)) {
            $installed[] = $path;
        }
    }
    bts_check($installed === [], 'Install Theme refuses each of ' . count($cases) . ' packages that hold a script name, names the file, and installs nothing'
        . ($installed === [] ? '' : ' (not refused: ' . implode(', ', $installed) . ')'));

    [$upload] = sn_install($site, $owner, 'script-name-clean', sn_theme('script-name-clean', ['script-name-clean/assets/css/php.css' => "body { color: #222; }\n", 'script-name-clean/notes.plain.txt' => "Notes.\n"]));
    clearstatcache();
    bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme.php') && is_file($root . '/assets/themes/script-name-clean/assets/css/theme.css'),
        'The same theme installs with php.css and notes.plain.txt, names that hold no script extension');
});

bts_section('Theme Health lists a script name in an installed theme', static function () use ($site, $root, &$owner): void {
    $page = static fn() => html_entity_decode(bts_request($site, '/admin/theme-details.php?slug=script-name-clean', $owner)['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $before = $page();
    bts_check(str_contains($before, 'Script Names script-name-clean') && !str_contains($before, 'Executable or script files are not allowed'), 'Theme Health finds no script file in the theme as installed');
    file_put_contents($root . '/assets/themes/script-name-clean/assets/css/extra.php.css', "body { color: #333; }\n");
    file_put_contents($root . '/_bonumark_stream/themes/script-name-clean/notes.pl.txt', "Notes.\n");
    $after = $page();
    bts_check(str_contains($after, 'Themes must be code-free. Executable or script files are not allowed: extra.php.css')
        && str_contains($after, 'Themes must be code-free. Executable or script files are not allowed: notes.pl.txt'),
        'Theme Health lists extra.php.css in the theme\'s assets and notes.pl.txt in its private folder as errors');
});

bts_section('An active theme that holds a script name is not used until the file is gone', static function () use ($site, $root, &$owner): void {
    $slug = 'script-name-active';
    [$upload] = sn_install($site, $owner, $slug, sn_theme($slug));
    $themes = bts_request($site, '/admin/theme.php', $owner);
    $activate = bts_request($site, '/admin/theme.php', $owner, ['csrf_token' => bts_token($themes['body']), 'theme_action' => 'activate', 'slug' => $slug]);
    $choice = static fn(): string => (string)bts_run($site, 'bts_out((string)$pdo->query("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key = \'active_public_theme\'")->fetchColumn());');
    $home = static function () use ($site): string {
        $jar = [];
        return bts_request($site, '/', $jar)['body'];
    };
    $uses = static fn(string $html, string $theme): bool => str_contains($html, '/assets/themes/' . $theme . '/assets/css/theme.css');
    bts_expect($upload['status'] === 302 && $activate['status'] === 302 && $choice() === $slug && $uses($home(), $slug), 'The theme installs and is activated, and the home page uses its stylesheet');

    $file = $root . '/_bonumark_stream/themes/' . $slug . '/notes.pl.txt';
    file_put_contents($file, "Notes.\n");
    $page = $home();
    bts_check(!$uses($page, $slug) && $uses($page, 'default'), 'An active theme that holds notes.pl.txt is not used: public pages use Midnight Ledger');
    bts_check($choice() === $slug, 'The site keeps the theme as its choice (active_public_theme is ' . $choice() . ')');
    $admin = html_entity_decode(bts_request($site, '/admin/theme.php', $owner)['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    bts_check(str_contains($admin, 'Active: <strong>Midnight Ledger</strong>') && str_contains($admin, 'Executable or script files are not allowed: notes.pl.txt'),
        'Admin → Themes shows Midnight Ledger as the active theme and lists the file under the theme');

    unlink($file);
    bts_check($uses($home(), $slug) && $choice() === $slug, 'Once the file is removed, public pages use the theme again, without activating it again');
});

bts_section('Install Theme refuses a file type a theme cannot hold, and leaves out an undeclared file it can hold', static function () use ($site, $root, &$owner): void {
    $installed = [];
    $refusedFiles = ['assets/fonts/body.ttf', 'assets/fonts/body.otf', 'assets/css/theme.css.map', 'assets/scss/theme.scss', 'assets/images/photo.avif', 'preview.html', '.DS_Store', 'vendor/extra.css'];
    foreach ($refusedFiles as $index => $path) {
        $slug = 'file-type-' . $index;
        [$upload, $after] = sn_install($site, $owner, $slug, sn_theme($slug, [$slug . '/' . $path => "x\n"]));
        clearstatcache();
        $refused = $upload['status'] === 302 && str_contains($upload['location'], 'theme-install.php')
            && str_contains($after, 'Theme install failed. Theme package contains a file type or path that is not allowed: ' . basename($path));
        if (!$refused || is_dir($root . '/_bonumark_stream/themes/' . $slug) || is_dir($root . '/assets/themes/' . $slug)) {
            $installed[] = $path;
        }
    }
    bts_check($installed === [], 'Install Theme refuses a package that holds a .ttf, .otf, .map, .scss, .avif or .html file, a name that starts with a dot, or a file in a vendor folder, names the file, and installs nothing'
        . ($installed === [] ? '' : ' (not refused: ' . implode(', ', $installed) . ')'));

    $slug = 'file-type-extra';
    [$upload] = sn_install($site, $owner, $slug, sn_theme($slug, [
        $slug . '/assets/css/extra.css' => "body { color: #444; }\n",
        $slug . '/assets/images/extra.png' => (string)base64_decode(SN_PNG),
        $slug . '/notes.txt' => "Notes.\n",
        $slug . '/README.md' => "# Read me\n",
    ]));
    clearstatcache();
    $private = $root . '/_bonumark_stream/themes/' . $slug;
    $public = $root . '/assets/themes/' . $slug;
    $leftOut = [];
    foreach (['assets/css/extra.css', 'assets/images/extra.png', 'notes.txt'] as $path) {
        if (is_file($private . '/' . $path) || is_file($public . '/' . $path)) {
            $leftOut[] = $path;
        }
    }
    bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme.php') && is_file($public . '/assets/css/theme.css') && is_file($private . '/README.md') && $leftOut === [],
        'Install Theme installs a package with undeclared files of types a theme may hold, and leaves those files out' . ($leftOut === [] ? '' : ' (installed: ' . implode(', ', $leftOut) . ')'));
});

bts_section('Import skips media files whose names hold a script extension', static function () use ($source, $site, &$owner): void {
    // A site of an earlier version may hold such files in its media library.
    $names = ['logo.php.png', 'report.php.pdf', 'chart.phtml.png', 'scan.phar.png', 'notes.pl.pdf'];
    bts_run($site, <<<'PHP'
        $png = (string)base64_decode($arguments['png']);
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        @mkdir(__DIR__ . '/media/2026/01', 0755, true);
        $insert = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, width, height, file_hash, privacy_status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'cleaned', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        foreach (array_merge(['photo.png'], $arguments['names']) as $name) {
            $bytes = str_ends_with($name, '.pdf') ? $pdf : $png;
            file_put_contents(__DIR__ . '/media/2026/01/' . $name, $bytes);
            $image = !str_ends_with($name, '.pdf');
            $insert->execute([$name, $name, 'media/2026/01/' . $name, $image ? 'image/png' : 'application/pdf', strlen($bytes), $image ? 1 : null, $image ? 1 : null, hash('sha256', $bytes)]);
        }
        // An export needs a post to import.
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'with-photo', 'title' => 'With a photo', 'description' => '', 'body' => "A photo.\n\n![Photo](/media/2026/01/photo.png)", 'date' => '2026-01-05', 'stream_created_at' => '2026-01-05 08:00:00'], 'published', 'with-photo.md', $owner);
        bts_out(['ok' => true]);
        PHP, ['png' => SN_PNG, 'names' => $names]);

    $form = bts_request($site, '/admin/export.php', $owner);
    $response = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    for ($steps = 1; $response['status'] === 302 && str_contains($response['location'], '/admin/export.php') && $steps < 100; $steps++) {
        $page = bts_request($site, '/admin/export.php', $owner);
        if (!str_contains($page['body'], 'name="export_action" value="continue"')) {
            break;
        }
        $response = bts_request($site, '/admin/export.php', $owner, bts_form_fields($page['body'], 'name="export_action" value="continue"'), ['timeout' => 300]);
    }
    $export = bts_temp_file('script-names-export', '.zip');
    file_put_contents($export, $response['body']);
    $zip = new ZipArchive();
    $carried = [];
    if ($zip->open($export) === true) {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $carried[] = basename((string)$zip->getNameIndex($index));
        }
        $zip->close();
    }
    bts_check($response['status'] === 200 && array_diff(array_merge(['photo.png'], $names), $carried) === [], 'The Full export carries the media library, these files included');

    $destination = bts_site_start(['source' => $source]);
    $destinationRoot = bts_site($destination)['root'];
    @mkdir($destinationRoot . '/_bonumark_stream/imports', 0755, true);
    copy($export, $destinationRoot . '/_bonumark_stream/imports/full-export.zip');
    $importer = bts_login($destination);
    $page = bts_request($destination, '/admin/import.php', $importer);
    $preview = bts_request($destination, '/admin/import.php', $importer, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => 'full-export.zip'], ['timeout' => 300]);
    if ($preview['status'] === 302) {
        $preview = bts_request($destination, '/admin/import.php', $importer, null, ['timeout' => 300]);
    }
    $previewText = html_entity_decode(strip_tags($preview['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $unnamed = array_values(array_filter($names, static fn(string $name): bool => !str_contains($previewText, 'Skipped media file whose name holds a script extension: ' . $name . '.')));
    bts_check($preview['status'] === 200 && $unnamed === [], 'The preview names each of the ' . count($names) . ' files as skipped' . ($unnamed === [] ? '' : ' (not named: ' . implode(', ', $unnamed) . ')'));

    $options = ['target_status' => 'original', 'duplicate_policy' => 'skip', 'preserve_dates' => '1', 'media_policy' => 'import', 'range_start' => '1', 'batch_size' => '0'];
    for ($steps = 0; $steps < 100; $steps++) {
        $current = bts_request($destination, '/admin/import.php', $importer, null, ['timeout' => 300]);
        if (!str_contains($current['body'], 'name="preview_token"')) {
            break;
        }
        $step = bts_request($destination, '/admin/import.php', $importer, array_merge(bts_form_fields($current['body'], 'name="preview_token"'), $options), ['timeout' => 300]);
        $options = array_diff_key($options, ['range_start' => true]);
        if ($step['status'] !== 302 || !str_contains($step['location'], '/admin/import.php')) {
            break;
        }
    }
    clearstatcache();
    $media = bts_run($destination, <<<'PHP'
        bts_out($pdo->query("SELECT public_path FROM `{$prefix}media` ORDER BY public_path")->fetchAll(PDO::FETCH_COLUMN));
        PHP);
    bts_check(is_file($destinationRoot . '/media/2026/01/photo.png') && $media === ['media/2026/01/photo.png'], 'The import restores the rest of the library: photo.png, with its record');
    $found = sn_script_files($destinationRoot . '/media');
    bts_check($found === [], 'No file whose name holds a script extension reaches media/' . ($found === [] ? '' : ' (found: ' . implode(', ', $found) . ')'));

    // The step that restores a library file refuses such a name by itself.
    $restored = bts_run($destination, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/portability.php';
        $results = [];
        foreach ($arguments['names'] as $name) {
            $results[$name] = bms_portability_restore_media_item(['public_path' => 'media/2026/02/' . $name, 'staged' => 'missing-' . $name], 'script-names-test');
        }
        bts_out($results);
        PHP, ['names' => $names]);
    $accepted = array_keys(array_filter((array)$restored, static fn($result): bool => !is_array($result) || ($result['status'] ?? '') !== 'failed' || !str_contains((string)($result['message'] ?? ''), 'its name holds a script extension')));
    bts_check(is_array($restored) && count($restored) === count($names) && $accepted === [], 'Restoring a library file refuses each such name with the reason' . ($accepted === [] ? '' : ' (not refused: ' . implode(', ', $accepted) . ')'));
});

bts_finish('Script names test');
