<?php
/**
 * Account and session security unit test. Needs no database.
 *
 * Covers the sign-in throttle (growing delays per username and network, and
 * per network across usernames, with no lock on a username alone), the
 * network key used for throttling, and the session credential-generation
 * check. Every check is reported, so a run against an older tree shows
 * exactly which protections are missing.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

// Load the auth helpers without starting a PHP session.
define('BMS_STATELESS_PROTOCOL_REQUEST', true);
$root = dirname(__DIR__);
require_once $root . '/_bonumark_stream/app/auth.php';

$results = ['pass' => 0, 'fail' => 0, 'failed' => []];

function bms_account_check(string $label, bool $condition): void
{
    global $results;
    $results[$condition ? 'pass' : 'fail']++;
    if (!$condition) {
        $results['failed'][] = $label;
    }
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
}

function bms_account_section(string $label, callable $callback): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        bms_account_check($label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')', false);
    }
}

/** @return list<array{username:string,success:bool,time:int}> */
function bms_account_failures(string $username, int $count, int $start, int $step = 1): array
{
    $attempts = [];
    for ($i = 0; $i < $count; $i++) {
        $attempts[] = ['username' => $username, 'success' => false, 'time' => $start + ($i * $step)];
    }
    return $attempts;
}

bms_account_section('Throttle delays', static function (): void {
    $policy = bms_login_throttle_policy();
    bms_account_check('The throttle policy has no username-only rule', !array_key_exists('username_free_failures', $policy) && array_key_exists('pair_free_failures', $policy) && array_key_exists('network_free_failures', $policy));
    $free = (int)$policy['pair_free_failures'];
    $delays = [];
    for ($failures = 0; $failures <= $free + 12; $failures++) {
        $delays[] = bms_login_throttle_delay($failures, $free, $policy);
    }
    bms_account_check('Failures below the free count add no delay', array_slice($delays, 0, $free) === array_fill(0, $free, 0));
    $growing = array_slice($delays, $free);
    $strictlyGrowing = true;
    for ($i = 1; $i < count($growing); $i++) {
        if ($growing[$i] < $growing[$i - 1] || ($growing[$i - 1] < (int)$policy['max_delay_seconds'] && $growing[$i] <= $growing[$i - 1])) {
            $strictlyGrowing = false;
        }
    }
    bms_account_check('Each further failure doubles the delay until the cap', $growing[0] === (int)$policy['base_delay_seconds'] && $growing[1] === 2 * $growing[0] && $strictlyGrowing);
    bms_account_check('The delay never exceeds the cap', max($delays) === (int)$policy['max_delay_seconds']);
});

