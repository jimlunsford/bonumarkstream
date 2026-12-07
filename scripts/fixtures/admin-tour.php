<?php
/**
 * Disposable sites for the Admin screen tour (Work 57).
 *
 * bat_site() starts a disposable install (scripts/fixtures/disposable-site.php)
 * and fills it with synthetic records, so every Admin list, record, status
 * and notice has something to show: Stream Posts in every state, Pages,
 * revisions, media, comments, commenter accounts, invitations, API tokens,
 * places, scheduled task runs, analytics, upgrade history, and a saved
 * autosave. Every value shown on a screen is fixed, so two runs of the same
 * tree draw the same pixels, on any date.
 *
 * Configurations: admin (ActivityPub off, mail off), activitypub (enabled,
 * with a signing key, followers, follows, replies and deliveries), mail
 * (SMTP configured, with test deliveries), and installer (nothing installed).
 */
declare(strict_types=1);

require_once __DIR__ . '/disposable-site.php';

/** The site options of a configuration. $id and $address fix the site's table prefix, folder and port. */
function bat_site(string $configuration, string $source, string $id = '', string $address = ''): string
{
    $options = ['source' => $source];
    if ($id !== '') {
        $options['id'] = $id;
    }
    if ($address !== '') {
        $options['address'] = $address;
    }
    if ($configuration === 'installer') {
        $options['install'] = false;
        return bts_site_start($options);
    }
    // A fixed salt keeps every value derived from it the same between runs.
    $options['config'] = ['site_name' => 'Admin Tour', 'site_tagline' => 'A disposable site for the Admin screen tour', 'security_salt' => hash('sha256', 'admin-tour-' . $configuration)];
    $site = bts_site_start($options);
    bat_seed($site, $configuration);
    return $site;
}

