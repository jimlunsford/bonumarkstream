<?php
/**
 * Notes from accounts the owner follows: database regression test (Work 70).
 *
 * With ActivityPub on, the site keeps the notes of the accounts the owner
 * follows, for the Following page. This test follows accounts and sends
 * their signed activities to a disposable install, in process. The actor
 * and note fetcher and the DNS resolver are local fixtures: nothing leaves
 * the machine.
 *
 * Covers:
 * - a followed account's note keeps at most 64 KiB of HTML once cleaned,
 *   as a remote reply does: a Create or Update whose cleaned HTML is larger
 *   is refused with HTTP 413, and an Update leaves the note as it was; its
 *   text keeps 10,000 characters and its summary 1,000; the owner's like of
 *   a note the site fetches is held to the same;
 * - one followed account caches at most 200 new notes a day, and one
 *   network 2,000, its followed accounts together; past either, 429,
 *   before anything is fetched or stored; an Update or Delete of a note
 *   the site has, and a reply to one of the owner's posts, take no place;
 *   a request that caches nothing gives its places back; a note cached
 *   because the account accepted the owner's follow while its request was
 *   under way takes its places too; another spelling of its id is another
 *   account's, and is refused; a Create of a note that another
 *   request caches while it is under way adds no note, and takes no place;
 * - new notes that arrive at the same moment are all kept: storing one doesn't
 *   hold up another, and one that arrives twice is stored once (Work 94);
 * - a followed account's note that answers something without an https:
 *   address, such as an http: (Work 93), tag: or urn: one (Work 94), is kept,
 *   without that link;
 * - a note that wasn't sent to the public, and that its server doesn't give
 *   out again, can be liked by the copy the site has, and not boosted
 *   (Work 93), and answered, for the same people as within the 15 minutes
 *   the copy is good for (Work 94);
 * - a followed account's note whose link is longer than 500 bytes is kept,
 *   and links to its id instead, in the inbox and in the owner's like,
 *   boost or reply of a note the site fetches.
 *
 * BMS_ACTIVITYPUB_FOLLOWED_NOTES_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apfollowed_ci_* tables are created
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

$source = (string)getenv('BMS_ACTIVITYPUB_FOLLOWED_NOTES_TEST_SOURCE') ?: dirname(__DIR__);

$root = apx_install($source, 'apfollowed');
require_once $root . '/_bonumark_stream/app/routes.php';
require_once $root . '/_bonumark_stream/app/following.php';
require_once $root . '/_bonumark_stream/app/database-content-save.php';
$keys = apx_key_pair();
$documents = [];
$fetches = [];
// A step to run, once, while a document is fetched.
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
    throw new BmsActivityPubSecurityException('The remote document was not available.', 404);
};
$resolver = static fn(string $host): array => ['93.184.216.34'];
$now = time();
const AFN_PUBLIC = 'https://www.w3.org/ns/activitystreams#Public';

// Answered as the route answers: a refusal with its status, anything else
// with 503.
$send = static function (array $activity, string $network) use ($keys, $fetcher, $resolver, $now): array {
    try {
        return apx_receive(apx_request($activity, (string)$activity['actor'], $keys['private'], $now, $network), $fetcher, $resolver, $now);
    } catch (Throwable $e) {
        return ['status' => 503, 'result' => get_class($e)];
    }
};
// The owner follows $actorUri, and its server accepts from $network.
$follow = static function (string $actorUri, string $network) use (&$documents, $keys, $fetcher, $resolver, $send): string {
    $documents[$actorUri] = apx_actor_document($actorUri, $keys['public']);
    $following = bms_activitypub_follow_remote_actor($actorUri, $fetcher, $resolver);
    $accept = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $actorUri . '/accepts/1', 'type' => 'Accept', 'actor' => $actorUri,
        'object' => (string)$following['following']['follow_activity_uri']];
    $response = $send($accept, $network);
    bts_expect($response['result'] === 'following_accepted', 'The owner follows ' . $actorUri . ' (' . bts_show($response) . ')');
    return $actorUri;
};
/** A public Note by $actorUri. */
$note = static fn(string $actorUri, string $suffix, array $extra = []): array => $extra + [
    'id' => $actorUri . '/notes/' . $suffix, 'type' => 'Note', 'attributedTo' => $actorUri, 'to' => [AFN_PUBLIC],
    'content' => '<p>Note ' . $suffix . '.</p>', 'published' => gmdate('Y-m-d\TH:i:s\Z', $now - 60),
];
/** A Create, Update or Delete of $note. */
$wrap = static fn(string $type, array $note, string $suffix): array => [
    '@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $note['attributedTo'] . '/' . strtolower($type) . 's/' . $suffix, 'type' => $type,
    'actor' => $note['attributedTo'], 'object' => $type === 'Delete' ? (string)$note['id'] : $note, 'to' => [AFN_PUBLIC],
];
/** The site's cached note $objectUri, or none. */
$cached = static function (string $objectUri): array {
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = ?');
    $stmt->execute([$objectUri]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};
/** How many places the limit $bucket holds for $value. */
$places = static function (string $bucket, string $value): int {
    $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('throttle_hits') . ' WHERE bucket = ? AND key_one = ?');
    $stmt->execute([$bucket, bms_throttle_key($bucket, 1, $value)]);
    return (int)$stmt->fetchColumn();
};
$accountPlaces = static fn(string $actorUri): int => $places('activitypub_new_note_actor', bms_text_lower($actorUri));
$networkPlaces = static fn(string $network): int => $places('activitypub_new_note', bms_client_network_key($network));
/** $count places of the limit $bucket for $value, taken an hour ago. */
$fill = static function (string $bucket, string $value, int $count): void {
    $key = bms_throttle_key($bucket, 1, $value);
    for ($done = 0; $done < $count; $done += 1000) {
        bms_db()->exec('INSERT INTO ' . bms_table('throttle_hits') . ' (bucket, key_one, succeeded, hit_at, expires_at) VALUES '
            . implode(', ', array_fill(0, min(1000, $count - $done), '(' . bms_db()->quote($bucket) . ', ' . bms_db()->quote($key) . ', 0, UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP() + INTERVAL 23 HOUR)')));
    }
};
/** Whether the site keeps a receipt of activity $activityUri. */
$received = static function (string $activityUri): bool {
    $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE activity_uri = ?');
    $stmt->execute([$activityUri]);
    return (int)$stmt->fetchColumn() > 0;
};
/** The site's cache of actor $actorUri is out of date, so the inbox fetches it again. */
$expire = static function (string $actorUri): void {
    bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE actor_uri = ?')->execute([$actorUri]);
};
/** A value as a check's label shows it, at most 300 bytes of it. */
$brief = static function (mixed $value): string {
    $shown = bts_show($value);
    return strlen($shown) > 300 ? substr($shown, 0, 300) . '... (' . number_format(strlen($shown)) . ' bytes)' : $shown;
};

