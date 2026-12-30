<?php
/**
 * Share tags: HTTP regression test (Work 65H).
 *
 * A full image address. A WordPress import that links its media, as it does
 * by default, keeps a featured image's full address, such as
 * https://images.example.test/2024/05/harbor.jpg. The imported Stream Post's
 * og:image is that address as written. It was the site URL with the full
 * address after it.
 *
 * One join for the site's own addresses. A Stream Post's featured image, its
 * author link (article:author), a Profile's cover, picture and address, the
 * sitemap's Profiles and the Profile ZIP's profile address all join a path
 * to the site URL with one helper. Each gives the address it gave before, in
 * a site at the domain's root and in a site in a folder (/blog).
 *
 * The share image. Admin → Settings → Site identity picks a share image
 * from the Media Library's images, as it picks the favicon; it is empty by
 * default. Every public page without an image of its own (Home, the Stream
 * archive, search, a Page, a Stream Post without a featured image, a Profile
 * without a cover) names it in og:image and twitter:image, with its alt text
 * in og:image:alt and twitter:image:alt when the media item has one. Every
 * public page says twitter:card: summary_large_image with an image, summary
 * without. A Stream Post with a featured image and a Profile with a cover
 * keep their own image; the post's also goes in twitter:image. With the
 * setting empty, a page without an image names none. A refused share image
 * saves nothing. Like the favicon, the share image is kept while its media
 * item is in Trash, and is gone when the item is deleted for good; the Full
 * export's private database copy holds its settings, as it holds the
 * favicon's.
 *
 * BMS_SHARE_TAGS_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_SHARE_TAGS_TEST_SOURCE') ?: dirname(__DIR__);

/**
 * The page's head tags: each meta tag's content by its property or name, and
 * the canonical link as 'canonical'. A tag the head does not have is absent;
 * a tag it has twice is listed as 'twice'.
 *
 * @return array<string,string>
 */
