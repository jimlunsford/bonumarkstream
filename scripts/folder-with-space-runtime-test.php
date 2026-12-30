<?php
/**
 * An install in a folder whose name has a space (Works 69 and 77B).
 *
 * A browser sends a space in an address as %20, and matches a cookie's
 * path against the path as it sends it. In a disposable install in a
 * folder named "my blog", over HTTP and then in Chrome:
 *
 * - the cookies the install sets for its folder, the session's and the
 *   remembered device's, have the path /my%20blog/, as signing in with
 *   and without Remember this device sets them and as signing out deletes
 *   them;
 * - signing in opens the Dashboard, and the browser stays signed in across
 *   Admin pages, and with only its remembered device;
 * - signing out signs the browser out;
 * - a like is taken, and the like cookie keeps the path /;
 * - a save in the full editor deletes the post's autosave copies, on the
 *   server and in the browser, and the editor offers none after it. A key
 *   with other whitespace in it names no copy.
 *
 * An install at the root of its site, or in a folder whose name a browser
 * sends as it is, sets the same cookie paths as before, byte for byte.
 *
 * BMS_FOLDER_SPACE_TEST_SOURCE optionally selects the application tree to
 * test, and BMS_FOLDER_SPACE_REPORT a directory to keep the browser log and
 * results in. Requires Chrome and the playwright-core module (NODE_PATH),
 * and BMS_DB_* with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_FOLDER_SPACE_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_FOLDER_SPACE_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_FOLDER_SPACE_REPORT') : sys_get_temp_dir() . '/bms-folder-space-' . bin2hex(random_bytes(4));

/** The session cookie's name for an install in $folder, as bms_session_cookie_name() makes it. */
function fws_session_name(string $folder): string
{
    return $folder === '' ? 'bms_session_root' : 'bms_session_' . substr(hash('sha256', $folder), 0, 16);
}

/** The path each Set-Cookie line for $name in $response gives, in order, or '(none)' for a line without one. */
function fws_paths(array $response, string $name): array
{
    $paths = [];
    foreach (bts_set_cookies($response) as $line) {
        if (preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=/i', $line) === 1) {
            $paths[] = preg_match('/;\s*path=([^;]*)/i', $line, $match) === 1 ? $match[1] : '(none)';
        }
    }
    return $paths;
}

/** Whether every Set-Cookie line for $name in $response deletes the cookie, and there is one. */
function fws_deletes(array $response, string $name): bool
{
    $lines = array_values(array_filter(bts_set_cookies($response), static fn(string $line): bool => preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=/i', $line) === 1));
    foreach ($lines as $line) {
        if (preg_match('/^Set-Cookie:\s*[^=]+=(?:deleted)?;/i', $line) !== 1) {
            return false;
        }
    }
    return $lines !== [];
}

/** A response's status, and its error message when it failed. */
function fws_status(array $response): string
{
    return 'HTTP ' . $response['status'] . ($response['status'] >= 500 ? ', ' . trim(substr(strip_tags($response['body']), 0, 160)) : '');
}

/** Whether a page is an Admin page shown to a signed-in owner. */
function fws_signed_in(array $response): bool
{
    return $response['status'] === 200 && str_contains($response['body'], 'data-sign-out');
}

/** Sign out of the session in $jar, as the Admin's Logout page does; the response, or [] when the page offers no sign-out. */
function fws_sign_out(string $site, array &$jar): array
{
    $logout = bts_request($site, '/admin/logout.php', $jar);
    if ($logout['status'] !== 200 || !str_contains($logout['body'], 'name="csrf_token"')) {
        return [];
    }
    return bts_request($site, '/admin/logout.php', $jar, ['csrf_token' => bts_token($logout['body'])]);
}

/** Publish one Stream post, to like and to edit; its id. */
function fws_seed_post(string $site): int
{
    return (int)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "\nA post to like.\n";
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'A Post To Like', 'post-to-like', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/post-to-like.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
            ->execute([$owner, $body, hash('sha256', $body)]);
        bts_out((int)$pdo->lastInsertId());
        PHP);
}

/** The browser copies the next Admin page names as saved, to be deleted. */
function fws_saved_copies(string $site, array &$jar): array
{
    $page = bts_request($site, '/admin/content.php', $jar)['body'];
    return preg_match('/ data-saved-editor-copies="([^"]*)"/', $page, $match) === 1 ? (array)json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true) : [];
}

