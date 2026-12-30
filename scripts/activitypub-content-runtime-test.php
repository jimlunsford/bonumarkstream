<?php
/**
 * ActivityPub over HTTP, as other servers and the owner get it: runtime test
 * (Work 86B). What a post holds is in activitypub-content-test.php.
 *
 * Covers:
 * - the Following collection has the number of accounts and names none, at
 *   every way to ask for it, signed in or not, and the owner's Following page
 *   stays as it is;
 * - on the owner's Following page, a post whose ID has letters past ASCII can
 *   be liked, boosted, opened and answered (Work 93);
 * - a Profile that can't be read makes the account's address answer 503;
 * - where the host has PHP compress every answer, the answers name no length,
 *   and a server that asks for compression reads them whole;
 * - the Dashboard counts follow requests and replies that wait, while
 *   ActivityPub is on;
 * - Edit Profile and Edit Account say what a private Profile does, to the
 *   owner alone, while ActivityPub is on, and Edit Media when followers see a
 *   picture's new description.
 *
 * BMS_ACTIVITYPUB_CONTENT_TEST_SOURCE optionally selects the application tree
 * to test. Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

/** GET $path as another server does, with $jar's cookies. */
function acr_get(string $site, string $path, array $jar = [], array $headers = []): array
{
    $response = bts_request($site, $path, $jar, null, ['headers' => $headers + ['Accept: application/activity+json']]);
    return $response + ['json' => json_decode($response['body'], true)];
}

/** The answer to a GET of $path as it is sent, headers and body, asking for gzip. */
function acr_raw(string $site, string $path): string
{
    $socket = stream_socket_client('tcp://' . bts_site($site)['address'], $code, $message, 5);
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: stream.example\r\nAccept: application/activity+json\r\nAccept-Encoding: gzip\r\nConnection: close\r\n\r\n");
    $answer = (string)stream_get_contents($socket);
    fclose($socket);
    return $answer;
}

/** Turn ActivityPub on or off. */
function acr_switch(string $site, bool $on): void
{
    bts_run($site, 'bms_set_setting("activitypub_enabled", $arguments["on"]);', ['on' => $on ? '1' : '0']);
}

