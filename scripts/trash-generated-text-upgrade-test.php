<?php
/**
 * Upgrade regression test for migration 0037 (Work 59F, L58): the titles
 * and descriptions of the copies of posts kept in Trash.
 *
 * Installs a disposable site from the source of v0.8.7's generator, named by
 * BMS_GENERATED_TEXT_TEST_BASE: a tree of commit ec0e796, as for the 0036
 * upgrade test. With that source's own code, the composer's save, Quick
 * edit's, scheduling's, New Page's, and Move to Trash, it saves Stream Posts
 * and Pages and moves them to Trash:
 *
 * - with the title, search title, and meta description left blank, from
 *   text v0.8.7's generator read short: "I <3 this", a list, a tag in a code
 *   span, media and text that starts with a tag, text that starts with a tag
 *   without media, a draft, a scheduled post, and a post whose slug the save
 *   made from its text; and from text it read in full;
 * - with values their owner wrote, all of them or only the title;
 * - with text edited by Quick edit after the save, so the values were made
 *   from other text;
 * - Pages with no description, and one with a description of the owner's;
 * - BMS_TRASH_TEXT_UPGRADE_POSTS ordinary posts (1,200 by default), one in
 *   ten with a list.
 *
 * It upgrades the site to main at 0ea797c, named by BMS_TRASH_TEXT_TEST_BASE,
 * and runs its migration 0036, which makes the values again in the posts
 * table and leaves the copies in Trash as they were. Then it upgrades the
 * site to the source under test, this checkout or the tree named by
 * BMS_TRASH_TEXT_TEST_SOURCE, and runs the owner-run migration helper with
 * memory_limit=128M. It checks that 0037 is pending, with only the PHP step
 * of 0033, which finds every post's place in the Stream order filled, and
 * that 0037:
 *
 * - replaces exactly the generated values the old generator read short, in
 *   the title column and in the front matter, with what the current
 *   generator makes, and updates the content hash with the front matter;
 * - keeps every value the owner wrote, every value made from text edited
 *   since, every generated value that was already right, and every slug;
 * - changes no other column of the trash table, and no other table;
 * - changes nothing when run again, by its step or through the helper;
 * - keeps what changed in a copy between the step's reading and its writing;
 *
 * and that restoring from Trash in Admin brings the Stream Posts and Pages
 * back with the new values, which their public pages show, and the values
 * the owner wrote with them.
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

const TG_MIGRATION = '0037_trash_generated_text';
const TG_SITE_NAME = 'Upgrade 0037 Fixture';
const TG_CREATED = '2026-11-20 08:30:00';

$v087 = rtrim((string)getenv('BMS_GENERATED_TEXT_TEST_BASE'), '/');
if ($v087 === '' || !is_file($v087 . '/_bonumark_stream/migrations/0035_pwa_default_colors.php') || glob($v087 . '/_bonumark_stream/migrations/0036_*.php')) {
    fwrite(STDERR, "BMS_GENERATED_TEXT_TEST_BASE must name a tree of commit ec0e796, such as one made with: git archive ec0e796 | tar -x -C <folder>\n");
    exit(1);
}
$base = rtrim((string)getenv('BMS_TRASH_TEXT_TEST_BASE'), '/');
if ($base === '' || !is_file($base . '/_bonumark_stream/migrations/0036_posts_generated_text.php') || glob($base . '/_bonumark_stream/migrations/0037_*.php')) {
    fwrite(STDERR, "BMS_TRASH_TEXT_TEST_BASE must name a tree of commit 0ea797c, such as one made with: git archive 0ea797c | tar -x -C <folder>\n");
    exit(1);
}
$source = rtrim((string)getenv('BMS_TRASH_TEXT_TEST_SOURCE'), '/') ?: dirname(__DIR__);
$ordinary = max(100, (int)(getenv('BMS_TRASH_TEXT_UPGRADE_POSTS') ?: 1200));

/**
 * The Stream Posts: their text, what their owner wrote (title, search
 * title, description), media, status, slug ('' for one the save makes), the
 * title, search title, and description stored before the upgrade, and after
 * it; null for "the same".
 */
