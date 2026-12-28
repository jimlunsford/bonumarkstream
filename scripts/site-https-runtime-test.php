<?php
/**
 * A site that moved to HTTPS: HTTP regression test (Work 76).
 *
 * The installer stores the site's address with the scheme it was opened
 * with, so a site installed over http keeps an http address when it gets
 * HTTPS later. Two things follow it to https, apart from each other:
 *
 * - The account links the site mails, with their one-time tokens: a
 *   password reset, an account's verification, an email change's
 *   confirmation, and the account address in the notice of a change. They
 *   say https from the owner's first Admin page over HTTPS at the host the
 *   site's address names, whatever scheme the request that sends the mail
 *   used. Nobody else's request does that, and neither does one whose
 *   X-Forwarded-Proto comes from an address that is not a listed proxy, one
 *   at another host, or one where the address or the request names a port.
 * - The public addresses: canonical and share addresses, the feeds, the
 *   sitemap and robots.txt. They stay as they are until the owner changes
 *   the site's address in Admin → General, with the current password, over
 *   HTTPS at that host. Only its scheme changes.
 *
 * After the change, an address of the site stored with http in a post or a
 * media field is still the site's own: a player still plays it, an image
 * still points at the site's file, analytics still counts a page opened
 * over either scheme, and what v0.8.7's editor made of such an address is
 * worked out as v0.8.7 did.
 *
 * On disposable installs whose address names a host without a port, with
 * mail captured by a fake Sendmail program, reached through a listed proxy
 * that says which scheme the visitor used: one at the domain's root, one in
 * a folder, and one whose address names a port.
 *
 * BMS_SITE_HTTPS_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_SITE_HTTPS_TEST_SOURCE') ?: dirname(__DIR__), '/');
const SH_HOST = 'stream.example';
const SH_PASSWORD = 'Moved-Site-Passphrase-76';

// A fake Sendmail program captures every message as a file.
$mail = bts_temp_dir('mail');
$sendmail = $mail . '/capture-sendmail';
file_put_contents($sendmail, "#!/bin/sh\nn=\$(date +%s%N)\ncat > " . escapeshellarg($mail) . "/message-\$n.eml\nexit 0\n");
chmod($sendmail, 0700);

/** The text of each message captured so far, oldest first. */
function sh_mail(): array
{
    global $mail;
    clearstatcache();
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    return array_map(static function (string $file): string {
        $raw = (string)file_get_contents($file);
        return stripos($raw, 'Content-Transfer-Encoding: quoted-printable') !== false ? quoted_printable_decode($raw) : $raw;
    }, $files);
}

/** Every http or https address in the messages captured after the first $before, without its token. */
function sh_mailed_addresses(int $before): array
{
    $addresses = [];
    foreach (array_slice(sh_mail(), $before) as $text) {
        preg_match_all('#https?://[^\s,<>"]+#i', $text, $found);
        foreach ($found[0] as $address) {
            $addresses[] = preg_replace('/(token=)[0-9a-f]+/', '$1…', rtrim($address, '.')) ?? $address;
        }
    }
    return $addresses;
}

/** The options of a request at $host over $scheme, by a visitor of its own, through the listed proxy unless $bind names another address. */
function sh_at(string $scheme, string $host = SH_HOST, string $bind = ''): array
{
    static $visitor = 0;
    $visitor++;
    $headers = ['Host: ' . $host, 'X-Forwarded-Proto: ' . $scheme, 'X-Forwarded-For: 198.51.' . intdiv($visitor, 250) . '.' . ($visitor % 250 + 1)];
    return ['headers' => $headers] + ($bind !== '' ? ['bind' => $bind] : []);
}

