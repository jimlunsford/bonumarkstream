<?php
/**
 * Disposable sites for the public-site tour (Work 58).
 *
 * bpt_site() starts a disposable install (scripts/fixtures/disposable-site.php)
 * and fills it with synthetic records, so every public page has something to
 * show: Stream Posts with an image and a gallery, a video, a quotation and
 * code, nested and numbered lists, a pinned post, Pages, an owner Profile with a cover, photos and
 * featured work, a commenter account with a Profile, approved comments and a
 * reply, and, with ActivityPub on, followed accounts with cached posts and
 * federated replies. Every value a page shows is fixed, and no value depends
 * on the date the tour runs, so two runs of the same tree draw the same
 * pixels on any day.
 *
 * Configurations: public (comments open, open registration), closed
 * (comments closed, invitation-only registration without mail), following
 * (ActivityPub on, with Following), indigo and forest (Midnight Ledger's
 * theme settings: accent, density, content width, Page updated dates and
 * the menu label).
 */
declare(strict_types=1);

require_once __DIR__ . '/disposable-site.php';

const BPT_COMMENTER_PASSWORD = 'Disposable-Commenter-Pass-58!';

/** The configurations the tour visits, in order. */
function bpt_configurations(): array
{
    return ['public', 'closed', 'following', 'indigo', 'forest'];
}

/** Start and seed a site of a configuration. $id and $address fix the site's table prefix, folder and port. */
function bpt_site(string $configuration, string $source, string $id = '', string $address = ''): string
{
    $options = ['source' => $source];
    if ($id !== '') {
        $options['id'] = $id;
    }
    if ($address !== '') {
        $options['address'] = $address;
    }
    // A fixed salt keeps every value derived from it the same between runs.
    $options['config'] = ['site_name' => 'Public Tour', 'site_tagline' => 'A disposable site for the public page tour', 'security_salt' => hash('sha256', 'public-tour-' . $configuration)];
    $site = bts_site_start($options);
    bpt_seed($site, $configuration);
    return $site;
}

/** A PNG drawn with GD: a background and a centered ellipse. */
function bpt_image(string $path, int $width, int $height, array $back, array $front): void
{
    @mkdir(dirname($path), 0775, true);
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, ...$back));
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), imagecolorallocate($image, ...$front));
    imagepng($image, $path);
}

