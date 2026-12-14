<?php
/**
 * ActivityPub's stored activities: runtime test (Work 66C).
 *
 * With ActivityPub on, publishing, editing and unpublishing a Stream Post
 * each store the activity sent to followers: a Create, an Update or a
 * Delete. A post's first Create is served at
 * /activitypub/activities/create/<post>, every other activity at
 * /activitypub/activities/events/<n>, and the object at
 * /activitypub/objects/<post>, or .../generations/<n> once the post was
 * published again after a Delete.
 *
 * A stored activity is served only while its post is published, in the
 * generation the activity belongs to: after Move to Drafts, Trash, a
 * permanent delete, a new publication generation, or a status change that
 * sent no Delete, it answers 410 Gone. Where the object is expected, a
 * Tombstone answers, with 410.
 *
 * An edit withdraws the text it replaced (Work 66D). While the post stays
 * published, its object and every Create and Update stored for its
 * generation serve the post's current text: the object of its latest
 * Update, or, once it was edited while ActivityPub was paused, the post as
 * it renders now. The stored activities themselves are kept as sent.
 *
 * BMS_ACTIVITYPUB_STORED_TEST_SOURCE optionally selects the application tree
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

$source = (string)getenv('BMS_ACTIVITYPUB_STORED_TEST_SOURCE') ?: dirname(__DIR__);

/** GET $path as a remote server does: the status, and the JSON it holds. */
function aps_get(string $site, string $path): array
{
    $jar = [];
    $response = bts_request($site, $path, $jar, null, ['headers' => ['Accept: application/activity+json']]);
    $document = json_decode($response['body'], true);
    return ['status' => $response['status'], 'document' => is_array($document) ? $document : [], 'body' => $response['body']];
}

/** What a GET of $path shows: its status, its type, and whether it holds $text. */
function aps_show(array $response, string $text): string
{
    $document = $response['document'];
    $type = (string)($document['type'] ?? ($document['error'] ?? ''));
    return 'HTTP ' . $response['status'] . ', ' . bts_show($type) . (str_contains($response['body'], $text) ? ', holds ' . bts_show($text) : '');
}

/** The site path of an absolute ActivityPub address. */
function aps_path(string $site, string $uri): string
{
    return str_starts_with($uri, 'https://stream.example/') ? substr($uri, strlen('https://stream.example')) : $uri;
}

/** Each stored activity of the post, oldest first: its type, its path and its generation. */
function aps_events(string $site, int $postId): array
{
    $statement = bts_pdo()->prepare('SELECT activity_uri, publication_generation, payload_json FROM `' . bts_site($site)['prefix'] . "activitypub_publication_events` WHERE post_id = ? AND activity_uri <> '' ORDER BY id ASC");
    $statement->execute([$postId]);
    return array_map(static fn(array $row): array => [
        'type' => (string)(json_decode((string)$row['payload_json'], true)['type'] ?? ''),
        'path' => aps_path($site, (string)$row['activity_uri']),
        'generation' => (int)$row['publication_generation'],
    ], $statement->fetchAll(PDO::FETCH_ASSOC));
}

/** Publish a Stream Post from the composer with ActivityPub on; returns its id. */
function aps_publish(string $site, array &$owner, string $slug, string $body): int
{
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => $body, 'stream_submit_action' => 'publish', 'stream_slug' => $slug]);
    $post = bts_row($site, 'posts', 'slug = ?', [$slug]);
    return ($post['status'] ?? '') === 'published' ? (int)$post['id'] : 0;
}