/** A site whose address is $address, and its posts and accounts. */
function sh_site(string $source, string $address, string $sendmail, string $path = ''): string
{
    $site = bts_site_start(['source' => $source, 'path' => $path, 'config' => [
        'base_url' => $address . $path, 'base_path' => $path, 'site_name' => 'Moved Site',
        'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Moved Site Fixture',
        'trusted_proxies' => ['127.0.0.1'], 'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'analytics_enabled' => '1',
    ]]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $user = $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        foreach (['reader', 'writer', 'mover'] as $name) {
            $user->execute([$name, ucfirst($name), $name . '@example.test', password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        }
        $posts = [
            'plain-post' => ['body' => 'A post about the harbor.'],
            'own-player' => ['body' => 'Listen: [Harbor talk](' . $arguments['address'] . '/media/2026/01/talk.mp3) and [Elsewhere](http://other.example/talk.mp3).'],
            'own-image' => ['body' => 'Look: ![A lost photo](' . $arguments['address'] . '/media/2026/01/lost.jpg) and ![Another](http://other.example/media/2026/01/lost.jpg).'],
            'own-featured' => ['body' => 'A tour.', 'featured_media' => $arguments['address'] . '/recordings/tour.webm'],
        ];
        foreach ($posts as $slug => $post) {
            bms_upsert_database_content($post + ['slug' => $slug, 'title' => $slug, 'description' => '', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00'], 'published', $slug . '.md', $owner);
        }
        bts_out(true);
        PHP, ['password' => SH_PASSWORD, 'address' => $address . $path]);
    return $site;
}

/** Ask for a password reset for $username over $scheme and return the addresses mailed. */
function sh_reset(string $site, string $username, string $scheme, string $host = SH_HOST): array
{
    $options = sh_at($scheme, $host);
    $jar = [];
    $page = bts_request($site, '/account.php?action=forgot', $jar, null, $options);
    $before = count(sh_mail());
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'forgot_password', 'username_or_email' => $username], $options);
    return sh_mailed_addresses($before);
}

/** The value of a setting's row, or null when the site has none. */
function sh_setting(string $site, string $key): ?string
{
    $row = bts_row($site, 'settings', 'setting_key = ?', [$key], 'setting_key ASC');
    return $row === [] ? null : (string)$row['setting_value'];
}

/** Every address of the site itself in the pages, feeds and files visitors and readers get, by its scheme. */
function sh_public_schemes(string $site, string $host): array
{
    $found = [];
    foreach (['/', '/stream/plain-post/', '/feed.xml', '/stream/feed.xml', '/sitemap.xml', '/robots.txt'] as $path) {
        $jar = [];
        $body = html_entity_decode((string)bts_request($site, $path, $jar, null, sh_at('https', $host))['body'], ENT_QUOTES, 'UTF-8');
        // Only what the site writes itself: the posts' own text keeps its addresses.
        $body = preg_replace('#https?://[^\s"\'<>]*/(?:media|recordings)/[^\s"\'<>]*#i', '', $body) ?? $body;
        preg_match_all('#(https?)://' . preg_quote($host, '#') . '\b#i', $body, $match);
        foreach ($match[1] as $scheme) {
            $found[$path][strtolower($scheme)] = true;
        }
    }
    return array_map(static fn(array $schemes): string => implode(' and ', array_keys($schemes)), $found);
}

/** The text of a page, in one line. */
function sh_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

$http = 'http://' . SH_HOST;
$https = 'https://' . SH_HOST;
$site = sh_site($source, $http, $sendmail);

bts_section('Before the owner opens Admin over HTTPS, the site mails its http address, and nobody else changes that', static function () use ($site, $http): void {
    bts_check_same(sh_reset($site, 'reader', 'http'), [$http . '/account.php?action=reset&token=…'], 'A reset asked for over http');
    bts_check_same(sh_reset($site, 'reader', 'https'), [$http . '/account.php?action=reset&token=…'], 'A reset asked for over https');

    $visitor = [];
    foreach (['/', '/account.php', '/admin/', '/admin/login.php', '/admin/settings.php'] as $path) {
        bts_request($site, $path, $visitor, null, sh_at('https'));
    }
    $commenter = bts_login($site, 'reader', SH_PASSWORD, ['path' => '/account.php', 'request' => sh_at('https')]);
    $refused = bts_request($site, '/admin/settings.php', $commenter, null, sh_at('https'));
    bts_check($refused['status'] === 403, 'A commenter is refused Admin (HTTP ' . $refused['status'] . ')');
    bts_check_same(sh_setting($site, 'site_https_host'), null, 'After a visitor\'s and a commenter\'s requests over HTTPS, the site\'s record');

    // The owner, signed in, but not on an Admin page over HTTPS at the site's host.
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => sh_at('http')]);
    $tries = [
        'an Admin page over http' => ['/admin/', sh_at('http')],
        'an Admin page whose X-Forwarded-Proto comes from an address that is not a listed proxy' => ['/admin/', sh_at('https', SH_HOST, '127.0.0.2')],
        'an Admin page over HTTPS at another host' => ['/admin/', sh_at('https', 'www.stream.example')],
        'an Admin page over HTTPS at a host that only starts like the site\'s' => ['/admin/', sh_at('https', 'stream.example.other.example')],
        'an Admin page over HTTPS at a port' => ['/admin/', sh_at('https', SH_HOST . ':8443')],
        'a public page over HTTPS' => ['/', sh_at('https')],
        'the account page over HTTPS' => ['/account.php', sh_at('https')],
    ];
    foreach ($tries as $label => [$path, $options]) {
        $response = bts_request($site, $path, $owner, null, $options);
        bts_check($response['status'] === 200 && sh_setting($site, 'site_https_host') === null, 'The signed-in owner opens ' . $label . ': nothing is recorded (HTTP ' . $response['status'] . ')');
    }
    bts_check_same(sh_reset($site, 'writer', 'https'), [$http . '/account.php?action=reset&token=…'], 'A reset asked for over https, after all of those');
});