/** Fill a site with the tour's records. */
function bpt_seed(string $site, string $configuration): void
{
    $root = bts_site($site)['root'];
    foreach ([['media/2026/01/tour-harbor.png', 640, 420, [30, 60, 90], [220, 180, 90]], ['media/2026/01/tour-desert.png', 480, 640, [150, 90, 50], [240, 220, 190]],
        ['media/2026/01/tour-night.png', 800, 450, [10, 10, 30], [200, 200, 240]], ['media/2026/01/tour-cover.png', 1200, 360, [24, 40, 56], [190, 140, 90]],
        ['media/avatars/tour-owner.png', 240, 240, [60, 40, 30], [230, 200, 160]], ['media/avatars/tour-robin.png', 240, 240, [30, 60, 40], [200, 230, 200]]] as [$path, $width, $height, $back, $front]) {
        bpt_image($root . '/' . $path, $width, $height, $back, $front);
    }
    // A one-second WebM clip, 160 x 90, that every Chrome can play.
    file_put_contents($root . '/media/2026/01/tour-clip.webm', base64_decode('GkXfo59ChoEBQveBAULygQRC84EIQoKEd2VibUKHgQJChYECGFOAZwEAAAAAAAJeEU2bdLpNu4tTq4QVSalmU6yBoU27i1OrhBZUrmtTrIHYTbuMU6uEElTDZ1OsggEeTbuMU6uEHFO7a1OsggJI7AEAAAAAAABZAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAVSalmsirXsYMPQkBNgI1MYXZmNjAuMTYuMTAwV0GNTGF2ZjYwLjE2LjEwMESJiECPQAAAAAAAFlSua8GuAQAAAAAAADjXgQFzxYiUjtFW4uW/PJyBACK1nIN1bmSIgQCGhVZfVlA4g4EBI+ODhA7msoDgibCBoLqBWpqBAhJUw2f8c3OgY8CAZ8iaRaOHRU5DT0RFUkSHjUxhdmY2MC4xNi4xMDBzc9ZjwItjxYiUjtFW4uW/PGfIoUWjh0VOQ09ERVJEh5RMYXZjNjAuMzEuMTAyIGxpYnZweGfIoUWjiERVUkFUSU9ORIeTMDA6MDA6MDEuMDAwMDAwMDAwAB9DtnVAo+eBAKPQgQAAgPAFAJ0BKqAAWgAARwiFhYiFhIgCAgJ1qgP4AgaaE+CGqpNdxDqqTXcQ6qk13EOqpNdxDqqTXcQYAP7+SAr/yz5/DZ1Of/NgVzXPuaCjmIEA+gARAgABEBAAGAAYWC/0AAiAgQAAAKOYgQH0ABECAAEQEAAYABhYL/QACICBAAAAo5iBAu4AEQIAARAQABgAGFgv9AAIgIEAAAAcU7trkbuPs4EAt4r3gQHxggGf8IED'));
    $owner = (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT id FROM `" . $prefix . "users` WHERE username = \'owner\'")->fetchColumn());');
    foreach ([1 => [[40, 30, 60], [210, 190, 240]], 2 => [[60, 50, 20], [240, 220, 150]], 3 => [[20, 50, 50], [170, 230, 220]]] as $n => [$back, $front]) {
        bpt_image($root . '/media/profile-photos/' . $owner . '/tour-photo-' . $n . '.png', 600, 450, $back, $front);
    }
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        $configuration = (string)$arguments['configuration'];
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $settings = [
            'welcome_dismissed' => '1', 'comments_enabled' => $configuration === 'closed' ? '0' : '1', 'comment_moderation' => '1',
            'registration_mode' => $configuration === 'closed' ? 'invite' : 'open', 'registration_require_email_verification' => $configuration === 'closed' ? '1' : '0',
            'stream_posts_per_page' => '4',
            'primary_navigation_enabled' => '1',
            'primary_navigation' => json_encode([['label' => 'Home', 'url' => '/', 'target' => '_self', 'order' => 10], ['label' => 'About', 'url' => '/pages/about/', 'target' => '_self', 'order' => 20],
                ['label' => 'Archive', 'url' => '/stream/', 'target' => '_self', 'order' => 30], ['label' => 'Search', 'url' => '/search/', 'target' => '_self', 'order' => 40]]),
        ];
        // Midnight Ledger's theme settings.
        if ($configuration === 'indigo') {
            $settings['public_theme_settings_default'] = json_encode(['accent' => 'indigo', 'density' => 'compact', 'content_width' => 'wide', 'show_page_updated_date' => '1', 'menu_label' => 'Browse']);
        } elseif ($configuration === 'forest') {
            $settings['public_theme_settings_default'] = json_encode(['accent' => 'forest', 'density' => 'open', 'content_width' => 'standard', 'show_page_updated_date' => '0', 'menu_label' => 'Menu']);
        }
        foreach ($settings as $key => $value) {
            $setting->execute([$key, $value]);
        }

        // The owner and a commenter, each with an avatar and a Profile.
        $pdo->prepare('UPDATE `' . $prefix . "users` SET display_name = 'Avery Owner', avatar_path = 'media/avatars/tour-owner.png', created_at = '2025-11-02 09:00:00', updated_at = '2025-11-02 09:00:00' WHERE id = ?")->execute([$owner]);
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, avatar_path, profile_visibility, created_at, updated_at) VALUES ('robin', 'Robin Commenter', 'robin@example.test', '2026-01-02 10:00:00', ?, 'commenter', 'active', 'media/avatars/tour-robin.png', 'public', '2026-01-02 10:00:00', '2026-01-02 10:00:00')")
            ->execute([password_hash((string)$arguments['commenter_password'], PASSWORD_DEFAULT)]);
        $robin = (int)$pdo->lastInsertId();
        $profile = $pdo->prepare('INSERT INTO `' . $prefix . 'user_profiles` (user_id, headline, about_markdown, location, now_text, cover_image_path, links_json, interests_json, featured_items_json, profile_photos_json, show_post_count, show_comment_count, show_member_since, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, ?, ?)');
        $profile->execute([$owner, 'Writes about walks, light and the desert', "Notes from Phoenix.\n\nI write short posts and longer **Pages**.", 'Phoenix, Arizona', 'Walking the canals every morning.',
            'media/2026/01/tour-cover.png',
            json_encode([['label' => 'Website', 'url' => 'https://example.com/'], ['label' => 'Newsletter', 'url' => 'https://example.com/newsletter']]),
            json_encode(['Walking', 'Photography', 'Desert plants']),
            json_encode([['type' => 'stream', 'target' => 'harbor-walk', 'title' => '', 'description' => 'An evening by the water.'], ['type' => 'page', 'target' => 'about', 'title' => '', 'description' => 'Who writes here.'],
                ['type' => 'external', 'target' => 'https://example.com/portfolio', 'title' => 'Portfolio', 'description' => 'Photographs from the desert.']]),
            json_encode([['path' => 'media/profile-photos/' . $owner . '/tour-photo-1.png', 'alt' => 'A violet evening', 'caption' => 'The canal at dusk.'],
                ['path' => 'media/profile-photos/' . $owner . '/tour-photo-2.png', 'alt' => 'A golden morning', 'caption' => ''],
                ['path' => 'media/profile-photos/' . $owner . '/tour-photo-3.png', 'alt' => 'A teal afternoon', 'caption' => 'Shade by the water.']]),
            '2025-11-02 09:00:00', '2026-01-02 09:00:00']);
        $profile->execute([$robin, 'Reads and comments', 'Comments on walks.', 'Tempe', '', '', json_encode([['label' => 'Site', 'url' => 'https://example.org/']]), json_encode(['Reading']), '[]', '[]', '2026-01-02 10:00:00', '2026-01-02 10:00:00']);

        // A place for the post with an image.
        $pdo->prepare('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES ('Tempe Town Lake', 'park', 'Downtown Tempe', 'Tempe', 'Arizona', 'United States', 33.4320, -111.9400, 'area', '2026-01-02 09:00:00', '2026-01-02 09:00:00')")->execute();
        $place = $pdo->query('SELECT * FROM `' . $prefix . 'places` ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);

        // Stream Posts, newest first: an image with a gallery and a place, a
        // video, a quotation, code, a list, an untitled note, a long read,
        // nested and numbered lists, and a pinned note.
        $harbor = '/media/2026/01/tour-harbor.png';
        $posts = [];
        foreach ([
            ['harbor-walk', 'A walk by the harbor', "An evening walk along the water.\n\n![A harbor at dusk]({$harbor})\n\nThe water was still and the lights came on one by one.",
                '2026-01-12', ['featured_image' => $harbor, 'featured_media' => $harbor, 'media_gallery' => [$harbor, '/media/2026/01/tour-desert.png', '/media/2026/01/tour-night.png'], 'tags' => ['walks', 'water']] + bms_place_snapshot_fields($place)],
            ['video-note', 'A short clip', "Wind over the lake, one second of it.\n\n[Video: Wind over the lake](/media/2026/01/tour-clip.webm)", '2026-01-11', ['tags' => ['video']]],
            ['quote-note', 'A line worth keeping', "From a book I keep coming back to:\n\n> The desert is not empty. It is full of things that wait.\n>\n> — A patient reader\n\nI agree.", '2026-01-10', ['tags' => ['reading']]],
            ['code-note', 'A small script', "The `walk` helper I use to log routes:\n\n```\nfunction walk(route) {\n  return route.steps.map((step) => step.name).join(' → ');\n}\n```\n\nIt prints each step in order.", '2026-01-09', ['tags' => ['code']]],
            ['first-light', 'First light', "Morning notes with **bold** text, *emphasis*, a [link](https://example.com/), and a list:\n\n- coffee\n- the canal path\n- a notebook\n\nThat was the morning.", '2026-01-08', ['tags' => ['mornings']]],
            ['plain-note', '', 'A short note without a title. Sometimes that is all a post needs.', '2026-01-07', []],
            ['long-read', 'Notes on shade', "## Where the shade falls\n\nShade moves through the day. A table makes it plain:\n\n| Hour | Shade |\n| --- | --- |\n| 8 AM | West wall |\n| 4 PM | East wall |\n\n### A smaller heading\n\n1. Plant on the east side.\n2. Water early.\n\n---\n\nThat is the whole method.", '2026-01-06', ['tags' => ['desert plants']]],
            ['trail-lists', 'Packing for the trail', "What goes in the pack for a day on the trail:\n\n1. Water\n   - Two bottles\n   - A filter, just in case\n2. Food\n   1. Breakfast before leaving\n   2. Lunch in the pack\n      - Something salty\n      - Something sweet\n3. Layers\n\nAnd before leaving, picking up where that list stopped:\n\n4. Check the forecast\n5. Tell someone the route",
                '2026-01-05', ['tags' => ['walks']]],
            ['pinned-note', 'Start here', 'This note stays at the top of the Stream. It explains what this site is about.', '2026-01-04', []],
        ] as [$slug, $title, $body, $date, $extra]) {
            $page = ['slug' => $slug, 'title' => $title, 'description' => '', 'body' => $body, 'date' => $date, 'stream_created_at' => $date . ' 09:00:00'] + $extra;
            bms_upsert_database_content($page, 'published', $slug . '.md', $owner);
            $posts[$slug] = (int)$pdo->query('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ' . $pdo->quote($slug) . " AND post_type = 'stream'")->fetchColumn();
        }
        $pdo->exec('UPDATE `' . $prefix . "posts` SET is_pinned = 1, pinned_at = '2026-01-04 09:00:00' WHERE id = " . $posts['pinned-note']);
        $pdo->exec('UPDATE `' . $prefix . "posts` SET created_at = CONCAT(date_published, ' 09:00:00'), updated_at = CONCAT(date_published, ' 10:00:00'), published_at = CONCAT(date_published, ' 09:00:00') WHERE post_type = 'stream'");
        bms_stream_sort_keys_refresh_all();

        // Pages.
        foreach ([['about', 'About', "About this site and the person who writes it.\n\n![A harbor at dusk]({$harbor})\n\n## Contact\n\nWrite to the owner. Replies take a few days.\n\n- Email\n- The comment form"],
            ['colophon', 'Colophon', "Made with Bonumark Stream.\n\n1. Written in Markdown\n   - Lists nest under their items\n   - Numbered lists keep their first number\n2. Served by PHP\n\n> Built to last.\n\n```\nphp scripts/run-migrations.php\n```"]] as [$slug, $title, $body]) {
            bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => 'The ' . strtolower($title) . ' Page', 'date' => '2026-01-03', 'body' => $body], 'pages/published', $slug . '.md', $owner);
        }
        $pdo->exec('UPDATE `' . $prefix . "posts` SET created_at = '2026-01-03 09:00:00', updated_at = '2026-01-05 10:00:00', published_at = '2026-01-03 09:00:00' WHERE post_type = 'page'");

        // Comments: approved, an owner reply, one on another post, and one
        // waiting for moderation that only its author sees.
        $comment = $pdo->prepare('INSERT INTO `' . $prefix . 'comments` (post_slug, post_id, user_id, parent_id, body, status, created_at, updated_at, approved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $comments = [];
        foreach ([['first', 'harbor-walk', $robin, null, 'What a calm evening. The second photo is my favorite.', 'approved', '2026-01-12 12:00:00'],
            ['reply', 'harbor-walk', $owner, 'first', 'Thank you. It was the quietest night of the month.', 'approved', '2026-01-12 13:00:00'],
            ['quote', 'quote-note', $robin, null, 'I keep that line on my desk.', 'approved', '2026-01-10 12:00:00'],
            ['pending', 'harbor-walk', $robin, null, 'A second thought, waiting for review.', 'pending', '2026-01-13 12:00:00']] as [$key, $slug, $author, $parent, $body, $status, $date]) {
            $comment->execute([$slug, $posts[$slug], $author, $parent ? $comments[$parent] : null, $body, $status, $date, $date, $status === 'approved' ? $date : null]);
            $comments[$key] = (int)$pdo->lastInsertId();
        }
        $like = $pdo->prepare('INSERT INTO `' . $prefix . "stream_likes` (post_id, post_slug, visitor_hash, created_at) VALUES (?, ?, ?, '2026-01-12 15:00:00')");
        foreach (['a', 'b', 'c'] as $visitor) {
            $like->execute([$posts['harbor-walk'], 'harbor-walk', hash('sha256', $visitor)]);
        }

        if ($configuration === 'following') {
            foreach (['activitypub_enabled' => '1', 'activitypub_follow_policy' => 'manual'] as $key => $value) {
                $setting->execute([$key, $value]);
            }
            bms_activitypub_create_signing_key();
            $pdo->exec('UPDATE `' . $prefix . "activitypub_keys` SET created_at = '2026-01-05 09:00:00'");
            $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, ?, 'fixture', ?, ?, '2026-01-05 10:00:00', '2030-01-01 00:00:00', '2026-01-05 10:00:00', '2026-01-05 10:00:00')");
            $actors = [];
            foreach (['ann' => 'alpha.fixture.test', 'ben' => 'beta.fixture.test'] as $name => $host) {
                $uri = 'https://' . $host . '/users/' . $name;
                $actor->execute([$uri, $name, ucfirst($name) . ' Remote', $uri . '/inbox', 'https://' . $host . '/inbox', $uri . '#main-key', $uri, json_encode(['id' => $uri, 'type' => 'Person', 'preferredUsername' => $name, 'url' => 'https://' . $host . '/@' . $name])]);
                $actors[$name] = ['id' => (int)$pdo->lastInsertId(), 'uri' => $uri, 'host' => $host];
            }
            $following = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_following` (remote_actor_id, actor_uri, follow_activity_uri, state, state_changed_at, created_at, updated_at) VALUES (?, ?, ?, 'accepted', '2026-01-07 10:00:00', '2026-01-07 10:00:00', '2026-01-07 10:00:00')");
            $follower = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, 0, 'accepted', '2026-01-06 10:00:00', '2026-01-06 10:00:00', '2026-01-06 10:00:00')");
            foreach ($actors as $name => $row) {
                $following->execute([$row['id'], $row['uri'], $row['uri'] . '#follow-back']);
                $follower->execute([$row['id'], $row['uri'], $row['uri'] . '#follow']);
            }
            // Cached posts of the followed accounts: a plain note, a reply to
            // it, one behind a content warning, one with an image, one with a
            // video and one with audio, the last two on their own sites, so
            // shown as links.
            $object = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_objects` (remote_actor_id, actor_uri, object_uri, object_type, source_activity_uri, last_activity_uri, content_html, content_text, content_hash, human_url, metadata_json, lifecycle_state, remote_published_at, remote_updated_at, fetched_at, expires_at, created_at, updated_at) VALUES (?, ?, ?, 'Note', ?, ?, ?, ?, ?, ?, ?, 'active', ?, NULL, '2026-01-14 10:00:00', '2030-01-01 00:00:00', ?, ?)");
            foreach ([['ann', 1, '<p>Morning light on the mesa. Anyone else up this early?</p>', [], '2026-01-14 08:00:00'],
                ['ben', 2, '<p>Up since five. The canal path was empty.</p>', ['inReplyTo' => 'https://alpha.fixture.test/users/ann/statuses/1'], '2026-01-14 08:30:00'],
                ['ann', 3, '<p>Notes on a hard week, behind a warning.</p>', ['summary' => 'A hard week', 'sensitive' => true], '2026-01-13 20:00:00'],
                ['ben', 4, '<p>Saguaro in bloom.</p>', ['media' => [['kind' => 'image', 'media_type' => 'image/png', 'url' => 'https://beta.fixture.test/media/saguaro.png', 'alt_text' => 'A saguaro in bloom', 'width' => 640, 'height' => 480]]], '2026-01-13 18:00:00'],
                ['ann', 5, '<p>Wind over the lake, one second of it.</p>', ['media' => [['kind' => 'video', 'media_type' => 'video/mp4', 'url' => 'https://alpha.fixture.test/media/lake.mp4', 'alt_text' => 'Wind over the lake', 'width' => 1280, 'height' => 720]]], '2026-01-13 16:00:00'],
                ['ben', 6, '<p>Cactus wrens at dawn.</p>', ['media' => [['kind' => 'audio', 'media_type' => 'audio/mpeg', 'url' => 'https://beta.fixture.test/media/wrens.mp3', 'alt_text' => '', 'width' => 0, 'height' => 0]]], '2026-01-13 14:00:00']] as [$name, $n, $html, $metadata, $date]) {
                $uri = $actors[$name]['uri'] . '/statuses/' . $n;
                $text = trim(strip_tags($html));
                $object->execute([$actors[$name]['id'], $actors[$name]['uri'], $uri, $uri . '/activity', $uri . '/activity', $html, $text, hash('sha256', $text), 'https://' . $actors[$name]['host'] . '/@' . $name . '/' . $n,
                    json_encode($metadata, JSON_UNESCAPED_SLASHES), $date, $date, $date]);
            }
            // A federated reply on the post with an image.
            $postObject = bms_site_url('stream/harbor-walk/');
            $uri = $actors['ann']['uri'] . '/statuses/9';
            $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_replies` (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, remote_published_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 0, 0, ?, 1, ?, ?, '<p>Lovely light. Federated hello from the mesa.</p>', 'Lovely light. Federated hello from the mesa.', ?, 'approved', 'active', '2026-01-12 14:00:00', '2026-01-12 14:00:00', '2026-01-12 14:00:00')")
                ->execute([$actors['ann']['id'], $actors['ann']['uri'], $uri, $uri . '/activity', $uri . '/activity', $posts['harbor-walk'], $postObject, $postObject, hash('sha256', 'Lovely light. Federated hello from the mesa.')]);
        }
        // A last scheduled run in the future, so no page view runs due tasks.
        foreach (['scheduled_tasks_last_run_at' => (string)gmmktime(9, 0, 0, 1, 1, 2030), 'scheduled_tasks_last_source' => 'cron', 'scheduled_tasks_last_status' => 'completed'] as $key => $value) {
            $setting->execute([$key, $value]);
        }
        bts_out(['owner' => $owner, 'robin' => $robin, 'posts' => $posts]);
        PHP, ['configuration' => $configuration, 'commenter_password' => BPT_COMMENTER_PASSWORD]);
}

/**
 * Run the Chrome tour (scripts/public-tour-browser.cjs) of one configuration
 * against a running site and return what it recorded, or null. A tour that
 * runs longer than $limit seconds is stopped and counts as failed.
 */
function bpt_tour(string $configuration, string $site, string $report, array $arguments, int $limit = 1200): ?array
{
    @mkdir($report, 0700, true);
    $log = $report . '/browser-' . $configuration . '.log';
    @unlink($report . '/results-' . $configuration . '.json');
    $status = bts_command(['node', dirname(__DIR__) . '/public-tour-browser.cjs', $configuration, bts_site($site)['base'], $report, json_encode($arguments, JSON_UNESCAPED_SLASHES)], $log, $limit)['status'];
    $results = json_decode((string)@file_get_contents($report . '/results-' . $configuration . '.json'), true);
    if ($status !== 0 || !is_array($results)) {
        fwrite(STDOUT, substr((string)@file_get_contents($log), -4000));
        return null;
    }
    return $results;
}

/**
 * Tour every configuration of the tree at $source: start its site, seed it,
 * walk it in Chrome with $modes, and remove it. $places fixes each
 * configuration's site id and address, so another tree can be toured at the
 * same ones. Returns the results by configuration (null where the tour failed).
 */
function bpt_tour_all(string $source, string $report, array $modes, array $places = []): array
{
    $results = [];
    foreach (bpt_configurations() as $configuration) {
        $site = bpt_site($configuration, $source, (string)($places[$configuration]['id'] ?? ''), (string)($places[$configuration]['address'] ?? ''));
        $results[$configuration] = bpt_tour($configuration, $site, $report, ['modes' => $modes, 'password' => BTS_OWNER_PASSWORD, 'commenter_password' => BPT_COMMENTER_PASSWORD]);
        bts_site_stop($site);
    }
    return $results;
}
