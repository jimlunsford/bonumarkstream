<?php
/**
 * ActivityPub addresses in a site in a folder: runtime test (Work 65I).
 *
 * ActivityPub makes the local addresses in a post's text, and in the owner's
 * Profile text, absolute for remote readers by joining each to the site URL.
 * The site URL of a site in a folder ends with the folder, as the installer
 * writes it: http://127.0.0.1:<port>/blog. A link written with the folder,
 * such as /blog/pages/about/, the folder's home with or without a query, and
 * a Media Library image, whose address the renderer writes with the folder,
 * each have the folder once: in the Create recorded when the post is
 * published, in the object stored with it, in the object as the object's
 * address serves it, and in the actor's summary. A link written without the
 * folder, a relative link, a link to a place on the page, another site's
 * address and an email link are as before. A link to another part of the
 * domain, such as /shop/, stays the domain's (Work 93), as in the feeds.
 *
 * The ids remote servers keep are as before: the actor's, the object's and
 * the Create's, with the folder once, as the site URL gives it. So are the
 * post's own address, its followers collection and the actor it is
 * attributed to.
 *
 * In a site at the domain's root, every address ActivityPub gives is as
 * before.
 *
 * BMS_ACTIVITYPUB_FOLDER_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_ACTIVITYPUB_FOLDER_TEST_SOURCE') ?: dirname(__DIR__);

/** The address of each href, src and poster in $html, decoded, in order. */
function ap_folder_addresses(string $html): array
{
    preg_match_all('~\b(?:href|src|poster)=(["\'])([^"\']*)\1~i', $html, $matches);
    return array_map(static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[2]);
}