bts_section('A note from an account the owner follows keeps at most 64 KiB of HTML once cleaned', static function () use ($follow, $send, $note, $wrap, $cached, $brief, &$documents, $fetcher, $resolver): void {
    $network = '198.51.100.70';
    $writer = $follow('https://long.example/users/writer', $network);
    // A paragraph of $quotes quotation marks, which cleaning writes as
    // &quot;, six bytes each, then letters to $bytes bytes once cleaned.
    $content = static fn(int $quotes, int $bytes): string => '<p>' . str_repeat('"', $quotes) . str_repeat('a', $bytes - 7 - 6 * $quotes) . '</p>';

    $fits = $note($writer, 'fits', ['content' => $content(10000, 65536), 'summary' => str_repeat('A summary. ', 150)]);
    $response = $send($wrap('Create', $fits, 'fits'), $network);
    $row = $cached((string)$fits['id']);
    bts_check($response['result'] === 'remote_note_cached' && strlen((string)($row['content_html'] ?? '')) === 65536,
        'A note of ' . number_format(strlen((string)$fits['content'])) . ' bytes whose HTML is 65,536 bytes once cleaned is taken and kept whole (' . $brief($response) . '; ' . number_format(strlen((string)($row['content_html'] ?? ''))) . ' bytes kept)');
    bts_check(mb_strlen((string)($row['content_text'] ?? ''), 'UTF-8') === 10000, 'Its text keeps 10,000 characters (' . number_format(mb_strlen((string)($row['content_text'] ?? ''), 'UTF-8')) . ')');
    $summary = (string)(json_decode((string)($row['metadata_json'] ?? '{}'), true)['summary'] ?? '');
    bts_check(mb_strlen($summary, 'UTF-8') === 1000, 'Its summary of 1,650 characters keeps 1,000 (' . number_format(mb_strlen($summary, 'UTF-8')) . ')');

    $over = $note($writer, 'over', ['content' => $content(10000, 65537)]);
    $response = $send($wrap('Create', $over, 'over'), $network);
    bts_check($response['status'] === 413 && $cached((string)$over['id']) === [], 'A note whose HTML is 65,537 bytes once cleaned is refused with HTTP 413, and not stored (' . $brief($response) . ')');
    $quotes = $note($writer, 'quotes', ['content' => '<p>' . str_repeat('"', 60000) . '</p>']);
    $response = $send($wrap('Create', $quotes, 'quotes'), $network);
    bts_check($response['status'] === 413 && $cached((string)$quotes['id']) === [], 'So is a note of 60,007 bytes that cleaning would make 360,007 (' . $brief($response) . ')');
    $media = $note($writer, 'media', ['content' => $content(10000, 65537), 'attachment' => [['type' => 'Document', 'mediaType' => 'image/png', 'url' => 'https://long.example/media/1.png', 'name' => 'A picture.']]]);
    $response = $send($wrap('Create', $media, 'media'), $network);
    bts_check($response['status'] === 413 && $cached((string)$media['id']) === [], 'So is a note with a picture (' . $brief($response) . ')');

    $before = $cached((string)$fits['id']);
    $response = $send($wrap('Update', ['content' => $content(10000, 65537)] + $fits, 'fits-1'), $network);
    $row = $cached((string)$fits['id']);
    bts_check($response['status'] === 413 && strlen((string)($row['content_html'] ?? '')) === 65536 && ($row['content_hash'] ?? '') === ($before['content_hash'] ?? null),
        'An Update that would make its HTML larger than that is refused with HTTP 413, and the note keeps what it had (' . $brief($response) . ')');
    $response = $send($wrap('Update', ['content' => '<p>Edited.</p>'] + $fits, 'fits-2'), $network);
    bts_check($response['result'] === 'remote_note_updated' && ($cached((string)$fits['id'])['content_html'] ?? '') === '<p>Edited.</p>', 'An Update within it is taken (' . $brief($response) . ')');

    // The owner likes notes the site fetches, as the Following page does.
    $large = $note($writer, 'fetched-over', ['content' => $content(10000, 65537)]);
    $documents[(string)$large['id']] = $large;
    try {
        bms_activitypub_owner_interact('Like', (string)$large['id'], $fetcher, $resolver);
        $refused = null;
    } catch (Throwable $e) {
        $refused = $e;
    }
    $status = $refused instanceof BmsActivityPubSecurityException ? $refused->httpStatus() : 0;
    $notice = $refused !== null ? bms_public_safe_exception_notice($refused, 'The Following action could not be completed.') : '';
    $interactions = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('activitypub_owner_interactions') . ' WHERE target_object_uri = ?');
    $interactions->execute([(string)$large['id']]);
    bts_check($status === 413 && $cached((string)$large['id']) === [] && (int)$interactions->fetchColumn() === 0,
        'The owner\'s like of a note the site fetches is refused with HTTP 413 when its HTML is 65,537 bytes once cleaned; nothing is cached or liked (' . $brief($refused !== null ? get_class($refused) . ': ' . $refused->getMessage() : 'liked') . ')');
    bts_check($notice === 'The remote Note content is too large.', 'The owner is told why (' . $brief($notice) . ')');
    $fitting = $note($writer, 'fetched-fits', ['content' => $content(10000, 65536)]);
    $documents[(string)$fitting['id']] = $fitting;
    try {
        $liked = bms_activitypub_owner_interact('Like', (string)$fitting['id'], $fetcher, $resolver);
    } catch (Throwable $e) {
        $liked = ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
    bts_check((string)($liked['interaction']['state'] ?? '') === 'active' && strlen((string)($cached((string)$fitting['id'])['content_html'] ?? '')) === 65536,
        'At 65,536 bytes once cleaned, the note is liked and kept whole (' . $brief($liked['error'] ?? 'liked') . ')');
});

