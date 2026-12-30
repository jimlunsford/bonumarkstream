<?php
/**
 * Admin addresses content by its id: HTTP regression test (Work 65F).
 *
 * Every Admin screen and action that names a Stream Post or a Page names it
 * by the post's id. For each one this test checks that:
 * - the owner reaches the post by its id;
 * - a commenter is refused, by id as by file, as before;
 * - an unknown id, a post in Trash and a post of the other kind are answered
 *   as an unknown file and a file in Trash are, and change nothing. The two
 *   editors say of a post in Trash that it is there (Work 93);
 * - an address by section and file still works: a GET goes to the screen's
 *   address by id, and a POST from a page opened before is accepted;
 * - an action without the session's token is refused, by id as by file;
 * - a Markdown file with no posts row is answered as before, as an unknown
 *   file is.
 * The screens: the Stream Post editor, Quick Edit, the Page editor, Preview
 * and Revisions. The actions: saving in each editor, Publish, Unpublish,
 * Move to Trash, Pin, Send to followers, the Stream's Quick edit and Move to
 * trash, a Page's Publish, Unpublish and Move to trash, Admin -> Content's
 * bulk actions, the preview of the editor's current content, and the
 * editor's backup copy.
 * Last, the links and forms of Admin -> Content and Pages, the editors,
 * Revisions, Preview, the Stream's cards and a public Page, and the screens
 * a new Page, a new draft and a restored revision open, name each post by
 * its id, and none names it by its section and file. A form sends the id as
 * post_id: no form has a control named id, which would hide the form's own
 * id from scripts.
 *
 * BMS_ADMIN_CONTENT_ID_TEST_SOURCE optionally selects the application tree
 * to test. Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_ADMIN_CONTENT_ID_TEST_SOURCE') ?: dirname(__DIR__);

/** An id no post has. */
const CID_UNKNOWN = 999999999;

/** Write Stream Posts and Pages as Admin stores them, [slug => section]; returns [slug => id]. */
function cid_seed(string $site, array $posts): array
{
    return (array)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $ids = [];
        foreach ($arguments['posts'] as $slug => $section) {
            $post = ['slug' => $slug, 'title' => 'Post ' . $slug, 'description' => '', 'body' => 'The text of ' . $slug . '.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 08:00:00'];
            if ($section === 'scheduled') {
                $post['scheduled_at'] = gmdate('Y-m-d H:i:s', time() + 3 * 86400);
            }
            bms_upsert_database_content($post, $section, $slug . '.md', $owner);
            $statement = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ? AND post_type = ? ORDER BY id DESC LIMIT 1');
            $statement->execute([$slug, str_starts_with($section, 'pages/') ? 'page' : 'stream']);
            $ids[$slug] = (int)$statement->fetchColumn();
        }
        bts_out($ids);
        PHP, ['posts' => $posts]);
}

/** Move posts to Trash as Admin does, [slug => section]: a Stream Post keeps its row, a Page's goes. */
function cid_trash(string $site, array $posts): void
{
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        foreach ($arguments['posts'] as $slug => $section) {
            $file = $slug . '.md';
            if (str_starts_with($section, 'pages/')) {
                $status = $section === 'pages/published' ? 'published' : 'draft';
                $page = bms_find_database_content_by_markdown_path($section, $file);
                bms_record_trashed_page($page, $status, $file, date('Ymd-His') . '-page-' . $status . '-' . $file, '');
                $pdo->prepare('DELETE FROM `' . $prefix . 'post_terms` WHERE post_id = ?')->execute([(int)$page['post_id']]);
                $pdo->prepare('DELETE FROM `' . $prefix . 'posts` WHERE id = ?')->execute([(int)$page['post_id']]);
            } else {
                bms_delete_content_file(['published' => 'published', 'scheduled' => 'scheduled'][$section] ?? 'draft', $file);
            }
        }
        bts_out(true);
        PHP, ['posts' => $posts]);
}

/** A Markdown file in $section with no posts row. */
function cid_no_row(string $site, string $section, string $slug): void
{
    $folder = bts_site($site)['root'] . '/_bonumark_stream/content/' . $section;
    if (!is_dir($folder)) {
        mkdir($folder, 0700, true);
    }
    $type = str_starts_with($section, 'pages/') ? 'page' : 'stream';
    $status = str_ends_with($section, 'published') ? 'published' : 'draft';
    file_put_contents($folder . '/' . $slug . '.md', "---\ntitle: \"A file with no row\"\nslug: \"{$slug}\"\nstatus: \"{$status}\"\ncontent_type: \"{$type}\"\n---\n\nA file with no row.\n");
}

/** The posts row with $id, or [] when there is none. */
function cid_row(string $site, int $id): array
{
    return bts_row($site, 'posts', 'id = ?', [$id]);
}