function share_tags_head(string $html): array
{
    $tags = [];
    if (preg_match('#<head\b[^>]*>(.*?)</head>#is', $html, $head) !== 1) {
        return $tags;
    }
    preg_match_all('#<(meta|link)\b([^>]*)>#i', $head[1], $elements, PREG_SET_ORDER);
    foreach ($elements as $element) {
        preg_match_all('#\b([a-z:-]+)="([^"]*)"#i', $element[2], $pairs, PREG_SET_ORDER);
        $attributes = [];
        foreach ($pairs as $pair) {
            $attributes[strtolower($pair[1])] = html_entity_decode($pair[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (strtolower($element[1]) === 'link') {
            if (($attributes['rel'] ?? '') !== 'canonical') {
                continue;
            }
            $key = 'canonical';
            $value = (string)($attributes['href'] ?? '');
        } else {
            $key = (string)($attributes['property'] ?? $attributes['name'] ?? '');
            if ($key === '' || !isset($attributes['content'])) {
                continue;
            }
            $value = $attributes['content'];
        }
        $tags[$key] = isset($tags[$key]) ? 'twice' : $value;
    }
    return $tags;
}

/** The tags of $tags whose names are in $names, in that order; a missing one is null. */
function share_tags_pick(array $tags, array $names): array
{
    $picked = [];
    foreach ($names as $name) {
        $picked[$name] = $tags[$name] ?? null;
    }
    return $picked;
}

/** Import one file through Admin → Import: upload, preview, confirm. */
function share_tags_import(string $site, array &$cookies, string $filename, string $type, string $bytes): void
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    $upload = bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview'], ['files' => ['import_file' => [$filename, $type, $bytes]], 'timeout' => 120]);
    if (!in_array($upload['status'], [200, 302], true)) {
        throw new RuntimeException('The preview upload of ' . $filename . ' answered HTTP ' . $upload['status'] . '.');
    }
    $preview = bts_request($site, '/admin/import.php', $cookies);
    if (preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match) !== 1) {
        throw new RuntimeException('The import preview of ' . $filename . ' has no confirmation form.');
    }
    $result = bts_request($site, '/admin/import.php', $cookies, [
        'csrf_token' => bts_token($preview['body']), 'import_action' => 'import', 'preview_token' => html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'),
        'target_status' => 'original', 'duplicate_policy' => 'rename', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0',
    ], ['timeout' => 120]);
    if ($result['status'] !== 302) {
        throw new RuntimeException('Importing ' . $filename . ' answered HTTP ' . $result['status'] . '.');
    }
}

/**
 * A WordPress export of one published post whose featured image is an
 * attachment at $imageUrl.
 */
function share_tags_wordpress_export(string $slug, string $imageUrl): string
{
    return <<<XML
        <?xml version="1.0" encoding="UTF-8" ?>
        <rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">
        <channel>
        <title>Fixture blog</title>
        <wp:wxr_version>1.2</wp:wxr_version>
        <item>
        <title>Harbor photo</title>
        <wp:post_id>501</wp:post_id>
        <wp:post_type><![CDATA[attachment]]></wp:post_type>
        <wp:status><![CDATA[inherit]]></wp:status>
        <wp:attachment_url><![CDATA[{$imageUrl}]]></wp:attachment_url>
        </item>
        <item>
        <title>At the harbor</title>
        <pubDate>Mon, 06 May 2024 09:30:00 +0000</pubDate>
        <dc:creator><![CDATA[writer]]></dc:creator>
        <content:encoded><![CDATA[<p>Boats at first light.</p>]]></content:encoded>
        <excerpt:encoded><![CDATA[]]></excerpt:encoded>
        <wp:post_id>502</wp:post_id>
        <wp:post_date><![CDATA[2024-05-06 09:30:00]]></wp:post_date>
        <wp:post_date_gmt><![CDATA[2024-05-06 09:30:00]]></wp:post_date_gmt>
        <wp:post_name><![CDATA[{$slug}]]></wp:post_name>
        <wp:status><![CDATA[publish]]></wp:status>
        <wp:post_type><![CDATA[post]]></wp:post_type>
        <wp:post_password><![CDATA[]]></wp:post_password>
        <wp:postmeta>
        <wp:meta_key><![CDATA[_thumbnail_id]]></wp:meta_key>
        <wp:meta_value><![CDATA[501]]></wp:meta_value>
        </wp:postmeta>
        </item>
        </channel>
        </rss>
        XML;
}

/**
 * A site with what the share tags read: an image in media/uploads, a Stream
 * Post with it as its featured image, the owner's picture and Profile cover,
 * and a second account with only a picture. Returns their paths.
 */
function share_tags_prepare(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        $png = static function (string $relative, int $width, int $height): string {
            $path = __DIR__ . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }
            $image = imagecreatetruecolor($width, $height);
            imagefill($image, 0, 0, (int)imagecolorallocate($image, 200, 120, 40));
            imagepng($image, $path);
            return $relative;
        };
        $paths = [
            'featured' => $png('media/uploads/2026/12/local-photo.png', 800, 600),
            'cover' => $png('media/profile-covers/owner-cover.png', 1600, 600),
            'avatar' => $png('media/avatars/owner-picture.png', 400, 400),
            'second_avatar' => $png('media/avatars/second-picture.png', 400, 400),
        ];
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $second = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'second'")->fetchColumn();
        $pdo->prepare('UPDATE `' . $prefix . 'users` SET avatar_path = ? WHERE id = ?')->execute([$paths['avatar'], $owner]);
        $pdo->prepare('UPDATE `' . $prefix . 'users` SET avatar_path = ? WHERE id = ?')->execute([$paths['second_avatar'], $second]);
        bms_profile_identity_save($owner, ['cover_image_path' => $paths['cover']], ['cover_image_path']);
        $body = 'A photo from the yard.';
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Local photo', 'local-photo', 'published', 'stream', '', ?, ?, 'Stream', 'stream', 'content/published/local-photo.md', NULL, '2026-12-01', NULL, ?, '2026-12-01 09:00:00', '2026-12-01 09:00:00', '2026-12-01 09:00:00')")
            ->execute([$owner, $body, json_encode(['featured_media' => $paths['featured']]), hash('sha256', $body)]);
        $paths['second_picture_url'] = bms_user_avatar_url(['avatar_path' => $paths['second_avatar']], 192, true);
        // The cover is shown through its copy made without metadata (Work 66C).
        $paths['cover_copy'] = 'media/_generated/profile-covers/owner-cover-1600w.png';
        bts_out($paths);
        PHP);
}

/** The Profile ZIP's profile address and both sitemaps' Profile addresses, as the site gives them. */
function share_tags_profile_addresses(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profile-portability.php';
        require_once __DIR__ . '/_bonumark_stream/app/sitemap.php';
        $owner = bms_find_user_by_username('owner');
        preg_match_all('#<loc>([^<]*/profile/[^<]*)</loc>#', bms_render_xml_sitemap(), $static);
        bts_out([
            'profile_zip' => (string)(bms_profile_portability_payload($owner, [], [])['source']['profile_url'] ?? ''),
            'sitemap_entries' => array_map(static fn(string $loc): string => html_entity_decode($loc, ENT_QUOTES | ENT_XML1, 'UTF-8'), $static[1]),
        ]);
        PHP);
}

