<?php
/**
 * What Admin -> Analytics shows: HTTP regression test (Work 76).
 *
 * - Pages Reached and Referrer Domains count every different public address
 *   viewed and every different domain visitors came from, past the ten lines
 *   the lists below them show, without Direct.
 * - A domain is shown as it is, and the list of the most viewed addresses is
 *   named for what it holds.
 * - The site's own address, the referrer of a click from one of its pages to
 *   another, is not in the list or the count. The stored rows keep it, and
 *   so does the CSV.
 * - The collector sorts an Android tablet as a tablet, and Edge as Edge, on
 *   a phone too.
 * - Rows older than the period go at once when the period is saved, and
 *   once a day from the scheduled tasks, with analytics on or off. A failure
 *   there doesn't stop the other tasks. No row keeps the time of a view
 *   (Work 78).
 * - The report's cards start at the same height, in Chrome, at 1440 x 900
 *   and in one column.
 *
 * BMS_ANALYTICS_SCREEN_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_ANALYTICS_SCREEN_TEST_SOURCE') ?: dirname(__DIR__), '/');
$site = bts_site_start(['source' => $source, 'config' => ['analytics_enabled' => '1']]);
$owner = bts_login($site);
$table = '`' . bts_site($site)['prefix'] . 'analytics_daily`';

/** Store $views page views of $path that came from $domain, today. */
function as_store(string $path, string $domain, int $views): void
{
    global $table;
    bts_pdo()->prepare("INSERT INTO {$table} (report_date, page_path, content_type, content_slug, referrer_domain, device_category, browser_family, utm_source, utm_medium, utm_campaign, page_views, updated_at) VALUES (UTC_DATE(), ?, 'stream', ?, ?, 'desktop', 'Chrome', '', '', '', ?, UTC_DATE())")
        ->execute([$path, basename($path), $domain, $views]);
}

/** The screen's metric cards, by name, and its lists, by heading: each line's label and views. */
function as_screen(string $site, array &$owner, string $range = '30d'): array
{
    $response = bts_request($site, '/admin/analytics.php?range=' . $range, $owner);
    $html = $response['body'];
    preg_match_all('#<div class="dashboard-metric-card"><span>([^<]*)</span><strong>([^<]*)</strong></div>#', $html, $cards);
    $lists = [];
    preg_match_all('#<section class="panel analytics-report-card"><h2>([^<]*)</h2>(.*?)</section>#s', $html, $sections, PREG_SET_ORDER);
    foreach ($sections as [, $heading, $body]) {
        preg_match_all('#<div class="analytics-report-row"><span>([^<]*)</span><strong>([^<]*)</strong></div>#', $body, $rows, PREG_SET_ORDER);
        $lists[$heading] = [];
        foreach ($rows as [, $label, $views]) {
            $lists[$heading][html_entity_decode($label, ENT_QUOTES, 'UTF-8')] = $views;
        }
    }
    return ['status' => $response['status'], 'cards' => array_combine($cards[2], $cards[1]), 'lists' => $lists];
}

