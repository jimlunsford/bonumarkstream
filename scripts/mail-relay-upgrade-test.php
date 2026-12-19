<?php
/**
 * Mail through a relay that needs no sign-in keeps working after the
 * upgrade (Work 64B).
 *
 * Some hosts relay mail without a sign-in: Mail Settings then names an SMTP
 * host with no username and no password. Each site in this test saves such
 * settings through its own Mail Settings and sends a test message through a
 * loopback relay that offers no sign-in and refuses one. The test checks
 * that Mail Settings reports the message sent, that the relay received it
 * from the sender Mail Settings names, with no sign-in, and that Mail
 * Settings asks for no password:
 *
 * - on a site this tree installs;
 * - on two sites v0.8.7 installs (the tree in the folder
 *   BMS_EDITOR_RECOVERY_BUILDS names; SKIP when it is not set), before and
 *   after the upgrade to this tree as the owner runs it (the files copied
 *   over, then scripts/run-migrations.php --run): one keeps the empty
 *   password v0.8.7's installer stores, and one saved a username and a
 *   password, then cleared both. After the upgrade the stored password is
 *   still the one v0.8.7 stored, and this tree reads it as no password.
 *
 * Runs against disposable installs (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files, the loopback HTTP servers and the relay are
 * temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = dirname(__DIR__);
$pdo = bts_pdo();
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

// The relay: it greets, offers no AUTH and refuses one, accepts mail for
// any recipient, and logs each line it receives and each message, a JSON
// line each.
$relayScript = bts_temp_file('mail-relay', '.php');
file_put_contents($relayScript, <<<'PHP'
<?php
declare(strict_types=1);
[, $address, $log] = $argv;
$server = stream_socket_server('tcp://' . $address, $errno, $error);
if ($server === false) {
    fwrite(STDERR, 'The relay could not listen: ' . $error . "\n");
    exit(1);
}
$note = static function (int $session, string $kind, string $text) use ($log): void {
    file_put_contents($log, json_encode(['session' => $session, $kind => $text], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
};
$session = 0;
while (true) {
    $client = @stream_socket_accept($server, 5);
    if ($client === false) {
        continue;
    }
    $session++;
    stream_set_timeout($client, 20);
    @fwrite($client, "220 relay.test ESMTP\r\n");
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        $note($session, 'command', $line);
        $verb = strtoupper((string)strtok($line, ' :'));
        if ($verb === 'EHLO' || $verb === 'HELO') {
            fwrite($client, "250-relay.test\r\n250-8BITMIME\r\n250 SIZE 10485760\r\n");
        } elseif ($verb === 'AUTH') {
            fwrite($client, "503 5.5.1 Error: authentication not enabled\r\n");
        } elseif ($verb === 'MAIL') {
            fwrite($client, "250 2.1.0 Ok\r\n");
        } elseif ($verb === 'RCPT') {
            fwrite($client, "250 2.1.5 Ok\r\n");
        } elseif ($verb === 'DATA') {
            fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");
            $data = '';
            while (($part = fgets($client)) !== false && rtrim($part, "\r\n") !== '.') {
                $data .= $part;
            }
            $note($session, 'message', $data);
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
$relayLog = bts_temp_file('mail-relay-log', '.jsonl');
touch($relayLog);
$relayAddress = bts_free_address();
bts_start([PHP_BINARY, $relayScript, $relayAddress, $relayLog], bts_temp_file('mail-relay-output', '.log'), null, null, $relayAddress);
if (!bts_wait_for_address($relayAddress, 10.0)) {
    bts_check(false, 'The loopback relay listens at ' . $relayAddress);
    bts_finish('Mail relay upgrade test');
}
$relayPort = (int)substr($relayAddress, strrpos($relayAddress, ':') + 1);

/** What the relay received for $recipient: the lines of that session, and the messages it accepted. */
$relayed = static function (string $recipient) use ($relayLog): array {
    $sessions = [];
    foreach (file($relayLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        if (!is_array($entry)) {
            continue;
        }
        $number = (int)($entry['session'] ?? 0);
        $sessions[$number] ??= ['commands' => [], 'messages' => []];
        if (isset($entry['command'])) {
            $sessions[$number]['commands'][] = (string)$entry['command'];
        }
        if (isset($entry['message'])) {
            $sessions[$number]['messages'][] = (string)$entry['message'];
        }
    }
    foreach ($sessions as $session) {
        if (in_array('RCPT TO:<' . $recipient . '>', $session['commands'], true)) {
            return $session;
        }
    }
    return [];
};

$relaySettings = [
    'mail_transport' => 'smtp',
    'mail_from_email' => 'owner@example.test',
    'mail_smtp_host' => '127.0.0.1',
    'mail_smtp_port' => (string)$relayPort,
    'mail_smtp_encryption' => 'none',
    'mail_smtp_username' => '',
    'mail_smtp_password' => '',
];

/** Save Mail Settings as the owner does: the form as the page gives it, with their current password and $changes. Returns the page after the save. */
$save = static function (string $site, array &$cookies, array $changes): array {
    $page = bts_request($site, '/admin/mail.php', $cookies);
    $form = array_merge(bts_form_fields($page['body'], 'name="mail_action" value="save"'), ['current_password' => BTS_OWNER_PASSWORD], $changes);
    $response = bts_request($site, '/admin/mail.php', $cookies, $form);
    return ['status' => $response['status'], 'page' => bts_request($site, '/admin/mail.php', $cookies)];
};

/** The password exactly as stored, or null when the settings hold none. */
$stored = static function (string $site): ?string {
    $row = bts_row($site, 'settings', 'setting_key = ?', ['mail_smtp_password'], 'setting_key ASC');
    return $row === [] ? null : (string)$row['setting_value'];
};

/** Send a test message from Mail Settings, and check that it reached the relay with no sign-in. */
$sendTest = static function (string $label, string $site, array &$cookies, string $recipient) use ($relayed): void {
    $page = bts_request($site, '/admin/mail.php', $cookies);
    $form = bts_form_fields($page['body'], 'name="mail_action" value="test"');
    $form['test_recipient'] = $recipient;
    $response = bts_request($site, '/admin/mail.php', $cookies, $form);
    $after = bts_request($site, '/admin/mail.php', $cookies);
    $sent = str_contains($after['body'], 'Test email sent. SMTP server accepted the message.');
    bts_check($response['status'] === 302 && $sent, $label . ': Mail Settings says the test message was sent (HTTP ' . $response['status'] . ')'
        . ($sent ? '' : ': ' . (preg_match('/Test email failed[^<]*/', $after['body'], $match) === 1 ? $match[0] : 'no notice')));
    $session = $relayed($recipient);
    $commands = $session['commands'] ?? [];
    $verbs = array_map(static fn(string $command): string => strtoupper((string)strtok($command, ' :')), $commands);
    bts_check($session !== [], $label . ': the relay received mail for ' . $recipient);
    bts_check($session !== [] && !in_array('AUTH', $verbs, true), $label . ': with no sign-in (' . implode(' ', $verbs) . ')');
    bts_check(in_array('MAIL FROM:<owner@example.test>', $commands, true), $label . ': from the sender Mail Settings names');
    $messages = $session['messages'] ?? [];
    bts_check(count($messages) === 1 && str_contains($messages[0], 'This is a Bonumark Stream test email.'), $label . ': the relay accepted the test message');
};

/** What a site's own code reads for the password, and whether Mail Settings asks for one. */
$readsNoPassword = static function (string $label, string $site, array &$cookies): void {
    $read = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/mail.php';
        $settings = bms_mail_settings();
        bts_out(['state' => bms_mail_smtp_password_state(), 'password' => $settings['mail_smtp_password'], 'username' => $settings['mail_smtp_username'],
            'unreadable' => $settings['mail_smtp_password_unreadable'] ?? '']);
        PHP);
    bts_check_same($read, ['state' => 'none', 'password' => '', 'username' => '', 'unreadable' => ''], $label . ': the site\'s password state');
    $page = bts_request($site, '/admin/mail.php', $cookies);
    bts_check($page['status'] === 200 && !str_contains($page['body'], 'Enter the SMTP password again.') && !str_contains($page['body'], 'The saved SMTP password is not encrypted.'),
        $label . ': Mail Settings asks for no password (HTTP ' . $page['status'] . ')');
};