$source = (string)getenv('BMS_ACTIVITYPUB_CONTENT_TEST_SOURCE') ?: dirname(__DIR__);
$options = ['source' => $source, 'accounts' => ['visitor' => 'commenter'], 'config' => ['base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_follow_policy' => 'manual']];
$site = bts_site_start($options);
$owner = bts_login($site);
// Two accounts the owner follows, one that was unfollowed, a follow request,
// and three replies, one of them deleted since.
bts_run($site, <<<'PHP'
    $now = gmdate('Y-m-d H:i:s');
    $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, 'fixture', ?, '{}', ?, ?, ?, ?)");
    foreach (['ann' => 'accepted', 'bob' => 'accepted', 'cy' => 'removed'] as $name => $state) {
        $uri = 'https://social.example/users/' . $name;
        $actor->execute([$uri, $name, ucfirst($name), $uri . '/inbox', $uri . '#main-key', $uri, $now, $now, $now, $now]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . 'activitypub_following` (remote_actor_id, actor_uri, follow_activity_uri, state, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$id, $uri, 'https://stream.example/follows/' . $name, $state, $now, $now]);
        if ($name === 'cy') {
            $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, 1, 'pending', ?, ?, ?)")->execute([$id, $uri, $uri . '/follows/1', $now, $now, $now]);
        }
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_replies` (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, 1, 1, 'x', 'x', 'x', 'x', '', 'pending', ?, ?, ?)")
            ->execute([$id, $uri, $uri . '/1', $uri . '/1/a', $uri . '/1/a', $name === 'cy' ? 'deleted' : 'active', $now, $now]);
    }
    require_once __DIR__ . '/_bonumark_stream/app/activitypub.php';
    bms_activitypub_create_signing_key();
    PHP);

bts_section('The Following collection has a number and no accounts', static function () use ($site, $owner): void {
    $wanted = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => 'https://stream.example/activitypub/following', 'type' => 'OrderedCollection', 'totalItems' => 2];
    foreach (['/activitypub/following', '/activitypub/following?page=1', '/activitypub/following/', '/index.php?route=activitypub_following'] as $path) {
        foreach (['a visitor' => [], 'the owner' => $owner] as $who => $jar) {
            $answer = acr_get($site, $path, $jar);
            bts_check(!str_contains($answer['body'], 'social.example') && ($path !== '/activitypub/following' || $answer['json'] === $wanted), $path . ' names nobody to ' . $who . ' (HTTP ' . $answer['status'] . ', ' . bts_show(substr($answer['body'], 0, 200)) . ')');
        }
    }
    bts_check(str_contains(bts_request($site, '/admin/activitypub.php', $owner)['body'], 'https://social.example/users/ann'), 'The owner sees them in Admin');
    $actor = acr_get($site, '/activitypub/actor')['json'];
    bts_check(($actor['following'] ?? '') === 'https://stream.example/activitypub/following' && ($actor['manuallyApprovesFollowers'] ?? null) === true, 'The account names the collection, and says that follows wait');
});

bts_section('A followed post whose ID has letters past ASCII', static function () use ($site, &$owner): void {
    // Two that have such letters, and one that ordinary ones name. The
    // account is on an address, which needs no DNS, and the site is paused,
    // so nothing is sent.
    $ids = ['ferry' => 'https://93.184.216.34/@dee/Überfahrt', 'berries' => 'https://93.184.216.34/@dee/Übernachtung-ö?a=1&b=2', 'plain' => 'https://93.184.216.34/users/dee/statuses/7'];
    bts_run($site, <<<'PHP'
        bms_set_setting('activitypub_paused', '1');
        $uri = 'https://93.184.216.34/users/dee';
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', 'dee', 'Dee', ?, ?, 'fixture', ?, '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$uri, $uri . '/inbox', $uri . '#main-key', $uri]);
        $actor = ['id' => (int)$pdo->lastInsertId(), 'actor_uri' => $uri];
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_following` (remote_actor_id, actor_uri, follow_activity_uri, state, created_at, updated_at) VALUES (?, ?, 'https://stream.example/follows/dee', 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute(array_values($actor));
        $note = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_objects` (remote_actor_id, actor_uri, object_uri, object_type, content_html, content_text, content_hash, metadata_json, lifecycle_state, remote_published_at, fetched_at, expires_at, created_at, updated_at) VALUES (?, ?, ?, 'Note', ?, ?, '', ?, 'active', ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        foreach ($arguments as $name => $id) {
            $note->execute([$actor['id'], $actor['actor_uri'], $id, '<p>About ' . $name . '.</p>', 'About ' . $name . '.', json_encode(['visibility' => 'public', 'inReplyTo' => $name === 'plain' ? $arguments['ferry'] : '']), gmdate('Y-m-d H:i:s', time() - 60 - strlen($name))]);
        }
        PHP, $ids);
    /** The card of the note named $name at $address: its forms by their button, its links by their words, and its reply form. */
    $card = static function (string $address, string $name) use ($site, &$owner): array {
        $answer = bts_request($site, $address, $owner);
        $html = '';
        foreach (explode('<div class="following-feed-item">', $answer['body']) as $part) {
            $html = str_contains($part, 'About ' . $name . '.') ? $part : $html;
        }
        preg_match_all('#<form method="post" class="following-action-form">.*?</form>#s', $html, $forms);
        $fields = [];
        foreach ($forms[0] as $form) {
            $fields[trim(strip_tags($form))] = bts_form_fields($form, '<button');
        }
        preg_match_all('#<a class="[^"]*" href="([^"]*)"[^>]*>(Conversation|Remote post|Reply)</a>#', (string)preg_replace('/>\s+|\s+</', '$0', str_replace("\n", '', preg_replace('/\s+/', ' ', $html))), $links);
        preg_match('#<section class="following-reply-region[^"]*" id="([^"]*)"#', $html, $anchor);
        return ['status' => $answer['status'], 'forms' => $fields, 'links' => array_combine($links[2], array_map(static fn(string $link): string => html_entity_decode($link), $links[1])), 'anchor' => $anchor[1] ?? '', 'html' => $html, 'page' => $answer['body']];
    };
    $anchors = [];
    foreach ($ids as $name => $id) {
        $row = static fn(string $type): string => (string)(bts_row($site, 'activitypub_owner_interactions', "interaction_type = ? AND target_object_uri = BINARY ?", [$type, $id])['state'] ?? 'none');
        $seen = $card('/following/', $name);
        $encoded = str_replace(['%3A', '%2F', '%40', '%3F', '%3D', '%26'], [':', '/', '@', '?', '=', '&'], rawurlencode($id));
        bts_check(($seen['links']['Remote post'] ?? '') === $encoded && ($seen['links']['Conversation'] ?? '') === '/following/conversation/?object=' . rawurlencode($id), $name . ': its links carry the ID percent-encoded (' . bts_show($seen['links']) . ')');
        $did = [];
        foreach (['Like' => 'Like', 'Boost' => 'Announce', 'Unlike' => 'Like', 'Unboost' => 'Announce'] as $button => $type) {
            $form = $card('/following/', $name)['forms'][$button] ?? [];
            bts_request($site, '/following/', $owner, $form);
            $did[$button] = $row($type);
        }
        bts_check_same($did, ['Like' => 'active', 'Boost' => 'active', 'Unlike' => 'undone', 'Unboost' => 'undone'], $name . ': the page\'s own buttons like it, boost it, and take both back');
        $open = $card((string)($seen['links']['Conversation'] ?? '/following/conversation/?object='), $name);
        $anchors[$name] = $open['anchor'];
        bts_check($open['status'] === 200 && $open['anchor'] !== '' && str_ends_with((string)($seen['links']['Reply'] ?? ''), '#' . $open['anchor']), $name . ': Conversation opens it, and Reply leads to its reply form (HTTP ' . $open['status'] . ', ' . ($seen['links']['Reply'] ?? 'no Reply') . ')');
        if ($open['anchor'] === '') {
            continue;
        }
        bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'An answer about ' . $name . '.', 'stream_submit_action' => 'publish'] + bts_form_fields($open['page'], 'name="stream_body"'));
        $post = bts_row($site, 'posts', "content_body LIKE ?", ['%An answer about ' . $name . '.%']);
        bts_check((bts_row($site, 'activitypub_reply_targets', 'post_id = ?', [$post['id'] ?? 0], 'post_id')['in_reply_to_uri'] ?? '') === $id, $name . ': an answer from the page is stored as one to it');
        $visitor = [];
        bts_check(str_contains(html_entity_decode(bts_request($site, '/stream/' . ($post['slug'] ?? '') . '/', $visitor)['body']), 'href="' . $encoded . '"'), $name . ': and the answer\'s page links it');
    }
    bts_check(count(array_unique($anchors)) === 3 && !in_array('', $anchors, true), 'Each has an anchor of its own (' . implode(', ', $anchors) . ')');
    $thread = $card('/following/conversation/?object=' . rawurlencode($ids['ferry']), 'plain');
    bts_check($thread['html'] !== '' && str_contains(html_entity_decode($thread['html']), 'In reply to <a href="https://93.184.216.34/@dee/%C3%9Cberfahrt"'), 'The conversation has the answer to the first of them, which links it');
    // As the other sections have it.
    bts_run($site, <<<'PHP'
        foreach (['activitypub_remote_objects', 'activitypub_following', 'activitypub_remote_actors'] as $table) {
            $pdo->exec('DELETE FROM `' . $prefix . $table . "` WHERE actor_uri = 'https://93.184.216.34/users/dee'");
        }
        $pdo->exec('DELETE FROM `' . $prefix . "activitypub_deliveries`");
        bms_set_setting('activitypub_paused', '0');
        PHP);
});

