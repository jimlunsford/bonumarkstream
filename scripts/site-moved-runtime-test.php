<?php
/**
 * A site that moved to another host or folder: HTTP regression test (Work 86F).
 *
 * The installer stores the site's address and folder. When the site moves,
 * Admin is open at one address and the stored one names another:
 * - Admin and its sign-in work at the address they are opened at, in another
 *   folder too, with their styles, links and cookies.
 * - General and System Check name both addresses, and General changes the
 *   stored one with the owner's current password.
 * - Nothing else takes the address from a request: pages, feeds, the sitemap
 *   and mailed links name the stored one until the owner changes it.
 * - Behind a proxy that takes the folder away, with the base path set by
 *   hand, the browser is at the stored folder, and nothing changes there.
 * - An Admin address typed while signed out leads through sign-in to that
 *   screen, on a site that moved and behind a proxy that takes a folder away
 *   or adds one (Work 93).
 *
 * Each site is installed in one place and its stored address set to another,
 * which is what a move leaves. A fake Sendmail program captures the mail.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS, and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * BMS_SITE_MOVED_TEST_SOURCE names another tree to run against.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SITE_MOVED_TEST_SOURCE') ?: dirname(__DIR__), '/');
$mail = bts_temp_dir('mail');
$sendmail = $mail . '/capture-sendmail';
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($mail) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

/** A site served in the folder $path whose stored address is $address with the folder $folder. */
function sm_site(string $path, string $address, string $folder, array $config = []): string
{
    global $source, $sendmail;
    $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => $config + [
        'base_url' => $address . $folder, 'base_path' => $folder, 'site_name' => 'Moved Site',
        'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Moved Site',
    ]]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'plain-post', 'title' => 'plain-post', 'description' => '', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'body' => 'A post about the harbor. ![Here](/old/media/2026/01/harbor.gif) ![Full](http://old.example/old/media/2026/01/harbor.gif)'], 'published', 'plain-post.md', $owner);
        bts_out(true);
        PHP);
    mkdir(bts_site($site)['root'] . '/media/2026/01', 0700, true);
    file_put_contents(bts_site($site)['root'] . '/media/2026/01/harbor.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
    return $site;
}

function sm_setting(string $site, string $key): ?string
{
    $row = bts_row($site, 'settings', 'setting_key = ?', [$key], 'setting_key ASC');
    return $row === [] ? null : (string)$row['setting_value'];
}

function sm_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** The addresses, without their paths, that $kind of page or mail names as the site's own. */
function sm_names(string $site, array $options = []): array
{
    global $mail;
    $jar = [];
    $body = static fn(string $path): string => (string)bts_request($site, $path, $jar, null, $options)['body'];
    $first = static fn(string $pattern, string $text): string => preg_match($pattern, $text, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES) : 'none';
    $found = [
        'canonical' => $first('#rel="canonical" href="([^"]*)/"#', $body('/')),
        'feed' => $first('#<link>([^<]*)/</link>#', $body('/feed.xml')),
        'sitemap' => $first('#<loc>([^<]*)/</loc>#', $body('/sitemap.xml')),
        'robots' => $first('#Sitemap: (\S+)/sitemap\.xml#', $body('/robots.txt')),
    ];
    $before = glob($mail . '/*.eml') ?: [];
    $page = bts_request($site, '/account.php?action=forgot', $jar, null, $options);
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'forgot_password', 'username_or_email' => 'owner'], $options);
    clearstatcache();
    $sent = array_values(array_diff(glob($mail . '/*.eml') ?: [], $before));
    $found['mail'] = $first('#(https?://[^\s]*)/account\.php\?action=reset#', $sent === [] ? '' : quoted_printable_decode((string)file_get_contents($sent[0])));
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'throttle_hits`');
    return $found;
}

function sm_all(string $address): array
{
    return ['canonical' => $address, 'feed' => $address, 'sitemap' => $address, 'robots' => $address, 'mail' => $address];
}