bts_section('One account the owner follows caches at most 200 new notes a day', static function () use ($follow, $send, $note, $wrap, $cached, $brief, $accountPlaces, $networkPlaces, $fill, $received, $expire, &$fetches, &$documents, $keys, $fetcher, $resolver, $now): void {
    $network = '203.0.113.70';
    $poster = $follow('https://busy.example/users/poster', $network);
    $neighbour = $follow('https://busy.example/users/neighbour', $network);
    // 198 new notes from the account earlier today.
    $fill('activitypub_new_note_actor', bms_text_lower($poster), 198);

    // A request that caches nothing gives its places back.
    $large = $note($poster, 'large', ['content' => '<p>' . str_repeat('"', 60000) . '</p>']);
    $response = $send($wrap('Create', $large, 'large'), $network);
    bts_check($response['status'] === 413 && $accountPlaces($poster) === 198 && $networkPlaces($network) === 0, 'A note refused as too large takes no place (' . $brief($response) . ')');
    $stranger = apx_key_pair();
    $refused = apx_receive(apx_request($wrap('Create', $note($poster, 'unsigned'), 'unsigned'), $poster, $stranger['private'], $now, $network), $fetcher, $resolver, $now);
    bts_check($refused['status'] === 401 && $accountPlaces($poster) === 198 && $networkPlaces($network) === 0, 'Nor does a request signed with another key (' . $brief($refused) . ')');
    $first = $note($poster, 'n199');
    $response = $send($wrap('Create', $first, 'n199'), $network);
    bts_check($response['result'] === 'remote_note_cached' && $accountPlaces($poster) === 199 && $networkPlaces($network) === 1, 'Its 199th new note of the day is cached and takes a place, and one of the network\'s (' . $brief($response) . ')');
    $response = $send($wrap('Create', $first, 'n199-again'), $network);
    bts_check($response['result'] === 'remote_note_create_duplicate' && $accountPlaces($poster) === 199, 'A Create of a note the site has caches nothing and takes no place (' . $brief($response) . ')');
    $response = $send(['summary' => 'Sent again.'] + $wrap('Create', $first, 'n199'), $network);
    bts_check($response['result'] === 'duplicate_activity' && $accountPlaces($poster) === 199, 'Nor does the same activity sent again (' . $brief($response) . ')');
    $second = $note($poster, 'n200');
    $response = $send($wrap('Create', $second, 'n200'), $network);
    bts_check($response['result'] === 'remote_note_cached' && $accountPlaces($poster) === 200, 'Its 200th is cached (' . $brief($response) . ')');

    $over = $note($poster, 'n201');
    $activity = $wrap('Create', $over, 'n201');
    $expire($poster);
    $before = $fetches[$poster] ?? 0;
    $response = $send($activity, $network);
    bts_check($response['status'] === 429 && $response['result'] === 'Too many new notes from this actor today. Try again later.' && $cached((string)$over['id']) === [] && !$received((string)$activity['id']),
        'Its 201st is refused with HTTP 429, and nothing of it is stored (' . $brief($response) . ')');
    bts_check(($fetches[$poster] ?? 0) === $before, 'The account is not fetched for it, though the site\'s copy of it is out of date');
    $response = $send($wrap('Create', $over, 'n201-elsewhere'), '198.51.100.71');
    bts_check($response['status'] === 429 && $cached((string)$over['id']) === [], 'From another network too (' . $brief($response) . ')');
    // Its own server may spell its id another way that the database takes for
    // the same: that is another account, which the site can't keep beside it.
    $spelled = 'https://busy.example/users/p' . "\u{00F6}" . 'ster';
    $documents[$spelled] = apx_actor_document($spelled, $keys['public']);
    $response = $send(['actor' => $spelled] + $wrap('Create', $note($poster, 'n201-spelled'), 'n201-spelled'), $network);
    bts_check($response['status'] === 409 && $cached($poster . '/notes/n201-spelled') === [] && ($fetches[$spelled] ?? 0) === 0,
        'One sent under another spelling of its id is refused before anything is fetched, so that doesn\'t get around it (' . $brief($response) . ')');

    $response = $send($wrap('Update', ['content' => '<p>Edited.</p>'] + $first, 'n199-1'), $network);
    bts_check($response['result'] === 'remote_note_updated', 'An Update of a note the site has is taken (' . $brief($response) . ')');
    $response = $send($wrap('Delete', $second, 'n200-1'), $network);
    bts_check($response['result'] === 'remote_note_deleted' && $accountPlaces($poster) === 200, 'So is a Delete, and neither takes a place (' . $brief($response) . ')');
    $response = $send($wrap('Create', $note($neighbour, 'n1'), 'n1'), $network);
    bts_check($response['result'] === 'remote_note_cached' && $networkPlaces($network) === 3, 'Another account the owner follows, on the same network, is taken; the network counts the notes of both (' . $brief($response) . ', ' . $networkPlaces($network) . ' places)');
});

