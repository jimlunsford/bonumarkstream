<?php
/**
 * Exports as files, over HTTP and in Chrome (Work 86D).
 *
 * A download that breaks off leaves nothing on the server: the ZIP goes out
 * from the open file, whose name is gone by then.
 *
 * A media file that can't be read is left out of the export, which goes on:
 * EXPORT.txt and Export name it, before the download starts.
 *
 * The static copy, served as plain files, shows every post: Load More opens
 * the older pages at their own addresses. What can't work there isn't in it:
 * Like, comments and links to a Profile.
 *
 * A damaged Bonumark export names the posts that can't be read, one with a
 * wrong checksum too, in the preview, before anything is imported.
 *
 * The database copy holds every table of this site and none of another's in
 * the same database, also when the other's prefix begins with this one's. It
 * takes them by name, and the list names each table a migration makes. Export
 * and EXPORT.txt name a table that can't be read, and an export that loses the
 * database fails, in place of leaving out what it couldn't read. So does one
 * that loses it as it reads the media library's details (Work 94).
 *
 * A post whose status is written with capitals or a space, as the database
 * takes for the same, has its own name in the export.
 *
 *   BMS_EXPORT_FILES_TEST_SOURCE  the tree to check; this checkout by default
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1, and Chrome with playwright-core in NODE_PATH. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_EXPORT_FILES_TEST_SOURCE') ?: dirname(__DIR__);

/** Build an export of $kind in Admin and return the response that ends it, with the Export page before it when it stopped there first. */
function export_files_run(string $site, array &$owner, string $kind): array
{
    $form = bts_request($site, '/admin/export.php', $owner);
    $response = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => $kind], ['timeout' => 120]);
    $page = '';
    for ($step = 0; $response['status'] === 302 && $step < 50; $step++) {
        $page = bts_request($site, '/admin/export.php', $owner)['body'];
        $response = bts_request($site, '/admin/export.php', $owner, bts_form_fields($page, 'value="continue"'), ['timeout' => 120]);
    }
    return $response + ['page' => $page];
}

/** The files of a ZIP: name => bytes. @return array<string,string> */
function export_files_entries(string $bytes): array
{
    $path = bts_temp_file('export', '.zip');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $entries = [];
    if ($zip->open($path, ZipArchive::CHECKCONS) === true) {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entries[(string)$zip->getNameIndex($index)] = (string)$zip->getFromIndex($index);
        }
        $zip->close();
    }
    return $entries;
}

/** What is in the site's folder of exports. @return list<string> */
function export_files_left(string $site): array
{
    return array_map('basename', glob(bts_site($site)['root'] . '/_bonumark_stream/tmp/exports/*') ?: []);
}

bts_section('A download that breaks off', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    file_put_contents(bts_site($site)['root'] . '/media/large.jpg', random_bytes(30 * 1048576));
    $form = bts_request($site, '/admin/export.php', $owner);
    foreach (range(1, 3) as $try) {
        $socket = bts_send($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full']);
        $first = (string)fread($socket, 20000);
        fclose($socket);
        bts_check(str_contains($first, 'application/zip'), 'Download ' . $try . ' starts, and its browser goes');
    }
    bts_request($site, '/admin/export.php', $owner);
    bts_check_same(export_files_left($site), [], 'What is left on the server of three such downloads');
    $whole = export_files_run($site, $owner, 'media');
    bts_check($whole['status'] === 200 && (int)bts_header($whole, 'Content-Length') === strlen($whole['body']) && isset(export_files_entries($whole['body'])['media/large.jpg']), 'One that isn\'t broken off is whole');
    bts_check_same(export_files_left($site), [], 'What is left of it');
    bts_site_stop($site);
});

