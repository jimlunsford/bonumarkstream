<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activitypub-interactions.php';

/**
 * Public engagement: durable local interactions plus eligible current-generation
 * federation. Local comments/Likes retain their existing local-post lifetime.
 * Remote Like identities remain private; only totals are returned.
 */
function bms_public_interaction_counts_for_slugs(array $slugs): array
{
    $slugs = array_values(array_unique(array_filter(array_map(static fn($slug): string => bms_slugify((string)$slug), $slugs))));
    if (!$slugs || !bms_is_installed() || !bms_has_database_config()) {
        return [];
    }
    $result = [];
    foreach (array_chunk($slugs, 100) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $posts = bms_db()->prepare("SELECT id, slug FROM " . bms_table('posts') . " WHERE status = 'published' AND post_type = 'stream' AND slug IN (" . $marks . ")");
        $posts->execute($chunk);
        $ids = [];
        foreach ($posts->fetchAll() ?: [] as $post) {
            $slug = (string)$post['slug'];
            $ids[(int)$post['id']] = $slug;
            $result[$slug] = ['comments' => 0, 'likes' => 0];
        }
        if (!$ids) {
            continue;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $params = array_keys($ids);
        $local = bms_db()->prepare("SELECT c.post_id, COUNT(*) AS total FROM " . bms_table('comments') . " c INNER JOIN " . bms_table('users') . " u ON u.id = c.user_id WHERE c.post_id IN (" . $marks . ") AND c.status = 'approved' GROUP BY c.post_id");
        $local->execute($params);
        foreach ($local->fetchAll() ?: [] as $row) {
            $result[$ids[(int)$row['post_id']]]['comments'] = (int)$row['total'];
        }
        foreach (bms_comments_from_earlier_ids($params) as $postId => $earlier) {
            $local = bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('comments') . ' c INNER JOIN ' . bms_table('users') . " u ON u.id = c.user_id WHERE c.status = 'approved' AND c.id IN (" . implode(', ', $earlier) . ')');
            $result[$ids[$postId]]['comments'] += (int)$local->fetchColumn();
        }
        $local = bms_db()->prepare('SELECT post_id, COUNT(*) AS total FROM ' . bms_table('stream_likes') . ' WHERE post_id IN (' . $marks . ') GROUP BY post_id');
        $local->execute($params);
        foreach ($local->fetchAll() ?: [] as $row) {
            $result[$ids[(int)$row['post_id']]]['likes'] = (int)$row['total'];
        }
        if (!bms_activitypub_enabled()) {
            continue;
        }
        foreach (bms_activitypub_public_reply_rows($params) as $reply) {
            $result[$ids[(int)$reply['target_post_id']]]['comments']++;
        }
        $remote = bms_db()->prepare("SELECT i.target_post_id, i.actor_uri FROM " . bms_table('activitypub_remote_interactions') . " i INNER JOIN " . bms_table('activitypub_local_objects') . " o ON o.post_id = i.target_post_id AND o.publication_generation = i.target_publication_generation AND o.object_uri = i.target_object_uri INNER JOIN " . bms_table('activitypub_remote_actors') . " a ON a.id = i.remote_actor_id WHERE i.target_post_id IN (" . $marks . ") AND i.interaction_type = 'Like' AND i.state = 'active' AND o.deleted_at IS NULL AND a.lifecycle_state = 'active'");
        $remote->execute($params);
        $blocks ??= bms_public_interaction_blocks();
        while (($reaction = $remote->fetch(PDO::FETCH_NUM)) !== false) {
            if (!bms_public_interaction_actor_is_blocked((string)$reaction[1], $blocks)) {
                $result[$ids[(int)$reaction[0]]]['likes']++;
            }
        }
    }
    return $result;
}

/**
 * The ids of the comments that each of the Stream Posts $postIds has from
 * before posts kept their ids (bms_post_ids_last_since()), by the post's id.
 * Then a post got another id each time it was published from Drafts or moved
 * there. Its comments, which were read by its address, name one that no post
 * has any more. They are of the post that had their address as ids began to
 * last, wherever it is now. One that got the address since has none of them,
 * nor has one that was made since. Where two posts had it then, as a draft
 * that was taken out of Trash can, they are of the one that was published.
 * Nothing stored says so, and nothing stored is changed for it.
 *
 * @param list<int> $postIds
 * @return array<int, list<int>>
 */
function bms_comments_from_earlier_ids(array $postIds): array
{
    $since = $postIds === [] ? '' : bms_post_ids_last_since();
    if ($since <= '1970-01-01 00:00:00') {
        return [];
    }
    $found = [];
    foreach (array_chunk($postIds, 500) as $ids) {
        $then = bms_stream_posts_then($ids, $since);
        if ($then === []) {
            continue;
        }
        $addresses = array_values(array_unique(array_column($then, 'slug')));
        $comments = bms_db()->prepare('SELECT c.post_slug, c.id FROM ' . bms_table('comments') . ' c LEFT JOIN ' . bms_table('posts') . ' named ON named.id = c.post_id WHERE c.created_at < ? AND named.id IS NULL AND c.post_slug IN ('
            . implode(', ', array_fill(0, count($addresses), '?')) . ')');
        $comments->execute([$since, ...$addresses]);
        $left = [];
        foreach ($comments->fetchAll(PDO::FETCH_NUM) ?: [] as [$address, $commentId]) {
            $left[(string)$address][] = (int)$commentId;
        }
        if ($left === []) {
            continue;
        }
        $had = bms_stream_posts_that_had(array_map('strval', array_keys($left)), $since);
        foreach ($then as $postId => ['slug' => $address]) {
            if (isset($left[$address]) && ($had[$address] ?? 0) === $postId) {
                $found[$postId] = $left[$address];
            }
        }
    }
    return $found;
}

