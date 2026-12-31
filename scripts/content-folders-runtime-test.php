<?php
/**
 * Content folders, runtime check (Work 60).
 *
 * Before the database held posts, each post was a Markdown file under
 * _bonumark_stream/content/. What the site still reads there:
 *
 * - the Markdown Folders folders, content/drafts/, published/, pages/drafts/
 *   and pages/published/, whose files wait to be imported. A new Stream Post
 *   or Page, in Admin or in Import, never gets the slug of a waiting file of
 *   its kind: the file's import would replace the post with that slug and
 *   status.
 * - content/versions/, which no published release since v0.3.2 writes to.
 *   A Markdown or Full export carries any files an earlier version left
 *   there.
 * - content/revisions/, whose files hold the text of revisions recorded
 *   without it. Admin → System → Recovery reads them; see
 *   scripts/link-recovery-runtime-test.php.
 *
 * Checked here:
 *
 * 1. Slugs for posts and Pages in the database are chosen as before, and a
 *    file waiting in a Markdown Folders folder still holds its slug.
 * 2. Import finds the same duplicates as before: a post or Page in the
 *    database, or a file waiting in a Markdown Folders folder. A file in
 *    content/scheduled/, a folder nothing imports, is no longer one.
 * 3. The runtime storage the installer and upgrades create and System Check
 *    reports no longer includes content/versions/ or
 *    tmp/static-site-exports/, and neither is created. The cleanup of stale
 *    temporary files still clears old exports from tmp/static-site-exports/.
 *    The seven runtime folders are created where they are reported, and
 *    System Check only reports them: a missing one fails its row and stays
 *    missing. System Check's rows for the web server, the database server's
 *    compatibility, the migration state (a pending migration fails it),
 *    cURL, theme ZIP installation, the media upload ceiling and image
 *    processing report what this server and PHP have.
 * 4. Markdown and Full exports carry the files left in content/versions/,
 *    and a site without that folder exports without it.
 *
 *   BMS_CONTENT_FOLDERS_TEST_SOURCE  the tree to check; this checkout by default
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_CONTENT_FOLDERS_TEST_SOURCE') ?: dirname(__DIR__), '/');

/**
 * System Check's rows, as the page shows them: label => status (PASS,
 * WARN, FAIL...) and message.
 *
 * @return array<string,array{status:string,message:string}>
 */
function cf_system_check_rows(string $body): array
{
    preg_match_all('#<article class="system-check-row">\s*<span class="operation-risk-label [^"]*">([^<]*)</span>\s*<div><h3>(.*?)</h3><p>(.*?)</p></div>#s', $body, $matches, PREG_SET_ORDER);
    $rows = [];
    foreach ($matches as [, $status, $label, $message]) {
        $rows[html_entity_decode($label, ENT_QUOTES, 'UTF-8')] ??= ['status' => trim($status), 'message' => html_entity_decode($message, ENT_QUOTES, 'UTF-8')];
    }
    return $rows;
}

/** One System Check row as "STATUS: message", or (no row). */
function cf_row(array $rows, string $label): string
{
    return isset($rows[$label]) ? $rows[$label]['status'] . ': ' . $rows[$label]['message'] : '(no row)';
}

