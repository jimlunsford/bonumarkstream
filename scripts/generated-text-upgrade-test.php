<?php
/**
 * Upgrade regression test for migration 0036 (titles and descriptions made
 * from a post's text before the text helpers kept the text after an HTML
 * tag, Work 59D).
 *
 * Installs a disposable site from the source before the change, named by
 * BMS_GENERATED_TEXT_TEST_BASE: a tree of commit ec0e796 (main before
 * Work 59D, whose generator is v0.8.7's and whose database is complete
 * through 0035). With that source's own save code, the composer's, Quick
 * edit's, scheduling's, and New Page's, it stores Stream Posts and Pages:
 *
 * - with the title, search title, and meta description left blank, from
 *   text v0.8.7's generator read short: a list, "I <3 this", a tag in a
 *   code span, text that starts with a tag, with media and without, a
 *   draft, and a scheduled post; and from text it read in full;
 * - with a search title as v0.8.7 stored it, where the source after it
 *   kept the text of two blocks apart;
 * - with values their owner wrote, all of them or only the title;
 * - with text edited by Quick edit after the save, so the values were made
 *   from other text;
 * - Pages with no description, one with text that starts with a tag, one
 *   with a description of the owner's;
 * - BMS_GENERATED_TEXT_UPGRADE_POSTS ordinary posts (1,200 by default), one
 *   in ten with a list and one in fifty with media and text that starts
 *   with a tag.
 *
 * It checks what the source before the change stored, then puts this source
 * over the site, as an upgrade does, and runs the owner-run migration
 * helper with memory_limit=128M. It checks that 0036 is pending, with only
 * the PHP step of 0033, which finds every post's place in the Stream order
 * filled, and that 0036:
 *
 * - replaces exactly the generated values the old generator read short,
 *   with what saving the post now stores, in the column and in the front
 *   matter, and updates the content hash with the front matter;
 * - keeps every value the owner wrote, every value made from text edited
 *   since, and every generated value that was already right, or that
 *   differs only in the rest of a link's address with parentheses, which
 *   the generator read to its first ")" before Work 65D;
 * - stores that the sitemap lists the posts with media whose text starts
 *   with a tag, and changes no other sitemap key;
 * - changes no slug, date, body, or other column, and no other table;
 * - leaves every post with blank fields holding what a save now makes from
 *   its text, which the public page and the sitemap show;
 * - changes nothing when run again, by its step or through the helper;
 * - keeps what a save stores in a post between the step's reading and its
 *   writing, and makes the values of a post that changed otherwise.
 *
 * It prints how many values changed, and the helper's time and peak memory.
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

const GT_MIGRATION = '0036_posts_generated_text';
const GT_SITE_NAME = 'Upgrade 0036 Fixture';
const GT_CREATED = '2026-11-20 08:30:00';

$base = rtrim((string)getenv('BMS_GENERATED_TEXT_TEST_BASE'), '/');
if ($base === '' || !is_file($base . '/_bonumark_stream/migrations/0035_pwa_default_colors.php') || glob($base . '/_bonumark_stream/migrations/0036_*.php')) {
    fwrite(STDERR, "BMS_GENERATED_TEXT_TEST_BASE must name a tree of commit ec0e796, such as one made with: git archive ec0e796 | tar -x -C <folder>\n");
    exit(1);
}
$source = dirname(__DIR__);
$ordinary = max(100, (int)(getenv('BMS_GENERATED_TEXT_UPGRADE_POSTS') ?: 1200));

/**
 * The Stream Posts: their text, what their owner wrote (title, search
 * title, description), media, status, the title, search title, and
 * description stored before the upgrade, and after it; null for "the same".
 */