bts_section('One network caches at most 2,000 new notes a day, its followed accounts together', static function () use ($follow, $send, $note, $wrap, $cached, $brief, $accountPlaces, $networkPlaces, $fill): void {
    // Three accounts the owner follows, at addresses of one IPv6 /64.
    $network = '2001:db8:70:1::1';
    $accounts = [];
    foreach (['one', 'two', 'three'] as $index => $name) {
        $accounts[$name] = $follow('https://crowd.example/users/' . $name, '2001:db8:70:1::' . dechex($index + 2));
    }
    // 1,998 new notes from them earlier today.
    $fill('activitypub_new_note', bms_client_network_key($network), 1998);
    $response = $send($wrap('Create', $note($accounts['one'], 'c1'), 'c1'), $network);
    bts_check($response['result'] === 'remote_note_cached', 'The network\'s 1,999th new note of the day is cached (' . $brief($response) . ')');
    $response = $send($wrap('Create', $note($accounts['two'], 'c1'), 'c1'), '2001:db8:70:1::ff');
    bts_check($response['result'] === 'remote_note_cached' && $networkPlaces($network) === 2000, 'Its 2,000th, from another account at another address of the network, is cached (' . $brief($response) . ')');
    $over = $note($accounts['three'], 'c1');
    $response = $send($wrap('Create', $over, 'c1'), '2001:db8:70:1::fe');
    bts_check($response['status'] === 429 && $response['result'] === 'Too many new notes from this network today. Try again later.' && $cached((string)$over['id']) === [] && $accountPlaces($accounts['three']) === 0,
        'Its 2,001st, from a third account, is refused with HTTP 429 and not stored; the account\'s place is given back (' . $brief($response) . ')');
    $response = $send($wrap('Create', $over, 'c1-elsewhere'), '2001:db8:70:2::1');
    bts_check($response['result'] === 'remote_note_cached', 'The third account\'s note is cached from another network (' . $brief($response) . ')');
    $response = $send($wrap('Update', ['content' => '<p>Edited.</p>'] + $note($accounts['one'], 'c1'), 'c1-1'), $network);
    bts_check($response['result'] === 'remote_note_updated', 'An Update of a note the site has is taken from the network (' . $brief($response) . ')');
    $response = $send($wrap('Delete', $note($accounts['two'], 'c1'), 'c1-2'), $network);
    bts_check($response['result'] === 'remote_note_deleted', 'So is a Delete (' . $brief($response) . ')');

    // A published post, with the object followers received, to reply to.
    $owner = (int)bms_db()->query('SELECT id FROM ' . bms_table('users') . " WHERE username = 'owner'")->fetchColumn();
    bms_db()->prepare('INSERT INTO ' . bms_table('posts') . " (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Replied post', 'replied-post', 'published', 'stream', '', 'A post.', '{}', 'Stream', 'stream', 'content/published/replied-post.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
        ->execute([$owner, hash('sha256', 'A post.')]);
    $postId = (int)bms_db()->lastInsertId();
    $postObject = 'https://example.test/activitypub/objects/' . $postId;
    bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_local_objects') . " (post_id, object_uri, object_type, content_hash, publication_generation, published_at, updated_at, created_at) VALUES (?, ?, 'Note', '', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
        ->execute([$postId, $postObject]);
    $response = $send($wrap('Create', $note($accounts['one'], 'reply', ['inReplyTo' => $postObject]), 'reply'), $network);
    bts_check($response['result'] === 'reply_pending' && $networkPlaces($network) === 2000, 'A followed account\'s reply to one of the owner\'s posts is taken as a reply, and takes no place of a note (' . $brief($response) . ')');
});

bts_section('A note cached because its account accepted the owner\'s follow while its request was under way takes its places too', static function () use ($send, $note, $wrap, $cached, $brief, $accountPlaces, $networkPlaces, $fill, $expire, &$documents, &$whileFetching, $keys, $fetcher, $resolver): void {
    // The owner follows an account. Its first note comes in before its
    // acceptance does; the site's copy of the account is out of date, and
    // the acceptance comes in while the site fetches the account again.
    $sendDuring = static function (string $actorUri, string $network) use ($send, $note, $wrap, $expire, &$documents, &$whileFetching, $keys, $fetcher, $resolver): array {
        $documents[$actorUri] = apx_actor_document($actorUri, $keys['public']);
        $followUri = (string)bms_activitypub_follow_remote_actor($actorUri, $fetcher, $resolver)['following']['follow_activity_uri'];
        $expire($actorUri);
        $whileFetching[$actorUri] = static function () use ($send, $actorUri, $followUri): void {
            bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET expires_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE actor_uri = ?')->execute([$actorUri]);
            $accept = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $actorUri . '/accepts/1', 'type' => 'Accept', 'actor' => $actorUri, 'object' => $followUri];
            $response = $send($accept, '203.0.113.99');
            bts_expect($response['result'] === 'following_accepted', 'The account accepts the owner\'s follow (' . bts_show($response) . ')');
        };
        $first = $note($actorUri, 'first');
        return [$send($wrap('Create', $first, 'first'), $network), (string)$first['id']];
    };

    $room = '203.0.113.90';
    $late = 'https://late.example/users/room';
    [$response, $noteId] = $sendDuring($late, $room);
    bts_check($response['result'] === 'remote_note_cached' && $cached($noteId) !== [] && $accountPlaces($late) === 1 && $networkPlaces($room) === 1,
        'From a network with room, the note is cached and takes its places (' . $brief($response) . ', ' . $accountPlaces($late) . ' and ' . $networkPlaces($room) . ' taken)');

    $full = '203.0.113.91';
    $fill('activitypub_new_note', bms_client_network_key($full), 2000);
    $later = 'https://late.example/users/full';
    [$response, $noteId] = $sendDuring($later, $full);
    bts_check($response['status'] === 429 && $cached($noteId) === [] && $accountPlaces($later) === 0 && $networkPlaces($full) === 2000,
        'From a network past its limit, it is refused with HTTP 429 and not cached (' . $brief($response) . ', ' . $networkPlaces($full) . ' taken)');
});

