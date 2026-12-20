<?php
/**
 * Signing in can sign out every other device: HTTP regression test
 * (Work 75).
 *
 * Both sign-in forms, the Admin's and Account's, offer "Sign out every
 * other device", off by default. A sign-in with it signs out every other
 * session and remembered device of the account, and stops its unused
 * password reset links, as Sign out all other devices does, before this
 * browser is signed in. On a disposable install:
 *
 * - each form shows the choice, not ticked;
 * - while another browser signed in to the owner's account uses Sign out
 *   all other devices again and again, a sign-in without the choice is
 *   signed out by it, and a sign-in with the choice, on either form, ends
 *   that browser's session and stays signed in while it keeps trying;
 * - a sign-in with the choice and Remember this device signs out another
 *   browser, forgets another browser's remembered device, stops an unused
 *   reset link, and remembers this browser; a sign-in without the choice
 *   leaves each of them as it was.
 *
 * The other browser runs in a process of its own, which counts its rounds,
 * and the test waits on that count, so each case runs the same way every
 * time.
 *
 * BMS_SIGN_IN_SIGNS_OUT_OTHERS_TEST_SOURCE optionally selects the
 * application tree to test, for example a checkout of an earlier commit.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SIGN_IN_SIGNS_OUT_OTHERS_TEST_SOURCE') ?: dirname(__DIR__), '/');
const SO_COOKIE = 'bms_session_root';

$work = bts_temp_dir('sign-in-signs-out-others');
$mail = $work . '/mail';
mkdir($mail, 0700);
$sendmail = $work . '/sendmail';
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($mail) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

// The other browser: it opens Account and uses Sign out all other devices,
// again and again, until the test asks it to stop, and counts its rounds:
// those it signed the others out in, and those it found itself signed out.
$loop = $work . '/other-browser.php';
file_put_contents($loop, <<<'PHP'
    <?php
    // Written by scripts/sign-in-signs-out-others-runtime-test.php.
    [, $base, $name, $id, $count, $stop] = $argv;
    $jar = [$name => $id];
    $send = static function (string $url, ?array $form) use (&$jar): string {
        $headers = ['User-Agent: Bonumark Disposable Site Regression', 'Connection: close', 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => $k . '=' . $v, array_keys($jar), $jar))];
        $http = ['method' => $form === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30];
        if ($form !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $http['content'] = http_build_query($form);
        }
        $http['header'] = implode("\r\n", $headers);
        $stream = @fopen($url, 'r', false, stream_context_create(['http' => $http]));
        if ($stream === false) {
            return '';
        }
        $body = (string)stream_get_contents($stream);
        foreach ((array)(stream_get_meta_data($stream)['wrapper_data'] ?? []) as $line) {
            if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', (string)$line, $match)) {
                if ($match[2] === '' || $match[2] === 'deleted') {
                    unset($jar[$match[1]]);
                } else {
                    $jar[$match[1]] = $match[2];
                }
            }
        }
        fclose($stream);
        return $body;
    };
    $rounds = ['signed_others_out' => 0, 'signed_out' => 0];
    while (!is_file($stop)) {
        $page = $send($base . '/account.php', null);
        if (preg_match('/name="csrf_token" value="([^"]+)">\s*<input type="hidden" name="action" value="sign_out_other_devices"/', $page, $match) === 1) {
            $answer = $send($base . '/account.php', ['csrf_token' => html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), 'action' => 'sign_out_other_devices']);
            $rounds[str_contains($answer, 'This browser stays signed in.') ? 'signed_others_out' : 'signed_out']++;
        } else {
            $rounds['signed_out']++;
        }
        file_put_contents($count . '.tmp', json_encode($rounds));
        rename($count . '.tmp', $count);
    }
    PHP);

$site = bts_site_start(['source' => $source, 'config' => ['mail_transport' => 'sendmail', 'mail_from_email' => 'sender@example.test', 'mail_sendmail_path' => $sendmail]]);

/** The rounds the other browser has counted. */
function so_rounds(string $count): array
{
    clearstatcache();
    $rounds = is_file($count) ? json_decode((string)file_get_contents($count), true) : null;
    return is_array($rounds) ? $rounds : ['signed_others_out' => 0, 'signed_out' => 0];
}