$fixture = TG_SITE_NAME;
$streamCases = [
    'tg-heart' => ['body' => 'I <3 this', 'what' => 'the text "I <3 this"',
        'before' => ['I', 'I', 'I'], 'after' => ['I <3 this', 'I <3 this', 'I <3 this']],
    'tg-list' => ['body' => 'Intro <ul><li>a</li></ul> tail', 'what' => 'a list',
        'before' => ['Intro', 'Intro', 'Intro'], 'after' => ['Intro a tail', 'Intro a tail', 'Intro a tail']],
    'tg-code' => ['body' => 'Use `<div>` here', 'what' => 'a tag in a code span',
        'before' => ['Use', 'Use', 'Use'], 'after' => ['Use <div> here', 'Use <div> here', 'Use <div> here']],
    'tg-media-html' => ['body' => '<p>Caption</p> of the photo', 'media' => 'media/2026/11/harbor-view.jpg', 'what' => 'media and text that starts with a tag',
        'before' => ['harbor view', 'harbor view', 'Media post from ' . $fixture . ' on November 20, 2026.'], 'after' => ['Caption of the photo', 'Caption of the photo', 'Caption of the photo']],
    'tg-tagstart' => ['body' => '<p>Hello</p> world', 'what' => 'text that starts with a tag, without media',
        'before' => ['Media post from Nov 20, 2026', 'Media post from Nov 20, 2026', 'Short-form stream post from ' . $fixture . ' on November 20, 2026.'], 'after' => ['Hello world', 'Hello world', 'Hello world']],
    'tg-plain' => ['body' => 'A plain post with nothing to change.', 'what' => 'plain text',
        'before' => ['A plain post with nothing to change', 'A plain post with nothing to change', 'A plain post with nothing to change.'], 'after' => [null, null, null]],
    'tg-owner' => ['body' => 'Intro <ul><li>b</li></ul> tail', 'title' => 'Owner title', 'seo_title' => 'Owner search title', 'description' => 'Owner <em>description</em>', 'what' => 'a list and values the owner wrote',
        'before' => ['Owner title', 'Owner search title', 'Owner <em>description</em>'], 'after' => [null, null, null]],
    'tg-owner-partial' => ['body' => 'I <3 owners', 'title' => 'Owner title only', 'what' => '"<3" and a title the owner wrote',
        'before' => ['Owner title only', 'I', 'I'], 'after' => [null, 'I <3 owners', 'I <3 owners']],
    'tg-edited' => ['body' => 'Intro <ul><li>c</li></ul> tail', 'quick_edit' => 'Different <b>text</b> now', 'what' => 'text edited by Quick edit after the save',
        'before' => ['Intro', 'Intro', 'Intro'], 'after' => [null, null, null]],
    'tg-draft' => ['body' => 'Draft <em>note</em> here', 'status' => 'draft', 'what' => 'a draft with a tag',
        'before' => ['Draft', 'Draft', 'Draft'], 'after' => ['Draft note here', 'Draft note here', 'Draft note here']],
    'tg-scheduled' => ['body' => 'Later <b>news</b> here', 'status' => 'scheduled', 'what' => 'a scheduled post with a tag',
        'before' => ['Later', 'Later', 'Later'], 'after' => ['Later news here', 'Later news here', 'Later news here']],
    'tg-slug' => ['body' => 'We <3 slugs', 'slug' => '', 'what' => '"<3" and a slug the save made from the text',
        'before' => ['We', 'We', 'We'], 'after' => ['We <3 slugs', 'We <3 slugs', 'We <3 slugs']],
];
/** The Pages: title, text, the owner's description, and the description stored before and after. */
$pageCases = [
    'tg-page-list' => ['title' => 'Page with a list', 'body' => 'Intro <ul><li>a</li></ul> tail', 'what' => 'a list', 'before' => 'Intro', 'after' => 'Intro a tail'],
    'tg-page-tagstart' => ['title' => 'Page that starts with a tag', 'body' => '<p>Hello</p> page', 'what' => 'text that starts with a tag', 'before' => '', 'after' => 'Hello page'],
    'tg-page-code' => ['title' => 'Page with code', 'body' => 'Use `<div>` on a Page', 'what' => 'a tag in a code span', 'before' => 'Use', 'after' => 'Use <div> on a Page'],
    'tg-page-plain' => ['title' => 'Plain Page', 'body' => 'Plain page text.', 'what' => 'plain text', 'before' => 'Plain page text.', 'after' => null],
    'tg-page-owner' => ['title' => 'Page with a description', 'body' => 'Intro <ul><li>a</li></ul> tail', 'description' => 'Owner page description', 'what' => 'a description the owner wrote', 'before' => 'Owner page description', 'after' => null],
];