bts_section('A media file that can\'t be read', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $root = bts_site($site)['root'];
    // The file is gone by the time its turn comes, or shorter than it was.
    $builder = $root . '/_bonumark_stream/app/export-builder.php';
    $code = str_replace("\$zip->addFile(\$entry, \$base . '/' . \$relative, \$compress);", "if (str_contains(\$relative, 'gone')) { unlink(\$base . '/' . \$relative); } \$zip->addFile(\$entry, \$base . '/' . \$relative, \$compress);", (string)file_get_contents($builder), $replaced);
    bts_expect($replaced === 1, 'A file can go while the export is made');
    file_put_contents($builder, $code);
    $owner = bts_login($site);
    foreach (['a-first', 'gone', 'z-last'] as $name) {
        file_put_contents($root . '/media/' . $name . '.jpg', $name);
    }
    foreach (['media', 'static', 'full'] as $kind) {
        file_put_contents($root . '/media/gone.jpg', 'gone');
        $export = export_files_run($site, $owner, $kind);
        $entries = export_files_entries($export['body']);
        $folder = $kind === 'static' ? 'static/media/' : 'media/';
        bts_check($export['status'] === 200 && ($entries[$folder . 'a-first.jpg'] ?? '') === 'a-first' && ($entries[$folder . 'z-last.jpg'] ?? '') === 'z-last' && !isset($entries[$folder . 'gone.jpg']), 'The ' . $kind . ' export holds every other file, and opens as a sound ZIP');
        bts_check(str_contains($entries['EXPORT.txt'] ?? '', "Files left out: 1, because they could not be read:\n- {$folder}gone.jpg"), 'Its EXPORT.txt names the one that is left out');
        bts_check(str_contains(html_entity_decode($export['page']), '1 file(s) could not be read and are not in it: ' . $folder . 'gone.jpg.') && str_contains($export['page'], 'Download Export'), 'So does Export, before the download');
    }
    bts_check_same(export_files_left($site), [], 'What is left on the server');
    bts_site_stop($site);
});

bts_section('The static copy', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['posts_per_page' => '20']]);
    $owner = bts_login($site);
    bts_run($site, <<<'PHP'
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, date_published, content_hash, created_at, updated_at, published_at) VALUES (1, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', '2026-01-01', 'x', '2026-01-01', '2026-01-01', ?)");
        for ($number = 1; $number <= 45; $number++) {
            $insert->execute(['Post ' . $number, 'post-' . $number, 'Words of post ' . $number . '.', gmdate('Y-m-d H:i:s', 1767225600 + $number * 60)]);
        }
        require_once __DIR__ . '/_bonumark_stream/app/stream-order.php';
        bms_stream_sort_keys_refresh_all();
        bts_out(1);
        PHP);
    $entries = export_files_entries(export_files_run($site, $owner, 'static')['body']);
    $pages = implode('', array_filter($entries, static fn(string $name): bool => str_ends_with($name, '.html'), ARRAY_FILTER_USE_KEY));
    bts_check(isset($entries['static/stream/page/2/index.html'], $entries['static/stream/page/3/index.html']) && str_contains($entries['static/index.html'], 'href="/stream/page/2/"') && !str_contains($pages, '__bonumark_route'), 'Each page links the next one at its own address');
    bts_check(!str_contains($pages, 'stream-like') && !str_contains($pages, 'comments.php') && !str_contains($pages, '/profile/'), 'No page has Like, comments or a link to a Profile');
    $live = bts_request($site, '/', $owner)['body'];
    bts_check(str_contains($live, 'data-stream-like') && str_contains($live, '__bonumark_route=stream') && str_contains($live, '/profile/owner'), 'The live site has them all');

    if (!bts_node_module('playwright-core')) {
        bts_check(false, 'Node.js can load playwright-core (set NODE_PATH)');
        return;
    }
    $folder = bts_temp_dir('static-copy');
    foreach ($entries as $name => $bytes) {
        if (str_starts_with($name, 'static/') && !str_ends_with($name, '/')) {
            $path = $folder . substr($name, strlen('static'));
            is_dir(dirname($path)) || mkdir(dirname($path), 0700, true);
            file_put_contents($path, $bytes);
        }
    }
    // A plain file server: PHP's own, which runs nothing here.
    $address = bts_serve(['-t', $folder], bts_temp_file('static-copy', '.log'));
    $log = bts_temp_file('static-copy-browser', '.log');
    bts_command(['node', __DIR__ . '/export-files-browser-test.cjs', 'http://' . $address, '/stream/post-1/'], $log, 120);
    $seen = json_decode((string)file_get_contents($log), true);
    if (!bts_check(is_array($seen), 'Chrome opens the copy' . (is_array($seen) ? '' : ': ' . substr((string)file_get_contents($log), 0, 600)))) {
        return;
    }
    bts_check_same($seen['shown'], [20, 40, 45], 'The posts shown as Load More is pressed');
    bts_check_same($seen['missing'], [], 'What the copy asked for and didn\'t have');
    bts_check($seen['actions'] === 0 && str_contains($seen['words'], 'Words of post 1.') && !str_contains($seen['words'], 'could not be loaded'), 'A post\'s page shows its text, and nothing that fails');
    bts_site_stop($site);
});