bms_account_section('Throttle evaluation', static function (): void {
    $now = 1_800_000_000;
    // Ten failures for the owner from one network, one per second.
    $owner = bms_account_failures('owner', 10, $now - 10);
    $state = bms_login_throttle_evaluate($owner, 'owner', $now);
    bms_account_check('Ten fast failures slow the next attempt for that username from that network', $state['limited'] === true && $state['retry_after'] > 0 && $state['pair_failures'] === 10);

    $later = bms_login_throttle_evaluate($owner, 'owner', $now + 3600);
    bms_account_check('Failures leave the window and stop counting', $later['limited'] === false && $later['pair_failures'] === 0);

    $waited = bms_login_throttle_evaluate($owner, 'owner', $now - 1 + bms_login_throttle_delay(10, 5, bms_login_throttle_policy()));
    bms_account_check('After the delay, one more attempt is allowed', $waited['limited'] === false);

    $retry10 = bms_login_throttle_evaluate($owner, 'owner', $now)['retry_after'];
    $retry11 = bms_login_throttle_evaluate(array_merge($owner, [['username' => 'owner', 'success' => false, 'time' => $now]]), 'owner', $now)['retry_after'];
    bms_account_check('Delays grow with each further failure', $retry11 > $retry10);

    $other = bms_login_throttle_evaluate($owner, 'someone-else', $now);
    bms_account_check('Another username from the same network is not slowed by the owner failures alone', $other['limited'] === false && $other['pair_failures'] === 0 && $other['network_failures'] === 10);

    $reset = bms_login_throttle_evaluate(array_merge(bms_account_failures('owner', 6, $now - 20), [['username' => 'owner', 'success' => true, 'time' => $now - 5]], bms_account_failures('owner', 1, $now - 1)), 'owner', $now);
    bms_account_check('A successful sign-in resets that username and network', $reset['limited'] === false && $reset['pair_failures'] === 1);

    $spray = [];
    for ($i = 0; $i < 20; $i++) {
        $spray[] = ['username' => 'user' . $i, 'success' => false, 'time' => $now];
    }
    $sprayState = bms_login_throttle_evaluate($spray, 'brand-new-name', $now);
    bms_account_check('Failures across many usernames slow the whole network', $sprayState['limited'] === true && $sprayState['network_failures'] === 20);
    $sprayAfterSuccess = bms_login_throttle_evaluate(array_merge($spray, [['username' => 'attacker', 'success' => true, 'time' => $now]]), 'brand-new-name', $now);
    bms_account_check('A success never resets the network count', $sprayAfterSuccess['limited'] === true && $sprayAfterSuccess['network_failures'] === 20);
});

bms_account_section('Network key', static function (): void {
    $cases = [
        '203.0.113.7' => '203.0.113.7',
        '2001:db8:1:2:3:4:5:6' => '2001:db8:1:2::/64',
        '2001:db8:1:2:ffff:ffff:ffff:ffff' => '2001:db8:1:2::/64',
        '::ffff:198.51.100.9' => '198.51.100.9',
        '' => 'unknown',
    ];
    foreach ($cases as $address => $expected) {
        $_SERVER['REMOTE_ADDR'] = $address;
        bms_account_check('Network key for ' . ($address === '' ? '(empty)' : $address) . ' is ' . $expected, bms_login_network_address() === $expected);
    }
    $networkKey = static fn(): string => bms_throttle_key('sign_in', 1, bms_login_network_address());
    $_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::10';
    $first = $networkKey();
    $_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::20';
    bms_account_check('Addresses in one IPv6 /64 share one throttle', $first === $networkKey());
    $_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::10';
    bms_account_check('Another IPv6 /64 has its own throttle', $first !== $networkKey());
});