/** Posts and Pages in the database, and files waiting in the content folders. */
function cf_seed(string $site): void
{
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . 'users` ORDER BY id LIMIT 1')->fetchColumn();
        foreach ([['hello', 'published', 'stream'], ['hello-2', 'draft', 'stream'], ['notes', 'scheduled', 'stream'], ['about', 'published', 'page'], ['contact', 'draft', 'page']] as [$slug, $status, $type]) {
            $fields = ['title' => ucfirst($slug), 'seo_title' => ucfirst($slug), 'slug' => $slug, 'status' => $status, 'content_type' => $type, 'date' => '2026-01-02'];
            if ($status === 'scheduled') {
                $fields['scheduled_at'] = '2099-01-02 12:00:00';
            }
            $section = $type === 'page' ? 'pages/' . ($status === 'draft' ? 'drafts' : 'published') : ($status === 'draft' ? 'drafts' : $status);
            bms_upsert_database_content(bms_parse_markdown_string(bms_build_markdown_document($fields, 'Body of ' . $slug . '.')), $section, $slug . '.md', $owner);
        }
        // Waiting in Markdown Folders folders, and left in a folder nothing imports.
        foreach (['drafts/waiting.md' => 'Waiting', 'pages/published/waiting-page.md' => 'Waiting page', 'scheduled/leftover.md' => 'Leftover'] as $path => $title) {
            bms_write_file(bms_content_path($path), bms_build_markdown_document(['title' => $title, 'slug' => basename($path, '.md'), 'date' => '2026-01-03'], 'Waiting body.'));
        }
        PHP);
}

// Slugs asked for: kind, slug, the slug of the post being edited, the slug
// given, and why.
const CF_SLUG_CASES = [
    ['stream', 'hello', '', 'hello-3', 'Stream Posts have hello and hello-2'],
    ['stream', 'hello', 'hello', 'hello', 'a post keeps its own slug'],
    ['stream', 'notes', '', 'notes-2', 'a scheduled Stream Post has notes'],
    ['stream', 'about', '', 'about', 'only a Page has about'],
    ['stream', 'new-post', '', 'new-post', 'nothing has new-post'],
    ['page', 'about', '', 'about-2', 'a Page has about'],
    ['page', 'about', 'about', 'about', 'a Page keeps its own slug'],
    ['page', 'contact', '', 'contact-2', 'a draft Page has contact'],
    ['page', 'hello', '', 'hello-3', 'Pages avoid the slugs of Stream Posts too'],
    ['page', 'admin', '', 'page-admin', 'admin is reserved'],
    ['stream', 'waiting', '', 'waiting-2', 'a file waits in content/drafts/'],
    ['page', 'waiting', '', 'waiting-2', 'Pages avoid the files waiting for Stream Posts too'],
    ['page', 'waiting-page', '', 'waiting-page-2', 'a file waits in content/pages/published/'],
    ['stream', 'waiting-page', '', 'waiting-page', 'Stream Posts do not avoid the files waiting for Pages'],
    ['stream', 'leftover', '', 'leftover', 'nothing imports content/scheduled/'],
];

// Items imported with "Skip duplicate slugs", then with "Rename duplicate
// slugs": kind, slug, what is stored, and why.
const CF_SKIP_CASES = [
    ['stream', 'hello', 'skipped', 'a published Stream Post has hello'],
    ['stream', 'hello-2', 'skipped', 'a draft Stream Post has hello-2'],
    ['stream', 'notes', 'skipped', 'a scheduled Stream Post has notes'],
    ['page', 'about', 'skipped', 'a Page has about'],
    ['page', 'contact', 'skipped', 'a draft Page has contact'],
    ['stream', 'waiting', 'skipped', 'a file waits in content/drafts/'],
    ['page', 'waiting-page', 'skipped', 'a file waits in content/pages/published/'],
    ['stream', 'fresh', 'fresh', 'nothing has fresh'],
    ['stream', 'leftover', 'leftover', 'nothing imports content/scheduled/'],
];

const CF_RENAME_CASES = [
    ['stream', 'hello', 'hello-3', 'Stream Posts have hello and hello-2'],
    ['stream', 'fresh', 'fresh-2', 'the post imported above has fresh'],
    ['page', 'about', 'about-2', 'a Page has about'],
    ['stream', 'waiting', 'waiting-2', 'a file waits in content/drafts/'],
    ['page', 'waiting-page', 'waiting-page-2', 'a file waits in content/pages/published/'],
];

fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . "\nSource: " . $source . "\n");

