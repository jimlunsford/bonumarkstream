<?php
/**
 * Imports in steps: HTTP regression test (Work 53).
 *
 * Disposable installs served with memory_limit=128M and max_execution_time=30
 * import, through Admin → Import over real HTTP:
 *
 * - A Bonumark export of BMS_IMPORT_STEPS_POSTS posts (15,000 by default)
 *   from the import folder: the preview is created, read page by page, and
 *   confirmed in steps. Every post is imported exactly once, and no request
 *   goes above a fixed memory ceiling; the preview takes the same memory as
 *   one of 1,000 posts.
 * - A JSON file of 5,001 items: all 5,001 are imported, and the same file
 *   again adds none.
 * - Items that cannot be stored as they are: an over-long title, slug, tag,
 *   and description, and a date that is no date. The preview names each
 *   with the reason, the import skips them and imports the rest, and none is
 *   written in part. An item the database refuses while it is being written
 *   (a CHECK constraint on the tag) is rolled back whole, named with the
 *   reason, and the rest continue.
 * - An import whose requests are stopped part way, several times, then
 *   restarted from item 1 with "Rename duplicate slugs": every item is
 *   imported exactly once, with its tags.
 * - A preview an earlier version wrote as a file, and a database preview of
 *   another format: each is refused, discarded with the files it staged, and
 *   the owner is asked to create it again.
 * - A Full export unzipped and zipped again inside one folder, as macOS
 *   does: imported with its media.
 *
 * BMS_IMPORT_STEPS_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit, to record its numbers.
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

$source = (string)getenv('BMS_IMPORT_STEPS_TEST_SOURCE') ?: dirname(__DIR__);
$postCount = max(2000, (int)(getenv('BMS_IMPORT_STEPS_POSTS') ?: 15000));
const IMPORT_STEPS_TIME_LIMIT = 30;
const IMPORT_STEPS_MEMORY_CEILING = 24 * 1048576;

/** The request hook: each request's peak memory, CPU and wall time, and fatal error; and the worker of an import request. */
function import_steps_hook(): string
{
    return <<<'PHP'
        <?php
        $GLOBALS['__steps_start'] = microtime(true);
        $GLOBALS['__steps_usage'] = getrusage();
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/admin/import.php')) {
            file_put_contents(rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/import-worker.pid', (string)getmypid());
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
                'action' => (string)($_POST['import_action'] ?? ''),
                'peak' => memory_get_peak_usage(),
                'cpu' => round($seconds($now) - $seconds($GLOBALS['__steps_usage']), 2),
                'wall' => round(microtime(true) - $GLOBALS['__steps_start'], 2),
                'fatal' => $error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true) ? $error['message'] : '',
            ]) . "\n", FILE_APPEND | LOCK_EX);
        });
        PHP;
}

/** @return list<array<string,mixed>> the requests measured since the last call */
function import_steps_measurements(string $site): array
{
    $file = bts_site($site)['root'] . '/measure.log';
    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    @unlink($file);
    return array_values(array_map(static fn(string $line): array => (array)json_decode($line, true), $lines));
}

function import_steps_notices(string $html): string
{
    preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Create a preview from an upload or from the import folder; returns the Import page that follows. */
function import_steps_preview(string $site, array &$cookies, string $name, ?string $bytes = null): array
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    if ($bytes === null) {
        return bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => $name], ['timeout' => 300]);
    }
    return bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => [$name, 'application/octet-stream', $bytes]], 'timeout' => 300]);
}

/**
 * Confirm the preview and continue until it ends, as the owner does.
 *
 * @return array{steps:int,final:string,location:string}
 */
