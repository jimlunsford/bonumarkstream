<?php
/**
 * ActivityPub deliveries: database regression test (Work 86A).
 *
 * The site posts to followers on other servers, some of which don't answer,
 * refuse, or have moved. The actor fetcher, the DNS resolver and the
 * transport are local fixtures, in process: nothing leaves the machine.
 *
 * Covers:
 * - one follower's missing profile doesn't stop the others' delivery: no
 *   profile is fetched before a delivery, the scheduled tasks fetch old ones
 *   apart, and an inbox that is gone makes the site look at each profile of
 *   its own;
 * - a shared inbox on another host than the follower's own inbox isn't used.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apdeliver_ci_* tables are created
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

/** The site's rows for $sql, with {p} as the table prefix; for any other statement, how many rows changed. */
function apd_sql(string $sql, array $values = []): array|int
{
    $stmt = bms_db()->prepare(str_replace('{p}', bms_table_prefix(), $sql));
    $stmt->execute($values);
    return $stmt->columnCount() > 0 ? $stmt->fetchAll(PDO::FETCH_ASSOC) : $stmt->rowCount();
}

/** Insert $row into the site's $table; its id. */
function apd_insert(string $table, array $row): int
{
    apd_sql('INSERT INTO {p}' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (:' . implode(', :', array_keys($row)) . ')', $row);
    return (int)bms_db()->lastInsertId();
}

/** A UTC time $seconds from now, as the site stores it. */
function apd_time(int $seconds): string
{
    return gmdate('Y-m-d H:i:s', time() + $seconds);
}

/**
 * An accepted follower at https://$host/users/$name, whose profile the site
 * fetched two hours ago. $shared is the shared inbox it names, by default its
 * server's. Returns its actor id.
 */
function apd_follower(string $host, string $name, ?string $shared = null, string $state = 'accepted'): int
{
    $uri = "https://{$host}/users/{$name}";
    $shared ??= "https://{$host}/inbox";
    $GLOBALS['apd_profiles'][$uri] = ['endpoints' => ['sharedInbox' => $shared], 'inbox' => $uri . '/inbox'] + apx_actor_document($uri, $GLOBALS['apd_key']['public']);
    $id = apd_insert('activitypub_remote_actors', ['actor_uri' => $uri, 'actor_type' => 'Person', 'preferred_username' => $name, 'display_name' => ucfirst($name), 'inbox_url' => $uri . '/inbox', 'shared_inbox_url' => $shared,
        'public_key_id' => $uri . '#main-key', 'public_key_pem' => $GLOBALS['apd_key']['public'], 'key_owner_uri' => $uri, 'document_json' => '{}', 'fetched_at' => apd_time(-7200), 'expires_at' => apd_time(-3600), 'created_at' => apd_time(-86400), 'updated_at' => apd_time(-7200)]);
    apd_insert('activitypub_followers', ['remote_actor_id' => $id, 'actor_uri' => $uri, 'follow_activity_uri' => "https://{$host}/follows/{$name}", 'follow_receipt_id' => 1, 'state' => $state, 'followed_at' => apd_time(-86400), 'created_at' => apd_time(-86400), 'updated_at' => apd_time(-86400)]);
    return $id;
}

/** A published Stream Post, saved as Admin saves it. Returns its id. */
function apd_publish(string $body): int
{
    static $number = 0;
    $slug = 'delivery-post-' . ++$number;
    $page = bms_parse_markdown_string(bms_build_markdown_document(['title' => $slug, 'slug' => $slug, 'status' => 'published', 'content_type' => 'stream', 'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s')], $body));
    return bms_upsert_database_content(bms_database_content_page_for_status($page, 'published', 'stream'), 'published', $slug . '.md', 1);
}

/** Move the post $id to Drafts. */
function apd_withdraw(int $id): void
{
    $page = bms_find_database_content_by_id($id, ['published']);
    bms_unpublish_file((string)$page['filename'], $page);
}

/** What the stand-in for the other servers got since the last call: [type, address] each. */
function apd_sent(): array
{
    $sent = $GLOBALS['apd_posted'];
    $GLOBALS['apd_posted'] = [];
    return $sent;
}