bts_section('Two sites in one database', static function () use ($source): void {
    $made = [];
    $statements = 0;
    foreach (array_merge(glob($source . '/_bonumark_stream/migrations/*.php') ?: [], glob($source . '/_bonumark_stream/migrations/php/*.php') ?: []) as $file) {
        $code = (string)file_get_contents($file);
        $statements += substr_count($code, 'CREATE TABLE');
        preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)? `\{\{prefix\}\}(\w+)`/', $code, $match);
        $made = array_merge($made, $match[1]);
    }
    sort($made);
    bts_expect(count($made) === $statements && count($made) > 50, 'Each table a migration makes has its name in its statement (' . $statements . ')');

    $site = bts_site_start(['source' => $source]);
    $prefix = bts_site($site)['prefix'];
    $listed = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/export-builder.php';
        $names = defined('BMS_DATABASE_TABLES') ? BMS_DATABASE_TABLES : [];
        sort($names);
        bts_out($names);
        PHP);
    bts_check_same($listed, $made, 'The tables an export looks for are the ones the migrations make');

    $pdo = bts_pdo();
    $tables = static fn(): array => $pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN);
    $own = $tables();
    // The other site's tables: bms_blog_ beside bms_.
    foreach (['users', 'settings', 'posts', 'activitypub_keys'] as $name) {
        $pdo->exec("CREATE TABLE `{$prefix}blog_{$name}` LIKE `{$prefix}{$name}`");
    }
    $pdo->exec("INSERT INTO `{$prefix}blog_users` SELECT * FROM `{$prefix}users`");
    bts_expect(count($tables()) === count($own) + 4, 'The other site\'s tables are in the database');
    $owner = bts_login($site);
    foreach (['database', 'full'] as $kind) {
        $copy = export_files_entries(export_files_run($site, $owner, $kind)['body'])['database/bonumark.sql'] ?? '';
        preg_match_all('/^-- Table: (\S+)$/m', $copy, $match);
        $held = $match[1];
        sort($held);
        sort($own);
        bts_check_same($held, $own, 'The ' . $kind . ' export holds every table of this site (' . count($own) . ') and no other');
        bts_check(str_contains($copy, "INSERT INTO `{$prefix}users`") && !str_contains($copy, $prefix . 'blog_'), 'It has this site\'s accounts and nothing of the other site\'s');
    }
    bts_site_stop($site);
});