function import_steps_confirm(string $site, array &$cookies, array $options, int $limit = 100): array
{
    $final = '';
    $location = '';
    for ($steps = 0; $steps < $limit; $steps++) {
        $page = bts_request($site, '/admin/import.php', $cookies, null, ['timeout' => 300]);
        if (!str_contains($page['body'], 'name="preview_token"')) {
            return ['steps' => $steps, 'final' => $final !== '' ? $final : import_steps_notices($page['body']), 'location' => $location];
        }
        $response = bts_request($site, '/admin/import.php', $cookies, array_merge(bts_form_fields($page['body'], 'name="preview_token"'), $options), ['timeout' => 300]);
        $location = $response['location'];
        if ($response['status'] !== 302) {
            throw new RuntimeException('An import step answered HTTP ' . $response['status'] . '.');
        }
        if (!str_contains($location, '/admin/import.php')) {
            $after = bts_request($site, (string)parse_url($location, PHP_URL_PATH) . (parse_url($location, PHP_URL_QUERY) ? '?' . parse_url($location, PHP_URL_QUERY) : ''), $cookies);
            return ['steps' => $steps + 1, 'final' => import_steps_notices($after['body']), 'location' => $location];
        }
        $final = '';
        $options = array_diff_key($options, ['range_start' => true]);
    }
    throw new RuntimeException('The import did not finish within ' . $limit . ' steps.');
}

/**
 * Send a confirmation and stop its process part way through, once $items
 * items are in, as a host's time limit or a crash would; then restart the
 * server. Returns whether it was still running when it was stopped.
 */
function import_steps_kill_during(string $site, array $cookies, array $form, int $items): bool
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $error, $message, 5);
    if ($socket === false) {
        throw new RuntimeException('Cannot reach the test site: ' . $message);
    }
    // The worker names itself when the request starts; a name left by an
    // earlier request is removed first.
    $pidFile = bts_site($site)['root'] . '/import-worker.pid';
    @unlink($pidFile);
    $body = http_build_query($form);
    $cookie = implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    fwrite($socket, "POST /admin/import.php HTTP/1.1\r\nHost: {$address}\r\nCookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    for ($wait = 0; $wait < 200 && !is_file($pidFile); $wait++) {
        usleep(10000);
    }
    // The count is asked for every few milliseconds, so the process stops
    // soon after, however fast the machine is.
    do {
        $enough = import_steps_count($site) >= $items;
        [$read, $none] = [[$socket], null];
        $answered = (int)stream_select($read, $none, $none, 0, $enough ? 0 : 5000) > 0;
    } while (!$enough && !$answered);
    $pid = (int)@file_get_contents($pidFile);
    if ($pid > 1) {
        posix_kill($pid, 9);
    }
    stream_set_timeout($socket, 30);
    stream_get_contents($socket);
    fclose($socket);
    bts_site_restart($site);
    return $enough && !$answered && $pid > 1;
}

/** Change the session behind $cookies with PHP code that sees $_SESSION and $arguments. */
function import_steps_session(string $site, array $cookies, string $code, array $arguments = []): void
{
    $root = bts_site($site)['root'];
    $sessionId = '';
    foreach ($cookies as $value) {
        if (is_file($root . '/sessions/sess_' . $value)) {
            $sessionId = $value;
        }
    }
    if ($sessionId === '') {
        throw new RuntimeException('The owner\'s session file was not found.');
    }
    $script = $root . '/bts-session-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($script, "<?php\nsession_save_path(" . var_export($root . '/sessions', true) . ");\nsession_id(" . var_export($sessionId, true) . ");\nsession_start();\n\$arguments = json_decode(" . var_export(json_encode($arguments), true) . ", true);\n" . $code . "\nsession_write_close();\n");
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $status);
    unlink($script);
    if ($status !== 0) {
        throw new RuntimeException('Could not change the session: ' . implode(' ', $output));
    }
}

function import_steps_count(string $site, string $where = "post_type = 'stream'"): int
{
    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'posts` WHERE ' . $where)->fetchColumn();
}

$hook = sys_get_temp_dir() . '/bms-import-steps-hook-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($hook, import_steps_hook());
$limits = ['memory_limit=128M', 'max_execution_time=' . IMPORT_STEPS_TIME_LIMIT, 'auto_prepend_file=' . $hook];
$work = sys_get_temp_dir() . '/bms-import-steps-' . bin2hex(random_bytes(4));
mkdir($work, 0700);

