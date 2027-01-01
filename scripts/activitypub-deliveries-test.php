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
 * - a post goes to a server before its edit, which waits while the post waits
 *   for its next try (Work 93), also when the server's inbox is another one by
 *   then; one that is taken down meanwhile sends neither. Many edits that wait
 *   cost a run nothing, and don't come before a new post;
 * - followers on one server that is away, who get a new inbox one after the
 *   other, share the delivery that waits there: each gets the post, also when
 *   the first is blocked meanwhile or their inbox changes back, and the
 *   server gets it once (Work 94);
 * - a delivery is tried for nearly three days, also when HTTP 429 names a
 *   short time, HTTP 401 five more times, and a server that doesn't answer is
 *   asked once in a run;
 * - Admin's Retry All Failed sends what is still right to send;
 * - what the owner takes back arrives in order: an action that was never
 *   tried isn't sent, nor is its Undo; one that was is followed by its Undo;
 * - the records of settled deliveries go after 30 days, what reads them goes
 *   on working, and Admin's queue checks are quick with 10,000 of them;
 * - an answer to a follower supersedes only that follower's own earlier one;
 * - while a run waits for a server, the next run does its other tasks, and a
 *   run starts no delivery after 25 seconds;
 * - a run and a press of Retry at the same moment both finish, and a server
 *   gets a post once (Work 95).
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

    // Too many requests: the longer of Retry-After and the usual time.
    $usual = [1, 2, 4, 8, 16, 32, 64, 128, 256, 512, 1024, 1024, 1024, 1024];
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 429;
    foreach (['none' => [[], $usual], '600' => [['retry-after' => ['600']], [10, 10, 10, 10, 16, 32, 64, 128, 256, 512, 1024, 1024, 1024, 1024]], '7200' => [['retry-after' => ['7200']], [120, 120, 120, 120, 120, 120, 120, 128, 256, 512, 1024, 1024, 1024, 1024]],
        'a day, and a long one' => [['retry-after' => ['999999']], array_fill(0, 14, 1440)], 'a date gone by' => [['retry-after' => ['Wed, 21 Oct 2015 07:28:00 GMT']], $usual]] as $after => [$headers, $right]) {
        $GLOBALS['apd_headers'] = ['https://masto.example/inbox' => $headers];
        apd_publish('Too many: ' . $after);
        [$row, $waits] = $tries(20);
        bts_check($row['status'] === 'dead' && $waits === $right, 'After HTTP 429 with Retry-After ' . $after . ' the tries wait ' . implode(', ', $waits) . ' minutes');
    }
    // A number of seconds or a date of HTTP, whatever the site's time zone (Work 89). Anything else is no answer.
    $zone = date_default_timezone_get();
    $wrong = [];
    foreach (['America/New_York', 'Asia/Tokyo', 'UTC'] as $name) {
        date_default_timezone_set($name);
        $at = time() + 7200;
        foreach (['600' => 600, '0' => 1, '999999' => 86400, gmdate('D, d M Y H:i:s', $at) . ' GMT' => 7200, gmdate('l, d-M-y H:i:s', $at) . ' GMT' => 7200, gmdate('D M ', $at) . str_pad(gmdate('j', $at), 2, ' ', STR_PAD_LEFT) . gmdate(' H:i:s Y', $at) => 7200, 'Wed, 21 Oct 2015 07:28:00 GMT' => 1,
            '' => 77, '-5' => 77, '+5' => 77, '1.5' => 77, 'tomorrow' => 77, 'soon' => 77, '5 minutes' => 77, '2099-01-01' => 77, 'Mon, 21 Oct 2099 07:28:00 GMT' => 77, 'Wed, 99 Oct 2099 07:28:00 GMT' => 77] as $value => $right) {
            $seconds = bms_activitypub_retry_after_seconds(['headers' => ['retry-after' => [(string)$value]]], 77);
            if (abs($seconds - $right) > ($right === 7200 ? 2 : 0)) {
                $wrong[] = $name . ' ' . $value . ': ' . $seconds;
            }
        }
    }
    date_default_timezone_set($zone);
    bts_check($wrong === [], 'Retry-After is read as seconds or as a date of HTTP, and as nothing else (' . bts_show($wrong) . ')');
    $GLOBALS['apd_headers'] = [];
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 503;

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