function tg_show(mixed $value): string
{
    return (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Every trash row by id, and a digest of every other table but the upgrade's own records. */
function tg_snapshot(string $site): array
{
    $pdo = bts_pdo();
    $prefix = bts_site($site)['prefix'];
    $trash = [];
    foreach ($pdo->query('SELECT * FROM `' . $prefix . 'trash` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $trash[(int)$row['id']] = $row;
    }
    $tables = [];
    foreach ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $name = substr((string)$table, strlen($prefix));
        if (in_array($name, ['trash', 'migrations', 'upgrade_history'], true)) {
            continue;
        }
        $definition = (string)$pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetchColumn(1);
        $rows = array_map(static fn(array $row): string => tg_show($row), $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $tables[$name] = hash('sha256', (preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition) ?? $definition) . "\n" . implode("\n", $rows));
    }
    $definition = (string)$pdo->query('SHOW CREATE TABLE `' . $prefix . 'trash`')->fetchColumn(1);
    return ['trash' => $trash, 'tables' => $tables, 'trash_definition' => preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition) ?? $definition];
}

/** The columns of each trash row that differ between two snapshots: id => [column => [before, after]]. */
function tg_trash_changes(array $before, array $after): array
{
    $changes = [];
    foreach ($before['trash'] + $after['trash'] as $id => $row) {
        $old = $before['trash'][$id] ?? [];
        $new = $after['trash'][$id] ?? [];
        foreach (array_keys($old + $new) as $column) {
            if (($old[$column] ?? null) !== ($new[$column] ?? null)) {
                $changes[$id][$column] = [$old[$column] ?? null, $new[$column] ?? null];
            }
        }
    }
    return $changes;
}

/** The front matter of a posts or trash row. */
function tg_front_matter(array $row): array
{
    $decoded = json_decode((string)($row['content_front_matter'] ?? ''), true);
    return is_array($decoded) ? $decoded : [];
}

/** A trash row's title, search title, and description, as restoring reads them. */
function tg_values(array $row): array
{
    $frontMatter = tg_front_matter($row);
    return [(string)$row['title'], (string)($frontMatter['seo_title'] ?? ''), (string)($frontMatter['description'] ?? '')];
}

/** Whether the migrations ledger records $migration. */
function tg_recorded(string $site, string $migration = TG_MIGRATION): bool
{
    $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'migrations` WHERE migration = ?');
    $statement->execute([$migration]);
    return (int)$statement->fetchColumn() === 1;
}

/** The owner-run helper with memory_limit=128M: exit code, output, seconds, and peak memory. */
function tg_helper(string $site): array
{
    $root = bts_site($site)['root'];
    $peakFile = sys_get_temp_dir() . '/bms-tg-peak-' . bin2hex(random_bytes(4));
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

/** Puts a source over the site, as an upgrade does, ending at $last, and starts a new server. */
function tg_upgrade(string $site, string $source, string $last): void
{
    $root = bts_site($site)['root'];
    $migrations = static fn(string $tree): array => array_merge(glob($tree . '/_bonumark_stream/migrations/*.php') ?: [], glob($tree . '/_bonumark_stream/migrations/php/*.php') ?: []);
    // An upgrade removes the migration files the new source does not hold.
    foreach ($migrations($root) as $file) {
        if (!is_file($source . substr($file, strlen($root)))) {
            unlink($file);
        }
    }
    bts_copy_tree($source, $root);
    foreach ($migrations($root) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr($last, 0, 4)) > 0) {
            unlink($later);
        }
    }
    // The site's server may still hold the old source compiled in OPcache,
    // which checks a file for changes every two seconds; an upgrade resets
    // it, and here a new server starts.
    bts_site_restart($site);
}

/** A page's meta description, og:title, and <title>. */
function tg_head(string $html): array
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

$site = bts_site_start(['source' => $v087, 'timezone' => 'America/Phoenix', 'config' => ['site_name' => TG_SITE_NAME]]);
$trashIds = [];
$postIds = [];
$slugs = [];

