<?php
/**
 * The current password for wider access: HTTP regression test (Works 72
 * and 73).
 *
 * The owner types their current password, as for an email change and under
 * the same limits, to:
 *
 * - save Admin → Remote posting settings that turn the Remote API, direct
 *   publishing or remote image uploads on, or publish confirmation off;
 * - make an API token;
 * - save a new transport, host, port, encryption or username in Admin →
 *   Mail, while mail is off as well;
 * - save a new From Email in Admin → Mail: a new address mail is sent
 *   from, a blank one too when the Admin email, which stands in for it,
 *   is another address;
 * - save a new Admin email in Admin → General, a blank one too.
 *
 * A save without the password, with an empty one or with a wrong one
 * changes nothing, makes no token and says why, a request made without the
 * page too. Saving either form unchanged, turning each of them back, the
 * default status, the rate limit, revoking a token, turning mail off, the
 * sender's name, Reply-To and Send test ask for no password. A token made
 * before keeps working. The wrong passwords these screens take count with
 * the account's other current password checks: past five in 15 minutes
 * even the right one is refused for a while, on these screens and in Admin
 * → Account.
 *
 * BMS_WIDER_ACCESS_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_WIDER_ACCESS_TEST_SOURCE') ?: dirname(__DIR__), '/');
const CPW_WRONG = 'Not-The-Owner-Password-9!';
const CPW_REMOTE_KEYS = ['remote_posting_enabled', 'remote_posting_direct_publish_enabled', 'remote_posting_publish_confirmation_required', 'remote_media_upload_enabled', 'remote_posting_default_status', 'remote_posting_rate_limit_per_minute'];
const CPW_MAIL_KEYS = ['mail_transport', 'mail_from_name', 'mail_from_email', 'mail_reply_to', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_username', 'mail_smtp_password'];
const CPW_REMOTE_REFUSED = 'Enter your current password to turn on the Remote API, direct publishing or remote image uploads, or to turn off publish confirmation. Nothing was changed.';
const CPW_TOKEN_REFUSED = 'Enter your current password to create an API token. No token was created.';
const CPW_MAIL_REFUSED = 'Enter your current password to save a new From email, transport, host, port, encryption or username. Nothing was changed.';
const CPW_GENERAL_KEYS = ['site_name', 'site_tagline', 'site_admin_email', 'timezone'];
const CPW_GENERAL_REFUSED = 'Enter your current password to save a new Admin email. Nothing was changed.';
const CPW_LIMITED = 'Too many wrong current passwords. Try again in about ';

/** The stored values of $keys, key => value, or null for one not stored. */
function cpw_settings(string $site, array $keys): array
{
    $values = array_fill_keys($keys, null);
    $statement = bts_pdo()->prepare('SELECT setting_key, setting_value FROM `' . bts_site($site)['prefix'] . 'settings` WHERE setting_key IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')');
    $statement->execute($keys);
    foreach ($statement->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $value) {
        $values[$key] = (string)$value;
    }
    return $values;
}

/** Forget the current password checks the site has counted, so each step starts within the limit. */
function cpw_forget_checks(string $site): void
{
    bts_pdo()->prepare('DELETE FROM `' . bts_site($site)['prefix'] . "throttle_hits` WHERE bucket = 'current_password'")->execute();
}

/** The notices of an Admin page, each as type => message. */
function cpw_notices(string $html): array
{
    preg_match_all('#<div class="flash notice ([a-z]+)" role="[a-z]+">.*?<p>(.*?)</p></div></div>#s', $html, $matches, PREG_SET_ORDER);
    $notices = [];
    foreach ($matches as $match) {
        $notices[] = [$match[1], trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES, 'UTF-8'))];
    }
    return $notices;
}

/** Whether $notices hold an error notice that starts with $message. */
function cpw_refused_with(array $notices, string $message): bool
{
    foreach ($notices as [$type, $text]) {
        if ($type === 'error' && str_starts_with($text, $message)) {
            return true;
        }
    }
    return false;
}

/**
 * Post Remote posting's settings form as the owner sends it: its fields as
 * the page shows them with $changes over them (true ticks a box, false
 * clears it). $password null leaves the current password field out of
 * the request; a string is sent in it. Returns the answer's status and the
 * page that answers or follows it.
 */
