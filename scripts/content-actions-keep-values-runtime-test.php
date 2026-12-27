<?php
/**
 * Actions keep what they do not edit (Work 66A): HTTP regression test.
 *
 * Each action that moves or restores a Stream Post, and Quick Edit, starts
 * from the post as it is stored and changes only the values it is for. For
 * every action the test uses three posts: one at a Local Place, a check-in
 * with no text, and one with a link preview. After the action each post
 * keeps its place, its link preview and its text, and the check-in gets no
 * placeholder text. The post at a place also has tags and a front matter
 * key Bonumark does not write, as an imported post can, and keeps both.
 *
 * The actions: Publish, from Admin -> Content and in bulk; Move to Drafts,
 * from Admin -> Content, from the editor and in bulk; restoring from Trash;
 * restoring a revision as a draft and over the current post; Quick Edit; and
 * a reply to a post elsewhere, saved as a draft, scheduled and published.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

/** The values each post must keep: its text, its place, its link preview, its tags and the other key. */
const KV_KEPT_KEYS = ['location_place_id', 'location_name', 'location_category', 'location_area', 'location_locality', 'location_region', 'location_country', 'location_display_mode', 'link_preview_url', 'link_preview_title', 'link_preview_description', 'link_preview_image', 'link_preview_site_name', 'tags', 'imported_from'];

/**
 * Write the three posts for $label in $section as the composer stores them;
 * returns [kind => id]. The post at a place also gets tags, and a front
 * matter key Bonumark does not write.
 */
function kv_seed(string $site, string $label, string $section): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $place = bms_places_list(1)[0] ?? bms_place_save(['name' => 'Corner Café', 'category' => 'coffee', 'area_label' => 'Old Town', 'locality' => 'Tempe', 'region' => 'Arizona', 'country' => 'United States', 'latitude' => '33.4255', 'longitude' => '-111.94', 'default_display_mode' => 'exact']);
        $location = bms_place_snapshot_fields($place, 'exact');
        $label = (string)$arguments['label'];
        $section = (string)$arguments['section'];
        $posts = [
            'place' => ['body' => 'Coffee at the corner, ' . $label . '.', 'fields' => $location + ['tags' => ['Coffee', 'Mornings']]],
            'checkin' => ['body' => '', 'fields' => $location],
            'link' => ['body' => 'Worth reading, ' . $label . '.', 'fields' => [
                'link_preview_url' => 'https://example.com/articles/' . $label,
                'link_preview_title' => 'An article for ' . $label,
                'link_preview_description' => 'What the article says.',
                'link_preview_image' => 'https://example.com/images/' . $label . '.png',
                'link_preview_site_name' => 'Example News',
            ]],
        ];
        $ids = [];
        foreach ($posts as $kind => $post) {
            $slug = $label . '-' . $kind;
            $status = $section === 'drafts' ? 'draft' : $section;
            $scheduledAt = $section === 'scheduled' ? gmdate('Y-m-d H:i:s', time() + 3 * 86400) : '';
            $fields = bms_stream_prepare_metadata_fields([
                'title' => '', 'slug' => $slug, 'status' => $status, 'content_type' => 'stream', 'date' => '2026-03-04',
                'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => '2026-03-04 09:15:00',
                'scheduled_at' => $scheduledAt, 'seo_title' => '', 'robots' => '',
            ] + $post['fields'], $post['body']);
            $fields = array_replace($fields, $post['fields']);
            $page = bms_parse_markdown_string(bms_build_markdown_document($fields, $post['body']));
            if ($section === 'scheduled') {
                bms_schedule_post_page($page, 'scheduled', $slug . '.md', $owner, $scheduledAt);
            } else {
                bms_sync_stream_metadata($page, $section, $slug . '.md', $owner);
            }
            $id = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE post_type = 'stream' AND slug = " . $pdo->quote($slug))->fetchColumn();
            if ($kind === 'place') {
                // A key Bonumark does not write, as an import can keep.
                $statement = $pdo->prepare('SELECT content_front_matter FROM `' . $prefix . 'posts` WHERE id = ?');
                $statement->execute([$id]);
                $frontMatter = json_decode((string)$statement->fetchColumn(), true);
                $frontMatter['imported_from'] = 'Another site';
                $pdo->prepare('UPDATE `' . $prefix . 'posts` SET content_front_matter = ? WHERE id = ?')
                    ->execute([json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
            }
            $ids[$kind] = $id;
        }
        bts_out($ids);
        PHP, ['label' => $label, 'section' => $section]);
}

