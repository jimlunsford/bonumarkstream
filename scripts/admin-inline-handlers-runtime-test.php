<?php
/**
 * Admin inline handlers: HTTP and browser regression test (Work 51).
 *
 * The Admin's Content Security Policy blocks inline event handlers, so a
 * handler written as an on*= attribute never runs. A disposable install
 * holds a Stream Post, a draft, a Page, a media item, a Commenter, a comment,
 * a revision, and a Local Place, and the owner opens every Admin screen in
 * admin/ over loopback HTTP. No rendered screen may carry an on*= attribute.
 *
 * Chrome then checks, under the real policy, the behavior those attributes
 * used to carry and the shared form[data-confirm] listener in admin.js:
 * Admin → Analytics changes range when the range menu changes; Deactivate
 * Account in Admin → Accounts asks first and does nothing when declined; the
 * account editor's Delete Account, which no listener served before, asks
 * first; deleting a post or a Page for good asks first, saying how many; and
 * no screen it opens reports a policy violation.
 *
 * BMS_ADMIN_HANDLERS_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_ADMIN_HANDLERS_TEST_SOURCE') ?: dirname(__DIR__);

/** The tags of $html that carry an inline event handler attribute. */
function handlers_inline_attributes(string $html): array
{
    preg_match_all('/<[a-z][a-z0-9-]*\b[^>]*?\son[a-z]+\s*=\s*["\'][^>]*>/i', $html, $matches);
    return array_map(static fn(string $tag): string => strlen($tag) > 160 ? substr($tag, 0, 160) . '…' : $tag, $matches[0]);
}

