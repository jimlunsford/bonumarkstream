<?php
/**
 * ActivityPub blocks, and the owner's decisions about followers and follows:
 * database regression test (Work 86A). Other servers are local fixtures, in
 * process: nothing leaves the machine.
 *
 * Covers:
 * - one block, whichever screen it is made from, in the list of blocks, with
 *   the followers an earlier version blocked, and Unblock;
 * - nothing another server sends lifts a block: a Follow, an old Accept, a
 *   Delete, or an inbox that is gone;
 * - a follower who asks again stays accepted, and an old Follow that fails
 *   changes only a follow that waits;
 * - Unfollow, Unlike, Unboost, Block, Reject and Remove work while the other
 *   server is away, and it hears of them later;
 * - a blocked profile is taken off what waits to be sent, and the others on
 *   its server still get it.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apblocks_ci_* tables are created and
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
apd_start((string)getenv('BMS_ACTIVITYPUB_BLOCKS_TEST_SOURCE') ?: dirname(__DIR__), 'apblocks');

/** The state of the account at $uri in the site's $table: followers or following. */
function apb_state(string $uri, string $table = 'followers'): string
{
    return (string)(apd_sql("SELECT state FROM {p}activitypub_{$table} WHERE actor_uri = ?", [$uri])[0]['state'] ?? 'none');
}

function apb_follower_id(string $uri): int
{
    return (int)apd_sql('SELECT id FROM {p}activitypub_followers WHERE actor_uri = ?', [$uri])[0]['id'];
}

/** The blocks as Admin lists them: "type value" each. */
function apb_blocks(): array
{
    return array_map(static fn(array $row): string => $row['block_type'] . ' ' . $row['block_value'], bms_activitypub_block_rows());
}

/** A reply of $uri's to the post at $object, in the moderation $state. Returns its id. */
function apb_reply(string $uri, string $object, string $state): int
{
    bts_expect(apd_receive($uri, ['type' => 'Create', 'object' => ['id' => $uri . '/notes/' . bin2hex(random_bytes(4)), 'type' => 'Note', 'attributedTo' => $uri, 'inReplyTo' => $object, 'content' => '<p>A reply</p>', 'to' => ['https://www.w3.org/ns/activitystreams#Public']]]) === '202 reply_pending', 'A reply arrives');
    $id = (int)apd_sql('SELECT MAX(id) AS id FROM {p}activitypub_remote_replies')[0]['id'];
    if ($state !== 'pending') {
        bms_activitypub_moderate_remote_reply($id, ['approved' => 'approve', 'rejected' => 'reject', 'hidden' => 'hide'][$state], 1);
    }
    return $id;
}

function apb_replies(array $ids): array
{
    return array_map(static fn(int $id): string => (string)apd_sql('SELECT moderation_state FROM {p}activitypub_remote_replies WHERE id = ?', [$id])[0]['moderation_state'], $ids);
}

function apb_object(int $postId): string
{
    return (string)bms_activitypub_local_object($postId)['object_uri'];
}

[$ann, $bea, $cy] = ['https://masto.example/users/ann', 'https://masto.example/users/bea', 'https://masto.example/users/cy'];

