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
 * - a shared inbox on another host than the follower's own inbox isn't used;
 * - a delivery is tried for nearly three days, HTTP 401 five more times, and
 *   a server that doesn't answer is asked once in a run;
 * - Admin's Retry All Failed sends what is still right to send;
 * - what the owner takes back arrives in order: an action that was never
 *   tried isn't sent, nor is its Undo; one that was is followed by its Undo;
 * - while a run waits for a server, the next run does its other tasks, and a
 *   run starts no delivery after 25 seconds.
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
require __DIR__ . '/fixtures/activitypub-deliveries.php';
bts_require_database();

apd_start((string)getenv('BMS_ACTIVITYPUB_DELIVERIES_TEST_SOURCE') ?: dirname(__DIR__), 'apdeliver');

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

bts_section('A delivery is tried for nearly three days', static function (): void {
    apd_clear();
    $ann = apd_follower('masto.example', 'ann');
    apd_sql('UPDATE {p}activitypub_remote_actors SET expires_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR');
    $tries = static function (int $most): array {
        $waits = [];
        while (count($waits) < $most) {
            apd_run();
            $row = apd_sql('SELECT status, attempt_count, TIMESTAMPDIFF(MINUTE, last_attempt_at, available_at) AS minutes, last_error FROM {p}activitypub_deliveries ORDER BY id DESC LIMIT 1')[0];
            $waits[] = (int)$row['minutes'];
            if ($row['status'] !== 'retry') {
                break;
            }
        }
        return [$row, $waits];
    };
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503, 'https://masto.example/users/ann/inbox' => 503];
    apd_publish('While the server is away.');
    [$row, $waits] = $tries(20);
    bts_check($row['status'] === 'dead' && (int)$row['attempt_count'] === 14 && $waits === [1, 2, 4, 8, 16, 32, 64, 128, 256, 512, 1024, 1024, 1024, 1024], 'A post for a server that is away is tried 14 times, over ' . round(array_sum(array_slice($waits, 0, 13)) / 1440, 1) . ' days');

    apd_publish('Refused.');
    [$row] = $tries(3);
    bts_expect($row['status'] === 'retry', 'Another one waits after three tries');
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 401;
    [$row, $waits] = $tries(20);
    bts_check($row['status'] === 'dead' && count($waits) === 6 && $row['last_error'] === 'The remote inbox returned HTTP 401, 6 times in a row.', 'HTTP 401 is tried five more times, however often it was tried before (' . count($waits) . ', "' . $row['last_error'] . '")');

    // The same for the owner's actions and for answers to follows.
    foreach (['a like' => 503, 'a like that is refused' => 401] as $what => $status) {
        apd_sql('DELETE FROM {p}activitypub_deliveries');
        $GLOBALS['apd_answers']['https://masto.example/inbox'] = $status;
        bms_activitypub_owner_interact('Like', apd_note($ann, 'masto.example', 'ann'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
        [$row, $waits] = $tries(20);
        bts_check($row['status'] === 'dead' && count($waits) === ($status === 401 ? 6 : 14), 'So is ' . $what . ' (' . count($waits) . ' tries)');
    }
    $follower = (array)apd_sql('SELECT * FROM {p}activitypub_followers')[0];
    foreach ([503 => 14, 401 => 6] as $status => $expected) {
        apd_sql('DELETE FROM {p}activitypub_deliveries');
        $GLOBALS['apd_answers']['https://masto.example/inbox'] = $status;
        bms_activitypub_queue_follow_response($follower, 'accepted');
        [$row, $waits] = $tries(20);
        bts_check($row['status'] === 'dead' && count($waits) === $expected, 'And an answer to a follow, after HTTP ' . $status . ' (' . count($waits) . ' tries)');
    }
});

bts_section('A server that doesn\'t answer is asked once in a run', static function (): void {
    apd_clear();
    apd_follower('silent.example', 'sam');
    apd_follower('silent.example', 'sue', '');
    $GLOBALS['apd_answers'] = ['https://silent.example/inbox' => 0, 'https://silent.example/users/sue/inbox' => 0];
    for ($post = 0; $post < 12; $post++) {
        apd_publish('Waiting ' . $post);
    }
    apd_follower('masto.example', 'ann');
    apd_publish('The one post Ann gets.');
    apd_sql("UPDATE {p}activitypub_deliveries SET available_at = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE inbox_url LIKE 'https://silent.example/%'");
    bms_activitypub_run_publication_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher']);
    $sent = apd_sent();
    bts_check(count($sent) === 2 && $sent[1] === 'Create https://masto.example/inbox', 'With 26 deliveries for it waiting first, a run asks it once and goes on to the next server (' . bts_show($sent) . ')');
    $rows = array_count_values(array_column(apd_sql("SELECT attempt_count FROM {p}activitypub_deliveries WHERE inbox_url LIKE 'https://silent.example/%'"), 'attempt_count'));
    bts_check($rows === [1 => 1, 0 => 25] || $rows === [0 => 25, 1 => 1], 'The others count no try, and wait for the next run (' . bts_show($rows) . ')');
});

bts_section('Retry All Failed sends what is still right to send', static function (): void {
    apd_clear();
    $ann = apd_follower('masto.example', 'ann');
    $withdrawn = apd_publish('Taken back while it waited.');
    $kept = apd_publish('Still there.');
    apd_run();
    apd_sent();
    apd_sql("UPDATE {p}activitypub_deliveries SET status = 'dead', attempt_count = 14");
    apd_withdraw($withdrawn);
    $taken = apd_note($ann, 'masto.example', 'ann');
    $interact = static fn(string $note): array => bms_activitypub_owner_interact('Like', $note, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    $like = $interact($taken);
    $interact(apd_note($ann, 'masto.example', 'ann'));
    apd_sql("UPDATE {p}activitypub_owner_interactions SET state = 'undone' WHERE id = ?", [$like['interaction']['id']]);
    $follow = bms_activitypub_follow_remote_actor('https://masto.example/users/ann', $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 400;
    apd_run();
    apd_sent();
    $state = static fn(): string => (string)apd_sql('SELECT state FROM {p}activitypub_following WHERE id = ?', [$follow['following']['id']])[0]['state'];
    apd_sql("UPDATE {p}activitypub_deliveries SET status = 'dead'");
    bts_expect($state() === 'failed', 'A follow whose request is refused has failed');
    $GLOBALS['apd_answers'] = [];
    $result = bms_activitypub_retry_failed_deliveries();
    bts_check($result === ['queued' => 4, 'outdated' => 2, 'left' => 0], 'Of six that failed, four are queued, and two are out of date (' . bts_show($result) . ')');
    bts_check($state() === 'pending', 'The follow waits for its answer again');
    apd_run();
    $sent = array_map(static fn(string $line): string => strtok($line, ' '), apd_sent());
    sort($sent);
    bts_check($sent === ['Create', 'Delete', 'Follow', 'Like'], 'Sent are the post that is there, the withdrawal, the follow and the like that stands (' . bts_show($sent) . ')');
    $old = apd_sql("SELECT last_error FROM {p}activitypub_deliveries WHERE status = 'superseded' ORDER BY id");
    bts_check(array_column($old, 'last_error') === ['Not sent: the post is no longer published.', 'Not sent: it was taken back or answered already.'], 'The post that was withdrawn and the like that was taken back are not, and say why (' . bts_show($old) . ')');
});

bts_section('The owner\'s take-backs arrive in order', static function (): void {
    foreach (['Like', 'Announce', 'Follow'] as $type) {
        apd_clear();
        $ann = apd_follower('masto.example', 'ann');
        $note = apd_note($ann, 'masto.example', 'ann');
        $do = static function () use ($type, $note): int {
            $made = $type === 'Follow'
                ? bms_activitypub_follow_remote_actor('https://masto.example/users/ann', $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver'])['following']
                : bms_activitypub_owner_interact($type, $note, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver'])['interaction'];
            return (int)$made['id'];
        };
        $undo = static fn(int $id): array => $type === 'Follow' ? bms_activitypub_unfollow_remote_actor($id) : bms_activitypub_owner_undo_interaction($id);
        $types = static fn(): array => array_map(static fn(string $line): string => strtok($line, ' '), apd_sent());

        $result = $undo($do());
        apd_run();
        bts_check($types() === [] && $result['delivery_id'] === null, 'A ' . $type . ' taken back before it was tried: neither it nor its Undo is sent');

        $GLOBALS['apd_answers']['https://masto.example/inbox'] = 503;
        $id = $do();
        apd_run();
        $undo($id);
        $GLOBALS['apd_answers'] = [];
        apd_run();
        apd_run();
        $sent = $types();
        bts_check($sent === [$type, 'Undo'], 'One that got an error is not tried again after it was taken back, and its Undo is sent (' . bts_show($sent) . ')');

        $GLOBALS['apd_answers']['https://masto.example/inbox'] = 503;
        $id = $do();
        apd_run();
        $undo($id);
        apd_run();
        $do();
        $types();
        $GLOBALS['apd_answers'] = [];
        // The Undo's next try is hours away; the new one is due now.
        bms_activitypub_run_owner_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher']);
        $early = $types();
        apd_run();
        $sent = $types();
        bts_check($early === [] && $sent === ['Undo', $type], 'Made again while the Undo waits, it goes out after the Undo (' . bts_show($sent) . ')');
    }

    // A boost that reached one of two servers.
    apd_clear();
    $ann = apd_follower('masto.example', 'ann');
    apd_follower('other.example', 'bea');
    $boost = bms_activitypub_owner_interact('Announce', apd_note($ann, 'masto.example', 'ann'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    apd_sql("UPDATE {p}activitypub_deliveries SET available_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE inbox_url LIKE 'https://other.example/%'");
    bms_activitypub_run_owner_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher']);
    apd_sent();
    bms_activitypub_owner_undo_interaction((int)$boost['interaction']['id']);
    apd_run();
    bts_check(apd_sent() === ['Undo https://masto.example/inbox'], 'The Undo of a boost goes to the server that got the boost, and not to the one that never did');
});

bts_section('Deliveries hold nothing else up', static function (): void {
    apd_clear();
    apd_follower('masto.example', 'ann');
    apd_publish('Waits for its turn.');
    // Another run is waiting for a server: it holds the deliveries' lock.
    $lock = bms_scheduled_open_lock(bms_scheduled_deliveries_lock_path());
    bts_expect(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'The test holds the deliveries\' lock');
    $page = bms_parse_markdown_string(bms_build_markdown_document(['title' => 'due', 'slug' => 'due', 'status' => 'scheduled', 'content_type' => 'stream', 'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s')], 'A post that is due.'));
    $id = bms_schedule_post_page($page, 'scheduled', 'due.md', 1, apd_time(3600));
    apd_sql('UPDATE {p}posts SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = ?', [$id]);
    $run = bms_run_due_tasks('server_cron', true);
    bts_check($run['ok'] && (string)apd_sql('SELECT status FROM {p}posts WHERE id = ?', [$id])[0]['status'] === 'published', 'A post that is due goes out meanwhile (' . $run['message'] . ')');
    bts_check(str_contains($run['message'], 'The ActivityPub deliveries of another run are still under way.') && array_unique(apd_deliveries()) === ['Create https://masto.example/inbox pending'], 'It sends nothing itself, and says why');
    flock($lock, LOCK_UN);
    fclose($lock);

    $old = new BmsActivityPubDeliveryRun();
    (function (): void { $this->began -= 25; })->call($old);
    apd_run($old);
    bts_check(apd_sent() === [] && count(apd_sql('SELECT id FROM {p}activitypub_deliveries WHERE attempt_count = 0')) === 2, 'A run that is 25 seconds old starts no delivery, and counts no try');
    apd_run();
    bts_check(count(apd_sent()) === 2, 'The next one sends them');
});

bts_finish('ActivityPub deliveries test');