foreach (['' => 'at the domain\'s root', '/blog' => 'in a folder (/blog)'] as $folder => $where) {
    $site = bts_site_start(['source' => $source, 'path' => $folder, 'config' => ['activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0']]);
    $base = bts_site($site)['base'];
    // The domain's root, which is the site itself where it has no folder.
    $origin = substr($base, 0, strlen($base) - strlen($folder));

    bts_section('ActivityPub addresses in a site ' . $where, static function () use ($site, $folder, $base, $origin): void {
        // A Media Library image, and the owner's Profile text with links.
        bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
            $relative = 'media/uploads/2026/12/harbor.png';
            mkdir(__DIR__ . '/media/uploads/2026/12', 0775, true);
            $image = imagecreatetruecolor(64, 48);
            imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 90, 160));
            imagepng($image, __DIR__ . '/' . $relative);
            $owner = bms_find_user_by_username('owner');
            $pdo->prepare('INSERT INTO `' . $prefix . 'media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())')
                ->execute(['harbor.png', 'harbor.png', $relative, 'image/png', (int)filesize(__DIR__ . '/' . $relative), 64, 48, 'The harbor at dawn', '', (int)$owner['id'], hash_file('sha256', __DIR__ . '/' . $relative), 'unconfirmed', '']);
            $identity = bms_profile_identity_for_user((int)$owner['id'], $owner);
            $identity['about_markdown'] = $arguments['about'];
            bms_profile_identity_save((int)$owner['id'], $identity, ['about_markdown']);
            PHP, ['about' => 'Notes from [the About page](' . $folder . '/pages/about/), [the search page](/search.php?q=tide) and [the shop](/shop/).']);

        // The post, published from the composer with ActivityPub on.
        $owner = bts_login($site);
        $body = 'Read [the About page](' . $folder . '/pages/about/), [the archive](' . $folder . '/stream/), [the home page](' . $folder . '/) and [its second page](' . $folder . "/?page=2).\n\n"
            . "Also [search](/search.php?q=tide), [the notes](#notes), [the colophon](pages/colophon/), [another site](https://example.org/elsewhere) and [email](mailto:owner@example.test).\n\n"
            . "And [the shop](/shop/?a=1#top), [its page files](/pagesix/), [the domain's front page](/) and [a file there](/index.php?p=12).\n\n"
            . '![The harbor at dawn](media/uploads/2026/12/harbor.png)';
        $composer = bts_request($site, '/admin/stream-composer.php', $owner);
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        $posted = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => $body, 'stream_submit_action' => 'publish', 'stream_slug' => 'harbor-notes']);
        $post = bts_row($site, 'posts', 'slug = ?', ['harbor-notes']);
        $postId = (int)($post['id'] ?? 0);
        bts_check($posted['status'] === 302 && ($post['status'] ?? '') === 'published', 'The composer publishes the post');

        $federation = (array)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/activitypub-routes.php';
            $event = $pdo->query('SELECT activity_uri, object_uri, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $object = $pdo->query('SELECT object_uri, last_object_json FROM `' . $prefix . 'activitypub_local_objects` ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
            // As the actor's and the object's addresses serve them.
            $baseUrl = trim((string)bms_setting_or_config('base_url'));
            $owner = bms_find_user_by_username('owner');
            $actor = bms_activitypub_actor_document($owner, bms_profile_identity_for_user((int)$owner['id'], $owner), null, $baseUrl);
            $post = bms_activitypub_find_published_stream_post((int)$arguments['post']);
            $served = is_array($post) ? bms_activitypub_post_object($post, $baseUrl, true) : [];
            bts_out(['events' => $event, 'objects' => $object, 'actor' => $actor, 'served' => $served]);
            PHP, ['post' => $postId]);

        $events = (array)($federation['events'] ?? []);
        $create = json_decode((string)($events[0]['payload_json'] ?? ''), true);
        $stored = json_decode((string)($federation['objects'][0]['last_object_json'] ?? ''), true);
        $served = (array)($federation['served'] ?? []);
        $actor = (array)($federation['actor'] ?? []);
        bts_check(count($events) === 1 && is_array($create) && ($create['type'] ?? '') === 'Create' && is_array($stored) && $served !== [] && $actor !== [],
            'Publishing records one Create and stores its object; the object and the actor serialize');

        $expected = [
            $base . '/pages/about/', $base . '/stream/', $base . '/', $base . '/?page=2',
            $base . '/search.php?q=tide', '#notes', $base . '/pages/colophon/', 'https://example.org/elsewhere', 'mailto:owner@example.test',
            $origin . '/shop/?a=1#top', $origin . '/pagesix/', $origin . '/', $origin . '/index.php?p=12',
            $base . '/media/uploads/2026/12/harbor.png',
        ];
        foreach (['the Create recorded when the post is published' => (string)($create['object']['content'] ?? ''),
            'the object stored with it' => (string)($stored['content'] ?? ''),
            'the object as its address serves it' => (string)($served['content'] ?? '')] as $what => $content) {
            bts_check_same(ap_folder_addresses($content), $expected, 'The addresses in the post\'s text, in ' . $what);
        }
        bts_check_same(ap_folder_addresses((string)($actor['summary'] ?? '')), [$base . '/pages/about/', $base . '/search.php?q=tide', $origin . '/shop/'], 'The addresses in the actor\'s summary, the owner\'s Profile text');

        // The ids remote servers keep, and the other addresses, as before.
        $objectId = $base . '/activitypub/objects/' . $postId;
        // A post's first Create has the id of its historical Create.
        $createId = $base . '/activitypub/activities/create/' . $postId;
        bts_check_same([
            'actor' => $actor['id'] ?? null, 'inbox' => $actor['inbox'] ?? null, 'outbox' => $actor['outbox'] ?? null, 'followers' => $actor['followers'] ?? null, 'profile' => $actor['url'] ?? null,
            'create' => $create['id'] ?? null, 'recorded create' => $events[0]['activity_uri'] ?? null, 'create actor' => $create['actor'] ?? null,
            'object' => $create['object']['id'] ?? null, 'stored object' => $stored['id'] ?? null, 'served object' => $served['id'] ?? null, 'recorded object' => $federation['objects'][0]['object_uri'] ?? null,
            'post address' => $served['url'] ?? null, 'attributed to' => $served['attributedTo'] ?? null, 'cc' => $served['cc'] ?? null,
        ], [
            'actor' => $base . '/activitypub/actor', 'inbox' => $base . '/activitypub/inbox', 'outbox' => $base . '/activitypub/outbox', 'followers' => $base . '/activitypub/followers', 'profile' => $base . '/profile/owner',
            'create' => $createId, 'recorded create' => $createId, 'create actor' => $base . '/activitypub/actor',
            'object' => $objectId, 'stored object' => $objectId, 'served object' => $objectId, 'recorded object' => $objectId,
            'post address' => $base . '/stream/harbor-notes/', 'attributed to' => $base . '/activitypub/actor', 'cc' => [$base . '/activitypub/followers'],
        ], 'The ids and the other addresses ActivityPub gives');
        if ($folder !== '') {
            $all = json_encode([$create, $stored, $served, $actor], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            bts_check(!str_contains((string)$all, $folder . $folder . '/'), 'No address ActivityPub gives has the folder twice');
        }
    });

    bts_site_stop($site);
}

bts_finish('ActivityPub folder addresses test');