foreach (['' => 'at the domain\'s root', '/blog' => 'in a folder'] as $folder => $where) {
    $site = bts_site_start(['source' => $source, 'path' => $folder, 'accounts' => ['second' => 'member'], 'config' => ['sitemap_include_profiles' => '1']]);
    $base = bts_site($site)['base'];
    $origin = bts_site($site)['origin'];
    $paths = share_tags_prepare($site);

    bts_section('A full image address in a share tag, in a site ' . $where, static function () use ($site, $folder): void {
        $owner = bts_login($site);
        $image = 'https://images.example.test/2024/05/harbor.jpg';
        share_tags_import($site, $owner, 'wordpress' . str_replace('/', '-', $folder) . '.xml', 'application/xml', share_tags_wordpress_export('at-the-harbor', $image));
        $row = bts_row($site, 'posts', 'slug = ?', ['at-the-harbor']);
        $frontMatter = json_decode((string)($row['content_front_matter'] ?? ''), true);
        bts_check(($row['status'] ?? '') === 'published' && (($frontMatter['featured_media'] ?? '') === $image || ($row['featured_media'] ?? '') === $image), 'The WordPress import keeps the featured image\'s full address');
        $visitor = [];
        $page = bts_request($site, '/stream/at-the-harbor/', $visitor);
        bts_check_same(share_tags_head($page['body'])['og:image'] ?? null, $image, 'The imported Stream Post\'s og:image');
    });

    bts_section('One join for the site\'s own addresses, in a site ' . $where, static function () use ($site, $base, $origin, $paths): void {
        $visitor = [];
        $post = share_tags_head(bts_request($site, '/stream/local-photo/', $visitor)['body']);
        bts_check_same(share_tags_pick($post, ['og:image', 'article:author']), [
            'og:image' => $base . '/' . $paths['featured'], 'article:author' => $base . '/profile/owner',
        ], 'A Stream Post\'s og:image, its featured image in media/uploads, and its article:author');

        $profile = share_tags_head(bts_request($site, '/profile/owner', $visitor)['body']);
        bts_check_same(share_tags_pick($profile, ['canonical', 'og:url', 'og:image', 'twitter:image']), [
            'canonical' => $base . '/profile/owner', 'og:url' => $base . '/profile/owner', 'og:image' => $base . '/' . $paths['cover_copy'], 'twitter:image' => $base . '/' . $paths['cover_copy'],
        ], 'The owner\'s Profile: its address and its cover');
        $second = share_tags_head(bts_request($site, '/profile/second', $visitor)['body']);
        bts_check(str_starts_with((string)$paths['second_picture_url'], bts_site($site)['path'] . '/media/'), 'A picture\'s address starts with the site\'s folder');
        bts_check_same(share_tags_pick($second, ['canonical', 'og:image']), [
            'canonical' => $base . '/profile/second', 'og:image' => $origin . $paths['second_picture_url'],
        ], 'A Profile without a cover: its address and its picture');

        preg_match_all('#<loc>([^<]*/profile/[^<]*)</loc>#', (string)bts_request($site, '/sitemap.xml', $visitor)['body'], $served);
        $addresses = share_tags_profile_addresses($site);
        // The sitemap lists Profiles by when each account last changed, to
        // the second, and both accounts are made within a second or two of
        // each other: they are compared in any order.
        $sorted = static function (array $addresses): array {
            sort($addresses);
            return $addresses;
        };
        bts_check_same($sorted($served[1]), [$base . '/profile/owner', $base . '/profile/second'], 'The served sitemap\'s Profiles, in any order');
        bts_check_same($sorted($addresses['sitemap_entries']), [$base . '/profile/owner', $base . '/profile/second'], 'The Profiles of the sitemap a static export writes, in any order');
        bts_check_same($addresses['profile_zip'], $base . '/profile/owner', 'The Profile ZIP\'s profile address');
    });

    bts_site_stop($site);
}

/** The image tags of a page's head, in this order; a missing one is null. */
function share_tags_images(string $site, string $path): array
{
    $visitor = [];
    $response = bts_request($site, $path, $visitor);
    if ($response['status'] !== 200) {
        throw new RuntimeException($path . ' answered HTTP ' . $response['status'] . '.');
    }
    return share_tags_pick(share_tags_head($response['body']), ['og:image', 'og:image:alt', 'twitter:card', 'twitter:image', 'twitter:image:alt']);
}

