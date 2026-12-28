<?php
/**
 * What followers hear of posts that changed while ActivityPub was paused:
 * database regression test (Work 86A). Other servers are local fixtures, in
 * process: nothing leaves the machine.
 *
 * Covers:
 * - after Resume, the scheduled tasks send a Delete for each post followers
 *   have that isn't published any more, and an Update for each that was
 *   edited or has a new address, and nothing for any other post;
 * - a version that renders posts a little differently sends no Update for it;
 * - what an import wrote that wasn't to be sent isn't sent after Resume, and
 *   the owner's own edits, before or after it, are;
 * - they work in steps, and only while publications are recorded;
 * - the Delete goes out while the Profile is private too, and nothing of the
 *   Profile does;
 * - Admin's notice says that followers hear of a withdrawal later;
 * - a post's own ActivityPub address serves the post as it renders now;
 * - a new name, picture or About is sent once, and waits for Resume;
 * - one that waits ends once the Profile is private, with the reason in
 *   Admin's list, is sent once when the Profile is public again, and a later
 *   try carries the account as it is by then.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_appause_ci_* tables are created and
 * removed.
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
apd_start((string)getenv('BMS_ACTIVITYPUB_PAUSE_TEST_SOURCE') ?: dirname(__DIR__), 'appause');

/** Pause or resume, as Admin's form does. */
function app_paused(bool $paused): void
{
    $recorded = bms_activitypub_records_publications();
    apx_setting('activitypub_paused', $paused ? '1' : '0');
    bms_activitypub_recording_changed($recorded);
}

function app_page(int $id): array
{
    return (array)bms_find_database_content_by_id($id, ['published', 'drafts']);
}

/** The scheduled tasks' look at the posts, until it is done: how many steps it took. */
function app_catch_up(int $limit = 50): int
{
    for ($steps = 1; $steps < 30; $steps++) {
        bms_activitypub_catch_up($limit);
        if ((string)bms_setting('activitypub_catch_up', '') === '') {
            return $steps;
        }
    }
    return $steps;
}

/** What the followers' server gets now: "type of the post id" each, sorted. */
function app_heard(): array
{
    $GLOBALS['apd_bodies'] = [];
    apd_run();
    $heard = array_map(static fn(array $body): string => $body['type'] . ' ' . basename((string)($body['object']['id'] ?? '')), $GLOBALS['apd_bodies']);
    sort($heard);
    return $heard;
}

apd_follower('masto.example', 'ann');

