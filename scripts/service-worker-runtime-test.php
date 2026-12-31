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
 * visit. Nor is the composer's or an editor's code (Work 65G): the owner's
 * tools, assets/stream-owner.js, the Local Places picker,
 * assets/local-places.js, the Profile editor's script or the editor's. The
 * install stores exactly the four files every public page loads (style.css,
 * shared.js, stream.js and pwa.js) and no app icon (Work 62C). Those two checks count what the worker's cache holds at
 * the plain addresses the install fetches, its scope and a file's path
 * (Work 64B): once the worker is active, it also caches what a page or
 * Chrome itself fetches through it, such as the app icon the manifest names,
 * at the versioned address it was fetched from, at whatever moment Chrome
 * fetches it. With Chrome's request for the manifest held until the worker
 * controls the page, so that Chrome fetches the icon through the active
 * worker, the checks still pass; a worker whose install list names an app
 * icon fails both.
 *
 * What the worker caches as the owner works (Work 62C): with the owner's
 * pages under the worker, it caches only static files under assets/, never
 * an Admin screen, an API answer, a page, the manifest, a feed, a media
 * file, a generated icon or the worker itself.
 *
 * Clearing the caches (Work 62C): the owner turns the app metadata off, then
 * follows Admin > Reading's link that clears the app's caches. In Chrome,
 * the worker's cache no longer holds what it held, every other cache named
 * as the worker names its caches is gone, and a cache that is not
 * Bonumark's is kept.
 *
 * The mobile share target (Work 62C), over HTTP: the manifest names it; a
 * share from a signed-out phone leads to sign-in, which returns to the
 * share; a signed-in owner's share opens the Stream composer with what was
 * shared, cleaned, and stays there until it is posted or discarded; a share
 * is never published or saved as a post. A commenter, a share from another
 * site, a share with nothing in it, a request that is not a share, and a
 * share while the share target is off are refused, and the share target refuses a client that shares too often.
 * The way back to a signed-out share carries nothing but its one-time
 * token (pending=<token>; see scripts/share-target-pending-runtime-test.php
 * for the share that waits for sign-in), and what is shared is read from a
 * POST's body only, never from an address.
 * The limit keeps its hits in the shared rate limit store on the server,
 * under a hash of the client's address made with the site's salt, never
 * under the address, and hits past their five minutes are removed.
 *
 * The app icon's cache (Work 78): only the site's own icon is kept for a
 * year. The Bonumark icon in its place, with no favicon or for a favicon too
 * large for the server's memory, is not kept, and neither is the answer
 * while the database can't be read, which holds no icon. Site Identity says
 * when the favicon is too large.
 *
 * The app icons are drawn once (Work 93): each size when it is first asked
 * for, whatever else the address holds, by one request at a time, and again
 * only once the favicon or the background color has changed. They are kept in
 * a private folder, the old ones go, and where none can be kept each request
 * still has its icon.
 *
 * App icons without an image library (Work 62C): on a server that has
 * neither GD nor Imagick, the manifest's app icon and the page's Apple touch
 * icon are the Site Identity favicon itself, at a versioned address, with
 * the favicon's own type and size.
 *
 * The Stream card in Chrome (Work 62C), as the owner at 1440 by 900: the
 * Post options menu starts closed; its button has fully rounded ends and no
 * disclosure marker; a click opens its actions as a panel below the button,
 * aligned to its right edge, that reaches past the card unclipped, each
 * action a full-width row at least 40 pixels tall; a second click closes
 * it. Quick edit replaces the card's text with a form, saves in place and
 * stores the new text; the like button records a like; Move to trash asks
 * first, sends nothing when cancelled, and when accepted removes the card
 * and says so. The steps find the card's parts by structure, role and
 * words, so the Stream's script hooks and classes are judged by what they
 * do.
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

// The share target needs no browser; the service worker checks do.
$browser = bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)');

/**
 * Run one phase in Chrome, with the session cookies in $cookies and the
 * environment variables in $extra, and return what it recorded.
 */
