<?php
/**
 * Pages management and editor HTTP regression against a disposable install
 * (scripts/fixtures/disposable-site.php).
 * Verifies rendered form contracts and database results. The dedicated Page
 * lifecycle suite separately covers identity preservation and failure rollback.
 *
 * Also: the Pages list has a hidden column header row and one list of
 * records, each with one named Actions disclosure holding its forms, whose
 * Publish page, Move to Trash, Restore and Delete permanently buttons change
 * the Page they name. The New, Draft and Published Page editors offer Page
 * cards in Screen Controls, Page actions in the Publish card and the phone
 * action bar, and preview guidance about the page.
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

function bms_pages_test_attributes(string $markup): array
{
    preg_match_all('/([a-zA-Z0-9_-]+)="([^"]*)"/', $markup, $matches, PREG_SET_ORDER);
    $attributes = [];
    foreach ($matches as $match) {
        $attributes[$match[1]] = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
    }
    return $attributes;
}

function bms_pages_test_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

function bms_pages_test_links(string $html): array
{
    preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/s', $html, $matches, PREG_SET_ORDER);
    return array_map(static fn(array $match): array => bms_pages_test_attributes($match[1]) + ['label' => bms_pages_test_text($match[2])], $matches);
}

function bms_pages_test_filters(string $html): array
{
    preg_match_all('/<nav\b([^>]*)>(.*?)<\/nav>/s', $html, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $attributes = bms_pages_test_attributes($match[1]);
        if (($attributes['aria-label'] ?? '') === 'Page status filters') {
            return bms_pages_test_links($match[2]);
        }
    }
    throw new RuntimeException('Missing Page status filters landmark.');
}

function bms_pages_test_records(string $html): array
{
    preg_match_all('/<article\b([^>]*)>(.*?)<\/article>/s', $html, $matches, PREG_SET_ORDER);
    $records = [];
    foreach ($matches as $match) {
        $attributes = bms_pages_test_attributes($match[1]);
        if (in_array('page-content-record', explode(' ', $attributes['class'] ?? ''), true)) {
            preg_match('/<h2\b[^>]*>(.*?)<\/h2>/s', $match[2], $title);
            $records[bms_pages_test_text($title[1] ?? '')] = $match[2];
        }
    }
    return $records;
}

function bms_pages_test_has_link(string $html, string $href, ?string $label = null): bool
{
    return (bool)array_filter(bms_pages_test_links($html), static fn(array $link): bool => ($link['href'] ?? '') === $href && ($label === null || $link['label'] === $label));
}

function bms_pages_test_h1(string $html): array
{
    preg_match_all('/<h1\b[^>]*>(.*?)<\/h1>/s', $html, $matches);
    return array_map('bms_pages_test_text', $matches[1]);
}

/** A page as a DOM, to read its records, menus and forms. */
function bms_pages_test_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

/** A node's text, its white space collapsed; '' for no node. */
function bms_pages_test_node_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/**
 * The records of the Pages list, keyed by title: how many Actions
 * disclosures each has, the disclosure's accessible name, each form in it
 * keyed by its button's label (its action, the fields a browser submits, and
 * the text that describes the button), and how many forms the record has
 * outside the disclosure.
 */
function bms_pages_test_menus(string $html): array
{
    $xpath = bms_pages_test_xpath($html);
    $records = [];
    foreach ($xpath->query('//*[@role="list"][@aria-label="Pages"]/*[@role="listitem"]') as $record) {
        $menus = $xpath->query('.//details[summary]', $record);
        $menu = $menus->item(0);
        $forms = [];
        foreach ($menu === null ? [] : $xpath->query('.//form', $menu) as $form) {
            $fields = [];
            foreach ($xpath->query('.//input[@type="hidden"][@name]', $form) as $input) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
            $button = $xpath->query('.//button[@type="submit"]', $form)->item(0);
            $described = $button instanceof DOMElement && $button->getAttribute('aria-describedby') !== ''
                ? bms_pages_test_node_text($xpath->query('//*[@id="' . $button->getAttribute('aria-describedby') . '"]')->item(0)) : '';
            $forms[bms_pages_test_node_text($button)] = ['action' => $form->getAttribute('action'), 'fields' => $fields, 'described' => $described];
        }
        $summary = $menu === null ? null : $xpath->query('./summary', $menu)->item(0);
        $records[bms_pages_test_node_text($xpath->query('.//h2', $record)->item(0))] = [
            'menus' => $menus->length,
            'summary' => $summary instanceof DOMElement ? $summary->getAttribute('aria-label') : '',
            'forms' => $forms,
            'outside' => $xpath->query('.//form[not(ancestor::details)]', $record)->length,
        ];
    }
    return $records;
}