bms_account_section('Session credential generation', static function (): void {
    $_SESSION = ['bms_logged_in' => true, 'bms_user_id' => 7, 'bms_session_version' => 3];
    bms_account_check('A session on the current generation is accepted', bms_session_version_matches(['id' => 7, 'session_version' => 3]));
    bms_account_check('A session from an earlier generation is rejected', !bms_session_version_matches(['id' => 7, 'session_version' => 4]));
    $_SESSION = ['bms_logged_in' => true, 'bms_user_id' => 7];
    bms_account_check('A session signed in before sessions carried a version is accepted on the first generation', bms_session_version_matches(['id' => 7, 'session_version' => 1]) && ($_SESSION['bms_session_version'] ?? null) === 1);
    $_SESSION = ['bms_logged_in' => true, 'bms_user_id' => 7];
    bms_account_check('A session without a version is rejected once credentials have changed', !bms_session_version_matches(['id' => 7, 'session_version' => 2]));
    $_SESSION = ['csrf_token' => str_repeat('a', 64)];
    $before = time();
    bms_bind_login_session(['id' => 9, 'session_version' => 5]);
    $signedInAt = $_SESSION['bms_signed_in_at'] ?? null;
    $token = $_SESSION['csrf_token'] ?? null;
    $activeAt = $_SESSION['bms_active_at'] ?? null;
    bms_account_check('Signing in records the account, its generation, this install and when it signed in', array_diff_key($_SESSION, ['bms_signed_in_at' => true, 'csrf_token' => true, 'bms_active_at' => true]) === ['bms_logged_in' => true, 'bms_user_id' => 9, 'bms_session_version' => 5, 'bms_install' => bms_session_install_fingerprint()]
        && is_int($signedInAt) && $signedInAt >= $before && $signedInAt <= time() && bms_session_signed_in_at() === $signedInAt);
    bms_account_check('Signing in notes the time of the session\'s latest request', is_int($activeAt) && $activeAt >= $before && $activeAt <= time());
    bms_account_check('Signing in gives the session a new form token', is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1 && $token !== str_repeat('a', 64));
    bms_clear_login_session();
    // Whose session it was stays, so that what waits in it is not shown to the next account that signs in.
    bms_account_check('Signing out forgets the account, this install and when it signed in', array_keys($_SESSION) === ['csrf_token', 'bms_active_at', 'bms_session_was_of'] && $_SESSION['bms_session_was_of'] === 9 && bms_session_signed_in_at() === 0);
    $signedIn = ['bms_logged_in' => true, 'bms_user_id' => 9, 'bms_session_version' => 5, 'bms_signed_in_at' => 1767323045, 'csrf_token' => str_repeat('b', 64)];
    $_SESSION = $signedIn + ['bms_install' => bms_session_install_fingerprint()];
    bms_end_sign_in_of_another_install();
    bms_account_check('A session signed in on this install stays signed in', !empty($_SESSION['bms_logged_in']) && ($_SESSION['bms_user_id'] ?? null) === 9);
    foreach (['carries no install fingerprint' => [], 'carries another install\'s fingerprint' => ['bms_install' => hash_hmac('sha256', 'other_', 'another key')], 'carries a fingerprint that is not text' => ['bms_install' => ['x']]] as $case => $install) {
        $_SESSION = $signedIn + $install;
        bms_end_sign_in_of_another_install();
        bms_account_check('A session that ' . $case . ' is signed out and keeps the rest of the session', !isset($_SESSION['bms_logged_in'], $_SESSION['bms_user_id']) && !isset($_SESSION['bms_install']) && ($_SESSION['csrf_token'] ?? null) === str_repeat('b', 64));
    }
    $_SESSION = ['csrf_token' => str_repeat('c', 64)];
    bms_end_sign_in_of_another_install();
    bms_account_check('A signed-out session is left as it is', $_SESSION === ['csrf_token' => str_repeat('c', 64)]);
    bms_bind_login_session(['id' => 9, 'session_version' => 5], 1767323045);
    bms_account_check('A remembered device signs back in with the time it was remembered', bms_session_signed_in_at() === 1767323045);
    $_SESSION = ['bms_logged_in' => true, 'bms_user_id' => 9, 'bms_session_version' => 5];
    bms_account_check('A session signed in before sessions kept the time reads as signed in at 0', bms_session_signed_in_at() === 0);
    bms_account_check('A remembered device was remembered at its row\'s created_at, in UTC', bms_remembered_signed_in_at(['created_at' => '2026-01-02 03:04:05']) === gmmktime(3, 4, 5, 1, 2, 2026));
    bms_account_check('A created_at later than now reads as 0', bms_remembered_signed_in_at(['created_at' => gmdate('Y-m-d H:i:s', time() + 3600)]) === 0);
    bms_account_check('A created_at that does not read as a time reads as 0', bms_remembered_signed_in_at(['created_at' => '']) === 0 && bms_remembered_signed_in_at([]) === 0);
    bms_account_check('An account without the column reads as generation 1', bms_user_session_version(['id' => 9]) === 1);
    $_SESSION = [];
});