bts_section('Slugs', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    cf_seed($site);
    $slugs = bts_run($site, <<<'PHP'
        $slugs = [];
        foreach ($arguments['cases'] as $case) {
            [$kind, $base, $current] = $case;
            $slugs[] = $kind === 'page' ? bms_page_unique_slug($base, $current) : bms_stream_unique_slug($base, $current);
        }
        bts_out($slugs);
        PHP, ['cases' => array_map(static fn(array $case): array => array_slice($case, 0, 3), CF_SLUG_CASES)]);
    foreach (CF_SLUG_CASES as $i => [$kind, $base, $current, $expected, $why]) {
        bts_check(($slugs[$i] ?? '') === $expected, ($kind === 'page' ? 'Page' : 'Stream Post') . ' slug ' . $base . ($current !== '' ? ' (now ' . $current . ')' : '') . ' becomes ' . $expected . ': ' . $why
            . (($slugs[$i] ?? '') === $expected ? '' : ' (got ' . ($slugs[$i] ?? '(none)') . ')'));
    }
    bts_site_stop($site);
});

bts_section('Import duplicates', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    cf_seed($site);
    $results = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/importers.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . 'users` ORDER BY id LIMIT 1')->fetchColumn();
        $results = [];
        foreach ($arguments['runs'] as [$policy, $items]) {
            foreach ($items as [$type, $slug]) {
                $context = bms_import_commit_context('original', true, $policy);
                $context['author_id'] = $owner;
                $summary = bms_import_empty_summary();
                // Pages come only from a Bonumark export, whose items keep their slugs.
                $item = bms_import_make_item(['title' => 'Imported ' . $slug, 'slug' => $slug, 'body' => 'Imported body.', 'date' => '2024-03-01',
                    'created_at' => '2024-03-01 07:00:00', 'status' => 'published', 'content_type' => $type, 'source' => 'Content folders test',
                    'meta' => $type === 'page' ? ['exact' => '1'] : []]);
                $result = bms_import_commit_item($item, $context, $summary);
                $stored = '';
                if ((int)$result['post_id'] > 0) {
                    $stmt = $pdo->prepare('SELECT slug FROM `' . $prefix . 'posts` WHERE id = ?');
                    $stmt->execute([(int)$result['post_id']]);
                    $stored = (string)$stmt->fetchColumn();
                }
                $results[] = $result['status'] === 'skipped' ? 'skipped' : $stored;
            }
        }
        bts_out($results);
        PHP, ['runs' => [
            ['skip', array_map(static fn(array $case): array => [$case[0], $case[1]], CF_SKIP_CASES)],
            ['rename', array_map(static fn(array $case): array => [$case[0], $case[1]], CF_RENAME_CASES)],
        ]]);
    foreach (array_merge(CF_SKIP_CASES, CF_RENAME_CASES) as $i => [$type, $slug, $expected, $why]) {
        $policy = $i < count(CF_SKIP_CASES) ? 'Skip duplicate slugs' : 'Rename duplicate slugs';
        bts_check(($results[$i] ?? '') === $expected, $policy . ': an imported ' . ($type === 'page' ? 'Page' : 'Stream Post') . ' ' . $slug . ' is '
            . ($expected === 'skipped' ? 'skipped' : 'stored as ' . $expected) . ', ' . $why . (($results[$i] ?? '') === $expected ? '' : ' (got ' . ($results[$i] ?? '(none)') . ')'));
    }
    bts_site_stop($site);
});

