<?php
/**
 * One salted hash, unit test (Work 64A). Needs no database.
 *
 * Every hash of an address, a browser, a like key or an API token is made
 * by bms_salted_hash(). The ones stored past the request must come out
 * byte-identical to the hashes earlier versions stored, for the same salt:
 * the expected values below were made by the code on main before Work 64A
 * (commit 4773d22), with the same salts and inputs.
 *
 * Also checked: only bms_security_salt() reads the salt from config.php, so
 * no hash has a fallback salt of its own, and the System Check row for the
 * salt.
 *
 * BMS_SALTED_HASH_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. With
 * BMS_SALTED_HASH_TEST_PRINT=1 the test prints the hashes that tree makes,
 * which is how the expected values were made.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
$source = rtrim((string)getenv('BMS_SALTED_HASH_TEST_SOURCE') ?: dirname(__DIR__), '/');
$print = getenv('BMS_SALTED_HASH_TEST_PRINT') === '1';
$failures = 0;
$passes = 0;
$check = static function (bool $condition, string $label) use (&$failures, &$passes): void {
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    $condition ? $passes++ : $failures++;
};

// The salts: one like the installer writes, none, config.sample.php's
// placeholder, and one with characters a careless hash could change.
$salts = [
    'installer' => '6f1c0d9e2b7a4c3f8e5d1a0b9c8d7e6f5a4b3c2d1e0f9a8b7c6d5e4f3a2b1c0d',
    'empty' => '',
    'placeholder' => 'replace-during-install',
    'unusual' => " Sälz | mit\tLeerzeichen ",
];

$agents = [
    'chrome' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    'iphone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1.2 Mobile/15E148 Safari/604.1',
    'long' => 'ExampleReader/2.3.1 (' . str_repeat('very long platform detail; ', 12) . ')',
    'empty' => '',
];
$addresses = [
    'ipv4' => '203.0.113.7',
    'ipv6' => '2001:db8:85a3::8a2e:370:7334',
    'mapped' => '::ffff:198.51.100.4',
    'unknown' => '',
];
$likeKey = 'c0ffee00' . str_repeat('0123456789abcdef', 3) . '89abcdef0123456789abcdef';
$apiToken = 'bmsrt_' . str_repeat('5e7a', 16);

/**
 * Every stored hash, made by the tree's own functions with the request
 * values that feed them.
 *
 * @return array<string,string>
 */
function bms_salted_hash_test_values(array $agents, array $addresses, string $likeKey, string $apiToken): array
{
    $values = [];
    $request = static function (?string $agent = null, string $address = ''): void {
        if ($agent === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $agent;
        }
        $_SERVER['REMOTE_ADDR'] = $address;
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    };
    foreach ($agents as $name => $agent) {
        $request($agent);
        // remember_tokens.user_agent_hash, and its form before devices were
        // bound to the browser family and platform.
        $values['remembered device, ' . $name] = bms_remember_user_agent_hash();
        $values['remembered browser before binding, ' . $name] = bms_remember_legacy_user_agent_hash();
        // comments.user_agent_hash
        $values['comment browser, ' . $name] = bms_comment_user_agent_hash();
        // api_audit_log.user_agent_hash
        $values['API browser, ' . $name] = bms_api_hash_user_agent();
    }
    $request(null);
    $values['remembered browser before binding, no User-Agent'] = bms_remember_legacy_user_agent_hash();
    $values['comment browser, no User-Agent'] = bms_comment_user_agent_hash();
    $values['API browser, no User-Agent'] = bms_api_hash_user_agent();
    foreach ($addresses as $name => $address) {
        $request('', $address);
        // comments.ip_hash
        $values['comment network, ' . $name] = bms_comment_ip_hash();
        // password_reset_tokens.requested_ip_hash
        $values['password reset address, ' . $name] = bms_password_recovery_ip_hash();
        // api_audit_log.ip_hash and api_tokens.last_used_ip_hash
        $values['API address, ' . $name] = bms_api_hash_ip();
    }
    $values['API address, given'] = bms_api_hash_ip('198.51.100.9');
    // stream_likes.visitor_hash, from the like cookie.
    $_COOKIE[bms_stream_like_cookie_name()] = $likeKey;
    $values['like key'] = bms_stream_like_visitor_hash();
    $_COOKIE[bms_stream_like_cookie_name()] = strtoupper($likeKey);
    $values['like key, upper case cookie'] = bms_stream_like_visitor_hash();
    unset($_COOKIE[bms_stream_like_cookie_name()]);
    // api_tokens.token_hash
    $values['API token'] = bms_api_token_hash($apiToken);
    return $values;
}

// Work in a copy of the tree, so config.php can be written for each salt.
$tree = sys_get_temp_dir() . '/bms-salted-hash-' . bin2hex(random_bytes(6));
mkdir($tree . '/_bonumark_stream', 0700, true);
$copy = static function (string $from, string $to) use (&$copy): void {
    mkdir($to, 0700, true);
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        is_dir($from . '/' . $entry) ? $copy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
    }
};
$copy($source . '/_bonumark_stream/app', $tree . '/_bonumark_stream/app');
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
};
register_shutdown_function(static fn() => $remove($tree));