/** Wait until the other browser has counted $more rounds of $kind past $from. */
function so_wait_rounds(string $count, string $kind, int $from, int $more, float $seconds = 30.0): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ((int)(so_rounds($count)[$kind] ?? 0) >= $from + $more) {
            return true;
        }
        usleep(10000);
    }
    return false;
}

/**
 * Start the other browser, signed in to the owner's account, looping on
 * Sign out all other devices. Returns its process and the files it counts
 * in and stops at.
 */
function so_start_loop(string $site, string $work, string $loop): array
{
    $jar = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $count = $work . '/rounds-' . bin2hex(random_bytes(4)) . '.json';
    $stop = $count . '.stop';
    $process = bts_start([PHP_BINARY, $loop, bts_site($site)['base'], SO_COOKIE, (string)$jar[SO_COOKIE], $count, $stop], $count . '.log');
    bts_expect(so_wait_rounds($count, 'signed_others_out', 0, 3), 'The other browser uses Sign out all other devices again and again');
    return [$process, $count, $stop];
}

/** Stop the other browser. */
function so_stop_loop(array $loop): void
{
    [$process, , $stop] = $loop;
    file_put_contents($stop, '');
    bts_stop($process);
}

/** Sign in as the owner on the Admin's form, or with $account on Account's, with the choice when $signOutOthers. */
function so_sign_in(string $site, bool $account, bool $signOutOthers, bool $remember = false): array
{
    $jar = [];
    $path = $account ? '/account.php' : '/admin/login.php';
    $page = bts_request($site, $path, $jar);
    $form = bts_form_fields($page['body'], 'name="password"');
    $form['username'] = 'owner';
    $form['password'] = BTS_OWNER_PASSWORD;
    unset($form['sign_out_others'], $form['remember_me']);
    if ($signOutOthers) {
        $form['sign_out_others'] = '1';
    }
    if ($remember) {
        $form['remember_me'] = '1';
    }
    $answer = bts_request($site, $path, $jar, $form);
    bts_expect($answer['status'] === 302, 'The owner signs in on ' . ($account ? 'Account' : 'the Admin\'s form') . ($signOutOthers ? ', with Sign out every other device' : '') . ' (HTTP ' . $answer['status'] . ')');
    return $jar;
}

/** Whether the browser $jar opens the Dashboard. A copy of the jar is sent. */
function so_signed_in(string $site, array $jar): bool
{
    return bts_request($site, '/admin/', $jar)['status'] === 200;
}

/** Ask for a reset link for the owner, as anyone can, and return its token from the email. */
function so_reset_link(string $site, string $mail): string
{
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        unlink($file);
    }
    $stranger = [];
    $forgot = bts_form_fields(bts_request($site, '/account.php?action=forgot', $stranger)['body'], 'name="action" value="forgot_password"');
    bts_request($site, '/account.php', $stranger, array_merge($forgot, ['username_or_email' => 'owner']));
    $token = '';
    foreach (glob($mail . '/message-*.eml') ?: [] as $file) {
        if (preg_match('#account\.php\?action=reset&token=([A-Za-z0-9%]+)#', (string)file_get_contents($file), $match) === 1) {
            $token = rawurldecode($match[1]);
        }
    }
    return $token;
}

/** Whether the reset link $token still opens its form. */
function so_link_works(string $site, string $token): bool
{
    $browser = [];
    $page = bts_request($site, '/account.php?action=reset&token=' . rawurlencode($token), $browser);
    return str_contains($page['body'], 'name="action" value="reset_password"') && !str_contains($page['body'], 'Password reset link is invalid or expired.');
}

/** Put the owner's account back: no device, no reset link, no limit counted. */
function so_reset(string $site): void
{
    $prefix = bts_site($site)['prefix'];
    bts_pdo()->exec('DELETE FROM `' . $prefix . 'remember_tokens`');
    bts_pdo()->exec('DELETE FROM `' . $prefix . 'password_reset_tokens`');
    bts_pdo()->exec('DELETE FROM `' . $prefix . 'throttle_hits`');
}