bts_section('A new post doesn\'t wait behind servers that don\'t answer', static function (): void {
    apd_clear();
    apd_follower('silent.example', 'sam');
    apd_publish('Waits for a server that is away.');
    $GLOBALS['apd_answers'] = ['https://silent.example/inbox' => 0];
    apd_run();
    apd_follower('masto.example', 'ann');
    $GLOBALS['apd_answers'] = ['https://silent.example/inbox' => 503];
    apd_publish('New.');
    apd_sent();
    apd_sql("UPDATE {p}activitypub_deliveries SET available_at = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE attempt_count > 0");
    bms_activitypub_run_publication_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher']);
    $tries = array_column(apd_sql("SELECT attempt_count FROM {p}activitypub_deliveries WHERE inbox_url LIKE 'https://silent.example/%' ORDER BY id"), 'attempt_count');
    $sent = apd_sent();
    bts_expect(count($sent) === 3, 'Three are sent');
    bts_check(in_array('Create https://masto.example/inbox', array_slice($sent, 0, 2), true) && array_map('intval', $tries) === [2, 1], 'First tries go before one that is tried again, though that one waits longer (' . bts_show($sent) . ')');
});

bts_section('A post that is tried again goes before its edit', static function (): void {
    apd_clear();
    apd_follower('masto.example', 'ann');
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
    $post = apd_publish('First.');
    apd_run();
    bms_update_stream_post_body((array)bms_find_database_content_by_id($post, ['published']), 'Second.');
    $GLOBALS['apd_answers'] = [];
    apd_sent();
    apd_run();
    $sent = apd_sent();
    bts_check($sent === ['Create https://masto.example/inbox', 'Update https://masto.example/inbox'], 'The post, then the edit (' . bts_show($sent) . ')');

    // While the post waits for its next try, so does its edit, and only there (Work 93).
    $wait = static function (int $seconds): void {
        apd_sql("UPDATE {p}activitypub_deliveries SET available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL {$seconds} SECOND) WHERE status = 'retry'");
    };
    $run = static function (): array {
        apd_sent();
        bms_activitypub_run_publication_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher']);
        $sent = apd_sent();
        return count(array_unique($sent)) === count($sent) ? $sent : ['one twice', ...$sent];
    };
    $edit = static fn(int $post, string $body): mixed => bms_update_stream_post_body((array)bms_find_database_content_by_id($post, ['published']), $body);
    apd_clear();
    apd_follower('masto.example', 'ann');
    apd_follower('other.example', 'bob');
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
    $post = apd_publish('Third.');
    $run();
    $edit($post, 'Fourth.');
    $GLOBALS['apd_answers'] = [];
    $wait(600);
    $meanwhile = [$run(), $run()];
    $wait(0);
    $after = $run();
    bts_check_same([$meanwhile, $after], [[['Update https://other.example/inbox'], []], ['Create https://masto.example/inbox', 'Update https://masto.example/inbox']], 'An edit waits as long as the post does, and elsewhere it goes at once:');
    // An edit whose first try failed doesn't hold up the next one.
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
    $edit($post, 'Fifth.');
    $run();
    $GLOBALS['apd_answers'] = [];
    $wait(600);
    $edit($post, 'Sixth.');
    bts_check($run() === ['Update https://masto.example/inbox', 'Update https://other.example/inbox'], 'Once the server has the post, a later edit goes though an earlier one waits');
    // Taken down meanwhile: neither the post nor its edit goes out any more.
    apd_clear();
    apd_follower('masto.example', 'ann');
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
    $post = apd_publish('Seventh.');
    $run();
    $edit($post, 'Eighth.');
    $wait(600);
    $GLOBALS['apd_answers'] = [];
    apd_withdraw($post);
    $down = [$run()];
    $wait(0);
    $down[] = $run();
    bts_check_same([$down, apd_deliveries()], [[['Delete https://masto.example/inbox'], []], ['Create https://masto.example/inbox superseded', 'Update https://masto.example/inbox superseded', 'Delete https://masto.example/inbox delivered']], 'Taken down while both wait, the post\'s Delete goes at once, and neither is sent:');

    // The inbox is another one by the time of the edit: the profile that names it was fetched after a 404, or for another reason.
    foreach (['answered 404' => 404, 'didn\'t answer' => 503] as $how => $answer) {
        apd_clear();
        $ann = apd_follower('masto.example', 'ann');
        apd_follower('masto.example', 'amy');
        $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => $answer];
        $GLOBALS['apd_profiles']['https://masto.example/users/ann']['endpoints']['sharedInbox'] = 'https://masto.example/new';
        $post = apd_publish('Moves.');
        $run();
        if ($answer === 503) {
            apd_sql("UPDATE {p}activitypub_remote_actors SET shared_inbox_url = 'https://masto.example/new' WHERE id = ?", [$ann]);
        }
        $wait(600);
        $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
        $edit($post, 'Moved.');
        $meanwhile = [$run(), $run()];
        $GLOBALS['apd_answers'] = [];
        $wait(0);
        bts_check_same([$meanwhile, $run()], [[['Create https://masto.example/new', 'Update https://masto.example/new'], []], ['Create https://masto.example/inbox', 'Update https://masto.example/inbox']], 'Where the old inbox ' . $how . ' and one of two followers has a new one, that one gets the post, then the edit, and the other waits for both:');
    }

    // The inbox is another one for a while, and the first again.
    apd_clear();
    $ann = apd_follower('masto.example', 'ann');
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503, 'https://masto.example/new' => 503];
    $post = apd_publish('There and back.');
    $run();
    $moves = static fn(string $inbox): mixed => apd_sql('UPDATE {p}activitypub_remote_actors SET shared_inbox_url = ? WHERE id = ?', ['https://masto.example/' . $inbox, $ann]);
    $moves('new');
    $edit($post, 'There and back again.');
    $run();
    $moves('inbox');
    $GLOBALS['apd_answers'] = [];
    $wait(0);
    bts_check_same([...$run(), ...$run()], ['Create https://masto.example/inbox', 'Update https://masto.example/inbox'], 'Where the old inbox is the right one again, it gets the post, then the edit:');

    // Retry on the post in Admin, before its time: the edit goes right after it.
    apd_clear();
    apd_follower('masto.example', 'ann');
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
    $post = apd_publish('By hand.');
    $run();
    $wait(36000);
    $edit($post, 'By hand, edited.');
    $GLOBALS['apd_answers'] = [];
    bts_expect(bms_activitypub_retry_delivery((int)apd_sql('SELECT MIN(id) AS id FROM {p}activitypub_deliveries')[0]['id']), 'Retry takes the post');
    bts_check_same($run(), ['Create https://masto.example/inbox', 'Update https://masto.example/inbox'], 'Once the post has arrived, its edit waits no longer:');

    // Ten posts wait for 20 servers that are away, and each is edited three times. A new post goes out first, also once those are due again.
    apd_clear();
    for ($server = 0; $server < 20; $server++) {
        apd_follower('away' . $server . '.example', 'ann');
        $GLOBALS['apd_answers']['https://away' . $server . '.example/inbox'] = 503;
    }
    $posts = [];
    for ($number = 0; $number < 10; $number++) {
        $posts[] = apd_publish('Waits ' . $number . '.');
    }
    apd_sql("UPDATE {p}activitypub_deliveries SET status = 'retry', attempt_count = 5, last_attempt_at = UTC_TIMESTAMP(), available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 40 MINUTE)");
    foreach ([...$posts, ...$posts, ...$posts] as $number => $post) {
        $edit($post, 'Edited, the ' . $number . '. time.');
    }
    $waiting = apd_sql("SELECT status, last_error, COUNT(*) AS number, MIN(available_at > DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)) AS later FROM {p}activitypub_deliveries WHERE payload_json LIKE '%\"type\":\"Update\"%' GROUP BY status, last_error");
    bts_check_same(array_map('strval', $waiting[0] ?? []), ['status' => 'retry', 'last_error' => 'Waiting: the post itself has not reached this server yet.', 'number' => '600', 'later' => '1'], 'Each of 600 edits has the time of its post\'s next try, and says what it waits for:');
    $began = microtime(true);
    $nothing = $run();
    $seconds = microtime(true) - $began;
    bts_check($nothing === [] && $seconds < 1, 'A run passes them over in ' . round($seconds, 2) . ' s');
    // As an earlier version left them: due, though their posts aren't.
    apd_sql("UPDATE {p}activitypub_deliveries SET status = 'pending', last_error = NULL, available_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 9 MINUTE) WHERE payload_json LIKE '%\"type\":\"Update\"%'");
    $runs = 0;
    do {
        $sent = $run();
        $left = (int)apd_sql("SELECT COUNT(*) AS number FROM {p}activitypub_deliveries WHERE status = 'pending'")[0]['number'];
    } while ($sent === [] && $left > 0 && ++$runs < 5);
    bts_check($sent === [] && $left === 0, 'Edits an earlier version queued wait as well (' . bts_show([$sent, $left]) . ')');
    apd_follower('masto.example', 'ann');
    $wait(0);
    apd_publish('New.');
    $new = $run();
    bts_check(count($new) === 20 && array_filter($new, static fn(string $line): bool => !str_starts_with($line, 'Create ')) === []
        && (int)apd_sql("SELECT COUNT(*) AS number FROM {p}activitypub_deliveries WHERE attempt_count = 6")[0]['number'] === 0, 'When those posts are due again, a new post goes out before them (' . bts_show(array_slice($new, 0, 3)) . ')');

    // Deliveries waiting for 3,000 servers, among 100,000 that were sent.
    $digits = '(SELECT 0 AS n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    foreach (['owner_activity' => 'NULL', 'publication' => '1'] as $type => $event) {
        apd_sql('DELETE FROM {p}activitypub_deliveries');
        apd_sql("INSERT INTO {p}activitypub_deliveries (delivery_type, event_id, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, status, available_at, created_at, updated_at) SELECT '{$type}', {$event}, 'https://masto.example/notes/1', 'https://example.test/x', REPEAT('x', 1500), SHA2(k, 256), CONCAT('https://s', k, '.example/inbox'), 'pending', NOW(), NOW(), NOW() FROM (SELECT a.n + 10 * b.n + 100 * c.n + 1000 * d.n AS k FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d) x WHERE k < 3000");
        apd_sql("INSERT INTO {p}activitypub_deliveries (delivery_type, event_id, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, status, available_at, created_at, updated_at) SELECT '{$type}', {$event}, 'https://masto.example/notes/1', 'https://example.test/x', '{}', SHA2(CONCAT('sent', k), 256), 'https://sent.example/inbox', 'delivered', NOW(), NOW(), NOW() FROM (SELECT a.n + 10 * b.n + 100 * c.n + 1000 * d.n + 10000 * e.n AS k FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d, {$digits} e) x");
        apd_sql("INSERT INTO {p}activitypub_deliveries (delivery_type, event_id, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, status, available_at, created_at, updated_at) SELECT delivery_type, event_id, object_uri, activity_uri, payload_json, SHA2(CONCAT('late', id), 256), CONCAT(inbox_url, '/late'), 'pending', NOW() - INTERVAL 1 DAY, NOW(), NOW() FROM {p}activitypub_deliveries WHERE status = 'pending' ORDER BY id LIMIT 20");
        $taken = [];
        $began = microtime(true);
        for ($next = 0; $next < 5; $next++) {
            bms_activitypub_claim_next_delivery($type, new BmsActivityPubDeliveryRun(), $taken);
        }
        $seconds = (microtime(true) - $began) / 5;
        bts_check(count(array_unique($taken)) === 5 && $seconds < 0.5, 'With 3,000 waiting and 100,000 sent, finding the next ' . $type . ' takes ' . round($seconds, 2) . ' s');
    }
});