$fixture = GT_SITE_NAME;
$streamCases = [
    'gt-list' => ['body' => 'Intro <ul><li>a</li></ul> tail', 'what' => 'a list',
        'before' => ['Intro', 'Intro', 'Intro'], 'after' => ['Intro a tail', 'Intro a tail', 'Intro a tail']],
    'gt-heart' => ['body' => 'I <3 this', 'what' => 'the text "I <3 this"',
        'before' => ['I', 'I', 'I'], 'after' => ['I <3 this', 'I <3 this', 'I <3 this']],
    'gt-code' => ['body' => 'Use `<div>` here', 'what' => 'a tag in a code span',
        'before' => ['Use', 'Use', 'Use'], 'after' => ['Use <div> here', 'Use <div> here', 'Use <div> here']],
    'gt-media-html' => ['body' => '<p>Caption</p> of the photo', 'media' => 'media/2026/11/harbor-view.jpg', 'what' => 'media and text that starts with a tag',
        'before' => ['harbor view', 'harbor view', 'Media post from ' . $fixture . ' on November 20, 2026.'], 'after' => ['Caption of the photo', 'Caption of the photo', 'Caption of the photo'], 'listed' => [0, 1]],
    'gt-tagstart' => ['body' => '<p>Hello</p> world', 'what' => 'text that starts with a tag, without media',
        'before' => ['Media post from Nov 20, 2026', 'Media post from Nov 20, 2026', 'Short-form stream post from ' . $fixture . ' on November 20, 2026.'], 'after' => ['Hello world', 'Hello world', 'Hello world']],
    'gt-entities' => ['body' => '&lt;p&gt;One&lt;/p&gt;&lt;p&gt;Two&lt;/p&gt;', 'what' => 'tags written as entities',
        'before' => ['<p>One</p><p>Two</p>', 'One Two', '<p>One</p><p>Two</p>'], 'after' => [null, '<p>One</p><p>Two</p>', null]],
    'gt-entities-087' => ['body' => '&lt;p&gt;One&lt;/p&gt;&lt;p&gt;Two&lt;/p&gt; again', 'what' => 'tags written as entities, with the search title v0.8.7 stored', 'v087_seo_title' => 'OneTwo again',
        'before' => ['<p>One</p><p>Two</p> again', 'OneTwo again', '<p>One</p><p>Two</p> again'], 'after' => [null, '<p>One</p><p>Two</p> again', null]],
    'gt-plain' => ['body' => 'A plain post with nothing to change.', 'what' => 'plain text',
        'before' => ['A plain post with nothing to change', 'A plain post with nothing to change', 'A plain post with nothing to change.'], 'after' => [null, null, null]],
    'gt-html-same' => ['body' => 'First line of text.<br>', 'what' => 'a tag the old generator read correctly',
        'before' => ['First line of text', 'First line of text', 'First line of text.'], 'after' => [null, null, null]],
    'gt-owner' => ['body' => 'Intro <ul><li>b</li></ul> tail', 'title' => 'Owner title', 'seo_title' => 'Owner search title', 'description' => 'Owner <em>description</em>', 'what' => 'a list and values the owner wrote',
        'before' => ['Owner title', 'Owner search title', 'Owner <em>description</em>'], 'after' => [null, null, null]],
    'gt-owner-partial' => ['body' => 'I <3 owners', 'title' => 'Owner title only', 'what' => '"<3" and a title the owner wrote',
        'before' => ['Owner title only', 'I', 'I'], 'after' => [null, 'I <3 owners', 'I <3 owners']],
    'gt-edited' => ['body' => 'Intro <ul><li>c</li></ul> tail', 'quick_edit' => 'Different <b>text</b> now', 'what' => 'text edited by Quick edit after the save',
        'before' => ['Intro', 'Intro', 'Intro'], 'after' => [null, null, null]],
    'gt-draft' => ['body' => 'Draft <em>note</em> here', 'status' => 'draft', 'what' => 'a draft with a tag',
        'before' => ['Draft', 'Draft', 'Draft'], 'after' => ['Draft note here', 'Draft note here', 'Draft note here']],
    'gt-scheduled' => ['body' => 'Later <b>news</b> here', 'status' => 'scheduled', 'what' => 'a scheduled post with a tag',
        'before' => ['Later', 'Later', 'Later'], 'after' => ['Later news here', 'Later news here', 'Later news here']],
    // Work 65D: the generator reads an address with parentheses to its end.
    // A value it made before, with the rest of the address, stays; one 0036
    // makes again anyway is made with the whole address.
    'gt-parentheses' => ['body' => 'Read [Foo](https://example.com/Foo_(bar)) today', 'what' => 'a link whose address holds parentheses',
        'before' => ['Read Foo) today', 'Read Foo) today', 'Read Foo) today'], 'after' => [null, null, null]],
    'gt-list-parentheses' => ['body' => 'Intro <ul><li>a</li></ul> [Foo](https://example.com/Foo_(bar)) tail', 'what' => 'a list and a link whose address holds parentheses',
        'before' => ['Intro', 'Intro', 'Intro'], 'after' => ['Intro a Foo tail', 'Intro a Foo tail', 'Intro a Foo tail']],
];
/** The Pages: title, text, the owner's description, and the description stored before and after. */
$pageCases = [
    'gt-page-list' => ['title' => 'Page with a list', 'body' => 'Intro <ul><li>a</li></ul> tail', 'what' => 'a list', 'before' => 'Intro', 'after' => 'Intro a tail'],
    'gt-page-tagstart' => ['title' => 'Page that starts with a tag', 'body' => '<p>Hello</p> page', 'what' => 'text that starts with a tag', 'before' => '', 'after' => 'Hello page'],
    'gt-page-code' => ['title' => 'Page with code', 'body' => 'Use `<div>` on a Page', 'what' => 'a tag in a code span', 'before' => 'Use', 'after' => 'Use <div> on a Page'],
    'gt-page-plain' => ['title' => 'Plain Page', 'body' => 'Plain page text.', 'what' => 'plain text', 'before' => 'Plain page text.', 'after' => null],
    'gt-page-owner' => ['title' => 'Page with a description', 'body' => 'Intro <ul><li>a</li></ul> tail', 'description' => 'Owner page description', 'what' => 'a description the owner wrote', 'before' => 'Owner page description', 'after' => null],
];