/** The System Check row $label, as "WARN message". */
function sm_check(string $site, array &$owner, string $label, array $options = []): string
{
    $html = (string)bts_request($site, '/admin/system-check.php', $owner, null, $options)['body'];
    return preg_match('#<span class="operation-risk-label [^"]*">([A-Z]+)</span>\s*<div><h3>' . preg_quote($label, '#') . '</h3><p>(.*?)</p>#s', $html, $match) === 1 ? $match[1] . ' ' . html_entity_decode($match[2], ENT_QUOTES) : 'missing';
}

/** Send General's form that takes the address it is open at. */
function sm_change(string $site, array &$owner, string $password, array $fields = [], array $options = []): array
{
    $general = bts_request($site, '/admin/settings.php', $owner, null, $options);
    if (!str_contains($general['body'], 'value="use_open_address"')) {
        return ['status' => 0, 'location' => '', 'body' => 'General offers no change.', 'headers' => []];
    }
    return bts_request($site, '/admin/settings.php', $owner, $fields + ['current_password' => $password] + bts_form_fields($general['body'], 'value="use_open_address"'), $options);
}

bts_section('A site opened at another host', static function (): void {
    $site = sm_site('', 'http://old.example', '');
    $here = bts_site($site)['base'];
    bts_check_same(sm_names($site), sm_all('http://old.example'), 'What pages, feeds and mail name, asked for at the new host');
    $owner = bts_login($site);
    $general = sm_text((string)bts_request($site, '/admin/settings.php', $owner)['body']);
    bts_check(str_contains($general, 'This page is open at ' . $here . ', and the site\'s address is http://old.example.'), 'General names both addresses');
    bts_check(!str_contains($general, 'ActivityPub is on.'), 'With ActivityPub off, General says nothing of followers');
    bts_check_same(sm_check($site, $owner, 'Site address'), 'WARN Admin is open at ' . $here . ', and the site\'s address is http://old.example. Links, the feeds, the sitemap and the links in the site\'s mail use the site\'s address. If the site moved here, change it in Admin → Settings → General.', 'System Check');
    bts_check(str_starts_with(sm_check($site, $owner, 'Public URL mode'), 'PASS '), 'System Check\'s Public URL mode asks the address Admin is open at, since the stored one answers nobody');
    bts_check_same(sm_names($site), sm_all('http://old.example'), 'What they name once the owner has looked at both screens');

    sm_change($site, $owner, 'wrong');
    bts_check_same(sm_setting($site, 'base_url'), 'http://old.example', 'The address after a wrong password');
    sm_change($site, $owner, BTS_OWNER_PASSWORD, ['open_address' => 'http://elsewhere.example']);
    bts_check_same(sm_setting($site, 'base_url'), 'http://old.example', 'The address after a form that names a third one');
    sm_change($site, $owner, BTS_OWNER_PASSWORD, [], ['headers' => ['Host: elsewhere.example']]);
    bts_check_same(sm_setting($site, 'base_url'), 'http://elsewhere.example', 'The address after the change at a third host');
    $changed = sm_change($site, $owner, BTS_OWNER_PASSWORD);
    bts_check($changed['status'] === 302 && str_contains(sm_text((string)bts_request($site, '/admin/settings.php', $owner)['body']), 'The site\'s address is now ' . $here . '.'), 'General says which address the site has now');
    bts_check_same([sm_setting($site, 'base_url'), sm_setting($site, 'base_path')], [$here, ''], 'The stored address and folder');
    bts_check_same(sm_names($site), sm_all($here), 'What pages, feeds and mail name then');
    bts_check_same(sm_check($site, $owner, 'Site address'), 'PASS The site\'s address is ' . $here . '.', 'System Check then');
    bts_site_stop($site);
});

