<?php
/**
 * Import federation safety HTTP regression test (#64).
 *
 * A disposable install runs with ActivityPub enabled and local fixture
 * followers: two accepted followers share one inbox, a third has its own, and
 * a fourth is still pending. Nothing leaves the machine. Federation work is
 * only recorded and queued in the database; no delivery worker runs.
 *
 * Every step goes through the real Admin screens over loopback HTTP:
 *
 * - Admin Import of a Bonumark export ZIP and of a Markdown file records no
 *   publication activity and queues no delivery, and marks the Stream Posts
 *   it published withheld. Its drafts and scheduled posts are not withheld.
 * - Editing (full editor and Quick edit), unpublishing, republishing,
 *   trashing, and restoring a post the import published records nothing.
 * - An imported draft the owner publishes later, and an imported scheduled
 *   post that comes due, each record exactly one Create, like native posts.
 * - Admin Import → Markdown Folders queues nothing either.
 * - An import with "Send imported posts to your fediverse followers" records
 *   exactly one Create per published Stream Post, delivered once to each
 *   accepted inbox; its drafts federate when published.
 * - With ActivityPub off, the opt-in is not offered and a forged one is
 *   refused, so turning ActivityPub on later does not federate those posts.
 * - An import in batches keeps the owner's choices for the next batch. An
 *   opt-in in a request made while ActivityPub is off is not kept: once
 *   ActivityPub is on, the next batch offers the opt-in unchecked, and
 *   continuing as shown sends nothing.
 * - A native post created after the imports federates exactly as before, and
 *   editing it records Update.
 *
 * BMS_IMPORT_FEDERATION_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit; never an installed
 * site. Every check is reported, so a run against an older tree shows what
 * it federates.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_IMPORT_FEDERATION_TEST_SOURCE') ?: dirname(__DIR__);

/** Upload one file to Admin → Import and return the preview page. */
function impfed_preview(array &$cookies, string $filename, string $contentType, string $bytes): array
{
    global $site;
    $page = bts_request($site, '/admin/import.php', $cookies);
    bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview'], ['files' => ['import_file' => [$filename, $contentType, $bytes]], 'timeout' => 120]);
    return bts_request($site, '/admin/import.php', $cookies);
}

/** Confirm the staged import with the given options. */
function impfed_confirm(array &$cookies, array $preview, array $options): array
{
    global $site;
    if (preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match) !== 1) {
        throw new RuntimeException('The import preview has no confirmation form.');
    }
    return bts_request($site, '/admin/import.php', $cookies, [
        'csrf_token' => bts_token($preview['body']),
        'import_action' => 'import',
        'preview_token' => html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'),
    ] + $options, ['timeout' => 120]);
}

/** The import confirmation form's federation checkbox, or null when absent. */
function impfed_federate_checkbox(string $html): ?string
{
    return preg_match('/<input[^>]*name="federate"[^>]*>/', $html, $match) === 1 ? $match[0] : null;
}

/** Change a Stream Post's body through the full Admin editor and save it in place. */
function impfed_editor_save(array &$cookies, string $type, string $file, string $body): array
{
    global $site, $pdo, $prefix;
    // Admin addresses the post by its id (Work 65F).
    $statement = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE markdown_path = ?');
    $statement->execute(['content/' . ($type === 'draft' ? 'drafts' : $type) . '/' . $file]);
    $path = '/admin/edit.php?id=' . (int)$statement->fetchColumn();
    $editor = bts_request($site, $path, $cookies);
    if ($editor['status'] !== 200) {
        throw new RuntimeException('The editor did not open for ' . $file . ' (HTTP ' . $editor['status'] . ').');
    }
    $fields = bts_form_fields($editor['body'], 'name="body_markdown"');
    $fields['body_markdown'] = $body;
    $fields['stream_submit_action'] = 'save';
    return bts_request($site, $path, $cookies, $fields);
}