bts_section('Every page and domain is counted, and named as it is', static function () use ($site, &$owner, $table): void {
    // The site's address, on a name of its own.
    bts_run($site, "bms_set_setting('base_url', 'https://harbor.example.com');\nbts_out(true);");
    for ($number = 1; $number <= 16; $number++) {
        as_store('/stream/post-' . $number . '/', $number <= 13 ? 'my-site-' . $number . '.example-blog.com' : 'Direct', 20 - $number);
    }
    as_store('/', 'harbor.example.com', 40);
    as_store('/stream/post-1/', 'harbor.example.com', 5);
    $stored = bts_pdo()->query("SELECT * FROM {$table} ORDER BY page_path, referrer_domain")->fetchAll(PDO::FETCH_ASSOC);

    $screen = as_screen($site, $owner);
    bts_check($screen['status'] === 200 && ($screen['cards']['Pages Reached'] ?? '') === '17', 'Pages Reached counts all 17 addresses viewed (' . ($screen['cards']['Pages Reached'] ?? 'none') . ')');
    bts_check(($screen['cards']['Referrer Domains'] ?? '') === '13', 'Referrer Domains counts the 13 domains visitors came from, not Direct and not the site itself (' . ($screen['cards']['Referrer Domains'] ?? 'none') . ')');
    bts_check(($screen['cards']['Page Views'] ?? '') === (string)array_sum(array_column($stored, 'page_views')), 'Page Views counts every view (' . ($screen['cards']['Page Views'] ?? 'none') . ')');
    $domains = $screen['lists']['Referrer Domains'] ?? [];
    bts_check(count($domains) === 10 && ($domains['my-site-1.example-blog.com'] ?? '') === '19 views' && ($domains['Direct'] ?? '') === '15 views', 'The list shows ten lines: domains as they are, and Direct (' . implode(', ', array_keys($domains)) . ')');
    bts_check(preg_grep('/harbor/i', array_keys($domains)) === [], 'The site\'s own address is not in it');
    $addresses = $screen['lists']['Top Addresses'] ?? [];
    bts_check(!isset($screen['lists']['Top Entry Pages']) && count($addresses) === 10 && array_key_first($addresses) === '/' && ($addresses['/stream/post-1/'] ?? '') === '24 views', 'Top Addresses lists the ten most viewed addresses, by all their views (' . implode(', ', array_keys($addresses)) . ')');

    // The stored rows and the CSV are as they were.
    $page = bts_request($site, '/admin/analytics.php', $owner);
    $csv = bts_request($site, '/admin/analytics.php', $owner, ['csrf_token' => bts_token($page['body']), 'analytics_action' => 'export_csv', 'range' => '30d']);
    $lines = array_values(array_filter(explode("\n", trim($csv['body']))));
    bts_check(bts_header($csv, 'Content-Type') === 'text/csv; charset=UTF-8' && count($lines) === count($stored) + 1 && count(preg_grep('/,harbor\.example\.com,/', $lines) ?: []) === 2, 'The CSV holds every stored row, the site\'s own address too (' . (count($lines) - 1) . ' rows)');
    bts_check(bts_pdo()->query("SELECT * FROM {$table} ORDER BY page_path, referrer_domain")->fetchAll(PDO::FETCH_ASSOC) === $stored, 'No stored row changed');
});

bts_section('A range with only the site\'s own clicks has no referrer', static function () use ($site, &$owner, $table): void {
    bts_pdo()->exec("DELETE FROM {$table}");
    as_store('/', 'harbor.example.com', 3);
    $screen = as_screen($site, $owner);
    bts_check(($screen['cards']['Referrer Domains'] ?? '') === '0' && ($screen['lists']['Referrer Domains'] ?? null) === [] && ($screen['cards']['Pages Reached'] ?? '') === '1', 'Referrer Domains is 0 and its list is empty');
    as_store('/', 'Direct', 2);
    $screen = as_screen($site, $owner);
    bts_check(($screen['cards']['Referrer Domains'] ?? '') === '0' && ($screen['lists']['Referrer Domains'] ?? null) === ['Direct' => '2 views'], 'Direct is listed, and is no domain');
});

bts_section('Tablets and Edge are sorted as what they are', static function () use ($site, $table): void {
    bts_pdo()->exec("DELETE FROM {$table}");
    bts_run($site, "bms_set_setting('base_url', " . var_export(bts_site($site)['base'], true) . ");\nbts_out(true);");
    $browsers = [
        'Chrome on an Android tablet' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'tablet', 'Chrome'],
        'Chrome on an Android phone' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'mobile', 'Chrome'],
        'Edge on an Android phone' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 EdgA/131.0.0.0', 'mobile', 'Edge'],
        'Edge on an Android tablet' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 EdgA/131.0.0.0', 'tablet', 'Edge'],
        'Edge on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 EdgiOS/131.0.0.0 Mobile/15E148 Safari/605.1.15', 'mobile', 'Edge'],
        'Edge on a computer' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'desktop', 'Edge'],
        'Safari on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.7 Mobile/15E148 Safari/604.1', 'mobile', 'Safari'],
        'Safari on an iPad that names itself' => ['Mozilla/5.0 (iPad; CPU OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.7 Mobile/15E148 Safari/604.1', 'tablet', 'Safari'],
        'Firefox on an Android tablet' => ['Mozilla/5.0 (Android 14; Tablet; rv:133.0) Gecko/133.0 Firefox/133.0', 'tablet', 'Firefox'],
        'Firefox on an Android phone' => ['Mozilla/5.0 (Android 14; Mobile; rv:133.0) Gecko/133.0 Firefox/133.0', 'mobile', 'Firefox'],
        'Chrome on a computer' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'desktop', 'Chrome'],
    ];
    foreach ($browsers as $label => [$userAgent, $device, $browser]) {
        bts_pdo()->exec("DELETE FROM {$table}");
        $jar = [];
        bts_request($site, '/analytics.php', $jar, null, [
            'method' => 'POST', 'user_agent' => $userAgent, 'headers' => ['Content-Type: application/json', 'Origin: ' . bts_site($site)['origin']],
            'body' => json_encode(['path' => '/', 'referrer' => '', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '']),
        ]);
        $row = bts_pdo()->query("SELECT device_category, browser_family FROM {$table}")->fetch(PDO::FETCH_NUM) ?: ['nothing', 'nothing'];
        bts_check($row === [$device, $browser], $label . ' counts as ' . $device . ' and ' . $browser . ' (' . implode(', ', $row) . ')');
    }
});