bts_section('A ' . number_format($postCount) . '-post Bonumark export at memory_limit=128M', static function () use ($source, $limits, $postCount, $work): void {
    // The export: posts with tags, drafts, and a Page, exported in steps.
    $origin = bts_site_start(['source' => $source]);
    bts_run($origin, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $sequence = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n FROM ' . $digits . ' a CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c CROSS JOIN ' . $digits . ' e CROSS JOIN ' . $digits . ' f) seq';
        $published = "DATE_ADD('2018-01-01 00:00:00', INTERVAL seq.n * 1931 SECOND)";
        $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) '
            . "SELECT ?, CONCAT('Archived note ', seq.n), CONCAT('archived-note-', seq.n), IF(MOD(seq.n, 97) = 0, 'draft', 'published'), 'stream', '', "
            . "CONCAT('Archived note ', seq.n, ' about ', ELT(1 + MOD(seq.n, 4), 'rivers', 'trains', 'gardens', 'birds'), '. ', REPEAT('Words of an ordinary note. ', 8)), "
            . "CONCAT('{\"stream_created_at\":\"', DATE_FORMAT(" . $published . ", '%Y-%m-%d %H:%i:%s'), '\"}'), 'Stream', 'stream', CONCAT(IF(MOD(seq.n, 97) = 0, 'content/drafts/', 'content/published/'), 'archived-note-', seq.n, '.md'), NULL, DATE(" . $published . "), SHA2(seq.n, 256), " . $published . ', ' . $published . ', IF(MOD(seq.n, 97) = 0, NULL, ' . $published . ')'
            . ' FROM ' . $sequence . ' WHERE seq.n < ?')->execute([$owner, (int)$arguments['count']]);
        $pdo->exec('INSERT INTO `' . $prefix . "terms` (term_type, name, slug, created_at, updated_at) VALUES ('category', 'Stream', 'stream', UTC_TIMESTAMP(), UTC_TIMESTAMP()), ('tag', 'archive', 'archive', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $pdo->exec('INSERT INTO `' . $prefix . 'post_terms` (post_id, term_id, is_primary) SELECT p.id, t.id, t.term_type = \'category\' FROM `' . $prefix . 'posts` p CROSS JOIN `' . $prefix . 'terms` t');
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, 'About', 'about', 'published', 'page', '', 'About this archive.', '{}', 'Page', 'page', 'content/pages/published/about.md', '2018-01-01', 'x', '2018-01-01 00:00:00', '2018-01-01 00:00:00', '2018-01-01 00:00:00')")->execute([$owner]);
        bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        bts_out(true);
        PHP, ['count' => $postCount]);
    $owner = bts_login($origin);
    $form = bts_request($origin, '/admin/export.php', $owner);
    $response = bts_request($origin, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'markdown'], ['timeout' => 300]);
    while ($response['status'] === 302) {
        $page = bts_request($origin, '/admin/export.php', $owner);
        $response = bts_request($origin, '/admin/export.php', $owner, bts_form_fields($page['body'], 'name="export_action" value="continue"'), ['timeout' => 300]);
    }
    $exportPath = $work . '/large-export.zip';
    file_put_contents($exportPath, $response['body']);
    $originSlugs = bts_pdo()->query('SELECT slug FROM `' . bts_site($origin)['prefix'] . "posts` ORDER BY slug")->fetchAll(PDO::FETCH_COLUMN);
    bts_site_stop($origin);
    bts_check(str_contains(bts_header($response, 'Content-Type'), 'zip') && count($originSlugs) === $postCount + 1, 'The export of ' . number_format($postCount) . ' posts and a Page is ' . round(filesize($exportPath) / 1048576, 1) . ' MB');

    // The same export cut to its first 1,000 posts, for the memory comparison.
    $small = new ZipArchive();
    $small->open($work . '/small-export.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $large = new ZipArchive();
    $large->open($exportPath);
    $kept = 0;
    for ($index = 0; $index < $large->numFiles; $index++) {
        $name = (string)$large->getNameIndex($index);
        if (str_starts_with($name, 'markdown/posts/') && ++$kept > 1000) {
            continue;
        }
        $small->addFromString($name, (string)$large->getFromIndex($index));
    }
    $large->close();
    $small->close();

    $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $cookies = bts_login($site);
    $folder = bts_site($site)['root'] . '/_bonumark_stream/imports';
    mkdir($folder, 0755);
    copy($work . '/small-export.zip', $folder . '/small-export.zip');
    copy($exportPath, $folder . '/large-export.zip');

    import_steps_measurements($site);
    import_steps_preview($site, $cookies, 'small-export.zip');
    $smallPeak = max(array_column(array_filter(import_steps_measurements($site), static fn(array $r): bool => $r['action'] === 'preview'), 'peak'));
    $clear = bts_request($site, '/admin/import.php', $cookies);
    bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($clear['body']), 'import_action' => 'clear']);

    $preview = import_steps_preview($site, $cookies, 'large-export.zip');
    $created = array_values(array_filter(import_steps_measurements($site), static fn(array $r): bool => $r['action'] === 'preview'));
    $largePeak = (int)($created[0]['peak'] ?? PHP_INT_MAX);
    bts_check($preview['status'] === 200 && str_contains($preview['body'], 'name="preview_token"') && str_contains($preview['body'], 'Review ' . ($postCount + 1) . ' prepared item(s)'), 'The preview of all ' . number_format($postCount + 1) . ' items is created in one request (' . ($created[0]['cpu'] ?? '?') . ' s CPU)');
    bts_check($largePeak < IMPORT_STEPS_MEMORY_CEILING && $largePeak - $smallPeak < 4 * 1048576, 'Creating it takes ' . round($largePeak / 1048576, 1) . ' MB at its peak, against ' . round($smallPeak / 1048576, 1) . ' MB for 1,000 posts');

    // Page through it: the first page, the next, one in the middle, the last.
    $lastPage = (int)ceil(($postCount + 1) / 50);
    $pagesRead = true;
    foreach ([1, 2, intdiv($lastPage, 2), $lastPage] as $number) {
        $page = bts_request($site, '/admin/import.php?preview_page=' . $number, $cookies);
        $first = ($number - 1) * 50 + 1;
        $pagesRead = $pagesRead && str_contains($page['body'], '<span>#' . $first . '</span>') && str_contains($page['body'], 'Page ' . $number . ' of ' . $lastPage);
    }
    $views = array_column(import_steps_measurements($site), 'peak');
    bts_check($pagesRead && max($views) < IMPORT_STEPS_MEMORY_CEILING, 'Its pages read back, the last page ' . $lastPage . ' too, each in at most ' . round(max($views) / 1048576, 1) . ' MB');

    $result = import_steps_confirm($site, $cookies, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'preserve_dates' => '1']);
    $steps = array_values(array_filter(import_steps_measurements($site), static fn(array $r): bool => $r['action'] === 'import'));
    $cpu = array_column($steps, 'cpu');
    $wall = array_column($steps, 'wall');
    $peaks = array_column($steps, 'peak');
    fwrite(STDOUT, '  steps: ' . count($steps) . '; CPU ' . min($cpu) . '–' . max($cpu) . ' s; wall ' . min($wall) . '–' . max($wall) . ' s; peak ' . round(max($peaks) / 1048576, 1) . " MB\n");
    bts_check(str_contains($result['final'], 'Import complete') && count($steps) >= 2, 'The import completes in ' . count($steps) . ' steps: ' . substr($result['final'], 0, 120));
    bts_check(array_filter(array_column($steps, 'fatal')) === [] && max($wall) < IMPORT_STEPS_TIME_LIMIT && max($peaks) < IMPORT_STEPS_MEMORY_CEILING, 'Every step answers within max_execution_time ' . IMPORT_STEPS_TIME_LIMIT . ' and below ' . (IMPORT_STEPS_MEMORY_CEILING / 1048576) . ' MB (longest ' . max($wall) . ' s, highest ' . round(max($peaks) / 1048576, 1) . ' MB)');
    $slugs = bts_pdo()->query('SELECT slug FROM `' . bts_site($site)['prefix'] . 'posts` ORDER BY slug')->fetchAll(PDO::FETCH_COLUMN);
    bts_check($slugs === $originSlugs, 'Every post and the Page are imported exactly once, with their slugs (' . count($slugs) . ' of ' . count($originSlugs) . ')');
    $untagged = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'posts` p WHERE p.post_type = \'stream\' AND NOT EXISTS (SELECT 1 FROM `' . bts_site($site)['prefix'] . 'post_terms` pt JOIN `' . bts_site($site)['prefix'] . "terms` t ON t.id = pt.term_id AND t.slug = 'archive' WHERE pt.post_id = p.id)")->fetchColumn();
    bts_check($untagged === 0, 'Each imported post has its tag');
    $rows = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'import_preview_items`')->fetchColumn();
    bts_check($rows === 0, 'The finished import removes its preview rows');
    bts_site_stop($site);
});