/** Fill a site with the tour's records. */
function bat_seed(string $site, string $configuration): void
{
    $root = bts_site($site)['root'];
    // Media files: five images drawn with GD and a text file.
    @mkdir($root . '/media/2026/01', 0775, true);
    $images = [];
    foreach ([['tour-harbor.png', 640, 420, [30, 60, 90], [220, 180, 90]], ['tour-desert.png', 480, 640, [150, 90, 50], [240, 220, 190]],
        ['tour-night.png', 800, 450, [10, 10, 30], [200, 200, 240]], ['tour-trashed.png', 320, 320, [90, 30, 30], [250, 250, 250]],
        ['tour-rejected.png', 400, 300, [40, 70, 40], [230, 230, 200]]] as [$name, $width, $height, $back, $front]) {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, ...$back));
        imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), imagecolorallocate($image, ...$front));
        imagepng($image, $root . '/media/2026/01/' . $name);
        $images[] = $name;
    }
    file_put_contents($root . '/media/2026/01/tour-notes.txt', "Synthetic notes for the Admin screen tour.\n");
    bts_run($site, <<<'PHP'
        $configuration = (string)$arguments['configuration'];
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $settings = [
            'welcome_dismissed' => '1', 'comments_enabled' => '1', 'comment_moderation' => '1', 'registration_mode' => 'invite',
            'site_navigation_json' => json_encode([['label' => 'Home', 'url' => '/', 'type' => 'custom'], ['label' => 'About', 'url' => '/pages/about/', 'type' => 'custom']]),
        ];
        if ($configuration === 'mail') {
            $settings += ['mail_transport' => 'smtp', 'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => '587', 'mail_smtp_encryption' => 'tls',
                'mail_smtp_username' => 'tour@example.test', 'mail_from_email' => 'tour@example.test', 'mail_from_name' => 'Admin Tour', 'mail_reply_to' => 'reply@example.test'];
        }
        foreach ($settings as $key => $value) {
            $setting->execute([$key, $value]);
        }

        // Users: commenters in each account state.
        $user = $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at, verification_token_hash, verification_token_expires_at) VALUES (?, ?, ?, ?, ?, 'commenter', ?, ?, ?, ?, ?)");
        $users = [];
        foreach ([['robin', 'Robin Commenter', 'active', true, '2026-01-02 10:00:00'], ['quinn', 'Quinn Awaiting Approval', 'pending', true, '2026-01-03 10:00:00'],
            ['sage', 'Sage Unverified', 'pending', false, '2026-01-04 10:00:00'], ['taylor', 'Taylor Inactive', 'inactive', true, '2026-01-05 10:00:00']] as [$name, $display, $status, $verified, $date]) {
            $user->execute([$name, $display, $name . '@example.test', $verified ? $date : null, password_hash('tour-password', PASSWORD_DEFAULT), $status, $date, $date,
                $verified ? null : hash('sha256', 'tour-' . $name), $verified ? null : '2099-01-01 00:00:00']);
            $users[$name] = (int)$pdo->lastInsertId();
        }
        $pdo->prepare('INSERT INTO `' . $prefix . "user_profiles` (user_id, headline, about_markdown, location, now_text, cover_image_path, links_json, interests_json, featured_items_json, profile_photos_json, show_post_count, show_comment_count, show_member_since, created_at, updated_at) VALUES (?, 'Writes the Admin tour', 'About the owner of the tour.', 'Phoenix', 'Touring every Admin screen.', '', ?, ?, '[]', '[]', 1, 1, 1, '2026-01-01 09:00:00', '2026-01-01 09:00:00')")
            ->execute([$owner, json_encode([['label' => 'Example', 'url' => 'https://example.com/']]), json_encode(['Writing', 'Photography'])]);

        // Media: images in each privacy state, a text file, and an image in Trash.
        $media = $pdo->prepare('INSERT INTO `' . $prefix . 'media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, privacy_status, privacy_note, privacy_checked_at, image_variants_json, trashed_at, trashed_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)');
        $mediaIds = [];
        foreach ([['tour-harbor.png', 'image/png', 640, 420, 'A harbor at dusk', 'The harbor', 'cleaned', '', null],
            ['tour-desert.png', 'image/png', 480, 640, 'A desert road', '', 'unconfirmed', 'Metadata removal could not be confirmed.', null],
            ['tour-night.png', 'image/png', 800, 450, '', '', 'legacy_unchecked', '', null],
            ['tour-notes.txt', 'text/plain', null, null, '', '', 'not_applicable', '', null],
            ['tour-rejected.png', 'image/png', 400, 300, 'A rejected upload', '', 'strict_rejected', 'Strict privacy mode rejected this image.', null],
            ['tour-trashed.png', 'image/png', 320, 320, 'A trashed image', '', 'cleaned', '', '2026-01-09 10:00:00']] as $n => [$file, $mime, $width, $height, $alt, $caption, $privacy, $note, $trashed]) {
            $path = 'media/2026/01/' . $file;
            $date = sprintf('2026-01-%02d 11:00:00', $n + 2);
            $media->execute([$file, $file, $path, $mime, filesize(__DIR__ . '/' . $path), $width, $height, $alt, $caption, $owner, $privacy, $note, $date, $trashed, $trashed ? $owner : null, $date, $date]);
            $mediaIds[$file] = (int)$pdo->lastInsertId();
        }

        // Places.
        $place = $pdo->prepare('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES (?, ?, ?, ?, 'Arizona', 'United States', ?, ?, ?, '2026-01-02 09:00:00', '2026-01-02 09:00:00')");
        foreach ([['Encanto Park', 'park', 'Encanto', 'Phoenix', 33.4740, -112.0880, 'exact'], ['Roosevelt Row', 'neighborhood', 'Downtown', 'Phoenix', 33.4590, -112.0670, 'area'],
            ['Papago Buttes', 'landmark', 'Papago', 'Tempe', 33.4600, -111.9460, 'city']] as $row) {
            $place->execute($row);
        }
        $placeId = (int)$pdo->query('SELECT MIN(id) FROM `' . $prefix . 'places`')->fetchColumn();

        // Stream Posts: published (one pinned, one with an image and a place), drafts, scheduled.
        $posts = [];
        $harbor = '/media/2026/01/tour-harbor.png';
        foreach ([
            ['harbor-walk', 'A walk by the harbor', 'published', "An evening walk.\n\n![A harbor at dusk]({$harbor})\n\nThe water was still.\n\n# A heading\n\n## A smaller heading\n\n### A third heading\n\n> A quotation from the walk.\n\nSome `inline code`, a [link](https://example.com/), and a list:\n\n1. one\n2. two\n\n```\na block of code\n```\n\n| Time | Place |\n| --- | --- |\n| 7 PM | Pier |",
                '2026-01-10', ['featured_image' => $harbor, 'featured_media' => $harbor, 'media_gallery' => [$harbor, '/media/2026/01/tour-desert.png'], 'place_id' => $placeId, 'tags' => ['walks', 'water']]],
            ['first-light', 'First light', 'published', "Morning notes with **bold** text, a [link](https://example.com/), and a list:\n\n- one\n- two\n\n> A quotation.", '2026-01-08', ['tags' => ['mornings']]],
            ['plain-note', '', 'published', 'A short note without a title.', '2026-01-06', []],
            ['pinned-note', 'Pinned note', 'published', 'This note stays at the top of the stream.', '2026-01-04', []],
            ['draft-idea', 'An idea in progress', 'drafts', "Draft text that is not finished.\n\n[Video: A short clip](/media/2026/01/tour-clip.mp4)", '2026-01-11', []],
            ['draft-untitled', '', 'drafts', 'Another draft.', '2026-01-12', []],
            ['scheduled-post', 'A scheduled post', 'scheduled', 'This post publishes later.', '2030-02-01', ['scheduled_at' => '2030-02-01 09:00:00']],
        ] as [$slug, $title, $section, $body, $date, $extra]) {
            $page = ['slug' => $slug, 'title' => $title, 'description' => '', 'body' => $body, 'date' => $date, 'stream_created_at' => $date . ' 09:00:00'] + $extra;
            bms_upsert_database_content($page, $section, $slug . '.md', $owner);
            $posts[$slug] = (int)$pdo->query('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ' . $pdo->quote($slug) . " AND post_type = 'stream'")->fetchColumn();
        }
        $pdo->exec('UPDATE `' . $prefix . "posts` SET is_pinned = 1, pinned_at = '2026-01-04 09:00:00' WHERE id = " . $posts['pinned-note']);
        $pdo->exec('UPDATE `' . $prefix . "posts` SET created_at = CONCAT(date_published, ' 09:00:00'), updated_at = CONCAT(date_published, ' 10:00:00'), published_at = IF(status = 'published', CONCAT(date_published, ' 09:00:00'), NULL)");
        // The Stream order keys follow those times, not the moment each post was written.
        bms_stream_sort_keys_refresh_all();

        // Pages.
        foreach ([['about', 'About', 'pages/published', "About this site.\n\n## Contact\n\nWrite to the owner."], ['colophon', 'Colophon', 'pages/published', 'Made with Bonumark Stream.'],
            ['draft-page', 'A draft Page', 'pages/drafts', 'A Page that is not published.']] as [$slug, $title, $section, $body]) {
            bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => 'The ' . strtolower($title) . ' Page', 'date' => '2026-01-03', 'body' => $body], $section, $slug . '.md', $owner);
        }
        $pdo->exec('UPDATE `' . $prefix . "posts` SET created_at = '2026-01-03 09:00:00', updated_at = '2026-01-03 10:00:00' WHERE post_type = 'page'");

        // Trash: a Stream Post and a Page.
        $trash = $pdo->prepare('INSERT INTO `' . $prefix . "trash` (post_id, title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at) VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, '{}', 'database', ?, ?, ?, '2026-01-09 12:00:00')");
        $trash->execute(['A trashed post', 'trashed-post', 'published', 'trashed-post.md', '20260109-120000-published-trashed-post.md', 'content/trash/20260109-120000-published-trashed-post.md', 'stream', 'Trashed body.', hash('sha256', 'Trashed body.'), $owner, $owner]);
        $trash->execute(['A trashed Page', 'trashed-page', 'draft', 'trashed-page.md', '20260109-120000-page-draft-trashed-page.md', 'content/pages/trash/20260109-120000-page-draft-trashed-page.md', 'page', 'Trashed Page body.', hash('sha256', 'Trashed Page body.'), $owner, $owner]);

        // Revisions of a post: one stored, one whose content is missing.
        $revision = $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, ?, ?, 'published', ?, ?, ?, ?, 'database', ?, ?, ?)");
        $revision->execute([$posts['first-light'], 'first-light', 'First light', 'first-light.md', 'content/revisions/first-light-1.md', "Earlier morning notes.\n\n- one", '{}', hash('sha256', 'a'), $owner, '2026-01-08 08:00:00']);
        $revision->execute([$posts['first-light'], 'first-light', 'First light', 'first-light.md', 'content/revisions/first-light-2.md', null, null, null, $owner, '2026-01-08 08:30:00']);

        // Comments in each state, with a reply.
        $comment = $pdo->prepare('INSERT INTO `' . $prefix . 'comments` (post_slug, post_id, user_id, parent_id, body, status, created_at, updated_at, approved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $comments = [];
        foreach ([['approved', 'harbor-walk', 'robin', null, 'What a calm evening.', 'approved', '2026-01-10 12:00:00'],
            ['reply', 'harbor-walk', 'owner', 'approved', 'It was. Thank you.', 'approved', '2026-01-10 13:00:00'],
            ['pending', 'first-light', 'robin', null, 'A comment waiting for review.', 'pending', '2026-01-11 12:00:00'],
            ['spam', 'first-light', 'quinn', null, 'Buy things at an example shop.', 'spam', '2026-01-11 13:00:00'],
            ['trash', 'harbor-walk', 'robin', null, 'A comment in the trash.', 'trash', '2026-01-11 14:00:00']] as [$key, $slug, $author, $parent, $body, $status, $date]) {
            $comment->execute([$slug, $posts[$slug], $author === 'owner' ? $owner : $users[$author], $parent ? $comments[$parent] : null, $body, $status, $date, $date, $status === 'approved' ? $date : null]);
            $comments[$key] = (int)$pdo->lastInsertId();
        }
        $like = $pdo->prepare('INSERT INTO `' . $prefix . "stream_likes` (post_id, post_slug, visitor_hash, created_at) VALUES (?, ?, ?, '2026-01-10 15:00:00')");
        foreach (['a', 'b', 'c'] as $visitor) {
            $like->execute([$posts['harbor-walk'], 'harbor-walk', hash('sha256', $visitor)]);
        }

        // Registration invitations: active, revoked, expired.
        $invite = $pdo->prepare('INSERT INTO `' . $prefix . 'registration_invites` (code_hash, code_hint, label, max_uses, used_count, expires_at, status, created_by, last_used_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ([['TOUR', 'Friends and family', 5, 1, '2030-01-01 00:00:00', 'active', '2026-01-05 10:00:00'], ['OLDX', 'Old campaign', 1, 0, null, 'revoked', null],
            ['PAST', 'Expired invitation', 3, 0, '2026-01-02 00:00:00', 'active', null]] as [$hint, $label, $max, $used, $expires, $status, $lastUsed]) {
            $invite->execute([hash('sha256', 'invite-' . $hint), $hint, $label, $max, $used, $expires, $status, $owner, $lastUsed, '2026-01-01 10:00:00', '2026-01-01 10:00:00']);
        }

        // Remote posting tokens: active and revoked.
        $token = $pdo->prepare('INSERT INTO `' . $prefix . 'api_tokens` (token_name, token_prefix, token_hint, token_hash, scopes_json, status, created_by, created_at, updated_at, last_used_at, expires_at, revoked_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $token->execute(['Phone shortcut', 'bmsrt_tour', 'a1b2', hash('sha256', 'token-a'), json_encode(['posts:write', 'media:write']), 'active', $owner, '2026-01-02 10:00:00', '2026-01-02 10:00:00', '2026-01-10 10:00:00', '2030-01-01 00:00:00', null]);
        $token->execute(['Old laptop', 'bmsrt_old', 'c3d4', hash('sha256', 'token-b'), json_encode(['posts:write']), 'revoked', $owner, '2026-01-01 10:00:00', '2026-01-03 10:00:00', null, null, '2026-01-03 10:00:00']);

        // Scheduled task runs, analytics, upgrade history, sign-in history.
        $run = $pdo->prepare('INSERT INTO `' . $prefix . 'scheduled_task_runs` (source, status, scheduled_posts_published, details, started_at, completed_at) VALUES (?, ?, ?, ?, ?, ?)');
        $run->execute(['cron', 'success', 1, 'Published 1 scheduled post.', '2026-01-10 09:00:00', '2026-01-10 09:00:01']);
        $run->execute(['admin', 'failed', 0, 'A synthetic failure for the tour.', '2026-01-11 09:00:00', '2026-01-11 09:00:02']);
        $analytics = $pdo->prepare('INSERT INTO `' . $prefix . 'analytics_daily` (report_date, page_path, content_type, content_slug, referrer_domain, device_category, browser_family, utm_source, utm_medium, utm_campaign, page_views, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
        // Analytics reports end on the site's day. The same views every day,
        // from 29 days before it to the day after it, make every report of
        // the tour the same on any date, and on the next day too, should the
        // tour pass midnight; the tour shows the page's dates on the day of
        // its fixed clock.
        for ($day = -29; $day <= 1; $day++) {
            $date = date('Y-m-d', strtotime(sprintf('%+d days', $day)));
            $analytics->execute([$date, '/stream/harbor-walk/', 'stream', 'harbor-walk', 'example.com', 'desktop', 'Chrome', 'newsletter', '', '', 5]);
            $analytics->execute([$date, '/stream/harbor-walk/', 'stream', 'harbor-walk', '', 'mobile', 'Chrome', '', '', '', 4]);
            $analytics->execute([$date, '/', 'home', '', '', 'desktop', 'Firefox', '', '', '', 3]);
        }
        $history = $pdo->prepare('INSERT INTO `' . $prefix . 'upgrade_history` (from_version, to_version, status, notes, ran_at) VALUES (?, ?, ?, ?, ?)');
        $history->execute(['0.8.6', '0.8.7', 'completed', 'Synthetic upgrade record.', '2026-01-01 08:00:00']);
        $history->execute(['0.8.5', '0.8.6', 'failed', 'Synthetic failed upgrade record.', '2025-12-01 08:00:00']);
        // A last scheduled run in the future: Admin page views, which run due
        // tasks at most every 30 seconds, then never run them, so every screen
        // shows the same last run.
        foreach (['scheduled_tasks_last_run_at' => (string)gmmktime(9, 0, 0, 1, 1, 2030), 'scheduled_tasks_last_source' => 'cron',
            'scheduled_tasks_last_status' => 'completed', 'scheduled_tasks_last_message' => 'Scheduled tasks completed.'] as $key => $value) {
            $setting->execute([$key, $value]);
        }
        if ($configuration === 'mail') {
            $mail = $pdo->prepare('INSERT INTO `' . $prefix . 'mail_test_deliveries` (transport, body_format, recipient_to, subject, status, error_message, sent_at, triggered_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $mail->execute(['smtp', 'text', 'owner@example.test', 'Bonumark Stream test email', 'sent', '', '2026-01-10 10:00:00', $owner, '2026-01-10 10:00:00']);
            $mail->execute(['smtp', 'html', 'owner@example.test', 'Bonumark Stream test email', 'failed', 'Synthetic connection refused.', null, $owner, '2026-01-11 10:00:00']);
        }

        if ($configuration === 'activitypub') {
            foreach (['activitypub_enabled' => '1', 'activitypub_follow_policy' => 'manual'] as $key => $value) {
                $setting->execute([$key, $value]);
            }
            bms_activitypub_create_signing_key();
            $pdo->exec('UPDATE `' . $prefix . "activitypub_keys` SET created_at = '2026-01-05 09:00:00'");
            $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, ?, 'fixture', ?, '{}', '2026-01-05 10:00:00', '2030-01-01 00:00:00', '2026-01-05 10:00:00', '2026-01-05 10:00:00')");
            $actors = [];
            foreach (['ann' => 'alpha.fixture.test', 'ben' => 'alpha.fixture.test', 'cy' => 'charlie.fixture.test', 'dee' => 'delta.fixture.test'] as $name => $host) {
                $uri = 'https://' . $host . '/users/' . $name;
                $actor->execute([$uri, $name, ucfirst($name) . ' Remote', $uri . '/inbox', 'https://' . $host . '/inbox', $uri . '#main-key', $uri]);
                $actors[$name] = ['id' => (int)$pdo->lastInsertId(), 'uri' => $uri];
            }
            $follower = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, 0, ?, '2026-01-06 10:00:00', '2026-01-06 10:00:00', '2026-01-06 10:00:00')");
            foreach (['ann' => 'accepted', 'ben' => 'accepted', 'cy' => 'pending', 'dee' => 'rejected'] as $name => $state) {
                $follower->execute([$actors[$name]['id'], $actors[$name]['uri'], $actors[$name]['uri'] . '#follow', $state]);
            }
            $following = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_following` (remote_actor_id, actor_uri, follow_activity_uri, state, state_changed_at, created_at, updated_at) VALUES (?, ?, ?, ?, '2026-01-07 10:00:00', '2026-01-07 10:00:00', '2026-01-07 10:00:00')");
            foreach (['ann' => 'accepted', 'dee' => 'pending'] as $name => $state) {
                $following->execute([$actors[$name]['id'], $actors[$name]['uri'], $actors[$name]['uri'] . '#follow-back', $state]);
            }
            $reply = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_replies` (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, remote_published_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 0, 0, ?, 1, ?, ?, ?, ?, ?, ?, 'active', '2026-01-10 14:00:00', '2026-01-10 14:00:00', '2026-01-10 14:00:00')");
            $object = bms_site_url('stream/harbor-walk/');
            foreach ([['ann', 'pending', 'A reply from the fediverse.'], ['ben', 'approved', 'An approved remote reply.']] as $n => [$name, $state, $text]) {
                $uri = $actors[$name]['uri'] . '/statuses/' . ($n + 1);
                $reply->execute([$actors[$name]['id'], $actors[$name]['uri'], $uri, $uri . '/activity', $uri . '/activity', $posts['harbor-walk'], $object, $object, '<p>' . $text . '</p>', $text, hash('sha256', $text), $state]);
            }
            $delivery = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_deliveries` (delivery_type, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, status, attempt_count, available_at, last_attempt_at, delivered_at, http_status, last_error, created_at, updated_at) VALUES ('publication', ?, ?, '{}', ?, ?, '[]', ?, ?, '2026-01-10 10:00:00', ?, ?, ?, ?, '2026-01-10 10:00:00', '2026-01-10 10:05:00')");
            foreach ([['delivered', 1, 202, ''], ['retry', 2, 500, 'Synthetic server error.'], ['dead', 8, 410, 'Synthetic gone.'], ['pending', 0, 0, '']] as $n => [$status, $attempts, $http, $error]) {
                $delivery->execute([$object, $object . '#create-' . $n, 'tour-' . $n, 'https://alpha.fixture.test/inbox', $status, $attempts, $attempts > 0 ? '2026-01-10 10:05:00' : null, $status === 'delivered' ? '2026-01-10 10:05:00' : null, $http ?: null, $error]);
            }
            $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_blocks` (block_type, block_value, reason, created_at, updated_at) VALUES ('domain', 'blocked.fixture.test', 'Synthetic block', '2026-01-05 10:00:00', '2026-01-05 10:00:00')")->execute();
        }
        bts_out(['owner' => $owner, 'posts' => $posts, 'media' => $mediaIds, 'comments' => $comments, 'users' => $users, 'place' => $placeId]);
        PHP, ['configuration' => $configuration]);
}

