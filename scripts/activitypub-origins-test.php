<?php
/**
 * ActivityPub addresses and ids: database regression test (Work 66C).
 *
 * With ActivityPub on, the site fetches remote actors and objects, and keeps
 * a receipt of each activity its inbox takes. This test runs the inbox and
 * the object fetch of a disposable install in process. The fetcher and the
 * DNS resolver are local fixtures: a fetch "redirected" to another address
 * is one the fetcher says another address answered. Nothing leaves the
 * machine.
 *
 * Covers:
 * - a remote actor or object is accepted only from the address that is its
 *   id: one a redirect reached at another address is refused, whatever id
 *   it gives;
 * - an activity whose id is on another host than its actor is refused;
 * - receipts are kept per actor and id: an activity whose id another actor
 *   used first is still taken, and a repeat from the same actor is still a
 *   duplicate;
 * - migration 0042 replaces the receipts' key on the id with a key on the id
 *   and the actor, and repeating it changes nothing.
 *
 * BMS_ACTIVITYPUB_ORIGINS_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_aporigins_ci_* tables are created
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

$source = (string)getenv('BMS_ACTIVITYPUB_ORIGINS_TEST_SOURCE') ?: dirname(__DIR__);

$root = apx_install($source, 'aporigins');
$keys = apx_key_pair();
// What each address serves: a document, and the address that answered,
// which differs from the one asked for after a redirect.
$served = [];
$fetcher = static function (string $url) use (&$served): array {
    if (isset($served[$url])) {
        return ['document' => $served[$url]['document'], 'url' => $served[$url]['answered']];
    }
    throw new BmsActivityPubSecurityException('The remote actor document was not available.', 404);
};
$resolver = static fn(string $host): array => ['93.184.216.34'];
$now = time();
$serve = static function (string $url, array $document, ?string $answered = null) use (&$served): void {
    $served[$url] = ['document' => $document, 'answered' => $answered ?? $url];
};
$actor = static function (string $actorUri, ?string $answered = null) use ($serve, $keys): string {
    $serve($actorUri, apx_actor_document($actorUri, $keys['public']), $answered);
    return $actorUri;
};
// A request signed $later seconds on, so a repeat of an activity is a new request.
$send = static fn(array $activity, int $later = 0): array => apx_receive(apx_request($activity, (string)$activity['actor'], $keys['private'], $now + $later, '203.0.113.50'), $fetcher, $resolver, $now + $later);
$like = static fn(string $actorUri, string $id): array => ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id, 'type' => 'Like', 'actor' => $actorUri, 'object' => 'https://example.test/activitypub/objects/999'];
$remoteActor = static function (string $actorUri): array {
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri = :uri');
    $stmt->execute(['uri' => $actorUri]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};

bts_section('A remote actor is accepted only from the address that is its id', static function () use ($actor, $send, $like, $remoteActor): void {
    $direct = $actor('https://direct.example/users/dana');
    $taken = $send($like($direct, $direct . '#likes/1'));
    bts_check($taken['status'] === 202 && $remoteActor($direct) !== [], 'An actor served at its own address is taken and cached (' . bts_show($taken) . ')');

    // An address on one site that redirects to a document on another,
    // which claims the first address as its id.
    $redirected = $actor('https://victim.example/out?to=elsewhere', 'https://elsewhere.example/fake-actor');
    $refused = $send($like($redirected, 'https://victim.example/likes/1'));
    bts_check($refused['status'] === 502, 'An actor document a redirect reached at another address is refused with HTTP 502 (' . bts_show($refused) . ')');
    bts_check($remoteActor($redirected) === [], 'and is not cached under the address asked for');
});

bts_section('A remote object is accepted only from the address that is its id', static function () use ($actor, $serve, $fetcher, $resolver): void {
    $author = $actor('https://notes.example/users/nora');
    $note = static fn(string $id): array => [
        '@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id, 'type' => 'Note', 'attributedTo' => $author,
        'content' => '<p>A note.</p>', 'to' => ['https://www.w3.org/ns/activitystreams#Public'], 'published' => '2026-12-01T12:00:00Z',
    ];
    $direct = 'https://notes.example/users/nora/notes/1';
    $serve($direct, $note($direct));
    $row = bms_activitypub_fetch_remote_object($direct, true, $fetcher, $resolver);
    bts_check(($row['object_uri'] ?? '') === $direct, 'A note served at its own address is fetched and cached');

    // Work 89: an id that is no text is refused as another's is, without a PHP warning.
    $odd = 'https://notes.example/users/nora/notes/9';
    $said = [];
    set_error_handler(static function (int $level, string $message) use (&$said): bool {
        $said[] = $message;
        return true;
    });
    $answers = [];
    foreach ([[$odd], ['id' => $odd], null, 9] as $id) {
        $serve($odd, ['id' => $id] + $note($odd));
        try {
            bms_activitypub_fetch_remote_object($odd, true, $fetcher, $resolver);
            $answers[] = 0;
        } catch (BmsActivityPubSecurityException $e) {
            $answers[] = $e->httpStatus();
        }
    }
    restore_error_handler();
    bts_check(array_unique($answers) === [400] && $said === [], 'A note whose id is a list, an object, nothing or a number is refused with HTTP 400, and no PHP warning (' . bts_show([$answers, $said]) . ')');

    $redirected = 'https://notes.example/users/nora/notes/2';
    $serve($redirected, $note($redirected), 'https://elsewhere.example/notes/2');
    try {
        bms_activitypub_fetch_remote_object($redirected, true, $fetcher, $resolver);
        $outcome = 'taken';
    } catch (BmsActivityPubSecurityException $e) {
        $outcome = $e->httpStatus() . ' ' . $e->getMessage();
    }
    bts_check(str_starts_with($outcome, '502 '), 'A note a redirect reached at another address is refused with HTTP 502 (' . $outcome . ')');
    $cached = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = :uri');
    $cached->execute(['uri' => $redirected]);
    bts_check((int)$cached->fetchColumn() === 0, 'and is not cached');
});

bts_section('An activity\'s id is on its actor\'s own host', static function () use ($actor, $send, $like): void {
    $erin = $actor('https://own.example/users/erin');
    $refused = $send($like($erin, 'https://other.example/users/olga#likes/1'));
    bts_check($refused['status'] === 400, 'A Like whose id is on another host is refused with HTTP 400 (' . bts_show($refused) . ')');
    $receipts = bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_inbox_receipts') . " WHERE activity_uri = 'https://other.example/users/olga#likes/1'")->fetchColumn();
    bts_check((int)$receipts === 0, 'and leaves no receipt');
    bts_check($send($like($erin, 'https://OWN.example/users/erin#likes/2'))['status'] === 202, 'An id on the actor\'s host is taken, whatever the letter case of the host');
});

bts_section('Receipts are kept per actor and id', static function () use ($actor, $send, $remoteActor, $like): void {
    // Two actors on one site: one uses the other's Delete id first.
    $victim = $actor('https://shared.example/users/victim');
    $other = $actor('https://shared.example/users/other');
    $deleteId = $victim . '#delete';
    // The site knows the first one.
    bts_expect($send($like($victim, $victim . '#likes/1'))['status'] === 202, 'An earlier activity of the actor is taken');
    $claimed = $send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $deleteId, 'type' => 'Delete', 'actor' => $other, 'object' => $other . '/statuses/1']);
    bts_check($claimed['status'] === 202, 'Another actor\'s activity with the Delete id is taken (' . bts_show($claimed) . ')');
    $real = $send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $deleteId, 'type' => 'Delete', 'actor' => $victim, 'object' => $victim]);
    bts_check($real['status'] === 202 && $real['result'] === 'remote_actor_deleted', 'The actor\'s own Delete with that id is taken and acted on (' . bts_show($real) . ')');
    bts_check(($remoteActor($victim)['lifecycle_state'] ?? '') === 'deleted', 'The actor is marked deleted');
    $count = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE activity_uri = :id');
    $count->execute(['id' => $deleteId]);
    bts_check((int)$count->fetchColumn() === 2, 'Both receipts are kept, one per actor');
    $again = $send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $deleteId, 'type' => 'Delete', 'actor' => $other, 'object' => $other . '/statuses/1'], 1);
    bts_check($again['result'] === 'duplicate_activity', 'The same actor sending the same id again is a duplicate (' . bts_show($again) . ')');
});

bts_section('Migration 0042 keys receipts on the id and the actor', static function () use ($root): void {
    $keys = [];
    foreach (bms_db()->query('SHOW INDEX FROM ' . bms_table('activitypub_inbox_receipts'))->fetchAll(PDO::FETCH_ASSOC) as $index) {
        $keys[(string)$index['Key_name']][(int)$index['Seq_in_index']] = (string)$index['Column_name'] . ($index['Sub_part'] !== null ? '(' . $index['Sub_part'] . ')' : '') . ((int)$index['Non_unique'] === 0 ? ' unique' : '');
    }
    bts_check(($keys['activity_actor'] ?? []) === [1 => 'activity_uri unique', 2 => 'actor_uri(250) unique'], 'The receipts have a unique key on the id and the actor (' . bts_show($keys['activity_actor'] ?? null) . ')');
    bts_check(!isset($keys['activity_uri']), 'and no longer one on the id alone');
    $migration = $root . '/_bonumark_stream/migrations/0042_activitypub_receipts_actor_activity.php';
    $statements = is_file($migration) ? require $migration : [];
    $repeated = 'ran';
    try {
        foreach ($statements as $statement) {
            bms_exec_migration_statement(bms_db(), (string)$statement, bms_table_prefix());
        }
    } catch (Throwable $e) {
        $repeated = $e->getMessage();
    }
    bts_check($statements !== [] && $repeated === 'ran', 'Running it again changes nothing and stops at nothing (' . $repeated . ')');
});

bts_finish('ActivityPub addresses and ids test');