bts_section('A copy of the database that isn\'t whole says so', static function () use ($source): void {
    // The site runs the code as it is by then, which changes below.
    $site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0']]);
    $root = bts_site($site)['root'];
    $prefix = bts_site($site)['prefix'];
    $owner = bts_login($site);
    $pdo = bts_pdo();
    // A table that is there and can't be read, as one that is damaged.
    $pdo->exec("RENAME TABLE `{$prefix}stream_likes` TO `{$prefix}away`");
    $pdo->exec("CREATE VIEW `{$prefix}stream_likes` AS SELECT * FROM `{$prefix}away`");
    $pdo->exec("DROP TABLE `{$prefix}away`");
    $run = export_files_run($site, $owner, 'database');
    $page = html_entity_decode(strip_tags($run['page']), ENT_QUOTES, 'UTF-8');
    bts_check(str_contains($page, '1 file(s) or table(s) could not be read and are not in it: the table ' . $prefix . 'stream_likes.'), 'Export names a table that can\'t be read, before the download');
    $entries = export_files_entries($run['body']);
    bts_check(str_contains($entries['EXPORT.txt'] ?? '', '- the table ' . $prefix . 'stream_likes') && str_contains($entries['database/bonumark.sql'] ?? '', "INSERT INTO `{$prefix}users`"), 'EXPORT.txt does too, and the rest is there');
    $pdo->exec("DROP VIEW `{$prefix}stream_likes`");

    // The connection is lost as the sixth table is read.
    $file = $root . '/_bonumark_stream/app/export-builder.php';
    $code = (string)file_get_contents($file);
    $broken = str_replace('                $rows = $pdo->query($sql)', "                if ((int)\$cursor['table'] === 5) { try { \$pdo->exec('KILL CONNECTION_ID()'); } catch (Throwable) { } }\n" . '                $rows = $pdo->query($sql)', $code);
    bts_expect($broken !== $code, 'The export loses its connection there');
    file_put_contents($file, $broken);
    $form = bts_form_fields(bts_request($site, '/admin/export.php', $owner)['body'], 'name="export_kind" value="database"');
    $answer = bts_request($site, '/admin/export.php', $owner, $form, ['timeout' => 120]);
    $page = html_entity_decode(strip_tags(bts_request($site, '/admin/export.php', $owner)['body']), ENT_QUOTES, 'UTF-8');
    bts_check($answer['status'] === 302 && str_contains($page, 'Export failed. No download was created. The connection to the database was lost while the export read it.'), 'An export that loses the database fails with that reason, in place of a part of it (' . bts_show([$answer['status'], $answer['location'], mb_substr(trim((string)preg_replace('/\s+/', ' ', $page)), 380, 300)]) . ')');

    // The connection is lost right before the posts are listed, which would be an export without them.
    $form = bts_form_fields(bts_request($site, '/admin/stream-composer.php', $owner)['body'], 'name="stream_body"');
    bts_request($site, '/admin/quick-post.php', $owner, array_replace($form, ['stream_body' => 'The harbor was calm.', 'stream_submit_action' => 'publish']));
    $at = "    \$cursor += ['ids' => [], 'done' => 0, 'total' => 0];\n";
    $broken = str_replace($at, $at . "    try { bms_db()->exec('KILL CONNECTION_ID()'); } catch (Throwable) { }\n", $code);
    bts_expect($broken !== $code, 'The export loses its connection there');
    file_put_contents($file, $broken);
    foreach (['markdown', 'static'] as $kind) {
        $form = bts_form_fields(bts_request($site, '/admin/export.php', $owner)['body'], 'name="export_kind" value="' . $kind . '"');
        $answer = bts_request($site, '/admin/export.php', $owner, $form, ['timeout' => 120]);
        $page = html_entity_decode(strip_tags(bts_request($site, '/admin/export.php', $owner)['body']), ENT_QUOTES, 'UTF-8');
        bts_check($answer['status'] === 302 && str_contains($page, 'Export failed. No download was created. The database could not be read. Start the export again.'), 'An export that can\'t read which posts there are (' . $kind . ') fails, in place of one without posts (HTTP ' . $answer['status'] . ')');
    }
    file_put_contents($file, $code);
    bts_site_stop($site);
});

bts_section('An export that can\'t read the media library\'s details says so', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0']]);
    $prefix = bts_site($site)['prefix'];
    $owner = bts_login($site);
    $pdo = bts_pdo();
    $form = bts_form_fields(bts_request($site, '/admin/stream-composer.php', $owner)['body'], 'name="stream_body"');
    bts_request($site, '/admin/quick-post.php', $owner, array_replace($form, ['stream_body' => 'The harbor was calm.', 'stream_submit_action' => 'publish']));

    // The connection is lost as they are read.
    $library = bts_site($site)['root'] . '/_bonumark_stream/app/portability.php';
    $code = (string)file_get_contents($library);
    $broken = str_replace("            \$statement = bms_db()->prepare('SELECT * FROM ' . bms_table('media')", "            try { bms_db()->exec('KILL CONNECTION_ID()'); } catch (Throwable) { }\n            \$statement = bms_db()->prepare('SELECT * FROM ' . bms_table('media')", $code);
    bts_expect($broken !== $code, 'The export loses its connection there');
    file_put_contents($library, $broken);
    foreach (['markdown', 'full'] as $kind) {
        $form = bts_form_fields(bts_request($site, '/admin/export.php', $owner)['body'], 'name="export_kind" value="' . $kind . '"');
        $answer = bts_request($site, '/admin/export.php', $owner, $form, ['timeout' => 120]);
        $page = html_entity_decode(strip_tags(bts_request($site, '/admin/export.php', $owner)['body']), ENT_QUOTES, 'UTF-8');
        bts_check($answer['status'] === 302 && str_contains($page, 'Export failed. No download was created. The connection to the database was lost while the export read it.'), 'A ' . $kind . ' export that loses the database as it reads the media library fails with that reason (HTTP ' . $answer['status'] . ')');
    }
    file_put_contents($library, $code);

    // Only their table can't be read, as one that is damaged.
    $pdo->exec("RENAME TABLE `{$prefix}media` TO `{$prefix}away`");
    $pdo->exec("CREATE VIEW `{$prefix}media` AS SELECT * FROM `{$prefix}away`");
    $pdo->exec("DROP TABLE `{$prefix}away`");
    foreach (['markdown', 'full'] as $kind) {
        $run = export_files_run($site, $owner, $kind);
        $page = html_entity_decode(strip_tags($run['page']), ENT_QUOTES, 'UTF-8');
        $entries = export_files_entries($run['body']);
        $details = json_decode($entries['markdown/media.json'] ?? '', true);
        bts_check(str_contains($page, '1 file(s) or table(s) could not be read and are not in it: the table ' . $prefix . 'media.') && str_contains($entries['EXPORT.txt'] ?? '', '- the table ' . $prefix . 'media'),
            'A ' . $kind . ' export that can\'t read their table names it, once, on Export and in EXPORT.txt');
        bts_check(($details['items'] ?? null) === [] && count(array_filter(array_keys($entries), static fn(string $name): bool => str_starts_with($name, 'markdown/posts/published/'))) === 1, 'The rest of it is there (' . count($entries) . ' files)');
    }
    bts_site_stop($site);
});