bts_section('Only the owner, in Admin, changes the address', static function (): void {
    $site = sm_site('', 'https://old.example', '');
    $jar = [];
    $fields = ['action' => 'use_open_address', 'open_address' => bts_site($site)['base'], 'current_password' => BTS_OWNER_PASSWORD];
    foreach (['/', '/admin/', '/admin/login.php', '/admin/settings.php', '/account.php'] as $path) {
        bts_request($site, $path, $jar);
    }
    bts_request($site, '/admin/settings.php', $jar, $fields);
    bts_check_same(sm_setting($site, 'base_url'), 'https://old.example', 'The address after a visitor\'s requests, and the form sent without a sign-in');
    $owner = bts_login($site);
    bts_request($site, '/admin/settings.php', $owner, $fields);
    bts_check_same(sm_setting($site, 'base_url'), 'https://old.example', 'The address after the owner\'s form without its token');
    $general = sm_text((string)bts_request($site, '/admin/settings.php', $owner)['body']);
    bts_check(str_contains($general, 'the new address starts with http. If the site has HTTPS here, open Admin over HTTPS first.'), 'Where the page isn\'t open over HTTPS, General says what that means');
    $general = (string)bts_request($site, '/admin/settings.php', $owner, null, ['headers' => ['Host: old.example']])['body'];
    bts_check(str_contains($general, 'name="site_name"') && !str_contains($general, 'use_open_address'), 'Opened over http at its own host, a site whose address says https gets no offer');
    $general = (string)bts_request($site, '/admin/settings.php', $owner, null, ['headers' => ['Host: OLD.example:443']])['body'];
    bts_check(str_contains($general, 'name="site_name"') && !str_contains($general, 'use_open_address'), 'Nor where a proxy names the port of https');
    $general = (string)bts_request($site, '/admin/settings.php', $owner, null, ['headers' => ['Host: old.example/"><b>']])['body'];
    bts_check(str_contains($general, 'name="site_name"') && !str_contains($general, 'use_open_address'), 'Nor where the request names no host that could be one');
    bts_site_stop($site);
});

bts_section('A site that moved out of its folder', static function (): void {
    $site = sm_site('', 'http://old.example', '/old');
    $here = bts_site($site)['base'];
    $jar = [];
    $response = bts_request($site, '/admin/', $jar);
    bts_check_same($response['location'], '../admin/login.php', 'Admin leads to its sign-in in the same folder');
    $login = (string)bts_request($site, '/admin/login.php', $jar)['body'];
    preg_match_all('#<(?:link rel="stylesheet" href|script src)="([^"]*)"#', $login, $found);
    $statuses = array_map(static fn(string $url): string => str_starts_with($url, '../assets/') ? (string)bts_request($site, substr(html_entity_decode($url), 2), $jar)['status'] : $url, $found[1]);
    bts_check(count($statuses) > 3 && array_unique($statuses) === ['200'], 'The sign-in page\'s styles and scripts are there (' . bts_show(array_values(array_unique($statuses))) . ')');
    $sent = bts_request($site, '/admin/login.php', $jar, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD] + bts_form_fields($login, 'name="username"'), ['headers' => ['Referer: ' . $here . '/admin/login.php']]);
    bts_check($sent['status'] === 302 && $sent['location'] === '../admin/', 'Signing in leads into Admin (' . $sent['location'] . ')');
    bts_check(preg_match('#bms_session_root=[^;]+; path=/;#', implode("\n", bts_set_cookies($sent))) === 1, 'The session\'s cookie is for the folder the browser is in (' . bts_show(bts_set_cookies($sent)) . ')');
    foreach (['/admin/', '/admin/content.php', '/admin/edit.php?id=1', '/admin/media.php', '/admin/settings.php'] as $path) {
        $page = bts_request($site, $path, $jar);
        preg_match_all('#(?:href|src|action)="((?:\.\./|/)?(?:old/)?(?:admin|assets)/[^"\#]*)#', (string)$page['body'], $links);
        $wrong = array_filter($links[1], static fn(string $url): bool => !str_starts_with($url, '../'));
        bts_check($page['status'] === 200 && count($links[1]) > 10 && $wrong === [], $path . ' links to Admin and its files in the same folder (' . count($links[1]) . ' links, ' . bts_show(array_values($wrong)) . ')');
    }
    bts_check_same(sm_names($site), sm_all('http://old.example/old'), 'What pages, feeds and mail name meanwhile');
    bts_check(str_contains(sm_check($site, $jar, 'Site address'), 'Admin is open at ' . $here . ', and the site\'s address is http://old.example/old.'), 'System Check names both addresses');
    sm_change($site, $jar, BTS_OWNER_PASSWORD);
    bts_check_same([sm_setting($site, 'base_url'), sm_setting($site, 'base_path')], [$here, ''], 'The stored address and folder after the change');
    $general = bts_request($site, '/admin/settings.php', $jar);
    bts_check($general['status'] === 200 && str_contains((string)$general['body'], 'href="/admin/settings.php"') && !str_contains((string)$general['body'], 'use_open_address'), 'The owner is still signed in, and Admin has its own addresses again');
    bts_check_same(sm_names($site), sm_all($here), 'What pages, feeds and mail name then');
    $none = [];
    preg_match_all('#<img[^>]*src="([^"]*harbor\.gif)"#', (string)bts_request($site, '/stream/plain-post/', $none)['body'], $images);
    bts_check_same($images[1], ['/media/2026/01/harbor.gif', '/media/2026/01/harbor.gif'], 'The images a post names with the old folder, and with the old address,');
    bts_site_stop($site);
});