$mailCode = static fn(string $tree): string => (string)hash_file('sha256', $tree . '/_bonumark_stream/app/mail.php');

bts_section('A site this tree installs sends through the relay with no sign-in', static function () use ($save, $stored, $sendTest, $readsNoPassword, $relaySettings): void {
    $site = bts_site_start(['config' => ['site_name' => 'Mail Relay Fixture', 'site_tagline' => 'Mail']]);
    $cookies = bts_login($site);
    $saved = $save($site, $cookies, $relaySettings);
    bts_check($saved['status'] === 302 && str_contains($saved['page']['body'], 'Mail settings saved.'), 'Mail Settings saves the relay (HTTP ' . $saved['status'] . ')');
    bts_check(in_array($stored($site), [null, ''], true), 'No password is stored (' . bts_show($stored($site)) . ')');
    $readsNoPassword('This tree', $site, $cookies);
    $sendTest('This tree', $site, $cookies, 'fresh@example.test');
    bts_site_stop($site);
});

$builds = rtrim((string)getenv('BMS_EDITOR_RECOVERY_BUILDS'), '/');
if ($builds === '') {
    bts_skip('The upgrade from v0.8.7', 'set BMS_EDITOR_RECOVERY_BUILDS to the folder that holds the v0.8.7 tree');
    bts_finish('Mail relay upgrade test');
}
$v087 = $builds . '/v0.8.7';