/** A post as it is stored: its status, its text and the values it must keep. */
function kv_post(string $site, int $id): array
{
    $row = bts_row($site, 'posts', 'id = ' . $id);
    if ($row === []) {
        return ['status' => 'gone'];
    }
    $frontMatter = json_decode((string)($row['content_front_matter'] ?? ''), true);
    $frontMatter = is_array($frontMatter) ? $frontMatter : [];
    $kept = [];
    foreach (KV_KEPT_KEYS as $key) {
        $value = $frontMatter[$key] ?? '';
        if ($key === 'tags') {
            $value = is_array($value) ? array_values($value) : (trim((string)$value) === '' ? [] : [(string)$value]);
        }
        $kept[$key] = $value;
    }
    return ['status' => (string)$row['status'], 'title' => (string)$row['title'], 'slug' => (string)$row['slug'], 'body' => (string)$row['content_body'], 'kept' => $kept];
}

/** The terms the post is filed under: its tags, by name. */
function kv_tags(string $site, int $id): array
{
    return (array)bts_run($site, <<<'PHP'
        $statement = $pdo->prepare('SELECT t.name FROM `' . $prefix . 'post_terms` pt INNER JOIN `' . $prefix . "terms` t ON t.id = pt.term_id WHERE pt.post_id = ? AND t.term_type = 'tag' ORDER BY t.name");
        $statement->execute([(int)$arguments['id']]);
        bts_out($statement->fetchAll(PDO::FETCH_COLUMN));
        PHP, ['id' => $id]);
}

/**
 * Check that each of the posts $after names kept what $before held: its
 * text, its place, its link preview, its tags and the other key, and that
 * none got placeholder text. $after maps each kind to the post's id after
 * the action, which is a new post for a revision restored as a draft.
 */
function kv_check_kept(string $site, string $action, array $before, array $after, string $status): void
{
    foreach ($before as $kind => $was) {
        $now = kv_post($site, (int)$after[$kind]);
        $what = ['place' => 'The post at a place', 'checkin' => 'The check-in with no text', 'link' => 'The post with a link preview'][$kind];
        $lost = [];
        foreach ($was['kept'] as $key => $value) {
            if (($now['kept'][$key] ?? null) !== $value) {
                $lost[] = $key . ' ' . json_encode($value, JSON_UNESCAPED_UNICODE) . ' -> ' . json_encode($now['kept'][$key] ?? null, JSON_UNESCAPED_UNICODE);
            }
        }
        bts_check(($now['status'] ?? '') === $status, $action . ': ' . strtolower($what[0]) . substr($what, 1) . ' is ' . $status . ' (' . ($now['status'] ?? '') . ')');
        bts_check($lost === [], $action . ': ' . $what . ' keeps its place, link preview, tags and other values' . ($lost === [] ? '' : ' (' . implode('; ', $lost) . ')'));
        bts_check(($now['body'] ?? null) === $was['body'] && !str_contains((string)($now['body'] ?? ''), 'Start writing here.'),
            $action . ': ' . $what . ' keeps its text' . ($kind === 'checkin' ? ', none,' : '') . ' with no placeholder (' . json_encode(mb_substr((string)($now['body'] ?? ''), 0, 60), JSON_UNESCAPED_UNICODE) . ')');
        if ($kind === 'place') {
            $tags = kv_tags($site, (int)$after[$kind]);
            bts_check($tags === ['Coffee', 'Mornings'], $action . ': ' . $what . ' is still filed under its tags (' . implode(', ', $tags) . ')');
        }
    }
}

