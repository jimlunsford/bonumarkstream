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
        $screens[$file] = [
            'scripts' => loading_scripts($response['body']),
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

    // Chrome, under the Admin's Content Security Policy.
    $resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
        bts_site_stop($site);
        return;
    }
    $report = sys_get_temp_dir() . '/bms-script-loading-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $arguments = json_encode(['password' => BTS_OWNER_PASSWORD, 'media' => (int)($mediaId[1] ?? 0), 'revision' => (int)$ids['revision'], 'slug' => 'loading-post', 'post' => 'loading-post.md', 'page' => 'loading-page.md', 'place' => (int)$ids['place']]);
    $browser = proc_open(['node', __DIR__ . '/script-loading-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], [0 => ['pipe', 'r'], 1 => ['file', $report . '/browser.log', 'w'], 2 => ['file', $report . '/browser.log', 'a']], $pipes);
    fclose($pipes[0]);
    $status = proc_close($browser);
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
    $violations = (array)($result['violations'] ?? []);
    bts_check($violations === [], 'Chrome reports no Content Security Policy violation' . ($violations === [] ? '' : ': ' . implode(' | ', array_slice($violations, 0, 3))));
    $errors = (array)($result['errors'] ?? []);
    bts_check($errors === [], 'Chrome reports no script error or failed step' . ($errors === [] ? '' : ': ' . implode(' | ', array_slice($errors, 0, 5))));
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_finish('Script loading test');