try {
    bts_section('Both sign-in forms offer Sign out every other device, not ticked', static function () use ($site): void {
        foreach (['/admin/login.php' => 'The Admin\'s sign-in form', '/account.php' => 'Account\'s sign-in form'] as $path => $label) {
            $jar = [];
            $page = bts_request($site, $path, $jar);
            $found = preg_match('/<input[^>]*name="sign_out_others"[^>]*>/', $page['body'], $match) === 1;
            bts_check($found && str_contains($page['body'], 'Sign out every other device') && !preg_match('/\schecked\b/', $match[0]), $label . ' offers the choice, not ticked');
        }
    });

    bts_section('While another browser uses Sign out all other devices again and again, a sign-in without the choice is signed out', static function () use ($site, $work, $loop): void {
        so_reset($site);
        $running = so_start_loop($site, $work, $loop);
        try {
            $jar = so_sign_in($site, false, false);
            $rounds = so_rounds($running[1]);
            bts_check(so_wait_rounds($running[1], 'signed_others_out', (int)$rounds['signed_others_out'], 2), 'The other browser goes on signing the others out');
            bts_check(!so_signed_in($site, $jar), 'The owner\'s sign-in is signed out');
        } finally {
            so_stop_loop($running);
        }
    });

    foreach ([false => 'the Admin\'s form', true => 'Account'] as $account => $label) {
        bts_section('While another browser uses Sign out all other devices again and again, a sign-in on ' . $label . ' with Sign out every other device ends that browser\'s session', static function () use ($site, $work, $loop, $account): void {
            so_reset($site);
            $running = so_start_loop($site, $work, $loop);
            try {
                $jar = so_sign_in($site, (bool)$account, true);
                $rounds = so_rounds($running[1]);
                bts_check(so_wait_rounds($running[1], 'signed_out', (int)$rounds['signed_out'], 5), 'The other browser finds itself signed out, again and again');
                $after = so_rounds($running[1]);
                bts_check(so_wait_rounds($running[1], 'signed_out', (int)$after['signed_out'], 5) && (int)so_rounds($running[1])['signed_others_out'] === (int)$after['signed_others_out'],
                    'It signs nobody out any more (' . (int)$after['signed_others_out'] . ' rounds that did, before)');
                bts_check(so_signed_in($site, $jar), 'The owner\'s sign-in stays signed in');
            } finally {
                so_stop_loop($running);
            }
            bts_check(so_signed_in($site, $jar), 'And once the other browser stops, it is still signed in');
        });
    }

    bts_section('A sign-in with the choice signs out every other device and stops unused reset links, and keeps this browser remembered', static function () use ($site, $mail): void {
        foreach ([true, false] as $choice) {
            so_reset($site);
            $other = bts_login($site);
            $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
            $device = ['bms_remember' => (string)$remembered['bms_remember']];
            $token = so_reset_link($site, $mail);
            bts_expect($token !== '' && so_link_works($site, $token), 'A reset link is mailed and opens its form');
            $jar = so_sign_in($site, true, $choice, true);
            $what = $choice ? 'With the choice' : 'Without it';
            bts_check(so_signed_in($site, $other) === !$choice, $what . ', another browser is ' . ($choice ? 'signed out' : 'still signed in'));
            bts_check(so_signed_in($site, $device) === !$choice, $what . ', another browser\'s remembered device ' . ($choice ? 'no longer signs in' : 'still signs in'));
            bts_check(so_link_works($site, $token) === !$choice, $what . ', the unused reset link ' . ($choice ? 'no longer opens its form' : 'still opens its form'));
            bts_check(so_signed_in($site, $jar), $what . ', this browser is signed in');
            bts_check((string)($jar['bms_remember'] ?? '') !== '' && so_signed_in($site, ['bms_remember' => (string)$jar['bms_remember']]), $what . ', this browser is remembered, and its device signs it back in');
        }
    });
} finally {
    bts_site_stop($site);
}

bts_finish('Sign in signs out others HTTP regression test');