bts_section('Why a waiting file holds its slug', static function () use ($source): void {
    // A draft given the slug of a waiting file, as Admin would give it if
    // slugs ignored the folder: Markdown Folders then replaces its text.
    $site = bts_site_start(['source' => $source]);
    $body = bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . 'users` ORDER BY id LIMIT 1')->fetchColumn();
        bms_upsert_database_content(bms_parse_markdown_string(bms_build_markdown_document(['title' => 'Written in Admin', 'slug' => 'clash', 'status' => 'draft', 'content_type' => 'stream', 'date' => '2026-01-02'], 'Written in Admin.')), 'drafts', 'clash.md', $owner);
        bms_write_file(bms_content_path('drafts/clash.md'), bms_build_markdown_document(['title' => 'Waiting file', 'slug' => 'clash', 'date' => '2026-01-03'], 'The waiting file.'));
        bms_import_markdown_content_to_database(true);
        bts_out(array_map('trim', $pdo->query('SELECT content_body FROM `' . $prefix . "posts` WHERE slug = 'clash'")->fetchAll(PDO::FETCH_COLUMN)));
        PHP);
    bts_check($body === ['The waiting file.'], 'Markdown Folders replaces the draft that has a waiting file\'s slug and status (' . json_encode($body) . ')');
    bts_site_stop($site);
});

