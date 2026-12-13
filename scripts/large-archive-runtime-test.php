<?php
/**
 * Large archive: HTTP regression test (Work 52).
 *
 * Each public page, feed, the sitemap, search, and Admin -> Content must read
 * only what it shows, so its memory does not grow with the archive. A
 * disposable install is served with memory_limit=128M. It is measured once
 * with a small archive and again after published Stream Posts are added up
 * to BMS_LARGE_ARCHIVE_POSTS (15,000 by default). Every route must answer
 * 200 at the large size, and its peak memory may grow by no more than a
 * small allowance. The posts are written by one INSERT ... SELECT over a
 * derived table of digits, which MySQL 8.0 and MariaDB 10.6 both run.
 *
 * Measured routes: Home, archive pages 2 and the last page, the archive,
 * a Stream Post permalink, a Page, both feeds, the sitemap, a search for a
 * word every post contains (pages 1 and 2), each Admin -> Content tab on its
 * first and a later page, the Remote API list and the ActivityPub outbox,
 * and every other page a GET reaches, from Profiles and the account page to
 * each Admin screen, so that any page reading the whole archive shows.
 *
 * The peak memory of each request is recorded by a shutdown hook: a router
 * hook for clean routes and auto_prepend_file for files such as admin/*.php.
 * PHP's built-in server runs OPcache, so compiled code is not counted, and
 * every route is requested once before it is measured. The time is the
 * client's wall time for the request.
 *
 * BMS_LARGE_ARCHIVE_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit, to record its numbers.
 * BMS_LARGE_ARCHIVE_MEMORY_LIMIT overrides 128M for such a measurement, and
 * BMS_LARGE_ARCHIVE_REPORT names a JSON file that receives every
 * measurement. Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS
 * and BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_LARGE_ARCHIVE_TEST_SOURCE') ?: dirname(__DIR__);
$largeCount = max(2000, (int)(getenv('BMS_LARGE_ARCHIVE_POSTS') ?: 15000));
$memoryLimit = (string)getenv('BMS_LARGE_ARCHIVE_MEMORY_LIMIT') ?: '128M';
$reportPath = (string)getenv('BMS_LARGE_ARCHIVE_REPORT');
const LARGE_ARCHIVE_SMALL_COUNT = 1000;
const LARGE_ARCHIVE_PER_PAGE = 20;
// Reading a page of posts costs the same at any archive size. Loading the
// archive cost about 11 KB per post, so 14,000 more posts would add about
// 150 MB; the allowance covers allocator noise only.
const LARGE_ARCHIVE_MEMORY_ALLOWANCE = 4 * 1024 * 1024;

/** Add published Stream Posts numbered [$from, $to) with one statement. */
function large_archive_seed_posts(string $site, int $from, int $to): void
{
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $sequence = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n FROM ' . $digits . ' a CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c CROSS JOIN ' . $digits . ' e CROSS JOIN ' . $digits . ' f) seq';
        $published = "DATE_ADD('2020-01-01 00:00:00', INTERVAL seq.n * 2357 SECOND)";
        $frontMatter = "CONCAT('{\"title\":\"Archived post ', seq.n, '\",\"slug\":\"archived-post-', seq.n, '\",\"status\":\"published\",\"date\":\"', DATE_FORMAT(" . $published . ", '%Y-%m-%d'), '\",\"description\":\"\",\"category\":\"Stream\",\"tags\":[],\"featured_media\":\"\",\"media_gallery\":[],\"stream_created_at\":\"', DATE_FORMAT(" . $published . ", '%Y-%m-%d %H:%i:%s'), '\",\"scheduled_at\":\"\",\"seo_title\":\"\",\"robots\":\"\",\"link_preview_url\":\"\",\"link_preview_title\":\"\",\"link_preview_description\":\"\",\"link_preview_image\":\"\",\"link_preview_site_name\":\"\",\"location_place_id\":\"\",\"location_name\":\"\"}')";
        $sql = 'INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) '
            . "SELECT ?, CONCAT('Archived post ', seq.n), CONCAT('archived-post-', seq.n), 'published', 'stream', '', "
            . "CONCAT('Archived post number ', seq.n, ' keeps a few notes. ', REPEAT('A sentence that fills out an ordinary archived post. ', 30)), "
            . $frontMatter . ", 'database', 'database', 'Stream', 'stream', CONCAT('content/published/archived-post-', seq.n, '.md'), CONCAT('stream/archived-post-', seq.n, '/index.html'), "
            . 'DATE(' . $published . '), NULL, SHA2(CONCAT(\'archived-post-\', seq.n), 256), ' . $published . ', ' . $published . ', ' . $published . ' '
            . 'FROM ' . $sequence . ' WHERE seq.n >= ? AND seq.n < ?';
        $pdo->prepare($sql)->execute([$owner, (int)$arguments['from'], (int)$arguments['to']]);
        // The posts' places in the Stream order, as migration 0033 stores
        // them for an archive that exists when a site upgrades.
        if (function_exists('bms_stream_sort_keys_fill')) {
            bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        }
        bts_out(true);
        PHP, ['from' => $from, 'to' => $to]);
}