/** The image tags a page names for $url with $alt, or for no image when $url is null. */
function share_tags_expected(?string $url, ?string $alt = null): array
{
    return $url === null
        ? ['og:image' => null, 'og:image:alt' => null, 'twitter:card' => 'summary', 'twitter:image' => null, 'twitter:image:alt' => null]
        : ['og:image' => $url, 'og:image:alt' => $alt, 'twitter:card' => 'summary_large_image', 'twitter:image' => $url, 'twitter:image:alt' => $alt];
}

/** A Media Library image: its file in media/uploads and its record. Returns its id. */
function share_tags_media(string $site, string $name, int $width, int $height, string $alt, string $mime = 'image/png'): int
{
    return (int)bts_run($site, <<<'PHP'
        $relative = 'media/uploads/2026/12/' . $arguments['name'];
        $path = __DIR__ . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        if ($arguments['mime'] === 'image/png') {
            $image = imagecreatetruecolor((int)$arguments['width'], (int)$arguments['height']);
            imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 90, 160));
            imagepng($image, $path);
        } else {
            file_put_contents($path, "Notes, not an image.\n");
        }
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . 'media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())')
            ->execute([$arguments['name'], $arguments['name'], $relative, $arguments['mime'], (int)filesize($path), $arguments['mime'] === 'image/png' ? (int)$arguments['width'] : null, $arguments['mime'] === 'image/png' ? (int)$arguments['height'] : null, $arguments['alt'], '', $owner, hash_file('sha256', $path), 'unconfirmed', '']);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['name' => $name, 'width' => $width, 'height' => $height, 'alt' => $alt, 'mime' => $mime]);
}

/** Save Admin → Settings → Site identity with its current fields and $fields. */
function share_tags_save_identity(string $site, array &$owner, array $fields): array
{
    $page = bts_request($site, '/admin/site-identity.php', $owner);
    $form = array_merge(bts_form_fields($page['body'], 'favicon_action'), $fields);
    $response = bts_request($site, '/admin/site-identity.php', $owner, $form);
    return $response['status'] === 302 ? bts_request($site, '/admin/site-identity.php', $owner) + ['saved' => true] : $response + ['saved' => false];
}

/** A Media Library action on an item, such as trash or delete_permanently. */
function share_tags_media_action(string $site, array &$owner, int $id, string $action): void
{
    $page = bts_request($site, '/admin/media-edit.php?id=' . $id, $owner);
    $response = bts_request($site, '/admin/media-edit.php?id=' . $id, $owner, ['csrf_token' => bts_token($page['body']), 'id' => (string)$id, 'action' => $action]);
    if ($response['status'] !== 302) {
        throw new RuntimeException('The media action ' . $action . ' answered HTTP ' . $response['status'] . '.');
    }
}

/** The stored value of each setting, or null without a row. */
function share_tags_settings(string $site, array $keys): array
{
    $values = [];
    foreach ($keys as $key) {
        $row = bts_row($site, 'settings', 'setting_key = ?', [$key], 'setting_key ASC');
        $values[$key] = $row === [] ? null : (string)$row['setting_value'];
    }
    return $values;
}

$site = bts_site_start(['source' => $source, 'accounts' => ['second' => 'member']]);
$base = bts_site($site)['base'];
$origin = bts_site($site)['origin'];
$paths = share_tags_prepare($site);
$owner = bts_login($site);
$form = bts_request($site, '/admin/page-new.php', $owner);
bts_request($site, '/admin/page-new.php', $owner, ['csrf_token' => bts_token((string)$form['body']), 'page_title' => 'About', 'page_slug' => 'about', 'body_markdown' => 'About this site.', 'page_description' => '', 'page_submit_action' => 'publish']);
bts_run($site, <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $body = 'A photo-free note.';
    $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Plain note', 'plain-note', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/plain-note.md', NULL, '2026-12-02', NULL, ?, '2026-12-02 09:00:00', '2026-12-02 09:00:00', '2026-12-02 09:00:00')")
        ->execute([$owner, $body, hash('sha256', $body)]);
    bts_out(true);
    PHP);