/**
 * A site v0.8.7 installs, set up for the relay through v0.8.7's own Mail
 * Settings ($cleared: after a username and a password were saved and then
 * cleared), sends a test message, and again after the upgrade to this tree.
 */
$upgradeJourney = static function (string $label, bool $cleared) use ($source, $v087, $save, $stored, $sendTest, $readsNoPassword, $relaySettings, $mailCode): void {
    bts_expect(trim((string)@file_get_contents($v087 . '/VERSION')) === '0.8.7', $label . ': the v0.8.7 tree is at ' . $v087);
    $site = bts_site_start(['source' => $v087, 'config' => ['site_name' => 'Mail Relay Fixture', 'site_tagline' => 'Mail']]);
    $root = bts_site($site)['root'];
    bts_check($mailCode($root) === $mailCode($v087), $label . ': the site runs v0.8.7\'s mail code');
    $cookies = bts_login($site);
    $key = $cleared ? 'cleared' : 'installer';
    if ($cleared) {
        $withPassword = $save($site, $cookies, ['mail_smtp_username' => 'relay-user', 'mail_smtp_password' => 'pw-' . bin2hex(random_bytes(6))] + $relaySettings);
        $sealed = (string)$stored($site);
        bts_check($withPassword['status'] === 302 && str_starts_with($sealed, 'bms-enc:v1:'), $label . ': v0.8.7 stores a saved password encrypted');
        $clear = $save($site, $cookies, ['clear_smtp_password' => '1'] + $relaySettings);
        bts_check($clear['status'] === 302 && str_contains($clear['page']['body'], 'Mail settings saved.'), $label . ': v0.8.7 clears the username and the password (HTTP ' . $clear['status'] . ')');
    } else {
        // v0.8.7's installer stores an empty password with the other mail defaults.
        bts_run($site, 'bms_set_setting(\'mail_smtp_password\', \'\'); bts_out(true);');
        $saved = $save($site, $cookies, $relaySettings);
        bts_check($saved['status'] === 302 && str_contains($saved['page']['body'], 'Mail settings saved.'), $label . ': v0.8.7 saves the relay (HTTP ' . $saved['status'] . ')');
    }
    $before = $stored($site);
    bts_check_same($before, '', $label . ': the password v0.8.7 stored');
    $sendTest($label . ', on v0.8.7', $site, $cookies, $key . '-before@example.test');

    bts_copy_tree($source, $root);
    $run = bts_capture([PHP_BINARY, 'scripts/run-migrations.php', '--run', '--confirm-backup', '--from-version=0.8.7'], null, 600, null, $root);
    bts_expect($run['status'] === 0, $label . ': scripts/run-migrations.php --run upgrades the site (exit ' . $run['status'] . ')'
        . ($run['status'] === 0 ? '' : ': ' . trim(substr($run['stdout'] . ' ' . $run['stderr'], -400))));
    bts_site_restart($site);
    bts_check($mailCode($root) === $mailCode($source), $label . ': the site runs this tree\'s mail code');
    bts_check_same($stored($site), $before, $label . ': after the upgrade, the stored password');
    $cookies = bts_login($site);
    $readsNoPassword($label . ', upgraded', $site, $cookies);
    $sendTest($label . ', upgraded', $site, $cookies, $key . '-after@example.test');
    bts_site_stop($site);
};

bts_section('A site v0.8.7 installs keeps sending after the upgrade: the empty password its installer stores', static function () use ($upgradeJourney): void {
    $upgradeJourney('Installer\'s empty password', false);
});

bts_section('A site v0.8.7 installs keeps sending after the upgrade: a username and password saved, then cleared', static function () use ($upgradeJourney): void {
    $upgradeJourney('Cleared password', true);
});

bts_finish('Mail relay upgrade test');