/**
 * Sign in, look at two Admin pages, and sign out, over HTTP, with and
 * without Remember this device, and like a post. Returns what each step
 * answered and the cookie paths it set.
 */
function fws_walk(string $site, string $folder): array
{
    $session = fws_session_name($folder);
    $seen = [];

    $signIn = bts_sign_in($site);
    $seen['sign in'] = fws_status($signIn['response']);
    $seen['sign in session paths'] = fws_paths($signIn['response'], $session);
    $seen['sign in remember paths'] = fws_paths($signIn['response'], 'bms_remember');
    $jar = $signIn['cookies'];
    $seen['pages'] = [];
    foreach (['/admin/', '/admin/content.php', '/admin/media.php'] as $path) {
        $seen['pages'][$path] = fws_signed_in(bts_request($site, $path, $jar));
    }
    $out = fws_sign_out($site, $jar);
    $seen['sign out'] = $out !== [] ? fws_status($out) : 'no sign-out';
    $seen['sign out session paths'] = $out !== [] ? fws_paths($out, $session) : [];
    $seen['sign out deletes session'] = $out !== [] && fws_deletes($out, $session);
    $seen['signed out'] = bts_request($site, '/admin/', $jar)['status'] === 302;

    $remembered = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    $seen['remembered sign in'] = fws_status($remembered['response']);
    $seen['remembered sign in session paths'] = fws_paths($remembered['response'], $session);
    $seen['remembered sign in remember paths'] = fws_paths($remembered['response'], 'bms_remember');
    // A browser with only the remembered-device cookie, which signs out of
    // the session the device opens.
    $device = ['bms_remember' => (string)($remembered['cookies']['bms_remember'] ?? '')];
    $seen['device signs in'] = $device['bms_remember'] !== '' && fws_signed_in(bts_request($site, '/admin/', $device));
    $last = (string)($device['bms_remember'] ?? '');
    $out = $seen['device signs in'] ? fws_sign_out($site, $device) : [];
    $seen['remembered sign out'] = $out !== [] ? fws_status($out) : 'no sign-out';
    $seen['remembered sign out remember paths'] = $out !== [] ? fws_paths($out, 'bms_remember') : [];
    $seen['remembered sign out deletes remember'] = $out !== [] && fws_deletes($out, 'bms_remember');
    $again = ['bms_remember' => $last];
    $seen['device signed out'] = $last !== '' && bts_request($site, '/admin/', $again)['status'] === 302;

    $likeJar = [];
    $like = bts_request($site, '/stream-like.php', $likeJar, ['slug' => 'post-to-like'], ['headers' => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']]);
    $likeData = json_decode($like['body'], true);
    $seen['like'] = fws_status($like) . (is_array($likeData) && ($likeData['ok'] ?? false) === true && ($likeData['data']['liked'] ?? false) === true ? ', liked' : ', not liked');
    $seen['like paths'] = fws_paths($like, 'bms_stream_like_key');
    return $seen;
}

bts_section('An install in a folder with a space, over HTTP', static function () use ($source): void {
    $folder = '/my blog';
    $site = bts_site_start(['source' => $source, 'path' => $folder]);
    $post = fws_seed_post($site);
    $seen = fws_walk($site, $folder);
    $path = '/my%20blog/';

    bts_check($seen['sign in'] === 'HTTP 302', 'Signing in without Remember this device signs in (' . $seen['sign in'] . ')');
    bts_check($seen['sign in session paths'] !== [] && array_unique($seen['sign in session paths']) === [$path], 'Signing in sets the session cookie with the path ' . $path . ' (' . implode(', ', $seen['sign in session paths']) . ')');
    bts_check(array_unique($seen['sign in remember paths']) === [$path], 'Signing in without Remember this device deletes any remembered-device cookie at the path ' . $path . ' (' . implode(', ', $seen['sign in remember paths']) . ')');
    bts_check($seen['pages'] !== [] && !in_array(false, $seen['pages'], true), 'The owner stays signed in across Admin pages (' . implode(', ', array_map(static fn(string $page, bool $in): string => $page . ($in ? ' signed in' : ' not signed in'), array_keys($seen['pages']), $seen['pages'])) . ')');
    bts_check($seen['sign out'] === 'HTTP 302' && $seen['sign out deletes session'] && array_unique($seen['sign out session paths']) === [$path], 'Signing out deletes the session cookie at the path ' . $path . ' (' . $seen['sign out'] . '; ' . implode(', ', $seen['sign out session paths']) . ')');
    bts_check($seen['signed out'], 'After signing out, the Admin asks the browser to sign in');
    bts_check($seen['remembered sign in'] === 'HTTP 302' && array_unique($seen['remembered sign in session paths']) === [$path], 'Signing in with Remember this device signs in, with the session cookie at the path ' . $path . ' (' . $seen['remembered sign in'] . '; ' . implode(', ', $seen['remembered sign in session paths']) . ')');
    bts_check($seen['remembered sign in remember paths'] === [$path], 'Signing in with Remember this device sets the remembered-device cookie with the path ' . $path . ' (' . implode(', ', $seen['remembered sign in remember paths']) . ')');
    bts_check($seen['device signs in'], 'With only its remembered-device cookie, the browser is signed in');
    bts_check($seen['remembered sign out'] === 'HTTP 302' && $seen['remembered sign out deletes remember'] && array_unique($seen['remembered sign out remember paths']) === [$path], 'Signing out deletes the remembered-device cookie at the path ' . $path . ' (' . $seen['remembered sign out'] . '; ' . implode(', ', $seen['remembered sign out remember paths']) . ')');
    bts_check($seen['device signed out'], 'After signing out, the remembered device no longer signs the browser in');
    bts_check($seen['like'] === 'HTTP 200, liked' && $seen['like paths'] === ['/'], 'A like is taken, and the like cookie keeps the path / (' . $seen['like'] . '; ' . implode(', ', $seen['like paths']) . ')');

    // The full editor keeps a copy on the server, and the save deletes it.
    $owner = bts_login($site);
    $editor = '/admin/edit.php?id=' . $post;
    $copies = static fn(): int => (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'autosaves`')->fetchColumn();
    $key = 'bonumark-autosave:/my blog/admin/edit.php:post:' . $post;
    $save = static function (string $text, string $sent) use ($site, &$owner, $editor): array {
        $form = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="body_markdown"');
        $kept = bts_request($site, '/admin/autosave.php', $owner, ['csrf_token' => $form['csrf_token'], 'key' => $form['autosave_key'], 'markdown' => $text, 'section' => 'published', 'post_id' => $form['post_id'] ?? '', 'title' => 'A Post To Like', 'slug' => 'post-to-like']);
        bts_expect($kept['status'] === 200, 'The editor keeps a copy on the server (HTTP ' . $kept['status'] . ')');
        $saved = bts_request($site, $editor, $owner, array_replace($form, ['body_markdown' => $text, 'autosave_key' => $sent === '' ? $form['autosave_key'] : $sent, 'stream_submit_action' => 'save']));
        return [$saved['status'], $form['autosave_key']];
    };
    [$status, $used] = $save('Text saved once.', '');
    bts_check($status === 302 && $used === $key && $copies() === 0, 'A save in the full editor deletes the copy the server kept (HTTP ' . $status . ', ' . $copies() . ' left, under ' . $used . ')');
    bts_check(in_array($key, fws_saved_copies($site, $owner), true), 'And the next Admin page has the browser delete its own');
    $offered = json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode($key), $owner)['body'], true);
    bts_check(($offered['ok'] ?? null) === true && array_key_exists('autosave', (array)$offered) && $offered['autosave'] === null, 'The editor is offered no copy after it');
    [$status] = $save('Text saved twice.', str_replace(' ', "\t", $key));
    bts_check($status === 302 && $copies() === 1 && fws_saved_copies($site, $owner) === [], 'A key with a tab in it names no copy (HTTP ' . $status . ', ' . $copies() . ' left)');
});

