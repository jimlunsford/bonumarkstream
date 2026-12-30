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
 * Restoring a revision v0.8.7 saved (Work 65E) makes the title, search
 * title, and meta description v0.8.7 made short from its text again, as
 * saving now makes them, with Restore Over Current and Restore as Draft
 * alike; values the owner wrote, and values v0.8.7 already made right, are
 * restored as they are, and the stored revisions do not change.
 * Pages keep revisions (Work 65E): a save from the Page editor, and moving a
 * Page to drafts, keep the Page as it stood as a revision of the Page; the
 * Page editor counts them and links to them, as the Pages list does; Page
 * revisions are listed, viewed and compared apart from a Stream Post's of
 * the same slug; Restore Over Current puts the text back on the same Page,
 * keeping the text it replaced, and Restore as Draft makes a new draft
 * Page; a commenter cannot open them.
 *
 * Also: the Stream posts list has a hidden column header row, one list of
 * records, and one Actions disclosure per record holding its forms, whose
 * Publish, Pin to Stream, Unpin from Stream, Move to drafts and Move to
 * Trash buttons change the post they name, and the Pinned filter opens the
 * pinned posts. An Admin preview of a published post, beside its permalink,
 * has no like button, comment count link, comments or site menu, says
 * comments are off in preview, and its back link returns to the editor;
 * with a theme that has no site-header layout, core's header reads Preview
 * and shows no post count or menu button, also when asked to. The editor's
 * photo gallery travels in order as hidden media_gallery[] fields, and a
 * save keeps the order or stores a new one. With memory_limit=128M, Compare
 * of two 3,000-line versions marks one changed line alone, and with every
 * line changed shows the old lines as removed, then the new ones as added,
 * and says so (Work 66D).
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

/**
 * Read submitted record identities rather than matching preview text or
 * menus: each record names its post by id (Work 65F), read here as its slug.
 */
function bms_content_test_record_slugs(string $html): array
{
    global $pdo, $prefix;
    preg_match_all('/<input\b[^>]*name="selected\[\]"[^>]*value="([^"]+)"/', $html, $matches);
    $slugs = [];
    foreach ($matches[1] as $value) {
        $parts = explode('|', html_entity_decode($value, ENT_QUOTES, 'UTF-8'), 2);
        if (($parts[0] ?? '') !== 'trash') {
            $statement = $pdo->prepare("SELECT slug FROM `{$prefix}posts` WHERE id=?");
            $statement->execute([(int)($parts[1] ?? 0)]);
            $slugs[] = (string)$statement->fetchColumn();
        }
    }
    return $slugs;
}

/** The id of the post whose file is $file in $section; Admin addresses a post by its id (Work 65F). 0 when there is none. */
function cm_file_id(string $site, string $section, string $file): int
{
    return (int)bts_run($site, <<<'PHP'
        $stmt = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE markdown_path = ? ORDER BY id LIMIT 1');
        $stmt->execute(['content/' . $arguments['section'] . '/' . $arguments['file']]);
        bts_out((int)$stmt->fetchColumn());
        PHP, ['section' => $section, 'file' => $file]);
}

function bms_content_test_status(PDO $pdo, string $prefix, string $slug): string
{
    // A trashed post's row holds its slug with a mark after it.
    $statement = $pdo->prepare("SELECT status FROM `{$prefix}posts` WHERE slug=? OR slug LIKE CONCAT(?, '~trash~%')");
    $statement->execute([$slug, $slug]);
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

/** A Page's revisions for $slug, oldest first. */
function rr_page_revisions(string $site, string $slug): array
{
    return (array)bts_run($site, <<<'PHP'
        $stmt = $pdo->prepare('SELECT id, post_id, post_type, status, slug, content_body FROM `' . $prefix . "revisions` WHERE post_type = 'page' AND slug = ? ORDER BY id");
        $stmt->execute([$arguments['slug']]);
        bts_out($stmt->fetchAll(PDO::FETCH_ASSOC));
        PHP, ['slug' => $slug]);
}

/** The Pages with $slug, or a slug that starts with "$slug-revision-": id, status, slug, title, body, and file. */
function rr_pages(string $site, string $slug): array
{
    return (array)bts_run($site, <<<'PHP'
        $stmt = $pdo->prepare('SELECT id, status, slug, title, content_body, markdown_path FROM `' . $prefix . "posts` WHERE post_type = 'page' AND (slug = ? OR slug LIKE ?) ORDER BY id");
        $stmt->execute([$arguments['slug'], $arguments['slug'] . '-revision-%']);
        bts_out($stmt->fetchAll(PDO::FETCH_ASSOC));
        PHP, ['slug' => $slug]);
}

/** Save a Page through the Page editor with a new body, as the editor form submits it. */
function rr_page_save(string $site, array &$cookies, string $type, string $file, string $body): array
{
    $path = '/admin/page-edit.php?id=' . cm_file_id($site, $type === 'published' ? 'pages/published' : 'pages/drafts', $file);
    $editor = bts_request($site, $path, $cookies);
    if ($editor['status'] !== 200) {
        throw new RuntimeException('The Page editor did not open ' . $file . ' (HTTP ' . $editor['status'] . ').');
    }
    $fields = bts_form_fields($editor['body'], 'name="body_markdown"');
    $fields['body_markdown'] = $body;
    $fields['stream_submit_action'] = 'save';
    return bts_request($site, $path, $cookies, $fields);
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
    $path = '/admin/edit.php?id=' . cm_file_id($site, $type === 'draft' ? 'drafts' : $type, $file);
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

/** A page as a DOM, to read its records, menus and forms. */
function cm_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

/** A node's text, its white space collapsed; '' for no node. */
function cm_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/** An XPath condition: the element has the class $class. */
function cm_class(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
}

/**
 * The records of the Stream posts list, keyed by the value of their
 * checkbox: how many Actions disclosures each has, the disclosure's name,
 * every form in it keyed by its button's label with the fields a browser
 * submits, and how many forms the record has outside the disclosure.
 */
function cm_menus(string $html): array
{
    $xpath = cm_xpath($html);
    $records = [];
    foreach ($xpath->query('//*[@role="list"][@aria-label="Stream posts"]/*[@role="listitem"]') as $record) {
        $menus = $xpath->query('.//details[summary]', $record);
        $menu = $menus->item(0);
        $forms = [];
        foreach ($menu === null ? [] : $xpath->query('.//form', $menu) as $form) {
            $fields = [];
            foreach ($xpath->query('.//input[@type="hidden"][@name]', $form) as $input) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
            $forms[cm_text($xpath->query('.//button[@type="submit"]', $form)->item(0))] = ['action' => $form->getAttribute('action'), 'fields' => $fields];
        }
        $records[(string)$xpath->evaluate('string(.//input[@name="selected[]"]/@value)', $record)] = [
            'menus' => $menus->length,
            'summary' => $menu === null ? '' : cm_text($xpath->query('./summary', $menu)->item(0)),
            'forms' => $forms,
            'outside' => $xpath->query('.//form[not(ancestor::details)]', $record)->length,
        ];
    }
    return $records;
}

/** Press the button $label in the Actions menu of record $value on $html, as a browser submits its form. */
function cm_press(string $site, array &$cookies, string $html, string $value, string $label): array
{
    $form = cm_menus($html)[$value]['forms'][$label] ?? null;
    if ($form === null) {
        return ['status' => 0, 'headers' => [], 'body' => '', 'location' => ''];
    }
    return bts_request($site, (string)parse_url((string)$form['action'], PHP_URL_PATH), $cookies, $form['fields']);
}

/** A ZIP of $files (name => bytes), as the theme installer accepts it. */
function cm_zip(array $files): string
{
    $path = bts_temp_file('theme-zip', '.zip');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build a test ZIP.');
    }
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    @unlink($path);
    return $bytes;
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Content Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test', 'stream_published_at_utc_cutover' => '2025-01-01 00:00:00'],
    'accounts' => ['commenter' => 'commenter'],
    // An ordinary host's memory limit, under which Compare of long texts must open.
    'php_ini' => ['memory_limit=128M'],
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
$alphaId = cm_file_id($site, 'drafts', 'alpha.md');
bts_expect(str_contains($trashPage['body'], 'value="trash|' . $trashId . '"') && !str_contains($trashPage['body'], 'id=' . $alphaId . '"') && bms_content_test_record_slugs($trashPage['body']) === [], 'Trash filter exposes only the trash record');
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

// A title that begins with "Stream" is the post's own, unless a version
// before v0.5.0 made it from the text ("Stream Post: …").
foreach ([['deck', 'Stream deck, part one', 'The first thing I did was buy a new cable.'], ['made', 'Stream Post: Coffee on the porch', 'Coffee on the porch this morning.']] as [$slug, $title, $body]) {
    bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => '', 'body' => $body, 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 07:00:00', 'scheduled_at' => ''], 'drafts', $slug . '.md', $ownerId);
}
$listed = bts_request($site, '/admin/content.php?status=draft', $owner)['body'];
bts_expect(str_contains($listed, '>Stream deck, part one</a></h2>') && str_contains($listed, '>Coffee on the porch this morning</a></h2>') && !str_contains($listed, 'Stream Post: Coffee'),
    'A title that begins with "Stream" is listed as it is, and one an old version made is listed by its text');
$pdo->exec("DELETE FROM `{$prefix}posts` WHERE slug IN ('deck', 'made')");

// Moved to Drafts, a post keeps the time it showed, on the site's clock,
// by Move to Drafts and by Quick edit alike.
foreach (['moved' => '/admin/unpublish.php', 'quick' => '/admin/quick-edit.php'] as $slug => $how) {
    bms_upsert_database_content(['slug' => $slug, 'title' => 'Evening ' . $slug, 'description' => '', 'body' => 'Evening words.', 'date' => '2026-12-26', 'stream_created_at' => '2026-12-26 21:36:00', 'scheduled_at' => ''], 'published', $slug . '.md', $ownerId);
    $pdo->prepare("UPDATE `{$prefix}posts` SET published_at = ? WHERE slug = ?")->execute(['2026-12-27 02:36:00', $slug]);
    $id = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug = " . $pdo->quote($slug))->fetchColumn();
    $fields = $how === '/admin/unpublish.php' ? ['post_id' => (string)$id]
        : ['stream_title' => 'Evening quick', 'stream_slug' => 'quick', 'stream_status' => 'draft', 'stream_date' => '2026-12-26'];
    bts_request($site, $how . ($how === '/admin/quick-edit.php' ? '?id=' . $id : ''), $owner, ['csrf_token' => $token] + $fields);
    $row = $pdo->query("SELECT status, content_front_matter FROM `{$prefix}posts` WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    bts_expect($row['status'] === 'draft' && (json_decode((string)$row['content_front_matter'], true)['stream_created_at'] ?? '') === '2026-12-26 21:36:00'
        && str_contains(bts_request($site, '/admin/content.php?status=draft', $owner)['body'], '<time>Dec 26, 2026 9:36 PM</time>'),
        'A post published at 9:36 PM and moved to Drafts ' . ($slug === 'moved' ? 'keeps that time' : 'in Quick edit keeps that time') . ' (' . bts_show($row['content_front_matter']) . ')');
    $pdo->exec("DELETE FROM `{$prefix}posts` WHERE id = {$id}");
}

// A save of a published post stores its publish time, in UTC, as its own. The
// revision Move to Drafts keeps holds that, and restoring it keeps the time
// the post showed, over the draft and as a new draft.
bms_upsert_database_content(['slug' => 'saved-since', 'title' => 'Evening saved', 'description' => '', 'body' => 'Evening words.', 'date' => '2026-12-26', 'stream_created_at' => '2026-12-27 02:36:00', 'scheduled_at' => ''], 'published', 'saved-since.md', $ownerId);
$pdo->prepare("UPDATE `{$prefix}posts` SET published_at = ? WHERE slug = ?")->execute(['2026-12-27 02:36:00', 'saved-since']);
$id = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug = 'saved-since'")->fetchColumn();
$madeAt = static fn(int $post): string => (string)(json_decode((string)$pdo->query("SELECT content_front_matter FROM `{$prefix}posts` WHERE id = {$post}")->fetchColumn(), true)['stream_created_at'] ?? '');
bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id]);
$revision = (int)$pdo->query("SELECT MAX(id) FROM `{$prefix}revisions` WHERE post_id = {$id}")->fetchColumn();
bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => $token, 'revision_id' => (string)$revision, 'restore_mode' => 'current']);
bts_expect($madeAt($id) === '2026-12-26 21:36:00', 'Restore Over Current of the revision Move to Drafts kept holds the time the post showed (' . $madeAt($id) . ')');
bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => $token, 'revision_id' => (string)$revision]);
$copy = (int)$pdo->query("SELECT MAX(id) FROM `{$prefix}posts`")->fetchColumn();
bts_expect($copy !== $id && $madeAt($copy) === '2026-12-26 21:36:00', 'So does Restore as Draft (' . $madeAt($copy) . ')');
$pdo->exec("DELETE FROM `{$prefix}posts` WHERE id IN ({$id}, {$copy})");