bts_section('A JSON file of 5,001 items', static function () use ($source, $limits): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $cookies = bts_login($site);
    $items = [];
    for ($i = 1; $i <= 5001; $i++) {
        $items[] = ['title' => 'Item ' . $i, 'slug' => 'json-item-' . $i, 'body' => 'The body of item ' . $i . '.', 'date' => '2024-05-01T12:00:00Z', 'status' => 'published', 'tags' => ['json']];
    }
    $json = (string)json_encode(['posts' => $items]);
    $preview = import_steps_preview($site, $cookies, 'items.json', $json);
    bts_check(str_contains($preview['body'], 'Review 5001 prepared item(s)') && str_contains($preview['body'], 'Prepared 5,001 JSON record(s) for import.'), 'All 5,001 items are prepared, with no limit of 5,000');
    $result = import_steps_confirm($site, $cookies, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'preserve_dates' => '1']);
    bts_check(import_steps_count($site) === 5001 && (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "posts` WHERE slug = 'json-item-5001'")->fetchColumn() === 1, 'All 5,001 are imported, item 5,001 too (' . $result['steps'] . ' steps)');
    import_steps_preview($site, $cookies, 'items.json', $json);
    $again = import_steps_confirm($site, $cookies, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'preserve_dates' => '1']);
    bts_check(import_steps_count($site) === 5001 && str_contains($again['final'], 'Skipped 5001 duplicate item(s)'), 'Importing the file again adds none: ' . substr($again['final'], 0, 100));
    bts_site_stop($site);
});