bts_section('An install at the root, or in a folder a browser sends as it is, keeps its cookie paths', static function () use ($source): void {
    foreach (['' => '/', '/blog' => '/blog/'] as $folder => $path) {
        $site = bts_site_start(['source' => $source, 'path' => $folder]);
        fws_seed_post($site);
        $seen = fws_walk($site, $folder);
        $where = $folder === '' ? 'At the root' : 'In ' . $folder;
        $lists = [$seen['sign in session paths'], $seen['sign in remember paths'], $seen['sign out session paths'], $seen['remembered sign in session paths'], $seen['remembered sign in remember paths'], $seen['remembered sign out remember paths']];
        $paths = array_merge(...$lists);
        bts_check($seen['sign in'] === 'HTTP 302' && $seen['remembered sign in'] === 'HTTP 302' && $seen['device signs in'] && $seen['signed out'] && $seen['device signed out'] && $seen['sign out deletes session'] && $seen['remembered sign out deletes remember'] && !in_array(false, $seen['pages'], true), $where . ', signing in with and without Remember this device, staying signed in across pages, and signing out work as before');
        bts_check(!in_array([], $lists, true) && array_unique($paths) === [$path], $where . ', every session and remembered-device cookie has the path ' . $path . ', as before (' . implode(', ', array_unique($paths)) . ')');
        bts_check($seen['like'] === 'HTTP 200, liked' && $seen['like paths'] === ['/'], $where . ', a like is taken, and the like cookie keeps the path / (' . $seen['like'] . ')');
        bts_site_stop($site);
    }

    // A folder of any character a browser sends as it is: the path is the
    // folder and a slash, as before. The characters a browser encodes are
    // controls, space, ", #, <, >, ?, `, {, } and every byte outside ASCII.
    $site = bts_site_start(['source' => $source, 'serve' => false]);
    $folders = ['/blog', '/sites/blog', '/Blog_2026.v1~draft', "/a!\$&'()*+-.:=@[]^_|b", '/%20already-encoded', '/blog/'];
    $other = '';
    foreach (range(0x21, 0x7e) as $byte) {
        if (!str_contains("\"#<>?`{}/,;", chr($byte))) {
            $other .= chr($byte);
        }
    }
    $folders[] = '/' . $other;
    $result = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/auth-remember.php';
        $cache = &bms_setting_cache();
        $paths = [];
        foreach ($arguments['folders'] as $folder) {
            $cache['base_path'] = $folder;
            $paths[$folder] = [bms_session_cookie_path(), bms_remember_cookie_path()];
        }
        $cache['base_path'] = '/my blog';
        $paths['/my blog'] = [bms_session_cookie_path(), bms_remember_cookie_path()];
        bts_out($paths);
        PHP, ['folders' => $folders]);
    $changed = [];
    foreach ($folders as $folder) {
        $before = rtrim('/' . trim($folder, '/'), '/') . '/';
        if (($result[$folder] ?? []) !== [$before, $before]) {
            $changed[] = $folder . ' gives ' . implode(' and ', (array)($result[$folder] ?? ['nothing']));
        }
    }
    bts_check($changed === [], 'A folder of characters a browser sends as they are gives the session and remembered-device cookies the folder and a slash as their path, as before' . ($changed !== [] ? ' (' . implode('; ', $changed) . ')' : ''));
    bts_check(($result['/my blog'] ?? []) === ['/my%20blog/', '/my%20blog/'], 'The folder /my blog gives both cookies the path /my%20blog/ (' . implode(' and ', (array)($result['/my blog'] ?? [])) . ')');
    bts_site_stop($site);
});