// Load the helpers without starting a PHP session.
define('BMS_STATELESS_PROTOCOL_REQUEST', true);
foreach (['auth.php', 'comments.php', 'interactions.php', 'password-recovery.php', 'api.php'] as $file) {
    require_once $tree . '/_bonumark_stream/app/' . $file;
}
$useSalt = static function (string $salt) use ($tree): void {
    file_put_contents($tree . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export(['security_salt' => $salt], true) . ";\n");
    bms_config(true);
};

$made = [];
foreach ($salts as $saltName => $salt) {
    $useSalt($salt);
    $made[$saltName] = bms_salted_hash_test_values($agents, $addresses, $likeKey, $apiToken);
}
if ($print) {
    fwrite(STDOUT, "<?php\n// Made by BMS_SALTED_HASH_TEST_PRINT=1 php scripts/salted-hash-test.php\nreturn " . var_export($made, true) . ";\n");
    exit(0);
}

// The expected values, made by the code on main at commit 4773d22.
$expected = require __DIR__ . '/fixtures/salted-hash-expected.php';
$tested = 0;
foreach ($expected as $saltName => $values) {
    foreach ($values as $label => $hash) {
        $tested++;
        $check(($made[$saltName][$label] ?? null) === $hash, 'With the ' . $saltName . ' salt, the ' . $label . ' hash is the one stored before');
    }
}
$check($tested > 0 && array_sum(array_map('count', $made)) === $tested && array_keys($made) === array_keys($expected), 'Every stored hash was compared (' . $tested . ')');

// No hash reads the salt itself or keeps a fallback salt.
$readers = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source . '/_bonumark_stream/app', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    foreach (file($file->getPathname()) ?: [] as $number => $line) {
        // The installer writes one, and doesn't read it.
        if (preg_match('/\[\'security_salt\'\](?!\s*=[^=>])/', $line) === 1) {
            $readers[] = substr($file->getPathname(), strlen($source) + 1) . ':' . ($number + 1);
        }
    }
}
$check(count($readers) === 1 && str_starts_with($readers[0], '_bonumark_stream/app/functions-security.php:'), 'Only bms_security_salt() reads the salt from config.php (' . implode(', ', $readers) . ')');

// The salt as read: '' when config.php has none, never a fallback.
file_put_contents($tree . '/_bonumark_stream/config.php', "<?php\nreturn ['site_name' => 'No salt'];\n");
bms_config(true);
$check(bms_security_salt() === '', 'Without a salt in config.php, the salt is empty');
$useSalt($salts['unusual']);
$check(bms_security_salt() === $salts['unusual'], 'The salt is used as written, with its spaces');
try {
    bms_salted_hash('no-such-purpose', 'value');
    $check(false, 'An unknown purpose is refused');
} catch (InvalidArgumentException $e) {
    $check(true, 'An unknown purpose is refused');
}

// System Check reports the salt, and never changes it.
$row = static function (string $salt) use ($useSalt): array {
    $useSalt($salt);
    return bms_security_salt_check_item();
};
$installer = $row(bin2hex(random_bytes(32)));
$check($installer['label'] === 'Security salt' && $installer['status'] === 'pass', 'A salt like the installer writes is OK');
$check($row(str_repeat('k', 100))['status'] === 'pass', 'A longer salt is OK');
$check($row(' ' . bin2hex(random_bytes(32)) . ' ')['status'] === 'pass', 'Spaces around a full-length salt do not matter');
$empty = $row('');
$short = $row(bin2hex(random_bytes(24)));
$placeholder = $row('replace-during-install');
$padded = $row(str_pad(bin2hex(random_bytes(20)), 64, ' ', STR_PAD_BOTH));
$check($empty['status'] === 'warn' && str_contains($empty['message'], 'No security salt is set'), 'An empty salt warns');
$check($short['status'] === 'warn' && str_contains($short['message'], 'shorter than the 64 characters the installer writes'), 'A 48-character salt warns that it is short');
$check($placeholder['status'] === 'warn' && str_contains($placeholder['message'], 'placeholder from config.sample.php'), 'The config.sample.php placeholder warns');
$check($padded['status'] === 'warn', 'Spaces do not make a short salt long enough');
foreach (['empty' => $empty, 'short' => $short, 'placeholder' => $placeholder] as $name => $warning) {
    $message = $warning['message'];
    $check(str_contains($message, 'bin2hex(random_bytes(32))') && str_contains($message, 'never changes the salt itself'), 'The ' . $name . ' warning says how to set a salt');
    $check(str_contains($message, 'remembered devices') && str_contains($message, 'API tokens') && str_contains($message, 'like') && str_contains($message, 'comment and API log hashes') && str_contains($message, 'SMTP password') && str_contains($message, 'ActivityPub signing key'), 'The ' . $name . ' warning names what a change resets');
}
$before = (string)file_get_contents($tree . '/_bonumark_stream/config.php');
bms_security_salt_check_item();
$check((string)file_get_contents($tree . '/_bonumark_stream/config.php') === $before, 'Checking the salt leaves config.php unchanged');

fwrite(STDOUT, "\nSalted hash test: {$passes} passed, {$failures} failed.\n");
exit($failures > 0 ? 1 : 0);