bts_section('Items that cannot be stored', static function () use ($source, $limits): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $cookies = bts_login($site);
    $prefix = bts_site($site)['prefix'];
    // The database refuses one tag, as it might refuse any value.
    bts_pdo()->exec('ALTER TABLE `' . $prefix . "terms` ADD CONSTRAINT `" . $prefix . "refuse` CHECK (slug <> 'refused-by-the-database')");
    $items = [
        ['title' => 'First ordinary', 'slug' => 'first-ordinary', 'body' => 'One.', 'status' => 'published', 'tags' => ['kept']],
        ['title' => str_repeat('Long title ', 31) . 'end', 'slug' => 'too-long-title', 'body' => 'Two.', 'status' => 'published'],
        ['title' => 'Long tag', 'slug' => 'long-tag', 'body' => 'Three.', 'status' => 'published', 'tags' => [str_repeat('t', 250), 'short']],
        ['title' => 'Long slug', 'slug' => str_repeat('slug-', 50), 'body' => 'Four.', 'status' => 'published'],
        ['title' => 'Long description', 'slug' => 'long-description', 'body' => 'Five.', 'description' => str_repeat('d', 70000), 'status' => 'published'],
        ['title' => 'No such date', 'slug' => 'no-such-date', 'body' => 'Six.', 'date' => '2026-02-30', 'status' => 'published'],
        ['title' => 'Refused while written', 'slug' => 'refused-while-written', 'body' => 'Seven.', 'status' => 'published', 'tags' => ['Refused by the database']],
        ['title' => 'Last ordinary', 'slug' => 'last-ordinary', 'body' => 'Eight.', 'status' => 'published', 'tags' => ['kept']],
    ];
    $preview = import_steps_preview($site, $cookies, 'problems.json', (string)json_encode($items));
    $notice = import_steps_notices($preview['body']);
    bts_check(str_contains($notice, '5 item(s) cannot be imported as they are')
        && str_contains($notice, '#2 Long title Long title') && str_contains($notice, 'Its title is 344 characters long')
        && str_contains($notice, '#3 Long tag') && str_contains($notice, 'Its tag “tttttttttttttttttttttttttttttttttttttttt…” is 250 characters long')
        && str_contains($notice, '#4 Long slug') && str_contains($notice, 'Its slug is 249 characters long')
        && str_contains($notice, '#5 Long description') && str_contains($notice, 'Its description is larger than 64 KB')
        && str_contains($notice, '#6 No such date') && str_contains($notice, 'Its date, 2026-02-30, is not a calendar date'), 'The preview names each item that cannot be stored, with the reason');
    $filtered = bts_request($site, '/admin/import.php?items=problems', $cookies);
    bts_check(str_contains($filtered['body'], 'Displaying 5 of 5 item(s) that cannot be imported') && !str_contains($filtered['body'], '<span>#1</span>'), 'The preview lists only those items when asked');
    $result = import_steps_confirm($site, $cookies, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'preserve_dates' => '1']);
    $slugs = bts_pdo()->query('SELECT slug FROM `' . $prefix . "posts` ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    bts_check($slugs === ['first-ordinary', 'last-ordinary'], 'Only the items that can be stored are imported (' . implode(', ', $slugs) . ')');
    $page = bts_request($site, '/admin/import.php', $cookies);
    $notice = import_steps_notices($page['body']);
    bts_check(str_contains($result['final'], '6 item(s) could not be imported and were skipped') && str_contains($notice, '6 item(s) could not be imported')
        && str_contains($notice, '#7 Refused while written The database did not accept it'), 'After the import, every item that was not imported is named with the reason, the one the database refused too');
    $orphans = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'post_terms` pt LEFT JOIN `' . $prefix . 'posts` p ON p.id = pt.post_id WHERE p.id IS NULL')->fetchColumn();
    $refusedTerms = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . "terms` WHERE slug IN ('short', 'refused-by-the-database')")->fetchColumn();
    bts_check($orphans === 0 && $refusedTerms === 0, 'Nothing of a refused item is written: no post, no tag, no tag link');
    bts_check(!str_contains($page['body'], 'name="preview_token"') && str_contains($page['body'], 'Clear Preview'), 'The finished import keeps its list of failures until it is cleared, and offers nothing more to import');
    bts_site_stop($site);
});

