<?php
/**
 * Script loading: HTTP regression test (Work 59B).
 *
 * Each page loads the scripts its behavior needs, in an order that works,
 * and no others. A disposable install with ActivityPub on holds a Stream
 * Post, a draft, a Page, a media item, a revision, a Local Place, a Commenter
 * and a Following conversation. The owner and a visitor open public pages,
 * and the owner every Admin screen, and the test reads the scripts each one
 * loads:
 *
 * - Every public page that loads assets/stream.js loads assets/shared.js
 *   before it.
 * - The Local Places picker, assets/local-places.js, loads after
 *   assets/shared.js on every page that shows a picker or a composer mount
 *   (Home, a Following conversation, the Stream Post editor), and on no
 *   other page. scripts/stream-endpoint-test.js checks the picker itself.
 *
 * BMS_SCRIPT_LOADING_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_SCRIPT_LOADING_TEST_SOURCE') ?: dirname(__DIR__);

/** The scripts $html loads, in order, as assets/… paths. */
function loading_scripts(string $html): array
{
    preg_match_all('/<script\b[^>]*\bsrc="([^"]+)"/i', $html, $matches);
    return array_map(static fn(string $src): string => (string)preg_replace('#^.*?/(assets/[^/]+\.js)$#', '$1', (string)parse_url(html_entity_decode($src), PHP_URL_PATH)), $matches[1]);
}

/** Whether $first is loaded before $second in $scripts (both loaded). */
function loading_before(array $scripts, string $first, string $second): bool
{
    $a = array_search($first, $scripts, true);
    $b = array_search($second, $scripts, true);
    return $a !== false && $b !== false && $a < $b;
}

/** Whether the page shows a Local Places picker or a composer mount. */
function loading_has_picker(string $html): bool
{
    return preg_match('/\sdata-local-places(?:\s|=|>)/', $html) === 1 || str_contains($html, 'data-stream-composer-mount');
}

