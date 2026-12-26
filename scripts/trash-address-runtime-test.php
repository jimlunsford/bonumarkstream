<?php
/**
 * A post in Trash leaves its address to others: HTTP regression test
 * (Work 76).
 *
 * The owner moves a post to Trash, and gives another one the same address.
 * There are two ordinary ways: typing the Slug the first one had into the
 * editor, or running Markdown Folders with Force re-import, which brings a
 * trashed post's file back. The second post then goes to Trash as well, for
 * a published post and for a draft, and each comes back from Trash under its
 * own address, one at a time: while one holds it, restoring the other says
 * that the slug is in use.
 *
 * A trashed post's row holds no address: its Trash record keeps the real
 * one. A post that an earlier version moved to Trash still holds its own in
 * its row, with no migration to change it, and gives it up when another one
 * needs it. Trash and its search, the revisions screen, the Database export,
 * a media item's list of the posts that use it, and ActivityPub's record of
 * the change go on showing the real address, a member's list of comments
 * shows none, and the site gives no new post the slug of a post in Trash.
 *
 * BMS_TRASH_ADDRESS_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_TRASH_ADDRESS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
$owner = bts_login($site);

/** A new Stream Post with $slug and $body in $status; its id. */
function ta_post(string $site, string $slug, string $status, string $body): int
{
    return (int)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bts_out(bms_upsert_database_content(['slug' => $arguments['slug'], 'title' => 'A post', 'description' => 'A post.', 'body' => $arguments['body'], 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream'], bms_section_for_content('stream', $arguments['status']), $arguments['slug'] . '.md', $owner));
        PHP, ['slug' => $slug, 'status' => $status, 'body' => $body]);
}

/** Send one of Admin -> Content's forms and return the notice the next page shows. */
function ta_act(string $site, array &$owner, string $path, array $fields): string
{
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    bts_request($site, $path, $owner, ['csrf_token' => $token] + $fields);
    return ta_notices(bts_request($site, '/admin/content.php?status=trash', $owner)['body']);
}

/** The notices an Admin page shows, as text. */
function ta_notices(string $html): string
{
    preg_match_all('/<div class="flash notice[^"]*"[^>]*>(.*?)<\/div><\/div>/s', $html, $matches);
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[1] ?? [])), ENT_QUOTES, 'UTF-8')));
}

/** The post's Trash record, or []. */
function ta_trash(string $site, int $postId): array
{
    $statement = bts_pdo()->prepare('SELECT * FROM `' . bts_site($site)['prefix'] . 'trash` WHERE post_id = ? ORDER BY id DESC LIMIT 1');
    $statement->execute([$postId]);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
}

/** The post's row: its slug, its status and its text. */
function ta_row(string $site, int $postId): array
{
    $row = bts_row($site, 'posts', 'id = ?', [$postId]);
    return ['slug' => (string)($row['slug'] ?? ''), 'status' => (string)($row['status'] ?? ''), 'body' => trim((string)($row['content_body'] ?? ''))];
}

/** How a visitor finds an address: the HTTP status, and whether the page holds $text. */
function ta_public(string $site, string $slug, string $text): string
{
    $visitor = [];
    $answer = bts_request($site, '/stream/' . $slug . '/', $visitor);
    return $answer['status'] . (str_contains($answer['body'], $text) ? ' with its text' : '');
}

/** The Trash records Admin -> Content lists for the search $query, each with the slug the list gives it. */
function ta_listed(string $site, array &$owner, string $query): array
{
    $html = bts_request($site, '/admin/content.php?status=trash&q=' . rawurlencode($query), $owner)['body'];
    preg_match_all('/name="selected\[\]" value="trash\|(\d+)"/', $html, $ids);
    $slugs = (array)bts_run($site, 'bts_out(array_column(bms_list_trash_items(), \'slug\', \'trash_id\'));');
    $listed = [];
    foreach ($ids[1] as $id) {
        $listed[(int)$id] = (string)($slugs[$id] ?? '');
    }
    return $listed;
}

/**
 * Move $second to Trash while $first is there, both having had $slug, and
 * bring each back: $first, then $second once $first has left again.
 */
