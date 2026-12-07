<?php
/**
 * Admin content HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Revisions (Work 62C): restoring a revision overwrites live content, so the
 * last part drives the Revisions screens as a browser does. Saving a
 * published post in the full editor keeps the text it replaced; Compare
 * marks the lines the revision and the current post share and the lines each
 * side alone has; requests that may not restore (no valid token, a
 * commenter, a visitor, a revision that does not exist) change nothing;
 * Restore Over Current puts the revision's text back on the same post, still
 * published at the same address, keeps the text it replaced as a new
 * revision first, and the public page shows the restored text; Restore as
 * Draft makes a new draft and leaves the published post alone; Restore Over
 * Current on a draft's revision restores that draft and leaves it a draft.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

/** Read submitted record identities rather than matching preview text or menus. */
function bms_content_test_record_slugs(string $html): array
{
    preg_match_all('/<input\b[^>]*name="selected\[\]"[^>]*value="([^"]+)"/', $html, $matches);
    $slugs = [];
    foreach ($matches[1] as $value) {
        $parts = explode('|', html_entity_decode($value, ENT_QUOTES, 'UTF-8'), 2);
        if (($parts[0] ?? '') !== 'trash') {
            $slugs[] = pathinfo($parts[1] ?? '', PATHINFO_FILENAME);
        }
    }
    return $slugs;
}

function bms_content_test_status(PDO $pdo, string $prefix, string $slug): string
{
    $statement = $pdo->prepare("SELECT status FROM `{$prefix}posts` WHERE slug=?");
    $statement->execute([$slug]);
    return (string)$statement->fetchColumn();
}

const RR_ORIGINAL = "Harbor line stays.\n\nOriginal tide line.";
const RR_EDITED = "Harbor line stays.\n\nEdited tide line.\n\nAdded lantern line.";
const RR_REWRITE = 'Draft rewrite line.';

/** The Stream posts with $slug, or a slug that starts with "$slug-revision-": id, status, slug, title, body, and file. */
function rr_posts(string $site, string $slug): array
{
    return (array)bts_run($site, <<<'PHP'
        $stmt = $pdo->prepare('SELECT id, status, slug, title, content_body, markdown_path FROM `' . $prefix . "posts` WHERE post_type = 'stream' AND (slug = ? OR slug LIKE ?) ORDER BY id");
        $stmt->execute([$arguments['slug'], $arguments['slug'] . '-revision-%']);
        bts_out($stmt->fetchAll(PDO::FETCH_ASSOC));
        PHP, ['slug' => $slug]);
}

/** The revisions kept for $slug, oldest first. */
function rr_revisions(string $site, string $slug): array
{
    return (array)bts_run($site, <<<'PHP'
        $stmt = $pdo->prepare('SELECT id, post_id, status, slug, content_body FROM `' . $prefix . 'revisions` WHERE slug = ? ORDER BY id');
        $stmt->execute([$arguments['slug']]);
        bts_out($stmt->fetchAll(PDO::FETCH_ASSOC));
        PHP, ['slug' => $slug]);
}

/** A body as the checks compare it: without the line breaks a save adds around it. */
function rr_text(mixed $body): string
{
    return trim(str_replace("\r\n", "\n", (string)$body));
}

/** The lines of a Compare screen, as [kind, text] pairs, without blank lines. */
function rr_diff(string $html): array
{
    preg_match_all('#<span class="diff-line (same|added|removed)">(.*?)</span>#s', $html, $matches, PREG_SET_ORDER);
    $lines = [];
    foreach ($matches as [, $kind, $text]) {
        $text = trim(html_entity_decode(substr($text, 2), ENT_QUOTES, 'UTF-8'));
        if ($text !== '') {
            $lines[] = [$kind, $text];
        }
    }
    return $lines;
}

/** Save a post through the full editor with a new body, as the editor form submits it. */
function rr_editor_save(string $site, array &$cookies, string $type, string $file, string $body): array
{
    $path = '/admin/edit.php?type=' . rawurlencode($type) . '&file=' . rawurlencode($file);
    $editor = bts_request($site, $path, $cookies);
    if ($editor['status'] !== 200) {
        throw new RuntimeException('The editor did not open ' . $file . ' (HTTP ' . $editor['status'] . ').');
    }
    $fields = bts_form_fields($editor['body'], 'name="body_markdown"');
    $fields['body_markdown'] = $body;
    $fields['stream_submit_action'] = 'save';
    return bts_request($site, $path, $cookies, $fields);
}

/**
 * Submit a restore form of Revisions -> View Content for $revisionId, with the
 * token that screen carries: 'current' is Restore Over Current, 'draft' is
 * Restore as Draft. $postedId posts another id with that token.
 */
