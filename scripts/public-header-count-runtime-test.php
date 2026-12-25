<?php
/**
 * Public header post count: HTTP regression test (Work 51).
 *
 * The public header shows how many Stream Posts are published. A Stream
 * Post permalink and a Page used to count them by loading every published
 * post. A disposable install serves one post and one Page, then three
 * thousand more posts are added. The peak memory of each permalink request,
 * recorded by a shutdown hook the test's router runs for every request, may
 * grow by no more than a small allowance, and the count stays right.
 *
 * BMS_HEADER_COUNT_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_HEADER_COUNT_TEST_SOURCE') ?: dirname(__DIR__);
const HEADER_COUNT_EXTRA_POSTS = 3000;
// Loading the posts costs tens of megabytes; counting them costs nothing.
const HEADER_COUNT_MEMORY_ALLOWANCE = 2 * 1024 * 1024;

/** Request $path and return the peak memory the request recorded. */
function header_count_peak(string $site, string $log, string $path): array
{
    @unlink($log);
    $visitor = [];
    $response = bts_request($site, $path, $visitor);
    clearstatcache();
    $peak = 0;
    foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        if (is_array($entry)) {
            $peak = max($peak, (int)($entry['peak'] ?? 0));
        }
    }
    return ['status' => $response['status'], 'body' => $response['body'], 'peak' => $peak];
}

function header_count_megabytes(int $bytes): string
{
    return number_format($bytes / 1048576, 1) . ' MB';
}

bts_section('Public header post count', static function () use ($source): void {
    $hook = sys_get_temp_dir() . '/bms-header-count-hook-' . bin2hex(random_bytes(4)) . '.php';
    $log = $hook . '.log';
    file_put_contents($hook, "<?php\nregister_shutdown_function(static function (): void {\n    file_put_contents(" . var_export($log, true) . ", json_encode(['uri' => (string)(\$_SERVER['REQUEST_URI'] ?? ''), 'peak' => memory_get_peak_usage()]) . \"\\n\", FILE_APPEND | LOCK_EX);\n});\n");
    try {
        $site = bts_site_start(['source' => $source, 'request_hook' => $hook]);
        bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, '', ?, '{}', ?, ?, ?, NULL, '2026-01-05', NULL, 'x', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
            $insert->execute([$owner, 'Measured post', 'measured-post', 'stream', "\nThe post whose permalink is measured.\n", 'Stream', 'stream', 'content/published/measured-post.md']);
            $insert->execute([$owner, 'Measured page', 'measured-page', 'page', "\nThe Page that is measured.\n", 'Page', 'page', 'content/pages/published/measured-page.md']);
            bts_out(true);
            PHP);

        $smallPost = header_count_peak($site, $log, '/stream/measured-post/');
        $smallPage = header_count_peak($site, $log, '/pages/measured-page/');
        bts_check($smallPost['status'] === 200 && $smallPost['peak'] > 0 && $smallPage['status'] === 200 && $smallPage['peak'] > 0, 'The permalink and the Page open and record their peak memory');

        bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $body = "\n" . str_repeat('A sentence that fills out an ordinary archived post. ', 30) . "\n";
            for ($start = 0; $start < $arguments['count']; $start += 500) {
                $values = [];
                $parameters = [];
                for ($i = $start; $i < min($arguments['count'], $start + 500); $i++) {
                    $values[] = "(?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, NULL, '2025-01-01', NULL, 'x', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())";
                    array_push($parameters, $owner, 'Archived post ' . $i, 'archived-post-' . $i, $body, 'content/published/archived-post-' . $i . '.md');
                }
                $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES ' . implode(', ', $values))->execute($parameters);
            }
            bts_out(true);
            PHP, ['count' => HEADER_COUNT_EXTRA_POSTS]);

        $largePost = header_count_peak($site, $log, '/stream/measured-post/');
        $largePage = header_count_peak($site, $log, '/pages/measured-page/');
        $postGrowth = $largePost['peak'] - $smallPost['peak'];
        $pageGrowth = $largePage['peak'] - $smallPage['peak'];
        bts_check($largePost['status'] === 200 && $postGrowth < HEADER_COUNT_MEMORY_ALLOWANCE,
            'With ' . HEADER_COUNT_EXTRA_POSTS . ' more posts a Stream Post permalink uses about the same memory (' . header_count_megabytes($smallPost['peak']) . ' to ' . header_count_megabytes($largePost['peak']) . ')');
        bts_check($largePage['status'] === 200 && $pageGrowth < HEADER_COUNT_MEMORY_ALLOWANCE,
            'With ' . HEADER_COUNT_EXTRA_POSTS . ' more posts a Page uses about the same memory (' . header_count_megabytes($smallPage['peak']) . ' to ' . header_count_megabytes($largePage['peak']) . ')');

        $count = bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/appearance.php';\nbts_out(bms_stream_published_count());");
        $expected = HEADER_COUNT_EXTRA_POSTS + 1;
        // Midnight Ledger's header layout leaves the count out; themes that
        // use the fixed header or the stream-count component show it.
        bts_check($count === $expected, 'The header counts every published Stream Post and no Page (' . var_export($count, true) . ')');

        // The owner's reply to someone else's post (Work 78).
        $counts = bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/appearance.php';
            $post = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'measured-post'")->fetchColumn();
            $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_reply_targets` (post_id, remote_object_id, remote_actor_id, actor_uri, in_reply_to_uri, created_at, updated_at) VALUES (?, 1, 1, 'https://remote.example/users/a', 'https://remote.example/notes/1', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$post]);
            require_once __DIR__ . '/_bonumark_stream/app/database.php';
            bts_out(['header' => bms_stream_published_count(), 'home' => bms_stream_query_paged(['statuses' => ['published'], 'main_stream' => true], 10, 1)['total']]);
            PHP);
        bts_check($counts === ['header' => $expected - 1, 'home' => $expected - 1], 'Every page counts what Home counts, without the owner\'s replies to other people\'s posts (' . json_encode($counts) . ')');
        bts_site_stop($site);
    } finally {
        @unlink($hook);
        @unlink($log);
    }
});

bts_finish('Public header count test');
