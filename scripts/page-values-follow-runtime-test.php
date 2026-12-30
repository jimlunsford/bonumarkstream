<?php
/**
 * A Page's Meta Description and Slug follow it: HTTP regression test
 * (Work 81B).
 *
 * A Page saved with these fields blank gets its Meta Description from its
 * text and its Slug from its title. Each save in the Page editor makes each
 * of them again while it is still what the site made:
 *
 * - A draft's first title and text are in nothing a visitor or a search
 *   engine gets once the Page is published, whichever way it was, also for
 *   drafts as v0.8.3 and v0.8.11 stored them.
 * - What the owner typed stays letter for letter, one typed in the form
 *   being saved included, and also when another tab saved the Page since.
 * - The address follows the title only while the Page was never public. A
 *   Page that is out keeps it, and so does one that was out: by the time it
 *   was published, or a published revision. When that can't be read, it stays.
 * - A number the site gave an address, as in about-2, counts as the site's.
 * - The preview shows what the save would store. A menu link to a Page whose
 *   address changed is named, and text the editor keeps for a draft stays
 *   with it.
 * - Restore Over Current gives such a draft the address the title it puts
 *   back makes, and the mark Restore as Draft adds to an address doesn't make
 *   it the owner's.
 * - An import and Publish in the Pages list store what they were given.
 * - In Chrome, the Slug and the address the editor shows follow the title.
 *
 * BMS_PAGE_VALUES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. The part in Chrome
 * needs playwright-core (NODE_PATH). Requires BMS_DB_HOST, BMS_DB_NAME,
 * BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only random bms_t*
 * tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_PAGE_VALUES_TEST_SOURCE') ?: dirname(__DIR__);
const PG_TITLE = 'Leaving Kowalskifirm';
const PG_TEXT = 'I am leaving **Kowalskifirm** in March.';

/** The Page as it is stored: title, slug, description, status and id. */
function pg_page(string $site, int $id): array
{
    $row = bts_row($site, 'posts', 'id = ?', [$id]);
    $front = (array)json_decode((string)($row['content_front_matter'] ?? ''), true);
    return ['title' => (string)$row['title'], 'slug' => (string)$row['slug'], 'description' => (string)$row['description'], 'status' => (string)$row['status'], 'front' => $front];
}

/** Its slug and Meta Description. */
function pg_made(string $site, int $id): array
{
    return [pg_page($site, $id)['slug'], pg_page($site, $id)['description']];
}

/** Save a new Page; returns its id. */
function pg_new(string $site, array &$owner, array $fields = [], string $action = 'draft'): int
{
    $form = bts_form_fields(bts_request($site, '/admin/page-new.php', $owner)['body'], 'name="page_title"');
    $last = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_request($site, '/admin/page-new.php', $owner, array_merge($form, ['page_title' => PG_TITLE, 'body_markdown' => PG_TEXT, 'stream_submit_action' => $action], $fields));
    $id = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    if ($id <= $last) {
        throw new RuntimeException('The Page editor saved no Page.');
    }
    return $id;
}

/** The Page editor's form, as it opens. */
function pg_form(string $site, array &$owner, int $id): array
{
    return bts_form_fields(bts_request($site, '/admin/page-edit.php?id=' . $id, $owner)['body'], 'name="page_title"');
}

/**
 * Save the Page with $changes; $form is one that was opened before. Where the
 * Page changed since, the editor comes back with what was sent (Work 85A),
 * and is saved again. Returns the notices of the editor after it.
 */
function pg_save(string $site, array &$owner, int $id, array $changes = [], ?array $form = null): string
{
    $answer = bts_request($site, '/admin/page-edit.php?id=' . $id, $owner, array_merge($form ?? pg_form($site, $owner, $id), $changes));
    if (preg_match('/[?&]typed=[0-9a-f]+/', (string)$answer['location'], $typed) === 1) {
        $address = '/admin/page-edit.php?id=' . $id . '&' . substr($typed[0], 1);
        $refused = bts_request($site, $address, $owner)['body'];
        if (str_contains($refused, 'data-editor-changed')) {
            bts_request($site, $address, $owner, bts_form_fields($refused, 'name="page_title"'));
            unset($refused);
        }
    }
    preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div>#s', $refused ?? bts_request($site, '/admin/page-edit.php?id=' . $id, $owner)['body'], $notices);
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $notices[0])), ENT_QUOTES, 'UTF-8')));
}

/** Publish the Page, or move it to Drafts, from the Pages list. */
function pg_move(string $site, array &$owner, int $id, string $script): void
{
    bts_request($site, '/admin/' . $script . '.php', $owner, ['csrf_token' => pg_form($site, $owner, $id)['csrf_token'], 'post_id' => (string)$id]);
}

/** Restore the Page's first revision whose title is $title, over the Page ('current') or as a new draft ('draft'). Returns the id of the Page it is on. */
function pg_restore(string $site, array &$owner, int $id, string $title, string $mode): int
{
    $revision = (int)(bts_row($site, 'revisions', 'post_id = ? AND title = ?', [$id, $title], 'id ASC')['id'] ?? 0);
    $last = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => pg_form($site, $owner, $id)['csrf_token'], 'revision_id' => (string)$revision, 'restore_mode' => $mode]);
    $made = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    if ($revision < 1 || ($mode === 'draft') !== ($made > $last)) {
        throw new RuntimeException('The revision “' . $title . '” was not restored.');
    }
    return $mode === 'draft' ? $made : $id;
}

/** Where $word shows, among everything a visitor or a search engine gets of the published Page. */
function pg_shown(string $site, int $id, string $word): array
{
    $page = pg_page($site, $id);
    $jar = [];
    $found = $page['status'] === 'published' ? [] : ['the Page is ' . $page['status']];
    foreach (['the page' => '/pages/' . $page['slug'] . '/', 'Home' => '/', 'the sitemap' => '/sitemap.xml'] as $name => $path) {
        $response = bts_request($site, $path, $jar);
        if ($response['status'] !== 200) {
            $found[] = $name . ' answers HTTP ' . $response['status'];
        } elseif (stripos($response['body'], $word) !== false) {
            $found[] = $name;
        }
    }
    return $found;
}

