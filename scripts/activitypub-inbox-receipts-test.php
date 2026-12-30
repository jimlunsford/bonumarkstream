<?php
/**
 * ActivityPub inbox receipts: database regression test (Work 69).
 *
 * With ActivityPub on, the inbox keeps a receipt of every activity it
 * takes. This test sends signed activities to a disposable install, in
 * process. The actor fetcher and the DNS resolver are local fixtures:
 * nothing leaves the machine.
 *
 * Covers:
 * - a receipt keeps only what the site reads from it later: a follower's
 *   Follow keeps what its Accept or Reject quotes, its id, type, actor and
 *   object, until a newer Follow takes its place; the Create or Update a
 *   remote reply is shown from keeps what the reply's visibility check
 *   reads; every other activity, one the inbox ignores included, keeps its
 *   id, its type and the hash of its body;
 * - a new follower's Follow is stored without holding up another new
 *   follower's at the same moment, and so is a new reply (Work 93), of which
 *   one that arrives twice at the same moment is stored once;
 * - an object id longer than 500 bytes, a reply's or the object of a Like,
 *   Undo, Delete or Update, is refused with HTTP 400, as an invalid one is,
 *   and nothing of the activity is kept;
 * - the Accept quotes the Follow's id, type, actor and object, and a reply
 *   is shown, or not, as the whole activity says;
 * - a reply keeps at most 64 KiB of HTML once cleaned: a Create or Update
 *   whose cleaned HTML is larger is refused with HTTP 413, as content
 *   larger than that is before cleaning; its text keeps 10,000 characters;
 * - one network adds at most 1,000 new replies a day; past that, 429, and
 *   an activity that adds no reply gives its place back; a reply to a
 *   reply stored while the request was under way takes its place too;
 * - the scheduled task ActivityPub inbox receipts brings receipts stored
 *   whole by earlier versions to the same rule, a batch at a time, while
 *   followers, replies, their visibility, moderation, the Following page
 *   and deliveries read the same.
 *
 * BMS_ACTIVITYPUB_INBOX_RECEIPTS_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apreceipts_ci_* tables are created
 * and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/activitypub-inbox.php';
bts_require_database();

$source = (string)getenv('BMS_ACTIVITYPUB_INBOX_RECEIPTS_TEST_SOURCE') ?: dirname(__DIR__);

$root = apx_install($source, 'apreceipts');
require_once $root . '/_bonumark_stream/app/following.php';
$keys = apx_key_pair();
$documents = [];
$fetches = [];
// A step to run, once, while an actor's document is fetched.
$whileFetching = [];
$fetcher = static function (string $url) use (&$documents, &$fetches, &$whileFetching): array {
    $fetches[$url] = ($fetches[$url] ?? 0) + 1;
    if (isset($whileFetching[$url])) {
        $step = $whileFetching[$url];
        unset($whileFetching[$url]);
        $step();
    }
    if (isset($documents[$url])) {
        return ['document' => $documents[$url], 'url' => $url];
    }
    throw new BmsActivityPubSecurityException('The remote actor document was not available.', 404);
};
$resolver = static fn(string $host): array => ['93.184.216.34'];
$now = time();
$actor = static function (string $actorUri) use (&$documents, $keys): string {
    $documents[$actorUri] = apx_actor_document($actorUri, $keys['public']);
    return $actorUri;
};
// The actor may be given as an address or as an object with its id.
$send = static fn(array $activity, string $address): array => apx_receive(apx_request($activity, (string)(is_array($activity['actor']) ? $activity['actor']['id'] : $activity['actor']), $keys['private'], $now, $address), $fetcher, $resolver, $now);
$receipt = static function (string $activityUri): array {
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE activity_uri = :uri');
    $stmt->execute(['uri' => $activityUri]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};
$kept = static fn(string $activityUri): mixed => json_decode((string)($receipt($activityUri)['activity_json'] ?? ''), true);
$reply = static function (string $objectUri): array {
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_replies') . ' WHERE remote_object_uri = :uri');
    $stmt->execute(['uri' => $objectUri]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};
const RCT_PUBLIC = 'https://www.w3.org/ns/activitystreams#Public';

/** A value as a check's label shows it, at most 300 bytes of it. */
function rct_brief(mixed $value): string
{
    $shown = bts_show($value);
    return strlen($shown) > 300 ? substr($shown, 0, 300) . '... (' . number_format(strlen($shown)) . ' bytes)' : $shown;
}
// Fields the site never reads, about 100 KB of them.
$padding = static fn(): array => ['attachment' => [['type' => 'PropertyValue', 'name' => 'Padding', 'value' => str_repeat('A field the site never reads. ', 3400)]]];

