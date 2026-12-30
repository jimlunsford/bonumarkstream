<?php
/**
 * Script loading and script interactions: regression test (Work 59B).
 *
 * Each page loads the scripts its behavior needs, in an order that works,
 * and no others. A disposable install with ActivityPub on holds a Stream
 * Post, a draft, a Page, a media item, a revision, a Local Place, a Commenter
 * and a Following conversation. The owner and a visitor open public pages,
 * and the owner every Admin screen, and the test reads the scripts each one
 * loads:
 *
 * - Every public page that loads assets/stream.js loads assets/shared.js
 *   before it, and names the owner's tools, assets/stream-owner.js, at its
 *   versioned address on the element that loads assets/stream.js (Work
 *   65G).
 * - No public page loads composer or editor code with the page (Work 65G):
 *   not the owner's tools, assets/stream-owner.js, which assets/stream.js
 *   loads only on a page that shows them, not the Local Places picker,
 *   assets/local-places.js, which the composer loads when it opens, and not
 *   the editor's script. The Profile editor's script,
 *   assets/profile-editor.js, loads on the Account page's Profile editor and
 *   on no other page. Home and a Following conversation show a composer or a
 *   composer mount. assets/shared.js and assets/stream.js, which every public
 *   page loads, declare none of the functions of the composer, Quick edit,
 *   Move to trash, the Profile editor or the Local Places picker.
 *   scripts/stream-endpoint-test.js checks the picker itself and the
 *   addresses these scripts load from.
 * - In the Admin, the Local Places picker, assets/local-places.js, loads
 *   after assets/shared.js on the Stream Post editor, which shows a picker,
 *   and on no other screen.
 * - The editor's script, assets/editor.js, loads on the Admin screens that
 *   show an editor and on no other; every Admin screen loads assets/admin.js,
 *   after assets/shared.js, whose helpers the Admin scripts use, and no
 *   screen loads a script twice.
 * - The Admin's Local Places script, assets/admin-places.js, loads on Local
 *   Places and the place editor, which it serves, and on no other screen.
 * - The script that runs exports and imports in steps,
 *   assets/admin-steps.js, loads on Export and Import, after assets/admin.js,
 *   and on no other screen; no other script holds its code.
 *
 * Then, in Chrome under the Admin's Content Security Policy
 * (scripts/script-loading-browser-test.cjs):
 *
 * - The Copy buttons copy their field and say Copied: Media's details
 *   window, the media editor, and the address in both editors.
 * - Every Add Media button in both editors opens the media picker with
 *   focus on its selected tab, Upload Files, or Media Library when it was
 *   chosen last (Work 59C, L44), and Escape, or its Close button, closes it
 *   and gives focus back to the button.
 * - Restore on the revision screens asks first, and declining keeps the
 *   screen.
 * - An Admin screen's heartbeat asks the scheduled-post runner with a CSRF
 *   token it accepts, and the Stream Post editor's gallery count line counts
 *   an added photo and refuses the same photo again.
 * - At the saved place's location: Local Places' Find nearby lists it, the
 *   place editor previews a typed name and finds it near the coordinates,
 *   and the Stream Post editor's Local Places picker selects it.
 * - Media: a card is marked selected while its checkbox, or Select all
 *   shown, is checked; a media item's details open in a modal dialog that
 *   Escape closes.
 * - The Page editors: the Page URL card is shown by default, and its
 *   permalink preview and final URL follow the slug, or a new Page's title,
 *   with the live URL warning on a published Page.
 * - The gallery's photo picker refuses a non-image upload and adds an
 *   uploaded photo.
 * - An upload in progress (Work 66D): while the server holds it, both upload
 *   buttons are disabled and the other button, pressed during it, sends
 *   nothing; the file is stored once, and inserted only if its upload
 *   started with Upload and Insert.
 * - Local Places: every Admin screen links assets/admin-places.css, which
 *   styles the Stream Post editor's picker and its add-place dialog; the
 *   directory's search and category filter (over HTTP), its records and
 *   search form at 1440 and 390 pixels, and the message when the device
 *   refuses location, after which Find nearby can be pressed again there
 *   and in the Stream Post editor's picker (Work 66D); the place editor's
 *   preview before a name is typed,
 *   with one and cleared, and its layout; Delete Place, which asks for the
 *   exact name (over HTTP) while posts keep their location text; and the
 *   add-place dialog, which asks only for a name and a public label.
 * - Update Post at 390 by 844 pixels, with a newer Markdown Folders file
 *   waiting at the Stream Post's place (Work 65C): the editor names where
 *   the file went, a path too long for one line there, and its notices stay
 *   inside the page.
 *
 * Then, on a public-tour site (scripts/fixtures/public-tour.php), in Chrome
 * (the same script, public suite):
 *
 * - A signed-out visitor's Home, a Stream Post and a Page load assets/shared.js
 *   and assets/stream.js and no other script: no composer or editor code
 *   (Work 65G). The check names each script and its size.
 * - The owner's Home loads the owner's tools, assets/stream-owner.js, and
 *   not the Local Places picker, assets/local-places.js, which loads when the
 *   composer opens: when focus first lands in it, or on a first press of Add
 *   location, which then opens the picker.
 * - Home: Load More, then Quick edit and Move to trash on a card it added,
 *   and on a first-page card, where Escape, Cancel and Save give focus back
 *   to the card's post actions toggle; a click inside an open post actions
 *   menu stays on the page.
 * - Load More on a site with posts five to a page (Work 93): every post
 *   comes once, also when posts were removed or published after the page was
 *   opened, for a page that still asks by number, with pinned posts beside
 *   the feed, in a search, and among many posts of one second whose last
 *   shown one was deleted. An answer that isn't the site's leaves the button,
 *   and the next press goes on.
 * - The Profile editor's links, Featured work and photos editors: Add,
 *   Remove, limits, blank starter rows, type-dependent fields, reordering,
 *   where focus goes after a photo moves (Work 66D), and the order the
 *   Profile saves. With no Featured work Save Profile saves, for the owner
 *   and for a commenter; an External link's title is asked for only while its
 *   row holds something, also once Back has put its text there (Work 77C).
 * - The Profile's photos in their gallery grid, and the photo viewer on them
 *   and on a post's gallery: what it shows, the arrow keys, Previous, Escape
 *   and Close, focus, its boxes, the open class and overflow of the body and
 *   the root element, the mouse wheel, which does not scroll the page while
 *   the viewer is open, and a second load of assets/stream.js.
 * - Home's composer: its photo input, five photos refused, blob: previews
 *   that load and are revoked when replaced, reordering, the image sources
 *   the Content Security Policy allows, and the post it publishes.
 *
 * BMS_SCRIPT_LOADING_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. The browser part needs
 * Chrome and the playwright-core module (NODE_PATH). Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/public-tour.php';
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

/** The stylesheets $html links, in order, as assets/… paths. */
function loading_styles(string $html): array
{
    preg_match_all('/<link\b[^>]*\brel="stylesheet"[^>]*\bhref="([^"]+)"/i', $html, $matches);
    return array_map(static fn(string $href): string => (string)preg_replace('#^.*?/(assets/[^/]+\.css)$#', '$1', (string)parse_url(html_entity_decode($href), PHP_URL_PATH)), $matches[1]);
}

/** The places Local Places lists in $html, in order, by name. */
function loading_place_names(string $html): array
{
    preg_match_all('#<article class="places-record(?:\s[^"]*)?"[^>]*>.*?<h2><a [^>]*>([^<]*)</a>#s', $html, $matches);
    return array_map(static fn(string $name): string => html_entity_decode($name, ENT_QUOTES, 'UTF-8'), $matches[1]);
}

/** The place editor's preview as the server renders it. */
function loading_place_preview(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $find = static function (string $attribute) use ($xpath): ?DOMElement {
        $node = $xpath->query('//*[@' . $attribute . ']')->item(0);
        return $node instanceof DOMElement ? $node : null;
    };
    $classes = static fn(?DOMElement $node): array => $node === null ? [] : (preg_split('/\s+/', trim($node->getAttribute('class'))) ?: []);
    $container = $find('data-place-preview-container');
    $marker = $find('data-place-preview-marker');
    $primary = $find('data-place-preview-primary');
    return [
        'text' => $primary === null ? '' : trim($primary->textContent),
        'placeholder' => in_array('is-placeholder', $classes($primary), true),
        'empty' => in_array('is-empty', $classes($container), true),
        'marker_hidden' => $marker !== null && $marker->hasAttribute('hidden'),
    ];
}

/** The location a public post shows: its primary and secondary text. */
function loading_post_location(string $html): string
{
    if (preg_match('#<div class="stream-card-location"[^>]*>.*?<span class="stream-card-location-copy"><strong>(.*?)</strong>(?:<span>(.*?)</span>)?</span>#s', $html, $match) !== 1) {
        return '';
    }
    return trim(html_entity_decode($match[1] . (($match[2] ?? '') !== '' ? ' · ' . $match[2] : ''), ENT_QUOTES, 'UTF-8'));
}

/** Whether boxes sit side by side, left to right, on one row. */
function loading_side_by_side(array $boxes): bool
{
    for ($index = 1; $index < count($boxes); $index++) {
        if ($boxes[$index]['left'] < $boxes[$index - 1]['right'] || $boxes[$index]['top'] >= $boxes[0]['bottom'] || $boxes[$index]['bottom'] <= $boxes[0]['top']) {
            return false;
        }
    }
    return count($boxes) > 1;
}

