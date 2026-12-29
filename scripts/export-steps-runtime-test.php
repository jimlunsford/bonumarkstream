<?php
/**
 * Exports in steps: HTTP regression test (Work 53).
 *
 * A disposable install holds BMS_EXPORT_STEPS_POSTS published Stream Posts
 * (5,000 by default, at least 3,000, so an export takes several steps) with drafts, scheduled and pinned posts, a reply to a
 * remote post, Pages, media, and a stored content version, and is served
 * with memory_limit=128M and max_execution_time=30. Then:
 *
 * - Admin → Export → Full completes in steps: every request answers within
 *   the time limit, below a fixed memory ceiling, and the last one sends the
 *   ZIP. The archive opens with ZipArchive's consistency check (and unzip -t
 *   when unzip is installed).
 * - Its contents are the ones the single-request export wrote, computed
 *   inside the install with the functions that export used, kept here as the
 *   reference: every Markdown document and both manifests, the static copy
 *   of every tenth Stream Post and of every Page, every archive page, the
 *   home page, both feeds, the sitemap, the assets, the media once, the
 *   stored version, the private SQL, and EXPORT.txt.
 * - A step stopped at any point (its worker is killed) is continued, and the
 *   archive is still complete and consistent.
 * - A forced failure, Cancel, signing out, an export nobody continues for an
 *   hour, and an export folder a day old leave nothing behind.
 * - The archive writer's ZIP64 records, forced from the first byte, are read
 *   by ZipArchive (and unzip) for an archive of more than 65,535 entries.
 *
 * BMS_EXPORT_STEPS_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit, to record its numbers;
 * BMS_EXPORT_STEPS_POSTS sets the number of posts. Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_EXPORT_STEPS_TEST_SOURCE') ?: dirname(__DIR__);
$postCount = max(3000, (int)(getenv('BMS_EXPORT_STEPS_POSTS') ?: 5000));
const EXPORT_STEPS_TIME_LIMIT = 30;
const EXPORT_STEPS_MEMORY_CEILING = 32 * 1048576;
const EXPORT_STEPS_PER_PAGE = 10;

/**
 * The request hook: records each request's peak memory, CPU and wall time,
 * and fatal error, and names the worker of an export request, so the test
 * can stop it part way.
 */
function export_steps_hook(): string
{
    return <<<'PHP'
        <?php
        $GLOBALS['__steps_start'] = microtime(true);
        $GLOBALS['__steps_usage'] = getrusage();
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/admin/export.php')) {
            file_put_contents(rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/export-worker.pid', (string)getmypid());
        }
        register_shutdown_function(static function (): void {
            if (str_ends_with((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '-router.php')) {
                return;
            }
            $now = getrusage();
            $seconds = static fn(array $u): float => $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6;
            $error = error_get_last();
            file_put_contents(rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/measure.log', json_encode([
                'uri' => (string)($_SERVER['REQUEST_URI'] ?? ''),
                'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
                'peak' => memory_get_peak_usage(),
                'cpu' => round($seconds($now) - $seconds($GLOBALS['__steps_usage']), 2),
                'wall' => round(microtime(true) - $GLOBALS['__steps_start'], 2),
                'fatal' => $error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true) ? $error['message'] : '',
            ]) . "\n", FILE_APPEND | LOCK_EX);
        });
        PHP;
}

/** The requests measured since the last call. @return list<array<string,mixed>> */
function export_steps_measurements(string $site): array
{
    $file = bts_site($site)['root'] . '/measure.log';
    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    @unlink($file);
    return array_values(array_map(static fn(string $line): array => (array)json_decode($line, true), $lines));
}

