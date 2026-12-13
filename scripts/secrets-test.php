<?php
/**
 * Secrets made from the security salt, unit test (Work 64B). Needs no
 * database.
 *
 * The SMTP password, ActivityPub signing keys and signed form tokens use one
 * helper, secrets.php. A secret an earlier version stored must open to
 * exactly what it held, and a form token issued before an upgrade must be
 * accepted for its two hours. The expected values in
 * fixtures/secrets-expected.php were made, with the salts below, by the code
 * on main before Work 64B (commit 1a1af72) and by the v0.8.7 and v0.8.3
 * builds.
 *
 * For each salt this checks: the key each purpose derives, the signature of
 * a form token, and whether the salt is usable; that every secret main,
 * v0.8.7 and v0.8.3 sealed opens to what it held; that a form token signed
 * with main's key an hour ago is accepted and one older than two hours is
 * not; and that a stored secret that is damaged, changed, of another format,
 * or opened with another salt or key is refused with main's message. A
 * secret this tree seals has main's form and opens with main's key.
 *
 * Each salt runs in a child process with its own config.php, in a copy of
 * the tree. BMS_SECRETS_TEST_SOURCE optionally selects the application tree
 * to test. BMS_SECRETS_TEST_PRINT=1 prints, as PHP, the values that tree
 * makes, and BMS_SECRETS_TEST_PRINT=sealed only those for each salt: the
 * fixture joins the first for main and the second for each build.
 * BMS_SECRETS_TEST_EARLIER optionally names an earlier tree to run as well:
 * what it seals and the form token it issues now must open and be accepted
 * here, and the other way round.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);

const BMS_SECRETS_TEST_SMTP_PASSWORD = "smtp pässword with spaces & symbols !@#$%^&*()\t\"'";
const BMS_SECRETS_TEST_PRIVATE_KEY = "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7fixturekey\n-----END PRIVATE KEY-----\n";
const BMS_SECRETS_TEST_ISSUED = 1765400000;

// ------------------------------------------------------------------ child

if (($argv[1] ?? '') === '--child') {
    $tree = (string)($argv[2] ?? '');
    $input = json_decode((string)stream_get_contents(STDIN), true);
    $open = is_array($input['open'] ?? null) ? $input['open'] : [];
    define('BMS_STATELESS_PROTOCOL_REQUEST', true);
    foreach (['functions.php', 'auth.php', 'mail.php', 'activitypub.php'] as $file) {
        if (is_file($tree . '/_bonumark_stream/app/' . $file)) {
            require_once $tree . '/_bonumark_stream/app/' . $file;
        }
    }
    $attempt = static function (callable $step): string {
        try {
            return 'ok: ' . $step();
        } catch (Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
    };
    $out = [];
    // Asked to open stored values, the child reports only what it opened.
    if ($open === []) {
        if (function_exists('bms_secret_salt')) {
            $out['salt usable'] = bms_secret_salt() !== '' ? 'yes' : 'no';
        }
        if (function_exists('bms_mail_secret_key')) {
            $out['SMTP key'] = $attempt(static fn(): string => bin2hex(bms_mail_secret_key()));
            $out['SMTP storage available'] = bms_mail_secret_storage_available() ? 'yes' : 'no';
            $out['SMTP sealed'] = $attempt(static fn(): string => bms_mail_encrypt_secret(BMS_SECRETS_TEST_SMTP_PASSWORD));
            $out['SMTP sealed, empty password'] = $attempt(static fn(): string => bms_mail_encrypt_secret(''));
        }
        if (function_exists('bms_activitypub_key_encryption_key')) {
            $out['ActivityPub key'] = $attempt(static fn(): string => bin2hex(bms_activitypub_key_encryption_key()));
            $out['ActivityPub sealed'] = $attempt(static fn(): string => bms_activitypub_encrypt_private_key(BMS_SECRETS_TEST_PRIVATE_KEY));
        }
        if (function_exists('bms_form_token_key')) {
            $key = bms_form_token_key();
            $out['form token key'] = bin2hex($key);
            $out['form token signature'] = $key !== '' ? bms_form_token_signature('login', BMS_SECRETS_TEST_ISSUED, $key) : '';
            if ($key !== '' && !empty($input['issue'])) {
                $out['form token issued now'] = bms_form_token('login');
            }
        }
    }
    foreach ($open as $case) {
        [$kind, $label, $value, $keyHex] = $case + [null, null, '', ''];
        $out['open: ' . $label] = $attempt(static fn(): string => match ($kind) {
            // v0.8.3 and earlier store no SMTP password encrypted.
            'smtp' => !function_exists('bms_mail_decrypt_secret') ? 'absent' : bms_mail_decrypt_secret((string)$value),
            'activitypub' => bms_activitypub_decrypt_private_key((string)$value),
            'activitypub with key' => bms_activitypub_decrypt_private_key_with_key((string)$value, (string)hex2bin((string)$keyHex)),
            'activitypub seal with key' => strlen(bms_activitypub_encrypt_private_key_with_key((string)$value, (string)hex2bin((string)$keyHex))) > 0 ? 'sealed' : '',
            // v0.8.7 and earlier have no form tokens.
            'form token' => !function_exists('bms_form_token_is_valid') ? 'absent' : (bms_form_token_is_valid('login', (string)$value) ? 'accepted' : 'refused'),
        });
    }
    fwrite(STDOUT, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    exit(0);
}

// ----------------------------------------------------------------- parent

$source = rtrim((string)getenv('BMS_SECRETS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$print = (string)getenv('BMS_SECRETS_TEST_PRINT');
$earlierSource = rtrim((string)getenv('BMS_SECRETS_TEST_EARLIER'), '/');
$failures = 0;
$passes = 0;
$check = static function (bool $condition, string $label) use (&$failures, &$passes): void {
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    $condition ? $passes++ : $failures++;
};

// The salts: one like the installer writes, the shortest usable, one with
// spaces around it, one with characters outside ASCII, and three that are
// not usable: one character too short, config.sample.php's placeholder, and
// none.
$salts = [
    'installer' => '6f1c0d9e2b7a4c3f8e5d1a0b9c8d7e6f5a4b3c2d1e0f9a8b7c6d5e4f3a2b1c0d',
    'exactly 32' => 'abcdefghijklmnopqrstuvwxyz012345',
    'spaces around' => "  \tabcdefghijklmnopqrstuvwxyz012345\n ",
    'unusual' => " Sälz | mit\tLeerzeichen, Ümläuten und € ",
    'short' => 'abcdefghijklmnopqrstuvwxyz01234',
    'placeholder' => 'replace-during-install',
    'empty' => '',
];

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
$copies = [];
register_shutdown_function(static function () use (&$copies, $remove): void {
    foreach ($copies as $copy) {
        $remove($copy);
    }
});

/** A copy of $from's application, so config.php can be written for each salt. */
$copyTree = static function (string $from) use (&$copies): string {
    $tree = sys_get_temp_dir() . '/bms-secrets-' . bin2hex(random_bytes(6));
    $copies[] = $tree;
    $copy = static function (string $from, string $to) use (&$copy): void {
        mkdir($to, 0700, true);
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir($from . '/' . $entry) ? $copy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
        }
    };
    $copy($from . '/_bonumark_stream/app', $tree . '/_bonumark_stream/app');
    return $tree;
};