/** Every post, Trash record, revision and editor copy: what a refused request must leave as it was. */
function cid_state(string $site): array
{
    $state = [];
    foreach (['posts' => 'id, status, slug, post_type, title, is_pinned, content_hash, markdown_path', 'trash' => 'id', 'revisions' => 'id', 'autosaves' => 'id, filename, markdown'] as $table => $columns) {
        $state[$table] = bts_pdo()->query('SELECT ' . $columns . ' FROM `' . bts_site($site)['prefix'] . $table . '` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }
    return $state;
}

/** A path and query, without the site's origin. */
function cid_path(string $url): string
{
    return (string)preg_replace('#^https?://[^/]+#', '', $url);
}

/** The notices a screen shows. */
function cid_notice(string $html): string
{
    preg_match_all('#<div class="flash notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** A screen's heading, or the text of a plain answer. */
function cid_heading(string $html): string
{
    if (preg_match('#<h1[^>]*>(.*?)</h1>#s', $html, $match) === 1) {
        return trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8'));
    }
    return mb_substr(trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'))), 0, 160);
}

/**
 * What an Admin answer tells the owner: its status, and where it sends
 * them and the notice that page shows, or its JSON message, or its heading.
 */
function cid_answer(string $site, array $response, array &$cookies): array
{
    $answer = ['status' => $response['status']];
    $location = cid_path($response['location']);
    if ($location !== '') {
        $next = bts_request($site, $location, $cookies);
        return $answer + ['location' => $location, 'then' => $next['status'], 'notice' => cid_notice($next['body'])];
    }
    $json = json_decode($response['body'], true);
    if (is_array($json)) {
        return $answer + ['json' => array_intersect_key($json, ['ok' => true, 'message' => true])];
    }
    return $answer + ['heading' => cid_heading($response['body'])];
}

/** Every link target, form target and hidden field of a page. */
function cid_targets(string $html): array
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $targets = ['links' => [], 'forms' => []];
    foreach ($xpath->query('//a[@href]') ?: [] as $link) {
        $targets['links'][] = cid_path($link->getAttribute('href'));
    }
    foreach ($xpath->query('//form') ?: [] as $form) {
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"][@name] | .//input[@type="checkbox"][@name]', $form) ?: [] as $input) {
            $fields[] = [$input->getAttribute('name'), $input->getAttribute('value')];
        }
        $id = $form->getAttribute('id');
        foreach ($id === '' ? [] : ($xpath->query('//input[@form="' . $id . '"][@name]') ?: []) as $input) {
            $fields[] = [$input->getAttribute('name'), $input->getAttribute('value')];
        }
        $targets['forms'][] = ['action' => cid_path($form->getAttribute('action')), 'fields' => $fields];
    }
    return $targets;
}

/** The targets of a page that name a post by its section and file: links, forms and fields. */
function cid_by_file(array $targets): array
{
    $found = [];
    foreach ($targets['links'] as $href) {
        if (preg_match('#/admin/(edit|page-edit|quick-edit|preview)\.php\?(.*&)?file=#', $href) === 1 || preg_match('#/admin/revisions\.php\?(.*&)?slug=#', $href) === 1) {
            $found[] = $href;
        }
    }
    foreach ($targets['forms'] as $form) {
        if (preg_match('#\?(.*&)?file=#', $form['action']) === 1) {
            $found[] = 'form to ' . $form['action'];
        }
        foreach ($form['fields'] as [$name, $value]) {
            if ($name === 'file' || ($name === 'selected[]' && str_ends_with($value, '.md'))) {
                $found[] = 'field ' . $name . '=' . $value . ' of the form to ' . ($form['action'] !== '' ? $form['action'] : '(its own address)');
            }
        }
    }
    return $found;
}

/**
 * The forms of a page with a control named $name, inside the form or tied
 * to it by its form attribute, by their action ('' for their own address).
 */
function cid_forms_with_control(string $html, string $name): array
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $found = [];
    foreach ($xpath->query('//form') ?: [] as $form) {
        $id = $form->getAttribute('id');
        $inside = $xpath->query('.//*[@name="' . $name . '"]', $form);
        $tied = $id === '' ? null : $xpath->query('//*[@form="' . $id . '"][@name="' . $name . '"]');
        if (($inside !== false && $inside->length > 0) || ($tied !== null && $tied !== false && $tied->length > 0)) {
            $found[] = cid_path($form->getAttribute('action'));
        }
    }
    return $found;
}

/** Whether a page has a form to $action with the hidden field $name = $value. */
function cid_has_form(array $targets, string $action, string $name, string $value): bool
{
    foreach ($targets['forms'] as $form) {
        if (str_ends_with($form['action'], $action) && in_array([$name, $value], $form['fields'], true)) {
            return true;
        }
    }
    return false;
}

$json = ['headers' => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']];

bts_section('Admin screens name a post by its id', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $owner = bts_login($site);
    $reader = bts_login($site, 'reader');
    $slugs = ['drafts' => 'screen-draft', 'published' => 'screen-published', 'scheduled' => 'screen-scheduled', 'pages/drafts' => 'screen-page-draft', 'pages/published' => 'screen-page-published'];
    $ids = cid_seed($site, array_flip($slugs) + ['screen-trashed' => 'drafts', 'screen-page-trashed' => 'pages/drafts']);
    cid_trash($site, ['screen-trashed' => 'drafts', 'screen-page-trashed' => 'pages/drafts']);
    cid_no_row($site, 'drafts', 'screen-no-row');
    cid_no_row($site, 'pages/drafts', 'screen-page-no-row');
    bts_expect(count(array_filter($ids)) === 7 && (cid_row($site, $ids['screen-trashed'])['status'] ?? '') === 'trash' && cid_row($site, $ids['screen-page-trashed']) === [],
        'The fixture has a post of each section, a Stream Post and a Page in Trash, and files with no row');

    // Each screen: the type its address by file gives each section, and its
    // heading for a post it cannot find.
    $screens = [
        'edit.php' => [['drafts' => 'draft', 'published' => 'published', 'scheduled' => 'scheduled'], 'Stream post not found'],
        'quick-edit.php' => [['drafts' => 'draft', 'published' => 'published', 'scheduled' => 'scheduled'], 'Stream post not found'],
        'page-edit.php' => [['pages/drafts' => 'draft', 'pages/published' => 'published'], 'Page not found'],
        'preview.php' => [['drafts' => 'draft', 'published' => 'published', 'scheduled' => 'scheduled', 'pages/drafts' => 'page-draft', 'pages/published' => 'page-published'], 'Content not found'],
    ];
    $get = static function (string $path, array &$cookies) use ($site): array {
        return cid_answer($site, bts_request($site, $path, $cookies), $cookies);
    };
    foreach ($screens as $screen => [$types, $notFound]) {
        $path = '/admin/' . $screen;
        foreach ($types as $section => $type) {
            $slug = $slugs[$section];
            $id = $ids[$slug];
            $shows = $screen === 'quick-edit.php' ? 'Post ' . $slug : 'The text of ' . $slug . '.';
            $byId = bts_request($site, $path . '?id=' . $id, $owner);
            bts_check($byId['status'] === 200 && str_contains(html_entity_decode($byId['body'], ENT_QUOTES, 'UTF-8'), $shows),
                $screen . ' opens the post in ' . $section . ' by its id (HTTP ' . $byId['status'] . ')');
            $byFile = bts_request($site, $path . '?type=' . $type . '&file=' . $slug . '.md', $owner);
            bts_check($byFile['status'] === 302 && cid_path($byFile['location']) === $path . '?id=' . $id,
                $screen . ' at the address by section and file of the post in ' . $section . ' goes to its address by id (HTTP ' . $byFile['status'] . ' to ' . cid_path($byFile['location']) . ')');
        }
        $first = array_key_first($types);
        $type = $types[$first];
        $id = $ids[$slugs[$first]];
        $refusedById = $get($path . '?id=' . $id, $reader);
        $refusedByFile = $get($path . '?type=' . $type . '&file=' . $slugs[$first] . '.md', $reader);
        bts_check($refusedById['status'] === 403 && $refusedById === $refusedByFile, $screen . ' refuses a commenter by id as by file (' . bts_show($refusedById) . ')');
        $unknownId = $get($path . '?id=' . CID_UNKNOWN, $owner);
        $unknownFile = $get($path . '?type=' . $type . '&file=no-such-post.md', $owner);
        bts_check($unknownId === ['status' => 404, 'heading' => $notFound] && $unknownId === $unknownFile, $screen . ' answers an unknown id as an unknown file (' . bts_show($unknownId) . ')');
        $isPage = $screen === 'page-edit.php';
        $trashedId = $get($path . '?id=' . $ids[$isPage ? 'screen-page-trashed' : 'screen-trashed'], $owner);
        $trashedFile = $get($path . '?type=' . $type . '&file=' . ($isPage ? 'screen-page-trashed' : 'screen-trashed') . '.md', $owner);
        $inTrash = match ($screen) { 'edit.php' => 'This post is in Trash', 'page-edit.php' => 'This Page is in Trash', default => $notFound };
        bts_check($trashedId === ['status' => 404, 'heading' => $inTrash] && $trashedFile === $unknownFile, $screen . ' answers a post in Trash by id with "' . $inTrash . '", and by file as an unknown file (' . bts_show($trashedId) . ')');
        $noRow = $get($path . '?type=' . $type . '&file=' . ($isPage ? 'screen-page-no-row' : 'screen-no-row') . '.md', $owner);
        bts_check($noRow === $unknownFile, $screen . ' answers a file with no row as before, as an unknown file (' . bts_show($noRow) . ')');
        if ($screen !== 'preview.php') {
            $other = $get($path . '?id=' . $ids[$isPage ? 'screen-draft' : 'screen-page-draft'], $owner);
            bts_check($other === $unknownFile, $screen . ' answers the id of a ' . ($isPage ? 'Stream Post' : 'Page') . ' as an unknown id (' . bts_show($other) . ')');
            $otherSection = $get($path . '?type=published&id=' . $id, $owner);
            $otherSectionFile = $get($path . '?type=published&file=' . $slugs[$first] . '.md', $owner);
            bts_check($otherSection === $otherSectionFile && $otherSection['status'] === 404, $screen . ' with a section the post is not in answers by id as by file: not found');
        }
    }
    $framed = bts_request($site, '/admin/preview.php?type=draft&file=screen-draft.md&frame=1', $owner);
    bts_check(cid_path($framed['location']) === '/admin/preview.php?id=' . $ids['screen-draft'] . '&frame=1', 'An address by file keeps the rest of its query when it goes to the address by id (' . cid_path($framed['location']) . ')');
    bts_check(bts_request($site, '/admin/edit.php?id=0' . $ids['screen-draft'], $owner)['status'] === 404 && bts_request($site, '/admin/edit.php?id=' . $ids['screen-draft'] . 'x', $owner)['status'] === 404,
        'An id that is not a plain number names no post');
    bts_site_stop($site);
});

bts_section('Revisions name a post by its id', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $owner = bts_login($site);
    $reader = bts_login($site, 'reader');
    $ids = cid_seed($site, ['history-post' => 'published', 'history-trashed' => 'drafts', 'history-page' => 'pages/drafts', 'history-page-trashed' => 'pages/drafts', 'history-quiet' => 'drafts']);
    $revisions = (array)bts_run($site, <<<'PHP'
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, created_at) VALUES (?, ?, ?, ?, 'draft', ?, '', ?, '{}', 'database', ?, UTC_TIMESTAMP())");
        $made = [];
        foreach ($arguments['posts'] as $slug => [$id, $type]) {
            $body = 'An earlier text of ' . $slug . '.';
            $insert->execute([$id, $type, $slug, 'Post ' . $slug, $slug . '.md', $body, hash('sha256', $body)]);
            $made[$slug] = (int)$pdo->lastInsertId();
        }
        bts_out($made);
        PHP, ['posts' => ['history-post' => [$ids['history-post'], 'stream'], 'history-trashed' => [$ids['history-trashed'], 'stream'], 'history-page' => [$ids['history-page'], 'page'], 'history-page-trashed' => [$ids['history-page-trashed'], 'page']]]);
    cid_trash($site, ['history-trashed' => 'drafts', 'history-page-trashed' => 'pages/drafts']);
    $listed = static fn(string $html): int => substr_count($html, '<td class="title-column">');
    $list = static fn(string $path, array &$cookies): array => bts_request($site, $path, $cookies);

    $byId = $list('/admin/revisions.php?post_id=' . $ids['history-post'], $owner);
    bts_check($byId['status'] === 200 && cid_heading($byId['body']) === 'Revisions: history-post' && $listed($byId['body']) === 1 && str_contains($byId['body'], 'view=' . $revisions['history-post']),
        'Revisions lists a Stream Post\'s revisions by its id (HTTP ' . $byId['status'] . ', ' . cid_heading($byId['body']) . ')');
    $pageById = $list('/admin/revisions.php?post_id=' . $ids['history-page'], $owner);
    bts_check($pageById['status'] === 200 && cid_heading($pageById['body']) === 'Page revisions: history-page' && $listed($pageById['body']) === 1,
        'Revisions lists a Page\'s revisions by its id (' . cid_heading($pageById['body']) . ')');
    $viewed = $list('/admin/revisions.php?post_id=' . $ids['history-post'] . '&view=' . $revisions['history-post'], $owner);
    bts_check($viewed['status'] === 200 && str_contains($viewed['body'], 'An earlier text of history-post.'), 'Revisions shows a revision of the post it lists by id');
    foreach ([
        ['/admin/revisions.php?slug=history-post', '/admin/revisions.php?post_id=' . $ids['history-post'], 'A Stream Post\'s'],
        ['/admin/revisions.php?type=page&slug=history-page', '/admin/revisions.php?post_id=' . $ids['history-page'], 'A Page\'s'],
        ['/admin/revisions.php?slug=history-post&view=' . $revisions['history-post'], '/admin/revisions.php?post_id=' . $ids['history-post'] . '&view=' . $revisions['history-post'], 'A revision\'s'],
        ['/admin/revisions.php?slug=history-trashed', '/admin/revisions.php?post_id=' . $ids['history-trashed'], 'A Stream Post in Trash\'s'],
    ] as [$old, $new, $what]) {
        $moved = $list($old, $owner);
        bts_check($moved['status'] === 302 && cid_path($moved['location']) === $new, $what . ' address by slug goes to its address by id (' . cid_path($moved['location']) . ')');
    }
    $trashed = $list('/admin/revisions.php?post_id=' . $ids['history-trashed'], $owner);
    bts_check(cid_heading($trashed['body']) === 'Revisions: history-trashed' && $listed($trashed['body']) === 1, 'A Stream Post in Trash keeps its revisions at its address by id');
    $pageTrashed = $list('/admin/revisions.php?type=page&slug=history-page-trashed', $owner);
    bts_check($pageTrashed['status'] === 200 && cid_heading($pageTrashed['body']) === 'Page revisions: history-page-trashed' && $listed($pageTrashed['body']) === 1,
        'A Page in Trash, which has no row, still lists its revisions at its address by slug, as before (HTTP ' . $pageTrashed['status'] . ')');
    $unknown = $list('/admin/revisions.php?post_id=' . CID_UNKNOWN, $owner);
    $unknownSlug = $list('/admin/revisions.php?slug=no-such-post', $owner);
    bts_check($unknown['status'] === 200 && $listed($unknown['body']) === 0 && $unknownSlug['status'] === 200 && $listed($unknownSlug['body']) === 0,
        'An unknown id lists no revisions, as an unknown slug lists none');
    $quiet = $list('/admin/revisions.php?post_id=' . $ids['history-quiet'], $owner);
    bts_check($quiet['status'] === 200 && cid_heading($quiet['body']) === 'Revisions: history-quiet' && $listed($quiet['body']) === 0, 'A post with no revisions lists none at its address by id');
    $refusedById = $list('/admin/revisions.php?post_id=' . $ids['history-post'], $reader);
    $refusedBySlug = $list('/admin/revisions.php?slug=history-post', $reader);
    $refusedPage = $list('/admin/revisions.php?post_id=' . $ids['history-page'], $reader);
    bts_check($refusedById['status'] === 403 && $refusedBySlug['status'] === 403 && $refusedPage['status'] === 403 && cid_heading($refusedById['body']) === cid_heading($refusedBySlug['body']),
        'Revisions refuses a commenter by id as by slug');
    bts_site_stop($site);
});