/** Published Stream Posts [$from, $to), with tags, in one statement, then their stored order. */
function export_steps_seed(string $site, int $count): array
{
    return (array)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $sequence = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n FROM ' . $digits . ' a CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c CROSS JOIN ' . $digits . ' e CROSS JOIN ' . $digits . ' f) seq';
        $published = "DATE_ADD('2020-01-01 00:00:00', INTERVAL seq.n * 2357 SECOND)";
        $frontMatter = "CONCAT('{\"stream_created_at\":\"', DATE_FORMAT(" . $published . ", '%Y-%m-%d %H:%i:%s'), '\"}')";
        $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) '
            . "SELECT ?, CONCAT('Exported post ', seq.n), CONCAT('exported-post-', seq.n), 'published', 'stream', '', "
            . "CONCAT('Exported post number ', seq.n, ' has [a link](https://example.com/', seq.n, ') and a few words. ', REPEAT('An ordinary sentence for an ordinary post. ', 6)), "
            . $frontMatter . ", 'Stream', 'stream', CONCAT('content/published/exported-post-', seq.n, '.md'), CONCAT('stream/exported-post-', seq.n, '/index.html'), DATE(" . $published . "), SHA2(seq.n, 256), " . $published . ', ' . $published . ', ' . $published
            . ' FROM ' . $sequence . ' WHERE seq.n < ?')->execute([$owner, (int)$arguments['count']]);
        $pdo->exec('INSERT INTO `' . $prefix . "terms` (term_type, name, slug, created_at, updated_at) VALUES ('category', 'Stream', 'stream', UTC_TIMESTAMP(), UTC_TIMESTAMP()), ('tag', 'exported', 'exported', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $pdo->exec('INSERT INTO `' . $prefix . 'post_terms` (post_id, term_id, is_primary) SELECT p.id, t.id, t.term_type = \'category\' FROM `' . $prefix . 'posts` p CROSS JOIN `' . $prefix . "terms` t WHERE p.post_type = 'stream'");
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, \'\', ?, ?, ?, ?, ?, NULL, ?, ?, \'x\', ?, ?, ?)');
        for ($i = 0; $i < 12; $i++) {
            $created = gmdate('Y-m-d H:i:s', strtotime('2024-06-01 00:00:00 UTC') + $i * 3600);
            $insert->execute([$owner, 'Draft ' . $i, 'draft-' . $i, 'draft', 'stream', 'A draft that is never published.', json_encode(['stream_created_at' => $created]), 'Stream', 'stream', 'content/drafts/draft-' . $i . '.md', substr($created, 0, 10), null, $created, $created, null]);
            $due = gmdate('Y-m-d H:i:s', strtotime('2031-01-01 00:00:00 UTC') + $i * 3600);
            $insert->execute([$owner, 'Scheduled ' . $i, 'scheduled-' . $i, 'scheduled', 'stream', 'A scheduled post.', json_encode(['scheduled_at' => $due]), 'Stream', 'stream', 'content/scheduled/scheduled-' . $i . '.md', substr($due, 0, 10), $due, $created, $created, null]);
        }
        foreach (['about' => 'published', 'colophon' => 'published', 'unfinished' => 'draft'] as $slug => $status) {
            $insert->execute([$owner, ucfirst($slug), $slug, $status, 'page', 'The ' . $slug . ' Page.', '{}', 'Page', 'page', 'content/pages/' . ($status === 'published' ? 'published' : 'drafts') . '/' . $slug . '.md', '2024-02-01', null, '2024-02-01 00:00:00', '2024-02-01 00:00:00', $status === 'published' ? '2024-02-01 00:00:00' : null]);
        }
        $pdo->exec('UPDATE `' . $prefix . "posts` SET is_pinned = 1, pinned_at = published_at WHERE slug IN ('exported-post-7', 'exported-post-1234')");
        // A reply to a remote post: it has its page, but no place in the archive.
        $reply = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'exported-post-3'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . 'activitypub_reply_targets` (post_id, remote_object_id, remote_actor_id, actor_uri, in_reply_to_uri, created_at, updated_at) VALUES (?, 1, 1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')->execute([$reply, 'https://remote.example/users/a', 'https://remote.example/notes/1']);
        @mkdir(bms_public_path('media/2026/01'), 0755, true);
        $image = imagecreatetruecolor(80, 60);
        imagejpeg($image, bms_public_path('media/2026/01/photo.jpg'), 85);
        file_put_contents(bms_public_path('media/2026/01/notes.txt'), str_repeat("Plain text media, compressed in the export.\n", 400));
        $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES ('photo.jpg', 'IMG_1.JPG', 'media/2026/01/photo.jpg', 'image/jpeg', ?, 'A photo', 'A caption', ?, ?, 'cleaned', '', UTC_TIMESTAMP(), '2025-03-01 00:00:00', '2025-03-01 00:00:00')")
            ->execute([filesize(bms_public_path('media/2026/01/photo.jpg')), $owner, hash_file('sha256', bms_public_path('media/2026/01/photo.jpg'))]);
        @mkdir(bms_content_path('versions/exported-post-1'), 0755, true);
        file_put_contents(bms_content_path('versions/exported-post-1/20240101-000000.md'), "An earlier version.\n");
        $set = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $set->execute(['stream_posts_per_page', (string)$arguments['per_page']]);
        $set->execute(['mail_smtp_password', 'never-in-an-export']);
        bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        bts_out(['posts' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . "posts`")->fetchColumn()]);
        PHP, ['count' => $count, 'per_page' => EXPORT_STEPS_PER_PAGE]);
}

