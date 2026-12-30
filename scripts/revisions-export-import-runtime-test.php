<?php
/**
 * Revisions in the Full export: HTTP regression test (Work 65E).
 *
 * A disposable install holds the archive the Editor Recovery test uses:
 * BMS_REVISIONS_EXPORT_POSTS published Stream Posts (2,000 by default, at
 * least 2,000), each with a revision, most of them with blocks the editor of
 * v0.8.7 rewrote. It also holds a Page with two revisions, a draft with a
 * revision, a revision whose text an earlier version kept in a file under
 * content/revisions/, a revision kept without any text, the revisions of two
 * posts that are gone, a revision that uses a media file, and a post with a
 * link that points at # whose address its revision has. Both installs
 * are served with memory_limit=128M and without the opcode cache, so the
 * memory each request takes counts its compiled code too. Then:
 *
 * - Admin → Export → Full completes in steps, each below a fixed memory
 *   ceiling. The archive carries one document for each revision, with every
 *   value as stored, the export's entry of its post, and the text of the
 *   revision kept in a file; and it carries the files under
 *   content/revisions/ as they are.
 * - A fresh install imports the export from the import folder in steps, each
 *   below the same ceiling. A step stopped while it restores revisions keeps
 *   the ones it wrote, and Import says how many are read and continues from
 *   there. Every revision is restored once, with its values, to
 *   the post the import wrote; the revisions of the posts that are gone are
 *   restored without a post; the text kept in a file is now in the database;
 *   and the revision that uses a media file the import restored under
 *   another name follows it, as the post does. The Page lists its revisions,
 *   and Editor Recovery and Link Recovery find what they find on the first
 *   install.
 * - Importing the same export again adds no revision.
 * - A Full export without revisions, as earlier versions wrote it, imports
 *   its posts and media.
 *
 * BMS_REVISIONS_EXPORT_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_REVISIONS_EXPORT_TEST_SOURCE') ?: dirname(__DIR__);
$postCount = max(2000, (int)(getenv('BMS_REVISIONS_EXPORT_POSTS') ?: 2000));
const REVISIONS_EXPORT_TIME_LIMIT = 30;
const REVISIONS_EXPORT_MEMORY_CEILING = 48 * 1048576;

/** The request hook: each request's peak memory, wall time and fatal error; and the worker of an import request. */
function revisions_export_hook(): string
{
    return <<<'PHP'
        <?php
        $GLOBALS['__revisions_start'] = microtime(true);
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/admin/import.php')) {
            file_put_contents(rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/import-worker.pid', (string)getmypid());
        }
        register_shutdown_function(static function (): void {
            if (str_ends_with((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '-router.php')) {
                return;
            }
            $error = error_get_last();
            file_put_contents(rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/measure.log', json_encode([
                'uri' => (string)($_SERVER['REQUEST_URI'] ?? ''),
                'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
                'action' => (string)($_POST['import_action'] ?? ($_POST['export_action'] ?? ($_POST['export_kind'] ?? ''))),
                'peak' => memory_get_peak_usage(),
                'wall' => round(microtime(true) - $GLOBALS['__revisions_start'], 2),
                'fatal' => $error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true) ? $error['message'] : '',
            ]) . "\n", FILE_APPEND | LOCK_EX);
        });
        PHP;
}

/** @return list<array<string,mixed>> the POST requests measured since the last call */
function revisions_export_measurements(string $site): array
{
    $file = bts_site($site)['root'] . '/measure.log';
    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    @unlink($file);
    $requests = array_map(static fn(string $line): array => (array)json_decode($line, true), $lines);
    return array_values(array_filter($requests, static fn(array $request): bool => ($request['method'] ?? '') === 'POST'));
}

/** Peaks as text, in MB. @param list<array<string,mixed>> $requests */
function revisions_export_peaks(array $requests): string
{
    return implode(', ', array_map(static fn(array $request): string => number_format((int)$request['peak'] / 1048576, 1), $requests)) . ' MB';
}