bts_section('Scripts each page loads', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['activitypub_enabled' => '1']]);
    $ids = bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, '', ?, '{}', ?, ?, ?, NULL, '2026-01-05', NULL, 'x', UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?)");
        $post->execute([$owner, 'Loading post', 'loading-post', 'published', 'stream', "\nA published post.\n", 'Stream', 'stream', 'content/published/loading-post.md', gmdate('Y-m-d H:i:s')]);
        $postId = (int)$pdo->lastInsertId();
        $post->execute([$owner, 'Loading draft', 'loading-draft', 'draft', 'stream', "\nA draft.\n", 'Stream', 'stream', 'content/drafts/loading-draft.md', null]);
        $post->execute([$owner, 'Loading page', 'loading-page', 'published', 'page', "\nA Page.\n", 'Page', 'page', 'content/pages/published/loading-page.md', gmdate('Y-m-d H:i:s')]);
        bms_stream_sort_keys_refresh_all();
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('loadingreader', 'Loading Reader', 'loadingreader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash('Loading-Reader-Pass-59!', PASSWORD_DEFAULT)]);
        $reader = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'loading-post', 'Loading post', 'published', 'loading-post.md', 'content/revisions/loading-post/1.md', ?, '{}', 'database', 'x', ?, UTC_TIMESTAMP())")
            ->execute([$postId, "\nAn earlier version.\n", $owner]);
        $revision = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES ('Loading Cafe', 'cafe', 'Downtown', 'Phoenix', 'Arizona', 'US', 33.4484, -112.0740, 'area', NOW(), NOW())")->execute();
        $place = (int)$pdo->lastInsertId();

        // A followed account and one of its posts: a Following conversation.
        $uri = 'https://alpha.fixture.test/users/ann';
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', 'ann', 'Ann Remote', ?, ?, ?, 'fixture', ?, '{}', UTC_TIMESTAMP(), '2099-01-01 00:00:00', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$uri, $uri . '/inbox', 'https://alpha.fixture.test/inbox', $uri . '#main-key', $uri]);
        $actor = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_following` (remote_actor_id, actor_uri, follow_activity_uri, state, state_changed_at, created_at, updated_at) VALUES (?, ?, ?, 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$actor, $uri, $uri . '#follow-back']);
        $note = $uri . '/statuses/1';
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_objects` (remote_actor_id, actor_uri, object_uri, object_type, content_html, content_text, content_hash, metadata_json, lifecycle_state, remote_published_at, fetched_at, expires_at, created_at, updated_at) VALUES (?, ?, ?, 'Note', '<p>A remote note.</p>', 'A remote note.', ?, '{}', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$actor, $uri, $note, hash('sha256', 'A remote note.')]);
        bts_out(['reader' => $reader, 'revision' => $revision, 'place' => $place, 'note' => $note]);
        PHP);
    $owner = bts_login($site);

    // A real media item, uploaded through Admin → Media.
    $image = imagecreatetruecolor(8, 8);
    ob_start();
    imagepng($image);
    $png = (string)ob_get_clean();
    $form = bts_request($site, '/admin/media-upload.php', $owner);
    $uploaded = bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => bts_token($form['body']), 'alt_text' => 'Loading image'], ['files' => ['media_file' => ['loading.png', 'image/png', $png]]]);
    preg_match('/id=(\d+)/', $uploaded['location'], $mediaId);

    // Public pages, for the owner and for a visitor.
    $visitor = [];
    $public = [
        'Home (owner)' => ['/', $owner, true],
        'Home (visitor)' => ['/', $visitor, true],
        'A Stream Post (owner)' => ['/stream/loading-post/', $owner, false],
        'A Stream Post (visitor)' => ['/stream/loading-post/', $visitor, false],
        'A Page (owner)' => ['/pages/loading-page/', $owner, false],
        'The Stream archive (visitor)' => ['/stream/', $visitor, false],
        'Search (visitor)' => ['/search.php?q=loading', $visitor, false],
        'The account page (visitor)' => ['/account.php', $visitor, false],
        'Following (owner)' => ['/following/', $owner, false],
        'A Following conversation (owner)' => ['/following/conversation/?object=' . rawurlencode((string)$ids['note']), $owner, true],
    ];
    $sharedFirst = [];
    $pickerWrong = [];
    $pickerOrder = [];
    foreach ($public as $label => [$path, $cookies, $expectPicker]) {
        $response = bts_request($site, $path, $cookies);
        if (!bts_check($response['status'] === 200, $label . ' opens (HTTP ' . $response['status'] . ')')) {
            continue;
        }
        $scripts = loading_scripts($response['body']);
        $hasPicker = loading_has_picker($response['body']);
        bts_check($hasPicker === $expectPicker, $label . ($expectPicker ? ' shows a' : ' shows no') . ' Local Places picker or composer mount');
        if (in_array('assets/stream.js', $scripts, true) && !loading_before($scripts, 'assets/shared.js', 'assets/stream.js')) {
            $sharedFirst[] = $label . ' (' . implode(', ', $scripts) . ')';
        }
        if (in_array('assets/local-places.js', $scripts, true) !== $hasPicker) {
            $pickerWrong[] = $label . ' (' . implode(', ', $scripts) . ')';
        } elseif ($hasPicker && !loading_before($scripts, 'assets/shared.js', 'assets/local-places.js')) {
            $pickerOrder[] = $label;
        }
    }
    bts_check($sharedFirst === [], 'Every public page that loads assets/stream.js loads assets/shared.js before it' . ($sharedFirst === [] ? '' : ': not ' . implode('; ', $sharedFirst)));
    bts_check($pickerWrong === [], 'Public pages load assets/local-places.js when they show a Local Places picker or a composer mount, and only then' . ($pickerWrong === [] ? '' : ': not ' . implode('; ', $pickerWrong)));
    bts_check($pickerOrder === [], 'Public pages load assets/local-places.js after assets/shared.js' . ($pickerOrder === [] ? '' : ': not ' . implode('; ', $pickerOrder)));

    // Every Admin screen.
    $parameters = [
        'edit.php' => '?type=published&file=loading-post.md',
        'page-edit.php' => '?type=published&file=loading-page.md',
        'quick-edit.php' => '?type=published&file=loading-post.md',
        'media-edit.php' => '?id=' . (int)($mediaId[1] ?? 0),
        'user-edit.php' => '?id=' . (int)$ids['reader'],
        'compare-revision.php' => '?id=' . (int)$ids['revision'],
        'revisions.php' => '?slug=loading-post',
        'place-edit.php' => '?id=' . (int)$ids['place'],
        'theme-details.php' => '?slug=default',
    ];
    $actions = ['delete.php', 'delete-permanent.php', 'page-delete.php', 'page-delete-permanent.php', 'page-publish.php', 'page-unpublish.php', 'page-restore.php', 'publish.php', 'unpublish.php', 'restore.php', 'restore-revision.php', 'pin.php', 'place-delete.php', 'stream-trash.php', 'theme-delete.php', 'send-to-followers.php', 'logout.php'];
    $files = array_map('basename', glob(bts_site($site)['root'] . '/admin/*.php') ?: []);
    $files = array_values(array_filter($files, static fn(string $file): bool => !str_starts_with($file, '_') && !in_array($file, $actions, true)));
    sort($files);
    $screens = [];
    foreach ($files as $file) {
        $response = bts_request($site, '/admin/' . $file . ($parameters[$file] ?? ''), $owner);
        if ($response['status'] !== 200 || !str_contains(strtolower(bts_header($response, 'Content-Type')), 'text/html') || !str_contains($response['body'], '<body')) {
            continue;
        }
        $screens[$file] = ['scripts' => loading_scripts($response['body']), 'picker' => loading_has_picker($response['body'])];
    }
    $missing = array_values(array_diff(array_merge(array_keys($parameters), ['index.php', 'content.php', 'media.php', 'places.php', 'export.php', 'import.php']), array_keys($screens)));
    bts_check(count($screens) >= 45 && $missing === [], 'The owner opens every Admin screen (' . count($screens) . ' screens' . ($missing === [] ? '' : '; not rendered: ' . implode(', ', $missing)) . ')');
    $pickerScreens = array_keys(array_filter($screens, static fn(array $screen): bool => $screen['picker']));
    bts_check($pickerScreens === ['edit.php'], 'The Stream Post editor is the Admin screen with a Local Places picker (' . implode(', ', $pickerScreens) . ')');
    $wrong = [];
    foreach ($screens as $file => $screen) {
        $loads = in_array('assets/local-places.js', $screen['scripts'], true);
        if ($loads !== $screen['picker'] || ($loads && !loading_before($screen['scripts'], 'assets/shared.js', 'assets/local-places.js'))) {
            $wrong[] = $file . ' (' . implode(', ', $screen['scripts']) . ')';
        }
    }
    bts_check($wrong === [], 'Admin screens with a Local Places picker load assets/local-places.js after assets/shared.js, and no other Admin screen loads it' . ($wrong === [] ? '' : ': not ' . implode('; ', $wrong)));
    bts_site_stop($site);
});

bts_finish('Script loading test');