bts_section('The editors save a post named by its id', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $owner = bts_login($site);
    $reader = bts_login($site, 'reader');
    // Each editor: its fixture section, the type its form sends, a marker
    // of its form, the field the save changes, and the column that shows it.
    $editors = [
        'edit.php' => ['drafts', 'draft', 'name="body_markdown"', 'body_markdown', 'content_body', ['stream_submit_action' => 'save']],
        'page-edit.php' => ['pages/drafts', 'draft', 'name="body_markdown"', 'body_markdown', 'content_body', ['stream_submit_action' => 'save']],
        'quick-edit.php' => ['drafts', 'draft', 'name="stream_title"', 'stream_title', 'title', []],
    ];
    foreach ($editors as $screen => [$section, $type, $marker, $field, $column, $extra]) {
        $base = str_replace('.php', '', $screen);
        $ids = cid_seed($site, [$base . '-by-id' => $section, $base . '-by-file' => $section, $base . '-kept' => $section, $base . '-other' => $section, $base . '-trashed' => $section]);
        cid_trash($site, [$base . '-trashed' => $section]);
        $path = '/admin/' . $screen;
        $form = static function (string $slug) use ($site, &$owner, $path, $ids, $marker, $extra): array {
            $page = bts_request($site, $path . '?id=' . $ids[$slug], $owner);
            return bts_form_fields($page['body'], $marker) + $extra;
        };
        $saved = static fn(string $slug): string => trim((string)(cid_row($site, $ids[$slug])[$column] ?? ''));

        $fields = $form($base . '-by-id');
        bts_check(($fields['post_id'] ?? '') === (string)$ids[$base . '-by-id'] && !isset($fields['file']), $screen . '\'s form names the post by its id, not its file');
        $response = bts_request($site, $path . '?id=' . $ids[$base . '-by-id'], $owner, [$field => 'Saved by id.'] + $fields);
        bts_check($response['status'] === 302 && cid_path($response['location']) === $path . '?id=' . $ids[$base . '-by-id'] && $saved($base . '-by-id') === 'Saved by id.',
            $screen . ' saves the post its address names by id, and returns to that address (HTTP ' . $response['status'] . ' to ' . cid_path($response['location']) . ')');

        // A page opened before sent its section and file, to its own address.
        $fields = $form($base . '-by-file');
        unset($fields['post_id']);
        $legacy = $path . '?type=' . $type . '&file=' . $base . '-by-file.md';
        $response = bts_request($site, $legacy, $owner, [$field => 'Saved by file.', 'file' => $base . '-by-file.md'] + $fields);
        bts_check($response['status'] === 302 && cid_path($response['location']) === $path . '?id=' . $ids[$base . '-by-file'] && $saved($base . '-by-file') === 'Saved by file.',
            $screen . ' still accepts a form sent to its address by section and file (HTTP ' . $response['status'] . ' to ' . cid_path($response['location']) . ')');

        // The address names the post a form saves.
        $fields = $form($base . '-by-file');
        $before = $saved($base . '-other');
        $response = bts_request($site, $legacy, $owner, [$field => 'Saved at the address by file.', 'file' => $base . '-by-file.md', 'post_id' => (string)$ids[$base . '-other']] + $fields);
        bts_check($saved($base . '-by-file') === 'Saved at the address by file.' && $saved($base . '-other') === $before,
            $screen . ' saves the post its address names, whatever id the form carries');

        $fields = $form($base . '-kept');
        $state = cid_state($site);
        $refused = bts_request($site, $path . '?id=' . $ids[$base . '-kept'], $reader, [$field => 'Refused.', 'csrf_token' => bts_token(bts_request($site, '/account.php', $reader)['body'])] + $fields);
        bts_check($refused['status'] === 403 && cid_state($site) === $state, $screen . ' refuses a commenter\'s save by id, and changes nothing (HTTP ' . $refused['status'] . ')');
        $noToken = bts_request($site, $path . '?id=' . $ids[$base . '-kept'], $owner, [$field => 'No token.', 'csrf_token' => str_repeat('0', 64)] + $fields);
        bts_check($noToken['status'] === 403 && cid_state($site) === $state, $screen . ' refuses a save by id without the session\'s token, and changes nothing (HTTP ' . $noToken['status'] . ')');
        foreach (['an unknown id' => CID_UNKNOWN, 'a post in Trash' => $ids[$base . '-trashed']] as $what => $id) {
            $missing = cid_answer($site, bts_request($site, $path . '?id=' . $id, $owner, [$field => 'Missing.'] + $fields), $owner);
            // An editor keeps what was typed, and its address says where the post is.
            $answers = ($missing['then'] ?? $missing['status']) === 404 && ($missing['status'] === 404 || ($id !== CID_UNKNOWN && $screen !== 'quick-edit.php' && str_starts_with($missing['location'], $path . '?id=' . $id . '&typed=')));
            bts_check($answers && cid_state($site) === $state, $screen . ' answers a save for ' . $what . ' as not found, and changes nothing (' . bts_show($missing) . ')');
        }
    }
    bts_site_stop($site);
});