// A published post, with the object followers received, for replies to answer.
$owner = (int)bms_db()->query('SELECT id FROM ' . bms_table('users') . " WHERE username = 'owner'")->fetchColumn();
bms_db()->prepare('INSERT INTO ' . bms_table('posts') . " (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Replied post', 'replied-post', 'published', 'stream', '', 'A post.', '{}', 'Stream', 'stream', 'content/published/replied-post.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
    ->execute([$owner, hash('sha256', 'A post.')]);
$postId = (int)bms_db()->lastInsertId();
$postObject = 'https://example.test/activitypub/objects/' . $postId;
bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_local_objects') . " (post_id, object_uri, object_type, content_hash, publication_generation, published_at, updated_at, created_at) VALUES (?, ?, 'Note', '', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    ->execute([$postId, $postObject]);

/** A Note by $actorUri in reply to $inReplyTo, addressed as $addressing says. */
function rct_note(string $actorUri, string $suffix, string $inReplyTo, array $addressing, array $extra = []): array
{
    return ['id' => $actorUri . '/notes/' . $suffix, 'type' => 'Note', 'attributedTo' => $actorUri, 'inReplyTo' => $inReplyTo,
        'content' => '<p>Reply ' . $suffix . '.</p>'] + $addressing + $extra;
}

/** A Create or Update of $note. */
function rct_wrap(string $type, array $note, string $suffix, array $extra = []): array
{
    return ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $note['attributedTo'] . '/' . strtolower($type) . 's/' . $suffix, 'type' => $type,
        'actor' => $note['attributedTo'], 'object' => $note, 'to' => $note['to'] ?? [], 'cc' => $note['cc'] ?? []] + $extra;
}

/** A receipt as an earlier version stored it: the whole JSON of $activity, $days old. */
function rct_stored_receipt(array $activity, int $days = 2): int
{
    $actorUri = is_array($activity['actor']) ? (string)$activity['actor']['id'] : (string)$activity['actor'];
    $json = (string)json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_inbox_receipts') . " (activity_uri, activity_type, actor_uri, key_id, body_hash, signature_date, activity_json, status, result_code, received_at, processed_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, 'processed', 'stored', UTC_TIMESTAMP() - INTERVAL ? DAY, UTC_TIMESTAMP() - INTERVAL ? DAY)")
        ->execute([(string)$activity['id'], (string)$activity['type'], $actorUri, $actorUri . '#main-key', hash('sha256', $json), in_array($activity['type'], ['Follow', 'Undo', 'Accept', 'Reject', 'Create', 'Update', 'Delete', 'Like', 'Announce'], true) ? $json : '', $days, $days]);
    return (int)bms_db()->lastInsertId();
}