bts_section('A Profile that can\'t be read', static function () use ($site): void {
    $table = '`' . bts_site($site)['prefix'] . 'user_profiles`';
    bts_pdo()->exec('RENAME TABLE ' . $table . ' TO ' . substr($table, 0, -1) . '_away`');
    try {
        $answer = acr_get($site, '/activitypub/actor');
        bts_check($answer['status'] === 503 && bts_header($answer, 'Retry-After') !== '' && !str_contains($answer['body'], 'preferredUsername'), 'The account\'s address answers 503, not an empty profile (HTTP ' . $answer['status'] . ')');
    } finally {
        bts_pdo()->exec('RENAME TABLE ' . substr($table, 0, -1) . '_away` TO ' . $table);
    }
    bts_check(acr_get($site, '/activitypub/actor')['status'] === 200, 'Once it can be read, it answers');
});

bts_section('A post\'s page while what it answers can\'t be read', static function () use ($site): void {
    $none = [];
    bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/renderer.php'; bms_upsert_database_content(['title' => 'Plain', 'slug' => 'plain', 'body' => 'A plain post.', 'post_type' => 'stream'], 'published', 'plain.md', 1);");
    $table = bts_site($site)['prefix'] . 'activitypub_reply_targets';
    bts_pdo()->exec("RENAME TABLE `{$table}` TO `{$table}_away`");
    try {
        $page = bts_request($site, '/stream/plain/', $none);
        bts_check($page['status'] === 200 && str_contains($page['body'], 'A plain post.'), 'It is shown without that line (HTTP ' . $page['status'] . ')');
    } finally {
        bts_pdo()->exec("RENAME TABLE `{$table}_away` TO `{$table}`");
    }
});