function revisions_export_notices(string $html): string
{
    preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/**
 * Seed the archive and the other revisions. The archive is the Editor
 * Recovery test's: posts numbered 0 to count - 1, each with a revision; a
 * run of 1,000 in the middle has revisions the owner changed by hand, and
 * every other post holds what v0.8.7 made of its revision.
 */
function revisions_export_seed(string $site, int $count): array
{
    $cleanFrom = intdiv($count, 3);
    $filler = str_repeat('A sentence that fills out an ordinary archived post. ', 19) . 'A sentence that fills out an ordinary archived post.';
    return (array)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $sequence = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n FROM ' . $digits . ' a CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c CROSS JOIN ' . $digits . ' e CROSS JOIN ' . $digits . ' f) seq';
        $clean = ".\n\n- One\n  - One A\n- Two\n\nSee [the docs](https://example.com/docs \"Read the docs\") for more.\n\n" . $arguments['filler'] . "\n";
        $rewritten = ".\n\n- One\n- One A\n- Two\n\nSee [the docs](https://example.com/docs) for more.\n\n" . $arguments['filler'] . "\n";
        $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) '
            . "SELECT ?, CONCAT('Archived post ', seq.n), CONCAT('archived-post-', seq.n), 'published', 'stream', '', CONCAT(?, seq.n, IF(seq.n >= ? AND seq.n < ?, ?, ?)), "
            . "'{}', 'database', 'database', 'Stream', 'stream', CONCAT('content/published/archived-post-', seq.n, '.md'), NULL, '2020-01-01', NULL, SHA2(CONCAT('archived-post-', seq.n), 256), '2020-01-01 00:00:00', '2020-01-01 00:00:00', '2020-01-01 00:00:00' "
            . 'FROM ' . $sequence . ' WHERE seq.n < ? ORDER BY seq.n')->execute([$owner, "\nArchived post ", (int)$arguments['clean_from'], (int)$arguments['clean_from'] + 1000, $clean, $rewritten, (int)$arguments['count']]);
        $pdo->prepare('INSERT INTO `' . $prefix . 'revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) '
            . "SELECT id, slug, title, 'published', CONCAT(slug, '.md'), CONCAT('content/revisions/', slug, '/20250601-000000-published.md'), "
            . "IF(LOCATE(?, content_body) > 0, REPLACE(content_body, CONCAT(title, '.'), CONCAT(title, ', first draft.')), REPLACE(REPLACE(content_body, ?, ?), ?, ?)), "
            . "'{}', 'database', 'x', author_id, '2025-06-01 00:00:00' FROM `" . $prefix . 'posts` ORDER BY id')
            ->execute(['Read the docs', "- One\n- One A", "- One\n  - One A", 'docs) for more', 'docs "Read the docs") for more']);

        // Pages keep revisions only where the revisions record post types.
        $typed = $pdo->query('SHOW COLUMNS FROM `' . $prefix . "revisions` LIKE 'post_type'")->fetch() !== false;
        $insertPost = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) '
            . "VALUES (?, ?, ?, ?, ?, '', ?, ?, 'database', 'database', ?, ?, ?, NULL, '2024-03-01', NULL, ?, '2024-03-01 00:00:00', '2024-03-01 00:00:00', ?)");
        $post = static function (string $type, string $status, string $slug, string $title, string $body, string $frontMatter = '{}') use ($insertPost, $pdo, $owner): int {
            $insertPost->execute([$owner, $title, $slug, $status, $type, $body, $frontMatter, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream',
                'content/' . ($type === 'page' ? 'pages/' : '') . ($status === 'published' ? 'published' : 'drafts') . '/' . $slug . '.md', hash('sha256', $body . "\n" . $frontMatter), $status === 'published' ? '2024-03-01 00:00:00' : null]);
            return (int)$pdo->lastInsertId();
        };
        $insertRevision = $pdo->prepare('INSERT INTO `' . $prefix . 'revisions` (post_id, ' . ($typed ? 'post_type, ' : '') . 'slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) '
            . 'VALUES (?, ' . ($typed ? '?, ' : '') . "?, ?, ?, ?, ?, ?, ?, 'database', ?, ?, ?)");
        $revision = static function (?int $postId, string $type, string $slug, string $title, string $status, ?string $body, ?string $frontMatter, string $createdAt, string $file = '') use ($insertRevision, $typed, $owner): void {
            $file = $file !== '' ? $file : str_replace([' ', ':', '-'], '', $createdAt) . '-' . $status . '.md';
            $insertRevision->execute(array_merge([$postId], $typed ? [$type] : [], [$slug, $title, $status, $slug . '.md', 'content/revisions/' . $slug . '/' . $file,
                $body, $frontMatter, $body !== null ? hash('sha256', $body . "\n" . ($frontMatter ?? '{}')) : null, $owner, $createdAt]));
        };

        $about = $post('page', 'published', 'about', 'About', "About this site, as it is now.\n", '{"title":"About"}');
        if ($typed) {
            $revision($about, 'page', 'about', 'About', 'published', "About this site, as it was first written.\n", '{"title":"About"}', '2024-03-02 10:00:00');
            $revision($about, 'page', 'about', 'About us', 'published', "About this site, as it was written next.\n", '{"title":"About us"}', '2024-03-03 11:30:00');
        }
        $draft = $post('stream', 'draft', 'draft-with-revision', 'A draft with a revision', "A draft, as it is now.\n");
        $revision($draft, 'stream', 'draft-with-revision', 'A draft with a revision', 'draft', "A draft, as it was first saved.\n", '{}', '2024-03-04 09:15:00');
        // A revision an earlier version kept as a file, and one kept with no
        // text at all.
        $kept = $post('stream', 'published', 'kept-in-file', 'Kept in a file', "Kept in a file, as it is now.\n");
        $revision($kept, 'stream', 'kept-in-file', 'Kept in a file', 'published', null, null, '2024-01-01 00:00:00', '20240101-000000-published.md');
        @mkdir(bms_content_path('revisions/kept-in-file'), 0755, true);
        file_put_contents(bms_content_path('revisions/kept-in-file/20240101-000000-published.md'), "---\ntitle: Kept in a file\n---\nThe text an earlier version kept in a file.\n");
        $revision($kept, 'stream', 'kept-in-file', 'Kept in a file', 'published', null, null, '2023-01-01 00:00:00', '20230101-000000-published.md');
        // The revisions of a post that is gone, and of one whose row is gone.
        $revision(null, 'stream', 'gone-post', 'A post that is gone', 'published', "A post that is gone.\n", '{}', '2024-02-01 08:00:00');
        $revision(999999999, 'stream', 'trashed-post', 'A post in Trash', 'published', "A post in Trash.\n", '{}', '2024-02-02 08:00:00');
        // A post and its revision that use a media file.
        @mkdir(bms_public_path('media/2026/01'), 0755, true);
        $image = imagecreatetruecolor(80, 60);
        imagefilledrectangle($image, 0, 0, 80, 60, imagecolorallocate($image, 200, 40, 40));
        imagejpeg($image, bms_public_path('media/2026/01/photo.jpg'), 85);
        $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES ('photo.jpg', 'IMG_1.JPG', 'media/2026/01/photo.jpg', 'image/jpeg', ?, 80, 60, 'A photo', 'A caption', ?, ?, 'cleaned', '', UTC_TIMESTAMP(), '2025-03-01 00:00:00', '2025-03-01 00:00:00')")
            ->execute([filesize(bms_public_path('media/2026/01/photo.jpg')), $owner, hash_file('sha256', bms_public_path('media/2026/01/photo.jpg'))]);
        $photo = $post('stream', 'published', 'with-photo', 'A post with a photo', "A photo:\n\n![A photo](/media/2026/01/photo.jpg)\n");
        $revision($photo, 'stream', 'with-photo', 'A post with a photo', 'published', "A photo, first draft:\n\n![A photo](/media/2026/01/photo.jpg)\n", '{"featured_media":"media/2026/01/photo.jpg"}', '2024-03-05 12:00:00');
        // A link that points at #, whose address a revision has.
        $linked = $post('stream', 'published', 'link-to-hash', 'A post with a link to #', "Read [the docs](#) first.\n");
        $revision($linked, 'stream', 'link-to-hash', 'A post with a link to #', 'published', "Read [the docs](https://example.com/hash-docs) first.\n", '{}', '2024-03-06 07:45:00');
        bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        bts_out([
            'typed' => $typed,
            'posts' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'posts`')->fetchColumn(),
            'revisions' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'revisions`')->fetchColumn(),
        ]);
        PHP, ['count' => $count, 'clean_from' => $cleanFrom, 'filler' => $filler]);
}