bts_section('Admin actions name a post by its id', static function () use ($source, $json): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $owner = bts_login($site);
    $reader = bts_login($site, 'reader');
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $readerToken = bts_token(bts_request($site, '/account.php', $reader)['body']);
    $common = cid_seed($site, ['action-trashed' => 'drafts', 'action-trashed-published' => 'published', 'action-page-trashed' => 'pages/drafts', 'action-page-trashed-published' => 'pages/published',
        'action-other-draft' => 'drafts', 'action-other-published' => 'published', 'action-other-page' => 'pages/drafts', 'action-other-page-published' => 'pages/published']);
    cid_trash($site, ['action-trashed' => 'drafts', 'action-trashed-published' => 'published', 'action-page-trashed' => 'pages/drafts', 'action-page-trashed-published' => 'pages/published']);
    foreach (['drafts', 'published', 'pages/drafts', 'pages/published'] as $section) {
        cid_no_row($site, $section, 'action-no-row');
    }
    $status = static fn(array $row): string => (string)($row['status'] ?? 'gone');
    $notice = static fn(string $text): callable => static fn(array $row, array $answer): bool => str_contains((string)($answer['notice'] ?? ''), $text);
    // Each action: its endpoint, the section of its post, its other fields,
    // what the owner's request did, where it sends the owner (with {id}),
    // and whether an unknown post sends the owner to the same place.
    $actions = [
        'Publish' => ['publish.php', 'drafts', [], static fn(array $row): bool => $row['status'] === 'published', '/admin/edit.php?id={id}', true],
        'Publish a scheduled post' => ['publish.php', 'scheduled', ['type' => 'scheduled'], static fn(array $row): bool => $row['status'] === 'published', '/admin/edit.php?id={id}', true],
        'Unpublish' => ['unpublish.php', 'published', [], static fn(array $row): bool => $row['status'] === 'draft', '/admin/content.php?status=draft', true],
        'Move to Trash' => ['delete.php', 'drafts', ['type' => 'draft'], static fn(array $row): bool => $row['status'] === 'trash', '/admin/content.php', true],
        'Move a published post to Trash' => ['delete.php', 'published', ['type' => 'published'], static fn(array $row): bool => $row['status'] === 'trash', '/admin/content.php', true],
        'Pin' => ['pin.php', 'published', ['action' => 'pin', 'return_to' => '/admin/content.php'], static fn(array $row): bool => (int)$row['is_pinned'] === 1, '/admin/content.php', true],
        // ActivityPub is off: a post that is found gets as far as saying so.
        'Send to followers' => ['send-to-followers.php', 'published', [], $notice('ActivityPub is not sending posts right now.'), '/admin/edit.php?id={id}', false],
        'Publish a Page' => ['page-publish.php', 'pages/drafts', [], static fn(array $row): bool => $row['status'] === 'published', '/admin/page-edit.php?id={id}', true],
        'Unpublish a Page' => ['page-unpublish.php', 'pages/published', [], static fn(array $row): bool => $row['status'] === 'draft', '/admin/page-edit.php?id={id}', true],
        'Move a Page to Trash' => ['page-delete.php', 'pages/drafts', ['type' => 'draft'], static fn(array $row): bool => $row === [], '/admin/pages.php', true],
        'Move a published Page to Trash' => ['page-delete.php', 'pages/published', ['type' => 'published'], static fn(array $row): bool => $row === [], '/admin/pages.php', true],
        'The Stream\'s Quick edit' => ['stream-quick-edit.php', 'published', ['body' => 'Edited from the Stream.'], static fn(array $row): bool => trim((string)$row['content_body']) === 'Edited from the Stream.', null, true],
        'The Stream\'s Move to trash' => ['stream-trash.php', 'published', ['return_to' => '/'], static fn(array $row): bool => $row['status'] === 'trash', null, true],
    ];
    $n = 0;
    foreach ($actions as $label => [$endpoint, $section, $fields, $done, $location, $sameLocation]) {
        $n++;
        $isPage = str_starts_with($section, 'pages/');
        $ids = cid_seed($site, ['action-' . $n . '-by-id' => $section, 'action-' . $n . '-by-file' => $section, 'action-' . $n . '-kept' => $section]);
        $options = $location === null ? $json : [];
        $send = static function (array $identity, array &$cookies, ?string $csrf) use ($site, $endpoint, $fields, $options, $token): array {
            $form = $identity + $fields + ['csrf_token' => $csrf ?? $token];
            return cid_answer($site, bts_request($site, '/admin/' . $endpoint, $cookies, $form, $options), $cookies);
        };

        $id = $ids['action-' . $n . '-by-id'];
        $answer = $send(['post_id' => (string)$id], $owner, null);
        $row = cid_row($site, $id);
        bts_check($done($row, $answer) && ($location === null ? ($answer['json']['ok'] ?? false) === true : ($answer['location'] ?? '') === str_replace('{id}', (string)$id, $location)),
            $label . ' acts on the post its form names by id (' . bts_show($answer) . ')');
        $answer = $send(['file' => 'action-' . $n . '-by-file.md'], $owner, null);
        bts_check($done(cid_row($site, $ids['action-' . $n . '-by-file']), $answer), $label . ' still accepts a form from a page opened before, which names the post by its file (' . bts_show($answer) . ')');

        $kept = ['post_id' => (string)$ids['action-' . $n . '-kept']];
        $keptFile = ['file' => 'action-' . $n . '-kept.md'];
        $state = cid_state($site);
        $refusedById = $send($kept, $reader, $readerToken);
        $refusedByFile = $send($keptFile, $reader, $readerToken);
        bts_check($refusedById['status'] === 403 && $refusedById === $refusedByFile && cid_state($site) === $state, $label . ' refuses a commenter by id as by file, and changes nothing (' . bts_show($refusedById) . ')');
        // Work 65G: a refused request gets the same answer whether the post
        // it names exists or not.
        $refusedUnknown = $send(['post_id' => (string)CID_UNKNOWN], $reader, $readerToken);
        bts_check($refusedUnknown === $refusedById && cid_state($site) === $state, $label . ' refuses a commenter the same way for a post that does not exist (' . bts_show($refusedUnknown) . ')');
        $noTokenById = $send($kept, $owner, '');
        $noTokenByFile = $send($keptFile, $owner, '');
        bts_check($noTokenById['status'] === 403 && $noTokenById === $noTokenByFile && cid_state($site) === $state, $label . ' refuses a request without the session\'s token by id as by file (' . bts_show($noTokenById) . ')');

        $published = in_array($section, ['published', 'pages/published'], true);
        $unknownFile = $send(['file' => 'no-such-post.md'], $owner, null);
        // Work 65G: an unknown post is answered with a notice that says so,
        // never with an error.
        $said = (string)($unknownFile['notice'] ?? $unknownFile['json']['message'] ?? '');
        bts_check($unknownFile['status'] < 500 && $said !== '', $label . ' answers an unknown post with a notice, not an error (' . bts_show($unknownFile) . ')');
        $comparable = static fn(array $answer): array => $sameLocation ? $answer : array_diff_key($answer, ['location' => true]);
        $cases = [
            'an unknown id' => [['post_id' => (string)CID_UNKNOWN], null],
            'a post in Trash' => [['post_id' => (string)$common[($isPage ? 'action-page-trashed' : 'action-trashed') . ($published ? '-published' : '')]], ['file' => ($isPage ? 'action-page-trashed' : 'action-trashed') . ($published ? '-published' : '') . '.md']],
            'the id of a ' . ($isPage ? 'Stream Post' : 'Page') => [['post_id' => (string)$common[$isPage ? ($published ? 'action-other-published' : 'action-other-draft') : ($published ? 'action-other-page-published' : 'action-other-page')]], null],
            'a file with no row' => [null, ['file' => 'action-no-row.md']],
        ];
        foreach ($cases as $what => [$byId, $byFile]) {
            $answers = [];
            foreach (array_filter([$byId, $byFile]) as $identity) {
                $answers[] = $comparable($send($identity, $owner, null));
            }
            $same = array_filter($answers, static fn(array $answer): bool => $answer === $comparable($unknownFile));
            bts_check($answers !== [] && count($same) === count($answers) && cid_state($site) === $state,
                $label . ' answers ' . $what . ' as an unknown file, and changes nothing (' . bts_show($answers[0] ?? null) . ')');
        }
    }
    bts_site_stop($site);
});

