<?php
/**
 * ActivityPub remote actors: database regression test (Work 69).
 *
 * With ActivityPub on, the inbox fetches the profile of each remote actor it
 * has not seen and keeps it. This test sends signed activities to a
 * disposable install, in process. The actor fetcher and the DNS resolver
 * are local fixtures: nothing leaves the machine.
 *
 * Covers:
 * - a network past its limit, 300 activities in ten minutes, gets 429
 *   before the site fetches or stores a new actor's profile;
 * - a stored profile keeps only what the site reads from it, the avatar
 *   and the signature algorithms, and the site reads them as from the
 *   whole document; with the name, the inboxes and the key, it is at most
 *   16 KiB, and a profile whose kept parts are larger, its key included,
 *   is refused;
 * - one network adds at most 5,000 new actors a day; past that, 429, while
 *   actors the site knows keep working, a new key included;
 * - the scheduled task ActivityPub remote actors removes an actor nothing
 *   refers to 30 days after it was last fetched, keeps a deleted or blocked
 *   actor's row with its profile cleared, and brings profiles stored whole
 *   down to what the site keeps, a batch at a time, while the Following
 *   page, the followers and the deliveries read the same; a row stored
 *   with a key larger than that loses it and is fetched again.
 *
 * BMS_ACTIVITYPUB_REMOTE_ACTORS_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apactors_ci_* tables are created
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

$source = (string)getenv('BMS_ACTIVITYPUB_REMOTE_ACTORS_TEST_SOURCE') ?: dirname(__DIR__);

$root = apx_install($source, 'apactors');
require_once $root . '/_bonumark_stream/app/following.php';
$keys = apx_key_pair();
$documents = [];
$fetches = [];
$fetcher = static function (string $url) use (&$documents, &$fetches): array {
    $fetches[$url] = ($fetches[$url] ?? 0) + 1;
    if (isset($documents[$url])) {
        return ['document' => $documents[$url], 'url' => $url];
    }
    throw new BmsActivityPubSecurityException('The remote actor document was not available.', 404);
};
$resolver = static fn(string $host): array => ['93.184.216.34'];
$now = time();

/**
 * A profile as servers send them, with an avatar, the RFC 9421 signature
 * algorithm, and $padding bytes of fields the site never reads.
 */
function rax_profile(string $actorUri, string $publicKey, int $padding = 0): array
{
    $document = apx_actor_document($actorUri, $publicKey);
    $document['icon'] = ['type' => 'Image', 'mediaType' => 'image/png', 'url' => 'https://media.example/avatars/' . substr(hash('sha256', $actorUri), 0, 12) . '.png'];
    $document['endpoints'] = ['signatureAlgorithms' => ['rfc9421']];
    if ($padding > 0) {
        $document['attachment'] = [['type' => 'PropertyValue', 'name' => 'About', 'value' => str_repeat('A long profile field. ', intdiv($padding, 22) + 1)]];
    }
    return $document;
}