bts_section('Requests stopped part way, and retries with Rename duplicate slugs', static function () use ($source, $limits): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $cookies = bts_login($site);
    $prefix = bts_site($site)['prefix'];
    $count = 2500;
    $items = [];
    for ($i = 1; $i <= $count; $i++) {
        $items[] = ['title' => 'Resumed item ' . $i, 'slug' => 'resumed-item-' . $i, 'body' => 'Resumed body ' . $i . '.', 'status' => 'published', 'tags' => ['first', 'second-' . ($i % 9)]];
    }
    import_steps_preview($site, $cookies, 'resumed.json', (string)json_encode($items));
    $kills = 0;
    foreach ([150, 300, 450, 600] as $enough) {
        $page = bts_request($site, '/admin/import.php', $cookies);
        $fields = array_merge(bts_form_fields($page['body'], 'name="preview_token"'), ['target_status' => 'published', 'duplicate_policy' => 'rename', 'range_start' => '1', 'batch_size' => '0']);
        $kills += import_steps_kill_during($site, $cookies, $fields, $enough) ? 1 : 0;
    }
    $partial = import_steps_count($site);
    bts_check($kills === 4 && $partial >= 600 && $partial < $count, 'Four confirmations are stopped part way, each restarted from item 1 with Rename duplicate slugs; ' . $partial . ' items are in so far');
    $result = import_steps_confirm($site, $cookies, ['target_status' => 'published', 'duplicate_policy' => 'rename', 'range_start' => '1']);
    $total = import_steps_count($site);
    $distinct = (int)bts_pdo()->query('SELECT COUNT(DISTINCT title) FROM `' . $prefix . "posts`")->fetchColumn();
    $renamed = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . "posts` WHERE slug NOT REGEXP '^resumed-item-[0-9]+$'")->fetchColumn();
    bts_check(str_contains($result['final'], 'Import complete') && $total === $count && $distinct === $count && $renamed === 0, 'Continuing finishes the import with every item exactly once and no renamed copy (' . $total . ' posts, ' . $distinct . ' distinct, ' . $renamed . ' renamed)');
    $links = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'post_terms` pt JOIN `' . $prefix . "terms` t ON t.id = pt.term_id WHERE t.term_type = 'tag'")->fetchColumn();
    bts_check($links === 2 * $count, 'Every item has both its tags (' . $links . ' tag links)');
    bts_site_stop($site);
});