/**
 * Start a Full export and continue it until the ZIP arrives, as the owner
 * does. $between runs after each step that did not finish.
 *
 * @return array{response:array,steps:int,seconds:float,page:string}
 */
function export_steps_run(string $site, array &$owner, string $kind = 'full', ?callable $between = null): array
{
    $form = bts_request($site, '/admin/export.php', $owner);
    $started = microtime(true);
    $response = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => $kind], ['timeout' => 300]);
    $steps = 1;
    $page = ['body' => ''];
    while ($response['status'] === 302 && str_contains($response['location'], '/admin/export.php') && $steps < 200) {
        $page = bts_request($site, '/admin/export.php', $owner);
        if ($between !== null) {
            $between($steps, $page['body']);
            $page = bts_request($site, '/admin/export.php', $owner);
        }
        if (!str_contains($page['body'], 'name="export_action" value="continue"')) {
            break;
        }
        $response = bts_request($site, '/admin/export.php', $owner, bts_form_fields($page['body'], 'name="export_action" value="continue"'), ['timeout' => 300]);
        $steps++;
    }
    return ['response' => $response, 'steps' => $steps, 'seconds' => round(microtime(true) - $started, 1), 'page' => (string)$page['body']];
}

/** Every entry of a ZIP, with times of generation made equal. @return array<string,string> */
function export_steps_entries(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('The export does not open with a consistency check.');
    }
    $entries = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $bytes = $zip->getFromIndex($index);
        if (!is_string($bytes)) {
            throw new RuntimeException('An entry of the export cannot be read: ' . $zip->getNameIndex($index));
        }
        $entries[(string)$zip->getNameIndex($index)] = export_steps_normalize($bytes);
    }
    $zip->close();
    return $entries;
}

function export_steps_normalize(string $bytes): string
{
    $bytes = preg_replace('/("generated_at": )"[^"]+"/', '$1"T"', $bytes) ?? $bytes;
    return preg_replace('/^(-- )?Generated: .*$/m', '$1Generated: T', $bytes) ?? $bytes;
}

/**
 * The entries the single-request export wrote, computed inside the install
 * with the functions it used: the Markdown documents and manifest, the
 * static pages of every tenth post and of every Page, every archive page from
 * all records sorted in PHP, the home page, the feeds and sitemap, and the
 * media library details.
 */