/**
 * Runs $GLOBALS['afn_before_lock'] once, just before the site first writes a
 * note, or locks one it has to write it, as another request would cache the
 * note at that moment.
 */
final class AfnCachedMeanwhile extends PDOStatement
{
    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        $step = $GLOBALS['afn_before_lock'] ?? null;
        if (is_callable($step) && preg_match('/^INSERT INTO \S*activitypub_remote_objects |activitypub_remote_objects WHERE object_uri = :object_uri LIMIT 1 FOR UPDATE$/', $this->queryString) === 1) {
            $GLOBALS['afn_before_lock'] = null;
            $step();
        }
        return parent::execute($params);
    }
}

bts_section('A Create of a note that another request caches while it is under way adds no note, and gives its places back', static function () use ($follow, $note, $wrap, $cached, $brief, $accountPlaces, $networkPlaces, $keys, $fetcher, $resolver, $now): void {
    $network = '203.0.113.110';
    $racer = $follow('https://race.example/users/poster', $network);
    $raced = $note($racer, 'raced');
    $first = $racer . '/creates/raced-first';
    // The account sends the note's Create twice. The first to arrive caches
    // the note just before the second writes it.
    $GLOBALS['afn_before_lock'] = static function () use ($racer, $raced, $first): void {
        $actorId = bts_pdo()->prepare('SELECT id FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri = ?');
        $actorId->execute([$racer]);
        bts_pdo()->prepare('INSERT INTO ' . bms_table('activitypub_remote_objects') . ' (remote_actor_id, actor_uri, object_uri, object_type, source_activity_uri, last_activity_uri,'
            . ' content_html, content_text, content_hash, human_url, metadata_json, lifecycle_state, fetched_at, expires_at, created_at, updated_at)'
            . " VALUES (?, ?, ?, 'Note', ?, ?, '<p>The first Create.</p>', 'The first Create.', ?, NULL, '{}', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 15 MINUTE, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([(int)$actorId->fetchColumn(), $racer, (string)$raced['id'], $first, $first, hash('sha256', '<p>The first Create.</p>')]);
    };
    bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AfnCachedMeanwhile::class, []]);
    try {
        $response = apx_receive(apx_request($wrap('Create', $raced, 'raced-second'), $racer, $keys['private'], $now, $network), $fetcher, $resolver, $now);
    } catch (PDOException $e) {
        // A database that refuses to lock a row changed since the request
        // began (error 1020) fails the request instead; its server sends it
        // again later.
        $response = ['status' => 503, 'result' => 'database error ' . (int)($e->errorInfo[1] ?? 0)];
    } finally {
        bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        $ran = $GLOBALS['afn_before_lock'] === null;
        $GLOBALS['afn_before_lock'] = null;
    }
    bts_expect($ran, 'The first Create caches the note while the second is under way');
    bts_check(in_array($response['result'], ['remote_note_updated', 'database error 1020'], true)
        && ($cached((string)$raced['id'])['source_activity_uri'] ?? '') === $first && $accountPlaces($racer) === 0 && $networkPlaces($network) === 0,
        'The second adds no note, and keeps no places: the note is the first\'s (' . $brief($response) . ', ' . $accountPlaces($racer) . ' and ' . $networkPlaces($network) . ' taken)');
});