bts_section('The scheduled task trims receipts stored whole, a batch at a time, and the site reads the same', static function () use ($keys, $kept, $padding, $postObject, $postId): void {
    $now = gmdate('Y-m-d H:i:s');
    $old = 'https://earlier.example/users/';
    $ids = [];
    foreach (['pending', 'accepted', 'author', 'editor', 'gone', 'fan'] as $name) {
        bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_remote_actors') . " (actor_uri, actor_type, preferred_username, display_name, inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, ?, ?, '{}', ?, ?, ?, ?)")
            ->execute([$old . $name, $name, ucfirst($name), apx_inbox($old . $name), $old . $name . '#main-key', $keys['public'], $old . $name, $now, $now, $now, $now]);
        $ids[$old . $name] = (int)bms_db()->lastInsertId();
    }
    $actorId = static fn(string $uri): int => $ids[$uri] ?? 0;
    // The owner follows the author, whose post is on the Following page.
    bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_following') . " (remote_actor_id, actor_uri, follow_activity_uri, state, created_at, updated_at) VALUES (?, ?, 'https://example.test/activitypub/follows/author', 'accepted', ?, ?)")
        ->execute([$actorId($old . 'author'), $old . 'author', $now, $now]);
    bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_remote_objects') . " (remote_actor_id, actor_uri, object_uri, content_html, content_text, content_hash, metadata_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, ?, ?, '<p>A note.</p>', 'A note.', ?, '{}', ?, ?, ?, ?)")
        ->execute([$actorId($old . 'author'), $old . 'author', $old . 'author/notes/followed', hash('sha256', 'A note.'), $now, gmdate('Y-m-d H:i:s', time() + 86400), $now, $now]);
    // Followers whose Follows an earlier version kept whole, and an earlier
    // Follow of one of them, which no response quotes any more.
    $earlierFollow = rct_stored_receipt(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $old . 'accepted/follows/0', 'type' => 'Follow', 'actor' => $old . 'accepted', 'object' => 'https://example.test/activitypub/actor'] + $padding(), 41);
    $follows = [];
    foreach (['pending', 'accepted'] as $name) {
        $follow = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $old . $name . '/follows/1', 'type' => 'Follow', 'actor' => $old . $name, 'object' => 'https://example.test/activitypub/actor'] + $padding();
        $follows[$name] = $follow;
        bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_followers') . ' (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$actorId($old . $name), $old . $name, $follow['id'], rct_stored_receipt($follow, 40), $name, $now, $now, $now]);
    }
    // Replies whose activities an earlier version kept whole: one shown
    // from its Create, one from an Update, and one deleted.
    $replies = [];
    foreach (['author' => ['Create'], 'editor' => ['Create', 'Update'], 'gone' => ['Create', 'Delete']] as $name => $types) {
        $note = rct_note($old . $name, '1', $postObject, ['to' => [RCT_PUBLIC]], $padding());
        $ids = [];
        foreach ($types as $index => $type) {
            $ids[] = rct_stored_receipt($type === 'Delete'
                ? ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $old . $name . '/deletes/1', 'type' => 'Delete', 'actor' => $old . $name, 'object' => $note['id']] + $padding()
                : rct_wrap($type, $note, (string)$index, $padding()), 40);
        }
        $last = $types[count($types) - 1];
        bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_remote_replies') . " (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, deleted_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, '<p>Reply.</p>', 'Reply.', ?, 'approved', ?, ?, ?, ?)")
            ->execute([$actorId($old . $name), $old . $name, $note['id'], $old . $name . '/creates/0', $last === 'Delete' ? $old . $name . '/deletes/1' : $old . $name . '/' . strtolower($last) . 's/' . (count($types) - 1),
                $ids[0], $ids[count($ids) - 1], $postId, $postObject, $postObject, hash('sha256', '<p>Reply.</p>'), $last === 'Delete' ? 'deleted' : 'active', $last === 'Delete' ? $now : null, $now, $now]);
        $replies[$name] = $ids;
    }
    // Activities nothing reads later, kept whole.
    $others = [];
    foreach (['Like', 'Announce', 'Undo'] as $type) {
        $others[] = rct_stored_receipt(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $old . 'fan/' . strtolower($type) . 's/1', 'type' => $type, 'actor' => $old . 'fan', 'object' => $postObject] + $padding());
    }
    // An Accept waiting to be sent, and a Following, which the trim must not change.
    bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_deliveries') . " (delivery_type, activity_uri, payload_json, inbox_url, status, available_at, created_at, updated_at) VALUES ('follower_response', 'https://example.test/activitypub/activities/accept', ?, ?, 'pending', ?, ?, ?)")
        ->execute([(string)json_encode(['type' => 'Accept', 'object' => $follows['accepted']]), apx_inbox($old . 'accepted'), $now, $now, $now]);

    $shown = static fn(): array => array_column(bms_activitypub_public_reply_rows([$postId]), 'remote_object_uri');
    $quote = static function (string $name) use ($old): mixed {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = :actor');
        $stmt->execute(['actor' => $old . $name]);
        return bms_activitypub_follow_response_document($stmt->fetch(PDO::FETCH_ASSOC) ?: [], 'accepted')['object'] ?? null;
    };
    $reads = static fn(): array => [
        'followers' => bms_activitypub_follower_rows('', 500),
        'shown' => $shown(),
        // What moderation reads of a reply's receipt, not the receipt itself.
        'moderation' => array_map(static fn(array $row): array => ['receipt_json' => bms_activitypub_reply_receipt_details((string)$row['receipt_json'])] + $row, bms_activitypub_remote_reply_rows('', 500)),
        'following' => bms_activitypub_following_presentation_rows(bms_activitypub_following_cached_rows()),
        'deliveries' => bms_db()->query('SELECT * FROM ' . bms_table('activitypub_deliveries') . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $before = $reads();
    $quotesBefore = ['pending' => $quote('pending'), 'accepted' => $quote('accepted')];
    $bytes = static fn(): int => (int)bms_db()->query('SELECT SUM(OCTET_LENGTH(activity_json)) FROM ' . bms_table('activitypub_inbox_receipts'))->fetchColumn();
    $wholeBytes = $bytes();
    bts_expect(in_array($old . 'author/notes/1', $before['shown'], true) && in_array($old . 'editor/notes/1', $before['shown'], true), 'Before, the two replies are shown');

    $first = function_exists('bms_activitypub_trim_inbox_receipts') ? bms_activitypub_trim_inbox_receipts(4) : null;
    bts_check($first === 4 && $bytes() > intdiv($wholeBytes, 2), 'A run of four trims the first four of the eleven (' . bts_show($first) . ')');
    $handlers = bms_scheduled_task_handlers();
    $result = ($handlers['activitypub_receipts']['handler'])(['source' => 'manual']);
    bts_check(str_contains((string)($result['message'] ?? ''), 'Trimmed'), 'The task "ActivityPub inbox receipts" trims the rest (' . bts_show($result) . ')');
    bts_check($bytes() < intdiv($wholeBytes, 100), 'The receipts went from ' . number_format($wholeBytes) . ' bytes of JSON to ' . number_format($bytes()));

    foreach (['pending', 'accepted'] as $name) {
        bts_check($kept($old . $name . '/follows/1') === ['id' => $old . $name . '/follows/1', 'type' => 'Follow', 'actor' => $old . $name, 'object' => 'https://example.test/activitypub/actor'],
            'The ' . $name . ' follower\'s Follow keeps its id, type, actor and object');
        $after = $quote($name);
        $wanted = array_intersect_key($quotesBefore[$name], ['id' => 1, 'type' => 1, 'actor' => 1, 'object' => 1]);
        bts_check($after === $wanted, 'The ' . $name . ' follower\'s Accept quotes the same id, type, actor and object as before (' . rct_brief($after) . ')');
    }
    $json = static fn(int $id): string => (string)bms_db()->query('SELECT activity_json FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE id = ' . $id)->fetchColumn();
    bts_check($json($earlierFollow) === '', 'The accepted follower\'s earlier Follow, which no response quotes, keeps nothing');
    bts_check(json_decode($json($replies['author'][0]), true) === ['id' => $old . 'author/creates/0', 'type' => 'Create', 'actor' => $old . 'author', 'object' => ['id' => $old . 'author/notes/1', 'to' => [RCT_PUBLIC], 'summary' => '']],
        'The Create a reply is shown from keeps what its check reads');
    bts_check($json($replies['editor'][0]) === '' && is_array(json_decode($json($replies['editor'][1]), true)), 'Of a reply shown from its Update, the Create keeps nothing and the Update what the check reads');
    bts_check($json($replies['gone'][0]) === '' && $json($replies['gone'][1]) === '', 'A deleted reply\'s Create and Delete keep nothing');
    bts_check(array_map($json, $others) === ['', '', ''], 'The Like, the Announce and the Undo keep nothing');

    $after = $reads();
    bts_check($after['followers'] === $before['followers'], 'The followers read the same');
    bts_check($after['shown'] === $before['shown'], 'The post shows the same replies (' . bts_show($after['shown']) . ')');
    bts_check($after['moderation'] === $before['moderation'], 'Replies read the same for moderation');
    bts_check($after['following'] === $before['following'], 'The Following page reads the same');
    bts_check($after['deliveries'] === $before['deliveries'], 'Deliveries read the same');
    $again = ($handlers['activitypub_receipts']['handler'])(['source' => 'manual']);
    bts_check(($again['count'] ?? null) === 0 && ($again['message'] ?? '') === 'No inbox receipts were older than 30 days.', 'Run again, it changes nothing (' . bts_show($again) . ')');
});