/** Press the button $label in the Actions menu of the Page titled $title on $html, as a browser submits its form. */
function bms_pages_test_press(string $site, array &$cookies, string $html, string $title, string $label): array
{
    $form = bms_pages_test_menus($html)[$title]['forms'][$label] ?? null;
    if ($form === null) {
        return ['status' => 0, 'headers' => [], 'body' => '', 'location' => ''];
    }
    return bts_request($site, (string)parse_url((string)$form['action'], PHP_URL_PATH), $cookies, $form['fields']);
}

/**
 * What an editor screen offers: its Screen Controls card toggles (value =>
 * label) and the cards they name, the Publish card's links, buttons and
 * note, and the phone action bar, each button with the form it submits.
 */
function bms_pages_test_editor(string $html): array
{
    $xpath = bms_pages_test_xpath($html);
    $toggles = [];
    foreach ($xpath->query('//*[@data-screen-controls]//input[@type="checkbox"][@data-screen-card-toggle]') as $toggle) {
        $value = $toggle->getAttribute('data-screen-card-toggle');
        $card = $xpath->query('//*[@data-editor-card="' . $value . '"]');
        $toggles[$value] = bms_pages_test_node_text($toggle->parentNode) . ' → ' . ($card->length === 1 ? bms_pages_test_node_text($xpath->query('.//h3', $card->item(0))->item(0)) : $card->length . ' cards');
    }
    $controls = static function (string $scope) use ($xpath): array {
        $found = [];
        foreach ($xpath->query($scope . '//*[self::button or self::a]') as $control) {
            $form = $control->getAttribute('form');
            $action = $form === '' ? '' : (string)$xpath->evaluate('string(//form[@id="' . $form . '"]/@action)');
            $target = $control->nodeName === 'a' ? $control->getAttribute('href') : trim($form . ' ' . $action);
            $found[] = bms_pages_test_node_text($control) . ($target === '' ? '' : ' → ' . $target);
        }
        return $found;
    };
    return [
        'toggles' => $toggles,
        'publish' => $controls('//*[@data-editor-card="publish"]'),
        'note' => bms_pages_test_node_text($xpath->query('//*[@data-editor-card="publish"]//*[contains(concat(" ", normalize-space(@class), " "), " publish-card-note ")]')->item(0)),
        'phone' => $controls('//nav[@data-editor-mobile-action-bar]'),
    ];
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Pages Interface Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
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
$sessionTokens = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    $sessionTokens[$username] = $login['token'];
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}

require_once $root . '/_bonumark_stream/app/pages.php';
$owner =& $sessions['owner'];
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$row = static function (string $slug, string $type = 'page') use ($pdo, $prefix): ?array {
    $query = $pdo->prepare("SELECT * FROM `{$prefix}posts` WHERE slug=? AND post_type=?");
    $query->execute([$slug, $type]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
};
// Admin addresses a Page or a Stream Post by its id (Work 65F).
$postId = static fn(string $slug, string $type = 'page'): int => (int)($row($slug, $type)['id'] ?? 0);
$snapshot = static function () use ($pdo, $prefix): array {
    $data = [];
    foreach (['posts', 'post_terms', 'revisions', 'trash'] as $table) {
        $rows = array_map('serialize', $pdo->query("SELECT * FROM `{$prefix}{$table}`")->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $data[$table] = $rows;
    }
    return $data;
};
$new = bts_request($site, '/admin/page-new.php', $owner);
$token = bts_token($new['body']);
foreach (['all', 'draft', 'published', 'trash'] as $status) {
    $response = bts_request($site, '/admin/pages.php?status=' . $status, $owner);
    bts_expect($response['status'] === 200 && bms_pages_test_h1($response['body']) === ['Pages'], 'Empty ' . $status . ' view keeps one Pages heading');
    bts_expect(bms_pages_test_records($response['body']) === [] && str_contains($response['body'], 'content-list-empty-state'), 'Empty ' . $status . ' view explains its empty state');
    bts_expect(bms_pages_test_has_link($response['body'], '/admin/page-new.php', 'New Page'), 'Empty ' . $status . ' view retains New Page');
}

// Deliberately different title/date order, text fields, and content kinds.
$fixtures = [
    ['alpha', 'pages/drafts', 'Amber title marker', 'Description A', 'Draft body A.', '2026-01-05'],
    ['bravo', 'pages/drafts', 'beta draft', 'Quartz description marker', 'Draft body B.', '2026-01-04'],
    ['charlie', 'pages/published', 'Gamma public', '', 'Cobalt body marker with **bold** and markup.', '2026-01-03'],
    ['delta-slugmarker', 'pages/published', 'Delta public', 'Description D', 'Public body D.', '2026-01-02'],
    ['long-page', 'pages/published', 'Zebra <script>alert("title")</script> & ' . trim(str_repeat('Long ', 20)), 'Literal 100%_search marker', 'Safe body.', '2026-01-01'],
    ['trash-old', 'pages/drafts', 'Old discarded draft', 'Deleted draft description', 'Deleted draft body.', '2026-01-06'],
    ['trash-new', 'pages/published', 'New discarded public', 'Deleted public description', 'Deleted public body.', '2026-01-07'],
    ['stream-draft', 'drafts', 'Separate Stream draft', 'Stream only', 'Stream draft body.', '2026-01-08'],
    ['stream-public', 'published', 'Separate Stream public', 'Stream only', 'Stream public body.', '2026-01-09'],
    ['stream-trash', 'drafts', 'Separate Stream trash', 'Stream only', 'Stream trash body.', '2026-01-10'],
];
foreach ($fixtures as [$slug, $section, $title, $description, $bodyText, $date]) {
    bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => $description,
        'body' => $bodyText, 'date' => $date, 'seo_title' => 'Search ' . $slug,
        'robots' => 'noindex,follow'], $section, $slug . '.md', $ownerId);
}
$trashIds = [];
foreach (['trash-old' => 'draft', 'trash-new' => 'published'] as $slug => $status) {
    $original = $row($slug);
    $response = bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => $token, 'type' => $status, 'file' => $slug . '.md']);
    $query = $pdo->prepare("SELECT * FROM `{$prefix}trash` WHERE slug=? AND post_type='page'");
    $query->execute([$slug]);
    $saved = $query->fetch(PDO::FETCH_ASSOC);
    bts_expect($response['status'] === 302 && $saved !== false && $row($slug) === null, 'Native Trash form moves ' . $status . ' Page into database Trash');
    bts_expect($saved['content_body'] === $original['content_body'] && (int)$saved['original_author_id'] === $ownerId, 'Trash preserves ' . $status . ' Page body and author');
    $trashIds[$slug] = (int)$saved['id'];
    $pdo->prepare("UPDATE `{$prefix}trash` SET deleted_at=? WHERE id=?")->execute([$slug === 'trash-old' ? '2026-02-01 10:00:00' : '2026-02-02 10:00:00', $saved['id']]);
}
bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'draft', 'file' => 'stream-trash.md']);
$streamTrash = $pdo->query("SELECT * FROM `{$prefix}trash` WHERE slug='stream-trash'")->fetch(PDO::FETCH_ASSOC);
bts_expect($streamTrash !== false, 'Separate Stream Trash control fixture exists');
$streamBefore = [$row('stream-draft', 'stream'), $row('stream-public', 'stream')];
$beforeRead = $snapshot();

