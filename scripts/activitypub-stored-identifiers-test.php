<?php
/**
 * ActivityPub identifiers stored by earlier versions: database regression
 * test (Work 69).
 *
 * Every identifier the inbox keeps is at most 500 bytes. Earlier versions
 * kept any identifier its column holds, 500 characters, so a row stored
 * before may hold one of up to 2,000 bytes. Such a row keeps working as
 * stored: where the site reads an identifier back from its own tables, it
 * takes up to 500 characters, with the same check of its form. Such an
 * actor is not fetched again: the site uses its row as stored.
 *
 * The actors here are stored as an earlier version stored them, each with
 * an id of 505 bytes in 265 characters, and so are their notes. Covers:
 * - deliveries: a post goes out once to the shared inbox such an actor
 *   shares with another follower, and the actor is not fetched;
 * - the Following page: its notes, a note's conversation, and liking and
 *   boosting a note there, and undoing either;
 * - liking, boosting and replying to its note, and undoing a like or a
 *   boost: each is sent to its inbox, and a reply is attached to the note;
 * - unfollowing it, and removing it as a follower: a post queued before
 *   still goes out, and a later one leaves it out;
 * - blocking it by name and by domain, and marking it deleted;
 * - a post's likes and boosts list it;
 * - its new activities are still refused, and so is a signature naming a
 *   key id past 500 bytes that an earlier version stored; nothing new past
 *   500 bytes is stored, and the actor is never fetched.
 *
 * BMS_ACTIVITYPUB_STORED_IDENTIFIERS_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apstored_ci_* and bms_t* tables
 * are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/activitypub-inbox.php';
bts_require_database();

$source = (string)getenv('BMS_ACTIVITYPUB_STORED_IDENTIFIERS_TEST_SOURCE') ?: dirname(__DIR__);

/**
 * An actor id of 505 bytes in 265 characters on $host, as the review of
 * Work 69 used: 120 characters of three bytes each, sent as they are.
 */
function asi_long_id(string $host): string
{
    return 'https://' . $host . '/users/' . str_repeat('漢', 120) . str_repeat('a', 117);
}

/**
 * Insert $row into the site's $table, as an earlier version stored it;
 * returns its id. Each value past 500 bytes is noted as stored before.
 */
function asi_insert(string $table, array $row): int
{
    foreach ($row as $value) {
        if (is_string($value) && strlen($value) > 500) {
            $GLOBALS['asi_stored_before'][$value] = true;
        }
    }
    $columns = array_keys($row);
    $sql = 'INSERT INTO ' . bms_table($table) . ' (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_map(static fn(string $column): string => ':' . $column, $columns)) . ')';
    bms_db()->prepare($sql)->execute($row);
    return (int)bms_db()->lastInsertId();
}

/** A UTC time $seconds from now, as the site stores it. */
function asi_time(int $seconds): string
{
    return gmdate('Y-m-d H:i:s', time() + $seconds);
}

/**
 * A remote actor's row, as an earlier version stored it, last fetched two
 * hours ago, so its cache has expired. Returns its id.
 */
function asi_actor(string $actorUri, string $publicKey, array $columns = []): int
{
    return asi_insert('activitypub_remote_actors', $columns + [
        'actor_uri' => $actorUri, 'actor_type' => 'Person', 'preferred_username' => 'stored', 'display_name' => 'Stored before',
        'inbox_url' => apx_inbox($actorUri), 'shared_inbox_url' => null, 'public_key_id' => $actorUri . '#main-key',
        'public_key_pem' => $publicKey, 'key_owner_uri' => $actorUri, 'document_json' => '{}',
        'fetched_at' => asi_time(-7200), 'expires_at' => asi_time(-3600), 'created_at' => asi_time(-86400), 'updated_at' => asi_time(-7200),
    ]);
}

/** $actorUri as an accepted follower. Returns the follower's id. */
function asi_follower(int $actorId, string $actorUri): int
{
    return asi_insert('activitypub_followers', [
        'remote_actor_id' => $actorId, 'actor_uri' => $actorUri,
        'follow_activity_uri' => 'https://' . parse_url($actorUri, PHP_URL_HOST) . '/follows/' . substr(hash('sha256', $actorUri), 0, 12),
        'follow_receipt_id' => 1, 'state' => 'accepted', 'response_activity_uri' => null,
        'followed_at' => asi_time(-86400), 'moderated_at' => asi_time(-86400), 'created_at' => asi_time(-86400), 'updated_at' => asi_time(-86400),
    ]);
}