function bsw_browser(string $phase, string $site, string $report, string $profile, array $cookies = [], array $extra = []): array
{
    $log = $report . '/browser-' . $phase . '.log';
    $environment = $cookies === [] && $extra === [] ? null : array_merge(getenv(), $cookies === [] ? [] : ['BMS_SW_COOKIES' => (string)json_encode($cookies)], $extra);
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

/** The site-relative paths of addresses, without their query, sorted. */
function bsw_paths(array $addresses): array
{
    $paths = array_values(array_unique(array_map(static fn($url): string => ltrim((string)parse_url((string)$url, PHP_URL_PATH), '/'), $addresses)));
    sort($paths);
    return $paths;
}

/**
 * What the worker's install stored, from the addresses its cache held as
 * soon as it was active ($base is the worker's scope, without its last
 * slash). The install stores each file it lists at a plain address: the
 * scope and the file's path, with no query. Once active, the worker also
 * caches a file a page or Chrome fetches through it at the address it was
 * fetched from, which for every file a page or the manifest names carries a
 * version, so only the plain addresses count. Returns the paths stored at
 * plain addresses (paths), sorted; the other addresses (others); the app
 * icons among the paths (icons); and whether the paths are exactly the four
 * files every public page loads (exact).
 */
function bsw_install_stored(array $addresses, string $base): array
{
    $paths = [];
    $others = [];
    foreach ($addresses as $address) {
        $address = (string)$address;
        $path = ltrim((string)parse_url($address, PHP_URL_PATH), '/');
        if ($path !== '' && $address === $base . '/' . $path) {
            $paths[$path] = true;
        } else {
            $others[] = $address;
        }
    }
    $paths = array_keys($paths);
    sort($paths);
    $icons = array_values(array_filter($paths, static fn(string $path): bool => str_starts_with($path, 'assets/icons/') || str_contains($path, 'icon')));
    return ['paths' => $paths, 'others' => $others, 'icons' => $icons,
        'exact' => $paths === ['assets/pwa.js', 'assets/shared.js', 'assets/stream.js', 'assets/style.css']];
}

/** Check what bsw_install_stored() found: exactly the four files, and no app icon. */
function bsw_check_install(array $stored): void
{
    $others = $stored['others'] === [] ? '' : '; also cached by then, fetched through the worker: ' . implode(', ', array_map(static fn(string $address): string => preg_replace('#^https?://[^/]+#', '', $address) ?? $address, $stored['others']));
    bts_check($stored['exact'], 'On a first visit, the worker\'s install stores exactly style.css, shared.js, stream.js and pwa.js (' . implode(', ', $stored['paths']) . $others . ')');
    bts_check($stored['paths'] !== [] && $stored['icons'] === [], 'The worker\'s install stores no app icon' . ($stored['icons'] === [] ? '' : ': ' . implode(', ', $stored['icons'])));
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

bts_section('Service worker', static function () use ($source, $report, $profile, $browser): void {
    if (!$browser) {
        return; // the failed check above says why
    }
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
    // What the install stores: exactly the files every public page loads,
    // and no app icon, whose address the manifest versions and Site Identity
    // can replace.
    $stored = bsw_install_stored((array)($install['precached'] ?? []), bts_site($site)['base']);
    bsw_check_install($stored);
    bts_check(($install['page']['controlled'] ?? false) === true, 'The service worker controls the page once it is active');
    $cached = [];
    foreach ((array)($install['page']['cached'] ?? []) as $url) {
        $cached[ltrim((string)parse_url((string)$url, PHP_URL_PATH), '/')] = true;
    }
    $uncached = array_values(array_filter($precache, static fn(string $path): bool => !isset($cached[$path])));
    bts_check($precache !== [] && $uncached === [], 'The service worker holds every file it precaches (' . ($uncached === [] ? count($precache) . ' files' : 'missing ' . implode(', ', $uncached)) . ')');
    $adminCached = array_values(array_intersect($adminOnly, array_keys($cached)));
    bts_check($cached !== [] && $adminCached === [], "A visitor's service worker holds no file that only Admin screens load" . ($adminCached === [] ? ' (' . count($cached) . ' files cached)' : ': ' . implode(', ', $adminCached)));
    $ownerCode = array_values(array_intersect(['assets/stream-owner.js', 'assets/local-places.js', 'assets/profile-editor.js', 'assets/editor.js'], array_keys($cached)));
    bts_check($cached !== [] && $ownerCode === [], "A visitor's service worker holds no composer or editor code" . ($ownerCode === [] ? ' (' . implode(', ', array_keys($cached)) . ')' : ': ' . implode(', ', $ownerCode)));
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

    // What the worker caches as the owner works: only static files under
    // assets/. Never an Admin screen or an API answer, and no page, manifest,
    // feed, media file, generated icon or the worker itself, even when a page
    // under the worker fetched it and it answered 200.
    $photo = imagecreatetruecolor(24, 24);
    imagepng($photo, $root . '/media/sw-probe-photo.png');
    $visits = ['fetch' => ['/manifest.php', '/feed.xml', '/robots.txt', '/media/sw-probe-photo.png', '/pwa-icon.php?size=192', '/sw.js', '/api/v1/status', '/api/v1/status.php'],
        'pages' => ['/stream/', '/search.php?q=probe', '/account.php', '/admin/index.php', '/admin/settings-reading.php', '/admin/content.php']];
    $private = (array)(bsw_browser('private', $site, $report, $profile, $owner, ['BMS_SW_VISITS' => (string)json_encode($visits)])['visits'] ?? []);
    $answered = [];
    foreach (array_merge((array)($private['fetchedFrom']['fetched'] ?? []), (array)($private['pages'] ?? [])) as $visit) {
        $answered[] = parse_url((string)$visit['address'], PHP_URL_PATH) . ' ' . (int)$visit['status'] . (($visit['controlled'] ?? true) ? '' : ' (not under the worker)');
    }
    $underWorker = ($private['fetchedFrom']['controlled'] ?? false) === true && array_filter((array)($private['pages'] ?? []), static fn(array $page): bool => ($page['controlled'] ?? false) !== true || ($page['status'] ?? 0) !== 200) === []
        && array_filter((array)($private['fetchedFrom']['fetched'] ?? []), static fn(array $fetch): bool => ($fetch['status'] ?? 0) !== 200) === [] && count($answered) === 14;
    bts_check($underWorker, 'Under the worker, the owner opens Admin screens and public pages, and fetches the manifest, a feed, a media photo, a generated icon, the worker and API answers, each answered 200 (' . implode(', ', $answered) . ')');
    $cachedNow = bsw_paths((array)($private['cached'] ?? []));
    $adminOrApi = array_values(array_filter($cachedNow, static fn(string $path): bool => str_starts_with($path, 'admin/') || str_starts_with($path, 'api/')));
    bts_check($cachedNow !== [] && $adminOrApi === [], 'The worker caches no Admin screen and no API answer' . ($adminOrApi === [] ? '' : ': ' . implode(', ', $adminOrApi)));
    $notStatic = array_values(array_filter($cachedNow, static fn(string $path): bool => preg_match('#^assets/(?!media/)[^?]+\.(?:css|js|png|svg|webp|ico)$#i', $path) !== 1));
    bts_check($cachedNow !== [] && $notStatic === [], 'The worker caches only static files under assets/' . ($notStatic === [] ? ' (' . count($cachedNow) . ' files)' : '; also ' . implode(', ', $notStatic)));
    bts_check(in_array('assets/admin.js', $cachedNow, true), 'A static file under assets/ that a page under the worker loads is cached, an Admin screen\'s too (assets/admin.js)');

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

bts_section('A new version of the worker stores its own files (Work 78)', static function () use ($source, $report, $browser): void {
    if (!$browser) {
        return; // the failed check above says why
    }
    // The shipped server rules let the browser keep a file at an address
    // without a version for a year.
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1']]);
    $profile = sys_get_temp_dir() . '/bms-service-worker-reload-' . bin2hex(random_bytes(4));
    try {
        $reload = bsw_browser('reload', $site, $report, $profile);
        $stored = (array)($reload['page']['stored'] ?? []);
        ksort($stored);
        $expected = array_fill_keys(['assets/pwa.js', 'assets/shared.js', 'assets/stream.js', 'assets/style.css'], '/* version 2 */');
        bts_check($stored === $expected, 'The new worker stores the new files, not those the browser kept for the old one (' . bts_show($stored) . ')');
    } finally {
        bts_remove_tree($profile);
    }
});

bts_section('The install checks and when Chrome fetches the app icon', static function () use ($source, $report, $browser): void {
    if (!$browser) {
        return; // the failed check above says why
    }
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1']]);
    $info = bts_site($site);
    // Run the install phase in a new Chrome profile, keeping its log and
    // results in a folder of its own.
    $install = static function (string $folder, array $extra = []) use ($site, $report): array {
        $profile = sys_get_temp_dir() . '/bms-service-worker-profile-' . bin2hex(random_bytes(4));
        @mkdir($report . '/' . $folder, 0700, true);
        $results = bsw_browser('install', $site, $report . '/' . $folder, $profile, [], $extra);
        bts_remove_tree($profile);
        return $results;
    };

    // Chrome fetches the manifest's app icons after it reads the manifest.
    // The install phase holds Chrome's request for the manifest until the
    // worker controls the page, so the worker answers Chrome's request for
    // the icon and caches it at the versioned address the manifest names.
    // It then waits for that request and for the worker's cache to hold it,
    // before it reads the cache. (A manifest that answered 3 seconds late
    // left this to chance: PHP's built-in server could keep the worker's own
    // script waiting behind it, and Chrome then fetched the icon before the
    // worker controlled the page.)
    $held = $install('manifest-held', ['BMS_SW_INSTALL_HOLD' => '/manifest.php', 'BMS_SW_INSTALL_WAIT' => '/assets/icons/bonumark-icon-192.png?']);
    $stored = bsw_install_stored((array)($held['precached'] ?? []), $info['base']);
    $icon = array_values(array_filter($stored['others'], static fn(string $address): bool => str_contains($address, '/assets/icons/bonumark-icon-192.png?')));
    $passed = ($held['worker']['state'] ?? '') === 'activated' && ($held['controlled'] ?? false) === true && ($held['awaited'] ?? false) === true && $icon !== [];
    bts_check($passed, 'With the manifest held until the worker controls the page, the worker\'s cache holds the 192x192 app icon Chrome fetched through it, at its versioned address, when the install is read ('
        . ($passed ? implode(', ', $icon) : 'held: ' . bts_show($held['held'] ?? null) . ', controlled: ' . bts_show($held['controlled'] ?? null) . ', awaited: ' . bts_show($held['awaited'] ?? null) . ', cached: ' . implode(', ', $icon)) . ')');
    bsw_check_install($stored);

    // A worker whose install list names an app icon fails both checks.
    $worker = $info['root'] . '/sw.js';
    $listed = str_replace("  'assets/pwa.js'\n];", "  'assets/pwa.js',\n  'assets/icons/bonumark-icon-192.png'\n];", (string)file_get_contents($worker));
    bts_check(str_contains($listed, "'assets/icons/bonumark-icon-192.png'\n];") && file_put_contents($worker, $listed) !== false, 'The worker\'s install list names the 192x192 app icon');
    $iconListed = $install('icon-listed');
    $stored = bsw_install_stored((array)($iconListed['precached'] ?? []), $info['base']);
    bts_check(($iconListed['worker']['state'] ?? '') === 'activated' && !$stored['exact'] && $stored['icons'] === ['assets/icons/bonumark-icon-192.png'],
        'Then the install checks fail: the install stores ' . implode(', ', $stored['paths']));
    bts_site_stop($site);
});

/** Share $form to the share target from a phone: a POST with no token, sent as the share sheet sends it. */
function bsw_share(string $site, array &$cookies, array $form, array $headers = [], array $options = []): array
{
    return bts_request($site, '/admin/share-target.php', $cookies, $form, ['headers' => $headers] + $options);
}

/** What the Stream composer on $html holds, decoded, and whether it says the shared content is ready. */
function bsw_composer(string $html): array
{
    $body = preg_match('#<textarea[^>]*\bname="stream_body"[^>]*>(.*?)</textarea>#s', $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : null;
    return ['body' => $body, 'ready' => str_contains($html, 'Shared content is ready. Edit it, then hit Post.')];
}

/** The flash messages a public page shows, as text. */
function bsw_flash(string $html): string
{
    preg_match_all('#<(?:div|p)\b[^>]*class="[^"]*(?:flash|notice)[^"]*"[^>]*>(.*?)</(?:div|p)>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', strip_tags(implode(' ', $matches[1]))) ?? '');
}

bts_section('Mobile share target', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1', 'pwa_share_target_enabled' => '1'], 'accounts' => ['reader' => 'commenter']]);
    $info = bts_site($site);
    $posts = static fn(): int => (int)bts_run($site, "bts_out((int)\$pdo->query('SELECT COUNT(*) FROM `' . \$prefix . 'posts`')->fetchColumn());");
    // The share target's hits in the shared store, by client key.
    $state = static fn(string $site): array => (array)bts_run($site, <<<'PHP'
        $stmt = $pdo->query('SELECT key_one, COUNT(*) FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target' GROUP BY key_one");
        bts_out($stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        PHP);
    $shared = ['title' => 'Field notes', 'text' => 'Low tide at dawn.', 'url' => 'https://example.com/tide'];
    $expected = "Field notes\n\nLow tide at dawn.\n\nhttps://example.com/tide";

    $visitor = [];
    $manifest = json_decode(bts_request($site, '/manifest.php', $visitor)['body'], true);
    $target = (array)($manifest['share_target'] ?? []);
    bts_check(str_ends_with((string)($target['action'] ?? ''), 'admin/share-target.php') && ($target['method'] ?? '') === 'POST'
        && ($target['enctype'] ?? '') === 'application/x-www-form-urlencoded' && (array)($target['params'] ?? []) === ['title' => 'title', 'text' => 'text', 'url' => 'url'],
        'The manifest names the share target: a POST of title, text and url (' . bts_show($target) . ')');

    // A share from a signed-out phone leads to sign-in, which returns to the share.
    $phone = [];
    $share = bsw_share($site, $phone, $shared);
    bts_check($share['status'] === 302 && str_contains(urldecode($share['location']), '/admin/login.php?return_to=/admin/share-target.php?pending='),
        'A signed-out share leads to sign-in, to return to the share (' . $share['location'] . ')');
    parse_str((string)parse_url($share['location'], PHP_URL_QUERY), $query);
    $back = (string)($query['return_to'] ?? '');
    $carried = array_values(array_filter($shared, static fn(string $value): bool => str_contains(urldecode(urldecode($share['location'])), $value)));
    bts_check(parse_url($share['location'], PHP_URL_PATH) === '/admin/login.php' && array_keys($query) === ['return_to'] && preg_match('#^/admin/share-target\.php\?pending=[a-f0-9]{64}$#D', $back) === 1 && $carried === [],
        'The way back to a signed-out share is exactly /admin/share-target.php?pending= and a one-time token, with nothing that was shared (' . bts_show($query) . ')');
    $login = bts_request($site, '/admin/login.php?return_to=' . rawurlencode($back), $phone);
    $signIn = bts_request($site, '/admin/login.php', $phone, array_merge(bts_form_fields($login['body'], 'name="password"'), ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD]));
    bts_check($signIn['status'] === 302 && $signIn['location'] === $back, 'Signing in returns to the share (' . $signIn['location'] . ')');
    $taken = bts_request($site, $back, $phone);
    bts_check($taken['status'] === 302 && str_ends_with($taken['location'], '/?bms-shared=1') && bsw_composer(bts_request($site, '/?bms-shared=1', $phone)['body'])['ready'], 'The share then opens the Stream composer');

    // A signed-in owner's share opens the Stream composer with it, and stays
    // there until it is posted or discarded (Work 93), in each of the owner's
    // browsers (Work 94).
    $owner = bts_login($site);
    $discard = static function () use ($site, &$owner): string {
        $form = bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="composer_discard"');
        bts_request($site, '/admin/quick-post.php', $owner, $form);
        return (string)bsw_composer(bts_request($site, '/', $owner)['body'])['body'];
    };
    bts_check_same([bsw_composer(bts_request($site, '/', $owner)['body'])['body'], $discard()], [$expected, ''], 'The phone\'s share is in the composer of another browser too, and discarded there, it is gone:');
    $share = bsw_share($site, $owner, $shared);
    bts_check($share['status'] === 302 && str_ends_with($share['location'], '/?bms-shared=1'), 'A signed-in owner\'s share opens the Stream composer (' . $share['location'] . ')');
    $composer = bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check_same($composer['body'], $expected, 'The composer');
    bts_check($composer['ready'], 'The composer says the shared content is ready');
    $again = bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check($again['body'] === $expected && !$again['ready'], 'The shared content stays in the composer, which says once that it is ready');
    bts_check_same($discard(), '', 'Discarded, the composer');

    // What a share holds is cleaned.
    bsw_share($site, $owner, ['title' => 'Low tide', 'text' => "Low tide at dawn.\x07 Read https://example.com/tide", 'url' => 'https://example.com/tide']);
    bts_check_same(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'], 'Low tide at dawn. Read https://example.com/tide',
        'A share whose text holds its title and address, and a control character,');
    $discard();
    bsw_share($site, $owner, ['text' => 'An address that is not a web page.', 'url' => 'ftp://example.com/tide']);
    bts_check_same(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'], 'An address that is not a web page.', 'A share with an address that is not http or https');
    $discard();
    // Text arrives as it was shared, and an address with letters outside
    // ASCII is written as a browser writes it (Work 78).
    bsw_share($site, $owner, ['text' => 'Use &lt;b&gt; for bold &amp; &nbsp;', 'url' => 'https://example.com/café/tide pool?q=ëtude#räk']);
    bts_check_same(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'], 'Use &lt;b&gt; for bold &amp; &nbsp;', 'A share with a space in its address keeps its text as it was shared, without the address');
    $discard();
    bsw_share($site, $owner, ['text' => 'Use &lt;b&gt; for bold', 'url' => 'https://example.com/café/tide?q=ëtude&r=%C3%A9#räk']);
    bts_check_same(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'], "Use &lt;b&gt; for bold\n\nhttps://example.com/caf%C3%A9/tide?q=%C3%ABtude&r=%C3%A9#r%C3%A4k", 'A share with entities in its text and letters outside ASCII in its address');
    $discard();
    if (function_exists('idn_to_ascii')) {
        bsw_share($site, $owner, ['url' => 'http://user@münchen.example:8080/straße']);
        bts_check_same(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'], 'http://user@xn--mnchen-3ya.example:8080/stra%C3%9Fe', 'An address with such letters in its host');
        $discard();
    } else {
        bts_skip('A shared address with letters outside ASCII in its host', 'PHP has no intl extension to write it with');
    }
    $sameSite = bsw_share($site, $owner, $shared, ['Origin: ' . $info['origin']]);
    bts_check($sameSite['status'] === 302 && str_ends_with($sameSite['location'], '/?bms-shared=1'), 'A share from the site itself is taken');
    bts_request($site, '/?bms-shared=1', $owner);
    $discard();
    bts_check($posts() === 0, 'No share was published or saved as a post');

    // Requests the share target refuses.
    $foreign = bsw_share($site, $owner, $shared, ['Origin: https://elsewhere.example']);
    bts_check($foreign['status'] === 403, 'A share from another site is refused (HTTP ' . $foreign['status'] . ')');
    $crossSite = bsw_share($site, $owner, $shared, ['Sec-Fetch-Site: cross-site']);
    bts_check($crossSite['status'] === 403, 'A share a browser marks as cross-site is refused (HTTP ' . $crossSite['status'] . ')');
    bts_check(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'] === '', 'A refused share leaves nothing for the composer');
    $get = bts_request($site, '/admin/share-target.php', $owner);
    bts_check($get['status'] === 405 && bts_header($get, 'Allow') === 'GET, POST', 'A request that is not a share answers 405 with Allow: GET, POST');

    // What is shared is read from a POST's body only, never from the address.
    $address = '/admin/share-target.php?' . http_build_query($shared);
    $getShare = bts_request($site, $address, $owner);
    bts_check($getShare['status'] === 405, 'A GET with title, text and url in its address is not a share (HTTP ' . $getShare['status'] . ')');
    $pendingGet = bts_request($site, '/admin/share-target.php?pending=1&' . http_build_query($shared), $owner);
    $home = bts_request($site, '/', $owner);
    bts_check($pendingGet['status'] === 302 && !str_contains($pendingGet['location'], 'bms-shared') && str_contains(bsw_flash($home['body']), 'What was shared is no longer waiting'),
        'The return to a share takes nothing from title, text and url in its address');
    $postAddress = bts_request($site, $address, $owner, []);
    $home = bts_request($site, '/', $owner);
    bts_check($postAddress['status'] === 302 && !str_contains($postAddress['location'], 'bms-shared') && str_contains(bsw_flash($home['body']), 'No shared text or URL was received.'),
        'A share POSTed with an empty body takes nothing from title, text and url in its address');
    bts_check(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'] === '', 'Nothing in an address reaches the composer');
    $empty = bsw_share($site, $owner, ['title' => ' ', 'text' => '', 'url' => 'not an address']);
    $home = bts_request($site, '/', $owner);
    bts_check($empty['status'] === 302 && str_contains(bsw_flash($home['body']), 'No shared text or URL was received.'), 'A share with nothing in it says so');
    $reader = bts_login($site, 'reader');
    $commenter = bsw_share($site, $reader, $shared);
    bts_check($commenter['status'] === 403, 'A commenter cannot share to the composer (HTTP ' . $commenter['status'] . ')');

    // The share target off.
    bts_run($site, "bms_set_setting('pwa_share_target_enabled', '0');\nbts_out(true);");
    $off = bsw_share($site, $owner, $shared);
    $home = bts_request($site, '/', $owner);
    bts_check($off['status'] === 302 && !str_contains($off['location'], 'bms-shared') && str_contains(bsw_flash($home['body']), 'Mobile share target is disabled'),
        'With the share target off, a share is refused and the owner is told why');
    bts_check(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'] === '', 'With the share target off, nothing reaches the composer');
    bts_run($site, "bms_set_setting('pwa_share_target_enabled', '1');\nbts_out(true);");

    // A client that shares too often: 30 shares in five minutes, then no more.
    bts_run($site, <<<'PHP'
        $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
        bts_out(true);
        PHP);
    $taken = 0;
    for ($attempt = 1; $attempt <= 31; $attempt++) {
        $share = bsw_share($site, $owner, $shared);
        if (str_ends_with($share['location'], '/?bms-shared=1')) {
            $taken++;
        }
    }
    $home = bts_request($site, '/', $owner);
    bts_check($taken === 30 && !str_ends_with($share['location'], '/?bms-shared=1') && str_contains(bsw_flash($home['body']), 'Too many mobile share attempts.'),
        'The share target takes 30 shares from one client in five minutes, then refuses the next and says why (' . $taken . ' taken)');

    // The hits are kept on the server, under a hash of the client's address
    // made with the site's salt.
    $clients = $state($site);
    $client = (string)(array_key_first($clients) ?? '');
    $stored = (string)bts_run($site, <<<'PHP'
        bts_out(json_encode($pdo->query('SELECT * FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'")->fetchAll()));
        PHP);
    bts_check(count($clients) === 1 && preg_match('/^[a-f0-9]{64}$/D', $client) === 1 && (int)($clients[$client] ?? 0) === 31
        && !in_array($client, [hash('sha256', '127.0.0.1'), hash('sha256', '127.0.0.1|share-target|')], true) && !str_contains($stored, '127.0.0.1'),
        'The server keeps the client\'s 31 attempts under a hash, never under its address');
    $other = bsw_share($site, $owner, $shared, [], ['bind' => '127.0.0.2']);
    bts_request($site, '/?bms-shared=1', $owner);
    bts_check(str_ends_with($other['location'], '/?bms-shared=1') && count($state($site)) === 2, 'A share from another client is taken and counted on its own (' . count($state($site)) . ' clients)');
    $second = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1', 'pwa_share_target_enabled' => '1']]);
    $secondOwner = bts_login($second);
    bsw_share($second, $secondOwner, $shared);
    $secondClients = array_keys($state($second));
    bts_site_stop($second);
    bts_check(count($secondClients) === 1 && $secondClients[0] !== $client, 'Another site, with its own salt, names the same client by another hash');

    // Hits past their five minutes are removed by a later hit.
    bts_run($site, <<<'PHP'
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "throttle_hits` (bucket, key_one, hit_at, expires_at) VALUES ('share_target', :key, UTC_TIMESTAMP() - INTERVAL 400 SECOND, UTC_TIMESTAMP() - INTERVAL 100 SECOND)");
        for ($index = 0; $index < 5; $index++) {
            $insert->execute(['key' => hash('sha256', 'bsw-expired-' . $index)]);
        }
        bts_out(true);
        PHP);
    bts_check(count($state($site)) === 7, 'Five hits past their five minutes are in place');
    $share = bsw_share($site, $owner, $shared, [], ['bind' => '127.0.0.3']);
    bts_request($site, '/?bms-shared=1', $owner);
    $after = $state($site);
    bts_check(str_ends_with($share['location'], '/?bms-shared=1') && count($after) === 3 && (int)($after[$client] ?? 0) === 31,
        'The next share removes them and keeps the hits still counted (' . count($after) . ' clients)');
    bts_check($posts() === 0, 'Still no share was published or saved as a post');
});

bts_section('App icons without an image library', static function () use ($source): void {
    // The server cannot resize images: no GD loader or writer, no Imagick.
    // GD's functions can be disabled, but a loaded Imagick class cannot, so
    // the server's PHP reads its scanned ini files without the one that
    // loads Imagick.
    $settings = ['disable_functions=imagecreatefromjpeg,imagecreatefrompng,imagecreatefromgif,imagecreatefromwebp,imagecreatetruecolor,imagecopyresampled,imagepng'];
    $scan = bts_temp_dir('ini');
    foreach (array_filter(array_map('trim', explode(',', (string)php_ini_scanned_files()))) as $file) {
        if (preg_match('/^\s*extension\s*=\s*["\']?(?:[^"\'\s]*\/)?imagick(?:\.so)?["\']?\s*$/mi', (string)file_get_contents($file)) !== 1) {
            copy($file, $scan . '/' . basename($file));
        }
    }
    $environment = ['PHP_INI_SCAN_DIR' => $scan];
    $library = bts_capture([PHP_BINARY, '-d', $settings[0], '-r', 'echo class_exists("Imagick") ? "Imagick" : (function_exists("imagecreatetruecolor") ? "GD" : "none");'], null, 60, array_merge(getenv(), $environment));
    if (trim($library['stdout']) !== 'none') {
        bts_skip('App icons without an image library', 'PHP keeps ' . trim($library['stdout'] . $library['stderr']) . ' even without the scanned ini file that loads Imagick, so no server without an image library can be started here');
        return;
    }
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1'], 'php_ini' => $settings, 'environment' => $environment]);
    $root = bts_site($site)['root'];
    // The Site Identity favicon: a JPEG, 300 by 200.
    $image = imagecreatetruecolor(300, 200);
    imagefilledrectangle($image, 0, 0, 299, 199, imagecolorallocate($image, 200, 120, 40));
    @mkdir($root . '/media/site', 0700, true);
    imagejpeg($image, $root . '/media/site/identity.jpg');
    bts_run($site, "bms_set_setting('site_favicon_path', 'media/site/identity.jpg');\nbts_out(true);");

    $visitor = [];
    $manifest = json_decode(bts_request($site, '/manifest.php', $visitor)['body'], true);
    $icons = (array)($manifest['icons'] ?? []);
    $icon = (array)($icons[0] ?? []);
    $src = (string)($icon['src'] ?? '');
    bts_check(count($icons) === 1 && preg_match('#^/media/site/identity\.jpg\?v=[0-9a-f]{16}$#D', $src) === 1,
        'Without GD or Imagick, the manifest\'s app icon is the Site Identity favicon itself, at a versioned address (' . bts_show($icons) . ')');
    bts_check(($icon['type'] ?? '') === 'image/jpeg' && ($icon['sizes'] ?? '') === '300x200' && ($icon['purpose'] ?? '') === 'any',
        'The icon names the favicon\'s own type and size, image/jpeg 300x200, for any purpose, not maskable');
    $served = bts_request($site, $src !== '' ? $src : '/manifest.php', $visitor);
    bts_check($served['status'] === 200 && $served['body'] === file_get_contents($root . '/media/site/identity.jpg'), 'The icon\'s address serves the favicon');
    preg_match_all('/<link\b[^>]*\brel="apple-touch-icon"[^>]*>/', bts_request($site, '/', $visitor)['body'], $touch);
    $touchIcons = array_map(static fn(string $tag): string => (string)(bts_attributes($tag)['href'] ?? ''), $touch[0]);
    bts_check(count($touchIcons) === 1 && preg_match('#^/media/site/identity\.jpg\?v=[0-9a-f]{16}$#D', $touchIcons[0]) === 1 && $touchIcons[0] === $src,
        'The page\'s Apple touch icon is the favicon too, at the same address (' . implode(', ', $touchIcons) . ')');
});

bts_section('The app icon kept for a year, and a favicon too large for one', static function () use ($source): void {
    // PHP has 64 MB, so a favicon of 9 megapixels is too large to open.
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1'], 'php_ini' => ['memory_limit=64M']]);
    $root = bts_site($site)['root'];
    $visitor = [];
    $bonumark = static fn(int $size): string => (string)file_get_contents($root . '/assets/icons/bonumark-icon-' . $size . '.png');
    $icon = static function (int $size = 192) use ($site, &$visitor): array {
        return bts_request($site, '/pwa-icon.php?size=' . $size, $visitor);
    };
    $kept = static fn(array $answer): bool => bts_header($answer, 'Cache-Control') === 'public, max-age=31536000, immutable';
    $notKept = static fn(array $answer): bool => bts_header($answer, 'Cache-Control') === 'no-store';

    $none = $icon();
    bts_check($none['status'] === 200 && $none['body'] === $bonumark(192) && $notKept($none), 'With no favicon, the address gives the Bonumark icon, not kept (' . bts_header($none, 'Cache-Control') . ')');

    $owner = bts_login($site);
    $page = static function () use ($site, &$owner): array {
        return bts_request($site, '/admin/site-identity.php', $owner);
    };
    $upload = bts_temp_dir('icon-upload') . '/favicon.png';
    $image = imagecreatetruecolor(256, 256);
    imagefilledellipse($image, 128, 128, 200, 200, imagecolorallocate($image, 220, 60, 60));
    imagepng($image, $upload);
    $fields = bts_form_fields($page()['body'], 'name="favicon_action"');
    $fields['favicon_action'] = 'upload';
    $jar = $owner;
    $saved = bts_request($site, '/admin/site-identity.php', $jar, $fields, ['files' => ['site_favicon_file' => ['favicon.png', 'image/png', (string)file_get_contents($upload)]]]);
    bts_expect($saved['status'] === 302, 'The favicon is uploaded');
    $after = $page()['body'];
    bts_check(!str_contains($after, 'too large to be made into an app icon'), 'A favicon the server can use gets no warning');
    $own = $icon();
    bts_check($own['status'] === 200 && str_starts_with($own['body'], "\x89PNG") && $own['body'] !== $bonumark(192) && $kept($own), 'The site\'s own icon is kept for a year (' . bts_header($own, 'Cache-Control') . ')');

    // While the settings can't be read, the site doesn't know its favicon: no
    // icon goes out in its place.
    $prefix = bts_site($site)['prefix'];
    bts_pdo()->exec("RENAME TABLE `{$prefix}settings` TO `{$prefix}settings_away`");
    try {
        $down = $icon();
    } finally {
        bts_pdo()->exec("RENAME TABLE `{$prefix}settings_away` TO `{$prefix}settings`");
    }
    bts_check($down['status'] === 503 && bts_header($down, 'Retry-After') !== '' && !str_contains($down['body'], 'PNG') && str_contains(bts_header($down, 'Cache-Control'), 'no-store'), 'While the database can\'t be read, no icon goes out, and nothing is kept (HTTP ' . $down['status'] . ', ' . bts_header($down, 'Cache-Control') . ')');

    // The picked favicon becomes too large for the server's memory.
    $path = (string)bts_run($site, "bts_out((string)bms_setting('site_favicon_path'));");
    $large = imagecreatetruecolor(3000, 3000);
    imagepng($large, $root . '/' . $path);
    unset($large);
    foreach ([180, 192, 512] as $size) {
        $answer = $icon($size);
        bts_check($answer['status'] === 200 && $answer['body'] === $bonumark($size === 512 ? 512 : 192) && $notKept($answer), 'A favicon too large to open gives the Bonumark icon at ' . $size . ', not kept (HTTP ' . $answer['status'] . ', ' . bts_header($answer, 'Cache-Control') . ')');
    }
    $after = $page()['body'];
    bts_check(str_contains($after, 'This favicon is too large to be made into an app icon: 3000 × 3000 pixels'), 'Site Identity says so while the favicon stays picked');
    $fields = bts_form_fields($after, 'name="favicon_action"');
    $fields['favicon_action'] = 'select';
    $fields['site_favicon_media_id'] = (string)bts_run($site, "bts_out((string)bms_setting('site_favicon_media_id'));");
    $jar = $owner;
    $saved = bts_request($site, '/admin/site-identity.php', $jar, $fields);
    $flash = $saved['status'] === 302 ? bts_request($site, '/admin/site-identity.php', $jar)['body'] : '';
    bts_check(substr_count($flash, 'This favicon is too large to be made into an app icon') === 2, 'Site Identity says so when it is picked');

    // Where PHP has no limit, the favicon has the one uploads have, 512 MB
    // (Work 87): 8 bytes a pixel, less 8 MB, are 66 megapixels.
    $answers = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/appearance.php';
        require_once __DIR__ . '/_bonumark_stream/app/pwa.php';
        ini_set('memory_limit', '-1');
        $said = static fn(int $side): bool => bms_pwa_favicon_too_large(['mime' => 'image/png', 'width' => $side, 'height' => $side]);
        bts_out([$said(3000), $said(8000), $said(8200), $said(20000), bms_pwa_icon_megapixel_limit(), bms_pwa_favicon_too_large_message()]);
        PHP);
    bts_check_same($answers, [false, false, true, true, 66, ''], 'Without a limit of PHP\'s, a favicon of 64 megapixels is opened, and one of 67 is not');
});

bts_section('The app icons are drawn once and kept', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1']]);
    $root = bts_site($site)['root'];
    $folder = $root . '/_bonumark_stream/tmp/app-icons';
    $files = static function () use ($folder): array {
        clearstatcache();
        return array_map('basename', glob($folder . '/*') ?: []);
    };
    // A picture with nothing in its corners, where the background color shows.
    $favicon = static function (int $blue) use ($root): void {
        $image = imagecreatetruecolor(600, 600);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int)imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledellipse($image, 300, 300, 400, 400, (int)imagecolorallocate($image, 200, 40, $blue));
        imagepng($image, $root . '/media/site/identity.png');
        touch($root . '/media/site/identity.png', 1700000000 + $blue);
    };
    mkdir($root . '/media/site', 0700, true);
    $favicon(10);
    bts_run($site, "bms_set_setting('site_favicon_path', 'media/site/identity.png');\nbms_set_setting('pwa_background_color', '#102030');\nbts_out(true);");
    $visitor = [];
    $ask = static function (string $query) use ($site, &$visitor): array {
        return bts_request($site, '/pwa-icon.php?' . $query, $visitor);
    };
    /** An icon's size, its color in a corner, and in the middle. */
    $of = static function (array $answer): array {
        $image = $answer['status'] === 200 ? @imagecreatefromstring($answer['body']) : false;
        $color = static fn(int $at): string => sprintf('#%06x', (int)imagecolorat($image, $at, $at) & 0xffffff);
        return $image === false ? [] : [imagesx($image), $color(2), $color((int)(imagesx($image) / 2))];
    };
    $drawn = [$of($ask('size=180')), $of($ask('size=192')), $of($ask('size=512'))];
    bts_check_same($drawn, [[180, '#102030', '#c8280a'], [192, '#102030', '#c8280a'], [512, '#102030', '#c8280a']], 'Each size is drawn on the background color');
    $kept = $files();
    bts_check(count($kept) === 3 && preg_match('/^([a-f0-9]{16})-180\.png \1-192\.png \1-512\.png$/D', implode(' ', $kept)) === 1 && (fileperms($folder) & 0077) === 0 && (fileperms($folder . '/' . $kept[0]) & 0077) === 0, 'The three are kept in a private folder (' . implode(', ', $kept) . ')');
    bts_check(in_array(bts_request($site, '/_bonumark_stream/tmp/app-icons/' . ($kept[0] ?? ''), $visitor)['status'], [403, 404], true), 'No address leads to the files');

    // Another picture in the kept file's place shows whether one is drawn.
    $mark = imagecreatetruecolor(192, 192);
    imagefill($mark, 0, 0, (int)imagecolorallocate($mark, 1, 2, 3));
    imagepng($mark, $folder . '/' . ($kept[1] ?? 'x'));
    $marked = [192, '#010203', '#010203'];
    bts_check_same([$of($ask('size=192')), $of($ask('size=192&v=anything')), $of($ask('v[]=1&size=192&x=2')), $of($ask('size=77'))], [$marked, $marked, $marked, $marked], 'Asked for again, also with anything else in the address, the kept one is sent');
    bts_check(count($files()) === 3, 'and nothing else is kept');

    // Two that come together: one draws, and the other waits for it.
    array_map('unlink', glob($folder . '/*') ?: []);
    $lock = "'bms_app_icon_" . substr(hash('sha256', getenv('BMS_DB_NAME') . '|' . bts_site($site)['prefix']), 0, 24) . "'";
    $held = (int)bts_pdo()->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn();
    $sockets = [];
    for ($index = 0; $index < 2; $index++) {
        $address = bts_site($site)['address'];
        $sockets[$index] = stream_socket_client('tcp://' . $address);
        fwrite($sockets[$index], "GET /pwa-icon.php?size=512&n={$index} HTTP/1.0\r\nHost: {$address}\r\nConnection: close\r\n\r\n");
    }
    $waiting = 0;
    for ($try = 0; $try < 200 && $waiting < 2; $try++) {
        usleep(20000);
        $waiting = count(array_filter(bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC), static fn(array $row): bool => str_contains((string)($row['Info'] ?? $row['INFO'] ?? ''), "GET_LOCK('bms_app_icon_")));
    }
    $before = $files();
    bts_pdo()->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    $answers = array_map(static function ($socket): string {
        stream_set_timeout($socket, 30);
        return explode("\r\n\r\n", (string)stream_get_contents($socket), 2)[1] ?? '';
    }, $sockets);
    bts_check($held === 1 && $waiting >= 1 && $before === [] && $answers[0] !== '' && $answers[0] === $answers[1] && count($files()) === 1, 'Of requests that come together, one draws at a time, and all get the same icon (' . $waiting . ' waited)');

    bts_run($site, "bms_set_setting('pwa_background_color', '#a0b0c0');\nbts_out(true);");
    bts_check_same([$of($ask('size=192')), count($files())], [[192, '#a0b0c0', '#c8280a'], 1], 'With another background color it is drawn again, and the ones before it go');
    $favicon(90);
    bts_check_same([$of($ask('size=192')), $of($ask('size=180')), count($files())], [[192, '#a0b0c0', '#c8285a'], [180, '#a0b0c0', '#c8285a'], 2], 'So it is with another favicon');

    // The daily cleanup: one of an earlier favicon goes, the present ones stay however old.
    $sweep = static fn(): int => (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';\nrequire_once __DIR__ . '/_bonumark_stream/app/temporary-files.php';\nbts_out(bms_sweep_stale_temporary_files()['icon_files']);");
    copy($folder . '/' . $files()[0], $folder . '/0123456789abcdef-192.png');
    foreach ($files() as $file) {
        touch($folder . '/' . $file, time() - 90000);
    }
    bts_check_same([$sweep(), count($files()), in_array('0123456789abcdef-192.png', $files(), true)], [1, 2, false], 'The daily cleanup removes one of another favicon, and leaves the present ones');
    bts_run($site, "bms_set_setting('site_favicon_path', '');\nbts_out(true);");
    bts_check_same([$sweep(), $files()], [2, []], 'With no favicon it removes them all');

    // Where nothing can be kept.
    bts_run($site, "bms_set_setting('site_favicon_path', 'media/site/identity.png');\nbts_out(true);");
    rmdir($folder);
    file_put_contents($folder, 'in the way');
    bts_check_same($of($ask('size=192')), [192, '#a0b0c0', '#c8285a'], 'Where the folder can\'t be made, the icon is sent all the same');
    bts_check((int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'media`')->fetchColumn() === 0, 'Media has none of them');
});

/** Publish a Stream post with the composer, as the owner. */
function bsw_publish(string $site, array &$owner, string $slug, string $body): void
{
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => $body, 'stream_submit_action' => 'publish', 'stream_slug' => $slug]);
}

/** A post's status and text, by its slug. */
function bsw_post(string $site, string $slug): array
{
    // A trashed post's row holds its slug with a mark after it.
    return (array)bts_run($site, "\$stmt = \$pdo->prepare('SELECT status, content_body FROM `' . \$prefix . \"posts` WHERE slug = ? OR slug LIKE CONCAT(?, '~trash~%') ORDER BY id DESC LIMIT 1\");\n\$stmt->execute([\$arguments['slug'], \$arguments['slug']]);\n\$row = \$stmt->fetch(PDO::FETCH_ASSOC) ?: [];\nbts_out(['status' => (string)(\$row['status'] ?? ''), 'body' => trim((string)(\$row['content_body'] ?? ''))]);", ['slug' => $slug]);
}

bts_section('The Stream card in Chrome', static function () use ($source, $report, $browser): void {
    if (!$browser) {
        return; // the failed check above says why
    }
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    foreach (['card-keep', 'card-menu', 'card-edit', 'card-like', 'card-trash'] as $slug) {
        bsw_publish($site, $owner, $slug, 'A post for the card: ' . $slug . '.');
    }
    $cardProfile = sys_get_temp_dir() . '/bms-stream-card-profile-' . bin2hex(random_bytes(4));
    $run = bsw_browser('stream', $site, $report, $cardProfile, $owner, ['BMS_SW_STREAM' => (string)json_encode(['menu' => 'card-menu', 'edit' => 'card-edit', 'like' => 'card-like', 'trash' => 'card-trash', 'keep' => 'card-keep'])]);
    bts_remove_tree($cardProfile);
    $stream = (array)($run['stream'] ?? []);
    // A step that failed in Chrome names its error after its checks.
    $error = static fn(array $step): string => isset($step['error']) ? '; ' . $step['error'] : '';

    // The Post options menu.
    $menu = (array)($stream['menu'] ?? []);
    $toggle = (array)($menu['toggle'] ?? []);
    $toggleBox = (array)($toggle['box'] ?? []);
    bts_check(($menu['closed']['open'] ?? true) === false && ($menu['closed']['popoverVisible'] ?? true) === false, 'The Post options menu starts closed, its actions hidden');
    bts_check(in_array($toggle['style']['display'] ?? '', ['flex', 'inline-flex'], true) && ($toggle['style']['border-top-left-radius'] ?? '') === '999px' && (float)($toggleBox['height'] ?? 0) >= 24
        && (float)($toggleBox['width'] ?? 0) >= (float)($toggleBox['height'] ?? 0) && ($toggle['style']['list-style-type'] ?? '') === 'none' && in_array($toggle['marker']['content'] ?? '', ['""', 'none'], true)
        && ($toggle['style']['cursor'] ?? '') === 'pointer',
        'Its button has fully rounded ends and no disclosure marker (' . bts_show($toggle) . ')');
    $opened = (array)($menu['opened'] ?? []);
    $menuBox = (array)($opened['menuBox'] ?? []);
    $openToggle = (array)($opened['toggleBox'] ?? []);
    $popoverBox = (array)($opened['popoverBox'] ?? []);
    bts_check(($opened['open'] ?? false) === true && ($opened['popover']['position'] ?? '') === 'absolute'
        && (float)($popoverBox['y'] ?? 0) >= (float)($openToggle['y'] ?? 0) + (float)($openToggle['height'] ?? 0)
        && abs(((float)($popoverBox['x'] ?? 0) + (float)($popoverBox['width'] ?? 0)) - ((float)($menuBox['x'] ?? 0) + (float)($menuBox['width'] ?? 0))) < 1
        && (float)($popoverBox['width'] ?? 0) >= 160,
        'A click opens its actions as a panel below the button, aligned to its right edge (' . bts_show(['menu' => $menuBox, 'button' => $openToggle, 'panel' => $popoverBox, 'style' => $opened['popover'] ?? []]) . $error($menu) . ')');
    $items = (array)($opened['items'] ?? []);
    $rows = array_filter($items, static fn(array $item): bool => ($item['display'] ?? '') === 'flex' && abs((float)$item['width'] - (float)($opened['popoverInner'] ?? 0)) < 1 && (float)$item['height'] >= 40
        && in_array($item['textAlign'] ?? '', ['left', 'start'], true));
    bts_check(array_column($items, 'text') === ['Quick edit', 'Open full editor', 'Pin to Stream', 'Move to trash'] && count($rows) === 4,
        'Each action is a full-width row at least 40 pixels tall, its label at the left (' . bts_show($items) . $error($menu) . ')');
    $cardBox = (array)($opened['cardBox'] ?? []);
    bts_check($items !== [] && array_column($items, 'reached') === array_fill(0, count($items), true)
        && (float)($popoverBox['y'] ?? 0) + (float)($popoverBox['height'] ?? 0) > (float)($cardBox['y'] ?? INF) + (float)($cardBox['height'] ?? 0),
        'The open panel reaches past the bottom of its card, and nothing clips or covers it: a click at the middle of each action reaches that action (' . bts_show(['reached' => array_column($items, 'reached', 'text'), 'panel' => $popoverBox, 'card' => $cardBox]) . ')');
    bts_check(($menu['closedAgain']['open'] ?? true) === false && ($menu['closedAgain']['popoverVisible'] ?? true) === false, 'A second click closes the menu');

    // Quick edit.
    $quick = (array)($stream['quickEdit'] ?? []);
    bts_check(($quick['opened']['formVisible'] ?? false) === true && ($quick['opened']['contentVisible'] ?? true) === false && ($quick['opened']['menuOpen'] ?? true) === false
        && trim((string)($quick['opened']['text'] ?? '')) === 'A post for the card: card-edit.' && ($quick['opened']['focused'] ?? false) === true,
        'Quick edit closes the menu and shows the post\'s text in a form in place of the card\'s text, ready to type (' . bts_show($quick['opened'] ?? []) . $error($quick) . ')');
    bts_check(($quick['saved']['contentVisible'] ?? false) === true && ($quick['saved']['content'] ?? '') === 'Saved from the card in Chrome.' && ($quick['saved']['url'] ?? '') === bts_site($site)['base'] . '/',
        'Saving shows the new text in the card, on the same page (' . bts_show($quick['saved'] ?? []) . $error($quick) . ')');
    bts_check(bsw_post($site, 'card-edit') === ['status' => 'published', 'body' => 'Saved from the card in Chrome.'], 'The post stores the new text');

    // Like.
    $like = (array)($stream['like'] ?? []);
    $visitor = [];
    preg_match('#<article\b[^>]*data-stream-url="[^"]*/card-like/"[^>]*>.*?</article>#s', bts_request($site, '/', $visitor)['body'], $likedCard);
    $count = preg_match('/<button\b[^>]*data-like-count="(\d+)"/', $likedCard[0] ?? '', $countMatch) === 1 ? (int)$countMatch[1] : -1;
    bts_check(($like['before'] ?? []) === ['pressed' => 'false', 'count' => '0'] && ($like['after'] ?? []) === ['pressed' => 'true', 'count' => '1'] && $count === 1,
        'The like button records a like and shows it pressed, with one like (' . bts_show(['before' => $like['before'] ?? [], 'after' => $like['after'] ?? []]) . ', stored ' . $count . $error($like) . ')');

    // Move to trash.
    $trash = (array)($stream['trash'] ?? []);
    $question = 'Move this post to Trash? You can restore it from Admin.';
    bts_check(($trash['cancelled']['questions'] ?? []) === [$question] && ($trash['cancelled']['cardShown'] ?? false) === true && ($trash['cancelled']['requests'] ?? -1) === 0,
        'Move to trash asks first; cancelled, it sends nothing and the card stays (' . bts_show($trash['cancelled'] ?? []) . $error($trash) . ')');
    bts_check(($trash['accepted']['questions'] ?? []) === [$question] && ($trash['accepted']['requests'] ?? []) === ['POST'] && ($trash['accepted']['cardShown'] ?? true) === false && ($trash['accepted']['keepShown'] ?? false) === true
        && trim((string)($trash['accepted']['announcement'] ?? '')) === 'Post moved to Trash.' && ($trash['accepted']['url'] ?? '') === bts_site($site)['base'] . '/' && bsw_post($site, 'card-trash')['status'] === 'trash',
        'Accepted, the post moves to Trash, its card leaves the page, the others stay, and the page says so (' . bts_show($trash['accepted'] ?? []) . $error($trash) . ')');
    bts_site_stop($site);
});

bts_remove_tree($profile);
if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Service worker runtime test');