function export_steps_reference(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        require_once __DIR__ . '/_bonumark_stream/app/sitemap.php';
        require_once __DIR__ . '/_bonumark_stream/app/portability.php';
        $entries = [];
        // Markdown, as bms_export_markdown_from_database() wrote it.
        $manifest = ['generated_at' => 'T', 'source' => 'database-first-content-records', 'version' => bms_version(), 'format_version' => bms_portability_format_version(), 'items' => []];
        $count = 0;
        foreach (['published' => 'posts/published', 'drafts' => 'posts/drafts', 'scheduled' => 'posts/scheduled', 'pages/published' => 'pages/published', 'pages/drafts' => 'pages/drafts'] as $section => $zipDir) {
            foreach (bms_list_content_records($section) as $page) {
                $slug = bms_slugify((string)($page['slug'] ?? ''));
                if ($slug === '') {
                    $slug = 'content-' . (++$count);
                }
                $zipPath = 'markdown/' . $zipDir . '/' . $slug . '.md';
                $entries[$zipPath] = bms_portability_export_document($page);
                $manifest['items'][] = ['path' => $zipPath, 'title' => (string)($page['title'] ?? ''), 'slug' => $slug, 'status' => (string)($page['status'] ?? ''), 'content_type' => (string)($page['content_type'] ?? $page['post_type'] ?? 'stream'), 'date' => (string)($page['date'] ?? '')];
                $count++;
            }
        }
        $entries['markdown/manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // Media library details: the records bms_portability_media_manifest_items() reads.
        $media = ['format' => 'bonumark-media-library', 'version' => 1, 'generated_at' => 'T', 'items' => iterator_to_array(bms_portability_media_manifest_items(), false)];
        $entries['markdown/media.json'] = json_encode($media, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // The static site, from every published record loaded and sorted.
        bms_set_static_site_export_rendering(true);
        $published = bms_list_content_records('published');
        foreach ($published as $index => $page) {
            if ($index % 10 === 0) {
                $entries['static/' . bms_stream_relative_directory_for_post($page) . '/index.html'] = bms_render_public_content_page($page);
            }
        }
        $perPage = bms_stream_posts_per_page();
        $main = bms_sort_stream_posts(bms_filter_main_stream_posts($published));
        $pages = max(1, (int)ceil(count($main) / $perPage));
        for ($number = 1; $number <= $pages; $number++) {
            $entries[$number === 1 ? 'static/stream/index.html' : 'static/stream/page/' . $number . '/index.html'] = bms_render_stream_index_view(array_slice($main, ($number - 1) * $perPage, $perPage), count($main), false, $number, $pages, 'archive');
        }
        $entries['static/index.html'] = bms_render_stream_index_view(array_slice($main, 0, $perPage), count($main), false, 1, $pages, 'home');
        $feedItems = array_slice(bms_sort_stream_posts(bms_filter_stream_posts($published)), 0, bms_rss_feed_item_count());
        $entries['static/feed.xml'] = bms_render_rss_feed_items($feedItems, 'root');
        $entries['static/stream/feed.xml'] = bms_render_rss_feed_items($feedItems, 'stream');
        $entries['static/sitemap.xml'] = bms_render_xml_sitemap($published, bms_list_page_records('published'));
        $entries['static/robots.txt'] = bms_render_robots_txt();
        foreach (bms_list_page_records('published') as $page) {
            $entries['static/' . bms_page_relative_directory_for_page($page) . '/index.html'] = bms_render_page($page);
        }
        bts_out(['entries' => $entries, 'archive_pages' => $pages, 'published' => count($published), 'markdown' => count($manifest['items'])]);
        PHP);
}

/** The files the export folder holds. @return list<string> */
function export_steps_leftovers(string $site): array
{
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    return array_map(static fn(string $path): string => substr($path, strlen($private) + 1), array_merge(glob($private . '/tmp/exports/*') ?: [], glob($private . '/tmp/static-site-exports/*') ?: []));
}

/**
 * Send a request and stop its process part way through, as a host's time
 * limit or a crash would; then restart the server. True when the request was
 * still at work: it sent no answer.
 */
function export_steps_kill_during(string $site, array $owner, array $form, float $after): bool
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $error, $message, 5);
    if ($socket === false) {
        throw new RuntimeException('Cannot reach the test site: ' . $message);
    }
    // The worker names itself when the request starts; a name left by an
    // earlier request is removed first.
    $pidFile = bts_site($site)['root'] . '/export-worker.pid';
    @unlink($pidFile);
    $body = http_build_query($form);
    $cookie = implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($owner), $owner));
    fwrite($socket, "POST /admin/export.php HTTP/1.1\r\nHost: {$address}\r\nCookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    for ($wait = 0; $wait < 200 && !is_file($pidFile); $wait++) {
        usleep(10000);
    }
    usleep((int)($after * 1000000));
    $pid = (int)@file_get_contents($pidFile);
    if ($pid > 1 && function_exists('posix_kill')) {
        posix_kill($pid, 9);
    }
    stream_set_timeout($socket, 30);
    $answer = (string)stream_get_contents($socket);
    fclose($socket);
    bts_site_restart($site);
    return $answer === '';
}