/** The owner following $actorUri, accepted, with the Follow the site sent. Returns the Following id. */
function asi_following(int $actorId, string $actorUri): int
{
    $followUri = bms_activitypub_owner_activity_url('follow');
    $followingId = asi_insert('activitypub_following', [
        'remote_actor_id' => $actorId, 'actor_uri' => $actorUri, 'follow_activity_uri' => $followUri, 'response_activity_uri' => null,
        'state' => 'accepted', 'state_changed_at' => asi_time(-86400), 'removed_at' => null, 'last_error' => null,
        'created_at' => asi_time(-86400), 'updated_at' => asi_time(-86400),
    ]);
    asi_insert('activitypub_follow_log', [
        'following_id' => $followingId, 'remote_actor_id' => $actorId, 'actor_uri' => $actorUri, 'activity_uri' => $followUri,
        'activity_type' => 'Follow', 'object_activity_uri' => null, 'response_activity_uri' => null, 'state' => 'delivered',
        'payload_json' => (string)json_encode(bms_activitypub_owner_action_document('Follow', $followUri, $actorUri, $actorUri), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'created_at' => asi_time(-86400), 'updated_at' => asi_time(-86400),
    ]);
    return $followingId;
}

/** A note of $actorUri's in the site's cache, fetched two hours ago. Returns its id. */
function asi_note(int $actorId, string $actorUri, string $objectUri, string $text): int
{
    return asi_insert('activitypub_remote_objects', [
        'remote_actor_id' => $actorId, 'actor_uri' => $actorUri, 'object_uri' => $objectUri, 'object_type' => 'Note',
        'source_activity_uri' => null, 'last_activity_uri' => null, 'content_html' => '<p>' . $text . '</p>', 'content_text' => $text,
        'content_hash' => hash('sha256', '<p>' . $text . '</p>'), 'human_url' => null, 'metadata_json' => '{}', 'lifecycle_state' => 'active',
        'remote_published_at' => asi_time(-10800), 'remote_updated_at' => null, 'fetched_at' => asi_time(-7200), 'expires_at' => asi_time(-6300),
        'deleted_at' => null, 'created_at' => asi_time(-10800), 'updated_at' => asi_time(-7200),
    ]);
}

/** The owner's active like or boost of $objectUri, with the activity the site sent. Returns its id. */
function asi_owner_interaction(string $type, int $actorId, string $actorUri, string $objectUri): int
{
    $activityUri = bms_activitypub_owner_activity_url(strtolower($type));
    $interactionId = asi_insert('activitypub_owner_interactions', [
        'semantic_key' => bms_activitypub_owner_interaction_key($type, $objectUri), 'interaction_type' => $type,
        'remote_actor_id' => $actorId, 'actor_uri' => $actorUri, 'target_object_uri' => $objectUri, 'current_activity_uri' => $activityUri,
        'state' => 'active', 'activated_at' => asi_time(-3600), 'undone_at' => null, 'last_error' => null,
        'created_at' => asi_time(-3600), 'updated_at' => asi_time(-3600),
    ]);
    asi_insert('activitypub_owner_action_log', [
        'owner_interaction_id' => $interactionId, 'remote_actor_id' => $actorId, 'actor_uri' => $actorUri, 'target_object_uri' => $objectUri,
        'activity_uri' => $activityUri, 'activity_type' => $type, 'object_activity_uri' => null,
        'payload_json' => (string)json_encode(bms_activitypub_owner_action_document($type, $activityUri, $actorUri, $objectUri, '', $type === 'Announce'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'state' => 'delivered', 'created_at' => asi_time(-3600), 'updated_at' => asi_time(-3600),
    ]);
    return $interactionId;
}

/** A published Stream Post, saved as Admin saves it. Returns its id. */
function asi_publish(string $slug, string $body, string $replyTo = ''): int
{
    $page = bms_parse_markdown_string(bms_build_markdown_document([
        'title' => $slug, 'slug' => $slug, 'status' => 'published', 'content_type' => 'stream',
        'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [],
        'stream_created_at' => gmdate('Y-m-d H:i:s'),
    ], $body));
    if ($replyTo !== '') {
        return bms_activitypub_save_owner_reply_post($page, 'published', $slug . '.md', 1, $replyTo);
    }
    return bms_upsert_database_content(bms_database_content_page_for_status($page, 'published', 'stream'), 'published', $slug . '.md', 1);
}

/** The deliveries queued for $postId's posts: inbox, status, recipients and last error. */
function asi_post_deliveries(int $postId): array
{
    $stmt = bms_db()->prepare("SELECT d.inbox_url, d.status, d.recipient_actor_ids_json, d.last_error FROM " . bms_table('activitypub_deliveries') . ' d INNER JOIN ' . bms_table('activitypub_publication_events') . " e ON e.id = d.event_id WHERE d.delivery_type = 'publication' AND e.post_id = :post_id ORDER BY d.id ASC");
    $stmt->execute(['post_id' => $postId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** One value of the site's $table: $column of the first row matching $where. */
function asi_value(string $table, string $column, string $where, array $parameters = []): mixed
{
    $stmt = bms_db()->prepare('SELECT ' . $column . ' FROM ' . bms_table($table) . ' WHERE ' . $where . ' LIMIT 1');
    $stmt->execute($parameters);
    return $stmt->fetchColumn();
}

/** How many of the site's $table rows match $where. */
function asi_count(string $table, string $where = '1 = 1', array $parameters = []): int
{
    $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table($table) . ' WHERE ' . $where);
    $stmt->execute($parameters);
    return (int)$stmt->fetchColumn();
}

/**
 * Every value longer than 500 bytes in a text column of the site's
 * ActivityPub tables, other than the stored JSON, keyed by table and column,
 * with how often each value is there.
 *
 * @return array<string,array<string,int>>
 */
function asi_long_values(): array
{
    $found = [];
    $prefix = bms_table_prefix();
    $columns = bms_db()->prepare("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE :tables AND DATA_TYPE IN ('varchar', 'char', 'text')");
    $columns->execute(['tables' => str_replace('_', '\\_', $prefix) . 'activitypub\\_%']);
    foreach ($columns->fetchAll(PDO::FETCH_NUM) ?: [] as [$table, $column]) {
        $rows = bms_db()->query('SELECT `' . $column . '` FROM `' . $table . '` WHERE OCTET_LENGTH(`' . $column . '`) > 500');
        foreach ($rows ? ($rows->fetchAll(PDO::FETCH_COLUMN) ?: []) : [] as $value) {
            $key = substr((string)$table, strlen($prefix)) . '.' . $column;
            $found[$key][(string)$value] = ($found[$key][(string)$value] ?? 0) + 1;
        }
    }
    ksort($found);
    return $found;
}

// ------------------------------------------------------------ The install

$root = apx_install($source, 'apstored');
require_once $root . '/_bonumark_stream/app/following.php';
require_once $root . '/_bonumark_stream/app/database-content-save.php';
$keys = apx_key_pair();
$documents = [];
$fetches = [];
$fetcher = static function (string $url) use (&$documents, &$fetches): array {
    $fetches[] = $url;
    if (isset($documents[$url])) {
        return ['document' => $documents[$url], 'url' => $url];
    }
    throw new BmsActivityPubSecurityException('The remote document was not available.', 404);
};
$resolver = static fn(string $host): array => ['93.184.216.34'];
$posted = [];
$transport = static function (array $target, array $options) use (&$posted): array {
    $body = json_decode((string)($options['body'] ?? ''), true);
    $posted[] = ['url' => (string)($target['url'] ?? ''), 'body' => is_array($body) ? $body : []];
    return ['status' => 202, 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
};
$now = time();
$send = static fn(array $activity, string $address): array => apx_receive(apx_request($activity, (string)$activity['actor'], $keys['private'], $now, $address), $fetcher, $resolver, $now);
$deliver = static function () use ($transport, $resolver, $fetcher): void {
    for ($run = 0; $run < 5; $run++) {
        $result = bms_activitypub_run_publication_deliveries(20, $transport, $resolver, $fetcher);
        if ((int)($result['count'] ?? 0) < 1) {
            return;
        }
    }
};

$shared = 'https://93.184.216.34/inbox';
$long = asi_long_id('93.184.216.34');
$neighbour = 'https://93.184.216.34/users/neighbour';
$longNote = $long . '/statuses/1';
$longNoteTwo = $long . '/statuses/2';
$documents[$neighbour] = apx_actor_document($neighbour, $keys['public']) + ['endpoints' => ['sharedInbox' => $shared]];
// The long actor's profile, as its server still serves it; the site must
// not fetch it.
$documents[$long] = apx_actor_document($long, $keys['public']) + ['endpoints' => ['sharedInbox' => $shared]];
foreach ([$longNote => 'A note stored before.', $longNoteTwo => 'Another note stored before.'] as $noteUri => $text) {
    $documents[$noteUri] = ['id' => $noteUri, 'type' => 'Note', 'attributedTo' => $long, 'content' => '<p>' . $text . '</p>', 'to' => ['https://www.w3.org/ns/activitystreams#Public']];
}
$ids = [];
$storedBefore = [];

bts_section('An actor and its notes stored as an earlier version stored them', static function () use (&$ids, &$storedBefore, $keys, $long, $neighbour, $longNote, $longNoteTwo, $shared): void {
    bts_check(strlen($long) === 505 && bms_text_length($long) === 265, 'The actor id has 505 bytes in 265 characters');
    $ids['long'] = asi_actor($long, $keys['public'], ['shared_inbox_url' => $shared]);
    $ids['neighbour'] = asi_actor($neighbour, $keys['public'], ['shared_inbox_url' => $shared]);
    $ids['long_follower'] = asi_follower($ids['long'], $long);
    $ids['neighbour_follower'] = asi_follower($ids['neighbour'], $neighbour);
    $ids['following'] = asi_following($ids['long'], $long);
    asi_note($ids['long'], $long, $longNote, 'A note stored before.');
    asi_note($ids['long'], $long, $longNoteTwo, 'Another note stored before.');
    $ids['like_two'] = asi_owner_interaction('Like', $ids['long'], $long, $longNoteTwo);
    $ids['boost_two'] = asi_owner_interaction('Announce', $ids['long'], $long, $longNoteTwo);
    bts_check((string)asi_value('activitypub_remote_actors', 'actor_uri', 'id = :id', ['id' => $ids['long']]) === $long, 'The database keeps the id whole');
    $storedBefore = asi_long_values();
    bts_check(isset($storedBefore['activitypub_remote_actors.actor_uri'][$long], $storedBefore['activitypub_remote_objects.object_uri'][$longNote]), 'Its rows hold identifiers past 500 bytes');
});

bts_section('Deliveries through the shared inbox', static function () use (&$posted, &$fetches, &$ids, $deliver, $shared, $long, $neighbour, $fetcher, $resolver): void {
    $posted = [];
    $fetches = [];
    $ids['post_one'] = asi_publish('stored-identifiers-one', 'A post for every follower.');
    $deliver();
    $deliveries = asi_post_deliveries($ids['post_one']);
    $toShared = array_values(array_filter($posted, static fn(array $post): bool => $post['url'] === $shared));
    bts_check(count($toShared) === 1, 'The post goes out once to the shared inbox the two followers share (' . count($toShared) . ' sent)');
    bts_check(count($deliveries) === 1 && (string)$deliveries[0]['status'] === 'delivered', 'Its delivery is delivered' . (count($deliveries) === 1 ? ' (' . $deliveries[0]['status'] . ($deliveries[0]['last_error'] !== null ? ': ' . $deliveries[0]['last_error'] : '') . ')' : ''));
    $recipients = count($deliveries) === 1 ? json_decode((string)$deliveries[0]['recipient_actor_ids_json'], true) : [];
    sort($recipients);
    bts_check($recipients === [$ids['long'], $ids['neighbour']], 'It names both followers as its recipients');
    bts_check(!in_array($long, $fetches, true), 'The actor stored with the long id is not fetched');
    bts_check($fetches === [], 'Nor is the other follower, though its hour in the cache is over: a delivery goes to the stored inbox (' . bts_show($fetches) . ')');
    bms_db()->exec('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET fetched_at = fetched_at - INTERVAL 2 DAY');
    bms_activitypub_refresh_due_profiles(5, $fetcher, $resolver);
    bts_check($fetches === [$neighbour], 'Once they are days old, the scheduled tasks fetch the other follower\'s profile again, and never the long id\'s (' . count($fetches) . ' fetched)');
});

bts_section('The Following page', static function () use ($long, $longNote): void {
    $timeline = bms_activitypub_following_presentation_rows(bms_activitypub_remote_inbox_rows(200));
    bts_check(in_array('A note stored before.', array_column($timeline, 'content_text'), true), 'The timeline shows its note');
    try {
        $conversation = bms_activitypub_following_conversation($longNote);
    } catch (Throwable $e) {
        $conversation = ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
    bts_check(isset($conversation[0]) && array_column($conversation, 'content_text') === ['A note stored before.'], 'The note\'s conversation shows it' . (isset($conversation['error']) ? ' (' . $conversation['error'] . ')' : ''));
    $redirect = bms_activitypub_following_redirect_url($longNote);
    bts_check(str_contains($redirect, 'following/conversation/?object=' . rawurlencode($longNote)), 'An action on the conversation returns to it');
    try {
        $unknown = bms_activitypub_following_conversation(asi_long_id('93.184.216.34') . '/statuses/unknown');
    } catch (Throwable $e) {
        $unknown = [];
    }
    bts_check($unknown === [], 'A long id the site has not stored has no conversation');
});

bts_section('Liking and boosting its note', static function () use (&$ids, &$fetches, $fetcher, $resolver, $transport, $shared, $long, $longNote): void {
    $fetches = [];
    foreach (['Like', 'Announce'] as $type) {
        try {
            $result = bms_activitypub_owner_interact($type, $longNote, $fetcher, $resolver);
            $interaction = is_array($result['interaction'] ?? null) ? $result['interaction'] : [];
            $error = '';
        } catch (Throwable $e) {
            $interaction = [];
            $error = $e->getMessage();
        }
        bts_check((string)($interaction['state'] ?? '') === 'active' && (string)($interaction['target_object_uri'] ?? '') === $longNote,
            'The owner\'s ' . $type . ' of the note is stored' . ($error !== '' ? ' (' . $error . ')' : ''));
        $ids[strtolower($type) . '_one'] = (int)($interaction['id'] ?? 0);
        $delivery = bms_db()->prepare("SELECT inbox_url, payload_json FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'owner_activity' AND activity_uri = :activity_uri LIMIT 1");
        $delivery->execute(['activity_uri' => (string)($interaction['current_activity_uri'] ?? '')]);
        $row = $delivery->fetch(PDO::FETCH_ASSOC) ?: [];
        $payload = json_decode((string)($row['payload_json'] ?? ''), true);
        bts_check((string)($row['inbox_url'] ?? '') === $shared && (string)($payload['object'] ?? '') === $longNote && in_array($long, array_merge((array)($payload['to'] ?? []), (array)($payload['cc'] ?? [])), true),
            'The ' . $type . ' is queued for the actor\'s inbox, naming the note and the actor');
    }
    bts_check(!in_array($long, $fetches, true) && !in_array($longNote, $fetches, true), 'Neither the note nor its actor is fetched');
});

bts_section('Undoing a like and a boost of its note', static function () use (&$ids, &$fetches, $fetcher, $resolver, $shared, $long, $longNoteTwo): void {
    $fetches = [];
    foreach (['Like' => 'like_two', 'Announce' => 'boost_two'] as $type => $key) {
        try {
            bms_activitypub_following_validate_undo($ids[$key], $type, $longNoteTwo);
            $result = bms_activitypub_owner_undo_interaction($ids[$key], $fetcher, $resolver);
            $error = '';
        } catch (Throwable $e) {
            $result = [];
            $error = $e->getMessage();
        }
        bts_check((string)asi_value('activitypub_owner_interactions', 'state', 'id = :id', ['id' => $ids[$key]]) === 'undone', 'The ' . $type . ' is undone' . ($error !== '' ? ' (' . $error . ')' : ''));
        $delivery = bms_db()->prepare("SELECT inbox_url, payload_json FROM " . bms_table('activitypub_deliveries') . " WHERE id = :id");
        $delivery->execute(['id' => (int)($result['delivery_id'] ?? 0)]);
        $row = $delivery->fetch(PDO::FETCH_ASSOC) ?: [];
        $payload = json_decode((string)($row['payload_json'] ?? ''), true);
        bts_check((string)($row['inbox_url'] ?? '') === $shared && (string)($payload['type'] ?? '') === 'Undo' && (string)($payload['object']['object'] ?? '') === $longNoteTwo,
            'Its Undo is queued for the actor\'s inbox, quoting the ' . $type);
    }
    bts_check(!in_array($long, $fetches, true), 'The actor is not fetched');
});

bts_section('Replying to its note', static function () use (&$ids, &$posted, $deliver, $shared, $long, $longNote): void {
    $posted = [];
    try {
        $ids['reply'] = asi_publish('stored-identifiers-reply', 'A reply to a note stored before.', $longNote);
        $error = '';
    } catch (Throwable $e) {
        $ids['reply'] = 0;
        $error = $e->getMessage();
    }
    $target = $ids['reply'] > 0 ? bms_activitypub_reply_target_for_post($ids['reply']) : null;
    bts_check(is_array($target) && (string)$target['in_reply_to_uri'] === $longNote && (string)$target['actor_uri'] === $long,
        'The reply is attached to the note and its actor' . ($error !== '' ? ' (' . $error . ')' : ''));
    $deliver();
    $sent = array_values(array_filter($posted, static fn(array $post): bool => $post['url'] === $shared && (string)($post['body']['object']['inReplyTo'] ?? '') === $longNote));
    bts_check(count($sent) === 1, 'The reply goes out to the actor\'s inbox, in reply to the note');
});

bts_section('A post\'s likes and boosts', static function () use (&$ids, $long): void {
    $generation = bms_activitypub_current_local_generation_for_post($ids['post_one']);
    $objectUri = (string)($generation['object_uri'] ?? '');
    asi_insert('activitypub_remote_interactions', [
        'semantic_key' => hash('sha256', 'like' . "\n" . $long . "\n" . $objectUri), 'interaction_type' => 'Like', 'remote_actor_id' => $ids['long'], 'actor_uri' => $long,
        'target_post_id' => $ids['post_one'], 'target_publication_generation' => (int)($generation['publication_generation'] ?? 1), 'target_object_uri' => $objectUri,
        'current_activity_uri' => 'https://93.184.216.34/likes/1', 'state' => 'active', 'activity_at' => asi_time(-60), 'undone_at' => null,
        'created_at' => asi_time(-60), 'updated_at' => asi_time(-60),
    ]);
    $reactions = bms_activitypub_post_reaction_presentation(bms_activitypub_post_reaction_rows($ids['post_one'], (int)($generation['publication_generation'] ?? 1)));
    bts_check(count($reactions['likes'] ?? []) === 1, 'The post lists the actor among its likes');
});

bts_section('Its new activities are still refused', static function () use (&$ids, &$fetches, $send, $keys, &$documents): void {
    $fetches = [];
    // An actor stored as the first one was, on its own host, so that what
    // an earlier version did with its activities leaves the others as
    // they are.
    $long = asi_long_id('93.184.216.40');
    $longNote = $long . '/statuses/1';
    $longId = asi_actor($long, $keys['public']);
    $documents[$long] = apx_actor_document($long, $keys['public']);
    // A key id an earlier version stored past 500 bytes, for an actor whose
    // own id is short and whose cache is fresh.
    $keyed = 'https://93.184.216.34/users/keyed';
    $longKeyId = $keyed . '#' . str_repeat('鍵', 170);
    asi_actor($keyed, $keys['public'], ['public_key_id' => $longKeyId, 'fetched_at' => asi_time(-60), 'expires_at' => asi_time(3540)]);
    $receipts = asi_count('activitypub_inbox_receipts');
    $before = asi_long_values();
    $postUri = 'https://example.test/activitypub/objects/' . $ids['post_one'];
    $activities = [
        'Follow' => ['type' => 'Follow', 'object' => bms_activitypub_actor_url()],
        'Like' => ['type' => 'Like', 'object' => $postUri],
        'Undo' => ['type' => 'Undo', 'object' => ['id' => 'https://93.184.216.40/activities/stored-2', 'type' => 'Like', 'actor' => $long, 'object' => $postUri]],
        'Create' => ['type' => 'Create', 'object' => ['id' => $longNote . '/replies/1', 'type' => 'Note', 'attributedTo' => $long, 'inReplyTo' => $postUri, 'content' => 'A new reply.', 'to' => ['https://www.w3.org/ns/activitystreams#Public']]],
        'Delete' => ['type' => 'Delete', 'object' => $long],
    ];
    $number = 0;
    foreach ($activities as $type => $activity) {
        $number++;
        $result = $send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => 'https://93.184.216.40/activities/stored-' . $number, 'actor' => $long] + $activity, '198.51.100.' . $number);
        bts_check($result['status'] === 400, 'Its ' . $type . ' is refused with 400 (' . $result['status'] . ': ' . $result['result'] . ')');
    }
    bts_check((string)asi_value('activitypub_remote_actors', 'lifecycle_state', 'id = :id', ['id' => $longId]) === 'active', 'It is not marked deleted by its refused Delete');

    // A signature naming the stored key id past 500 bytes is refused too,
    // so no receipt keeps it.
    $request = apx_request(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $keyed . '/flags/1', 'type' => 'Flag', 'actor' => $keyed, 'object' => bms_activitypub_actor_url()], $keyed, $keys['private'], time(), '198.51.100.20');
    $request['headers']['signature'] = str_replace('keyId="' . $keyed . '#main-key"', 'keyId="' . $longKeyId . '"', (string)$request['headers']['signature']);
    $result = apx_receive($request, static fn(string $url): array => throw new RuntimeException('Nothing is fetched.'), static fn(string $host): array => ['93.184.216.34'], time());
    bts_check(strlen($longKeyId) > 500 && $result['status'] === 400, 'A signature naming a stored key id past 500 bytes is refused with 400 (' . $result['status'] . ': ' . $result['result'] . ')');

    // A new actor with a long id, and a known actor whose profile now lists
    // an inbox past 500 bytes: refused, and nothing about them is stored.
    $newLong = asi_long_id('93.184.216.37');
    $documents[$newLong] = apx_actor_document($newLong, $keys['public']);
    $result = $send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => 'https://93.184.216.37/activities/new', 'type' => 'Follow', 'actor' => $newLong, 'object' => bms_activitypub_actor_url()], '198.51.100.21');
    bts_check($result['status'] === 400 && asi_count('activitypub_remote_actors', 'actor_uri = :uri', ['uri' => $newLong]) === 0, 'A new actor with a 505-byte id is refused with 400 and not stored');
    $changed = 'https://93.184.216.34/users/changed';
    $changedId = asi_actor($changed, $keys['public']);
    $documents[$changed] = apx_actor_document($changed, $keys['public']);
    $documents[$changed]['inbox'] = asi_long_id('93.184.216.34') . '/inbox';
    $result = $send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $changed . '/follows/1', 'type' => 'Follow', 'actor' => $changed, 'object' => bms_activitypub_actor_url()], '198.51.100.22');
    bts_check($result['status'] === 400 && (string)asi_value('activitypub_remote_actors', 'inbox_url', 'id = :id', ['id' => $changedId]) === apx_inbox($changed),
        'A known actor whose profile now lists a 516-byte inbox is refused with 400, and its stored inbox stays');

    bts_check(asi_count('activitypub_inbox_receipts') === $receipts, 'No receipt is stored for any of them');
    bts_check(asi_long_values() === $before, 'Nothing new past 500 bytes is stored');
    bts_check(!in_array($long, $fetches, true) && !in_array($newLong, $fetches, true), 'Neither long id is fetched');
    $documents[$changed] = apx_actor_document($changed, $keys['public']);
});