bts_section('Posts changed during a pause', static function (): void {
    $names = ['withdrawn', 'trashed', 'deleted', 'edited', 'moved', 'untouched', 'pinned', 'reverted', 'backAgain', 'editedBefore'];
    $id = [];
    foreach ($names as $name) {
        $id[$name] = apd_publish('The post ' . $name . '.');
    }
    app_heard();
    // Another version rendered every post a little differently.
    apd_sql("UPDATE {p}activitypub_local_objects SET last_object_json = REPLACE(last_object_json, '<p>', '<p class=\\\\\"old\\\\\">') WHERE post_id <> ?", [$id['reverted']]);
    apd_sql("UPDATE {p}activitypub_local_objects SET updated_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    apd_sql("UPDATE {p}posts SET updated_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    // One was saved after followers were last told of it, before the pause.
    apd_sql("UPDATE {p}posts SET updated_at = UTC_TIMESTAMP() - INTERVAL 30 MINUTE WHERE id = ?", [$id['editedBefore']]);
    apd_sql("UPDATE {p}activitypub_local_objects SET content_hash = REPEAT('0', 64) WHERE post_id = ?", [$id['editedBefore']]);

    app_paused(true);
    bts_check(bms_activitypub_withdrawal_notice([$id['untouched']]) === ' ActivityPub is paused: your fediverse followers hear of it after you resume it.', 'While it is paused, Admin says that followers hear of a withdrawal later');
    apd_withdraw($id['withdrawn']);
    bms_delete_content_file('published', '', app_page($id['trashed']));
    bms_delete_content_file('published', '', app_page($id['deleted']));
    bms_delete_trash_item_permanently((int)apd_sql('SELECT id FROM {p}trash WHERE title LIKE ?', [(string)apd_sql('SELECT title FROM {p}posts WHERE id = ?', [$id['deleted']])[0]['title']])[0]['id']);
    bms_update_stream_post_body(app_page($id['edited']), 'Edited during the pause.');
    apd_sql("UPDATE {p}posts SET slug = 'another-address', updated_at = UTC_TIMESTAMP() WHERE id = ?", [$id['moved']]);
    apd_sql('UPDATE {p}posts SET is_pinned = 1, pinned_at = NOW(), updated_at = NOW() WHERE id = ?', [$id['pinned']]);
    bms_update_stream_post_body(app_page($id['reverted']), 'Something else.');
    bms_update_stream_post_body(app_page($id['reverted']), 'The post reverted.');
    apd_withdraw($id['backAgain']);
    $draft = app_page($id['backAgain']);
    bms_publish_file((string)$draft['filename'], $draft);
    $new = apd_publish('Published during the pause.');
    bts_check(bms_activitypub_withdrawal_notice([$new]) === '', 'It says nothing of a post they never got');
    bms_activitypub_catch_up();
    app_paused(true);

    app_paused(false);
    bts_check(bms_activitypub_withdrawal_notice([$id['untouched']]) === '', 'After Resume it says no more');
    $steps = app_catch_up(3);
    $heard = app_heard();
    $right = ['Delete ' . $id['withdrawn'], 'Delete ' . $id['trashed'], 'Delete ' . $id['deleted'], 'Update ' . $id['edited'], 'Update ' . $id['moved']];
    sort($right);
    bts_check($heard === $right, 'After Resume they hear of the five that changed, and of no other post (' . bts_show($heard) . ', right would be ' . bts_show($right) . ')');
    bts_check($steps > 1, 'It is worked out in steps (' . $steps . ')');
    $moved = array_values(array_filter($GLOBALS['apd_bodies'], static fn(array $body): bool => $body['type'] === 'Update' && basename($body['object']['id']) === (string)$id['moved']));
    bts_check(str_contains((string)($moved[0]['object']['url'] ?? ''), '/another-address/') && bms_activitypub_permalink_alias_target('delivery-post-5') !== '', 'The Update names the new address, and the old one leads there');
    app_paused(true);
    app_paused(false);
    app_catch_up();
    bts_check(app_heard() === [], 'After another pause with no change they hear nothing');

    // The rows a pause in an earlier version left: no time it began.
    apx_setting('activitypub_paused', '1');
    bms_update_stream_post_body(app_page($id['untouched']), 'Edited in another pause.');
    apx_setting('activitypub_paused', '0');
    apx_setting('activitypub_paused_at', '');
    app_catch_up();
    $heard = app_heard();
    bts_check(in_array('Update ' . $id['untouched'], $heard, true), 'Turned on again without Admin, an edit is told all the same (' . bts_show($heard) . ')');
});

bts_section('An import that isn\'t to be sent, during a pause', static function (): void {
    $edit = static function (int $id, string $body): void {
        bms_update_stream_post_body(app_page($id), $body);
    };
    $import = static fn(int $id, string $body) => bms_publication_import(false, static fn() => $edit($id, $body));
    $id = [];
    foreach (['imported', 'twice', 'editedAfter', 'editedBefore', 'putBack', 'movedBefore', 'resaved', 'running'] as $name) {
        $id[$name] = apd_publish('Followers have ' . $name . '.');
    }
    $checkIn = bms_parse_markdown_string(bms_build_markdown_document(['title' => 'Check-in', 'slug' => 'import-check-in', 'status' => 'published', 'content_type' => 'stream', 'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s'),
        'location_name' => 'Blue Cafe', 'location_locality' => 'Springfield', 'location_display_mode' => 'exact'], ''));
    $id['checkIn'] = bms_upsert_database_content(bms_database_content_page_for_status($checkIn, 'published', 'stream'), 'published', 'import-check-in.md', 1);
    app_heard();
    apd_sql('UPDATE {p}activitypub_local_objects SET updated_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    apd_sql('UPDATE {p}posts SET updated_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    // As an earlier version stored it: without the place.
    $place = app_page($id['checkIn']);
    $earlier = (string)((array)bms_publication_state($place, false))['content_hash'];
    bts_check($earlier !== (string)((array)bms_publication_state($place))['content_hash'], 'An earlier version stored another hash for a check-in without words');
    apd_sql('UPDATE {p}activitypub_local_objects SET content_hash = ? WHERE post_id = ?', [$earlier, $id['checkIn']]);
    // Imported while ActivityPub runs, and saved without a change in the pause.
    $import($id['running'], 'From a file, before the pause.');
    bts_check(app_heard() === [], 'While ActivityPub runs, the import sends nothing');
    app_paused(true);
    apd_sql('UPDATE {p}posts SET updated_at = UTC_TIMESTAMP() WHERE id = ?', [$id['running']]);
    apd_sql('UPDATE {p}posts SET updated_at = UTC_TIMESTAMP() WHERE id = ?', [$id['resaved']]);
    $edit($id['editedBefore'], 'Edited by the owner.');
    apd_sql("UPDATE {p}posts SET slug = 'moved-by-the-owner', updated_at = UTC_TIMESTAMP() WHERE id = ?", [$id['movedBefore']]);
    foreach ($id as $name => $post) {
        if ($name !== 'running') {
            $import($post, 'From a file: ' . $name . '.');
        }
    }
    $import($id['twice'], 'From a file, again.');
    $edit($id['editedAfter'], 'Edited by the owner after it.');
    $edit($id['putBack'], 'Followers have putBack.');
    app_paused(false);
    // An import before the scheduled tasks have looked at the posts.
    $import($id['imported'], 'From a file, right after Resume.');
    app_catch_up(3);
    $heard = app_heard();
    $right = ['Update ' . $id['editedBefore'], 'Update ' . $id['editedAfter'], 'Update ' . $id['movedBefore']];
    sort($right);
    bts_check($heard === $right, 'After Resume they hear of the posts the owner changed, and of none that only the import did (' . bts_show($heard) . ', right would be ' . bts_show($right) . ')');
    $told = [];
    foreach ($GLOBALS['apd_bodies'] as $body) {
        $told[(int)basename((string)$body['object']['id'])] = strip_tags((string)$body['object']['content']);
    }
    bts_check(str_contains($told[$id['editedBefore']] ?? '', 'From a file: editedBefore.') && str_contains($told[$id['editedAfter']] ?? '', 'Edited by the owner after it.'), 'with the whole post as it is');
    app_paused(true);
    app_paused(false);
    app_catch_up();
    bts_check(app_heard() === [], 'Another pause sends nothing');
    $edit($id['imported'], 'The owner\'s next edit.');
    bts_check(app_heard() === ['Update ' . $id['imported']], 'The owner\'s next edit of an imported post is sent');
});

bts_section('A pause that ends while the Profile is private', static function (): void {
    $id = apd_publish('Taken down in a pause.');
    app_heard();
    $told = (string)bms_setting('activitypub_actor_told', '');
    app_paused(true);
    apd_withdraw($id);
    $name = (string)apd_sql('SELECT display_name FROM {p}users WHERE id = 1')[0]['display_name'];
    apd_sql("UPDATE {p}users SET profile_visibility = 'private', display_name = 'Nobody hears this' WHERE id = 1");
    app_paused(false);
    app_catch_up();
    bms_activitypub_announce_actor();
    $GLOBALS['apd_bodies'] = [];
    $heard = app_heard();
    bts_check($heard === ['Delete ' . $id], 'After Resume, followers hear of the post that was taken down (' . bts_show($heard) . ')');
    bts_check(!str_contains((string)json_encode($GLOBALS['apd_bodies']), 'Nobody hears this') && (string)bms_setting('activitypub_actor_told', '') === $told, 'And nothing of the Profile');
    apd_sql("UPDATE {p}users SET profile_visibility = 'public', display_name = ? WHERE id = 1", [$name]);
});

bts_section('A post\'s own address serves the post as it renders now', static function (): void {
    $post = apd_publish('As it is now.');
    app_heard();
    apd_sql("UPDATE {p}activitypub_local_objects SET last_object_json = REPLACE(last_object_json, 'As it is now', 'As it was') WHERE post_id = ?", [$post]);
    $object = (array)bms_activitypub_local_object($post);
    bts_check(str_contains((string)bms_activitypub_live_object($post, $object)['content'], 'As it is now') && (string)bms_activitypub_live_object($post, $object)['id'] === (string)$object['object_uri'], 'The object is made anew, under its own address, though the post\'s text is the one it was sent with');
});

bts_section('A change of the owner\'s profile', static function (): void {
    apd_sql('DELETE FROM {p}activitypub_deliveries');
    apd_follower('other.example', 'bea');
    $name = static fn(string $name): int => apd_sql('UPDATE {p}users SET display_name = ? WHERE id = 1', [$name]);
    $told = static function (): array {
        bms_activitypub_announce_actor();
        $GLOBALS['apd_bodies'] = [];
        apd_run();
        return array_map(static fn(array $body): string => $body['type'] . ' ' . ($body['object']['name'] ?? '?'), $GLOBALS['apd_bodies']);
    };
    $name('Before');
    bts_check($told() === [], 'The first time it is only remembered');
    bts_check($told() === [], 'With no change nothing is sent');
    $name('Jo');
    $sent = $told();
    $body = $GLOBALS['apd_bodies'][0] ?? [];
    bts_check($sent === ['Update Jo', 'Update Jo'], 'A new name is sent to each follower\'s server (' . bts_show($sent) . ')');
    bts_check(($body['object']['id'] ?? '') === 'https://example.test/activitypub/actor' && str_starts_with((string)($body['id'] ?? ''), 'https://example.test/activitypub/actor#updates/') && isset($body['object']['publicKey'], $body['object']['inbox']), 'as an Update of the whole account');
    bts_check($told() === [], 'and once');
    bms_activitypub_create_signing_key();
    bts_check($told() === [], 'A new key alone sends none');

    app_paused(true);
    $name('Josephine');
    bts_check($told() === [], 'While ActivityPub is paused a new name waits');
    app_paused(false);
    bts_check($told() === ['Update Josephine', 'Update Josephine'], 'After Resume it is sent');

    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503];
    $name('One');
    $told();
    $name('Two');
    $told();
    $GLOBALS['apd_answers'] = [];
    $sent = $told();
    bts_check($sent === ['Update Two'], 'A server that was away gets the newest only (' . bts_show($sent) . ')');

    $name('Three');
    apx_setting('base_url', 'https://moved.test');
    bts_check($told() === [], 'Under a new address it is remembered again, and not sent');
    apx_setting('base_url', 'https://example.test');
    $told();
    apd_sql("UPDATE {p}users SET profile_visibility = 'private' WHERE id = 1");
    bts_check($told() === [], 'A private Profile is not sent');
    apd_sql("UPDATE {p}users SET profile_visibility = 'public', avatar_path = 'media/profiles/1/avatar/avatar-missing.jpg' WHERE id = 1");
    $name('Four');
    bts_check($told() === [], 'Nor is one whose picture can\'t be read here, which would take it away elsewhere');
});

