<?php
/**
 * Admin → Mail's stored SMTP password: HTTP regression test (Work 71).
 *
 * On a disposable install, with two local SMTP servers that accept a sign-in
 * and record the username and password each one receives:
 *
 * - A blank SMTP password field keeps the stored password while the
 *   transport, host, port, encryption and username stay as saved.
 * - Saving a change to any of them with the field blank is refused, says to
 *   enter the password again, and changes nothing; Send test still sends
 *   with the saved settings, to the saved server.
 * - The change saves with the password entered again, or with the stored
 *   password cleared, and with no password stored.
 * - The help text says when a blank field keeps the password.
 * - A password _bonumark_stream/config.php holds, with none in the
 *   settings, is kept the same way, and can be cleared.
 *
 * The passwords are made up for the test.
 *
 * BMS_MAIL_PASSWORD_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_MAIL_PASSWORD_TEST_SOURCE') ?: dirname(__DIR__), '/');

const MSP_STORED = 'Made-Up-Stored-Secret-71';
const MSP_SECOND = 'Made-Up-Second-Secret-71';
const MSP_CONFIG = 'Made-Up-Config-Secret-71';
const MSP_REFUSED = 'Enter the SMTP password again to save a new transport, host, port, encryption or username.';

// Each server greets, offers AUTH LOGIN and accepts any sign-in and any
// message, and records each sign-in and each recipient, a JSON line each.
$serverScript = bts_temp_file('smtp-server', '.php');
file_put_contents($serverScript, <<<'PHP'
<?php
declare(strict_types=1);
[, $address, $log] = $argv;
$server = stream_socket_server('tcp://' . $address, $errno, $error);
if ($server === false) {
    fwrite(STDERR, 'The server could not listen: ' . $error . "\n");
    exit(1);
}
$note = static function (array $entry) use ($log): void {
    file_put_contents($log, json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
};
while (true) {
    $client = @stream_socket_accept($server, 5);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 20);
    @fwrite($client, "220 smtp.test ESMTP\r\n");
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        $verb = strtoupper((string)strtok($line, ' :'));
        if ($verb === 'EHLO' || $verb === 'HELO') {
            fwrite($client, "250-smtp.test\r\n250-AUTH LOGIN\r\n250 8BITMIME\r\n");
        } elseif ($verb === 'AUTH') {
            // AUTH LOGIN: the username, then the password, each base64.
            fwrite($client, "334 VXNlcm5hbWU6\r\n");
            $username = fgets($client);
            fwrite($client, "334 UGFzc3dvcmQ6\r\n");
            $password = fgets($client);
            if ($username === false || $password === false) {
                break;
            }
            $note(['username' => (string)base64_decode(rtrim($username, "\r\n"), true), 'password' => (string)base64_decode(rtrim($password, "\r\n"), true)]);
            fwrite($client, "235 2.7.0 Authentication successful\r\n");
        } elseif ($verb === 'MAIL') {
            fwrite($client, "250 2.1.0 Ok\r\n");
        } elseif ($verb === 'RCPT') {
            $note(['recipient' => trim(substr($line, 8), '<> ')]);
            fwrite($client, "250 2.1.5 Ok\r\n");
        } elseif ($verb === 'DATA') {
            fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");
            while (($part = fgets($client)) !== false && rtrim($part, "\r\n") !== '.') {
            }
            fwrite($client, "250 2.0.0 Ok: queued\r\n");
        } elseif ($verb === 'RSET' || $verb === 'NOOP') {
            fwrite($client, "250 2.0.0 Ok\r\n");
        } elseif ($verb === 'QUIT') {
            fwrite($client, "221 2.0.0 Bye\r\n");
            break;
        } else {
            fwrite($client, "502 5.5.2 Error: command not recognized\r\n");
        }
    }
    fclose($client);
}
PHP);

/** Start one server; returns its port and its log. */
function msp_server(string $script, string $label): array
{
    $log = bts_temp_file($label . '-log', '.jsonl');
    touch($log);
    $address = bts_free_address();
    bts_start([PHP_BINARY, $script, $address, $log], bts_temp_file($label . '-output', '.log'), null, null, $address);
    bts_expect(bts_wait_for_address($address, 10.0), 'The local SMTP server ' . $label . ' listens');
    return ['port' => (int)substr($address, strrpos($address, ':') + 1), 'log' => $log];
}