$hook = sys_get_temp_dir() . '/bms-export-steps-hook-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($hook, export_steps_hook());
$site = bts_site_start(['source' => $source, 'php_ini' => ['memory_limit=128M', 'max_execution_time=' . EXPORT_STEPS_TIME_LIMIT, 'auto_prepend_file=' . $hook]]);
// A failure that the file export-fault.txt switches on, in the middle of the
// static site. It is installed before the server reads the builder, so no
// cached copy of the builder is ever out of date.
$builder = bts_site($site)['root'] . '/_bonumark_stream/app/export-builder.php';
$instrumented = str_replace("                \$cursor['done'] = (int)\$cursor['done'] + 1;\n                return true;\n            }, (int)\$cursor['done'], 50);",
    "                \$cursor['done'] = (int)\$cursor['done'] + 1;\n                if ((int)\$cursor['done'] === 250 && is_file(dirname(__DIR__, 2) . '/export-fault.txt')) { throw new RuntimeException('Injected export failure.'); }\n                return true;\n            }, (int)\$cursor['done'], 50);", (string)file_get_contents($builder), $faultInstalled);
file_put_contents($builder, $instrumented);
$work = sys_get_temp_dir() . '/bms-export-steps-' . bin2hex(random_bytes(4));
mkdir($work, 0700);

// What was left of the export after its first step, in seconds: the next
// section stops steps within it, however fast this machine is.
$secondsLeft = 0.0;