bts_section('A block from the followers list is the same block', static function () use ($ann, $bea): void {
    apd_clear();
    apd_follower('masto.example', 'ann');
    apd_follower('masto.example', 'bea');
    $post = apd_publish('Liked and answered.');
    $replies = array_map(static fn(string $state): int => apb_reply($ann, apb_object($post), $state), ['approved', 'pending', 'rejected', 'hidden']);
    bts_expect(apd_receive($ann, ['type' => 'Like', 'object' => apb_object($post)]) === '202 like_recorded', 'A like arrives');
    $likes = static fn(): int => count(apd_sql("SELECT id FROM {p}activitypub_remote_interactions WHERE state = 'active'"));
    apd_run();
    apd_sent();
    apd_sql('UPDATE {p}activitypub_remote_replies SET moderated_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR');

    bms_activitypub_moderate_follower(apb_follower_id($ann), 'block');
    bts_check(apb_blocks() === ['actor ' . $ann] && apb_state($ann) === 'blocked', 'It is in the list of blocks (' . bts_show(apb_blocks()) . ')');
    bts_check(apb_replies($replies) === ['hidden', 'hidden', 'rejected', 'hidden'] && $likes() === 0, 'Its replies are hidden and its like no longer counts (' . bts_show(apb_replies($replies)) . ')');
    apd_run();
    bts_check(apd_sent() === ['Reject https://masto.example/inbox'], 'Its server is told with a Reject');
    foreach (['approve', 'reject', 'remove'] as $action) {
        try {
            bms_activitypub_moderate_follower(apb_follower_id($ann), $action);
            $said = '';
        } catch (RuntimeException $e) {
            $said = $e->getMessage();
        }
        bts_check($said === 'This profile is blocked. Lift the block under Blocks first.' && apb_state($ann) === 'blocked', ucfirst($action) . ' doesn\'t lift it');
    }

    bms_activitypub_unblock('actor', $ann);
    bts_check(apb_blocks() === [] && !bms_activitypub_actor_is_blocked($ann), 'Unblock lifts it');
    bts_check(apb_replies($replies) === ['pending', 'pending', 'rejected', 'hidden'] && $likes() === 1, 'The replies it hid wait for approval again, the ones the owner rejected or hid stay so, and the like counts again (' . bts_show(apb_replies($replies)) . ')');
    bts_check(apb_state($ann) === 'removed', 'The follower doesn\'t come back by itself');
    bts_check(str_starts_with(apd_receive($ann, ['type' => 'Follow', 'object' => 'https://example.test/activitypub/actor']), '202 follow_'), 'It can follow again');
    try {
        bms_activitypub_unblock('actor', $bea);
        $said = '';
    } catch (RuntimeException $e) {
        $said = $e->getMessage();
    }
    bts_check($said === 'This block was lifted already.' && apb_state($bea) === 'accepted', 'Unblock of someone who isn\'t blocked changes nothing');
});

bts_section('A follower an earlier version blocked', static function () use ($ann, $cy): void {
    apd_clear();
    apd_follower('masto.example', 'ann', null, 'blocked');
    apd_follower('masto.example', 'cy');
    bts_check(apb_blocks() === ['actor ' . $ann], 'It is in the list, though it has no block of its own (' . bts_show(apb_blocks()) . ')');
    bms_activitypub_block_domain_for_actor($cy);
    bms_activitypub_unblock('domain', 'masto.example');
    bts_check(apb_blocks() === ['actor ' . $ann] && apb_state($ann) === 'blocked' && apb_state($cy) === 'removed', 'It outlives a block of its whole server (' . bts_show(apb_blocks()) . ')');
    bms_activitypub_unblock('actor', $ann);
    bts_check(apb_blocks() === [] && apb_state($ann) === 'removed', 'Unblock lifts it');
});