/**
 * Every revision of $site with the post it belongs to, keyed by post type,
 * slug, status and creation time, which tell this test's revisions apart.
 *
 * @return array<string,array<string,mixed>>
 */
function revisions_export_rows(string $site): array
{
    $prefix = bts_site($site)['prefix'];
    $typed = bts_pdo()->query('SHOW COLUMNS FROM `' . $prefix . "revisions` LIKE 'post_type'")->fetch() !== false;
    $rows = [];
    foreach (bts_pdo()->query('SELECT r.*, ' . ($typed ? '' : "'stream' AS post_type, ") . 'p.post_type AS post_post_type, p.slug AS post_slug, p.status AS post_status FROM `' . $prefix . 'revisions` r LEFT JOIN `' . $prefix . 'posts` p ON p.id = r.post_id ORDER BY r.id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[$row['post_type'] . '|' . $row['slug'] . '|' . $row['status'] . '|' . $row['created_at']] = $row;
    }
    return $rows;
}

/** The export's entry of the post a revision row belongs to, or '' when there is none. */
function revisions_export_post_entry(array $row): string
{
    if ($row['post_slug'] === null) {
        return '';
    }
    $folder = ['published' => 'published', 'draft' => 'drafts', 'scheduled' => 'scheduled'][(string)$row['post_status']] ?? '';
    return $folder === '' ? '' : 'markdown/' . ($row['post_post_type'] === 'page' ? 'pages/' : 'posts/') . $folder . '/' . $row['post_slug'] . '.md';
}

/**
 * Start a Full export and continue it until the ZIP arrives, as the owner does.
 *
 * @return array{response:array,steps:int}
 */
function revisions_export_run(string $site, array &$owner): array
{
    $form = bts_request($site, '/admin/export.php', $owner);
    $response = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    $steps = 1;
    while ($response['status'] === 302 && str_contains($response['location'], '/admin/export.php') && $steps < 300) {
        $page = bts_request($site, '/admin/export.php', $owner);
        if (!str_contains($page['body'], 'name="export_action" value="continue"')) {
            break;
        }
        $response = bts_request($site, '/admin/export.php', $owner, bts_form_fields($page['body'], 'name="export_action" value="continue"'), ['timeout' => 300]);
        $steps++;
    }
    return ['response' => $response, 'steps' => $steps];
}

/** Create a preview of $name in the import folder; returns the Import page that follows. */
function revisions_export_preview(string $site, array &$owner, string $name): array
{
    $page = bts_request($site, '/admin/import.php', $owner);
    return bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => $name], ['timeout' => 300]);
}

/**
 * Confirm the preview and continue until it ends, as the owner does.
 *
 * @return array{steps:int,final:string}
 */
