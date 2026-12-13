<?php

/**
 * The sign-in limit: failed sign-ins counted per username and network, and
 * the wait after too many. auth.php loads this file.
 */

require_once __DIR__ . '/auth.php';

/**
 * The network a sign-in attempt comes from: the client's address, from
 * bms_client_address(). IPv4 addresses are used as they are. An IPv6
 * address counts as its /64 network, because one subscriber usually
 * controls a whole /64.
 */
function bms_login_network_address(): string
{
    return bms_client_network_key(bms_client_address());
}

/**
 * Sign-in throttling. Failures are counted per username and network, and per
 * network across all usernames, over a sliding window. Past the free
 * failures, each further attempt waits a delay that doubles with every
 * failure, up to the cap. Nothing ever locks a username by itself, so
 * failures from one network never block the same account elsewhere.
 */
function bms_login_throttle_policy(): array
{
    return [
        'window_seconds' => 3600,
        'pair_free_failures' => 5,
        'network_free_failures' => 20,
        'base_delay_seconds' => 1,
        'max_delay_seconds' => 900,
    ];
}

function bms_login_throttle_delay(int $failures, int $freeFailures, array $policy): int
{
    if ($failures < $freeFailures) {
        return 0;
    }
    $steps = min(30, $failures - $freeFailures);
    return (int)min((int)$policy['max_delay_seconds'], (int)$policy['base_delay_seconds'] * (2 ** $steps));
}

/**
 * Evaluate the throttle from the recorded attempts of one network. Each
 * attempt is ['username' => string, 'success' => bool, 'time' => int], in
 * the order recorded; the username can be any key that names it, such as
 * the stored key bms_login_throttle_reserve() reads. A success resets that
 * username's failures from this network, never the network's own count.
 *
 * @param list<array{username:string,success:bool,time:int}> $attempts
 * @return array{limited:bool,retry_after:int,pair_failures:int,network_failures:int}
 */
function bms_login_throttle_evaluate(array $attempts, string $username, int $now, ?array $policy = null): array
{
    $policy = $policy ?? bms_login_throttle_policy();
    $cutoff = $now - (int)$policy['window_seconds'];
    $pairFailures = 0;
    $pairLast = 0;
    $networkFailures = 0;
    $networkLast = 0;
    foreach ($attempts as $attempt) {
        $time = (int)($attempt['time'] ?? 0);
        if ($time <= $cutoff) {
            continue;
        }
        $success = !empty($attempt['success']);
        if (!$success) {
            $networkFailures++;
            $networkLast = max($networkLast, $time);
        }
        if ((string)($attempt['username'] ?? '') === $username) {
            if ($success) {
                $pairFailures = 0;
                $pairLast = 0;
            } else {
                $pairFailures++;
                $pairLast = max($pairLast, $time);
            }
        }
    }

    $retryAfter = 0;
    foreach ([
        [$pairFailures, $pairLast, (int)$policy['pair_free_failures']],
        [$networkFailures, $networkLast, (int)$policy['network_free_failures']],
    ] as [$failures, $last, $free]) {
        $delay = bms_login_throttle_delay($failures, $free, $policy);
        $elapsed = $now - $last;
        if ($delay > 0 && $elapsed < $delay) {
            $retryAfter = max($retryAfter, $delay - $elapsed);
        }
    }

    return [
        'limited' => $retryAfter > 0,
        'retry_after' => $retryAfter,
        'pair_failures' => $pairFailures,
        'network_failures' => $networkFailures,
    ];
}

/**
 * Reserve this sign-in attempt in the throttle, then evaluate the throttle
 * from the attempts of the same network recorded before it. The attempt is
 * recorded first, as a failure until bms_login_throttle_finish() records
 * how it ended, so attempts made at the same moment count each other and
 * cannot all get past the free failures. A refused attempt is removed: it
 * is not checked, and not counted. The attempts are kept in the shared rate
 * limit store under the network and the username with the network; see
 * throttle.php.
 *
 * Before migration 0039 has created the store's table, the attempt is let
 * through without being recorded, so the owner can sign in and finish the
 * upgrade. When the store fails in any other way, the attempt is refused
 * for a minute.
 *
 * @return array{limited:bool,retry_after:int,pair_failures:int,network_failures:int,id:int}
 */
function bms_login_throttle_reserve(string $username): array
{
    $policy = bms_login_throttle_policy();
    $window = (int)$policy['window_seconds'];
    $network = bms_login_network_address();
    $pair = $network . "\0" . bms_normalize_username($username);
    try {
        $id = bms_throttle_record('sign_in', [$network, $pair], $window);
        try {
            $hits = bms_throttle_hits('sign_in', $network, $window);
        } catch (Throwable $e) {
            bms_throttle_release_quietly($id);
            throw $e;
        }
    } catch (BmsThrottleUnavailableException $e) {
        if (!$e->tableMissing()) {
            bms_log_sanitized_exception('sign-in-throttle', $e);
        }
        return [
            'limited' => !$e->tableMissing(),
            'retry_after' => $e->tableMissing() ? 0 : 60,
            'pair_failures' => 0,
            'network_failures' => 0,
            'id' => 0,
        ];
    }

    // Each attempt is named by its stored username-and-network key, so the
    // evaluation compares attempts of the same username without the name.
    $pairKey = bms_throttle_key('sign_in', 2, $pair);
    $now = time();
    $attempts = [];
    foreach ($hits as $hit) {
        if ($hit['id'] !== $id) {
            $attempts[] = ['username' => $hit['key_two'], 'success' => $hit['succeeded'], 'time' => $now - $hit['age']];
        }
    }
    $state = bms_login_throttle_evaluate($attempts, $pairKey, $now, $policy);
    if ($state['limited']) {
        bms_throttle_release_quietly($id);
        $id = 0;
    }
    return $state + ['id' => $id];
}

/** Record how a reserved sign-in attempt ended. A failure is already counted as one. */
function bms_login_throttle_finish(int $id, bool $success): void
{
    if ($id < 1 || !$success) {
        return;
    }
    try {
        bms_throttle_settle($id, true);
    } catch (Throwable $e) {
        // The attempt stays counted as a failure until its window passes.
        bms_log_sanitized_exception('sign-in-throttle', $e);
    }
}