bts_section('Admin -> Content\'s bulk actions select posts by id', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $owner = bts_login($site);
    $reader = bts_login($site, 'reader');
    $ids = cid_seed($site, ['bulk-draft' => 'drafts', 'bulk-scheduled' => 'scheduled', 'bulk-by-file' => 'drafts', 'bulk-published' => 'published', 'bulk-to-trash' => 'drafts', 'bulk-kept' => 'drafts', 'bulk-trashed' => 'drafts', 'bulk-page' => 'pages/drafts']);
    cid_trash($site, ['bulk-trashed' => 'drafts']);
    cid_no_row($site, 'drafts', 'bulk-no-row');
    $bulk = static function (string $action, array $selected, array &$cookies, ?string $csrf = null) use ($site): array {
        $csrf ??= bts_token(bts_request($site, '/admin/content.php', $cookies)['body']);
        return cid_answer($site, bts_request($site, '/admin/content.php', $cookies, ['csrf_token' => $csrf, 'bulk_action' => $action, 'selected' => $selected]), $cookies);
    };
    $status = static fn(string $slug): string => (string)(cid_row($site, $ids[$slug])['status'] ?? 'gone');

    $answer = $bulk('publish', ['draft|' . $ids['bulk-draft']], $owner);
    bts_check($status('bulk-draft') === 'published' && str_contains($answer['notice'] ?? '', '1 post published'),
        'Bulk Publish publishes the draft selected by id (' . ($answer['notice'] ?? '') . ')');
    $answer = $bulk('publish_now', ['scheduled|' . $ids['bulk-scheduled']], $owner);
    bts_check($status('bulk-scheduled') === 'published' && str_contains($answer['notice'] ?? '', '1 post published'),
        'Publish selected now publishes the scheduled post selected by id (' . ($answer['notice'] ?? '') . ')');
    $answer = $bulk('publish', ['draft|bulk-by-file.md'], $owner);
    bts_check($status('bulk-by-file') === 'published', 'Bulk Publish still accepts a post selected by its file in a list opened before (' . ($answer['notice'] ?? '') . ')');
    $answer = $bulk('unpublish', ['published|' . $ids['bulk-published']], $owner);
    bts_check($status('bulk-published') === 'draft', 'Bulk Unpublish moves the post selected by id to drafts (' . ($answer['notice'] ?? '') . ')');
    $answer = $bulk('trash', ['draft|' . $ids['bulk-to-trash']], $owner);
    bts_check($status('bulk-to-trash') === 'trash', 'Bulk Move to Trash moves the post selected by id to Trash (' . ($answer['notice'] ?? '') . ')');

    $state = cid_state($site);
    $readerToken = bts_token(bts_request($site, '/account.php', $reader)['body']);
    $refusedById = $bulk('trash', ['draft|' . $ids['bulk-kept']], $reader, $readerToken);
    $refusedByFile = $bulk('trash', ['draft|bulk-kept.md'], $reader, $readerToken);
    bts_check($refusedById['status'] === 403 && $refusedById === $refusedByFile && cid_state($site) === $state, 'A commenter\'s bulk action is refused by id as by file, and changes nothing');
    $noToken = $bulk('trash', ['draft|' . $ids['bulk-kept']], $owner, '');
    bts_check($noToken['status'] === 403 && cid_state($site) === $state, 'A bulk action without the session\'s token is refused, and changes nothing');
    foreach (['publish' => 'draft', 'unpublish' => 'published', 'trash' => 'draft'] as $action => $type) {
        $unknownFile = $bulk($action, [$type . '|no-such-post.md'], $owner);
        foreach (['an unknown id' => $type . '|' . CID_UNKNOWN, 'a post in Trash' => $type . '|' . $ids['bulk-trashed'], 'a Page' => $type . '|' . $ids['bulk-page'], 'a file with no row' => $type . '|bulk-no-row.md'] as $what => $value) {
            $answer = $bulk($action, [$value], $owner);
            bts_check($answer === $unknownFile && str_contains($answer['notice'] ?? '', 'could not be changed') && cid_state($site) === $state,
                'Bulk ' . $action . ' counts ' . $what . ' as an item it could not change, as an unknown file (' . ($answer['notice'] ?? '') . ')');
        }
    }
    bts_site_stop($site);
});