/** The records a seeded site holds, for the tour's addresses. */
function bat_records(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        $ids = static fn(string $sql): array => array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
        bts_out([
            'owner' => (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn(),
            'commenter' => (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'robin'")->fetchColumn(),
            'media' => (int)$pdo->query('SELECT id FROM `' . $prefix . "media` WHERE filename = 'tour-harbor.png'")->fetchColumn(),
            'mediaWarning' => (int)$pdo->query('SELECT id FROM `' . $prefix . "media` WHERE filename = 'tour-desert.png'")->fetchColumn(),
            'mediaTrashed' => (int)$pdo->query('SELECT id FROM `' . $prefix . "media` WHERE filename = 'tour-trashed.png'")->fetchColumn(),
            'place' => (int)$pdo->query('SELECT MIN(id) FROM `' . $prefix . 'places`')->fetchColumn(),
            'revisions' => $ids('SELECT id FROM `' . $prefix . "revisions` WHERE slug = 'first-light' ORDER BY id"),
        ]);
        PHP);
}

/**
 * The files the tour uploads, written to $directory: a newer release package
 * (the upgrade review), an older one (refused), and a Markdown file (the
 * import preview).
 */
function bat_packages(string $directory): array
{
    @mkdir($directory, 0700, true);
    $package = static function (string $version, array $extra, string $file) use ($directory): string {
        $entries = ['_bonumark_stream/VERSION' => $version . "\n", 'VERSION' => $version . "\n",
            '_bonumark_stream/PACKAGE.json' => json_encode(['name' => 'bonumark-stream', 'version' => $version, 'release_name' => 'Synthetic tour package']),
            'admin/index.php' => "<?php // Synthetic, never installed.\n"] + $extra;
        $manifest = [];
        foreach ($entries as $path => $bytes) {
            $manifest[] = ['path' => $path, 'sha256' => hash('sha256', $bytes)];
        }
        $entries['_bonumark_stream/RELEASE-MANIFEST.json'] = json_encode(['name' => 'bonumark-stream', 'version' => $version, 'files' => $manifest]);
        $path = $directory . '/' . $file;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
            $zip->setMtimeName($name, 1767225600);
        }
        $zip->close();
        return $path;
    };
    $import = $directory . '/tour-import.md';
    file_put_contents($import, "---\ntitle: An imported note\ndate: 2026-01-05\nslug: imported-note\n---\n\nA note brought in by the import preview.\n");
    // A WordPress export: a private post with a password, which imports as a
    // draft and says so.
    $importWordPress = $directory . '/tour-import-wordpress.xml';
    file_put_contents($importWordPress, "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>\n<rss version=\"2.0\" xmlns:excerpt=\"http://wordpress.org/export/1.2/excerpt/\" xmlns:content=\"http://purl.org/rss/1.0/modules/content/\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" xmlns:wp=\"http://wordpress.org/export/1.2/\">\n<channel>\n<title>A WordPress blog</title>\n<wp:wxr_version>1.2</wp:wxr_version>\n"
        . "<item>\n<title>A private WordPress post</title>\n<link>https://example.com/private-post/</link>\n<dc:creator><![CDATA[owner]]></dc:creator>\n<content:encoded><![CDATA[<p>Only for friends.</p>]]></content:encoded>\n<excerpt:encoded><![CDATA[]]></excerpt:encoded>\n"
        . "<wp:post_id>7</wp:post_id>\n<wp:post_date><![CDATA[2025-12-01 09:00:00]]></wp:post_date>\n<wp:post_date_gmt><![CDATA[2025-12-01 16:00:00]]></wp:post_date_gmt>\n<wp:post_name><![CDATA[private-post]]></wp:post_name>\n<wp:status><![CDATA[private]]></wp:status>\n<wp:post_type><![CDATA[post]]></wp:post_type>\n<wp:post_password><![CDATA[friends]]></wp:post_password>\n</item>\n"
        . "</channel>\n</rss>\n");
    return [
        'newer' => $package('99.0.0', ['_bonumark_stream/migrations/9999_tour_fixture.php' => "<?php return [];\n"], 'tour-newer.zip'),
        'older' => $package('0.4.0', [], 'tour-older.zip'),
        'import' => $import,
        'importWordPress' => $importWordPress,
    ];
}