bts_section('Posts and Pages saved and moved to Trash by the source before the change (ec0e796)', static function () use ($site, $streamCases, $pageCases, $ordinary, &$trashIds, &$postIds, &$slugs): void {
    $pending = bts_run($site, 'bts_out(bms_pending_migration_names($pdo));');
    bts_check($pending === [], 'The site starts complete through 0035, with nothing pending (' . tg_show($pending) . ')');
    $started = microtime(true);
    $saved = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $saved = ['stream' => [], 'pages' => []];
        // The composer's save, with its fields as quick-post.php sets them,
        // and Move to Trash, as admin/delete.php calls it.
        $stream = static function (string $slug, array $case, string $createdAt) use ($owner): array {
            $status = (string)($case['status'] ?? 'published');
            $media = (string)($case['media'] ?? '');
            $scheduledAt = $status === 'scheduled' ? gmdate('Y-m-d H:i:s', time() + 30 * 86400) : '';
            $fields = ['title' => (string)($case['title'] ?? ''), 'slug' => $slug, 'status' => $status, 'content_type' => 'stream', 'date' => substr($createdAt, 0, 10),
                'description' => (string)($case['description'] ?? ''), 'category' => 'Stream', 'tags' => [], 'featured_media' => $media, 'media_gallery' => $media !== '' ? [$media] : [],
                'stream_created_at' => $createdAt, 'scheduled_at' => $scheduledAt, 'seo_title' => (string)($case['seo_title'] ?? ''), 'robots' => ''];
            $body = (string)$case['body'];
            $fields = bms_stream_prepare_metadata_fields($fields, $body);
            $page = bms_parse_markdown_string(bms_build_markdown_document($fields, $body));
            $slug = (string)$page['slug'];
            $filename = $slug . '.md';
            $section = $status === 'scheduled' ? 'scheduled' : ($status === 'draft' ? 'drafts' : 'published');
            if ($status === 'scheduled') {
                bms_schedule_post_page($page, 'scheduled', $filename, $owner, $scheduledAt);
            } else {
                bms_sync_stream_metadata($page, $section, $filename, $owner);
            }
            if (isset($case['quick_edit'])) {
                // Quick edit changes the text and leaves the title and
                // descriptions as they were.
                bms_update_stream_post_body(bms_find_database_content_by_markdown_path($section, $filename), (string)$case['quick_edit']);
            }
            $id = (int)(bms_find_post_by_slug_status($slug, $status, 'stream')['id'] ?? 0);
            bms_delete_content_file($status === 'draft' ? 'draft' : $status, $filename);
            return ['slug' => $slug, 'post' => $id];
        };
        foreach ($arguments['stream'] as $key => $case) {
            $saved['stream'][$key] = $stream(array_key_exists('slug', $case) ? (string)$case['slug'] : $key, $case, $arguments['created']);
        }
        // New Page's save.
        foreach ($arguments['pages'] as $slug => $case) {
            $fields = ['title' => (string)$case['title'], 'slug' => $slug, 'status' => 'published', 'date' => '2026-11-20', 'content_type' => 'page',
                'description' => (string)($case['description'] ?? ''), 'category' => 'Page', 'tags' => '', 'seo_title' => '', 'robots' => ''];
            $fields = bms_page_prepare_metadata_fields($fields, (string)$case['body']);
            $page = bms_parse_markdown_string(str_replace(["\r\n", "\r"], "\n", bms_build_markdown_document($fields, (string)$case['body'])));
            $saved['pages'][$slug] = ['slug' => (string)$page['slug'], 'post' => bms_insert_new_page($page, 'pages/published', $page['slug'] . '.md', $owner)];
        }
        for ($i = 1; $i <= (int)$arguments['ordinary']; $i++) {
            $case = $i % 10 === 5 ? ['body' => 'Post ' . $i . ' <ul><li>item</li></ul> end.'] : ['body' => 'Post number ' . $i . ' says hello to the archive.'];
            $saved['stream']['tg-post-' . $i] = $stream('tg-post-' . $i, $case, date('Y-m-d H:i:s', strtotime($arguments['created']) - $i * 60));
        }
        bts_out($saved);
        PHP, ['stream' => $streamCases, 'pages' => $pageCases, 'ordinary' => $ordinary, 'created' => TG_CREATED]);
    foreach (['stream', 'pages'] as $kind) {
        foreach ((array)($saved[$kind] ?? []) as $key => $post) {
            $slugs[$key] = (string)$post['slug'];
            $postIds[$key] = (int)$post['post'];
        }
    }

    // Admin → Pages → Move to Trash, with that source's own page.
    $owner = bts_login($site);
    $pages = (string)bts_request($site, '/admin/pages.php', $owner)['body'];
    foreach (array_keys($pageCases) as $slug) {
        $trashed = bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => bts_token($pages), 'type' => 'published', 'file' => $slug . '.md']);
        bts_check($trashed['status'] === 302 && bts_row($site, 'posts', 'slug = ?', [$slug]) === [], 'Admin moves the Page ' . tg_show($slug) . ' to Trash');
    }
    fwrite(STDOUT, 'Saved and moved to Trash ' . count($streamCases) . ' Stream Posts, ' . count($pageCases) . ' Pages, and ' . number_format($ordinary) . ' ordinary posts in ' . number_format(microtime(true) - $started, 1) . " s\n");

    $rows = bts_pdo()->query('SELECT * FROM `' . bts_site($site)['prefix'] . 'trash` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $key = array_search((string)$row['slug'], $slugs, true);
        if ($key !== false) {
            $trashIds[$key] = (int)$row['id'];
        }
    }
    bts_check(count($trashIds) === count($streamCases) + count($pageCases) + $ordinary && count($rows) === count($trashIds), 'Trash holds a copy of every post and Page (' . count($rows) . ' copies)');

    $trash = tg_snapshot($site)['trash'];
    foreach ($streamCases as $key => $case) {
        $stored = tg_values($trash[$trashIds[$key]] ?? ['title' => null]);
        bts_check($stored === $case['before'], 'Before: the copy in Trash of a Stream Post with ' . $case['what'] . ' holds the title, search title, and description ' . tg_show($case['before']) . ($stored === $case['before'] ? '' : ' (got ' . tg_show($stored) . ')'));
    }
    foreach ($pageCases as $slug => $case) {
        $stored = tg_values($trash[$trashIds[$slug]] ?? ['title' => null])[2];
        bts_check($stored === $case['before'], 'Before: the copy in Trash of a Page with ' . $case['what'] . ' holds the description ' . tg_show($case['before']) . ($stored === $case['before'] ? '' : ' (got ' . tg_show($stored) . ')'));
    }
    bts_check($slugs['tg-slug'] !== 'tg-slug' && $slugs['tg-slug'] !== '', 'Before: the save made the slug ' . tg_show($slugs['tg-slug']) . ' from the text "We <3 slugs"');
});