$expectedTitles = [
    'all' => ['Amber title marker', 'beta draft', 'Delta public', 'Gamma public', $fixtures[4][2]],
    'draft' => ['Amber title marker', 'beta draft'],
    'published' => ['Delta public', 'Gamma public', $fixtures[4][2]],
    'trash' => ['New discarded public', 'Old discarded draft'],
];
$views = [];
foreach ($expectedTitles as $status => $titles) {
    $response = bts_request($site, '/admin/pages.php?status=' . $status, $owner);
    $views[$status] = $response['body'];
    bts_expect($response['status'] === 200 && bms_pages_test_h1($response['body']) === ['Pages'], ucfirst($status) . ' filter retains one stable Pages heading');
    bts_expect(array_keys(bms_pages_test_records($response['body'])) === $titles, ucfirst($status) . ' filter preserves membership and title/deletion ordering');
    $filters = bms_pages_test_filters($response['body']);
    bts_expect(array_column($filters, 'label') === ['All 5', 'Drafts 2', 'Published 3', 'Trash 2'], ucfirst($status) . ' counts exclude Stream records and remain unfiltered');
    $active = array_values(array_filter($filters, static fn(array $link): bool => isset($link['aria-current'])));
    $wanted = '/admin/pages.php' . ($status === 'all' ? '' : '?status=' . $status);
    bts_expect(count($active) === 1 && $active[0]['href'] === $wanted, ucfirst($status) . ' selection has accessible current-filter semantics');
    bts_expect(preg_match('/<label\b([^>]*)for="pages_q"[^>]*>Search pages<\/label>/', $response['body'], $label) === 1 && !str_contains($label[1], 'sr-only'), ucfirst($status) . ' search has a visible explicit label');
    bts_expect(!str_contains($response['body'], 'name="selected[]"') && !str_contains($response['body'], 'name="sort"'), ucfirst($status) . ' view does not introduce bulk actions or new sort controls');
    if ($status !== 'all') {
        bts_expect(str_contains($response['body'], 'name="status" value="' . $status . '"'), ucfirst($status) . ' native search retains its status');
    }
}
bts_expect(str_contains($views['trash'], 'Newest deleted first') && str_contains($views['all'], 'Sorted by title'), 'Ordering summaries describe the existing sort behavior');
bts_expect(!str_contains($views['all'], '<script>alert("title")</script>') && str_contains($views['all'], '&lt;script&gt;'), 'Long Page title is escaped in rendered records and actions');
$gamma = bms_pages_test_records($views['published'])['Gamma public'];
bts_expect(str_contains($gamma, 'Cobalt body marker with bold and markup.') && !str_contains($gamma, '<b>markup</b>'), 'Missing description falls back to a plain-text body excerpt');
bts_expect(str_contains($views['draft'], 'URL when published') && str_contains($views['published'], 'Public URL'), 'Draft and published URL labels communicate visibility');
bts_expect(!str_contains($views['all'], '>Database<'), 'Management records omit storage implementation labels');

