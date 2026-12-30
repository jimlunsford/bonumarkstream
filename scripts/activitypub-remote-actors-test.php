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
 *   16 KiB, and a profile whose kept parts are larger is refused; a key is
 *   kept as OpenSSL exports it, so text around it is not kept;
 * - an actor's identifiers, its id, inboxes and key id, are at most 500
 *   bytes, and a longer one is refused as an invalid identifier is, before
 *   anything about the actor is stored; so is an activity id; its names
 *   are cut to their columns' limits in bytes, at a character boundary;
 * - an actor is the one with exactly its id (Work 93): one whose id differs
 *   only in letter case, accents or width, which the database takes for the
 *   same, is refused and never written over the other, and the followed and
 *   following accounts of a site where earlier versions did that keep theirs;
 * - one network adds at most 5,000 new actors a day; past that, 429, while
 *   actors the site knows keep working, a new key included;
 * - the scheduled task ActivityPub remote actors removes an actor nothing
 *   refers to 30 days after it was last fetched, keeps a deleted or blocked
 *   actor's row with its profile cleared, and brings profiles stored whole
 *   down to what the site keeps, a batch at a time, while the Following
 *   page, the followers and the deliveries read the same;
 * - it keeps each stored key as OpenSSL exports it, in whatever form an
 *   earlier version stored it, and cuts stored names in bytes: an actor
 *   whose key changes only in form is not fetched again and keeps its key,
 *   before and after; a row whose key OpenSSL cannot read, larger than a
 *   profile may be, loses it and is fetched again.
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
// $activity, signed as apx_request() signs it but naming $keyId as its key
// (the key id is not among what is signed), answered as the route answers:
// with the status of a refusal, or 503 for anything else.
$sendWithKey = static function (array $activity, string $keyId, string $address) use ($keys, $now, $fetcher, $resolver): array {
    $actorUri = (string)$activity['actor'];
    $request = apx_request($activity, $actorUri, $keys['private'], $now, $address);
    $request['headers']['signature'] = str_replace('keyId="' . $actorUri . '#main-key"', 'keyId="' . $keyId . '"', (string)$request['headers']['signature']);
    try {
        return apx_receive($request, $fetcher, $resolver, $now);
    } catch (Throwable $e) {
        return ['status' => 503, 'result' => get_class($e)];
    }
};

/**
 * $pem, a 2048-bit RSA key as OpenSSL exports it, in the forms servers
 * publish keys in, each of which OpenSSL reads as the same key.
 *
 * @return array<string,string>
 */
function rax_key_forms(string $pem): array
{
    $body = (string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);
    $der = (string)base64_decode($body, true);
    // The key's PKCS#1 form follows the 24 bytes that name its algorithm.
    if (substr($der, 24, 4) !== "\x30\x82\x01\x0a") {
        throw new RuntimeException('The fixture key is not a 2048-bit RSA key.');
    }
    return [
        'no line break at its end' => rtrim($pem),
        'text before it' => "The key, as the profile shows it:\n" . $pem,
        'text after it' => $pem . "That was the key.\n",
        'Windows line endings' => str_replace("\n", "\r\n", $pem),
        'its body on one line' => "-----BEGIN PUBLIC KEY-----\n" . $body . "\n-----END PUBLIC KEY-----\n",
        'lines of 76 characters' => "-----BEGIN PUBLIC KEY-----\n" . chunk_split($body, 76, "\n") . "-----END PUBLIC KEY-----\n",
        'its PKCS#1 form' => "-----BEGIN RSA PUBLIC KEY-----\n" . chunk_split(base64_encode(substr($der, 24)), 64, "\n") . "-----END RSA PUBLIC KEY-----\n",
    ];
}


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