function cpw_save_remote(string $site, array &$jar, array $changes, ?string $password): array
{
    $page = bts_request($site, '/admin/remote-posting.php', $jar);
    $form = bts_form_fields($page['body'], 'name="action" value="save_settings"');
    foreach ($changes as $name => $value) {
        if ($value === false) {
            unset($form[$name]);
        } else {
            $form[$name] = $value === true ? '1' : (string)$value;
        }
    }
    unset($form['current_password']);
    if ($password !== null) {
        $form['current_password'] = $password;
    }
    $response = bts_request($site, '/admin/remote-posting.php', $jar, $form);
    $after = $response['status'] === 302 ? bts_request($site, '/admin/remote-posting.php', $jar)['body'] : $response['body'];
    return ['status' => $response['status'], 'notices' => cpw_notices($after), 'body' => $after];
}

/** Post the token form: a token named $name with status:read. $password as for cpw_save_remote(). */
function cpw_create_token(string $site, array &$jar, string $name, ?string $password): array
{
    $page = bts_request($site, '/admin/remote-posting.php', $jar);
    $form = ['csrf_token' => bts_token($page['body']), 'action' => 'create_token', 'token_name' => $name, 'scopes' => ['status:read'], 'expires_date' => ''];
    if ($password !== null) {
        $form['current_password'] = $password;
    }
    $response = bts_request($site, '/admin/remote-posting.php', $jar, $form);
    $plain = preg_match('/<textarea[^>]*id="new_api_token"[^>]*>([^<]+)<\/textarea>/', $response['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    return ['status' => $response['status'], 'notices' => cpw_notices($response['body']), 'plain' => $plain];
}

/** Post Mail's settings form with $changes over its fields. $password as for cpw_save_remote(). */
function cpw_save_mail(string $site, array &$jar, array $changes, ?string $password): array
{
    $page = bts_request($site, '/admin/mail.php', $jar);
    $form = array_merge(bts_form_fields($page['body'], 'name="mail_action" value="save"'), $changes);
    unset($form['current_password']);
    if ($password !== null) {
        $form['current_password'] = $password;
    }
    $response = bts_request($site, '/admin/mail.php', $jar, $form);
    $after = bts_request($site, '/admin/mail.php', $jar)['body'];
    return ['status' => $response['status'], 'notices' => cpw_notices($after), 'body' => $after];
}

/** Post General's form with $changes over its fields. $password as for cpw_save_remote(). */
function cpw_save_general(string $site, array &$jar, array $changes, ?string $password): array
{
    $page = bts_request($site, '/admin/settings.php', $jar);
    $form = array_merge(bts_form_fields($page['body'], 'name="site_admin_email"'), $changes);
    unset($form['current_password']);
    if ($password !== null) {
        $form['current_password'] = $password;
    }
    $response = bts_request($site, '/admin/settings.php', $jar, $form);
    $after = bts_request($site, '/admin/settings.php', $jar)['body'];
    return ['status' => $response['status'], 'notices' => cpw_notices($after), 'body' => $after];
}

/** Post $fields to $path with a form token alone, as a request made without the page sends them. */
function cpw_post_alone(string $site, array &$jar, string $path, array $fields): array
{
    $page = bts_request($site, $path, $jar);
    $response = bts_request($site, $path, $jar, ['csrf_token' => bts_token($page['body'])] + $fields);
    $after = bts_request($site, $path, $jar)['body'];
    return ['status' => $response['status'], 'notices' => cpw_notices($after), 'body' => $after];
}

/** Store $value as a setting, or remove the setting for null, as an earlier save or version left it. */
function cpw_store_setting(string $site, string $key, ?string $value): void
{
    $table = '`' . bts_site($site)['prefix'] . 'settings`';
    if ($value === null) {
        bts_pdo()->prepare('DELETE FROM ' . $table . ' WHERE setting_key = ?')->execute([$key]);
        return;
    }
    bts_pdo()->prepare('INSERT INTO ' . $table . ' (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/** The address an input named $name shows on $html. */
function cpw_field_value(string $html, string $name): ?string
{
    return preg_match('#<input\b[^>]*\bname="' . preg_quote($name, '#') . '"[^>]*\bvalue="([^"]*)"#', $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : null;
}

/** The API tokens a site keeps. */
function cpw_token_count(string $site): int
{
    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'api_tokens`')->fetchColumn();
}

/** The Remote API's status answer for $token: its HTTP status and whether it signed the token in. */
function cpw_api_status(string $site, string $token): array
{
    $guest = [];
    $response = bts_request($site, '/api/v1/status', $guest, null, ['headers' => ['Authorization: Bearer ' . $token]]);
    $json = json_decode($response['body'], true);
    return [$response['status'], is_array($json) && ($json['authenticated'] ?? false) === true];
}

// Send test writes through a Sendmail program config.php names, which
// keeps each message in a file.
$mailDirectory = bts_temp_dir('mail');
$sendmail = $mailDirectory . '/sendmail';
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($mailDirectory) . "/message-\$(date +%s%N).eml\nexit 0\n");
chmod($sendmail, 0700);

$site = bts_site_start(['source' => $source, 'config' => ['mail_sendmail_path' => $sendmail]]);
$owner = bts_login($site);

bts_section('Each form asks for the current password where it widens access', static function () use ($site, &$owner): void {
    $remote = bts_request($site, '/admin/remote-posting.php', $owner)['body'];
    $settings = bts_form_fields($remote, 'name="action" value="save_settings"');
    $token = bts_form_fields($remote, 'name="action" value="create_token"');
    $mailPage = bts_request($site, '/admin/mail.php', $owner)['body'];
    $mail = bts_form_fields($mailPage, 'name="mail_action" value="save"');
    bts_check(array_key_exists('current_password', $settings) && array_key_exists('current_password', $token) && array_key_exists('current_password', $mail),
        'Remote posting\'s settings form, its token form and Mail\'s settings form each have a current password field');
    bts_check(preg_match('#<label for="remote_settings_current_password">Your current password</label><input type="password" id="remote_settings_current_password" name="current_password" autocomplete="current-password">#', $remote) === 1,
        'Remote posting\'s settings form labels its field Your current password, for the browser\'s saved password, and saves without it');
    bts_check(preg_match('#<label for="token_current_password">Your current password</label><input type="password" id="token_current_password" name="current_password" autocomplete="current-password" required>#', $remote) === 1,
        'The token form labels its field Your current password and needs it');
    bts_check(preg_match('#<label for="mail_current_password">Your current password</label>\s*<input type="password" id="mail_current_password" name="current_password" autocomplete="current-password">#', $mailPage) === 1,
        'Mail\'s settings form labels its field Your current password and saves without it');
    bts_check(str_contains($mailPage, 'Needed only to save a new From email, transport, host, port, encryption or username.'),
        'Mail\'s field says it is needed only for a new From email, transport, host, port, encryption or username');
    $generalPage = bts_request($site, '/admin/settings.php', $owner)['body'];
    bts_check(array_key_exists('current_password', bts_form_fields($generalPage, 'name="site_admin_email"'))
        && preg_match('#<label for="general_current_password">Your current password</label>\s*<input type="password" id="general_current_password" name="current_password" autocomplete="current-password" aria-describedby="general-current-password-help">\s*<p class="field-help" id="general-current-password-help">Needed only to save a new Admin email.</p>#', $generalPage) === 1,
        'General\'s form has a field labelled Your current password, for the browser\'s saved password, needed only to save a new Admin email');
});

bts_section('Remote posting asks for the current password to turn the Remote API, direct publishing or remote image uploads on, or publish confirmation off', static function () use ($site, &$owner): void {
    $widenings = [
        'Turning the Remote API on' => ['remote_posting_enabled' => true],
        'Turning direct publishing on' => ['remote_posting_direct_publish_enabled' => true],
        'Turning remote image uploads on' => ['remote_media_upload_enabled' => true],
        'Turning publish confirmation off' => ['remote_posting_publish_confirmation_required' => false],
    ];
    $effective = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        bts_out([bms_api_enabled(), bms_api_direct_publish_enabled(), bms_api_remote_media_upload_enabled(), bms_api_publish_confirmation_required()]);
        PHP);
    bts_check_same($effective, [false, false, false, true], 'The site starts with the Remote API, direct publishing and remote image uploads off, and publish confirmation on');
    foreach ($widenings as $label => $change) {
        foreach (['without the field' => null, 'with an empty password' => '', 'with a wrong password' => CPW_WRONG] as $how => $password) {
            cpw_forget_checks($site);
            $before = cpw_settings($site, CPW_REMOTE_KEYS);
            $saved = cpw_save_remote($site, $owner, $change, $password);
            bts_check($saved['status'] === 200 && cpw_refused_with($saved['notices'], CPW_REMOTE_REFUSED) && cpw_settings($site, CPW_REMOTE_KEYS) === $before,
                $label . ' ' . $how . ' is refused, says why and changes nothing (HTTP ' . $saved['status'] . ', ' . bts_show($saved['notices']) . ')');
        }
        cpw_forget_checks($site);
        $saved = cpw_save_remote($site, $owner, $change, BTS_OWNER_PASSWORD);
        $key = (string)array_key_first($change);
        bts_check($saved['status'] === 302 && cpw_settings($site, [$key])[$key] === ($change[$key] ? '1' : '0') && in_array(['success', 'Remote posting settings saved.'], $saved['notices'], true),
            $label . ' with the current password is saved (HTTP ' . $saved['status'] . ')');
    }
    cpw_forget_checks($site);
    $saved = cpw_save_remote($site, $owner, ['remote_posting_enabled' => false, 'remote_posting_direct_publish_enabled' => false, 'remote_media_upload_enabled' => false, 'remote_posting_publish_confirmation_required' => true], null);
    bts_check($saved['status'] === 302 && cpw_settings($site, CPW_REMOTE_KEYS) === ['remote_posting_enabled' => '0', 'remote_posting_direct_publish_enabled' => '0', 'remote_posting_publish_confirmation_required' => '1',
        'remote_media_upload_enabled' => '0', 'remote_posting_default_status' => 'draft', 'remote_posting_rate_limit_per_minute' => '60'], 'Turning each of them back asks for no password');
    // All four at once.
    $before = cpw_settings($site, CPW_REMOTE_KEYS);
    $saved = cpw_save_remote($site, $owner, ['remote_posting_enabled' => true, 'remote_posting_direct_publish_enabled' => true, 'remote_media_upload_enabled' => true, 'remote_posting_publish_confirmation_required' => false], CPW_WRONG);
    bts_check($saved['status'] === 200 && cpw_refused_with($saved['notices'], CPW_REMOTE_REFUSED) && cpw_settings($site, CPW_REMOTE_KEYS) === $before, 'All four at once with a wrong password are refused, and nothing is changed');
    // The default status and the rate limit ask for none.
    cpw_forget_checks($site);
    cpw_save_remote($site, $owner, ['remote_posting_direct_publish_enabled' => true], BTS_OWNER_PASSWORD);
    $saved = cpw_save_remote($site, $owner, ['remote_posting_default_status' => 'published', 'remote_posting_rate_limit_per_minute' => '120'], null);
    $after = cpw_settings($site, CPW_REMOTE_KEYS);
    bts_check($saved['status'] === 302 && $after['remote_posting_default_status'] === 'published' && $after['remote_posting_rate_limit_per_minute'] === '120',
        'The default status and the rate limit are saved without the password (HTTP ' . $saved['status'] . ')');
    cpw_save_remote($site, $owner, ['remote_posting_direct_publish_enabled' => false, 'remote_posting_rate_limit_per_minute' => '60'], null);
});

bts_section('Making an API token asks for the current password; revoking one does not', static function () use ($site, &$owner): void {
    cpw_forget_checks($site);
    cpw_save_remote($site, $owner, ['remote_posting_enabled' => true], BTS_OWNER_PASSWORD);
    $before = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        bts_out((string)bms_api_create_token('Made before', ['status:read'], null, 1)['plain_token']);
        PHP);
    bts_check_same(cpw_api_status($site, (string)$before), [200, true], 'A token made before answers the Remote API');
    foreach (['without the field' => null, 'with an empty password' => '', 'with a wrong password' => CPW_WRONG] as $how => $password) {
        cpw_forget_checks($site);
        $count = cpw_token_count($site);
        $created = cpw_create_token($site, $owner, 'Refused client', $password);
        bts_check($created['status'] === 200 && cpw_refused_with($created['notices'], CPW_TOKEN_REFUSED) && $created['plain'] === '' && cpw_token_count($site) === $count,
            'Making a token ' . $how . ' is refused, says why and makes none (' . bts_show($created['notices']) . ')');
    }
    cpw_forget_checks($site);
    $created = cpw_create_token($site, $owner, 'Trusted client', BTS_OWNER_PASSWORD);
    $row = bts_row($site, 'api_tokens', 'token_name = ?', ['Trusted client']);
    bts_check($created['status'] === 200 && $created['plain'] !== '' && $row !== [] && in_array(['success', 'API token created. Copy it now because Bonumark Stream only shows it once.'], $created['notices'], true),
        'Making a token with the current password shows it once');
    bts_check_same(cpw_api_status($site, $created['plain']), [200, true], 'The new token answers the Remote API');
    bts_check_same(cpw_api_status($site, (string)$before), [200, true], 'The token made before still answers the Remote API');
    // Revoking asks for no password.
    $page = bts_request($site, '/admin/remote-posting.php?revoke_token=' . (int)$row['id'], $owner);
    $response = bts_request($site, '/admin/remote-posting.php', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'revoke_token', 'token_id' => (string)$row['id']]);
    bts_check($response['status'] === 302 && (string)bts_row($site, 'api_tokens', 'id = ?', [(int)$row['id']])['status'] === 'revoked', 'Revoking a token asks for no password');
    bts_check_same(cpw_api_status($site, $created['plain'])[0], 401, 'The revoked token is refused');
});

