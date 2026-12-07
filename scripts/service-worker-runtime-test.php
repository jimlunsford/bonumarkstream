<?php
/**
 * Service worker runtime test (Work 58).
 *
 * Installs the service worker of a disposable install in Chrome and checks
 * that it installs and activates, which needs every file it precaches; that
 * it then holds every one of them; and that a visitor whose worker has cached
 * the theme's stylesheet and the bundled app icons gets the new files once
 * they change. The worker answers from its cache by address, so this holds
 * only when an edited file gets a new address: the theme stylesheet and the
 * icons carry a fingerprint of their bytes in their address.
 *
 * Every visitor's worker installs the precache list, so it holds only files
 * public pages load (Work 59B): no file that only Admin screens load is
 * precached, and none is in the worker's cache after a visitor's first
 * visit.
 *
 * Clearing the caches (Work 62C): the owner turns the app metadata off, then
 * follows Admin > Reading's link that clears the app's caches. In Chrome,
 * the worker's cache no longer holds what it held, every other cache named
 * as the worker names its caches is gone, and a cache that is not
 * Bonumark's is kept.
 *
 * BMS_SERVICE_WORKER_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit.
 * BMS_SERVICE_WORKER_REPORT optionally names a directory to keep the browser
 * logs and results. Requires Chrome and the playwright-core module
 * (NODE_PATH), and BMS_DB_* with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SERVICE_WORKER_TEST_SOURCE') ?: dirname(__DIR__), '/');
$keepReport = (string)getenv('BMS_SERVICE_WORKER_REPORT') !== '';
$report = rtrim($keepReport ? (string)getenv('BMS_SERVICE_WORKER_REPORT') : sys_get_temp_dir() . '/bms-service-worker-' . bin2hex(random_bytes(4)), '/');
@mkdir($report, 0700, true);
// The Chrome profile both phases share; never kept.
$profile = sys_get_temp_dir() . '/bms-service-worker-profile-' . bin2hex(random_bytes(4));

if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
    bts_finish('Service worker runtime test');
}

/** Run one phase in Chrome, with the session cookies in $cookies, and return what it recorded. */
function bsw_browser(string $phase, string $site, string $report, string $profile, array $cookies = []): array
{
    $log = $report . '/browser-' . $phase . '.log';
    $environment = $cookies === [] ? null : array_merge(getenv(), ['BMS_SW_COOKIES' => (string)json_encode($cookies)]);
    $status = bts_command(['node', __DIR__ . '/service-worker-browser.cjs', $phase, bts_site($site)['base'], $report, $profile], $log, 900, $environment)['status'];
    $results = json_decode((string)@file_get_contents($report . '/results-' . $phase . '.json'), true);
    if ($status !== 0 || !is_array($results) || ($results['errors'] ?? []) !== []) {
        fwrite(STDOUT, (string)@file_get_contents($log) . implode("\n", (array)($results['errors'] ?? [])) . "\n");
    }
    bts_check($status === 0 && is_array($results) && ($results['errors'] ?? []) === [], 'Chrome completed the ' . $phase . ' phase (' . implode(', ', (array)($results['steps'] ?? [])) . ')');
    return is_array($results) ? $results : [];
}

/** The core files (assets/…, without query) that $html links as scripts and stylesheets. */
function bsw_linked_assets(string $html): array
{
    preg_match_all('/<(?:script\b[^>]*\bsrc|link\b[^>]*\bhref)="([^"]+)"/i', $html, $matches);
    $assets = [];
    foreach ($matches[1] as $url) {
        $path = (string)parse_url(html_entity_decode($url), PHP_URL_PATH);
        if (preg_match('#/(assets/[^/]+\.(?:css|js))$#', $path, $asset) === 1) {
            $assets[$asset[1]] = true;
        }
    }
    return array_keys($assets);
}

/** The page's record of a manifest icon of a size, or []. */
function bsw_icon(array $results, string $sizes): array
{
    foreach ((array)($results['page']['icons'] ?? []) as $icon) {
        if (($icon['sizes'] ?? '') === $sizes) {
            return (array)$icon;
        }
    }
    return [];
}

