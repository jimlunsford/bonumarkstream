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
 *   a note the site fetches is held to the same.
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
$keys = apx_key_pair();
$documents = [];
$fetches = [];
$fetcher = static function (string $url) use (&$documents, &$fetches): array {
    $fetches[$url] = ($fetches[$url] ?? 0) + 1;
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

bts_finish('ActivityPub followed notes test');