bts_section('The owner\'s first Admin page over HTTPS turns every mailed account link to https, and no public address', static function () use ($site, $http, $https): void {
    $before = sh_public_schemes($site, SH_HOST);
    bts_check($before !== [] && array_unique(array_values($before)) === ['http'], 'The public addresses say http (' . bts_show($before) . ')');
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => sh_at('https')]);
    $page = bts_request($site, '/admin/', $owner, null, sh_at('https'));
    bts_check($page['status'] === 200, 'The owner opens Admin over HTTPS (HTTP ' . $page['status'] . ')');
    bts_check_same(sh_setting($site, 'site_https_host'), SH_HOST, 'The site\'s record');

    $reset = [$https . '/account.php?action=reset&token=…'];
    bts_check_same(sh_reset($site, 'reader', 'http'), $reset, 'A reset asked for over http');
    bts_check_same(sh_reset($site, 'reader', 'https'), $reset, 'A reset asked for over https');
    bts_check_same(sh_reset($site, 'writer', 'http', 'made-up.example'), $reset, 'A reset whose request names another host');

    // Registration, over http, and its link asked for again.
    $options = sh_at('http');
    $jar = [];
    $form = bts_request($site, '/account.php', $jar, null, $options);
    $sent = count(sh_mail());
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($form['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'newcomer', 'display_name' => 'Newcomer',
        'email' => 'newcomer@example.test', 'password' => SH_PASSWORD, 'confirm_password' => SH_PASSWORD], $options);
    bts_check_same(sh_mailed_addresses($sent), [$https . '/account.php?action=verify&token=…'], 'The verification link of an account registered over http');
    $sent = count(sh_mail());
    $jar = [];
    $form = bts_request($site, '/account.php', $jar, null, $options);
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($form['body'], 'resend_verification'), 'action' => 'resend_verification', 'username_or_email' => 'newcomer'], $options);
    bts_check_same(sh_mailed_addresses($sent), [$https . '/account.php?action=verify&token=…'], 'The verification link sent again');

    // An email change, over http: its confirmation, and the notice to the address it replaces.
    $jar = bts_login($site, 'mover', SH_PASSWORD, ['path' => '/account.php', 'request' => $options]);
    $form = bts_request($site, '/account.php', $jar, null, $options);
    $sent = count(sh_mail());
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($form['body'], 'account_details'), 'action' => 'account_details', 'username' => 'mover', 'email' => 'moved@example.test', 'current_password' => SH_PASSWORD], $options);
    bts_check_same(sh_mailed_addresses($sent), [$https . '/account.php?action=confirm_email&token=…', $https . '/account.php'], 'The links of an email change asked for over http, its confirmation and its notice');

    bts_check_same(sh_public_schemes($site, SH_HOST), $before, 'The public addresses after all of those');
    bts_check_same(sh_setting($site, 'base_url'), $http, 'The site\'s address');
});