bts_section('A Full export of a ' . number_format($postCount) . '-post site in steps', static function () use ($site, $postCount, $work, &$secondsLeft): void {
    $seeded = export_steps_seed($site, $postCount);
    $owner = bts_login($site);
    export_steps_measurements($site);
    $run = export_steps_run($site, $owner);
    $requests = array_values(array_filter(export_steps_measurements($site), static fn(array $request): bool => $request['method'] === 'POST'));
    $response = $run['response'];
    bts_check($response['status'] === 200 && str_contains(bts_header($response, 'Content-Type'), 'application/zip'), 'The Full export of ' . number_format((int)$seeded['posts']) . ' posts downloads after ' . $run['steps'] . ' step(s) in ' . $run['seconds'] . ' s');
    $cpu = array_column($requests, 'cpu');
    $wall = array_column($requests, 'wall');
    $secondsLeft = (float)array_sum(array_slice($wall, 1));
    $peaks = array_column($requests, 'peak');
    $fatal = array_values(array_filter(array_column($requests, 'fatal')));
    fwrite(STDOUT, '  per step: CPU ' . implode(', ', $cpu) . ' s; wall ' . implode(', ', $wall) . ' s; peak ' . implode(', ', array_map(static fn(int $peak): string => round($peak / 1048576, 1) . ' MB', $peaks)) . "\n");
    bts_check($run['steps'] >= 2 && count($requests) === $run['steps'], 'The export is built in ' . $run['steps'] . ' steps, one request each');
    bts_check($fatal === [] && max($cpu) < EXPORT_STEPS_TIME_LIMIT && max($wall) < EXPORT_STEPS_TIME_LIMIT, 'Every step answers within max_execution_time ' . EXPORT_STEPS_TIME_LIMIT . ' (longest ' . max($wall) . ' s wall, ' . max($cpu) . ' s CPU)' . ($fatal ? ': ' . $fatal[0] : ''));
    bts_check(max($peaks) < EXPORT_STEPS_MEMORY_CEILING, 'Every step stays below ' . (EXPORT_STEPS_MEMORY_CEILING / 1048576) . ' MB at memory_limit 128M (highest ' . round(max($peaks) / 1048576, 1) . ' MB)');
    $zipPath = $work . '/full.zip';
    file_put_contents($zipPath, $response['body']);
    if (trim((string)shell_exec('command -v unzip')) !== '') {
        exec('unzip -tq ' . escapeshellarg($zipPath) . ' 2>&1', $unzip, $status);
        bts_check($status === 0, 'unzip -t finds no errors in the export');
    } else {
        bts_skip('unzip -t of the export', 'the unzip command is not installed.');
    }
    $entries = export_steps_entries($zipPath);
    $reference = export_steps_reference($site);
    $expected = array_map('export_steps_normalize', (array)$reference['entries']);
    $different = [];
    foreach ($expected as $name => $bytes) {
        if (($entries[$name] ?? null) !== $bytes) {
            $different[] = $name;
        }
    }
    bts_check($different === [], 'Every Markdown document, both manifests, the sampled post pages, all ' . $reference['archive_pages'] . ' archive pages, the home page, feeds, sitemap, and Pages are the ones the single-request export wrote (' . count($expected) . ' compared' . ($different ? '; differ: ' . implode(', ', array_slice($different, 0, 5)) : '') . ')');
    $posts = count(array_filter(array_keys($entries), static fn(string $name): bool => preg_match('#^static/stream/[^/]+/index\.html$#', $name) === 1 && !str_starts_with($name, 'static/stream/page/')));
    bts_check($posts === (int)$reference['published'], 'The static copy has a page for each of the ' . $reference['published'] . ' published Stream Posts (' . $posts . ')');
    $markdown = count(array_filter(array_keys($entries), static fn(string $name): bool => str_starts_with($name, 'markdown/') && str_ends_with($name, '.md')));
    bts_check($markdown === (int)$reference['markdown'], 'Markdown carries each of the ' . $reference['markdown'] . ' posts and Pages once');
    $root = bts_site($site)['root'];
    $assetsMatch = true;
    $assets = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/assets', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) {
            $assets++;
            $assetsMatch = $assetsMatch && ($entries['static/assets/' . substr($file->getPathname(), strlen($root . '/assets/'))] ?? null) === file_get_contents($file->getPathname());
        }
    }
    bts_check($assetsMatch && $assets > 0, 'All ' . $assets . ' assets are in static/assets/, byte for byte');
    bts_check(($entries['media/2026/01/photo.jpg'] ?? null) === file_get_contents($root . '/media/2026/01/photo.jpg') && ($entries['media/2026/01/notes.txt'] ?? null) === file_get_contents($root . '/media/2026/01/notes.txt')
        && array_filter(array_keys($entries), static fn(string $name): bool => str_starts_with($name, 'static/media/')) === [], 'Media is stored once, in media/, byte for byte');
    bts_check(($entries['content/versions/exported-post-1/20240101-000000.md'] ?? null) === "An earlier version.\n", 'The stored content version is carried');
    $sql = $entries['database/bonumark.sql'] ?? '';
    $tables = (int)bts_pdo()->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ' . bts_pdo()->quote(str_replace('_', '\\_', bts_site($site)['prefix']) . '%'))->fetchColumn();
    bts_check(str_starts_with($sql, "-- Bonumark Stream database export\n") && substr_count($sql, '-- Table: ') === $tables && substr_count($sql, 'INSERT INTO `' . bts_site($site)['prefix'] . 'posts`') === (int)$seeded['posts'] && !str_contains($sql, 'never-in-an-export'), 'The private SQL copy lists all ' . $tables . ' tables and every post, without the SMTP password');
    bts_check(str_contains($entries['EXPORT.txt'] ?? '', "Type: full\n") && str_contains($entries['EXPORT.txt'] ?? '', 'copy media/ to static/media/'), 'EXPORT.txt names the type and where the static copy finds its media');
    bts_check(export_steps_leftovers($site) === [], 'Nothing is left in the export folders after the download');
});

