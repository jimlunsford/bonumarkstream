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
            'canonical' => $base . '/profile/owner', 'og:url' => $base . '/profile/owner', 'og:image' => $base . '/' . $paths['cover'], 'twitter:image' => $base . '/' . $paths['cover'],
        ], 'The owner\'s Profile: its address and its cover');
        $second = share_tags_head(bts_request($site, '/profile/second', $visitor)['body']);
        bts_check(str_starts_with((string)$paths['second_picture_url'], bts_site($site)['path'] . '/media/'), 'A picture\'s address starts with the site\'s folder');
        bts_check_same(share_tags_pick($second, ['canonical', 'og:image']), [
            'canonical' => $base . '/profile/second', 'og:image' => $origin . $paths['second_picture_url'],
        ], 'A Profile without a cover: its address and its picture');

        preg_match_all('#<loc>([^<]*/profile/[^<]*)</loc>#', (string)bts_request($site, '/sitemap.xml', $visitor)['body'], $served);
        $addresses = share_tags_profile_addresses($site);
        bts_check_same($served[1], [$base . '/profile/owner', $base . '/profile/second'], 'The served sitemap\'s Profiles');
        bts_check_same($addresses['sitemap_entries'], [$base . '/profile/owner', $base . '/profile/second'], 'The Profiles of the sitemap a static export writes');
        bts_check_same($addresses['profile_zip'], $base . '/profile/owner', 'The Profile ZIP\'s profile address');
    });

    bts_site_stop($site);
}

bts_finish('Share tags test');