function revisions_export_confirm(string $site, array &$owner, array $options): array
{
    for ($steps = 0; $steps < 300; $steps++) {
        $page = bts_request($site, '/admin/import.php', $owner, null, ['timeout' => 300]);
        if (!str_contains($page['body'], 'name="preview_token"')) {
            return ['steps' => $steps, 'final' => revisions_export_notices($page['body'])];
        }
        $response = bts_request($site, '/admin/import.php', $owner, array_merge(bts_form_fields($page['body'], 'name="preview_token"'), $options), ['timeout' => 300]);
        if ($response['status'] !== 302) {
            throw new RuntimeException('An import step answered HTTP ' . $response['status'] . '.');
        }
        if (!str_contains($response['location'], '/admin/import.php')) {
            $after = bts_request($site, (string)parse_url($response['location'], PHP_URL_PATH) . (parse_url($response['location'], PHP_URL_QUERY) ? '?' . parse_url($response['location'], PHP_URL_QUERY) : ''), $owner);
            return ['steps' => $steps + 1, 'final' => revisions_export_notices($after['body'])];
        }
        $options = array_diff_key($options, ['range_start' => true]);
    }
    throw new RuntimeException('The import did not finish within 300 steps.');
}

/**
 * Have the site's import wait at the second revision it writes after it has
 * stored some, for as long as import-pause.txt is there. import-paused.txt
 * says that it waits. Before the site's server reads the file.
 */
function revisions_export_can_pause(string $site): bool
{
    $file = bts_site($site)['root'] . '/_bonumark_stream/app/importers-restore.php';
    $written = "                    \$restore['revisions_' . bms_import_restore_revision_entry(\$zip, \$entry, \$state)]++;\n";
    $code = str_replace($written, $written . <<<'PHP'
                            for ($pause = dirname(__DIR__, 2) . '/import-pause'; (int)$restore['revisions_next'] > 0 && is_file($pause . '.txt'); usleep(5000)) {
                                touch($pause . 'd.txt');
                                clearstatcache();
                            }

        PHP, (string)file_get_contents($file), $places);
    file_put_contents($file, $code);
    return $places === 1;
}

/**
 * Confirm the preview and continue, as the owner does, until a request is
 * restoring revisions and has stored some; then stop that request's process,
 * as a host's time limit or a crash would, and restart the server. The
 * request waits for it (revisions_export_can_pause()): one stopped as it ends
 * can take the owner's sign-in with it, which PHP is writing then. Returns how
 * many revisions are stored, or 0 when every request ended by itself.
 */
function revisions_export_stop_during_revisions(string $site, array &$owner, array $options): int
{
    $root = bts_site($site)['root'];
    $address = bts_site($site)['address'];
    touch($root . '/import-pause.txt');
    try {
        for ($steps = 0; $steps < 100; $steps++) {
            $page = bts_request($site, '/admin/import.php', $owner, null, ['timeout' => 300]);
            if (!str_contains($page['body'], 'name="preview_token"')) {
                return 0;
            }
            $body = http_build_query(array_merge(bts_form_fields($page['body'], 'name="preview_token"'), $options));
            $options = array_diff_key($options, ['range_start' => true]);
            $socket = stream_socket_client('tcp://' . $address, $error, $message, 5);
            if ($socket === false) {
                throw new RuntimeException('Cannot reach the test site: ' . $message);
            }
            $cookie = implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($owner), $owner));
            fwrite($socket, "POST /admin/import.php HTTP/1.1\r\nHost: {$address}\r\nCookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
            stream_set_blocking($socket, false);
            $started = microtime(true);
            while (!feof($socket) && microtime(true) - $started < 300) {
                fread($socket, 65536);
                clearstatcache();
                if (is_file($root . '/import-paused.txt')) {
                    posix_kill((int)@file_get_contents($root . '/import-worker.pid'), 9);
                    fclose($socket);
                    unlink($root . '/import-pause.txt');
                    bts_site_restart($site);
                    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'revisions`')->fetchColumn();
                }
                usleep(5000);
            }
            fclose($socket);
        }
    } finally {
        @unlink($root . '/import-pause.txt');
    }
    return 0;
}

/** A screen's summary list, term => value. @return array<string,string> */
function revisions_export_summary(string $html): array
{
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new DOMXPath($document);
    $summary = [];
    foreach ($xpath->query('//dl[contains(@class, "system-summary")]/div') as $row) {
        $text = static fn(?DOMNode $node): string => trim(preg_replace('/\s+/u', ' ', (string)$node?->textContent) ?? '');
        $summary[$text($xpath->query('./dt', $row)->item(0))] = $text($xpath->query('./dd', $row)->item(0));
    }
    return $summary;
}

/**
 * The posts an Editor Recovery page lists, by title: each block's state,
 * what changed, and its text now and in the revision, and the notes.
 *
 * @return array<string,array<string,mixed>>
 */