bts_section('Removing it as a follower', static function () use (&$ids, &$posted, $deliver, $shared): void {
    // A post queued while it follows, then the follower removed: the post
    // still goes to every recipient it was queued for, as before.
    $posted = [];
    $ids['post_two'] = asi_publish('stored-identifiers-two', 'A post queued before the follower was removed.');
    try {
        bms_activitypub_moderate_follower($ids['long_follower'], 'remove');
        $error = '';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    bts_check((string)asi_value('activitypub_followers', 'state', 'id = :id', ['id' => $ids['long_follower']]) === 'removed', 'The follower is removed' . ($error !== '' ? ' (' . $error . ')' : ''));
    $deliver();
    $two = asi_post_deliveries($ids['post_two']);
    bts_check(count($two) === 1 && (string)$two[0]['status'] === 'delivered', 'The post queued before goes out' . (count($two) === 1 ? ' (' . $two[0]['status'] . ($two[0]['last_error'] !== null ? ': ' . $two[0]['last_error'] : '') . ')' : ''));
    $ids['post_three'] = asi_publish('stored-identifiers-three', 'A post after the follower was removed.');
    $deliver();
    $three = asi_post_deliveries($ids['post_three']);
    bts_check(count($three) === 1 && (string)$three[0]['status'] === 'delivered' && json_decode((string)$three[0]['recipient_actor_ids_json'], true) === [$ids['neighbour']],
        'A later post goes to the shared inbox for the other follower only');
});

bts_section('Unfollowing it', static function () use (&$ids, &$fetches, $fetcher, $resolver, $shared, $long): void {
    $fetches = [];
    try {
        $result = bms_activitypub_unfollow_remote_actor($ids['following'], $fetcher, $resolver);
        $error = '';
    } catch (Throwable $e) {
        $result = [];
        $error = $e->getMessage();
    }
    bts_check((string)asi_value('activitypub_following', 'state', 'id = :id', ['id' => $ids['following']]) === 'removed', 'The Following is removed' . ($error !== '' ? ' (' . $error . ')' : ''));
    $delivery = bms_db()->prepare('SELECT inbox_url, payload_json FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = :id');
    $delivery->execute(['id' => (int)($result['delivery_id'] ?? 0)]);
    $row = $delivery->fetch(PDO::FETCH_ASSOC) ?: [];
    $payload = json_decode((string)($row['payload_json'] ?? ''), true);
    bts_check((string)($row['inbox_url'] ?? '') === $shared && (string)($payload['type'] ?? '') === 'Undo' && (string)($payload['object']['object'] ?? '') === $long,
        'Its Undo of the Follow is queued for the actor\'s inbox');
    bts_check(!in_array($long, $fetches, true), 'The actor is not fetched');
});

bts_section('Blocking by name and by domain', static function () use (&$ids, $keys, $long): void {
    try {
        bms_activitypub_block_actor($long, 'Blocked in a test.');
        $error = '';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    bts_check(asi_count('activitypub_blocks', "block_type = 'actor' AND block_value = :value", ['value' => $long]) === 1 && bms_activitypub_actor_is_blocked($long),
        'Blocking it by name stores the block' . ($error !== '' ? ' (' . $error . ')' : ''));
    bts_check(asi_count('activitypub_remote_objects', "actor_uri = :uri AND lifecycle_state = 'active'", ['uri' => $long]) === 0, 'Its notes are blocked');
    $unknown = asi_long_id('93.184.216.38');
    try {
        bms_activitypub_block_actor($unknown);
        $status = 0;
    } catch (BmsActivityPubSecurityException $e) {
        $status = $e->httpStatus();
    }
    bts_check($status === 400 && asi_count('activitypub_blocks', 'block_value = :value', ['value' => $unknown]) === 0, 'A long id the site has not stored is refused with 400 and not blocked');
    // The database compares ids without regard to letter case: a block by
    // an id in other letter case keeps the stored spelling, never a new one.
    $cased = asi_long_id('93.184.216.41');
    asi_actor($cased, $keys['public']);
    $variant = str_replace('a', 'A', $cased);
    try {
        bms_activitypub_block_actor($variant);
        $error = '';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    bts_check($error === '' && asi_count('activitypub_blocks', "block_type = 'actor' AND CAST(block_value AS BINARY) = CAST(:value AS BINARY)", ['value' => $variant]) === 0
        && asi_count('activitypub_blocks', "block_type = 'actor' AND CAST(block_value AS BINARY) = CAST(:value AS BINARY)", ['value' => $cased]) === 1,
        'An actor blocked by its id in other letter case is blocked as stored, with no new spelling' . ($error !== '' ? ' (' . $error . ')' : ''));
    $longHost = 'https://' . str_repeat('漢', 170) . '.example/users/someone';
    foreach (['on an ordinary host' => asi_long_id('93.184.216.42'), 'whose host alone is past 500 bytes' => $longHost] as $label => $unknownId) {
        try {
            $domain = bms_activitypub_block_domain_for_actor($unknownId);
            $status = 0;
        } catch (BmsActivityPubSecurityException $e) {
            $domain = '';
            $status = $e->httpStatus();
        }
        bts_check($status === 400 && $domain === '' && asi_count('activitypub_blocks', "block_type = 'domain' AND block_value = :value", ['value' => (string)bms_activitypub_actor_domain($unknownId)]) === 0,
            'A long id the site has not stored, ' . $label . ', blocks no domain (' . $status . ')');
    }

    $other = asi_long_id('93.184.216.35');
    $otherId = asi_actor($other, $keys['public']);
    $otherFollower = asi_follower($otherId, $other);
    try {
        $domain = bms_activitypub_block_domain_for_actor($other, 'Blocked in a test.');
        $error = '';
    } catch (Throwable $e) {
        $domain = '';
        $error = $e->getMessage();
    }
    bts_check($domain === '93.184.216.35' && asi_count('activitypub_blocks', "block_type = 'domain' AND block_value = '93.184.216.35'") === 1,
        'Blocking its domain stores the block' . ($error !== '' ? ' (' . $error . ')' : ''));
    bts_check((string)asi_value('activitypub_followers', 'state', 'id = :id', ['id' => $otherFollower]) === 'blocked', 'Its follower on that domain is blocked');
    $ids['other'] = $otherId;
});

bts_section('Marking it deleted', static function () use (&$ids, $keys): void {
    $gone = asi_long_id('93.184.216.36');
    $goneId = asi_actor($gone, $keys['public']);
    $goneFollower = asi_follower($goneId, $gone);
    $goneFollowing = asi_following($goneId, $gone);
    asi_note($goneId, $gone, $gone . '/statuses/1', 'A note of an actor that is gone.');
    try {
        $changed = bms_activitypub_mark_remote_actor_deleted($gone, 'The actor is gone.', 410);
        $error = '';
    } catch (Throwable $e) {
        $changed = false;
        $error = $e->getMessage();
    }
    bts_check($changed && (string)asi_value('activitypub_remote_actors', 'lifecycle_state', 'id = :id', ['id' => $goneId]) === 'deleted', 'It is marked deleted' . ($error !== '' ? ' (' . $error . ')' : ''));
    bts_check((string)asi_value('activitypub_followers', 'state', 'id = :id', ['id' => $goneFollower]) === 'removed'
        && (string)asi_value('activitypub_following', 'state', 'id = :id', ['id' => $goneFollowing]) === 'removed'
        && asi_count('activitypub_remote_objects', "actor_uri = :uri AND lifecycle_state = 'deleted'", ['uri' => $gone]) === 1,
        'Its follower and Following are removed and its note is deleted');
    $unknown = asi_long_id('93.184.216.39');
    try {
        $marked = bms_activitypub_mark_remote_actor_deleted($unknown, 'Unknown.');
    } catch (Throwable $e) {
        $marked = false;
    }
    bts_check(!$marked && asi_count('activitypub_remote_actors', 'actor_uri = :uri', ['uri' => $unknown]) === 0, 'A long id the site has not stored marks nothing and stores nothing');
});

bts_section('Nothing new past 500 bytes', static function (): void {
    // Every value past 500 bytes in the ActivityPub tables is one this test
    // stored as an earlier version stored it, whatever the site did since:
    // the owner's actions may copy such an identifier, but nothing else.
    $new = [];
    foreach (asi_long_values() as $column => $values) {
        foreach (array_keys($values) as $value) {
            if (!isset($GLOBALS['asi_stored_before'][$value])) {
                $new[] = $column;
            }
        }
    }
    bts_check($new === [], 'Every identifier past 500 bytes was stored before' . ($new === [] ? '' : ' (new in ' . implode(', ', array_unique($new)) . ')'));
    $keyIds = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE OCTET_LENGTH(key_id) > 500')->fetchColumn()
        + (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_signature_replays') . ' WHERE OCTET_LENGTH(key_id) > 500')->fetchColumn();
    bts_check($keyIds === 0, 'No receipt or replay record keeps a key id past 500 bytes');
});

// ------------------------------------------------------ Over HTTP, signed in

bts_section('The Following page and Admin → ActivityPub, signed in', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0']]);
    $long = asi_long_id('93.184.216.34');
    $note = $long . '/statuses/1';
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/activitypub-inbox.php';
        $long = $arguments['long'];
        $note = $arguments['note'];
        $insert = static function (string $table, array $row) use ($pdo, $prefix): int {
            $columns = array_keys($row);
            $pdo->prepare('INSERT INTO `' . $prefix . $table . '` (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')->execute(array_values($row));
            return (int)$pdo->lastInsertId();
        };
        // Fetched a minute ago and still fresh, so no version fetches it:
        // the disposable site reaches no other server.
        $old = gmdate('Y-m-d H:i:s', time() - 7200);
        $recent = gmdate('Y-m-d H:i:s', time() - 60);
        $fresh = gmdate('Y-m-d H:i:s', time() + 600);
        $actorId = $insert('activitypub_remote_actors', ['actor_uri' => $long, 'actor_type' => 'Person', 'preferred_username' => 'stored', 'display_name' => 'Stored before',
            'inbox_url' => 'https://93.184.216.34/inboxes/stored', 'shared_inbox_url' => 'https://93.184.216.34/inbox', 'public_key_id' => $long . '#main-key',
            'public_key_pem' => 'fixture', 'key_owner_uri' => $long, 'document_json' => '{}', 'fetched_at' => $recent, 'expires_at' => $fresh, 'created_at' => $old, 'updated_at' => $recent]);
        $followUri = bms_activitypub_owner_activity_url('follow');
        $followingId = $insert('activitypub_following', ['remote_actor_id' => $actorId, 'actor_uri' => $long, 'follow_activity_uri' => $followUri, 'state' => 'accepted', 'created_at' => $old, 'updated_at' => $old]);
        $insert('activitypub_follow_log', ['following_id' => $followingId, 'remote_actor_id' => $actorId, 'actor_uri' => $long, 'activity_uri' => $followUri, 'activity_type' => 'Follow', 'state' => 'delivered',
            'payload_json' => json_encode(bms_activitypub_owner_action_document('Follow', $followUri, $long, $long), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'created_at' => $old, 'updated_at' => $old]);
        $insert('activitypub_remote_objects', ['remote_actor_id' => $actorId, 'actor_uri' => $long, 'object_uri' => $note, 'object_type' => 'Note', 'content_html' => '<p>A note stored before.</p>',
            'content_text' => 'A note stored before.', 'content_hash' => hash('sha256', 'note'), 'metadata_json' => '{}', 'lifecycle_state' => 'active', 'remote_published_at' => $old,
            'fetched_at' => $recent, 'expires_at' => $fresh, 'created_at' => $old, 'updated_at' => $recent]);
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $postId = $insert('posts', ['author_id' => $owner, 'title' => 'Replied post', 'slug' => 'replied-post', 'status' => 'published', 'post_type' => 'stream', 'description' => '',
            'content_body' => 'A post with a reply.', 'content_front_matter' => '{}', 'category' => 'Stream', 'category_slug' => 'stream', 'markdown_path' => 'content/published/replied-post.md',
            'date_published' => gmdate('Y-m-d'), 'content_hash' => hash('sha256', 'post'), 'created_at' => $old, 'updated_at' => $old, 'published_at' => $old]);
        $insert('activitypub_remote_replies', ['remote_actor_id' => $actorId, 'actor_uri' => $long, 'remote_object_uri' => $long . '/statuses/2', 'create_activity_uri' => $long . '/statuses/2/activity',
            'last_activity_uri' => $long . '/statuses/2/activity', 'created_receipt_id' => 1, 'last_receipt_id' => 1, 'target_post_id' => $postId, 'target_publication_generation' => 1,
            'target_object_uri' => 'https://stream.example/activitypub/objects/' . $postId, 'in_reply_to_uri' => 'https://stream.example/activitypub/objects/' . $postId,
            'content_html' => '<p>A reply stored before.</p>', 'content_text' => 'A reply stored before.', 'content_hash' => hash('sha256', 'reply'), 'moderation_state' => 'pending',
            'lifecycle_state' => 'active', 'remote_published_at' => $old, 'created_at' => $old, 'updated_at' => $old]);
        bts_out(['following' => $followingId]);
        PHP, ['long' => $long, 'note' => $note]);

    $owner = bts_login($site);
    $timeline = bts_request($site, '/following/', $owner);
    bts_check($timeline['status'] === 200 && str_contains($timeline['body'], 'A note stored before.'), 'The Following page shows the note');
    $conversationPath = '/following/conversation/?object=' . rawurlencode($note);
    $conversation = bts_request($site, $conversationPath, $owner);
    bts_check($conversation['status'] === 200 && str_contains($conversation['body'], 'A note stored before.'), 'The note\'s conversation opens (HTTP ' . $conversation['status'] . ')');

    // The page's forms carry a note's id as it is stored.
    $token = bts_token($timeline['body']);
    $like = bts_form_fields($conversation['body'], 'name="following_action" value="like"');
    bts_check((string)($like['object_uri'] ?? '') === $note, 'The page\'s form carries the note\'s id');
    $response = bts_request($site, $conversationPath, $owner, $like);
    $liked = bts_row($site, 'activitypub_owner_interactions', "interaction_type = 'Like' AND target_object_uri = ?", [$note]);
    bts_check((string)($liked['state'] ?? '') === 'active', 'A like posted to its conversation with the stored id stores the like');
    bts_check($response['status'] === 302 && str_contains($response['location'], 'following/conversation/?object='), 'The page returns to the conversation');
    bts_request($site, '/following/', $owner, ['csrf_token' => $token, 'following_action' => 'unlike', 'object_uri' => $note, 'interaction_id' => (string)(int)($liked['id'] ?? 0)]);
    $undone = bts_row($site, 'activitypub_owner_interactions', "interaction_type = 'Like' AND target_object_uri = ?", [$note]);
    bts_check((string)($undone['state'] ?? '') === 'undone', 'An undo posted to the Following page undoes the like');

    $admin = bts_request($site, '/admin/activitypub.php', $owner);
    $block = bts_form_fields($admin['body'], 'value="block_reply_actor"');
    bts_check((string)($block['actor_uri'] ?? '') === $long, 'Admin → ActivityPub offers to block the reply\'s actor');
    bts_request($site, '/admin/activitypub.php', $owner, $block);
    $blocked = bts_row($site, 'activitypub_blocks', "block_type = 'actor' AND block_value = ?", [$long]);
    bts_check($blocked !== [], 'Blocking the actor from Admin → ActivityPub stores the block');
    // An id that isn't valid UTF-8, which no form of the site holds (Work 93).
    $said = [];
    bts_request($site, '/admin/activitypub.php', $owner);
    foreach (['block_reply_actor', 'block_reply_domain', 'follow_actor'] as $action) {
        // Past 500 bytes too, where one that an earlier version stored is taken.
        foreach (['', str_repeat('/öö', 100)] as $end) {
            bts_request($site, '/admin/activitypub.php', $owner, ['activitypub_action' => $action, 'actor_uri' => "https://93.184.216.34/users/K\xe4the" . $end] + $block);
            preg_match('#<div class="flash notice[^"]*"[^>]*>.*?<p>(.*?)</p>#s', bts_request($site, '/admin/activitypub.php', $owner)['body'], $notice);
            $said[] = html_entity_decode($notice[1] ?? '');
        }
    }
    bts_check(array_values(array_unique($said)) === ['The ActivityPub identifier is not valid UTF-8.'] && (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'activitypub_blocks`')->fetchColumn() === 1,
        'An id that is not valid UTF-8 is refused with that reason, and nothing is stored (' . implode(' | ', array_unique($said)) . ')');
    bts_site_stop($site);
});

bts_finish('ActivityPub identifiers stored by earlier versions test');