bts_section('Runtime storage and System Check', static function () use ($source): void {
    // PHP's upload limits are below the Bonumark media limit of 32 MB.
    $site = bts_site_start(['source' => $source, 'php_ini' => ['upload_max_filesize=3M', 'post_max_size=5M']]);
    $owner = bts_login($site);
    $root = bts_site($site)['root'];
    $private = $root . '/_bonumark_stream';
    bts_remove_tree($private . '/content/versions');
    bts_remove_tree($private . '/tmp/static-site-exports');
    // Runtime folders the storage must create again: all but the private data.
    foreach (['_bonumark_stream/tmp', '_bonumark_stream/backups/upgrades', '_bonumark_stream/import-staging', 'media'] as $relative) {
        bts_remove_tree($root . '/' . $relative);
    }
    // What the installer and a completed upgrade run.
    $runtime = bts_run($site, 'bts_out(array_values(bms_ensure_runtime_directories()));');
    $paths = array_column($runtime, 'relative_path');
    bts_check(!in_array('_bonumark_stream/content/versions', $paths, true) && !in_array('_bonumark_stream/tmp/static-site-exports', $paths, true),
        'Runtime storage does not include content/versions/ or tmp/static-site-exports/ (' . implode(', ', $paths) . ')');
    bts_check(!is_dir($private . '/content/versions') && !is_dir($private . '/tmp/static-site-exports'), 'The installer and upgrades create neither folder');
    bts_check(count($runtime) === 7 && array_filter($runtime, static fn(array $directory): bool => empty($directory['writable'])) === [], 'The other ' . count($runtime) . ' runtime folders are created and writable');
    $folders = [
        '_bonumark_stream/data' => 'Private data writable', '_bonumark_stream/tmp' => 'Private temporary storage writable',
        '_bonumark_stream/tmp/exports' => 'Temporary export storage writable', '_bonumark_stream/tmp/upgrades' => 'Upgrade temp writable',
        '_bonumark_stream/backups/upgrades' => 'Upgrade backups writable', '_bonumark_stream/import-staging' => 'Import staging writable', 'media' => 'Public media writable',
    ];
    bts_check(array_combine($paths, array_column($runtime, 'label')) === $folders, 'Runtime storage is, in order: ' . implode(', ', array_keys($folders)) . ' (' . implode(', ', $paths) . ')');
    $misplaced = [];
    foreach ($runtime as $directory) {
        $expectedPath = (string)realpath($root) . '/' . $directory['relative_path'];
        if (!is_dir($expectedPath) || realpath((string)$directory['path']) !== $expectedPath) {
            $misplaced[] = $directory['relative_path'] . ' at ' . $directory['path'];
        }
    }
    $created = array_column(array_filter($runtime, static fn(array $directory): bool => !empty($directory['created'])), 'relative_path');
    sort($created);
    bts_check($misplaced === [] && $created === ['_bonumark_stream/backups/upgrades', '_bonumark_stream/import-staging', '_bonumark_stream/tmp', '_bonumark_stream/tmp/exports', '_bonumark_stream/tmp/upgrades', 'media'],
        'Each runtime folder is the one it names in the site, and the removed ones are created there again (created: ' . implode(', ', $created) . ($misplaced === [] ? '' : '; elsewhere: ' . implode(', ', $misplaced)) . ')');

    // Another request makes a folder on the way at the very moment this one
    // makes them all: PHP's mkdir() gives up then, with the rest not made.
    $met = bts_run($site, bts_folder_made_meanwhile_code() . <<<'PHP'
        foreach (['importers', 'portability', 'theme-installer', 'media'] as $file) {
            require_once bms_root_path('app/' . $file . '.php');
        }
        $of = bms_root_path('VERSION');
        $folder = bms_root_path('tmp/met');
        $picture = bms_public_path('media/met-picture.png');
        imagepng(imagecreatetruecolor(900, 300), $picture);
        $each = [
            'a file' => static fn() => bms_write_file($folder . '/a/b/file.txt', 'x'),
            'a private file' => static fn() => bms_write_private_file($folder . '/c/d/file.txt', 'x', 0600),
            'the folder of a restored media file' => static fn() => bms_portability_prepare_media_directory(bms_public_path('media/2031/01/restored.png')),
            'an export that is kept' => static fn() => bms_import_keep_archive(['tmp_name' => $of], str_repeat('ab', 12)),
            'a file of a theme' => static fn() => bms_theme_installer_copy_file($of, $folder . '/e/f/theme.css'),
        ];
        $said = [];
        foreach ($each as $what => $make) {
            // Once above it, and once for the folder itself.
            foreach ([1, 2] as $times) {
                foreach ([$folder, bms_public_path('media/2031'), bms_root_path('import-staging')] as $made) {
                    exec('rm -rf ' . escapeshellarg($made));
                }
                bts_folder_made_meanwhile($times);
                try {
                    $make();
                } catch (RuntimeException $e) {
                    $said[$what . ', ' . $times] = $e->getMessage();
                }
            }
        }
        bts_folder_made_meanwhile(1);
        $size = bms_media_generate_responsive_variant('media/met-picture.png', 480, ['width' => 900, 'height' => 300, 'file' => $picture, 'mime' => 'image/png']);
        if ($size === '' || !is_file(bms_public_path($size))) {
            $said['a smaller size of a picture'] = 'none made';
        }
        // Each folder of four is made by another request first; and one that can't be made.
        bts_folder_made_meanwhile(4);
        $deep = bms_make_folder($folder . '/1/2/3/4', 0700);
        touch($folder . '/in-the-way');
        bts_out(['said' => $said, 'deep' => [$deep, is_dir($folder . '/1/2/3/4')], 'refused' => @bms_make_folder($folder . '/in-the-way/5')]);
        PHP);
    bts_check_same($met, ['said' => [], 'deep' => [true, true], 'refused' => false], 'Folders two requests make at the same moment: what each place says, a folder four deep, and one a file is in the way of');
    bts_remove_tree($private . '/tmp/met');
    bts_remove_tree($root . '/media/2031');
    bts_remove_tree($root . '/media/_generated');

    // System Check reports the folders and creates none.
    bts_remove_tree($private . '/import-staging');
    $page = bts_request($site, '/admin/system-check.php', $owner);
    $rows = cf_system_check_rows($page['body']);
    $labels = array_keys($rows);
    bts_check($page['status'] === 200 && !in_array('Content versions writable', $labels, true) && !in_array('Static site export temp writable', $labels, true)
        && !str_contains($page['body'], 'content/versions') && !str_contains($page['body'], 'static-site-exports'), 'System Check lists neither folder');
    $reported = [];
    foreach ($runtime as $directory) {
        $relative = (string)$directory['relative_path'];
        $expected = $relative === '_bonumark_stream/import-staging'
            ? ['status' => 'FAIL', 'message' => $relative . ' is not writable by the PHP process. ' . $directory['purpose']]
            : ['status' => 'PASS', 'message' => $relative . ' is writable. ' . $directory['purpose']];
        if (($rows[$folders[$relative] ?? $relative] ?? null) !== $expected) {
            $reported[] = ($folders[$relative] ?? $relative) . ': ' . json_encode($rows[$folders[$relative] ?? $relative] ?? null, JSON_UNESCAPED_SLASHES);
        }
    }
    bts_check($reported === [], 'System Check reports each runtime folder by its path, and a missing one as not writable' . ($reported === [] ? '' : ': ' . implode('; ', $reported)));
    bts_check(!file_exists($private . '/import-staging'), 'System Check does not create the missing folder');

    // The hosting rows report what this server and PHP have.
    // PHP's built-in server calls itself PHP/<version> (Development Server).
    bts_check(preg_match('#^WARN: Web server detected as PHP\W*' . preg_quote(PHP_VERSION, '#') . '\W*Development Server\W*\. Configure routing and private-path protections equivalent to the shipped Apache/LiteSpeed and Nginx examples\.$#', cf_row($rows, 'Web server')) === 1,
        'System Check names the web server and asks for equivalent rules on one it does not know: ' . cf_row($rows, 'Web server'));
    $version = (string)bts_pdo()->query('SELECT VERSION()')->fetchColumn();
    preg_match('/^\d+\.\d+\.\d+/', $version, $number);
    $mariadb = stripos($version, 'mariadb') !== false;
    $server = ($mariadb ? 'MariaDB ' : 'MySQL ') . ($number[0] ?? $version);
    $floor = $mariadb ? 'MariaDB 10.6.0+' : 'MySQL 8.0.0+';
    bts_check(cf_row($rows, 'Database server compatibility') === 'PASS: ' . $server . ' meets the Bonumark compatibility floor of ' . $floor . '. For production, use a database release that is still receiving vendor security updates.',
        'System Check names the database server and the floor it meets: ' . cf_row($rows, 'Database server compatibility'));
    bts_check(cf_row($rows, 'Database migration state') === 'PASS: No database migrations are pending.', 'System Check reports that no migration is pending: ' . cf_row($rows, 'Database migration state'));
    bts_check(cf_row($rows, 'cURL features') === (function_exists('curl_init')
        ? 'PASS: PHP cURL is available for safe link previews, remote media import, and the preferred read-only HTTP diagnostic transport.'
        : 'WARN: PHP cURL is unavailable. Core publishing still works, but safe link previews and remote media import are unavailable; HTTP diagnostics fall back to allow_url_fopen when enabled.'),
        'System Check reports whether PHP has cURL: ' . cf_row($rows, 'cURL features'));
    $libcurl = function_exists('curl_version') ? (string)(curl_version()['version'] ?? '') : '';
    bts_check(cf_row($rows, 'libcurl version') === (function_exists('curl_init') && defined('CURLOPT_CONNECT_TO')
        ? 'PASS: libcurl ' . $libcurl . ' meets the 7.49 floor for link previews, remote media imports and ActivityPub\'s requests.'
        : (function_exists('curl_init') ? 'WARN: libcurl ' . $libcurl . ' is older than 7.49, so link previews, remote media imports, the Remote API\'s included, and ActivityPub\'s requests are refused: they need 7.49 to connect only to the address they checked. Core publishing still works. Ask the host for PHP\'s cURL built with libcurl 7.49 or later.' : '(no row)')),
        'System Check reports the version of libcurl PHP\'s cURL was built with, and whether it meets the 7.49 floor: ' . cf_row($rows, 'libcurl version'));
    bts_check(cf_row($rows, 'Theme ZIP installation') === 'PASS: Admin theme ZIP installation is available.', 'System Check reports that Admin can install theme ZIPs: ' . cf_row($rows, 'Theme ZIP installation'));
    bts_check(cf_row($rows, 'Media upload ceiling') === 'WARN: Bonumark limit 32 MB; PHP upload_max_filesize 3M; PHP post_max_size 5M. Effective PHP/Bonumark file ceiling is no higher than 3 MB. A web server or reverse proxy can impose a lower request limit. The hosting PHP limits are lower than the configured Bonumark media limit.',
        'System Check reports the lowest upload limit, PHP\'s 3M, below the Bonumark media limit: ' . cf_row($rows, 'Media upload ceiling'));
    bts_check(cf_row($rows, 'Image processing') === (class_exists('Imagick') ? 'PASS: Imagick is available for image processing and generated variants.'
        : (function_exists('imagecreatetruecolor') ? 'PASS: GD is available for image processing and generated variants.' : 'WARN: GD and Imagick are unavailable. Core publishing still works, but image metadata cleaning, generated variants, and generated PWA icons are limited.')),
        'System Check reports the image library PHP has: ' . cf_row($rows, 'Image processing'));

    // A migration file the database has not run.
    file_put_contents($private . '/migrations/9999_content_folders_probe.php', "<?php\nreturn [];\n");
    $rows = cf_system_check_rows(bts_request($site, '/admin/system-check.php', $owner)['body']);
    unlink($private . '/migrations/9999_content_folders_probe.php');
    bts_check(cf_row($rows, 'Database migration state') === 'FAIL: Pending database migrations: 9999_content_folders_probe. Locked-down/manual deployments should use scripts/run-migrations.php after taking a database backup.',
        'System Check fails the migration state and names a pending migration: ' . cf_row($rows, 'Database migration state'));

    // Admin cannot write the theme folders. Root writes anywhere.
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        chmod($root . '/assets/themes', 0555);
        $rows = cf_system_check_rows(bts_request($site, '/admin/system-check.php', $owner)['body']);
        chmod($root . '/assets/themes', 0755);
        bts_check(str_starts_with(cf_row($rows, 'Theme ZIP installation'), 'WARN: Core theme operation is supported, but Admin theme ZIP installation is unavailable. assets/themes is not writable by PHP.'),
            'System Check reports that Admin cannot install theme ZIPs, and why: ' . cf_row($rows, 'Theme ZIP installation'));
    } else {
        bts_skip('System Check without writable theme folders', 'the test runs as root, which writes to any folder');
    }
    bts_run($site, 'bms_ensure_runtime_directories();');

    // Exports left by an earlier version are still cleared after a day.
    $old = $private . '/tmp/static-site-exports/export-' . str_repeat('a', 24);
    $other = $private . '/tmp/static-site-exports/notes';
    mkdir($old, 0700, true);
    mkdir($other, 0700, true);
    touch($old, time() - 2 * 86400);
    touch($other, time() - 2 * 86400);
    $removed = bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/temporary-files.php'; bts_out(bms_sweep_stale_temporary_files());");
    bts_check(!is_dir($old) && is_dir($other) && (int)($removed['export_files'] ?? 0) === 1, 'The cleanup still clears an old export from tmp/static-site-exports/, and nothing else there');

    // A temporary folder PHP can't read is passed over, and the rest is swept (Work 87).
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        $day = time() - 2 * 86400;
        $made = [];
        foreach (['closed' => '20240101-000000-aaaaaaaa', 'holding' => '20240101-000000-bbbbbbbb', 'open' => '20240101-000000-cccccccc', 'names' => '20240101-000000-dddddddd'] as $name => $folder) {
            $made[$name] = $private . '/tmp/upgrades/' . $folder;
            mkdir($made[$name] . '/inside', 0700, true);
            file_put_contents($made[$name] . '/inside/file.txt', 'x');
            foreach (['/inside/file.txt', '/inside', ''] as $part) {
                touch($made[$name] . $part, $day);
            }
        }
        $closed = [$made['closed'] => 0, $made['holding'] . '/inside' => 0, $made['names'] => 0400];
        foreach ($closed as $folder => $rights) {
            chmod($folder, $rights);
        }
        $statuses = [bts_request($site, '/admin/upgrade.php', $owner)['status'], bts_request($site, '/admin/import.php', $owner)['status']];
        $message = bts_run($site, "require_once bms_root_path('app/temporary-files.php'); \$unread = []; \$removed = bms_sweep_stale_temporary_files(null, \$unread); bts_out(bms_temporary_files_sweep_message(\$removed, \$unread));");
        foreach (array_reverse($closed) as $folder => $rights) {
            chmod($folder, 0700);
        }
        bts_check($statuses === [200, 200], 'Admin → Upgrade and Admin → Import open beside a temporary folder PHP can\'t read (HTTP ' . implode(', ', $statuses) . ')');
        bts_check(!is_dir($made['open']), 'The cleanup goes on with the others');
        bts_check(is_file($made['closed'] . '/inside/file.txt') && is_file($made['holding'] . '/inside/file.txt') && is_file($made['names'] . '/inside/file.txt'), 'and leaves each it can\'t read whole as it is');
        bts_check($message === 'No abandoned temporary files were found. 3 temporary folders couldn\'t be removed, because PHP can\'t read them: _bonumark_stream/tmp/upgrades/20240101-000000-aaaaaaaa, _bonumark_stream/tmp/upgrades/20240101-000000-bbbbbbbb and _bonumark_stream/tmp/upgrades/20240101-000000-dddddddd. Remove them with the account that made them.', 'Scheduled Tasks names them (' . $message . ')');
        bts_check(bts_request($site, '/admin/upgrade.php', $owner)['status'] === 200 && !is_dir($made['closed']) && !is_dir($made['holding']) && !is_dir($made['names']), 'Once it can be read, it goes');
    } else {
        bts_skip('A temporary folder PHP can\'t read', 'the test runs as root, which reads any folder');
    }
    bts_site_stop($site);
});