function rr_restore(string $site, array &$cookies, int $revisionId, string $mode, ?string $postedId = null): array
{
    $screen = bts_request($site, '/admin/revisions.php?view=' . $revisionId, $cookies);
    $form = ['csrf_token' => bts_token($screen['body']), 'revision_id' => $postedId ?? (string)$revisionId];
    if ($mode === 'current') {
        $form['restore_mode'] = 'current';
    }
    return bts_request($site, '/admin/restore-revision.php', $cookies, $form);
}

/** The flash messages a screen shows. */
function rr_flash(string $html): string
{
    preg_match_all('#<div class="flash notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', strip_tags(implode(' ', $matches[0]))) ?? '');
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Content Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test', 'stream_published_at_utc_cutover' => '2025-01-01 00:00:00'],
    'accounts' => ['commenter' => 'commenter'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$sessions = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}

$owner =& $sessions['owner'];
$empty = bts_request($site, '/admin/content.php', $owner);
bts_expect($empty['status'] === 200 && str_contains($empty['body'], 'No posts in this view.'), 'Empty Content screen renders a useful empty state');
bts_expect((bool)array_filter(bts_links($empty['body']), static fn(array $link): bool => str_contains($link['href'], '?compose=1#stream-composer')), 'Empty state retains access to frontend creation');
$token = bts_token($empty['body']);

// Seed only this random-prefix disposable install. Fixed dates make sort and
// timezone assertions independent of the date on which CI runs.
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$fixtures = [
    ['alpha', 'drafts', 'Amber title marker', 'Description A', 'Older draft body.', '2026-01-01 08:00:00'],
    ['bravo', 'drafts', 'Second draft', 'Quartz description marker', 'Second draft body.', '2026-01-02 08:00:00'],
    ['charlie', 'scheduled', 'Scheduled fixture', 'Description C', 'Cobalt body marker.', '2026-01-03 08:00:00'],
    ['delta', 'published', 'Published fixture', 'Description D', 'Published body.', '2026-01-04 13:00:00'],
    ['echo-slugmarker', 'published', 'Pinned fixture', 'Description E', 'Pinned body.', '2026-01-05 13:00:00'],
    ['trash-fixture', 'drafts', 'Discarded draft', 'Description T', 'Trashed body.', '2026-01-06 08:00:00'],
    ['page-fixture', 'pages/drafts', 'Page must stay separate', 'Description P', 'Page body.', '2026-01-07 08:00:00'],
];
$scheduledUtc = (new DateTimeImmutable('+3 days', new DateTimeZone('UTC')))->setTime(18, 30)->format('Y-m-d H:i:s');
foreach ($fixtures as [$slug, $section, $title, $description, $body, $date]) {
    bms_upsert_database_content([
        'slug' => $slug, 'title' => $title, 'description' => $description,
        'body' => $body, 'date' => substr($date, 0, 10), 'stream_created_at' => $date,
        'scheduled_at' => $section === 'scheduled' ? $scheduledUtc : '',
    ], $section, $slug . '.md', $ownerId);
    $pdo->prepare("UPDATE `{$prefix}posts` SET created_at=?, published_at=CASE WHEN status='published' THEN ? ELSE NULL END WHERE slug=?")->execute([$date, $date, $slug]);
}
$pdo->exec("UPDATE `{$prefix}posts` SET is_pinned=1,pinned_at='2026-01-05 14:00:00' WHERE slug='echo-slugmarker'");
$trashed = bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'draft', 'file' => 'trash-fixture.md']);
bts_expect($trashed['status'] === 302, 'Record-specific Trash action accepts a valid draft');
$trashId = (int)$pdo->query("SELECT id FROM `{$prefix}trash` WHERE slug='trash-fixture'")->fetchColumn();
bts_expect($trashId > 0, 'Trash action retains a restorable record');

$list = bts_request($site, '/admin/content.php', $owner);
$filters = bts_links(bts_landmark($list['body'], 'content-filter'));
$filterText = array_map(static fn(array $link): string => preg_replace('/\s+/', ' ', $link['label']), $filters);
bts_expect($filterText === ['All 5', 'Drafts 2', 'Scheduled 1', 'Published 2', 'Pinned 1', 'Trash 1'], 'All six counts retain pinned posts within Published and All, excluding Pages and Trash');
$context = bts_links(bts_landmark($list['body'], 'admin-context-nav'));
foreach (['content.php', 'pages.php', 'places.php', 'analytics.php'] as $route) {
    bts_expect(in_array('/admin/' . $route, array_map(static fn(array $link): string => (string)parse_url($link['href'], PHP_URL_PATH), $context), true), 'Content retains contextual access to ' . $route);
}
bts_expect(str_contains($list['body'], 'id="bulk-content-form"') && str_contains($list['body'], 'form="bulk-content-form"'), 'Record checkboxes remain associated with the native bulk form');
bts_expect(str_contains($list['body'], 'name="q"') && str_contains($list['body'], 'name="sort"'), 'Search and sort are server-rendered controls');