bts_section('The editor\'s preview and backup copy name the post by its id', static function () use ($source, $json): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $owner = bts_login($site);
    $reader = bts_login($site, 'reader');
    $ids = cid_seed($site, ['copy-post' => 'drafts', 'copy-by-file' => 'drafts', 'current-preview' => 'drafts', 'current-preview-other' => 'drafts']);
    $token = bts_token(bts_request($site, '/admin/edit.php?id=' . $ids['copy-post'], $owner)['body']);
    $readerToken = bts_token(bts_request($site, '/account.php', $reader)['body']);

    // The backup copy: the editor sends the post's id; the copy keeps the
    // post's file name, as one sent with the file does.
    $save = static function (string $key, array $identity, array &$cookies, string $csrf) use ($site): array {
        $response = bts_request($site, '/admin/autosave.php', $cookies, ['csrf_token' => $csrf, 'key' => $key, 'markdown' => 'A backup of ' . $key . '.', 'title' => '', 'slug' => '', 'section' => 'drafts'] + $identity);
        return ['status' => $response['status'], 'ok' => (json_decode($response['body'], true) ?: [])['ok'] ?? null];
    };
    $copy = static function (string $key) use ($site, &$owner): string {
        $answer = json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode($key), $owner)['body'], true) ?: [];
        return (string)($answer['autosave']['fields']['filename'] ?? '(none)');
    };
    $byId = $save('cid-copy-by-id', ['post_id' => (string)$ids['copy-post']], $owner, $token);
    bts_check($byId === ['status' => 200, 'ok' => true] && $copy('cid-copy-by-id') === 'copy-post.md', 'The editor\'s backup copy names the post by its id and keeps its file name (' . $copy('cid-copy-by-id') . ')');
    $byFile = $save('cid-copy-by-file', ['filename' => 'copy-by-file.md'], $owner, $token);
    bts_check($byFile === ['status' => 200, 'ok' => true] && $copy('cid-copy-by-file') === 'copy-by-file.md', 'A backup copy from an editor opened before, which names the file, is still kept');
    $state = cid_state($site);
    $refusedById = $save('cid-copy-refused', ['post_id' => (string)$ids['copy-post']], $reader, $readerToken);
    $refusedByFile = $save('cid-copy-refused', ['filename' => 'copy-post.md'], $reader, $readerToken);
    bts_check($refusedById['status'] === 403 && $refusedById === $refusedByFile && cid_state($site) === $state, 'A commenter\'s backup copy is refused by id as by file');
    $noToken = $save('cid-copy-no-token', ['post_id' => (string)$ids['copy-post']], $owner, '');
    bts_check($noToken['status'] === 403 && cid_state($site) === $state, 'A backup copy without the session\'s token is refused');
    bts_check($save('cid-copy-unknown', ['post_id' => (string)CID_UNKNOWN], $owner, $token) === $save('cid-copy-unknown-file', ['filename' => 'no-such-post.md'], $owner, $token),
        'A backup copy for an unknown id is answered as one for an unknown file');

    // The preview of the editor's current text: the post the editor names
    // keeps its own address when its text would give it the same one.
    $preview = static function (array $identity, array &$cookies, string $csrf) use ($site): array {
        $response = bts_request($site, '/admin/preview-current.php', $cookies, ['csrf_token' => $csrf, 'content_kind' => 'stream', 'type' => 'draft', 'stream_title' => 'Current preview', 'stream_slug' => '',
            'body_markdown' => 'The current text.', 'stream_date' => '2026-01-01'] + $identity);
        preg_match('#/stream/(current-preview[a-z0-9-]*)/#', $response['body'], $match);
        return ['status' => $response['status'], 'text' => str_contains($response['body'], 'The current text.'), 'slug' => $match[1] ?? ''];
    };
    $byId = $preview(['post_id' => (string)$ids['current-preview']], $owner, $token);
    $byFile = $preview(['file' => 'current-preview.md'], $owner, $token);
    bts_check($byId['status'] === 200 && $byId['text'] && $byId === $byFile, 'The preview of the editor\'s current text reads the post by its id as by its file (' . bts_show($byId) . ')');
    $unknownId = $preview(['post_id' => (string)CID_UNKNOWN], $owner, $token);
    $unknownFile = $preview(['file' => 'no-such-post.md'], $owner, $token);
    bts_check($unknownId['status'] === 200 && $unknownId === $unknownFile, 'The preview answers an unknown id as an unknown file (' . bts_show($unknownId) . ')');
    $refused = $preview(['post_id' => (string)$ids['current-preview']], $reader, $readerToken);
    bts_check($refused['status'] === 403, 'The preview refuses a commenter (HTTP ' . $refused['status'] . ')');
    bts_site_stop($site);
});