foreach (['AMBER' => ['Amber title marker'], 'quartz' => ['beta draft'], 'cobalt' => ['Gamma public'], 'slugmarker' => ['Delta public'], '100%_search' => [$fixtures[4][2]], '%_missing' => []] as $query => $titles) {
    $response = bts_request($site, '/admin/pages.php?q=' . rawurlencode(' ' . $query . ' '), $owner);
    bts_expect(array_keys(bms_pages_test_records($response['body'])) === $titles, 'Trimmed case-insensitive literal search preserves ' . $query . ' semantics');
    bts_expect(array_column(bms_pages_test_filters($response['body']), 'label') === ['All 5', 'Drafts 2', 'Published 3', 'Trash 2'], 'Search ' . $query . ' does not alter total filter counts');
}
$response = bts_request($site, '/admin/pages.php?status=trash&q=trash-old.md', $owner);
bts_expect(array_keys(bms_pages_test_records($response['body'])) === ['Old discarded draft'], 'Trash search includes the original filename');
foreach (['draft', 'published', 'trash'] as $status) {
    $response = bts_request($site, '/admin/pages.php?status=' . $status . '&q=no-match', $owner);
    bts_expect(bms_pages_test_records($response['body']) === [] && str_contains($response['body'], 'No matching pages'), $status . ' no-match state is distinct from an empty collection');
    bts_expect(bms_pages_test_has_link($response['body'], '/admin/pages.php?status=' . $status, 'Clear search'), $status . ' no-match clear-search action preserves the filter');
}
$response = bts_request($site, '/admin/pages.php?status=unexpected', $owner);
bts_expect(array_keys(bms_pages_test_records($response['body'])) === $expectedTitles['all'], 'Unknown status falls back to All');
foreach (['draft' => ['alpha', 'Amber title marker'], 'published' => ['charlie', 'Gamma public']] as $status => [$slug, $title]) {
    $record = bms_pages_test_records($views[$status])[$title];
    $editUrl = '/admin/page-edit.php?id=' . $postId($slug);
    $previewUrl = '/admin/preview.php?id=' . $postId($slug);
    bts_expect(bms_pages_test_has_link($record, $editUrl, 'Edit'), $status . ' record exposes Edit as a named action');
    $beforeMenu = explode('<details', $record, 2)[0];
    bts_expect(bms_pages_test_has_link($beforeMenu, $editUrl, 'Edit'), $status . ' Edit is visible outside the Actions disclosure');
    bts_expect(preg_match('/<summary\b[^>]*aria-label="[^"]*' . preg_quote($title, '/') . '[^"]*"/', $record) === 1, $status . ' Actions has a record-specific accessible name');
    bts_expect(bms_pages_test_has_link($record, $previewUrl, 'Preview'), $status . ' preview keeps its existing route');
    $preview = bts_request($site, $previewUrl, $owner);
    bts_expect($preview['status'] === 200 && str_contains($preview['body'], $status === 'draft' ? 'Draft body A.' : 'Cobalt body marker'), $status . ' saved preview renders Page content');
    foreach ([$status === 'published' ? 'page-unpublish.php' : 'page-publish.php', 'page-delete.php'] as $action) {
        bts_expect(str_contains($record, 'action="/admin/' . $action . '"') && str_contains($record, 'name="post_id" value="' . $postId($slug) . '"'), $status . ' record retains native ' . $action . ' form identity');
    }
}
bts_expect(bms_pages_test_has_link($gamma, '/pages/charlie/', 'View page'), 'Published record links to the existing public Page URL');
bts_expect(str_contains($views['trash'], 'name="empty_page_trash"') && str_contains($views['trash'], 'action="/admin/page-restore.php"') && str_contains($views['trash'], 'action="/admin/page-delete-permanent.php"'), 'Trash retains separate empty, restore and permanent-delete forms');
bts_expect(str_contains(strtolower($views['trash']), 'cannot be undone'), 'Permanent deletion has a visible irreversible consequence');
bts_expect($beforeRead === $snapshot(), 'Filtering, searching, list rendering and saved previews do not mutate database content');