bts_section('Each receipt keeps only what the site reads from it later', static function () use ($actor, $send, $receipt, $kept, $padding, $postObject): void {
    $sender = $actor('https://big.example/users/sender');
    $network = '203.0.113.70';
    $activities = [
        'Follow' => ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $sender . '/follows/1', 'type' => 'Follow', 'actor' => ['id' => $sender, 'type' => 'Person'], 'object' => 'https://example.test/activitypub/actor'] + $padding(),
        'reply Create' => rct_wrap('Create', rct_note($sender, '1', $postObject, ['to' => [RCT_PUBLIC], 'cc' => [$sender . '/followers']], $padding()), '1', $padding()),
        'Create of no reply' => rct_wrap('Create', rct_note($sender, '2', 'https://elsewhere.example/notes/9', ['to' => [RCT_PUBLIC]], $padding()), '2'),
        'Like' => ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $sender . '/likes/1', 'type' => 'Like', 'actor' => $sender, 'object' => $postObject] + $padding(),
        'Announce' => ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $sender . '/announces/1', 'type' => 'Announce', 'actor' => $sender, 'object' => $postObject] + $padding(),
        'Accept nobody asked for' => ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $sender . '/accepts/1', 'type' => 'Accept', 'actor' => $sender, 'object' => 'https://example.test/activitypub/follows/none'] + $padding(),
        'Update of no reply' => rct_wrap('Update', rct_note($sender, '3', $postObject, ['to' => [RCT_PUBLIC]], $padding()), '3'),
        'Flag' => ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $sender . '/flags/1', 'type' => 'Flag', 'actor' => $sender, 'object' => 'https://example.test/activitypub/actor'] + $padding(),
    ];
    $bytes = 0;
    $sizes = [];
    foreach ($activities as $label => $activity) {
        $response = $send($activity, $network);
        bts_expect($response['status'] === 202, 'The ' . $label . ' is taken (' . bts_show($response) . ')');
        $row = $receipt((string)$activity['id']);
        $sizes[$label] = strlen((string)($row['activity_json'] ?? ''));
        $bytes += $sizes[$label];
        bts_check(($row['activity_type'] ?? '') === $activity['type'] && hash_equals(hash('sha256', (string)json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), (string)($row['body_hash'] ?? '')),
            'The ' . $label . '\'s receipt has its id, its type and the hash of its body');
    }
    bts_check($bytes < 1000, 'The eight receipts keep ' . number_format($bytes) . ' bytes of JSON in all, of ' . number_format(array_sum(array_map(static fn(array $a): int => strlen((string)json_encode($a)), $activities))) . ' sent (' . bts_show($sizes) . ')');

    $follow = $kept($sender . '/follows/1');
    bts_check($follow === ['id' => $sender . '/follows/1', 'type' => 'Follow', 'actor' => $sender, 'object' => 'https://example.test/activitypub/actor'],
        'The Follow keeps its id, its type, its actor and its object, as addresses (' . rct_brief($follow) . ')');
    $create = $kept($sender . '/creates/1');
    bts_check($create === ['id' => $sender . '/creates/1', 'type' => 'Create', 'actor' => $sender, 'object' => ['id' => $sender . '/notes/1', 'to' => [RCT_PUBLIC], 'summary' => '']],
        'The reply\'s Create keeps its id, its type, its actor, and its Note\'s id and public addressing (' . rct_brief($create) . ')');
    foreach (['Create of no reply' => '/creates/2', 'Like' => '/likes/1', 'Announce' => '/announces/1', 'Accept nobody asked for' => '/accepts/1', 'Update of no reply' => '/updates/3', 'Flag' => '/flags/1'] as $label => $path) {
        bts_check(($receipt($sender . $path)['activity_json'] ?? null) === '', 'The ' . $label . ' keeps none of its JSON');
    }
});