bts_section('A change of the profile that waits for a server that is away', static function (): void {
    apd_sql('DELETE FROM {p}activitypub_deliveries');
    apd_sql("UPDATE {p}users SET profile_visibility = 'public', avatar_path = '' WHERE id = 1");
    apx_setting('activitypub_actor_told', '');
    $set = static fn(string $column, string $value): int => apd_sql('UPDATE {p}users SET ' . $column . ' = ? WHERE id = 1', [$value]);
    // What the two followers' servers get: "server name" each.
    $told = static function (): array {
        bms_activitypub_announce_actor();
        $GLOBALS['apd_bodies'] = [];
        apd_sent();
        apd_run();
        return array_map(static fn(string $sent, array $body): string => (string)parse_url(explode(' ', $sent)[1], PHP_URL_HOST) . ' ' . ($body['object']['name'] ?? '?'), apd_sent(), $GLOBALS['apd_bodies']);
    };
    $rows = static fn(): array => apd_sql("SELECT status, attempt_count, COALESCE(last_error, '') AS why FROM {p}activitypub_deliveries WHERE inbox_url = 'https://masto.example/inbox' ORDER BY id DESC LIMIT 1")[0];
    $away = static function (bool $away): void {
        $GLOBALS['apd_answers'] = $away ? ['https://masto.example/inbox' => 503] : [];
    };
    $both = ['masto.example', 'other.example'];
    $set('display_name', 'First');
    $told();
    $away(true);
    $set('display_name', 'Second');
    $told();
    // Changed again, and tried before the scheduled task has looked.
    $set('display_name', 'Third');
    $away(false);
    apd_sent();
    $GLOBALS['apd_bodies'] = [];
    apd_run();
    bts_check(array_column(array_column($GLOBALS['apd_bodies'], 'object'), 'name') === ['Third'] && $GLOBALS['apd_bodies'][0]['type'] === 'Update', 'A later try carries the account as it is by then, not what waited');
    $told();

    $away(true);
    $set('display_name', 'Fourth');
    $told();
    $set('profile_visibility', 'private');
    $away(false);
    apd_sent();
    apd_run();
    $row = $rows();
    bts_check(apd_sent() === [] && $row['status'] === 'superseded' && $row['why'] === 'Not sent: your profile is private.', 'Once the Profile is private, the change that waited isn\'t sent (' . bts_show($row) . ')');
    bts_check(in_array('Not sent: your profile is private.', array_column(bms_activitypub_operational_delivery_rows(), 'last_error'), true), 'and Admin\'s list says why');
    bts_check($told() === [], 'Nothing is sent while it is');
    $set('profile_visibility', 'public');
    $sent = $told();
    sort($sent);
    bts_check($sent === array_map(static fn(string $host): string => $host . ' Fourth', $both), 'Public again, each server gets one Update (' . bts_show($sent) . ')');
    $set('profile_visibility', 'private');
    $told();
    $set('profile_visibility', 'public');
    bts_check($told() === [], 'Private and public again with no change, nothing is sent');

    // The scheduled task ends it too, and what failed for good.
    $away(true);
    $set('display_name', 'Fifth');
    $told();
    apd_sql("UPDATE {p}activitypub_deliveries SET status = 'dead' WHERE status = 'retry'");
    $set('profile_visibility', 'private');
    $dead = (int)apd_sql("SELECT id FROM {p}activitypub_deliveries WHERE status = 'dead'")[0]['id'];
    $why = '';
    try {
        bms_activitypub_retry_delivery($dead);
    } catch (RuntimeException $e) {
        $why = $e->getMessage();
    }
    bts_check($why === 'Not sent: your profile is private.' && $rows()['status'] === 'superseded', 'A failed one isn\'t sent again by Admin\'s retry, which says why');
    apd_sql("UPDATE {p}activitypub_deliveries SET status = 'retry' WHERE id = ?", [$dead]);
    app_paused(true);
    bms_activitypub_announce_actor();
    bts_check($rows()['status'] === 'superseded', 'The scheduled task ends what waits, also during a pause');
    app_paused(false);
    $away(false);
    $set('display_name', 'Sixth');
    $set('profile_visibility', 'public');
    $sent = $told();
    sort($sent);
    bts_check($sent === array_map(static fn(string $host): string => $host . ' Sixth', $both), 'and followers get what is public then (' . bts_show($sent) . ')');

    // A picture that can't be read just now.
    $away(true);
    $set('display_name', 'Seventh');
    $told();
    $tries = (int)$rows()['attempt_count'];
    $set('avatar_path', 'media/profiles/1/avatar/avatar-missing.jpg');
    $away(false);
    apd_sent();
    apd_run();
    $row = $rows();
    bts_check(apd_sent() === [] && $row['status'] === 'retry' && (int)$row['attempt_count'] === $tries && $row['why'] === 'Waiting: your profile, or a picture of it, can\'t be read just now.', 'While a picture can\'t be read, the change waits, and no try is counted (' . bts_show($row) . ')');
    bms_activitypub_announce_actor();
    bts_check($rows()['status'] === 'retry', 'and nothing ends it');
    $set('avatar_path', '');
    bts_check($told() === ['masto.example Seventh'], 'Readable again, it is sent');
});

bts_finish('ActivityPub pause test');