/** The stored rows' report days, oldest first, and whether each holds no time. */
function as_days(): array
{
    global $table;
    return bts_pdo()->query("SELECT CONCAT(report_date, IF(updated_at = report_date, '', CONCAT(' viewed at ', TIME(updated_at)))) FROM {$table} ORDER BY report_date")->fetchAll(PDO::FETCH_COLUMN);
}

/** Store a row from $age days ago, last viewed at 13:45:07, as earlier versions stored it. */
function as_store_old(int $age): void
{
    global $table;
    bts_pdo()->prepare("INSERT INTO {$table} (report_date, page_path, content_type, content_slug, referrer_domain, device_category, browser_family, utm_source, utm_medium, utm_campaign, page_views, updated_at) VALUES (DATE_SUB(UTC_DATE(), INTERVAL ? DAY), ?, 'stream', 'old', 'Direct', 'desktop', 'Chrome', '', '', '', 1, TIMESTAMP(DATE_SUB(UTC_DATE(), INTERVAL ? DAY), '13:45:07'))")
        ->execute([$age, '/stream/old-' . $age . '/', $age]);
}

/** The report day $age days ago. */
function as_day(int $age): string
{
    return (string)bts_pdo()->query('SELECT DATE_SUB(UTC_DATE(), INTERVAL ' . $age . ' DAY)')->fetchColumn();
}

/** Run the scheduled tasks as Admin's Run Now does, and give each task's answer. */
function as_run_tasks(string $site): array
{
    return bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';\nbts_out(bms_run_due_tasks('manual', true)['task_results']);");
}