function impfed_post(string $slug): array
{
    global $pdo, $prefix;
    // A trashed post's row holds its slug with a mark after it.
    $stmt = $pdo->prepare('SELECT * FROM `' . $prefix . "posts` WHERE slug = ? OR slug LIKE CONCAT(?, '~trash~%') ORDER BY id ASC LIMIT 1");
    $stmt->execute([$slug, $slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

/** Publication activity recorded for delivery: never the completed observations. */
function impfed_events(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, post_id, event_type, status, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' ORDER BY id ASC");
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

function impfed_deliveries(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, delivery_type, event_id, inbox_url, activity_uri FROM `' . $prefix . 'activitypub_deliveries` ORDER BY id ASC');
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

/** Federation work recorded after a snapshot taken with impfed_mark(). */
function impfed_mark(): array
{
    $events = impfed_events();
    $deliveries = impfed_deliveries();
    return ['event' => $events === [] ? 0 : (int)end($events)['id'], 'delivery' => $deliveries === [] ? 0 : (int)end($deliveries)['id']];
}

/** @return array{events:list<array<string,mixed>>,deliveries:list<array<string,mixed>>} */
function impfed_since(array $mark): array
{
    return [
        'events' => array_values(array_filter(impfed_events(), static fn(array $row): bool => (int)$row['id'] > $mark['event'])),
        'deliveries' => array_values(array_filter(impfed_deliveries(), static fn(array $row): bool => (int)$row['id'] > $mark['delivery'])),
    ];
}

function impfed_nothing_recorded(array $mark, string $label): void
{
    $since = impfed_since($mark);
    bts_check($since['events'] === [] && $since['deliveries'] === [], $label . ' (' . count($since['events']) . ' publication activities, ' . count($since['deliveries']) . ' deliveries)');
}

/** Exactly one Create for $postId since $mark, queued once to each accepted inbox. */
function impfed_one_create(array $mark, int $postId, array $accepted, string $label): void
{
    $since = impfed_since($mark);
    $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
    $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
    sort($inboxes);
    bts_check($postId > 0 && count($since['events']) === 1 && (int)$since['events'][0]['post_id'] === $postId
        && (string)$since['events'][0]['event_type'] === 'published' && (string)($payload['type'] ?? '') === 'Create'
        && $inboxes === $accepted, $label . ' (' . count($since['events']) . ' publication activities, ' . count($since['deliveries']) . ' deliveries)');
}

/** True only when the post exists and is stored withheld from federation. */
function impfed_withheld(string $slug): bool
{
    $post = impfed_post($slug);
    return $post !== [] && (int)($post['federation_withheld'] ?? 0) === 1;
}

function impfed_set_setting(string $key, string $value): void
{
    global $pdo, $prefix;
    $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

try {
    $site = bts_site_start([
        'source' => $source,
        'config' => ['site_name' => 'Import Federation Fixture', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0'],
    ]);
    $prefix = bts_site($site)['prefix'];
    $root = bts_site($site)['root'];
    $base = bts_site($site)['base'];
    bts_run($site, <<<'PHP'
        // Local fixture followers only. No remote host is ever contacted.
        $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, ?, 'fixture', ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $follower = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $fixtures = [
            ['https://alpha.fixture.test/users/ann', 'ann', 'https://alpha.fixture.test/users/ann/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
            ['https://alpha.fixture.test/users/ben', 'ben', 'https://alpha.fixture.test/users/ben/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
            ['https://charlie.fixture.test/users/cy', 'cy', 'https://charlie.fixture.test/users/cy/inbox', null, 'accepted'],
            ['https://delta.fixture.test/users/dee', 'dee', 'https://delta.fixture.test/users/dee/inbox', null, 'pending'],
        ];
        foreach ($fixtures as [$uri, $name, $inbox, $shared, $state]) {
            $document = json_encode(['id' => $uri, 'type' => 'Person', 'inbox' => $inbox] + ($shared !== null ? ['endpoints' => ['sharedInbox' => $shared]] : []), JSON_UNESCAPED_SLASHES);
            $actor->execute([$uri, $name, ucfirst($name), $inbox, $shared, $uri . '#main-key', $uri, $document]);
            $follower->execute([(int)$pdo->lastInsertId(), $uri, $uri . '#follow', $state]);
        }
        bts_out(['followers' => count($fixtures)]);
        PHP);
    $pdo = bts_pdo();
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\nSource: " . $source . "\n");

    $owner = bts_login($site, 'owner');
    $accepted = ['https://alpha.fixture.test/inbox', 'https://charlie.fixture.test/users/cy/inbox'];
    bts_check(impfed_events() === [] && impfed_deliveries() === [], 'The fixture starts with ActivityPub enabled, three accepted fixture followers, and no federation work');

    // ------------------------------------------------------------------
    bts_section('Bonumark export import', static function () use ($site, &$owner): void {
        bts_run($site, <<<'PHP'
            // Content written straight to the database, as another site holds it.
            // Nothing is dispatched, so nothing here is federated.
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, '', ?, '{}', ?, ?, ?, NULL, '2025-03-01', ?, ?, '2025-03-01 09:00:00', '2025-03-01 09:00:00', ?)");
            $future = gmdate('Y-m-d H:i:s', time() + 86400 * 30);
            foreach ([
                ['Exported first', 'export-published-one', 'published', 'stream', 'An older post from the exporting site.', null, '2025-03-01 09:00:00'],
                ['Exported second', 'export-published-two', 'published', 'stream', 'Another older post from the exporting site.', null, '2025-03-02 09:00:00'],
                ['Exported draft', 'export-draft', 'draft', 'stream', 'A draft from the exporting site.', null, null],
                ['Exported scheduled', 'export-scheduled', 'scheduled', 'stream', 'A scheduled post from the exporting site.', $future, null],
                ['Exported page', 'export-page', 'published', 'page', 'A page from the exporting site.', null, '2025-03-01 09:00:00'],
            ] as [$title, $slug, $status, $type, $body, $scheduledAt, $publishedAt]) {
                $section = $type === 'page' ? 'pages/' . ($status === 'published' ? 'published' : 'drafts') : ($status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts'));
                $insert->execute([$owner, $title, $slug, $status, $type, $body, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream', 'content/' . $section . '/' . $slug . '.md', $scheduledAt, hash('sha256', $body), $publishedAt]);
            }
            bts_out(['seeded' => 5]);
            PHP);
        $exportForm = bts_request($site, '/admin/export.php', $owner);
        $export = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($exportForm['body']), 'export_kind' => 'full'], ['timeout' => 120]);
        bts_check($export['status'] === 200 && str_starts_with($export['body'], "PK"), 'A Full Bonumark export downloads from Admin → Export');
        bts_run($site, <<<'PHP'
            $pdo->exec('DELETE FROM `' . $prefix . "post_terms` WHERE post_id IN (SELECT id FROM `" . $prefix . "posts` WHERE slug LIKE 'export-%')");
            $removed = $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE slug LIKE 'export-%'");
            bts_out(['removed' => (int)$removed]);
            PHP);

        $mark = impfed_mark();
        $preview = impfed_preview($owner, 'bonumark-export.zip', 'application/zip', $export['body']);
        $checkbox = impfed_federate_checkbox($preview['body']);
        bts_check($checkbox !== null && !str_contains($checkbox, 'checked'), 'With ActivityPub on, the import offers "Send imported posts to your fediverse followers", unchecked');
        $result = impfed_confirm($owner, $preview, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        bts_check($result['status'] === 302, 'Admin Import accepts the Bonumark export');
        bts_check((impfed_post('export-published-one')['status'] ?? '') === 'published' && (impfed_post('export-published-two')['status'] ?? '') === 'published'
            && (impfed_post('export-draft')['status'] ?? '') === 'draft' && (impfed_post('export-scheduled')['status'] ?? '') === 'scheduled'
            && (impfed_post('export-page')['status'] ?? '') === 'published', 'The export restores published, draft, and scheduled Stream Posts and a published Page');
        impfed_nothing_recorded($mark, 'Importing a Bonumark export queues no publication activity and no delivery');
        bts_check(impfed_withheld('export-published-one') && impfed_withheld('export-published-two'), 'The Stream Posts the import published are stored withheld from federation');
        bts_check(impfed_post('export-draft') !== [] && !impfed_withheld('export-draft') && impfed_post('export-scheduled') !== [] && !impfed_withheld('export-scheduled'), 'The imported draft and scheduled post are not withheld');
    });

    bts_section('Markdown file import', static function () use (&$owner): void {
        $markdown = "---\ntitle: Imported Markdown\nslug: markdown-import\nstatus: published\ndate: 2024-06-01\n---\n\nA post that lived in a Markdown file.\n";
        $mark = impfed_mark();
        $preview = impfed_preview($owner, 'markdown-import.md', 'text/markdown', $markdown);
        $result = impfed_confirm($owner, $preview, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        bts_check($result['status'] === 302 && (impfed_post('markdown-import')['status'] ?? '') === 'published', 'Admin Import publishes the Markdown file');
        impfed_nothing_recorded($mark, 'Importing a Markdown file queues no publication activity and no delivery');
        bts_check(impfed_withheld('markdown-import'), 'The imported Markdown post is stored withheld from federation');
    });

    bts_section('Later changes to imported posts', static function () use ($site, &$owner, $accepted): void {
        $mark = impfed_mark();
        $saved = impfed_editor_save($owner, 'published', 'export-published-one.md', 'An older post, edited after the import.');
        bts_check($saved['status'] === 302 && str_contains((string)(impfed_post('export-published-one')['content_body'] ?? ''), 'edited after the import'), 'The full editor saves an edit to an imported published post');
        impfed_nothing_recorded($mark, 'Editing a never-federated imported post records no Create, Update, or Delete');

        $mark = impfed_mark();
        $stream = bts_request($site, '/', $owner);
        $quick = bts_request($site, '/admin/stream-quick-edit.php', $owner, ['csrf_token' => bts_token($stream['body']), 'file' => 'markdown-import.md', 'body' => 'A Markdown post, quick-edited.']);
        bts_check($quick['status'] === 200 && str_contains((string)(impfed_post('markdown-import')['content_body'] ?? ''), 'quick-edited'), 'Quick edit saves an imported post');
        impfed_nothing_recorded($mark, 'Quick edit of an imported post records nothing');

        $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
        $mark = impfed_mark();
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'export-draft.md', 'return' => 'content']);
        bts_check((impfed_post('export-draft')['status'] ?? '') === 'published', 'An imported draft publishes');
        impfed_one_create($mark, (int)(impfed_post('export-draft')['id'] ?? 0), $accepted, 'Publishing an imported draft records exactly one Create, like a native post');

        $mark = impfed_mark();
        bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'export-published-two.md']);
        bts_check((impfed_post('export-published-two')['status'] ?? '') === 'draft', 'An imported post moves back to drafts');
        impfed_nothing_recorded($mark, 'Unpublishing an imported post records no Delete');
        $mark = impfed_mark();
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'export-published-two.md', 'return' => 'content']);
        bts_check((impfed_post('export-published-two')['status'] ?? '') === 'published', 'The imported post republishes');
        impfed_nothing_recorded($mark, 'Republishing an imported post records no Create');

        $mark = impfed_mark();
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'export-published-one.md']);
        bts_check((impfed_post('export-published-one')['status'] ?? '') === 'trash', 'An imported post moves to Trash');
        impfed_nothing_recorded($mark, 'Trashing an imported post records no Delete');
        $trashId = (int)$GLOBALS['pdo']->query('SELECT id FROM `' . $GLOBALS['prefix'] . "trash` WHERE post_id = " . (int)(impfed_post('export-published-one')['id'] ?? 0) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $mark = impfed_mark();
        bts_request($site, '/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => $trashId]);
        bts_check(in_array((string)(impfed_post('export-published-one')['status'] ?? ''), ['draft', 'published'], true), 'The imported post is restored from Trash');
        impfed_nothing_recorded($mark, 'Restoring an imported post records nothing');

        // Admin → Scheduled Tasks → Run now publishes the post once it is due.
        $GLOBALS['pdo']->prepare('UPDATE `' . $GLOBALS['prefix'] . "posts` SET scheduled_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE slug = 'export-scheduled' AND status = 'scheduled'")->execute();
        $tasks = bts_request($site, '/admin/scheduled-tasks.php', $owner);
        $mark = impfed_mark();
        bts_request($site, '/admin/scheduled-tasks.php', $owner, ['csrf_token' => bts_token($tasks['body']), 'scheduled_tasks_action' => 'run_now']);
        bts_check((impfed_post('export-scheduled')['status'] ?? '') === 'published', 'A scheduled imported post publishes when it comes due');
        impfed_one_create($mark, (int)(impfed_post('export-scheduled')['id'] ?? 0), $accepted, 'A scheduled imported post that comes due records exactly one Create, like a native post');
    });

    bts_section('Markdown Folders import', static function () use ($site, $root, &$owner): void {
        file_put_contents($root . '/_bonumark_stream/content/published/folder-import.md', "---\ntitle: Folder import\nslug: folder-import\nstatus: published\ndate: 2023-01-01\n---\n\nA post from the private Markdown folders.\n");
        $page = bts_request($site, '/admin/import-markdown.php', $owner);
        $checkbox = impfed_federate_checkbox($page['body']);
        bts_check($checkbox !== null && !str_contains($checkbox, 'checked'), 'Markdown Folders offers the same opt-in, unchecked');
        $mark = impfed_mark();
        bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token($page['body']), 'force_import' => '1']);
        bts_check((impfed_post('folder-import')['status'] ?? '') === 'published', 'Markdown Folders imports the published file');
        impfed_nothing_recorded($mark, 'Markdown Folders import queues no publication activity and no delivery');
        bts_check(impfed_withheld('folder-import'), 'The folder-imported post is stored withheld from federation');
    });

    bts_section('Opt-in import', static function () use ($site, &$owner, $accepted): void {
        $json = json_encode(['posts' => [
            ['title' => 'Shared one', 'slug' => 'shared-one', 'body' => 'Imported and shared with followers.', 'status' => 'published', 'date' => '2024-02-01'],
            ['title' => 'Shared two', 'slug' => 'shared-two', 'body' => 'Also imported and shared.', 'status' => 'published', 'date' => '2024-02-02'],
            ['title' => 'Shared draft', 'slug' => 'shared-draft', 'body' => 'An imported draft, shared when published.', 'status' => 'draft', 'date' => '2024-02-03'],
        ]], JSON_UNESCAPED_SLASHES);
        $mark = impfed_mark();
        $preview = impfed_preview($owner, 'shared.json', 'application/json', (string)$json);
        $result = impfed_confirm($owner, $preview, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0', 'federate' => '1']);
        bts_check($result['status'] === 302 && (impfed_post('shared-one')['status'] ?? '') === 'published' && (impfed_post('shared-draft')['status'] ?? '') === 'draft', 'The opt-in import writes two published posts and a draft');
        $since = impfed_since($mark);
        $created = [];
        foreach ($since['events'] as $event) {
            $payload = json_decode((string)$event['payload_json'], true);
            $created[(int)$event['post_id']] = [(string)$event['event_type'], (string)($payload['type'] ?? ''), (string)($payload['object']['url'] ?? '')];
        }
        $expected = [
            (int)(impfed_post('shared-one')['id'] ?? 0) => ['published', 'Create', $GLOBALS['base'] . '/stream/shared-one/'],
            (int)(impfed_post('shared-two')['id'] ?? 0) => ['published', 'Create', $GLOBALS['base'] . '/stream/shared-two/'],
        ];
        ksort($created);
        ksort($expected);
        bts_check(count($since['events']) === 2 && $created === $expected, 'Opting in records exactly one Create per published imported Stream Post, and none for the draft');
        $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
        sort($inboxes);
        $expectedInboxes = array_merge($accepted, $accepted);
        sort($expectedInboxes);
        bts_check($inboxes === $expectedInboxes && count(array_unique(array_map(static fn(array $row): string => $row['event_id'] . ' ' . $row['inbox_url'], $since['deliveries']))) === 4, 'Each Create is queued once to each accepted inbox and never to the pending follower');
        bts_check(!impfed_withheld('shared-one') && !impfed_withheld('shared-draft'), 'Opted-in posts are not withheld');

        // The result counts what was queued, for a step and for the whole import (Work 89).
        $said = static fn(): string => (string)preg_replace('/\s+/', ' ', strip_tags(bts_request($site, '/admin/import.php', $owner)['body']));
        $told = strip_tags(bts_request($site, '/admin/content.php', $owner)['body']);
        bts_check(str_contains($told, ' 2 Stream Post(s) from this import were queued for your fediverse followers.'), 'The result says that two Stream Posts were queued');
        $options = ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0', 'federate' => '1'];
        $mark = impfed_mark();
        impfed_confirm($owner, impfed_preview($owner, 'shared.json', 'application/json', (string)$json), $options);
        bts_check(str_contains($said(), ' No Stream Post from this import was queued for your fediverse followers.') && impfed_since($mark)['deliveries'] === [], 'Imported again, with every item skipped, the result says that none was');
        $third = static fn(string $slug, string $status): array => ['title' => ucfirst($slug), 'slug' => $slug, 'body' => 'Counted, ' . $slug . '.', 'status' => $status, 'date' => '2024-02-04'];
        $counted = (string)json_encode(['posts' => [$third('counted-one', 'published'), $third('counted-draft', 'draft'), $third('counted-two', 'published')]]);
        $mark = impfed_mark();
        impfed_confirm($owner, impfed_preview($owner, 'counted.json', 'application/json', $counted), ['batch_size' => '1'] + $options);
        $page = bts_request($site, '/admin/import.php', $owner);
        bts_check(str_contains($page['body'], ' 1 Stream Post(s) from this step were queued for your fediverse followers.'), 'A step says what it queued');
        bts_request($site, '/admin/import.php', $owner, bts_form_fields($page['body'], 'name="preview_token"'), ['timeout' => 120]);
        $page = bts_request($site, '/admin/import.php', $owner);
        bts_check(str_contains($page['body'], ' No Stream Post from this step was queued for your fediverse followers.'), 'One with a draft alone says that none was');
        bts_request($site, '/admin/import.php', $owner, ['range_start' => '3'] + bts_form_fields($page['body'], 'name="preview_token"'), ['timeout' => 120]);
        $told = strip_tags(bts_request($site, '/admin/content.php', $owner)['body']);
        bts_check(str_contains($told, ' 2 Stream Post(s) from this import were queued for your fediverse followers.') && count(impfed_since($mark)['events']) === 2, 'After the last step, the result counts the whole import');

        $mark = impfed_mark();
        $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'shared-draft.md', 'return' => 'content']);
        $since = impfed_since($mark);
        bts_check(count($since['events']) === 1 && (string)$since['events'][0]['event_type'] === 'published' && count($since['deliveries']) === 2, 'A draft from an opted-in import federates when it is published');
    });

    bts_section('ActivityPub off during an import', static function () use (&$owner): void {
        impfed_set_setting('activitypub_enabled', '0');
        $markdown = "---\ntitle: Quiet import\nslug: quiet-import\nstatus: published\n---\n\nImported while ActivityPub was off.\n";
        $preview = impfed_preview($owner, 'quiet-import.md', 'text/markdown', $markdown);
        bts_check(impfed_federate_checkbox($preview['body']) === null, 'With ActivityPub off, the import does not offer the opt-in');
        $mark = impfed_mark();
        impfed_confirm($owner, $preview, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0', 'federate' => '1']);
        bts_check(impfed_withheld('quiet-import'), 'A forged opt-in while ActivityPub is off is refused: the post is withheld');
        impfed_set_setting('activitypub_enabled', '1');
        impfed_editor_save($owner, 'published', 'quiet-import.md', 'Edited after ActivityPub was turned on.');
        impfed_nothing_recorded($mark, 'Turning ActivityPub on later and editing that post records nothing');
    });

    // Admin Import keeps the owner's choices for the next batch. An opt-in in
    // a request made while ActivityPub is off is not one of them: turning
    // ActivityPub on before the next batch offers the opt-in unchecked.
    bts_section('A batch started while ActivityPub is off', static function () use ($site, &$owner): void {
        impfed_set_setting('activitypub_enabled', '0');
        $json = json_encode(['posts' => [
            ['title' => 'Batched one', 'slug' => 'batched-one', 'body' => 'First of three, imported while ActivityPub was off.', 'status' => 'published', 'date' => '2024-03-01'],
            ['title' => 'Batched two', 'slug' => 'batched-two', 'body' => 'Second of three, imported after ActivityPub was turned on.', 'status' => 'published', 'date' => '2024-03-02'],
            ['title' => 'Batched three', 'slug' => 'batched-three', 'body' => 'Third of three.', 'status' => 'published', 'date' => '2024-03-03'],
        ]], JSON_UNESCAPED_SLASHES);
        $mark = impfed_mark();
        $preview = impfed_preview($owner, 'batched.json', 'application/json', (string)$json);
        bts_check(impfed_federate_checkbox($preview['body']) === null, 'With ActivityPub off, a JSON import does not offer the opt-in');
        $first = impfed_confirm($owner, $preview, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '1', 'federate' => '1']);
        bts_check($first['status'] === 302 && (impfed_post('batched-one')['status'] ?? '') === 'published' && impfed_post('batched-two') === [], 'A first batch of one item, requested with the opt-in, imports item 1 and stops');

        impfed_set_setting('activitypub_enabled', '1');
        $page = bts_request($site, '/admin/import.php', $owner);
        $checkbox = impfed_federate_checkbox($page['body']);
        bts_check(str_contains($page['body'], 'Import Next Batch') && $checkbox !== null && !str_contains($checkbox, 'checked'), 'With ActivityPub on again, the next batch offers the opt-in unchecked');
        $fields = bts_form_fields($page['body'], 'name="preview_token"');
        bts_check(!isset($fields['federate']) && ($fields['range_start'] ?? '') === '2' && ($fields['batch_size'] ?? '') === '1', 'Continuing as shown goes on from item 2 in a batch of one, without the opt-in');
        $next = bts_request($site, '/admin/import.php', $owner, $fields, ['timeout' => 120]);
        $after = bts_request($site, '/admin/import.php', $owner);
        bts_check($next['status'] === 302 && (impfed_post('batched-two')['status'] ?? '') === 'published' && impfed_post('batched-three') === [], 'The next batch imports item 2');
        bts_check(str_contains($after['body'], 'Nothing from this step was sent to your fediverse followers.'), 'The owner is told nothing from that batch was sent to followers');
        impfed_nothing_recorded($mark, 'Neither batch records publication activity or queues a delivery');
        bts_check(impfed_withheld('batched-one') && impfed_withheld('batched-two'), 'Both imported posts are stored withheld from federation');
    });

    bts_section('Native posts after the imports', static function () use ($site, &$owner, $accepted): void {
        $composer = bts_request($site, '/admin/stream-composer.php', $owner);
        $mark = impfed_mark();
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        $posted = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => 'A native post written after the imports.', 'stream_submit_action' => 'publish', 'stream_slug' => 'native-after-import']);
        $native = impfed_post('native-after-import');
        bts_check($posted['status'] === 302 && ($native['status'] ?? '') === 'published' && !impfed_withheld('native-after-import'), 'The composer publishes a native post');
        $since = impfed_since($mark);
        $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
        $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
        sort($inboxes);
        bts_check(count($since['events']) === 1 && (string)($payload['type'] ?? '') === 'Create' && (int)$since['events'][0]['post_id'] === (int)($native['id'] ?? -1) && $inboxes === $accepted, 'A native post federates exactly as before: one Create, queued once to each accepted inbox');

        $mark = impfed_mark();
        impfed_editor_save($owner, 'published', 'native-after-import.md', 'A native post written after the imports, then edited.');
        $since = impfed_since($mark);
        $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
        bts_check(count($since['events']) === 1 && (string)($payload['type'] ?? '') === 'Update' && count($since['deliveries']) === 2, 'Editing the native post records Update, so the editor path is live');
    });

    bts_section('Markdown Folders refresh of a federated post', static function () use ($site, $root, &$owner, $accepted): void {
        // The folder file shares the native post's slug, so the import
        // refreshes that post instead of creating one.
        $write = static function (string $body) use ($root): void {
            file_put_contents($root . '/_bonumark_stream/content/published/native-after-import.md', "---\ntitle: Native after import\nslug: native-after-import\nstatus: published\n---\n\n" . $body . "\n");
        };
        $write('Refreshed from the private folders without the opt-in.');
        $page = bts_request($site, '/admin/import-markdown.php', $owner);
        $mark = impfed_mark();
        bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token($page['body']), 'force_import' => '1']);
        bts_check(str_contains((string)(impfed_post('native-after-import')['content_body'] ?? ''), 'without the opt-in'), 'Markdown Folders refreshes the federated native post');
        impfed_nothing_recorded($mark, 'Without the opt-in, refreshing a post followers already have records no Update');
        bts_check(!impfed_withheld('native-after-import'), 'The refreshed native post is not withheld');

        $write('Refreshed from the private folders with the opt-in.');
        $page = bts_request($site, '/admin/import-markdown.php', $owner);
        $mark = impfed_mark();
        bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token($page['body']), 'force_import' => '1', 'federate' => '1']);
        $said = static fn(): string => (string)preg_replace('/\s+/', ' ', strip_tags(bts_request($site, '/admin/import-markdown.php', $owner)['body']));
        $first = $said();
        $since = impfed_since($mark);
        $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
        $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
        sort($inboxes);
        bts_check(count($since['events']) === 1 && (string)($payload['type'] ?? '') === 'Update' && $inboxes === $accepted, 'With the opt-in, refreshing it records one Update for each accepted inbox');
        bts_check(str_contains($first, ' 1 Stream Post(s) were queued for your fediverse followers.'), 'The result says that one Stream Post was queued');

        // Refreshed without the opt-in, and then again with it: nothing changes the second time, so nothing is queued, and the result says so (Work 88B).
        $write('Refreshed once more without the opt-in.');
        $form = ['csrf_token' => bts_token($page['body']), 'force_import' => '1'];
        bts_request($site, '/admin/import-markdown.php', $owner, $form);
        bts_check(str_contains($said(), ' Nothing was sent to your fediverse followers.'), 'Without the opt-in, the result says that nothing was sent');
        $mark = impfed_mark();
        bts_request($site, '/admin/import-markdown.php', $owner, $form + ['federate' => '1']);
        bts_check(str_contains($said(), ' No Stream Post was queued for your fediverse followers.') && impfed_since($mark)['deliveries'] === [], 'With the opt-in and nothing changed, nothing is queued and the result says so');
    });

    $events = impfed_events();
    $imported = array_filter($events, static function (array $event): bool {
        $post = $GLOBALS['pdo']->query('SELECT slug FROM `' . $GLOBALS['prefix'] . 'posts` WHERE id = ' . (int)$event['post_id'])->fetchColumn();
        return is_string($post) && preg_match('/^(export-published-|markdown-import|folder-import|quiet-import|batched-)/', $post) === 1;
    });
    bts_check($imported === [], 'No publication activity exists for any Stream Post an import published without the opt-in (' . count($imported) . ' found)');
    // "Nothing recorded" must come from the decision, not from a handler that
    // failed: every publication transition handler ran cleanly.
    $serverLog = (string)@file_get_contents($root . '/http.log');
    bts_check(!str_contains($serverLog, 'publication transition handler') && !str_contains($serverLog, 'transition lookup failed'), 'No publication transition handler failed during the run');
} catch (Throwable $e) {
    bts_check(false, 'The import federation test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

bts_finish('Import federation test');