/** Run an Admin action on the post, as its screens do. */
function aps_action(string $site, int $postId, string $action, array $arguments = []): void
{
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/database-trash.php';
        $row = $pdo->query('SELECT * FROM `' . $prefix . 'posts` WHERE id = ' . (int)$arguments['post'])->fetch(PDO::FETCH_ASSOC);
        $page = bms_database_row_to_content_page($row);
        switch ($arguments['action']) {
            case 'edit':
                bms_update_stream_post_body($page, (string)$arguments['body']);
                break;
            case 'draft':
                bms_unpublish_file('', $page);
                break;
            case 'publish':
                bms_publish_file('', $page);
                break;
            case 'pause':
                bms_set_setting('activitypub_paused', (string)$arguments['paused']);
                break;
            case 'status':
                // A status change that sends no Delete, as one made while
                // ActivityPub was off.
                $pdo->prepare('UPDATE `' . $prefix . 'posts` SET status = ? WHERE id = ?')->execute([(string)$arguments['status'], (int)$arguments['post']]);
                break;
            case 'trash':
                bms_delete_content_file('', '', $page);
                break;
            case 'purge':
                $trash = (int)$pdo->query('SELECT id FROM `' . $prefix . 'trash` WHERE post_id = ' . (int)$arguments['post'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
                bms_delete_trash_item_permanently($trash);
                break;
        }
        bts_out(true);
        PHP, ['post' => $postId, 'action' => $action] + $arguments);
}

// ActivityPub answers only for an HTTPS site address.
$site = bts_site_start(['source' => $source, 'config' => ['base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0']]);
$owner = bts_login($site);

bts_section('A post\'s Create and Updates are served while it is published in the same generation', static function () use ($site, &$owner): void {
    $postId = aps_publish($site, $owner, 'harbor-log', 'First harbor text.');
    bts_expect($postId > 0, 'The composer publishes the post');
    $create = aps_get($site, '/activitypub/activities/create/' . $postId);
    bts_check($create['status'] === 200 && ($create['document']['type'] ?? '') === 'Create' && str_contains($create['body'], 'First harbor text.'), 'Its Create is served with its text (' . aps_show($create, 'First harbor text.') . ')');

    aps_action($site, $postId, 'edit', ['body' => 'Second harbor text.']);
    $events = aps_events($site, $postId);
    bts_check(array_column($events, 'type') === ['Create', 'Update'], 'An edit stores an Update: ' . bts_show(array_column($events, 'type')));
    $update = aps_get($site, $events[1]['path'] ?? '/');
    bts_check($update['status'] === 200 && ($update['document']['type'] ?? '') === 'Update' && str_contains($update['body'], 'Second harbor text.'), 'The Update is served (' . aps_show($update, 'Second harbor text.') . ')');
    $create = aps_get($site, '/activitypub/activities/create/' . $postId);
    bts_check($create['status'] === 200 && str_contains($create['body'], 'Second harbor text.') && !str_contains($create['body'], 'First harbor text.'), 'While the post is published in the same generation, its Create serves the edited text, not the first (' . aps_show($create, 'First harbor text.') . ')');
    $object = aps_get($site, '/activitypub/objects/' . $postId);
    bts_check($object['status'] === 200 && str_contains($object['body'], 'Second harbor text.'), 'The object holds the edited text (' . aps_show($object, 'Second harbor text.') . ')');
});

bts_section('An edit withdraws the text it replaced', static function () use ($site, &$owner): void {
    $postId = aps_publish($site, $owner, 'quay-log', 'First quay text.');
    bts_expect($postId > 0, 'The composer publishes a post');
    aps_action($site, $postId, 'edit', ['body' => 'Second quay text.']);
    aps_action($site, $postId, 'edit', ['body' => 'Third quay text.']);
    $events = aps_events($site, $postId);
    bts_check(array_column($events, 'type') === ['Create', 'Update', 'Update'], 'Two edits store two Updates: ' . bts_show(array_column($events, 'type')));
    $served = [
        '/activitypub/activities/create/' . $postId => 'The Create',
        ($events[1]['path'] ?? '/') => 'The first Update',
        ($events[2]['path'] ?? '/') => 'The second Update',
        '/activitypub/objects/' . $postId => 'The object',
    ];
    foreach ($served as $path => $what) {
        $response = aps_get($site, $path);
        $old = array_values(array_filter(['First quay text.', 'Second quay text.'], static fn(string $text): bool => str_contains($response['body'], $text)));
        bts_check($response['status'] === 200 && str_contains($response['body'], 'Third quay text.') && $old === [], $what . ' serves the current text and none it replaced (' . aps_show($response, 'Third quay text.') . ($old === [] ? '' : ', still holds ' . bts_show($old)) . ')');
    }
    $create = aps_get($site, '/activitypub/activities/create/' . $postId);
    bts_check(($create['document']['id'] ?? '') === 'https://stream.example/activitypub/activities/create/' . $postId && ($create['document']['type'] ?? '') === 'Create' && ($create['document']['object']['id'] ?? '') === 'https://stream.example/activitypub/objects/' . $postId,
        'The Create keeps its id, its type and its object\'s id: ' . bts_show([$create['document']['id'] ?? null, $create['document']['type'] ?? null, $create['document']['object']['id'] ?? null]));
    $first = (string)bts_pdo()->query('SELECT payload_json FROM `' . bts_site($site)['prefix'] . 'activitypub_publication_events` WHERE post_id = ' . $postId . ' ORDER BY id ASC LIMIT 1')->fetchColumn();
    bts_check(str_contains($first, 'First quay text.'), 'The stored Create is kept as it was sent');

    // An edit while ActivityPub is paused stores no Update.
    aps_action($site, $postId, 'pause', ['paused' => '1']);
    aps_action($site, $postId, 'edit', ['body' => 'Fourth quay text.']);
    aps_action($site, $postId, 'pause', ['paused' => '0']);
    bts_check(count(aps_events($site, $postId)) === 3, 'An edit while ActivityPub is paused stores no Update (' . count(aps_events($site, $postId)) . ' stored)');
    foreach ($served as $path => $what) {
        $response = aps_get($site, $path);
        bts_check($response['status'] === 200 && str_contains($response['body'], 'Fourth quay text.') && !str_contains($response['body'], 'Third quay text.'), $what . ' serves the text edited while ActivityPub was paused (' . aps_show($response, 'Fourth quay text.') . ')');
    }
});

bts_section('Move to Drafts: every stored activity of the post is gone', static function () use ($site): void {
    $postId = (int)(bts_row($site, 'posts', 'slug = ?', ['harbor-log'])['id'] ?? 0);
    aps_action($site, $postId, 'draft');
    $events = aps_events($site, $postId);
    bts_check(array_column($events, 'type') === ['Create', 'Update', 'Delete'], 'Move to Drafts stores a Delete: ' . bts_show(array_column($events, 'type')));
    foreach (['/activitypub/activities/create/' . $postId => 'Its Create', ($events[1]['path'] ?? '/') => 'Its Update', ($events[2]['path'] ?? '/') => 'Its Delete'] as $path => $what) {
        $response = aps_get($site, $path);
        bts_check($response['status'] === 410 && !str_contains($response['body'], 'harbor text'), $what . ' answers 410 Gone, without its text (' . aps_show($response, 'harbor text') . ')');
    }
    $object = aps_get($site, '/activitypub/objects/' . $postId);
    bts_check($object['status'] === 410 && ($object['document']['type'] ?? '') === 'Tombstone' && !str_contains($object['body'], 'harbor text'), 'The object is a Tombstone (' . aps_show($object, 'harbor text') . ')');
});

bts_section('Published again: only the new generation is served', static function () use ($site): void {
    $postId = (int)(bts_row($site, 'posts', 'slug = ?', ['harbor-log'])['id'] ?? 0);
    aps_action($site, $postId, 'edit', ['body' => 'Third harbor text.']);
    aps_action($site, $postId, 'publish');
    $events = aps_events($site, $postId);
    $newest = end($events) ?: [];
    bts_check(($newest['type'] ?? '') === 'Create' && ($newest['generation'] ?? 0) === 2, 'Publishing again stores a Create of generation 2: ' . bts_show($newest));
    $created = aps_get($site, (string)($newest['path'] ?? '/'));
    bts_check($created['status'] === 200 && str_contains($created['body'], 'Third harbor text.'), 'The new Create is served (' . aps_show($created, 'Third harbor text.') . ')');
    foreach (['/activitypub/activities/create/' . $postId => 'The first generation\'s Create', ($events[1]['path'] ?? '/') => 'The first generation\'s Update'] as $path => $what) {
        $response = aps_get($site, $path);
        bts_check($response['status'] === 410 && !str_contains($response['body'], 'harbor text'), $what . ' stays gone (' . aps_show($response, 'harbor text') . ')');
    }
    $object = aps_get($site, '/activitypub/objects/' . $postId . '/generations/2');
    bts_check($object['status'] === 200 && str_contains($object['body'], 'Third harbor text.'), 'The new generation\'s object is served (' . aps_show($object, 'Third harbor text.') . ')');
    bts_check(aps_get($site, '/activitypub/objects/' . $postId)['status'] === 410, 'The first generation\'s object stays a Tombstone');

    // No longer published, with no Delete sent, as when ActivityPub was off.
    aps_action($site, $postId, 'status', ['status' => 'draft']);
    $created = aps_get($site, (string)($newest['path'] ?? '/'));
    bts_check($created['status'] === 410 && !str_contains($created['body'], 'harbor text'), 'Once the post is not published, though no Delete was sent, its Create answers 410 Gone (' . aps_show($created, 'harbor text') . ')');
    $object = aps_get($site, '/activitypub/objects/' . $postId . '/generations/2');
    bts_check($object['status'] === 410 && ($object['document']['type'] ?? '') === 'Tombstone' && !str_contains($object['body'], 'harbor text'), 'and its object is a Tombstone (' . aps_show($object, 'harbor text') . ')');
    aps_action($site, $postId, 'status', ['status' => 'published']);
    bts_check(aps_get($site, (string)($newest['path'] ?? '/'))['status'] === 200 && aps_get($site, '/activitypub/objects/' . $postId . '/generations/2')['status'] === 200, 'Published again in the same generation, both are served again');
});

bts_section('Trash and a permanent delete: the stored activities are gone', static function () use ($site, &$owner): void {
    $postId = aps_publish($site, $owner, 'tide-log', 'Tide text to delete.');
    bts_expect($postId > 0, 'The composer publishes a second post');
    bts_check(aps_get($site, '/activitypub/activities/create/' . $postId)['status'] === 200, 'Its Create is served');
    aps_action($site, $postId, 'trash');
    $create = aps_get($site, '/activitypub/activities/create/' . $postId);
    bts_check($create['status'] === 410 && !str_contains($create['body'], 'Tide text'), 'In Trash, its Create answers 410 Gone (' . aps_show($create, 'Tide text') . ')');
    aps_action($site, $postId, 'purge');
    bts_check(bts_row($site, 'posts', 'id = ?', [$postId]) === [], 'The post is deleted permanently');
    $create = aps_get($site, '/activitypub/activities/create/' . $postId);
    bts_check($create['status'] === 410 && !str_contains($create['body'], 'Tide text'), 'Deleted permanently, its Create answers 410 Gone (' . aps_show($create, 'Tide text') . ')');
    foreach (aps_events($site, $postId) as $event) {
        $response = aps_get($site, $event['path']);
        bts_check($response['status'] === 410 && !str_contains($response['body'], 'Tide text'), 'Its stored ' . $event['type'] . ' answers 410 Gone (' . aps_show($response, 'Tide text') . ')');
    }
});

bts_finish('ActivityPub stored activities test');