$actor = static function (string $actorUri, int $padding = 0, ?array $document = null) use (&$documents, $keys): string {
    $documents[$actorUri] = $document ?? rax_profile($actorUri, $keys['public'], $padding);
    return $actorUri;
};
$flag = static fn(string $actorUri, string $suffix): array => [
    '@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $actorUri . '/flags/' . $suffix, 'type' => 'Flag',
    'actor' => $actorUri, 'object' => 'https://example.test/activitypub/actor',
];
$send = static fn(array $activity, string $address, ?string $privateKey = null): array => apx_receive(apx_request($activity, (string)$activity['actor'], $privateKey ?? $keys['private'], $now, $address), $fetcher, $resolver, $now);
$stored = static function (string $actorUri): array {
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri = :uri');
    $stmt->execute(['uri' => $actorUri]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};
$keptKeys = static function (array $row): array {
    $document = json_decode((string)($row['document_json'] ?? ''), true);
    return is_array($document) ? array_keys($document) : ['(not JSON)'];
};
// What a row keeps of a profile: its own columns and the JSON of the rest.
$keptBytes = static function (array $row): int {
    $bytes = strlen((string)($row['document_json'] ?? ''));
    foreach (['actor_uri', 'actor_type', 'preferred_username', 'display_name', 'inbox_url', 'shared_inbox_url', 'public_key_id', 'public_key_pem', 'key_owner_uri'] as $column) {
        $bytes += strlen((string)($row[$column] ?? ''));
    }
    return $bytes;
};
$onlyProfile = static fn(array $row): bool => array_diff($keptKeys($row), ['icon', 'signatureAlgorithms']) === [] && $keptBytes($row) <= 16384;
$runTask = static function (): ?array {
    $handlers = bms_scheduled_task_handlers();
    return isset($handlers['activitypub_remote_actors']) ? ($handlers['activitypub_remote_actors']['handler'])(['source' => 'manual']) : null;
};

bts_section('A network past its limit gets 429 before a new actor is fetched or stored', static function () use ($actor, $send, $flag, $stored, $onlyProfile, &$fetches): void {
    // 300 new actors on one network, each with a profile of about 64 KiB.
    $taken = 0;
    $profiles = 0;
    $kept = 0;
    for ($index = 1; $index <= 300; $index++) {
        $actorUri = $actor('https://crowd.example/users/a' . $index, 65536);
        $taken += $send($flag($actorUri, '1'), '203.0.113.50')['status'] === 202 ? 1 : 0;
        $row = $stored($actorUri);
        $profiles += strlen((string)($row['document_json'] ?? ''));
        $kept += $row !== [] && $onlyProfile($row) ? 1 : 0;
    }
    bts_check($taken === 300, '300 activities from 300 new actors on one network in ten minutes are taken (' . $taken . ')');
    bts_check($kept === 300, 'Each of their stored profiles keeps only the avatar and the signature algorithms, at most 16 KiB (' . $kept . ' of 300, ' . number_format($profiles) . ' bytes in all)');

    $refused = 0;
    $fetched = 0;
    $rows = 0;
    for ($index = 301; $index <= 305; $index++) {
        $actorUri = $actor('https://crowd.example/users/a' . $index, 65536);
        $refused += $send($flag($actorUri, '1'), '203.0.113.50')['status'] === 429 ? 1 : 0;
        $fetched += $fetches[$actorUri] ?? 0;
        $rows += $stored($actorUri) !== [] ? 1 : 0;
    }
    bts_check($refused === 5, 'Five more new actors on that network are refused with HTTP 429 (' . $refused . ' of 5)');
    bts_check($fetched === 0, 'None of their profiles is fetched (' . $fetched . ' fetches)');
    bts_check($rows === 0, 'None of them is stored (' . $rows . ' rows)');
});

bts_section('A stored profile keeps what the site reads, and reads the same', static function () use ($actor, $send, $flag, $stored, $keptKeys, $keys): void {
    $base = static fn(string $actorUri): array => apx_actor_document($actorUri, $keys['public']);
    $cases = [
        'an avatar object' => ['icon' => ['type' => 'Image', 'url' => 'https://media.example/a.png']],
        'a list of avatars' => ['icon' => [['type' => 'Image', 'url' => 'https://media.example/first.png'], ['type' => 'Image', 'url' => 'https://media.example/second.png']]],
        'an avatar link' => ['icon' => ['type' => 'Image', 'url' => ['type' => 'Link', 'href' => 'https://media.example/link.png']]],
        'a list of avatar links' => ['icon' => ['type' => 'Image', 'url' => [['type' => 'Link', 'href' => 'https://media.example/listed.png']]]],
        'an avatar address only' => ['icon' => 'https://media.example/plain.png'],
        'an avatar on plain HTTP' => ['icon' => ['type' => 'Image', 'url' => 'http://media.example/insecure.png']],
        'the algorithms at the top' => ['signatureAlgorithms' => ['rsa-sha256', 'RFC9421']],
        'the algorithms in endpoints' => ['endpoints' => ['signatureAlgorithms' => 'http-message-signatures']],
        'the algorithms as capabilities' => ['capabilities' => ['httpMessageSignatures' => ['signature-input']]],
        'other algorithms only' => ['signatureAlgorithms' => ['rsa-sha256'], 'capabilities' => ['httpMessageSignatures' => true]],
        'neither' => ['summary' => 'Nothing the site reads.'],
    ];
    $number = 0;
    foreach ($cases as $label => $fields) {
        $number++;
        $actorUri = 'https://shapes.example/users/s' . $number;
        $whole = $fields + $base($actorUri) + ['summary' => str_repeat('Unread. ', 500)];
        $actor($actorUri, 0, $whole);
        $response = $send($flag($actorUri, '1'), '198.51.100.' . $number);
        $row = $stored($actorUri);
        $wholeRow = ['document_json' => json_encode($whole, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        $same = $row !== []
            && bms_activitypub_following_actor_avatar($row) === bms_activitypub_following_actor_avatar($wholeRow)
            && bms_activitypub_actor_advertises_rfc9421($row) === bms_activitypub_actor_advertises_rfc9421($wholeRow);
        bts_check($response['status'] === 202 && $same, 'With ' . $label . ', the avatar and the signature algorithms read as from the whole document ('
            . bts_show(['avatar' => bms_activitypub_following_actor_avatar($wholeRow), 'rfc9421' => bms_activitypub_actor_advertises_rfc9421($wholeRow)]) . ')');
        bts_check(array_diff($keptKeys($row), ['icon', 'signatureAlgorithms']) === [], 'With ' . $label . ', the profile keeps nothing else (' . bts_show($keptKeys($row)) . ')');
    }

    // An avatar address the site would show, padded to more than 16 KiB.
    $padded = 'https://shapes.example/users/padded';
    $actor($padded, 0, ['icon' => str_repeat(' ', 17000) . 'https://media.example/padded.png'] + $base($padded));
    $response = $send($flag($padded, '1'), '198.51.100.99');
    bts_check($response['status'] === 502, 'A profile whose avatar address is larger than 16 KiB is refused (' . bts_show($response) . ')');
    bts_check($stored($padded) === [], 'Nothing of it is stored');

    // A key with text before it, which OpenSSL reads past, to more than
    // 16 KiB; then an avatar and a key each smaller, but larger together.
    $paddedKey = 'https://shapes.example/users/padded-key';
    $document = $base($paddedKey);
    $document['publicKey']['publicKeyPem'] = str_repeat("Text before the key, never read.\n", 520) . $keys['public'];
    $actor($paddedKey, 0, $document);
    $response = $send($flag($paddedKey, '1'), '198.51.100.98');
    bts_check($response['status'] === 502, 'A profile whose key is larger than 16 KiB is refused (' . bts_show($response) . ')');
    bts_check($stored($paddedKey) === [], 'Nothing of it is stored');
    $together = 'https://shapes.example/users/together';
    $document = ['icon' => str_repeat(' ', 9000) . 'https://media.example/together.png'] + $base($together);
    $document['publicKey']['publicKeyPem'] = str_repeat("Text before the key, never read.\n", 240) . $keys['public'];
    $actor($together, 0, $document);
    $response = $send($flag($together, '1'), '198.51.100.97');
    bts_check($response['status'] === 502, 'A profile whose avatar and key are larger than 16 KiB together is refused (' . bts_show($response) . ')');
    bts_check($stored($together) === [], 'Nothing of it is stored');
});

bts_section('One network adds at most 5,000 new actors a day', static function () use ($actor, $send, $flag, $stored, &$fetches): void {
    // The network's places under the limit, taken earlier today.
    $network = '203.0.113.60';
    $key = bms_throttle_key('activitypub_new_actor', 1, bms_client_network_key($network));
    $insert = 'INSERT INTO ' . bms_table('throttle_hits') . ' (bucket, key_one, succeeded, hit_at, expires_at) VALUES ';
    for ($chunk = 0; $chunk < 5; $chunk++) {
        bms_db()->exec($insert . implode(', ', array_fill(0, 1000, "('activitypub_new_actor', " . bms_db()->quote($key) . ", 0, UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP() + INTERVAL 23 HOUR)")));
    }
    $known = $actor('https://daily.example/users/known');
    bts_expect($send($flag($known, '1'), '203.0.113.61')['status'] === 202, 'An actor is first seen from another network');

    $new = $actor('https://daily.example/users/new');
    $response = $send($flag($new, '1'), $network);
    bts_check($response['status'] === 429, 'Its 5,001st new actor of the day is refused with HTTP 429 (' . bts_show($response) . ')');
    bts_check(($fetches[$new] ?? 0) === 0 && $stored($new) === [], 'Its profile is neither fetched nor stored (' . ($fetches[$new] ?? 0) . ' fetches)');
    bts_check($send($flag($known, '2'), $network)['status'] === 202, 'An actor the site knows is taken from that network');
    bts_check($send($flag($new, '2'), '203.0.113.62')['status'] === 202, 'The new actor is taken from another network');
});

bts_section('An actor the site knows keeps working, with a new key', static function () use ($actor, $send, $flag, $stored, $onlyProfile, &$documents): void {
    $rotating = $actor('https://keys.example/users/rotating', 4096);
    bts_expect($send($flag($rotating, '1'), '198.51.100.120')['status'] === 202, 'The actor is stored');
    // The same key id, new key material: the inbox fetches the actor again.
    $next = apx_key_pair();
    $documents[$rotating]['publicKey']['publicKeyPem'] = $next['public'];
    $response = $send($flag($rotating, '2'), '198.51.100.120', $next['private']);
    $row = $stored($rotating);
    bts_check($response['status'] === 202, 'An activity signed with its new key is taken (' . bts_show($response) . ')');
    bts_check(trim((string)($row['public_key_pem'] ?? '')) === trim($next['public']), 'The new key is stored');
    bts_check($row !== [] && $onlyProfile($row) && bms_activitypub_following_actor_avatar($row) !== '', 'Its profile still keeps only what the site reads, its avatar included');
    // Its stored copy expires after an hour, and is fetched again then.
    bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE actor_uri = :uri')->execute(['uri' => $rotating]);
    bts_check($send($flag($rotating, '3'), '198.51.100.120', $next['private'])['status'] === 202, 'Once its stored copy has expired, it is fetched again and taken');
});

/** Insert a row into an ActivityPub table: $values are its columns. */
function rax_insert(string $table, array $values): int
{
    $columns = array_keys($values);
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table($table) . ' (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')');
    $stmt->execute($values);
    return (int)bms_db()->lastInsertId();
}

/** A remote actor row as an earlier version stored it: the whole document, last fetched $days ago. */
function rax_stored_actor(string $actorUri, array $document, int $days, string $state = 'active'): int
{
    $fetched = gmdate('Y-m-d H:i:s', time() - $days * 86400);
    return rax_insert('activitypub_remote_actors', [
        'actor_uri' => $actorUri, 'actor_type' => 'Person', 'lifecycle_state' => $state, 'preferred_username' => basename($actorUri), 'display_name' => 'Stored ' . basename($actorUri),
        'inbox_url' => apx_inbox($actorUri), 'public_key_id' => $actorUri . '#main-key', 'public_key_pem' => (string)($document['publicKey']['publicKeyPem'] ?? ''),
        'key_owner_uri' => $actorUri, 'document_json' => json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'fetched_at' => $fetched, 'expires_at' => $fetched, 'created_at' => $fetched, 'updated_at' => $fetched,
    ]);
}

bts_section('The scheduled task removes an actor nothing refers to, 30 days after its last fetch', static function () use ($keys, $stored, $runTask): void {
    $now = gmdate('Y-m-d H:i:s');
    $made = static function (string $name, int $days = 31, string $state = 'active') use ($keys): array {
        $actorUri = 'https://tidy.example/users/' . $name;
        return [$actorUri, rax_stored_actor($actorUri, rax_profile($actorUri, $keys['public'], 2048), $days, $state)];
    };
    $hash = hash('sha256', 'tidy');
    $kept = [];
    [$uri, $id] = $made('follower');
    rax_insert('activitypub_followers', ['remote_actor_id' => $id, 'actor_uri' => $uri, 'follow_activity_uri' => $uri . '/follows/1', 'follow_receipt_id' => 0, 'state' => 'removed', 'followed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $kept['a follower, though removed'] = $uri;
    [$uri, $id] = $made('following');
    rax_insert('activitypub_following', ['remote_actor_id' => $id, 'actor_uri' => $uri, 'follow_activity_uri' => 'https://example.test/activitypub/follows/' . $id, 'state' => 'removed', 'created_at' => $now, 'updated_at' => $now]);
    $kept['a Following, though removed'] = $uri;
    [$uri, $id] = $made('reply');
    rax_insert('activitypub_remote_replies', ['remote_actor_id' => $id, 'actor_uri' => $uri, 'remote_object_uri' => $uri . '/notes/1', 'create_activity_uri' => $uri . '/creates/1', 'last_activity_uri' => $uri . '/creates/1',
        'created_receipt_id' => 0, 'last_receipt_id' => 0, 'target_post_id' => 1, 'target_publication_generation' => 1, 'target_object_uri' => 'https://example.test/activitypub/objects/1',
        'in_reply_to_uri' => 'https://example.test/activitypub/objects/1', 'content_html' => '', 'content_text' => '', 'content_hash' => $hash, 'created_at' => $now, 'updated_at' => $now]);
    $kept['a reply'] = $uri;
    [$uri, $id] = $made('liked');
    rax_insert('activitypub_remote_interactions', ['semantic_key' => hash('sha256', 'liked'), 'interaction_type' => 'Like', 'remote_actor_id' => $id, 'actor_uri' => $uri, 'target_post_id' => 1, 'target_publication_generation' => 1,
        'target_object_uri' => 'https://example.test/activitypub/objects/1', 'current_activity_uri' => $uri . '/likes/1', 'state' => 'undone', 'created_at' => $now, 'updated_at' => $now]);
    $kept['an interaction, though undone'] = $uri;
    [$uri, $id] = $made('owner-liked');
    rax_insert('activitypub_owner_interactions', ['semantic_key' => hash('sha256', 'owner-liked'), 'interaction_type' => 'Like', 'remote_actor_id' => $id, 'actor_uri' => $uri, 'target_object_uri' => $uri . '/notes/2',
        'current_activity_uri' => 'https://example.test/activitypub/activities/owner/like/1', 'state' => 'retired', 'created_at' => $now, 'updated_at' => $now]);
    $kept['the owner\'s interaction'] = $uri;
    [$uri, $id] = $made('cached');
    rax_insert('activitypub_remote_objects', ['remote_actor_id' => $id, 'actor_uri' => $uri, 'object_uri' => $uri . '/notes/3', 'content_html' => '', 'content_text' => '', 'content_hash' => $hash, 'metadata_json' => '{}',
        'lifecycle_state' => 'deleted', 'fetched_at' => $now, 'expires_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $kept['a cached object, though deleted'] = $uri;
    [$uri, $id] = $made('reply-target');
    rax_insert('activitypub_reply_targets', ['post_id' => 7, 'remote_object_id' => 0, 'remote_actor_id' => $id, 'actor_uri' => $uri, 'in_reply_to_uri' => $uri . '/notes/4', 'created_at' => $now, 'updated_at' => $now]);
    $kept['a reply target'] = $uri;
    [$uri, $id] = $made('logged');
    rax_insert('activitypub_follow_log', ['following_id' => 0, 'remote_actor_id' => $id, 'actor_uri' => $uri, 'activity_uri' => 'https://example.test/activitypub/follows/x', 'activity_type' => 'Follow', 'state' => 'removed', 'payload_json' => '{}', 'created_at' => $now, 'updated_at' => $now]);
    $kept['a Following\'s log'] = $uri;
    [$uri, $id] = $made('waiting');
    rax_insert('activitypub_deliveries', ['delivery_type' => 'owner_activity', 'activity_uri' => 'https://example.test/activitypub/activities/owner/w', 'payload_json' => '{}', 'inbox_url' => apx_inbox($uri), 'recipient_actor_ids_json' => '[' . $id . ']',
        'status' => 'retry', 'available_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $kept['a delivery waiting to be sent'] = $uri;
    [$uri, $id] = $made('dead');
    rax_insert('activitypub_deliveries', ['delivery_type' => 'publication', 'event_id' => 1, 'activity_uri' => 'https://example.test/activitypub/activities/d', 'payload_json' => '{}', 'inbox_url' => apx_inbox($uri), 'recipient_actor_ids_json' => '[1,' . $id . ',999999]',
        'status' => 'dead', 'available_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $kept['a failed delivery, which the owner can send again'] = $uri;
    [$uri] = $made('recent', 29);
    $kept['nothing, fetched 29 days ago'] = $uri;
    [$uri] = $made('deleted', 31, 'deleted');
    $kept['nothing, but deleted'] = $uri;
    [$uri] = $made('blocked');
    bms_activitypub_block_actor($uri, 'Test');
    $kept['nothing, but blocked'] = $uri;

    $removed = [];
    [$uri] = $made('idle');
    $removed['nothing'] = $uri;
    [$uri] = $made('gone', 31, 'unavailable');
    $removed['nothing, and unavailable'] = $uri;
    [$uri, $id] = $made('delivered');
    rax_insert('activitypub_deliveries', ['delivery_type' => 'owner_activity', 'activity_uri' => 'https://example.test/activitypub/activities/owner/s', 'payload_json' => '{}', 'inbox_url' => apx_inbox($uri), 'recipient_actor_ids_json' => '[' . $id . ']',
        'status' => 'delivered', 'available_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $removed['only a delivery already sent'] = $uri;
    $domainActor = 'https://blocked-domain.example/users/quiet';
    rax_stored_actor($domainActor, rax_profile($domainActor, $keys['public'], 2048), 31);
    bms_activitypub_block_domain_for_actor($domainActor, 'Test');
    $removed['only its domain\'s block, which is kept by domain'] = $domainActor;

    $result = $runTask();
    bts_check(is_array($result) && ($result['ok'] ?? false) === true, 'The task "ActivityPub remote actors" runs (' . bts_show($result) . ')');
    foreach ($kept as $label => $uri) {
        bts_check($stored($uri) !== [], 'An actor with ' . $label . ' is kept');
    }
    foreach ($removed as $label => $uri) {
        bts_check($stored($uri) === [], 'An actor with ' . $label . ' is removed');
    }
    foreach (['deleted', 'blocked'] as $name) {
        $row = $stored('https://tidy.example/users/' . $name);
        bts_check(($row['document_json'] ?? '') === '{}', 'The ' . $name . ' actor\'s row keeps no profile (' . strlen((string)($row['document_json'] ?? '')) . ' bytes)');
    }
    $again = $runTask();
    bts_check(is_array($again) && ($again['count'] ?? null) === 0 && ($again['message'] ?? '') === 'No remote actors needed removing or trimming.', 'Run again, it changes nothing (' . bts_show($again) . ')');
});

bts_section('The scheduled task trims profiles stored whole, a batch at a time, and the site reads the same', static function () use ($keys, $stored, $onlyProfile, $runTask): void {
    $now = gmdate('Y-m-d H:i:s');
    $shapes = [
        ['icon' => ['type' => 'Image', 'url' => 'https://media.example/whole-a.png'], 'endpoints' => ['signatureAlgorithms' => ['rfc9421']]],
        ['icon' => [['type' => 'Image', 'url' => ['type' => 'Link', 'href' => 'https://media.example/whole-b.png']]]],
        ['icon' => 'http://media.example/whole-c.png', 'capabilities' => ['httpMessageSignatures' => ['signature-input']]],
        ['summary' => 'No avatar.'],
    ];
    $uris = [];
    foreach (range(1, 12) as $index) {
        $actorUri = 'https://whole.example/users/w' . $index;
        $document = $shapes[$index % count($shapes)] + rax_profile($actorUri, $keys['public'], 32768);
        unset($document['endpoints']['sharedInbox']);
        if (!isset($shapes[$index % count($shapes)]['icon'])) {
            unset($document['icon']);
        }
        if (!isset($shapes[$index % count($shapes)]['endpoints'])) {
            unset($document['endpoints']);
        }
        $id = rax_stored_actor($actorUri, $document, 2);
        $uris[] = $actorUri;
        // Each is followed and follows, with a post on the Following page.
        rax_insert('activitypub_followers', ['remote_actor_id' => $id, 'actor_uri' => $actorUri, 'follow_activity_uri' => $actorUri . '/follows/1', 'follow_receipt_id' => 0, 'state' => 'accepted', 'followed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        rax_insert('activitypub_following', ['remote_actor_id' => $id, 'actor_uri' => $actorUri, 'follow_activity_uri' => 'https://example.test/activitypub/follows/w' . $index, 'state' => 'accepted', 'created_at' => $now, 'updated_at' => $now]);
        rax_insert('activitypub_remote_objects', ['remote_actor_id' => $id, 'actor_uri' => $actorUri, 'object_uri' => $actorUri . '/notes/1', 'content_html' => '<p>Note ' . $index . '</p>', 'content_text' => 'Note ' . $index,
            'content_hash' => hash('sha256', 'n' . $index), 'metadata_json' => '{}', 'fetched_at' => $now, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'created_at' => $now, 'updated_at' => $now]);
    }
    $reads = static fn(): array => [
        'following' => bms_activitypub_following_presentation_rows(bms_activitypub_following_cached_rows()),
        'followers' => bms_activitypub_follower_rows('', 500),
        'deliveries' => bms_activitypub_publication_targets(),
    ];
    $before = $reads();
    $bytes = static fn(): int => (int)bms_db()->query('SELECT SUM(OCTET_LENGTH(document_json)) FROM ' . bms_table('activitypub_remote_actors') . " WHERE actor_uri LIKE 'https://whole.example/%'")->fetchColumn();
    $wholeBytes = $bytes();

    $first = function_exists('bms_activitypub_tidy_remote_actors') ? bms_activitypub_tidy_remote_actors(5) : null;
    bts_check(($first['profiles_trimmed'] ?? null) === 5, 'A run of five trims five of the twelve (' . bts_show($first) . ')');
    $result = $runTask();
    $trimmed = count(array_filter(array_map($stored, $uris), $onlyProfile));
    bts_check($trimmed === 12, 'The task trims the rest (' . $trimmed . ' of 12; ' . bts_show($result) . ')');
    bts_check($bytes() < intdiv($wholeBytes, 50), 'Their profiles went from ' . number_format($wholeBytes) . ' bytes to ' . number_format($bytes()));

    $after = $reads();
    bts_check($after['following'] === $before['following'], 'The Following page shows the same posts, names and avatars');
    bts_check($after['followers'] === $before['followers'], 'The followers read the same');
    bts_check($after['deliveries'] === $before['deliveries'], 'Deliveries go to the same inboxes, with the same signatures (' . count($after['deliveries']) . ' inboxes)');
});

bts_section('The scheduled task clears a stored key larger than a profile may be, and the actor is fetched again', static function () use ($actor, $send, $flag, $keys, $stored, $keptBytes, $runTask): void {
    $now = gmdate('Y-m-d H:i:s');
    $actorUri = 'https://whole.example/users/padded-key';
    $document = rax_profile($actorUri, $keys['public']);
    $document['publicKey']['publicKeyPem'] = str_repeat("Text before the key, never read.\n", 600) . $keys['public'];
    $id = rax_stored_actor($actorUri, $document, 2);
    rax_insert('activitypub_followers', ['remote_actor_id' => $id, 'actor_uri' => $actorUri, 'follow_activity_uri' => $actorUri . '/follows/1', 'follow_receipt_id' => 0, 'state' => 'accepted', 'followed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $before = $keptBytes($stored($actorUri));
    $result = $runTask();
    $row = $stored($actorUri);
    bts_check(($row['public_key_pem'] ?? null) === '' && ($row['document_json'] ?? null) === '{}', 'The row keeps neither its key nor its profile (' . number_format($before) . ' bytes, then ' . number_format($keptBytes($row)) . '; ' . bts_show($result) . ')');
    bts_check($row !== [] && strtotime((string)$row['expires_at'] . ' UTC') <= time(), 'The row keeps its follower, and is due to be fetched again');
    $actor($actorUri, 0, rax_profile($actorUri, $keys['public']));
    $response = $send($flag($actorUri, '1'), '198.51.100.96');
    $row = $stored($actorUri);
    bts_check($response['status'] === 202 && trim((string)($row['public_key_pem'] ?? '')) === trim($keys['public']), 'Its next activity fetches it again, with its key as servers send it, and is taken (' . bts_show($response) . ')');
    $again = $runTask();
    bts_check(($again['count'] ?? null) === 0, 'Run again, the task changes nothing (' . bts_show($again) . ')');
});

bts_finish('ActivityPub remote actors test');