bts_section('Previews from earlier versions', static function () use ($source, $limits): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $cookies = bts_login($site);
    $root = bts_site($site)['root'] . '/_bonumark_stream';
    $prefix = bts_site($site)['prefix'];
    // A file preview, as versions before this one wrote it, with staged media
    // and a WordPress post that was private there and lacks the mark that
    // keeps it a draft.
    $legacyToken = bin2hex(random_bytes(16));
    $stagedToken = bin2hex(random_bytes(12));
    @mkdir($root . '/import-staging/previews', 0700, true);
    @mkdir($root . '/import-staging/' . $stagedToken, 0700, true);
    file_put_contents($root . '/import-staging/' . $stagedToken . '/photo.jpg', 'staged');
    $legacyFile = $root . '/import-staging/previews/' . $legacyToken . '.json';
    file_put_contents($legacyFile, json_encode(['token' => $legacyToken, 'importer' => 'WordPress WXR', 'items' => [['title' => 'Private in WordPress', 'slug' => 'private-in-wordpress', 'body' => "Private.\n\n![Photo](bms-import-media://" . $stagedToken . '/photo.jpg)', 'status' => 'draft', 'meta' => []]]], JSON_UNESCAPED_SLASHES));
    import_steps_session($site, $cookies, '$_SESSION["bms_import_preview"] = ["token" => $arguments["token"], "filename" => "wordpress.xml", "importer" => "WordPress WXR", "created_at" => time(), "preview_file" => $arguments["file"], "item_count" => 1];', ['token' => $legacyToken, 'file' => $legacyFile]);
    $page = bts_request($site, '/admin/import.php', $cookies);
    bts_check(str_contains(import_steps_notices($page['body']), 'made by an earlier version of Bonumark Stream, so it cannot be imported') && !str_contains($page['body'], 'name="preview_token"'), 'A file preview from an earlier version is refused, and the owner is asked to create it again');
    bts_check(!is_file($legacyFile) && !is_dir($root . '/import-staging/' . $stagedToken), 'It is discarded with the media it staged');
    $confirm = bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'import', 'preview_token' => $legacyToken, 'target_status' => 'published']);
    bts_check($confirm['status'] === 302 && import_steps_count($site) === 0, 'Confirming it anyway writes nothing');

    // A database preview of another format, bound to the session.
    $otherToken = bin2hex(random_bytes(16));
    bts_pdo()->prepare('INSERT INTO `' . $prefix . "import_previews` (token, user_id, format_version, state, filename, importer, item_count, details_json, created_at, updated_at) VALUES (?, (SELECT id FROM `" . $prefix . "users` WHERE username = 'owner'), 0, 'ready', 'old.json', 'Generic JSON', 1, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$otherToken]);
    $previewId = (int)bts_pdo()->lastInsertId();
    bts_pdo()->prepare('INSERT INTO `' . $prefix . "import_preview_items` (preview_id, position, slug, label, item_json) VALUES (?, 1, 'old-item', 'Old item', '{\"title\":\"Old item\",\"slug\":\"old-item\",\"body\":\"Old.\",\"status\":\"published\"}')")->execute([$previewId]);
    import_steps_session($site, $cookies, '$_SESSION["bms_import_preview"] = ["token" => $arguments["token"], "format" => 1];', ['token' => $otherToken]);
    $page = bts_request($site, '/admin/import.php', $cookies);
    $left = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'import_previews`')->fetchColumn() + (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'import_preview_items`')->fetchColumn();
    bts_check(str_contains(import_steps_notices($page['body']), 'made by an earlier version') && !str_contains($page['body'], 'name="preview_token"') && $left === 0, 'A database preview of an older format is refused and removed');
    $confirm = bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'import', 'preview_token' => $otherToken, 'target_status' => 'published']);
    bts_check($confirm['status'] === 302 && import_steps_count($site) === 0, 'Confirming it anyway writes nothing');
    bts_site_stop($site);
});