function gt_show(mixed $value): string
{
    return (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Every posts row by id, and a digest of every other table but the upgrade's own records. */
function gt_snapshot(string $site): array
{
    $pdo = bts_pdo();
    $prefix = bts_site($site)['prefix'];
    $posts = [];
    foreach ($pdo->query('SELECT * FROM `' . $prefix . 'posts` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $posts[(int)$row['id']] = $row;
    }
    $tables = [];
    foreach ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $name = substr((string)$table, strlen($prefix));
        if (in_array($name, ['posts', 'migrations', 'upgrade_history'], true)) {
            continue;
        }
        $definition = (string)$pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetchColumn(1);
        $rows = array_map(static fn(array $row): string => gt_show($row), $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $tables[$name] = hash('sha256', (preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition) ?? $definition) . "\n" . implode("\n", $rows));
    }
    $definition = (string)$pdo->query('SHOW CREATE TABLE `' . $prefix . 'posts`')->fetchColumn(1);
    return ['posts' => $posts, 'tables' => $tables, 'posts_definition' => preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition) ?? $definition];
}

/** The columns of each post that differ between two snapshots: id => [column => [before, after]]. */
function gt_post_changes(array $before, array $after): array
{
    $changes = [];
    foreach ($before['posts'] + $after['posts'] as $id => $row) {
        $old = $before['posts'][$id] ?? [];
        $new = $after['posts'][$id] ?? [];
        foreach (array_keys($old + $new) as $column) {
            if (($old[$column] ?? null) !== ($new[$column] ?? null)) {
                $changes[$id][$column] = [$old[$column] ?? null, $new[$column] ?? null];
            }
        }
    }
    return $changes;
}

/** The front matter of a posts row. */
function gt_front_matter(array $row): array
{
    $decoded = json_decode((string)($row['content_front_matter'] ?? ''), true);
    return is_array($decoded) ? $decoded : [];
}

/** Whether the migrations ledger records 0036. */
function gt_recorded(string $site): bool
{
    $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'migrations` WHERE migration = ?');
    $statement->execute([GT_MIGRATION]);
    return (int)$statement->fetchColumn() === 1;
}

/** The owner-run helper with memory_limit=128M: exit code, output, seconds, and peak memory. */
function gt_helper(string $site): array
{
    $root = bts_site($site)['root'];
    $peakFile = sys_get_temp_dir() . '/bms-gt-peak-' . bin2hex(random_bytes(4));
    $hook = $peakFile . '.php';
    file_put_contents($hook, "<?php\nregister_shutdown_function(static function (): void { file_put_contents(" . var_export($peakFile, true) . ", (string)memory_get_peak_usage()); });\n");
    $output = [];
    $code = 0;
    $started = microtime(true);
    exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M -d auto_prepend_file=' . escapeshellarg($hook) . ' '
        . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.7 2>&1', $output, $code);
    $seconds = microtime(true) - $started;
    $peak = (int)@file_get_contents($peakFile);
    @unlink($hook);
    @unlink($peakFile);
    return ['code' => $code, 'output' => implode("\n", $output), 'seconds' => $seconds, 'peak' => $peak];
}

