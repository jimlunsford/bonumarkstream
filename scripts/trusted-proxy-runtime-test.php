<?php
/**
 * Client address and trusted proxies: regression test (Work 55B).
 *
 * Every rate limit counts requests by one client address. It is the address
 * that connected to the web server, unless that address is a reverse proxy
 * listed in config.php's trusted_proxies (empty by default). Then the
 * client is read from X-Forwarded-For, right to left, skipping listed
 * proxies; entries to the left of the client's address are never used.
 * X-Forwarded-For from any address that is not a listed proxy is ignored.
 *
 * Checked four ways: the rules themselves; the key each rate limit stores; sign-in
 * over HTTP, on a site behind a listed proxy, a site with no proxies, and a
 * site whose listed proxy is not the one connecting; and the source, where
 * only bms_client_address() reads X-Forwarded-For, and it and bms_is_https()
 * alone read the connecting address.
 *
 * BMS_TRUSTED_PROXY_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_TRUSTED_PROXY_TEST_SOURCE') ?: dirname(__DIR__);

// Documentation addresses: the visitor whose sign-ins failed, another
// visitor, and the loopback address every test request connects from.
const TP_THROTTLED = '198.51.100.10';
const TP_OTHER = '198.51.100.20';
const TP_LOOPBACK = '127.0.0.1';

bts_section('The client address follows the trusted proxy rules', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $cases = [
        // [connecting address, X-Forwarded-For, expected client, what it shows]
        ['203.0.113.5', '198.51.100.1', '203.0.113.5', 'X-Forwarded-For from an address that is not a listed proxy is ignored'],
        ['192.0.2.11', '198.51.100.1', '192.0.2.11', 'An address next to a listed one is not a proxy'],
        ['192.0.2.10', '198.51.100.1', '198.51.100.1', 'A listed proxy passes on the client address'],
        ['192.0.2.10', '198.51.100.1, 10.1.2.3', '198.51.100.1', 'Listed proxies in X-Forwarded-For are skipped'],
        ['192.0.2.10', '203.0.113.9, 198.51.100.1', '198.51.100.1', 'Entries to the left of the client address are not used'],
        ['192.0.2.10', '203.0.113.9,198.51.100.1 , 10.0.0.1', '198.51.100.1', 'Spacing between entries does not matter'],
        ['192.0.2.10', '', '192.0.2.10', 'Without X-Forwarded-For, the proxy itself is the client'],
        ['192.0.2.10', 'unknown', '192.0.2.10', 'An entry that is not an address stops the reading at the proxy'],
        ['192.0.2.10', '198.51.100.1, unknown, 10.0.0.1', '10.0.0.1', 'An entry that is not an address stops the reading at the last proxy reached'],
        ['192.0.2.10', '10.0.0.2, 10.0.0.1', '10.0.0.2', 'When every entry is a listed proxy, the furthest one is the client'],
        ['192.0.2.10', '198.51.100.1:5555', '198.51.100.1', 'A port after an IPv4 entry is dropped'],
        ['192.0.2.10', '[2001:db8:ff::7]:443', '2001:db8:ff::7', 'A bracketed IPv6 entry with a port is read'],
        ['192.0.2.10', '::ffff:198.51.100.1', '198.51.100.1', 'An IPv4-mapped entry is read as IPv4'],
        ['2001:db8:aa::1', '2001:db8:ff::7', '2001:db8:ff::7', 'An IPv6 proxy inside a listed range passes on the client address'],
        ['2001:db8:ab::1', '2001:db8:ff::7', '2001:db8:ab::1', 'An IPv6 address outside the listed range is not a proxy'],
        ['::ffff:192.0.2.10', '198.51.100.1', '198.51.100.1', 'A listed IPv4 proxy connecting over IPv6 is recognized'],
    ];
    $result = (array)bts_run($site, <<<'PHP'
        if (!function_exists('bms_client_address_from') || !function_exists('bms_trusted_proxy_ranges') || !function_exists('bms_client_address')) {
            bts_out(['missing' => true]);
            return;
        }
        $ranges = bms_trusted_proxy_ranges(['192.0.2.10', '10.0.0.0/8', '2001:db8:aa::/48', 'not-an-address', '10.0.0.0/33', '']);
        $out = ['missing' => false, 'ranges' => count($ranges), 'cases' => []];
        foreach ($arguments['cases'] as [$remote, $forwarded]) {
            $out['cases'][] = bms_client_address_from($remote, $forwarded, $ranges);
        }
        $string = bms_trusted_proxy_ranges('192.0.2.10, 10.0.0.0/8');
        $out['string_form'] = bms_client_address_from('10.4.4.4', '198.51.100.1', $string);
        $out['empty_list'] = bms_client_address_from('192.0.2.10', '198.51.100.1', bms_trusted_proxy_ranges([]));
        // This site lists no proxies: the default.
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
        $out['default'] = bms_client_address();
        $out['default_setting'] = bms_default_config()['trusted_proxies'] ?? 'missing';
        bts_out($out);
        PHP, ['cases' => array_map(static fn(array $case): array => [$case[0], $case[1]], $cases)]);

    if (bts_check(($result['missing'] ?? true) === false, 'The client address function exists') === false) {
        return;
    }
    bts_check((int)$result['ranges'] === 3, 'Entries that are not an address or a range are ignored');
    foreach ($cases as $index => [$remote, $forwarded, $expected, $label]) {
        $actual = (string)($result['cases'][$index] ?? '');
        bts_check($actual === $expected, $label . ($actual === $expected ? '' : ' (got ' . $actual . ')'));
    }
    bts_check((string)$result['string_form'] === '198.51.100.1', 'A comma-separated list in config.php works too');
    bts_check((string)$result['empty_list'] === '192.0.2.10', 'With no listed proxies, X-Forwarded-For is ignored');
    bts_check((string)$result['default'] === '192.0.2.10' && $result['default_setting'] === [], 'No proxies are listed by default');
});

bts_section('Every rate limit counts the same client address', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['trusted_proxies' => ['192.0.2.10']]]);
    // Each limit as the site calls it: its file, the call that records a
    // hit, the hit's bucket in the shared store, and the place of the
    // client's address among the hit's keys.
    $limits = [
        'sign-in' => ['auth.php', 'bms_login_throttle_reserve', ['visitor'], 'sign_in', 1],
        'comments' => ['comments.php', 'bms_comment_throttle_reserve', [2, true], 'comment', 2],
        'registration' => ['registration.php', 'bms_registration_throttle_reserve', ['visitor', 'visitor@example.com'], 'registration', 1],
        'verification resends' => ['registration.php', 'bms_registration_resend_allowed', ['visitor'], 'verification_resend', 1],
        'password reset' => ['password-recovery.php', 'bms_password_recovery_allowed', ['visitor'], 'password_reset', 1],
        'Remote API' => ['api.php', 'bms_api_record_address_failure', [], 'api_address', 1],
        'Likes' => ['interactions.php', 'bms_stream_like_enforce_rate_limit', [str_repeat('a', 64)], 'like', 1],
        'mobile sharing' => ['pwa.php', 'bms_share_target_rate_limited', [], 'share_target', 1],
        'search' => ['routes.php', 'bms_search_rate_limit_retry_after', [], 'search', 1],
    ];
    $result = (array)bts_run($site, <<<'PHP'
        $out = [];
        // The key in $place of the hit the call records.
        $as = static function (string $remote, ?string $forwarded, string $function, array $arguments, string $bucket, int $place): string {
            $_SERVER['REMOTE_ADDR'] = $remote;
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            if ($forwarded !== null) {
                $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
            }
            $before = (int)bms_db()->query('SELECT COALESCE(MAX(id), 0) FROM ' . bms_table('throttle_hits'))->fetchColumn();
            $function(...$arguments);
            $stmt = bms_db()->prepare('SELECT key_one, key_two, key_three FROM ' . bms_table('throttle_hits') . ' WHERE bucket = :bucket AND id > :id ORDER BY id DESC LIMIT 1');
            $stmt->execute(['bucket' => $bucket, 'id' => $before]);
            $row = $stmt->fetch(PDO::FETCH_NUM);
            return is_array($row) ? (string)$row[$place - 1] : '';
        };
        foreach ($arguments['limits'] as $label => [$file, $function, $call, $bucket, $place]) {
            require_once bms_root_path('app/' . $file);
            $out[$label] = [
                'proxied' => $as('192.0.2.10', '198.51.100.1', $function, $call, $bucket, $place),
                'direct' => $as('198.51.100.1', null, $function, $call, $bucket, $place),
                'unlisted_with_header' => $as('203.0.113.5', '198.51.100.1', $function, $call, $bucket, $place),
                'unlisted' => $as('203.0.113.5', null, $function, $call, $bucket, $place),
            ];
        }
        bts_out($out);
        PHP, ['limits' => $limits]);
    foreach (array_keys($limits) as $label) {
        $key = (array)($result[$label] ?? []);
        bts_check(($key['proxied'] ?? '') !== '' && ($key['proxied'] ?? '') === ($key['direct'] ?? ''), 'The ' . $label . ' limit counts a visitor behind a listed proxy by the visitor\'s address');
        bts_check(($key['unlisted'] ?? '') !== '' && ($key['unlisted_with_header'] ?? '') === ($key['unlisted'] ?? '-') && ($key['unlisted'] ?? '') !== ($key['direct'] ?? ''), 'The ' . $label . ' limit ignores X-Forwarded-For from an address that is not a listed proxy');
    }
    $stored = (array)bts_run($site, <<<'PHP'
        $stmt = bms_db()->query('SELECT key_one, key_two, key_three FROM ' . bms_table('throttle_hits'));
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            foreach ($row as $key) {
                $keys[] = (string)$key;
            }
        }
        bts_out($keys);
        PHP);
    $plain = array_filter($stored, static fn(string $key): bool => $key !== '' && preg_match('/^[a-f0-9]{64}$/', $key) !== 1);
    bts_check($stored !== [] && $plain === [], 'Every key the limits stored is a hash, never an address or a name');
});

/** Record twelve failed sign-ins for the owner from $address, in the keys the sign-in limit records them under. */
function tp_seed_failures(string $site, string $address): void
{
    bts_run($site, <<<'PHP'
        require_once bms_root_path('app/auth.php');
        $_SERVER['REMOTE_ADDR'] = (string)$arguments['address'];
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        $network = bms_login_network_address();
        for ($i = 0; $i < 12; $i++) {
            bms_throttle_record('sign_in', [$network, $network . "\0" . bms_normalize_username('owner')], 3600);
        }
        PHP, ['address' => $address]);
}