function revisions_export_recovery_items(string $html): array
{
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new DOMXPath($document);
    $text = static fn(?DOMNode $node): string => trim(preg_replace('/\s+/u', ' ', (string)$node?->textContent) ?? '');
    $items = [];
    foreach ($xpath->query('//section[@id="rewritten-blocks"]//article[contains(@class, "import-preview-item")]') as $item) {
        $blocks = [];
        foreach ($xpath->query('.//div[contains(@class, "system-check-row")]', $item) as $row) {
            $facts = [];
            foreach ($xpath->query('.//dl[contains(@class, "system-facts")]/div', $row) as $fact) {
                $value = $xpath->query('./dd', $fact)->item(0);
                $pre = $xpath->query('.//pre', $value)->item(0);
                $term = $text($xpath->query('./dt', $fact)->item(0));
                // The earlier revision is named by its time; its link holds
                // its id, which differs from site to site.
                $facts[$term] = $pre !== null ? $pre->textContent : $text($value);
            }
            $blocks[] = ['state' => $text($xpath->query('.//span[contains(@class, "static-pill")]', $row)->item(0)), 'facts' => $facts, 'restore' => $xpath->query('.//form//button', $row)->length > 0];
        }
        $notes = [];
        foreach ($xpath->query('./p[contains(@class, "system-note")]', $item) as $note) {
            $notes[] = $text($note);
        }
        $items[$text($xpath->query('./h3', $item)->item(0))] = ['blocks' => $blocks, 'notes' => $notes];
    }
    return $items;
}

$hook = sys_get_temp_dir() . '/bms-revisions-export-hook-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($hook, revisions_export_hook());
$limits = ['memory_limit=128M', 'max_execution_time=' . REVISIONS_EXPORT_TIME_LIMIT, 'opcache.enable=0', 'auto_prepend_file=' . $hook];
$work = sys_get_temp_dir() . '/bms-revisions-export-' . bin2hex(random_bytes(4));
mkdir($work, 0700);
$origin = bts_site_start(['source' => $source, 'php_ini' => $limits]);
$seeded = revisions_export_seed($origin, $postCount);
$originRows = revisions_export_rows($origin);
$destination = '';

bts_section('A Full export of ' . number_format($postCount) . ' posts with revisions at memory_limit=128M', static function () use ($origin, $seeded, $originRows, $work): void {
    bts_check(count($originRows) === (int)$seeded['revisions'] && (bool)$seeded['typed'], 'The install holds ' . number_format(count($originRows)) . ' revisions, Page revisions among them');
    $owner = bts_login($origin);
    revisions_export_measurements($origin);
    $started = microtime(true);
    $run = revisions_export_run($origin, $owner);
    $requests = revisions_export_measurements($origin);
    $response = $run['response'];
    bts_check($response['status'] === 200 && str_contains(bts_header($response, 'Content-Type'), 'application/zip'), 'The Full export downloads after ' . $run['steps'] . ' step(s) in ' . round(microtime(true) - $started, 1) . ' s');
    $peaks = array_column($requests, 'peak');
    $fatal = array_values(array_filter(array_column($requests, 'fatal')));
    fwrite(STDOUT, '  export steps: peak ' . revisions_export_peaks($requests) . '; wall ' . implode(', ', array_column($requests, 'wall')) . " s\n");
    bts_check($fatal === [] && $peaks !== [] && max($peaks) < REVISIONS_EXPORT_MEMORY_CEILING, 'Every export step stays below ' . (REVISIONS_EXPORT_MEMORY_CEILING / 1048576) . ' MB (highest ' . number_format(max($peaks ?: [0]) / 1048576, 1) . ' MB)' . ($fatal ? ': ' . $fatal[0] : ''));
    file_put_contents($work . '/full-export.zip', $response['body']);

    $zip = new ZipArchive();
    bts_check($zip->open($work . '/full-export.zip', ZipArchive::CHECKCONS) === true, 'The export opens with a consistency check');
    $documents = [];
    $files = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string)$zip->getNameIndex($index);
        if (preg_match('#^revisions/(\d{10})\.json$#D', $name, $match) === 1) {
            $documents[(int)$match[1]] = json_decode((string)$zip->getFromIndex($index), true);
        } elseif (str_starts_with($name, 'content/revisions/')) {
            $files[$name] = (string)$zip->getFromIndex($index);
        }
    }
    $zip->close();
    bts_check(count($documents) === count($originRows), 'The export carries one document for each of the ' . number_format(count($originRows)) . ' revisions (' . number_format(count($documents)) . ')');

    $different = [];
    foreach ($originRows as $key => $row) {
        $document = $documents[(int)$row['id']] ?? null;
        $expected = [
            'format' => 'bonumark-revision',
            'version' => 1,
            'post_type' => $row['post_type'],
            'post' => revisions_export_post_entry($row),
            'post_slug' => revisions_export_post_entry($row) !== '' ? $row['post_slug'] : '',
            'slug' => $row['slug'],
            'title' => $row['title'],
            'status' => $row['status'],
            'created_at' => str_replace(' ', 'T', (string)$row['created_at']) . 'Z',
            'original_filename' => $row['original_filename'],
            'markdown_path' => (string)$row['markdown_path'],
            'content_source' => $row['content_source'],
            'content_hash' => (string)$row['content_hash'],
            'text_from' => $row['content_body'] !== null ? 'database' : 'none',
            'front_matter' => (string)$row['content_front_matter'],
            'body' => $row['content_body'],
        ];
        if ($row['slug'] === 'kept-in-file' && $row['created_at'] === '2024-01-01 00:00:00') {
            $expected = array_merge($expected, ['text_from' => 'file', 'front_matter' => '{"title":"Kept in a file"}', 'body' => "The text an earlier version kept in a file.\n"]);
        }
        if (!is_array($document) || $document !== $expected) {
            $different[] = $key;
        }
    }
    bts_check($different === [], 'Each document holds every value of its revision as stored, its creation time in UTC, and the export\'s entry of its post' . ($different ? ' (differ: ' . implode('; ', array_slice($different, 0, 3)) . ')' : ''));
    $byKey = static fn(string $key): array => (array)($documents[(int)($originRows[$key]['id'] ?? 0)] ?? []);
    bts_check(($byKey('page|about|published|2024-03-03 11:30:00')['post'] ?? '') === 'markdown/pages/published/about.md' && ($byKey('stream|draft-with-revision|draft|2024-03-04 09:15:00')['post'] ?? '') === 'markdown/posts/drafts/draft-with-revision.md',
        'A Page\'s revision names the Page\'s entry, and a draft\'s the draft\'s');
    bts_check(($byKey('stream|gone-post|published|2024-02-01 08:00:00')['post'] ?? null) === '' && ($byKey('stream|trashed-post|published|2024-02-02 08:00:00')['post'] ?? null) === '',
        'The revisions of the posts that are gone name no post');
    $kept = $byKey('stream|kept-in-file|published|2024-01-01 00:00:00');
    bts_check(($kept['text_from'] ?? '') === 'file' && ($kept['body'] ?? '') === "The text an earlier version kept in a file.\n", 'The revision kept in a file carries the file\'s text');
    $empty = $byKey('stream|kept-in-file|published|2023-01-01 00:00:00');
    bts_check(array_key_exists('body', $empty) && $empty['body'] === null && ($empty['text_from'] ?? '') === 'none', 'The revision kept without any text carries no text');
    bts_check($files === ['content/revisions/kept-in-file/20240101-000000-published.md' => "---\ntitle: Kept in a file\n---\nThe text an earlier version kept in a file.\n"], 'The files under content/revisions/ are carried as they are');
});