bts_section('Service worker', static function () use ($source, $report, $profile): void {
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1']]);
    $root = bts_site($site)['root'];

    // The files the worker precaches, as its source lists them.
    $worker = (string)file_get_contents($root . '/sw.js');
    $precache = [];
    if (preg_match('/const BMS_STATIC_ASSETS = \[(.*?)\];/s', $worker, $list) === 1) {
        preg_match_all("/'([^']+)'/", $list[1], $paths);
        $precache = $paths[1];
    }
    $absent = array_values(array_filter($precache, static fn(string $path): bool => !is_file($root . '/' . $path)));
    bts_check($precache !== [] && $absent === [], 'Every file the service worker precaches is in the package (' . count($precache) . ' files' . ($absent === [] ? '' : '; absent: ' . implode(', ', $absent)) . ')');

    // The core scripts and stylesheets public pages load, for a visitor and
    // for the owner, and those only Admin screens load.
    $visitor = [];
    $owner = bts_login($site);
    $public = [];
    foreach (['/', '/stream/', '/search.php?q=stream', '/account.php'] as $path) {
        foreach ([$visitor, $owner] as $cookies) {
            $response = bts_request($site, $path, $cookies);
            if ($response['status'] === 200) {
                $public = array_merge($public, bsw_linked_assets($response['body']));
            }
        }
    }
    $public = array_values(array_unique($public));
    $admin = [];
    foreach (['/admin/index.php', '/admin/places.php', '/admin/page-new.php', '/admin/media.php'] as $path) {
        $admin = array_merge($admin, bsw_linked_assets(bts_request($site, $path, $owner)['body']));
    }
    $adminOnly = array_values(array_diff(array_unique($admin), $public));
    sort($adminOnly);
    bts_check(in_array('assets/stream.js', $public, true) && in_array('assets/admin.js', $adminOnly, true) && in_array('assets/editor.js', $adminOnly, true), 'Public pages and Admin screens link their files (' . count($public) . ' public, ' . count($adminOnly) . ' only on Admin screens)');
    $notPublic = array_values(array_diff($precache, $public));
    bts_check($precache !== [] && $notPublic === [], 'The service worker precaches only files public pages load' . ($notPublic === [] ? ' (' . implode(', ', $precache) . ')' : '; not public: ' . implode(', ', $notPublic)));

    $install = bsw_browser('install', $site, $report, $profile);
    bts_check(($install['worker']['state'] ?? '') === 'activated', 'The service worker installs and activates (' . ($install['worker']['state'] ?? 'no result') . ')');
    bts_check(($install['page']['controlled'] ?? false) === true, 'The service worker controls the page once it is active');
    $cached = [];
    foreach ((array)($install['page']['cached'] ?? []) as $url) {
        $cached[ltrim((string)parse_url((string)$url, PHP_URL_PATH), '/')] = true;
    }
    $uncached = array_values(array_filter($precache, static fn(string $path): bool => !isset($cached[$path])));
    bts_check($precache !== [] && $uncached === [], 'The service worker holds every file it precaches (' . ($uncached === [] ? count($precache) . ' files' : 'missing ' . implode(', ', $uncached)) . ')');
    $adminCached = array_values(array_intersect($adminOnly, array_keys($cached)));
    bts_check($cached !== [] && $adminCached === [], "A visitor's service worker holds no file that only Admin screens load" . ($adminCached === [] ? ' (' . count($cached) . ' files cached)' : ': ' . implode(', ', $adminCached)));
    $stylesheet = (string)($install['page']['stylesheet'] ?? '');
    bts_check($stylesheet !== '' && in_array($stylesheet, (array)($install['page']['cached'] ?? []), true), 'The service worker caches the theme stylesheet at the address the page links (' . $stylesheet . ')');
    foreach (['192x192' => 'assets/icons/bonumark-icon-192.png', '512x512' => 'assets/icons/bonumark-icon-512.png'] as $sizes => $path) {
        $icon = bsw_icon($install, $sizes);
        bts_check(($icon['status'] ?? 0) === 200 && ($icon['sha256'] ?? '') === hash_file('sha256', $root . '/' . $path), 'The page receives the bundled ' . $sizes . ' app icon through the service worker (' . ($icon['src'] ?? 'not in the manifest') . ')');
    }

    // Change the files the worker now holds, as a theme update or a new
    // package would.
    file_put_contents($root . '/assets/themes/default/assets/css/theme.css', "\n:root { --bms-sw-probe: edited; }\n", FILE_APPEND);
    $image = imagecreatetruecolor(192, 192);
    imagefilledrectangle($image, 0, 0, 192, 192, imagecolorallocate($image, 40, 40, 40));
    imagepng($image, $root . '/assets/icons/bonumark-icon-192.png');

    $edited = bsw_browser('edited', $site, $report, $profile);
    bts_check(($edited['worker']['state'] ?? '') === 'activated' && ($edited['page']['controlled'] ?? false) === true, 'The service worker still controls the page');
    $editedStylesheet = (string)($edited['page']['stylesheet'] ?? '');
    bts_check($editedStylesheet !== '' && $editedStylesheet !== $stylesheet, 'The page links the edited stylesheet at a new address (' . $editedStylesheet . ')');
    bts_check(($edited['page']['probe'] ?? '') === 'edited', 'A visitor whose service worker holds the stylesheet gets the edited one');
    $icon = bsw_icon($edited, '192x192');
    bts_check(($icon['src'] ?? '') !== (bsw_icon($install, '192x192')['src'] ?? ''), 'The manifest names the changed 192x192 app icon at a new address (' . ($icon['src'] ?? 'not in the manifest') . ')');
    bts_check(($icon['status'] ?? 0) === 200 && ($icon['sha256'] ?? '') === hash_file('sha256', $root . '/assets/icons/bonumark-icon-192.png'), 'A visitor whose service worker holds the 192x192 app icon gets the changed one');

    // Clearing the caches: the owner turns the app metadata off in Admin >
    // Reading, then follows its link that clears the app's caches.
    $reading = bts_request($site, '/admin/settings-reading.php', $owner);
    $fields = bts_form_fields($reading['body'], 'name="pwa_enabled"');
    unset($fields['pwa_enabled']);
    bts_request($site, '/admin/settings-reading.php', $owner, $fields);
    bts_check((string)bts_run($site, "bts_out((string)bms_setting('pwa_enabled'));") === '0', 'The owner turns the app metadata off');
    $clear = (array)(bsw_browser('clear', $site, $report, $profile, $owner)['clear'] ?? []);
    $before = (array)($clear['before'] ?? []);
    $after = (array)($clear['after'] ?? []);
    bts_check(($before['probe'] ?? false) === true && ($before['prefixed'] ?? false) === true && ($before['other'] ?? false) === true, 'The probes are in place before the caches are cleared');
    bts_check(str_contains((string)($clear['link'] ?? ''), 'settings-reading.php?bms-pwa-clear=1') && ($clear['label'] ?? '') === 'Clear Bonumark Stream PWA caches',
        'Admin > Reading links to clearing the caches (' . bts_show($clear['link'] ?? '') . ')');
    bts_check(($clear['script'] ?? false) === true, 'With the app metadata off, the page the link opens still loads the script that clears the caches');
    bts_check(($after['probe'] ?? true) === false, "The worker's cache no longer holds what it held" . (($after['probe'] ?? true) === false ? '' : ' (caches: ' . bts_show($after['caches'] ?? []) . ')'));
    bts_check(($after['prefixed'] ?? true) === false, "Another cache named as the worker names its caches is gone");
    bts_check(($after['other'] ?? false) === true, "A cache that is not Bonumark's is kept");
});

bts_remove_tree($profile);
if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Service worker runtime test');