/** Sign in as the owner with the right password and X-Forwarded-For $forwarded; true when it succeeds. */
function tp_sign_in(string $site, ?string $forwarded): bool
{
    $options = $forwarded === null ? [] : ['headers' => ['X-Forwarded-For: ' . $forwarded]];
    $response = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['request' => $options])['response'];
    return $response['status'] === 302 && !str_contains($response['location'], 'login.php');
}

bts_section('Sign-in behind a listed proxy counts each visitor', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['trusted_proxies' => [TP_LOOPBACK]]]);
    tp_seed_failures($site, TP_THROTTLED);
    tp_seed_failures($site, TP_LOOPBACK);
    bts_check(tp_sign_in($site, TP_OTHER), 'A visitor behind a listed proxy signs in while another visitor is limited');
    bts_check(!tp_sign_in($site, TP_THROTTLED), 'The limited visitor stays limited behind the proxy');
    bts_check(!tp_sign_in($site, TP_OTHER . ', ' . TP_THROTTLED), 'An address put to the left of the limited visitor\'s is not used');
    bts_check(tp_sign_in($site, TP_OTHER . ', ' . TP_LOOPBACK), 'A listed proxy in X-Forwarded-For is skipped');
    bts_check(!tp_sign_in($site, null), 'Without X-Forwarded-For, the proxy\'s own limit applies');
    bts_check(!tp_sign_in($site, 'unknown'), 'An X-Forwarded-For value that is not an address does not escape the proxy\'s limit');
});

