<?php
/**
 * Likes from other servers are counted in one step (Work 85B): runtime test.
 *
 * With ActivityPub on, each page that shows a post counts its Likes from
 * other servers, but for those of an account or a domain the owner has
 * blocked. On a disposable install, with Likes written to the database:
 *
 * - the count leaves out what bms_activitypub_actor_is_blocked() says is
 *   blocked: an account blocked as a follower, one blocked by its address,
 *   and one on a blocked domain, in any letter case;
 * - it asks the database as often for 400 Likes as for four.
 *
 * BMS_REMOTE_LIKES_TEST_SOURCE optionally names another application tree.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)(getenv('BMS_REMOTE_LIKES_TEST_SOURCE') ?: ''), '/') ?: null;
$site = bts_site_start(['source' => $source, 'config' => ['activitypub_enabled' => '1']]);
bts_run($site, <<<'PHP'
    foreach ([1 => 'hello', 2 => 'second'] as $id => $slug) {
        $pdo->exec("INSERT INTO `{$prefix}posts` (id, post_type, title, slug, status, content_body, content_front_matter, author_id, created_at, updated_at, published_at) VALUES ($id, 'stream', '$slug', '$slug', 'published', 'Hello there', '{}', 1, NOW(), NOW(), NOW())");
        $pdo->exec("INSERT INTO `{$prefix}activitypub_local_objects` (post_id, object_uri, object_type, content_hash, published_at, updated_at, created_at, publication_generation) VALUES ($id, 'https://me.example/activitypub/objects/$id', 'Note', '', NOW(), NOW(), NOW(), 1)");
    }
    bms_set_setting('activitypub_enabled', '1');
    PHP);
/** Likes of post $post by the accounts $actors, numbered from $first. */
$like = static fn(int $post, int $first, array $actors): mixed => bts_run($site, <<<'PHP'
    [$post, $n, $actors] = $arguments;
    foreach ($actors as $uri) {
        $pdo->prepare("INSERT INTO `{$prefix}activitypub_remote_actors` (id, actor_uri, actor_type, preferred_username, display_name, inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at, lifecycle_state) VALUES (?, ?, 'Person', ?, ?, ?, ?, 'x', ?, '{}', NOW(), NOW(), NOW(), NOW(), 'active')")->execute([$n, $uri, 'u' . $n, 'U ' . $n, $uri . '/inbox', $uri . '#key', $uri]);
        $pdo->prepare("INSERT INTO `{$prefix}activitypub_remote_interactions` (semantic_key, interaction_type, remote_actor_id, actor_uri, target_post_id, target_publication_generation, target_object_uri, current_activity_uri, state, created_at, updated_at) VALUES (?, 'Like', ?, ?, ?, 1, ?, ?, 'active', NOW(), NOW())")->execute([hash('sha256', $post . $uri), $n, $uri, $post, 'https://me.example/activitypub/objects/' . $post, $uri . '/likes/' . $post]);
        $n++;
    }
    PHP, [$post, $first, $actors]);
/** Each post's Likes, how often counting them asked the database, and which of $actors bms_activitypub_actor_is_blocked() takes for blocked. */
$count = static fn(array $actors = []): array => (array)bts_run($site, <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/public-interactions.php';
    $asked = static fn(): int => (int)bms_db()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
    bms_public_interaction_counts_for_slugs(['hello', 'second']);
    $before = $asked();
    $counts = bms_public_interaction_counts_for_slugs(['hello', 'second']);
    $questions = $asked() - $before;
    bts_out([array_column($counts, 'likes'), $questions, array_map('bms_activitypub_actor_is_blocked', $arguments[0])]);
    PHP, [$actors]);

$actors = ['https://one.example/users/plain', 'https://one.example/users/Follower', 'https://one.example/users/ByAddress', 'https://blocked.example/users/any', 'https://sub.blocked.example/users/any', 'https://BLOCKED.example/users/loud'];
bts_section('Which Likes count', static function () use ($site, $like, $count, $actors): void {
    $like(1, 1, $actors);
    bts_check_same($count()[0], [6, 0], 'With nothing blocked: the Likes of both posts');
    bts_run($site, <<<'PHP'
        $pdo->exec("INSERT INTO `{$prefix}activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (2, 'https://one.example/users/follower', 'https://one.example/follows/1', 1, 'blocked', NOW(), NOW(), NOW())");
        foreach ([['actor', 'https://one.example/users/byaddress'], ['domain', 'blocked.example']] as [$type, $value]) {
            $pdo->prepare("INSERT INTO `{$prefix}activitypub_blocks` (block_type, block_value, reason, created_at, updated_at) VALUES (?, ?, '', NOW(), NOW())")->execute([$type, $value]);
        }
        PHP);
    [$likes, , $blocked] = $count($actors);
    bts_check_same($blocked, [false, true, true, true, false, true], 'With a follower, an account and a domain blocked: which of the six the site takes for blocked');
    bts_check_same($likes, [2, 0], 'The Likes that count');
});

bts_section('However many there are', static function () use ($site, $like, $count): void {
    $few = $count()[1];
    $like(2, 100, array_map(static fn(int $n): string => 'https://many.example/users/' . $n, range(1, 400)));
    [$likes, $many] = $count();
    bts_check_same($likes, [2, 400], 'With 400 more on the second post: the Likes of both');
    bts_check($many === $few, 'Counting them asks the database as often as before (' . $few . ' times, then ' . $many . ')');
    $jar = [];
    $answer = json_decode(bts_request($site, '/stream-like.php?slugs=second', $jar)['body'], true);
    bts_check_same($answer['data']['second']['count'] ?? null, 400, 'The count an open page asks for');
});

bts_site_stop($site);
bts_finish('Remote Likes test');