$withoutImage = ['Home' => '/', 'The Stream archive' => '/stream/', 'Search' => '/search.php?q=photo', 'A Page' => '/pages/about/', 'A Stream Post without a featured image' => '/stream/plain-note/'];
$featured = $base . '/' . $paths['featured'];
$cover = $base . '/' . $paths['cover_copy'];
$picture = $origin . $paths['second_picture_url'];
$shareId = share_tags_media($site, 'share-card.png', 1200, 630, 'A harbor at dawn');
$share = $base . '/media/uploads/2026/12/share-card.png';

bts_section('Share tags with no share image', static function () use ($site, $withoutImage, $featured, $cover, $picture): void {
    bts_check_same(share_tags_settings($site, ['site_share_image_media_id', 'site_share_image_path']), ['site_share_image_media_id' => '0', 'site_share_image_path' => ''], 'A new site stores an empty share image');
    foreach ($withoutImage as $what => $path) {
        bts_check_same(share_tags_images($site, $path), share_tags_expected(null), $what . ': no image, and twitter:card summary');
    }
    bts_check_same(share_tags_images($site, '/stream/local-photo/'), share_tags_expected($featured), 'A Stream Post with a featured image: it, in og:image and twitter:image, and twitter:card summary_large_image');
    bts_check_same(share_tags_images($site, '/profile/owner'), share_tags_expected($cover, 'Owner profile cover'), 'A Profile with a cover: its cover, as before');
    bts_check_same(share_tags_images($site, '/profile/second'), ['og:image' => $picture, 'og:image:alt' => 'Second profile picture', 'twitter:card' => 'summary', 'twitter:image' => $picture, 'twitter:image:alt' => 'Second profile picture'], 'A Profile without a cover: its picture and twitter:card summary, as before');
});

bts_section('Admin → Site identity picks the share image', static function () use ($site, &$owner, $shareId): void {
    $page = bts_request($site, '/admin/site-identity.php', $owner);
    preg_match_all('#<select id="site_share_image_media_id"[^>]*>(.*?)</select>#s', $page['body'], $select);
    preg_match_all('#<option value="(\d+)"#', (string)($select[1][0] ?? ''), $options);
    $documentId = share_tags_media($site, 'notes.txt', 0, 0, '', 'text/plain');
    bts_check(in_array((string)$shareId, $options[1], true) && !in_array((string)$documentId, $options[1], true), 'The share image list offers the Media Library\'s images, not its other files');
    bts_check(str_contains($page['body'], 'Shown when a page without its own image is shared on social sites. 1200 × 630 works best.'), 'One line of help under the field says where the share image is used and that 1200 × 630 works best');

    $refused = [
        [['share_image_action' => 'select', 'site_share_image_media_id' => '0'], 'Choose an image from the Media Library or select Keep current share image.'],
        [['share_image_action' => 'select', 'site_share_image_media_id' => '999999'], 'The selected share image could not be found.'],
        [['share_image_action' => 'select', 'site_share_image_media_id' => (string)$documentId], 'Choose an active image from the Media Library.'],
    ];
    foreach ($refused as [$fields, $message]) {
        $response = share_tags_save_identity($site, $owner, ['site_name' => 'Changed by a refused save'] + $fields);
        bts_check(!$response['saved'] && str_contains($response['body'], $message) && share_tags_settings($site, ['site_name', 'site_share_image_media_id'])['site_name'] !== 'Changed by a refused save', 'A refused share image says "' . $message . '" and saves nothing');
    }

    $saved = share_tags_save_identity($site, $owner, ['share_image_action' => 'select', 'site_share_image_media_id' => (string)$shareId]);
    bts_check($saved['saved'] && str_contains($saved['body'], 'Share image selected.'), 'Using a Media Library image saves the share image and says so');
    bts_check_same(share_tags_settings($site, ['site_share_image_media_id', 'site_share_image_path']), ['site_share_image_media_id' => (string)$shareId, 'site_share_image_path' => 'media/uploads/2026/12/share-card.png'], 'The share image is stored by its id and its path, as the favicon is');
    bts_check(str_contains($saved['body'], 'share-card.png') && preg_match('#<option value="' . $shareId . '" selected>#', $saved['body']) === 1, 'Site identity shows the current share image and selects it in the list');
});