/** The three posts of $ids as they are stored now. */
function kv_before(string $site, array $ids): array
{
    return array_map(static fn(int $id): array => kv_post($site, $id), $ids);
}

/** The notices a screen shows. */
function kv_notice(string $html): string
{
    preg_match_all('#<div class="flash notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Send an Admin form; returns the address it sends the owner to and the notice there. */
function kv_send(string $site, string $path, array $form, array &$cookies): array
{
    $response = bts_request($site, $path, $cookies, $form);
    $location = (string)preg_replace('#^https?://[^/]+#', '', (string)$response['location']);
    if ($response['status'] !== 302 || $location === '') {
        return ['status' => $response['status'], 'location' => $location, 'notice' => ''];
    }
    $next = bts_request($site, $location, $cookies);
    return ['status' => $response['status'], 'location' => $location, 'notice' => kv_notice($next['body'])];
}

$site = bts_site_start(['config' => ['site_name' => 'Kept Values Fixture', 'site_tagline' => 'Actions keep what they do not edit']]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
$owner = bts_login($site);
$token = static fn() => bts_token(bts_request($site, '/admin/content.php', $owner)['body']);

bts_section('Publish keeps a post\'s place, its link preview and its text', static function () use ($site, &$owner, $token): void {
    $ids = kv_seed($site, 'publish-one', 'drafts');
    $before = kv_before($site, $ids);
    foreach ($ids as $kind => $id) {
        $answer = kv_send($site, '/admin/publish.php', ['csrf_token' => $token(), 'post_id' => (string)$id, 'type' => 'draft', 'return' => 'content'], $owner);
        bts_check(str_contains($answer['notice'], 'Published'), 'Publish from Admin -> Content publishes the ' . $kind . ' post (' . $answer['notice'] . ')');
    }
    kv_check_kept($site, 'Publish', $before, $ids, 'published');

    $visitor = [];
    $public = bts_request($site, '/stream/publish-one-checkin/', $visitor);
    bts_check($public['status'] === 200 && str_contains($public['body'], 'Corner Café') && !str_contains($public['body'], 'Start writing here'),
        'The published check-in shows its place, and no placeholder text (HTTP ' . $public['status'] . ')');

    $ids = kv_seed($site, 'publish-bulk', 'drafts');
    $before = kv_before($site, $ids);
    $answer = kv_send($site, '/admin/content.php', ['csrf_token' => $token(), 'bulk_action' => 'publish', 'selected' => array_map(static fn(int $id): string => 'draft|' . $id, array_values($ids))], $owner);
    bts_check(str_contains($answer['notice'], '3 posts published'), 'Bulk Publish publishes the three posts (' . $answer['notice'] . ')');
    kv_check_kept($site, 'Bulk Publish', $before, $ids, 'published');

    $ids = kv_seed($site, 'publish-scheduled', 'scheduled');
    $before = kv_before($site, $ids);
    $pdo = bts_pdo();
    $table = bts_site($site)['prefix'] . 'posts';
    $state = static fn(): array => $pdo->query('SELECT id, status, scheduled_at FROM `' . $table . '` WHERE id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $waiting = $state();
    // "Publish selected drafts" takes drafts only, as the All tab offers it,
    // a draft list opened before the post was scheduled included.
    foreach (['scheduled', 'draft'] as $listedAs) {
        $answer = kv_send($site, '/admin/content.php', ['csrf_token' => $token(), 'bulk_action' => 'publish', 'selected' => array_map(static fn(int $id): string => $listedAs . '|' . $id, array_values($ids))], $owner);
        bts_check(str_contains($answer['notice'], '3 scheduled posts were left as they are.') && str_contains($answer['notice'], 'Publish selected now') && $state() === $waiting,
            'Publish selected drafts leaves scheduled posts listed as ' . $listedAs . ', and says so (' . $answer['notice'] . ')');
    }
    $list = bts_request($site, '/admin/content.php?status=scheduled', $owner)['body'];
    bts_check(str_contains($list, '<option value="publish_now">Publish selected now</option>') && !str_contains($list, 'Publish selected drafts'),
        'The Scheduled tab offers Publish selected now');
    $answer = kv_send($site, '/admin/content.php', ['csrf_token' => $token(), 'bulk_action' => 'publish_now', 'selected' => array_map(static fn(int $id): string => 'scheduled|' . $id, array_values($ids))], $owner);
    bts_check(str_contains($answer['notice'], '3 posts published'), 'Bulk Publish publishes three scheduled posts now (' . $answer['notice'] . ')');
    kv_check_kept($site, 'Bulk Publish of scheduled posts', $before, $ids, 'published');
});

bts_section('Move to Drafts keeps a post\'s place, its link preview and its text', static function () use ($site, &$owner, $token): void {
    $ids = kv_seed($site, 'drafts-list', 'published');
    $before = kv_before($site, $ids);
    foreach ($ids as $kind => $id) {
        $answer = kv_send($site, '/admin/unpublish.php', ['csrf_token' => $token(), 'post_id' => (string)$id], $owner);
        bts_check(str_contains($answer['notice'], 'back to drafts'), 'Move to drafts from Admin -> Content moves the ' . $kind . ' post (' . $answer['notice'] . ')');
    }
    kv_check_kept($site, 'Move to drafts from Admin -> Content', $before, $ids, 'draft');

    $ids = kv_seed($site, 'drafts-editor', 'published');
    $before = kv_before($site, $ids);
    foreach ($ids as $kind => $id) {
        $editor = bts_request($site, '/admin/edit.php?id=' . $id, $owner);
        $form = bts_form_fields($editor['body'], 'id="unpublish-post-action-form"');
        $answer = kv_send($site, '/admin/unpublish.php', $form, $owner);
        bts_check($editor['status'] === 200 && (string)($form['post_id'] ?? '') === (string)$id && str_contains($answer['notice'], 'back to drafts'),
            'The editor\'s Move to Drafts moves the ' . $kind . ' post (' . $answer['notice'] . ')');
    }
    kv_check_kept($site, 'The editor\'s Move to Drafts', $before, $ids, 'draft');

    $ids = kv_seed($site, 'drafts-bulk', 'published');
    $before = kv_before($site, $ids);
    $answer = kv_send($site, '/admin/content.php', ['csrf_token' => $token(), 'bulk_action' => 'unpublish', 'selected' => array_map(static fn(int $id): string => 'published|' . $id, array_values($ids))], $owner);
    bts_check(str_contains($answer['notice'], 'moved to drafts'), 'Bulk Move to drafts moves the three posts (' . $answer['notice'] . ')');
    kv_check_kept($site, 'Bulk Move to drafts', $before, $ids, 'draft');
});

bts_section('Restoring from Trash keeps a post\'s place, its link preview and its text', static function () use ($site, &$owner, $token): void {
    foreach (['published' => 'published', 'drafts' => 'draft'] as $section => $status) {
        $ids = kv_seed($site, 'trash-' . $status, $section);
        $before = kv_before($site, $ids);
        foreach ($ids as $kind => $id) {
            kv_send($site, '/admin/delete.php', ['csrf_token' => $token(), 'type' => $status, 'post_id' => (string)$id], $owner);
            $trashId = (int)(bts_row($site, 'trash', 'post_id = ' . $id)['id'] ?? 0);
            $answer = kv_send($site, '/admin/restore.php', ['csrf_token' => $token(), 'trash_id' => (string)$trashId], $owner);
            bts_check($trashId > 0 && str_contains($answer['notice'], 'Restored'), 'Restore brings the ' . $status . ' ' . $kind . ' post back from Trash (' . $answer['notice'] . ')');
        }
        kv_check_kept($site, 'Restore from Trash (' . $status . ')', $before, $ids, $status);
    }
});

bts_section('Restoring a revision keeps the revision\'s place, its link preview and its text', static function () use ($site, &$owner, $token): void {
    $ids = kv_seed($site, 'revision', 'published');
    $before = kv_before($site, $ids);
    $revisions = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $revisions = [];
        foreach ($arguments['ids'] as $kind => $id) {
            $page = bms_find_database_content_by_id((int)$id, ['published']);
            bms_record_revision_from_page($page, 'published', (string)$page['filename'], $owner);
            $revisions[$kind] = (int)$pdo->query('SELECT MAX(id) FROM `' . $prefix . 'revisions` WHERE post_id = ' . (int)$id)->fetchColumn();
        }
        bts_out($revisions);
        PHP, ['ids' => $ids]);

    $restored = [];
    foreach ($revisions as $kind => $revisionId) {
        $answer = kv_send($site, '/admin/restore-revision.php', ['csrf_token' => $token(), 'revision_id' => (string)$revisionId, 'restore_mode' => 'draft'], $owner);
        $restored[$kind] = preg_match('#/admin/edit\.php\?id=(\d+)#', $answer['location'], $match) === 1 ? (int)$match[1] : 0;
        bts_check($restored[$kind] > 0 && $restored[$kind] !== $ids[$kind] && str_contains($answer['notice'], 'Revision restored as a new draft'),
            'Restore as draft makes a new draft from the ' . $kind . ' post\'s revision (' . $answer['notice'] . ')');
    }
    kv_check_kept($site, 'Restore a revision as a draft', $before, $restored, 'draft');

    foreach ($revisions as $kind => $revisionId) {
        $answer = kv_send($site, '/admin/restore-revision.php', ['csrf_token' => $token(), 'revision_id' => (string)$revisionId, 'restore_mode' => 'current'], $owner);
        bts_check(str_contains($answer['notice'], 'Revision restored over the current published stream post'),
            'Restore over current writes the ' . $kind . ' post\'s revision over the published post (' . $answer['notice'] . ')');
    }
    kv_check_kept($site, 'Restore a revision over the current post', $before, $ids, 'published');
});

bts_section('Quick Edit changes only its own fields', static function () use ($site, &$owner): void {
    foreach (['drafts' => 'draft', 'published' => 'published'] as $section => $status) {
        $ids = kv_seed($site, 'quick-' . $status, $section);
        $before = kv_before($site, $ids);
        foreach ($ids as $kind => $id) {
            $screen = bts_request($site, '/admin/quick-edit.php?id=' . $id, $owner);
            $form = bts_form_fields($screen['body'], 'name="stream_title"');
            $form['stream_title'] = 'Quick edited ' . $kind . ' ' . $status;
            $form['stream_description'] = 'A description written in Quick Edit.';
            $answer = kv_send($site, '/admin/quick-edit.php?id=' . $id, $form, $owner);
            $now = kv_post($site, $id);
            bts_check($screen['status'] === 200 && str_contains($answer['notice'], 'Quick edit saved') && $now['title'] === 'Quick edited ' . $kind . ' ' . $status,
                'Quick Edit saves a new title for the ' . $status . ' ' . $kind . ' post (' . $answer['notice'] . ')');
        }
        kv_check_kept($site, 'Quick Edit (' . $status . ')', $before, $ids, $status);
    }
});

bts_site_stop($site);

bts_section('A reply\'s draft, scheduled and published steps keep its place and its link preview', static function (): void {
    $site = bts_site_start(['config' => ['site_name' => 'Kept Values Reply Fixture', 'site_tagline' => 'Replies', 'activitypub_enabled' => '1']]);
    $results = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        require_once __DIR__ . '/_bonumark_stream/app/activitypub-owner.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        // A post elsewhere, as the cache holds one it fetched: replies are made to it.
        $actorUri = 'https://93.184.216.34/users/elsewhere';
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', 'elsewhere', 'Elsewhere', ?, NULL, ?, '', ?, '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$actorUri, $actorUri . '/inbox', $actorUri . '#main-key', $actorUri]);
        $actorId = (int)$pdo->lastInsertId();
        $place = bms_place_save(['name' => 'Corner Café', 'category' => 'coffee', 'area_label' => 'Old Town', 'locality' => 'Tempe', 'region' => 'Arizona', 'country' => 'United States', 'latitude' => '33.4255', 'longitude' => '-111.94', 'default_display_mode' => 'exact']);
        $location = bms_place_snapshot_fields($place, 'exact');
        $link = ['link_preview_url' => 'https://example.com/articles/reply', 'link_preview_title' => 'An article', 'link_preview_description' => 'What the article says.', 'link_preview_image' => 'https://example.com/images/reply.png', 'link_preview_site_name' => 'Example News'];
        $results = [];
        foreach (['drafts' => 'draft', 'scheduled' => 'scheduled', 'published' => 'published'] as $section => $status) {
            foreach (['place' => ['Coffee at the corner.', $location], 'checkin' => ['', $location], 'link' => ['Worth reading.', $link]] as $kind => [$body, $values]) {
                $slug = 'reply-' . $status . '-' . $kind;
                $objectUri = 'https://93.184.216.34/notes/' . $slug;
                $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_objects` (remote_actor_id, actor_uri, object_uri, object_type, content_html, content_text, content_hash, metadata_json, lifecycle_state, fetched_at, expires_at, created_at, updated_at) VALUES (?, ?, ?, 'Note', '<p>Hello</p>', 'Hello', ?, '{}', 'active', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                    ->execute([$actorId, $actorUri, $objectUri, hash('sha256', 'Hello')]);
                // As the composer saves a reply (admin/quick-post.php).
                $fields = bms_stream_prepare_metadata_fields([
                    'title' => '', 'slug' => $slug, 'status' => $status, 'content_type' => 'stream', 'date' => gmdate('Y-m-d'),
                    'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s'),
                    'scheduled_at' => $status === 'scheduled' ? gmdate('Y-m-d H:i:s', time() + 86400) : '', 'seo_title' => '', 'robots' => '',
                ] + $values, $body);
                $page = bms_parse_markdown_string(bms_build_markdown_document(array_replace($fields, $values), $body));
                $error = '';
                try {
                    $id = bms_activitypub_save_owner_reply_post($page, $section, $slug . '.md', $owner, $objectUri);
                } catch (Throwable $e) {
                    $id = 0;
                    $error = $e->getMessage();
                }
                $row = $pdo->query('SELECT status, content_body, content_front_matter FROM `' . $prefix . 'posts` WHERE id = ' . (int)$id)->fetch();
                $frontMatter = is_array($row) ? (json_decode((string)$row['content_front_matter'], true) ?: []) : [];
                $results[] = ['status' => $status, 'kind' => $kind, 'error' => $error, 'stored_status' => (string)($row['status'] ?? ''), 'body' => is_array($row) ? (string)$row['content_body'] : null,
                    'expected' => $values, 'kept' => array_intersect_key($frontMatter, $values), 'body_was' => $body];
            }
        }
        bts_out($results);
        PHP);
    foreach ($results as $result) {
        $label = 'A reply saved ' . ($result['status'] === 'draft' ? 'as a draft' : $result['status']) . ', the ' . $result['kind'] . ' post';
        bts_check($result['error'] === '' && $result['stored_status'] === $result['status'], $label . ', is stored ' . $result['status'] . ($result['error'] !== '' ? ' (' . $result['error'] . ')' : ''));
        $lost = [];
        foreach ($result['expected'] as $key => $value) {
            if ((string)($result['kept'][$key] ?? '') !== (string)$value) {
                $lost[] = $key;
            }
        }
        bts_check($lost === [], $label . ', keeps its place or its link preview' . ($lost === [] ? '' : ' (lost: ' . implode(', ', $lost) . ')'));
        bts_check(is_string($result['body']) && trim($result['body']) === $result['body_was'], $label . ', keeps its text, with no placeholder (' . json_encode(mb_substr((string)$result['body'], 0, 60), JSON_UNESCAPED_UNICODE) . ')');
    }
    bts_site_stop($site);
});

bts_finish('Content actions keep values test');
