<?php
/**
 * The web cron key: HTTP regression test (Work 66B).
 *
 * On a disposable install whose owner enables web cron in Admin > Scheduled
 * tasks:
 *
 * - The key is stored as a keyed hash, not a password hash, and the
 *   endpoint accepts it in the header, as a bearer token and in the query.
 * - A request with a wrong key uses less processor time than checking one
 *   password does.
 * - Each network may try 10 wrong keys in 10 minutes. Past that, even the
 *   right key gets the 404 a wrong key gets, while another network's
 *   requests go on, and the network may try again once its wrong tries are
 *   10 minutes old. Requests with the right key do not count. An IPv6 /64
 *   counts as one network.
 * - A key generated before, stored as a password hash, keeps working, and
 *   its first use stores it as a keyed hash.
 *
 * BMS_WEB_CRON_KEY_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_WEB_CRON_KEY_TEST_SOURCE') ?: dirname(__DIR__), '/');

// Each request a file answers writes the processor time it used.
$cpu = bts_temp_dir('cpu');
$cpuLog = $cpu . '/requests.log';
$cpuHook = $cpu . '/hook.php';
file_put_contents($cpuHook, '<?php' . "\n" . '$wcStart = getrusage();' . "\n"
    . 'register_shutdown_function(static function () use ($wcStart): void {' . "\n"
    . '    $end = getrusage();' . "\n"
    . '    $micro = static fn(array $usage): int => ((int)$usage[\'ru_utime.tv_sec\'] + (int)$usage[\'ru_stime.tv_sec\']) * 1000000 + (int)$usage[\'ru_utime.tv_usec\'] + (int)$usage[\'ru_stime.tv_usec\'];' . "\n"
    . '    file_put_contents(' . var_export($cpuLog, true) . ', ($_SERVER[\'REQUEST_URI\'] ?? \'\') . \' \' . ($micro($end) - $micro($wcStart)) . "\n", FILE_APPEND | LOCK_EX);' . "\n"
    . '});' . "\n");

/** Call the web cron endpoint with $key from $client; returns the response. */
function wc_call(string $site, string $key, string $client, string $how = 'header', string $path = '/api/v1/cron'): array
{
    $jar = [];
    $headers = ['X-Forwarded-For: ' . $client];
    if ($how === 'header') {
        $headers[] = 'X-Bonumark-Cron-Key: ' . $key;
    } elseif ($how === 'bearer') {
        $headers[] = 'Authorization: Bearer ' . $key;
    } else {
        $path .= '?key=' . rawurlencode($key);
    }
    return bts_request($site, $path, $jar, null, ['headers' => $headers]);
}

/** True when the response is a web cron run. */
function wc_ran(array $response): bool
{
    $body = json_decode($response['body'], true);
    return $response['status'] === 200 && is_array($body) && ($body['ok'] ?? false) === true;
}

/** True when the response is the answer a wrong key gets. */
function wc_not_found(array $response): bool
{
    $body = json_decode($response['body'], true);
    return $response['status'] === 404 && is_array($body) && ($body['error'] ?? '') === 'Not found.';
}

/** The stored key hash. */
function wc_stored(string $site): string
{
    $statement = bts_pdo()->prepare('SELECT setting_value FROM `' . bts_site($site)['prefix'] . "settings` WHERE setting_key = 'scheduled_tasks_web_cron_key_hash'");
    $statement->execute();
    return (string)$statement->fetchColumn();
}

/** Make the web cron key tries recorded so far older than the 10 minutes they count for. */
function wc_age_tries(string $site): void
{
    bts_run($site, <<<'PHP'
        $pdo->exec('UPDATE `' . $prefix . "throttle_hits` SET hit_at = hit_at - INTERVAL 601 SECOND, expires_at = expires_at - INTERVAL 601 SECOND WHERE bucket = 'web_cron_key'");
        bts_out(true);
        PHP);
}

$site = bts_site_start(['source' => $source, 'config' => ['trusted_proxies' => ['127.0.0.1']], 'php_ini' => ['auto_prepend_file=' . $cpuHook]]);
$owner = bts_login($site);
$page = bts_request($site, '/admin/scheduled-tasks.php', $owner);
bts_request($site, '/admin/scheduled-tasks.php', $owner, ['csrf_token' => bts_token($page['body']), 'scheduled_tasks_action' => 'generate_web_cron_key']);
$page = bts_request($site, '/admin/scheduled-tasks.php', $owner);
$key = preg_match('/id="web-cron-key"[^>]*value="([a-f0-9]{64})"/', $page['body'], $match) === 1 ? $match[1] : '';
if ($key === '') {
    throw new RuntimeException('Admin > Scheduled tasks did not show a new web cron key.');
}