$editorPaths = ['New' => '/admin/page-new.php', 'Draft' => '/admin/page-edit.php?id=' . $postId('alpha'), 'Published' => '/admin/page-edit.php?id=' . $postId('charlie')];
foreach ($editorPaths as $kind => $path) {
    $response = bts_request($site, $path, $owner);
    $html = $response['body'];
    bts_expect($response['status'] === 200 && bms_pages_test_h1($html) === [$kind === 'New' ? 'New Page' : 'Edit Page'], $kind . ' editor has one clear heading');
    bts_expect(bms_pages_test_has_link($html, '/admin/pages.php', 'Back to Pages'), $kind . ' editor offers Back to Pages');
    bts_expect(str_contains($html, 'id="stream-editor-form"') && str_contains($html, 'name="content_kind" value="page"'), $kind . ' editor retains shared form and Page identity');
    foreach (['page_title', 'body_markdown', 'page_slug', 'page_date', 'page_description', 'page_seo_title', 'page_robots'] as $field) {
        bts_expect(str_contains($html, 'name="' . $field . '"') && str_contains($html, 'id="' . $field . '"'), $kind . ' editor retains ' . $field);
    }
    foreach (['data-bonumark-editor', 'data-editor-mode="visual"', 'data-editor-mode="markdown"', 'data-editor-mode="preview"', 'data-open-media-picker', 'data-editor-screen-controls-shell', 'data-editor-mobile-action-bar', 'data-editor-card="page-settings"', 'data-editor-card="page-url"'] as $hook) {
        bts_expect(str_contains($html, $hook), $kind . ' editor retains ' . $hook);
    }
    bts_expect(str_contains($html, 'form="stream-editor-form"') && str_contains($html, 'formaction="/admin/preview-current.php"'), $kind . ' editor retains associated mobile/save/current-preview controls');
    bts_expect(!str_contains($html, 'Editing database content record:') && !str_contains($html, 'data-editor-card="stream-post"') && !str_contains($html, 'name="stream_scheduled_at"'), $kind . ' Page surface excludes storage prose and Stream-only settings');
    bts_expect(str_contains($html, 'value="index,follow"') && str_contains($html, 'value="noindex,follow"'), $kind . ' editor retains all indexing choices');
    if ($kind === 'Published') {
        bts_expect(str_contains($html, 'data-page-confirm-slug-change') && str_contains($html, 'name="confirm_slug_change"'), 'Published editor retains URL-change acknowledgement');
        bts_expect(str_contains($html, 'form="unpublish-post-action-form"') && str_contains($html, 'action="/admin/page-unpublish.php"'), 'Published editor retains separate unpublish action');
    } else {
        bts_expect(str_contains($html, '>Save Draft</button>') && str_contains($html, '>Publish Page</button>'), $kind . ' editor distinguishes draft save from publication');
    }
    if ($kind !== 'New') {
        bts_expect(str_contains($html, 'name="type" value="' . strtolower($kind) . '"') && str_contains($html, 'form="trash-post-action-form"'), $kind . ' editor retains existing identity and separate Trash action');
    }
}
$stream = bts_request($site, '/admin/edit.php?id=' . $postId('stream-draft', 'stream'), $owner);
bts_expect($stream['status'] === 200 && str_contains($stream['body'], 'data-bonumark-editor') && str_contains($stream['body'], 'name="stream_title"') && !str_contains($stream['body'], 'name="page_title"'), 'Shared Stream editor remains operational with Stream fields');
bts_expect(str_contains($stream['body'], 'Post Now') && str_contains($stream['body'], 'data-editor-card="stream-post"'), 'Shared Stream editor retains its publishing and settings labels');
$missing = bts_request($site, '/admin/page-edit.php?type=draft&file=missing.md', $owner);
bts_expect($missing['status'] === 404 && str_contains($missing['body'], 'Page not found'), 'Missing Page retains its existing useful 404 response');

