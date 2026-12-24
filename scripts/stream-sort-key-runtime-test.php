<?php
/**
 * Stream order keys: HTTP regression test (Work 52).
 *
 * Every write to a posts row stores the post's place in the Stream order
 * (see _bonumark_stream/app/stream-sort-key.php). This test drives each
 * path that writes a post, through the same requests a browser or client
 * makes, and after each one checks every post on the site: its stored
 * sort_time must equal bms_stream_sort_timestamp() of its row as it is now,
 * and its sort_file, sort_tie, and in_sitemap what bms_stream_sort_key()
 * computes from it. No post may be left without a key.
 *
 * The paths: the public composer (publish, draft, schedule), the full
 * editor (save and publish), Admin Quick Edit and the Stream's Quick edit,
 * the Remote API (create a draft, publish, repeat a request), pin and
 * unpin, unpublish and publish, Trash and restore from Admin and from the
 * Stream, Admin -> Content's bulk actions, revision restore over the
 * current post and as a draft, the scheduler publishing a post that comes
 * due, each importer (generic JSON, WordPress, Twitter/X, Bluesky, a
 * Markdown file, a Bonumark export, and Markdown Folders), a new Page, and
 * saving the timezone and the indexing policy, which recompute every post.
 *
 * A list would fill a missing key before it reads, which would hide a
 * write that stores none, so the test's requests turn that off
 * (BMS_STREAM_SORT_KEYS_NO_FILL) and the checks read the rows directly.
 * The hook that defines it can run twice in one request and defines it
 * once; the server shows PHP's messages, so a message from the hook would
 * show in the sign-in page.
 * ActivityPub is on, so a publication does not also write the federation
 * flag, whose refresh would hide one too.
 * The site runs in America/New_York with a published-time cutover, so
 * imported posts published before it are read on the site's clock.
 *
 * The Stream's post actions (Work 62C), on a second site: the owner's card
 * has a Post options menu with Quick edit, Open full editor, Pin to Stream
 * and Move to trash, which a commenter and a visitor do not get; Quick edit
 * changes the post's text alone, keeps the text it replaced as a revision
 * and shows the new text in the card; Move to trash and Pin to Stream need
 * the owner and the session's token, and say why when they refuse; Trash
 * removes the card and Admin restores it; a pinned post's card offers
 * Unpin from Stream; a draft cannot be pinned; the like button records a
 * like.
 *
 * BMS_STREAM_SORT_KEY_TEST_SOURCE optionally selects the application tree to
 * test. Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_STREAM_SORT_KEY_TEST_SOURCE') ?: dirname(__DIR__);

/** Check every post's stored key after $step. */
function sortkey_check(string $site, string $step, ?callable $also = null): void
{
    $result = (array)bts_run($site, <<<'PHP'
        $table = '`' . $prefix . 'posts`';
        $stored = [];
        foreach ($pdo->query('SELECT id, sort_time, sort_file, sort_tie, in_sitemap FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stored[(int)$row['id']] = $row;
        }
        $wrong = [];
        $posts = 0;
        foreach ($pdo->query(bms_stream_sort_key_select($table) . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $posts++;
            $have = $stored[(int)$row['id']];
            $key = bms_stream_sort_key($row);
            $time = bms_stream_sort_timestamp(bms_database_row_to_content_page($row));
            if ($have['sort_time'] === null || (int)$have['sort_time'] !== $time || (string)$have['sort_file'] !== $key[1]
                || (int)$have['sort_tie'] !== $key[2] || (int)$have['in_sitemap'] !== $key[3]) {
                $wrong[] = $row['slug'] . ' (' . $row['status'] . ': stored ' . json_encode([$have['sort_time'], $have['sort_file'], $have['sort_tie'], $have['in_sitemap']]) . ', computed ' . json_encode([$time, $key[1], $key[2], $key[3]]) . ')';
            }
        }
        bts_out(['posts' => $posts, 'wrong' => $wrong]);
        PHP);
    $wrong = (array)($result['wrong'] ?? ['(no result)']);
    bts_check($wrong === [], $step . ': each of the ' . (int)($result['posts'] ?? 0) . ' posts stores the place PHP computes' . ($wrong === [] ? '' : ' (not ' . implode('; ', array_slice($wrong, 0, 4)) . ')'));
}

/** A post's row by slug: id, status, content hash, and markdown file name. */
function sortkey_post(string $site, string $slug): array
{
    // A trashed post's row holds its slug with a mark after it.
    return (array)bts_run($site, "\$stmt = \$pdo->prepare('SELECT id, status, content_hash, markdown_path, sort_time FROM `' . \$prefix . \"posts` WHERE slug = ? OR slug LIKE CONCAT(?, '~trash~%') ORDER BY id DESC LIMIT 1\");\n\$stmt->execute([\$arguments['slug'], \$arguments['slug']]);\nbts_out(\$stmt->fetch(PDO::FETCH_ASSOC) ?: []);", ['slug' => $slug]);
}

function sortkey_file(array $post): string
{
    return basename((string)($post['markdown_path'] ?? ''));
}

/** POST a form from an Admin screen, with that screen's CSRF token. */
function sortkey_post_form(string $site, array &$cookies, string $screen, string $action, array $fields, array $options = []): array
{
    $page = bts_request($site, $screen, $cookies);
    return bts_request($site, $action, $cookies, ['csrf_token' => bts_token($page['body'])] + $fields, $options);
}

/** Write a Stream Post with the composer: publish, draft, or schedule. */
function sortkey_compose(string $site, array &$cookies, string $slug, string $body, string $action, string $scheduledAt = ''): array
{
    $composer = bts_request($site, '/admin/stream-composer.php', $cookies);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    return bts_request($site, '/admin/quick-post.php', $cookies, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => $body,
        'stream_submit_action' => $action, 'stream_slug' => $slug, 'stream_scheduled_at' => $scheduledAt]);
}

/** Save a post through the full editor, with a new body and a submit action. Admin addresses the post by its id (Work 65F). */
function sortkey_editor(string $site, array &$cookies, string $type, string $file, string $body, string $action = 'save'): array
{
    $id = (int)bts_run($site, "\$stmt = \$pdo->prepare('SELECT id FROM `' . \$prefix . 'posts` WHERE markdown_path = ?');\n\$stmt->execute([\$arguments['path']]);\nbts_out((int)\$stmt->fetchColumn());",
        ['path' => 'content/' . ($type === 'draft' ? 'drafts' : $type) . '/' . $file]);
    $path = '/admin/edit.php?id=' . $id;
    $editor = bts_request($site, $path, $cookies);
    if ($editor['status'] !== 200) {
        throw new RuntimeException('The editor did not open ' . $file . ' (HTTP ' . $editor['status'] . ').');
    }
    $fields = bts_form_fields($editor['body'], 'name="body_markdown"');
    $fields['body_markdown'] = $body;
    $fields['stream_submit_action'] = $action;
    return bts_request($site, $path, $cookies, $fields);
}

/** Upload a file to Admin -> Import and confirm it. */
function sortkey_import(string $site, array &$cookies, string $filename, string $type, string $bytes, array $options = []): array
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview'], ['files' => ['import_file' => [$filename, $type, $bytes]], 'timeout' => 120]);
    $preview = bts_request($site, '/admin/import.php', $cookies);
    if (preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match) !== 1) {
        throw new RuntimeException('The import preview of ' . $filename . ' has no confirmation form.');
    }
    return bts_request($site, '/admin/import.php', $cookies, [
        'csrf_token' => bts_token($preview['body']),
        'import_action' => 'import',
        'preview_token' => html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'),
    ] + $options + ['target_status' => 'original', 'duplicate_policy' => 'rename', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'], ['timeout' => 120]);
}

function sortkey_cbor(mixed $value): string
{
    $length = static fn(int $major, int $n): string => $n < 24 ? chr(($major << 5) | $n) : ($n < 256 ? chr(($major << 5) | 24) . chr($n) : chr(($major << 5) | 25) . pack('n', $n));
    if (is_int($value)) {
        return $length(0, $value);
    }
    if (is_string($value)) {
        return $length(3, strlen($value)) . $value;
    }
    $out = $length(5, count($value));
    foreach ($value as $key => $item) {
        $out .= sortkey_cbor((string)$key) . sortkey_cbor($item);
    }
    return $out;
}

function sortkey_varint(int $value): string
{
    $out = '';
    do {
        $out .= chr(($value & 127) | ($value > 127 ? 128 : 0));
        $value >>= 7;
    } while ($value);
    return $out;
}

/** A Bluesky repository CAR holding one app.bsky.feed.post record per [text, createdAt]. */
function sortkey_car(array $posts): string
{
    $header = sortkey_cbor(['version' => 1]);
    $out = sortkey_varint(strlen($header)) . $header;
    foreach ($posts as [$text, $createdAt]) {
        $data = sortkey_cbor(['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => $createdAt]);
        $block = "\x01\x71\x12\x20" . hash('sha256', $data, true) . $data;
        $out .= sortkey_varint(strlen($block)) . $block;
    }
    return $out;
}

/** A Twitter/X archive ZIP with one data/tweets.js file. */
function sortkey_twitter_zip(array $tweets): string
{
    $path = tempnam(sys_get_temp_dir(), 'bms-tweets-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('data/tweets.js', 'window.YTD.tweets.part0 = ' . json_encode(array_map(static fn(array $tweet): array => ['tweet' => $tweet], $tweets), JSON_UNESCAPED_SLASHES) . ';');
    $zip->close();
    $bytes = (string)file_get_contents($path);
    unlink($path);
    return $bytes;
}

/** A WordPress WXR export of the given posts. */
function sortkey_wxr(array $posts): string
{
    $items = '';
    foreach ($posts as $post) {
        $items .= "<item>\n<title>{$post['title']}</title>\n<pubDate>{$post['pubDate']}</pubDate>\n<dc:creator><![CDATA[writer]]></dc:creator>\n"
            . "<content:encoded><![CDATA[<p>{$post['body']}</p>]]></content:encoded>\n<excerpt:encoded><![CDATA[]]></excerpt:encoded>\n"
            . "<wp:post_id>{$post['id']}</wp:post_id>\n<wp:post_date><![CDATA[{$post['post_date']}]]></wp:post_date>\n<wp:post_date_gmt><![CDATA[{$post['post_date_gmt']}]]></wp:post_date_gmt>\n"
            . "<wp:post_name><![CDATA[{$post['slug']}]]></wp:post_name>\n<wp:status><![CDATA[{$post['status']}]]></wp:status>\n<wp:post_type><![CDATA[post]]></wp:post_type>\n"
            . "<wp:post_password><![CDATA[]]></wp:post_password>\n</item>\n";
    }
    return "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>\n<rss version=\"2.0\" xmlns:excerpt=\"http://wordpress.org/export/1.2/excerpt/\" xmlns:content=\"http://purl.org/rss/1.0/modules/content/\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" xmlns:wp=\"http://wordpress.org/export/1.2/\">\n<channel>\n<title>Fixture blog</title>\n<wp:wxr_version>1.2</wp:wxr_version>\n{$items}</channel>\n</rss>\n";
}

bts_section('Stream order keys', static function () use ($source): void {
    // The router runs the hook for every request, and the prepend for each
    // file the router passes through, so a request can run it twice: it
    // defines the constant once. The server shows PHP's messages, so a
    // message from the hook, which runs before the site turns them off,
    // would land in the page before its headers.
    $hook = sys_get_temp_dir() . '/bms-sort-key-hook-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($hook, "<?php\nif (!defined('BMS_STREAM_SORT_KEYS_NO_FILL')) {\n    define('BMS_STREAM_SORT_KEYS_NO_FILL', true);\n}\n");
    try {
        $site = bts_site_start([
            'source' => $source,
            'timezone' => 'America/New_York',
            'request_hook' => $hook,
            'php_ini' => ['auto_prepend_file=' . $hook, 'display_errors=1'],
            // ActivityPub records publications, so a transition does not also
            // write the federation flag, whose own key refresh would cover for
            // a path that stores no key.
            'config' => ['activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0', 'remote_posting_enabled' => '1', 'remote_posting_direct_publish_enabled' => '1'],
        ]);
        $token = (string)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/api.php';
            $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            // Posts published before the cutover are read on the site's clock.
            $setting->execute(['stream_published_at_utc_cutover', '2025-01-01 00:00:00']);
            $setting->execute(['remote_posting_enabled', '1']);
            $setting->execute(['remote_posting_direct_publish_enabled', '1']);
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $created = bms_api_create_token('Sort key client', ['stream:draft', 'stream:publish'], null, $owner);
            bts_out((string)($created['plain_token'] ?? ''));
            PHP);
        $visitor = [];
        $signInPage = bts_request($site, '/admin/login.php', $visitor);
        bts_expect($signInPage['status'] === 200 && !str_contains($signInPage['body'], 'BMS_STREAM_SORT_KEYS_NO_FILL'),
            'The sign-in page, which runs the hook twice, shows no message from it while the server shows PHP\'s messages');
        $owner = bts_login($site);
        $base = bts_site($site)['base'];

        // The public composer.
        $in = (new DateTimeImmutable('+3 days', new DateTimeZone('America/New_York')))->format('Y-m-d\TH:i');
        foreach ([['composer-published', 'publish', ''], ['composer-draft', 'draft', ''], ['composer-scheduled', 'schedule', $in], ['composer-second', 'publish', '']] as [$slug, $action, $when]) {
            $response = sortkey_compose($site, $owner, $slug, 'Written in the composer: ' . $slug . '.', $action, $when);
            bts_check(in_array($response['status'], [200, 302], true) && sortkey_post($site, $slug) !== [], 'The composer writes ' . $slug . ' (HTTP ' . $response['status'] . ')');
            sortkey_check($site, 'Composer, ' . $action . ' ' . $slug);
        }

        // The full editor.
        $draft = sortkey_post($site, 'composer-draft');
        sortkey_editor($site, $owner, 'draft', sortkey_file($draft), 'Edited in the full editor.');
        sortkey_check($site, 'Full editor, save a draft');
        sortkey_editor($site, $owner, 'draft', sortkey_file(sortkey_post($site, 'composer-draft')), 'Published from the full editor.', 'publish');
        bts_check((sortkey_post($site, 'composer-draft')['status'] ?? '') === 'published', 'The full editor publishes the draft');
        sortkey_check($site, 'Full editor, publish');

        // Admin Quick Edit: a published post back to a draft with a date.
        $published = sortkey_post($site, 'composer-published');
        $file = sortkey_file($published);
        bts_request($site, '/admin/quick-edit.php?type=published&file=' . rawurlencode($file), $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $owner)['body']),
            'type' => 'published', 'file' => $file, 'stream_title' => 'Quick edited', 'stream_slug' => 'composer-published', 'stream_status' => 'draft', 'stream_date' => '2024-03-10', 'stream_description' => 'Quick edited.']);
        bts_check((sortkey_post($site, 'composer-published')['status'] ?? '') === 'draft', 'Admin Quick Edit moves the post to drafts');
        sortkey_check($site, 'Admin Quick Edit');

        // The Stream's Quick edit of a published post's body. The post has a
        // featured image, so a body with no text leaves it out of the
        // sitemap (a media-only post is not indexed): the body is part of the
        // key through in_sitemap.
        bts_run($site, "\$pdo->exec('UPDATE `' . \$prefix . \"posts` SET content_front_matter = JSON_SET(content_front_matter, '$.featured_media', '/media/photo.jpg') WHERE slug = 'composer-second'\");\nbts_out(true);");
        $second = sortkey_post($site, 'composer-second');
        $home = bts_request($site, '/', $owner);
        $quick = bts_request($site, '/admin/stream-quick-edit.php', $owner, ['csrf_token' => bts_token($home['body']), 'file' => sortkey_file($second), 'body' => '#']);
        $listed = (int)bts_run($site, "bts_out((int)\$pdo->query('SELECT in_sitemap FROM `' . \$prefix . \"posts` WHERE slug = 'composer-second'\")->fetchColumn());");
        bts_check(in_array($quick['status'], [200, 302], true) && $listed === 0, 'Quick edit leaves the media-only post out of the sitemap (HTTP ' . $quick['status'] . ', in_sitemap ' . $listed . ')');
        sortkey_check($site, 'The Stream\'s Quick edit');
        $home = bts_request($site, '/', $owner);
        bts_request($site, '/admin/stream-quick-edit.php', $owner, ['csrf_token' => bts_token($home['body']), 'file' => sortkey_file($second), 'body' => 'Text again, from Quick edit.']);
        sortkey_check($site, 'The Stream\'s Quick edit, with text');

        // The Remote API.
        $api = static function (array $payload, string $key) use ($site, $token): array {
            $cookies = [];
            return bts_request($site, '/api/v1/stream/posts', $cookies, null, ['method' => 'POST', 'body' => json_encode($payload), 'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Idempotency-Key: ' . $key]]);
        };
        $created = $api(['title' => 'API draft', 'body' => 'Sent by a client as a draft.', 'status' => 'draft', 'slug' => 'api-draft'], 'sort-key-draft');
        bts_check(in_array($created['status'], [200, 201], true), 'The Remote API creates a draft (HTTP ' . $created['status'] . ')');
        sortkey_check($site, 'Remote API, create a draft');
        $created = $api(['title' => 'API post', 'body' => 'Published by a client.', 'status' => 'published', 'slug' => 'api-published', 'confirm_publish' => true], 'sort-key-published');
        bts_check(in_array($created['status'], [200, 201], true) && (sortkey_post($site, 'api-published')['status'] ?? '') === 'published', 'The Remote API publishes a post (HTTP ' . $created['status'] . ')');
        sortkey_check($site, 'Remote API, publish');
        $again = $api(['title' => 'API post', 'body' => 'Published by a client.', 'status' => 'published', 'slug' => 'api-published', 'confirm_publish' => true], 'sort-key-published');
        bts_check(in_array($again['status'], [200, 201], true), 'The Remote API answers a repeated request (HTTP ' . $again['status'] . ')');
        sortkey_check($site, 'Remote API, a repeated request');

        // Pin and unpin, unpublish and publish, Trash and restore.
        $target = sortkey_post($site, 'composer-second');
        $file = sortkey_file($target);
        foreach (['pin', 'unpin'] as $action) {
            sortkey_post_form($site, $owner, '/admin/content.php?status=published', '/admin/pin.php', ['file' => $file, 'action' => $action, 'return_to' => '/admin/content.php?status=published']);
            sortkey_check($site, ucfirst($action));
        }
        sortkey_post_form($site, $owner, '/admin/content.php', '/admin/unpublish.php', ['file' => $file]);
        bts_check((sortkey_post($site, 'composer-second')['status'] ?? '') === 'draft', 'Unpublish moves the post to drafts');
        sortkey_check($site, 'Unpublish');
        $file = sortkey_file(sortkey_post($site, 'composer-second'));
        sortkey_post_form($site, $owner, '/admin/content.php', '/admin/publish.php', ['file' => $file, 'return' => 'content']);
        bts_check((sortkey_post($site, 'composer-second')['status'] ?? '') === 'published', 'Publish publishes it again');
        sortkey_check($site, 'Publish');
        $file = sortkey_file(sortkey_post($site, 'composer-second'));
        sortkey_post_form($site, $owner, '/admin/content.php', '/admin/delete.php', ['type' => 'published', 'file' => $file]);
        $trashed = sortkey_post($site, 'composer-second');
        bts_check(($trashed['status'] ?? '') === 'trash', 'Admin moves the post to Trash');
        sortkey_check($site, 'Trash from Admin');
        $trashId = (int)bts_run($site, "\$stmt = \$pdo->prepare('SELECT id FROM `' . \$prefix . 'trash` WHERE post_id = ? ORDER BY id DESC LIMIT 1');\n\$stmt->execute([\$arguments['id']]);\nbts_out((int)\$stmt->fetchColumn());", ['id' => (int)$trashed['id']]);
        sortkey_post_form($site, $owner, '/admin/content.php?status=trash', '/admin/restore.php', ['trash_id' => $trashId]);
        bts_check((sortkey_post($site, 'composer-second')['status'] ?? '') === 'published', 'Restore returns the post');
        sortkey_check($site, 'Restore from Trash');
        $stream = sortkey_post($site, 'api-published');
        $home = bts_request($site, '/', $owner);
        bts_request($site, '/admin/stream-trash.php', $owner, ['csrf_token' => bts_token($home['body']), 'file' => sortkey_file($stream), 'return_to' => '/']);
        bts_check((sortkey_post($site, 'api-published')['status'] ?? '') === 'trash', 'The Stream moves a post to Trash');
        sortkey_check($site, 'Trash from the Stream');

        // Admin -> Content's bulk actions.
        $bulk = sortkey_post($site, 'composer-draft');
        $draftOne = sortkey_post($site, 'api-draft');
        sortkey_post_form($site, $owner, '/admin/content.php', '/admin/content.php', ['bulk_action' => 'publish', 'selected' => ['draft|' . sortkey_file($draftOne)]]);
        bts_check((sortkey_post($site, 'api-draft')['status'] ?? '') === 'published', 'The bulk action publishes the draft');
        sortkey_check($site, 'Bulk publish');
        sortkey_post_form($site, $owner, '/admin/content.php', '/admin/content.php', ['bulk_action' => 'unpublish', 'selected' => ['published|' . sortkey_file(sortkey_post($site, 'api-draft')), 'published|' . sortkey_file($bulk)]]);
        sortkey_check($site, 'Bulk unpublish');

        // Revisions: two saves, then restore the first over the current post
        // and as a draft.
        $file = sortkey_file(sortkey_post($site, 'composer-draft'));
        sortkey_editor($site, $owner, 'draft', $file, 'Revision one.');
        sortkey_editor($site, $owner, 'draft', sortkey_file(sortkey_post($site, 'composer-draft')), 'Revision two.');
        $postId = (int)(sortkey_post($site, 'composer-draft')['id'] ?? 0);
        $revision = (int)bts_run($site, "\$stmt = \$pdo->prepare('SELECT id FROM `' . \$prefix . 'revisions` WHERE post_id = ? ORDER BY id ASC LIMIT 1');\n\$stmt->execute([\$arguments['id']]);\nbts_out((int)\$stmt->fetchColumn());", ['id' => $postId]);
        bts_check($revision > 0, 'The editor recorded revisions');
        foreach (['current', 'draft'] as $mode) {
            sortkey_post_form($site, $owner, '/admin/revisions.php?post_id=' . $postId, '/admin/restore-revision.php', ['revision_id' => $revision, 'restore_mode' => $mode]);
            sortkey_check($site, 'Restore a revision (' . $mode . ')');
        }

        // The scheduler: the scheduled post comes due and is published.
        bts_run($site, "\$pdo->exec('UPDATE `' . \$prefix . \"posts` SET scheduled_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE slug = 'composer-scheduled'\");\nbts_out(true);");
        sortkey_post_form($site, $owner, '/admin/scheduled-tasks.php', '/admin/scheduled-tasks.php', ['scheduled_tasks_action' => 'run_now']);
        bts_check((sortkey_post($site, 'composer-scheduled')['status'] ?? '') === 'published', 'The scheduler publishes the post that came due');
        sortkey_check($site, 'The scheduler publishes a post');

        // Each importer.
        sortkey_import($site, $owner, 'posts.json', 'application/json', (string)json_encode(['posts' => [
            ['title' => 'JSON with an offset', 'slug' => 'json-offset', 'body' => 'From a JSON export.', 'date' => '2024-03-10T08:30:00-05:00', 'status' => 'published'],
            ['title' => 'JSON in a gap', 'slug' => 'json-gap', 'body' => 'A time the clocks skipped.', 'date' => '2024-03-10 02:30:00', 'status' => 'published'],
            ['title' => 'JSON draft', 'slug' => 'json-draft', 'body' => 'A draft.', 'date' => '2023-11-05 01:30:00', 'status' => 'draft'],
        ]]));
        sortkey_check($site, 'Generic JSON import');
        sortkey_import($site, $owner, 'wordpress.xml', 'text/xml', sortkey_wxr([
            ['id' => 11, 'title' => 'WordPress published', 'slug' => 'wordpress-published', 'body' => 'From WordPress.', 'pubDate' => 'Mon, 11 Mar 2024 06:00:00 +0000', 'post_date' => '2024-03-10 22:00:00', 'post_date_gmt' => '2024-03-11 06:00:00', 'status' => 'publish'],
            ['id' => 12, 'title' => 'WordPress draft', 'slug' => 'wordpress-draft', 'body' => 'Never published.', 'pubDate' => 'Thu, 01 Jan 1970 00:00:00 +0000', 'post_date' => '2024-04-01 09:00:00', 'post_date_gmt' => '0000-00-00 00:00:00', 'status' => 'draft'],
        ]));
        sortkey_check($site, 'WordPress import');
        sortkey_import($site, $owner, 'twitter-archive.zip', 'application/zip', sortkey_twitter_zip([
            ['id_str' => '1050118621198921728', 'created_at' => 'Wed Oct 10 20:19:24 +0000 2018', 'full_text' => 'Hello from the Twitter archive.'],
        ]));
        sortkey_check($site, 'Twitter/X import');
        sortkey_import($site, $owner, 'repo.car', 'application/vnd.ipld.car', sortkey_car([['Bluesky in UTC.', '2024-01-01T12:00:00.000Z'], ['Bluesky with an offset.', '2024-01-02T09:15:30.123+02:00']]));
        sortkey_check($site, 'Bluesky import');
        sortkey_import($site, $owner, 'dated.md', 'text/markdown', "---\ntitle: Markdown dated\nslug: markdown-dated\nstatus: published\ndate: 2024-06-01\nstream_created_at: \"2024-06-01 09:00:00\"\n---\n\nA Markdown file.\n");
        sortkey_check($site, 'Markdown file import');
        $exportForm = bts_request($site, '/admin/export.php', $owner);
        $export = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($exportForm['body']), 'export_kind' => 'full'], ['timeout' => 120]);
        bts_check($export['status'] === 200 && str_starts_with($export['body'], 'PK'), 'A Full Bonumark export downloads');
        sortkey_import($site, $owner, 'bonumark-export.zip', 'application/zip', $export['body']);
        sortkey_check($site, 'Bonumark export import');
        file_put_contents(bts_site($site)['root'] . '/_bonumark_stream/content/published/folder-import.md', "---\ntitle: Folder import\nslug: folder-import\nstatus: published\ndate: 2023-01-01\n---\n\nA post from the private Markdown folders.\n");
        sortkey_post_form($site, $owner, '/admin/import-markdown.php', '/admin/import-markdown.php', ['force_import' => '1']);
        bts_check((sortkey_post($site, 'folder-import')['status'] ?? '') === 'published', 'Markdown Folders imports the file');
        sortkey_check($site, 'Markdown Folders import');

        // A new Page.
        sortkey_post_form($site, $owner, '/admin/page-new.php', '/admin/page-new.php', ['page_title' => 'A sort key Page', 'body_markdown' => 'A Page.', 'page_submit_action' => 'publish']);
        sortkey_check($site, 'A new Page');

        // Settings the key reads: every post is recomputed.
        $general = bts_request($site, '/admin/settings.php', $owner);
        bts_request($site, '/admin/settings.php', $owner, array_replace(bts_form_fields($general['body'], 'name="site_admin_email"'), ['site_name' => 'Sort key site', 'site_tagline' => '', 'timezone' => 'Asia/Tokyo']));
        $tokyo = (string)bts_run($site, "bts_out((string)bms_setting('timezone'));");
        bts_check($tokyo === 'Asia/Tokyo', 'General Settings saves the new timezone');
        sortkey_check($site, 'Saving a new timezone');
        $reading = bts_request($site, '/admin/settings-reading.php', $owner);
        $fields = bts_form_fields($reading['body'], 'name="stream_index_policy"');
        $fields['stream_index_policy'] = 'noindex';
        bts_request($site, '/admin/settings-reading.php', $owner, $fields);
        $listed = (int)bts_run($site, "bts_out((int)\$pdo->query('SELECT COUNT(*) FROM `' . \$prefix . \"posts` WHERE post_type = 'stream' AND in_sitemap = 1\")->fetchColumn());");
        bts_check($listed === 0, 'With the policy set to noindex, the sitemap lists no Stream Post (' . $listed . ' listed)');
        sortkey_check($site, 'Saving a new indexing policy');

        bts_site_stop($site);
    } finally {
        @unlink($hook);
    }
});