bts_section('Followers whose server moves while it is away get the post once', static function (): void {
    $away = ['https://masto.example/inbox' => 503, 'https://masto.example/new' => 503];
    $moves = static fn(int $actor, string $inbox): mixed => apd_sql('UPDATE {p}activitypub_remote_actors SET shared_inbox_url = ? WHERE id = ?', ['https://masto.example/' . $inbox, $actor]);
    $block = static fn(string $name): mixed => bms_activitypub_block_actor('https://masto.example/users/' . $name);
    /** Whom what waits is for, by inbox, but for the answer to one who is blocked. */
    $waiting = static function (): array {
        $names = array_column(apd_sql('SELECT id, preferred_username FROM {p}activitypub_remote_actors'), 'preferred_username', 'id');
        $rows = apd_sql("SELECT inbox_url, recipient_actor_ids_json AS ids FROM {p}activitypub_deliveries WHERE status IN ('pending', 'retry') AND delivery_type <> 'follower_response' ORDER BY inbox_url, id");
        return array_map(static fn(array $row): string => basename((string)$row['inbox_url']) . ' for ' . implode(' and ', array_map(static fn(int $id): string => (string)$names[$id], json_decode((string)$row['ids'], true))), $rows);
    };
    // Each step but the last is a run that finds the server away.
    $try = static function (string $what, callable ...$steps) use ($away, $moves): array {
        apd_clear();
        $ann = apd_follower('masto.example', 'ann');
        $amy = apd_follower('masto.example', 'amy');
        $GLOBALS['apd_answers'] = $away;
        $what === 'post' ? apd_publish('Moves.') : bms_activitypub_owner_interact('Announce', apd_note($ann, 'masto.example', 'ann'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
        apd_run();
        foreach ($steps as $step) {
            $step($ann, $amy);
            apd_run();
        }
        return [$ann, $amy];
    };
    $arrives = static function (): array {
        $GLOBALS['apd_answers'] = [];
        apd_sent();
        apd_run();
        $sent = apd_sent();
        apd_run();
        return array_values(array_filter([...$sent, ...apd_sent()], static fn(string $line): bool => !str_starts_with($line, 'Reject')));
    };
    $first = static fn(int $ann, int $amy): mixed => $moves($ann, 'new');
    $second = static fn(int $ann, int $amy): mixed => $moves($amy, 'new');
    foreach (['post' => 'Create', 'boost' => 'Announce'] as $what => $type) {
        $once = [$type . ' https://masto.example/new'];
        $try($what, $first, $second);
        bts_check_same($waiting(), ['new for ann and amy'], 'A ' . $what . ' for two followers whose inbox changes at different times waits, for both, at the new one:');
        bts_check_same($arrives(), $once, 'Their server gets it once:');
        $try($what, $first, $second);
        $block('ann');
        bts_check_same([$waiting(), $arrives()], [['new for amy'], $once], 'The first is blocked, and the other still gets the ' . $what . ':');
        $try($what, $first, static fn(): mixed => $block('ann'), $second);
        bts_check_same([$waiting(), $arrives()], [['new for amy'], $once], 'So does the other when the first is blocked before its own inbox changes:');
    }

    // There and back: each inbox has the ones who are there by now.
    $try('post', $first, static fn(int $ann): mixed => $moves($ann, 'inbox'), $second);
    bts_check_same([$waiting(), $arrives()], [['inbox for ann', 'new for amy'], ['Create https://masto.example/inbox', 'Create https://masto.example/new']], 'The first goes back and the other goes on, and each gets the post where they are:');
    $try('post', $first, $second, static fn(int $ann): mixed => $moves($ann, 'inbox'), static fn(int $ann, int $amy): mixed => $moves($amy, 'inbox'));
    $block('ann');
    bts_check_same([$waiting(), $arrives()], [['inbox for amy'], ['Create https://masto.example/inbox']], 'Both go back, one after the other, and the first is blocked:');

    // The new inbox has the post by the time the second one's is it.
    [$ann, $amy] = $try('post', $first);
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
    apd_run();
    $moves($amy, 'new');
    bts_check_same($arrives(), [], 'What an inbox got already isn\'t sent there again:');

    // A run that took the delivery before the second one joined it.
    [$ann, $amy] = $try('post', $first);
    $taken = apd_sql("SELECT * FROM {p}activitypub_deliveries WHERE inbox_url LIKE '%/new'")[0];
    $moves($amy, 'new');
    bms_activitypub_reconcile_delivery_target(apd_sql("SELECT * FROM {p}activitypub_deliveries WHERE inbox_url LIKE '%/inbox'")[0]);
    $sends = bms_activitypub_reconcile_delivery_target($taken);
    bts_check($waiting() === ['new for ann and amy'] && json_decode((string)($sends['recipient_actor_ids_json'] ?? ''), true) === [$ann, $amy], 'One who joins a delivery after it was read stays in it (' . bts_show([$waiting(), $sends['recipient_actor_ids_json'] ?? null]) . ')');

    // A post that is taken down meanwhile doesn't come back for the second one.
    [$ann, $amy] = $try('post', $first);
    $post = (int)apd_sql('SELECT MAX(id) AS id FROM {p}posts')[0]['id'];
    apd_withdraw($post);
    apd_run();
    $moves($amy, 'new');
    $sent = $arrives();
    bts_check(array_filter($sent, static fn(string $line): bool => str_starts_with($line, 'Create')) === [], 'A post that is taken down isn\'t sent to the second one either (' . bts_show($sent) . ')');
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

    // A like whose account moved to another inbox after its first try.
    apd_clear();
    $ann = apd_follower('masto.example', 'ann');
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 503;
    $like = bms_activitypub_owner_interact('Like', apd_note($ann, 'masto.example', 'ann'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    apd_run();
    apd_sql("UPDATE {p}activitypub_remote_actors SET inbox_url = 'https://moved.example/ann/inbox', shared_inbox_url = NULL WHERE id = ?", [$ann]);
    apd_sql("UPDATE {p}activitypub_deliveries SET available_at = UTC_TIMESTAMP()");
    $row = apd_sql("SELECT * FROM {p}activitypub_deliveries WHERE delivery_type = 'owner_activity'")[0];
    bts_expect(bms_activitypub_reconcile_delivery_target($row) === null, 'The like follows its account to the new inbox');
    apd_sent();
    bms_activitypub_owner_undo_interaction((int)$like['interaction']['id']);
    apd_run();
    $sent = apd_sent();
    bts_check($sent === ['Undo https://moved.example/ann/inbox'], 'Taken back before a try there, its Undo is sent, since the first try may have arrived (' . bts_show($sent) . ')');

    // The same, moved before its first try, and then a server that is away.
    apd_clear();
    $ann = apd_follower('masto.example', 'ann');
    $like = bms_activitypub_owner_interact('Like', apd_note($ann, 'masto.example', 'ann'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    apd_sql("UPDATE {p}activitypub_remote_actors SET inbox_url = 'https://moved.example/ann/inbox', shared_inbox_url = NULL WHERE id = ?", [$ann]);
    $taken = [];
    $row = (array)bms_activitypub_claim_next_delivery('owner_activity', new BmsActivityPubDeliveryRun(), $taken);
    bts_expect(bms_activitypub_reconcile_delivery_target($row) === null, 'A like that was never tried follows its account');
    apd_sent();
    bms_activitypub_owner_undo_interaction((int)$like['interaction']['id']);
    apd_run();
    bts_check(apd_sent() === [], 'Taken back then, neither it nor its Undo is sent');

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

bts_section('Delivery records are kept for 30 days', static function (): void {
    apd_clear();
    $ann = apd_follower('masto.example', 'ann');
    apd_follower('other.example', 'bea');
    $post = apd_publish('An old post.');
    apd_run();
    apd_sent();
    apd_sql("INSERT INTO {p}activitypub_deliveries (delivery_type, activity_uri, payload_json, dedupe_key, inbox_url, status, available_at, last_error, created_at, updated_at) SELECT 'owner_activity', CONCAT('https://example.test/a/', s), '{}', SHA2(CONCAT(s, a), 256), 'https://masto.example/inbox', s, UTC_TIMESTAMP() - INTERVAL 90 DAY, 'x', UTC_TIMESTAMP() - INTERVAL 90 DAY, UTC_TIMESTAMP() - INTERVAL a DAY FROM (SELECT 'delivered' AS s UNION SELECT 'superseded' UNION SELECT 'dead' UNION SELECT 'cancelled' UNION SELECT 'retry') k, (SELECT 29 AS a UNION SELECT 31) d");
    apd_sql("UPDATE {p}activitypub_deliveries SET updated_at = UTC_TIMESTAMP() - INTERVAL 31 DAY WHERE inbox_url = 'https://masto.example/inbox' AND delivery_type = 'publication'");
    $handler = bms_scheduled_task_handlers()['activitypub_delivery_records']['handler'];
    $result = $handler([]);
    $left = array_column(apd_sql("SELECT status, COUNT(*) AS n FROM {p}activitypub_deliveries WHERE delivery_type = 'owner_activity' GROUP BY status"), 'n', 'status');
    ksort($left);
    bts_check($result['count'] === 3 && $left === ['cancelled' => 2, 'dead' => 2, 'delivered' => 1, 'retry' => 2, 'superseded' => 1], 'Those sent or superseded 31 days ago go, and those that failed, were cancelled or wait stay (' . bts_show([$result, $left]) . ')');
    apd_sql("DELETE FROM {p}activitypub_deliveries WHERE delivery_type = 'owner_activity'");

    $event = apd_sql('SELECT id FROM {p}activitypub_publication_events ORDER BY id DESC LIMIT 1')[0]['id'];
    bms_activitypub_update_publication_event_status((int)$event);
    bts_check((string)apd_sql('SELECT status FROM {p}activitypub_publication_events WHERE id = ?', [$event])[0]['status'] === 'completed' && count(bms_activitypub_publication_delivery_rows()) === 1, 'The post\'s record stays completed, and Admin lists what is left');
    apd_withdraw($post);
    apd_run();
    $sent = apd_sent();
    sort($sent);
    bts_check($sent === ['Delete https://masto.example/inbox', 'Delete https://other.example/inbox'], 'A later withdrawal still reaches everyone (' . bts_show($sent) . ')');
    $like = bms_activitypub_owner_interact('Like', apd_note($ann, 'masto.example', 'ann'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    apd_run();
    apd_sql('DELETE FROM {p}activitypub_deliveries');
    apd_sent();
    bms_activitypub_owner_undo_interaction((int)$like['interaction']['id']);
    apd_run();
    bts_check(apd_sent() === ['Undo https://masto.example/inbox'], 'So does the Undo of an old like');
});

bts_section('An answer to a follower supersedes only that follower\'s own', static function (): void {
    apd_clear();
    foreach (['ann', 'bea'] as $name) {
        apd_follower('masto.example', $name, '', 'pending');
    }
    $id = static fn(string $name): int => (int)apd_sql('SELECT id FROM {p}activitypub_followers WHERE actor_uri = ?', ['https://masto.example/users/' . $name])[0]['id'];
    // An answer of an earlier version that nobody's row names any more.
    apd_sql("INSERT INTO {p}activitypub_deliveries (delivery_type, activity_uri, payload_json, dedupe_key, inbox_url, status, available_at, created_at, updated_at) VALUES ('follower_response', 'https://example.test/activitypub/activities/follow-response/9/accept/old', '{\"id\":\"https://example.test/activitypub/activities/follow-response/9/accept/old\",\"type\":\"Accept\"}', SHA2('old', 256), 'https://masto.example/users/old/inbox', 'pending', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    bms_activitypub_moderate_follower($id('ann'), 'approve');
    bms_activitypub_moderate_follower($id('bea'), 'approve');
    bms_activitypub_moderate_follower($id('ann'), 'reject');
    apd_run();
    $sent = apd_sent();
    sort($sent);
    bts_check($sent === ['Accept https://masto.example/users/bea/inbox', 'Reject https://masto.example/users/ann/inbox'], 'Each gets the newest answer, and one that is nobody\'s any more isn\'t sent (' . bts_show($sent) . ')');
    bms_activitypub_moderate_follower($id('ann'), 'approve');
    bms_activitypub_moderate_follower($id('bea'), 'approve');
    apd_run();
    bts_check(apd_sent() === ['Accept https://masto.example/users/ann/inbox'], 'Approved again after a Reject, the follower is told so, and one approved twice is told once');

    // 3,000 answers wait for servers that are away.
    $digits = '(SELECT 0 AS n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    apd_sql("INSERT INTO {p}activitypub_followers (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, response_activity_uri, followed_at, created_at, updated_at) SELECT 1, CONCAT('https://many.example/', k), CONCAT('https://many.example/f/', k), 1, 'accepted', CONCAT('https://example.test/r/', k), NOW(), NOW(), NOW() FROM (SELECT a.n + 10 * b.n + 100 * c.n + 1000 * d.n AS k FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d) x WHERE k < 3000");
    apd_sql("INSERT INTO {p}activitypub_deliveries (delivery_type, activity_uri, payload_json, dedupe_key, inbox_url, status, available_at, created_at, updated_at) SELECT 'follower_response', response_activity_uri, REPEAT('x', 1500), SHA2(response_activity_uri, 256), 'https://many.example/inbox', 'retry', NOW(), NOW(), NOW() FROM {p}activitypub_followers WHERE actor_uri LIKE 'https://many.example/%'");
    $began = microtime(true);
    bms_activitypub_moderate_follower($id('ann'), 'reject');
    $seconds = microtime(true) - $began;
    bts_check($seconds < 0.5 && count(apd_sql("SELECT id FROM {p}activitypub_deliveries WHERE status = 'retry'")) === 3000, 'With 3,000 others waiting, an answer takes ' . round($seconds, 2) . ' s and leaves them waiting');
});

bts_section('Admin\'s queue checks with 10,000 records', static function (): void {
    apd_clear();
    apd_follower('masto.example', 'ann');
    apd_publish('Copied ten thousand times.');
    apd_run();
    $digits = '(SELECT 0 AS n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    apd_sql("INSERT INTO {p}activitypub_deliveries (delivery_type, event_id, publication_generation, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, status, available_at, created_at, updated_at) SELECT s.delivery_type, s.event_id, s.publication_generation, s.object_uri, s.activity_uri, s.payload_json, SHA2(CONCAT('copy', k), 256), CONCAT('https://s', k, '.example/inbox'), s.recipient_actor_ids_json, IF(k % 3 = 0, 'dead', 'delivered'), NOW(), NOW(), NOW() FROM {p}activitypub_deliveries s, (SELECT a.n + 10 * b.n + 100 * c.n + 1000 * d.n AS k FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d) x WHERE s.delivery_type = 'publication'");
    $began = microtime(true);
    $issues = bms_activitypub_queue_issues(500);
    $seconds = microtime(true) - $began;
    bts_check($issues === [] && $seconds < 1.0, 'None is a double, and that takes ' . round($seconds, 2) . ' s');
    apd_sql("UPDATE {p}activitypub_deliveries SET inbox_url = 'http://plain.example/inbox' WHERE status = 'dead' ORDER BY id LIMIT 1");
    bts_check(array_column(bms_activitypub_queue_issues(), 'issue_code') === ['unsafe_inbox_url'], 'What is wrong with one is still found');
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

    // The folder can't be written by the account that runs cron, so the
    // deliveries' lock can't be made: here a folder stands in its place.
    unlink(bms_scheduled_deliveries_lock_path());
    mkdir(bms_scheduled_deliveries_lock_path());
    // None waits: these runs use no stand-ins.
    apd_sql('DELETE FROM {p}activitypub_deliveries');
    $taskLock = bms_scheduled_open_lock(bms_scheduled_tasks_lock_path());
    $ran = bms_run_scheduled_deliveries('server_cron', $taskLock);
    bts_check(isset($ran['activitypub_publications']) && !isset($ran['activitypub_deliveries']), 'Without a lock file of their own, deliveries run under the tasks\' lock (' . bts_show(array_keys($ran)) . ')');
    $other = bms_scheduled_open_lock(bms_scheduled_tasks_lock_path());
    flock($other, LOCK_EX | LOCK_NB);
    bts_check((bms_run_scheduled_deliveries('server_cron', $taskLock)['activitypub_deliveries']['status'] ?? '') === 'skipped', 'and not beside another run');
    fclose($other);
    rmdir(bms_scheduled_deliveries_lock_path());
    bms_run_due_tasks('public_traffic', true);
    bts_check(is_file(bms_scheduled_deliveries_lock_path()), 'A visit\'s run makes the lock file for the others');
    apd_publish('One more.');
    apd_publish('And another.');

    $old = new BmsActivityPubDeliveryRun();
    (function (): void { $this->began -= 25; })->call($old);
    apd_run($old);
    bts_check(apd_sent() === [] && count(apd_sql('SELECT id FROM {p}activitypub_deliveries WHERE attempt_count = 0')) === 2, 'A run that is 25 seconds old starts no delivery, and counts no try');
    apd_run();
    bts_check(count(apd_sent()) === 2, 'The next one sends them');
});

/** A statement of the site's that keeps count of those the database ended because another one waited for them. */
final class ApdStatement extends PDOStatement
{
    public function execute(?array $params = null): bool
    {
        try {
            return parent::execute($params);
        } catch (PDOException $e) {
            $GLOBALS['apd_ended'] += (int)($e->errorInfo[1] ?? 0) === 1213 ? 1 : 0;
            throw $e;
        }
    }
}

bts_section('A run and a press of Retry at the same moment', static function (): void {
    // The database ends one of two changes that wait for each other. Another
    // connection stands in for the second one here. It holds the place in the
    // index of a delivery whose status is $to, and once the site's change of
    // the delivery $id to that waits for it, it asks for this delivery. It has
    // more to undo, so the site's is the one that is ended.
    $other = <<<'PHP'
        [, $prefix, $to, $id] = $argv;
        $connect = static fn(): PDO => new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        [$pdo, $watch] = [$connect(), $connect()];
        $pdo->beginTransaction();
        $work = $pdo->prepare("INSERT INTO `{$prefix}analytics_daily` (report_date, page_path, page_views, updated_at) VALUES ('2026-01-01', ?, 1, UTC_TIMESTAMP())");
        for ($number = 1; $number <= 400; $number++) {
            $work->execute(['/at-once-' . $number]);
        }
        $pdo->query("SELECT id FROM `{$prefix}activitypub_deliveries` FORCE INDEX (status_available) WHERE status = '{$to}' FOR UPDATE")->fetchAll();
        echo "holds\n";
        for ($try = 0, $seen = 0; $try < 1000 && $seen < 5; $try++) {
            usleep(20000);
            $waits = array_filter($watch->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC), static fn(array $process): bool => str_contains((string)$process['Info'], "`{$prefix}activitypub_deliveries` SET status = '{$to}'"));
            $seen = $waits !== [] ? $seen + 1 : 0;
        }
        $pdo->query("SELECT id FROM `{$prefix}activitypub_deliveries` WHERE id = {$id} FOR UPDATE")->fetchAll();
        usleep(50000);
        $pdo->rollBack();
        PHP;
    $meanwhile = static function (string $to, int $id, callable $do) use ($other): mixed {
        $log = bts_temp_file('other-side', '.log');
        $process = bts_start([PHP_BINARY, '-r', $other, '--', bms_table_prefix(), $to, (string)$id], $log);
        for ($wait = 0; $wait < 1000 && !str_contains((string)file_get_contents($log), 'holds'); $wait++) {
            usleep(20000);
        }
        $GLOBALS['apd_ended'] = 0;
        bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ApdStatement::class]);
        try {
            return $do();
        } catch (PDOException $e) {
            return $e->getMessage();
        } finally {
            bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            bts_expect(bts_wait($process, 30) === 0 && $GLOBALS['apd_ended'] === 1, 'The database ends the site\'s change of a delivery to ' . $to . ' once');
        }
    };
    // The posts are due as they are, so nothing but the run changes them.
    $run = static function (): string {
        bms_activitypub_run_publication_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher']);
        return 'finished';
    };
    apd_clear();
    apd_follower('masto.example', 'ann');

    apd_publish('Taken by a run.');
    $id = (int)apd_sql('SELECT id FROM {p}activitypub_deliveries')[0]['id'];
    $answer = $meanwhile('processing', $id, $run);
    bts_check_same([$answer, apd_sent(), apd_deliveries()], ['finished', ['Create https://masto.example/inbox'], ['Create https://masto.example/inbox delivered']], 'A run that is ended as it takes a delivery goes on and sends it:');

    apd_sql('DELETE FROM {p}activitypub_deliveries');
    apd_publish('Sent once.');
    $id = (int)apd_sql('SELECT id FROM {p}activitypub_deliveries')[0]['id'];
    $answer = $meanwhile('delivered', $id, $run);
    apd_run();
    bts_check_same([$answer, apd_sent(), apd_deliveries()], ['finished', ['Create https://masto.example/inbox'], ['Create https://masto.example/inbox delivered']], 'One that is ended as it notes that the server has the post notes it, and the server gets the post once:');

    foreach (['Retry' => 'bms_activitypub_retry_delivery', 'Retry of a publication' => 'bms_activitypub_manual_retry_publication_delivery'] as $label => $retry) {
        apd_sql('DELETE FROM {p}activitypub_deliveries');
        $GLOBALS['apd_answers']['https://masto.example/inbox'] = 400;
        apd_publish('Refused, then sent again: ' . $label);
        apd_run();
        bts_expect(apd_deliveries() === ['Create https://masto.example/inbox dead'], 'The server refuses the post');
        unset($GLOBALS['apd_answers']['https://masto.example/inbox']);
        $id = (int)apd_sql('SELECT id FROM {p}activitypub_deliveries')[0]['id'];
        apd_sent();
        $answer = $meanwhile('retry', $id, static fn(): bool => $retry($id));
        $queued = apd_deliveries();
        apd_run();
        bts_check_same([$answer, $queued, apd_sent()], [true, ['Create https://masto.example/inbox retry'], ['Create https://masto.example/inbox']], 'A press of ' . $label . ' that is ended is done all the same, and the post is sent:');
    }
});

bts_finish('ActivityPub deliveries test');