/** Drafts, scheduled posts, pinned posts, Trash, Pages, and an API token. */
function large_archive_seed_fixture(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, \'\', ?, ?, ?, ?, ?, NULL, ?, ?, \'x\', ?, ?, ?)');
        for ($i = 0; $i < 40; $i++) {
            $created = gmdate('Y-m-d H:i:s', strtotime('2025-06-01 00:00:00 UTC') + $i * 3600);
            $insert->execute([$owner, 'Draft note ' . $i, 'draft-note-' . $i, 'draft', 'stream', "\nA draft about an ordinary day.\n", json_encode(['stream_created_at' => $created]), 'Stream', 'stream', 'content/drafts/draft-note-' . $i . '.md', substr($created, 0, 10), null, $created, $created, null]);
            $due = gmdate('Y-m-d H:i:s', strtotime('2031-01-01 00:00:00 UTC') + $i * 3600);
            $insert->execute([$owner, 'Scheduled note ' . $i, 'scheduled-note-' . $i, 'scheduled', 'stream', "\nA scheduled ordinary note.\n", json_encode(['scheduled_at' => $due]), 'Stream', 'stream', 'content/scheduled/scheduled-note-' . $i . '.md', substr($due, 0, 10), $due, $created, $created, null]);
        }
        foreach (['measured-page' => 'Measured page', 'about' => 'About', 'contact' => 'Contact'] as $slug => $title) {
            $insert->execute([$owner, $title, $slug, 'published', 'page', "\nThe Page that is measured.\n", '{}', 'Page', 'page', 'content/pages/published/' . $slug . '.md', '2025-01-05', null, '2025-01-05 00:00:00', '2025-01-05 00:00:00', '2025-01-05 00:00:00']);
        }
        $trash = $pdo->prepare('INSERT INTO `' . $prefix . "trash` (title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at) VALUES (?, ?, 'draft', ?, ?, ?, 'stream', ?, '{}', 'database', 'x', ?, ?, ?)");
        for ($i = 0; $i < 40; $i++) {
            $trash->execute(['Trashed note ' . $i, 'trashed-note-' . $i, 'trashed-note-' . $i . '.md', 'trashed-note-' . $i . '.md', 'content/trash/trashed-note-' . $i . '.md', "\nAn ordinary trashed note.\n", $owner, $owner, gmdate('Y-m-d H:i:s', strtotime('2025-07-01 00:00:00 UTC') + $i * 60)]);
        }
        // Thirty pinned posts, so the Pinned tab has a second page.
        $pdo->exec('UPDATE `' . $prefix . "posts` SET is_pinned = 1, pinned_at = DATE_ADD('2025-08-01 00:00:00', INTERVAL id MINUTE) WHERE post_type = 'stream' AND status = 'published' AND slug LIKE 'archived-post-%' AND MOD(id, 7) = 0 ORDER BY id LIMIT 30");
        $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $setting->execute(['stream_posts_per_page', (string)$arguments['per_page']]);
        $setting->execute(['remote_posting_enabled', '1']);
        $setting->execute(['sitemap_include_profiles', '1']);
        $token = bms_api_create_token('Large archive reader', ['status:read', 'stream:read'], null, $owner);
        if (function_exists('bms_stream_sort_keys_fill')) {
            bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        }
        bts_out(['token' => (string)($token['plain_token'] ?? '')]);
        PHP, ['per_page' => LARGE_ARCHIVE_PER_PAGE]);
}

/**
 * The shutdown hook. Every request carries an X-Bms-Measure-Id header. The
 * built-in server runs a router to its end before it runs a file the router
 * passes through, such as admin/content.php, so a request can log twice:
 * the router's line, and the page's own line, which is final. The page's
 * line can land after the response has reached the client, so the test
 * waits for it.
 */