bts_section('A fresh install imports the revisions at memory_limit=128M', static function () use ($source, $limits, $origin, $originRows, $work, &$destination): void {
    $destination = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $root = bts_site($destination)['root'];
    bts_expect(revisions_export_can_pause($destination), 'The import can be stopped while it is at work');
    // A different file already uses the photo's name here.
    @mkdir($root . '/media/2026/01', 0755, true);
    $image = imagecreatetruecolor(40, 30);
    imagefilledrectangle($image, 0, 0, 40, 30, imagecolorallocate($image, 20, 90, 160));
    imagejpeg($image, $root . '/media/2026/01/photo.jpg', 85);
    mkdir($root . '/_bonumark_stream/imports', 0755);
    copy($work . '/full-export.zip', $root . '/_bonumark_stream/imports/full-export.zip');

    $owner = bts_login($destination);
    revisions_export_measurements($destination);
    $preview = revisions_export_preview($destination, $owner, 'full-export.zip');
    $previewRequests = revisions_export_measurements($destination);
    $previewText = html_entity_decode(strip_tags($preview['body']), ENT_QUOTES, 'UTF-8');
    bts_check(str_contains($previewText, 'Found ' . number_format(count($originRows)) . ' revision(s) of Stream Posts and Pages, restored after the posts when the import is confirmed.'), 'The preview says how many revisions the export carries');
    $started = microtime(true);
    $choices = ['target_status' => 'original', 'duplicate_policy' => 'skip', 'preserve_dates' => '1', 'media_policy' => 'import', 'range_start' => '1', 'batch_size' => '0'];
    // A step stopped while it restores revisions keeps the ones it wrote,
    // and Continue Import goes on from there.
    $stopped = revisions_export_stop_during_revisions($destination, $owner, $choices);
    $page = bts_request($destination, '/admin/import.php', $owner);
    $pageText = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page['body']), ENT_QUOTES, 'UTF-8')) ?? '';
    bts_check($stopped > 0 && $stopped < count($originRows) && preg_match('/Every prepared item is processed\. Revisions: ([\d,]+) of ' . preg_quote(number_format(count($originRows)), '/') . ' read\. Continue Import restores the rest of the revisions/', $pageText, $match) === 1
        && (int)str_replace(',', '', $match[1]) === $stopped && str_contains($page['body'], '>Continue Import</button>'),
        'A step stopped part way keeps the ' . number_format($stopped) . ' revisions it wrote, and Import says how many are read and offers Continue Import');
    $result = revisions_export_confirm($destination, $owner, $choices);
    $requests = revisions_export_measurements($destination);
    // Every import step but the stopped one, which ended without a record.
    fwrite(STDOUT, '  preview: peak ' . revisions_export_peaks($previewRequests) . '; import steps: peak ' . revisions_export_peaks($requests) . "\n");
    $peaks = array_merge(array_column($previewRequests, 'peak'), array_column($requests, 'peak'));
    $fatal = array_values(array_filter(array_merge(array_column($previewRequests, 'fatal'), array_column($requests, 'fatal'))));
    bts_check($fatal === [] && max($peaks) < REVISIONS_EXPORT_MEMORY_CEILING, 'The preview and every import step stay below ' . (REVISIONS_EXPORT_MEMORY_CEILING / 1048576) . ' MB (highest ' . number_format(max($peaks) / 1048576, 1) . ' MB; ' . count($requests) . ' step(s) besides the stopped one, ' . round(microtime(true) - $started, 1) . ' s in all)' . ($fatal ? ': ' . $fatal[0] : ''));
    bts_check(str_contains($result['final'], 'Import complete.') && str_contains($result['final'], 'Restored ' . number_format(count($originRows)) . ' revision(s), 2 of them of posts the export does not carry'),
        'The import completes and says it restored every revision, two of them of posts the export does not carry (' . $result['final'] . ')');

    $rows = revisions_export_rows($destination);
    $prefix = bts_site($destination)['prefix'];
    $ownerId = (int)bts_pdo()->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $photoPath = (string)bts_pdo()->query('SELECT public_path FROM `' . $prefix . "media` WHERE original_filename = 'IMG_1.JPG'")->fetchColumn();
    $postBody = (string)bts_pdo()->query('SELECT content_body FROM `' . $prefix . "posts` WHERE slug = 'with-photo'")->fetchColumn();
    bts_check($photoPath !== '' && $photoPath !== 'media/2026/01/photo.jpg' && str_contains($postBody, '/' . $photoPath . ')'), 'The photo is restored under another name, and the post uses it (' . $photoPath . ')');
    bts_check(count($rows) === count($originRows), 'The install holds as many revisions as the one exported (' . number_format(count($rows)) . ')');
    $different = [];
    $attached = 0;
    foreach ($originRows as $key => $before) {
        $after = $rows[$key] ?? null;
        $expected = [
            'post' => revisions_export_post_entry($before), 'title' => $before['title'], 'original_filename' => $before['original_filename'], 'markdown_path' => $before['markdown_path'],
            'content_source' => $before['content_source'], 'content_body' => $before['content_body'], 'content_front_matter' => $before['content_front_matter'], 'content_hash' => $before['content_hash'], 'author_id' => $ownerId,
        ];
        if ($before['slug'] === 'kept-in-file' && $before['created_at'] === '2024-01-01 00:00:00') {
            $expected['content_body'] = "The text an earlier version kept in a file.\n";
            $expected['content_front_matter'] = '{"title":"Kept in a file"}';
        }
        if ($before['slug'] === 'with-photo') {
            $expected['content_body'] = str_replace('/media/2026/01/photo.jpg', '/' . $photoPath, (string)$before['content_body']);
            $expected['content_front_matter'] = '{"featured_media":"' . $photoPath . '"}';
            $expected['content_hash'] = hash('sha256', $expected['content_body'] . "\n" . $expected['content_front_matter']);
        }
        $actual = $after === null ? null : [
            'post' => revisions_export_post_entry($after), 'title' => $after['title'], 'original_filename' => $after['original_filename'], 'markdown_path' => $after['markdown_path'],
            'content_source' => $after['content_source'], 'content_body' => $after['content_body'], 'content_front_matter' => $after['content_front_matter'], 'content_hash' => $after['content_hash'], 'author_id' => (int)$after['author_id'],
        ];
        if ($actual !== $expected) {
            $different[] = $key;
        }
        $attached += $after !== null && $after['post_slug'] !== null ? 1 : 0;
    }
    bts_check($different === [], 'Every revision is restored with its values, to the post the import wrote' . ($different ? ' (differ: ' . implode('; ', array_slice($different, 0, 3)) . ')' : ''));
    $value = static fn(string $key, string $column): mixed => array_key_exists($key, $rows) ? $rows[$key][$column] : 'missing';
    bts_check($attached === count($originRows) - 2 && $value('stream|gone-post|published|2024-02-01 08:00:00', 'post_id') === null && $value('stream|trashed-post|published|2024-02-02 08:00:00', 'post_id') === null,
        'The revisions of the posts that are gone are restored without a post, and every other one with its post (' . $attached . ')');
    bts_check($value('stream|kept-in-file|published|2023-01-01 00:00:00', 'content_body') === null, 'The revision kept without any text is restored without text');

    $list = bts_request($destination, '/admin/revisions.php?post_id=' . (int)(bts_row($destination, 'posts', 'slug = ? AND post_type = ?', ['about', 'page'])['id'] ?? 0), $owner);
    bts_check($list['status'] === 200 && substr_count($list['body'], '<td class="title-column">') === 2 && str_contains($list['body'], 'About us'), 'The Page lists its two revisions');

    // Editor Recovery and Link Recovery read the revisions as the first
    // install did. Post ids differ from install to install, so each post
    // the first page here lists is compared with the same post there.
    $originOwner = bts_login($origin);
    $here = bts_request($destination, '/admin/editor-recovery.php', $owner, null, ['timeout' => 180]);
    $there = bts_request($origin, '/admin/editor-recovery.php', $originOwner, null, ['timeout' => 180]);
    $counted = revisions_export_summary($here['body'])['Posts and Pages with revisions'] ?? '';
    bts_check($counted !== '' && $counted === (revisions_export_summary($there['body'])['Posts and Pages with revisions'] ?? ''), 'Editor Recovery counts the same posts with revisions (' . $counted . ')');
    $items = revisions_export_recovery_items($here['body']);
    $find = bts_pdo()->prepare('SELECT id FROM `' . bts_site($origin)['prefix'] . 'posts` WHERE title = ?');
    $same = 0;
    $blocks = 0;
    foreach ($items as $title => $item) {
        $find->execute([$title]);
        $page = bts_request($origin, '/admin/editor-recovery.php?before=' . ((int)$find->fetchColumn() + 1), $originOwner, null, ['timeout' => 180]);
        $theirs = revisions_export_recovery_items($page['body']);
        $same += ($theirs[$title] ?? null) === $item ? 1 : 0;
        $blocks += count($item['blocks']);
    }
    bts_check(count($items) === 20 && $same === 20 && $blocks === 40, 'Editor Recovery lists 20 posts with 40 blocks first, each as on the install exported (' . $same . ' the same, ' . $blocks . ' blocks)');
    $linksHere = bts_request($destination, '/admin/link-recovery.php', $owner, null, ['timeout' => 180])['body'];
    $linksThere = bts_request($origin, '/admin/link-recovery.php', $originOwner, null, ['timeout' => 180])['body'];
    $summary = revisions_export_summary($linksHere);
    $original = static fn(string $html): bool => (bool)preg_match('#id="links-with-original".*A post with a link to \#.*https://example\.com/hash-docs#s', $html);
    bts_check($summary !== [] && $summary === revisions_export_summary($linksThere) && $original($linksHere) && $original($linksThere),
        'Link Recovery finds the address an earlier revision had, as on the install exported (' . implode('; ', array_map(static fn(string $term, string $value): string => $term . ': ' . $value, array_keys($summary), $summary)) . ')');
});