/** What the tree makes with $salt, and what it opens of $open. */
$run = static function (string $tree, string $salt, array $open = [], bool $issue = false): array {
    file_put_contents($tree . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export(['security_salt' => $salt], true) . ";\n");
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, '--child', $tree], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start a child process.');
    }
    fwrite($pipes[0], (string)json_encode(['open' => $open, 'issue' => $issue], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    fclose($pipes[0]);
    $output = (string)stream_get_contents($pipes[1]);
    $errors = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $decoded = json_decode($output, true);
    if ($status !== 0 || !is_array($decoded)) {
        throw new RuntimeException('The child process failed: ' . trim($errors . ' ' . $output));
    }
    return $decoded;
};

/** The sealed value an entry holds, without its 'ok: ', or ''. */
$sealed = static fn(array $values, string $label): string => str_starts_with((string)($values[$label] ?? ''), 'ok: ') ? substr((string)$values[$label], 4) : '';

/**
 * Stored secrets that must not open, made from an SMTP password and an
 * ActivityPub key sealed with the installer salt.
 *
 * @return array{installer:list<array>,other_salt:list<array>,no_salt:list<array>}
 */
$cases = static function (string $smtp, string $activitypub, string $activitypubKeyHex): array {
    $prefix = 'bms-enc:v1:';
    $changed = static function (string $json, callable $change): string {
        $decoded = json_decode($json, true);
        $decoded = $change(is_array($decoded) ? $decoded : []);
        return (string)json_encode($decoded, JSON_UNESCAPED_SLASHES);
    };
    $flip = static function (string $base64): string {
        $bytes = (string)base64_decode($base64, true);
        if ($bytes !== '') {
            $bytes[0] = chr(ord($bytes[0]) ^ 0x01);
        }
        return base64_encode($bytes);
    };
    $smtpJson = substr($smtp, strlen($prefix));
    $forms = static fn(string $json): array => [
        'of another format' => 'not json',
        'of another version' => $changed($json, static fn(array $d): array => ['version' => 2] + $d),
        'with another cipher' => $changed($json, static fn(array $d): array => ['cipher' => 'aes-128-gcm'] + $d),
        'with a short IV' => $changed($json, static fn(array $d): array => ['iv' => base64_encode(substr((string)base64_decode((string)($d['iv'] ?? ''), true), 0, 8))] + $d),
        'with a short tag' => $changed($json, static fn(array $d): array => ['tag' => base64_encode(substr((string)base64_decode((string)($d['tag'] ?? ''), true), 0, 12))] + $d),
        'whose ciphertext is not base64' => $changed($json, static fn(array $d): array => ['ciphertext' => '***'] + $d),
        'with a changed ciphertext' => $changed($json, static fn(array $d): array => ['ciphertext' => $flip((string)($d['ciphertext'] ?? ''))] + $d),
        'with a changed tag' => $changed($json, static fn(array $d): array => ['tag' => $flip((string)($d['tag'] ?? ''))] + $d),
        'with a changed IV' => $changed($json, static fn(array $d): array => ['iv' => $flip((string)($d['iv'] ?? ''))] + $d),
    ];
    $installer = [
        ['smtp', 'SMTP password', $smtp, ''],
        ['smtp', 'SMTP password saved before encryption', 'plain old password', ''],
        ['smtp', 'no SMTP password', '', ''],
        ['activitypub', 'ActivityPub key', $activitypub, ''],
        ['activitypub with key', 'ActivityPub key with its key', $activitypub, $activitypubKeyHex],
        ['activitypub with key', 'ActivityPub key with another key', $activitypub, hash('sha256', 'another key')],
        ['activitypub with key', 'ActivityPub key with a 16-byte key', $activitypub, substr($activitypubKeyHex, 0, 32)],
        ['activitypub seal with key', 'sealing an ActivityPub key with a 16-byte key', BMS_SECRETS_TEST_PRIVATE_KEY, substr($activitypubKeyHex, 0, 32)],
    ];
    foreach ($forms($smtpJson) as $label => $value) {
        $installer[] = ['smtp', 'SMTP password ' . $label, $prefix . $value, ''];
    }
    foreach ($forms($activitypub) as $label => $value) {
        $installer[] = ['activitypub', 'ActivityPub key ' . $label, $value, ''];
    }
    $elsewhere = [
        ['smtp', 'SMTP password sealed with the installer salt', $smtp, ''],
        ['activitypub', 'ActivityPub key sealed with the installer salt', $activitypub, ''],
    ];
    return ['installer' => $installer, 'other_salt' => $elsewhere, 'no_salt' => $elsewhere];
};

/**
 * Everything the tree makes: for each salt, and, unless only $sealedOnly,
 * what it opens of the stored secrets $cases makes from $base (the tree's
 * own, when $base is null).
 */
$made = static function (string $tree, bool $sealedOnly = false, ?array $base = null) use ($salts, $run, $sealed, $cases): array {
    $made = [];
    foreach ($salts as $name => $salt) {
        $made[$name] = $run($tree, $salt);
    }
    if ($sealedOnly) {
        return $made;
    }
    $base ??= $made['installer'];
    $keyHex = substr((string)($base['ActivityPub key'] ?? ''), 4);
    $list = $cases($sealed($base, 'SMTP sealed'), $sealed($base, 'ActivityPub sealed'), $keyHex);
    $made['cases']['installer'] = $run($tree, $salts['installer'], $list['installer']);
    $made['cases']['exactly 32'] = $run($tree, $salts['exactly 32'], $list['other_salt']);
    $made['cases']['short'] = $run($tree, $salts['short'], $list['no_salt']);
    return $made;
};

$tree = $copyTree($source);
if ($print !== '') {
    fwrite(STDOUT, var_export($made($tree, $print === 'sealed'), true) . "\n");
    exit(0);
}

$expected = require __DIR__ . '/fixtures/secrets-expected.php';
$main = $expected['main'];

// The keys, signatures and messages are main's, for every salt and case.
$here = $made($tree, false, $main['installer']);
$compared = 0;
foreach ($salts as $name => $salt) {
    foreach (['SMTP key', 'SMTP storage available', 'SMTP sealed, empty password', 'ActivityPub key', 'form token key', 'form token signature'] as $label) {
        $compared++;
        $check(array_key_exists($label, $main[$name]) && ($here[$name][$label] ?? null) === $main[$name][$label], 'With the ' . $name . ' salt, the ' . $label . ' is main\'s (' . (string)($here[$name][$label] ?? 'none') . ')');
    }
    foreach (['SMTP sealed', 'ActivityPub sealed'] as $label) {
        $refused = !str_starts_with((string)($main[$name][$label] ?? ''), 'ok: ');
        if ($refused) {
            $compared++;
            $check(($here[$name][$label] ?? null) === $main[$name][$label], 'With the ' . $name . ' salt, ' . ($label === 'SMTP sealed' ? 'an SMTP password' : 'an ActivityPub key') . ' is refused as on main (' . (string)($here[$name][$label] ?? 'none') . ')');
        }
    }
    $usable = !in_array($name, ['short', 'placeholder', 'empty'], true);
    $check(($here[$name]['salt usable'] ?? null) === ($usable ? 'yes' : 'no'), 'The ' . $name . ' salt is ' . ($usable ? '' : 'not ') . 'usable');
}
foreach ($main['cases'] as $saltName => $results) {
    foreach ($results as $label => $result) {
        if (!str_starts_with($label, 'open: ')) {
            continue;
        }
        $compared++;
        $check(($here['cases'][$saltName][$label] ?? null) === $result, 'With the ' . $saltName . ' salt, ' . substr($label, 6) . ': as on main (' . (string)($here['cases'][$saltName][$label] ?? 'none') . ')');
    }
}
$check($compared > 60, 'Every key, signature and message was compared with main\'s (' . $compared . ')');

// Every secret main and the builds sealed opens to what it held.
foreach ($expected as $treeName => $values) {
    foreach ($salts as $name => $salt) {
        $open = [];
        foreach (['SMTP sealed' => 'smtp', 'ActivityPub sealed' => 'activitypub'] as $label => $kind) {
            if ($sealed($values[$name] ?? [], $label) !== '') {
                $open[] = [$kind, $label, $sealed($values[$name], $label), ''];
            }
        }
        if ($open === []) {
            continue;
        }
        $opened = $run($tree, $salt, $open);
        foreach ($open as [$kind, $label]) {
            $plain = $kind === 'smtp' ? BMS_SECRETS_TEST_SMTP_PASSWORD : BMS_SECRETS_TEST_PRIVATE_KEY;
            $check(($opened['open: ' . $label] ?? null) === 'ok: ' . $plain, 'With the ' . $name . ' salt, ' . ($kind === 'smtp' ? 'the SMTP password' : 'the ActivityPub key') . ' ' . $treeName . ' sealed opens to what it held');
        }
    }
}
$check(isset($expected['main'], $expected['v0.8.7'], $expected['v0.8.3']), 'Secrets sealed by main, v0.8.7 and v0.8.3 were opened');

// A secret sealed here has main's form, and opens with main's key.
foreach ($salts as $name => $salt) {
    foreach (['SMTP sealed' => ['SMTP key', 'bonumark-stream-smtp-password-v1', BMS_SECRETS_TEST_SMTP_PASSWORD, 'bms-enc:v1:'], 'ActivityPub sealed' => ['ActivityPub key', 'bonumark-stream-activitypub-key-v1', BMS_SECRETS_TEST_PRIVATE_KEY, '']] as $label => [$keyLabel, $aad, $plain, $prefix]) {
        $value = $sealed($here[$name], $label);
        if ($value === '') {
            continue;
        }
        $json = str_starts_with($value, $prefix) ? substr($value, strlen($prefix)) : '';
        $decoded = json_decode($json, true);
        $iv = (string)base64_decode((string)($decoded['iv'] ?? ''), true);
        $tag = (string)base64_decode((string)($decoded['tag'] ?? ''), true);
        $form = is_array($decoded) && array_keys($decoded) === ['version', 'cipher', 'iv', 'tag', 'ciphertext'] && $decoded['version'] === 1 && $decoded['cipher'] === 'aes-256-gcm' && strlen($iv) === 12 && strlen($tag) === 16
            && !str_contains($json, '\\/');
        $key = (string)hex2bin(substr((string)$main[$name][$keyLabel], 4));
        $opened = $form ? openssl_decrypt((string)base64_decode((string)$decoded['ciphertext'], true), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad) : false;
        $check($form && $opened === $plain, 'With the ' . $name . ' salt, ' . ($label === 'SMTP sealed' ? 'an SMTP password' : 'an ActivityPub key') . ' sealed here has main\'s form and opens with main\'s key');
    }
}

// A form token signed with main's key is accepted for two hours.
foreach ($salts as $name => $salt) {
    $keyHex = (string)$main[$name]['form token key'];
    if ($keyHex === '') {
        continue;
    }
    $key = (string)hex2bin($keyHex);
    $check(hash_hmac('sha256', 'login' . "\0" . BMS_SECRETS_TEST_ISSUED, $key) === $main[$name]['form token signature'], 'With the ' . $name . ' salt, main signed a form token as this test does');
    $token = static fn(int $issued, string $form = 'login'): string => $issued . '.' . hash_hmac('sha256', $form . "\0" . $issued, $key);
    $results = $run($tree, $salt, [
        ['form token', 'issued an hour ago', $token(time() - 3600), ''],
        ['form token', 'issued 1 hour 59 minutes ago', $token(time() - 7140), ''],
        ['form token', 'issued 2 hours and a minute ago', $token(time() - 7260), ''],
        ['form token', 'issued for another form', $token(time() - 60, 'register'), ''],
    ]);
    $check(($results['open: issued an hour ago'] ?? '') === 'ok: accepted', 'With the ' . $name . ' salt, a form token main signed an hour ago is accepted');
    $check(($results['open: issued 1 hour 59 minutes ago'] ?? '') === 'ok: accepted', 'With the ' . $name . ' salt, a form token main signed 1 hour 59 minutes ago is accepted');
    $check(($results['open: issued 2 hours and a minute ago'] ?? '') === 'ok: refused', 'With the ' . $name . ' salt, a form token signed more than two hours ago is not');
    $check(($results['open: issued for another form'] ?? '') === 'ok: refused', 'With the ' . $name . ' salt, a form token signed for another form is not');
}

// Only secrets.php derives keys and seals secrets, and only it and
// bms_salted_hash() read the salt.
$derives = [];
$readers = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source . '/_bonumark_stream/app', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $relative = substr($file->getPathname(), strlen($source) + 1);
    foreach (file($file->getPathname()) ?: [] as $number => $line) {
        if (preg_match('/\b(hash_hkdf|openssl_encrypt|openssl_decrypt)\(/', $line) === 1) {
            $derives[] = $relative . ':' . ($number + 1);
        }
        if (str_contains($line, 'bms_security_salt()') && !str_contains($line, 'function bms_security_salt()') && !preg_match('#^\s*(\*|//)#', $line)) {
            $readers[] = $relative . ':' . ($number + 1);
        }
    }
}
$check($derives !== [] && array_filter($derives, static fn(string $at): bool => !str_starts_with($at, '_bonumark_stream/app/secrets.php:')) === [], 'Only secrets.php derives keys and seals secrets (' . implode(', ', $derives) . ')');
$check(array_filter($readers, static fn(string $at): bool => !str_starts_with($at, '_bonumark_stream/app/secrets.php:') && !str_starts_with($at, '_bonumark_stream/app/functions-security.php:')) === [], 'Only secrets.php and functions-security.php read the salt (' . implode(', ', $readers) . ')');

