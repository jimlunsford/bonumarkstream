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
 * The mobile share target (Work 62C), over HTTP: the manifest names it; a
 * share from a signed-out phone leads to sign-in, which returns to the
 * share; a signed-in owner's share opens the Stream composer with what was
 * shared, cleaned, once; a share is never published or saved as a post. A
 * commenter, a share from another site, a share with nothing in it, a
 * request that is not a share, and a share while the share target is off
 * are refused, and the share target refuses a client that shares too often.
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

/** Share $form to the share target from a phone: a POST with no token, sent as the share sheet sends it. */
function bsw_share(string $site, array &$cookies, array $form, array $headers = []): array
{
    return bts_request($site, '/admin/share-target.php', $cookies, $form, ['headers' => $headers]);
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
    $limits = $info['root'] . '/_bonumark_stream/tmp/share-target-rate-limits.json';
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
    bts_check($share['status'] === 302 && str_contains(urldecode($share['location']), '/admin/login.php?return_to=/admin/share-target.php?pending=1'),
        'A signed-out share leads to sign-in, to return to the share (' . $share['location'] . ')');
    $login = bts_request($site, '/admin/login.php?return_to=' . rawurlencode('/admin/share-target.php?pending=1'), $phone);
    $signIn = bts_request($site, '/admin/login.php', $phone, array_merge(bts_form_fields($login['body'], 'name="password"'), ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD]));
    bts_check($signIn['status'] === 302 && str_contains($signIn['location'], '/admin/share-target.php?pending=1'), 'Signing in returns to the share (' . $signIn['location'] . ')');

    // A signed-in owner's share opens the Stream composer with it, once.
    $owner = bts_login($site);
    $share = bsw_share($site, $owner, $shared);
    bts_check($share['status'] === 302 && str_ends_with($share['location'], '/?bms-shared=1'), 'A signed-in owner\'s share opens the Stream composer (' . $share['location'] . ')');
    $composer = bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check_same($composer['body'], $expected, 'The composer');
    bts_check($composer['ready'], 'The composer says the shared content is ready');
    $again = bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check($again['body'] === '' && !$again['ready'], 'The shared content fills the composer once');

    // What a share holds is cleaned.
    bsw_share($site, $owner, ['title' => 'Low tide', 'text' => "Low tide at dawn.\x07 Read https://example.com/tide", 'url' => 'https://example.com/tide']);
    bts_check_same(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'], 'Low tide at dawn. Read https://example.com/tide',
        'A share whose text holds its title and address, and a control character,');
    bsw_share($site, $owner, ['text' => 'An address that is not a web page.', 'url' => 'ftp://example.com/tide']);
    bts_check_same(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'], 'An address that is not a web page.', 'A share with an address that is not http or https');
    $sameSite = bsw_share($site, $owner, $shared, ['Origin: ' . $info['origin']]);
    bts_check($sameSite['status'] === 302 && str_ends_with($sameSite['location'], '/?bms-shared=1'), 'A share from the site itself is taken');
    bts_request($site, '/?bms-shared=1', $owner);
    bts_check($posts() === 0, 'No share was published or saved as a post');

    // Requests the share target refuses.
    $foreign = bsw_share($site, $owner, $shared, ['Origin: https://elsewhere.example']);
    bts_check($foreign['status'] === 403, 'A share from another site is refused (HTTP ' . $foreign['status'] . ')');
    $crossSite = bsw_share($site, $owner, $shared, ['Sec-Fetch-Site: cross-site']);
    bts_check($crossSite['status'] === 403, 'A share a browser marks as cross-site is refused (HTTP ' . $crossSite['status'] . ')');
    bts_check(bsw_composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'] === '', 'A refused share leaves nothing for the composer');
    $get = bts_request($site, '/admin/share-target.php', $owner);
    bts_check($get['status'] === 405 && bts_header($get, 'Allow') === 'GET, POST', 'A request that is not a share answers 405 with Allow: GET, POST');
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
    @unlink($limits);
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
    bts_check($posts() === 0, 'Still no share was published or saved as a post');
});

bts_remove_tree($profile);
if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Service worker runtime test');