bts_section('A post whose status has capitals or a space', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $prefix = bts_site($site)['prefix'];
    $owner = bts_login($site);
    foreach (['plain', 'capitals', 'space'] as $slug) {
        $form = bts_form_fields(bts_request($site, '/admin/stream-composer.php', $owner)['body'], 'name="stream_body"');
        bts_request($site, '/admin/quick-post.php', $owner, array_replace($form, ['stream_body' => 'The harbor, ' . $slug . '.', 'stream_slug' => $slug, 'stream_submit_action' => 'publish']));
    }
    bts_pdo()->exec("UPDATE `{$prefix}posts` SET status = CASE slug WHEN 'capitals' THEN 'Published' WHEN 'space' THEN 'published ' ELSE status END WHERE post_type = 'stream'");
    $guest = [];
    bts_expect(substr_count(bts_request($site, '/', $guest)['body'], 'data-stream-card data-stream-url=') === 3, 'The site shows all three');
    $entries = export_files_entries(export_files_run($site, $owner, 'markdown')['body']);
    $names = array_values(array_filter(array_keys($entries), static fn(string $name): bool => $name === '' || str_starts_with($name, 'markdown/posts/')));
    sort($names);
    bts_check_same($names, ['markdown/posts/published/capitals.md', 'markdown/posts/published/plain.md', 'markdown/posts/published/space.md'], 'Each is in the export under its own name:');
    bts_site_stop($site);
});

bts_section('A damaged export', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $post = static fn(string $slug): string => "---\ntitle: \"{$slug}\"\nslug: \"{$slug}\"\nstatus: \"published\"\ncontent_type: \"stream\"\ndate: 2026-01-02\n---\n\nThe harbor was calm, said {$slug}.\n";
    $path = bts_temp_file('damaged', '.zip');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('EXPORT.txt', "Bonumark Stream export\nType: full\nVersion: 0.8.11\n");
    $zip->addFromString('markdown/manifest.json', '{"format_version": 2, "items": []}');
    foreach (['whole', 'letter', 'squeezed', 'other'] as $slug) {
        $name = 'markdown/posts/published/' . $slug . '.md';
        $zip->addFromString($name, $post($slug) . ($slug === 'squeezed' ? str_repeat('The same words again. ', 200) : ''));
        $zip->setCompressionName($name, $slug === 'squeezed' ? ZipArchive::CM_DEFLATE : ZipArchive::CM_STORE);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    // One wrong letter, and a compressed entry whose first bytes are gone.
    $bytes = str_replace('The harbor was calm, said letter', 'The harbor was palm, said letter', $bytes);
    $at = strpos($bytes, 'markdown/posts/published/squeezed.md') + strlen('markdown/posts/published/squeezed.md');
    $bytes = substr_replace($bytes, str_repeat("\xFF", 12), $at, 12);
    $form = bts_request($site, '/admin/import.php', $owner);
    bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token($form['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => ['damaged.zip', 'application/zip', $bytes]]]);
    $page = html_entity_decode(strip_tags(bts_request($site, '/admin/import.php', $owner)['body']), ENT_QUOTES, 'UTF-8');
    bts_check(str_contains($page, 'Review 2 prepared item(s)') && str_contains($page, '2 post(s) or Page(s) of this export can\'t be read, so they will not be imported.') && str_contains($page, 'They are: markdown/posts/published/letter.md, markdown/posts/published/squeezed.md.'), 'The preview names both posts that can\'t be read, and holds the other two');
    bts_site_stop($site);
});

bts_finish('Export files test');