bts_section('A step stopped part way is continued', static function () use ($site, $work, &$secondsLeft): void {
    $owner = bts_login($site);
    $kills = 0;
    $run = export_steps_run($site, $owner, 'full', static function (int $step, string $page) use ($site, &$owner, &$kills, &$secondsLeft): void {
        // Stop the next step part way twice, at different points: after 1.5
        // and 4 seconds, or sooner when the whole export has less left.
        foreach ($step === 1 ? [min(1.5, $secondsLeft * 0.15), min(4.0, $secondsLeft * 0.4)] : [] as $after) {
            $page = bts_request($site, '/admin/export.php', $owner)['body'];
            if (preg_match('/name="export_token" value="([a-f0-9]+)"/', $page, $match) === 1
                && export_steps_kill_during($site, $owner, ['csrf_token' => bts_token($page), 'export_action' => 'continue', 'export_token' => $match[1]], $after)) {
                $kills++;
            }
        }
    });
    $response = $run['response'];
    bts_check($kills === 2 && $response['status'] === 200 && str_contains(bts_header($response, 'Content-Type'), 'application/zip'), 'After ' . $kills . ' step(s) were stopped part way, Continue Export finishes the export (' . $run['steps'] . ' more steps)');
    $zipPath = $work . '/resumed.zip';
    file_put_contents($zipPath, $response['body']);
    $entries = export_steps_entries($zipPath);
    $complete = export_steps_entries($work . '/full.zip');
    $missing = array_diff(array_keys($complete), array_keys($entries));
    $different = array_filter(array_keys($complete), static fn(string $name): bool => isset($entries[$name]) && $entries[$name] !== $complete[$name] && !in_array($name, ['database/bonumark.sql', 'EXPORT.txt'], true));
    bts_check($missing === [] && count($entries) === count($complete) && $different === [], 'The archive opens with a consistency check and holds exactly the entries of an uninterrupted export (' . count($entries) . ')');
    bts_check(export_steps_leftovers($site) === [], 'Nothing is left in the export folders');
});

bts_section('Exports that stop leave nothing behind', static function () use ($site, $faultInstalled): void {
    $owner = bts_login($site);
    $root = bts_site($site)['root'];
    // A forced failure in the middle of the static site.
    bts_check($faultInstalled === 1, 'The failure can be injected in the static site');
    file_put_contents($root . '/export-fault.txt', 'on');
    try {
        $run = export_steps_run($site, $owner);
    } finally {
        unlink($root . '/export-fault.txt');
    }
    bts_check($run['response']['status'] === 302 && !str_contains(bts_header($run['response'], 'Content-Type'), 'zip') && str_contains($run['page'], 'Export failed. No download was created.'), 'A failure part way, after ' . $run['steps'] . ' step(s), sends no download and says the export failed');
    bts_check(export_steps_leftovers($site) === [] && !str_contains($run['page'], 'name="export_action" value="continue"'), 'The failed export leaves nothing behind and offers nothing to continue');

    // Cancel after the first step.
    $form = bts_request($site, '/admin/export.php', $owner);
    $first = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    $page = bts_request($site, '/admin/export.php', $owner);
    bts_check($first['status'] === 302 && str_contains($page['body'], 'Full package export in progress') && export_steps_leftovers($site) !== [], 'An unfinished export shows its progress and keeps its folder');
    bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($page['body']), 'export_action' => 'cancel']);
    bts_check(export_steps_leftovers($site) === [], 'Cancel Export removes it');

    // Sign out after the first step.
    $form = bts_request($site, '/admin/export.php', $owner);
    bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    $logout = bts_request($site, '/admin/logout.php', $owner);
    bts_request($site, '/admin/logout.php', $owner, ['csrf_token' => bts_token($logout['body'])]);
    bts_check(export_steps_leftovers($site) === [], 'Signing out removes an unfinished export');

    // An export nobody continues for an hour is removed on the next visit.
    $owner = bts_login($site);
    $form = bts_request($site, '/admin/export.php', $owner);
    bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'database'], ['timeout' => 300]);
    $form = bts_request($site, '/admin/export.php', $owner);
    bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    $states = glob($root . '/_bonumark_stream/tmp/exports/export-*/state.json') ?: [];
    foreach ($states as $state) {
        $job = json_decode((string)file_get_contents($state), true);
        $job['updated_at'] = time() - 7200;
        file_put_contents($state, json_encode($job));
    }
    $page = bts_request($site, '/admin/export.php', $owner);
    bts_check(count($states) === 1 && export_steps_leftovers($site) === [] && !str_contains($page['body'], 'export in progress'), 'An export left for two hours is removed when Export is opened again');

    // A folder a day old is swept, as other abandoned temporary files are.
    $form = bts_request($site, '/admin/export.php', $owner);
    bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    $folders = glob($root . '/_bonumark_stream/tmp/exports/export-*') ?: [];
    foreach ($folders as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
            touch($item->getPathname(), time() - 2 * 86400);
        }
        touch($folder, time() - 2 * 86400);
    }
    bts_request($site, '/admin/import.php', $owner);
    bts_check(count($folders) === 1 && export_steps_leftovers($site) === [], 'Opening Admin → Import sweeps an export folder untouched for two days');
});