bts_section('Sign-in without listed proxies ignores X-Forwarded-For', static function () use ($source): void {
    foreach (['no listed proxies' => [], 'a listed proxy that is not the one connecting' => ['10.9.8.7']] as $label => $proxies) {
        $site = bts_site_start(['source' => $source, 'config' => $proxies === [] ? [] : ['trusted_proxies' => $proxies]]);
        tp_seed_failures($site, TP_LOOPBACK);
        bts_check(!tp_sign_in($site, TP_OTHER), 'With ' . $label . ', X-Forwarded-For does not change the address that is limited');
        bts_check(!tp_sign_in($site, null), 'With ' . $label . ', the connecting address stays limited');
    }
});

bts_section('Only the client address function reads the connecting address', static function () use ($source): void {
    $readers = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), ['.git', 'scripts', 'docs', 'node_modules'], true)
    ));
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $code = (string)file_get_contents($file->getPathname());
            $count = preg_match_all('/\$_SERVER\[\s*[\'"](?:REMOTE_ADDR|HTTP_X_FORWARDED_FOR)[\'"]\s*\]/', $code);
            if ($count > 0) {
                $readers[substr($file->getPathname(), strlen($source) + 1)] = $count;
            }
        }
    }
    ksort($readers);
    // bms_client_address() reads both; bms_is_https() reads the connecting
    // address to check it against the same list before honoring
    // X-Forwarded-Proto (forwarded-https-runtime-test.php).
    $expected = ['_bonumark_stream/app/functions-requests.php' => 3];
    bts_check($readers === $expected, 'Only bms_client_address() and bms_is_https() read the connecting address and X-Forwarded-For' . ($readers === $expected ? '' : ' (read in: ' . implode(', ', array_map(static fn(string $path, int $count): string => $path . ' x' . $count, array_keys($readers), $readers)) . ')'));
    $functions = (string)@file_get_contents($source . '/_bonumark_stream/app/functions-requests.php');
    bts_check(preg_match('/function bms_client_address\(\): string\s*\{\s*return bms_client_address_from\(\s*\(string\)\(\$_SERVER\[\'REMOTE_ADDR\'\]/', $functions) === 1, 'The reads are in bms_client_address()');
    bts_check(preg_match('/function bms_is_https\(\): bool\s*\{\s*return bms_is_https_from\([^;]*\(string\)\(\$_SERVER\[\'REMOTE_ADDR\'\][^;]*bms_trusted_proxy_ranges\(/', $functions) === 1, 'bms_is_https() reads the connecting address only to check it against trusted_proxies');
});

bts_finish('Trusted proxy test');