function large_archive_hook_source(string $log): string
{
    return "<?php\nregister_shutdown_function(static function (): void {\n"
        . "    \$script = (string)(\$_SERVER['SCRIPT_FILENAME'] ?? '');\n"
        . "    file_put_contents(" . var_export($log, true) . ", json_encode(['id' => (string)(\$_SERVER['HTTP_X_BMS_MEASURE_ID'] ?? ''), 'final' => !str_ends_with(\$script, '-router.php'), 'peak' => memory_get_peak_usage()]) . \"\\n\", FILE_APPEND | LOCK_EX);\n"
        . "});\n";
}

/** One request: status, the request's peak memory, and the wall time. */
function large_archive_measure(string $site, string $log, string $path, array &$cookies, array $headers = []): array
{
    $id = bin2hex(random_bytes(8));
    $headers[] = 'X-Bms-Measure-Id: ' . $id;
    $started = microtime(true);
    $response = bts_request($site, $path, $cookies, null, ['headers' => $headers, 'timeout' => 300]);
    $seconds = microtime(true) - $started;
    $peak = 0;
    for ($attempt = 0; $attempt < 100 && $peak === 0; $attempt++) {
        clearstatcache();
        foreach (is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && ($entry['id'] ?? '') === $id && !empty($entry['final'])) {
                $peak = max($peak, (int)($entry['peak'] ?? 0));
            }
        }
        if ($peak === 0) {
            usleep(50000);
        }
    }
    return ['status' => $response['status'], 'peak' => $peak, 'seconds' => $seconds, 'bytes' => strlen($response['body']), 'body' => $response['body']];
}

function large_archive_set_setting(string $site, string $key, string $value): void
{
    bts_run($site, "\$pdo->prepare('INSERT INTO `' . \$prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([\$arguments['key'], \$arguments['value']]);\nbts_out(true);", ['key' => $key, 'value' => $value]);
}

function large_archive_megabytes(int $bytes): string
{
    return number_format($bytes / 1048576, 1) . ' MB';
}