/** Whether boxes sit one below another, top to bottom. */
function loading_stacked(array $boxes): bool
{
    for ($index = 1; $index < count($boxes); $index++) {
        if ($boxes[$index]['top'] < $boxes[$index - 1]['bottom']) {
            return false;
        }
    }
    return count($boxes) > 1;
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
        $pageId = (int)$pdo->lastInsertId();
        bms_stream_sort_keys_refresh_all();
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('loadingreader', 'Loading Reader', 'loadingreader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash('Loading-Reader-Pass-59!', PASSWORD_DEFAULT)]);
        $reader = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'loading-post', 'Loading post', 'published', 'loading-post.md', 'content/revisions/loading-post/1.md', ?, '{}', 'database', 'x', ?, UTC_TIMESTAMP())")
            ->execute([$postId, "\nAn earlier version.\n", $owner]);
        $revision = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES ('Loading Cafe', 'cafe', 'Downtown', 'Phoenix', 'Arizona', 'US', 33.4484, -112.0740, 'area', NOW(), NOW())")->execute();
        $place = (int)$pdo->lastInsertId();
        // A second place, far from the first, and a post that shows it.
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        $pdo->prepare('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES ('Loading Trailhead', 'outdoors', 'Uptown', 'Sedona', 'Arizona', 'US', 34.8697, -111.7610, 'area', NOW(), NOW())")->execute();
        $trailhead = (int)$pdo->lastInsertId();
        $trailPlace = $pdo->query('SELECT * FROM `' . $prefix . 'places` WHERE id = ' . $trailhead)->fetch(PDO::FETCH_ASSOC);
        bms_upsert_database_content(['slug' => 'loading-trail', 'title' => 'Loading trail', 'description' => '', 'body' => 'A walk from the trailhead.', 'date' => '2026-01-04'] + bms_place_snapshot_fields($trailPlace), 'published', 'loading-trail.md', $owner);
        bms_stream_sort_keys_refresh_all();
        $trailLabels = bms_place_public_labels($trailPlace, 'area');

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
        bts_out(['post' => $postId, 'page' => $pageId, 'reader' => $reader, 'revision' => $revision, 'place' => $place, 'trailhead' => $trailhead, 'trail_location' => $trailLabels['primary'] . ' · ' . $trailLabels['secondary'], 'note' => $note]);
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
        'A Page (visitor)' => ['/pages/loading-page/', $visitor, false],
        'The Stream archive (visitor)' => ['/stream/', $visitor, false],
        'Search (visitor)' => ['/search.php?q=loading', $visitor, false],
        'The account page (visitor)' => ['/account.php', $visitor, false],
        'The account page (owner)' => ['/account.php', $owner, false],
        'The Profile editor (owner)' => ['/account.php?section=profile', $owner, false],
        'Following (owner)' => ['/following/', $owner, false],
        'A Following conversation (owner)' => ['/following/conversation/?object=' . rawurlencode((string)$ids['note']), $owner, true],
    ];
    $sharedFirst = [];
    $ownerNamed = [];
    $withPage = [];
    $profileEditor = [];
    $ownerScript = bts_run($site, "bts_out(bms_asset_url('assets/stream-owner.js'));");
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
        // The element that loads assets/stream.js names the owner's tools.
        if (in_array('assets/stream.js', $scripts, true) && (preg_match('#<script\b[^>]*\bsrc="[^"]*/assets/stream\.js\?[^"]*"[^>]*\bdata-stream-owner-script="([^"]*)"#', $response['body'], $named) !== 1 || html_entity_decode($named[1]) !== $ownerScript)) {
            $ownerNamed[] = $label;
        }
        $loaded = array_values(array_intersect($scripts, ['assets/stream-owner.js', 'assets/local-places.js', 'assets/editor.js']));
        if ($loaded !== []) {
            $withPage[] = $label . ' (' . implode(', ', $loaded) . ')';
        }
        if (in_array('assets/profile-editor.js', $scripts, true)) {
            $profileEditor[] = $label;
        }
    }
    bts_check($sharedFirst === [], 'Every public page that loads assets/stream.js loads assets/shared.js before it' . ($sharedFirst === [] ? '' : ': not ' . implode('; ', $sharedFirst)));
    bts_check($ownerNamed === [], "Every public page that loads assets/stream.js names the owner's tools on its element, at " . $ownerScript . ($ownerNamed === [] ? '' : ': not ' . implode('; ', $ownerNamed)));
    bts_check($withPage === [], "No public page loads the owner's tools, the Local Places picker or the editor with the page" . ($withPage === [] ? '' : ': ' . implode('; ', $withPage)));
    bts_check($profileEditor === ['The Profile editor (owner)'], "The Account page's Profile editor is the public page that loads assets/profile-editor.js (" . implode(', ', $profileEditor) . ')');
    // The scripts every public page loads hold none of that code.
    $ownerCode = [];
    foreach (['assets/shared.js', 'assets/stream.js'] as $script) {
        preg_match_all('/\bfunction\s+(submitComposer|setupComposer|setupQuickEdits|setupStreamTrash|setupProfileEditor|setupProfileFeaturedEditor|setupProfilePhotosEditor|setupLocalPlaces)\s*\(/', (string)@file_get_contents(bts_site($site)['root'] . '/' . $script), $found);
        foreach ($found[1] as $name) {
            $ownerCode[] = $script . ' ' . $name;
        }
    }
    bts_check($ownerCode === [], 'assets/shared.js and assets/stream.js, which every public page loads, hold no code of the composer, Quick edit, Move to trash, the Profile editor or the Local Places picker' . ($ownerCode === [] ? '' : ': ' . implode(', ', $ownerCode)));

    // Every Admin screen.
    $parameters = [
        // Admin addresses a post by its id (Work 65F).
        'edit.php' => '?id=' . (int)$ids['post'],
        'page-edit.php' => '?id=' . (int)$ids['page'],
        'quick-edit.php' => '?id=' . (int)$ids['post'],
        'media-edit.php' => '?id=' . (int)($mediaId[1] ?? 0),
        'user-edit.php' => '?id=' . (int)$ids['reader'],
        'compare-revision.php' => '?id=' . (int)$ids['revision'],
        'revisions.php' => '?post_id=' . (int)$ids['post'],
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
        $screens[$file] = [
            'scripts' => loading_scripts($response['body']),
            'styles' => loading_styles($response['body']),
            'picker' => loading_has_picker($response['body']),
            'editor' => str_contains($response['body'], 'data-bonumark-editor'),
            // What assets/admin-places.js serves: the Places directory's
            // nearby finder and the place editor.
            'places' => preg_match('/\sdata-(?:places-directory-nearby|place-editor)(?:\s|=|>)/', $response['body']) === 1,
            // What assets/admin-steps.js serves: Export's start forms and an
            // export or an import in steps.
            'steps' => preg_match('/\sdata-(?:export-start|step-run)(?:\s|=|>)/', $response['body']) === 1,
        ];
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

    // The editor's script loads only where there is an editor; the Copy and
    // Add Media buttons are served by assets/admin.js on every screen.
    $editorScreens = array_keys(array_filter($screens, static fn(array $screen): bool => $screen['editor']));
    bts_check($editorScreens === ['edit.php', 'page-edit.php', 'page-new.php'], 'The Stream Post and Page editors are the Admin screens with an editor (' . implode(', ', $editorScreens) . ')');
    $wrong = [];
    foreach ($screens as $file => $screen) {
        if (in_array('assets/editor.js', $screen['scripts'], true) !== $screen['editor']) {
            $wrong[] = $file;
        }
    }
    bts_check($wrong === [], 'Admin screens load assets/editor.js when they show an editor, and only then' . ($wrong === [] ? '' : ': not ' . implode(', ', $wrong)));
    $placesScreens = array_keys(array_filter($screens, static fn(array $screen): bool => $screen['places']));
    bts_check($placesScreens === ['place-edit.php', 'places.php'], 'Local Places and the place editor are the Admin screens assets/admin-places.js serves (' . implode(', ', $placesScreens) . ')');
    $wrong = [];
    foreach ($screens as $file => $screen) {
        if (in_array('assets/admin-places.js', $screen['scripts'], true) !== $screen['places']) {
            $wrong[] = $file;
        }
    }
    bts_check($wrong === [], 'Admin screens load assets/admin-places.js where it serves something, and only there' . ($wrong === [] ? '' : ': not ' . implode(', ', $wrong)));
    // Exports and imports in steps: Export and Import load their script,
    // after assets/admin.js, whose confirmations come first; no other
    // screen does, and no other script runs the steps.
    $stepsScreens = array_keys(array_filter($screens, static fn(array $screen): bool => in_array('assets/admin-steps.js', $screen['scripts'], true)));
    bts_check($stepsScreens === ['export.php', 'import.php'], 'Export and Import are the Admin screens that load assets/admin-steps.js (' . implode(', ', $stepsScreens) . ')');
    $wrong = [];
    foreach ($screens as $file => $screen) {
        $loads = in_array('assets/admin-steps.js', $screen['scripts'], true);
        if (($screen['steps'] && !$loads) || ($loads && !loading_before($screen['scripts'], 'assets/admin.js', 'assets/admin-steps.js'))) {
            $wrong[] = $file . ' (' . implode(', ', $screen['scripts']) . ')';
        }
    }
    bts_check($wrong === [], 'Every screen with an export or an import in steps loads assets/admin-steps.js, after assets/admin.js' . ($wrong === [] ? '' : ': not ' . implode('; ', $wrong)));
    $holders = [];
    foreach (glob($source . '/assets/*.js') ?: [] as $path) {
        if (str_contains((string)file_get_contents($path), 'data-step-run')) {
            $holders[] = 'assets/' . basename($path);
        }
    }
    bts_check($holders === ['assets/admin-steps.js'], 'Only assets/admin-steps.js runs exports and imports in steps (' . implode(', ', $holders) . ')');
    $noAdmin = array_keys(array_filter($screens, static fn(array $screen): bool => !in_array('assets/admin.js', $screen['scripts'], true)));
    bts_check($noAdmin === [], 'Every Admin screen loads assets/admin.js' . ($noAdmin === [] ? '' : ': not ' . implode(', ', $noAdmin)));
    // The Admin scripts use the helpers of assets/shared.js.
    $wrong = [];
    foreach ($screens as $file => $screen) {
        foreach (['assets/admin.js', 'assets/editor.js', 'assets/admin-places.js', 'assets/admin-steps.js', 'assets/local-places.js'] as $script) {
            if (in_array($script, $screen['scripts'], true) && !loading_before($screen['scripts'], 'assets/shared.js', $script)) {
                $wrong[] = $file . ' (' . implode(', ', $screen['scripts']) . ')';
                break;
            }
        }
    }
    bts_check($wrong === [], 'Every Admin screen loads assets/shared.js before the Admin scripts' . ($wrong === [] ? '' : ': not ' . implode('; ', array_slice($wrong, 0, 4)) . (count($wrong) > 4 ? '; and ' . (count($wrong) - 4) . ' more' : '')));
    $twice = array_keys(array_filter($screens, static fn(array $screen): bool => count($screen['scripts']) !== count(array_unique($screen['scripts']))));
    bts_check($twice === [], 'No Admin screen loads a script twice' . ($twice === [] ? '' : ': ' . implode(', ', $twice)));
    // The Admin shell links the Local Places stylesheet on every screen: the
    // Stream Post editor's picker uses it too (checked in Chrome below).
    $unstyled = array_keys(array_filter($screens, static fn(array $screen): bool => !in_array('assets/admin-places.css', $screen['styles'], true)));
    bts_check($unstyled === [], 'Every Admin screen links assets/admin-places.css' . ($unstyled === [] ? '' : ': not ' . implode(', ', $unstyled)));

    // Local Places' search and category filter, over HTTP.
    $searches = [
        '' => ['Loading Cafe', 'Loading Trailhead'],
        '?q=sedona' => ['Loading Trailhead'],
        '?q=%20%20TRAILHEAD%20' => ['Loading Trailhead'],
        '?q=downtown' => ['Loading Cafe'],
        '?q=outdoors' => ['Loading Trailhead'],
        '?category=cafe' => ['Loading Cafe'],
        '?q=downtown&category=outdoors' => [],
    ];
    $found = [];
    $legacy = [];
    $summaries = [];
    foreach ($searches as $query => $expected) {
        $response = bts_request($site, '/admin/places.php' . $query, $owner);
        $found[$query] = $response['status'] === 200 ? loading_place_names($response['body']) : ['HTTP ' . $response['status']];
        $summaries[$query] = $response['body'];
        if (str_contains($response['body'], 'local-places-directory-item')) {
            $legacy[] = $query === '' ? 'places.php' : $query;
        }
    }
    bts_check($found[''] === $searches[''] && str_contains($summaries[''], '2 places shown') && $legacy === [], 'Local Places lists every saved place by name, without the earlier directory item markup (' . implode(', ', $found['']) . ($legacy === [] ? '' : '; old markup on ' . implode(', ', $legacy)) . ')');
    $wrong = [];
    foreach (['?q=sedona', '?q=%20%20TRAILHEAD%20', '?q=downtown', '?q=outdoors'] as $query) {
        if ($found[$query] !== $searches[$query] || !str_contains($summaries[$query], '1 place shown')) {
            $wrong[] = $query . ' → ' . implode(', ', $found[$query]);
        }
    }
    bts_check($wrong === [] && str_contains($summaries['?q=sedona'], 'name="q" value="sedona"'), 'Local Places search finds places by city, name, area and category label, ignoring case and outer spaces, and keeps the query in the search box' . ($wrong === [] ? '' : ': not ' . implode('; ', $wrong)));
    bts_check($found['?category=cafe'] === ['Loading Cafe'] && $found['?q=downtown&category=outdoors'] === [] && str_contains($summaries['?q=downtown&category=outdoors'], 'No matching places.'), 'Local Places filters by category, and a search without matches says "No matching places." (' . bts_show([$found['?category=cafe'], $found['?q=downtown&category=outdoors']]) . ')');

    // The place editor's preview as the server renders it: guidance and no
    // marker for a new place, the public label for a saved one.
    $newPreview = loading_place_preview(bts_request($site, '/admin/place-edit.php', $owner)['body']);
    $savedPreview = loading_place_preview(bts_request($site, '/admin/place-edit.php?id=' . (int)$ids['place'], $owner)['body']);
    bts_check($newPreview === ['text' => 'Enter a place name to preview the public label', 'placeholder' => true, 'empty' => true, 'marker_hidden' => true], 'A new place\'s editor shows "Enter a place name to preview the public label" as an empty preview, with the marker marked hidden (' . bts_show($newPreview) . ')');
    bts_check($savedPreview === ['text' => 'Downtown', 'placeholder' => false, 'empty' => false, 'marker_hidden' => false], "A saved place's editor previews its public label with the marker (" . bts_show($savedPreview) . ')');

    // Chrome, under the Admin's Content Security Policy.
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        bts_site_stop($site);
        return;
    }
    $report = sys_get_temp_dir() . '/bms-script-loading-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    // Files the gallery's picker uploads: a text file, then a photo.
    file_put_contents($report . '/gallery-note.txt', "A note, not a photo.\n");
    bpt_image($report . '/gallery-photo.png', 64, 48, [40, 70, 110], [230, 200, 120]);
    // Files uploaded while the server holds the upload.
    bpt_image($report . '/held-only.png', 40, 30, [90, 40, 60], [200, 220, 240]);
    bpt_image($report . '/held-insert.png', 40, 30, [30, 90, 60], [240, 220, 200]);
    $arguments = json_encode(['password' => BTS_OWNER_PASSWORD, 'files' => $report, 'media' => (int)($mediaId[1] ?? 0), 'revision' => (int)$ids['revision'], 'postId' => (int)$ids['post'], 'pageId' => (int)$ids['page'], 'place' => (int)$ids['place'], 'waiting' => bts_site($site)['root'] . '/_bonumark_stream/content/published/loading-post.md']);
    $status = bts_command(['node', __DIR__ . '/script-loading-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome ran the script checks')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
    $copies = [
        'media.php' => ['Copy Markdown'],
        'media-edit.php' => ['Copy Markdown', 'Copy URL'],
        'edit.php' => ['Copy'],
        'page-edit.php' => ['Copy'],
    ];
    foreach ($copies as $screen => $labels) {
        foreach ($labels as $label) {
            $copy = (array)($result['copy'][$screen][$label] ?? []);
            $value = (string)($copy['value'] ?? '');
            bts_check($value !== '' && ($copy['copied'] ?? null) === $value && ($copy['label'] ?? '') === 'Copied', $screen . ': ' . $label . ' copies its field and says Copied (copied "' . ($copy['copied'] ?? 'nothing') . '", label "' . ($copy['label'] ?? '') . '")');
        }
    }
    // The Visual and Markdown toolbars' Add Media, and in the Stream Post
    // editor the Media tools card's Add Gallery Photo and Insert Media in Post.
    foreach (['edit.php' => 4, 'page-edit.php' => 2] as $screen => $expected) {
        $buttons = (array)($result['mediaPicker'][$screen] ?? []);
        $closed = array_filter($buttons, static fn(array $button): bool => empty($button['opened']));
        bts_check(count($buttons) === $expected && $closed === [], $screen . ': each Add Media button opens the media picker (' . implode('; ', array_map(static fn(array $button): string => $button['place'] . ' ' . $button['button'] . ' → ' . ($button['opened'] ? $button['title'] : 'closed'), $buttons)) . ')');
        $outside = array_filter($buttons, static fn(array $button): bool => empty($button['selected']));
        bts_check(count($buttons) === $expected && $outside === [], $screen . ': focus moves to the media picker\'s selected tab when each Add Media button opens it (' . implode('; ', array_map(static fn(array $button): string => $button['place'] . ' ' . $button['button'] . ' → ' . ($button['focused'] ?? '') . (empty($button['selected']) ? '' : ', the selected tab'), $buttons)) . ')');
        $again = (array)($result['mediaPicker'][$screen . '-library'] ?? []);
        bts_check(!empty($again['opened']) && !empty($again['selected']) && ($again['focused'] ?? '') === 'in the picker: Media Library' && !empty($again['focus']), $screen . ': opened again after Media Library was chosen, the media picker focuses Media Library, and Escape gives focus back to ' . ($again['button'] ?? 'the button') . ' (' . ($again['focused'] ?? 'not opened') . (empty($again['focus']) ? ', focus not returned' : '') . ')');
        $kept = array_filter($buttons, static fn(array $button): bool => empty($button['escape']) || empty($button['focus']));
        bts_check(count($buttons) === $expected && $kept === [], $screen . ': Escape closes the media picker and gives focus back to each Add Media button (' . implode('; ', array_map(static fn(array $button): string => $button['place'] . ' ' . $button['button'] . ' → ' . (empty($button['escape']) ? 'still open' : (empty($button['focus']) ? 'closed, focus elsewhere' : 'closed')), $buttons)) . ')');
        $kept = array_filter($buttons, static fn(array $button): bool => empty($button['close']) || empty($button['closeFocus']));
        bts_check(count($buttons) === $expected && $kept === [], $screen . ': Close closes the media picker and gives focus back to each Add Media button (' . implode('; ', array_map(static fn(array $button): string => $button['place'] . ' ' . $button['button'] . ' → ' . (empty($button['close']) ? 'still open' : (empty($button['closeFocus']) ? 'closed, focus elsewhere' : 'closed')), $buttons)) . ')');
    }
    foreach (['revisions.php', 'compare-revision.php'] as $screen) {
        $confirm = (array)($result['confirm'][$screen] ?? []);
        bts_check(($confirm['question'] ?? '') !== '' && $confirm['question'] === ($confirm['expected'] ?? null) && !empty($confirm['kept']), $screen . ': Restore asks first, and declining it keeps the screen ("' . ($confirm['question'] ?? '') . '")');
    }
    $heartbeat = (array)($result['heartbeat'] ?? []);
    bts_check(($heartbeat['method'] ?? '') === 'POST' && !empty($heartbeat['token']) && ($heartbeat['status'] ?? 0) === 200, "An Admin screen's heartbeat asks the scheduled-post runner with the screen's CSRF token, which it accepts (HTTP " . ($heartbeat['status'] ?? 'none') . ')');
    $gallery = (array)($result['gallery'] ?? []);
    bts_check(($gallery['initial']['text'] ?? '') === '0 of 4 photos' && ($gallery['added']['text'] ?? '') === '1 of 4 photos' && empty($gallery['added']['error']), "The gallery's count line counts an added photo (" . ($gallery['initial']['text'] ?? '') . ' → ' . ($gallery['added']['text'] ?? '') . ')');
    bts_check(($gallery['again']['text'] ?? '') === 'That photo is already in this gallery.' && !empty($gallery['again']['error']), "The gallery's count line refuses the same photo again as an error (\"" . ($gallery['again']['text'] ?? '') . '")');
    $places = (array)($result['places'] ?? []);
    bts_check(str_starts_with((string)($places['directory']['feedback'] ?? ''), '1 saved place found') && str_contains((string)($places['directory']['results'] ?? ''), 'Loading Cafe'), 'Local Places: Find nearby lists the saved place near the device ("' . ($places['directory']['feedback'] ?? '') . '")');
    bts_check(($places['editor']['preview'] ?? '') === 'Loading Bakery', 'The place editor previews the name as it is typed ("' . ($places['editor']['preview'] ?? '') . '")');
    bts_check(($places['editor']['status'] ?? '') === 'Review nearby records before saving to avoid creating a duplicate place.' && str_contains((string)($places['editor']['results'] ?? ''), 'Loading Cafe'), 'The place editor finds the saved place near its coordinates ("' . ($places['editor']['status'] ?? '') . '")');
    bts_check(($places['picker']['selected'] ?? '') === 'Downtown', "The Stream Post editor's Local Places picker finds and selects the nearby place (" . ($places['picker']['status'] ?? '') . ' → ' . ($places['picker']['selected'] ?? 'nothing') . ')');
    $tokens = (array)($result['tokens'] ?? []);
    $token = static fn(string $name): string => (string)($tokens[$name] ?? 'unknown');

    // Media: selection and the details dialog.
    $media = (array)($result['media'] ?? []);
    $checked = (array)($media['checked'] ?? []);
    $cleared = (array)($media['cleared'] ?? []);
    bts_check(empty($media['initial']['selected']) && !empty($checked['checked']) && !empty($checked['selected']) && ($checked['background'] ?? '') === $token('--admin-selected') && ($checked['border'] ?? '') === $token('--admin-accent')
        && isset($cleared['checked']) && empty($cleared['checked']) && empty($cleared['selected']) && ($cleared['background'] ?? '') !== $token('--admin-selected'),
        'Media: a card is marked selected while its checkbox is checked (is-selected, --admin-selected background, --admin-accent border), and not once it is cleared (' . bts_show([$checked, $cleared]) . ')');
    bts_check(($media['all'] ?? []) !== [] && !in_array(false, (array)$media['all'], true) && ($media['none'] ?? null) !== null && !in_array(true, (array)$media['none'], true), 'Media: Select all shown marks every card selected, and clearing it clears them (' . bts_show([$media['all'] ?? null, $media['none'] ?? null]) . ')');
    $dialog = (array)($media['dialog'] ?? []);
    bts_check(!empty($dialog['modal']) && ($dialog['name'] ?? '') !== '' && ($dialog['name'] ?? '') === ($dialog['expected'] ?? null) && !empty($dialog['focus']) && !empty($dialog['closed']) && !empty($dialog['returned']), "Media: a media item's details open in a modal dialog with its name and focus inside, and Escape closes it and gives focus back to its button (" . bts_show($dialog) . ')');

    // The Page URL card.
    $pageUrl = (array)($result['pageUrl'] ?? []);
    $pagesBase = bts_site($site)['base'] . '/pages/';
    bts_check(($pageUrl['card']['hidden'] ?? true) === false && ($pageUrl['card']['toggle'] ?? false) === true, 'Page editor: the Page URL card is shown by default, and Screen Options shows it as on (' . bts_show($pageUrl['card'] ?? null) . ')');
    $moved = (array)($pageUrl['moved'] ?? []);
    bts_check(($pageUrl['initial']['finalUrl'] ?? '') === $pagesBase . 'loading-page/' && empty($pageUrl['initial']['warning']) && ($moved['permalink'] ?? '') === '/pages/loading-page-moved/' && ($moved['finalUrl'] ?? '') === $pagesBase . 'loading-page-moved/' && !empty($moved['warning']),
        'Page editor: a new slug updates the permalink preview and the final URL, and on a published Page un-hides the live URL warning (' . bts_show([$pageUrl['initial'] ?? null, $moved]) . ')');
    bts_check(($pageUrl['restored']['permalink'] ?? '') === '/pages/loading-page/' && ($pageUrl['restored']['finalUrl'] ?? '') === $pagesBase . 'loading-page/' && isset($pageUrl['restored']['warning']) && empty($pageUrl['restored']['warning']), 'Page editor: the saved slug again restores the previews and hides the warning again (' . bts_show($pageUrl['restored'] ?? null) . ')');
    $warnings = [];
    foreach (['initial', 'moved', 'restored', 'fresh'] as $state) {
        $warnings[$state] = isset($pageUrl[$state]['warning'], $pageUrl[$state]['warningShown']) ? ($pageUrl[$state]['warningShown'] ? 'drawn' : 'not drawn') . ($pageUrl[$state]['warning'] ? ', shown' : ', hidden') : 'missing';
    }
    bts_check($warnings === ['initial' => 'not drawn, hidden', 'moved' => 'drawn, shown', 'restored' => 'not drawn, hidden', 'fresh' => 'not drawn, hidden'],
        'Page editor: Chrome draws "I understand this can change the live page URL." only while the script shows it, once the slug of a published Page changes (' . bts_show($warnings) . ')');
    $fresh = (array)($pageUrl['fresh'] ?? []);
    bts_check(($fresh['slug'] ?? '') === 'fresh-page-title' && ($fresh['permalink'] ?? '') === '/pages/fresh-page-title/' && ($fresh['finalUrl'] ?? '') === $pagesBase . 'fresh-page-title/', 'New Page: a typed title fills the slug, the permalink preview and the final URL (' . bts_show($fresh) . ')');

    // The gallery's picker uploads only images.
    $textUpload = (array)($gallery['text'] ?? []);
    $photoUpload = (array)($gallery['photo'] ?? []);
    $photoPaths = (array)($photoUpload['paths'] ?? []);
    $storedMedia = bts_run($site, <<<'PHP'
        bts_out([
            'text' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . "media` WHERE mime_type NOT LIKE 'image/%'")->fetchColumn(),
            'photo' => $pdo->query('SELECT public_path FROM `' . $prefix . "media` WHERE original_filename = 'gallery-photo.png'")->fetchAll(PDO::FETCH_COLUMN),
        ]);
        PHP);
    bts_check(($textUpload['status'] ?? '') === 'This upload must be an image file.' && count((array)($textUpload['paths'] ?? [])) === 1 && ($storedMedia['text'] ?? -1) === 0, "The gallery's picker refuses a text file (\"" . ($textUpload['status'] ?? '') . '"), keeps the gallery as it was and stores no media (' . count((array)($textUpload['paths'] ?? [])) . ' photo; ' . ($storedMedia['text'] ?? '?') . ' other files stored)');
    bts_check(!empty($photoUpload['closed']) && ($photoUpload['line']['text'] ?? '') === '2 of 4 photos' && count($photoPaths) === 2 && count((array)($storedMedia['photo'] ?? [])) === 1 && trim((string)end($photoPaths), '/') === trim((string)($storedMedia['photo'][0] ?? '-'), '/'), "The gallery's picker uploads a photo, adds it to the gallery and closes (" . ($photoUpload['line']['text'] ?? '') . '; ' . implode(', ', $photoPaths) . ')');
    // An upload in progress (Work 66D): one upload at a time, and the file is
    // inserted only when its upload started with Upload and Insert.
    $heldMedia = bts_run($site, <<<'PHP'
        $count = $pdo->prepare('SELECT COUNT(*) FROM `' . $prefix . 'media` WHERE original_filename = ?');
        $counts = [];
        foreach (['held-only.png', 'held-insert.png'] as $name) {
            $count->execute([$name]);
            $counts[$name] = (int)$count->fetchColumn();
        }
        bts_out($counts);
        PHP);
    foreach ([
        'held-only.png' => ['Upload Only, then Upload and Insert pressed during it', 0, false, 'Media Library'],
        'held-insert.png' => ['Upload and Insert, then Upload Only pressed during it', 1, true, ''],
    ] as $name => [$presses, $inserted, $closed, $tab]) {
        $held = (array)($gallery[$name] ?? []);
        bts_check(($held['during']['insert'] ?? false) === true && ($held['during']['only'] ?? false) === true && ($held['after']['insert'] ?? true) === false && ($held['after']['only'] ?? true) === false,
            'Media picker: while an upload is in progress both upload buttons are disabled, and they are enabled again after it (' . $presses . '; ' . bts_show(['during' => $held['during'] ?? null, 'after' => $held['after'] ?? null]) . ')');
        bts_check(($held['sentWhileHeld'] ?? 0) === 1 && ($held['sent'] ?? 0) === 1 && ($heldMedia[$name] ?? 0) === 1,
            'Media picker: ' . $presses . ' uploads the file once (' . ($held['sent'] ?? '?') . ' uploads sent, ' . ($heldMedia[$name] ?? '?') . ' stored)');
        bts_check(($held['inserted'] ?? -1) === $inserted && ($held['closed'] ?? null) === $closed && ($closed || ($held['tab'] ?? '') === $tab),
            'Media picker: ' . $presses . ' inserts the file ' . ($inserted === 1 ? 'once and closes' : 'nowhere and shows the Media Library') . ', as the first press chose (' . bts_show(['inserted' => $held['inserted'] ?? null, 'closed' => $held['closed'] ?? null, 'tab' => $held['tab'] ?? null]) . ')');
    }

    // Local Places in Chrome.
    $layout = (array)($places['layout'] ?? []);
    $wide = (array)($layout['desktop'] ?? []);
    $narrow = (array)($layout['phone'] ?? []);
    $wideFields = (array)($wide['fields'] ?? []);
    bts_check(($wide['records'] ?? 0) === 2 && loading_side_by_side((array)($wide['parts'] ?? [])) && ($wide['header'] ?? 'none') !== 'none' && ($wide['label'] ?? '') === 'none' && loading_side_by_side($wideFields) && ($wideFields[0]['width'] ?? 0) >= 260,
        'Local Places at 1440 pixels: each record shows its place, category, public display and actions in one row under the column headings, and the search box, category filter and Search button share a row (' . bts_show($wide) . ')');
    [$main, $category, $display, $actions] = array_pad((array)($narrow['parts'] ?? []), 4, ['left' => 0, 'top' => 0, 'right' => 0, 'bottom' => 0]);
    $narrowFields = (array)($narrow['fields'] ?? []);
    bts_check(($narrow['header'] ?? '') === 'none' && ($narrow['label'] ?? '') === 'block' && ($narrow['gap'] ?? null) === 12 && ($narrow['radius'] ?? '') === '14px'
        && loading_side_by_side([$main, $actions]) && loading_stacked([$main, $category, $display]) && $category['left'] === $main['left'] && $display['left'] === $main['left'] && abs($display['right'] - $actions['right']) <= 1
        && loading_stacked($narrowFields) && count(array_unique(array_column($narrowFields, 'left'))) === 1,
        'Local Places at 390 pixels: records become separate cards 12 pixels apart, with the place and its actions on top and the labeled category and public display below, and the search form stacks (' . bts_show($narrow) . ')');
    $refused = (array)($places['refused'] ?? []);
    bts_check(($refused['text'] ?? '') === 'Location permission was denied. Allow location access for this site, then try again.' && !empty($refused['error']) && ($refused['color'] ?? '') === $token('--admin-danger') && !empty($refused['results']) && !empty($refused['ready']),
        "Local Places: when the device refuses location, Find nearby says so as an error and can be tried again (\"" . ($refused['text'] ?? '') . '", ' . ($refused['color'] ?? '') . ')');
    $refusedPicker = (array)($places['refusedPicker'] ?? []);
    bts_check(($refusedPicker['text'] ?? '') === 'Location permission was denied or the device could not provide a location.' && ($refusedPicker['ready'] ?? false) === true,
        "The Stream Post editor's Local Places picker: when the device refuses location, Find nearby says so and can be pressed again (\"" . ($refusedPicker['text'] ?? '') . '", ' . (($refusedPicker['ready'] ?? false) ? 'ready' : 'still disabled') . ')');
    $editor = (array)($places['editor'] ?? []);
    $empty = (array)($editor['empty'] ?? []);
    $filled = (array)($editor['filled'] ?? []);
    $guidance = 'Enter a place name to preview the public label';
    bts_check(($empty['text'] ?? '') === $guidance && !empty($empty['placeholder']) && ($empty['color'] ?? '') === $token('--admin-muted') && ($empty['weight'] ?? '') === '600'
        && ($filled['text'] ?? '') === 'Loading Bakery' && isset($filled['placeholder']) && empty($filled['placeholder']) && ($filled['color'] ?? '') === $token('--admin-text')
        && ($editor['cleared']['text'] ?? '') === $guidance && !empty($editor['cleared']['placeholder']),
        'The place editor previews a typed name in --admin-text and, with no name, shows "' . $guidance . '" in the quieter --admin-muted (' . bts_show([$empty['text'] ?? null, $empty['color'] ?? null, $filled['text'] ?? null, $filled['color'] ?? null, $editor['cleared']['text'] ?? null]) . ')');
    bts_check(!empty($empty['empty']) && ($empty['border'] ?? '') === $token('--admin-border') && isset($filled['empty']) && empty($filled['empty']) && ($filled['border'] ?? '') === $token('--admin-border-strong') && !empty($editor['cleared']['empty']) && $token('--admin-border') !== $token('--admin-border-strong'),
        'The place editor\'s empty preview has the --admin-border outline, and a preview with a label the stronger --admin-border-strong (' . bts_show([$empty['border'] ?? null, $filled['border'] ?? null]) . ')');
    bts_check(!empty($empty['markerHidden']) && isset($filled['markerHidden']) && empty($filled['markerHidden']) && !empty($filled['markerShown']) && !empty($editor['cleared']['markerHidden']),
        'The place editor marks the preview marker hidden while no public label exists, and shows it once a name is typed (' . bts_show([$empty['markerHidden'] ?? null, $filled['markerHidden'] ?? null, $filled['markerShown'] ?? null, $editor['cleared']['markerHidden'] ?? null]) . ')');
    $drawnWhileHidden = [];
    foreach (['empty' => $empty, 'filled' => $filled, 'cleared' => (array)($editor['cleared'] ?? [])] as $state => $preview) {
        foreach (['marker', 'secondary'] as $part) {
            if (!isset($preview[$part . 'Hidden'], $preview[$part . 'Shown']) || (!empty($preview[$part . 'Hidden']) && !empty($preview[$part . 'Shown']))) {
                $drawnWhileHidden[] = $state . ' ' . $part;
            }
        }
    }
    bts_check($drawnWhileHidden === [] && !empty($empty['markerHidden']) && !empty($editor['cleared']['markerHidden']),
        "The place editor draws neither the preview marker nor the preview's second line while it is hidden, as when no name is typed (" . ($drawnWhileHidden === [] ? 'none drawn while hidden' : 'drawn while hidden: ' . implode(', ', $drawnWhileHidden)) . ')');
    bts_check(($filled['icon'] ?? null) === ['width' => 20, 'height' => 20, 'fill' => 'none', 'stroke' => '1.8px'], "The place editor's preview marker is a 20-pixel outline pin (" . bts_show($filled['icon'] ?? null) . ')');
    $editorLayout = (array)($editor['layout'] ?? []);
    $wideEditor = (array)($editorLayout['desktop'] ?? []);
    $narrowEditor = (array)($editorLayout['phone'] ?? []);
    bts_check(isset($wideEditor['main'], $wideEditor['rail'], $narrowEditor['main'], $narrowEditor['rail']) && loading_side_by_side([$wideEditor['main'], $wideEditor['rail']]) && $wideEditor['main']['width'] > $wideEditor['rail']['width']
        && loading_stacked([$narrowEditor['main'], $narrowEditor['rail']]) && $narrowEditor['main']['left'] === $narrowEditor['rail']['left'],
        'The place editor puts the form and the preview side by side at 1440 pixels, and the preview after the form at 390 pixels (' . bts_show($editorLayout) . ')');
    $nearby = (array)($places['picker']['result'] ?? []);
    bts_check($nearby === ['minHeight' => '44px', 'padding' => '10px 12px', 'radius' => '12px', 'background' => $token('--admin-surface-2')], "The Stream Post editor's Local Places picker shows a nearby place in the Local Places style: 44-pixel target, 10 by 12 pixel padding, 12-pixel corners, --admin-surface-2 (" . bts_show($nearby) . ')');
    $create = (array)($places['create'] ?? []);
    bts_check(($create['fields'] ?? null) === ['input: Place name', 'input: Public location label optional'] && !empty($create['focus']), 'The add-place dialog asks only for a place name and an optional public location label, with no category or display choice, and starts on the name (' . bts_show($create['fields'] ?? null) . ')');
    bts_check(($create['radius'] ?? '') === '12px', 'The add-place dialog has the Local Places 12-pixel corners (' . ($create['radius'] ?? '') . ')');
    $kiosk = bts_run($site, <<<'PHP'
        $row = $pdo->query('SELECT category, area_label, locality, region, country, default_display_mode FROM `' . $prefix . "places` WHERE name = 'Loading Kiosk'")->fetch(PDO::FETCH_ASSOC);
        bts_out($row ?: null);
        PHP);
    bts_check(($create['selected']['primary'] ?? '') === 'Loading Kiosk' && ($create['selected']['secondary'] ?? '') === 'Loading Corner' && !empty($create['selected']['closed'])
        && $kiosk === ['category' => 'other', 'area_label' => '', 'locality' => 'Loading Corner', 'region' => '', 'country' => '', 'default_display_mode' => 'exact'],
        'Saving the add-place dialog stores the place with its public label as the city, category Other and its exact name shown, and attaches it to the post (' . bts_show([$create['selected'] ?? null, $kiosk]) . ')');
    // Work 65C: Update Post on a phone, with a newer Markdown file waiting at
    // the Stream Post's place. The editor names where the file went, a path
    // too long for one line at this width, and its notices stay inside the
    // page: none is wider than the window, and the page does not scroll
    // sideways.
    $waitingFile = (array)($result['waitingFile'] ?? []);
    $waitingNotices = (array)($waitingFile['notices'] ?? []);
    $named = array_filter($waitingNotices, static fn(array $notice): bool => str_contains((string)($notice['text'] ?? ''), 'it is now _bonumark_stream/content/published/set-aside/loading-post.md'));
    $outside = array_filter($waitingNotices, static fn(array $notice): bool => ($notice['left'] ?? -1) < 0 || ($notice['right'] ?? PHP_INT_MAX) > ($waitingFile['width'] ?? 0));
    bts_check($named !== [] && is_file(bts_site($site)['root'] . '/_bonumark_stream/content/published/set-aside/loading-post.md') && $outside === []
        && ($waitingFile['width'] ?? 0) === 390 && ($waitingFile['scrollWidth'] ?? PHP_INT_MAX) <= 390,
        'Update Post at 390 x 844 with a newer Markdown file waiting at its place names where the file went, and its notices stay inside the page (' . bts_show($waitingFile) . ')');
    $violations = (array)($result['violations'] ?? []);
    bts_check($violations === [], 'Chrome reports no Content Security Policy violation' . ($violations === [] ? '' : ': ' . implode(' | ', array_slice($violations, 0, 3))));
    $errors = (array)($result['errors'] ?? []);
    bts_check($errors === [], 'Chrome reports no script error or failed step' . ($errors === [] ? '' : ': ' . implode(' | ', array_slice($errors, 0, 5))));
    bts_remove_tree($report);

    // Delete Place asks for the exact name; posts keep their location text.
    $trailPath = '/stream/loading-trail/';
    $trailBefore = loading_post_location(bts_request($site, $trailPath, $visitor)['body']);
    $deletePath = '/admin/place-delete.php?id=' . (int)$ids['trailhead'];
    $delete = bts_request($site, $deletePath, $owner);
    try {
        $deleteForm = bts_form_fields($delete['body'], 'Delete Place Permanently');
    } catch (RuntimeException) {
        $deleteForm = [];
    }
    // The field the form labels "Place name", as a person fills it in.
    $nameField = '';
    if (preg_match('#<label\b[^>]*\bfor="([^"]+)"[^>]*>\s*Place name\s*</label>#', $delete['body'], $label) && preg_match_all('#<input\b([^>]*)>#', $delete['body'], $inputs)) {
        foreach ($inputs[1] as $input) {
            $attributes = bts_attributes($input);
            if (($attributes['id'] ?? '') === $label[1]) {
                $nameField = (string)($attributes['name'] ?? '');
            }
        }
    }
    bts_check($delete['status'] === 200 && $nameField !== '' && array_key_exists($nameField, $deleteForm) && str_contains($delete['body'], '>Delete Place Permanently</button>') && str_contains($delete['body'], 'Existing Stream Posts keep the public location snapshot already stored with the post.'),
        'Delete Place asks for the place name, with a Delete Place Permanently button, and says Stream Posts keep their location (HTTP ' . $delete['status'] . '; fields ' . implode(', ', array_keys($deleteForm)) . ')');
    $placeCount = static fn(): int => (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT COUNT(*) FROM `" . $prefix . "places` WHERE name = \'Loading Trailhead\'")->fetchColumn());');
    $refusedDelete = bts_request($site, $deletePath, $owner, [$nameField => 'loading trailhead'] + $deleteForm);
    $refusedNotice = bts_request($site, $deletePath, $owner)['body'];
    bts_check($refusedDelete['status'] === 302 && str_contains($refusedDelete['location'], 'place-delete.php?id=' . (int)$ids['trailhead']) && str_contains($refusedNotice, 'Enter the exact place name to confirm deletion.') && $placeCount() === 1,
        'Delete Place refuses a name that is not exact, says "Enter the exact place name to confirm deletion." and keeps the place');
    $deleted = bts_request($site, $deletePath, $owner, [$nameField => 'Loading Trailhead'] + $deleteForm);
    $deletedNotice = bts_request($site, '/admin/places.php', $owner)['body'];
    bts_check($deleted['status'] === 302 && str_contains($deleted['location'], '/admin/places.php') && str_contains($deletedNotice, 'Saved place deleted. Existing posts keep their saved public location text.') && $placeCount() === 0 && in_array('Loading Cafe', loading_place_names($deletedNotice), true) && !in_array('Loading Trailhead', loading_place_names($deletedNotice), true),
        'Delete Place with the exact name deletes the place and says posts keep their location text (' . implode(', ', loading_place_names($deletedNotice)) . ')');
    $trailAfter = loading_post_location(bts_request($site, $trailPath, $visitor)['body']);
    $snapshot = bts_run($site, <<<'PHP'
        $matter = json_decode((string)$pdo->query('SELECT content_front_matter FROM `' . $prefix . "posts` WHERE slug = 'loading-trail'")->fetchColumn(), true) ?: [];
        bts_out([$matter['location_name'] ?? '', $matter['location_area'] ?? '', $matter['location_locality'] ?? '']);
        PHP);
    bts_check($trailBefore === (string)$ids['trail_location'] && $trailAfter === $trailBefore && $snapshot === ['Loading Trailhead', 'Uptown', 'Sedona'],
        'A Stream Post that used the deleted place keeps its location text and its stored snapshot ("' . $trailBefore . '" → "' . $trailAfter . '"; ' . implode(', ', (array)$snapshot) . ')');
    bts_site_stop($site);
});