bts_section('The upgrade to 0ea797c runs migration 0036, which leaves the copies in Trash as they were', static function () use ($site, $base, $postIds): void {
    tg_upgrade($site, $base, '0036_posts_generated_text');
    $pending = bts_run($site, 'bts_out(bms_pending_migration_names($pdo));');
    bts_check($pending === ['0036_posts_generated_text'], '0036 is the only pending migration (' . tg_show($pending) . ')');
    $before = tg_snapshot($site);
    $helper = tg_helper($site);
    $after = tg_snapshot($site);
    bts_check($helper['code'] === 0 && tg_recorded($site, '0036_posts_generated_text'), 'The helper runs 0036' . ($helper['code'] === 0 ? '' : ': ' . $helper['output']));
    bts_check($before['trash'] === $after['trash'], '0036 changes no copy in Trash (' . count(tg_trash_changes($before, $after)) . ' changed)');
    $post = bts_row($site, 'posts', 'id = ?', [$postIds['tg-heart']]);
    bts_check((string)($post['status'] ?? '') === 'trash' && (string)($post['title'] ?? '') === 'I <3 this' && (string)($post['description'] ?? '') === 'I <3 this',
        '0036 makes again the posts table\'s values of a Stream Post in Trash: title and description ' . tg_show([$post['title'] ?? null, $post['description'] ?? null]));
});

$expectedTrash = [];