bts_section('An Accept or Reject quotes the Follow\'s id, type, actor and object', static function () use ($actor, $send): void {
    $reader = $actor('https://follow.example/users/reader');
    $follow = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $reader . '/follows/7', 'type' => 'Follow', 'actor' => $reader, 'object' => ['id' => 'https://example.test/activitypub/actor', 'type' => 'Person'], 'summary' => 'Hello.'];
    bts_expect($send($follow, '203.0.113.71')['status'] === 202, 'A Follow is taken');
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = :actor');
    $stmt->execute(['actor' => $reader]);
    $follower = $stmt->fetch(PDO::FETCH_ASSOC);
    bts_expect(is_array($follower), 'The follower is stored');
    foreach (['accepted' => 'Accept', 'rejected' => 'Reject'] as $decision => $type) {
        $document = bms_activitypub_follow_response_document($follower, $decision);
        bts_check(($document['type'] ?? '') === $type && ($document['object'] ?? null) === ['id' => $reader . '/follows/7', 'type' => 'Follow', 'actor' => $reader, 'object' => 'https://example.test/activitypub/actor'],
            'The ' . $type . ' quotes the Follow\'s id, type, actor and object (' . rct_brief($document['object'] ?? null) . ')');
    }

    // A newer Follow from the same follower takes the earlier one's place.
    $newer = ['id' => $reader . '/follows/8'] + $follow;
    bts_expect($send($newer, '203.0.113.71')['status'] === 202, 'A newer Follow is taken');
    $stmt->execute(['actor' => $reader]);
    $follower = $stmt->fetch(PDO::FETCH_ASSOC);
    $document = bms_activitypub_follow_response_document(is_array($follower) ? $follower : [], 'accepted');
    bts_check(($document['object']['id'] ?? null) === $reader . '/follows/8', 'The Accept quotes the newer Follow (' . rct_brief($document['object'] ?? null) . ')');
    $stored = static function (string $activityUri): ?string {
        $stmt = bms_db()->prepare('SELECT activity_json FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE activity_uri = :uri');
        $stmt->execute(['uri' => $activityUri]);
        $json = $stmt->fetchColumn();
        return is_string($json) ? $json : null;
    };
    bts_check($stored($reader . '/follows/7') === '' && is_array(json_decode((string)$stored($reader . '/follows/8'), true)), 'The earlier Follow keeps none of its JSON, and the newer one what its response quotes');
});