bts_section('Exports', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    $stored = "An earlier version.\n";
    $versionFile = $private . '/content/versions/hello/20240101-000000.md';
    @mkdir(dirname($versionFile), 0700, true);
    file_put_contents($versionFile, $stored);

    $export = static function (string $kind) use ($site, &$owner): array {
        $form = bts_request($site, '/admin/export.php', $owner);
        $response = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => $kind], ['timeout' => 120]);
        $entries = [];
        if ($response['status'] === 200 && str_contains(implode("\n", $response['headers']), 'application/zip')) {
            $file = tempnam(sys_get_temp_dir(), 'bms-cf-');
            file_put_contents($file, $response['body']);
            $zip = new ZipArchive();
            if ($zip->open($file, ZipArchive::CHECKCONS) === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string)$zip->getNameIndex($i);
                    $entries[$name] = (string)$zip->getFromIndex($i);
                }
                $zip->close();
            }
            @unlink($file);
        }
        return $entries;
    };
    foreach (['markdown' => 'Markdown', 'full' => 'Full'] as $kind => $label) {
        $entries = $export($kind);
        bts_check(isset($entries['markdown/manifest.json']) && ($entries['content/versions/hello/20240101-000000.md'] ?? null) === $stored,
            'A ' . $label . ' export carries the file left in content/versions/, byte for byte');
    }
    bts_remove_tree($private . '/content/versions');
    foreach (['markdown' => 'Markdown', 'full' => 'Full'] as $kind => $label) {
        $entries = $export($kind);
        $versions = array_filter(array_keys($entries), static fn(string $name): bool => str_starts_with($name, 'content/'));
        bts_check(isset($entries['markdown/manifest.json']) && $versions === [], 'Without content/versions/, a ' . $label . ' export is built without it');
    }
    bts_site_stop($site);
});

bts_finish('Content folders runtime test');