bts_section('Every Admin screen', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $ids = bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, '', ?, '{}', ?, ?, ?, NULL, '2026-01-05', NULL, 'x', UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?)");
        $post->execute([$owner, 'Scan post', 'scan-post', 'published', 'stream', "\nA published post.\n", 'Stream', 'stream', 'content/published/scan-post.md', gmdate('Y-m-d H:i:s')]);
        $postId = (int)$pdo->lastInsertId();
        $post->execute([$owner, 'Scan draft', 'scan-draft', 'draft', 'stream', "\nA draft.\n", 'Stream', 'stream', 'content/drafts/scan-draft.md', null]);
        $post->execute([$owner, 'Scan page', 'scan-page', 'published', 'page', "\nA Page.\n", 'Page', 'page', 'content/pages/published/scan-page.md', gmdate('Y-m-d H:i:s')]);
        $pageId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('scanreader', 'Scan Reader', 'scanreader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash('Scan-Reader-Pass-51!', PASSWORD_DEFAULT)]);
        $reader = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, parent_id, body, status, ip_hash, user_agent_hash, created_at, updated_at, approved_at) VALUES ('scan-post', ?, ?, NULL, 'A comment to moderate.', 'pending', '', '', UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL)")
            ->execute([$postId, $reader]);
        $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'scan-post', 'Scan post', 'published', 'scan-post.md', 'content/revisions/scan-post/1.md', ?, '{}', 'database', 'x', ?, UTC_TIMESTAMP())")
            ->execute([$postId, "\nAn earlier version.\n", $owner]);
        $revision = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES ('Scan Cafe', 'cafe', 'Downtown', 'Phoenix', 'Arizona', 'US', 33.4484, -112.0740, 'area', NOW(), NOW())")->execute();
        bts_out(['post' => $postId, 'page' => $pageId, 'reader' => $reader, 'revision' => $revision, 'place' => (int)$pdo->lastInsertId()]);
        PHP);
    $owner = bts_login($site);

    // A real media item, uploaded through Admin → Media.
    $image = imagecreatetruecolor(8, 8);
    ob_start();
    imagepng($image);
    $png = (string)ob_get_clean();
    $form = bts_request($site, '/admin/media-upload.php', $owner);
    $uploaded = bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => bts_token($form['body']), 'alt_text' => 'Scan image'], ['files' => ['media_file' => ['scan.png', 'image/png', $png]]]);
    preg_match('/id=(\d+)/', $uploaded['location'], $mediaId);

    // Admin addresses a Stream Post or a Page by its id (Work 65F).
    $parameters = [
        'edit.php' => '?id=' . (int)$ids['post'],
        'page-edit.php' => '?id=' . (int)$ids['page'],
        'quick-edit.php' => '?id=' . (int)$ids['post'],
        'media-edit.php' => '?id=' . (int)($mediaId[1] ?? 0),
        'user-edit.php' => '?id=' . (int)$ids['reader'],
        'compare-revision.php' => '?id=' . (int)$ids['revision'],
        'revisions.php' => '?post_id=' . (int)$ids['post'],
        'place-edit.php' => '?id=' . (int)$ids['place'],
        'theme-details.php' => '?slug=default',
        'comments.php' => '?status=pending',
    ];
    // Screens first; endpoints that act on content last.
    $actions = ['delete.php', 'delete-permanent.php', 'page-delete.php', 'page-delete-permanent.php', 'page-publish.php', 'page-unpublish.php', 'page-restore.php', 'publish.php', 'unpublish.php', 'restore.php', 'restore-revision.php', 'pin.php', 'place-delete.php', 'stream-trash.php', 'theme-delete.php', 'send-to-followers.php', 'logout.php'];
    $files = array_map('basename', glob(bts_site($site)['root'] . '/admin/*.php') ?: []);
    $files = array_values(array_filter($files, static fn(string $file): bool => !str_starts_with($file, '_')));
    usort($files, static fn(string $a, string $b): int => [in_array($a, $actions, true), $a] <=> [in_array($b, $actions, true), $b]);

    $rendered = [];
    $found = [];
    foreach ($files as $file) {
        $response = bts_request($site, '/admin/' . $file . ($parameters[$file] ?? ''), $owner);
        // Endpoints that only act refuse a GET; they render no screen.
        if ($response['status'] !== 200 || !str_contains(strtolower(bts_header($response, 'Content-Type')), 'text/html')) {
            continue;
        }
        $rendered[] = $file;
        foreach (handlers_inline_attributes($response['body']) as $tag) {
            $found[] = $file . ': ' . $tag;
        }
    }
    $missing = array_values(array_diff(array_merge(array_keys($parameters), ['analytics.php', 'users.php', 'index.php', 'content.php', 'media.php', 'settings.php', 'tools.php', 'upgrade.php', 'import.php']), $rendered));
    bts_check(count($rendered) >= 45 && $missing === [], 'The owner opens every Admin screen (' . count($rendered) . ' of ' . count($files) . ' files render a screen; the rest only act' . ($missing === [] ? '' : '; not rendered: ' . implode(', ', $missing)) . ')');
    bts_check($found === [], 'No rendered Admin screen carries an inline event handler' . ($found === [] ? '' : ': ' . implode(' | ', $found)));

    // Two posts and a Page in Trash, for the questions before deleting.
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    foreach (['published' => (int)$ids['post'], 'draft' => (int)$ids['post'] + 1] as $type => $postId) {
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => $type, 'post_id' => (string)$postId]);
    }
    bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'post_id' => (string)(int)$ids['page']]);

    // Chrome, under the Admin's Content Security Policy.
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        bts_site_stop($site);
        return;
    }
    $report = sys_get_temp_dir() . '/bms-admin-handlers-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $status = bts_command(['node', __DIR__ . '/admin-inline-handlers-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, (string)(int)$ids['reader'], $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome ran the Admin checks')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
    $reader = bts_row($site, 'users', 'id = ?', [(int)$ids['reader']]);
    bts_check(($result['analytics_range'] ?? '') === '30d', 'Changing the Analytics range menu loads that range (range=' . ($result['analytics_range'] ?? 'none') . ')');
    bts_check(($result['deactivate_question'] ?? '') === 'Deactivate this commenter account?' && !empty($result['deactivate_declined_kept']), 'Deactivate Account asks first, and declining it leaves the account active');
    bts_check_same([$result['delete_question'] ?? '', $result['delete_question_reassign'] ?? ''], ['Delete this account? Its comment moves to Trash. Its other records go to the account chosen in the form.', 'Delete this account? Its comment stays on the site under the name of the account chosen in the form, which also gets its other records.'], 'Delete Account asks with what its comments\' choice does: Trash, which is chosen for a commenter, and the other');
    bts_check(($result['delete_question'] ?? '') !== '' && str_starts_with((string)$result['delete_question'], 'Delete this account?') && !empty($result['delete_declined_kept']), "The account editor's Delete Account asks first, and declining it keeps the account");
    bts_check((string)($reader['status'] ?? '') === 'inactive' && !empty($result['deactivate_accepted']), 'Accepting the Deactivate question deactivates the account (' . ($reader['status'] ?? 'missing') . ')');
    $stays = ' This cannot be undone. Older versions stay in Admin → Revisions, where you can delete them too.';
    foreach ([['trash_one', 'Permanently delete 1 post?', 'Delete permanently'], ['trash_bulk', 'Permanently delete 2 posts?', 'The bulk delete'], ['trash_empty', 'Permanently delete all 2 posts in Trash?', 'Empty Trash'],
        ['page_trash_one', 'Permanently delete 1 page?', 'A Page\'s Delete permanently'], ['page_trash_empty', 'Permanently delete 1 page in Page Trash?', 'Empty Page Trash']] as [$key, $question, $what]) {
        bts_check(($result[$key] ?? '') === $question . $stays, $what . ' asks first: ' . bts_show($result[$key] ?? null));
    }
    bts_check(($result['trash_kept'] ?? 0) === 2 && ($result['trash_after'] ?? -1) === 0, 'Declining keeps the posts, and accepting deletes them (' . bts_show([$result['trash_kept'] ?? null, $result['trash_after'] ?? null]) . ')');
    $violations = (array)($result['violations'] ?? []);
    bts_check($violations === [], 'Chrome reports no Content Security Policy violation on the screens it opened' . ($violations === [] ? '' : ': ' . implode(' | ', array_slice($violations, 0, 3))));
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_finish('Admin inline handlers test');