bts_section('ZIP64 records', static function () use ($site): void {
    $result = bts_run($site, <<<'PHP'
        define('BMS_ZIP_WRITER_ZIP64_FROM', 1);
        require_once __DIR__ . '/_bonumark_stream/app/export-builder.php';
        $folder = bms_root_path('tmp/zip64-check');
        @mkdir($folder, 0700, true);
        file_put_contents($folder . '/text.txt', str_repeat("A line of text.\n", 40000));
        $writer = BMS_ZipWriter::open($folder . '/test.zip', $folder . '/central.bin', []);
        $writer->addFile('deflated.txt', $folder . '/text.txt', true);
        $writer->addFile('stored.txt', $folder . '/text.txt', false);
        $state = $writer->state();
        // A step that stops after writing part of an entry.
        $writer->addString('partial.txt', 'This entry is cut off.');
        $writer->close();
        $writer = BMS_ZipWriter::open($folder . '/test.zip', $folder . '/central.bin', $state);
        for ($i = 0; $i < 66000; $i++) {
            $writer->addString(sprintf('many/%05d.txt', $i), 'Entry ' . $i);
        }
        $writer->addString('naïve/ünïcode.txt', 'A UTF-8 name.');
        $writer->finish();
        $writer->close();
        $zip = new ZipArchive();
        $opened = $zip->open($folder . '/test.zip', ZipArchive::CHECKCONS) === true;
        $result = ['opened' => $opened, 'entries' => $opened ? $zip->numFiles : 0,
            'deflated' => $opened && $zip->getFromName('deflated.txt') === file_get_contents($folder . '/text.txt'),
            'stored' => $opened && $zip->getFromName('stored.txt') === file_get_contents($folder . '/text.txt'),
            'last' => $opened ? (string)$zip->getFromName('many/65999.txt') : '',
            'utf8' => $opened ? (string)$zip->getFromName('naïve/ünïcode.txt') : '',
            'partial' => $opened && $zip->locateName('partial.txt') !== false];
        if ($opened) {
            $zip->close();
        }
        if (trim((string)shell_exec('command -v unzip')) !== '') {
            exec('unzip -tq ' . escapeshellarg($folder . '/test.zip') . ' 2>&1', $output, $status);
            $result['unzip'] = $status;
        }
        foreach (glob($folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($folder);
        bts_out($result);
        PHP);
    bts_check(($result['opened'] ?? false) === true && ($result['entries'] ?? 0) === 66003, 'An archive written with ZIP64 records from its first byte, of ' . number_format(66003) . ' entries, opens with a consistency check');
    bts_check(($result['deflated'] ?? false) && ($result['stored'] ?? false) && ($result['last'] ?? '') === 'Entry 65999' && ($result['utf8'] ?? '') === 'A UTF-8 name.', 'Its compressed, stored, and UTF-8 named entries read back exactly');
    bts_check(($result['partial'] ?? true) === false, 'An entry cut off by a stopped step is not in the archive');
    if (isset($result['unzip'])) {
        bts_check($result['unzip'] === 0, 'unzip -t finds no errors in it');
    } else {
        bts_skip('unzip -t of the ZIP64 archive', 'the unzip command is not installed.');
    }
});

$log = (string)@file_get_contents(bts_site($site)['root'] . '/http.log');
$problems = [];
foreach (preg_split('/\R/', $log) ?: [] as $line) {
    if (preg_match('/Allowed memory size|PHP (?:Fatal|Warning|Parse)|Uncaught/', $line) === 1) {
        $problems[] = trim($line);
    }
}
bts_check($problems === [], 'PHP logged no error or warning (' . count($problems) . ' found)' . ($problems ? ': ' . $problems[0] : ''));
@unlink($hook);
bts_remove_tree($work);
bts_finish('Export steps test');
