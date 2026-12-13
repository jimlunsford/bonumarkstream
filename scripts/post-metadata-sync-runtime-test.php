<?php
/**
 * Writing a Stream Post's or a Page's row from its parsed document
 * (bms_sync_stream_metadata(), bms_sync_page_metadata()), against a
 * disposable install (scripts/fixtures/disposable-site.php).
 *
 * Every install since migration 0001 has the posts content columns, and both
 * functions then write through bms_upsert_database_content(). Without them,
 * each wrote only the row's metadata, in its own way. Before Work 65G two
 * copies did that; Work 65G made them one. This test takes the content
 * column away, so the metadata-only write runs, and checks each row and its
 * terms are exactly what they were at Work 65F's merge (bf5ea7a). The
 * ordinary write is checked by the tests of each place that saves content.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start(['config' => ['site_name' => 'Metadata Sync Fixture', 'site_tagline' => 'Metadata sync']]);
$root = bts_site($site)['root'];
$prefix = bts_site($site)['prefix'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();

$document = static fn(string $slug, string $title, string $status, string $type, string $extra = ''): array => bms_parse_markdown_string(
    "---\ntitle: {$title}\nslug: {$slug}\nstatus: {$status}\ncontent_type: {$type}\ndate: 2026-01-14\ndescription: About {$title}\n{$extra}---\nThe body of {$title}.\n"
);
/** The row and terms a slug and type have, without ids and clock times. */
$row = static function (string $slug, string $type) use ($pdo, $prefix): array {
    $query = $pdo->prepare("SELECT * FROM `{$prefix}posts` WHERE slug = ? AND post_type = ? ORDER BY id");
    $query->execute([$slug, $type]);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $found) {
        $terms = $pdo->prepare("SELECT t.term_type, t.name, pt.is_primary FROM `{$prefix}post_terms` pt INNER JOIN `{$prefix}terms` t ON t.id = pt.term_id WHERE pt.post_id = ? ORDER BY t.term_type, t.name");
        $terms->execute([$found['id']]);
        $rows[] = [
            'author_id' => $found['author_id'] === null ? null : (int)$found['author_id'],
            'title' => $found['title'], 'slug' => $found['slug'], 'status' => $found['status'], 'post_type' => $found['post_type'],
            'description' => $found['description'], 'category' => $found['category'], 'category_slug' => $found['category_slug'],
            'markdown_path' => $found['markdown_path'], 'html_path' => $found['html_path'], 'date_published' => $found['date_published'],
            'content_hash' => $found['content_hash'] !== null && $found['content_hash'] !== '' ? 'set' : 'empty',
            'published_at' => $found['published_at'] !== null ? 'set' : null,
            'terms' => array_map(static fn(array $term): string => $term['term_type'] . ':' . $term['name'] . ($term['is_primary'] ? ' (primary)' : ''), $terms->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }
    return $rows;
};

$pdo->exec("ALTER TABLE `{$prefix}posts` RENAME COLUMN content_body TO sync_test_unavailable_column");
try {
    bts_check(!bms_database_content_columns_ready(), 'Without the content column, the metadata-only write runs');
    // A Stream Post: a draft, saved again under a new title, then published; a scheduled post.
    bms_sync_stream_metadata($document('sync-stream', 'Stream draft', 'draft', 'stream', "category: Notes\ntags:\n  - alpha\n  - beta\n"), 'drafts', 'sync-stream.md', 1);
    bms_sync_stream_metadata($document('sync-stream', 'Stream draft again', 'draft', 'stream', "category: Notes\ntags:\n  - beta\n"), 'drafts', 'sync-stream.md');
    bms_sync_stream_metadata($document('sync-stream', 'Stream published', 'published', 'stream'), 'published', 'sync-stream.md', 1);
    bms_sync_stream_metadata($document('sync-scheduled', 'Stream scheduled', 'scheduled', 'stream'), 'scheduled', 'sync-scheduled.md', 1);
    // A Page: a draft, saved again under a new slug at the same file, then published.
    bms_sync_page_metadata($document('sync-page', 'Page draft', 'draft', 'page', "tags:\n  - ignored\n"), 'pages/drafts', 'sync-page.md', 1);
    bms_sync_page_metadata($document('sync-page-renamed', 'Page draft renamed', 'draft', 'page'), 'pages/drafts', 'sync-page.md');
    bms_sync_page_metadata($document('sync-page-renamed', 'Page published', 'published', 'page'), 'pages/published', 'sync-page.md', 1);
    $legacy = [
        'stream' => $row('sync-stream', 'stream'),
        'scheduled' => $row('sync-scheduled', 'stream'),
        'page' => $row('sync-page', 'page'),
        'page renamed' => $row('sync-page-renamed', 'page'),
    ];
} finally {
    $pdo->exec("ALTER TABLE `{$prefix}posts` RENAME COLUMN sync_test_unavailable_column TO content_body");
}
$expected = [
    'stream' => [
        ['author_id' => 1, 'title' => 'Stream draft again', 'slug' => 'sync-stream', 'status' => 'draft', 'post_type' => 'stream', 'description' => 'About Stream draft again', 'category' => 'Notes', 'category_slug' => 'notes', 'markdown_path' => 'content/drafts/sync-stream.md', 'html_path' => null, 'date_published' => '2026-01-14', 'content_hash' => 'set', 'published_at' => null, 'terms' => ['category:Notes (primary)', 'tag:beta']],
        ['author_id' => 1, 'title' => 'Stream published', 'slug' => 'sync-stream', 'status' => 'published', 'post_type' => 'stream', 'description' => 'About Stream published', 'category' => 'Stream', 'category_slug' => 'stream', 'markdown_path' => 'content/published/sync-stream.md', 'html_path' => 'stream/sync-stream/index.html', 'date_published' => '2026-01-14', 'content_hash' => 'set', 'published_at' => 'set', 'terms' => ['category:Stream (primary)']],
    ],
    'scheduled' => [
        ['author_id' => 1, 'title' => 'Stream scheduled', 'slug' => 'sync-scheduled', 'status' => 'draft', 'post_type' => 'stream', 'description' => 'About Stream scheduled', 'category' => 'Stream', 'category_slug' => 'stream', 'markdown_path' => 'content/scheduled/sync-scheduled.md', 'html_path' => null, 'date_published' => '2026-01-14', 'content_hash' => 'set', 'published_at' => null, 'terms' => ['category:Stream (primary)']],
    ],
    'page' => [],
    'page renamed' => [
        ['author_id' => 1, 'title' => 'Page draft renamed', 'slug' => 'sync-page-renamed', 'status' => 'draft', 'post_type' => 'page', 'description' => 'About Page draft renamed', 'category' => 'Page', 'category_slug' => 'page', 'markdown_path' => 'content/pages/drafts/sync-page.md', 'html_path' => null, 'date_published' => '2026-01-14', 'content_hash' => 'set', 'published_at' => null, 'terms' => ['category:Page (primary)']],
        ['author_id' => 1, 'title' => 'Page published', 'slug' => 'sync-page-renamed', 'status' => 'published', 'post_type' => 'page', 'description' => 'About Page published', 'category' => 'Page', 'category_slug' => 'page', 'markdown_path' => 'content/pages/published/sync-page.md', 'html_path' => 'pages/sync-page-renamed/index.html', 'date_published' => '2026-01-14', 'content_hash' => 'set', 'published_at' => 'set', 'terms' => ['category:Page (primary)']],
    ],
];
foreach ($expected as $label => $rows) {
    bts_check_same($legacy[$label], $rows, 'The metadata-only write of the ' . $label . ' rows');
}

bts_finish('Post metadata sync');