/** The page $html as XPath, and the first Stream card of the post whose address names $slug, or null. */
function sortkey_card(string $html, string $slug): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('//article[@data-stream-card]') ?: [] as $card) {
        if ($card instanceof DOMElement && str_contains($card->getAttribute('data-stream-url'), '/' . $slug . '/')) {
            return [$xpath, $card];
        }
    }
    return [$xpath, null];
}

/** The first element under $card that $query (relative XPath) finds, or null. */
function sortkey_find(DOMXPath $xpath, ?DOMElement $card, string $query): ?DOMElement
{
    $found = $card === null ? null : $xpath->query($query, $card);
    $node = $found ? $found->item(0) : null;
    return $node instanceof DOMElement ? $node : null;
}

/** An element's text, with its white space collapsed. */
function sortkey_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/** The fields a form sends: its named inputs and text areas. */
function sortkey_fields(DOMXPath $xpath, ?DOMElement $form): array
{
    $fields = [];
    foreach ($form === null ? [] : ($xpath->query('.//input[@name] | .//textarea[@name]', $form) ?: []) as $field) {
        if ($field instanceof DOMElement) {
            $fields[$field->getAttribute('name')] = $field->tagName === 'textarea' ? $field->textContent : $field->getAttribute('value');
        }
    }
    return $fields;
}