// Optionally, an earlier tree run live: what each seals opens in the other,
// and the form token each issues now the other accepts.
if ($earlierSource !== '') {
    $earlier = $copyTree($earlierSource);
    foreach (['installer', 'exactly 32', 'unusual'] as $name) {
        $then = $run($earlier, $salts[$name], [], true);
        $now = $run($tree, $salts[$name], [], true);
        foreach ([[$then, $tree, 'the earlier tree', 'here'], [$now, $earlier, 'here', 'the earlier tree']] as [$from, $to, $sealedBy, $openedBy]) {
            $open = [];
            foreach (['SMTP sealed' => 'smtp', 'ActivityPub sealed' => 'activitypub'] as $label => $kind) {
                if ($sealed($from, $label) !== '') {
                    $open[] = [$kind, $label, $sealed($from, $label), ''];
                }
            }
            if (isset($from['form token issued now'])) {
                $open[] = ['form token', 'form token issued now', (string)$from['form token issued now'], ''];
            }
            $opened = $run($to, $salts[$name], $open);
            foreach ($open as [$kind, $label]) {
                $want = match ($kind) {
                    'smtp' => 'ok: ' . BMS_SECRETS_TEST_SMTP_PASSWORD,
                    'activitypub' => 'ok: ' . BMS_SECRETS_TEST_PRIVATE_KEY,
                    default => 'ok: accepted',
                };
                if (($opened['open: ' . $label] ?? null) === 'ok: absent') {
                    fwrite(STDOUT, 'SKIP With the ' . $name . ' salt, the ' . $label . ' ' . $sealedBy . ': ' . $openedBy . " cannot open it\n");
                    continue;
                }
                $check(($opened['open: ' . $label] ?? null) === $want, 'With the ' . $name . ' salt, the ' . $label . ' ' . $sealedBy . ' works ' . $openedBy);
            }
        }
    }
}

fwrite(STDOUT, "\nSecrets test: " . $passes . ' passed, ' . $failures . " failed.\n");
exit($failures === 0 ? 0 : 1);