bts_section('An install in a folder with a space, in Chrome', static function () use ($source, $report, $keepReport): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }
    $folder = '/my blog';
    $site = bts_site_start(['source' => $source, 'path' => $folder]);
    $post = fws_seed_post($site);
    @mkdir($report, 0700, true);
    $log = $report . '/browser.log';
    $run = bts_command(['node', __DIR__ . '/folder-with-space-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report, fws_session_name($folder), (string)$post], $log, 120);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $steps = is_array($result['steps'] ?? null) ? $result['steps'] : [];
    $expected = ['sign in', 'pages', 'editor save', 'sign out', 'remembered sign in', 'remembered device', 'remembered sign out', 'like'];
    if (!bts_check($run['status'] === 0 && array_keys($steps) === $expected, 'Chrome completed every step' . ($run['timed_out'] ? ', and was stopped after 120 seconds' : '') . ' (' . implode(', ', array_keys($steps)) . ($result['error'] ?? '' ? '; ' . $result['error'] : '') . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }
    $path = '/my%20blog/';
    $cookieText = static fn(array $cookies): string => implode(', ', array_map(static fn(array $cookie): string => $cookie['name'] . ' at ' . $cookie['path'], $cookies));

    $signIn = $steps['sign in'] ?? [];
    bts_check(($signIn['status'] ?? 0) === 302 && ($signIn['signedIn'] ?? false) === true, 'Chrome signs in without Remember this device, to the Dashboard (HTTP ' . ($signIn['status'] ?? 'none') . ', ' . ($signIn['title'] ?? '') . ')');
    $cookies = (array)($signIn['cookies'] ?? []);
    bts_check(array_map(static fn(array $cookie): string => $cookie['name'] . ' ' . $cookie['path'], $cookies) === [fws_session_name($folder) . ' ' . $path], 'Chrome keeps only the session cookie, at the path ' . $path . ' (' . $cookieText($cookies) . ')');
    $pages = (array)($steps['pages'] ?? []);
    bts_check($pages !== [] && !in_array(false, $pages, true), 'Chrome stays signed in across Admin pages (' . implode(', ', array_map(static fn(string $page, bool $in): string => $page . ($in ? ' signed in' : ' not signed in'), array_keys($pages), $pages)) . ')');
    $save = $steps['editor save'] ?? [];
    $key = 'bonumark-autosave:/my blog/admin/edit.php:post:' . $post;
    bts_check(($save['kept'] ?? null) === [$key] && ($save['left'] ?? null) === [] && ($save['offered'] ?? true) === false, 'Once Chrome saves a post in the full editor, the copy it kept of the post is deleted, and the editor offers none (kept ' . bts_show($save['kept'] ?? null) . ', left ' . bts_show($save['left'] ?? null) . ')');
    $signOut = $steps['sign out'] ?? [];
    bts_check(($signOut['signedOut'] ?? false) === true && ($signOut['sessionKept'] ?? true) === false, 'Chrome signs out: the Admin then asks it to sign in, and the signed-in session cookie is gone');

    $remembered = $steps['remembered sign in'] ?? [];
    $cookies = (array)($remembered['cookies'] ?? []);
    bts_check(($remembered['status'] ?? 0) === 302 && ($remembered['signedIn'] ?? false) === true, 'Chrome signs in with Remember this device (HTTP ' . ($remembered['status'] ?? 'none') . ')');
    bts_check(array_map(static fn(array $cookie): string => $cookie['name'] . ' ' . $cookie['path'], $cookies) === ['bms_remember ' . $path, fws_session_name($folder) . ' ' . $path], 'Chrome keeps the remembered-device and session cookies, at the path ' . $path . ' (' . $cookieText($cookies) . ')');
    bts_check(($steps['remembered device']['signedIn'] ?? false) === true, 'In a new window with only the remembered-device cookie, Chrome is signed in');
    $remembered = $steps['remembered sign out'] ?? [];
    bts_check(($remembered['signedOut'] ?? false) === true && is_array($remembered['cookies'] ?? null) && !in_array('bms_remember', array_column($remembered['cookies'], 'name'), true), 'Chrome signs out, and the remembered-device cookie is gone (' . $cookieText((array)($remembered['cookies'] ?? [])) . ')');

    $like = $steps['like'] ?? [];
    bts_check(($like['status'] ?? 0) === 200 && ($like['pressed'] ?? '') === 'true' && ($like['count'] ?? '') === '1', 'Chrome likes a post (HTTP ' . ($like['status'] ?? 'none') . ', ' . ($like['count'] ?? 'no') . ' like)');
    bts_check(($like['likeCookiePath'] ?? '') === '/', 'The like cookie keeps the path / (' . ($like['likeCookiePath'] ?? 'none') . ')');
    $count = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'stream_likes`')->fetchColumn();
    bts_check($count === 1, 'The like is stored once (' . $count . ')');

    if (!$keepReport) {
        bts_remove_tree($report);
    }
});

bts_finish('Install folder with a space');