/**
 * The address each of the Stream Posts $postIds had as ids began to last, at
 * $since, by its id, and whether it was published then. Its first revision
 * since then holds it as it stood before that change; one that has none has
 * its address still, with a mark in Trash. Posts made since are left out.
 *
 * @param list<int> $postIds
 * @return array<int, array{slug:string,published:bool}>
 */
function bms_stream_posts_then(array $postIds, string $since): array
{
    $in = implode(', ', array_map('intval', $postIds)) ?: '0';
    $posts = bms_db()->prepare('SELECT id, slug, published_at FROM ' . bms_table('posts') . " WHERE post_type = 'stream' AND created_at <= ? AND id IN (" . $in . ')');
    $posts->execute([$since]);
    $then = [];
    foreach ($posts->fetchAll(PDO::FETCH_NUM) ?: [] as [$id, $slug, $publishedAt]) {
        $then[(int)$id] = ['slug' => bms_slug_before_trash((string)$slug), 'published' => (string)$publishedAt !== '' && (string)$publishedAt <= $since];
    }
    if ($then !== []) {
        $revisions = bms_db()->prepare('SELECT r.post_id, r.slug FROM ' . bms_table('revisions') . ' r INNER JOIN (SELECT MIN(id) AS id FROM ' . bms_table('revisions') . ' WHERE created_at >= ? AND post_id IN ('
            . implode(', ', array_keys($then)) . ') GROUP BY post_id) earliest ON earliest.id = r.id');
        $revisions->execute([$since]);
        foreach ($revisions->fetchAll(PDO::FETCH_NUM) ?: [] as [$id, $slug]) {
            $then[(int)$id]['slug'] = bms_slug_before_trash((string)$slug);
        }
    }
    return $then;
}

/**
 * The Stream Post that had each of $addresses as ids began to last, at $since:
 * its id, by the address. Of several the one that was published then, and none
 * where that isn't one of them alone.
 *
 * @param list<string> $addresses
 * @return array<string, int>
 */
function bms_stream_posts_that_had(array $addresses, string $since): array
{
    $in = implode(', ', array_fill(0, count($addresses), '?')) ?: 'NULL';
    $posts = bms_db()->prepare('SELECT id FROM ' . bms_table('posts') . " WHERE post_type = 'stream' AND created_at <= ? AND (slug IN (" . $in . ") OR (status = 'trash' AND SUBSTRING_INDEX(slug, '~trash~', 1) IN (" . $in . ')))'
        . ' UNION SELECT post_id FROM ' . bms_table('revisions') . ' WHERE created_at >= ? AND post_id IS NOT NULL AND slug IN (' . $in . ')');
    $posts->execute([$since, ...$addresses, ...$addresses, $since, ...$addresses]);
    $had = [];
    foreach (bms_stream_posts_then(array_map('intval', $posts->fetchAll(PDO::FETCH_COLUMN) ?: []), $since) as $id => $then) {
        $had[$then['slug']][$id] = $then['published'];
    }
    $one = [];
    foreach ($had as $address => $holders) {
        $holders = count($holders) === 1 ? $holders : array_filter($holders);
        if (count($holders) === 1) {
            $one[(string)$address] = (int)array_key_first($holders);
        }
    }
    return $one;
}

/**
 * The remote accounts and domains the owner has blocked, each as a key: what
 * bms_activitypub_actor_is_blocked() asks the database for one account, read
 * once for every Like that is counted.
 *
 * @return array{actors:array<string,true>,domains:array<string,true>}
 */
function bms_public_interaction_blocks(): array
{
    $blocks = ['actors' => [], 'domains' => []];
    foreach (bms_db()->query('SELECT actor_uri FROM ' . bms_table('activitypub_followers') . " WHERE state = 'blocked'")->fetchAll(PDO::FETCH_COLUMN) as $actor) {
        $blocks['actors'][bms_text_lower(rtrim((string)$actor))] = true;
    }
    foreach (bms_db()->query('SELECT block_type, block_value FROM ' . bms_table('activitypub_blocks') . " WHERE block_type IN ('actor', 'domain')")->fetchAll(PDO::FETCH_NUM) as [$type, $value]) {
        $blocks[$type === 'domain' ? 'domains' : 'actors'][bms_text_lower(rtrim((string)$value))] = true;
    }
    return $blocks;
}

/** Whether $blocks (bms_public_interaction_blocks()) hold the account $actorUri or its domain, in any letter case, as the database compares them. */
function bms_public_interaction_actor_is_blocked(string $actorUri, array $blocks): bool
{
    return ($blocks['actors'] !== [] && isset($blocks['actors'][bms_text_lower(rtrim($actorUri))]))
        || ($blocks['domains'] !== [] && isset($blocks['domains'][bms_activitypub_actor_domain($actorUri)]));
}

function bms_public_interaction_counts_for_slug(string $slug): array
{
    $slug = bms_slugify($slug);
    return bms_public_interaction_counts_for_slugs([$slug])[$slug] ?? ['comments' => 0, 'likes' => 0];
}