bts_section('A new follower\'s Follow is stored without holding up another new follower\'s', static function (): void {
    // One Follow is being stored, its transaction still open, when a second
    // new follower's row goes in next to it on another connection.
    $db = bms_db_config();
    $other = new PDO(bms_db_dsn($db), (string)($db['user'] ?? ''), (string)($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $first = 'https://together.example/users/first';
    $second = 'https://together.example/users/second';
    bms_db()->beginTransaction();
    try {
        bms_activitypub_upsert_follower(['id' => $first . '/follows/1', 'type' => 'Follow', 'actor' => $first, 'object' => 'https://example.test/activitypub/actor'], ['id' => 0], 0);
        $other->beginTransaction();
        $started = microtime(true);
        $outcome = 'stored';
        try {
            $other->prepare('INSERT INTO ' . bms_table('activitypub_followers') . " (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (0, ?, ?, 0, 'pending', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([$second, $second . '/follows/1']);
        } catch (PDOException $e) {
            $outcome = 'not stored: ' . $e->getMessage();
        }
        $waited = microtime(true) - $started;
        bts_check($outcome === 'stored' && $waited < 0.5, 'The second follower is stored at once (' . $outcome . ', after ' . number_format($waited, 2) . ' s)');
    } finally {
        if ($other->inTransaction()) {
            $other->rollBack();
        }
        if (bms_db()->inTransaction()) {
            bms_db()->rollBack();
        }
    }
});

bts_section('A new reply is stored without holding up another', static function () use ($postObject, $actor, $reply): void {
    $db = bms_db_config();
    $other = new PDO(bms_db_dsn($db), (string)($db['user'] ?? ''), (string)($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $from = $actor('https://together.example/users/writer');
    // The columns of a reply that the second connection stores.
    $values = static function (string $suffix) use ($from, $postObject): array {
        return [$from, $from . '/notes/' . $suffix, $from . '/creates/' . $suffix, $from . '/creates/' . $suffix, $postObject, $postObject];
    };
    $insert = 'INSERT INTO ' . bms_table('activitypub_remote_replies') . " (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, created_at, updated_at) VALUES (0, ?, ?, ?, ?, 0, 0, 1, 1, ?, ?, '', '', '', 'pending', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())";
    $create = static fn(string $suffix): string => bms_activitypub_process_reply_create(rct_wrap('Create', rct_note($from, $suffix, $postObject, ['to' => [RCT_PUBLIC]]), $suffix), ['id' => 0], 0);
    bms_db()->beginTransaction();
    try {
        $result = $create('first');
        $started = microtime(true);
        $outcome = 'stored';
        try {
            $other->prepare($insert)->execute($values('second'));
        } catch (PDOException $e) {
            $outcome = 'not stored: ' . $e->getMessage();
        }
        $waited = microtime(true) - $started;
        bts_check($result === 'reply_pending' && $outcome === 'stored' && $waited < 0.5, 'While one is being stored, a second one is stored at once (' . $outcome . ', after ' . number_format($waited, 2) . ' s)');
    } finally {
        bms_db()->rollBack();
    }
    // The same reply, stored by another request after this one began.
    foreach (['active' => 'reply_duplicate_object', 'deleted' => 'reply_create_after_delete'] as $state => $expected) {
        bms_db()->beginTransaction();
        try {
            bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_remote_replies'))->fetchColumn();
            $other->prepare($insert)->execute($values('same-' . $state));
            $other->prepare('UPDATE ' . bms_table('activitypub_remote_replies') . ' SET lifecycle_state = ? WHERE remote_object_uri = ?')->execute([$state, $from . '/notes/same-' . $state]);
            $result = $create('same-' . $state);
            bms_db()->commit();
        } catch (Throwable $e) {
            bms_db()->rollBack();
            $result = $e->getMessage();
        }
        bts_check($result === $expected && ($reply($from . '/notes/same-' . $state)['lifecycle_state'] ?? '') === $state, 'One that another request stored meanwhile, now ' . $state . ', is answered as one that is there, and stored once (' . $result . ')');
    }
    bms_db()->prepare('DELETE FROM ' . bms_table('activitypub_remote_replies') . ' WHERE actor_uri = ?')->execute([$from]);
});

bts_section('A reply is shown or not as its whole activity says', static function () use ($actor, $send, $receipt, $reply, $postObject, $postId, $owner): void {
    $writer = $actor('https://replies.example/users/writer');
    $network = '198.51.100.70';
    $cases = [
        'public' => [['to' => [RCT_PUBLIC]], true],
        'unlisted' => [['to' => [$writer . '/followers'], 'cc' => [RCT_PUBLIC]], true],
        'public by its short name' => [['to' => ['as:Public']], true],
        'public as an object' => [['to' => [['id' => RCT_PUBLIC, 'type' => 'Collection']]], true],
        'public to an audience' => [['audience' => 'Public'], true],
        'to followers only' => [['to' => [$writer . '/followers']], false],
        'to one person' => [['to' => ['https://example.test/activitypub/actor']], false],
    ];
    foreach ($cases as $label => [$addressing, $public]) {
        $note = rct_note($writer, str_replace(' ', '-', $label), $postObject, $addressing);
        $create = rct_wrap('Create', $note, str_replace(' ', '-', $label));
        bts_expect($send($create, $network)['status'] === 202, 'A ' . $label . ' reply is taken');
        $row = $reply((string)$note['id']);
        bts_expect($row !== [] && bms_activitypub_moderate_remote_reply((int)$row['id'], 'approve', $owner) !== '', 'It is approved');
        $shown = in_array((string)$note['id'], array_column(bms_activitypub_public_reply_rows([$postId]), 'remote_object_uri'), true);
        bts_check($shown === $public && bms_activitypub_note_is_public($note) === $public, 'A ' . $label . ' reply is ' . ($public ? '' : 'not ') . 'shown on the post');
    }

    // An Update decides what the reply shows from then on.
    $note = rct_note($writer, 'changing', $postObject, ['to' => [RCT_PUBLIC]]);
    bts_expect($send(rct_wrap('Create', $note, 'changing'), $network)['status'] === 202, 'A public reply is taken');
    bms_activitypub_moderate_remote_reply((int)$reply((string)$note['id'])['id'], 'approve', $owner);
    $isShown = static fn(): bool => in_array((string)$note['id'], array_column(bms_activitypub_public_reply_rows([$postId]), 'remote_object_uri'), true);
    bts_check($isShown(), 'It is shown');
    bts_expect($send(rct_wrap('Update', ['to' => [$writer . '/followers']] + $note, 'changing-1'), $network)['status'] === 202, 'An Update addresses it to followers only');
    bts_check(!$isShown(), 'It is no longer shown');
    bts_check(($receipt($writer . '/creates/changing')['activity_json'] ?? null) === '', 'Its Create, which nothing reads any more, keeps none of its JSON');
    bts_expect($send(rct_wrap('Update', $note, 'changing-2'), $network)['status'] === 202, 'Another Update makes it public again');
    bts_check(!$isShown(), 'It waits for approval again');
    bms_activitypub_moderate_remote_reply((int)$reply((string)$note['id'])['id'], 'approve', $owner);
    bts_check($isShown(), 'Approved, it is shown again');
    bts_check(($receipt($writer . '/updates/changing-1')['activity_json'] ?? null) === '', 'The earlier Update keeps none of its JSON');
    bts_check(is_array(json_decode((string)($receipt($writer . '/updates/changing-2')['activity_json'] ?? ''), true)), 'The latest Update keeps what the check reads');
    $delete = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $writer . '/deletes/changing', 'type' => 'Delete', 'actor' => $writer, 'object' => $note['id']];
    bts_expect($send($delete, $network)['status'] === 202, 'A Delete removes it');
    bts_check(!$isShown() && ($receipt($writer . '/updates/changing-2')['activity_json'] ?? null) === '' && ($receipt($writer . '/deletes/changing')['activity_json'] ?? null) === '',
        'It is not shown, and neither its last Update nor the Delete keeps any JSON');
});

bts_section('An object id longer than 500 bytes is refused, as an invalid one is', static function () use ($actor, $send, $receipt, $reply, $postObject): void {
    $writer = $actor('https://objects.example/users/writer');
    $network = '198.51.100.75';
    // Answered as the route answers: anything but a refusal is 503.
    $send = static function (array $activity, string $network) use ($send): array {
        try {
            return $send($activity, $network);
        } catch (Throwable $e) {
            return ['status' => 503, 'result' => get_class($e)];
        }
    };
    $note = static function (string $id) use ($writer, $postObject): array {
        return ['id' => $id] + rct_note($writer, 'sized', $postObject, ['to' => [RCT_PUBLIC]]);
    };
    $fits = $note(apx_sized($writer . '/notes/', 500));
    $response = $send(rct_wrap('Create', $fits, 'fits'), $network);
    bts_check($response['status'] === 202 && $reply((string)$fits['id']) !== [], 'A reply whose id is 500 bytes is taken and stored (' . bts_show($response) . ')');
    foreach (['in ASCII' => 'a', 'in characters past ASCII' => 'é'] as $label => $fill) {
        $long = $note(apx_sized($writer . '/notes/', 501, $fill));
        $suffix = 'long-' . strlen($fill);
        $response = $send(rct_wrap('Create', $long, $suffix), $network);
        bts_check($response['status'] === 400 && $reply((string)$long['id']) === [] && $receipt($writer . '/creates/' . $suffix) === [],
            'A reply whose id is 501 bytes ' . $label . ' is refused with HTTP 400, and nothing of it is kept (' . rct_brief($response) . ')');
    }
    $activities = [
        'A Like of an object' => ['type' => 'Like', 'object' => apx_sized($postObject . '?', 501)],
        'An Undo of an activity' => ['type' => 'Undo', 'object' => apx_sized($writer . '/likes/', 501)],
        'A Delete of an object' => ['type' => 'Delete', 'object' => apx_sized($writer . '/notes/', 501)],
        'An Update of a reply' => ['type' => 'Update', 'object' => $note(apx_sized($writer . '/notes/', 501))],
    ];
    foreach ($activities as $label => $activity) {
        $id = $writer . '/activities/' . strtolower((string)$activity['type']);
        $response = $send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id, 'actor' => $writer] + $activity, $network);
        bts_check($response['status'] === 400 && $receipt($id) === [], $label . ' whose id is 501 bytes is refused with HTTP 400, and no receipt is kept (' . rct_brief($response) . ')');
    }
});

bts_section('A reply keeps at most 64 KiB of HTML once cleaned', static function () use ($actor, $send, $reply, $postObject): void {
    $writer = $actor('https://html.example/users/writer');
    $network = '198.51.100.76';
    // Answered as the route answers: anything but a refusal is 503.
    $send = static function (array $activity, string $network) use ($send): array {
        try {
            return $send($activity, $network);
        } catch (Throwable $e) {
            return ['status' => 503, 'result' => get_class($e)];
        }
    };
    // A paragraph of $quotes quotation marks, which cleaning writes as
    // &quot;, six bytes each, then letters to $bytes bytes once cleaned.
    $content = static fn(int $quotes, int $bytes): string => '<p>' . str_repeat('"', $quotes) . str_repeat('a', $bytes - 7 - 6 * $quotes) . '</p>';
    $note = static fn(string $suffix, string $html): array => ['content' => $html] + rct_note($writer, $suffix, $postObject, ['to' => [RCT_PUBLIC]]);

    $fits = $note('html-fits', $content(10000, 65536));
    $response = $send(rct_wrap('Create', $fits, 'html-fits'), $network);
    $row = $reply((string)$fits['id']);
    bts_check($response['status'] === 202 && strlen((string)($row['content_html'] ?? '')) === 65536, 'A reply of ' . number_format(strlen((string)$fits['content'])) . ' bytes whose HTML is 65,536 bytes once cleaned is taken and kept whole ('
        . rct_brief($response) . '; ' . number_format(strlen((string)($row['content_html'] ?? ''))) . ' bytes kept)');
    bts_check(mb_strlen((string)($row['content_text'] ?? ''), 'UTF-8') === 10000, 'Its text keeps 10,000 characters (' . number_format(mb_strlen((string)($row['content_text'] ?? ''), 'UTF-8')) . ')');

    $over = $note('html-over', $content(10000, 65537));
    $response = $send(rct_wrap('Create', $over, 'html-over'), $network);
    bts_check($response['status'] === 413 && $reply((string)$over['id']) === [], 'A reply of ' . number_format(strlen((string)$over['content'])) . ' bytes whose HTML is 65,537 bytes once cleaned is refused with HTTP 413, and not stored (' . rct_brief($response) . ')');
    $quotes = $note('html-quotes', '<p>' . str_repeat('"', 60000) . '</p>');
    $response = $send(rct_wrap('Create', $quotes, 'html-quotes'), $network);
    bts_check($response['status'] === 413 && $reply((string)$quotes['id']) === [], 'So is a reply of 60,007 bytes that cleaning would make 360,007 (' . rct_brief($response) . ')');

    $response = $send(rct_wrap('Update', ['content' => $content(10000, 65537)] + $fits, 'html-fits-1'), $network);
    $row = $reply((string)$fits['id']);
    bts_check($response['status'] === 413 && strlen((string)($row['content_html'] ?? '')) === 65536, 'An Update that would make a reply\'s HTML larger than that is refused with HTTP 413, and the reply keeps what it had (' . rct_brief($response) . ')');
});

bts_section('One network adds at most 1,000 new replies a day', static function () use ($actor, $send, $reply, $postObject, &$fetches, &$documents, $keys): void {
    $network = '203.0.113.80';
    $key = bms_throttle_key('activitypub_new_reply', 1, bms_client_network_key($network));
    // 999 replies from this network earlier today.
    bms_db()->exec('INSERT INTO ' . bms_table('throttle_hits') . ' (bucket, key_one, succeeded, hit_at, expires_at) VALUES '
        . implode(', ', array_fill(0, 999, "('activitypub_new_reply', " . bms_db()->quote($key) . ", 0, UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP() + INTERVAL 23 HOUR)")));
    $writer = $actor('https://daily.example/users/writer');

    // A Create that turns out to add no reply gives its place back.
    $event = ['type' => 'Event'] + rct_note($writer, 'event', $postObject, ['to' => [RCT_PUBLIC]]);
    bts_check($send(rct_wrap('Create', $event, 'event'), $network)['status'] === 400, 'A Create of an Event in reply is refused, and adds no reply');
    $first = rct_note($writer, 'first', $postObject, ['to' => [RCT_PUBLIC]]);
    bts_check($send(rct_wrap('Create', $first, 'first'), $network)['status'] === 202 && $reply((string)$first['id']) !== [], 'The 1,000th reply of the day is taken and stored');
    $second = rct_note($writer, 'second', $postObject, ['to' => [RCT_PUBLIC]]);
    $response = $send(rct_wrap('Create', $second, 'second'), $network);
    bts_check($response['status'] === 429 && $reply((string)$second['id']) === [], 'The 1,001st is refused with HTTP 429 and not stored (' . bts_show($response) . ')');
    $stranger = 'https://daily.example/users/stranger';
    $documents[$stranger] = apx_actor_document($stranger, $keys['public']);
    $response = $send(rct_wrap('Create', rct_note($stranger, 'new', $postObject, ['to' => [RCT_PUBLIC]]), 'new'), $network);
    bts_check($response['status'] === 429 && ($fetches[$stranger] ?? 0) === 0, 'A reply from a new actor on that network is refused before its actor is fetched (' . bts_show($response) . ')');
    bts_check($send(rct_wrap('Update', ['content' => '<p>Edited.</p>'] + $first, 'first-1'), $network)['status'] === 202, 'An Update of a reply from that network is taken');
    $plain = rct_note($writer, 'plain', '', ['to' => [RCT_PUBLIC]]);
    unset($plain['inReplyTo']);
    bts_check($send(rct_wrap('Create', $plain, 'plain'), $network)['status'] === 202, 'A Create that is no reply is taken from that network');
    $elsewhere = rct_note($writer, 'elsewhere', $postObject, ['to' => [RCT_PUBLIC]]);
    bts_check($send(rct_wrap('Create', $elsewhere, 'elsewhere'), '203.0.113.81')['status'] === 202 && $reply((string)$elsewhere['id']) !== [], 'A reply from another network is taken and stored');
});

bts_section('A reply to a reply stored while its actor is fetched takes a place too', static function () use ($actor, $send, $reply, $postObject, &$whileFetching): void {
    $key = static fn(string $network): string => bms_throttle_key('activitypub_new_reply', 1, bms_client_network_key($network));
    $places = static function (string $network) use ($key): int {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('throttle_hits') . " WHERE bucket = 'activitypub_new_reply' AND key_one = ?");
        $stmt->execute([$key($network)]);
        return (int)$stmt->fetchColumn();
    };
    $writer = $actor('https://parents.example/users/writer');
    // A new actor's reply to a reply the site does not have yet. The parent
    // reply comes in from another network while the new actor's document
    // is fetched.
    $sendBoth = static function (string $suffix, string $network) use ($actor, $send, $writer, $postObject, &$whileFetching): array {
        $parent = rct_note($writer, 'parent-' . $suffix, $postObject, ['to' => [RCT_PUBLIC]]);
        $child = $actor('https://children.example/users/' . $suffix);
        $whileFetching[$child] = static function () use ($send, $parent, $suffix): void {
            bts_expect($send(rct_wrap('Create', $parent, 'parent-' . $suffix), '203.0.113.95')['status'] === 202, 'The parent reply is taken');
        };
        $note = rct_note($child, 'child', (string)$parent['id'], ['to' => [RCT_PUBLIC]]);
        return [$send(rct_wrap('Create', $note, 'child'), $network), (string)$note['id'], (string)$parent['id']];
    };

    $room = '203.0.113.96';
    [$response, $childId] = $sendBoth('room', $room);
    bts_check($response['status'] === 202 && $reply($childId) !== [] && $places($room) === 1,
        'From a network with room, the reply is stored and takes a place (' . bts_show($response) . ', ' . $places($room) . ' taken)');

    $full = '203.0.113.97';
    bms_db()->exec('INSERT INTO ' . bms_table('throttle_hits') . ' (bucket, key_one, succeeded, hit_at, expires_at) VALUES '
        . implode(', ', array_fill(0, 1000, "('activitypub_new_reply', " . bms_db()->quote($key($full)) . ", 0, UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP() + INTERVAL 23 HOUR)")));
    [$response, $childId, $parentId] = $sendBoth('full', $full);
    bts_check($response['status'] === 429 && $reply($childId) === [] && $reply($parentId) !== [] && $places($full) === 1000,
        'From a network past its limit, it is refused with HTTP 429 and not stored (' . bts_show($response) . ', ' . $places($full) . ' taken)');
});

bts_finish('ActivityPub inbox receipts test');