bts_section('Another site at the address above', static function (): void {
    // Stored in /old, open at the root, where another Bonumark left a
    // remembered device's cookie.
    $site = sm_site('', 'http://old.example', '/old');
    $other = ['bms_remember' => str_repeat('a', 24) . ':' . str_repeat('b', 64)];
    $jar = $other;
    $login = (string)bts_request($site, '/admin/login.php', $jar)['body'];
    $sent = bts_request($site, '/admin/login.php', $jar, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD] + bts_form_fields($login, 'name="username"'), ['headers' => ['Referer: ' . bts_site($site)['origin'] . '/admin/login.php']]);
    bts_check_same($sent['location'], '../admin/', 'With its cookie in the browser, signing in leads to');
    $jar += $other;
    bts_check_same(bts_request($site, '/admin/', $jar)['status'], 200, 'Admin, typed after');
    bts_site_stop($site);

    // Moved from the root into /blog, with another Admin at the root.
    $site = sm_site('/blog', 'http://old.example', '');
    $owner = bts_login($site);
    bts_request($site, '/admin/', $owner, null, ['headers' => ['Referer: ' . bts_site($site)['origin'] . '/admin/index.php', 'Accept: text/html']]);
    bts_check(str_contains((string)bts_request($site, '/admin/settings.php', $owner)['body'], 'href="../admin/settings.php"'), 'A link from another Admin at the root doesn\'t make Admin leave its folder for the rest of the session');
    bts_site_stop($site);
});

bts_section('A site that moved into a folder', static function (): void {
    $site = sm_site('/blog', 'http://old.example', '');
    $here = bts_site($site)['base'];
    $jar = [];
    $response = bts_request($site, '/admin/settings.php', $jar);
    bts_check_same($response['location'], '../admin/login.php?return_to=..%2Fadmin%2Fsettings.php', 'Admin leads to its sign-in, and back');
    // A page at the host's root links to it. Over http, browsers don't name the kind of request.
    $response = bts_request($site, '/admin/', $jar, null, ['headers' => ['Referer: ' . bts_site($site)['origin'] . '/', 'Accept: text/html,application/xhtml+xml']]);
    bts_check(str_starts_with($response['location'], '../admin/login.php'), 'So does a link to it on another page of the host (' . $response['location'] . ')');
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    bts_check_same(bts_request($site, '/admin/settings.php', $owner)['status'], 200, 'Signed in, General');
    $content = (string)bts_request($site, '/admin/content.php?status=published', $owner)['body'];
    $pinned = bts_request($site, '/admin/pin.php', $owner, bts_form_fields($content, 'pin.php'));
    bts_check_same($pinned['location'], '../admin/content.php?status=published', 'Pin leads back to');
    $jar = $owner;
    $changed = sm_change($site, $owner, BTS_OWNER_PASSWORD);
    bts_check_same([sm_setting($site, 'base_url'), sm_setting($site, 'base_path')], [$here, '/blog'], 'The stored address and folder after the change');
    $cookie = 'bms_session_' . substr(hash('sha256', '/blog'), 0, 16);
    $lines = bts_show(bts_set_cookies($changed));
    bts_check(isset($owner[$cookie]) && str_contains($lines, 'path=/blog/') && str_contains($lines, 'bms_session_root=deleted') && preg_match('#bms_remember=deleted[^"]*path=/;.*bms_remember=[a-f0-9]{24}[^"]*path=/blog/;#', $lines) === 1, 'The browser gets a cookie for the new folder in place of its own (' . $lines . ')');
    bts_check_same(bts_request($site, '/admin/settings.php', $owner)['status'], 200, 'General, still signed in');
    $device = ['bms_remember' => (string)($owner['bms_remember'] ?? '')];
    bts_check_same(bts_request($site, '/admin/settings.php', $device)['status'], 200, 'General, from the remembered device after the browser was closed');
    unset($jar['bms_remember']);
    bts_check_same(bts_request($site, '/admin/settings.php', $jar)['status'], 302, 'General with the earlier session cookie');
    bts_check_same(sm_names($site), sm_all($here), 'What pages, feeds and mail name then');
    bts_site_stop($site);
});

