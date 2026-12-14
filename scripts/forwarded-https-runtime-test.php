<?php
/**
 * X-Forwarded-Proto and trusted proxies: regression test (Work 55C).
 *
 * Bonumark treats a request as HTTPS when the web server says so, or when a
 * reverse proxy that ends TLS says so in X-Forwarded-Proto. That header was
 * honored from any client. It is now honored only from an address listed in
 * config.php's trusted_proxies (empty by default) and ignored from any other.
 *
 * Checked three ways: the rules themselves; over HTTP, where the session and
 * remembered-device cookies are Secure only when a listed proxy says HTTPS,
 * while signing in, a Like and a mobile share from the HTTPS page work either
 * way, since they compare the page's host and not its scheme (Work 66D), and
 * a Like or a share from another host is refused; and the source, where only
 * bms_is_https() reads X-Forwarded-Proto.
 *
 * BMS_FORWARDED_HTTPS_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_FORWARDED_HTTPS_TEST_SOURCE') ?: dirname(__DIR__);
const FH_POST = 'forwarded-https-post';

bts_section('X-Forwarded-Proto counts only from a listed proxy', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $cases = [
        // [HTTPS variable, X-Forwarded-Proto, connecting address, expected, what it shows]
        ['on', '', '203.0.113.5', true, 'A connection the web server took over TLS is HTTPS'],
        ['1', 'http', '192.0.2.10', true, 'The web server\'s HTTPS variable wins over X-Forwarded-Proto'],
        ['off', '', '203.0.113.5', false, 'HTTPS=off is not HTTPS'],
        ['', '', '192.0.2.10', false, 'A listed proxy without X-Forwarded-Proto is not HTTPS'],
        ['', 'https', '203.0.113.5', false, 'X-Forwarded-Proto from an address that is not a listed proxy is ignored'],
        ['off', 'https', '203.0.113.5', false, 'X-Forwarded-Proto does not override HTTPS=off from an address that is not listed'],
        ['', 'https', '192.0.2.11', false, 'An address next to a listed one is not a proxy'],
        ['', 'https', '192.0.2.10', true, 'A listed proxy that says https is honored'],
        ['', 'HTTPS', '192.0.2.10', true, 'The protocol is read without regard to case'],
        ['', 'http', '192.0.2.10', false, 'A listed proxy that says http is not HTTPS'],
        ['', 'https, http', '192.0.2.10', true, 'In a list, the first protocol is the one the visitor used'],
        ['', 'http, https', '192.0.2.10', false, 'A later https in the list does not count'],
        ['', 'https', '10.20.30.40', true, 'A proxy inside a listed range is honored'],
        ['', 'https', '2001:db8:aa::1', true, 'An IPv6 proxy inside a listed range is honored'],
        ['', 'https', '2001:db8:ab::1', false, 'An IPv6 address outside the listed range is ignored'],
        ['', 'https', '::ffff:192.0.2.10', true, 'A listed IPv4 proxy connecting over IPv6 is recognized'],
        ['', 'https', '', false, 'An unknown connecting address is not a proxy'],
    ];
    $result = (array)bts_run($site, <<<'PHP'
        if (!function_exists('bms_is_https_from')) {
            bts_out(['missing' => true]);
            return;
        }
        $ranges = bms_trusted_proxy_ranges(['192.0.2.10', '10.0.0.0/8', '2001:db8:aa::/48']);
        $out = ['missing' => false, 'cases' => []];
        foreach ($arguments['cases'] as [$https, $forwarded, $remote]) {
            $out['cases'][] = bms_is_https_from($https, $forwarded, $remote, $ranges);
        }
        $out['empty_list'] = bms_is_https_from('', 'https', '192.0.2.10', bms_trusted_proxy_ranges([]));
        // This site lists no proxies: the default.
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        unset($_SERVER['HTTPS']);
        $out['default'] = bms_is_https();
        bts_out($out);
        PHP, ['cases' => array_map(static fn(array $case): array => [$case[0], $case[1], $case[2]], $cases)]);

    if (bts_check(($result['missing'] ?? true) === false, 'The rule is one function that can be checked on its own') === false) {
        // An earlier tree: check the request function as it stands.
        $legacy = (array)bts_run($site, <<<'PHP'
            $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            unset($_SERVER['HTTPS']);
            bts_out(['unlisted' => bms_is_https()]);
            PHP);
        bts_check(($legacy['unlisted'] ?? true) === false, 'X-Forwarded-Proto from an address that is not a listed proxy is ignored');
        return;
    }
    foreach ($cases as $index => [, , , $expected, $label]) {
        $actual = $result['cases'][$index] ?? null;
        bts_check($actual === $expected, $label . ($actual === $expected ? '' : ' (got ' . var_export($actual, true) . ')'));
    }
    bts_check($result['empty_list'] === false, 'With no listed proxies, X-Forwarded-Proto is ignored');
    bts_check($result['default'] === false, 'No proxies are listed by default, so a request with X-Forwarded-Proto is not HTTPS');
});

/** The attributes of the cookie $name a response sets, lowercased and without its value, or '' when it sets none. */
function fh_cookie(array $response, string $name): string
{
    return strtolower((string)strstr(bts_set_cookie($response, $name), ';'));
}

function fh_secure(string $attributes): bool
{
    return preg_match('/;\s*secure(?:;|$)/', $attributes) === 1;
}