bts_section('The owner changes the site\'s address to https in Admin → General, with the current password', static function () use ($site, $http, $https): void {
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => sh_at('https')]);
    $plain = bts_request($site, '/admin/settings.php', $owner, null, sh_at('http'));
    bts_check(!str_contains($plain['body'], 'use_https'), 'General opened over http offers nothing');
    $general = bts_request($site, '/admin/settings.php', $owner, null, sh_at('https'));
    $text = sh_text($general['body']);
    foreach (['The site\'s address still says http.', 'change the address to ' . $https, 'Canonical and share addresses, the feeds, the sitemap and robots.txt change to https.',
        'Feed readers may show existing posts as new once', 'ActivityPub, which needs an https address, can be turned on after.', 'Nothing else about the address changes.'] as $line) {
        bts_check(str_contains($text, $line), 'General opened over HTTPS says "' . $line . '"');
    }
    bts_check(preg_match('/<input[^>]+name="base_(?:url|path)"/', $general['body']) !== 1, 'General has no field for the address itself');
    $check = sh_text(bts_request($site, '/admin/system-check.php', $owner, null, sh_at('https'))['body']);
    bts_check(str_contains($check, 'Admin is open over HTTPS, and the site\'s address still says ' . $http . ', so canonical and share addresses, the feeds and the sitemap do too. Change it to https in Admin → Settings → General.'), 'System Check says the same');

    $fields = bts_form_fields($general['body'], 'value="use_https"');
    $post = static function (array $change, array $options) use ($site, &$owner, $fields): string {
        bts_request($site, '/admin/settings.php', $owner, $change + $fields, $options);
        return sh_text(bts_request($site, '/admin/settings.php', $owner, null, sh_at('https'))['body']);
    };
    $refused = [
        'without the password' => [[], sh_at('https'), 'Enter your current password to change the site\'s address. Nothing was changed.'],
        'with a wrong password' => [['current_password' => 'not-the-password'], sh_at('https'), 'Enter your current password to change the site\'s address. Nothing was changed.'],
        'over http' => [['current_password' => BTS_OWNER_PASSWORD], sh_at('http'), 'The site\'s address was not changed.'],
        'at another host' => [['current_password' => BTS_OWNER_PASSWORD], sh_at('https', 'www.stream.example'), 'The site\'s address was not changed.'],
        'at a port' => [['current_password' => BTS_OWNER_PASSWORD], sh_at('https', SH_HOST . ':8443'), 'The site\'s address was not changed.'],
        'with an X-Forwarded-Proto from an address that is not a listed proxy' => [['current_password' => BTS_OWNER_PASSWORD], sh_at('https', SH_HOST, '127.0.0.2'), 'The site\'s address was not changed.'],
        'without its form token' => [['current_password' => BTS_OWNER_PASSWORD, 'csrf_token' => 'made-up'], sh_at('https'), ''],
    ];
    foreach ($refused as $label => [$change, $options, $answer]) {
        $answered = $post($change, $options);
        bts_check(sh_setting($site, 'base_url') === $http && ($answer === '' || str_contains($answered, $answer)), 'Sent ' . $label . ', the change is refused, and the address stays');
    }
    $commenter = bts_login($site, 'reader', SH_PASSWORD, ['path' => '/account.php', 'request' => sh_at('https')]);
    $page = bts_request($site, '/account.php', $commenter, null, sh_at('https'));
    $response = bts_request($site, '/admin/settings.php', $commenter, ['csrf_token' => bts_token($page['body']), 'action' => 'use_https', 'current_password' => SH_PASSWORD], sh_at('https'));
    bts_check($response['status'] === 403 && sh_setting($site, 'base_url') === $http, 'A commenter cannot send it (HTTP ' . $response['status'] . ')');

    $answered = $post(['current_password' => BTS_OWNER_PASSWORD, 'base_url' => 'https://made-up.example', 'site_name' => 'Changed on the way'], sh_at('https'));
    bts_check(str_contains($answered, 'The site\'s address is now ' . $https . '.'), 'With the password, General says the address changed');
    bts_check_same(sh_setting($site, 'base_url'), $https, 'The site\'s address, whatever other fields the form sent');
    bts_check_same([sh_setting($site, 'base_path'), sh_setting($site, 'site_name')], ['', 'Moved Site'], 'The base path and the site name');
    bts_check(!str_contains($answered, 'still says http'), 'General no longer says the address says http');
    $check = sh_text(bts_request($site, '/admin/system-check.php', $owner, null, sh_at('https'))['body']);
    bts_check(str_contains($check, 'Admin requests appear to be using HTTPS.'), 'System Check\'s HTTPS row passes');

    $after = sh_public_schemes($site, SH_HOST);
    bts_check($after !== [] && array_unique(array_values($after)) === ['https'], 'Every public address says https (' . bts_show($after) . ')');
    bts_check_same(sh_reset($site, 'writer', 'http'), [$https . '/account.php?action=reset&token=…'], 'A reset asked for over http');
});