$site = bts_site_start(['source' => $source]);
$posts = '`' . bts_site($site)['prefix'] . 'posts`';
$owner = bts_login($site);

bts_section('A draft\'s first title and text are in nothing public once they have changed', static function () use ($site, $posts, &$owner): void {
    $ways = [
        'saved, then Publish in the Pages list' => static function (int $id) use ($site, &$owner): void {
            pg_save($site, $owner, $id, ['page_title' => 'About spring', 'body_markdown' => 'Who we are.']);
            pg_move($site, $owner, $id, 'page-publish');
        },
        'Publish Page, in the save that changes them' => static function (int $id) use ($site, &$owner): void {
            pg_save($site, $owner, $id, ['page_title' => 'About summer', 'body_markdown' => 'Who we are.', 'stream_submit_action' => 'publish']);
        },
        'the title in one save and the text in the next' => static function (int $id) use ($site, &$owner): void {
            pg_save($site, $owner, $id, ['page_title' => 'About autumn']);
            pg_save($site, $owner, $id, ['body_markdown' => 'Who we are.', 'stream_submit_action' => 'publish']);
        },
    ];
    foreach ($ways as $way => $change) {
        $id = pg_new($site, $owner);
        bts_expect(pg_made($site, $id) === ['leaving-kowalskifirm', 'I am leaving Kowalskifirm in March.'], 'A draft\'s blank Slug and Meta Description are made from its title and text');
        $change($id);
        $page = pg_page($site, $id);
        $shown = pg_shown($site, $id, 'kowalskifirm');
        bts_check($shown === [], 'Changed and published by ' . $way . ', its first words show nowhere (' . (implode(', ', $shown) ?: 'nowhere') . ')');
        bts_check_same([$page['slug'], $page['description'], $page['front']['slug'] ?? '', $page['front']['description'] ?? ''], [$slug = strtolower(str_replace(' ', '-', $page['title'])), 'Who we are.', $slug, 'Who we are.'], 'Its address and Meta Description, in its row and its front matter');
    }
    // As v0.8.3 and v0.8.11 stored them, each found by saving such a draft
    // there: v0.8.5 and earlier kept a backslash before each quote, once
    // more at each save, and the rest of an address with parentheses.
    $quoted = 'He said "Kowalskifirm" and "no".';
    $earlier = [
        'v0.8.11' => ['Leaving Kowalskifirm soon', 'leaving-kowalskifirm-soon', $quoted, $quoted],
        'v0.8.11, with a number' => ['Leaving Kowalskifirm soon', 'leaving-kowalskifirm-soon-2', $quoted, $quoted],
        'v0.8.3' => ['Kowalskifirm "news"', 'kowalskifirm-news', $quoted, 'He said \\"Kowalskifirm\\" and \\"no\\".'],
        'v0.8.3, saved twice' => ['Kowalskifirm "plans"', 'kowalskifirm-plans', $quoted, 'He said \\\\\\"Kowalskifirm\\\\\\" and \\\\\\"no\\\\\\".'],
        'v0.8.3, with quotes and code' => ['Kowalskifirm and code', 'kowalskifirm-and-code', 'He said "no" at Kowalskifirm because of `foo_bar`.', 'He said \\"no\\" at Kowalskifirm because of foo bar.'],
        'v0.8.3, with quotes and a "<"' => ['Kowalskifirm forever', 'kowalskifirm-forever', 'He said "no" at Kowalskifirm <3 always.', 'He said \\"no\\" at Kowalskifirm'],
        'v0.8.3, with a link' => ['Kowalskifirm & more', 'kowalskifirm-and-more', '[Kowalskifirm](https://example.com/Foo_(bar)) is great.', 'Kowalskifirm) is great.'],
        'v0.8.3, with an İ the editor read as an i' => ['İşten ayrılma Kowalskifirm', 'i-ten-ayr-lma-kowalskifirm', 'Kowalskifirm: bitti.', 'Kowalskifirm: bitti.'],
        'v0.8.3, without Latin letters' => ['О фирме', 'page-page', 'Kowalskifirm: о фирме.', 'Kowalskifirm: о фирме.'],
    ];
    foreach ($earlier as $version => [$title, $slug, $text, $description]) {
        $id = pg_new($site, $owner, ['page_title' => 'Placeholder ' . $version, 'body_markdown' => $text]);
        $front = ['title' => $title, 'slug' => $slug, 'description' => $description] + pg_page($site, $id)['front'];
        bts_pdo()->prepare("UPDATE {$posts} SET title = ?, slug = ?, description = ?, markdown_path = ?, content_front_matter = ?, created_at = ? WHERE id = ?")
            ->execute([$title, $slug, $description, 'content/pages/drafts/' . $slug . '.md', json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), str_starts_with($version, 'v0.8.3') ? '2026-01-05 10:00:00' : gmdate('Y-m-d H:i:s'), $id]);
        pg_save($site, $owner, $id);
        bts_check_same(pg_made($site, $id), [$slug, $description], 'A draft of ' . $version . ', saved as it is,');
        pg_save($site, $owner, $id, ['page_title' => 'About ' . $version, 'body_markdown' => 'Who we are.', 'stream_submit_action' => 'publish']);
        $shown = array_merge(pg_shown($site, $id, 'kowalski'), pg_shown($site, $id, 'page-page'));
        bts_check($shown === [] && pg_page($site, $id)['description'] === 'Who we are.', 'Changed and published, its first words show nowhere (' . (implode(', ', $shown) ?: 'nowhere') . ')');
    }
});