$expected = [
    'all' => ['charlie', 'echo-slugmarker', 'delta', 'bravo', 'alpha'],
    'draft' => ['bravo', 'alpha'], 'scheduled' => ['charlie'],
    'published' => ['echo-slugmarker', 'delta'], 'pinned' => ['echo-slugmarker'],
];
$pages = [];
foreach ($expected as $status => $slugs) {
    $response = bts_request($site, '/admin/content.php?status=' . $status, $owner);
    bts_expect($response['status'] === 200 && bms_content_test_record_slugs($response['body']) === $slugs, ucfirst($status) . ' filter returns the expected records in preserved date order');
    $pages[$status] = $response['body'];
}
$trashPage = bts_request($site, '/admin/content.php?status=trash', $owner);
bts_expect(str_contains($trashPage['body'], 'value="trash|' . $trashId . '"') && !str_contains($trashPage['body'], 'file=alpha.md'), 'Trash filter exposes only the trash record');
bts_expect(str_contains($trashPage['body'], 'name="empty_trash"') && str_contains($trashPage['body'], 'value="restore"') && str_contains($trashPage['body'], 'value="delete_permanent"'), 'Trash retains empty, bulk restore and permanent-delete controls');
bts_expect(str_contains($pages['published'], 'Jan 4, 2026 8:00 AM'), 'Published UTC timestamp is displayed in the saved Indianapolis timezone');
bts_expect(str_contains($pages['scheduled'], 'Scheduled') && str_contains($pages['scheduled'], (new DateTimeImmutable($scheduledUtc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Indiana/Indianapolis'))->format('M j, Y g:i A')), 'Scheduled record displays its status and correct site-local publication time');

foreach (['AMBER' => 'alpha', 'quartz' => 'bravo', 'cobalt' => 'charlie', 'slugmarker' => 'echo-slugmarker'] as $query => $slug) {
    $response = bts_request($site, '/admin/content.php?q=' . rawurlencode(' ' . $query . ' '), $owner);
    bts_expect(bms_content_test_record_slugs($response['body']) === [$slug], 'Case-insensitive trimmed search includes ' . $query . ' from title, description, body or slug');
}
$response = bts_request($site, '/admin/content.php?status=draft&q=cobalt', $owner);
bts_expect(bms_content_test_record_slugs($response['body']) === [] && str_contains($response['body'], 'No '), 'No-match state respects both search and status');
$response = bts_request($site, '/admin/content.php?status=draft&sort=date_asc', $owner);
bts_expect(bms_content_test_record_slugs($response['body']) === ['alpha', 'bravo'], 'Oldest-first sort reverses the same filtered records');
$response = bts_request($site, '/admin/content.php?status=unexpected&sort=unexpected', $owner);
bts_expect(bms_content_test_record_slugs($response['body']) === $expected['all'], 'Unknown status and sort retain safe existing defaults');

foreach (['draft' => 'alpha', 'scheduled' => 'charlie', 'published' => 'delta'] as $status => $slug) {
    $links = bts_links($pages[$status]);
    foreach (['edit.php', 'quick-edit.php', 'preview.php'] as $endpoint) {
        $wanted = '/admin/' . $endpoint . '?type=' . $status . '&file=' . $slug . '.md';
        bts_expect((bool)array_filter($links, static fn(array $link): bool => $link['href'] === $wanted), $status . ' retains its record-specific ' . $endpoint . ' destination');
        $response = bts_request($site, $wanted, $owner);
        bts_expect($response['status'] === 200, $status . ' ' . $endpoint . ' remains operational');
    }
    bts_expect((bool)array_filter($links, static fn(array $link): bool => $link['href'] === '/admin/revisions.php?slug=' . $slug), $status . ' retains its record-specific revision history');
}
$view = array_filter(bts_links($pages['published']), static fn(array $link): bool => $link['href'] === '/stream/delta/' && ($link['target'] ?? '') === '_blank' && str_contains($link['rel'] ?? '', 'noopener'));
bts_expect($view !== [], 'Published record retains a safe View post link to its public URL');
foreach (['pin.php', 'unpublish.php', 'delete.php'] as $endpoint) {
    bts_expect(str_contains($pages['published'], 'action="/admin/' . $endpoint . '"'), 'Published record retains native ' . $endpoint . ' action');
}
bts_expect(str_contains($pages['draft'], 'action="/admin/publish.php"') && str_contains($pages['scheduled'], 'action="/admin/publish.php"'), 'Draft and Scheduled retain record-specific Publish');

// HTTP only: all following forms operate without JavaScript. Confirm the
// submitted checkbox values affect exactly the selected records.
$unchanged = bts_request($site, '/admin/content.php?status=draft', $owner, ['csrf_token' => $token, 'bulk_action' => '', 'selected' => ['draft|alpha.md']]);
bts_expect($unchanged['status'] === 302 && bms_content_test_status($pdo, $prefix, 'alpha') === 'draft', 'Missing bulk action does not mutate selected content');
$none = bts_request($site, '/admin/content.php?status=draft', $owner, ['csrf_token' => $token, 'bulk_action' => 'trash']);
bts_expect($none['status'] === 302 && bms_content_test_status($pdo, $prefix, 'alpha') === 'draft', 'Empty bulk selection does not mutate content');
$partial = bts_request($site, '/admin/content.php?status=draft', $owner, ['csrf_token' => $token, 'bulk_action' => 'publish', 'selected' => ['draft|bravo.md', 'draft|missing-fixture.md']]);
$feedback = bts_request($site, '/admin/content.php?status=draft', $owner);
bts_expect($partial['status'] === 302 && bms_content_test_status($pdo, $prefix, 'bravo') === 'published' && bms_content_test_status($pdo, $prefix, 'alpha') === 'draft', 'Bulk publish affects a selected valid draft and preserves unselected content');
bts_expect(str_contains($feedback['body'], '1 post published.') && str_contains($feedback['body'], '1 selected item could not be changed.'), 'Partial-failure feedback preserves successful count and failed-item count');
$response = bts_request($site, '/admin/content.php?status=published', $owner, ['csrf_token' => $token, 'bulk_action' => 'unpublish', 'selected' => ['published|bravo.md']]);
bts_expect($response['status'] === 302 && bms_content_test_status($pdo, $prefix, 'bravo') === 'draft', 'Bulk unpublish returns the selected record to Drafts');

foreach (['pin', 'unpin'] as $action) {
    $response = bts_request($site, '/admin/pin.php', $owner, ['csrf_token' => $token, 'file' => 'delta.md', 'action' => $action, 'return_to' => '/admin/content.php?status=published']);
    $pinned = (int)$pdo->query("SELECT is_pinned FROM `{$prefix}posts` WHERE slug='delta'")->fetchColumn();
    bts_expect($response['status'] === 302 && $pinned === ($action === 'pin' ? 1 : 0), 'Record-specific ' . $action . ' preserves its existing mutation');
    if ($action === 'pin') {
        $pinnedPage = bts_request($site, '/admin/content.php?status=pinned&sort=date_asc', $owner);
        bts_expect(bms_content_test_record_slugs($pinnedPage['body']) === ['delta', 'echo-slugmarker'], 'Pinned view retains newest-pin order regardless of date sort query');
    }
}
$response = bts_request($site, '/admin/content.php?status=draft', $owner, ['csrf_token' => $token, 'bulk_action' => 'trash', 'selected' => ['draft|bravo.md']]);
$bravoTrashId = (int)$pdo->query("SELECT id FROM `{$prefix}trash` WHERE slug='bravo'")->fetchColumn();
bts_expect($response['status'] === 302 && $bravoTrashId > 0 && bms_content_test_status($pdo, $prefix, 'bravo') === 'trash', 'Bulk Trash preserves the selected post identity');
$response = bts_request($site, '/admin/content.php?status=trash', $owner, ['csrf_token' => $token, 'bulk_action' => 'restore', 'selected' => ['trash|' . $bravoTrashId]]);
bts_expect($response['status'] === 302 && bms_content_test_status($pdo, $prefix, 'bravo') === 'draft', 'Bulk restore returns the original draft status');
$response = bts_request($site, '/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => $trashId]);
bts_expect($response['status'] === 302 && bms_content_test_status($pdo, $prefix, 'trash-fixture') === 'draft', 'Record-specific Restore returns its original draft status');
bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'draft', 'file' => 'trash-fixture.md']);
$trashId = (int)$pdo->query("SELECT id FROM `{$prefix}trash` WHERE slug='trash-fixture'")->fetchColumn();
$response = bts_request($site, '/admin/content.php?status=trash', $owner, ['csrf_token' => $token, 'bulk_action' => 'delete_permanent', 'selected' => ['trash|' . $trashId]]);
bts_expect($response['status'] === 302 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}trash` WHERE id={$trashId}")->fetchColumn() === 0, 'Bulk permanent deletion removes only the selected disposable Trash item');

$editorPath = '/admin/edit.php?type=draft&file=alpha.md';
$response = bts_request($site, $editorPath, $owner, ['csrf_token' => $token, 'type' => 'draft', 'file' => 'alpha.md', 'stream_title' => 'Amber title marker', 'stream_slug' => 'alpha', 'body_markdown' => 'Saved backend draft body.', 'stream_submit_action' => 'save']);
bts_expect($response['status'] === 302 && trim((string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE slug='alpha'")->fetchColumn()) === 'Saved backend draft body.', 'Full editor saves a draft reached from the Content list');
$response = bts_request($site, '/admin/autosave.php', $owner, ['csrf_token' => $token, 'key' => 'content-fixture-backup', 'title' => 'Draft backup', 'slug' => 'alpha', 'section' => 'drafts', 'filename' => 'alpha.md', 'markdown' => 'Unsaved recovery body.']);
bts_expect($response['status'] === 200 && (json_decode($response['body'], true)['ok'] ?? false), 'Editor autosave accepts the same guarded draft identity');
$response = bts_request($site, '/admin/autosave.php?key=content-fixture-backup', $owner);
bts_expect((json_decode($response['body'], true)['autosave']['markdown'] ?? '') === 'Unsaved recovery body.', 'Editor autosave can recover its saved body');
$response = bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'alpha.md', 'return' => 'content']);
bts_expect($response['status'] === 302 && bms_content_test_status($pdo, $prefix, 'alpha') === 'published', 'Record-specific Publish retains full-editor draft content');
$response = bts_request($site, '/admin/quick-edit.php?type=published&file=alpha.md', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'alpha.md', 'stream_title' => 'Quick edited fixture', 'stream_slug' => 'alpha', 'stream_status' => 'published', 'stream_date' => '2026-01-01', 'stream_description' => 'Quick edited description']);
bts_expect($response['status'] === 302 && $pdo->query("SELECT title FROM `{$prefix}posts` WHERE slug='alpha'")->fetchColumn() === 'Quick edited fixture', 'Quick Edit persists metadata through its existing endpoint');
$response = bts_request($site, '/admin/revisions.php?slug=alpha', $owner);
bts_expect($response['status'] === 200 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}revisions` WHERE slug='alpha'")->fetchColumn() > 0, 'Published Quick Edit retains a reachable revision history');

$localSchedule = (new DateTimeImmutable('+5 days', new DateTimeZone('America/Indiana/Indianapolis')))->setTime(10, 45);
$response = bts_request($site, '/admin/quick-edit.php?type=draft&file=bravo.md', $owner, ['csrf_token' => $token, 'type' => 'draft', 'file' => 'bravo.md', 'stream_title' => 'Scheduled through Quick Edit', 'stream_slug' => 'bravo', 'stream_status' => 'scheduled', 'stream_date' => '2026-01-02', 'stream_scheduled_at' => $localSchedule->format('Y-m-d\TH:i')]);
$storedSchedule = $pdo->query("SELECT scheduled_at FROM `{$prefix}posts` WHERE slug='bravo'")->fetchColumn();
bts_expect($response['status'] === 302 && bms_content_test_status($pdo, $prefix, 'bravo') === 'scheduled' && $storedSchedule === $localSchedule->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'Quick Edit scheduling converts site-local time to the exact UTC storage time');
$response = bts_request($site, '/admin/quick-edit.php?type=scheduled&file=bravo.md', $owner);
bts_expect(str_contains($response['body'], 'value="' . $localSchedule->format('Y-m-d\TH:i') . '"') && str_contains($response['body'], 'America/Indiana/Indianapolis'), 'Scheduled editor round-trips local time and identifies its timezone');

$beforeSecurity = $pdo->query("SELECT id,status,title,content_body,is_pinned,scheduled_at FROM `{$prefix}posts` ORDER BY id")->fetchAll();
$guarded = [
    ['/admin/content.php', ['bulk_action' => 'trash', 'selected' => ['published|alpha.md']]],
    ['/admin/pin.php', ['file' => 'alpha.md', 'action' => 'pin']],
    ['/admin/delete.php', ['type' => 'published', 'file' => 'alpha.md']],
    ['/admin/publish.php', ['file' => 'bravo.md']],
    ['/admin/unpublish.php', ['file' => 'alpha.md']],
    ['/admin/restore.php', ['trash_id' => 999999]],
    ['/admin/delete-permanent.php', ['empty_trash' => 1]],
    ['/admin/quick-edit.php?type=published&file=alpha.md', ['stream_title' => 'Rejected mutation']],
    ['/admin/edit.php?type=published&file=alpha.md', ['body_markdown' => 'Rejected mutation']],
    ['/admin/autosave.php', ['key' => 'content-fixture-backup', 'markdown' => 'Rejected mutation']],
];
foreach ($guarded as [$path, $form]) {
    $response = bts_request($site, $path, $owner, ['csrf_token' => 'invalid'] + $form);
    bts_expect($response['status'] === 403, $path . ' rejects an invalid CSRF token');
    $response = bts_request($site, $path, $sessions['commenter'], ['csrf_token' => $token] + $form);
    bts_expect($response['status'] === 403, $path . ' rejects a commenter mutation');
}
foreach (['/admin/content.php', '/admin/analytics.php', '/admin/edit.php?type=published&file=alpha.md', '/admin/quick-edit.php?type=scheduled&file=bravo.md'] as $path) {
    $response = bts_request($site, $path, $guest);
    bts_expect($response['status'] === 302 && str_ends_with((string)parse_url($response['location'], PHP_URL_PATH), '/admin/login.php'), $path . ' redirects an anonymous visitor to login');
    $response = bts_request($site, $path, $sessions['commenter']);
    bts_expect($response['status'] === 403, $path . ' denies commenter access');
}
bts_expect($beforeSecurity === $pdo->query("SELECT id,status,title,content_body,is_pinned,scheduled_at FROM `{$prefix}posts` ORDER BY id")->fetchAll(), 'Rejected requests preserve content and publication state');
$public = bts_request($site, '/', $guest);
bts_expect($public['status'] === 200 && !str_contains($public['body'], 'assets/admin-content-list.css') && !str_contains($public['body'], 'assets/admin-shell.css'), 'Public frontend does not load Content or Admin shell styles');

// Pagination is a presentation-only slice of the complete filtered/sorted set.
for ($n = 1; $n <= 31; $n++) {
    $slug = sprintf('paged-%02d', $n);
    bms_upsert_database_content(['slug' => $slug, 'title' => 'Paged fixture ' . $n, 'body' => 'Pagination marker.', 'date' => '2026-02-01', 'stream_created_at' => sprintf('2026-02-01 %02d:%02d:00', intdiv($n, 60), $n % 60)], 'drafts', $slug . '.md', $ownerId);
}
$first = bts_request($site, '/admin/content.php?status=draft&q=Pagination&sort=date_asc', $owner);
$second = bts_request($site, '/admin/content.php?status=draft&q=Pagination&sort=date_asc&page=2', $owner);
$firstSlugs = bms_content_test_record_slugs($first['body']);
$secondSlugs = bms_content_test_record_slugs($second['body']);
bts_expect(count($firstSlugs) === 25 && count($secondSlugs) === 6 && array_merge($firstSlugs, $secondSlugs) === array_map(static fn(int $n): string => sprintf('paged-%02d', $n), range(1, 31)), 'Pagination shows 25 records then 6 without omission, duplication or sort changes');
$nextLinks = array_filter(bts_links($first['body']), static function (array $link): bool {
    parse_str((string)parse_url($link['href'], PHP_URL_QUERY), $query);
    return ($query['page'] ?? '') === '2' && ($query['status'] ?? '') === 'draft' && ($query['q'] ?? '') === 'Pagination' && ($query['sort'] ?? '') === 'date_asc';
});
bts_expect($nextLinks !== [], 'Pagination links retain search, status and sort');
foreach (['0' => $firstSlugs, '99999' => $secondSlugs] as $page => $slugs) {
    $response = bts_request($site, '/admin/content.php?status=draft&q=Pagination&sort=date_asc&page=' . $page, $owner);
    bts_expect(bms_content_test_record_slugs($response['body']) === $slugs, 'Out-of-range page ' . $page . ' clamps to an existing result page');
}
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Content workflows introduce no migrations');


// Revisions: restore and compare overwrite live content (Work 62C).
$state = null;

// A published post, then one save in the full editor.
bts_section('Saving keeps a revision', static function () use ($site, &$owner, &$state): void {
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key,
        'stream_body' => RR_ORIGINAL, 'stream_title' => 'Harbor Fixture', 'stream_slug' => 'harbor-fixture', 'stream_submit_action' => 'publish']);
    $posts = rr_posts($site, 'harbor-fixture');
    bts_expect(count($posts) === 1 && $posts[0]['status'] === 'published' && rr_text($posts[0]['content_body']) === RR_ORIGINAL, 'The composer publishes the post');
    $state = ['post' => (int)$posts[0]['id'], 'file' => basename((string)$posts[0]['markdown_path']), 'title' => (string)$posts[0]['title']];

    $saved = rr_editor_save($site, $owner, 'published', $state['file'], RR_EDITED);
    bts_check($saved['status'] === 302, 'The editor saves the published post');
    $posts = rr_posts($site, 'harbor-fixture');
    bts_expect(count($posts) === 1 && (int)$posts[0]['id'] === $state['post'] && rr_text($posts[0]['content_body']) === RR_EDITED, 'The published post holds the edited text');
    $revisions = rr_revisions($site, 'harbor-fixture');
    bts_expect(count($revisions) === 1, 'The save kept one revision (' . count($revisions) . ' kept)');
    bts_check(rr_text($revisions[0]['content_body']) === RR_ORIGINAL && (int)$revisions[0]['post_id'] === $state['post'] && $revisions[0]['status'] === 'published',
        'The revision holds the text the save replaced, for the same published post');
    $state['first'] = (int)$revisions[0]['id'];

    $view = bts_request($site, '/admin/revisions.php?view=' . $state['first'], $owner);
    bts_check($view['status'] === 200 && preg_match('#<textarea class="revision-source-view" readonly>([^<]*)</textarea>#', $view['body'], $textarea) === 1
        && rr_text(html_entity_decode($textarea[1], ENT_QUOTES, 'UTF-8')) === RR_ORIGINAL, 'View Content shows the revision text');
    $list = bts_request($site, '/admin/revisions.php?slug=harbor-fixture', $owner);
    bts_check($list['status'] === 200 && str_contains($list['body'], 'compare-revision.php?id=' . $state['first']), 'Revisions lists the revision with a Compare link');
});

bts_expect(isset($state['first']), 'The post and its revision are ready');

bts_section('Compare', static function () use ($site, &$owner, $state): void {
    $compare = bts_request($site, '/admin/compare-revision.php?id=' . $state['first'], $owner);
    bts_expect($compare['status'] === 200, 'Compare opens the revision');
    bts_check_same(rr_diff($compare['body']), [['same', 'Harbor line stays.'], ['removed', 'Original tide line.'], ['added', 'Edited tide line.'], ['added', 'Added lantern line.']],
        'Compare of the revision with the current post');
    bts_check(str_contains($compare['body'], 'compared to database published record') && !str_contains($compare['body'], 'One side of the comparison is missing.'),
        'Compare reads the current published record');
    $missing = bts_request($site, '/admin/compare-revision.php?id=999999', $owner);
    bts_check($missing['status'] === 404 && str_contains($missing['body'], 'Revision not found'), 'Compare answers 404 for a revision that does not exist');
});

bts_section('Requests that may not restore change nothing', static function () use ($site, &$owner, &$guest, &$sessions, $state): void {
    $before = [rr_posts($site, 'harbor-fixture'), rr_revisions($site, 'harbor-fixture')];
    $refused = bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => 'not-the-token', 'revision_id' => (string)$state['first'], 'restore_mode' => 'current']);
    bts_check($refused['status'] === 403, 'A restore without a valid token is refused (HTTP ' . $refused['status'] . ')');

    $reader = $sessions['commenter'];
    $readerToken = bts_token(bts_request($site, '/account.php', $reader)['body']);
    $refused = bts_request($site, '/admin/restore-revision.php', $reader, ['csrf_token' => $readerToken, 'revision_id' => (string)$state['first'], 'restore_mode' => 'current']);
    bts_check($refused['status'] === 403, 'A commenter cannot restore a revision, even with a token of their own (HTTP ' . $refused['status'] . ')');
    $refused = bts_request($site, '/admin/compare-revision.php?id=' . $state['first'], $reader);
    bts_check($refused['status'] === 403 && !str_contains($refused['body'], 'Original tide line.'), 'A commenter cannot open Compare (HTTP ' . $refused['status'] . ')');

    $refused = bts_request($site, '/admin/restore-revision.php', $guest, ['revision_id' => (string)$state['first'], 'restore_mode' => 'current']);
    bts_check($refused['status'] === 302 && str_contains($refused['location'], '/admin/login.php'), 'A visitor is sent to sign in');

    $missing = rr_restore($site, $owner, $state['first'], 'current', '999999');
    $revisions = bts_request($site, '/admin/revisions.php', $owner);
    bts_check($missing['status'] === 302 && str_contains($missing['location'], '/admin/revisions.php') && str_contains(rr_flash($revisions['body']), 'Revision not found.'),
        'Restoring a revision that does not exist returns to Revisions and says so');

    bts_check([rr_posts($site, 'harbor-fixture'), rr_revisions($site, 'harbor-fixture')] === $before, 'None of these requests changed the post or its revisions');
});