/** The configurations the tour visits, in order. */
function bat_configurations(): array
{
    return ['admin', 'activitypub', 'mail', 'recovery', 'installer', 'installer-error'];
}

/**
 * Run the Chrome tour (scripts/admin-tour-browser.cjs) of one configuration
 * against a running site and return what it recorded, or null. A tour that
 * runs longer than 30 minutes is stopped and counts as failed.
 */
function bat_tour(string $configuration, string $site, string $report, array $arguments): ?array
{
    @mkdir($report, 0700, true);
    $log = $report . '/browser-' . $configuration . '.log';
    @unlink($report . '/results-' . $configuration . '.json');
    $status = bts_command(['node', dirname(__DIR__) . '/admin-tour-browser.cjs', $configuration, bts_site($site)['base'], $report, json_encode($arguments, JSON_UNESCAPED_SLASHES)], $log, 1800)['status'];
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
function bat_tour_all(string $source, string $report, array $modes, array $places = []): array
{
    $packages = bat_packages($report . '/packages');
    $results = [];
    foreach (bat_configurations() as $configuration) {
        $id = (string)($places[$configuration]['id'] ?? '');
        $address = (string)($places[$configuration]['address'] ?? '');
        $arguments = ['modes' => $modes, 'password' => BTS_OWNER_PASSWORD, 'packages' => $packages];
        if ($configuration === 'installer' || $configuration === 'installer-error') {
            $site = bat_site('installer', $source, $id, $address);
            $root = bts_site($site)['root'];
            if ($configuration === 'installer-error') {
                // The installer's error page: it cannot write its setup key.
                mkdir($root . '/_bonumark_stream/setup-key.php', 0700);
            } else {
                $cookies = [];
                bts_request($site, '/install.php', $cookies);
                $keyFile = (string)@file_get_contents($root . '/_bonumark_stream/setup-key.php');
                $arguments['key'] = preg_match('/^ \* Setup key: ([A-Za-z0-9-]+)\s*$/m', $keyFile, $match) === 1 ? $match[1] : '';
                $arguments['db'] = ['host' => (string)getenv('BMS_DB_HOST') . ((string)getenv('BMS_DB_PORT') !== '' ? ':' . getenv('BMS_DB_PORT') : ''), 'name' => (string)getenv('BMS_DB_NAME'),
                    'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'prefix' => bts_site($site)['prefix']];
            }
        } else {
            $site = bat_site($configuration === 'recovery' ? 'admin' : $configuration, $source, $id, $address);
            $arguments['records'] = bat_records($site);
            if ($configuration === 'recovery') {
                // An upgrade that stopped part way: the recovery warning, and
                // a package that is not the one that started it.
                file_put_contents(bts_site($site)['root'] . '/_bonumark_stream/data/upgrade-recovery.json', json_encode(['status' => 'recovery_required',
                    'phase' => 'database_migration', 'from_version' => '0.8.3', 'to_version' => '99.0.0', 'backup_path' => '/private/synthetic/tour-backup', 'started_at' => '2026-01-02T10:00:00Z']));
            }
        }
        $results[$configuration] = bat_tour($configuration, $site, $report, $arguments);
        bts_site_stop($site);
    }
    return $results;
}