bms_account_section('Remembered device binding', static function (): void {
    $agents = [
        'Chrome 120 on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', 'chrome', 'windows'],
        'Chrome 131 on Windows 11' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.86 Safari/537.36', 'chrome', 'windows'],
        'Chrome on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', 'chrome', 'macos'],
        'Chrome on Android' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36', 'chrome', 'android'],
        'Chrome on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.6099.119 Mobile/15E148 Safari/604.1', 'chrome', 'ios'],
        'Chrome on Chrome OS' => ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', 'chrome', 'chrome-os'],
        'Edge on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.2210.91', 'edge', 'windows'],
        'Opera on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 OPR/106.0.0.0', 'opera', 'windows'],
        'Samsung Internet on Android' => ['Mozilla/5.0 (Linux; Android 14; SAMSUNG SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/23.0 Chrome/115.0.0.0 Mobile Safari/537.36', 'samsung-internet', 'android'],
        'Firefox 120 on Linux' => ['Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0', 'firefox', 'linux'],
        'Firefox on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0', 'firefox', 'windows'],
        'Firefox on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/120.0 Mobile/15E148 Safari/605.1.15', 'firefox', 'ios'],
        'Safari on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Safari/605.1.15', 'safari', 'macos'],
        'Safari on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_1_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1.2 Mobile/15E148 Safari/604.1', 'safari', 'ios'],
        'Safari on iPad' => ['Mozilla/5.0 (iPad; CPU OS 16_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.6 Mobile/15E148 Safari/604.1', 'safari', 'ios'],
    ];
    foreach ($agents as $label => [$agent, $family, $platform]) {
        $binding = bms_remember_user_agent_binding($agent);
        bms_account_check($label . ' is bound to ' . $family . ' on ' . $platform, $binding === ['family' => $family, 'platform' => $platform]);
    }

    // The hash changes with the family or the platform, never the version.
    $salt = bms_config()['security_salt'] ?? null;
    $hashFor = static function (string $agent): string {
        $_SERVER['HTTP_USER_AGENT'] = $agent;
        return bms_remember_user_agent_hash();
    };
    bms_account_check('A browser update keeps the binding', $hashFor($agents['Chrome 120 on Windows'][0]) === $hashFor($agents['Chrome 131 on Windows 11'][0]));
    bms_account_check('An iOS update keeps the binding', $hashFor($agents['Safari on iPhone'][0]) === $hashFor(str_replace(['17_1_2', '17.1.2'], ['18_2', '18.2'], $agents['Safari on iPhone'][0])));
    bms_account_check('Another browser family has another binding', $hashFor($agents['Chrome 120 on Windows'][0]) !== $hashFor($agents['Firefox on Windows'][0]));
    bms_account_check('Edge has another binding than Chrome', $hashFor($agents['Chrome 120 on Windows'][0]) !== $hashFor($agents['Edge on Windows'][0]));
    bms_account_check('Another platform has another binding', $hashFor($agents['Chrome 120 on Windows'][0]) !== $hashFor($agents['Chrome on macOS'][0]));
    bms_account_check('An unknown client keeps its binding across versions', $hashFor('ExampleReader/2.3.1 (Linux)') === $hashFor('ExampleReader/2.4 (Linux)'));
    bms_account_check('Two unknown clients have different bindings', $hashFor('ExampleReader/2.3.1 (Linux)') !== $hashFor('OtherReader/2.3.1 (Linux)'));
    bms_account_check('The binding hash differs from the whole-User-Agent hash it replaces', $hashFor('Bonumark Test') !== bms_remember_legacy_user_agent_hash());
    $_SERVER['HTTP_USER_AGENT'] = 'Bonumark Test';
    bms_account_check('The whole-User-Agent hash is the one stored before the change', bms_remember_legacy_user_agent_hash() === hash('sha256', 'Bonumark Test|' . (string)($salt ?? '')));
    unset($_SERVER['HTTP_USER_AGENT']);
});

fwrite(STDOUT, "\nAccount security test: {$results['pass']} passed, {$results['fail']} failed.\n");
if ($results['fail'] > 0) {
    foreach ($results['failed'] as $failure) {
        fwrite(STDERR, 'FAILED ' . $failure . "\n");
    }
    exit(1);
}