bts_section('Importing the same export again adds no revision', static function () use ($originRows, &$destination): void {
    if ($destination === '') {
        bts_skip('Importing the same export again', 'the first import did not run.');
        return;
    }
    $owner = bts_login($destination);
    revisions_export_preview($destination, $owner, 'full-export.zip');
    $result = revisions_export_confirm($destination, $owner, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'preserve_dates' => '1', 'media_policy' => 'import', 'range_start' => '1', 'batch_size' => '0']);
    $count = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($destination)['prefix'] . 'revisions`')->fetchColumn();
    bts_check($count === count($originRows), 'The install still holds ' . number_format(count($originRows)) . ' revisions (' . number_format($count) . ')');
    bts_check(str_contains($result['final'], 'Restored 0 revision(s).') && str_contains($result['final'], '2 revision(s) were already on this site.') && str_contains($result['final'], 'Left out ' . number_format(count($originRows) - 2) . ' revision(s) of items that were not imported.'),
        'The import says the revisions of skipped posts were left out and the others were here already (' . $result['final'] . ')');
});

bts_section('A Full export without revisions still imports', static function () use ($source, $work, $origin): void {
    $zip = new ZipArchive();
    copy($work . '/full-export.zip', $work . '/earlier-export.zip');
    $zip->open($work . '/earlier-export.zip');
    for ($index = $zip->numFiles - 1; $index >= 0; $index--) {
        $name = (string)$zip->getNameIndex($index);
        if (str_starts_with($name, 'revisions/') || str_starts_with($name, 'content/revisions/')) {
            $zip->deleteIndex($index);
        }
    }
    $zip->close();
    $site = bts_site_start(['source' => $source]);
    try {
        $root = bts_site($site)['root'];
        mkdir($root . '/_bonumark_stream/imports', 0755);
        copy($work . '/earlier-export.zip', $root . '/_bonumark_stream/imports/earlier-export.zip');
        $owner = bts_login($site);
        $preview = revisions_export_preview($site, $owner, 'earlier-export.zip');
        bts_check(str_contains($preview['body'], 'name="preview_token"') && !str_contains($preview['body'], 'revision(s) of Stream Posts and Pages'), 'The preview names no revisions');
        $result = revisions_export_confirm($site, $owner, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'preserve_dates' => '1', 'media_policy' => 'import', 'range_start' => '1', 'batch_size' => '0']);
        $prefix = bts_site($site)['prefix'];
        $posts = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'posts`')->fetchColumn();
        $expected = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($origin)['prefix'] . 'posts`')->fetchColumn();
        $media = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'media`')->fetchColumn();
        $revisions = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'revisions`')->fetchColumn();
        bts_check(str_contains($result['final'], 'Import complete.') && !str_contains($result['final'], 'revision(s)') && $posts === $expected && $media === 1 && $revisions === 0,
            'Every post and the media file are imported, and no revision (' . $posts . ' posts, ' . $media . ' media file, ' . $revisions . ' revisions)');
    } finally {
        bts_site_stop($site);
    }
});

@unlink($hook);
array_map('unlink', glob($work . '/*') ?: []);
@rmdir($work);
bts_finish('Revisions in the Full export');