function ta_check_pair(string $site, array &$owner, string $what, int $first, int $second, string $slug, string $status, array $texts): void
{
    $shown = $status === 'published' ? '200 with its text' : '404';
    bts_check(ta_row($site, $second) === ['slug' => $slug, 'status' => $status, 'body' => $texts[1]] && ta_public($site, $slug, $texts[1]) === $shown, $what . ': the second post has the address of the one in Trash');
    $notice = ta_act($site, $owner, '/admin/delete.php', ['type' => $status, 'post_id' => (string)$second]);
    $row = ta_row($site, $second);
    bts_check($row['status'] === 'trash' && $row['body'] === $texts[1] && (ta_trash($site, $second)['slug'] ?? '') === $slug && ta_public($site, $slug, $texts[1]) === '404', $what . ': it goes to Trash as well (' . $notice . ')');
    bts_check(ta_row($site, $first)['status'] === 'trash' && (ta_trash($site, $first)['slug'] ?? '') === $slug && trim((string)(ta_trash($site, $first)['content_body'] ?? '')) === $texts[0], $what . ': the first one is still there, with its own text and its address');
    bts_check(!in_array($slug, [ta_row($site, $first)['slug'], ta_row($site, $second)['slug']], true) && ta_row($site, $first)['slug'] !== ta_row($site, $second)['slug'], $what . ': neither row holds the address');
    $listed = ta_listed($site, $owner, $slug);
    ksort($listed);
    bts_check($listed === [(int)(ta_trash($site, $first)['id'] ?? -1) => $slug, (int)(ta_trash($site, $second)['id'] ?? -1) => $slug], $what . ': Trash lists both under the real address, and its search finds them by it (' . json_encode($listed) . ')');

    ta_act($site, $owner, '/admin/restore.php', ['trash_id' => (string)(ta_trash($site, $first)['id'] ?? 0)]);
    bts_check(ta_row($site, $first) === ['slug' => $slug, 'status' => $status, 'body' => $texts[0]] && ta_trash($site, $first) === [] && ta_public($site, $slug, $texts[0]) === $shown, $what . ': Restore gives the first one its address and its text back');
    $notice = ta_act($site, $owner, '/admin/restore.php', ['trash_id' => (string)(ta_trash($site, $second)['id'] ?? 0)]);
    bts_check(str_contains($notice, 'already uses this slug') && ta_row($site, $second)['status'] === 'trash' && (ta_trash($site, $second)['slug'] ?? '') === $slug, $what . ': restoring the second one now says that the slug is in use (' . $notice . ')');
    ta_act($site, $owner, '/admin/delete.php', ['type' => $status, 'post_id' => (string)$first]);
    ta_act($site, $owner, '/admin/restore.php', ['trash_id' => (string)(ta_trash($site, $second)['id'] ?? 0)]);
    bts_check(ta_row($site, $second) === ['slug' => $slug, 'status' => $status, 'body' => $texts[1]] && ta_trash($site, $second) === [] && ta_public($site, $slug, $texts[1]) === $shown, $what . ': with the first one in Trash again, Restore gives the second one its address and its text back');
}