/** The deliveries, each as "type inbox status". */
function apd_deliveries(string $where = '1 = 1', array $values = []): array
{
    return array_map(static fn(array $row): string => implode(' ', $row), apd_sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.type')) AS type, inbox_url, status FROM {p}activitypub_deliveries WHERE {$where} ORDER BY id", $values));
}

/** One run of each kind of delivery, with every waiting try due. */
function apd_run(?BmsActivityPubDeliveryRun $run = null): void
{
    apd_sql("UPDATE {p}activitypub_deliveries SET available_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE status IN ('pending', 'retry')");
    $run ??= new BmsActivityPubDeliveryRun();
    bms_activitypub_run_owner_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher'], $run);
    bms_activitypub_run_publication_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher'], $run);
}

/** Start again with no followers and no deliveries. */
function apd_clear(): void
{
    foreach (['followers', 'following', 'follow_log', 'remote_actors', 'deliveries', 'blocks', 'owner_interactions', 'owner_action_log', 'remote_objects'] as $table) {
        apd_sql('DELETE FROM {p}activitypub_' . $table);
    }
    [$GLOBALS['apd_answers'], $GLOBALS['apd_profiles'], $GLOBALS['apd_posted'], $GLOBALS['apd_fetched']] = [[], [], [], []];
}

$root = apx_install((string)getenv('BMS_ACTIVITYPUB_DELIVERIES_TEST_SOURCE') ?: dirname(__DIR__), 'apdeliver');
require_once $root . '/_bonumark_stream/app/database-content-save.php';
require_once $root . '/_bonumark_stream/app/renderer.php';
$apd_key = apx_key_pair();
// What each profile answers: a document, or an HTTP status; and each inbox,
// 202 unless it is here: a status, or 0 for a server that doesn't answer.
[$apd_answers, $apd_profiles, $apd_posted, $apd_fetched] = [[], [], [], []];
$apd_resolver = static fn(string $host): array => ['93.184.216.34'];
$apd_fetcher = static function (string $url): array {
    $GLOBALS['apd_fetched'][] = $url;
    $answer = $GLOBALS['apd_profiles'][$url] ?? 404;
    if (is_array($answer)) {
        return ['document' => $answer, 'url' => $url];
    }
    throw new BmsActivityPubSecurityException('The remote actor document was not available.', in_array($answer, [404, 410], true) ? $answer : 502, $answer === 0 ? 'no_answer' : '');
};
$apd_transport = static function (array $target, array $options): array {
    $url = (string)$target['url'];
    $body = json_decode((string)($options['body'] ?? ''), true);
    $GLOBALS['apd_posted'][] = (string)($body['type'] ?? '') . ' ' . $url;
    $answer = $GLOBALS['apd_answers'][$url] ?? 202;
    if ($answer === 0) {
        throw new BmsOutboundRequestException('transfer', 'Timeout was reached');
    }
    return ['status' => $answer, 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
};

bts_section('One follower\'s missing profile doesn\'t stop the others\' delivery', static function (): void {
    foreach (['refused (403)' => 403, 'not found (404)' => 404, 'gone (410)' => 410, 'not to be had (429)' => 429] as $what => $status) {
        apd_clear();
        foreach (['ann', 'bea', 'cy'] as $name) {
            apd_follower('masto.example', $name);
        }
        $post = apd_publish('Something to take back.');
        apd_run();
        bts_expect(apd_sent() === ['Create https://masto.example/inbox'], 'The post goes out once to the server\'s shared inbox');
        $GLOBALS['apd_profiles']['https://masto.example/users/cy'] = $status;
        apd_withdraw($post);
        apd_publish('Another post.');
        apd_run();
        bts_check(apd_sent() === ['Delete https://masto.example/inbox', 'Create https://masto.example/inbox'], 'With one follower\'s profile ' . $what . ', the server hears of the withdrawal and gets the next post at the first try');
        bts_check($GLOBALS['apd_fetched'] === [], 'No profile is fetched for that');
    }
});

bts_section('Old profiles are fetched again apart, a few in a run', static function (): void {
    apd_clear();
    foreach (['ann', 'bea', 'cy', 'dan', 'eve', 'fay', 'gus'] as $name) {
        apd_follower('masto.example', $name);
    }
    apd_follower('gone.example', 'hal');
    $refresh = static function (): array {
        $GLOBALS['apd_fetched'] = [];
        bms_activitypub_refresh_due_profiles(5, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
        return array_map(static fn(string $url): string => basename($url), $GLOBALS['apd_fetched']);
    };
    bts_check($refresh() === [], 'A profile two hours old is left as it is');
    apd_sql("UPDATE {p}activitypub_remote_actors SET fetched_at = UTC_TIMESTAMP() - INTERVAL 30 HOUR - INTERVAL id SECOND");
    apd_sql("UPDATE {p}activitypub_remote_actors SET fetched_at = UTC_TIMESTAMP() - INTERVAL 40 HOUR WHERE preferred_username IN ('ann', 'bea', 'hal')");
    $GLOBALS['apd_profiles']['https://masto.example/users/ann'] = 403;
    $GLOBALS['apd_profiles']['https://masto.example/users/bea'] = 410;
    $GLOBALS['apd_profiles']['https://gone.example/users/hal'] = 0;
    $first = $refresh();
    bts_check(count($first) === 5 && array_diff(['ann', 'bea', 'hal'], $first) === [], 'Of eight that are due, a run fetches five, the oldest first (' . bts_show($first) . ')');
    $second = $refresh();
    bts_check(count($second) === 3 && array_intersect($first, $second) === [], 'The next run fetches the other three, and none that failed (' . bts_show($second) . ')');
    bts_check($refresh() === [], 'Then none is due');
    $states = array_column(apd_sql('SELECT a.preferred_username AS name, f.state FROM {p}activitypub_followers f INNER JOIN {p}activitypub_remote_actors a ON a.id = f.remote_actor_id'), 'state', 'name');
    bts_check($states['bea'] === 'removed' && array_count_values($states) === ['accepted' => 7, 'removed' => 1], 'The follower whose profile is gone is removed, and nobody else (' . bts_show($states) . ')');
});

bts_section('An inbox that is gone makes the site look at each profile', static function (): void {
    apd_clear();
    foreach (['ann', 'bea', 'cy'] as $name) {
        apd_follower('masto.example', $name);
    }
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 404;
    $GLOBALS['apd_profiles']['https://masto.example/users/cy'] = 410;
    foreach (['ann', 'bea'] as $name) {
        $GLOBALS['apd_profiles']['https://masto.example/users/' . $name]['endpoints']['sharedInbox'] = 'https://masto.example/new-inbox';
    }
    apd_publish('After the inbox moved.');
    apd_run();
    bts_check(count($GLOBALS['apd_fetched']) === 3, 'A 404 makes it fetch the three profiles (' . count($GLOBALS['apd_fetched']) . ')');
    apd_run();
    apd_run();
    bts_check(apd_sent() === ['Create https://masto.example/inbox', 'Create https://masto.example/new-inbox'], 'The post goes to the inbox the profiles name now, once');
    bts_check(count(apd_sql("SELECT id FROM {p}activitypub_followers WHERE state = 'accepted'")) === 2, 'Only the follower whose profile is gone is removed');

    apd_clear();
    apd_follower('masto.example', 'ann');
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 404;
    for ($post = 0; $post < 4; $post++) {
        apd_publish('To an inbox that stays away ' . $post);
        apd_run();
    }
    bts_check(array_unique(apd_deliveries()) === ['Create https://masto.example/inbox dead'] && count($GLOBALS['apd_fetched']) === 1, 'A profile that still names the inbox is fetched once in an hour, and each delivery fails at once (' . bts_show(apd_deliveries()) . ')');
    bts_check(count(apd_sql("SELECT id FROM {p}activitypub_followers WHERE state = 'accepted'")) === 1, 'The follower stays, since the profile is there');
    $GLOBALS['apd_profiles']['https://masto.example/users/ann'] = 404;
    for ($post = 0; $post < 3; $post++) {
        apd_sql('UPDATE {p}activitypub_remote_actors SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR, last_failed_at = last_failed_at - INTERVAL 1 HOUR');
        apd_publish('With the profile not found too ' . $post);
        apd_run();
    }
    bts_check(count(apd_sql("SELECT id FROM {p}activitypub_followers WHERE state = 'removed'")) === 1, 'With the inbox and the profile not found three times, the follower is removed');
});

bts_section('A shared inbox on another host is not used', static function (): void {
    apd_clear();
    apd_follower('masto.example', 'ann');
    apd_follower('evil.example', 'x', 'https://masto.example/inbox');
    apd_publish('To each at their own server.');
    apd_run();
    $sent = apd_sent();
    sort($sent);
    bts_check($sent === ['Create https://evil.example/users/x/inbox', 'Create https://masto.example/inbox'], 'A follower who names another server\'s inbox gets the post at the inbox of their own (' . bts_show($sent) . ')');

    // A delivery an earlier version queued, with both on one row.
    apd_sql('DELETE FROM {p}activitypub_deliveries');
    apd_publish('Queued by an earlier version.');
    $ids = json_encode(array_map('intval', array_column(apd_sql('SELECT id FROM {p}activitypub_remote_actors ORDER BY id'), 'id')));
    apd_sql("DELETE FROM {p}activitypub_deliveries WHERE inbox_url LIKE 'https://evil.example/%'");
    apd_sql('UPDATE {p}activitypub_deliveries SET recipient_actor_ids_json = ?', [$ids]);
    apd_run();
    apd_run();
    $sent = apd_sent();
    sort($sent);
    bts_check($sent === ['Create https://evil.example/users/x/inbox', 'Create https://masto.example/inbox'], 'One queued before for both is sent to each server (' . bts_show($sent) . ')');
});

bts_finish('ActivityPub deliveries test');