bts_section('The Dashboard and the Profile\'s choice', static function () use ($site, $owner): void {
    $text = static fn(string $path, array $jar): string => html_entity_decode((string)preg_replace('/\s+/', ' ', strip_tags(bts_request($site, $path, $jar)['body'])), ENT_QUOTES, 'UTF-8');
    $visitor = bts_login($site, 'visitor');
    $body = bts_request($site, '/admin/index.php', $owner)['body'];
    bts_check(str_contains($text('/admin/index.php', $owner), '1 follow request awaiting your approval') && str_contains($body, 'activitypub.php#ap-followers'), 'It counts the follow request, with a link');
    bts_check(str_contains($text('/admin/index.php', $owner), '2 replies from other servers awaiting review') && str_contains($body, 'activitypub.php#ap-replies'), 'and the replies that are still there');
    $note = 'while your Profile is private, people on other servers can’t find or follow you. Your posts still go to the followers you have.';
    $edit = '/admin/user-edit.php?id=' . bts_row($site, 'users', "username = 'owner'")['id'];
    $other = '/admin/user-edit.php?id=' . bts_row($site, 'users', "username = 'visitor'")['id'];
    bts_check(str_contains($text('/account.php?section=profile', $owner), $note) && str_contains($text($edit, $owner), $note), 'Edit Profile and Edit Account say what a private Profile does');
    bts_check(!str_contains($text('/account.php?section=profile', $visitor), $note) && !str_contains($text($other, $owner), $note), 'and not for a commenter\'s');
    acr_switch($site, false);
    $off = $text('/admin/index.php', $owner);
    bts_check(!str_contains($off, 'follow request') && !str_contains($off, 'other servers') && str_contains($off, 'Nothing awaiting your review'), 'With ActivityPub off, the Dashboard says nothing of them');
    bts_check(!str_contains($text('/account.php?section=profile', $owner), $note) && !str_contains($text($edit, $owner), $note), 'and neither does the Profile');
    acr_switch($site, true);
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'activitypub_followers`');
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'activitypub_remote_replies`');
    bts_check(str_contains($text('/admin/index.php', $owner), 'Nothing awaiting your review'), 'With none waiting, nothing awaits');
    $add = bts_pdo()->prepare('INSERT INTO `' . bts_site($site)['prefix'] . 'media` (filename, original_filename, public_path, mime_type, file_size, uploaded_by, created_at, updated_at) VALUES (?, ?, ?, ?, 10, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $says = [];
    foreach (['a.jpg' => 'image/jpeg', 'a.mp3' => 'audio/mpeg'] as $name => $type) {
        $add->execute([$name, $name, 'media/2026/12/' . $name, $type]);
        $path = '/admin/media-edit.php?id=' . bts_pdo()->lastInsertId();
        $says[$name] = str_contains($text($path, $owner), 'see a new description once you next change that post\'s text or photos');
        acr_switch($site, false);
        bts_check(!str_contains($text($path, $owner), 'ActivityPub'), 'With ActivityPub off, Edit Media says nothing of followers (' . $name . ')');
        acr_switch($site, true);
    }
    bts_check($says === ['a.jpg' => true, 'a.mp3' => false], 'Beside a picture\'s description, Edit Media says when followers see a new one (' . bts_show($says) . ')');
});
bts_site_stop($site);

bts_section('Where the host has PHP compress every answer', static function () use ($options): void {
    foreach (['On' => true, '4096' => true, 'Off' => false] as $value => $compresses) {
        $site = bts_site_start(['php_ini' => ['zlib.output_compression=' . $value]] + $options);
        [$head, $body] = explode("\r\n\r\n", acr_raw($site, '/activitypub/actor'), 2);
        $length = preg_match('/^Content-Length: (\d+)/mi', $head, $match) === 1 ? (int)$match[1] : null;
        $compressed = preg_match('/^Content-Encoding: gzip/mi', $head) === 1;
        $json = json_decode($compressed ? (string)gzdecode($body) : $body, true);
        bts_check($compressed === $compresses && ($json['preferredUsername'] ?? '') === 'owner' && ($compresses ? $length === null : $length === strlen($body)), 'zlib.output_compression ' . $value . ': the answer is whole, and names ' . ($compresses ? 'no length' : 'its length') . ' (' . bts_show($length) . ', ' . strlen($body) . ' bytes)');
        bts_site_stop($site);
    }
});

bts_finish('ActivityPub content over HTTP test');