// An editor opened on a published post, saved after the post was moved to
// Drafts elsewhere, is refused. Pressed again, it keeps the time the draft
// holds.
bms_upsert_database_content(['slug' => 'left-open', 'title' => 'Evening left open', 'description' => '', 'body' => 'Evening words.', 'date' => '2026-12-26', 'stream_created_at' => '2026-12-27 02:36:00', 'scheduled_at' => ''], 'published', 'left-open.md', $ownerId);
$pdo->prepare("UPDATE `{$prefix}posts` SET published_at = ? WHERE slug = ?")->execute(['2026-12-27 02:36:00', 'left-open']);
$id = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug = 'left-open'")->fetchColumn();
$opened = bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], 'name="body_markdown"');
bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id]);
$answer = bts_request($site, '/admin/edit.php?id=' . $id, $owner, ['body_markdown' => 'Typed in the open editor.'] + $opened);
$back = (string)parse_url((string)$answer['location'], PHP_URL_PATH) . '?' . (string)parse_url((string)$answer['location'], PHP_URL_QUERY);
bts_request($site, $back, $owner, bts_form_fields(bts_request($site, $back, $owner)['body'], 'name="body_markdown"'));
bts_expect(str_contains($back, 'typed=') && trim((string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE id = {$id}")->fetchColumn()) === 'Typed in the open editor.' && $madeAt($id) === '2026-12-26 21:36:00',
    'Sent again after that refusal, the text is saved and the draft keeps its time (' . $madeAt($id) . ')');
$pdo->exec("DELETE FROM `{$prefix}posts` WHERE id = {$id}");

// Each record's screens address its post by id (Work 65F).
foreach (['draft' => 'alpha', 'scheduled' => 'charlie', 'published' => 'delta'] as $status => $slug) {
    $links = bts_links($pages[$status]);
    $recordId = cm_file_id($site, $status === 'draft' ? 'drafts' : $status, $slug . '.md');
    foreach (['edit.php', 'quick-edit.php', 'preview.php'] as $endpoint) {
        $wanted = '/admin/' . $endpoint . '?id=' . $recordId;
        bts_expect((bool)array_filter($links, static fn(array $link): bool => $link['href'] === $wanted), $status . ' retains its record-specific ' . $endpoint . ' destination');
        $response = bts_request($site, $wanted, $owner);
        bts_expect($response['status'] === 200, $status . ' ' . $endpoint . ' remains operational');
    }
    bts_expect((bool)array_filter($links, static fn(array $link): bool => $link['href'] === '/admin/revisions.php?post_id=' . $recordId), $status . ' retains its record-specific revision history');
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
// A draft and a post in Trash have no published record to pin: the owner is
// told so, and nothing is pinned.
foreach (['alpha' => 'draft', 'trash-fixture' => 'trash'] as $slug => $status) {
    $response = bts_request($site, '/admin/pin.php', $owner, ['csrf_token' => $token, 'file' => $slug . '.md', 'action' => 'pin', 'return_to' => '/admin/content.php?status=published']);
    $notice = bts_request($site, '/admin/content.php?status=published', $owner);
    // A trashed post's row holds its slug with a mark after it.
    $stored = $pdo->query("SELECT status, is_pinned FROM `{$prefix}posts` WHERE slug=" . $pdo->quote($slug) . ' OR slug LIKE ' . $pdo->quote($slug . '~trash~%'))->fetch(PDO::FETCH_ASSOC) ?: [];
    bts_expect($response['status'] === 302 && str_contains($notice['body'], 'Only published stream posts can be pinned.') && !str_contains($notice['body'], 'Pinned post update failed.') && ($stored['status'] ?? '') === $status && (int)($stored['is_pinned'] ?? 1) === 0,
        'Pinning a ' . ($status === 'draft' ? 'draft' : 'post in Trash') . ' says "Only published stream posts can be pinned." and pins nothing (' . bts_show(['status' => $stored['status'] ?? null, 'is_pinned' => $stored['is_pinned'] ?? null]) . ')');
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
$response = bts_request($site, '/admin/revisions.php?post_id=' . $alphaId, $owner);
bts_expect($response['status'] === 200 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}revisions` WHERE slug='alpha'")->fetchColumn() > 0, 'Published Quick Edit retains a reachable revision history');

$localSchedule = (new DateTimeImmutable('+5 days', new DateTimeZone('America/Indiana/Indianapolis')))->setTime(10, 45);
$response = bts_request($site, '/admin/quick-edit.php?type=draft&file=bravo.md', $owner, ['csrf_token' => $token, 'type' => 'draft', 'file' => 'bravo.md', 'stream_title' => 'Scheduled through Quick Edit', 'stream_slug' => 'bravo', 'stream_status' => 'scheduled', 'stream_date' => '2026-01-02', 'stream_scheduled_at' => $localSchedule->format('Y-m-d\TH:i')]);
$storedSchedule = $pdo->query("SELECT scheduled_at FROM `{$prefix}posts` WHERE slug='bravo'")->fetchColumn();
bts_expect($response['status'] === 302 && bms_content_test_status($pdo, $prefix, 'bravo') === 'scheduled' && $storedSchedule === $localSchedule->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'Quick Edit scheduling converts site-local time to the exact UTC storage time');
$response = bts_request($site, '/admin/quick-edit.php?id=' . cm_file_id($site, 'scheduled', 'bravo.md'), $owner);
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
    $list = bts_request($site, '/admin/revisions.php?post_id=' . $state['post'], $owner);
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
    bts_check(str_ends_with($restored['location'], '/admin/edit.php?id=' . $state['post']), 'It opens the published post in the editor');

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
    bts_check(str_ends_with($restored['location'], '/admin/edit.php?id=' . (int)$draft['id']), 'It opens the new draft in the editor');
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
    bts_check($over['status'] === 302 && str_ends_with($over['location'], '/admin/edit.php?id=' . (int)$draft['id']), 'Restore Over Current opens the draft in the editor');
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

// Restoring a revision v0.8.7 saved (Work 65E). Through v0.8.7, a save made
// the title, search title, and meta description left blank from text that
// lost everything from a "<" on, so "I <3 this" was given the title "I".
// Migrations 0036 and 0037 made those values again on posts and Trash
// copies; a revision keeps them as it was saved. Restoring it applies 0036's
// rule from the revision's own text: a value that is exactly what v0.8.7
// made, and that the text now gives differently, becomes what saving now
// stores; a value the owner wrote stays, and the revision is not changed.
bts_section('Restoring a revision v0.8.7 saved makes its generated text again', static function () use ($site, &$owner, &$guest, $pdo, $prefix, $ownerId): void {
    require_once bts_site($site)['root'] . '/_bonumark_stream/app/generated-text-migration.php';
    $slug = 'old-text-fixture';
    $created = '2026-04-02 09:15:00';
    $hearts = 'I <3 this';
    $list = "Intro <ul><li>a</li></ul> tail";
    $plain = 'Plain text reads the same in both.';
    $old = static fn(string $text): array => [
        'title' => bms_generated_text_old_post_title($text, $created, '', [], 70),
        'seo_title' => bms_generated_text_old_seo_title($text, $created, '', [], false),
        'description' => bms_generated_text_old_description($text, $created, ''),
    ];
    $now = static fn(string $text): array => [
        'title' => bms_stream_admin_title_from_body($text, $created, '', []),
        'seo_title' => bms_stream_generated_seo_title($text, $created, '', []),
        'description' => bms_stream_generated_description($text, $created, ''),
    ];
    bts_expect($old($hearts) === ['title' => 'I', 'seo_title' => 'I', 'description' => 'I'] && $old($list)['title'] === 'Intro',
        'v0.8.7\'s generator reads "I <3 this" as "I" and the list as "Intro"');
    bts_expect($now($hearts) === ['title' => $hearts, 'seo_title' => $hearts, 'description' => $hearts] && $now($list)['title'] !== 'Intro' && $old($plain) === $now($plain),
        'Saving now makes them from the whole text, and the plain text as v0.8.7 did');

    bms_upsert_database_content(['slug' => $slug, 'title' => 'Current fixture title', 'description' => 'Current description.', 'seo_title' => 'Current search title',
        'body' => 'Current text of the post.', 'date' => '2026-04-02', 'stream_created_at' => $created], 'published', $slug . '.md', $ownerId);
    $postId = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug='{$slug}' AND post_type='stream'")->fetchColumn();
    bts_expect($postId > 0, 'The published post is ready');

    // A revision as v0.8.7 stored it: its values in the title column and in
    // the front matter, with the text they were made from.
    $revision = static function (string $text, array $values, string $stamp) use ($pdo, $prefix, $slug, $created, $postId, $ownerId): int {
        $frontMatter = json_encode(['title' => $values['title'], 'slug' => $slug, 'status' => 'published', 'content_type' => 'stream', 'date' => substr($created, 0, 10),
            'description' => $values['description'], 'category' => 'Stream', 'tags' => [], 'featured_media' => '', 'media_gallery' => [], 'stream_created_at' => $created,
            'seo_title' => $values['seo_title'], 'robots' => ''], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO `{$prefix}revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at)"
            . " VALUES (?, ?, ?, 'published', ?, ?, ?, ?, 'database', ?, ?, ?)")
            ->execute([$postId, $slug, $values['title'], $slug . '.md', 'content/revisions/' . $slug . '/' . $stamp . '-published.md', $text, $frontMatter,
                hash('sha256', $text . "\n" . $frontMatter), $ownerId, DateTimeImmutable::createFromFormat('Ymd-His', $stamp)->format('Y-m-d H:i:s')]);
        return (int)$pdo->lastInsertId();
    };
    $ids = [
        'generated' => $revision($hearts, $old($hearts), '20260402-091500'),
        'owner' => $revision($hearts, ['title' => 'Hearts', 'seo_title' => 'Hearts and more', 'description' => 'Own words about hearts.'], '20260402-091600'),
        'mixed' => $revision($list, ['seo_title' => 'List words'] + $old($list), '20260402-091700'),
        'right' => $revision($plain, $old($plain), '20260402-091800'),
    ];
    $stored = static function () use ($pdo, $prefix, $ids): array {
        return $pdo->query("SELECT * FROM `{$prefix}revisions` WHERE id IN (" . implode(',', $ids) . ') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    };
    $before = $stored();
    $values = static function (int $id) use ($pdo, $prefix): array {
        $row = $pdo->query("SELECT title, description, content_front_matter FROM `{$prefix}posts` WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC) ?: [];
        $frontMatter = json_decode((string)($row['content_front_matter'] ?? ''), true) ?: [];
        return ['title' => $row['title'] ?? null, 'seo_title' => $frontMatter['seo_title'] ?? null, 'description' => $row['description'] ?? null];
    };
    $newest = static function () use ($pdo, $prefix, $slug): int {
        return (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug LIKE '{$slug}-revision-%' ORDER BY id DESC LIMIT 1")->fetchColumn();
    };

    $restored = rr_restore($site, $owner, $ids['generated'], 'current');
    bts_expect($restored['status'] === 302, 'Restore Over Current of a revision whose values v0.8.7 made (HTTP ' . $restored['status'] . ')');
    bts_check_same($values($postId), $now($hearts), 'The post\'s title, search title, and meta description, made from the revision\'s text');
    $public = bts_request($site, '/stream/' . $slug . '/', $guest);
    bts_check($public['status'] === 200 && str_contains($public['body'], '<meta name="description" content="I &lt;3 this">'), 'The public page\'s meta description reads "I <3 this"');

    rr_restore($site, $owner, $ids['owner'], 'current');
    bts_check_same($values($postId), ['title' => 'Hearts', 'seo_title' => 'Hearts and more', 'description' => 'Own words about hearts.'], 'Restore Over Current keeps the values the owner wrote');

    $draft = rr_restore($site, $owner, $ids['mixed'], 'draft');
    $draftId = $newest();
    bts_expect($draft['status'] === 302 && $draftId > 0, 'Restore as Draft of the revision with a search title of the owner\'s makes a draft');
    bts_check_same($values($draftId), ['title' => $now($list)['title'], 'seo_title' => 'List words', 'description' => $now($list)['description']],
        'The draft has the title and meta description made from the whole text, and the owner\'s search title');

    rr_restore($site, $owner, $ids['right'], 'draft');
    bts_check($newest() > $draftId && $values($newest()) === $old($plain), 'A value v0.8.7 already made right is restored as it is');

    bts_check($stored() === $before, 'The stored revisions are not changed');
});

// A revision as early versions kept it (Work 65F): its row holds no text,
// and its text is in its file under content/revisions/. Restoring it
// restores that text, read as Recovery and the Full export read it. A
// revision whose file is not there restores no text, as before.
const RF_TEXT = "The text an earlier version kept in a file.\n\nA second line of it.";
bts_section('Restoring a revision whose text is only in its file', static function () use ($site, &$owner, &$guest, $pdo, $prefix, $ownerId, $root): void {
    $slug = 'file-kept-fixture';
    bms_upsert_database_content(['slug' => $slug, 'title' => 'File kept fixture', 'description' => 'Current description.', 'body' => 'Current text of the post.',
        'date' => '2024-01-01', 'stream_created_at' => '2024-01-01 08:00:00'], 'published', $slug . '.md', $ownerId);
    $postId = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug='{$slug}' AND post_type='stream'")->fetchColumn();
    bts_expect($postId > 0, 'The published post is ready');

    // Rows as early versions kept them, without a body or front matter.
    $revision = static function (string $stamp, ?string $text) use ($pdo, $prefix, $root, $slug, $postId, $ownerId): int {
        $path = 'content/revisions/' . $slug . '/' . $stamp . '-published.md';
        if ($text !== null) {
            @mkdir($root . '/_bonumark_stream/content/revisions/' . $slug, 0775, true);
            file_put_contents($root . '/_bonumark_stream/' . $path, $text);
        }
        $pdo->prepare("INSERT INTO `{$prefix}revisions` (post_id, slug, title, status, original_filename, markdown_path, content_hash, author_id, created_at)"
            . " VALUES (?, ?, 'File kept fixture', 'published', ?, ?, ?, ?, ?)")
            ->execute([$postId, $slug, $slug . '.md', $path, hash('sha256', (string)$text), $ownerId, DateTimeImmutable::createFromFormat('Ymd-His', $stamp)->format('Y-m-d H:i:s')]);
        return (int)$pdo->lastInsertId();
    };
    $file = "---\ntitle: File kept fixture\nslug: {$slug}\nstatus: published\ndate: 2024-01-01\ndescription: The description its file kept.\n---\n\n" . RF_TEXT . "\n";
    $ids = ['file' => $revision('20240101-080000', $file), 'missing' => $revision('20240101-090000', null)];

    // Work 65G: View Content and Compare read the revision's file as
    // Restore reads it (bms_revision_file_text()): the file under
    // content/revisions/ it names. A revision whose path names a file
    // anywhere else shows no text, and offers no Restore.
    $outside = 'content/published/file-kept-elsewhere.md';
    file_put_contents($root . '/_bonumark_stream/' . $outside, "Text of a file outside content/revisions/.\n");
    $pdo->prepare("INSERT INTO `{$prefix}revisions` (post_id, slug, title, status, original_filename, markdown_path, content_hash, author_id, created_at)"
        . " VALUES (?, ?, 'File kept fixture', 'published', ?, ?, '', ?, '2024-01-01 10:00:00')")->execute([$postId, $slug, $slug . '.md', $outside, $ownerId]);
    $ids['outside'] = (int)$pdo->lastInsertId();
    $source = static function (string $html): ?string {
        return preg_match('#<textarea class="revision-source-view" readonly>([^<]*)</textarea>#', $html, $textarea) === 1 ? html_entity_decode($textarea[1], ENT_QUOTES, 'UTF-8') : null;
    };
    $view = static fn(int $id): array => bts_request($site, '/admin/revisions.php?view=' . $id, $owner);
    $compareText = static fn(int $id): string => implode("\n", array_column(rr_diff(bts_request($site, '/admin/compare-revision.php?id=' . $id, $owner)['body']), 1));
    bts_check($source($view($ids['file'])['body']) === $file, 'View Content shows the text of the revision\'s file under content/revisions/');
    bts_check(str_contains($compareText($ids['file']), 'A second line of it.'), 'Compare compares the text of the revision\'s file under content/revisions/');
    $outsideView = $view($ids['outside']);
    bts_check($outsideView['status'] === 200 && $source($outsideView['body']) === null && str_contains($outsideView['body'], 'This revision content is unavailable.'),
        'View Content shows no text for a revision whose path names a file outside content/revisions/, as Restore reads none');
    $outsideCompare = bts_request($site, '/admin/compare-revision.php?id=' . $ids['outside'], $owner);
    bts_check($outsideCompare['status'] === 200 && !str_contains($outsideCompare['body'], 'Text of a file outside') && str_contains($outsideCompare['body'], 'One side of the comparison is missing.'),
        'Compare shows no text for a revision whose path names a file outside content/revisions/');
    $listed = bts_request($site, '/admin/revisions.php?post_id=' . $postId, $owner)['body'];
    $restoreFor = static fn(int $id): int => substr_count($listed, 'name="revision_id" value="' . $id . '"');
    bts_check_same([$restoreFor($ids['file']), $restoreFor($ids['outside'])], [2, 0], 'Revisions offers Restore for the revision with its file, and none for the one whose path names a file outside content/revisions/');
    $pdo->prepare("DELETE FROM `{$prefix}revisions` WHERE id = ?")->execute([$ids['outside']]);
    unset($ids['outside']);
    unlink($root . '/_bonumark_stream/' . $outside);
    $stored = static fn(): array => $pdo->query("SELECT * FROM `{$prefix}revisions` WHERE id IN (" . implode(',', $ids) . ') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $before = $stored();
    bts_expect(count($before) === 2 && $before[0]['content_body'] === null && $before[0]['content_front_matter'] === null, 'The revision\'s row holds no text');
    $post = static fn(int $id): array => $pdo->query("SELECT * FROM `{$prefix}posts` WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC) ?: [];
    $newest = static fn(): int => (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug LIKE '{$slug}-revision-%' ORDER BY id DESC LIMIT 1")->fetchColumn();

    $draft = rr_restore($site, $owner, $ids['file'], 'draft');
    $draftId = $newest();
    bts_expect($draft['status'] === 302 && $draftId > 0, 'Restore as Draft makes a draft (HTTP ' . $draft['status'] . ')');
    bts_check(rr_text($post($draftId)['content_body'] ?? '') === RF_TEXT, 'The draft holds the text of the revision\'s file');
    bts_check(($post($draftId)['description'] ?? '') === 'The description its file kept.', 'The draft has the meta description of the file\'s front matter');

    $over = rr_restore($site, $owner, $ids['file'], 'current');
    $current = $post($postId);
    bts_check($over['status'] === 302 && ($current['status'] ?? '') === 'published' && rr_text($current['content_body'] ?? '') === RF_TEXT,
        'Restore Over Current puts the text of the revision\'s file back on the published post');
    $public = bts_request($site, '/stream/' . $slug . '/', $guest);
    bts_check($public['status'] === 200 && str_contains($public['body'], 'A second line of it.') && !str_contains($public['body'], 'Current text of the post.'), 'The public page shows that text');

    // With no text, a restore would give the post the starting text of an
    // empty post (Work 66A): it is refused, and nothing is made.
    $missing = rr_restore($site, $owner, $ids['missing'], 'draft');
    $missingNotice = $missing['status'] === 302 ? rr_flash(bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', (string)$missing['location']), $owner)['body']) : '';
    bts_check($newest() === $draftId && str_contains($missingNotice, 'This revision has no text to restore.'), 'A revision whose file is not there is not restored: no draft is made, and the owner is told why');

    bts_check($stored() === $before, 'The stored revisions are not changed');
    bts_check(@file_get_contents($root . '/_bonumark_stream/' . $before[0]['markdown_path']) === $file, 'The revision\'s file is kept as it is');
});


// Pages keep revisions (Work 65E): as a Stream Post's save keeps the text it
// replaced, so does a Page's, and the same screens list, view, compare and
// restore them. A Stream Post with the Page's slug keeps its own.
const RP_ORIGINAL = "Lighthouse line stays.\n\nOriginal beam line.";
const RP_EDITED = "Lighthouse line stays.\n\nEdited beam line.";
bts_section('Pages keep revisions', static function () use ($site, &$owner, &$guest, &$sessions, $pdo, $prefix, $ownerId): void {
    $new = bts_request($site, '/admin/page-new.php', $owner);
    $created = bts_request($site, '/admin/page-new.php', $owner, ['csrf_token' => bts_token($new['body']), 'content_kind' => 'page', 'page_title' => 'Lighthouse Page', 'page_slug' => 'lighthouse',
        'body_markdown' => RP_ORIGINAL, 'page_date' => '2026-05-02', 'page_description' => 'About the lighthouse.', 'page_seo_title' => '', 'page_robots' => 'index,follow', 'stream_submit_action' => 'publish']);
    $pages = rr_pages($site, 'lighthouse');
    bts_expect($created['status'] === 302 && count($pages) === 1 && $pages[0]['status'] === 'published', 'The Page is published (HTTP ' . $created['status'] . ', ' . count($pages) . ' Pages)');
    $pageId = (int)$pages[0]['id'];
    bts_check(rr_page_revisions($site, 'lighthouse') === [], 'A new Page has no revisions');

    // A Stream Post with the Page's slug, and a revision of its own.
    bms_upsert_database_content(['slug' => 'lighthouse', 'title' => 'Lighthouse post', 'body' => 'Stream lighthouse text.', 'date' => '2026-05-01', 'stream_created_at' => '2026-05-01 08:00:00'], 'published', 'lighthouse.md', $ownerId);
    $streamId = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE post_type = 'stream' AND slug = 'lighthouse'")->fetchColumn();
    $pdo->prepare("INSERT INTO `{$prefix}revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at)"
        . " VALUES (?, 'stream', 'lighthouse', 'Lighthouse post', 'published', 'lighthouse.md', 'content/revisions/lighthouse/20260501-080000-published.md', 'Stream lighthouse text, before.', '{}', 'database', ?, ?, '2026-05-01 08:00:00')")
        ->execute([$streamId, hash('sha256', 'Stream lighthouse text, before.'), $ownerId]);
    $streamRevision = (int)$pdo->lastInsertId();
    bts_expect($streamId > 0 && $streamRevision > 0, 'A Stream Post with the Page\'s slug has a revision of its own');

    $saved = rr_page_save($site, $owner, 'published', 'lighthouse.md', RP_EDITED);
    $pages = rr_pages($site, 'lighthouse');
    bts_expect($saved['status'] === 302 && count($pages) === 1 && rr_text($pages[0]['content_body']) === RP_EDITED, 'The Page editor saves the published Page');
    $revisions = rr_page_revisions($site, 'lighthouse');
    bts_expect(count($revisions) === 1, 'The save kept one revision of the Page (' . count($revisions) . ' kept)');
    bts_check(rr_text($revisions[0]['content_body']) === RP_ORIGINAL && (int)$revisions[0]['post_id'] === $pageId && $revisions[0]['status'] === 'published',
        'The revision holds the text the save replaced, for the same published Page');
    $pageRevision = (int)$revisions[0]['id'];

    // The Page's revisions are addressed by the Page's id (Work 65F).
    $editor = bts_request($site, '/admin/page-edit.php?id=' . $pageId, $owner);
    bts_check(preg_match('#<span>Saved versions</span><strong>1</strong>#', $editor['body']) === 1 && str_contains($editor['body'], 'href="/admin/revisions.php?post_id=' . $pageId . '"'),
        'The Page editor counts the Page\'s revisions and links to them');
    $list = bts_request($site, '/admin/pages.php', $owner);
    bts_check(str_contains($list['body'], 'href="/admin/revisions.php?post_id=' . $pageId . '"'), 'The Pages list links the Page to its revisions');

    $compareLink = static fn(int $id): string => 'compare-revision.php?id=' . $id . '"';
    $list = bts_request($site, '/admin/revisions.php?post_id=' . $pageId, $owner);
    bts_check($list['status'] === 200 && str_contains($list['body'], 'Page revisions: lighthouse') && str_contains($list['body'], $compareLink($pageRevision)) && !str_contains($list['body'], $compareLink($streamRevision)),
        'Page revisions lists the Page\'s revision, and not the Stream Post\'s of the same slug');
    $list = bts_request($site, '/admin/revisions.php?post_id=' . $streamId, $owner);
    bts_check(str_contains($list['body'], $compareLink($streamRevision)) && !str_contains($list['body'], $compareLink($pageRevision)), 'The Stream Post\'s revisions do not list the Page\'s');
    $list = bts_request($site, '/admin/revisions.php', $owner);
    bts_check(!str_contains($list['body'], $compareLink($pageRevision)), 'Nor does the list of all Stream Post revisions');
    $list = bts_request($site, '/admin/revisions.php?type=page', $owner);
    bts_check(str_contains($list['body'], $compareLink($pageRevision)) && !str_contains($list['body'], $compareLink($streamRevision)), 'The list of all Page revisions lists it, and no Stream Post\'s');

    $view = bts_request($site, '/admin/revisions.php?view=' . $pageRevision, $owner);
    bts_check($view['status'] === 200 && preg_match('#<textarea class="revision-source-view" readonly>([^<]*)</textarea>#', $view['body'], $textarea) === 1
        && rr_text(html_entity_decode($textarea[1], ENT_QUOTES, 'UTF-8')) === RP_ORIGINAL && str_contains($view['body'], '<th>Page</th>'), 'View Content shows the Page revision\'s text among the Page\'s revisions');
    $compare = bts_request($site, '/admin/compare-revision.php?id=' . $pageRevision, $owner);
    bts_check_same(rr_diff($compare['body']), [['same', 'Lighthouse line stays.'], ['removed', 'Original beam line.'], ['added', 'Edited beam line.']], 'Compare of the Page revision with the current Page');
    bts_check(str_contains($compare['body'], 'compared to database published record') && str_contains($compare['body'], 'href="/admin/revisions.php?post_id=' . $pageId . '"'),
        'Compare reads the current Page and links back to the Page\'s revisions');
    $markedContextLinks = [];
    foreach (['/admin/revisions.php?post_id=' . $pageId, '/admin/revisions.php?view=' . $pageRevision, '/admin/compare-revision.php?id=' . $pageRevision, '/admin/revisions.php?post_id=' . $streamId, '/admin/compare-revision.php?id=' . $streamRevision] as $path) {
        preg_match_all('#<a class="admin-context-link is-active" href="[^"]*" aria-current="location"><span>([^<]+)</span></a>#', bts_request($site, $path, $owner)['body'], $marked);
        $markedContextLinks[] = implode(', ', $marked[1]);
    }
    bts_check_same($markedContextLinks, ['Pages', 'Pages', 'Pages', 'Stream posts', 'Stream posts'],
        'The Content navigation marks Pages on the Page\'s revision screens, and Stream posts on the Stream Post\'s');

    $reader = $sessions['commenter'];
    $refused = [bts_request($site, '/admin/revisions.php?post_id=' . $pageId, $reader)['status'], bts_request($site, '/admin/revisions.php?type=page&slug=lighthouse', $reader)['status'], bts_request($site, '/admin/revisions.php?view=' . $pageRevision, $reader)['status'], bts_request($site, '/admin/compare-revision.php?id=' . $pageRevision, $reader)['status']];
    bts_check($refused === [403, 403, 403, 403], 'A commenter cannot open the Page\'s revisions (HTTP ' . implode(', ', $refused) . ')');

    $restored = rr_restore($site, $owner, $pageRevision, 'current');
    bts_expect($restored['status'] === 302, 'Restore Over Current of the Page revision answers with a redirect (HTTP ' . $restored['status'] . ')');
    bts_check(str_ends_with($restored['location'], '/admin/page-edit.php?id=' . $pageId), 'It opens the published Page in the Page editor');
    $pages = rr_pages($site, 'lighthouse');
    bts_check(count($pages) === 1 && (int)$pages[0]['id'] === $pageId && $pages[0]['status'] === 'published' && rr_text($pages[0]['content_body']) === RP_ORIGINAL,
        'The same Page holds the revision text again, still published, with no second copy');
    $revisions = rr_page_revisions($site, 'lighthouse');
    $kept = end($revisions) ?: [];
    bts_check(count($revisions) === 2 && rr_text($kept['content_body'] ?? '') === RP_EDITED && (int)($kept['post_id'] ?? 0) === $pageId && ($kept['status'] ?? '') === 'published',
        'The text it replaced is kept as a new revision of the Page');
    $editor = bts_request($site, $restored['location'], $owner);
    bts_check(str_contains(rr_flash($editor['body']), 'Revision restored over the current published page: “Lighthouse Page”.'), 'The owner is told the Page was restored');
    $public = bts_request($site, '/pages/lighthouse/', $guest);
    bts_check($public['status'] === 200 && str_contains($public['body'], 'Original beam line.') && !str_contains($public['body'], 'Edited beam line.'), 'The public Page shows the restored text');

    $draft = rr_restore($site, $owner, (int)($kept['id'] ?? 0), 'draft');
    $pages = rr_pages($site, 'lighthouse');
    $draftPage = array_values(array_filter($pages, static fn(array $page): bool => $page['status'] === 'draft'))[0] ?? [];
    bts_check($draft['status'] === 302 && count($pages) === 2 && str_starts_with((string)($draftPage['slug'] ?? ''), 'lighthouse-revision-') && rr_text($draftPage['content_body'] ?? '') === RP_EDITED
        && str_ends_with($draft['location'], '/admin/page-edit.php?id=' . (int)($draftPage['id'] ?? 0)),
        'Restore as Draft makes a new draft Page with the revision text, under a slug of its own, and opens it in the Page editor');
    $editor = bts_request($site, $draft['location'], $owner);
    bts_check(str_contains(rr_flash($editor['body']), 'Revision restored as a new draft page: “Lighthouse Page”. Review it before publishing.'), 'The owner is told a draft Page was made');
    $published = array_values(array_filter($pages, static fn(array $page): bool => $page['status'] === 'published'))[0] ?? [];
    bts_check((int)($published['id'] ?? 0) === $pageId && rr_text($published['content_body'] ?? '') === RP_ORIGINAL, 'The published Page is left alone');

    $unpublished = bts_request($site, '/admin/page-unpublish.php', $owner, ['csrf_token' => bts_token($editor['body']), 'file' => 'lighthouse.md']);
    $revisions = rr_page_revisions($site, 'lighthouse');
    $kept = end($revisions) ?: [];
    bts_check($unpublished['status'] === 302 && count($revisions) === 3 && ($kept['status'] ?? '') === 'published' && rr_text($kept['content_body'] ?? '') === RP_ORIGINAL,
        'Moving the Page to drafts keeps the published Page as a revision');

    $stream = rr_posts($site, 'lighthouse');
    $streamRevisions = $pdo->query("SELECT id FROM `{$prefix}revisions` WHERE post_type = 'stream' AND slug = 'lighthouse'")->fetchAll(PDO::FETCH_COLUMN);
    bts_check(count($stream) === 1 && rr_text($stream[0]['content_body']) === 'Stream lighthouse text.' && array_map('intval', $streamRevisions) === [$streamRevision],
        'The Stream Post with the same slug and its revision are left alone');
});


// Record menus (Work 62C): the Stream posts list, and the Actions menu of
// each record, whose buttons change the post they name.
bts_section('A list that can\'t be read says so', static function () use ($site, &$owner, $pdo, $prefix, $ownerId): void {
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        $_SESSION['bms_user_id'] = (int)$arguments[0];
        foreach (['stream' => 'Unread post ', 'page' => 'Unread page '] as $type => $name) {
            foreach ([1, 2, 3, 4] as $number) {
                $slug = bms_slugify($name . $number);
                $page = bms_parse_markdown_string(bms_build_markdown_document(['title' => $name . $number, 'slug' => $slug, 'status' => 'draft', 'content_type' => $type, 'date' => '2026-12-01', 'stream_created_at' => '2026-12-01 10:00:00'], 'Text ' . $number));
                $type === 'page' ? bms_insert_new_page($page, 'pages/drafts', $slug . '.md', (int)$arguments[0]) : bms_upsert_database_content($page, 'drafts', $slug . '.md', (int)$arguments[0]);
            }
        }
        bts_out(true);
        PHP, [$ownerId]);
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $act = static function (string $script, array $form) use ($site, &$owner, $token): string {
        $answer = bts_request($site, '/admin/' . $script, $owner, ['csrf_token' => $token] + $form);
        $html = bts_request($site, (string)parse_url($answer['location'], PHP_URL_PATH) . '?' . (string)parse_url($answer['location'], PHP_URL_QUERY), $owner)['body'];
        preg_match_all('#<div class="flash notice[^"]*"[^>]*>.*?</div></div>#s', $html, $notices);
        return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $notices[0])), ENT_QUOTES, 'UTF-8')));
    };
    foreach ([1, 2, 3] as $number) {
        foreach (['post' => 'delete.php', 'page' => 'page-delete.php'] as $kind => $script) {
            $act($script, ['type' => 'draft', 'post_id' => (string)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug = 'unread-{$kind}-{$number}'")->fetchColumn()]);
        }
    }
    $inTrash = static fn(string $kind): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}trash` WHERE original_status " . ($kind === 'page' ? 'IN' : 'NOT IN') . " ('page_draft', 'page_published')")->fetchColumn();
    bts_expect($inTrash('post') >= 3 && $inTrash('page') >= 3, 'Posts and Pages are in Trash');
    /** What the screen says while $table can't be read: its status, its heading in the list, and the count on the tab $tab. */
    $screen = static function (string $path, string $table, string $tab) use ($site, &$owner, $pdo, $prefix): array {
        $pdo->exec("RENAME TABLE `{$prefix}{$table}` TO `{$prefix}{$table}_away`");
        try {
            $answer = bts_request($site, $path, $owner);
        } finally {
            $pdo->exec("RENAME TABLE `{$prefix}{$table}_away` TO `{$prefix}{$table}`");
        }
        return [$answer['status'], preg_match('#content-list-empty-state"[^>]*>\s*<h2>(.*?)</h2>#s', $answer['body'], $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '', preg_match('#>' . $tab . ' <span>(.*?)</span>#', $answer['body'], $m) === 1 ? $m[1] : ''];
    };
    bts_check_same([$screen('/admin/content.php', 'posts', 'All'), $screen('/admin/pages.php', 'posts', 'All'), $screen('/admin/content.php?status=trash', 'trash', 'Trash'), $screen('/admin/pages.php?status=trash', 'trash', 'Trash')],
        [[503, 'This list can’t be read.', '–'], [503, 'This list can’t be read.', '–'], [503, 'Trash can’t be read.', '–'], [503, 'Page Trash can’t be read.', '–']], 'Content, Pages and both Trash lists say so, and not that they are empty:');
    $partly = $screen('/admin/content.php', 'trash', 'Trash');
    bts_check($partly[0] === 200 && $partly[1] === '' && $partly[2] === '–', 'While only Trash can\'t be read, the posts are listed, and Trash has no count (' . bts_show($partly) . ')');

    foreach (['post' => ['delete-permanent.php', 'empty_trash', 'content.php'], 'page' => ['page-delete-permanent.php', 'empty_page_trash', 'pages.php']] as $kind => [$script, $field]) {
        $before = $inTrash($kind);
        $pdo->exec("RENAME TABLE `{$prefix}trash` TO `{$prefix}trash_away`");
        bts_request($site, '/admin/' . $script, $owner, ['csrf_token' => $token, $field => '1']);
        $pdo->exec("RENAME TABLE `{$prefix}trash_away` TO `{$prefix}trash`");
        $says = html_entity_decode(strip_tags(bts_request($site, '/admin/index.php', $owner)['body']), ENT_QUOTES, 'UTF-8');
        bts_check(str_contains($says, 'Trash can’t be read, so nothing was deleted.') && !str_contains($says, 'emptied.') && $inTrash($kind) === $before, 'Empty Trash, while it can\'t be read, says that nothing was deleted (' . $kind . ')');
        // The second one can't be deleted while a row of another table names it.
        $second = (int)$pdo->query("SELECT id FROM `{$prefix}trash` WHERE original_status " . ($kind === 'page' ? 'IN' : 'NOT IN') . " ('page_draft', 'page_published') ORDER BY deleted_at DESC, id DESC LIMIT 1 OFFSET 1")->fetchColumn();
        $type = (string)$pdo->query("SHOW COLUMNS FROM `{$prefix}trash` LIKE 'id'")->fetch(PDO::FETCH_ASSOC)['Type'];
        $pdo->exec("CREATE TABLE `{$prefix}trash_stays` (trash_id {$type} NOT NULL, FOREIGN KEY (trash_id) REFERENCES `{$prefix}trash` (id)) ENGINE=InnoDB");
        try {
            $pdo->exec("INSERT INTO `{$prefix}trash_stays` VALUES ({$second})");
            $says = $act($script, [$field => '1']);
        } finally {
            $pdo->exec("DROP TABLE IF EXISTS `{$prefix}trash_stays`");
        }
        bts_check(str_contains($says, 'Emptying Trash stopped:') && str_contains($says, '1 of ' . $before . ' was permanently deleted before that. The others are still in Trash.') && !str_contains($says, 'parent row') && $inTrash($kind) === $before - 1, 'When it stops half way it says how many were deleted (' . $says . ')');
        $says = $act($script, [$field => '1']);
        bts_check(str_contains($says, 'rash emptied. ' . ($before - 1) . ' ') && $inTrash($kind) === 0, 'The next time it empties the rest (' . $says . ')');
    }
});

bts_section('Record list and Actions menus', static function () use ($site, &$owner, $pdo, $prefix, $ownerId): void {
    foreach ([['menu-draft', 'drafts', 'Menu draft fixture', '2026-03-01 08:00:00'], ['menu-live', 'published', 'Menu live fixture', '2026-03-02 08:00:00']] as [$slug, $section, $title, $date]) {
        bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => '', 'body' => 'Menu fixture body.', 'date' => substr($date, 0, 10), 'stream_created_at' => $date], $section, $slug . '.md', $ownerId);
        $pdo->prepare("UPDATE `{$prefix}posts` SET created_at=?, published_at=CASE WHEN status='published' THEN ? ELSE NULL END WHERE slug=?")->execute([$date, $date, $slug]);
    }
    // Each record names its post by id (Work 65F).
    $ids = [];
    foreach (['menu-draft', 'menu-live'] as $slug) {
        $ids[$slug] = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug=" . $pdo->quote($slug))->fetchColumn();
    }
    $value = static fn(string $type, string $slug): string => $type . '|' . $ids[$slug];
    $path = '/admin/content.php?q=' . rawurlencode('Menu fixture body');
    $list = bts_request($site, $path, $owner);
    $xpath = cm_xpath($list['body']);

    $header = $xpath->query('//*[@role="list"][@aria-label="Stream posts"]/preceding-sibling::*[1]')->item(0);
    $columns = $header === null ? [] : array_map(static fn(DOMNode $column): string => cm_text($column), iterator_to_array($xpath->query('./span', $header)));
    bts_check($header instanceof DOMElement && $header->getAttribute('aria-hidden') === 'true' && $columns === ['', 'Post', 'Status', 'Date', 'Actions'],
        'Above the records, a column header row reads Post | Status | Date | Actions, hidden from assistive technology (' . implode(' | ', $columns) . ')');
    $records = $xpath->query('//*[@role="list"][@aria-label="Stream posts"]');
    $holder = $records->item(0);
    $items = $holder === null ? [] : array_map(static fn(DOMNode $item): string => (string)$xpath->evaluate('string(.//input[@name="selected[]"]/@value)', $item), iterator_to_array($xpath->query('./*[@role="listitem"]', $holder)));
    bts_check($records->length === 1 && $items === [$value('published', 'menu-live'), $value('draft', 'menu-draft')] && $xpath->query('//input[@name="selected[]"]')->length === 2,
        'The records form one list named Stream posts, one list item per post (' . implode(', ', $items) . ')');

    $menus = cm_menus($list['body']);
    foreach ([$value('published', 'menu-live') => 'Menu live fixture', $value('draft', 'menu-draft') => 'Menu draft fixture'] as $key => $title) {
        $record = (array)($menus[$key] ?? []);
        bts_check(($record['menus'] ?? 0) === 1 && ($record['summary'] ?? '') === 'Actions for ' . $title && ($record['outside'] ?? -1) === 0,
            'A record has one Actions disclosure, named for its post, which holds every form of the record (' . ($record['summary'] ?? 'none') . ')');
    }
    $labels = static fn(array $menus, string $value): array => array_keys((array)($menus[$value]['forms'] ?? []));
    bts_check($labels($menus, $value('draft', 'menu-draft')) === ['Publish', 'Move to Trash'], 'A draft\'s Actions menu offers Publish and Move to Trash (' . implode(', ', $labels($menus, $value('draft', 'menu-draft'))) . ')');
    bts_check($labels($menus, $value('published', 'menu-live')) === ['Pin to Stream', 'Move to drafts', 'Move to Trash'],
        'A published post\'s Actions menu offers Pin to Stream, Move to drafts and Move to Trash (' . implode(', ', $labels($menus, $value('published', 'menu-live'))) . ')');

    $post = static function (string $slug) use ($pdo, $prefix): array {
        // A trashed post's row holds its slug with a mark after it.
        $statement = $pdo->prepare("SELECT status, is_pinned FROM `{$prefix}posts` WHERE slug=? OR slug LIKE CONCAT(?, '~trash~%')");
        $statement->execute([$slug, $slug]);
        return (array)$statement->fetch(PDO::FETCH_ASSOC);
    };
    $press = static function (string $value, string $label) use ($site, &$owner, $path): array {
        return cm_press($site, $owner, bts_request($site, $path, $owner)['body'], $value, $label);
    };

    $response = $press($value('published', 'menu-live'), 'Pin to Stream');
    bts_check($response['status'] === 302 && (int)($post('menu-live')['is_pinned'] ?? 0) === 1, 'Pin to Stream pins the post');
    $list = bts_request($site, $path, $owner);
    bts_check($labels(cm_menus($list['body']), $value('published', 'menu-live')) === ['Unpin from Stream', 'Move to drafts', 'Move to Trash'],
        'A pinned post\'s Actions menu offers Unpin from Stream in place of Pin to Stream');
    $pinnedCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts` WHERE post_type='stream' AND status='published' AND is_pinned=1")->fetchColumn();
    $tab = array_values(array_filter(bts_links(bts_landmark($list['body'], 'content-filter')), static fn(array $link): bool => str_starts_with($link['label'], 'Pinned')))[0] ?? [];
    $pinnedView = bts_request($site, (string)($tab['href'] ?? '/admin/content.php?status=none'), $owner);
    $pinnedSlugs = bms_content_test_record_slugs($pinnedView['body']);
    $stillPinned = array_filter($pinnedSlugs, static fn(string $slug): bool => (int)($post($slug)['is_pinned'] ?? 0) === 1);
    bts_check(preg_replace('/\s+/', ' ', (string)($tab['label'] ?? '')) === 'Pinned ' . $pinnedCount && in_array('menu-live', $pinnedSlugs, true) && count($stillPinned) === count($pinnedSlugs),
        'The Pinned filter counts the pinned posts and opens the list of them (' . ($tab['label'] ?? 'no Pinned filter') . ': ' . implode(', ', $pinnedSlugs) . ')');
    $response = $press($value('published', 'menu-live'), 'Unpin from Stream');
    bts_check($response['status'] === 302 && (int)($post('menu-live')['is_pinned'] ?? 1) === 0, 'Unpin from Stream unpins the post');

    $response = $press($value('published', 'menu-live'), 'Move to drafts');
    bts_check($response['status'] === 302 && ($post('menu-live')['status'] ?? '') === 'draft', 'Move to drafts returns the published post to Drafts');
    $response = $press($value('draft', 'menu-draft'), 'Publish');
    bts_check($response['status'] === 302 && ($post('menu-draft')['status'] ?? '') === 'published', 'Publish publishes the draft');
    $response = $press($value('published', 'menu-draft'), 'Move to Trash');
    bts_check($response['status'] === 302 && ($post('menu-draft')['status'] ?? '') === 'trash' && ($post('menu-live')['status'] ?? '') === 'draft',
        'Move to Trash moves only that post to Trash');
});


// Preview mode (Work 62C): an Admin preview draws the post as its permalink
// does, without the visitor's controls: no like button, no comment count
// link, no comments and no site menu, and its back link returns to the
// editor.
bts_section('Preview mode', static function () use ($site, &$owner, &$guest, $pdo, $prefix, $ownerId): void {
    // The public menu is on, as the owner turns it on in Navigation.
    bms_set_setting('primary_navigation_enabled', '1');
    bms_upsert_database_content(['slug' => 'preview-fixture', 'title' => 'Preview fixture', 'description' => '', 'body' => 'Preview fixture body.', 'date' => '2026-03-03', 'stream_created_at' => '2026-03-03 08:00:00'], 'published', 'preview-fixture.md', $ownerId);
    $pdo->exec("UPDATE `{$prefix}posts` SET created_at='2026-03-03 08:00:00', published_at='2026-03-03 08:00:00' WHERE slug='preview-fixture'");
    $postId = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug='preview-fixture'")->fetchColumn();
    $commenterId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='commenter'")->fetchColumn();
    $pdo->prepare("INSERT INTO `{$prefix}comments` (post_slug,post_id,user_id,body,status,created_at,updated_at,approved_at) VALUES ('preview-fixture',?,?,'An approved preview comment.','approved',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute([$postId, $commenterId]);
    $thread = bts_request($site, '/comments.php?slug=preview-fixture', $guest);
    bts_expect(str_contains($thread['body'], 'An approved preview comment.'), 'The post has an approved public comment');

    $editor = '/admin/edit.php?id=' . $postId;
    $pages = ['live' => bts_request($site, '/stream/preview-fixture/', $owner), 'preview' => bts_request($site, '/admin/preview.php?id=' . $postId, $owner)];
    bts_expect($pages['live']['status'] === 200 && $pages['preview']['status'] === 200, 'The permalink and the Admin preview of a published post open');
    $seen = [];
    foreach ($pages as $name => $response) {
        $xpath = cm_xpath($response['body']);
        $card = $xpath->query('//article[@data-stream-card]')->item(0);
        $back = $card === null ? null : $xpath->query('.//a[' . cm_class('stream-meta-pill') . '][not(@data-public-comments)]', $card)->item(0);
        $mount = $xpath->query('//*[@data-comments-mount]')->item(0);
        $seen[$name] = [
            'preview' => $card instanceof DOMElement ? $card->getAttribute('data-preview-mode') : 'no card',
            'like' => $card === null ? -1 : $xpath->query('.//button[@data-stream-like][@data-like-slug="preview-fixture"]', $card)->length,
            'count' => $card === null ? -1 : $xpath->query('.//a[@data-public-comments="preview-fixture"]', $card)->length,
            'back' => [cm_text($back), $back instanceof DOMElement ? $back->getAttribute('href') : ''],
            'mount' => $mount instanceof DOMElement ? $mount->getAttribute('data-comments-slug') . ': ' . cm_text($xpath->query('./p', $mount)->item(0)) : '',
            'notice' => cm_text($xpath->query('//*[@id="comments"]//*[' . cm_class('comment-notice') . ']')->item(0)),
            'form' => $xpath->query('//form[@data-comment-form]')->length,
            'comment' => str_contains($response['body'], 'An approved preview comment.'),
            'menu' => $xpath->query('//*[@data-stream-menu-toggle]')->length,
            'nav' => $xpath->query('//nav[@id="site-primary-nav"]')->length,
            'preview menu' => $xpath->query('//*[@data-preview-menu]')->length,
        ];
    }
    [$live, $preview] = [$seen['live'], $seen['preview']];
    bts_check($live['preview'] === '' && $preview['preview'] === '1', 'Only the preview marks its card as a preview (live: "' . $live['preview'] . '", preview: "' . $preview['preview'] . '")');
    bts_check($live['like'] === 1 && $preview['like'] === 0, 'The permalink has the post\'s like button and the preview has none (' . $live['like'] . ' / ' . $preview['like'] . ')');
    bts_check($live['count'] === 1 && $preview['count'] === 0, 'The permalink links its comment count to the comments and the preview has no such link (' . $live['count'] . ' / ' . $preview['count'] . ')');
    bts_check($live['back'][0] === 'Back to stream' && !str_contains($live['back'][1], '/admin/'), 'The permalink\'s back link reads Back to stream (' . implode(' → ', $live['back']) . ')');
    bts_check($preview['back'] === ['Back to editor', $editor], 'The preview\'s back link reads Back to editor and opens the post in the editor (' . implode(' → ', $preview['back']) . ')');
    bts_check($live['mount'] === 'preview-fixture: Loading comments...' && $preview['mount'] === '', 'The permalink loads the post\'s comments and the preview does not (' . ($live['mount'] ?: 'none') . ' / ' . ($preview['mount'] ?: 'none') . ')');
    bts_check($preview['notice'] === 'Comments are disabled in draft preview. Publish the post before using public comments.' && $preview['form'] === 0 && !$preview['comment'],
        'The preview says comments are off in preview, shows no comment and no comment form (' . ($preview['notice'] ?: 'no notice') . ')');
    bts_check($live['menu'] === 1 && $live['nav'] === 1 && $preview['menu'] === 0 && $preview['nav'] === 0 && $live['preview menu'] + $preview['preview menu'] === 0,
        'The permalink\'s header has the menu button and the Primary menu, the preview\'s has neither (' . $live['menu'] . '+' . $live['nav'] . ' / ' . $preview['menu'] . '+' . $preview['nav'] . ')');
});

// The site header of a theme that declares no site-header layout: core's own
// header, with a status chip, a post count and a menu button.
bts_section('Preview header without a theme header layout', static function () use ($site, &$owner, $pdo, $prefix): void {
    bms_set_setting('primary_navigation_enabled', '1');
    if (!class_exists('ZipArchive')) {
        bts_skip('The header of a theme without a site-header layout', 'ZipArchive is unavailable to build the theme package.');
        return;
    }
    $install = bts_request($site, '/admin/theme-install.php', $owner);
    $package = cm_zip([
        'plain-header/theme.json' => json_encode(['name' => 'Plain Header Fixture', 'slug' => 'plain-header', 'version' => '1.0.0', 'author' => 'Bonumark test',
            'description' => 'A theme without layouts for the Admin content runtime test.', 'screenshot' => '', 'assets' => ['css' => ['assets/css/theme.css'], 'images' => [], 'fonts' => []]], JSON_UNESCAPED_SLASHES),
        'plain-header/assets/css/theme.css' => "body { color: #000; }\n",
    ]);
    $upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => bts_token($install['body']), 'activate_theme' => '1'], ['files' => ['theme_zip' => ['plain-header.zip', 'application/zip', $package]]]);
    $active = (string)$pdo->query("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key='active_public_theme'")->fetchColumn();
    bts_expect($upload['status'] === 302 && $active === 'plain-header', 'A theme without layouts installs and is active (' . ($active ?: 'none') . ')');

    $published = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts` WHERE post_type='stream' AND status='published'")->fetchColumn();
    $header = static function (string $html): array {
        $xpath = cm_xpath($html);
        $element = $xpath->query('//header[' . cm_class('public-site-header') . ']')->item(0);
        return [
            'classes' => $element instanceof DOMElement ? $element->getAttribute('class') : '',
            'status' => cm_text($element === null ? null : $xpath->query('.//*[' . cm_class('meta-chip-status') . ']', $element)->item(0)),
            'count' => $element === null ? [] : array_map(static fn(DOMNode $chip): string => cm_text($chip), iterator_to_array($xpath->query('.//*[' . cm_class('meta-chip-count') . ']', $element))),
            'menu' => $element === null ? -1 : $xpath->query('.//button[@data-stream-menu-toggle]', $element)->length,
            'nav' => $element === null ? -1 : $xpath->query('.//nav[@id="site-primary-nav"]', $element)->length,
            'preview menu' => $xpath->query('//*[@data-preview-menu]')->length,
        ];
    };
    $live = $header(bts_request($site, '/stream/preview-fixture/', $owner)['body']);
    $preview = $header(bts_request($site, '/admin/preview.php?id=' . (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug='preview-fixture'")->fetchColumn(), $owner)['body']);
    bts_expect($live['classes'] !== '' && !str_contains($live['classes'], 'is-declarative-site-header'), 'The permalink draws core\'s own site header (' . $live['classes'] . ')');
    bts_check($live['status'] === 'Live microblog' && $preview['status'] === 'Preview', 'The header\'s status chip reads Live microblog on the permalink and Preview in the preview (' . $live['status'] . ' / ' . $preview['status'] . ')');
    bts_check($live['count'] === [$published . ' posts'] && $preview['count'] === [], 'The header counts the published posts on the permalink and shows no count in the preview (' . implode(', ', $live['count']) . ' / ' . (implode(', ', $preview['count']) ?: 'none') . ')');
    bts_check($live['menu'] === 1 && $live['nav'] === 1 && $preview['menu'] === 0 && $preview['nav'] === 0 && $live['preview menu'] + $preview['preview menu'] === 0,
        'The header has the menu button and the Primary menu on the permalink, and no menu in the preview (' . $live['menu'] . '+' . $live['nav'] . ' / ' . $preview['menu'] . '+' . $preview['nav'] . ')');

    // The header template itself keeps the count and the menu button out of
    // a preview, even when its caller asks for them.
    $rendered = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/appearance.php';
        bts_out((string)bms_render_public_theme_template('header', ['preview_mode' => true, 'site_name' => 'Fixture', 'count_label' => '9 posts', 'show_count_chip' => true, 'show_public_menu' => true,
            'navigation_html' => '<nav id="site-primary-nav" aria-label="Primary menu"><ul class="site-nav-list"><li><a href="/">Home</a></li></ul></nav>']));
        PHP);
    $template = $header($rendered);
    bts_check($template['status'] === 'Preview' && $template['count'] === [] && $template['menu'] === 0,
        'In a preview the header template shows no post count and no menu button, even when its caller asks for them (' . $template['status'] . '; ' . (implode(', ', $template['count']) ?: 'no count') . '; ' . $template['menu'] . ' menu buttons)');

    $themes = bts_request($site, '/admin/theme.php', $owner);
    bts_request($site, '/admin/theme.php', $owner, ['csrf_token' => bts_token($themes['body']), 'theme_action' => 'activate', 'slug' => 'default']);
});


// The editor's photo gallery (Work 62C): the gallery's photos travel, in
// order, as the editor form's hidden media_gallery[] fields, so a save keeps
// the order or stores a new one, the first photo leading.
bts_section('Editor photo gallery', static function () use ($site, &$owner, $pdo, $prefix, $ownerId, $root): void {
    $paths = [];
    foreach (['first', 'second', 'third'] as $name) {
        $paths[] = $path = 'media/2026/03/gallery-' . $name . '.png';
        @mkdir(dirname($root . '/' . $path), 0700, true);
        file_put_contents($root . '/' . $path, (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII='));
    }
    bms_upsert_database_content(['slug' => 'gallery-fixture', 'title' => 'Gallery fixture', 'description' => '', 'body' => 'Gallery fixture body.', 'date' => '2026-03-04',
        'stream_created_at' => '2026-03-04 08:00:00', 'featured_media' => $paths[0], 'media_gallery' => $paths], 'drafts', 'gallery-fixture.md', $ownerId);
    $editorPath = '/admin/edit.php?id=' . (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug='gallery-fixture'")->fetchColumn();
    $stored = static function () use ($pdo, $prefix): array {
        $frontMatter = json_decode((string)$pdo->query("SELECT content_front_matter FROM `{$prefix}posts` WHERE slug='gallery-fixture'")->fetchColumn(), true);
        return [(array)($frontMatter['media_gallery'] ?? []), (string)($frontMatter['featured_media'] ?? '')];
    };
    // The gallery as the editor shows it in its Media tools card: each photo
    // with its picture and its Photo N caption, the count line, and the form
    // fields that carry the gallery.
    $gallery = static function (string $html): array {
        $xpath = cm_xpath($html);
        $tools = $xpath->query('//form[.//textarea[@name="body_markdown"]]//section[@aria-label="Media tools"]')->item(0);
        $photos = $tools === null ? [] : iterator_to_array($xpath->query('.//*[img][span[starts-with(normalize-space(), "Photo ")]]', $tools));
        $add = $tools === null ? null : $xpath->query('.//button[normalize-space(.)="Add Gallery Photo"]', $tools)->item(0);
        return [
            'photos' => array_map(static fn(DOMElement $photo): string => ltrim((string)$xpath->evaluate('string(./img/@src)', $photo), '/') . ' ' . cm_text($photo), $photos),
            'count' => cm_text($tools === null ? null : $xpath->query('.//p[contains(normalize-space(), " of 4 photos")]', $tools)->item(0)),
            'fields' => array_map(static fn(DOMElement $input): string => $input->getAttribute('value'), iterator_to_array($xpath->query('//form[.//textarea[@name="body_markdown"]]//input[@type="hidden"][@name="media_gallery[]"]'))),
            'add' => $add instanceof DOMElement ? $add->getAttribute('data-media-picker-mode') : '',
        ];
    };
    /** Save the editor form as a browser submits it, with the gallery fields $paths and the featured photo the gallery leaves. */
    $save = static function (array $paths, ?string $featured = null) use ($site, &$owner, $editorPath): array {
        $fields = bts_form_fields(bts_request($site, $editorPath, $owner)['body'], 'name="body_markdown"');
        unset($fields['media_gallery[]']);
        $fields['media_gallery'] = $paths;
        if ($featured !== null) {
            $fields['featured_media'] = $featured;
        }
        $fields['stream_submit_action'] = 'save';
        return bts_request($site, $editorPath, $owner, $fields);
    };

    $editor = $gallery(bts_request($site, $editorPath, $owner)['body']);
    bts_check($editor['photos'] === [$paths[0] . ' Photo 1', $paths[1] . ' Photo 2', $paths[2] . ' Photo 3'] && $editor['count'] === '3 of 4 photos',
        'The editor\'s gallery shows the post\'s photos in order, three of four (' . implode(', ', $editor['photos']) . '; ' . $editor['count'] . ')');
    bts_check($editor['fields'] === $paths, 'The editor form carries the gallery as hidden media_gallery[] fields, in order (' . implode(', ', $editor['fields']) . ')');
    bts_check($editor['add'] === 'gallery', 'Add Gallery Photo asks the media picker for a gallery photo (' . ($editor['add'] ?: 'no such button') . ')');

    $response = $save($editor['fields']);
    bts_check($response['status'] === 302 && $stored() === [$paths, $paths[0]], 'Saving the editor as rendered keeps the gallery and its order (' . implode(', ', $stored()[0]) . ')');
    $reordered = [$paths[2], $paths[0], $paths[1]];
    $response = $save($reordered, $paths[2]);
    bts_check($response['status'] === 302 && $stored() === [$reordered, $paths[2]], 'Saving a reordered gallery stores the new order, its first photo featured (' . implode(', ', $stored()[0]) . '; featured ' . $stored()[1] . ')');
    $editor = $gallery(bts_request($site, $editorPath, $owner)['body']);
    bts_check($editor['fields'] === $reordered && ($editor['photos'][0] ?? '') === $paths[2] . ' Photo 1', 'The editor opens the saved gallery in its new order (' . implode(', ', $editor['fields']) . ')');
});

// Compare of long texts (Work 66D): Compare matches the lines between the
// first and last lines two versions share one by one while that takes at
// most a million pairs, about 1,000 lines a side, and past that shows them
// as removed and then added, and says so.
bts_section('Compare of long texts', static function () use ($site, &$owner): void {
    $text = static fn(string $line, int $count): array => array_map(static fn(int $n): string => sprintf($line, $n), range(1, $count));
    $long = $text('Long line %d of the post.', 3000);
    $edited = $long;
    $edited[1499] = 'Line 1500 was edited.';
    $rewritten = $text('Rewritten line %d.', 3000);

    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key,
        'stream_body' => 'A short start.', 'stream_title' => 'Long Fixture', 'stream_slug' => 'long-fixture', 'stream_submit_action' => 'publish']);
    $posts = rr_posts($site, 'long-fixture');
    bts_expect(count($posts) === 1 && $posts[0]['status'] === 'published', 'The composer publishes the post');
    $file = basename((string)$posts[0]['markdown_path']);
    /** Save $lines in the editor, then open Compare for the revision that save kept, of the text it replaced. */
    $saveAndCompare = static function (array $lines) use ($site, &$owner, $file): array {
        bts_expect(rr_editor_save($site, $owner, 'published', $file, implode("\n", $lines))['status'] === 302, 'The editor saves ' . count($lines) . ' lines');
        $revisions = rr_revisions($site, 'long-fixture');
        $started = microtime(true);
        $compare = bts_request($site, '/admin/compare-revision.php?id=' . (int)end($revisions)['id'], $owner);
        return [$compare, microtime(true) - $started, count($revisions), (string)end($revisions)['content_body']];
    };
    bts_expect($saveAndCompare($long)[2] === 1, 'The first save keeps the short text as a revision');

    [$compare, $seconds, $kept, $replaced] = $saveAndCompare($edited);
    bts_expect($kept === 2 && rr_text($replaced) === implode("\n", $long), 'The save keeps the 3,000 lines it replaced as a revision');
    $expected = array_merge(array_map(static fn(string $line): array => ['same', $line], array_slice($long, 0, 1499)),
        [['removed', $long[1499]], ['added', 'Line 1500 was edited.']],
        array_map(static fn(string $line): array => ['same', $line], array_slice($long, 1500)));
    bts_check($compare['status'] === 200 && rr_diff($compare['body']) === $expected && !str_contains($compare['body'], 'differ in too many lines'),
        sprintf('Compare of 3,000 lines with one changed marks that line alone, line by line (HTTP %d, %.2f s)', $compare['status'], $seconds));

    [$compare, $seconds, $kept, $replaced] = $saveAndCompare($rewritten);
    bts_expect($kept === 3 && rr_text($replaced) === implode("\n", $edited), 'The save keeps the edited 3,000 lines as a revision');
    $expected = array_merge(array_map(static fn(string $line): array => ['removed', $line], $edited), array_map(static fn(string $line): array => ['added', $line], $rewritten));
    bts_check($compare['status'] === 200 && rr_diff($compare['body']) === $expected,
        sprintf('Compare of 3,000 lines with every line changed shows the old lines as removed and then the new ones as added (HTTP %d, %.2f s)', $compare['status'], $seconds));
    bts_check(str_contains(rr_flash($compare['body']), 'These versions differ in too many lines to match them one by one.'), 'Compare says it did not match those lines one by one');
});

bts_finish('Admin Content runtime regression');