bts_section('The upgrade to this source runs migration 0037', static function () use ($site, $source, $streamCases, $pageCases, $ordinary, $trashIds, $slugs, &$expectedTrash): void {
    // The source under test ends at 0037.
    tg_upgrade($site, $source, TG_MIGRATION);
    // 0ea797c filled each post's place in the Stream order inside migration
    // 0033; here that is 0033's PHP step, which finds every place filled.
    $pending = bts_run($site, 'bts_out(bms_pending_migration_names($pdo));');
    bts_check($pending === ['0033_posts_stream_order_fill', TG_MIGRATION], '0037 is pending after an upgrade from 0ea797c, with the PHP step of 0033 (' . tg_show($pending) . ')');

    $before = tg_snapshot($site);
    $helper = tg_helper($site);
    $after = tg_snapshot($site);
    fwrite(STDOUT, 'The helper ran 0037 over ' . number_format(count($before['trash'])) . ' copies in Trash in ' . number_format($helper['seconds'], 2) . ' s, peak memory ' . number_format($helper['peak'] / 1048576, 1) . " MB (memory_limit=128M)\n");
    bts_check($helper['code'] === 0 && str_contains($helper['output'], TG_MIGRATION), 'The owner-run helper runs 0037 with memory_limit=128M' . ($helper['code'] === 0 ? '' : ': ' . $helper['output']));
    bts_check(tg_recorded($site), 'The ledger records 0037');

    // What must change, copy by copy: [title, search title, description].
    $expected = [];
    foreach ($streamCases as $key => $case) {
        foreach (['title', 'seo_title', 'description'] as $index => $field) {
            if ($case['after'][$index] !== null) {
                $expected[$trashIds[$key]][$field] = $case['after'][$index];
            }
        }
    }
    foreach ($pageCases as $slug => $case) {
        if ($case['after'] !== null) {
            $expected[$trashIds[$slug]]['description'] = $case['after'];
        }
    }
    for ($i = 5; $i <= $ordinary; $i += 10) {
        $text = 'Post ' . $i . ' item end';
        $expected[$trashIds['tg-post-' . $i]] = ['title' => $text, 'seo_title' => $text, 'description' => $text . '.'];
    }
    $expectedTrash = $expected;

    $changes = tg_trash_changes($before, $after);
    $counts = ['title' => 0, 'seo_title' => 0, 'description' => 0];
    $wrong = [];
    foreach ($before['trash'] as $id => $row) {
        $want = $expected[$id] ?? [];
        $new = $after['trash'][$id] ?? [];
        $oldFront = tg_front_matter($row);
        $newFront = tg_front_matter($new);
        $others = array_values(array_diff(array_keys($changes[$id] ?? []), ['title', 'content_front_matter', 'content_hash']));
        if ($others !== []) {
            $wrong[] = $row['slug'] . ': changed ' . tg_show($others);
        }
        $title = $want['title'] ?? $row['title'];
        if ((string)($new['title'] ?? '') !== (string)$title) {
            $wrong[] = $row['slug'] . ': title is ' . tg_show($new['title'] ?? null) . ', not ' . tg_show($title);
        }
        if ((string)($new['title'] ?? '') !== (string)$row['title']) {
            $counts['title']++;
        }
        foreach (['seo_title', 'description'] as $field) {
            $value = $want[$field] ?? ($oldFront[$field] ?? null);
            if (($newFront[$field] ?? null) !== $value) {
                $wrong[] = $row['slug'] . ': ' . $field . ' is ' . tg_show($newFront[$field] ?? null) . ', not ' . tg_show($value);
            }
            if (($newFront[$field] ?? null) !== ($oldFront[$field] ?? null)) {
                $counts[$field]++;
            }
        }
        // The front matter holds the title too, and only the three values
        // change in it.
        $front = $oldFront;
        foreach (['title', 'description', 'seo_title'] as $field) {
            if (array_key_exists($field, $want) && array_key_exists($field, $front)) {
                $front[$field] = $want[$field];
            }
        }
        if ($newFront !== $front) {
            $wrong[] = $row['slug'] . ': front matter ' . tg_show($newFront) . ', not ' . tg_show($front);
        }
        if (isset($changes[$id]['content_front_matter']) && $new['content_hash'] !== hash('sha256', (string)$new['content_body'] . "\n" . (string)$new['content_front_matter'])) {
            $wrong[] = $row['slug'] . ': the content hash does not follow the front matter';
        }
        if (!isset($changes[$id]['content_front_matter']) && isset($changes[$id]['content_hash'])) {
            $wrong[] = $row['slug'] . ': the content hash changed with the front matter unchanged';
        }
    }
    bts_check($wrong === [], 'Exactly the expected values change in the copies in Trash, in the title column and the front matter, and nothing else in them' . ($wrong === [] ? '' : ': ' . implode('; ', array_slice($wrong, 0, 8)) . (count($wrong) > 8 ? '; and ' . (count($wrong) - 8) . ' more' : '')));
    bts_check(count($changes) === count($expected), 'The changed copies are the ' . count($expected) . ' expected (' . count($changes) . ' changed)');
    $expectedCounts = ['title' => 0, 'seo_title' => 0, 'description' => 0];
    foreach ($expected as $fields) {
        foreach (array_keys($fields) as $field) {
            $expectedCounts[$field]++;
        }
    }
    fwrite(STDOUT, 'Changed: ' . $counts['title'] . ' titles, ' . $counts['seo_title'] . ' search titles, and ' . $counts['description'] . ' descriptions, in ' . count($changes) . ' of ' . number_format(count($before['trash'])) . " copies in Trash\n");
    bts_check($counts === $expectedCounts, 'The values that changed are as many as expected: ' . tg_show($expectedCounts) . ($counts === $expectedCounts ? '' : ' (got ' . tg_show($counts) . ')'));
    bts_check($before['tables'] === $after['tables'] && $before['trash_definition'] === $after['trash_definition'], 'No other table, the posts table among them, and not the trash table\'s definition, changes');
    $slugsAfter = array_map(static fn(array $row): string => (string)$row['slug'], $after['trash']);
    bts_check($slugsAfter === array_map(static fn(array $row): string => (string)$row['slug'], $before['trash']) && $slugsAfter[$trashIds['tg-slug']] === $slugs['tg-slug'],
        'Every slug stays, among them ' . tg_show($slugs['tg-slug']) . ', which the save made from "We <3 slugs"');

    foreach ($streamCases as $key => $case) {
        $stored = tg_values($after['trash'][$trashIds[$key]]);
        $want = array_map(static fn(?string $after, string $before): string => $after ?? $before, $case['after'], $case['before']);
        bts_check($stored === $want, 'After: the copy in Trash of a Stream Post with ' . $case['what'] . ' holds ' . tg_show($want) . ($stored === $want ? '' : ' (got ' . tg_show($stored) . ')'));
    }
    foreach ($pageCases as $slug => $case) {
        $want = $case['after'] ?? $case['before'];
        $stored = tg_values($after['trash'][$trashIds[$slug]])[2];
        bts_check($stored === $want, 'After: the copy in Trash of a Page with ' . $case['what'] . ' holds the description ' . tg_show($want) . ($stored === $want ? '' : ' (got ' . tg_show($stored) . ')'));
    }
});