bts_section('Mail asks for the current password to save a new transport, host, port, encryption or username', static function () use ($site, &$owner, $mailDirectory): void {
    $refused = static function (string $label, array $changes, ?string $password) use ($site, &$owner): void {
        cpw_forget_checks($site);
        $before = cpw_settings($site, CPW_MAIL_KEYS);
        $saved = cpw_save_mail($site, $owner, $changes, $password);
        bts_check($saved['status'] === 302 && cpw_refused_with($saved['notices'], CPW_MAIL_REFUSED) && cpw_settings($site, CPW_MAIL_KEYS) === $before,
            $label . ' is refused, says why and changes nothing (' . bts_show($saved['notices']) . ')');
    };
    $saves = static function (string $label, array $changes, ?string $password) use ($site, &$owner): void {
        cpw_forget_checks($site);
        $saved = cpw_save_mail($site, $owner, $changes, $password);
        $after = cpw_settings($site, CPW_MAIL_KEYS);
        $stored = true;
        foreach ($changes as $key => $value) {
            $stored = $stored && $after[$key] === (string)$value;
        }
        bts_check($saved['status'] === 302 && $stored && in_array(['success', 'Mail settings saved.'], $saved['notices'], true), $label . ' is saved (' . bts_show($saved['notices']) . ')');
    };
    $sendmail = ['mail_transport' => 'sendmail', 'mail_from_email' => 'sender@example.test'];
    $refused('A new transport without the field', $sendmail, null);
    $refused('A new transport with an empty password', $sendmail, '');
    $refused('A new transport with a wrong password', $sendmail, CPW_WRONG);
    $saves('A new transport with the current password', $sendmail, BTS_OWNER_PASSWORD);
    // Send test asks for none.
    $page = bts_request($site, '/admin/mail.php', $owner);
    $form = array_merge(bts_form_fields($page['body'], 'name="mail_action" value="test"'), ['test_recipient' => 'recipient@example.test']);
    bts_request($site, '/admin/mail.php', $owner, $form);
    $notices = cpw_notices(bts_request($site, '/admin/mail.php', $owner)['body']);
    bts_check(($notices[0][0] ?? '') === 'success' && str_starts_with((string)($notices[0][1] ?? ''), 'Test email sent.') && count(glob($mailDirectory . '/message-*.eml') ?: []) === 1,
        'Send test asks for no password and sends (' . bts_show($notices) . ')');
    $saves('The sender\'s name and Reply-To without the password', ['mail_from_name' => 'Fixture Sender', 'mail_reply_to' => 'reply@example.test'], null);
    $smtp = ['mail_transport' => 'smtp', 'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => '2525', 'mail_smtp_encryption' => 'tls', 'mail_smtp_username' => 'first-user'];
    $refused('An SMTP server without the password', $smtp, null);
    $saves('An SMTP server with the current password', $smtp, BTS_OWNER_PASSWORD);
    foreach (['host' => ['mail_smtp_host' => 'other.example.test'], 'port' => ['mail_smtp_port' => '587'], 'encryption' => ['mail_smtp_encryption' => 'ssl'], 'username' => ['mail_smtp_username' => 'second-user']] as $label => $change) {
        $refused('A new ' . $label . ' alone without the password', $change, null);
        $refused('A new ' . $label . ' alone with a wrong password', $change, CPW_WRONG);
        $saves('A new ' . $label . ' alone with the current password', $change, BTS_OWNER_PASSWORD);
    }
    $saves('Turning mail off without the password', ['mail_transport' => 'disabled'], null);
    $refused('A new host while mail is off, without the password', ['mail_smtp_host' => 'third.example.test'], null);
    $saves('A new host while mail is off, with the current password', ['mail_smtp_host' => 'third.example.test'], BTS_OWNER_PASSWORD);
    $refused('Turning mail back on without the password', ['mail_transport' => 'smtp'], null);
    $saves('Turning mail back on with the current password', ['mail_transport' => 'smtp'], BTS_OWNER_PASSWORD);
});

bts_section('Mail asks for the current password to save a new From email', static function () use ($site, &$owner): void {
    $refused = static function (string $label, array $saved, array $before) use ($site): void {
        bts_check($saved['status'] === 302 && cpw_refused_with($saved['notices'], CPW_MAIL_REFUSED) && cpw_settings($site, CPW_MAIL_KEYS) === $before,
            $label . ' is refused, says why and changes nothing (' . bts_show($saved['notices']) . ')');
    };
    $saves = static function (string $label, array $saved, array $expected) use ($site): void {
        $after = cpw_settings($site, CPW_MAIL_KEYS);
        bts_check($saved['status'] === 302 && array_intersect_key($after, $expected) === $expected && in_array(['success', 'Mail settings saved.'], $saved['notices'], true),
            $label . ' is saved (' . bts_show($saved['notices']) . ', ' . bts_show(array_intersect_key($after, $expected)) . ')');
    };
    $server = static function () use ($site): array {
        $saved = cpw_settings($site, ['mail_transport', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_username']);
        return array_map('strval', $saved);
    };
    cpw_forget_checks($site);
    $start = cpw_settings($site, CPW_MAIL_KEYS);
    bts_check_same([$start['mail_from_email'], cpw_settings($site, ['site_admin_email'])['site_admin_email']], ['sender@example.test', 'owner@example.test'], 'The site sends from its From email, and its Admin email is another address');
    $new = ['mail_from_email' => 'other-sender@example.test'];
    foreach (['without the field' => null, 'with an empty password' => '', 'with a wrong password' => CPW_WRONG] as $how => $password) {
        cpw_forget_checks($site);
        $before = cpw_settings($site, CPW_MAIL_KEYS);
        $refused('A new From email ' . $how, cpw_save_mail($site, $owner, $new, $password), $before);
    }
    cpw_forget_checks($site);
    $before = cpw_settings($site, CPW_MAIL_KEYS);
    $refused('A new From email with a new name and Reply-To, without the password,', cpw_save_mail($site, $owner, $new + ['mail_from_name' => 'Other Sender', 'mail_reply_to' => 'other-reply@example.test'], null), $before);
    // Requests made without the page: the server as saved, the From name
    // and Reply-To left out; and with mail turned off at the same time.
    $refused('A request made without the page with a new From email', cpw_post_alone($site, $owner, '/admin/mail.php', ['mail_action' => 'save'] + $server() + $new), $before);
    $refused('A request made without the page that turns mail off and sets a new From email', cpw_post_alone($site, $owner, '/admin/mail.php', ['mail_action' => 'save'] + array_replace($server(), ['mail_transport' => 'disabled']) + $new), $before);
    cpw_forget_checks($site);
    $saves('A new From email with the current password', cpw_save_mail($site, $owner, $new, BTS_OWNER_PASSWORD), $new);
    $saves('The form as the page shows it, without the password,', cpw_save_mail($site, $owner, [], null), cpw_settings($site, CPW_MAIL_KEYS));

    // A blank From Email: mail is sent from the Admin email, which the page shows in its place.
    cpw_store_setting($site, 'mail_from_email', '');
    $page = bts_request($site, '/admin/mail.php', $owner)['body'];
    bts_check_same(cpw_field_value($page, 'mail_from_email'), 'owner@example.test', 'With From email blank, Mail shows the Admin email, which mail is sent from');
    $saves('With From email blank, the form as the page shows it, without the password,', cpw_save_mail($site, $owner, [], null), ['mail_from_email' => 'owner@example.test']);
    cpw_store_setting($site, 'mail_from_email', '');
    $saves('With From email blank, saving it blank without the password', cpw_save_mail($site, $owner, ['mail_from_email' => ''], null), ['mail_from_email' => '']);
    cpw_forget_checks($site);
    $refused('With From email blank, a From email other than the Admin email without the password', cpw_save_mail($site, $owner, $new, null), cpw_settings($site, CPW_MAIL_KEYS));

    // Clearing From Email makes the Admin email the sender.
    cpw_store_setting($site, 'mail_from_email', 'other-sender@example.test');
    cpw_forget_checks($site);
    $refused('Clearing a From email other than the Admin email without the password', cpw_save_mail($site, $owner, ['mail_from_email' => ''], null), cpw_settings($site, CPW_MAIL_KEYS));
    $saves('Clearing it with the current password', cpw_save_mail($site, $owner, ['mail_from_email' => ''], BTS_OWNER_PASSWORD), ['mail_from_email' => '']);
    cpw_store_setting($site, 'mail_from_email', 'owner@example.test');
    $saves('Clearing a From email that is the Admin email, without the password,', cpw_save_mail($site, $owner, ['mail_from_email' => ''], null), ['mail_from_email' => '']);
    cpw_store_setting($site, 'mail_from_email', (string)$start['mail_from_email']);
});

bts_section('General asks for the current password to save a new Admin email', static function () use ($site, &$owner): void {
    $refused = static function (string $label, array $saved, array $before) use ($site): void {
        bts_check($saved['status'] === 302 && cpw_refused_with($saved['notices'], CPW_GENERAL_REFUSED) && cpw_settings($site, CPW_GENERAL_KEYS) === $before,
            $label . ' is refused, says why and changes nothing (' . bts_show($saved['notices']) . ')');
    };
    $saves = static function (string $label, array $saved, array $expected) use ($site): void {
        $after = cpw_settings($site, CPW_GENERAL_KEYS);
        bts_check($saved['status'] === 302 && array_intersect_key($after, $expected) === $expected && in_array(['success', 'General settings saved. Site identity and timezone updates are active.'], $saved['notices'], true),
            $label . ' is saved (' . bts_show($saved['notices']) . ', ' . bts_show(array_intersect_key($after, $expected)) . ')');
    };
    // With From Email blank, mail is sent from the Admin email.
    cpw_store_setting($site, 'mail_from_email', '');
    cpw_forget_checks($site);
    $saves('The form as the page shows it, without the password,', cpw_save_general($site, $owner, [], null), cpw_settings($site, CPW_GENERAL_KEYS));
    $saves('A new site name, tagline and timezone without the password', cpw_save_general($site, $owner, ['site_name' => 'Renamed Fixture', 'site_tagline' => 'Renamed', 'timezone' => 'Europe/Paris'], null),
        ['site_name' => 'Renamed Fixture', 'site_tagline' => 'Renamed', 'timezone' => 'Europe/Paris']);
    $new = ['site_admin_email' => 'other-admin@example.test'];
    foreach (['without the field' => null, 'with an empty password' => '', 'with a wrong password' => CPW_WRONG] as $how => $password) {
        cpw_forget_checks($site);
        $refused('A new Admin email with a new site name, ' . $how . ',', cpw_save_general($site, $owner, $new + ['site_name' => 'Must Not Save'], $password), cpw_settings($site, CPW_GENERAL_KEYS));
    }
    cpw_forget_checks($site);
    $refused('A request made without the page with a new Admin email', cpw_post_alone($site, $owner, '/admin/settings.php', $new), cpw_settings($site, CPW_GENERAL_KEYS));
    $refused('Clearing the Admin email without the password', cpw_save_general($site, $owner, ['site_admin_email' => ''], null), cpw_settings($site, CPW_GENERAL_KEYS));
    bts_check_same(cpw_field_value(bts_request($site, '/admin/mail.php', $owner)['body'], 'mail_from_email'), 'owner@example.test', 'Mail is still sent from the Admin email the owner saved');
    cpw_forget_checks($site);
    $saves('A new Admin email with the current password', cpw_save_general($site, $owner, $new, BTS_OWNER_PASSWORD), $new);
    bts_check_same(cpw_field_value(bts_request($site, '/admin/mail.php', $owner)['body'], 'mail_from_email'), 'other-admin@example.test', 'With From email blank, mail is then sent from the new Admin email');
    $saves('Clearing it with the current password', cpw_save_general($site, $owner, ['site_admin_email' => ''], BTS_OWNER_PASSWORD), ['site_admin_email' => '']);
    // A site whose settings hold no Admin email shows the one config.php
    // holds, and saving it as shown asks for no password, and stores none.
    cpw_store_setting($site, 'site_admin_email', null);
    bts_check_same(cpw_field_value(bts_request($site, '/admin/settings.php', $owner)['body'], 'site_admin_email'), 'owner@example.test', 'With no Admin email saved, General shows the one config.php holds');
    $saves('Saving it as shown, without the password,', cpw_save_general($site, $owner, [], null), ['site_admin_email' => null]);
    bts_check_same(cpw_field_value(bts_request($site, '/admin/settings.php', $owner)['body'], 'site_admin_email'), 'owner@example.test', 'After that, General shows the same one');
    cpw_save_general($site, $owner, ['site_name' => 'Disposable Test Site', 'site_tagline' => 'Disposable', 'timezone' => 'UTC'], null);
    cpw_store_setting($site, 'mail_from_email', 'sender@example.test');
});

bts_section('The wrong current passwords these screens take count with the account\'s other checks', static function () use ($site, &$owner): void {
    cpw_forget_checks($site);
    cpw_save_remote($site, $owner, ['remote_posting_enabled' => false], null);
    $remoteBefore = cpw_settings($site, CPW_REMOTE_KEYS);
    $mailBefore = cpw_settings($site, CPW_MAIL_KEYS);
    $generalBefore = cpw_settings($site, CPW_GENERAL_KEYS);
    $tokens = cpw_token_count($site);
    // Five wrong: one each on Remote posting, Mail's server, Mail's From
    // email, General's Admin email and the token form.
    cpw_save_remote($site, $owner, ['remote_posting_enabled' => true], CPW_WRONG);
    cpw_save_mail($site, $owner, ['mail_smtp_host' => 'limit.example.test'], CPW_WRONG);
    cpw_save_mail($site, $owner, ['mail_from_email' => 'limit-sender@example.test'], CPW_WRONG);
    cpw_save_general($site, $owner, ['site_admin_email' => 'limit-admin@example.test'], CPW_WRONG);
    cpw_create_token($site, $owner, 'Limit client', CPW_WRONG);
    $created = cpw_create_token($site, $owner, 'Limit client', BTS_OWNER_PASSWORD);
    bts_check(cpw_refused_with($created['notices'], CPW_LIMITED) && $created['plain'] === '' && cpw_token_count($site) === $tokens,
        'After five wrong, the token form refuses the right password for a while (' . bts_show($created['notices']) . ')');
    $saved = cpw_save_remote($site, $owner, ['remote_posting_enabled' => true], BTS_OWNER_PASSWORD);
    bts_check(cpw_refused_with($saved['notices'], CPW_LIMITED) && cpw_settings($site, CPW_REMOTE_KEYS) === $remoteBefore, 'So does Remote posting (' . bts_show($saved['notices']) . ')');
    $saved = cpw_save_mail($site, $owner, ['mail_smtp_host' => 'limit.example.test'], BTS_OWNER_PASSWORD);
    bts_check(cpw_refused_with($saved['notices'], CPW_LIMITED) && cpw_settings($site, CPW_MAIL_KEYS) === $mailBefore, 'So does Mail (' . bts_show($saved['notices']) . ')');
    $saved = cpw_save_mail($site, $owner, ['mail_from_email' => 'limit-sender@example.test'], BTS_OWNER_PASSWORD);
    bts_check(cpw_refused_with($saved['notices'], CPW_LIMITED) && cpw_settings($site, CPW_MAIL_KEYS) === $mailBefore, 'So does Mail for a new From email (' . bts_show($saved['notices']) . ')');
    $saved = cpw_save_general($site, $owner, ['site_admin_email' => 'limit-admin@example.test'], BTS_OWNER_PASSWORD);
    bts_check(cpw_refused_with($saved['notices'], CPW_LIMITED) && cpw_settings($site, CPW_GENERAL_KEYS) === $generalBefore, 'So does General for a new Admin email (' . bts_show($saved['notices']) . ')');
    // Admin → Account's password change counts the same checks.
    $page = bts_request($site, '/admin/user.php', $owner);
    bts_request($site, '/admin/user.php', $owner, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD,
        'new_password' => 'A-New-Owner-Password-73!', 'confirm_password' => 'Does-Not-Match-73!']);
    $notices = cpw_notices(bts_request($site, '/admin/user.php', $owner)['body']);
    bts_check(cpw_refused_with($notices, CPW_LIMITED), 'So does Admin → Account\'s password change (' . bts_show($notices) . ')');
    cpw_forget_checks($site);
    $saved = cpw_save_remote($site, $owner, ['remote_posting_enabled' => true], BTS_OWNER_PASSWORD);
    bts_check($saved['status'] === 302 && cpw_settings($site, ['remote_posting_enabled'])['remote_posting_enabled'] === '1', 'Once the checks are past, the right password is taken again');
});

bts_finish('Current password for wider access runtime test');