bts_section('A new note is stored without holding up another', static function () use ($follow, $note, $cached): void {
    $account = $follow('https://together.example/users/tess', '198.51.100.94');
    $actor = bms_activitypub_remote_actor_row($account);
    $db = bms_db_config();
    $other = new PDO(bms_db_dsn($db), (string)($db['user'] ?? ''), (string)($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
    /** Store a note through the second connection, as another request does. */
    $elsewhere = static function (string $suffix, string $actorUri, string $state = 'active') use ($other, $account): void {
        $other->prepare('INSERT INTO ' . bms_table('activitypub_remote_objects') . " (remote_actor_id, actor_uri, object_uri, object_type, source_activity_uri, last_activity_uri, content_html, content_text, content_hash, metadata_json, lifecycle_state, fetched_at, expires_at, created_at, updated_at) VALUES (1, ?, ?, 'Note', 'https://together.example/elsewhere', 'https://together.example/elsewhere', '<p>Theirs.</p>', 'Theirs.', '', '{}', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$actorUri, $account . '/notes/' . $suffix, $state]);
    };
    bms_db()->beginTransaction();
    try {
        $stored = bms_activitypub_store_remote_object($note($account, 'first'), $actor, $account . '/creates/first');
        $started = microtime(true);
        $outcome = 'stored';
        try {
            $elsewhere('second', $account);
        } catch (PDOException $e) {
            $outcome = 'not stored: ' . $e->getMessage();
        }
        $waited = microtime(true) - $started;
        bts_check($stored['content_text'] === 'Note first.' && $outcome === 'stored' && $waited < 0.5, 'While one is being stored, a second one is stored at once (' . $outcome . ', after ' . number_format($waited, 2) . ' s)');
    } finally {
        bms_db()->rollBack();
    }
    // The same note, stored by another request after this one began.
    $got = [];
    foreach (['here by now' => [$account, 'active'], 'deleted by now' => [$account, 'deleted'], 'blocked by now' => [$account, 'blocked'], 'another account\'s' => ['https://together.example/users/other', 'active']] as $what => [$actorUri, $state]) {
        $suffix = 'same-' . count($got);
        bms_db()->beginTransaction();
        try {
            bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_remote_objects'))->fetchColumn();
            $elsewhere($suffix, $actorUri, $state);
            $row = bms_activitypub_store_remote_object($note($account, $suffix), $actor, $account . '/creates/' . $suffix);
            bms_db()->commit();
            $result = 'kept as it is now, and ' . ($row['source_activity_uri'] === 'https://together.example/elsewhere' ? 'the other one\'s' : 'this one\'s');
        } catch (Throwable $e) {
            bms_db()->rollBack();
            $result = $e->getMessage();
        }
        $got[$what] = $result . ': ' . $cached($account . '/notes/' . $suffix)['content_text'];
    }
    bts_check_same($got, ['here by now' => 'kept as it is now, and the other one\'s: Note same-0.', 'deleted by now' => 'A deleted remote object cannot be resurrected.: Theirs.', 'blocked by now' => 'A blocked remote object cannot be restored.: Theirs.',
        'another account\'s' => 'A remote object cannot change owning actors.: Theirs.'], 'One that another request stored meanwhile');
});

bts_section('A note that answers something without an https: address is kept, without that link', static function () use ($follow, $send, $note, $wrap, $cached, $accountPlaces, $networkPlaces): void {
    $account = $follow('https://answers.example/users/ana', '198.51.100.90');
    $metadata = static fn(string $id): array => (array)json_decode((string)($cached($id)['metadata_json'] ?? ''), true);
    $asks = ['http' => 'http://old.example/notes/1', 'HTTP, as an object' => ['type' => 'Note', 'id' => 'HTTP://old.example/notes/2'], 'https' => 'https://other.example/notes/3', 'letters past ASCII' => 'https://other.example/notes/Überfahrt', 'nothing' => null,
        'tag' => 'tag:old.example,2020-01-02:notes/5', 'urn' => 'urn:uuid:6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'at, as an object' => ['id' => 'at://did:plc:abc/app.bsky.feed.post/7'], 'no address at all' => 'notes/8'];
    $got = [];
    foreach ($asks as $what => $inReplyTo) {
        $suffix = 'answer-' . count($got);
        $answer = $send($wrap('Create', $note($account, $suffix, $inReplyTo === null ? [] : ['inReplyTo' => $inReplyTo]), $suffix), '198.51.100.90');
        $id = $account . '/notes/' . $suffix;
        $row = bms_activitypub_following_presentation_row($cached($id) + ['object_uri' => $id]);
        $got[$what] = [$answer['status'], $answer['result'], $metadata($id)['inReplyTo'] ?? null, $row['in_reply_to'], $row['in_reply_to_label']];
    }
    bts_check_same($got, [
        'http' => [202, 'remote_note_cached', '', '', ''],
        'HTTP, as an object' => [202, 'remote_note_cached', '', '', ''],
        'https' => [202, 'remote_note_cached', 'https://other.example/notes/3', 'https://other.example/notes/3', 'a post on other.example'],
        'letters past ASCII' => [202, 'remote_note_cached', 'https://other.example/notes/Überfahrt', 'https://other.example/notes/%C3%9Cberfahrt', 'a post on other.example'],
    ] + array_fill_keys(['nothing', 'tag', 'urn', 'at, as an object', 'no address at all'], [202, 'remote_note_cached', '', '', '']), 'Each is taken, and says what it answers where that can be linked');
    bts_check($accountPlaces($account) === 9, 'Each takes one of the account\'s places (' . $accountPlaces($account) . ')');
    // An Update of one, and one from an account nobody here follows.
    $update = $send($wrap('Update', $note($account, 'answer-0', ['inReplyTo' => 'http://old.example/notes/1', 'content' => '<p>Changed.</p>']), 'answer-0'), '198.51.100.90');
    bts_check($update['result'] === 'remote_note_updated' && $cached($account . '/notes/answer-0')['content_text'] === 'Changed.', 'An Update of such a note changes it (' . bts_show($update) . ')');
    $bad = $send($wrap('Create', $note($account, 'answer-bad', ['inReplyTo' => 'https://user:word@other.example/notes/4']), 'answer-bad'), '198.51.100.90');
    bts_check($bad['status'] === 400 && $cached($account . '/notes/answer-bad') === [], 'One that names an address no ID can be is refused, as before (' . bts_show($bad) . ')');
});

bts_section('A note its server doesn\'t give out again is liked by the copy the site has', static function () use ($follow, $send, $note, $wrap, $cached, &$documents, &$fetches, $fetcher, $resolver): void {
    $account = $follow('https://quiet.example/users/uma', '198.51.100.91');
    $followers = ['to' => [$account . '/followers']];
    $id = static fn(int $number): string => $account . '/notes/quiet-' . $number;
    // Its server answers 404 for each but two: one of which it says 410, and one it can't give out just now.
    $asked = static fn(string $url): array => match ($url) {
        $id(4) => throw new BmsActivityPubSecurityException('The remote actor document was not available.', 410),
        $id(6) => throw new BmsActivityPubSecurityException('The remote actor document was not available.', 502),
        default => $fetcher($url),
    };
    /** Like or boost a note: whom the activity is for, or why not. */
    $act = static function (string $type, string $objectUri) use ($asked, $resolver): string {
        try {
            $result = bms_activitypub_owner_interact($type, $objectUri, $asked, $resolver);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        $payload = bms_db()->prepare('SELECT payload_json FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ?');
        $payload->execute([(int)$result['delivery_id']]);
        $sent = (array)json_decode((string)$payload->fetchColumn(), true);
        return $result['interaction']['state'] . ', for ' . implode(' and ', array_merge((array)($sent['to'] ?? []), (array)($sent['cc'] ?? []))) . ', of ' . basename((string)($sent['object'] ?? ''));
    };
    $got = [];
    foreach (['to its followers' => $followers, 'to the owner alone' => ['to' => ['https://example.test/activitypub/actor']], 'kept by an earlier version, which didn\'t say whom it was for' => $followers, 'to the public' => [], 'gone from its server' => $followers, 'deleted here' => $followers, 'to the public, by a server that is away' => []] as $what => $addresses) {
        $number = count($got);
        $send($wrap('Create', $note($account, 'quiet-' . $number, $addresses), 'quiet-' . $number), '198.51.100.91');
        // The 15 minutes its copy is good for are over.
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_objects') . ' SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)' . ($number === 2 ? ", metadata_json = '{}'" : '') . ($number === 5 ? ", lifecycle_state = 'deleted'" : '') . ' WHERE object_uri = ?')->execute([$id($number)]);
        $got[$what] = [$act('Like', $id($number)), $act('Announce', $id($number))];
    }
    $missing = 'This post is gone from its server.';
    // A server answers that it has none too where it doesn't show one that isn't for everyone.
    $notShown = 'This post is gone from its server, or its server does not show it to this site.';
    $liked = static fn(int $number): string => 'active, for ' . $account . ', of quiet-' . $number;
    bts_check_same($got, ['to its followers' => [$liked(0), $notShown], 'to the owner alone' => [$liked(1), $notShown], 'kept by an earlier version, which didn\'t say whom it was for' => [$liked(2), $notShown], 'to the public' => [$missing, $missing],
        'gone from its server' => [$missing, $missing], 'deleted here' => [$missing, $missing], 'to the public, by a server that is away' => array_fill(0, 2, 'This post could not be read from its server. Try again later.')], 'A like and a boost of one that was sent');
    bts_check(($fetches[$id(0)] ?? 0) === 2 && ($fetches[$id(5)] ?? 0) === 0, 'Its server is asked first, but for one that is deleted here');
    // Its server gives it out: that is what counts.
    $documents[$id(0)] = $note($account, 'quiet-0', $followers + ['content' => '<p>As it is now.</p>']);
    $act('Like', $id(0));
    bts_check($cached($id(0))['content_text'] === 'As it is now.', 'Given out again, it is kept as it is now');
});

bts_section('A note its server doesn\'t give out again is answered by the copy the site has', static function () use ($follow, $send, $note, $wrap, $cached, &$documents, &$fetches, $fetcher, $resolver): void {
    $account = $follow('https://quiet.example/users/vera', '198.51.100.92');
    $follow('https://friends.example/users/finn', '198.51.100.93');
    $followers = ['to' => [$account . '/followers']];
    $id = static fn(int $number): string => $account . '/notes/hushed-' . $number;
    $asked = static fn(string $url): array => match ($url) {
        $id(4) => throw new BmsActivityPubSecurityException('The remote actor document was not available.', 410),
        $id(6) => throw new BmsActivityPubSecurityException('The remote actor document was not available.', 502),
        default => $fetcher($url),
    };
    /** Answer a note, as Quick Post saves it: whom the answer is for, what it answers and the servers it goes to, or why not. */
    $answer = static function (string $objectUri, string $slug, string $section = 'published') use ($asked, $resolver): array {
        $page = bms_parse_markdown_string(bms_build_markdown_document([
            'title' => $slug, 'slug' => $slug, 'status' => 'published', 'content_type' => 'stream', 'date' => gmdate('Y-m-d'), 'description' => '',
            'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s'),
        ], 'An answer.'));
        try {
            $postId = bms_activitypub_save_owner_reply_post($page, $section, $slug . '.md', 1, $objectUri, $asked, $resolver);
        } catch (Throwable $e) {
            return [$e->getMessage()];
        }
        $sent = bms_db()->prepare('SELECT e.payload_json, d.inbox_url FROM ' . bms_table('activitypub_deliveries') . ' d INNER JOIN ' . bms_table('activitypub_publication_events') . " e ON e.id = d.event_id WHERE d.delivery_type = 'publication' AND e.post_id = ? ORDER BY d.inbox_url");
        $sent->execute([$postId]);
        $rows = $sent->fetchAll(PDO::FETCH_ASSOC);
        $activity = (array)json_decode((string)($rows[0]['payload_json'] ?? ''), true);
        $object = (array)($activity['object'] ?? []);
        return ['type' => $activity['type'] ?? '', 'to' => $object['to'] ?? null, 'cc' => $object['cc'] ?? null, 'answers' => basename((string)($object['inReplyTo'] ?? bms_activitypub_reply_target_for_post($postId)['in_reply_to_uri'] ?? '')),
            'names' => array_column((array)($object['tag'] ?? []), 'href'), 'servers' => array_column($rows, 'inbox_url')];
    };
    $got = $within = [];
    $kinds = ['to its followers' => $followers, 'to the owner alone' => ['to' => ['https://example.test/activitypub/actor']], 'kept by an earlier version, which didn\'t say whom it was for' => $followers, 'to the public' => [], 'gone from its server' => $followers, 'deleted here' => $followers, 'to the public, by a server that is away' => []];
    foreach ($kinds as $what => $addresses) {
        $number = count($got);
        $response = $send($wrap('Create', $note($account, 'hushed-' . $number, $addresses), 'hushed-' . $number), '198.51.100.92');
        bts_expect($response['result'] === 'remote_note_cached', 'The note ' . $what . ' is taken (' . bts_show($response) . ')');
        $within[$what] = $answer($id($number), 'within-' . $number);
        // The 15 minutes its copy is good for are over.
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_objects') . ' SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)' . ($number === 2 ? ", metadata_json = '{}'" : '') . ($number === 5 ? ", lifecycle_state = 'deleted'" : '') . ' WHERE object_uri = ?')->execute([$id($number)]);
        $got[$what] = $answer($id($number), 'after-' . $number);
    }
    bts_check($within['to its followers']['answers'] === 'hushed-0' && $within['to its followers']['names'] === [$account] && in_array($account, (array)$within['to its followers']['cc'], true) && $within['to its followers']['servers'] !== [],
        'Within the 15 minutes, an answer names its writer, and goes to their server (' . bts_show($within['to its followers']) . ')');
    $expected = array_replace($within, ['to the public' => ['This post is gone from its server.'], 'gone from its server' => ['This post is gone from its server.'], 'deleted here' => ['This post is gone from its server.'], 'to the public, by a server that is away' => ['This post could not be read from its server. Try again later.']]);
    bts_check_same($got, $expected, 'After them, an answer to one that was sent');
    bts_check($answer($id(0), 'later-draft', 'drafts')['answers'] === 'hushed-0', 'One saved as a draft answers it too');
    bms_activitypub_block_actor($account);
    bts_check(count($answer($id(1), 'to-a-blocked-one')) === 1, 'Not one by an account the owner has blocked since');
});

bts_section('A note whose link is longer than 500 bytes is kept, and links to its id', static function () use ($follow, $send, $note, $wrap, $cached, $brief, &$documents, $fetcher, $resolver): void {
    $network = '203.0.113.120';
    $writer = $follow('https://links.example/users/writer', $network);
    // The link the note gives, its url, of $bytes bytes.
    $linked = static fn(string $suffix, int $bytes): array => $note($writer, $suffix, ['url' => apx_sized('https://links.example/@writer/' . $suffix . '/', $bytes)]);

    $fits = $linked('fits', 500);
    $response = $send($wrap('Create', $fits, 'fits'), $network);
    bts_check($response['result'] === 'remote_note_cached' && ($cached((string)$fits['id'])['human_url'] ?? '') === $fits['url'], 'A note whose link is 500 bytes is cached with its link (' . $brief($response) . ')');
    foreach ([501, 2048] as $bytes) {
        $long = $linked('long-' . $bytes, $bytes);
        $response = $send($wrap('Create', $long, 'long-' . $bytes), $network);
        $row = $cached((string)$long['id']);
        bts_check($response['status'] === 202 && ($row['human_url'] ?? '') === $long['id'], 'A note whose link is ' . number_format($bytes) . ' bytes is cached, and links to its id (' . $brief($response) . '; ' . $brief($row['human_url'] ?? null) . ')');
    }
    $response = $send($wrap('Update', ['url' => apx_sized('https://links.example/@writer/fits/', 501), 'content' => '<p>Edited.</p>'] + $fits, 'fits-1'), $network);
    $row = $cached((string)$fits['id']);
    bts_check($response['result'] === 'remote_note_updated' && ($row['content_html'] ?? '') === '<p>Edited.</p>' && ($row['human_url'] ?? '') === $fits['id'], 'An Update that gives it a link of 501 bytes is taken, and the note links to its id (' . $brief($response) . ')');

    // The owner likes, boosts and replies to notes the site fetches, each
    // with a link of 501 bytes.
    foreach (['Like', 'Announce'] as $type) {
        $target = $linked('owner-' . strtolower($type), 501);
        $documents[(string)$target['id']] = $target;
        try {
            $result = bms_activitypub_owner_interact($type, (string)$target['id'], $fetcher, $resolver);
            $error = '';
        } catch (Throwable $e) {
            $result = [];
            $error = get_class($e) . ': ' . bms_public_safe_exception_notice($e, 'The Following action could not be completed.');
        }
        bts_check((string)($result['interaction']['state'] ?? '') === 'active' && ($cached((string)$target['id'])['human_url'] ?? '') === $target['id'],
            'The owner\'s ' . ($type === 'Like' ? 'like' : 'boost') . ' of such a note is stored, and the note links to its id' . ($error !== '' ? ' (' . $error . ')' : ''));
    }
    // The reply checks the note's address before anything else, so its
    // account is at an address, which needs no name to be looked up.
    $neighbour = $follow('https://93.184.216.34/users/linked', $network);
    $target = $note($neighbour, 'owner-reply', ['url' => apx_sized('https://93.184.216.34/@linked/owner-reply/', 501)]);
    $documents[(string)$target['id']] = $target;
    try {
        // The fetch the owner's reply makes, here through the local fetcher,
        // then the reply, as Quick Post saves it.
        bms_activitypub_fetch_remote_object((string)$target['id'], true, $fetcher, $resolver);
        $page = bms_parse_markdown_string(bms_build_markdown_document([
            'title' => 'followed-notes-reply', 'slug' => 'followed-notes-reply', 'status' => 'published', 'content_type' => 'stream',
            'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s'),
        ], 'A reply to a note with a long link.'));
        $postId = bms_activitypub_save_owner_reply_post($page, 'published', 'followed-notes-reply.md', 1, (string)$target['id']);
        $error = '';
    } catch (Throwable $e) {
        $postId = 0;
        $error = get_class($e) . ': ' . bms_public_safe_exception_notice($e, 'The reply could not be saved.');
    }
    $replyTarget = $postId > 0 ? bms_activitypub_reply_target_for_post($postId) : null;
    bts_check(is_array($replyTarget) && (string)$replyTarget['in_reply_to_uri'] === $target['id'] && ($cached((string)$target['id'])['human_url'] ?? '') === $target['id'],
        'The owner\'s reply to such a note is saved and attached to it, and the note links to its id' . ($error !== '' ? ' (' . $error . ')' : ''));
});

bts_finish('ActivityPub followed notes test');