bts_section('After the change, an address stored with http is still the site\'s own', static function () use ($site, $http, $https): void {
    $page = static function (string $slug) use ($site): string {
        $jar = [];
        return (string)bts_request($site, '/stream/' . $slug . '/', $jar, null, sh_at('https'))['body'];
    };
    $player = $page('own-player');
    bts_check(str_contains($player, '<audio controls preload="metadata" src="' . $https . '/media/2026/01/talk.mp3"></audio>'), 'An audio link stored with the http address is a player, at the https address a page over HTTPS can play');
    bts_check(str_contains($player, '<a href="http://other.example/talk.mp3">Elsewhere</a>') && substr_count($player, '<audio') === 1, 'One on another host stays a link, as written');
    $image = $page('own-image');
    bts_check(str_contains($image, 'src="/media/2026/01/lost.jpg"'), 'An image stored with the http address points at the site\'s own media folder, the file gone or not');
    bts_check(str_contains($image, 'src="http://other.example/media/2026/01/lost.jpg"'), 'One on another host keeps its address');
    bts_check(preg_match('/<video[^>]+src="' . preg_quote($https, '/') . '\/recordings\/tour\.webm"/', $page('own-featured')) === 1, 'A featured video stored with the http address is a player, at the https address');

    $own = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/editor-v087.php';
        $out = [];
        foreach ($arguments['addresses'] as $address) {
            $out[$address] = [bms_media_public_relative_from_url($address), bms_v087_media_image_src($address), bms_site_absolute_url($address)];
        }
        bts_out($out);
        PHP, ['addresses' => [$http . '/media/2026/01/gone.jpg', $https . '/media/2026/01/gone.jpg', 'http://other.example/media/2026/01/gone.jpg']]);
    bts_check_same($own[$http . '/media/2026/01/gone.jpg'] ?? null, ['media/2026/01/gone.jpg', '/media/2026/01/gone.jpg', $https . '/media/2026/01/gone.jpg'],
        'A missing file\'s http address, as the media lookup, v0.8.7\'s editor and share tags read it,');
    bts_check_same($own[$https . '/media/2026/01/gone.jpg'] ?? null, ['media/2026/01/gone.jpg', $https . '/media/2026/01/gone.jpg', $https . '/media/2026/01/gone.jpg'],
        'Its https address, which was not v0.8.7\'s own while the site was at http,');
    bts_check_same($own['http://other.example/media/2026/01/gone.jpg'] ?? null, ['', 'http://other.example/media/2026/01/gone.jpg', 'http://other.example/media/2026/01/gone.jpg'], 'The same path on another host');

    $views = static fn(): int => (int)(bts_row($site, 'analytics_daily', 'page_path = ?', ['/stream/plain-post/'], 'page_path ASC')['page_views'] ?? 0);
    $view = static function (string $origin) use ($site): void {
        $jar = [];
        $options = sh_at('https');
        array_push($options['headers'], 'Origin: ' . $origin, 'Content-Type: application/json');
        bts_request($site, '/analytics.php', $jar, null, $options + ['user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0 Safari/537.36',
            'body' => json_encode(['path' => '/stream/plain-post/', 'referrer' => ''])]);
    };
    foreach ([$https => 1, $http => 2, 'https://other.example' => 2, 'http://' . SH_HOST . ':8080' => 2] as $origin => $expected) {
        $view((string)$origin);
        bts_check_same($views(), $expected, 'Views counted once a page at ' . $origin . ' has sent one');
    }
});

bts_section('Where the site\'s address cannot be read, no http link is mailed in its place', static function () use ($site): void {
    // config.php still holds the address the site was installed with.
    $result = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/password-recovery.php';
        $pdo->exec('RENAME TABLE `' . $prefix . 'settings` TO `' . $prefix . 'settings_away`');
        try {
            $url = bms_password_recovery_url(str_repeat('a', 64));
        } catch (Throwable $e) {
            $url = get_class($e);
        } finally {
            $pdo->exec('RENAME TABLE `' . $prefix . 'settings_away` TO `' . $prefix . 'settings`');
        }
        bts_out([$url, (string)(bms_config()['base_url'] ?? '')]);
        PHP);
    bts_check_same($result, ['PDOException', 'http://' . SH_HOST], 'The link, and config.php\'s address,');
});
bts_site_stop($site);