bts_section('What the owner typed stays', static function () use ($site, &$owner): void {
    $own = ['page_slug' => 'my-own-address', 'page_description' => 'My words, "as they are" <here>.'];
    $id = pg_new($site, $owner, $own);
    pg_save($site, $owner, $id, ['page_title' => 'About us', 'body_markdown' => 'Another text.']);
    bts_check_same(pg_made($site, $id), array_values($own), 'A Slug and a Meta Description typed on a new Page, once its title and text have changed,');
    $id = pg_new($site, $owner);
    $own['page_slug'] = 'my-other-address';
    pg_save($site, $owner, $id, $own + ['page_title' => 'About them', 'body_markdown' => 'Another text.']);
    bts_check_same(pg_made($site, $id), array_values($own), 'Typed over what the site made, in the save that changes the title and the text,');
    pg_save($site, $owner, $id, ['page_title' => 'About all', 'body_markdown' => 'A third text.']);
    bts_check_same(pg_made($site, $id), array_values($own), 'And at the next save');
    pg_save($site, $owner, $id, ['page_description' => '', 'page_slug' => '']);
    bts_check_same(pg_made($site, $id), ['about-all', 'A third text.'], 'Left blank again, they are made:');
    $id = pg_new($site, $owner, ['page_title' => 'Conference', 'page_slug' => 'conference-2027']);
    pg_save($site, $owner, $id, ['page_title' => 'The conference']);
    bts_check_same(pg_made($site, $id)[0], 'conference-2027', 'A Slug that ends in a year, once the title has changed,');
    // One the site numbered, typed without its number: the owner's word.
    $first = pg_new($site, $owner, ['page_title' => 'Harbor']);
    $id = pg_new($site, $owner, ['page_title' => 'Harbor']);
    bts_expect(pg_page($site, $id)['slug'] === 'harbor-2', 'A second Page with the same title gets a number');
    pg_save($site, $owner, $first, ['page_slug' => 'the-old-harbor']);
    pg_save($site, $owner, $id, ['page_slug' => 'harbor']);
    bts_check_same(pg_page($site, $id)['slug'], 'harbor', 'The number taken off by the owner, with the title as it is,');
    // The one that had the address without it can be gone for good.
    $id = pg_new($site, $owner, ['page_title' => 'Harbor']);
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . "posts` WHERE slug = 'harbor'");
    pg_save($site, $owner, $id, ['page_title' => 'Boats']);
    bts_check_same(pg_page($site, $id)['slug'], 'boats', 'An address the site numbered follows the title, also once nothing has the one without the number:');
});

bts_section('Two tabs on one Page', static function () use ($site, &$owner): void {
    $id = pg_new($site, $owner, ['page_title' => 'Tabs', 'body_markdown' => 'First text.']);
    $open = pg_form($site, $owner, $id);
    pg_save($site, $owner, $id, ['page_title' => 'Tabs renamed', 'body_markdown' => 'Second text.']);
    pg_save($site, $owner, $id, ['body_markdown' => 'Third text.', 'page_title' => 'Tabs again'], $open);
    bts_check_same(pg_made($site, $id), ['tabs-again', 'Third text.'], 'A tab left open sends what the site made as it opened; its save makes both from what it saves:');
    pg_save($site, $owner, $id, ['body_markdown' => 'Fourth text.', 'page_title' => 'Tabs once more']);
    bts_check_same(pg_made($site, $id), ['tabs-once-more', 'Fourth text.'], 'They are still the site\'s at the next save:');
    $open = pg_form($site, $owner, $id);
    pg_save($site, $owner, $id, ['page_slug' => 'typed-in-the-other-tab', 'page_description' => 'Typed in the other tab.']);
    pg_save($site, $owner, $id, ['body_markdown' => 'Fifth text.', 'page_title' => 'Tabs last'], $open);
    bts_check_same(pg_made($site, $id), ['typed-in-the-other-tab', 'Typed in the other tab.'], 'What the owner typed in another tab since stays:');
    // The editor fills Slug in from the title as it is typed.
    $id = pg_new($site, $owner, ['page_title' => 'Salt', 'body_markdown' => 'Text.']);
    $open = pg_form($site, $owner, $id);
    pg_move($site, $owner, $id, 'page-publish');
    pg_move($site, $owner, $id, 'page-unpublish');
    pg_save($site, $owner, $id, ['page_title' => 'Salt & Pepper', 'page_slug' => 'salt-and-pepper'], $open);
    bts_check_same(pg_page($site, $id)['slug'], 'salt', 'The Page was out meanwhile: what the editor filled in doesn\'t change its address:');
    // For a title without Latin letters it leaves Slug empty.
    foreach (['О фирме' => '', 'İstanbul' => 'i-stanbul'] as $title => $filled) {
        $id = pg_new($site, $owner, ['page_title' => 'Tide ' . strlen($title), 'body_markdown' => 'Text.']);
        $slug = pg_page($site, $id)['slug'];
        $open = pg_form($site, $owner, $id);
        pg_move($site, $owner, $id, 'page-publish');
        pg_move($site, $owner, $id, 'page-unpublish');
        pg_save($site, $owner, $id, ['page_title' => $title, 'page_slug' => $filled], $open);
        bts_check_same(pg_page($site, $id)['slug'], $slug, 'Nor does what it makes of ' . $title . ':');
    }
    $id = pg_new($site, $owner, ['page_title' => 'Oil', 'body_markdown' => 'Text.']);
    pg_save($site, $owner, $id, ['page_title' => 'Oil & Vinegar', 'page_slug' => 'oil-and-vinegar']);
    pg_save($site, $owner, $id, ['page_title' => 'Oil & Lemon']);
    bts_check_same(pg_page($site, $id)['slug'], 'oil-and-lemon', 'An address the editor made of a title with an "&" is the site\'s too:');
});

