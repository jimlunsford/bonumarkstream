<?php
/**
 * Regression test for Stream Posts published before ActivityPub was enabled
 * (#74).
 *
 * A disposable install starts with ActivityPub off and local fixture
 * followers: two accepted followers share one inbox, a third has its own, and
 * a fourth is still pending. Nothing leaves the machine. Federation work is
 * only recorded and queued in the database; no delivery worker runs.
 *
 * Every step goes through the real Admin screens over loopback HTTP:
 *
 * - Posts published while ActivityPub is off, then edited (full editor and
 *   Quick edit), unpublished, republished, trashed, and restored after it is
 *   turned on, record no Create, Update, or Delete. So do posts moved to
 *   drafts or to Trash before it was turned on and republished or restored
 *   after, and a post published while ActivityPub was paused.
 * - A draft written while ActivityPub was off federates when it is first
 *   published.
 * - The editor marks a never-federated post and offers "Send to Followers as
 *   New Post", which records exactly one Create for each accepted inbox and
 *   no second one when repeated. The post then federates normally.
 * - A post published while ActivityPub is on federates exactly as before:
 *   Create, Update (editor and Quick edit), Delete when unpublished, Create
 *   when republished, Delete when trashed, and Create when restored.
 * - With ActivityPub off, the editor offers no send action and a forged one
 *   records nothing.
 *
 * BMS_PREAP_FEDERATION_TEST_SOURCE optionally selects the application tree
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

$source = (string)getenv('BMS_PREAP_FEDERATION_TEST_SOURCE') ?: dirname(__DIR__);
const PREAP_SEND_LABEL = 'Send to Followers as New Post';
const PREAP_NOTE = 'Not sent to your fediverse followers.';

/** The full editor of the post whose file is $file in the $type list: Admin addresses a post by its id (Work 65F). */
function preap_editor_path(string $type, string $file): string
{
    global $pdo, $prefix;
    $statement = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE markdown_path = ?');
    $statement->execute(['content/' . ($type === 'draft' ? 'drafts' : $type) . '/' . $file]);
    return '/admin/edit.php?id=' . (int)$statement->fetchColumn();
}

/** Change a Stream Post's body through the full Admin editor and save it in place. */
function preap_editor_save(array &$cookies, string $type, string $file, string $body): array
{
    global $site;
    $path = preap_editor_path($type, $file);
    $editor = bts_request($site, $path, $cookies);
    if ($editor['status'] !== 200) {
        throw new RuntimeException('The editor did not open for ' . $file . ' (HTTP ' . $editor['status'] . ').');
    }
    $fields = bts_form_fields($editor['body'], 'name="body_markdown"');
    $fields['body_markdown'] = $body;
    $fields['stream_submit_action'] = 'save';
    return bts_request($site, $path, $cookies, $fields);
}

/** Write a Stream Post with the stream composer, published or as a draft. */
function preap_compose(array &$cookies, string $slug, string $body, string $action = 'publish'): array
{
    global $site;
    $composer = bts_request($site, '/admin/stream-composer.php', $cookies);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    return bts_request($site, '/admin/quick-post.php', $cookies, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => $body, 'stream_submit_action' => $action, 'stream_slug' => $slug]);
}

/** Change a published post's body with Quick edit on the public stream. */
function preap_quick_edit(array &$cookies, string $file, string $body): array
{
    global $site;
    $stream = bts_request($site, '/', $cookies);
    return bts_request($site, '/admin/stream-quick-edit.php', $cookies, ['csrf_token' => bts_token($stream['body']), 'file' => $file, 'body' => $body]);
}

/** A CSRF token from an Admin screen that posts to the content actions. */
function preap_admin_token(array &$cookies): string
{
    global $site;
    return bts_token(bts_request($site, '/admin/content.php', $cookies)['body']);
}