foreach (['published', 'draft'] as $status) {
    bts_section('A slug typed into the editor, for a ' . ($status === 'published' ? 'published post' : 'draft'), static function () use ($site, &$owner, $status): void {
        $slug = 'harbor-' . $status;
        $first = ta_post($site, $slug, $status, 'The harbor at dusk.');
        $second = ta_post($site, 'another-' . $status, $status, 'The harbor at dawn.');
        ta_act($site, $owner, '/admin/delete.php', ['type' => $status, 'post_id' => (string)$first]);
        $path = '/admin/edit.php?id=' . $second;
        $form = bts_form_fields(bts_request($site, $path, $owner)['body'], 'id="stream-editor-form"');
        bts_expect(array_key_exists('stream_slug', $form), 'The editor has a Slug field');
        bts_request($site, $path, $owner, array_merge($form, ['stream_slug' => $slug, 'confirm_slug_change' => '1']));
        ta_check_pair($site, $owner, ucfirst($status) . ', typed', $first, $second, $slug, $status, ['The harbor at dusk.', 'The harbor at dawn.']);
    });

    bts_section('Force re-import of a ' . ($status === 'published' ? 'published post' : 'draft') . '\'s file', static function () use ($site, &$owner, $status): void {
        $slug = 'ferry-' . $status;
        $folder = bts_site($site)['root'] . '/_bonumark_stream/content/' . ($status === 'published' ? 'published' : 'drafts');
        if (!is_dir($folder)) {
            mkdir($folder, 0700, true);
        }
        $import = static function (string $text) use ($site, &$owner, $folder, $slug, $status): int {
            file_put_contents($folder . '/' . $slug . '.md', "---\ntitle: The ferry\nslug: " . $slug . "\ndate: 2026-03-02\n---\n\n" . $text . "\n");
            $page = bts_request($site, '/admin/import-markdown.php', $owner);
            bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token($page['body']), 'force_import' => '1']);
            return (int)(bts_row($site, 'posts', 'slug = ? AND status = ?', [$slug, $status])['id'] ?? 0);
        };
        $first = $import('The ferry leaves at nine.');
        bts_expect($first > 0, 'Markdown Folders imports the file');
        ta_act($site, $owner, '/admin/delete.php', ['type' => $status, 'post_id' => (string)$first]);
        $second = $import('The ferry leaves at ten.');
        bts_check($second > 0 && $second !== $first, 'Force re-import brings it back as another post, under the same address');
        ta_check_pair($site, $owner, ucfirst($status) . ', imported again', $first, $second, $slug, $status, ['The ferry leaves at nine.', 'The ferry leaves at ten.']);
    });

    bts_section('A ' . ($status === 'published' ? 'published post' : 'draft') . ' an earlier version moved to Trash', static function () use ($site, &$owner, $status): void {
        $slug = 'mooring-' . $status;
        $first = ta_post($site, $slug, $status, 'The mooring.');
        ta_act($site, $owner, '/admin/delete.php', ['type' => $status, 'post_id' => (string)$first]);
        // As earlier versions left it: the row still holds the address.
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET slug = ? WHERE id = ?')->execute([$slug, $first]);
        $second = ta_post($site, $slug, $status, 'Another mooring.');
        bts_check($second !== $first && ta_row($site, $first)['slug'] === $slug, 'Its row holds the address until another post needs it');
        ta_check_pair($site, $owner, ucfirst($status) . ', from an earlier version', $first, $second, $slug, $status, ['The mooring.', 'Another mooring.']);
    });
}