bts_section('An address that is public, or was, changes only when the owner changes it', static function () use ($site, $posts, &$owner): void {
    $revisions = '`' . bts_site($site)['prefix'] . 'revisions`';
    $change = ['page_title' => 'Another title', 'body_markdown' => 'Another text.'];
    $id = pg_new($site, $owner, ['page_title' => 'Out now'], 'publish');
    pg_save($site, $owner, $id, $change);
    bts_check_same(pg_made($site, $id), ['out-now', 'Another text.'], 'A Page that is out keeps its address, and its Meta Description follows:');
    $id = pg_new($site, $owner, ['page_title' => 'Untitled'], 'publish');
    pg_save($site, $owner, $id, $change);
    bts_check_same(pg_page($site, $id)['slug'], 'untitled', 'So does one at an address a new Page\'s form reads as blank:');
    $out = static function (string $title) use ($site, &$owner): int {
        $id = pg_new($site, $owner, ['page_title' => $title], 'publish');
        pg_move($site, $owner, $id, 'page-unpublish');
        bts_expect(pg_page($site, $id)['status'] === 'draft', 'A Page is back in Drafts');
        return $id;
    };
    $id = $out('Out once');
    bts_pdo()->exec("DELETE FROM {$revisions} WHERE post_id = {$id}");
    pg_save($site, $owner, $id, $change);
    bts_check_same(pg_made($site, $id), ['out-once', 'Another text.'], 'One that keeps the time it was published:');
    $id = $out('Out twice');
    bts_pdo()->exec("UPDATE {$posts} SET published_at = NULL WHERE id = {$id}");
    pg_save($site, $owner, $id, $change);
    bts_check_same(pg_page($site, $id)['slug'], 'out-twice', 'One with a published revision alone:');
    $id = $out('Out thrice');
    bts_pdo()->exec("UPDATE {$posts} SET published_at = NULL WHERE id = {$id}");
    bts_pdo()->exec("UPDATE {$revisions} SET post_id = 987654 WHERE post_id = {$id}");
    pg_save($site, $owner, $id, $change);
    bts_check_same(pg_page($site, $id)['slug'], 'out-thrice', 'One whose published revision is of a Page that is gone, at the same address:');
    $id = $out('Trashed');
    bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => pg_form($site, $owner, $id)['csrf_token'], 'post_id' => (string)$id, 'type' => 'draft']);
    $trash = (int)(bts_row($site, 'trash', 'slug = ?', ['trashed'])['id'] ?? 0);
    $list = bts_request($site, '/admin/pages.php?status=trash', $owner)['body'];
    bts_request($site, '/admin/page-restore.php', $owner, ['csrf_token' => bts_token($list), 'trash_id' => (string)$trash]);
    $id = (int)(bts_row($site, 'posts', "slug = 'trashed'")['id'] ?? 0);
    bts_expect($id > 0, 'It is restored from Trash');
    pg_save($site, $owner, $id, $change);
    bts_check_same(pg_page($site, $id)['slug'], 'trashed', 'One that was in Trash since:');
    pg_save($site, $owner, $id, ['page_slug' => 'moved-by-the-owner']);
    bts_check_same(pg_page($site, $id)['slug'], 'moved-by-the-owner', 'The owner changes it:');
    // A Stream Post's published revision at the same address says nothing of the Page.
    $id = pg_new($site, $owner, ['page_title' => 'Shared words']);
    bts_pdo()->exec("INSERT INTO {$revisions} (post_id, post_type, slug, title, status, original_filename, markdown_path, content_hash, created_at) VALUES (NULL, 'stream', 'shared-words', 'x', 'published', 'x.md', 'x', 'x', NOW())");
    pg_save($site, $owner, $id, $change);
    bts_check_same(pg_page($site, $id)['slug'], 'another-title', 'A Stream Post that was out at the same words is another matter:');
    $id = pg_new($site, $owner, ['page_title' => 'Not known']);
    $form = pg_form($site, $owner, $id);
    bts_pdo()->exec("ALTER TABLE {$revisions} RENAME COLUMN status TO status_away");
    try {
        $made = bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/pages.php';
            $_POST = $arguments['form'];
            $stored = bms_find_database_content_by_id((int)$arguments['id'], ['pages/drafts']);
            $page = bms_parse_markdown_string(function_exists('bms_page_prepare_saved_fields') ? bms_build_page_markdown_from_request('draft', $stored) : bms_build_page_markdown_from_request('draft', (string)$stored['slug']));
            bts_out([(string)$page['slug'], (string)$page['description']]);
            PHP, ['id' => $id, 'form' => array_merge($form, $change)]);
    } finally {
        bts_pdo()->exec("ALTER TABLE {$revisions} RENAME COLUMN status_away TO status");
    }
    bts_check_same($made, ['not-known', 'Another text.'], 'While the site can\'t tell whether a Page was out, its address stays:');
});