bts_section('A stored profile keeps what the site reads, and reads the same', static function () use ($actor, $send, $flag, $stored, $keptKeys, $keptBytes, $keys): void {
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
    // 16 KiB: the key is kept as OpenSSL exports it, without the text.
    $paddedKey = 'https://shapes.example/users/padded-key';
    $document = $base($paddedKey);
    $document['publicKey']['publicKeyPem'] = str_repeat("Text before the key, never read.\n", 520) . $keys['public'];
    $actor($paddedKey, 0, $document);
    $response = $send($flag($paddedKey, '1'), '198.51.100.98');
    $row = $stored($paddedKey);
    bts_check($response['status'] === 202 && ($row['public_key_pem'] ?? null) === $keys['public'], 'A key with ' . number_format(strlen($document['publicKey']['publicKeyPem'])) . ' bytes of text before it is taken, and kept as OpenSSL exports it ('
        . bts_show($response) . '; ' . number_format(strlen((string)($row['public_key_pem'] ?? ''))) . ' bytes kept)');
    // An avatar address and a key with text around it, larger than 16 KiB
    // together: the text is not kept, so the profile fits.
    $together = 'https://shapes.example/users/together';
    $document = ['icon' => str_repeat(' ', 9000) . 'https://media.example/together.png'] + $base($together);
    $document['publicKey']['publicKeyPem'] = str_repeat("Text before the key, never read.\n", 240) . $keys['public'] . "Text after the key.\n";
    $actor($together, 0, $document);
    $response = $send($flag($together, '1'), '198.51.100.97');
    $row = $stored($together);
    bts_check($response['status'] === 202 && ($row['public_key_pem'] ?? null) === $keys['public'] && $keptBytes($row) <= 16384, 'An avatar and a key with text around it, larger than 16 KiB together, are taken without the text ('
        . bts_show($response) . '; ' . number_format($keptBytes($row)) . ' bytes kept)');
});