bts_section('Running it again changes nothing', static function () use ($site): void {
    $before = tg_snapshot($site);
    $counts = bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/generated-text-trash-migration.php"; bts_out(bms_generated_text_migrate_trash($pdo, $prefix));');
    $after = tg_snapshot($site);
    bts_check($counts === ['title' => 0, 'seo_title' => 0, 'description' => 0] && $before === $after, 'Its step, run again, changes nothing (' . tg_show($counts) . ')');

    bts_pdo()->prepare('DELETE FROM `' . bts_site($site)['prefix'] . 'migrations` WHERE migration = ?')->execute([TG_MIGRATION]);
    $helper = tg_helper($site);
    $again = tg_snapshot($site);
    bts_check($helper['code'] === 0 && str_contains($helper['output'], TG_MIGRATION) && tg_recorded($site), 'The helper runs 0037 again when the ledger lacks it');
    bts_check($again === $after, 'and it changes nothing (' . count(tg_trash_changes($after, $again)) . ' copies changed)');
});

bts_section('Restoring from Trash brings the new values back', static function () use ($site, $streamCases, $pageCases, $trashIds, $postIds, $slugs): void {
    $owner = bts_login($site);
    $visitor = [];
    $token = bts_token((string)bts_request($site, '/admin/content.php?status=trash', $owner)['body']);
    foreach (['tg-heart', 'tg-media-html', 'tg-owner', 'tg-owner-partial', 'tg-draft', 'tg-slug'] as $key) {
        $case = $streamCases[$key];
        $restored = bts_request($site, '/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)$trashIds[$key]]);
        $row = bts_row($site, 'posts', 'id = ?', [$postIds[$key]]);
        $status = (string)($case['status'] ?? 'published');
        $stored = [(string)($row['title'] ?? ''), (string)(tg_front_matter($row)['seo_title'] ?? ''), (string)($row['description'] ?? '')];
        $want = array_map(static fn(?string $after, string $before): string => $after ?? $before, $case['after'], $case['before']);
        bts_check($restored['status'] === 302 && (string)($row['status'] ?? '') === $status && (string)($row['slug'] ?? '') === $slugs[$key] && $stored === $want,
            'Admin restores the Stream Post with ' . $case['what'] . ' from Trash as ' . $status . ', with the slug ' . tg_show($slugs[$key]) . ' and the title, search title, and description ' . tg_show($want) . ($stored === $want ? '' : ' (got ' . tg_show($stored) . ', status ' . tg_show($row['status'] ?? null) . ')'));
        if ($status !== 'published') {
            continue;
        }
        // The public page shows a description written with a tag as text.
        $description = $key === 'tg-owner' ? 'Owner description' : $want[2];
        $head = tg_head((string)bts_request($site, '/stream/' . $slugs[$key] . '/', $visitor)['body']);
        bts_check($head['description'] === $description && $head['og:title'] === $want[1] && str_contains((string)$head['title'], $want[1]),
            'Its public page shows the search title and description in its <title>, og:title, and meta description (' . tg_show($head) . ')');
    }

    $token = bts_token((string)bts_request($site, '/admin/pages.php?status=trash', $owner)['body']);
    foreach (['tg-page-code', 'tg-page-tagstart', 'tg-page-owner'] as $slug) {
        $case = $pageCases[$slug];
        $want = $case['after'] ?? $case['before'];
        $restored = bts_request($site, '/admin/page-restore.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)$trashIds[$slug]]);
        $row = bts_row($site, 'posts', 'slug = ?', [$slug]);
        bts_check($restored['status'] === 302 && (string)($row['status'] ?? '') === 'published' && (string)($row['description'] ?? '') === $want,
            'Admin restores the Page with ' . $case['what'] . ' from Trash with the description ' . tg_show($want) . ((string)($row['description'] ?? '') === $want ? '' : ' (got ' . tg_show($row['description'] ?? null) . ')'));
        $head = tg_head((string)bts_request($site, '/pages/' . $slug . '/', $visitor)['body']);
        bts_check($head['description'] === $want, 'Its public page shows the description ' . tg_show($want) . ' (' . tg_show($head['description']) . ')');
    }
});

bts_section('A copy that changes while the step runs keeps the change', static function () use ($site, $trashIds): void {
    $result = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/generated-text-trash-migration.php';
        final class TgSavingPdo extends PDO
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
        $id = (int)$arguments['id'];
        $body = "\nIntro <ul><li>a</li></ul> tail\n";
        $write = static function (array $front) use ($id, $body): void {
            $json = json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            bms_db()->prepare('UPDATE ' . bms_table('trash') . ' SET title = ?, content_body = ?, content_front_matter = ?, content_hash = ? WHERE id = ?')->execute([$front['title'], $body, $json, hash('sha256', $body . "\n" . $json), $id]);
        };
        $write(['title' => 'Intro', 'seo_title' => 'Intro', 'description' => 'Intro']);
        $config = bms_db_config();
        $saving = new TgSavingPdo(bms_db_dsn($config), (string)$config['user'], (string)$config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        // As the step is about to write the copy it read.
        $saving->beforeUpdate = static fn() => $write(['title' => 'Another title', 'seo_title' => 'Intro', 'description' => 'Intro']);
        $counts = bms_generated_text_migrate_trash($saving, $prefix);
        $statement = $pdo->prepare('SELECT title, content_body, content_front_matter, content_hash FROM `' . $prefix . 'trash` WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $front = json_decode($row['content_front_matter'], true);
        bts_out(['ran' => $saving->beforeUpdate === null, 'counts' => $counts, 'title' => $row['title'], 'front' => $front, 'hash' => $row['content_hash'] === hash('sha256', $row['content_body'] . "\n" . $row['content_front_matter'])]);
        PHP, ['id' => $trashIds['tg-list']]);
    bts_check($result === ['ran' => true, 'counts' => ['title' => 0, 'seo_title' => 1, 'description' => 1], 'title' => 'Another title', 'front' => ['title' => 'Another title', 'seo_title' => 'Intro a tail', 'description' => 'Intro a tail'], 'hash' => true],
        'The copy keeps the title it got after the step read it, and its search title and description are made again (' . tg_show($result) . ')');
});

bts_site_stop($site);
bts_finish('Migration 0037 upgrade test');