bts_section('The preview, the menu and text the editor keeps', static function () use ($site, &$owner): void {
    $id = pg_new($site, $owner, ['page_title' => PG_TITLE . ' today']);
    $form = pg_form($site, $owner, $id);
    $preview = bts_request($site, '/admin/preview-current.php', $owner, array_merge($form, ['page_title' => 'About today', 'body_markdown' => 'Who we are today.']));
    bts_check($preview['status'] === 200 && stripos($preview['body'], 'kowalskifirm') === false && str_contains($preview['body'], 'content="Who we are today."') && str_contains($preview['body'], '/pages/about-today/'), 'The preview shows the address and the Meta Description a save would store');
    bts_run($site, "bms_set_setting('primary_navigation_enabled', '1'); bts_out(true);");
    $menu = bts_request($site, '/admin/navigation.php', $owner)['body'];
    bts_request($site, '/admin/navigation.php', $owner, ['csrf_token' => bts_token($menu), 'nav_action' => 'add_custom', 'primary_navigation_enabled' => '1', 'custom_label' => 'Leaving', 'custom_url' => '/pages/leaving-kowalskifirm-today/', 'custom_target' => '_self']);
    // Text another tab autosaved goes on with the draft.
    $key = (string)($form['autosave_key'] ?? 'bonumark-autosave:/admin/page-edit.php:file:leaving-kowalskifirm-today.md');
    $notices = pg_save($site, $owner, $id, ['page_title' => 'About today', 'body_markdown' => 'Who we are today.']);
    bts_check_same(pg_page($site, $id)['slug'], 'about-today', 'The save gives the draft that address:');
    bts_check(str_contains($notices, 'menu') && str_contains($notices, '/pages/leaving-kowalskifirm-today/'), 'Admin says that the menu still has the old address (' . $notices . ')');
    bts_request($site, '/admin/autosave.php', $owner, ['csrf_token' => $form['csrf_token'], 'action' => 'save', 'key' => $key, 'post_id' => (string)$id, 'section' => 'drafts', 'markdown' => 'Typed in the tab left open.']);
    $opened = (string)(pg_form($site, $owner, $id)['autosave_key'] ?? 'bonumark-autosave:/admin/page-edit.php:file:about-today.md');
    $kept = json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode($opened), $owner)['body'], true);
    bts_check_same($kept['autosave']['markdown'] ?? null, 'Typed in the tab left open.', 'The editor offers the text a tab left open has kept since:');
    pg_save($site, $owner, $id);
    $kept = json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode($opened), $owner)['body'], true);
    bts_check(array_key_exists('autosave', (array)$kept) && $kept['autosave'] === null, 'Once the Page is saved, it is gone');
});

bts_section('A restored Page\'s address follows its title while the Page was never public', static function () use ($site, &$owner): void {
    // The first title and text put back over a draft that was renamed since.
    $id = pg_new($site, $owner, ['page_title' => 'Revised', 'body_markdown' => 'First text.']);
    pg_save($site, $owner, $id, ['page_title' => PG_TITLE . ' for good', 'body_markdown' => PG_TEXT]);
    bts_expect(pg_page($site, $id)['slug'] === 'leaving-kowalskifirm-for-good', 'A draft\'s address follows its title');
    bts_run($site, "bms_set_setting('primary_navigation_enabled', '1'); bts_out(true);");
    $menu = bts_request($site, '/admin/navigation.php', $owner)['body'];
    bts_request($site, '/admin/navigation.php', $owner, ['csrf_token' => bts_token($menu), 'nav_action' => 'add_custom', 'primary_navigation_enabled' => '1', 'custom_label' => 'Revised', 'custom_url' => '/pages/leaving-kowalskifirm-for-good/', 'custom_target' => '_self']);
    // Text v0.8.11's editor kept on the server, under the Page's file.
    bts_request($site, '/admin/autosave.php', $owner, ['csrf_token' => bts_token($menu), 'action' => 'save', 'key' => 'bonumark-autosave:/admin/page-edit.php:file:leaving-kowalskifirm-for-good.md', 'section' => 'drafts', 'markdown' => 'Kept by v0.8.11.']);
    pg_restore($site, $owner, $id, 'Revised', 'current');
    $page = pg_page($site, $id);
    $editor = bts_request($site, '/admin/page-edit.php?id=' . $id, $owner)['body'];
    bts_check_same([$page['title'], $page['slug'], $page['description'], $page['front']['slug'] ?? ''], ['Revised', 'revised', 'First text.', 'revised'], 'Restore Over Current gives the revision\'s title and Meta Description back, and the address that title makes:');
    bts_check(str_contains($editor, 'The menu still has') && str_contains($editor, '/pages/leaving-kowalskifirm-for-good/'), 'Admin says that the menu still has the old address');
    $kept = json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode('bonumark-autosave:/admin/page-edit.php:post:' . $id), $owner)['body'], true);
    bts_check_same($kept['autosave']['markdown'] ?? null, 'Kept by v0.8.11.', 'The editor goes on offering the text an earlier version kept of the Page:');
    pg_move($site, $owner, $id, 'page-publish');
    bts_check(pg_shown($site, $id, 'leaving-kowalskifirm') === [], 'Published, the title it had in between shows nowhere (' . (implode(', ', pg_shown($site, $id, 'leaving-kowalskifirm')) ?: 'nowhere') . ')');
    // Its address is taken by now: the restored one gets a number.
    $second = pg_new($site, $owner, ['page_title' => 'Revised']);
    pg_save($site, $owner, $second, ['page_title' => 'Revised since']);
    pg_restore($site, $owner, $second, 'Revised', 'current');
    bts_check_same(pg_page($site, $second)['slug'], 'revised-2', 'While another Page has that address, it gets a number:');
    pg_save($site, $owner, $second, ['page_title' => 'Renamed']);
    bts_check_same(pg_page($site, $second)['slug'], 'renamed', 'It is still the site\'s at the next save:');
    // The posts table keeps 190 letters of an address.
    $long = trim(str_repeat('harborside ', 18));
    foreach ([substr($long, 0, 189), trim(substr($long . ' ' . $long, 0, 250))] as $title) {
        $id = pg_new($site, $owner, ['page_title' => 'Short', 'page_slug' => 'short-' . strlen($title)]);
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET slug = ?, markdown_path = ?, content_front_matter = JSON_SET(content_front_matter, "$.slug", ?) WHERE id = ?')->execute(['short', 'content/pages/drafts/short.md', 'short', $id]);
        $holder = strlen($title) < 190 ? pg_new($site, $owner, ['page_title' => $title]) : 0;
        pg_save($site, $owner, $id, ['body_markdown' => 'Next.']);
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'revisions` SET title = ?, content_front_matter = JSON_SET(content_front_matter, "$.title", ?) WHERE post_id = ?')->execute([$title, $title, $id]);
        pg_restore($site, $owner, $id, $title, 'current');
        $page = pg_page($site, $id);
        bts_check($page['title'] === $title && strlen($page['slug']) <= 190 && str_starts_with($page['slug'], 'harborside-harborside-') && ($holder === 0 || $page['slug'] !== pg_page($site, $holder)['slug']), 'A title of ' . strlen($title) . ' letters is put back, and the address names its beginning, in ' . strlen($page['slug']) . ' letters');
        pg_save($site, $owner, $id, ['page_title' => 'Brief']);
        bts_check_same(pg_page($site, $id)['slug'], 'brief', 'It is still the site\'s at the next save:');
        bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'posts` WHERE id = ' . $id);
    }
    // Any other address stays.
    foreach (['typed by the owner' => ['page_slug' => 'my-choice'], 'that ends in a year' => ['page_slug' => 'report-2027']] as $what => $own) {
        $id = pg_new($site, $owner, ['page_title' => 'Budget']);
        pg_save($site, $owner, $id, ['page_title' => 'Report'] + $own);
        pg_restore($site, $owner, $id, 'Budget', 'current');
        bts_check_same([pg_page($site, $id)['title'], pg_page($site, $id)['slug']], ['Budget', $own['page_slug']], 'An address ' . $what . ' stays:');
    }
    $id = pg_new($site, $owner, ['page_title' => 'Seen'], 'publish');
    pg_save($site, $owner, $id, ['page_title' => 'Seen since']);
    pg_restore($site, $owner, $id, 'Seen', 'current');
    pg_save($site, $owner, $id, ['page_title' => 'Seen again', 'page_slug' => 'seen-again', 'confirm_slug_change' => '1']);
    pg_restore($site, $owner, $id, 'Seen', 'current');
    bts_check_same([pg_page($site, $id)['title'], pg_page($site, $id)['slug']], ['Seen', 'seen-again'], 'The address of a Page that is out stays:');
    pg_save($site, $owner, $id, ['page_title' => 'Seen again']);
    pg_move($site, $owner, $id, 'page-unpublish');
    pg_restore($site, $owner, $id, 'Seen', 'current');
    bts_check_same([pg_page($site, $id)['title'], pg_page($site, $id)['slug'], pg_page($site, $id)['status']], ['Seen', 'seen-again', 'draft'], 'So does that of one that was out and is back in Drafts:');
});

