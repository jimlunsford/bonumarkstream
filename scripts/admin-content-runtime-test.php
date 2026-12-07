<?php
/**
 * Admin content HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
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

bts_finish('Admin Content runtime regression');