bts_section('Restore Over Current', static function () use ($site, &$owner, &$guest, &$state): void {
    $restored = rr_restore($site, $owner, $state['first'], 'current');
    bts_expect($restored['status'] === 302, 'Restore Over Current answers with a redirect (HTTP ' . $restored['status'] . ')');
    bts_check(str_contains($restored['location'], '/admin/edit.php?type=published&file=' . rawurlencode($state['file'])), 'It opens the published post in the editor');

    $posts = rr_posts($site, 'harbor-fixture');
    bts_check(count($posts) === 1 && (int)$posts[0]['id'] === $state['post'] && $posts[0]['status'] === 'published' && basename((string)$posts[0]['markdown_path']) === $state['file'],
        'The same post stays published at the same address, with no second copy');
    bts_check(rr_text($posts[0]['content_body'] ?? '') === RR_ORIGINAL, 'The post holds the revision text again');
    $revisions = rr_revisions($site, 'harbor-fixture');
    $kept = end($revisions) ?: [];
    bts_check(count($revisions) === 2 && rr_text($kept['content_body'] ?? '') === RR_EDITED && (int)($kept['post_id'] ?? 0) === $state['post'] && ($kept['status'] ?? '') === 'published',
        'The text it replaced is kept as a new revision of the same post');
    $state['second'] = (int)($kept['id'] ?? 0);

    $editor = bts_request($site, $restored['location'], $owner);
    bts_check(str_contains(rr_flash($editor['body']), 'Revision restored over the current published stream post: “' . $state['title'] . '”.'), 'The owner is told what was restored');
    $public = bts_request($site, '/stream/harbor-fixture/', $guest);
    bts_check($public['status'] === 200 && str_contains($public['body'], 'Original tide line.') && !str_contains($public['body'], 'Edited tide line.'),
        'The public page shows the restored text');

    $compare = bts_request($site, '/admin/compare-revision.php?id=' . $state['second'], $owner);
    bts_check_same(rr_diff($compare['body']), [['same', 'Harbor line stays.'], ['removed', 'Edited tide line.'], ['removed', 'Added lantern line.'], ['added', 'Original tide line.']],
        'Compare of the kept text with the restored post');
});