// Submit the same field names supplied by the redesigned forms. Detailed
// identity/rollback permutations remain in page-lifecycle-runtime-test.php.
$form = ['content_kind' => 'page', 'page_title' => 'Created through Page interface', 'page_slug' => 'ui-created', 'body_markdown' => "# Interface body\n\nSaved content.", 'page_date' => '2026-03-01', 'page_description' => 'Interface description.', 'page_seo_title' => 'Interface search title', 'page_robots' => 'noindex,follow'];
$response = bts_request($site, '/admin/page-new.php', $owner, ['csrf_token' => $token, 'stream_submit_action' => 'draft'] + $form);
$created = $row('ui-created');
bts_expect($response['status'] === 302 && $created !== null && $created['status'] === 'draft', 'Redesigned New Page native draft action persists a Page');
$editPath = '/admin/page-edit.php?type=draft&file=ui-created.md';
$form['body_markdown'] = 'Saved and published through Page editor.';
$response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'stream_submit_action' => 'publish', 'type' => 'draft', 'file' => 'ui-created.md'] + $form);
$saved = $row('ui-created');
bts_expect($response['status'] === 302 && $saved['status'] === 'published' && $saved['id'] === $created['id'] && trim($saved['content_body']) === $form['body_markdown'], 'Redesigned editor publishes saved content through the corrected original identity');
$metadata = json_decode($saved['content_front_matter'], true, 512, JSON_THROW_ON_ERROR);
bts_expect($metadata['description'] === $form['page_description'] && $metadata['seo_title'] === $form['page_seo_title'] && $metadata['robots'] === $form['page_robots'] && (int)$saved['author_id'] === $ownerId, 'Page interface submission preserves author and SEO settings');
$editPath = '/admin/page-edit.php?id=' . $postId('ui-created');
foreach (['page_title' => 'Page title is required.', 'body_markdown' => 'Page body cannot be empty.'] as $invalid => $notice) {
    $response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, $invalid => ''] + $form);
    $feedback = bts_request($site, $editPath, $owner);
    bts_expect($response['status'] === 302 && str_contains($feedback['body'], $notice) && $row('ui-created') === $saved, 'Invalid ' . $invalid . ' displays the existing notice and preserves the saved Page');
}
$response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'page_slug' => 'ui-renamed'] + $form);
$feedback = bts_request($site, $editPath, $owner);
bts_expect($response['status'] === 302 && str_contains($feedback['body'], 'Confirm the live URL change') && $row('ui-created') === $saved, 'Published URL change without acknowledgement remains rejected with an actionable notice');
$response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'page_slug' => 'ui-renamed', 'confirm_slug_change' => '1'] + $form);
bts_expect($response['status'] === 302 && $row('ui-renamed')['id'] === $created['id'] && $row('ui-created') === null, 'Acknowledged published URL change retains the corrected Page identity');