bts_section('Large archive', static function () use ($source, $largeCount, $memoryLimit, $reportPath): void {
    $hook = sys_get_temp_dir() . '/bms-large-archive-hook-' . bin2hex(random_bytes(4)) . '.php';
    $log = $hook . '.log';
    file_put_contents($hook, large_archive_hook_source($log));
    $measurements = [];
    try {
        $site = bts_site_start([
            'source' => $source,
            'request_hook' => $hook,
            'php_ini' => ['memory_limit=' . $memoryLimit, 'auto_prepend_file=' . $hook, 'max_execution_time=300'],
            'config' => ['activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0'],
        ]);
        large_archive_seed_posts($site, 0, LARGE_ARCHIVE_SMALL_COUNT);
        $fixture = large_archive_seed_fixture($site);
        $token = (string)($fixture['token'] ?? '');
        bts_check($token !== '', 'The fixture has a Remote API token for the list endpoint');

        // Admin addresses a post by its id (Work 65F).
        $ids = (array)bts_run($site, "\$stmt = \$pdo->prepare('SELECT slug, id FROM `' . \$prefix . 'posts` WHERE slug IN (?, ?)');\n\$stmt->execute(['archived-post-123', 'measured-page']);\nbts_out(\$stmt->fetchAll(PDO::FETCH_KEY_PAIR));");
        $postId = (int)($ids['archived-post-123'] ?? 0);
        $pageId = (int)($ids['measured-page'] ?? 0);
        bts_check($postId > 0 && $pageId > 0, 'The fixture has the measured post and Page');

        $routes = static function (int $published) use ($postId, $pageId): array {
            $lastPage = (int)ceil(($published - 0) / LARGE_ARCHIVE_PER_PAGE);
            return [
                'home' => '/',
                'archive page 2' => '/stream/page/2/',
                'archive last page' => '/stream/page/' . $lastPage . '/',
                'Load More page 3' => '/index.php?__bonumark_route=stream&stream_page=3',
                'archive' => '/stream/',
                'permalink' => '/stream/archived-post-123/',
                'Page' => '/pages/measured-page/',
                'feed.xml' => '/feed.xml',
                'stream/feed.xml' => '/stream/feed.xml',
                'sitemap.xml' => '/sitemap.xml',
                'search page 1' => '/search.php?q=ordinary',
                'search page 2' => '/search.php?q=ordinary&page=2',
                'robots.txt' => '/robots.txt',
                'Profile' => '/profile/owner/',
                'API list page 2' => '/api/v1/stream/posts?per_page=50&page=2',
                'ActivityPub outbox page 2' => '/activitypub/outbox?page=2',
                'account (signed in)' => '/account.php',
                'Admin Content All' => '/admin/content.php',
                'Admin Content All page 3' => '/admin/content.php?page=3',
                'Admin Content Drafts' => '/admin/content.php?status=draft',
                'Admin Content Drafts page 2' => '/admin/content.php?status=draft&page=2',
                'Admin Content Scheduled' => '/admin/content.php?status=scheduled',
                'Admin Content Scheduled page 2' => '/admin/content.php?status=scheduled&page=2',
                'Admin Content Published' => '/admin/content.php?status=published',
                'Admin Content Published page 2' => '/admin/content.php?status=published&page=2',
                'Admin Content Published oldest' => '/admin/content.php?status=published&sort=date_asc',
                'Admin Content Pinned' => '/admin/content.php?status=pinned',
                'Admin Content Pinned page 2' => '/admin/content.php?status=pinned&page=2',
                'Admin Content Trash' => '/admin/content.php?status=trash',
                'Admin Content Trash page 2' => '/admin/content.php?status=trash&page=2',
                'Admin Content search page 2' => '/admin/content.php?q=ordinary&page=2',
                'Admin dashboard' => '/admin/',
                'Admin Pages' => '/admin/pages.php',
                'Admin Revisions' => '/admin/revisions.php',
                'Admin Comments' => '/admin/comments.php',
                'Admin Navigation' => '/admin/navigation.php',
                // Every other page a GET reaches, to find any that reads the
                // whole archive.
                'comments panel' => '/comments.php?slug=archived-post-123',
                'page.php' => '/page.php?slug=measured-page',
                'sitemap.xsl' => '/sitemap.xsl',
                'manifest' => '/manifest.php',
                'API status' => '/api/v1/status',
                'API single post' => '/api/v1/stream/posts?id=123',
                'ActivityPub actor' => '/activitypub/actor',
                'ActivityPub outbox' => '/activitypub/outbox',
                'WebFinger' => '/.well-known/webfinger?resource=acct:owner@stream.example',
                'Following (signed in)' => '/following/',
                'Admin editor' => '/admin/edit.php?id=' . $postId,
                'Admin preview' => '/admin/preview.php?id=' . $postId,
                'Admin quick edit' => '/admin/quick-edit.php?id=' . $postId,
                'Admin new post' => '/admin/new.php',
                'Admin post revisions' => '/admin/revisions.php?post_id=' . $postId,
                'Admin Page editor' => '/admin/page-edit.php?id=' . $pageId,
                'Admin new Page' => '/admin/page-new.php',
                'Admin Media' => '/admin/media.php',
                'Admin media picker' => '/admin/media-picker.php',
                'Admin Places' => '/admin/places.php',
                'Admin Analytics' => '/admin/analytics.php',
                'Admin Tools' => '/admin/tools.php',
                'Admin System Check' => '/admin/system-check.php',
                'Admin Export' => '/admin/export.php',
                'Admin Import' => '/admin/import.php',
                'Admin Markdown import' => '/admin/import-markdown.php',
                'Admin Upgrade' => '/admin/upgrade.php',
                'Admin Link recovery' => '/admin/link-recovery.php',
                'Admin Editor recovery' => '/admin/editor-recovery.php',
                'Admin Settings' => '/admin/settings-index.php',
                'Admin General settings' => '/admin/settings.php',
                'Admin Reading' => '/admin/settings-reading.php',
                'Admin Writing' => '/admin/settings-writing.php',
                'Admin Appearance' => '/admin/appearance.php',
                'Admin Theme' => '/admin/theme.php',
                'Admin Site Identity' => '/admin/site-identity.php',
                'Admin Accounts' => '/admin/users.php',
                'Admin account editor' => '/admin/user-edit.php?id=1',
                'Admin your account' => '/admin/user.php',
                'Admin Registration' => '/admin/registration.php',
                'Admin Mail' => '/admin/mail.php',
                'Admin Security' => '/admin/security.php',
                'Admin Remote Posting' => '/admin/remote-posting.php',
                'Admin Scheduled Tasks' => '/admin/scheduled-tasks.php',
                'Admin ActivityPub' => '/admin/activitypub.php',
                'Admin Welcome' => '/admin/welcome.php',
                'Admin Help' => '/admin/help.php',
                'Admin Stream composer' => '/admin/stream-composer.php',
            ];
        };

        $measureAll = static function (int $published, string $phase) use ($site, $log, $token, $routes, &$measurements): array {
            $owner = bts_login($site);
            $results = [];
            foreach ($routes($published) as $label => $path) {
                $cookies = str_starts_with($path, '/admin/') || in_array($path, ['/account.php', '/following/'], true) ? $owner : [];
                $headers = str_starts_with($path, '/api/') ? ['Authorization: Bearer ' . $token]
                    : (str_starts_with($path, '/activitypub/') ? ['Accept: application/activity+json'] : (str_starts_with($path, '/.well-known/') ? ['Accept: application/jrd+json'] : []));
                // ActivityPub answers only for an HTTPS site address.
                $federated = str_starts_with($path, '/activitypub/') || str_starts_with($path, '/.well-known/') || $path === '/following/';
                if ($federated) {
                    large_archive_set_setting($site, 'base_url', 'https://stream.example');
                }
                $result = large_archive_measure($site, $log, $path, $cookies, $headers);
                if ($federated) {
                    large_archive_set_setting($site, 'base_url', bts_site($site)['base']);
                }
                unset($result['body']);
                $results[$label] = $result;
                $measurements[$phase][$label] = $result + ['path' => $path];
            }
            return $results;
        };

        // The first request for each file compiles it into OPcache, which the
        // built-in server enables; warm every route before measuring.
        $measureAll(LARGE_ARCHIVE_SMALL_COUNT, 'warm-up');
        $small = $measureAll(LARGE_ARCHIVE_SMALL_COUNT, 'small');
        large_archive_seed_posts($site, LARGE_ARCHIVE_SMALL_COUNT, $largeCount);
        $published = (int)bts_run($site, "bts_out((int)\$pdo->query('SELECT COUNT(*) FROM `' . \$prefix . \"posts` WHERE status = 'published' AND post_type = 'stream'\")->fetchColumn());");
        bts_check($published === $largeCount, 'The archive holds ' . number_format($largeCount) . ' published Stream Posts (' . $published . ')');
        $large = $measureAll($largeCount, 'large');

        fwrite(STDOUT, "\n" . str_pad('Route', 34) . str_pad('Small', 26) . 'Large (' . number_format($largeCount) . " posts, memory_limit=$memoryLimit)\n");
        foreach ($large as $label => $result) {
            $before = $small[$label];
            fwrite(STDOUT, str_pad($label, 34)
                . str_pad($before['status'] . '  ' . large_archive_megabytes($before['peak']) . '  ' . number_format($before['seconds'], 2) . ' s', 26)
                . $result['status'] . '  ' . large_archive_megabytes($result['peak']) . '  ' . number_format($result['seconds'], 2) . ' s  ' . number_format($result['bytes']) . " bytes\n");
        }
        fwrite(STDOUT, "\n");
        foreach ($large as $label => $result) {
            $growth = $result['peak'] - $small[$label]['peak'];
            // Two Admin screens forward to another, which is measured itself.
            $expected = in_array($label, ['Admin new post', 'Admin Appearance'], true) ? 302 : 200;
            bts_check($result['status'] === $expected && $result['peak'] > 0,
                $label . ' answers ' . $expected . ' with ' . number_format($largeCount) . ' posts at memory_limit=' . $memoryLimit . ' (HTTP ' . $result['status'] . ')');
            bts_check($result['status'] === $expected && $growth < LARGE_ARCHIVE_MEMORY_ALLOWANCE,
                $label . ' uses about the same memory with ' . number_format($largeCount) . ' posts as with ' . number_format(LARGE_ARCHIVE_SMALL_COUNT) . ' (' . large_archive_megabytes($small[$label]['peak']) . ' to ' . large_archive_megabytes($result['peak']) . ')');
        }
        bts_site_stop($site);
    } finally {
        if ($reportPath !== '') {
            file_put_contents($reportPath, json_encode(['source' => $source, 'memory_limit' => $memoryLimit, 'posts' => $largeCount, 'measurements' => $measurements], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
        @unlink($hook);
        @unlink($log);
    }
});

bts_finish('Large archive test');