bts_section('A site in a folder', static function () use ($source, $sendmail, $http, $https): void {
    $site = sh_site($source, $http, $sendmail, '/blog');
    bts_check_same(sh_reset($site, 'reader', 'https'), [$http . '/blog/account.php?action=reset&token=…'], 'A reset before the owner opens Admin over HTTPS');
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => sh_at('https')]);
    $general = bts_request($site, '/admin/settings.php', $owner, null, sh_at('https'));
    bts_check_same(sh_reset($site, 'reader', 'http'), [$https . '/blog/account.php?action=reset&token=…'], 'A reset after it');
    bts_check_same(array_values(array_unique(sh_public_schemes($site, SH_HOST))), ['http'], 'The public addresses');
    bts_request($site, '/admin/settings.php', $owner, ['current_password' => BTS_OWNER_PASSWORD] + bts_form_fields($general['body'], 'value="use_https"'), sh_at('https'));
    bts_check_same([sh_setting($site, 'base_url'), sh_setting($site, 'base_path')], [$https . '/blog', '/blog'], 'The site\'s address and folder once the owner changes the address');
    bts_check_same(array_values(array_unique(sh_public_schemes($site, SH_HOST))), ['https'], 'The public addresses then');
    $jar = [];
    $image = (string)bts_request($site, '/stream/own-image/', $jar, null, sh_at('https'))['body'];
    bts_check(str_contains($image, 'src="/blog/media/2026/01/lost.jpg"'), 'An image stored with the http address and the folder still points at the site\'s own media folder');
    bts_site_stop($site);
});

bts_section('A site whose address names a port', static function () use ($source, $sendmail, $http): void {
    $site = sh_site($source, $http . ':8080', $sendmail);
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => sh_at('https', SH_HOST . ':8080')]);
    foreach ([SH_HOST . ':8080', SH_HOST] as $host) {
        $general = bts_request($site, '/admin/settings.php', $owner, null, sh_at('https', $host));
        $text = sh_text($general['body']);
        bts_check(!str_contains($general['body'], 'use_https') && str_contains($text, 'The site changes its address to https only where neither the address nor the one Admin is open at names a port.'),
            'General opened over HTTPS at ' . $host . ' says why it offers no change');
        $check = sh_text(bts_request($site, '/admin/system-check.php', $owner, null, sh_at('https', $host))['body']);
        bts_check(str_contains($check, 'only where neither the address nor the one Admin is open at names a port.'), 'System Check there says so too');
    }
    $fields = ['csrf_token' => bts_token(bts_request($site, '/admin/settings.php', $owner, null, sh_at('https'))['body']), 'action' => 'use_https', 'current_password' => BTS_OWNER_PASSWORD];
    bts_request($site, '/admin/settings.php', $owner, $fields, sh_at('https', SH_HOST . ':8080'));
    bts_check_same([sh_setting($site, 'base_url'), sh_setting($site, 'site_https_host')], [$http . ':8080', null], 'The site\'s address and its record, the form sent anyway');
    bts_check_same(sh_reset($site, 'reader', 'https'), [$http . ':8080/account.php?action=reset&token=…'], 'A reset asked for then');
    bts_site_stop($site);
});

bts_section('Admin opened over HTTPS at another host', static function () use ($source, $sendmail, $http): void {
    $site = sh_site($source, $http, $sendmail);
    $owner = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['request' => sh_at('https', 'www.stream.example')]);
    $general = bts_request($site, '/admin/settings.php', $owner, null, sh_at('https', 'www.stream.example'));
    bts_check(!str_contains($general['body'], 'use_https') && str_contains(sh_text($general['body']), 'This page is open at https://www.stream.example, and the site\'s address is ' . $http . '.'), 'General offers no change to https alone there, and names both addresses');
    bts_check_same(sh_setting($site, 'site_https_host'), null, 'The site\'s record');
    bts_site_stop($site);
});

bts_finish('Site over HTTPS test');