bts_section('The mark Restore as Draft adds to an address says nothing of whose it is', static function () use ($site, &$owner): void {
    $mark = '-revision-\d{8}-\d{6}(?:-\d+)?';
    // The Page still has the address, so the new draft's gets the mark.
    $id = pg_new($site, $owner, ['page_title' => PG_TITLE . ' at last']);
    pg_save($site, $owner, $id, ['body_markdown' => 'More of the same.']);
    $once = pg_restore($site, $owner, $id, PG_TITLE . ' at last', 'draft');
    bts_expect(preg_match('/^leaving-kowalskifirm-at-last' . $mark . '$/D', pg_page($site, $once)['slug']) === 1, 'A revision restored as a draft gets a marked address (' . pg_page($site, $once)['slug'] . ')');
    // A revision of that draft, restored as another: two marks.
    pg_save($site, $owner, $once, ['body_markdown' => 'More still.']);
    $twice = pg_restore($site, $owner, $once, PG_TITLE . ' at last', 'draft');
    bts_expect(preg_match('/^leaving-kowalskifirm-at-last' . $mark . $mark . '$/D', pg_page($site, $twice)['slug']) === 1, 'One of its own revisions restored so gets two (' . pg_page($site, $twice)['slug'] . ')');
    foreach (['once' => $once, 'twice' => $twice] as $times => $draft) {
        pg_save($site, $owner, $draft, ['page_title' => 'About ' . $times, 'body_markdown' => 'Who we are.', 'stream_submit_action' => 'publish']);
        $shown = pg_shown($site, $draft, 'kowalskifirm');
        bts_check($shown === [] && pg_page($site, $draft)['slug'] === 'about-' . $times, 'Restored ' . $times . ', changed and published, its first words show nowhere (' . (implode(', ', $shown) ?: 'nowhere') . '), and it is at /pages/' . pg_page($site, $draft)['slug'] . '/');
    }
    // A very long address is cut to leave room for the mark, and is still the site's.
    $long = trim(str_repeat('harbor ', 24));
    $id = pg_new($site, $owner, ['page_title' => $long]);
    pg_save($site, $owner, $id, ['body_markdown' => 'Two.']);
    $draft = pg_restore($site, $owner, $id, $long, 'draft');
    $slug = pg_page($site, $draft)['slug'];
    bts_check(strlen(pg_page($site, $id)['slug']) > 165 && preg_match('/^harbor[a-z-]+' . $mark . '$/D', $slug) === 1 && strlen($slug) <= 190, 'A revision of a Page with a very long address is restored as a draft (' . strlen($slug) . ' letters)');
    pg_save($site, $owner, $draft, ['page_title' => 'Short again']);
    bts_check_same(pg_page($site, $draft)['slug'], 'short-again', 'Its address follows the next title:');
    // A numbered address counts as without the mark, one that ends in a year too.
    foreach (['numbered by the site' => ['', '/^ferry-times-2' . $mark . '$/D', 'tide-times'], 'that ends in a year' => ['ferry-times-2027', '/^ferry-times-2027' . $mark . '$/D', null], 'the owner typed' => ['harbor-desk', '/^harbor-desk' . $mark . '$/D', null]] as $what => [$typed, $marked, $then]) {
        if ($typed === '') {
            pg_new($site, $owner, ['page_title' => 'Ferry times']);
        }
        $id = pg_new($site, $owner, ['page_title' => 'Ferry times', 'page_slug' => $typed]);
        pg_save($site, $owner, $id, ['body_markdown' => 'New times.']);
        $draft = pg_restore($site, $owner, $id, 'Ferry times', 'draft');
        $slug = pg_page($site, $draft)['slug'];
        bts_expect(preg_match($marked, $slug) === 1, 'An address ' . $what . ', restored as a draft: ' . $slug);
        pg_save($site, $owner, $draft, ['page_title' => 'Tide times']);
        bts_check_same(pg_page($site, $draft)['slug'], $then ?? $slug, 'With another title, one ' . $what . ($then === null ? ' stays:' : ' follows:'));
    }
});

