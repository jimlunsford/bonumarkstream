<?php
/**
 * The analytics collector records only what the site shows, and limits each
 * network: HTTP regression test (Work 66C).
 *
 * With analytics on, a view of a published Stream post or Page is recorded
 * under the item's own address, however the path spells it. A post or Page
 * that does not exist, or is not published, is not recorded, and a page of
 * the Stream archive only up to the last page. One network adds at most 60
 * page views in ten minutes; a view from another network is still counted.
 *
 * BMS_ANALYTICS_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_ANALYTICS_TEST_SOURCE') ?: dirname(__DIR__);
$site = bts_site_start(['source' => $source, 'config' => ['analytics_enabled' => '1']]);
bts_run($site, <<<'PHP'
    $ownerId = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    bms_upsert_database_content(['slug' => 'counted-post', 'title' => 'Counted post', 'description' => '', 'body' => 'A published post.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 12:00:00'], 'published', 'counted-post.md', $ownerId);
    bms_upsert_database_content(['slug' => 'draft-post', 'title' => 'Draft post', 'description' => '', 'body' => 'A draft.', 'date' => '2026-01-02', 'stream_created_at' => '2026-01-02 12:00:00'], 'drafts', 'draft-post.md', $ownerId);
    bms_upsert_database_content(['slug' => 'counted-page', 'title' => 'Counted page', 'description' => '', 'body' => 'A published Page.', 'date' => '2026-01-03'], 'pages/published', 'counted-page.md', $ownerId);
    bms_upsert_database_content(['slug' => 'draft-page', 'title' => 'Draft page', 'description' => '', 'body' => 'A draft Page.', 'date' => '2026-01-04'], 'pages/drafts', 'draft-page.md', $ownerId);
    PHP);

const AC_BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

/** Send the collector one page view of $path, as the page's script does, from $address. */
function ac_view(string $site, string $path, string $address = '127.0.0.1'): int
{
    $jar = [];
    $response = bts_request($site, '/analytics.php', $jar, null, [
        'method' => 'POST', 'bind' => $address, 'user_agent' => AC_BROWSER,
        'headers' => ['Content-Type: application/json', 'Origin: ' . bts_site($site)['origin']],
        'body' => json_encode(['path' => $path, 'referrer' => '', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '']),
    ]);
    return $response['status'];
}

/** The recorded page views, by page path, content type and slug. */
function ac_rows(string $site): array
{
    $pdo = bts_pdo();
    $rows = [];
    foreach ($pdo->query('SELECT page_path, content_type, content_slug, SUM(page_views) AS views FROM `' . bts_site($site)['prefix'] . 'analytics_daily` GROUP BY page_path, content_type, content_slug ORDER BY page_path') as $row) {
        $rows[$row['page_path']] = $row['content_type'] . ' ' . $row['content_slug'] . ' x' . $row['views'];
    }
    return $rows;
}

bts_section('Only what the site shows is recorded', static function () use ($site): void {
    $views = ['/', '/stream/', '/stream/page/1/', '/stream/counted-post/', '/stream/Counted-Post', '/pages/counted-page/',
        '/stream/no-such-post/', '/stream/draft-post/', '/pages/no-such-page/', '/pages/draft-page/', '/stream/page/2/', '/stream/page/999999/'];
    foreach ($views as $path) {
        bts_check(ac_view($site, $path) === 204, 'The collector answers a view of ' . $path . ' with 204');
    }
    bts_check_same(ac_rows($site), [
        '/' => 'home  x1',
        '/pages/counted-page/' => 'page counted-page x1',
        '/stream/' => 'stream_index  x1',
        '/stream/counted-post/' => 'stream counted-post x2',
        '/stream/page/1/' => 'stream_index  x1',
    ], 'Views of Home, the Stream, its first page, a published post and a published Page are recorded, the post under its own address; views of a missing or draft post or Page, and of archive pages past the last, are not');
});

bts_section('One network adds at most 60 page views in ten minutes', static function () use ($site): void {
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'analytics_daily`');
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . "throttle_hits` WHERE bucket = 'analytics'");
    for ($i = 0; $i < 65; $i++) {
        ac_view($site, '/stream/counted-post/', '127.0.0.3');
    }
    bts_check_same(ac_rows($site), ['/stream/counted-post/' => 'stream counted-post x60'], 'Sixty-five views from one network record 60');
    ac_view($site, '/stream/counted-post/', '127.0.0.4');
    bts_check_same(ac_rows($site), ['/stream/counted-post/' => 'stream counted-post x61'], 'A view from another network is still recorded');
    $hits = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "throttle_hits` WHERE bucket = 'analytics'")->fetchColumn();
    bts_check($hits === 61, 'The rate-limit table keeps one hit for each recorded view, and none for a view it refused (' . $hits . ')');
});

bts_finish('Analytics collector test');