bts_section('Restore as Draft, and over a draft', static function () use ($site, &$owner, &$guest, $state): void {
    bts_expect(($state['second'] ?? 0) > 0, 'The text Restore Over Current replaced is kept');
    $restored = rr_restore($site, $owner, $state['second'], 'draft');
    bts_expect($restored['status'] === 302, 'Restore as Draft answers with a redirect (HTTP ' . $restored['status'] . ')');
    $posts = rr_posts($site, 'harbor-fixture');
    $draft = array_values(array_filter($posts, static fn(array $post): bool => $post['status'] === 'draft'))[0] ?? [];
    bts_expect(count($posts) === 2 && $draft !== [], 'Restore as Draft adds one draft');
    bts_check(str_starts_with((string)$draft['slug'], 'harbor-fixture-revision-') && rr_text($draft['content_body']) === RR_EDITED,
        'The draft holds the revision text under a slug of its own');
    $draftFile = basename((string)$draft['markdown_path']);
    bts_check(str_contains($restored['location'], '/admin/edit.php?type=draft&file=' . rawurlencode($draftFile)), 'It opens the new draft in the editor');
    $editor = bts_request($site, $restored['location'], $owner);
    bts_check(str_contains(rr_flash($editor['body']), 'Revision restored as a new draft: “' . $state['title'] . '”. Review it before publishing.'), 'The owner is told a draft was made');
    $published = array_values(array_filter($posts, static fn(array $post): bool => $post['status'] === 'published'))[0] ?? [];
    bts_check((int)($published['id'] ?? 0) === $state['post'] && rr_text($published['content_body'] ?? '') === RR_ORIGINAL, 'The published post is left alone');
    $public = bts_request($site, '/stream/harbor-fixture/', $guest);
    bts_check(str_contains($public['body'], 'Original tide line.') && !str_contains($public['body'], 'Edited tide line.'), 'The public page still shows the published text');

    // Rewrite the draft, then restore its revision over it.
    rr_editor_save($site, $owner, 'draft', $draftFile, RR_REWRITE);
    $draftRevisions = rr_revisions($site, (string)$draft['slug']);
    $draftRevision = end($draftRevisions) ?: [];
    bts_expect(($draftRevision['status'] ?? '') === 'draft' && rr_text($draftRevision['content_body'] ?? '') === RR_EDITED, 'Saving the draft keeps its text as a draft revision');
    $over = rr_restore($site, $owner, (int)$draftRevision['id'], 'current');
    bts_check($over['status'] === 302 && str_contains($over['location'], '/admin/edit.php?type=draft&file=' . rawurlencode($draftFile)), 'Restore Over Current opens the draft in the editor');
    $editor = bts_request($site, $over['location'], $owner);
    bts_check(str_contains(rr_flash($editor['body']), 'Revision restored over the current draft: “' . $state['title'] . '”.'), 'The owner is told the draft was restored');
    $posts = rr_posts($site, 'harbor-fixture');
    $after = array_values(array_filter($posts, static fn(array $post): bool => (int)$post['id'] === (int)$draft['id']))[0] ?? [];
    bts_check(count($posts) === 2 && ($after['status'] ?? '') === 'draft' && rr_text($after['content_body'] ?? '') === RR_EDITED, 'The same draft holds the revision text and stays a draft');
    $published = array_values(array_filter($posts, static fn(array $post): bool => $post['status'] === 'published'))[0] ?? [];
    bts_check(rr_text($published['content_body'] ?? '') === RR_ORIGINAL, 'The published post is still left alone');
    $kept = rr_revisions($site, (string)$draft['slug']);
    bts_check(rr_text((end($kept) ?: [])['content_body'] ?? '') === RR_REWRITE, 'The draft text it replaced is kept as a revision');
});

bts_finish('Admin Content runtime regression');