function preap_trash_id(int $postId): int
{
    global $pdo, $prefix;
    return (int)$pdo->query('SELECT id FROM `' . $prefix . 'trash` WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
}

function preap_post(string $slug): array
{
    global $pdo, $prefix;
    // A trashed post's row holds its slug with a mark after it.
    $stmt = $pdo->prepare('SELECT * FROM `' . $prefix . "posts` WHERE slug = ? OR slug LIKE CONCAT(?, '~trash~%') ORDER BY id ASC LIMIT 1");
    $stmt->execute([$slug, $slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

/** True only when the post exists and is stored withheld from federation. */
function preap_withheld(string $slug): bool
{
    $post = preap_post($slug);
    return $post !== [] && (int)($post['federation_withheld'] ?? 0) === 1;
}

/** Publication activity recorded for delivery: never the completed observations. */
function preap_events(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, post_id, event_type, status, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' ORDER BY id ASC");
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

function preap_deliveries(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, delivery_type, event_id, inbox_url, activity_uri FROM `' . $prefix . 'activitypub_deliveries` ORDER BY id ASC');
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

function preap_mark(): array
{
    $events = preap_events();
    $deliveries = preap_deliveries();
    return ['event' => $events === [] ? 0 : (int)end($events)['id'], 'delivery' => $deliveries === [] ? 0 : (int)end($deliveries)['id']];
}

/** @return array{events:list<array<string,mixed>>,deliveries:list<array<string,mixed>>} */
function preap_since(array $mark): array
{
    return [
        'events' => array_values(array_filter(preap_events(), static fn(array $row): bool => (int)$row['id'] > $mark['event'])),
        'deliveries' => array_values(array_filter(preap_deliveries(), static fn(array $row): bool => (int)$row['id'] > $mark['delivery'])),
    ];
}

function preap_nothing_recorded(array $mark, string $label): void
{
    $since = preap_since($mark);
    $types = array_map(static fn(array $row): string => (string)(json_decode((string)$row['payload_json'], true)['type'] ?? $row['event_type']), $since['events']);
    bts_check($since['events'] === [] && $since['deliveries'] === [], $label . ' (' . count($since['events']) . ' publication activities' . ($types !== [] ? ': ' . implode(', ', $types) : '') . ', ' . count($since['deliveries']) . ' deliveries)');
}

/** Exactly one activity of $type for $postId since $mark, queued once to each accepted inbox. */
function preap_one_activity(array $mark, int $postId, string $type, array $accepted, string $label): void
{
    $since = preap_since($mark);
    $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
    $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
    sort($inboxes);
    $types = array_map(static fn(array $row): string => (string)(json_decode((string)$row['payload_json'], true)['type'] ?? $row['event_type']), $since['events']);
    bts_check($postId > 0 && count($since['events']) === 1 && (int)$since['events'][0]['post_id'] === $postId
        && (string)($payload['type'] ?? '') === $type && $inboxes === $accepted,
        $label . ' (' . count($since['events']) . ' publication activities' . ($types !== [] ? ': ' . implode(', ', $types) : '') . ', ' . count($since['deliveries']) . ' deliveries)');
}

function preap_set_setting(string $key, string $value): void
{
    global $pdo, $prefix;
    $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/** The editor's send action form, or '' when the editor does not offer it. */
function preap_send_form(string $html): string
{
    return preg_match('#<form id="send-to-followers-action-form".*?</form>#s', $html, $match) === 1 ? $match[0] : '';
}

try {
    $site = bts_site_start([
        'source' => $source,
        'config' => [
            'site_name' => 'Pre-ActivityPub Fixture',
            // The site starts as most do: ActivityPub off (the harness default).
            'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0',
        ],
    ]);
    $prefix = bts_site($site)['prefix'];
    $root = bts_site($site)['root'];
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
    $before = ['before-edit', 'before-quick', 'before-unpublish', 'before-trash', 'before-drafted', 'before-trashed', 'before-send'];
    bts_check(preap_events() === [] && preap_deliveries() === [], 'The fixture starts with ActivityPub off, three accepted fixture followers, and no federation work');

    // ------------------------------------------------------------------
    bts_section('Posts written while ActivityPub is off', static function () use ($site, &$owner, $before): void {
        foreach ($before as $slug) {
            preap_compose($owner, $slug, 'Published before ActivityPub was turned on: ' . $slug . '.');
        }
        preap_compose($owner, 'draft-before', 'A draft written before ActivityPub was turned on.', 'draft');
        $published = array_filter($before, static fn(string $slug): bool => (preap_post($slug)['status'] ?? '') === 'published');
        bts_check(count($published) === count($before) && (preap_post('draft-before')['status'] ?? '') === 'draft', 'The composer publishes seven posts and saves one draft while ActivityPub is off');

        $token = preap_admin_token($owner);
        bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'before-drafted.md']);
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'before-trashed.md']);
        bts_check((preap_post('before-drafted')['status'] ?? '') === 'draft' && (preap_post('before-trashed')['status'] ?? '') === 'trash', 'Before ActivityPub is turned on, one post moves back to drafts and one to Trash');
        bts_check(preap_events() === [] && preap_deliveries() === [], 'Nothing is recorded for followers while ActivityPub is off');
        $withheld = array_filter($before, 'preap_withheld');
        bts_check(count($withheld) === count($before), 'Every post published while ActivityPub is off is stored withheld from federation (' . count($withheld) . ' of ' . count($before) . ')');
        bts_check(preap_post('draft-before') !== [] && !preap_withheld('draft-before'), 'The draft that was never published is not withheld');

        $editor = bts_request($site, preap_editor_path('published', 'before-edit.md'), $owner);
        bts_check($editor['status'] === 200 && !str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) === '' && !str_contains($editor['body'], PREAP_SEND_LABEL), 'With ActivityPub off, the editor shows no federation note and no send action');
    });

    preap_set_setting('activitypub_enabled', '1');

    bts_section('Never-federated posts after ActivityPub is turned on', static function () use ($site, &$owner, $before): void {
        $editor = bts_request($site, preap_editor_path('published', 'before-edit.md'), $owner);
        bts_check($editor['status'] === 200 && str_contains($editor['body'], PREAP_NOTE) && str_contains($editor['body'], PREAP_SEND_LABEL) && preap_send_form($editor['body']) !== '', 'The editor marks a post published before ActivityPub as not sent to followers and offers ' . PREAP_SEND_LABEL);

        $mark = preap_mark();
        $saved = preap_editor_save($owner, 'published', 'before-edit.md', 'Published before ActivityPub, then edited in the full editor.');
        bts_check($saved['status'] === 302 && str_contains((string)(preap_post('before-edit')['content_body'] ?? ''), 'edited in the full editor'), 'The full editor saves an edit to a post published before ActivityPub');
        preap_nothing_recorded($mark, 'Editing it in the full editor records no Create, Update, or Delete');

        $mark = preap_mark();
        $quick = preap_quick_edit($owner, 'before-quick.md', 'Published before ActivityPub, then quick-edited.');
        bts_check($quick['status'] === 200 && str_contains((string)(preap_post('before-quick')['content_body'] ?? ''), 'quick-edited'), 'Quick edit saves a post published before ActivityPub');
        preap_nothing_recorded($mark, 'Quick edit of it records nothing');

        $token = preap_admin_token($owner);
        $mark = preap_mark();
        bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'before-unpublish.md']);
        bts_check((preap_post('before-unpublish')['status'] ?? '') === 'draft', 'A post published before ActivityPub moves back to drafts');
        preap_nothing_recorded($mark, 'Unpublishing it records no Delete');
        $mark = preap_mark();
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'before-unpublish.md', 'return' => 'content']);
        bts_check((preap_post('before-unpublish')['status'] ?? '') === 'published', 'It republishes');
        preap_nothing_recorded($mark, 'Republishing it records no Create');

        $mark = preap_mark();
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'before-trash.md']);
        bts_check((preap_post('before-trash')['status'] ?? '') === 'trash', 'A post published before ActivityPub moves to Trash');
        preap_nothing_recorded($mark, 'Trashing it records no Delete');
        $mark = preap_mark();
        bts_request($site, '/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => preap_trash_id((int)(preap_post('before-trash')['id'] ?? 0))]);
        bts_check((preap_post('before-trash')['status'] ?? '') === 'published', 'It is restored from Trash, published');
        preap_nothing_recorded($mark, 'Restoring it records no Create');

        $mark = preap_mark();
        bts_request($site, '/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => preap_trash_id((int)(preap_post('before-trashed')['id'] ?? 0))]);
        bts_check((preap_post('before-trashed')['status'] ?? '') === 'published', 'A post trashed before ActivityPub was turned on is restored, published');
        preap_nothing_recorded($mark, 'Restoring it records no Create');

        $mark = preap_mark();
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'before-drafted.md', 'return' => 'content']);
        bts_check((preap_post('before-drafted')['status'] ?? '') === 'published', 'A post moved to drafts before ActivityPub was turned on republishes');
        preap_nothing_recorded($mark, 'Republishing it records no Create');

        $editor = bts_request($site, preap_editor_path('published', 'before-drafted.md'), $owner);
        bts_check(str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) !== '', 'After republishing, the editor still marks it as not sent and offers the send action');
    });

    bts_section('A draft first published after ActivityPub is turned on', static function () use ($site, &$owner, $accepted): void {
        $token = preap_admin_token($owner);
        $mark = preap_mark();
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'draft-before.md', 'return' => 'content']);
        bts_check((preap_post('draft-before')['status'] ?? '') === 'published' && !preap_withheld('draft-before'), 'The draft written while ActivityPub was off publishes');
        preap_one_activity($mark, (int)(preap_post('draft-before')['id'] ?? 0), 'Create', $accepted, 'Its first publication records exactly one Create, queued once to each accepted inbox');
    });

    bts_section('Send to Followers as New Post', static function () use ($site, &$owner, $accepted): void {
        $editor = bts_request($site, preap_editor_path('published', 'before-send.md'), $owner);
        $form = preap_send_form($editor['body']);
        bts_check($form !== '' && str_contains($form, 'send-to-followers.php'), 'The editor offers the send action for a post published before ActivityPub');
        $fields = ['csrf_token' => bts_token($editor['body']), 'file' => 'before-send.md'];

        $mark = preap_mark();
        $sent = bts_request($site, '/admin/send-to-followers.php', $owner, $fields);
        bts_check($sent['status'] === 302 && !preap_withheld('before-send'), 'Sending it as a new post clears its withheld state');
        preap_one_activity($mark, (int)(preap_post('before-send')['id'] ?? 0), 'Create', $accepted, 'Send to Followers as New Post records exactly one Create, queued once to each accepted inbox');

        $after = bts_request($site, preap_editor_path('published', 'before-send.md'), $owner);
        bts_check(str_contains($after['body'], 'is queued for your fediverse followers as a new post') && !str_contains($after['body'], PREAP_NOTE) && preap_send_form($after['body']) === '', 'The editor confirms the send and no longer marks the post or offers the action');

        $mark = preap_mark();
        bts_request($site, '/admin/send-to-followers.php', $owner, $fields);
        preap_nothing_recorded($mark, 'Sending it again records nothing');

        $mark = preap_mark();
        preap_editor_save($owner, 'published', 'before-send.md', 'Sent to followers as new, then edited.');
        preap_one_activity($mark, (int)(preap_post('before-send')['id'] ?? 0), 'Update', $accepted, 'After it was sent, editing it records exactly one Update');

        $mark = preap_mark();
        $forged = bts_request($site, '/admin/send-to-followers.php', $owner, ['csrf_token' => bts_token($editor['body']), 'file' => 'draft-before.md']);
        bts_check($forged['status'] === 302, 'A send request for a post followers already have is answered');
        preap_nothing_recorded($mark, 'Sending a post followers already have records nothing');
    });

    bts_section('A post published while ActivityPub is paused', static function () use (&$owner): void {
        preap_set_setting('activitypub_paused', '1');
        $mark = preap_mark();
        preap_compose($owner, 'while-paused', 'Published while ActivityPub was paused.');
        bts_check((preap_post('while-paused')['status'] ?? '') === 'published', 'The composer publishes while ActivityPub is paused');
        preap_nothing_recorded($mark, 'Nothing is recorded while paused');
        preap_set_setting('activitypub_paused', '0');
        $mark = preap_mark();
        preap_editor_save($owner, 'published', 'while-paused.md', 'Published while paused, edited after resuming.');
        preap_nothing_recorded($mark, 'Editing it after ActivityPub resumes records no Create');
    });

    bts_section('Posts already federated behave as before', static function () use ($site, &$owner, $accepted): void {
        $mark = preap_mark();
        $posted = preap_compose($owner, 'native-live', 'Published while ActivityPub is on.');
        $id = (int)(preap_post('native-live')['id'] ?? 0);
        bts_check($posted['status'] === 302 && (preap_post('native-live')['status'] ?? '') === 'published' && !preap_withheld('native-live'), 'The composer publishes a post while ActivityPub is on');
        preap_one_activity($mark, $id, 'Create', $accepted, 'Publishing it records one Create');

        $editor = bts_request($site, preap_editor_path('published', 'native-live.md'), $owner);
        bts_check(!str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) === '', 'The editor neither marks a federated post nor offers the send action');

        $mark = preap_mark();
        preap_editor_save($owner, 'published', 'native-live.md', 'Published while ActivityPub is on, then edited.');
        preap_one_activity($mark, $id, 'Update', $accepted, 'Editing it records one Update');
        $mark = preap_mark();
        preap_quick_edit($owner, 'native-live.md', 'Published while ActivityPub is on, then quick-edited.');
        preap_one_activity($mark, $id, 'Update', $accepted, 'Quick edit records one Update');

        $token = preap_admin_token($owner);
        $mark = preap_mark();
        bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'native-live.md']);
        preap_one_activity($mark, $id, 'Delete', $accepted, 'Moving it to drafts records one Delete');
        $mark = preap_mark();
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'native-live.md', 'return' => 'content']);
        preap_one_activity($mark, $id, 'Create', $accepted, 'Republishing it records one Create');
        $mark = preap_mark();
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'native-live.md']);
        preap_one_activity($mark, $id, 'Delete', $accepted, 'Trashing it records one Delete');
        $mark = preap_mark();
        bts_request($site, '/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => preap_trash_id($id)]);
        bts_check((preap_post('native-live')['status'] ?? '') === 'published', 'It is restored from Trash, published');
        preap_one_activity($mark, $id, 'Create', $accepted, 'Restoring it records one Create');
    });

    bts_section('ActivityPub turned off again', static function () use ($site, &$owner): void {
        preap_set_setting('activitypub_enabled', '0');
        $editor = bts_request($site, preap_editor_path('published', 'before-edit.md'), $owner);
        bts_check($editor['status'] === 200 && !str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) === '', 'With ActivityPub off, the editor shows no note and no send action');
        $mark = preap_mark();
        bts_request($site, '/admin/send-to-followers.php', $owner, ['csrf_token' => bts_token($editor['body']), 'file' => 'before-edit.md']);
        preap_nothing_recorded($mark, 'A forged send request while ActivityPub is off records nothing');
        bts_check(preap_withheld('before-edit'), 'The post stays withheld');
    });

    $ids = [];
    foreach (['before-edit', 'before-quick', 'before-unpublish', 'before-trash', 'before-drafted', 'before-trashed', 'while-paused'] as $slug) {
        $ids[] = (int)(preap_post($slug)['id'] ?? 0);
    }
    $recorded = array_filter(preap_events(), static fn(array $event): bool => in_array((int)$event['post_id'], $ids, true));
    bts_check($recorded === [], 'No publication activity exists for any post published while ActivityPub was off or paused, except the one sent as new (' . count($recorded) . ' found)');
    // "Nothing recorded" must come from the decision, not from a handler that
    // failed: every publication transition handler ran cleanly.
    $serverLog = (string)@file_get_contents($root . '/http.log');
    bts_check(!str_contains($serverLog, 'publication transition handler') && !str_contains($serverLog, 'PHP Fatal') && !str_contains($serverLog, 'PHP Warning'), 'No publication transition handler failed and no PHP error was logged during the run');
} catch (Throwable $e) {
    bts_check(false, 'The pre-ActivityPub federation test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

bts_finish('Pre-ActivityPub federation test');