bts_section('An actor\'s identifiers are at most 500 bytes, and its names are cut in bytes', static function () use ($sendWithKey, $stored, $keys, &$documents, &$fetches): void {
    $number = 0;
    // $actorUri's document, its key at $keyId, with $changes; then a Flag
    // from it, its id on the actor's host, signed with that key.
    $report = static function (string $actorUri, string $keyId, array $changes = [], ?string $activityId = null) use ($sendWithKey, $keys, &$documents, &$number): array {
        $number++;
        $document = apx_actor_document($actorUri, $keys['public']);
        $document['publicKey']['id'] = $keyId;
        $documents[$actorUri] = array_replace_recursive($document, $changes);
        return $sendWithKey(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $activityId ?? 'https://' . parse_url($actorUri, PHP_URL_HOST) . '/flags/' . $number, 'type' => 'Flag',
            'actor' => $actorUri, 'object' => 'https://example.test/activitypub/actor'], $keyId, '198.51.100.' . (130 + $number));
    };
    $refused = static fn(array $response, string $actorUri): bool => $response['status'] === 400 && $stored($actorUri) === [];

    $longest = apx_sized('https://ids.example/users/', 500);
    $response = $report($longest, 'https://ids.example/keys/1');
    bts_check($response['status'] === 202 && $stored($longest) !== [], 'An actor whose id is 500 bytes is taken (' . bts_show($response) . ')');
    $over = apx_sized('https://ids-over.example/users/', 501);
    $response = $report($over, 'https://ids-over.example/keys/1');
    bts_check($refused($response, $over) && ($fetches[$over] ?? 0) === 0, 'An actor whose id is 501 bytes is refused with HTTP 400, and is neither fetched nor stored (' . bts_show($response) . ')');

    $cases = [
        'an inbox' => static fn(int $size): array => ['inbox' => apx_sized('https://93.184.216.34/inboxes/', $size)],
        'a shared inbox' => static fn(int $size): array => ['endpoints' => ['sharedInbox' => apx_sized('https://93.184.216.34/shared/', $size)]],
    ];
    foreach ($cases as $label => $changes) {
        $slug = str_replace(' ', '-', $label);
        $fits = 'https://' . $slug . '.example/users/fits';
        $response = $report($fits, $fits . '#main-key', $changes(500));
        bts_check($response['status'] === 202 && $stored($fits) !== [], 'An actor with ' . $label . ' of 500 bytes is taken (' . bts_show($response) . ')');
        $long = 'https://' . $slug . '.example/users/long';
        $response = $report($long, $long . '#main-key', $changes(501));
        bts_check($refused($response, $long), 'An actor with ' . $label . ' of 501 bytes is refused with HTTP 400, and nothing of it is stored (' . bts_show($response) . ')');
    }
    $keyed = 'https://key-id.example/users/fits';
    $response = $report($keyed, apx_sized($keyed . '#', 500));
    bts_check($response['status'] === 202 && strlen((string)($stored($keyed)['public_key_id'] ?? '')) === 500, 'An actor whose key id is 500 bytes is taken (' . bts_show($response) . ')');
    $keyed = 'https://key-id.example/users/long';
    $response = $report($keyed, apx_sized($keyed . '#', 501));
    bts_check($refused($response, $keyed), 'An actor whose key id is 501 bytes is refused with HTTP 400, and nothing of it is stored (' . bts_show($response) . ')');

    // A profile may list more than one key. An entry longer than the inbox
    // keeps is passed over, as an entry it can't use is, so the actor's key
    // can come after it; an entry past 2,048 bytes is refused, as before.
    $listed = static function (string $actorUri, int $size) use ($sendWithKey, $keys, &$documents, &$number): array {
        $number++;
        $document = apx_actor_document($actorUri, $keys['public']);
        $document['publicKey'] = [
            ['id' => apx_sized($actorUri . '#other-', $size), 'owner' => $actorUri, 'publicKeyPem' => 'Not a key the site can use.'],
            $document['publicKey'],
        ];
        $documents[$actorUri] = $document;
        return $sendWithKey(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => 'https://' . parse_url($actorUri, PHP_URL_HOST) . '/flags/' . $number, 'type' => 'Flag',
            'actor' => $actorUri, 'object' => 'https://example.test/activitypub/actor'], $actorUri . '#main-key', '198.51.100.' . (130 + $number));
    };
    foreach ([501, 2048] as $size) {
        $listedActor = 'https://key-list.example/users/entry-' . $size;
        $response = $listed($listedActor, $size);
        bts_check($response['status'] === 202 && ($stored($listedActor)['public_key_id'] ?? null) === $listedActor . '#main-key',
            'An actor whose profile lists a key entry of ' . number_format($size) . ' bytes before its key is taken, with its key (' . bts_show($response) . ')');
    }
    $listedActor = 'https://key-list.example/users/entry-2049';
    $response = $listed($listedActor, 2049);
    bts_check($refused($response, $listedActor), 'An actor whose profile lists a key entry of 2,049 bytes is refused with HTTP 400, as before (' . bts_show($response) . ')');

    // Characters past ASCII take more than one byte each: an id of fewer
    // than 500 characters can be longer than 500 bytes.
    $known = 'https://unicode.example/users/known';
    $response = $report($known, $known . '#main-key', [], apx_sized('https://unicode.example/flags/', 500, 'é'));
    bts_check($response['status'] === 202, 'An activity whose id is 500 bytes, in characters past ASCII, is taken (' . bts_show($response) . ')');
    $id = apx_sized('https://unicode.example/flags/', 501, 'é');
    $response = $report($known, $known . '#main-key', [], $id);
    bts_check($response['status'] === 400, 'An activity whose id is 501 bytes, ' . mb_strlen($id, 'UTF-8') . ' characters, is refused with HTTP 400 (' . bts_show($response) . ')');
    $receipt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE activity_uri = :uri');
    $receipt->execute(['uri' => $id]);
    bts_check((int)$receipt->fetchColumn() === 0, 'No receipt is kept for it');

    // Names past ASCII are cut to 190 and 255 bytes, at a character boundary.
    $names = [
        'two-byte characters' => [str_repeat('é', 150), str_repeat('ü', 200), str_repeat('é', 95), str_repeat('ü', 127)],
        'four-byte characters' => [str_repeat('😀', 60), str_repeat('😀', 100), str_repeat('😀', 47), str_repeat('😀', 63)],
        'a character the limit would split' => [str_repeat('a', 189) . 'é', str_repeat('a', 254) . '😀', str_repeat('a', 189), str_repeat('a', 254)],
        'names within the limits' => [str_repeat('a', 190), str_repeat('é', 127) . 'a', str_repeat('a', 190), str_repeat('é', 127) . 'a'],
    ];
    foreach ($names as $label => [$username, $name, $keptUsername, $keptName]) {
        $named = 'https://names.example/users/' . substr(hash('sha256', $label), 0, 8);
        $response = $report($named, $named . '#main-key', ['preferredUsername' => $username, 'name' => $name]);
        $row = $stored($named);
        bts_check($response['status'] === 202 && ($row['preferred_username'] ?? null) === $keptUsername && ($row['display_name'] ?? null) === $keptName,
            'With ' . $label . ', the names are kept as ' . strlen($keptUsername) . ' and ' . strlen($keptName) . ' bytes (' . bts_show($response) . '; kept '
            . strlen((string)($row['preferred_username'] ?? '')) . ' and ' . strlen((string)($row['display_name'] ?? '')) . ' bytes)');
    }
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