// Normal restores only, with disposable records. A failure aborts the suite
// immediately. Restore's existing delete-before-sync risk is not modified.
foreach (['trash-old' => 'draft', 'trash-new' => 'published'] as $slug => $status) {
    $response = bts_request($site, '/admin/page-restore.php', $owner, ['csrf_token' => $token, 'trash_id' => $trashIds[$slug]]);
    $restored = $row($slug);
    bts_expect($response['status'] === 302 && str_contains($response['location'], 'status=' . $status) && $restored !== null && $restored['status'] === $status, 'Disposable normal restore returns ' . $status . ' Page to its original state');
    bts_expect(trim($restored['content_body']) === ($status === 'draft' ? 'Deleted draft body.' : 'Deleted public body.') && (int)$restored['author_id'] === $ownerId, 'Normal ' . $status . ' restore retains content and author');
    bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => $token, 'type' => $status, 'file' => $slug . '.md']);
    $trashIds[$slug] = (int)$pdo->query("SELECT id FROM `{$prefix}trash` WHERE slug=" . $pdo->quote($slug))->fetchColumn();
}
$response = bts_request($site, '/admin/page-delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => $trashIds['trash-old']]);
bts_expect($response['status'] === 302 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}trash` WHERE id=" . $trashIds['trash-old'])->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}trash` WHERE id=" . $trashIds['trash-new'])->fetchColumn() === 1, 'Single permanent deletion affects only its selected Page Trash item');
$response = bts_request($site, '/admin/page-delete-permanent.php', $owner, ['csrf_token' => $token, 'empty_page_trash' => '1']);
bts_expect($response['status'] === 302 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}trash` WHERE post_type='page'")->fetchColumn() === 0, 'Empty Page Trash removes remaining Page Trash only');
bts_expect($pdo->query("SELECT * FROM `{$prefix}trash` WHERE slug='stream-trash'")->fetch(PDO::FETCH_ASSOC) === $streamTrash && [$row('stream-draft', 'stream'), $row('stream-public', 'stream')] === $streamBefore, 'Page editing and Trash operations leave Stream records and Stream Trash unchanged');

$beforeSecurity = $snapshot();
$guarded = [
    ['/admin/page-new.php', $form],
    ['/admin/page-edit.php?type=draft&file=alpha.md', $form],
    ['/admin/page-publish.php', ['file' => 'alpha.md']],
    ['/admin/page-unpublish.php', ['file' => 'charlie.md']],
    ['/admin/page-delete.php', ['type' => 'draft', 'file' => 'alpha.md']],
    ['/admin/page-restore.php', ['trash_id' => 999999]],
    ['/admin/page-delete-permanent.php', ['empty_page_trash' => '1']],
];
foreach ($guarded as [$path, $fields]) {
    $response = bts_request($site, $path, $owner, ['csrf_token' => 'invalid'] + $fields);
    bts_expect($response['status'] === 403, $path . ' rejects invalid CSRF');
    $response = bts_request($site, $path, $sessions['commenter'], ['csrf_token' => $sessionTokens['commenter']] + $fields);
    bts_expect($response['status'] === 403 && str_contains($response['body'], 'You do not have permission to access this area.'), $path . ' rejects commenter mutation with a valid session CSRF token');
    $response = bts_request($site, $path, $guest, ['csrf_token' => $token] + $fields);
    bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/login.php'), $path . ' requires authentication before mutation');
}
foreach (['/admin/pages.php', '/admin/page-new.php', '/admin/page-edit.php?type=draft&file=alpha.md'] as $path) {
    $response = bts_request($site, $path, $guest);
    bts_expect($response['status'] === 302 && str_ends_with((string)parse_url($response['location'], PHP_URL_PATH), '/admin/login.php'), $path . ' redirects anonymous readers to login');
    $response = bts_request($site, $path, $sessions['commenter']);
    bts_expect($response['status'] === 403, $path . ' denies commenter access');
}
bts_expect($beforeSecurity === $snapshot(), 'Rejected Page requests leave database records and relationships unchanged');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Pages interface introduces no migrations');

// Record menus (Work 62C): the Pages list, and the Actions menu of each
// record, whose buttons change the Page they name. Each button gets a Page
// of its own.
$menuPages = ['Menu fixture page draft' => 'pages/drafts', 'Menu fixture page public' => 'pages/published', 'Menu fixture page restore' => 'pages/drafts', 'Menu fixture page delete' => 'pages/drafts'];
foreach ($menuPages as $title => $section) {
    $slug = bms_slugify($title);
    bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => '', 'body' => 'Menu fixture body.', 'date' => '2026-03-02'], $section, $slug . '.md', $ownerId);
}
foreach (['menu-fixture-page-restore', 'menu-fixture-page-delete'] as $slug) {
    bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => $token, 'type' => 'draft', 'file' => $slug . '.md']);
}
$menuPath = '/admin/pages.php?q=' . rawurlencode('Menu fixture page');
foreach (['' => ['Page', 'Status', 'Date', 'Actions'], 'trash' => ['Page', 'Status', 'Deleted', 'Actions']] as $status => $columns) {
    $xpath = bms_pages_test_xpath(bts_request($site, $menuPath . ($status === '' ? '' : '&status=' . $status), $owner)['body']);
    $header = $xpath->query('//*[@role="list"][@aria-label="Pages"]/preceding-sibling::*[1]')->item(0);
    $seen = $header === null ? [] : array_map(static fn(DOMNode $column): string => bms_pages_test_node_text($column), iterator_to_array($xpath->query('./span', $header)));
    bts_check($header instanceof DOMElement && $header->getAttribute('aria-hidden') === 'true' && $seen === $columns,
        ($status === '' ? 'Above the Pages' : 'Above the Pages in Trash') . ', a column header row reads ' . implode(' | ', $columns) . ', hidden from assistive technology (' . implode(' | ', $seen) . ')');
    $lists = $xpath->query('//*[@role="list"][@aria-label="Pages"]');
    $titles = $lists->length === 1 ? array_map(static fn(DOMNode $item): string => bms_pages_test_node_text($xpath->query('.//h2', $item)->item(0)), iterator_to_array($xpath->query('./*[@role="listitem"]', $lists->item(0)))) : [];
    $wanted = $status === '' ? ['Menu fixture page draft', 'Menu fixture page public'] : ['Menu fixture page delete', 'Menu fixture page restore'];
    sort($titles);
    bts_check($titles === $wanted, ($status === '' ? 'The Pages' : 'The Pages in Trash') . ' form one list named Pages, one list item per Page (' . implode(', ', $titles) . ')');
}
$menuView = bts_request($site, $menuPath, $owner)['body'];
$trashView = bts_request($site, $menuPath . '&status=trash', $owner)['body'];
$menus = bms_pages_test_menus($menuView) + bms_pages_test_menus($trashView);
$offered = [
    'Menu fixture page draft' => ['a draft Page', ['Publish page', 'Move to Trash']],
    'Menu fixture page public' => ['a published Page', ['Move to drafts', 'Move to Trash']],
    'Menu fixture page restore' => ['a Page in Trash', ['Restore', 'Delete permanently']],
];
foreach ($offered as $title => [$kind, $labels]) {
    $record = (array)($menus[$title] ?? []);
    bts_check(($record['menus'] ?? 0) === 1 && ($record['summary'] ?? '') === 'Actions for ' . $title && ($record['outside'] ?? -1) === 0,
        'A Page record has one Actions disclosure, named for its Page, which holds every form of the record (' . ($record['summary'] ?? 'none') . ')');
    bts_check(array_keys((array)($record['forms'] ?? [])) === $labels, 'The Actions menu of ' . $kind . ' offers ' . implode(' and ', $labels) . ' (' . implode(', ', array_keys((array)($record['forms'] ?? []))) . ')');
}
bts_check(($menus['Menu fixture page delete']['forms']['Delete permanently']['described'] ?? '') === 'Permanently deletes this Page. This cannot be undone.',
    'Delete permanently is described by its warning that it cannot be undone (' . ($menus['Menu fixture page delete']['forms']['Delete permanently']['described'] ?? 'none') . ')');
$response = bms_pages_test_press($site, $owner, $menuView, 'Menu fixture page draft', 'Publish page');
bts_check($response['status'] === 302 && ($row('menu-fixture-page-draft')['status'] ?? '') === 'published', 'Publish page publishes the draft Page');
$response = bms_pages_test_press($site, $owner, $menuView, 'Menu fixture page public', 'Move to Trash');
bts_check($response['status'] === 302 && $row('menu-fixture-page-public') === null && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}trash` WHERE slug='menu-fixture-page-public'")->fetchColumn() === 1,
    'Move to Trash moves the Page to Trash');