bts_section('Behind a proxy that takes the folder away', static function (): void {
    // Visitors open http://stream.example/blog/, and the site gets / from the
    // proxy. Its base path was set by hand.
    $site = sm_site('', 'http://stream.example', '/blog');
    $at = static fn(string $from): array => ['headers' => ['Host: stream.example', 'Referer: http://stream.example' . $from]];
    $jar = [];
    $login = (string)bts_request($site, '/admin/login.php', $jar, null, ['headers' => ['Host: stream.example']])['body'];
    $sent = bts_request($site, '/admin/login.php', $jar, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD] + bts_form_fields($login, 'name="username"'), $at('/blog/admin/login.php'));
    bts_check($sent['location'] === '/blog/admin' && str_contains(bts_show(bts_set_cookies($sent)), 'path=/blog/'), 'Signing in there leads to the folder visitors see, with a cookie for it (' . $sent['location'] . ')');
    foreach ([$at('/blog/admin/'), ['headers' => ['Host: stream.example']], $at('/blog/')] as $options) {
        $general = (string)bts_request($site, '/admin/settings.php', $jar, null, $options)['body'];
        bts_check(str_contains($general, 'href="/blog/admin/settings.php"') && !str_contains($general, '../admin') && !str_contains($general, 'use_open_address'), 'General keeps that folder and offers no change');
    }
    bts_check_same(sm_check($site, $jar, 'Site address', $at('/blog/admin/')), 'PASS The site\'s address is http://stream.example/blog.', 'System Check');
    // A remembered device after the browser was closed, at an address typed.
    $login = [];
    $page = (string)bts_request($site, '/admin/login.php', $login, null, $at('/blog/admin/'))['body'];
    bts_request($site, '/admin/login.php', $login, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD, 'remember_me' => '1'] + bts_form_fields($page, 'name="username"'), $at('/blog/admin/login.php'));
    $back = ['bms_remember' => (string)($login['bms_remember'] ?? '')];
    $general = bts_request($site, '/admin/settings.php', $back, null, ['headers' => ['Host: stream.example']]);
    $lines = bts_show(bts_set_cookies($general));
    bts_check($general['status'] === 200 && str_contains((string)$general['body'], 'href="/blog/admin/settings.php"') && str_contains($lines, 'path=/blog/') && !str_contains($lines, 'path=/;'), 'A remembered device signs in there, and its cookies stay in that folder (' . $lines . ')');
    bts_site_stop($site);

    // The other way round: visitors open http://stream.example/, and the site
    // gets /app from the proxy.
    $site = sm_site('/app', 'http://stream.example', '');
    $jar = [];
    $login = (string)bts_request($site, '/admin/login.php', $jar, null, ['headers' => ['Host: stream.example']])['body'];
    $sent = bts_request($site, '/admin/login.php', $jar, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD] + bts_form_fields($login, 'name="username"'), $at('/admin/login.php'));
    bts_check_same($sent['location'], '/admin', 'Behind one that adds a folder, signing in leads to');
    $general = (string)bts_request($site, '/admin/settings.php', $jar, null, ['headers' => ['Host: stream.example']])['body'];
    bts_check(str_contains($general, 'href="/admin/settings.php"') && !str_contains($general, 'use_open_address'), 'General, typed once signed in, keeps the site\'s folder and offers no change');
    $general = (string)bts_request($site, '/admin/settings.php', $jar, null, $at('/app/admin/'))['body'];
    bts_check(str_contains($general, 'use_open_address'), 'Opened from an Admin page in the other folder, it offers it');
    bts_site_stop($site);
});