/** A page's meta description, og:description, and <title>. */
function gt_head(string $html): array
{
    $find = static function (string $pattern) use ($html): ?string {
        return preg_match($pattern, $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    };
    return [
        'title' => $find('#<title>([^<]*)</title>#'),
        'description' => $find('#<meta name="description" content="([^"]*)"#'),
        'og:title' => $find('#<meta property="og:title" content="([^"]*)"#'),
    ];
}

$site = bts_site_start(['source' => $base, 'timezone' => 'America/Phoenix', 'config' => ['site_name' => GT_SITE_NAME]]);
$ids = [];
$expectedBySlug = [];

bts_section('Posts and Pages saved by the source before the change (ec0e796)', static function () use ($site, $streamCases, $pageCases, $ordinary, &$ids): void {
    $pending = bts_run($site, 'bts_out(bms_pending_migration_names($pdo));');
    bts_check($pending === [], 'The site starts complete through 0035, with nothing pending (' . gt_show($pending) . ')');
    $started = microtime(true);
    $ids = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $ids = [];
        // The composer's save, with its fields as quick-post.php sets them.
        $stream = static function (string $slug, array $case, string $createdAt) use ($owner): int {
            $status = (string)($case['status'] ?? 'published');
            $media = (string)($case['media'] ?? '');
            $scheduledAt = $status === 'scheduled' ? gmdate('Y-m-d H:i:s', time() + 30 * 86400) : '';
            $fields = ['title' => (string)($case['title'] ?? ''), 'slug' => $slug, 'status' => $status, 'content_type' => 'stream', 'date' => substr($createdAt, 0, 10),
                'description' => (string)($case['description'] ?? ''), 'category' => 'Stream', 'tags' => [], 'featured_media' => $media, 'media_gallery' => $media !== '' ? [$media] : [],
                'stream_created_at' => $createdAt, 'scheduled_at' => $scheduledAt, 'seo_title' => (string)($case['seo_title'] ?? ''), 'robots' => ''];
            $body = (string)$case['body'];
            $fields = bms_stream_prepare_metadata_fields($fields, $body);
            $page = bms_parse_markdown_string(bms_build_markdown_document($fields, $body));
            $filename = $slug . '.md';
            if ($status === 'scheduled') {
                return bms_schedule_post_page($page, 'scheduled', $filename, $owner, $scheduledAt);
            }
            bms_sync_stream_metadata($page, $status === 'draft' ? 'drafts' : 'published', $filename, $owner);
            return (int)(bms_find_post_by_slug_status($slug, $status, 'stream')['id'] ?? 0);
        };
        foreach ($arguments['stream'] as $slug => $case) {
            $id = $stream($slug, $case, $arguments['created']);
            $ids[$slug] = $id;
            if (isset($case['quick_edit'])) {
                // Quick edit changes the text and leaves the title and
                // descriptions as they were.
                bms_update_stream_post_body(bms_find_database_content_by_markdown_path('published', $slug . '.md'), (string)$case['quick_edit']);
            }
            if (isset($case['v087_seo_title'])) {
                // The search title v0.8.7 stored: its bms_seo_clean_title()
                // ran the text of two blocks together. The content hash is
                // the save's, sha256 of the text and the front matter.
                $row = $pdo->query('SELECT content_body, content_front_matter FROM `' . $prefix . 'posts` WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
                $frontMatter = json_decode((string)$row['content_front_matter'], true);
                $frontMatter['seo_title'] = (string)$case['v087_seo_title'];
                $encoded = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $pdo->prepare('UPDATE `' . $prefix . 'posts` SET content_front_matter = ?, content_hash = ? WHERE id = ?')
                    ->execute([$encoded, hash('sha256', (string)$row['content_body'] . "\n" . $encoded), $id]);
            }
        }
        // New Page's save.
        foreach ($arguments['pages'] as $slug => $case) {
            $fields = ['title' => (string)$case['title'], 'slug' => $slug, 'status' => 'published', 'date' => '2026-11-20', 'content_type' => 'page',
                'description' => (string)($case['description'] ?? ''), 'category' => 'Page', 'tags' => '', 'seo_title' => '', 'robots' => ''];
            $fields = bms_page_prepare_metadata_fields($fields, (string)$case['body']);
            $page = bms_parse_markdown_string(str_replace(["\r\n", "\r"], "\n", bms_build_markdown_document($fields, (string)$case['body'])));
            $ids[$slug] = bms_insert_new_page($page, 'pages/published', $page['slug'] . '.md', $owner);
        }
        for ($i = 1; $i <= (int)$arguments['ordinary']; $i++) {
            $slug = 'gt-post-' . $i;
            $case = $i % 50 === 0
                ? ['body' => '<p>Photo ' . $i . '</p> caption', 'media' => 'media/2026/11/photo-' . $i . '.jpg']
                : ($i % 10 === 5 ? ['body' => 'Post ' . $i . ' <ul><li>item</li></ul> end.'] : ['body' => 'Post number ' . $i . ' says hello to the archive.']);
            $ids[$slug] = $stream($slug, $case, date('Y-m-d H:i:s', strtotime($arguments['created']) - $i * 60));
        }
        bts_out($ids);
        PHP, ['stream' => $streamCases, 'pages' => $pageCases, 'ordinary' => $ordinary, 'created' => GT_CREATED]);
    fwrite(STDOUT, 'Saved ' . count($streamCases) . ' Stream Posts, ' . count($pageCases) . ' Pages, and ' . number_format($ordinary) . ' ordinary posts in ' . number_format(microtime(true) - $started, 1) . " s\n");
    bts_check(count(array_filter($ids)) === count($streamCases) + count($pageCases) + $ordinary, 'Every post and Page was saved');

    foreach ($streamCases as $slug => $case) {
        $row = bts_row($site, 'posts', 'id = ?', [$ids[$slug]]);
        $stored = [(string)$row['title'], (string)(gt_front_matter($row)['seo_title'] ?? ''), (string)$row['description']];
        bts_check($stored === $case['before'], 'Before: a Stream Post with ' . $case['what'] . ' stores the title, search title, and description ' . gt_show($case['before']) . ($stored === $case['before'] ? '' : ' (got ' . gt_show($stored) . ')'));
    }
    foreach ($pageCases as $slug => $case) {
        $row = bts_row($site, 'posts', 'id = ?', [$ids[$slug]]);
        $stored = (string)$row['description'];
        bts_check($stored === $case['before'], 'Before: a Page with ' . $case['what'] . ' stores the description ' . gt_show($case['before']) . ($stored === $case['before'] ? '' : ' (got ' . gt_show($stored) . ')'));
    }
    $media = bts_row($site, 'posts', 'id = ?', [$ids['gt-media-html']]);
    bts_check((string)$media['in_sitemap'] === '0', 'Before: the sitemap key leaves out the post with media whose text starts with a tag');
    $visitor = [];
    $sitemap = (string)bts_request($site, '/sitemap.xml', $visitor)['body'];
    bts_check(str_contains($sitemap, '/stream/gt-list/</loc>') && !str_contains($sitemap, '/stream/gt-media-html/</loc>') && !str_contains($sitemap, '/stream/gt-post-50/</loc>'),
        'Before: the sitemap lists the post with a list, and not the posts with media whose text starts with a tag');
});

bts_section('The upgrade runs migration 0036', static function () use ($site, $source, $streamCases, $pageCases, $ordinary, &$ids, &$expectedBySlug): void {
    $root = bts_site($site)['root'];
    bts_copy_tree($source, $root);
    // The source under test ends at 0036.
    foreach (array_merge(glob($root . '/_bonumark_stream/migrations/*.php') ?: [], glob($root . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(GT_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    // The site's server may still hold the old source compiled in OPcache,
    // which checks a file for changes every two seconds; an upgrade resets
    // it, and here a new server starts.
    bts_site_restart($site);
    // The source before the change filled each post's place in the Stream
    // order inside migration 0033; here that is 0033's PHP step, which finds
    // every place filled.
    $pending = bts_run($site, 'bts_out(bms_pending_migration_names($pdo));');
    bts_check($pending === ['0033_posts_stream_order_fill', GT_MIGRATION], '0036 is pending, with the PHP step of 0033 (' . gt_show($pending) . ')');

    $before = gt_snapshot($site);
    $helper = gt_helper($site);
    $after = gt_snapshot($site);
    fwrite(STDOUT, 'The helper ran 0036 over ' . number_format(count($before['posts'])) . ' posts in ' . number_format($helper['seconds'], 2) . ' s, peak memory ' . number_format($helper['peak'] / 1048576, 1) . " MB (memory_limit=128M)\n");
    bts_check($helper['code'] === 0 && str_contains($helper['output'], GT_MIGRATION), 'The owner-run helper runs 0036 with memory_limit=128M' . ($helper['code'] === 0 ? '' : ': ' . $helper['output']));
    bts_check(gt_recorded($site), 'The ledger records 0036');

    // What must change, post by post.
    $expected = [];
    foreach ($streamCases as $slug => $case) {
        foreach (['title', 'seo_title', 'description'] as $index => $field) {
            if ($case['after'][$index] !== null) {
                $expected[$ids[$slug]][$field] = $case['after'][$index];
            }
        }
        if (isset($case['listed'])) {
            $expected[$ids[$slug]]['in_sitemap'] = $case['listed'][1];
        }
    }
    foreach ($pageCases as $slug => $case) {
        if ($case['after'] !== null) {
            $expected[$ids[$slug]]['description'] = $case['after'];
        }
    }
    for ($i = 1; $i <= $ordinary; $i++) {
        if ($i % 50 === 0) {
            $text = 'Photo ' . $i . ' caption';
            $expected[$ids['gt-post-' . $i]] = ['title' => $text, 'seo_title' => $text, 'description' => $text, 'in_sitemap' => 1];
        } elseif ($i % 10 === 5) {
            $expected[$ids['gt-post-' . $i]] = ['title' => 'Post ' . $i . ' item end', 'seo_title' => 'Post ' . $i . ' item end', 'description' => 'Post ' . $i . ' item end.'];
        }
    }

    foreach ($expected as $id => $fields) {
        $expectedBySlug[(string)$before['posts'][$id]['slug']] = $fields;
    }

    $changes = gt_post_changes($before, $after);
    // The values that changed, counted from the two snapshots.
    $counts = ['title' => 0, 'seo_title' => 0, 'description' => 0, 'in_sitemap' => 0];
    $wrong = [];
    foreach ($before['posts'] as $id => $row) {
        $want = $expected[$id] ?? [];
        $new = $after['posts'][$id] ?? [];
        $oldFront = gt_front_matter($row);
        $newFront = gt_front_matter($new);
        $others = array_values(array_diff(array_keys($changes[$id] ?? []), ['title', 'description', 'content_front_matter', 'content_hash', 'in_sitemap']));
        if ($others !== []) {
            $wrong[] = $row['slug'] . ': changed ' . gt_show($others);
        }
        foreach (['title', 'description', 'in_sitemap'] as $field) {
            $value = $want[$field] ?? $row[$field];
            if ((string)($new[$field] ?? '') !== (string)$value) {
                $wrong[] = $row['slug'] . ': ' . $field . ' is ' . gt_show($new[$field] ?? null) . ', not ' . gt_show($value);
            }
            if ((string)($new[$field] ?? '') !== (string)$row[$field]) {
                $counts[$field]++;
            }
        }
        $seoTitle = $want['seo_title'] ?? ($oldFront['seo_title'] ?? null);
        if (($newFront['seo_title'] ?? null) !== $seoTitle) {
            $wrong[] = $row['slug'] . ': search title is ' . gt_show($newFront['seo_title'] ?? null) . ', not ' . gt_show($seoTitle);
        }
        if (($newFront['seo_title'] ?? null) !== ($oldFront['seo_title'] ?? null)) {
            $counts['seo_title']++;
        }
        // The front matter holds the title and description too, and only
        // the three values change in it.
        $front = $oldFront;
        foreach (['title', 'description', 'seo_title'] as $field) {
            if (array_key_exists($field, $want) && array_key_exists($field, $front)) {
                $front[$field] = $want[$field];
            }
        }
        if ($newFront !== $front) {
            $wrong[] = $row['slug'] . ': front matter ' . gt_show($newFront) . ', not ' . gt_show($front);
        }
        if (isset($changes[$id]['content_front_matter']) && $new['content_hash'] !== hash('sha256', (string)$new['content_body'] . "\n" . (string)$new['content_front_matter'])) {
            $wrong[] = $row['slug'] . ': the content hash does not follow the front matter';
        }
        if (!isset($changes[$id]['content_front_matter']) && isset($changes[$id]['content_hash'])) {
            $wrong[] = $row['slug'] . ': the content hash changed with the front matter unchanged';
        }
    }
    bts_check($wrong === [], 'Exactly the expected values change, in the columns and the front matter, and nothing else in the posts' . ($wrong === [] ? '' : ': ' . implode('; ', array_slice($wrong, 0, 8)) . (count($wrong) > 8 ? '; and ' . (count($wrong) - 8) . ' more' : '')));
    bts_check(count($changes) === count($expected), 'The changed posts are the ' . count($expected) . ' expected (' . count($changes) . ' changed)');
    $expectedCounts = ['title' => 0, 'seo_title' => 0, 'description' => 0, 'in_sitemap' => 0];
    foreach ($expected as $fields) {
        foreach (array_keys($fields) as $field) {
            $expectedCounts[$field]++;
        }
    }
    fwrite(STDOUT, 'Changed: ' . $counts['title'] . ' titles, ' . $counts['seo_title'] . ' search titles, ' . $counts['description'] . ' descriptions (' . array_sum(array_slice($counts, 0, 3)) . ' generated values), and ' . $counts['in_sitemap'] . ' sitemap keys, in ' . count($changes) . ' of ' . number_format(count($before['posts'])) . " posts\n");
    bts_check($counts === $expectedCounts, 'The values that changed in the database are as many as expected: ' . gt_show($expectedCounts) . ($counts === $expectedCounts ? '' : ' (got ' . gt_show($counts) . ')'));
    bts_check($before['tables'] === $after['tables'] && $before['posts_definition'] === $after['posts_definition'], 'No other table, and not the posts table\'s definition, changes');

    foreach ($streamCases as $slug => $case) {
        $row = $after['posts'][$ids[$slug]];
        $stored = [(string)$row['title'], (string)(gt_front_matter($row)['seo_title'] ?? ''), (string)$row['description']];
        $want = array_map(static fn(?string $after, string $before): string => $after ?? $before, $case['after'], $case['before']);
        bts_check($stored === $want, 'After: a Stream Post with ' . $case['what'] . ' stores ' . gt_show($want) . ($stored === $want ? '' : ' (got ' . gt_show($stored) . ')'));
    }
    foreach ($pageCases as $slug => $case) {
        $row = $after['posts'][$ids[$slug]];
        $want = $case['after'] ?? $case['before'];
        $stored = (string)$row['description'];
        bts_check($stored === $want, 'After: a Page with ' . $case['what'] . ' stores the description ' . gt_show($want) . ($stored === $want ? '' : ' (got ' . gt_show($stored) . ')'));
    }

    // Every post saved with blank fields now holds what a save makes from
    // its text, as the current source computes it.
    // The ordinary posts are found by their slugs, so the list of ids
    // stays short enough for a command line.
    $generated = [];
    foreach ($streamCases as $slug => $case) {
        if (isset($case['quick_edit'])) {
            continue;
        }
        $generated[$ids[$slug]] = array_values(array_filter(['title', 'seo_title', 'description'], static fn(string $field): bool => ($case[$field] ?? '') === ''));
    }
    foreach ($pageCases as $slug => $case) {
        if (($case['description'] ?? '') === '') {
            $generated[$ids[$slug]] = ['description'];
        }
    }
    $mismatches = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/generated-text-migration.php';
        require_once __DIR__ . '/_bonumark_stream/app/sitemap.php';
        $mismatches = [];
        $statement = $pdo->prepare('SELECT * FROM `' . $prefix . 'posts` WHERE id = ?');
        $generated = $arguments['generated'];
        foreach ($pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug LIKE 'gt-post-%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $generated[(int)$id] = ['title', 'seo_title', 'description'];
        }
        foreach ($generated as $id => $fields) {
            $statement->execute([(int)$id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $frontMatter = json_decode((string)$row['content_front_matter'], true) ?: [];
            if ($row['post_type'] === 'page') {
                $make = ['description' => static fn(): string => bms_plain_excerpt((string)$row['content_body'], 160)];
                $stored = ['description' => (string)$row['description']];
            } else {
                [$text, $createdAt, $media, $context] = bms_generated_text_stream_inputs($frontMatter, (string)$row['content_body']);
                $make = ['title' => static fn(): string => bms_stream_admin_title_from_body($text, $createdAt, $media, $context), 'seo_title' => static fn(): string => bms_stream_generated_seo_title($text, $createdAt, $media, $context),
                    'description' => static fn(): string => bms_stream_generated_description($text, $createdAt, $media)];
                $stored = ['title' => (string)$row['title'], 'seo_title' => (string)($frontMatter['seo_title'] ?? ''), 'description' => (string)$row['description']];
            }
            // Or what it made before Work 65D, from a link's address with
            // parentheses, which is kept.
            foreach ($fields as $field) {
                if (!bms_stream_text_is_generated($stored[$field], $make[$field])) {
                    $mismatches[] = $row['slug'] . ' ' . $field . ': ' . json_encode($stored[$field]) . ' vs ' . json_encode($make[$field]());
                }
            }
            if ((int)$row['in_sitemap'] !== (bms_stream_sitemap_lists(bms_database_row_to_content_page($row)) ? 1 : 0)) {
                $mismatches[] = $row['slug'] . ': sitemap key';
            }
        }
        bts_out(['checked' => count($generated), 'mismatches' => $mismatches]);
        PHP, ['generated' => $generated]);
    $checked = (int)($mismatches['checked'] ?? 0);
    $mismatches = (array)($mismatches['mismatches'] ?? ['no answer']);
    bts_check($checked === count($generated) + $ordinary && $mismatches === [], 'Every one of the ' . number_format($checked) . ' posts saved with blank fields holds what saving it now makes from its text, or made before Work 65D, and the sitemap key the current source computes' . ($mismatches === [] ? '' : ': ' . implode('; ', array_slice($mismatches, 0, 6))));
});

bts_section('The upgraded site shows the new values', static function () use ($site, &$expectedBySlug): void {
    $visitor = [];
    $head = gt_head((string)bts_request($site, '/stream/gt-list/', $visitor)['body']);
    bts_check($head['description'] === 'Intro a tail' && $head['og:title'] === 'Intro a tail' && str_contains((string)$head['title'], 'Intro a tail'),
        'The public post with a list shows "Intro a tail" in its <title>, og:title, and meta description (' . gt_show($head) . ')');
    $head = gt_head((string)bts_request($site, '/pages/gt-page-code/', $visitor)['body']);
    bts_check($head['description'] === 'Use <div> on a Page', 'The public Page with a tag in a code span shows it in its meta description (' . gt_show($head['description']) . ')');
    $sitemap = (string)bts_request($site, '/sitemap.xml', $visitor)['body'];
    bts_check(str_contains($sitemap, '/stream/gt-media-html/</loc>') && str_contains($sitemap, '/stream/gt-post-50/</loc>') && str_contains($sitemap, '/stream/gt-list/</loc>'),
        'The sitemap now lists the posts with media whose text starts with a tag');
    // The feed lists the newest posts; those among them that changed show
    // their new search title and description.
    $feed = (string)bts_request($site, '/stream/feed.xml', $visitor)['body'];
    preg_match_all('#<item>\s*<title>(.*?)</title>\s*<link>(.*?)</link>.*?<description><!\[CDATA\[(.*?)\]\]></description>.*?</item>#s', $feed, $items, PREG_SET_ORDER);
    $shown = 0;
    $wrong = [];
    foreach ($items as [, $title, $link, $description]) {
        $want = $expectedBySlug[basename(rtrim(html_entity_decode($link, ENT_QUOTES | ENT_XML1, 'UTF-8'), '/'))] ?? [];
        if (!isset($want['seo_title'])) {
            continue;
        }
        $shown++;
        $title = html_entity_decode($title, ENT_QUOTES | ENT_XML1, 'UTF-8');
        if ($title !== $want['seo_title'] || $description !== $want['description']) {
            $wrong[] = gt_show([$title, $description]) . ' for ' . gt_show([$want['seo_title'], $want['description']]);
        }
    }
    bts_check($shown > 0 && $wrong === [], 'The ' . $shown . ' changed posts among the ' . count($items) . ' items of the Stream feed show their new search title and description' . ($wrong === [] ? '' : ': ' . implode('; ', $wrong)));
});

bts_section('Running it again changes nothing', static function () use ($site): void {
    $before = gt_snapshot($site);
    $counts = bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/generated-text-migration.php"; bts_out(bms_generated_text_migrate($pdo, $prefix));');
    $after = gt_snapshot($site);
    bts_check($counts === ['title' => 0, 'seo_title' => 0, 'description' => 0, 'in_sitemap' => 0] && $before === $after, 'Its step, run again, changes nothing (' . gt_show($counts) . ')');

    bts_pdo()->prepare('DELETE FROM `' . bts_site($site)['prefix'] . 'migrations` WHERE migration = ?')->execute([GT_MIGRATION]);
    $helper = gt_helper($site);
    $again = gt_snapshot($site);
    bts_check($helper['code'] === 0 && str_contains($helper['output'], GT_MIGRATION) && gt_recorded($site), 'The helper runs 0036 again when the ledger lacks it');
    bts_check($again === $after, 'and it changes nothing (' . count(gt_post_changes($after, $again)) . ' posts changed)');
});

bts_section('A post saved while the step runs keeps what the save stored', static function () use ($site, $ids): void {
    // Two posts as they were before the step, and the second saved by the
    // site's own save between the step's reading and its writing: as the
    // step is about to write the first.
    $result = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/generated-text-migration.php';
        final class GtSavingPdo extends PDO
        {
            public ?Closure $beforeUpdate = null;
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if ($this->beforeUpdate !== null && str_starts_with($query, 'UPDATE')) {
                    $save = $this->beforeUpdate;
                    $this->beforeUpdate = null;
                    $save();
                }
                return parent::prepare($query, $options);
            }
        }
        $table = '`' . $prefix . 'posts`';
        $row = static function (int $id) use ($pdo, $table): array {
            $statement = $pdo->prepare('SELECT * FROM ' . $table . ' WHERE id = ?');
            $statement->execute([$id]);
            return $statement->fetch(PDO::FETCH_ASSOC);
        };
        foreach ([$arguments['first'], $arguments['second'], $arguments['third']] as $id) {
            $front = ['title' => 'Intro', 'seo_title' => 'Intro', 'description' => 'Intro'] + (json_decode((string)$row($id)['content_front_matter'], true) ?: []);
            $front = json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $body = "\nIntro <ul><li>a</li></ul> tail\n";
            $pdo->prepare('UPDATE ' . $table . " SET title = 'Intro', description = 'Intro', content_body = ?, content_front_matter = ?, content_hash = ? WHERE id = ?")->execute([$body, $front, hash('sha256', $body . "\n" . $front), $id]);
        }
        $config = bms_db_config();
        $saving = new GtSavingPdo(bms_db_dsn($config), (string)$config['user'], (string)$config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $saving->exec("SET time_zone = '+00:00'");
        $saving->beforeUpdate = static function () use ($row, $arguments): void {
            // One given words of its owner's, and one whose place in the
            // front matter changed and whose title is still to be made.
            $page = bms_database_row_to_content_page($row((int)$arguments['second']));
            $typed = ['title' => 'Typed meanwhile', 'seo_title' => 'Searched meanwhile', 'description' => 'Described meanwhile'];
            bms_sync_stream_metadata($typed + ['front_matter' => $typed + $page['front_matter']] + $page, 'published', $page['filename'], 1);
            $third = $row((int)$arguments['third']);
            $front = json_encode(['robots' => 'noindex'] + json_decode($third['content_front_matter'], true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            bms_db()->prepare('UPDATE ' . bms_table('posts') . ' SET content_front_matter = ?, content_hash = ? WHERE id = ?')->execute([$front, hash('sha256', $third['content_body'] . "\n" . $front), $arguments['third']]);
        };
        $counts = bms_generated_text_migrate($saving, $prefix);
        $stored = static function (int $id) use ($row): array {
            $post = $row($id);
            $front = json_decode((string)$post['content_front_matter'], true);
            return [$post['title'], $front['title'], $front['seo_title'], $post['description'], $front['description'], $front['robots'] ?? '', $post['content_hash'] === hash('sha256', $post['content_body'] . "\n" . $post['content_front_matter'])];
        };
        bts_out(['ran' => $saving->beforeUpdate === null, 'counts' => $counts, 'first' => $stored((int)$arguments['first']), 'second' => $stored((int)$arguments['second']), 'third' => $stored((int)$arguments['third'])]);
        PHP, ['first' => $ids['gt-list'], 'second' => $ids['gt-heart'], 'third' => $ids['gt-code']]);
    bts_check(($result['ran'] ?? false) === true && array_slice($result['first'], 0, 5) === array_fill(0, 5, 'Intro a tail'), 'The step makes the first post\'s values again (' . gt_show($result) . ')');
    bts_check(array_slice($result['second'], 0, 5) === ['Typed meanwhile', 'Typed meanwhile', 'Searched meanwhile', 'Described meanwhile', 'Described meanwhile'] && $result['second'][6],
        'The title, search title and description saved after the step read the post stay (' . gt_show($result['second']) . ')');
    bts_check($result['third'] === ['Intro a tail', 'Intro a tail', 'Intro a tail', 'Intro a tail', 'Intro a tail', 'noindex', true],
        'A post that changed otherwise is read again: its values are made, and the change stays (' . gt_show($result['third']) . ')');
});

bts_site_stop($site);
bts_finish('Migration 0036 upgrade test');