bts_section('Over HTTP, X-Forwarded-Proto marks cookies Secure only from a listed proxy', static function () use ($source): void {
    $https = ['X-Forwarded-Proto: https'];
    $sites = [
        'a site that lists the connecting address' => [['127.0.0.1'], true],
        'a site with no listed proxies' => [[], false],
        'a site whose listed proxy is another address' => [['10.9.8.7'], false],
    ];
    foreach ($sites as $label => [$proxies, $honored]) {
        $config = ['pwa_enabled' => '1', 'pwa_share_target_enabled' => '1'] + ($proxies === [] ? [] : ['trusted_proxies' => $proxies]);
        $site = bts_site_start(['source' => $source, 'config' => $config]);
        // A browser on the https:// page sends that page's origin. Signing
        // in works whether or not the proxy's word for HTTPS is taken.
        $address = bts_site($site)['address'];
        $origin = 'Origin: https://' . $address;
        $signIn = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true, 'request' => ['headers' => array_merge($https, [$origin])]])['response'];
        $session = fh_cookie($signIn, 'bms_session_root');
        $remember = fh_cookie($signIn, 'bms_remember');
        bts_check($signIn['status'] === 302 && $session !== '' && $remember !== '', "On {$label}, signing in from the https:// page works (HTTP {$signIn['status']})");
        $state = $honored ? 'Secure' : 'not Secure';
        bts_check(fh_secure($session) === $honored, "On {$label}, the session cookie is {$state}" . ' (' . trim($session, '; ') . ')');
        bts_check(fh_secure($remember) === $honored, "On {$label}, the remembered-device cookie is {$state}");
        $plain = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true])['response'];
        bts_check(!fh_secure(fh_cookie($plain, 'bms_session_root')), "On {$label}, signing in without X-Forwarded-Proto gives a cookie that is not Secure");

        // Likes and mobile shares compare the page's host as signing in
        // does, so one from the https:// page is taken whether or not the
        // proxy's word for HTTPS is, and one from another host is refused.
        bts_run($site, <<<'PHP'
            $pdo->prepare('INSERT INTO `' . $prefix . "posts` (title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES ('Forwarded', ?, 'published', 'stream', '', 'A post to like.', '{}', 'Stream', 'stream', ?, '2026-03-01', 'x', '2026-03-01 09:00:00', '2026-03-01 09:00:00', '2026-03-01 09:00:00')")
                ->execute([$arguments['slug'], 'content/published/' . $arguments['slug'] . '.md']);
            PHP, ['slug' => FH_POST]);
        $likes = [
            'from the https:// page' => [array_merge($https, [$origin]), 200],
            'from the http:// page' => [['Origin: http://' . $address], 200],
            'from another host' => [array_merge($https, ['Origin: https://elsewhere.example']), 403],
            'from the same host on another port' => [array_merge($https, ['Origin: https://' . preg_replace('/:\d+$/', '', $address) . ':4']), 403],
            'from an Origin of null' => [['Origin: null'], 403],
            'marked cross-site without an Origin' => [['Sec-Fetch-Site: cross-site'], 403],
        ];
        foreach ($likes as $from => [$headers, $status]) {
            $visitor = [];
            $like = bts_request($site, '/stream-like.php', $visitor, ['slug' => FH_POST], ['headers' => $headers]);
            bts_check($like['status'] === $status, "On {$label}, a Like {$from} " . ($status === 200 ? 'is accepted' : 'is refused as from another site') . " (HTTP {$like['status']})");
        }
        $owner = bts_login($site);
        $shared = ['title' => 'Harbor', 'text' => 'A shared harbor note.', 'url' => 'https://example.com/harbor'];
        $share = bts_request($site, '/admin/share-target.php', $owner, $shared, ['headers' => array_merge($https, [$origin])]);
        bts_check($share['status'] === 302 && str_ends_with((string)$share['location'], '/?bms-shared=1'), "On {$label}, a mobile share from the https:// page is taken (HTTP {$share['status']})");
        bts_request($site, '/?bms-shared=1', $owner);
        $foreign = bts_request($site, '/admin/share-target.php', $owner, $shared, ['headers' => array_merge($https, ['Origin: https://elsewhere.example'])]);
        bts_check($foreign['status'] === 403, "On {$label}, a mobile share from another host is refused (HTTP {$foreign['status']})");
    }
});

bts_section('Only bms_is_https() reads X-Forwarded-Proto', static function () use ($source): void {
    $readers = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), ['.git', 'scripts', 'docs', 'node_modules'], true)
    ));
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $count = preg_match_all('/HTTP_X_FORWARDED_PROTO/', (string)file_get_contents($file->getPathname()));
            if ($count > 0) {
                $readers[substr($file->getPathname(), strlen($source) + 1)] = $count;
            }
        }
    }
    $expected = ['_bonumark_stream/app/functions-requests.php' => 1];
    bts_check($readers === $expected, 'X-Forwarded-Proto is read in one place' . ($readers === $expected ? '' : ' (read in: ' . implode(', ', array_map(static fn(string $path, int $count): string => $path . ' x' . $count, array_keys($readers), $readers)) . ')'));
    $functions = (string)@file_get_contents($source . '/_bonumark_stream/app/functions-requests.php');
    bts_check(preg_match('/function bms_is_https\(\): bool\s*\{\s*return bms_is_https_from\([^;]*HTTP_X_FORWARDED_PROTO[^;]*bms_trusted_proxy_ranges\(/', $functions) === 1, 'The read is in bms_is_https(), with the trusted proxies');
});

bts_finish('Forwarded HTTPS test');