bts_section('An Admin address typed while signed out', static function (): void {
    // Where the browser is, the folder the server runs the site from, and the
    // one its address names.
    foreach (['On a site that moved to a folder' => ['/new', '/new', ''], 'Behind a proxy that takes the folder away' => ['/blog', '', '/blog'], 'Behind a proxy that adds a folder' => ['', '/app', ''], 'Where nothing changes the path' => ['/blog', '/blog', '/blog']] as $where => [$browser, $server, $stored]) {
        $site = sm_site($server, 'http://stream.example', $stored);
        $jar = [];
        // Asks for a path as the browser at $browser does, and returns the answer, with its Location as the path the browser goes to.
        $open = static function (string $path, string $from = '', ?array $form = null) use ($site, &$jar, $browser): array {
            $answer = bts_request($site, substr($path, strlen($browser)), $jar, $form, ['headers' => array_filter(['Host: stream.example', $from !== '' ? 'Referer: http://stream.example' . $from : ''])]);
            $to = $answer['location'];
            if (str_starts_with($to, '../')) {
                $folder = substr($path, 0, (int)strrpos(substr($path, 0, strcspn($path, '?')), '/'));
                $to = dirname($folder) . '/' . substr($to, 3);
            }
            return ['to' => str_replace('//', '/', $to)] + $answer;
        };
        $reached = [];
        foreach (['/admin/settings.php' => 200, '/admin/content.php?status=drafts&q=a%20b' => 200, '/admin/index.php' => 200, '/admin/' => 200] as $typed => $status) {
            $jar = [];
            $signIn = $open($browser . $typed);
            $page = $open($signIn['to']);
            $sent = $open($signIn['to'], $signIn['to'], ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD] + bts_form_fields($page['body'], 'name="username"'));
            $last = $open($sent['to'] === $browser . '/admin' ? $sent['to'] . '/' : $sent['to'], $signIn['to']);
            $reached[$typed] = [$page['status'], $sent['to'], $last['status']];
        }
        $dashboard = $browser === $stored || $server !== $browser ? $browser . '/admin' : $browser . '/admin/';
        bts_check_same($reached, ['/admin/settings.php' => [200, $browser . '/admin/settings.php', 200], '/admin/content.php?status=drafts&q=a%20b' => [200, $browser . '/admin/content.php?status=drafts&q=a%20b', 200],
            '/admin/index.php' => [200, $dashboard, 200], '/admin/' => [200, $dashboard, 200]], $where . ', what each typed address leads to after signing in');
        bts_site_stop($site);
    }
});

bts_section('With ActivityPub on', static function (): void {
    $site = sm_site('', 'https://old.example', '', ['activitypub_enabled' => '1']);
    $owner = bts_login($site);
    $page = (string)bts_request($site, '/admin/settings.php', $owner)['body'];
    bts_check(str_contains(sm_text($page), 'ActivityPub is on. Followers on other servers follow the site at its old address, and keep it'), 'General says that followers keep the old address');
    bts_check(str_contains($page, 'do first,</strong> and wait until it is sent.') && strpos($page, 'do first,</strong>') < strpos($page, '>Use this address</button>'), 'and, before the button, what to take down first');
    bts_site_stop($site);
});

bts_finish('Moved site test');