$response = bms_pages_test_press($site, $owner, $trashView, 'Menu fixture page restore', 'Restore');
bts_check($response['status'] === 302 && ($row('menu-fixture-page-restore')['status'] ?? '') === 'draft', 'Restore returns the Page from Trash');
$response = bms_pages_test_press($site, $owner, $trashView, 'Menu fixture page delete', 'Delete permanently');
bts_check($response['status'] === 302 && $row('menu-fixture-page-delete') === null && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}trash` WHERE slug='menu-fixture-page-delete'")->fetchColumn() === 0
    && ($row('menu-fixture-page-restore')['status'] ?? '') === 'draft', 'Delete permanently removes only that Page from Trash');

// The Page editor speaks of Pages (Work 62C): its Screen Controls list the
// Page cards, and its Publish card and phone action bar name Page actions.
// A saved Page's editor also has the Revisions card (Work 65E).
$pageEditors = [
    'New' => ['/admin/page-new.php', ['Save Draft → stream-editor-form', 'Publish Page → stream-editor-form'], '', ['Save Draft → stream-editor-form', 'Publish Page → stream-editor-form', 'Options']],
    'Draft' => ['/admin/page-edit.php?id=' . $postId('alpha'), ['Preview → /admin/preview.php?id=' . $postId('alpha') . '&frame=1', 'Save Draft → stream-editor-form', 'Publish Page → stream-editor-form', 'Move Draft Page to Trash → trash-post-action-form /admin/page-delete.php'],
        'Preview uses the saved record. Save changes first when the page has unsaved edits.', ['Save Draft → stream-editor-form', 'Publish Page → stream-editor-form', 'Options']],
    'Published' => ['/admin/page-edit.php?id=' . $postId('charlie'), ['Preview → /admin/preview.php?id=' . $postId('charlie') . '&frame=1', 'View Page → /pages/charlie/', 'Save → stream-editor-form', 'Move Page to Drafts → unpublish-post-action-form /admin/page-unpublish.php', 'Move Page to Trash → trash-post-action-form /admin/page-delete.php'],
        '', ['Save → stream-editor-form', 'View Page → /pages/charlie/', 'Options']],
];
foreach ($pageEditors as $kind => [$path, $publish, $note, $phone]) {
    $html = bts_request($site, $path, $owner)['body'];
    $editor = bms_pages_test_editor($html);
    $cards = ['page-url' => 'Page URL → Page URL', 'page-settings' => 'Page Settings → Page Settings'] + ($kind === 'New' ? [] : ['revisions' => 'Revisions → Revisions']);
    bts_check($editor['toggles'] === $cards,
        $kind . ' Page editor\'s Screen Controls toggle the Page URL and Page Settings cards' . ($kind === 'New' ? ' only' : ', and its Revisions card') . ' (' . implode('; ', $editor['toggles']) . ')');
    bts_check($editor['publish'] === $publish, $kind . ' Page editor\'s Publish card offers Page actions (' . implode('; ', $editor['publish']) . ')');
    bts_check($editor['note'] === $note && !str_contains($html, 'when the post has unsaved edits'), $kind . ' Page editor\'s preview guidance speaks of the page (' . ($editor['note'] ?: 'none') . ')');
    bts_check($editor['phone'] === $phone, $kind . ' Page editor\'s phone action bar offers ' . implode(', ', array_map(static fn(string $item): string => explode(' → ', $item)[0], $phone)) . ' (' . implode('; ', $editor['phone']) . ')');
}
$preview = bts_request($site, '/admin/preview.php?id=' . $postId('alpha') . '&frame=1', $owner);
bts_check($preview['status'] === 200 && str_contains($preview['body'], 'Draft body A.'), 'The draft Page editor\'s Preview opens the saved Page');
$streamEditor = bms_pages_test_editor(bts_request($site, '/admin/edit.php?id=' . $postId('stream-draft', 'stream'), $owner)['body']);
bts_check($streamEditor['note'] === 'Preview uses the saved record. Save changes first when the post has unsaved edits.' && array_keys($streamEditor['toggles']) === ['post-url', 'stream-post', 'media', 'location', 'revisions'],
    'The Stream Post editor keeps its own cards and speaks of the post (' . implode(', ', array_keys($streamEditor['toggles'])) . '; ' . $streamEditor['note'] . ')');

bts_finish('Admin Pages runtime regression');
