<?php
/**
 * ActivityPub inbox growth: database regression test (Work 66C).
 *
 * With ActivityPub on, the inbox keeps a receipt of every activity a remote
 * actor sends. This test sends signed activities to a disposable install,
 * in process. The actor fetcher, the DNS resolver and the transport that
 * sends follower responses are local fixtures: nothing leaves the machine.
 *
 * Covers:
 * - every activity type counts toward one limit per actor, 120 in ten
 *   minutes, and one per network, 300 in ten minutes, whatever the actors;
 *   types the inbox does not act on are counted too;
 * - one network sends at most 20,000 activities a day, of every type and
 *   from actors the site knows too; past that, 429; a request that does
 *   not authenticate, or a duplicate, takes no place;
 * - an activity of a type the inbox does not act on keeps only its id, its
 *   type and the hash of its body; so does a Like, which nothing reads
 *   later (Work 69; scripts/activitypub-inbox-receipts-test.php covers what
 *   each type keeps);
 * - the scheduled task removes receipts older than 30 days, except a
 *   follower's Follow and a remote reply's Create;
 * - a follower has one Accept or Reject waiting to be sent, the newest, and
 *   only that one is sent.
 *
 * BMS_ACTIVITYPUB_INBOX_GROWTH_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apgrowth_ci_* tables are created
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

$source = (string)getenv('BMS_ACTIVITYPUB_INBOX_GROWTH_TEST_SOURCE') ?: dirname(__DIR__);

apx_install($source, 'apgrowth');
$keys = apx_key_pair();
$documents = [];
$fetcher = static function (string $url) use (&$documents): array {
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
$send = static fn(array $activity, string $address): array => apx_receive(apx_request($activity, (string)$activity['actor'], $keys['private'], $now, $address), $fetcher, $resolver, $now);
// A type the inbox does not act on, with a long text.
$flag = static fn(string $actorUri, string $suffix): array => [
    '@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $actorUri . '/flags/' . $suffix, 'type' => 'Flag',
    'actor' => $actorUri, 'object' => 'https://example.test/activitypub/actor', 'content' => str_repeat('A long report. ', 1000),
];
$follow = static fn(string $actorUri, string $suffix): array => [
    '@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $actorUri . '/follows/' . $suffix, 'type' => 'Follow',
    'actor' => $actorUri, 'object' => 'https://example.test/activitypub/actor',
];
$receipt = static function (string $activityUri): array {
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE activity_uri = :uri');
    $stmt->execute(['uri' => $activityUri]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};
$responses = static function (string $actorUri): array {
    $stmt = bms_db()->prepare("SELECT d.status, d.activity_uri, JSON_UNQUOTE(JSON_EXTRACT(d.payload_json, '$.type')) AS type FROM " . bms_table('activitypub_deliveries') . " d WHERE d.delivery_type = 'follower_response' AND d.inbox_url = :inbox ORDER BY d.id ASC");
    $stmt->execute(['inbox' => apx_inbox($actorUri)]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
};
$current = static function (string $actorUri): string {
    $stmt = bms_db()->prepare('SELECT response_activity_uri FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = :actor');
    $stmt->execute(['actor' => $actorUri]);
    return (string)$stmt->fetchColumn();
};

bts_section('Every activity type counts toward one limit per actor', static function () use ($actor, $send, $flag): void {
    $reporter = $actor('https://flags.example/users/reporter');
    $taken = [];
    for ($index = 1; $index <= 120; $index++) {
        $response = $send($flag($reporter, 'f' . $index), '203.0.113.10');
        $taken[$response['status']] = ($taken[$response['status']] ?? 0) + 1;
    }
    bts_check($taken === [202 => 120], '120 Flag activities from one actor in ten minutes are taken (' . bts_show($taken) . ')');
    $over = $send($flag($reporter, 'f121'), '203.0.113.11');
    bts_check($over['status'] === 429, 'Its 121st, though from another network, is refused with HTTP 429 (' . bts_show($over) . ')');
    $other = $actor('https://flags.example/users/other');
    bts_check($send($flag($other, 'f1'), '203.0.113.10')['status'] === 202, 'Another actor on the same host and network is taken');
});

bts_section('Every activity type counts toward one limit per network, whatever the actors', static function () use ($actor, $send, $flag): void {
    // Three actors, from addresses of one IPv6 /64.
    $taken = 0;
    foreach (['first', 'second', 'third'] as $name) {
        $actorUri = $actor('https://crowd.example/users/' . $name);
        for ($index = 1; $index <= 100; $index++) {
            $taken += $send($flag($actorUri, 'n' . $index), '2001:db8:66c:7::' . dechex($index))['status'] === 202 ? 1 : 0;
        }
    }
    bts_check($taken === 300, '300 activities from three actors on one network in ten minutes are taken (' . $taken . ')');
    $fourth = $actor('https://crowd.example/users/fourth');
    $over = $send($flag($fourth, 'n1'), '2001:db8:66c:7::ffff');
    bts_check($over['status'] === 429, 'The network\'s 301st, from a fourth actor, is refused with HTTP 429 (' . bts_show($over) . ')');
    bts_check($send($flag($fourth, 'n2'), '2001:db8:66c:8::1')['status'] === 202, 'The fourth actor is taken from another network');
});

bts_section('One network sends at most 20,000 activities a day, whatever their types and actors', static function () use ($actor, $send, $flag, $follow, $fetcher, $resolver, $now): void {
    $known = $actor('https://busy.example/users/known');
    bts_expect($send($flag($known, 'd0'), '198.51.100.200')['status'] === 202, 'An actor is first seen from another network');
    // The network's places for the day, 19,998 of them taken earlier today.
    $network = '203.0.113.50';
    $key = bms_throttle_key('activitypub_inbound_network_day', 1, bms_client_network_key($network));
    $insert = 'INSERT INTO ' . bms_table('throttle_hits') . ' (bucket, key_one, succeeded, hit_at, expires_at) VALUES ';
    foreach (array_merge(array_fill(0, 19, 1000), [998]) as $rows) {
        bms_db()->exec($insert . implode(', ', array_fill(0, $rows, "('activitypub_inbound_network_day', " . bms_db()->quote($key) . ", 0, UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP() + INTERVAL 23 HOUR)")));
    }
    $places = static function () use ($key): int {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('throttle_hits') . " WHERE bucket = 'activitypub_inbound_network_day' AND key_one = ?");
        $stmt->execute([$key]);
        return (int)$stmt->fetchColumn();
    };
    $like = static fn(string $suffix): array => ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $known . '/likes/' . $suffix, 'type' => 'Like', 'actor' => $known, 'object' => 'https://example.test/activitypub/objects/999'];

    bts_check($send($like('d1'), $network)['status'] === 202, 'Its 19,999th activity of the day, a Like, is taken');
    // A request that does not authenticate, and a duplicate, give their places back.
    $stranger = apx_key_pair();
    $refused = apx_receive(apx_request($flag($known, 'unsigned'), $known, $stranger['private'], $now, $network), $fetcher, $resolver, $now);
    bts_check($refused['status'] === 401, 'A request signed with another key is refused (' . bts_show($refused) . ')');
    // The same Like again, in a request of its own.
    bts_check($send(['summary' => 'Sent again.'] + $like('d1'), $network)['status'] === 202 && $places() === 19999, 'A duplicate is taken, and neither takes a place (' . number_format($places()) . ' places)');
    bts_check($send($flag($known, 'd2'), $network)['status'] === 202, 'Its 20,000th, a Flag, is taken');

    $over = $send($follow($known, 'd3'), $network);
    bts_check($over['status'] === 429, 'Its 20,001st, a Follow from an actor the site knows, is refused with HTTP 429 (' . bts_show($over) . ')');
    $new = $actor('https://busy.example/users/new');
    $over = $send($flag($new, 'd1'), $network);
    $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri = ?');
    $stmt->execute([$new]);
    bts_check($over['status'] === 429 && (int)$stmt->fetchColumn() === 0, 'So is an activity from a new actor, which is not stored (' . bts_show($over) . ')');
    bts_check($send($follow($known, 'd4'), '203.0.113.51')['status'] === 202, 'The actor is taken from another network');
});

bts_section('A type the inbox does not act on keeps only its id, its type and its hash', static function () use ($actor, $send, $flag, $receipt): void {
    $reporter = 'https://flags.example/users/reporter';
    $stored = $receipt($reporter . '/flags/f1');
    $body = (string)json_encode($flag($reporter, 'f1'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    bts_check(($stored['activity_type'] ?? '') === 'Flag' && hash_equals(hash('sha256', $body), (string)($stored['body_hash'] ?? '')), 'The Flag\'s receipt has its id, its type and the hash of its body');
    bts_check(($stored['activity_json'] ?? null) === '', 'The Flag\'s receipt keeps none of its JSON (' . strlen((string)($stored['activity_json'] ?? '')) . ' bytes)');
    $fan = $actor('https://likes.example/users/fan');
    $like = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $fan . '/likes/1', 'type' => 'Like', 'actor' => $fan, 'object' => 'https://example.test/activitypub/objects/999'];
    bts_check($send($like, '203.0.113.20')['status'] === 202, 'A Like is taken');
    $liked = $receipt($fan . '/likes/1');
    bts_check(($liked['activity_type'] ?? '') === 'Like' && ($liked['activity_json'] ?? null) === '', 'The Like\'s receipt keeps its id, its type and its hash, and none of its JSON, which nothing reads later');
});

bts_section('The scheduled task removes receipts older than 30 days, except those a follower or a reply still reads', static function () use ($actor, $send, $follow, $flag, $receipt): void {
    $reader = $actor('https://follow.example/users/reader');
    bts_expect($send($follow($reader, 'old'), '203.0.113.30')['status'] === 202, 'A Follow is taken');
    $writer = $actor('https://reply.example/users/writer');
    bts_expect($send($flag($writer, 'reply'), '203.0.113.31')['status'] === 202, 'An activity a reply will name is taken');
    $replyReceipt = (int)($receipt($writer . '/flags/reply')['id'] ?? 0);
    bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_remote_replies') . ' (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, in_reply_to_uri, content_html, content_text, content_hash, created_at, updated_at) VALUES (1, :actor, :object, :created, :last, :created_receipt, :last_receipt, 1, 1, :target, :parent, \'\', \'\', :hash, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
        ->execute(['actor' => $writer, 'object' => $writer . '/notes/1', 'created' => $writer . '/flags/reply', 'last' => $writer . '/flags/reply', 'created_receipt' => $replyReceipt, 'last_receipt' => $replyReceipt,
            'target' => 'https://example.test/activitypub/objects/1', 'parent' => 'https://example.test/activitypub/objects/1', 'hash' => hash('sha256', '')]);

    $reporter = 'https://flags.example/users/reporter';
    $old = [$reporter . '/flags/f1', $reporter . '/flags/f2', $reporter . '/flags/f3', $reader . '/follows/old', $writer . '/flags/reply'];
    $age = bms_db()->prepare('UPDATE ' . bms_table('activitypub_inbox_receipts') . ' SET received_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL :days DAY) WHERE activity_uri = :uri');
    foreach ($old as $uri) {
        $age->execute(['days' => 31, 'uri' => $uri]);
    }
    $age->execute(['days' => 29, 'uri' => $reporter . '/flags/f4']);

    $handlers = bms_scheduled_task_handlers();
    $result = isset($handlers['activitypub_receipts']) ? ($handlers['activitypub_receipts']['handler'])(['source' => 'manual']) : null;
    bts_check(is_array($result) && ($result['count'] ?? null) === 3 && ($result['message'] ?? '') === 'Removed 3 inbox receipts older than 30 days.', 'The task "ActivityPub inbox receipts" removes three receipts (' . bts_show($result) . ')');
    bts_check($receipt($reporter . '/flags/f1') === [] && $receipt($reporter . '/flags/f3') === [], 'The receipts 31 days old are gone');
    bts_check($receipt($reporter . '/flags/f4') !== [], 'A receipt 29 days old is kept');
    bts_check($receipt($reader . '/follows/old') !== [], 'A follower\'s Follow is kept, though 31 days old');
    bts_check($receipt($writer . '/flags/reply') !== [], 'The receipt a remote reply names is kept, though 31 days old');
    $again = isset($handlers['activitypub_receipts']) ? ($handlers['activitypub_receipts']['handler'])(['source' => 'manual']) : null;
    bts_check(is_array($again) && ($again['count'] ?? null) === 0 && ($again['message'] ?? '') === 'No inbox receipts were older than 30 days.', 'Run again, it removes none (' . bts_show($again) . ')');
});

bts_section('A follower has one Accept or Reject waiting to be sent: the newest', static function () use ($actor, $send, $follow, $responses, $current, $resolver): void {
    apx_setting('activitypub_follow_policy', 'automatic');
    $eager = $actor('https://follow.example/users/eager');
    foreach (['1', '2', '3'] as $suffix) {
        $response = $send($follow($eager, $suffix), '203.0.113.40');
        bts_expect($response['result'] === 'follow_accepted', 'Follow ' . $suffix . ' is accepted (' . bts_show($response) . ')');
    }
    $queued = $responses($eager);
    bts_check(array_column($queued, 'status') === ['superseded', 'superseded', 'pending'], 'Three Follows leave one Accept waiting, the newest (' . bts_show(array_column($queued, 'status')) . ')');
    bts_check(($queued[2]['activity_uri'] ?? '') === $current($eager), 'It is the follower\'s current response');

    apx_setting('activitypub_follow_policy', 'manual');
    $patient = $actor('https://follow.example/users/patient');
    $response = $send($follow($patient, '1'), '203.0.113.41');
    bts_expect($response['result'] === 'follow_pending', 'A Follow waits for approval (' . bts_show($response) . ')');
    $followerId = (int)(bms_db()->query('SELECT id FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = ' . bms_db()->quote($patient))->fetchColumn());
    foreach (['approve', 'reject', 'approve'] as $action) {
        bms_activitypub_moderate_follower($followerId, $action);
    }
    $queued = $responses($patient);
    $waiting = array_values(array_filter($queued, static fn(array $row): bool => $row['status'] === 'pending'));
    bts_check(count($waiting) === 1 && ($waiting[0]['type'] ?? '') === 'Accept' && ($waiting[0]['activity_uri'] ?? '') === $current($patient), 'Approve, reject and approve again leave one response waiting, the Accept (' . bts_show($queued) . ')');

    // An earlier response sent back to the queue, as one that failed while
    // it was being sent, is not sent once it is no longer current.
    bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry' WHERE inbox_url = :inbox AND delivery_type = 'follower_response' ORDER BY id ASC LIMIT 1")->execute(['inbox' => apx_inbox($eager)]);
    $sent = [];
    $transport = static function (array $target, array $options) use (&$sent): array {
        $sent[] = (string)(json_decode((string)($options['body'] ?? ''), true)['id'] ?? '');
        return ['status' => 202, 'headers' => [], 'body' => ''];
    };
    $run = bms_activitypub_run_response_deliveries(20, $transport, $resolver);
    sort($sent);
    $expected = [$current($eager), $current($patient)];
    sort($expected);
    bts_check($sent === $expected, 'The runner sends each follower\'s current response and nothing else (' . bts_show(['sent' => $sent, 'run' => $run['message'] ?? '']) . ')');
});

bts_finish('ActivityPub inbox growth test');