bts_section('An account is the one with exactly its ID', static function () use ($actor, $flag, $stored, $keys, $now, $fetcher, $resolver, &$documents, &$fetches): void {
    // The database takes each of these for the one before it, and has one row
    // for all of them. Each has a key of its own.
    $base = 'https://spelled.example/users/';
    $poster = $base . 'Poster';
    $alike = ['letter case' => $base . 'poster', 'an accent' => $base . 'Pöster', 'width' => $base . 'Ｐoster', 'a character without width' => $base . "Pos\u{200B}ter"];
    $own = apx_key_pair();
    foreach ($alike as $uri) {
        $documents[$uri] = rax_profile($uri, $own['public']);
        $documents[$uri]['name'] = 'Somebody else';
    }
    $actor($poster);
    $send = static function (array $activity) use (&$alike, $own, $keys, $now, $fetcher, $resolver): string {
        $answer = apx_receive(apx_request($activity, (string)$activity['actor'], (in_array($activity['actor'], $alike, true) ? $own : $keys)['private'], $now, '198.51.100.140'), $fetcher, $resolver, $now);
        return $answer['status'] . ' ' . $answer['result'];
    };
    $number = 0;
    /** An activity of $uri's: a public note, or another type about $object. */
    $does = static function (string $uri, string $type = 'Create', mixed $object = null) use (&$number): array {
        $number++;
        $id = $uri . '/things/' . $number;
        return ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id . '/activity', 'type' => $type, 'actor' => $uri,
            'object' => $object ?? ['id' => $id, 'type' => 'Note', 'attributedTo' => $uri, 'to' => ['https://www.w3.org/ns/activitystreams#Public'], 'content' => '<p>Words ' . $number . '.</p>']];
    };
    $refused = '409 The site has another account whose ID differs from this one only in letter case, accents or width, and it can\'t keep both.';
    $relation = static function (string $table, string $uri, int $actorId, string $state = 'accepted'): int {
        $times = ['created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')];
        return rax_insert($table, ['remote_actor_id' => $actorId, 'actor_uri' => $uri, 'follow_activity_uri' => $table === 'activitypub_following' ? 'https://example.test/follows/' . md5($uri) : $uri . '/follows/1', 'state' => $state] + ($table === 'activitypub_followers' ? ['follow_receipt_id' => 0, 'followed_at' => gmdate('Y-m-d H:i:s')] : []) + $times);
    };
    $state = static function (string $table, int $id): array {
        $row = bms_db()->query('SELECT actor_uri, state FROM ' . bms_table($table) . ' WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? array_values($row) : [];
    };
    $outOfDate = static fn(int $id): int|false => bms_db()->exec('UPDATE ' . bms_table('activitypub_remote_actors') . " SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, fetched_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE id = {$id}");
    $notes = static fn(): int => (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_remote_objects') . " WHERE actor_uri LIKE 'https://spelled.example/%'")->fetchColumn();
    $clear = static function (): void {
        foreach (['activitypub_remote_objects', 'activitypub_following', 'activitypub_followers', 'activitypub_remote_actors'] as $table) {
            bms_db()->exec('DELETE FROM ' . bms_table($table) . " WHERE actor_uri LIKE 'https://spelled.example/%'");
        }
    };

    // The owner follows the first, and the site's copy of it is out of date.
    $send($flag($poster, 'stored'));
    $id = (int)$stored($poster)['id'];
    $following = $relation('activitypub_following', $poster, $id);
    $before = $stored($poster);
    foreach ($alike as $what => $uri) {
        $outOfDate($id);
        $asked = $fetches[$uri] ?? 0;
        $said = [$send($does($uri)), $send($does($uri, 'Follow', 'https://example.test/activitypub/actor')), $send($does($uri, 'Delete', $uri))];
        $same = array_diff_key($stored($poster), ['expires_at' => 1, 'fetched_at' => 1]) == array_diff_key($before, ['expires_at' => 1, 'fetched_at' => 1]);
        bts_check($said === [$refused, $refused, '202 unknown_actor_deleted'] && $same && $notes() === 0 && ($fetches[$uri] ?? 0) === $asked && (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_followers') . " WHERE actor_uri LIKE 'https://spelled.example/%'")->fetchColumn() === 0,
            'One whose ID differs in ' . $what . ' is another account: its note and its follow are refused, its Delete is of nobody here, and the followed account\'s row stays (' . implode(' | ', $said) . ')');
    }
    bts_check($send($does($poster)) === '202 remote_note_cached' && $notes() === 1, 'The followed account\'s next note is taken at once');
    $error = '';
    try {
        bms_activitypub_follow_remote_actor($alike['an accent'], $fetcher, $resolver);
    } catch (Throwable $e) {
        $error = '409 ' . $e->getMessage();
    }
    bts_check($error === $refused && $state('activitypub_following', $following) === [$poster, 'accepted'], 'The owner can\'t follow the other one beside it, and is told why (' . $error . ')');

    // As earlier versions left them: the row has the ID of whichever came
    // first, and the name, inbox and key of whichever came last.
    $mixed = static function (string $named, string $last) use ($keys, $own, &$alike): int {
        $id = rax_stored_actor($last, apx_actor_document($last, (in_array($last, $alike, true) ? $own : $keys)['public']), 0);
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET actor_uri = ?, expires_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE id = ?')->execute([$named, $id]);
        return $id;
    };
    $other = $alike['an accent'];
    foreach ([[$other, $other], [$other, $poster], [$poster, $other]] as [$named, $last]) {
        $clear();
        $id = $mixed($named, $last);
        $following = $relation('activitypub_following', $poster, $id);
        $follower = $relation('activitypub_followers', $other, $id);
        $said = [$send($does($poster)), $send($does($other)), $send($does($poster))];
        $row = $stored($poster);
        bts_check($said === ['202 remote_note_cached', $refused, '202 remote_note_cached'] && [(int)$row['id'], $row['actor_uri'], $row['key_owner_uri'], $row['inbox_url']] === [$id, $poster, $poster, apx_inbox($poster)]
            && $state('activitypub_following', $following) === [$poster, 'accepted'] && $state('activitypub_followers', $follower) === [$other, 'accepted'],
            'With a row that names ' . ($named === $poster ? 'the followed account' : 'another') . ' and holds ' . ($last === $poster ? 'the followed account\'s' : 'the other\'s') . ' key, the row is the followed account\'s from its next note on, and nobody\'s follow is lost (' . implode(' | ', $said) . ')');
    }
    // One who follows the site, with a row that names another.
    $clear();
    $id = $mixed($poster, $poster);
    $follower = $relation('activitypub_followers', $other, $id);
    $outOfDate($id);
    $done = bms_activitypub_refresh_due_profiles(5, $fetcher, $resolver);
    bts_check($done['count'] === 1 && $stored($other)['actor_uri'] === $other && $stored($other)['key_owner_uri'] === $other && $state('activitypub_followers', $follower) === [$other, 'accepted'], 'A follower\'s profile is fetched under the follower\'s own ID, and the row is the follower\'s (' . $done['message'] . ')');
    $said = [$send($does($poster, 'Undo', $other . '/follows/1')), $send($does($other, 'Undo', $other . '/follows/1'))];
    bts_check($said === [$refused, '202 follow_undone'] && $state('activitypub_followers', $follower) === [$other, 'removed'], 'Only the follower can take its follow back (' . implode(' | ', $said) . ')');
    // Followers and follows that ended leave their place to the other one.
    bms_db()->exec('DELETE FROM ' . bms_table('activitypub_remote_actors') . " WHERE actor_uri LIKE 'https://spelled.example/%'");
    $said = [$send($does($poster, 'Follow', 'https://example.test/activitypub/actor'))];
    bts_check($said === ['202 follow_pending'] && $state('activitypub_followers', $follower) === [$poster, 'pending'], 'Once that one follows no more and is no longer kept, the other can follow, by its own ID (' . $said[0] . ')');

    // Two that are new at the same moment: the second finds no row, and the first stores its own before it does.
    $clear();
    $db = bms_db_config();
    $elsewhere = new PDO(bms_db_dsn($db), (string)($db['user'] ?? ''), (string)($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $results = [];
    foreach ([$other, $poster] as $first) {
        $new = bms_activitypub_discover_remote_actor($poster, true, $fetcher, $resolver, false);
        bms_db()->beginTransaction();
        bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_remote_actors'))->fetchColumn();
        $elsewhere->prepare('INSERT INTO ' . bms_table('activitypub_remote_actors') . " (actor_uri, actor_type, preferred_username, display_name, inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', 'x', 'x', 'https://x.example/', 'x', 'x', ?, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$first, $first]);
        try {
            $results[] = bms_activitypub_store_remote_actor($new)['actor_uri'];
            bms_db()->commit();
        } catch (Throwable $e) {
            bms_db()->rollBack();
            $results[] = ($e instanceof BmsActivityPubSecurityException ? '409 ' : '') . $e->getMessage();
        }
        $results[] = bms_db()->query('SELECT GROUP_CONCAT(CONCAT(actor_uri, \' \', display_name)) FROM ' . bms_table('activitypub_remote_actors') . " WHERE actor_uri LIKE 'https://spelled.example/%'")->fetchColumn();
        $clear();
    }
    bts_check($results === [$refused, $other . ' x', $poster, $poster . ' Fixture actor'], 'Of two that are new at the same moment the second is refused, and of two requests of one account the later is kept (' . bts_show($results) . ')');
});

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

bts_section('A known actor whose stored key changes only in form is not fetched again, and keeps its key', static function () use ($actor, $send, $flag, $keys, $stored, $keptBytes, $runTask, &$fetches): void {
    $now = gmdate('Y-m-d H:i:s');
    $fresh = gmdate('Y-m-d H:i:s', time() + 3600);
    // Rows as earlier versions stored them: the key as it came, trimmed,
    // and names cut in characters, each due to be fetched again in an hour.
    $earlier = static function (string $actorUri, string $pem, string $state = 'active') use ($keys, $now, $fresh): void {
        $id = rax_stored_actor($actorUri, rax_profile($actorUri, trim($pem)), 0, $state);
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET preferred_username = :username, display_name = :name, expires_at = :expires WHERE id = :id')
            ->execute(['username' => str_repeat('é', 190), 'name' => str_repeat('😀', 255), 'expires' => $fresh, 'id' => $id]);
        rax_insert('activitypub_followers', ['remote_actor_id' => $id, 'actor_uri' => $actorUri, 'follow_activity_uri' => $actorUri . '/follows/1', 'follow_receipt_id' => 0, 'state' => 'accepted', 'followed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    };
    $forms = rax_key_forms($keys['public']) + ['16 KiB of text before it' => str_repeat("Text before the key, never read.\n", 600) . $keys['public']];
    $made = [];
    foreach ($forms as $label => $pem) {
        $made[$label] = 'https://forms.example/users/f' . (count($made) + 1);
        $earlier($made[$label], $pem);
    }
    $deleted = 'https://forms.example/users/deleted';
    $earlier($deleted, $forms['text before it'], 'deleted');
    // A key OpenSSL cannot read, larger than a profile may be.
    $unreadable = 'https://forms.example/users/unreadable';
    $earlier($unreadable, "-----BEGIN PUBLIC KEY-----\n" . str_repeat("Not a key at all.\n", 1000) . "-----END PUBLIC KEY-----\n");
    $before = array_map($stored, $made);

    // Each is taken with its stored key, with no fetch.
    foreach ($made as $label => $actorUri) {
        $response = $send($flag($actorUri, 'before'), '198.51.100.150');
        bts_check($response['status'] === 202 && ($fetches[$actorUri] ?? 0) === 0, 'An actor whose stored key has ' . $label . ' is taken, with no fetch (' . bts_show($response) . ')');
    }

    $result = $runTask();
    foreach ($made as $label => $actorUri) {
        $row = $stored($actorUri);
        bts_check(($row['public_key_pem'] ?? null) === $keys['public'], 'The task keeps the key stored with ' . $label . ' as OpenSSL exports it, the same key ('
            . number_format(strlen((string)$before[$label]['public_key_pem'])) . ' bytes, then ' . number_format(strlen((string)($row['public_key_pem'] ?? ''))) . ')');
        bts_check(($row['expires_at'] ?? null) === $before[$label]['expires_at'] && ($row['fetched_at'] ?? null) === $before[$label]['fetched_at'] && $keptBytes($row) <= 16384,
            'Its row is not due to be fetched again, and keeps at most 16 KiB (' . number_format($keptBytes($row)) . ' bytes)');
        bts_check(($row['preferred_username'] ?? null) === str_repeat('é', 95) && ($row['display_name'] ?? null) === str_repeat('😀', 63), 'Its names are cut to 190 and 255 bytes, at a character boundary ('
            . strlen((string)($row['preferred_username'] ?? '')) . ' and ' . strlen((string)($row['display_name'] ?? '')) . ' bytes)');
        $response = $send($flag($actorUri, 'after'), '198.51.100.151');
        bts_check($response['status'] === 202 && ($fetches[$actorUri] ?? 0) === 0, 'Its next activity is taken with the key kept, with no fetch (' . bts_show($response) . ')');
    }
    $row = $stored($deleted);
    bts_check(($row['lifecycle_state'] ?? null) === 'deleted' && ($row['public_key_pem'] ?? null) === $keys['public'] && ($row['preferred_username'] ?? null) === str_repeat('é', 95)
        && ($row['document_json'] ?? null) === '{}', 'A deleted actor\'s row keeps its key as OpenSSL exports it and its names cut, with no profile');

    $row = $stored($unreadable);
    bts_check(($row['public_key_pem'] ?? null) === '' && ($row['document_json'] ?? null) === '{}' && strtotime((string)($row['expires_at'] ?? '') . ' UTC') <= time(),
        'A row whose key OpenSSL cannot read, larger than a profile may be, loses it and is due to be fetched again (' . bts_show($result) . ')');
    $actor($unreadable, 0, rax_profile($unreadable, $keys['public']));
    $response = $send($flag($unreadable, '1'), '198.51.100.152');
    bts_check($response['status'] === 202 && ($stored($unreadable)['public_key_pem'] ?? null) === $keys['public'], 'Its next activity fetches it again, and is taken (' . bts_show($response) . ')');

    $again = $runTask();
    bts_check(($again['count'] ?? null) === 0, 'Run again, the task changes nothing (' . bts_show($again) . ')');
});

bts_section('The task brings stored keys and names to the rules a batch at a time', static function () use ($keys, $stored): void {
    $uris = [];
    foreach (range(1, 7) as $index) {
        $uris[] = $actorUri = 'https://batch.example/users/b' . $index;
        $id = rax_stored_actor($actorUri, rax_profile($actorUri, $keys['public']), 0);
        // A profile as this version keeps it, with an earlier version's key and names.
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . " SET document_json = '{}', public_key_pem = :pem, display_name = :name WHERE id = :id")
            ->execute(['pem' => rtrim($keys['public']), 'name' => str_repeat('ü', 200), 'id' => $id]);
    }
    $brought = static fn(): int => count(array_filter(array_map($stored, $uris), static fn(array $row): bool => ($row['public_key_pem'] ?? null) === $keys['public'] && strlen((string)($row['display_name'] ?? '')) <= 255));
    $first = bms_activitypub_tidy_remote_actors(3);
    bts_check(($first['profiles_trimmed'] ?? null) === 3 && $brought() === 3, 'A run of three brings three of the seven (' . bts_show($first) . ')');
    $second = bms_activitypub_tidy_remote_actors(3);
    $third = bms_activitypub_tidy_remote_actors(3);
    bts_check($brought() === 7 && ($second['profiles_trimmed'] ?? null) === 3 && ($third['profiles_trimmed'] ?? null) === 1, 'The next runs bring the rest, from where the last stopped (' . bts_show([$second, $third]) . ')');
});

bts_finish('ActivityPub remote actors test');