bts_section('Public interactions in Chrome', static function () use ($source): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core for the public pages (set NODE_PATH)')) {
        return;
    }
    $site = bpt_site('public', $source);
    // Robin's Profile has no links and no Featured work: the editor starts
    // each with one blank row.
    bts_run($site, <<<'PHP'
        $robin = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'robin'")->fetchColumn();
        $pdo->prepare('UPDATE `' . $prefix . "user_profiles` SET links_json = '[]', featured_items_json = '[]' WHERE user_id = ?")->execute([$robin]);
        PHP);
    $report = sys_get_temp_dir() . '/bms-script-loading-public-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    // Photos for the composer.
    foreach ([1 => [[30, 60, 90], [220, 180, 90]], 2 => [[90, 40, 40], [240, 200, 160]], 3 => [[40, 90, 50], [200, 240, 200]], 4 => [[70, 70, 70], [250, 250, 250]], 5 => [[20, 20, 60], [180, 180, 250]]] as $n => [$back, $front]) {
        bpt_image($report . '/composer-photo-' . $n . '.png', 80 + 20 * $n, 60, $back, $front);
    }
    $arguments = json_encode(['suite' => 'public', 'password' => BTS_OWNER_PASSWORD, 'commenterPassword' => BPT_COMMENTER_PASSWORD, 'files' => $report]);
    $status = bts_command(['node', __DIR__ . '/script-loading-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome ran the public page checks')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
    $stored = bts_run($site, <<<'PHP'
        // A trashed post's row holds its slug with a mark after it.
        $post = static fn(string $slug): array => $pdo->query('SELECT status, content_body FROM `' . $prefix . "posts` WHERE post_type = 'stream' AND (slug = " . $pdo->quote($slug) . ' OR slug LIKE ' . $pdo->quote($slug . '~trash~%') . ')')->fetch(PDO::FETCH_ASSOC) ?: [];
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $photos = json_decode((string)$pdo->query('SELECT profile_photos_json FROM `' . $prefix . 'user_profiles` WHERE user_id = ' . $owner)->fetchColumn(), true) ?: [];
        $composed = $pdo->query('SELECT status, content_front_matter FROM `' . $prefix . "posts` WHERE post_type = 'stream' AND content_body LIKE '%Two photos from the composer.%'")->fetch(PDO::FETCH_ASSOC) ?: [];
        $gallery = (array)((json_decode((string)($composed['content_front_matter'] ?? ''), true) ?: [])['media_gallery'] ?? []);
        $original = $pdo->prepare('SELECT original_filename FROM `' . $prefix . 'media` WHERE public_path = ? OR CONCAT(\'/\', public_path) = ?');
        $originals = [];
        foreach ($gallery as $path) {
            $original->execute([$path, $path]);
            $originals[] = (string)$original->fetchColumn();
        }
        bts_out([
            'plain' => $post('plain-note'),
            'long' => $post('long-read'),
            'quote' => $post('quote-note'),
            'photos' => array_map(static fn(array $photo): string => (string)($photo['alt'] ?? ''), $photos),
            'composed' => ['status' => $composed['status'] ?? '', 'originals' => $originals],
        ]);
        PHP);

    // A signed-out visitor downloads no composer or editor code (Work 65G).
    $visitorScripts = [];
    foreach (['home' => 'Home', 'post' => 'A Stream Post', 'page' => 'A Page'] as $key => $label) {
        $visitorScripts[$label] = array_map(static fn(array $script): string => $script['path'] . ' (' . $script['bytes'] . ' bytes)', (array)($result['visitor'][$key] ?? []));
    }
    // In any order: Chrome reports each script as its download ends.
    $visitorPaths = array_map(static function (array $scripts): array {
        $paths = array_map(static fn(string $script): string => strtok($script, ' '), $scripts);
        sort($paths);
        return $paths;
    }, $visitorScripts);
    bts_check($visitorPaths === array_fill_keys(['Home', 'A Stream Post', 'A Page'], ['assets/shared.js', 'assets/stream.js']),
        "A signed-out visitor's Home, Stream Post and Page load assets/shared.js and assets/stream.js and no other script: no composer or editor code (" . bts_show($visitorScripts) . ')');
    // The owner's Home: Local Places loads when the composer opens.
    $places = (array)($result['places'] ?? []);
    $placesLoad = (array)($places['load'] ?? []);
    bts_check(in_array('assets/stream-owner.js', $placesLoad, true) && !in_array('assets/local-places.js', $placesLoad, true),
        "The owner's Home loads the owner's tools, assets/stream-owner.js, and not the Local Places picker, assets/local-places.js (" . implode(', ', $placesLoad) . ')');
    $placesOpened = (array)($places['opened'] ?? []);
    bts_check(($placesOpened['scripts'] ?? null) === ['assets/local-places.js'] && ($placesOpened['shown'] ?? false) === true && ($placesOpened['expanded'] ?? '') === 'true' && ($placesOpened['focus'] ?? '') === 'Add location',
        "A first press of the composer's Add location loads assets/local-places.js, then opens the picker, and focus stays on Add location (" . bts_show($placesOpened) . ')');
    $focused = (array)($places['focused'] ?? []);
    bts_check(($focused['before'] ?? null) === ['elements' => 0, 'ran' => false] && ($focused['after'] ?? null) === ['elements' => 1, 'ran' => true],
        "On Home, assets/local-places.js loads once focus moves into the composer, and not before (" . bts_show($focused) . ')');

    // Home: Load More, then Quick edit and Move to trash.
    $feed = (array)($result['feed'] ?? []);
    $first = (array)($feed['first'] ?? []);
    $loaded = (array)($feed['loaded'] ?? []);
    bts_check(in_array('/stream/quote-note/', $first, true) && !in_array('/stream/plain-note/', $first, true) && in_array('/stream/plain-note/', $loaded, true) && in_array('/stream/long-read/', $loaded, true), 'Home: Load More adds the next posts to the Stream (' . count($first) . ' → ' . count($loaded) . ' cards)');
    $quickEdit = (array)($feed['quickEdit'] ?? []);
    bts_check(!empty($quickEdit['opened']) && !empty($quickEdit['focused']) && !empty($quickEdit['contentHidden']), 'Quick edit opens on a card that Load More added, in place of its text and with focus in its text box (' . bts_show($quickEdit) . ')');
    bts_check(!empty($quickEdit['closed']) && ($quickEdit['text'] ?? '') === 'Edited after Load More.' && trim((string)($stored['plain']['content_body'] ?? '')) === 'Edited after Load More.', 'Quick edit saves a card that Load More added: the card shows the new text and the post stores it ("' . ($quickEdit['text'] ?? '') . '")');
    $escape = (array)($feed['escape'] ?? []);
    bts_check(!empty($escape['opened']) && !empty($escape['closed']) && !empty($escape['kept']) && !empty($escape['restored']), "Escape closes Quick edit on a first-page card without saving: the card shows its text again and the text box its saved value (" . bts_show($escape) . ')');
    $cancel = (array)($feed['cancel'] ?? []);
    bts_check(!empty($cancel['opened']) && !empty($cancel['closed']) && !empty($cancel['kept']), 'Cancel closes Quick edit on a first-page card without saving: the card shows its text again (' . bts_show($cancel) . ')');
    bts_check(($escape['focus'] ?? '') === 'actions toggle' && ($cancel['focus'] ?? '') === 'actions toggle' && ($quickEdit['focus'] ?? '') === 'actions toggle',
        "Escape, Cancel and Save give focus back to the post actions toggle of the card, as the closed menu's Quick edit button cannot take it (" . bts_show(['Escape' => $escape['focus'] ?? null, 'Cancel' => $cancel['focus'] ?? null, 'Save' => $quickEdit['focus'] ?? null]) . ')');
    $trash = (array)($feed['trash'] ?? []);
    $trashQuestion = 'Move this post to Trash? You can restore it from Admin.';
    bts_check(($trash['question'] ?? '') === $trashQuestion && !empty($trash['kept']), 'Move to trash on a card that Load More added asks "' . $trashQuestion . '", and declining keeps the card (asked "' . ($trash['question'] ?? '') . '")');
    $confirmed = (array)($trash['confirmed'] ?? []);
    bts_check(($confirmed['question'] ?? '') === $trashQuestion && !empty($confirmed['removed']) && !empty($confirmed['stayed']) && ($confirmed['announcement'] ?? '') === 'Post moved to Trash.' && ($stored['long']['status'] ?? '') === 'trash',
        'Confirming Move to trash removes the loaded card in place, announces "Post moved to Trash." and moves the post to Trash (' . bts_show($confirmed) . '; status ' . ($stored['long']['status'] ?? '') . ')');
    $firstTrash = (array)($feed['firstTrash'] ?? []);
    bts_check(($firstTrash['question'] ?? '') === $trashQuestion && !empty($firstTrash['kept']) && ($stored['quote']['status'] ?? '') === 'published', 'Move to trash on a first-page card asks first, and declining keeps the card and the post (' . bts_show($firstTrash) . ')');
    $menu = (array)($result['menu'] ?? []);
    bts_check(($menu['popover'] ?? '') === 'stayed', 'A click inside an open post actions menu does not open the post (' . ($menu['popover'] ?? 'not run') . ')');
    bts_check(($menu['blank'] ?? '') === '/stream/quote-note/', "A click on a blank part of the same card opens the post (" . ($menu['blank'] ?? 'not run') . ')');

    // The Profile editor.
    $profile = (array)($result['profile'] ?? []);
    $links = (array)($profile['links'] ?? []);
    bts_check(($links['initial']['rows'] ?? 0) === 2 && ($links['added']['rows'] ?? 0) === 3 && ($links['added']['focus'] ?? '') === 'row 3 profile_links[label][]' && empty($links['added']['disabled']) && ($links['added']['limit'] ?? '') === '',
        'Profile links: Add Link adds an empty row and moves focus to its label (' . bts_show([$links['initial'] ?? null, $links['added'] ?? null]) . ')');
    bts_check(($links['full']['max'] ?? '') === '8' && ($links['full']['rows'] ?? 0) === 8 && !empty($links['full']['disabled']) && ($links['full']['limit'] ?? '') === 'Maximum of 8 links reached.', 'Profile links: Add Link stops at eight links, where it is disabled and "Maximum of 8 links reached." shows (' . bts_show($links['full'] ?? null) . ')');
    bts_check(($links['removed']['rows'] ?? 0) === 7 && isset($links['removed']['disabled']) && empty($links['removed']['disabled']) && ($links['removed']['limit'] ?? 'shown') === '' && ($links['removed']['focus'] ?? '') === 'add', 'Profile links: Remove takes a row away, enables Add Link again and moves focus to it (' . bts_show($links['removed'] ?? null) . ')');
    $starter = (array)($profile['starter'] ?? []);
    bts_check(($starter['links']['rows'] ?? 0) === 1 && !empty($starter['links']['blank']) && ($starter['links']['afterAdd'] ?? 0) === 1 && ($starter['links']['focus'] ?? '') === 'profile_links[label][]' && ($starter['links']['afterFilled'] ?? 0) === 2,
        'Profile links: with no saved links, Add Link moves focus into the one blank row instead of adding another, and adds a row once it is filled (' . bts_show($starter['links'] ?? null) . ')');
    $featured = (array)($profile['featured'] ?? []);
    $rows = (array)($featured['rows'] ?? []);
    $stream = ['type' => 'stream', 'list' => 'profile-featured-stream-options', 'placeholder' => 'published-post-slug', 'titleRequired' => false, 'titlePlaceholder' => 'Optional custom title'];
    $pageFields = ['type' => 'page', 'list' => 'profile-featured-page-options', 'placeholder' => 'published-page-slug', 'titleRequired' => false, 'titlePlaceholder' => 'Optional custom title'];
    $external = ['type' => 'external', 'list' => '', 'placeholder' => 'https://example.com', 'titleRequired' => true, 'titlePlaceholder' => 'Title shown on your Profile'];
    bts_check($rows === [$stream, $pageFields, $external], "Featured work: each item's target and title fields follow its type when the editor opens (" . bts_show($rows) . ')');
    bts_check(($featured['changed'] ?? null) === ['stream' => $stream, 'page' => $pageFields, 'external' => $external], "Featured work: changing an item's type changes its target suggestions, placeholder and whether a title is required (" . bts_show($featured['changed'] ?? null) . ')');
    $added = (array)($featured['added'] ?? []);
    bts_check(($featured['initial']['rows'] ?? 0) === 3 && ($added['max'] ?? '') === '4' && ($added['rows'] ?? 0) === 4 && ($added['focus'] ?? '') === 'row 4 featured_items[type][]' && ($added['fields'] ?? null) === array_replace($external, ['titleRequired' => false]) && !empty($added['disabled']) && ($added['limit'] ?? '') === 'Featured work is limited to four items.',
        'Featured work: Add featured item adds an external link item with focus on its type, and at four items is disabled with "Featured work is limited to four items." (' . bts_show($added) . ')');
    bts_check(($featured['removed']['rows'] ?? 0) === 3 && isset($featured['removed']['disabled']) && empty($featured['removed']['disabled']) && ($featured['removed']['limit'] ?? 'shown') === '' && ($featured['removed']['focus'] ?? '') === 'add', 'Featured work: Remove takes an item away and enables Add featured item again, with focus on it (' . bts_show($featured['removed'] ?? null) . ')');
    bts_check(($starter['featured']['rows'] ?? 0) === 1 && ($starter['featured']['afterAdd'] ?? 0) === 1 && ($starter['featured']['focus'] ?? '') === 'featured_items[target][]' && ($starter['featured']['afterFilled'] ?? 0) === 2,
        'Featured work: with no saved items, Add featured item moves focus into the one blank item instead of adding another, and adds one once it is filled (' . bts_show($starter['featured'] ?? null) . ')');
    // Saved in Chrome, whose own check of the form comes before the server's.
    foreach (['owner' => 'the owner', 'robin' => 'a commenter'] as $who => $as) {
        $saving = (array)($profile['saving'][$who] ?? []);
        $sent = ['sent' => true, 'missing' => ''];
        bts_check_same($saving['headline'] ?? null, $sent + ['headline' => 'Saved with no Featured work, ' . $who, 'items' => 0], 'With no Featured work, ' . $as . ' changes Headline and presses Save Profile: the page then');
        bts_check_same($saving['address'] ?? null, ['sent' => false, 'missing' => 'featured_items[title][]'], 'With an address and no title, ' . $as . ' is asked by Chrome');
        bts_check_same($saving['back'] ?? null, ['typed' => 'https://example.org/work', 'sent' => false, 'missing' => 'featured_items[title][]'], 'After another page and Back, with the address Chrome put back, ' . $as . ' is asked again');
        bts_check_same($saving['required'] ?? null, ['description' => true, 'spaces' => false, 'stream' => false, 'external' => true, 'cleared' => false], 'Whether the title is required for ' . $as . ' as the row is filled, changed and emptied');
        bts_check_same($saving['cleared'] ?? null, $sent + ['headline' => 'Saved with no Featured work, ' . $who, 'items' => 0], 'With the address taken out again, ' . $as . ' saves: the page then');
        bts_check_same($saving['titled'] ?? null, $sent + ['headline' => 'Saved with no Featured work, ' . $who, 'items' => 1], 'With an address and a title, ' . $as . ' saves: the page then');
    }
    $photos = (array)($profile['photos'] ?? []);
    $violet = 'A violet evening';
    $golden = 'A golden morning';
    $teal = 'A teal afternoon';
    $photoFocus = (array)($photos['focus'] ?? []);
    bts_check(($photoFocus['top'] ?? null) === ['control' => 'Move down', 'row' => 0, 'photo' => $golden, 'disabled' => false]
        && ($photoFocus['back'] ?? null) === ['control' => 'Move down', 'row' => 1, 'photo' => $golden, 'disabled' => false]
        && ($photoFocus['bottom'] ?? null) === ['control' => 'Move up', 'row' => 2, 'photo' => $golden, 'disabled' => false]
        && ($photoFocus['order'] ?? null) === [$violet, $golden, $teal],
        'Profile photos: after a move, focus stays on the button pressed, and when the move takes the photo to the top or the bottom it goes to the row\'s other move button (' . bts_show($photoFocus) . ')');
    bts_check(($photos['initial']['photos'] ?? null) === [$violet, $golden, $teal] && ($photos['initial']['up'] ?? null) === [true, false, false] && ($photos['initial']['down'] ?? null) === [false, false, true]
        && ($photos['down']['photos'] ?? null) === [$golden, $violet, $teal] && ($photos['up']['photos'] ?? null) === [$golden, $teal, $violet] && ($photos['up']['up'] ?? null) === [true, false, false] && ($photos['up']['down'] ?? null) === [false, false, true],
        'Profile photos: Move down and Move up reorder the photos, and the first and last cannot move further (' . bts_show([$photos['initial']['photos'] ?? null, $photos['down']['photos'] ?? null, $photos['up']['photos'] ?? null]) . ')');
    bts_check(($photos['removed']['photos'] ?? null) === [$golden, $teal] && ($photos['removed']['removals'] ?? null) === ['tour-photo-1.png'] && ($photos['removed']['focus'] ?? '') === 'add', 'Profile photos: Remove takes a photo away, marks its file for removal and moves focus to Add Photo (' . bts_show($photos['removed'] ?? null) . ')');
    bts_check(($photos['added']['photos'] ?? null) === [$golden, $teal, '(new)'] && empty($photos['added']['disabled']) && ($photos['full']['max'] ?? '') === '4' && ($photos['full']['photos'] ?? null) === [$golden, $teal, '(new)', '(new)'] && !empty($photos['full']['disabled']) && ($photos['full']['limit'] ?? '') === 'Profile photos are limited to four images.',
        'Profile photos: Add Photo adds empty photo rows up to four, then is disabled with "Profile photos are limited to four images." (' . bts_show([$photos['added']['photos'] ?? null, $photos['full'] ?? null]) . ')');
    // At its limit each Add button is hidden, where the limit message shows,
    // and Chrome does not draw it; below the limit it is drawn again.
    $addButtons = [];
    foreach (['Add Link' => [$links['added'] ?? [], $links['full'] ?? [], $links['removed'] ?? []], 'Add featured item' => [$featured['initial'] ?? [], $added, $featured['removed'] ?? []], 'Add Photo' => [$photos['added'] ?? [], $photos['full'] ?? [], $photos['saving'] ?? []]] as $name => [$below, $full, $after]) {
        $addButtons[$name] = [($below['addShown'] ?? null) === true ? 'drawn' : 'not drawn', ($full['addShown'] ?? null) === false ? 'not drawn at the limit' : 'drawn at the limit', ($after['addShown'] ?? null) === true ? 'drawn again' : 'not drawn again'];
    }
    bts_check($addButtons === array_fill_keys(['Add Link', 'Add featured item', 'Add Photo'], ['drawn', 'not drawn at the limit', 'drawn again']),
        "The Profile editor's Add buttons are not drawn at their limits, where the limit message shows, and are drawn below them (" . bts_show($addButtons) . ')');
    bts_check(($photos['saving']['photos'] ?? null) === [$golden, $teal] && ($stored['photos'] ?? null) === [$golden, $teal], 'Saving the Profile stores its photos in the new order, without the removed one (' . implode(', ', (array)($stored['photos'] ?? [])) . ')');

    // The photo viewer.
    $viewer = (array)($result['viewer'] ?? []);
    $viewerLinks = (array)($viewer['links'] ?? []);
    $opened = (array)($viewer['opened'] ?? []);
    $grid = array_values((array)($viewer['grid'] ?? []));
    $sideBySide = false;
    foreach ($grid as $index => $box) {
        foreach (array_slice($grid, $index + 1) as $other) {
            $sideBySide = $sideBySide || (($box['width'] ?? 0) > 100 && ($other['top'] ?? null) === ($box['top'] ?? -1) && ($other['left'] ?? 0) >= ($box['left'] ?? 0) + ($box['width'] ?? 0));
        }
    }
    bts_check(count($grid) === 3 && $sideBySide, "The Profile's photos form a gallery grid: photos sit side by side, not stacked (" . bts_show($grid) . ')');
    bts_check(count($viewerLinks) === 3 && ($opened['hidden'] ?? true) === false && ($opened['status'] ?? '') === 'Photo 2 of 3' && ($opened['src'] ?? '') !== '' && str_ends_with((string)($viewerLinks[1]['href'] ?? '-'), (string)($opened['src'] ?? '')) && ($opened['alt'] ?? '') === $golden && !empty($opened['loaded']) && ($opened['focus'] ?? '') === 'Close photo viewer',
        'Profile photos: clicking the second photo opens it in the photo viewer ("Photo 2 of 3", its full image and alt text) with focus on Close photo viewer (' . bts_show([$opened['status'] ?? null, $opened['src'] ?? null, $opened['alt'] ?? null, $opened['focus'] ?? null]) . ')');
    $steps = [($viewer['next']['status'] ?? ''), ($viewer['wrapped']['status'] ?? ''), ($viewer['back']['status'] ?? ''), ($viewer['previous']['status'] ?? '')];
    bts_check($steps === ['Photo 3 of 3', 'Photo 1 of 3', 'Photo 3 of 3', 'Photo 2 of 3'] && ($viewer['wrapped']['alt'] ?? '') === $violet, 'The photo viewer moves through the Profile\'s photos with the arrow keys and Previous photo, wrapping at the ends (' . implode(' → ', $steps) . ')');
    bts_check(($viewer['escaped']['hidden'] ?? false) === true && !empty($viewer['escaped']['returned']) && empty($viewer['escaped']['open']) && ($viewer['escaped']['src'] ?? 'x') === '', 'Escape closes the photo viewer and gives focus back to the photo\'s link (' . bts_show([$viewer['escaped']['hidden'] ?? null, $viewer['escaped']['returned'] ?? null]) . ')');
    bts_check(($viewer['closed']['hidden'] ?? false) === true && !empty($viewer['closed']['returned']), 'Close photo viewer closes it and gives focus back to the photo\'s link (' . bts_show([$viewer['closed']['hidden'] ?? null, $viewer['closed']['returned'] ?? null]) . ')');
    bts_check(($opened['position'] ?? '') === 'fixed' && ($opened['box'] ?? null) === [0, 0, 1440, 900] && !empty($opened['covers']) && ($opened['close']['name'] ?? '') === 'Close photo viewer' && ($opened['close']['box'] ?? null) === [1380, 16, 44, 44] && !empty($opened['close']['onTop']),
        'The photo viewer covers the whole viewport above the page, with its 44-pixel Close button on top in the top right corner (' . bts_show([$opened['box'] ?? null, $opened['close'] ?? null]) . ')');
    bts_check(!empty($opened['open']) && ($opened['overflow'] ?? '') === 'hidden' && !empty($opened['rootOpen']) && ($opened['rootOverflow'] ?? '') === 'hidden'
        && isset($viewer['escaped']['open'], $viewer['escaped']['rootOpen']) && empty($viewer['escaped']['open']) && empty($viewer['escaped']['rootOpen']) && ($viewer['escaped']['overflow'] ?? 'hidden') !== 'hidden' && ($viewer['escaped']['rootOverflow'] ?? 'hidden') !== 'hidden',
        "While the photo viewer is open the body and the root element are marked stream-media-viewer-open with overflow hidden, and closing the viewer clears all four (" . bts_show(['open' => [$opened['overflow'] ?? null, $opened['rootOverflow'] ?? null], 'closed' => [$viewer['escaped']['overflow'] ?? null, $viewer['escaped']['rootOverflow'] ?? null]]) . ')');
    $scroll = (array)($viewer['scroll'] ?? []);
    bts_check(isset($scroll['open']['before'], $scroll['open']['after'], $scroll['closed']['before'], $scroll['closed']['after']) && $scroll['open']['after'] === $scroll['open']['before'] && ($scroll['open']['room'] ?? 0) > 240 && $scroll['closed']['after'] > $scroll['closed']['before'],
        "The mouse wheel over a post's open photo viewer leaves the page where it is, and scrolls the page once the viewer is closed (" . bts_show($scroll) . ')');
    $controllers = (array)($viewer['controllers'] ?? []);
    bts_check(($controllers['before'] ?? 0) === 1 && ($controllers['after'] ?? 0) === 1 && ($controllers['viewers'] ?? 0) === 1, 'Loading assets/stream.js a second time adds no second photo viewer or controller (' . bts_show($controllers) . ')');
    bts_check(($viewer['post']['status'] ?? '') === 'Photo 1 of 3' && ($viewer['post']['hidden'] ?? true) === false, "A Stream Post's gallery opens in the photo viewer as one set (" . ($viewer['post']['status'] ?? '') . ')');

    // The composer's photos.
    $composer = (array)($result['composer'] ?? []);
    bts_check(($composer['input'] ?? null) === ['name' => 'stream_media[]', 'multiple' => true, 'max' => '4'], "The composer's photo input is stream_media[], takes several files and allows four (" . bts_show($composer['input'] ?? null) . ')');
    bts_check(($composer['five'] ?? null) === ['text' => 'Choose no more than 4 photos.', 'error' => true, 'files' => 0], 'The composer refuses five photos with "Choose no more than 4 photos." and keeps none (' . bts_show($composer['five'] ?? null) . ')');
    $three = (array)($composer['three'] ?? []);
    $previewed = count($three) === 3;
    foreach ($three as $index => $item) {
        $previewed = $previewed && str_starts_with((string)$item['src'], 'blob:') && $item['loaded'] === true && $item['name'] === 'composer-photo-' . ($index + 1) . '.png' && $item['type'] === 'Photo ' . ($index + 1) . ' of 3';
    }
    bts_check($previewed, 'The composer previews three chosen photos from blob: URLs that load, numbered in order (' . bts_show($three) . ')');
    $removed = (array)($composer['removed'] ?? []);
    $remaining = (array)($removed['items'] ?? []);
    $fresh = count($remaining) === 2 && !in_array($remaining[0]['src'] ?? '', array_column($three, 'src'), true) && !in_array($remaining[1]['src'] ?? '', array_column($three, 'src'), true)
        && str_starts_with((string)($remaining[0]['src'] ?? ''), 'blob:') && !empty($remaining[0]['loaded']) && !empty($remaining[1]['loaded']);
    bts_check($fresh && ($removed['files'] ?? null) === ['composer-photo-1.png', 'composer-photo-3.png'] && ($composer['earlier'] ?? null) === ['revoked', 'revoked', 'revoked'] && !empty($removed['focus']),
        "Removing a photo revokes the previews' earlier blob: URLs, shows the other two from new ones that load, keeps them in the input and gives it focus (" . bts_show([$composer['earlier'] ?? null, $removed['files'] ?? null]) . ')');
    bts_check(($composer['moved']['files'] ?? null) === ['composer-photo-3.png', 'composer-photo-1.png'] && array_column((array)($composer['moved']['items'] ?? []), 'name') === ['composer-photo-3.png', 'composer-photo-1.png'], 'Move photo right reorders the chosen photos and their previews (' . bts_show($composer['moved']['files'] ?? null) . ')');
    bts_check(($composer['after'] ?? '') !== '' && ($stored['composed']['status'] ?? '') === 'published' && ($stored['composed']['originals'] ?? null) === ['composer-photo-3.png', 'composer-photo-1.png'], 'Posting from the composer publishes a Stream Post with the two photos in the chosen order (' . bts_show($stored['composed'] ?? null) . ')');
    $sources = (array)($composer['sources'] ?? []);
    bts_check(($sources['data'] ?? '') === 'loads' && ($sources['refused'] ?? null) === [] && $previewed, "The page's Content Security Policy allows images from data:, blob:, https: and http: addresses: a data: image and the blob: previews load, and no image address is refused (" . bts_show($sources) . ')');
    $violations = (array)($result['violations'] ?? []);
    bts_check($violations === [], 'Chrome reports no Content Security Policy violation on the public pages' . ($violations === [] ? '' : ': ' . implode(' | ', array_slice($violations, 0, 3))));
    $errors = (array)($result['errors'] ?? []);
    bts_check($errors === [], 'Chrome reports no script error or failed step on the public pages' . ($errors === [] ? '' : ': ' . implode(' | ', array_slice($errors, 0, 5))));
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_section('Load More skips nothing (Work 93)', static function () use ($source): void {
    if (!bts_node_module('playwright-core')) {
        return;
    }
    $site = bts_site_start(['source' => $source, 'config' => ['stream_posts_per_page' => '5']]);
    // Publishes and removes posts, by their addresses, while a page is open.
    $change = bts_site($site)['root'] . '/bts-change.php';
    file_put_contents($change, <<<'PHP'
        <?php
        if (PHP_SAPI !== 'cli') { exit; }
        require __DIR__ . '/_bonumark_stream/app/renderer.php';
        $changes = json_decode($argv[1], true);
        $pdo = bms_db();
        $posts = bms_table('posts');
        foreach ($changes['publish'] ?? [] as $slug => $time) {
            // new-1 to new-10, each a little newer than the one before.
            [$slug, $time] = is_int($slug) ? [$time, gmdate('Y-m-d H:i:s', 1790000000 + 60 * (int)substr($time, 4))] : [$slug, $time];
            bms_upsert_database_content(['slug' => $slug, 'title' => $slug, 'description' => '', 'body' => 'By the harbor, ' . $slug . '.', 'date' => substr($time, 0, 10)], 'published', $slug . '.md', 1);
            $id = (int)$pdo->lastInsertId() ?: (int)$pdo->query("SELECT id FROM {$posts} WHERE slug = " . $pdo->quote($slug))->fetchColumn();
            $pinned = in_array($slug, ['more-07', 'more-12'], true) ? ", is_pinned = 1, pinned_at = '2026-06-01 10:00:00'" : '';
            $pdo->prepare("UPDATE {$posts} SET published_at = ?, created_at = ?{$pinned} WHERE id = ?")->execute([$time, $time, $id]);
            bms_stream_sort_key_refresh($id);
        }
        foreach ($changes['trash'] ?? [] as $slug) {
            $pdo->prepare("UPDATE {$posts} SET status = 'trash', slug = CONCAT(slug, '~trash~1') WHERE slug = ?")->execute([$slug]);
        }
        foreach ($changes['delete'] ?? [] as $slug) {
            $pdo->prepare("DELETE FROM {$posts} WHERE slug = ?")->execute([$slug]);
        }
        PHP);
    $first = [];
    for ($n = 1; $n <= 14; $n++) {
        $first[sprintf('more-%02d', $n)] = gmdate('Y-m-d H:i:s', 1780000000 - $n * 600);
    }
    foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l'] as $letter) {
        $first['same-' . $letter] = '2026-05-01 12:00:00';
    }
    $first += ['old-1' => '2026-04-01 12:00:00', 'old-2' => '2026-03-01 12:00:00'];
    bts_command([PHP_BINARY, $change, (string)json_encode(['publish' => $first])], sys_get_temp_dir() . '/bms-more-seed.log');

    $report = sys_get_temp_dir() . '/bms-load-more-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $status = bts_command(['node', __DIR__ . '/script-loading-browser-test.cjs', bts_site($site)['base'], (string)json_encode(['suite' => 'more', 'change' => $change]), $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && ($result['errors'] ?? null) === [] && ($result['violations'] ?? null) === [], 'Chrome ran the Load More checks (' . bts_show($result['errors'] ?? null) . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
    $steps = (array)($result['steps'] ?? []);
    $last = static fn(string $step): array => (array)(($steps[$step]['pressed'] ?? []) === [] ? [] : $steps[$step]['pressed'][count($steps[$step]['pressed']) - 1]);
    $numbers = static fn(int $from, int $to, array $without = []): array => array_values(array_diff(array_map(static fn(int $n): string => sprintf('more-%02d', $n), range($from, $to)), $without));
    $pinned = ['more-12', 'more-07'];
    // One second's posts stand by their file names, the last first.
    $same = array_map(static fn(string $letter): string => 'same-' . $letter, ['l', 'k', 'j', 'i', 'h', 'g', 'f', 'e', 'd', 'c', 'b', 'a']);
    $old = ['old-1', 'old-2'];
    $gone = ['more-02', 'more-03', 'more-04', 'more-05'];

    bts_check_same($steps['still']['opened'] ?? null, array_merge($pinned, $numbers(1, 5)), 'Home opens with the pinned posts and the newest five');
    bts_check_same($last('still')['cards'] ?? null, array_merge($pinned, $numbers(1, 14, $pinned), $same, $old), 'Load More to the end shows every post once');
    bts_check_same([$last('still')['label'] ?? null, $last('still')['said'] ?? null], ['No more posts', 'No more posts'], 'and then says there are no more');
    bts_check_same($last('removed')['cards'] ?? null, array_merge($pinned, $numbers(1, 14, $pinned), $same, $old), 'With four of the shown posts removed since, none after them is skipped');
    bts_check_same($last('published')['cards'] ?? null, array_merge($pinned, $numbers(1, 14, array_merge($pinned, $gone)), $same, $old), 'With a full page of posts published since, Load More goes on where the page ended');
    $numbered = (array)($steps['numbered'] ?? []);
    bts_check_same(array_slice((array)($numbered['pressed'][0]['cards'] ?? []), count((array)($numbered['opened'] ?? []))), ['more-01', 'more-06', 'more-08', 'more-09'], 'A page that asks by number, and gets only what it shows, goes on to the next page by itself');
    $network = (array)($steps['network'] ?? []);
    bts_check_same([$network['pressed'][0]['cards'] ?? null, $network['pressed'][0]['label'] ?? null, $network['pressed'][0]['said'] ?? null], [$network['opened'] ?? [], 'Load More', 'Unable to load more posts right now.'], 'An answer that isn\'t the site\'s adds nothing and leaves the button');
    bts_check_same(array_slice((array)($network['pressed'][1]['cards'] ?? []), count((array)($network['opened'] ?? []))), ['new-5', 'new-4', 'new-3', 'new-2', 'new-1'], 'and pressed again it goes on');
    $new = array_map(static fn(int $n): string => 'new-' . $n, range(10, 1));
    bts_check_same($last('beside')['cards'] ?? null, array_merge($pinned, $new, $numbers(1, 14, array_merge($pinned, $gone)), $same, $old), 'Pinned posts that a layout shows beside the feed come once');
    bts_check_same($last('search')['cards'] ?? null, array_merge($new, $numbers(1, 14, $gone), $same, $old), 'In a search, with two of its first results removed since, none is skipped');
    $second = (array)($last('second')['cards'] ?? []);
    bts_check_same(array_values(array_filter($second, static fn(string $slug): bool => str_starts_with($slug, 'same-') || str_starts_with($slug, 'old-'))), array_merge($same, $old), 'Among many posts of one second, with the last shown one deleted since, none is skipped and each comes once');

    // Asked for in other ways.
    $visitor = [];
    $slugs = static function (string $address) use ($site, &$visitor): array {
        $answer = bts_request($site, $address, $visitor);
        preg_match_all('#data-stream-card data-stream-url="[^"]*/stream/([^/"]+)/"#', $answer['body'], $matches);
        return $matches[1];
    };
    $second = $slugs('/index.php?__bonumark_route=stream&stream_page=2');
    bts_check(count($second) === 5 && $slugs('/stream/page/2/') === $second && $slugs('/?stream_page=2') === $second, 'The address of a page shows the same page as before (' . implode(', ', $second) . ')');
    bts_check($slugs('/index.php?__bonumark_route=stream&stream_page=2&after=anything') === $second && $slugs('/index.php?__bonumark_route=stream&stream_page=2&after[]=1') === $second, 'and so it does with words for the post to go on after');
    $home = bts_request($site, '/', $visitor)['body'];
    preg_match('#<a href="([^"]*)" data-load-more-url="([^"]*)"#', $home, $link);
    bts_check_same(html_entity_decode($link[1] ?? ''), '/index.php?__bonumark_route=stream&stream_page=2', 'Without JavaScript the link opens the page by its number');
    $longest = str_replace('stream_page=2', 'stream_page=' . PHP_INT_MAX, html_entity_decode($link[2] ?? ''));
    bts_check(str_contains($longest, '&after=') && bts_request($site, $longest, $visitor)['status'] === 200, 'A page number of any length opens a page');
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_finish('Script loading test');