/** The first form inside $node that sends to an address ending in $path. */
function sortkey_form_to(DOMXPath $xpath, ?DOMElement $node, string $path): ?DOMElement
{
    foreach ($node === null ? [] : ($xpath->query('.//form', $node) ?: []) as $form) {
        if ($form instanceof DOMElement && str_ends_with((string)parse_url($form->getAttribute('action'), PHP_URL_PATH), $path)) {
            return $form;
        }
    }
    return null;
}

/** The posts row of $slug, every column. */
function sortkey_row(string $site, string $slug): array
{
    return (array)bts_run($site, "\$stmt = \$pdo->prepare('SELECT * FROM `' . \$prefix . 'posts` WHERE slug = ? ORDER BY id DESC LIMIT 1');\n\$stmt->execute([\$arguments['slug']]);\nbts_out(\$stmt->fetch(PDO::FETCH_ASSOC) ?: []);", ['slug' => $slug]);
}

bts_section('The Stream\'s post actions', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $owner = bts_login($site);
    // Each refusal is tried on a post of its own (actions-refused-*), so
    // that one that is not refused cannot change what the others find.
    $refusedSlugs = ['actions-refused-1', 'actions-refused-2', 'actions-refused-3', 'actions-refused-4', 'actions-refused-5', 'actions-refused-6', 'actions-refused-7'];
    foreach (array_merge(['actions-one', 'actions-two', 'actions-three', 'actions-draft'], $refusedSlugs) as $slug) {
        sortkey_compose($site, $owner, $slug, 'Written for the actions: ' . $slug . '.', $slug === 'actions-draft' ? 'draft' : 'publish');
    }
    $postId = static fn(string $slug): string => (string)(sortkey_post($site, $slug)['id'] ?? '');
    $reader = bts_login($site, 'reader');
    $visitor = [];

    // The owner's card: a Post options menu with Quick edit, Open full
    // editor, Pin to Stream and Move to trash. Its forms are found by the
    // address they send to; what the Stream's script and styles make of
    // the menu is measured in Chrome (service-worker-runtime-test.php).
    [$xpath, $card] = sortkey_card(bts_request($site, '/', $owner)['body'], 'actions-one');
    $menu = sortkey_find($xpath, $card, './/details[.//*[@role="group"]]');
    $toggle = sortkey_find($xpath, $menu, './summary');
    $popover = sortkey_find($xpath, $menu, './/*[@role="group"]');
    $items = [];
    foreach ($popover === null ? [] : ($xpath->query('.//a | .//button', $popover) ?: []) as $item) {
        $items[] = sortkey_text($item);
    }
    bts_check($menu !== null && $toggle !== null && $popover !== null, 'The owner\'s card has a menu: a details element whose summary opens a group of actions');
    bts_check($toggle !== null && $toggle->getAttribute('aria-label') === 'Post options' && str_contains(sortkey_text($toggle), 'Post options') && $popover !== null && $popover->getAttribute('aria-label') === 'Post options',
        'The menu\'s button and its group of actions are named Post options');
    bts_check($items === ['Quick edit', 'Open full editor', 'Pin to Stream', 'Move to trash'], 'The menu offers Quick edit, Open full editor, Pin to Stream and Move to trash (' . implode(', ', $items) . ')');
    foreach ([$reader, $visitor] as $index => $cookies) {
        [$otherXpath, $otherCard] = sortkey_card(bts_request($site, '/', $cookies)['body'], 'actions-one');
        $found = sortkey_find($otherXpath, $otherCard, './/details[.//*[@role="group"]]') === null ? [] : ['menu'];
        foreach (['Quick edit', 'Open full editor', 'Pin to Stream', 'Move to trash'] as $label) {
            if (sortkey_find($otherXpath, $otherCard, './/*[self::a or self::button][normalize-space(.)="' . $label . '"]') !== null) {
                $found[] = $label;
            }
        }
        foreach (['/admin/stream-quick-edit.php' => 'Quick edit form', '/admin/pin.php' => 'pin form', '/admin/stream-trash.php' => 'trash form'] as $path => $name) {
            if (sortkey_form_to($otherXpath, $otherCard, $path) !== null) {
                $found[] = $name;
            }
        }
        bts_check($otherCard !== null && $found === [], ($index === 0 ? 'A commenter' : 'A visitor') . ' sees the card without its menu or any of its actions' . ($found === [] ? '' : ' (' . implode(', ', $found) . ')'));
    }

    // Open full editor opens the post in the editor.
    $editor = sortkey_find($xpath, $popover, './/a[normalize-space(.)="Open full editor"]');
    $editorPage = bts_request($site, $editor === null ? '/admin/' : $editor->getAttribute('href'), $owner);
    bts_check($editor !== null && $editorPage['status'] === 200 && str_contains(html_entity_decode($editorPage['body'], ENT_QUOTES, 'UTF-8'), 'Written for the actions: actions-one.') && str_contains($editorPage['body'], 'name="body_markdown"'),
        'Open full editor opens the post in the editor (' . ($editor === null ? 'no link' : $editor->getAttribute('href')) . ', HTTP ' . $editorPage['status'] . ')');

    // Quick edit: the card's form, sent as the Stream's script sends it,
    // saves the new text, with the title and descriptions the site made from
    // it, and keeps the text it replaced as a revision.
    $form = sortkey_form_to($xpath, $card, '/admin/stream-quick-edit.php');
    $content = sortkey_find($xpath, $card, './/*[contains(concat(" ", normalize-space(@class), " "), " stream-card-content ")]');
    $fields = sortkey_fields($xpath, $form);
    bts_check($form !== null && $form->hasAttribute('hidden') && str_ends_with($form->getAttribute('action'), '/admin/stream-quick-edit.php') && ($fields['post_id'] ?? '') === $postId('actions-one')
        && trim((string)($fields['body'] ?? '')) === 'Written for the actions: actions-one.' && sortkey_text($content) === 'Written for the actions: actions-one.',
        'The card holds its text and a hidden Quick edit form with that text');
    $before = sortkey_row($site, 'actions-one');
    $revisions = static fn(int $postId): array => (array)bts_run($site, "\$stmt = \$pdo->prepare('SELECT status, content_body FROM `' . \$prefix . 'revisions` WHERE post_id = ? ORDER BY id');\n\$stmt->execute([\$arguments['id']]);\nbts_out(\$stmt->fetchAll(PDO::FETCH_ASSOC));", ['id' => $postId]);
    $revisionsBefore = $revisions((int)$before['id']);
    $saved = bts_request($site, $form === null ? '/admin/stream-quick-edit.php' : $form->getAttribute('action'), $owner, ['body' => 'Edited with *Quick edit*.'] + $fields,
        ['headers' => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']]);
    $answer = (array)json_decode($saved['body'], true);
    bts_check($saved['status'] === 200 && ($answer['ok'] ?? false) === true && ($answer['message'] ?? '') === 'Post updated.' && str_contains((string)($answer['body_html'] ?? ''), '<em>Quick edit</em>'),
        'Quick edit saves the new text and answers with it as HTML (HTTP ' . $saved['status'] . ')');
    $after = sortkey_row($site, 'actions-one');
    $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));
    sort($changed);
    $unexpected = array_values(array_diff($changed, ['content_body', 'content_hash', 'updated_at', 'sort_time', 'sort_file', 'sort_tie', 'in_sitemap', 'title', 'description', 'content_front_matter']));
    $front = array_map(static fn(array $row): array => array_map('serialize', (array)json_decode((string)$row['content_front_matter'], true)), [$before, $after]);
    $frontChanged = array_keys(array_diff_assoc($front[1], $front[0]) + array_diff_assoc($front[0], $front[1]));
    bts_check(trim((string)$after['content_body']) === 'Edited with *Quick edit*.' && $unexpected === [] && array_diff($frontChanged, ['title', 'seo_title', 'description']) === [] && $after['title'] === 'Edited with Quick edit',
        'Quick edit changes the post\'s text, and the titles and description made from it: its address, status, dates and other fields stay (changed: ' . implode(', ', $changed) . '; in the front matter: ' . implode(', ', $frontChanged) . ')');
    $revisionsAfter = $revisions((int)$before['id']);
    $kept = array_slice($revisionsAfter, count($revisionsBefore));
    bts_check(count($kept) === 1 && ($kept[0]['status'] ?? '') === 'published' && trim((string)($kept[0]['content_body'] ?? '')) === 'Written for the actions: actions-one.',
        'Quick edit keeps the text it replaced as a revision of the published post (' . bts_show($kept) . ')');
    [$xpath, $card] = sortkey_card(bts_request($site, '/', $owner)['body'], 'actions-one');
    bts_check(str_contains((string)$xpath->document->saveHTML(sortkey_find($xpath, $card, './/*[contains(concat(" ", normalize-space(@class), " "), " stream-card-content ")]') ?? $xpath->document), '<em>Quick edit</em>'), 'The Stream shows the edited text in the card');

    // Move to trash: the card's form; only the owner, with the session's
    // token, moves a post to Trash, and the post can be restored.
    [$xpath, $card] = sortkey_card(bts_request($site, '/', $owner)['body'], 'actions-two');
    $trashForm = sortkey_form_to($xpath, $card, '/admin/stream-trash.php');
    $trashFields = sortkey_fields($xpath, $trashForm);
    $submit = sortkey_find($xpath, $trashForm, './/button[@type="submit"]');
    bts_check($trashForm !== null && sortkey_text($submit) === 'Move to trash'
        && ($trashFields['post_id'] ?? '') === $postId('actions-two') && ($trashFields['csrf_token'] ?? '') !== '' && ($trashFields['content_hash'] ?? '') !== '',
        'Move to trash is a form for the post, with the session\'s token');
    $json = ['headers' => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']];
    $status = static fn(string $slug = 'actions-two'): string => (string)(sortkey_post($site, $slug)['status'] ?? '');
    $ownerStream = bts_request($site, '/', $owner)['body'];
    $readerToken = bts_token(bts_request($site, '/account.php', $reader)['body']);
    $tokenMessage = 'Invalid request token. Reload the stream and try again.';
    $refusals = [
        'Signed out' => ['actions-refused-1', [], [], 401, 'Your session expired. Sign in again before moving this post to Trash.'],
        'A commenter' => ['actions-refused-2', $reader, ['csrf_token' => $readerToken], 403, 'You do not have permission to move this post to Trash.'],
        'Without a token' => ['actions-refused-3', $owner, ['csrf_token' => ''], 403, $tokenMessage],
        'With another token' => ['actions-refused-4', $owner, ['csrf_token' => str_repeat('0', 64)], 403, $tokenMessage],
    ];
    foreach ($refusals as $who => [$slug, $cookies, $changed, $expected, $expectedMessage]) {
        [$refusedXpath, $refusedCard] = sortkey_card($ownerStream, $slug);
        $response = bts_request($site, '/admin/stream-trash.php', $cookies, $changed + sortkey_fields($refusedXpath, sortkey_form_to($refusedXpath, $refusedCard, '/admin/stream-trash.php')), $json);
        $message = (string)(((array)json_decode($response['body'], true))['message'] ?? '');
        bts_check($response['status'] === $expected && $message === $expectedMessage && $status($slug) === 'published', $who . ', Move to trash is refused, says why, and the post stays published (HTTP ' . $response['status'] . ': ' . $message . ')');
    }
    $moved = bts_request($site, '/admin/stream-trash.php', $owner, $trashFields, $json);
    $movedAnswer = (array)json_decode($moved['body'], true);
    bts_check($moved['status'] === 200 && ($movedAnswer['ok'] ?? false) === true && ($movedAnswer['message'] ?? '') === 'Post moved to Trash.' && $status() === 'trash',
        'The owner moves the post to Trash (HTTP ' . $moved['status'] . ': ' . ($movedAnswer['message'] ?? '') . ')');
    bts_check(sortkey_card(bts_request($site, '/', $visitor)['body'], 'actions-two')[1] === null, 'The Stream no longer shows the post');
    $trashId = (int)bts_run($site, "\$stmt = \$pdo->prepare('SELECT t.id FROM `' . \$prefix . 'trash` t WHERE t.slug = ? ORDER BY t.id DESC LIMIT 1');\n\$stmt->execute([\$arguments['slug']]);\nbts_out((int)\$stmt->fetchColumn());", ['slug' => 'actions-two']);
    sortkey_post_form($site, $owner, '/admin/content.php?status=trash', '/admin/restore.php', ['trash_id' => $trashId]);
    bts_check($trashId > 0 && $status() === 'published' && sortkey_card(bts_request($site, '/', $visitor)['body'], 'actions-two')[1] !== null, 'Admin restores the post from Trash to the Stream');

    // Pin to Stream: the card's form pins the post; signed out, without the
    // session's token, or as a commenter it does not.
    [$xpath, $card] = sortkey_card(bts_request($site, '/', $owner)['body'], 'actions-three');
    $pinForm = sortkey_form_to($xpath, $card, '/admin/pin.php');
    $pinFields = sortkey_fields($xpath, $pinForm);
    bts_check($pinForm !== null && sortkey_text($pinForm) === 'Pin to Stream' && ($pinFields['action'] ?? '') === 'pin' && ($pinFields['post_id'] ?? '') === $postId('actions-three'),
        'Pin to Stream is a form that pins the post');
    $pinned = static fn(string $slug): bool => (bool)bts_run($site, "\$stmt = \$pdo->prepare('SELECT is_pinned FROM `' . \$prefix . 'posts` WHERE slug = ? ORDER BY id DESC LIMIT 1');\n\$stmt->execute([\$arguments['slug']]);\nbts_out((int)\$stmt->fetchColumn() === 1);", ['slug' => $slug]);
    $refused = [
        'Signed out' => ['actions-refused-5', [], []],
        'Without the session\'s token' => ['actions-refused-6', $owner, ['csrf_token' => str_repeat('0', 64)]],
        'A commenter' => ['actions-refused-7', $reader, ['csrf_token' => $readerToken]],
    ];
    $signedOutPin = [];
    foreach ($refused as $who => [$slug, $cookies, $changed]) {
        $response = bts_request($site, '/admin/pin.php', $cookies, $changed + ['post_id' => $postId($slug)] + $pinFields);
        $signedOutPin = $who === 'Signed out' ? $response : $signedOutPin;
        bts_check(!$pinned($slug) && ($response['status'] !== 302 || str_contains($response['location'], 'login.php')), $who . ', Pin to Stream leaves the post unpinned (HTTP ' . $response['status'] . ($response['location'] !== '' ? ' to ' . $response['location'] : '') . ')');
    }
    bts_check(str_contains((string)($signedOutPin['location'] ?? ''), '/admin/login.php'), 'Signed out, Pin to Stream leads to sign-in');
    $pin = bts_request($site, '/admin/pin.php', $owner, $pinFields);
    [$xpath, $card] = sortkey_card(bts_request($site, '/', $owner)['body'], 'actions-three');
    $unpin = sortkey_form_to($xpath, $card, '/admin/pin.php');
    bts_check($pin['status'] === 302 && $pinned('actions-three') && sortkey_text($unpin) === 'Unpin from Stream' && (sortkey_fields($xpath, $unpin)['action'] ?? '') === 'unpin',
        'The owner pins the post, and its card then offers Unpin from Stream');
    bts_request($site, '/admin/pin.php', $owner, sortkey_fields($xpath, $unpin));
    bts_check(!$pinned('actions-three'), 'Unpin from Stream unpins it');
    bts_request($site, '/admin/pin.php', $owner, ['post_id' => $postId('actions-draft')] + $pinFields);
    bts_check(!$pinned('actions-draft') && (sortkey_post($site, 'actions-draft')['status'] ?? '') === 'draft', 'A draft cannot be pinned');

    // Like: the card's like button names the post and the address the
    // Stream's script sends the like to.
    [$xpath, $card] = sortkey_card(bts_request($site, '/', $visitor)['body'], 'actions-three');
    $like = sortkey_find($xpath, $card, './/button[@data-like-endpoint]');
    $endpoint = $like === null ? '' : $like->getAttribute('data-like-endpoint');
    $liked = $endpoint === '' ? ['status' => 0, 'body' => ''] : bts_request($site, (string)parse_url($endpoint, PHP_URL_PATH), $visitor, ['slug' => $like->getAttribute('data-like-slug')], $json);
    $likeAnswer = (array)json_decode($liked['body'], true);
    [$xpath, $card] = sortkey_card(bts_request($site, '/', $visitor)['body'], 'actions-three');
    $like = sortkey_find($xpath, $card, './/button[@data-like-endpoint]');
    bts_check($liked['status'] === 200 && ($likeAnswer['ok'] ?? false) === true && $like !== null && $like->getAttribute('aria-pressed') === 'true' && $like->getAttribute('data-like-count') === '1',
        'The like button\'s post and address record a like, and the card then shows it liked, with one like (HTTP ' . $liked['status'] . ', ' . $endpoint . ')');

    bts_site_stop($site);
});

bts_finish('Stream order keys test');