bts_section('An old draft\'s Meta Description follows its text after a restore or Trash too', static function () use ($site, $posts, &$owner): void {
    // As v0.8.3 stored it: a backslash before each quote.
    $old = static function (string $title) use ($site, $posts, &$owner): int {
        $id = pg_new($site, $owner, ['page_title' => $title, 'body_markdown' => 'He said "Kowalskifirm" and "no".']);
        $front = ['description' => 'He said \\"Kowalskifirm\\" and \\"no\\".'] + pg_page($site, $id)['front'];
        bts_pdo()->prepare("UPDATE {$posts} SET description = ?, content_front_matter = ?, created_at = '2026-01-05 10:00:00' WHERE id = ?")
            ->execute([$front['description'], json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
        return $id;
    };
    $trash = static function (int $id) use ($site, &$owner): int {
        $slug = pg_page($site, $id)['slug'];
        bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => pg_form($site, $owner, $id)['csrf_token'], 'post_id' => (string)$id, 'type' => 'draft']);
        $item = (int)(bts_row($site, 'trash', 'slug = ?', [$slug])['id'] ?? 0);
        bts_request($site, '/admin/page-restore.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/pages.php?status=trash', $owner)['body']), 'trash_id' => (string)$item]);
        return (int)(bts_row($site, 'posts', 'slug = ?', [$slug], 'id DESC')['id'] ?? 0);
    };
    $draft = static function (int $id, string $title) use ($site, &$owner): int {
        pg_save($site, $owner, $id, ['page_title' => $title . ' since']);
        return pg_restore($site, $owner, $id, $title, 'draft');
    };
    $ways = [
        'Trash' => static fn(int $id): int => $trash($id),
        'Restore as Draft' => static fn(int $id): int => $draft($id, 'After Restore as Draft'),
        'both' => static fn(int $id): int => $trash($draft($id, 'After both')),
    ];
    foreach ($ways as $way => $go) {
        $id = $go($old('After ' . $way));
        bts_expect(pg_page($site, $id)['description'] === 'He said \\"Kowalskifirm\\" and \\"no\\".' && (string)bts_row($site, 'posts', 'id = ?', [$id])['created_at'] > '2026-02', 'After ' . $way . ', a draft of v0.8.3 has its description as it was, and a new date');
        pg_save($site, $owner, $id, ['page_title' => 'Then ' . $way, 'body_markdown' => 'Who we are.', 'stream_submit_action' => 'publish']);
        $shown = pg_shown($site, $id, 'kowalskifirm');
        bts_check($shown === [] && pg_page($site, $id)['description'] === 'Who we are.', 'Changed and published, its first text shows nowhere (' . (implode(', ', $shown) ?: 'nowhere') . '), and its description is “' . pg_page($site, $id)['description'] . '”');
    }
    // v0.8.3 read a stored value back only up to a Unicode line separator.
    $id = pg_new($site, $owner, ['page_title' => 'Line separator', 'body_markdown' => "Kowalskifirm first words\u{2028}second words"]);
    $front = ['description' => 'Kowalskifirm first words'] + pg_page($site, $id)['front'];
    bts_pdo()->prepare("UPDATE {$posts} SET description = ?, content_front_matter = ?, created_at = '2026-01-05 10:00:00' WHERE id = ?")
        ->execute([$front['description'], json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
    $id = $trash($id);
    pg_save($site, $owner, $id, ['page_title' => 'Then separator', 'body_markdown' => 'Who we are.', 'stream_submit_action' => 'publish']);
    $shown = pg_shown($site, $id, 'kowalskifirm');
    bts_check($shown === [] && pg_page($site, $id)['description'] === 'Who we are.', 'A draft of v0.8.3 with a line separator, changed and published, shows its first words nowhere (' . (implode(', ', $shown) ?: 'nowhere') . '), and its description is “' . pg_page($site, $id)['description'] . '”');
    // Through v0.8.11, without the underscores inside words (Work 93).
    $id = pg_new($site, $owner, ['page_title' => 'About limits', 'body_markdown' => 'About max_input_vars.']);
    bts_check_same(pg_page($site, $id)['description'], 'About max_input_vars.', 'The description of a Page keeps the underscores of a word:');
    $front = ['description' => 'About max input vars.'] + pg_page($site, $id)['front'];
    bts_pdo()->prepare("UPDATE {$posts} SET description = ?, content_front_matter = ? WHERE id = ?")->execute([$front['description'], json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
    pg_save($site, $owner, $id, ['page_title' => 'About more limits']);
    bts_check_same(pg_page($site, $id)['description'], 'About max input vars.', 'One stored without them stays while the text does:');
    pg_save($site, $owner, $id, ['body_markdown' => 'About post_max_size.']);
    bts_check_same(pg_page($site, $id)['description'], 'About post_max_size.', 'And follows another text:');
    // One that is not what the site makes of the text is the owner's.
    $id = pg_new($site, $owner, ['page_title' => 'Own quotes', 'body_markdown' => 'He said "no".', 'page_description' => 'He said \\"yes\\".']);
    pg_save($site, $owner, $id, ['body_markdown' => 'Another text.']);
    bts_check_same(pg_page($site, $id)['description'], 'He said \\"yes\\".', 'A description with backslashes of the owner\'s own stays:');
});

bts_section('A Meta Description follows the text that Recovery puts back', static function () use ($site, &$owner): void {
    // As an old editor left a numbered list, and the revision it was before, kept before the upgrade.
    $id = pg_new($site, $owner, ['page_title' => 'Steps', 'body_markdown' => '1. Kowalskifirm is over.']);
    bts_pdo()->prepare('INSERT INTO `' . bts_site($site)['prefix'] . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'page', 'steps', 'Steps', 'draft', 'steps.md', 'x', ?, '{}', 'database', 'x', 1, '2025-06-01 12:00:00')")
        ->execute([$id, "\n7. Kowalskifirm is over.\n"]);
    bts_request($site, '/admin/editor-recovery.php', $owner, bts_form_fields(bts_request($site, '/admin/editor-recovery.php', $owner)['body'], 'name="post_id" value="' . $id . '"'));
    bts_check_same(pg_made($site, $id), ['steps', '7. Kowalskifirm is over.'], 'Restored, its address and description');
    pg_save($site, $owner, $id, ['body_markdown' => 'Who we are.']);
    bts_check_same(pg_made($site, $id), ['steps', 'Who we are.'], 'With another text');
    $made = bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/pages.php'; bts_out(bms_values_made_from_body(['post_type' => 'page', 'body' => 'First text.', 'description' => 'First text.'], '![](/media/2026/01/photo.jpg)'));");
    bts_check_same($made, ['description' => ''], 'A text of a photo alone leaves no description of the one before:');
});

bts_section('An import stores what it was given', static function () use ($site, &$owner): void {
    $imported = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        $fields = bms_page_prepare_metadata_fields(['title' => 'Imported', 'slug' => 'from-elsewhere', 'description' => 'As it came.'], 'Text.');
        bts_out([$fields['slug'], $fields['description'], bms_page_prepare_metadata_fields(['title' => 'Imported', 'slug' => '', 'description' => ''], 'Text.')['description']]);
        PHP);
    bts_check_same($imported, ['from-elsewhere', 'As it came.', 'Text.'], 'An import\'s Slug and Meta Description, and the one it makes for a blank one:');
});

bts_section('The editor in Chrome', static function () use ($site, &$owner): void {
    if (!bts_node_module('playwright-core')) {
        bts_skip('The Slug follows the title as it is typed', 'Node.js can\'t load playwright-core');
        return;
    }
    pg_new($site, $owner, ['page_title' => 'Sailing']);
    $pages = [
        'draft' => pg_new($site, $owner, ['page_title' => 'Sailing']),
        'own' => pg_new($site, $owner, ['page_title' => 'Rowing', 'page_slug' => 'my-boat']),
        'public' => pg_new($site, $owner, ['page_title' => 'Diving'], 'publish'),
        'retyped' => pg_new($site, $owner, ['page_title' => 'Fishing']),
        'back' => pg_new($site, $owner, ['page_title' => 'Diving bell']),
        'typed' => pg_new($site, $owner, ['page_title' => 'Lagoon']),
        'follows' => pg_new($site, $owner, ['page_title' => 'Reef']),
        'numbered' => pg_new($site, $owner, ['page_title' => 'Paddles']),
        'kayak' => pg_new($site, $owner, ['page_title' => 'Kayak']),
        'unnumbered' => pg_new($site, $owner, ['page_title' => 'Kayak']),
    ];
    bts_expect(pg_page($site, $pages['unnumbered'])['slug'] === 'kayak-2', 'A second Page named Kayak gets a number');
    pg_save($site, $owner, $pages['kayak'], ['page_slug' => 'our-kayak']);
    $result = bts_capture(['node', __DIR__ . '/page-values-follow-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, json_encode($pages)], null, 120);
    $seen = json_decode(trim($result['stdout']), true);
    bts_expect(is_array($seen), 'The browser opened the editor' . (is_array($seen) ? '' : ' (' . substr($result['stdout'] . $result['stderr'], 0, 800) . ')'));
    bts_check_same($seen['opened'], ['sailing-2', '/pages/sailing-2/', true], 'A draft\'s Slug and address as it opens');
    bts_check_same($seen['typed'], ['sailing-and-rowing', '/pages/sailing-and-rowing/', true], 'Once another title is typed');
    bts_check_same($seen['back'], ['sailing-2', '/pages/sailing-2/', true], 'With the first title typed again');
    bts_check_same($seen['own'], ['my-boat', '/pages/my-boat/', true], 'A Slug of the owner\'s stays');
    bts_check_same($seen['public'], ['diving', '/pages/diving/', true], 'So does the address of a Page that is out');
    bts_check_same([$seen['retyped'], pg_page($site, $pages['retyped'])['slug'], pg_page($site, $pages['retyped'])['title']], [['fishing', '/pages/fishing/', true], 'fishing', 'Fishing at dawn'], 'The first address typed back beside another title is the owner\'s, and is saved:');
    bts_check_same([$seen['returned'], pg_page($site, $pages['back'])['slug']], [['Diving bell at dawn', 'diving-bell', '/pages/diving-bell/', true], 'diving-bell'], 'So is one typed back before the owner left the editor and came Back:');
    bts_check_same($seen['typedBefore'], ['my-lagoon', '/pages/my-lagoon/', true], 'A Slug typed before that stays beside a title typed after it:');
    bts_check_same($seen['stillFollows'], ['reef-at-dusk', 'reef-at-dawn', '/pages/reef-at-dawn/', true], 'One nobody typed follows the title still:');
    bts_check_same([$seen['numbered'], pg_page($site, $pages['numbered'])['slug']], [['canoes', '/pages/canoes/', true], 'canoes'], 'So does one a save gave a number, after Back to the form that save was sent from:');
    bts_check_same(pg_page($site, $pages['unnumbered'])['slug'], 'kayak', 'A number the owner took off before leaving and coming Back stays off:');
    bts_check_same($seen['errors'], [], 'Errors in the browser');
    bts_check_same(pg_page($site, $pages['draft'])['slug'], 'sailing-and-rowing', 'Saved, the draft has the address the editor showed:');
});

bts_finish('Page values follow the Page HTTP regression test');