/** Each sign-in a server has received, oldest first: [username, password]. */
function msp_sign_ins(array $server): array
{
    clearstatcache(true, $server['log']);
    $signIns = [];
    foreach (file($server['log'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        if (is_array($entry) && isset($entry['password'])) {
            $signIns[] = [(string)($entry['username'] ?? ''), (string)$entry['password']];
        }
    }
    return $signIns;
}

/** Every recipient a server has accepted. */
function msp_recipients(array $server): array
{
    clearstatcache(true, $server['log']);
    $recipients = [];
    foreach (file($server['log'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        if (is_array($entry) && isset($entry['recipient'])) {
            $recipients[] = (string)$entry['recipient'];
        }
    }
    return $recipients;
}

/** Save Admin → Mail with $fields over the fields it shows, and the owner's current password; returns the page that answers, in one line. */
function msp_save(string $site, array &$jar, array $fields): string
{
    $page = bts_request($site, '/admin/mail.php', $jar);
    $form = array_merge(bts_form_fields($page['body'], 'name="mail_action" value="save"'), ['current_password' => BTS_OWNER_PASSWORD], $fields);
    bts_request($site, '/admin/mail.php', $jar, $form);
    return msp_text(bts_request($site, '/admin/mail.php', $jar)['body']);
}

/** Press Send test to $recipient; returns the page that answers, in one line. */
function msp_test(string $site, array &$jar, string $recipient): string
{
    $page = bts_request($site, '/admin/mail.php', $jar);
    $form = array_merge(bts_form_fields($page['body'], 'name="mail_action" value="test"'), ['test_recipient' => $recipient]);
    bts_request($site, '/admin/mail.php', $jar, $form);
    return msp_text(bts_request($site, '/admin/mail.php', $jar)['body']);
}

/** A page's text in one line. */
function msp_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** The mail settings as the transports read them. */
function msp_settings(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/mail.php';
        $settings = bms_mail_settings();
        bts_out(['transport' => $settings['mail_transport'], 'host' => $settings['mail_smtp_host'], 'port' => $settings['mail_smtp_port'], 'encryption' => $settings['mail_smtp_encryption'],
            'username' => $settings['mail_smtp_username'], 'password' => $settings['mail_smtp_password'], 'state' => bms_mail_smtp_password_state()]);
        PHP);
}

$first = msp_server($serverScript, 'first');
$second = msp_server($serverScript, 'second');
// OPcache off: a section rewrites config.php and needs each request to read it.
$site = bts_site_start(['source' => $source, 'config' => ['site_name' => 'Mail Password Fixture'], 'php_ini' => ['opcache.enable=0']]);
$jar = bts_login($site);
$saved = [
    'mail_transport' => 'smtp', 'mail_from_name' => 'Mail Password Fixture', 'mail_from_email' => 'sender@example.test', 'mail_reply_to' => '',
    'mail_smtp_host' => '127.0.0.1', 'mail_smtp_port' => (string)$first['port'], 'mail_smtp_encryption' => 'none', 'mail_smtp_username' => 'mailer',
];

bts_section('A blank password field keeps the stored password while the server stays the same', static function () use ($site, &$jar, $saved, $first): void {
    $page = msp_save($site, $jar, $saved + ['mail_smtp_password' => MSP_STORED]);
    $settings = msp_settings($site);
    bts_check(str_contains($page, 'Mail settings saved.') && $settings['password'] === MSP_STORED && $settings['state'] === 'encrypted', 'The owner saves Native SMTP with a username and a password, stored encrypted');
    bts_check(str_contains($page, 'Leave this blank to keep it while the transport, host, port, encryption and username stay the same; to change any of them, enter the password again.'),
        'The help text says a blank field keeps the password only while the transport, host, port, encryption and username stay the same');

    $page = msp_save($site, $jar, $saved + ['mail_from_name' => 'Renamed Sender', 'mail_smtp_password' => '']);
    $settings = msp_settings($site);
    bts_check(str_contains($page, 'Mail settings saved.') && $settings['password'] === MSP_STORED, 'Saving with the field blank and only the From name changed keeps the stored password');
    bts_check(str_contains(msp_test($site, $jar, 'first@example.test'), 'Test email sent.') && msp_sign_ins($first) === [['mailer', MSP_STORED]], 'Send test signs in to the saved server with the stored password');
});

bts_section('A change to the server with the field blank asks for the password again', static function () use ($site, &$jar, $saved, $first, $second): void {
    $changes = [
        'the port' => ['mail_smtp_port' => (string)$second['port']],
        'the host' => ['mail_smtp_host' => 'localhost'],
        'the username' => ['mail_smtp_username' => 'someone-else'],
        'the encryption' => ['mail_smtp_encryption' => 'ssl'],
        'the transport' => ['mail_transport' => 'smtp_phpmailer'],
    ];
    foreach ($changes as $label => $change) {
        $page = msp_save($site, $jar, array_merge($saved, $change, ['mail_from_name' => 'Changed Along', 'mail_smtp_password' => '']));
        $settings = msp_settings($site);
        bts_check(str_contains($page, MSP_REFUSED) && !str_contains($page, 'Mail settings saved.'), 'Saving ' . $label . ' changed with the field blank says to enter the password again');
        bts_check($settings['transport'] === 'smtp' && $settings['host'] === '127.0.0.1' && (int)$settings['port'] === $first['port'] && $settings['encryption'] === 'none' && $settings['username'] === 'mailer'
            && $settings['password'] === MSP_STORED && !str_contains($page, 'Changed Along'), 'Nothing is changed when ' . $label . ' was changed with the field blank');
        $recipient = str_replace(' ', '-', $label) . '@example.test';
        $answer = msp_test($site, $jar, $recipient);
        $recipients = msp_recipients($first);
        bts_check(str_contains($answer, 'Test email sent.') && end($recipients) === $recipient && msp_sign_ins($second) === [],
            'After ' . $label . ' was changed with the field blank, Send test still sends with the saved settings, and the other server has received no sign-in');
    }
});

bts_section('A change to the server saves with the password entered again, or cleared', static function () use ($site, &$jar, $saved, $first, $second): void {
    $page = msp_save($site, $jar, array_merge($saved, ['mail_smtp_port' => (string)$second['port'], 'mail_smtp_password' => MSP_SECOND]));
    $settings = msp_settings($site);
    bts_check(str_contains($page, 'Mail settings saved.') && (int)$settings['port'] === $second['port'] && $settings['password'] === MSP_SECOND, 'A new port saves with the password entered again');
    bts_check(str_contains(msp_test($site, $jar, 'third@example.test'), 'Test email sent.') && msp_sign_ins($second) === [['mailer', MSP_SECOND]], 'Send test signs in to the new server with the password entered for it');

    $page = msp_save($site, $jar, array_merge($saved, ['mail_smtp_password' => '', 'clear_smtp_password' => '1']));
    $settings = msp_settings($site);
    bts_check(str_contains($page, 'Mail settings saved.') && (int)$settings['port'] === $first['port'] && $settings['state'] === 'none', 'A new port saves with the stored password cleared');

    $page = msp_save($site, $jar, array_merge($saved, ['mail_smtp_host' => 'localhost', 'mail_smtp_password' => '']));
    bts_check(str_contains($page, 'Mail settings saved.') && msp_settings($site)['host'] === 'localhost', 'With no password stored, a new host saves with the field blank');
});

bts_section('A password config.php holds is kept the same way', static function () use ($site, &$jar, $saved, $first, $second): void {
    $page = msp_save($site, $jar, array_merge($saved, ['mail_smtp_password' => '']));
    bts_expect(str_contains($page, 'Mail settings saved.') && msp_settings($site)['state'] === 'none', 'The saved server is back, with no password stored');
    // The password is in config.php alone, as an owner may put it there.
    bts_run($site, <<<'PHP'
        $pdo->prepare('DELETE FROM `' . $prefix . 'settings` WHERE setting_key = ?')->execute(['mail_smtp_password']);
        bts_out(true);
        PHP);
    $configFile = bts_site($site)['root'] . '/_bonumark_stream/config.php';
    $config = require $configFile;
    $config['mail_smtp_password'] = MSP_CONFIG;
    file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n");
    bts_expect(msp_settings($site)['password'] === MSP_CONFIG, 'The transports read the password config.php holds');

    $page = msp_text(bts_request($site, '/admin/mail.php', $jar)['body']);
    bts_check(str_contains($page, 'A password is stored. Leave this blank to keep it while the transport, host, port, encryption and username stay the same') && str_contains($page, 'Clear the saved SMTP password'),
        'Admin → Mail says a password is stored, and offers to clear it');

    $before = count(msp_sign_ins($second));
    $page = msp_save($site, $jar, array_merge($saved, ['mail_smtp_port' => (string)$second['port'], 'mail_smtp_password' => '']));
    $settings = msp_settings($site);
    bts_check(str_contains($page, MSP_REFUSED) && (int)$settings['port'] === $first['port'] && $settings['password'] === MSP_CONFIG, 'Saving a new port with the field blank says to enter the password again, and changes nothing');
    $answer = msp_test($site, $jar, 'config-kept@example.test');
    $signIns = msp_sign_ins($first);
    bts_check(str_contains($answer, 'Test email sent.') && end($signIns) === ['mailer', MSP_CONFIG] && count(msp_sign_ins($second)) === $before,
        'Send test still signs in to the saved server, and the other server has received no sign-in');

    $page = msp_save($site, $jar, array_merge($saved, ['mail_smtp_port' => (string)$second['port'], 'mail_smtp_password' => '', 'clear_smtp_password' => '1']));
    $settings = msp_settings($site);
    bts_check(str_contains($page, 'Mail settings saved.') && (int)$settings['port'] === $second['port'] && $settings['password'] === '', 'The new port saves with the saved password cleared, and the transports then have no password');
});

bts_site_stop($site);
bts_finish('Mail stored password runtime test');