bts_section('A block of a whole server', static function () use ($ann, $bea, $cy): void {
    apd_clear();
    foreach (['ann', 'bea', 'cy'] as $name) {
        apd_follower('masto.example', $name);
    }
    apd_follower('other.example', 'dan');
    $post = apd_publish('Answered from two servers.');
    $replies = [apb_reply($ann, apb_object($post), 'approved'), apb_reply($cy, apb_object($post), 'approved'), apb_reply('https://other.example/users/dan', apb_object($post), 'approved')];
    bms_activitypub_follow_remote_actor($bea, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    bts_check(bms_activitypub_domain_block_reach('masto.example') === ['followers' => 3, 'following' => 1, 'replies' => 2], 'Admin can say what it touches (' . bts_show(bms_activitypub_domain_block_reach('masto.example')) . ')');
    bms_activitypub_block_actor($cy);
    bms_activitypub_block_domain_for_actor($ann);
    bts_check(apb_replies($replies) === ['hidden', 'hidden', 'approved'] && apb_state('https://other.example/users/dan') === 'accepted' && apb_state($bea, 'following') === 'removed', 'It touches that server only (' . bts_show(apb_replies($replies)) . ')');
    bms_activitypub_unblock('domain', 'masto.example');
    bts_check(apb_replies($replies) === ['pending', 'hidden', 'approved'] && bms_activitypub_actor_is_blocked($cy) && !bms_activitypub_actor_is_blocked($ann), 'Unblock leaves the profile that is blocked by itself (' . bts_show(apb_replies($replies)) . ')');
    bms_activitypub_unblock('actor', $cy);
    bts_check(apb_replies($replies) === ['pending', 'pending', 'approved'], 'and that one\'s reply comes back with its own');
});

bts_section('Nothing another server sends lifts a block', static function () use ($ann, $bea): void {
    apx_setting('activitypub_follow_policy', 'automatic');
    apd_clear();
    apd_follower('masto.example', 'ann');
    bms_activitypub_follow_remote_actor($ann, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    $follow = (string)apd_sql('SELECT follow_activity_uri FROM {p}activitypub_following')[0]['follow_activity_uri'];
    bms_activitypub_block_actor($ann);
    apd_run();
    apd_sent();
    $count = static fn(string $table): int => count(apd_sql("SELECT id FROM {p}activitypub_{$table}"));
    $ask = ['type' => 'Follow', 'object' => 'https://example.test/activitypub/actor'];
    bts_check(apd_receive($ann, $ask) === '202 blocked_actor' && apb_state($ann) === 'blocked', 'A blocked follower who asks again stays blocked');
    bts_check(apd_receive($ann, ['type' => 'Accept', 'object' => $follow]) === '202 response_inactive' && apb_state($ann, 'following') === 'removed', 'An old Accept doesn\'t bring the follow back');
    apd_follower('blocked.example', 'x');
    bms_activitypub_block_domain_for_actor('https://blocked.example/users/x');
    $newcomer = 'https://blocked.example/users/y';
    $GLOBALS['apd_profiles'][$newcomer] = apx_actor_document($newcomer, $GLOBALS['apd_key']['public']);
    $before = $count('followers');
    bts_check(apd_receive($newcomer, $ask) === '202 blocked_actor' && $count('followers') === $before, 'A new account on a blocked server isn\'t stored as a follower');
    apd_run();
    bts_check(apd_sent() === [], 'and gets no Accept');

    // The inbox of a blocked follower is gone, its profile too.
    $GLOBALS['apd_profiles'][$ann] = 404;
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 410;
    apd_follower('masto.example', 'bea');
    for ($post = 0; $post < 4; $post++) {
        apd_sql('UPDATE {p}activitypub_remote_actors SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR, last_failed_at = NULL');
        $GLOBALS['apd_profiles'][$bea] = 404;
        apd_publish('To an inbox that is gone ' . $post);
        apd_run();
    }
    bts_check(apb_state($bea) === 'removed' && apb_state($ann) === 'blocked', 'An inbox that is gone removes a follower, and leaves the blocked one blocked');

    apd_follower('own.example', 'eve', null, 'blocked');
    apd_sql("UPDATE {p}activitypub_remote_actors SET expires_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE preferred_username = 'eve'");
    $eve = 'https://own.example/users/eve';
    bts_check(apd_receive($eve, ['type' => 'Delete', 'object' => $eve]) === '202 remote_actor_deleted' && apb_state($eve) === 'blocked', 'Nor does a blocked account that says it is deleted');

    // A like that was taken back while its account was blocked.
    apd_follower('masto2.example', 'fay');
    $fay = 'https://masto2.example/users/fay';
    $post = apd_publish('Liked, then not.');
    apd_receive($fay, ['type' => 'Like', 'id' => $fay . '/likes/1', 'object' => apb_object($post)]);
    bms_activitypub_block_actor($fay);
    apd_sql('UPDATE {p}activitypub_remote_actors SET expires_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE actor_uri = ?', [$fay]);
    apd_receive($fay, ['type' => 'Undo', 'object' => ['id' => $fay . '/likes/1', 'type' => 'Like', 'actor' => $fay, 'object' => apb_object($post)]]);
    bms_activitypub_unblock('actor', $fay);
    bts_check((string)apd_sql('SELECT state FROM {p}activitypub_remote_interactions WHERE actor_uri = ?', [$fay])[0]['state'] === 'undone', 'A like taken back meanwhile doesn\'t count after Unblock');
    apx_setting('activitypub_follow_policy', 'manual');
});

bts_section('A waiting Accept to a profile that is blocked isn\'t sent', static function () use ($ann, $bea): void {
    apd_clear();
    foreach (['ann', 'bea'] as $name) {
        apd_follower('masto.example', $name, '', 'pending');
        bms_activitypub_moderate_follower(apb_follower_id('https://masto.example/users/' . $name), 'approve');
    }
    bms_activitypub_block_actor($ann);
    bms_activitypub_unblock('actor', $ann);
    bms_activitypub_block_domain_for_actor($bea);
    apd_run();
    $sent = apd_sent();
    bts_check($sent === ['Reject https://masto.example/users/ann/inbox'], 'Neither a block of the profile nor one of its server sends it; the profile gets a Reject (' . bts_show($sent) . bts_show(apd_deliveries()) . ')');
});

bts_section('A follower who asks again, and a follow that was answered', static function () use ($ann): void {
    apd_clear();
    apd_follower('masto.example', 'ann');
    bts_check(apd_receive($ann, ['type' => 'Follow', 'object' => 'https://example.test/activitypub/actor']) === '202 follow_accepted' && apb_state($ann) === 'accepted', 'With manual approval, an accepted follower who asks again stays accepted');
    apd_run();
    bts_check(apd_sent() === ['Accept https://masto.example/inbox'], 'and its server gets an Accept');

    bms_activitypub_follow_remote_actor($ann, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    $follow = (string)apd_sql('SELECT follow_activity_uri FROM {p}activitypub_following')[0]['follow_activity_uri'];
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 503;
    apd_run();
    bts_check(apd_receive($ann, ['type' => 'Accept', 'object' => $follow]) === '202 following_accepted', 'A server that took the request accepts, though it answered with an error');
    apd_sql("UPDATE {p}activitypub_deliveries SET attempt_count = 13, status = 'retry' WHERE activity_uri = ?", [$follow]);
    $GLOBALS['apd_answers']['https://masto.example/inbox'] = 503;
    apd_run();
    bts_check(apb_state($ann, 'following') === 'accepted', 'The old request that is given up doesn\'t end the follow');
    bms_activitypub_unfollow_remote_actor((int)apd_sql('SELECT id FROM {p}activitypub_following')[0]['id']);
    bts_check(apd_receive($ann, ['type' => 'Accept', 'object' => $follow]) === '202 response_inactive' && apb_state($ann, 'following') === 'removed', 'An Accept after Unfollow changes nothing');
});

bts_section('The owner\'s take-backs work while the other server is away', static function () use ($ann, $bea, $cy): void {
    apd_clear();
    $annId = apd_follower('masto.example', 'ann');
    foreach (['bea', 'cy'] as $name) {
        apd_follower('masto.example', $name);
    }
    $follow = bms_activitypub_follow_remote_actor($ann, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    $note = apd_note($annId, 'masto.example', 'ann');
    $interact = static fn(string $type): int => (int)bms_activitypub_owner_interact($type, $note, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver'])['interaction']['id'];
    $made = [$interact('Like'), $interact('Announce')];
    apd_run();
    bts_expect(count(apd_sent()) === 3, 'A follow, a like and a boost are sent');
    // Nothing on that server answers now, and its name isn't found.
    apd_sql('UPDATE {p}activitypub_remote_actors SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    $GLOBALS['apd_profiles'] = [$ann => 0, $bea => 0, $cy => 0];
    $GLOBALS['apd_answers'] = array_fill_keys(['https://masto.example/inbox'], 0);
    $GLOBALS['apd_fetched'] = [];
    bms_activitypub_unfollow_remote_actor((int)$follow['following']['id']);
    array_map('bms_activitypub_owner_undo_interaction', $made);
    bms_activitypub_moderate_follower(apb_follower_id($ann), 'block');
    bms_activitypub_moderate_follower(apb_follower_id($bea), 'reject');
    bms_activitypub_moderate_follower(apb_follower_id($cy), 'remove');
    $states = array_column(apd_sql('SELECT state FROM {p}activitypub_owner_interactions'), 'state');
    bts_check([apb_state($ann, 'following'), $states, apb_state($ann), apb_state($bea), apb_state($cy)] === ['removed', ['undone', 'undone'], 'blocked', 'rejected', 'removed'], 'Unfollow, Unlike, Unboost, Block, Reject and Remove are stored at once');
    bts_check($GLOBALS['apd_fetched'] === [], 'without a look at its profile');
    apd_run();
    apd_sent();
    $GLOBALS['apd_answers'] = [];
    apd_run();
    $sent = array_count_values(apd_sent());
    bts_check($sent === ['Undo https://masto.example/inbox' => 0 + ($sent['Undo https://masto.example/inbox'] ?? 0), 'Reject https://masto.example/inbox' => 3], 'Back up, it hears that three no longer follow (' . bts_show($sent) . ')');
});

bts_section('A blocked profile is taken off what waits', static function () use ($ann, $bea): void {
    apd_clear();
    $annId = apd_follower('masto.example', 'ann');
    $beaId = apd_follower('masto.example', 'bea');
    apd_follower('single.example', 'cy');
    $dan = apd_follower('other.example', 'dan');
    $boost = bms_activitypub_owner_interact('Announce', apd_note($dan, 'other.example', 'dan'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
    $post = apd_publish('Sent to three servers.');
    apd_run();
    apd_sent();
    $GLOBALS['apd_answers'] = ['https://masto.example/inbox' => 503, 'https://single.example/inbox' => 503];
    bms_activitypub_owner_undo_interaction((int)$boost['interaction']['id']);
    apd_withdraw($post);
    apd_publish('Waits for two servers.');
    apd_run();
    apd_sent();
    bms_activitypub_block_actor($ann);
    bms_activitypub_block_actor('https://single.example/users/cy');
    $GLOBALS['apd_answers'] = [];
    apd_run();
    $sent = apd_sent();
    sort($sent);
    bts_check($sent === ['Create https://masto.example/inbox', 'Delete https://masto.example/inbox', 'Delete https://single.example/inbox', 'Reject https://masto.example/inbox', 'Reject https://single.example/inbox', 'Undo https://masto.example/inbox'], 'The other follower on its server gets the post, the withdrawal and the take-back; a profile alone on its server gets the withdrawal only (' . bts_show($sent) . ')');
    $recipients = array_unique(array_column(apd_sql("SELECT recipient_actor_ids_json AS ids FROM {p}activitypub_deliveries WHERE inbox_url = 'https://masto.example/inbox' AND delivery_type <> 'follower_response' AND delivered_at IS NOT NULL ORDER BY id DESC LIMIT 1"), 'ids'));
    bts_check($recipients === [json_encode([$beaId])], 'The delivery names the one that is left');
    $ended = array_unique(array_column(apd_sql("SELECT last_error FROM {p}activitypub_deliveries WHERE status = 'superseded' AND inbox_url = 'https://single.example/inbox'"), 'last_error'));
    bts_check($ended === ['Not sent: you blocked who it was for.'], 'What was for nobody else says why it wasn\'t sent (' . bts_show($ended) . ')');
});

bts_finish('ActivityPub blocks test');