bts_section('Rows older than the period go when it is saved and from the scheduled tasks, on or off', static function () use ($site, &$owner, $table): void {
    bts_run($site, "bms_set_setting('base_url', " . var_export(bts_site($site)['base'], true) . ");\nbms_set_setting('timezone', 'UTC');\nbts_out(true);");
    $save = static function (string $enabled, int $days) use ($site, &$owner): int {
        $page = bts_request($site, '/admin/analytics.php', $owner);
        return bts_request($site, '/admin/analytics.php', $owner, ['csrf_token' => bts_token($page['body']), 'analytics_action' => 'save_settings', 'analytics_retention_days' => (string)$days] + ($enabled === '1' ? ['analytics_enabled' => '1'] : []))['status'];
    };
    foreach (['0' => 'off', '1' => 'on'] as $enabled => $state) {
        bts_pdo()->exec("DELETE FROM {$table}");
        // Today's cleanup has run already.
        bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/analytics.php';\nbms_set_setting('analytics_last_cleanup_date', bms_analytics_site_day());\nbts_out(true);");
        as_store_old(0);
        as_store_old(60);
        as_store_old(200);
        $status = $save((string)$enabled, 30);
        bts_check($status === 302, 'The settings are saved, analytics ' . $state);
        bts_check_same(as_days(), [as_day(0)], 'With analytics ' . $state . ', saving a period of 30 days removes the older rows at once, and no row keeps a time');
    }

    // The scheduled tasks remove them once a day, with analytics off.
    $save('0', 90);
    bts_pdo()->exec("DELETE FROM {$table}");
    bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/analytics.php';\nbms_set_setting('analytics_last_cleanup_date', '2000-01-01');\nbts_out(true);");
    as_store_old(10);
    as_store_old(200);
    $results = as_run_tasks($site);
    bts_check(($results['analytics_retention']['ok'] ?? false) === true && ($results['analytics_retention']['count'] ?? 0) === 1, 'The scheduled tasks remove the rows older than the period, with analytics off (' . json_encode($results['analytics_retention'] ?? null) . ')');
    bts_check_same(as_days(), [as_day(10)], 'The newer row stays, and no row keeps a time');
    as_store_old(200);
    $results = as_run_tasks($site);
    bts_check(($results['analytics_retention']['count'] ?? -1) === 0 && as_days()[0] === as_day(200) . ' viewed at 13:45:07', 'They do so once a day');

    // A failure there doesn't stop the other tasks.
    bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/analytics.php';\nbms_set_setting('analytics_last_cleanup_date', '2000-01-01');\nbts_out(true);");
    $prefix = bts_site($site)['prefix'];
    bts_pdo()->exec("RENAME TABLE {$table} TO `{$prefix}analytics_away`");
    try {
        $results = as_run_tasks($site);
    } finally {
        bts_pdo()->exec("RENAME TABLE `{$prefix}analytics_away` TO {$table}");
    }
    bts_check(($results['analytics_retention']['ok'] ?? null) === false && ($results['temporary_files']['ok'] ?? null) === true && ($results['scheduled_posts']['ok'] ?? null) === true, 'When the rows can\'t be removed, the other tasks still run (' . json_encode(array_map(static fn(array $result): bool => (bool)$result['ok'], $results)) . ')');
});

bts_section('A view is stored with its day and no time', static function () use ($site, $table): void {
    bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/analytics.php';\nbms_set_setting('analytics_enabled', '1');\nbms_set_setting('analytics_last_cleanup_date', bms_analytics_site_day());\nbts_out(true);");
    bts_pdo()->exec("DELETE FROM {$table}");
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'throttle_hits`');
    $view = static function () use ($site): void {
        $jar = [];
        bts_request($site, '/analytics.php', $jar, null, ['method' => 'POST', 'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/131.0 Safari/537.36', 'headers' => ['Content-Type: application/json', 'Origin: ' . bts_site($site)['origin']], 'body' => json_encode(['path' => '/'])]);
    };
    $view();
    bts_check_same(as_days(), [as_day(0)], 'A first view stores its day');
    bts_pdo()->exec("UPDATE {$table} SET updated_at = TIMESTAMP(report_date, '08:09:10')");
    $view();
    bts_check(as_days() === [as_day(0)] && (int)bts_pdo()->query("SELECT page_views FROM {$table}")->fetchColumn() === 2, 'A view that adds to a row leaves it with its day alone (' . implode(', ', as_days()) . ')');
});

bts_section('The report\'s cards start at the same height', static function () use ($site): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }
    $report = bts_temp_dir('analytics-screen-browser');
    $status = bts_command(['node', __DIR__ . '/analytics-screen-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome measured the cards')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
        return;
    }
    foreach ($result['widths'] as $width => $cards) {
        $rows = [];
        foreach ($cards as $card) {
            $rows[$card['left']][] = $card;
        }
        $columns = array_values($rows);
        bts_check(count($columns) === ((int)$width >= 1440 ? 2 : 1), 'At ' . $width . ' the cards are in ' . ((int)$width >= 1440 ? 'two columns' : 'one column'));
        bts_check(count(array_unique(array_column($cards, 'margin'))) === 1, 'At ' . $width . ' every card has the same top margin (' . implode(', ', array_column($cards, 'margin')) . ')');
        if ((int)$width >= 1440) {
            bts_check(array_column($columns[0], 'top') === array_slice(array_column($columns[1], 'top'), 0, count($columns[0])) || array_column($columns[1], 'top') === array_slice(array_column($columns[0], 'top'), 0, count($columns[1])),
                'At ' . $width . ' the cards side by side start at the same height (' . implode(', ', array_column($columns[0], 'top')) . ' beside ' . implode(', ', array_column($columns[1], 'top')) . ')');
        }
    }
});

bts_site_stop($site);
bts_finish('Analytics screen HTTP regression test');