bts_section('The key is stored as a keyed hash and accepted three ways', static function () use ($site, $key): void {
    $stored = wc_stored($site);
    $kind = str_starts_with($stored, 'hmac-sha256:') ? 'an HMAC-SHA256' : (password_get_info($stored)['algo'] !== null ? 'a password hash' : 'neither');
    bts_check(str_starts_with($stored, 'hmac-sha256:') && strlen($stored) === 76 && password_get_info($stored)['algo'] === null, 'The key is stored as a keyed hash, not a password hash (' . $kind . ')');
    foreach (['header', 'bearer', 'query'] as $how) {
        bts_check(wc_ran(wc_call($site, $key, '198.51.100.1', $how)), 'The endpoint runs the tasks with the key in the ' . $how);
    }
    bts_check(wc_not_found(wc_call($site, strrev($key), '198.51.100.2')), 'A wrong key gets 404 Not found.');
});

bts_section('A wrong key costs less than checking a password', static function () use ($site, $key): void {
    global $cpuLog;
    $times = [];
    for ($try = 0; $try < 3; $try++) {
        $lines = is_file($cpuLog) ? count(file($cpuLog) ?: []) : 0;
        wc_call($site, str_repeat('0', 64), '198.51.100.3', 'header', '/api/v1/cron.php');
        clearstatcache();
        $all = file($cpuLog, FILE_IGNORE_NEW_LINES) ?: [];
        $times[] = count($all) > $lines ? (int)explode(' ', (string)end($all))[1] : PHP_INT_MAX;
    }
    sort($times);
    $usage = static function (): int {
        $current = getrusage();
        return ((int)$current['ru_utime.tv_sec'] + (int)$current['ru_stime.tv_sec']) * 1000000 + (int)$current['ru_utime.tv_usec'] + (int)$current['ru_stime.tv_usec'];
    };
    $hash = password_hash('a password to check', PASSWORD_DEFAULT);
    $checks = [];
    for ($check = 0; $check < 3; $check++) {
        $start = $usage();
        password_verify('another password', $hash);
        $checks[] = $usage() - $start;
    }
    sort($checks);
    $verify = $checks[1];
    bts_check($times[1] < $verify / 2, sprintf('A request with a wrong key uses %.1f ms of processor time, under half of the %.1f ms one password check takes', $times[1] / 1000, $verify / 1000));
    wc_age_tries($site);
});

bts_section('Each network may try 10 wrong keys in 10 minutes', static function () use ($site, $key): void {
    $ran = 0;
    for ($call = 0; $call < 15; $call++) {
        $ran += wc_ran(wc_call($site, $key, '203.0.113.7')) ? 1 : 0;
    }
    bts_check($ran === 15, 'Requests with the right key do not count against the network (' . $ran . ' of 15 ran)');
    $wrong = 0;
    for ($call = 0; $call < 10; $call++) {
        $wrong += wc_not_found(wc_call($site, 'wrong-key-' . $call, '203.0.113.7')) ? 1 : 0;
    }
    bts_check($wrong === 10, 'Ten wrong keys from one network each get 404');
    bts_check(wc_not_found(wc_call($site, $key, '203.0.113.7')), 'The network\'s next request gets the same 404, even with the right key');
    bts_check(wc_ran(wc_call($site, $key, '203.0.113.8')), 'Another network\'s request with the right key runs the tasks');
    wc_age_tries($site);
    bts_check(wc_ran(wc_call($site, $key, '203.0.113.7')), 'Once its wrong tries are 10 minutes old, the network\'s right key runs the tasks again');

    for ($call = 0; $call < 10; $call++) {
        wc_call($site, 'wrong-key-' . $call, '2001:db8:66b:7::' . ($call + 1));
    }
    bts_check(wc_not_found(wc_call($site, $key, '2001:db8:66b:7::ff')) && wc_ran(wc_call($site, $key, '2001:db8:66b:8::1')), 'Addresses of one IPv6 /64 share the limit, and another /64 does not');
    wc_age_tries($site);
});

bts_section('A key stored as a password hash keeps working, and is stored as a keyed hash once used', static function () use ($site): void {
    $earlier = bin2hex(random_bytes(32));
    bts_run($site, <<<'PHP'
        $pdo->prepare('UPDATE `' . $prefix . "settings` SET setting_value = ? WHERE setting_key = 'scheduled_tasks_web_cron_key_hash'")->execute([password_hash((string)$arguments['key'], PASSWORD_DEFAULT)]);
        bts_out(true);
        PHP, ['key' => $earlier]);
    bts_check(wc_not_found(wc_call($site, strrev($earlier), '198.51.100.20')) && str_starts_with(wc_stored($site), '$2y$'), 'A wrong key leaves the password hash as it is');
    bts_check(wc_ran(wc_call($site, $earlier, '198.51.100.21')), 'The earlier key runs the tasks');
    bts_check(str_starts_with(wc_stored($site), 'hmac-sha256:'), 'It is now stored as a keyed hash');
    bts_check(wc_ran(wc_call($site, $earlier, '198.51.100.22')) && wc_not_found(wc_call($site, strrev($earlier), '198.51.100.22')), 'It keeps working, and a wrong key is still refused');
});

bts_finish('Web cron key runtime test');