bts_section('Share tags with a share image', static function () use ($site, $withoutImage, $featured, $cover, $share): void {
    foreach ($withoutImage as $what => $path) {
        bts_check_same(share_tags_images($site, $path), share_tags_expected($share, 'A harbor at dawn'), $what . ': the share image, with its alt text');
    }
    bts_check_same(share_tags_images($site, '/stream/local-photo/'), share_tags_expected($featured), 'A Stream Post with a featured image keeps it');
    bts_check_same(share_tags_images($site, '/profile/owner'), share_tags_expected($cover, 'Owner profile cover'), 'A Profile with a cover keeps it');
    bts_check_same(share_tags_images($site, '/profile/second'), share_tags_expected($share, 'A harbor at dawn'), 'A Profile without a cover: the share image');
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "media` SET alt_text = '' WHERE public_path = ?")->execute(['media/uploads/2026/12/share-card.png']);
    bts_check_same(share_tags_images($site, '/'), share_tags_expected($share), 'A share image without alt text: no alt tags');
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "media` SET alt_text = 'A harbor at dawn' WHERE public_path = ?")->execute(['media/uploads/2026/12/share-card.png']);
});

bts_section('The share image follows the favicon', static function () use ($site, &$owner, $share, $shareId): void {
    $iconId = share_tags_media($site, 'icon.png', 512, 512, 'Site icon');
    share_tags_save_identity($site, $owner, ['favicon_action' => 'select', 'site_favicon_media_id' => (string)$iconId]);
    $keys = ['site_favicon_media_id', 'site_favicon_path', 'site_share_image_media_id', 'site_share_image_path'];
    $stored = share_tags_settings($site, $keys);
    bts_check_same($stored, ['site_favicon_media_id' => (string)$iconId, 'site_favicon_path' => 'media/uploads/2026/12/icon.png', 'site_share_image_media_id' => (string)$shareId, 'site_share_image_path' => 'media/uploads/2026/12/share-card.png'], 'Both images are stored by id and path');

    $copy = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/export-builder.php';
        $directory = sys_get_temp_dir() . '/bms-share-database-' . bin2hex(random_bytes(4));
        mkdir($directory, 0700, true);
        $job = [];
        $cursor = [];
        while (!bms_export_database_phase($job, $cursor, $directory, static fn(): bool => false)) {
        }
        $sql = (string)file_get_contents($directory . '/database.sql');
        unlink($directory . '/database.sql');
        rmdir($directory);
        $rows = [];
        foreach (explode("\n", $sql) as $line) {
            if (preg_match('/^INSERT INTO `' . preg_quote($prefix, '/') . 'settings` \((.*?)\) VALUES \((.*)\);$/', $line, $match) !== 1) {
                continue;
            }
            $columns = array_map(static fn(string $column): string => trim($column, ' `'), explode(',', $match[1]));
            preg_match_all("/NULL|'((?:[^'\\\\]|\\\\.)*)'/", $match[2], $values);
            $row = array_combine($columns, array_map('stripslashes', $values[1]));
            if (is_array($row) && in_array($row['setting_key'] ?? '', $arguments['keys'], true)) {
                $rows[$row['setting_key']] = $row['setting_value'] ?? null;
            }
        }
        ksort($rows);
        bts_out($rows);
        PHP, ['keys' => $keys]);
    ksort($stored);
    bts_check_same($copy, $stored, 'The Full export\'s private database copy holds the share image\'s settings, as it holds the favicon\'s');

    $icons = static function () use ($site): array {
        $visitor = [];
        preg_match_all('#<link rel="icon" href="([^"]*)"#', (string)bts_request($site, '/', $visitor)['body'], $match);
        return $match[1];
    };
    share_tags_media_action($site, $owner, $iconId, 'trash');
    share_tags_media_action($site, $owner, $shareId, 'trash');
    bts_check_same([$icons(), share_tags_images($site, '/')], [['/media/uploads/2026/12/icon.png'], share_tags_expected($share)], 'With their media items in Trash, the favicon and the share image are still used, from their files; the share image has no alt text then');
    share_tags_media_action($site, $owner, $iconId, 'delete_permanently');
    share_tags_media_action($site, $owner, $shareId, 'delete_permanently');
    bts_check_same([$icons(), share_tags_images($site, '/')], [['data:,'], share_tags_expected(null)], 'Deleted for good, neither is used: the empty icon, and no share image');
    bts_check_same(share_tags_settings($site, $keys), $stored, 'Their settings keep the deleted items\' id and path, as the favicon\'s always did');

    $removed = share_tags_save_identity($site, $owner, ['share_image_action' => 'remove']);
    bts_check($removed['saved'] && str_contains($removed['body'], 'Share image removed.') && share_tags_settings($site, ['site_share_image_media_id', 'site_share_image_path']) === ['site_share_image_media_id' => '0', 'site_share_image_path' => ''], 'Remove share image empties the setting and says so');
});

bts_site_stop($site);

bts_finish('Share tags test');