bts_section('A Full export zipped again inside one folder', static function () use ($source, $limits, $work): void {
    $origin = bts_site_start(['source' => $source]);
    bts_run($origin, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        @mkdir(bms_public_path('media/2026/01'), 0755, true);
        $image = imagecreatetruecolor(40, 30);
        imagejpeg($image, bms_public_path('media/2026/01/photo.jpg'), 85);
        $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES ('photo.jpg', 'IMG_9.JPG', 'media/2026/01/photo.jpg', 'image/jpeg', ?, 'A photo', '', ?, ?, 'cleaned', '', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([filesize(bms_public_path('media/2026/01/photo.jpg')), $owner, hash_file('sha256', bms_public_path('media/2026/01/photo.jpg'))]);
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, 'With a photo', 'with-a-photo', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/with-a-photo.md', '2025-01-01', 'x', '2025-01-01 00:00:00', '2025-01-01 00:00:00', '2025-01-01 00:00:00')")
            ->execute([$owner, "A photo.\n\n![A photo](/media/2026/01/photo.jpg)"]);
        bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        bts_out(true);
        PHP);
    $owner = bts_login($origin);
    $form = bts_request($origin, '/admin/export.php', $owner);
    $export = bts_request($origin, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    $photo = (string)file_get_contents(bts_site($origin)['root'] . '/media/2026/01/photo.jpg');
    bts_site_stop($origin);
    file_put_contents($work . '/full.zip', $export['body']);
    $rezip = static function (array $folders) use ($work): string {
        $in = new ZipArchive();
        $in->open($work . '/full.zip');
        $path = $work . '/rezipped-' . count($folders) . '.zip';
        $out = new ZipArchive();
        $out->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($folders as $folder) {
            $out->addEmptyDir($folder);
            for ($index = 0; $index < $in->numFiles; $index++) {
                $out->addFromString($folder . '/' . $in->getNameIndex($index), (string)$in->getFromIndex($index));
            }
            $out->addFromString('__MACOSX/' . $folder . '/._EXPORT.txt', 'resource fork');
        }
        $in->close();
        $out->close();
        return (string)file_get_contents($path);
    };
    $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $cookies = bts_login($site);
    $twoFolders = import_steps_preview($site, $cookies, 'two-exports.zip', $rezip(['first-export', 'second-export']));
    $page = bts_request($site, '/admin/import.php', $cookies);
    bts_check($twoFolders['status'] === 302 && str_contains(import_steps_notices($page['body']), 'Unsupported import file'), 'A ZIP with two exports in two folders is not read as one');
    $preview = import_steps_preview($site, $cookies, 'bonumark-stream-export-full.zip', $rezip(['bonumark-stream-export-full']));
    bts_check(str_contains($preview['body'], 'name="preview_token"') && str_contains($preview['body'], 'The export is inside the folder bonumark-stream-export-full in this ZIP'), 'An export zipped again inside one folder makes a preview');
    $result = import_steps_confirm($site, $cookies, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'preserve_dates' => '1', 'media_policy' => 'import']);
    $post = bts_row($site, 'posts', "slug = 'with-a-photo'");
    bts_check(str_contains($result['final'], 'Restored 1 media library file(s)') && str_contains((string)($post['content_body'] ?? ''), '/media/2026/01/photo.jpg')
        && (string)@file_get_contents(bts_site($site)['root'] . '/media/2026/01/photo.jpg') === $photo, 'It imports with its media, restored byte for byte at its path');
    bts_site_stop($site);
});

@unlink($hook);
bts_remove_tree($work);
bts_finish('Import steps test');