bts_section('The other screens show the real address of a post in Trash', static function () use ($site, &$owner): void {
    $prefix = bts_site($site)['prefix'];
    $post = ta_post($site, 'lighthouse', 'published', 'The lighthouse.');
    $reader = (int)bts_row($site, 'users', 'username = ?', ['reader'])['id'];
    bts_pdo()->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, parent_id, body, status, created_at, updated_at, approved_at) VALUES ('lighthouse', ?, ?, NULL, 'A bright one.', 'approved', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$post, $reader]);
    bts_pdo()->prepare('INSERT INTO `' . $prefix . "stream_likes` (post_id, post_slug, visitor_hash, created_at) VALUES (?, 'lighthouse', ?, UTC_TIMESTAMP())")->execute([$post, str_repeat('b', 64)]);
    $path = '/admin/edit.php?id=' . $post;
    $form = bts_form_fields(bts_request($site, $path, $owner)['body'], 'id="stream-editor-form"');
    bts_request($site, $path, $owner, array_merge($form, ['body_markdown' => 'The lighthouse, lit.']));
    ta_act($site, $owner, '/admin/delete.php', ['type' => 'published', 'post_id' => (string)$post]);

    $revisions = bts_request($site, '/admin/revisions.php?post_id=' . $post, $owner);
    bts_check($revisions['status'] === 200 && str_contains($revisions['body'], 'Revisions: lighthouse<'), 'The revisions screen names the post by its real slug');
    $bySlug = bts_request($site, '/admin/revisions.php?slug=lighthouse', $owner);
    bts_check($bySlug['status'] === 302 && str_ends_with($bySlug['location'], 'post_id=' . $post), 'The revisions screen\'s address by slug still finds it (' . $bySlug['location'] . ')');
    $jar = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $account = bts_request($site, '/account.php?section=comments', $jar)['body'] . bts_request($site, '/account.php', $jar)['body'];
    bts_check(str_contains($account, 'A bright one.') && !str_contains($account, 'lighthouse') && !str_contains($account, 'trash'), 'The reader\'s own list of comments has the comment, and no address of its post');

    // What the site itself chooses avoids a slug that Restore would need.
    $made = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        $revision = (int)$pdo->query('SELECT id FROM `' . $prefix . 'revisions` WHERE post_id = ' . (int)$arguments['post'] . ' ORDER BY id LIMIT 1')->fetchColumn();
        bts_out([
            'stream' => bms_stream_unique_slug('lighthouse'),
            'page' => bms_page_unique_slug('lighthouse'),
            'draft' => (string)(bms_restore_revision_as_draft($revision)['slug'] ?? ''),
        ]);
        PHP, ['post' => $post]);
    bts_check(($made['stream'] ?? '') === 'lighthouse-2' && ($made['page'] ?? '') === 'lighthouse-2', 'A slug the site makes for a new post or Page is another one (' . ($made['stream'] ?? '') . ', ' . ($made['page'] ?? '') . ')');
    bts_check(str_starts_with((string)($made['draft'] ?? ''), 'lighthouse-revision-'), 'Restore as Draft gives a revision\'s draft another one (' . ($made['draft'] ?? '') . ')');

    // A media item's uses name the posts in Trash that hold it.
    $used = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        $pdo->prepare('UPDATE `' . $prefix . "posts` SET content_body = CONCAT(content_body, '\n\n![The lamp](/media/2026/03/lamp.jpg)') WHERE id = ?")->execute([$arguments['post']]);
        bts_out(bms_media_usage_references(['public_path' => 'media/2026/03/lamp.jpg']));
        PHP, ['post' => $post]);
    bts_check(count($used) === 1 && ($used[0]['label'] ?? '') === 'Trashed Stream Post' && ($used[0]['path'] ?? '') === '/stream/lighthouse/', 'A media item\'s uses name the post by its real address (' . ($used[0]['path'] ?? '') . ')');

    // The Database export holds the Trash record, with the address.
    $export = bts_request($site, '/admin/export.php', $owner);
    $sql = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/export-builder.php';
        $row = $pdo->prepare('SELECT slug FROM `' . $prefix . 'trash` WHERE post_id = ?');
        $row->execute([$arguments['post']]);
        bts_out(['tables' => in_array(bms_table('trash'), bms_export_database_tables(), true), 'slug' => (string)$row->fetchColumn()]);
        PHP, ['post' => $post]);
    bts_check($export['status'] === 200 && ($sql['tables'] ?? false) === true && ($sql['slug'] ?? '') === 'lighthouse', 'The Database export\'s Trash table holds the real address');

    ta_act($site, $owner, '/admin/restore.php', ['trash_id' => (string)(ta_trash($site, $post)['id'] ?? 0)]);
    $visitor = [];
    $public = bts_request($site, '/stream/lighthouse/', $visitor);
    $comments = bts_request($site, '/comments.php?slug=lighthouse', $visitor);
    $likes = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . "stream_likes` WHERE post_id = {$post} AND post_slug = 'lighthouse'")->fetchColumn();
    bts_check($public['status'] === 200 && str_contains($comments['body'], 'A bright one.') && $likes === 1, 'Restored, the post has its address, its comment and its like');

    // The longest slug a row can hold.
    $long = rtrim(str_repeat('harbor-lights-', 14), '-');
    $long = substr($long . '-x', 0, 190);
    $post = ta_post($site, $long, 'published', 'A long address.');
    ta_act($site, $owner, '/admin/delete.php', ['type' => 'published', 'post_id' => (string)$post]);
    $inTrash = ta_row($site, $post);
    ta_act($site, $owner, '/admin/restore.php', ['trash_id' => (string)(ta_trash($site, $post)['id'] ?? 0)]);
    bts_check(strlen($long) === 190 && $inTrash['status'] === 'trash' && ta_row($site, $post)['slug'] === $long, 'A slug of 190 characters goes to Trash and comes back whole');
});

bts_section('ActivityPub\'s record of the change holds the real address', static function () use ($site): void {
    $events = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $seen = [];
        bms_register_publication_transition_handler('activitypub', static function (array $transition) use (&$seen): void {
            $seen[] = [$transition['event_type'], $transition['slug'], $transition['before']['slug'] ?? null, $transition['after']['slug'] ?? null];
        });
        $post = bms_upsert_database_content(['slug' => 'pier', 'title' => 'Pier', 'description' => '', 'body' => 'The pier.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream'], 'published', 'pier.md', 1);
        bms_delete_content_file('published', 'pier.md');
        $trash = (int)$pdo->query('SELECT id FROM `' . $prefix . 'trash` WHERE post_id = ' . (int)$post)->fetchColumn();
        bms_restore_trash_item($trash);
        bts_out($seen);
        PHP);
    bts_check($events === [['published', 'pier', null, 'pier'], ['unpublished', 'pier', 'pier', 'pier'], ['published', 'pier', 'pier', 'pier']], 'Publishing, Trash and Restore each name the post by its own slug (' . json_encode($events) . ')');
});

bts_site_stop($site);
bts_finish('Trash address HTTP regression test');