bts_section('Admin\'s links and forms name each post by its id', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $ids = cid_seed($site, ['links-draft' => 'drafts', 'links-published' => 'published', 'links-scheduled' => 'scheduled', 'links-page' => 'pages/drafts', 'links-page-published' => 'pages/published']);
    // A save in the editor keeps a revision of the published post.
    $editor = bts_request($site, '/admin/edit.php?id=' . $ids['links-published'], $owner);
    bts_request($site, '/admin/edit.php?id=' . $ids['links-published'], $owner, ['body_markdown' => 'The text of links-published, saved again.', 'stream_submit_action' => 'save'] + bts_form_fields($editor['body'], 'name="body_markdown"'));
    $revision = (int)(bts_row($site, 'revisions', 'post_id = ?', [$ids['links-published']], 'id DESC')['id'] ?? 0);
    bts_expect($revision > 0, 'The editor kept a revision of the published post');

    $screens = [
        'Admin -> Content' => '/admin/content.php',
        'Admin -> Content, Published' => '/admin/content.php?status=published',
        'Admin -> Content, Scheduled' => '/admin/content.php?status=scheduled',
        'Admin -> Pages' => '/admin/pages.php',
        'Admin -> Pages, Published' => '/admin/pages.php?status=published',
        'The Stream Post editor' => '/admin/edit.php?id=' . $ids['links-published'],
        'The Stream Post editor, a draft' => '/admin/edit.php?id=' . $ids['links-draft'],
        'Quick Edit' => '/admin/quick-edit.php?id=' . $ids['links-published'],
        'The Page editor' => '/admin/page-edit.php?id=' . $ids['links-page-published'],
        'Revisions' => '/admin/revisions.php?post_id=' . $ids['links-published'],
        'A revision' => '/admin/revisions.php?post_id=' . $ids['links-published'] . '&view=' . $revision,
        'Compare' => '/admin/compare-revision.php?id=' . $revision,
        'Preview' => '/admin/preview.php?id=' . $ids['links-draft'],
        'A Page\'s Preview' => '/admin/preview.php?id=' . $ids['links-page'],
        'The Stream' => '/',
        'A public Page' => '/pages/links-page-published/',
    ];
    $targets = [];
    $namedId = [];
    foreach ($screens as $name => $path) {
        $response = bts_request($site, $path, $owner);
        $targets[$name] = cid_targets($response['body']);
        $byFile = cid_by_file($targets[$name]);
        bts_check($response['status'] === 200 && $byFile === [], $name . ' names no post by its section and file (HTTP ' . $response['status'] . ($byFile === [] ? '' : '; ' . implode(', ', array_slice($byFile, 0, 4))) . ')');
        foreach (cid_forms_with_control($response['body'], 'id') as $action) {
            $namedId[] = $name . ', the form to ' . ($action !== '' ? $action : 'its own address');
        }
    }
    // The forms send a post's id as post_id. A control named id would take
    // the place of its form's own id in scripts, where the editor finds the
    // Publish and Save buttons tied to its form by that id.
    bts_check($namedId === [], 'No form has a control named id, which would hide the form\'s own id from scripts' . ($namedId === [] ? '' : ' (' . implode('; ', array_slice(array_unique($namedId), 0, 6)) . ')'));
    $has = static fn(string $name, string $href): bool => in_array($href, $targets[$name]['links'], true);
    $content = 'Admin -> Content';
    $wanted = [];
    foreach (['links-draft', 'links-published', 'links-scheduled'] as $slug) {
        $id = $ids[$slug];
        foreach (['/admin/edit.php?id=' . $id, '/admin/quick-edit.php?id=' . $id, '/admin/preview.php?id=' . $id, '/admin/revisions.php?post_id=' . $id] as $href) {
            if (!$has($content, $href)) {
                $wanted[] = $href;
            }
        }
    }
    bts_check($wanted === [], 'Admin -> Content links each post\'s editor, Quick Edit, Preview and Revisions by its id' . ($wanted === [] ? '' : ' (missing ' . implode(', ', $wanted) . ')'));
    $published = (string)$ids['links-published'];
    bts_check(cid_has_form($targets[$content], '/admin/pin.php', 'post_id', $published) && cid_has_form($targets[$content], '/admin/unpublish.php', 'post_id', $published)
        && cid_has_form($targets[$content], '/admin/delete.php', 'post_id', $published) && cid_has_form($targets[$content], '/admin/publish.php', 'post_id', (string)$ids['links-draft']),
        'Admin -> Content\'s Pin, Move to drafts, Move to Trash and Publish forms name the post by its id');
    bts_check(cid_has_form($targets[$content], '/admin/content.php', 'selected[]', 'published|' . $published) || cid_has_form($targets[$content], '', 'selected[]', 'published|' . $published),
        'Admin -> Content selects a post for a bulk action by its id');
    $pages = 'Admin -> Pages';
    $pageId = (string)$ids['links-page'];
    bts_check($has($pages, '/admin/page-edit.php?id=' . $pageId) && $has($pages, '/admin/preview.php?id=' . $pageId) && $has($pages, '/admin/revisions.php?post_id=' . $pageId)
        && cid_has_form($targets[$pages], '/admin/page-publish.php', 'post_id', $pageId) && cid_has_form($targets[$pages], '/admin/page-delete.php', 'post_id', $pageId),
        'Admin -> Pages links each Page\'s editor, Preview and Revisions and names it in its forms by its id');
    bts_check(cid_has_form($targets['Admin -> Pages, Published'], '/admin/page-unpublish.php', 'post_id', (string)$ids['links-page-published']), 'Admin -> Pages\' Unpublish form names the Page by its id');
    $editorName = 'The Stream Post editor';
    bts_check($has($editorName, '/admin/preview.php?id=' . $published . '&frame=1') && $has($editorName, '/admin/revisions.php?post_id=' . $published),
        'The Stream Post editor links its post\'s Preview and Revisions by its id');
    bts_check(cid_has_form($targets['The Stream Post editor, a draft'], '/admin/publish.php', 'post_id', (string)$ids['links-draft']) || cid_has_form($targets['The Stream Post editor, a draft'], '', 'post_id', (string)$ids['links-draft']),
        'The Stream Post editor\'s forms name a draft by its id');
    bts_check($has('The Page editor', '/admin/preview.php?id=' . $ids['links-page-published'] . '&frame=1') && $has('The Page editor', '/admin/revisions.php?post_id=' . $ids['links-page-published']),
        'The Page editor links its Page\'s Preview and Revisions by its id');
    bts_check($has('A revision', '/admin/revisions.php?post_id=' . $published) || $has('Revisions', '/admin/revisions.php?post_id=' . $published . '&view=' . $revision),
        'Revisions links a revision of the post by the post\'s id');
    bts_check($has('Compare', '/admin/revisions.php?post_id=' . $published), 'Compare links back to the post\'s revisions by its id');
    bts_check($has('Preview', '/admin/edit.php?id=' . $ids['links-draft']) && $has('A Page\'s Preview', '/admin/page-edit.php?id=' . $ids['links-page']), 'Preview\'s Back to Editor names the post by its id');
    bts_check($has('The Stream', '/admin/edit.php?id=' . $published) && cid_has_form($targets['The Stream'], '/admin/pin.php', 'post_id', $published)
        && cid_has_form($targets['The Stream'], '/admin/stream-trash.php', 'post_id', $published) && cid_has_form($targets['The Stream'], '/admin/stream-quick-edit.php', 'post_id', $published),
        'The Stream\'s card names its post by its id in Open full editor, Pin, Move to trash and Quick edit');
    bts_check($has('A public Page', '/admin/page-edit.php?id=' . $ids['links-page-published']), 'A public Page links the owner to its editor by its id');

    // The screens Admin opens after writing a post name it by its id.
    $pageNew = bts_request($site, '/admin/page-new.php', $owner);
    $created = bts_request($site, '/admin/page-new.php', $owner, ['csrf_token' => bts_token($pageNew['body']), 'page_title' => 'A new Page', 'page_slug' => 'links-new-page', 'body_markdown' => 'A new Page.', 'page_submit_action' => 'draft']);
    $newPage = (int)(bts_row($site, 'posts', 'slug = ? AND post_type = ?', ['links-new-page', 'page'])['id'] ?? 0);
    bts_check($created['status'] === 302 && $newPage > 0 && cid_path($created['location']) === '/admin/page-edit.php?id=' . $newPage, 'A new Page opens in the Page editor by its id (' . cid_path($created['location']) . ')');
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    $continued = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => 'Continued in the editor.', 'stream_slug' => 'links-continued', 'stream_submit_action' => 'continue']);
    $newDraft = (int)(bts_row($site, 'posts', 'slug = ? AND post_type = ?', ['links-continued', 'stream'])['id'] ?? 0);
    bts_check($continued['status'] === 302 && $newDraft > 0 && cid_path($continued['location']) === '/admin/edit.php?id=' . $newDraft, 'Continue in full editor opens the new draft by its id (' . cid_path($continued['location']) . ')');
    $revisions = bts_request($site, '/admin/revisions.php?post_id=' . $published, $owner);
    $restored = bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => bts_token($revisions['body']), 'revision_id' => (string)$revision, 'restore_mode' => 'current']);
    bts_check($restored['status'] === 302 && cid_path($restored['location']) === '/admin/edit.php?id=' . $published, 'A restored revision opens its post in the editor by its id (' . cid_path($restored['location']) . ')');
    bts_site_stop($site);
});

bts_finish('Admin content by id test');
