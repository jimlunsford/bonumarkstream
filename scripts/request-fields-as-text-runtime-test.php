<?php
/**
 * Request fields read as text: HTTP regression test (Works 75 and 78).
 *
 * The sign-in, account, registration, password reset and Admin account
 * pages read each form and address field only as text. A field sent as a
 * list, as with name[]=value, reads as an empty field: the page answers
 * as it does for any other value it can't use, PHP prints nothing, and
 * the site's own headers and redirects stay.
 *
 * Under PHP-FPM behind Nginx with the shipped server block, with
 * display_errors locked on and output_buffering 0, each field of those
 * pages is sent as a list in turn, the others as the page's form gives
 * them: the answer holds no PHP message, PHP's error log gets none, the
 * answer isn't an error 500, and the site's Content-Security-Policy is
 * sent. A password sent as a list on either sign-in form gives the usual
 * sign-in failure.
 *
 * The fields of the public pages, the share target, the analytics
 * collector, the likes and their cookie, the web cron key, Following and
 * Admin → Analytics answer the same way (Work 78): with no PHP message,
 * and as without the field.
 *
 * BMS_REQUEST_FIELDS_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit.
 * BMS_REQUEST_FIELDS_TEST_REQUIRE=1 fails the test when PHP-FPM or Nginx
 * is missing, instead of skipping it. Requires BMS_DB_HOST, BMS_DB_NAME,
 * BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only random bms_t*
 * tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_REQUEST_FIELDS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
const RFT_ADMIN_FAILURE = 'That username and password did not work, or too many failed attempts were made.';
const RFT_PHP_MESSAGE = '/Array to string conversion|<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|^(PHP )?(Warning|Notice|Deprecated|Fatal error):|Uncaught|TypeError|Stack trace/m';

/** A program on PATH or in the usual system folders, or ''. */
function rft_binary(array $names): string
{
    $folders = array_unique(array_merge(array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH'))), ['/usr/sbin', '/usr/local/sbin', '/sbin', '/usr/bin', '/usr/local/bin']));
    foreach ($names as $name) {
        foreach ($folders as $folder) {
            $path = rtrim($folder, '/') . '/' . $name;
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
    }
    return '';
}

/** A PHP-FPM that loads pdo_mysql, this PHP's version first, or ''. */
function rft_php_fpm(): string
{
    foreach (array_unique(['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm', 'php-fpm8.5', 'php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1']) as $name) {
        $binary = rft_binary([$name]);
        if ($binary !== '' && str_contains((string)shell_exec(escapeshellarg($binary) . ' -m 2>/dev/null'), 'pdo_mysql')) {
            return $binary;
        }
    }
    return '';
}

/** fastcgi_params from the system's Nginx, or the parameters PHP needs. */
function rft_fastcgi_params(string $directory): void
{
    if (is_file('/etc/nginx/fastcgi_params')) {
        copy('/etc/nginx/fastcgi_params', $directory . '/fastcgi_params');
        return;
    }
    $params = '';
    foreach (['QUERY_STRING' => '$query_string', 'REQUEST_METHOD' => '$request_method', 'CONTENT_TYPE' => '$content_type', 'CONTENT_LENGTH' => '$content_length', 'SCRIPT_NAME' => '$fastcgi_script_name', 'REQUEST_URI' => '$request_uri', 'DOCUMENT_URI' => '$document_uri', 'DOCUMENT_ROOT' => '$document_root', 'SERVER_PROTOCOL' => '$server_protocol', 'REQUEST_SCHEME' => '$scheme', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_SOFTWARE' => 'nginx', 'REMOTE_ADDR' => '$remote_addr', 'REMOTE_PORT' => '$remote_port', 'SERVER_ADDR' => '$server_addr', 'SERVER_PORT' => '$server_port', 'SERVER_NAME' => '$server_name', 'REDIRECT_STATUS' => '200'] as $key => $value) {
        $params .= "fastcgi_param {$key} {$value};\n";
    }
    file_put_contents($directory . '/fastcgi_params', $params);
}

/** A fresh browser signed in as $username: the owner on the Admin form, a commenter on the account page. */
function rft_browser(string $site, string $who): array
{
    $prefix = bts_site($site)['prefix'];
    bts_pdo()->exec('DELETE FROM `' . $prefix . 'throttle_hits`');
    if ($who === 'visitor') {
        return [];
    }
    return bts_login($site, $who, BTS_OWNER_PASSWORD, $who === 'owner' ? [] : ['path' => '/account.php']);
}

/** The newest message the local sendmail kept, or ''. */
function rft_last_mail(string $mailbox): string
{
    $files = glob($mailbox . '/*.eml') ?: [];
    sort($files);
    return $files === [] ? '' : (string)file_get_contents((string)end($files));
}

/**
 * Check one answer: no PHP message on the page or in PHP's error log since
 * $logBytes, no error 500, and the site's Content-Security-Policy sent.
 * $expect, when given, is text the page shows.
 */
function rft_check_answer(array $answer, string $log, int $logBytes, string $expect = ''): void
{
    clearstatcache();
    $logged = is_file($log) ? (string)file_get_contents($log, false, null, $logBytes) : '';
    $shown = preg_match(RFT_PHP_MESSAGE, $answer['body'], $match) === 1;
    bts_check(!$shown, 'The page shows no PHP message' . ($shown ? ' (' . $match[0] . ')' : ''));
    $loggedMessage = preg_match('/PHP (Warning|Notice|Deprecated|Fatal error)[^\n]*/', $logged, $line) === 1;
    bts_check(!$loggedMessage, 'PHP logged no message' . ($loggedMessage ? ' (' . substr($line[0], 0, 160) . ')' : ''));
    bts_check($answer['status'] >= 200 && $answer['status'] < 500, 'The answer is not an error (HTTP ' . $answer['status'] . ')');
    bts_check(str_contains(bts_header($answer, 'Content-Security-Policy'), "script-src 'self'"), 'The site\'s Content-Security-Policy is sent');
    if ($answer['status'] === 302) {
        bts_check($answer['location'] !== '', 'The redirect names where to go');
    }
    if ($expect !== '') {
        bts_check(str_contains($answer['body'], $expect), 'The page says: ' . $expect);
    }
}

/**
 * One answer to a request with a field sent as a list, beside the answer to
 * the same request without that field: no PHP message, the same status, and,
 * with $same, the same text of the page.
 */
function rft_as_without(string $label, array $listed, array $without, string $log, int $logBytes, ?callable $same = null): void
{
    clearstatcache();
    $logged = is_file($log) ? (string)file_get_contents($log, false, null, $logBytes) : '';
    $shown = preg_match(RFT_PHP_MESSAGE, $listed['body'], $match) === 1;
    bts_check(!$shown, $label . ': no PHP message on the answer' . ($shown ? ' (' . $match[0] . ')' : ''));
    $loggedMessage = preg_match('/PHP (Warning|Notice|Deprecated|Fatal error)[^\n]*/', $logged, $line) === 1;
    bts_check(!$loggedMessage, $label . ': PHP logged no message' . ($loggedMessage ? ' (' . substr($line[0], 0, 160) . ')' : ''));
    bts_check($listed['status'] === $without['status'], $label . ': the answer has the status it has without the field (HTTP ' . $listed['status'] . ', without it ' . $without['status'] . ')');
    if ($same !== null) {
        bts_check((bool)$same($listed, $without), $label . ': the page answers as it does without the field');
    }
}

/** A page's text without what differs between two requests for it: tokens and times. */
function rft_page_text(string $body): string
{
    $body = (string)preg_replace('/(name="(?:csrf_token|composer_request_key)"\s+value=")[^"]*/', '$1', $body);
    // The name of a post without one holds the second it was made in.
    $body = (string)preg_replace('/untitled-\d{8}-\d{6}/', 'untitled-', $body);
    return (string)preg_replace('#<lastBuildDate>[^<]*</lastBuildDate>#', '', $body);
}

bts_section('Under PHP-FPM behind Nginx, with display_errors locked on and output_buffering 0, request fields sent as lists read as empty fields', static function () use ($source, $isRoot): void {
    $fpm = rft_php_fpm();
    $nginx = rft_binary(['nginx']);
    if ($fpm === '' || $nginx === '') {
        $missing = $fpm === '' ? 'PHP-FPM with pdo_mysql' : 'Nginx';
        if (getenv('BMS_REQUEST_FIELDS_TEST_REQUIRE') === '1') {
            bts_check(false, $missing . ' is installed');
        } else {
            bts_skip('Request fields under PHP-FPM', $missing . ' is not installed');
        }
        return;
    }
    fwrite(STDOUT, 'PHP-FPM is ' . $fpm . ', ' . trim((string)strtok((string)shell_exec(escapeshellarg($fpm) . ' -v 2>/dev/null'), "\n")) . ".\n");
    $directory = bts_temp_dir('request-fields-servers');
    chmod($directory, 0755);

    // The local sendmail keeps each message it is given in the mailbox.
    $mailbox = $directory . '/mailbox';
    mkdir($mailbox, 0777, true);
    $sendmail = $directory . '/sendmail';
    file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($mailbox) . "/\$(date +%s%N).eml\n");
    chmod($sendmail, 0755);

    $address = bts_free_address();
    $site = bts_site_start(['source' => $source, 'address' => $address, 'serve' => false, 'accounts' => ['reader' => 'commenter'], 'config' => [
        'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test',
        'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
    ]]);
    $socket = $directory . '/pool.sock';
    $sessions = bts_site($site)['root'] . '/sessions';
    $log = $directory . '/pool-php-error.log';
    file_put_contents($directory . '/php-fpm.conf', "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n"
        . "\n[pool]\n" . ($isRoot ? "user = root\ngroup = root\n" : '')
        . "listen = {$socket}\nlisten.mode = 0666\npm = ondemand\npm.max_children = 4\npm.process_idle_timeout = 30s\ncatch_workers_output = yes\nclear_env = no\n"
        . "php_admin_value[session.save_path] = {$sessions}\nphp_admin_value[error_log] = {$log}\nphp_admin_flag[log_errors] = on\nphp_admin_value[error_reporting] = -1\n"
        . "php_admin_flag[display_errors] = on\nphp_admin_value[output_buffering] = 0\n");
    $example = (string)file_get_contents($source . '/docs/server/bonumark-stream-nginx.conf');
    if (preg_match('/^server \{.*^\}/ms', $example, $block) !== 1) {
        throw new RuntimeException('The shipped Nginx example has no server block.');
    }
    $server = str_replace(['listen 80;', 'server_name example.com;', 'root /var/www/example.com;', 'fastcgi_pass unix:/run/php/php8.3-fpm.sock;'],
        ['listen ' . $address . ';', 'server_name 127.0.0.1;', 'root ' . bts_site($site)['docroot'] . ';', 'fastcgi_pass unix:' . $socket . ';'], $block[0]);
    rft_fastcgi_params($directory);
    $temp = '';
    foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $kind) {
        @mkdir($directory . '/nginx-' . $kind, 0777, true);
        $temp .= "{$kind}_temp_path {$directory}/nginx-{$kind};\n";
    }
    $types = is_file('/etc/nginx/mime.types') ? "include /etc/nginx/mime.types;\n" : "types { text/html html; text/css css; text/javascript js; }\n";
    file_put_contents($directory . '/nginx.conf', ($isRoot ? "user root;\n" : '') . "worker_processes 1;\ndaemon off;\npid {$directory}/nginx.pid;\nerror_log {$directory}/nginx-error.log warn;\n"
        . "events { worker_connections 256; }\nhttp {\n{$types}default_type application/octet-stream;\naccess_log {$directory}/nginx-access.log;\n{$temp}{$server}\n}\n");
    $processes = [];
    try {
        $processes[] = bts_start(array_merge([$fpm, '-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory, null, $directory . '/php-fpm.conf');
        $processes[] = bts_start([$nginx, '-e', $directory . '/nginx-startup.log', '-c', $directory . '/nginx.conf', '-p', $directory], $directory . '/nginx.out', $directory, null, $directory . '/nginx.conf');
        for ($attempt = 0; $attempt < 100 && !file_exists($socket); $attempt++) {
            usleep(100000);
        }
        bts_expect(bts_wait_for_address($address, 10.0), 'Nginx serves the site');
        $prefix = bts_site($site)['prefix'];
        $readerId = (int)bts_row($site, 'users', 'username = ?', ['reader'])['id'];
        bts_pdo()->exec('UPDATE `' . $prefix . 'users` SET email_verified_at = UTC_TIMESTAMP() WHERE email_verified_at IS NULL');

        // A reset link for the reader, from the forgot-password form, for
        // the reset form's fields.
        $visitor = [];
        $forgot = bts_request($site, '/account.php?action=forgot', $visitor);
        bts_request($site, '/account.php?action=forgot', $visitor, array_merge(bts_form_fields($forgot['body'], 'value="forgot_password"'), ['username_or_email' => 'reader']));
        // Under PHP-FPM the mail goes out after the answer.
        for ($waited = 0; $waited < 200 && !str_contains(rft_last_mail($mailbox), 'action=reset'); $waited++) {
            usleep(50000);
        }
        bts_expect(preg_match('#account\.php\?action=reset&(?:amp;)?token=([A-Za-z0-9%]+)#', rft_last_mail($mailbox), $link) === 1, 'The forgot-password form mailed a reset link');
        $resetPath = '/account.php?action=reset&token=' . $link[1];

        // [who, the page that shows the form, the form's marker or '' for a
        // GET, the page it posts to, the field sent as a list, the fields to
        // set first, text the page shows].
        $cases = [
            ['visitor', '/account.php?return_to[]=x', '', '', 'return_to', [], ''],
            ['visitor', '/account.php?action[]=confirm_email', '', '', 'action', [], ''],
            ['visitor', '/account.php?action=confirm_email&token[]=x', '', '', 'token', [], ''],
            ['visitor', '/account.php?action=verify&token[]=x', '', '', 'token', [], ''],
            ['visitor', '/account.php?section[]=profile', '', '', 'section', [], ''],
            ['visitor', '/account.php?action=reset&token[]=x', '', '', 'token', [], 'Password reset link is invalid or expired.'],
            ['visitor', '/admin/login.php?return_to[]=x', '', '', 'return_to', [], ''],
        ];
        // Before the sign-ins: signing in with Sign out every other device
        // stops the reset link.
        foreach (['token', 'new_password', 'confirm_password'] as $field) {
            $cases[] = ['visitor', $resetPath, 'value="reset_password"', $resetPath, $field, ['new_password' => 'Reset-Pass-75!', 'confirm_password' => 'Reset-Pass-75!'], ''];
        }
        $signIn = ['username' => 'reader', 'password' => BTS_OWNER_PASSWORD, 'return_to' => '/account.php'];
        foreach (['csrf_token', 'action', 'username', 'password', 'return_to', 'remember_me', 'sign_out_others'] as $field) {
            $cases[] = ['visitor', '/account.php', 'value="login"', '/account.php', $field, $signIn, in_array($field, ['username', 'password'], true) ? 'Login failed. Check the username and password.' : ''];
        }
        foreach (['username', 'display_name', 'email', 'password', 'confirm_password', 'company_url', 'invite_code'] as $index => $field) {
            $cases[] = ['visitor', '/account.php', 'value="register"', '/account.php', $field, ['username' => 'fields' . $index, 'display_name' => 'Fields ' . $index, 'email' => 'fields' . $index . '@example.test', 'password' => 'Fields-Pass-75-' . $index, 'confirm_password' => 'Fields-Pass-75-' . $index], ''];
        }
        $cases[] = ['visitor', '/account.php', 'value="resend_verification"', '/account.php', 'username_or_email', [], ''];
        $cases[] = ['visitor', '/account.php?action=forgot', 'value="forgot_password"', '/account.php?action=forgot', 'username_or_email', [], ''];
        foreach (['csrf_token', 'return_to', 'username', 'password', 'remember_me', 'sign_out_others'] as $field) {
            $cases[] = ['visitor', '/admin/login.php', 'name="password"', '/admin/login.php', $field, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD, 'return_to' => '/admin/'], $field === 'password' || $field === 'username' ? RFT_ADMIN_FAILURE : ''];
        }
        foreach (['action', 'username', 'email', 'current_password'] as $field) {
            $cases[] = ['reader', '/account.php', 'value="account_details"', '/account.php', $field, ['current_password' => BTS_OWNER_PASSWORD], ''];
        }
        foreach (['display_name', 'bio', 'website', 'profile_visibility', 'headline', 'location', 'about_markdown', 'now_text', 'interests'] as $field) {
            $cases[] = ['reader', '/account.php?section=profile', 'value="profile"', '/account.php?section=profile', $field, [], ''];
        }
        foreach (['current_password', 'new_password', 'confirm_password'] as $field) {
            $cases[] = ['reader', '/account.php', 'value="password"', '/account.php', $field, ['current_password' => BTS_OWNER_PASSWORD, 'new_password' => 'Changed-Pass-75!', 'confirm_password' => 'Changed-Pass-75!'], ''];
        }
        $cases[] = ['reader', '/account.php', 'value="logout"', '/account.php', 'sign_out_code', [], ''];
        foreach (['action', 'username', 'email', 'current_password'] as $field) {
            $cases[] = ['owner', '/admin/user.php', 'value="account_details"', '/admin/user.php', $field, ['current_password' => BTS_OWNER_PASSWORD], ''];
        }
        foreach (['current_password', 'new_password', 'confirm_password'] as $field) {
            $cases[] = ['owner', '/admin/user.php', 'value="password"', '/admin/user.php', $field, ['current_password' => BTS_OWNER_PASSWORD, 'new_password' => 'Changed-Pass-75!', 'confirm_password' => 'Changed-Pass-75!'], ''];
        }
        $editor = '/admin/user-edit.php?id=' . $readerId;
        $cases[] = ['owner', '/admin/user-edit.php?id[]=x', '', '', 'id', [], ''];
        foreach (['user_id', 'action', 'username', 'display_name', 'email', 'status', 'profile_visibility', 'current_password'] as $field) {
            $cases[] = ['owner', $editor, 'value="update_account"', $editor, $field, ['current_password' => BTS_OWNER_PASSWORD], ''];
        }
        foreach (['new_password', 'confirm_password', 'reset_current_password'] as $field) {
            $cases[] = ['owner', $editor, 'value="reset_password"', $editor, $field, ['new_password' => 'Reset-Pass-75!', 'confirm_password' => 'Reset-Pass-75!', 'reset_current_password' => BTS_OWNER_PASSWORD], ''];
        }
        foreach (['reassign_to', 'confirm_username'] as $field) {
            $cases[] = ['owner', $editor, 'value="delete_user"', $editor, $field, [], ''];
        }
        foreach (['new_commenter_username', 'new_commenter_display_name', 'new_commenter_email', 'new_commenter_password'] as $index => $field) {
            $cases[] = ['owner', '/admin/user-new.php', 'name="new_commenter_username"', '/admin/user-new.php', $field, ['new_commenter_username' => 'made' . $index, 'new_commenter_display_name' => 'Made ' . $index, 'new_commenter_email' => 'made' . $index . '@example.test', 'new_commenter_password' => 'Made-Pass-75-' . $index], ''];
        }
        $cases[] = ['owner', '/admin/users.php?status[]=x', '', '', 'status', [], ''];
        foreach (['action', 'user_id', 'status', 'return_status'] as $field) {
            $cases[] = ['owner', '/admin/users.php', 'value="set_status"', '/admin/users.php', $field, [], ''];
        }
        foreach (['max_uses', 'label', 'expires_at'] as $field) {
            $cases[] = ['owner', '/admin/registration.php', 'value="create_invite"', '/admin/registration.php', $field, [], ''];
        }
        bts_pdo()->prepare('INSERT INTO `' . $prefix . "registration_invites` (code_hash, code_hint, label, max_uses, used_count, expires_at, status, created_by, created_at, updated_at) VALUES (?, 'abcd', 'Fields', 1, 0, NULL, 'active', 1, NOW(), NOW())")
            ->execute([hash('sha256', 'fields-invite')]);
        $inviteId = (int)bts_pdo()->lastInsertId();
        $cases[] = ['owner', '/admin/registration.php?revoke_invite=' . $inviteId, 'value="revoke_invite"', '/admin/registration.php', 'invite_id', [], ''];
        $cases[] = ['owner', '/admin/registration.php?revoke_invite[]=x', '', '', 'revoke_invite', [], ''];
        foreach (['action', 'registration_mode'] as $field) {
            $cases[] = ['owner', '/admin/registration.php', 'value="save_settings"', '/admin/registration.php', $field, [], ''];
        }
        $cases[] = ['owner', '/admin/', 'logout.php', '/admin/logout.php', 'sign_out_code', [], ''];
        $cases[] = ['owner', '/admin/mail.php', 'name="mail_action" value="test"', '/admin/mail.php', 'test_recipient', [], ''];
        foreach (['mail_action', 'mail_transport', 'mail_from_name', 'mail_from_email', 'mail_reply_to', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_username', 'mail_smtp_password', 'current_password'] as $field) {
            $cases[] = ['owner', '/admin/mail.php', 'name="mail_action" value="save"', '/admin/mail.php', $field, ['current_password' => BTS_OWNER_PASSWORD], ''];
        }

        foreach ($cases as [$who, $page, $marker, $target, $field, $set, $expect]) {
            $label = ($marker === '' ? 'GET ' . $page : 'POST ' . $target . ' (' . $marker . ')') . ', ' . $field . ' as a list, ' . ($who === 'visitor' ? 'by a visitor' : ($who === 'owner' ? 'by the owner' : 'by a commenter'));
            fwrite(STDOUT, "\n== " . $label . "\n");
            try {
                $browser = rft_browser($site, $who);
                clearstatcache();
                $logBytes = is_file($log) ? (int)filesize($log) : 0;
                if ($marker === '') {
                    $answer = bts_request($site, $page, $browser);
                } else {
                    $fields = bts_form_fields(bts_request($site, $page, $browser)['body'], $marker);
                    bts_expect($fields !== [], 'The page shows the form');
                    clearstatcache();
                    $logBytes = is_file($log) ? (int)filesize($log) : 0;
                    $fields = array_merge($fields, $set);
                    $fields[$field] = ['x'];
                    $answer = bts_request($site, $target, $browser, $fields);
                }
                rft_check_answer($answer, $log, $logBytes, $expect);
            } catch (Throwable $e) {
                // The next case still runs.
                bts_check(false, 'The steps ran without error (' . bts_describe($e) . ')');
            }
        }

        fwrite(STDOUT, "\n== Public pages' fields\n");
        $settings = bts_pdo()->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach (['comments_enabled' => '1', 'pwa_enabled' => '1', 'pwa_share_target_enabled' => '1', 'analytics_enabled' => '1', 'scheduled_tasks_web_cron_enabled' => '1', 'scheduled_tasks_web_cron_key_hash' => 'hmac-sha256:' . str_repeat('0', 64)] as $key => $value) {
            $settings->execute([$key, $value]);
        }
        $insert = bts_pdo()->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (1, ?, ?, 'published', ?, '', ?, '{}', ?, ?, ?, '2026-03-01', 'x', '2026-03-01 09:00:00', '2026-03-01 09:00:00', '2026-03-01 09:00:00')");
        $insert->execute(['Fields note', 'fields-note', 'stream', 'A note with fields.', 'Stream', 'stream', 'content/published/fields-note.md']);
        $insert->execute(['Fields page', 'fields-page', 'page', 'A page with fields.', 'Page', 'page', 'content/pages/published/fields-page.md']);
        $samePage = static fn(array $listed, array $without): bool => rft_page_text($listed['body']) === rft_page_text($without['body']);
        $fresh = static function () use ($prefix): void {
            bts_pdo()->exec('DELETE FROM `' . $prefix . 'throttle_hits`');
        };
        $logAt = static function () use ($log): int {
            clearstatcache();
            return is_file($log) ? (int)filesize($log) : 0;
        };
        // [the request with the field as a list, the same without it].
        foreach ([
            ['__bonumark_route on Home', '/?__bonumark_route[]=x', '/'],
            ['__bonumark_route on index.php', '/index.php?__bonumark_route[]=x', '/index.php'],
            ['the Stream\'s slug', '/index.php?__bonumark_route=stream&slug[]=x', '/index.php?__bonumark_route=stream'],
            ['a Page\'s slug', '/index.php?__bonumark_route=page&slug[]=x', '/index.php?__bonumark_route=page'],
            ['the comments\' slug', '/comments.php?slug[]=x', '/comments.php'],
            ['search\'s q', '/search.php?q[]=x', '/search.php'],
            ['search\'s s', '/search.php?s[]=x', '/search.php'],
            ['the feed\'s feed_type', '/index.php?__bonumark_route=feed&feed_type[]=x', '/index.php?__bonumark_route=feed'],
        ] as [$label, $listed, $without]) {
            $fresh();
            $visitor = [];
            $logBytes = $logAt();
            $answer = bts_request($site, $listed, $visitor);
            rft_as_without($label, $answer, bts_request($site, $without, $visitor), $log, $logBytes, $samePage);
            bts_check(str_contains(bts_header($answer, 'Content-Security-Policy'), "script-src 'self'") || str_starts_with(bts_header($answer, 'Content-Type'), 'application/rss+xml'), $label . ': the site\'s Content-Security-Policy is sent');
        }

        // A comment, by a commenter.
        // The cases above changed the commenter's password.
        bts_pdo()->prepare('UPDATE `' . $prefix . 'users` SET password_hash = ? WHERE username = ?')->execute([password_hash(BTS_OWNER_PASSWORD, PASSWORD_DEFAULT), 'reader']);
        $browser = rft_browser($site, 'reader');
        $form = bts_form_fields(bts_request($site, '/comments.php?slug=fields-note', $browser)['body'], 'name="body"');
        foreach (['body', 'slug'] as $field) {
            $fresh();
            $logBytes = $logAt();
            $listed = bts_request($site, '/comments.php?slug=fields-note', $browser, array_merge($form, ['body' => 'A comment.', $field => ['x']]));
            // A list is an empty field: the address's slug doesn't stand in for it.
            $empty = array_merge($form, ['body' => 'A comment.', $field => '']);
            $fresh();
            rft_as_without('a comment\'s ' . $field, $listed, bts_request($site, '/comments.php?slug=fields-note', $browser, $empty), $log, $logBytes);
        }
        bts_check((int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'comments` WHERE body = \'Array\'')->fetchColumn() === 0, 'No comment holds the word Array');

        // A share from a phone, signed out and signed in.
        foreach (['visitor', 'owner'] as $who) {
            foreach (['title', 'text', 'url'] as $field) {
                $browser = rft_browser($site, $who);
                $share = ['title' => 'A title', 'text' => 'Some text', 'url' => 'https://example.test/a'];
                $share[$field] = ['x'];
                $without = $share;
                unset($without[$field]);
                $logBytes = $logAt();
                $listed = bts_request($site, '/admin/share-target.php', $browser, $share);
                rft_as_without('a share\'s ' . $field . ', by ' . ($who === 'visitor' ? 'a visitor' : 'the owner'), $listed, bts_request($site, '/admin/share-target.php', $browser, $without), $log, $logBytes);
                bts_check(str_contains(bts_header($listed, 'Content-Security-Policy'), "script-src 'self'"), 'a share\'s ' . $field . ': the site\'s Content-Security-Policy is sent');
            }
        }
        bts_check((int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'pending_shares` WHERE title = \'Array\' OR body_text = \'Array\' OR url = \'Array\'')->fetchColumn() === 0, 'No share holds the word Array');

        // The analytics collector's payload.
        $collect = static function (array $payload) use ($site, $logAt): array {
            $none = [];
            $logBytes = $logAt();
            return [bts_request($site, '/analytics.php', $none, null, ['body' => (string)json_encode($payload), 'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0 Safari/537.36', 'headers' => ['Content-Type: application/json']]), $logBytes];
        };
        foreach (['path', 'referrer', 'utm_source', 'utm_medium', 'utm_campaign'] as $field) {
            $fresh();
            bts_pdo()->exec('DELETE FROM `' . $prefix . 'analytics_daily`');
            $payload = ['path' => '/stream/fields-note/', 'referrer' => 'https://elsewhere.example/', 'utm_source' => 'a', 'utm_medium' => 'b', 'utm_campaign' => 'c'];
            $payload[$field] = ['x'];
            [$answer, $logBytes] = $collect($payload);
            $rows = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'analytics_daily`')->fetchColumn();
            $stored = bts_pdo()->query('SELECT * FROM `' . $prefix . 'analytics_daily`')->fetch(PDO::FETCH_ASSOC) ?: [];
            unset($payload[$field]);
            bts_pdo()->exec('DELETE FROM `' . $prefix . 'analytics_daily`');
            $fresh();
            [$without] = $collect($payload);
            $plain = bts_pdo()->query('SELECT * FROM `' . $prefix . 'analytics_daily`')->fetch(PDO::FETCH_ASSOC) ?: [];
            unset($stored['id'], $stored['updated_at'], $plain['id'], $plain['updated_at']);
            rft_as_without('the collector\'s ' . $field, $answer, $without, $log, $logBytes);
            bts_check($rows === ($field === 'path' ? 0 : 1) && $stored === $plain, 'the collector\'s ' . $field . ': the view is counted as it is without the field');
        }

        // Likes and their cookie.
        $jar = [];
        foreach ([['stream-like.php\'s slugs', '/stream-like.php?slugs[]=x', '/stream-like.php'], ['stream-like.php\'s slug', '/stream-like.php?slug[]=x', '/stream-like.php']] as [$label, $listed, $without]) {
            $logBytes = $logAt();
            $answer = bts_request($site, $listed, $jar);
            // The answer names an empty slug by the second it was asked in, so
            // the two are asked in different seconds.
            time_sleep_until((float)time() + 1.0);
            rft_as_without($label, $answer, bts_request($site, $without, $jar), $log, $logBytes, $samePage);
        }
        $same = ['Origin: ' . bts_site($site)['origin']];
        $logBytes = $logAt();
        rft_as_without('a like\'s slug', bts_request($site, '/stream-like.php', $jar, ['slug' => ['x']], ['headers' => $same]), bts_request($site, '/stream-like.php', $jar, ['other' => 'x'], ['headers' => $same]), $log, $logBytes, $samePage);
        foreach (['slugs=fields-note' => null, '' => ['slug' => 'fields-note']] as $query => $post) {
            $fresh();
            $listed = ['bms_stream_like_key[]' => 'x'];
            $without = [];
            $logBytes = $logAt();
            $options = $post === null ? [] : ['headers' => $same];
            rft_as_without('the like cookie, ' . ($post === null ? 'asking' : 'liking'), bts_request($site, '/stream-like.php' . ($query === '' ? '' : '?' . $query), $listed, $post, $options),
                bts_request($site, '/stream-like.php' . ($query === '' ? '' : '?' . $query), $without, $post, $options), $log, $logBytes);
        }

        // The web cron key.
        foreach (['GET' => null, 'POST' => ['key' => ['x']]] as $method => $post) {
            $fresh();
            $none = [];
            $logBytes = $logAt();
            $listed = bts_request($site, '/index.php?__bonumark_route=web_cron' . ($post === null ? '&key[]=x' : ''), $none, $post);
            rft_as_without('the web cron key, by ' . $method, $listed, bts_request($site, '/index.php?__bonumark_route=web_cron', $none, $post === null ? null : ['other' => 'x']), $log, $logBytes, static fn(array $a, array $b): bool => $a['body'] === $b['body']);
        }

        // Following, with ActivityPub on, by the owner.
        $settings->execute(['activitypub_enabled', '1']);
        $browser = rft_browser($site, 'owner');
        $token = bts_token(bts_request($site, '/admin/user.php', $browser)['body']);
        foreach (['/following/', '/following/conversation/'] as $page) {
            $logBytes = $logAt();
            rft_as_without('Following\'s object, ' . $page, bts_request($site, $page . '?object[]=x', $browser), bts_request($site, $page, $browser), $log, $logBytes);
        }
        foreach (['following_action', 'object_uri'] as $field) {
            $fields = ['csrf_token' => $token, 'following_action' => 'like', 'object_uri' => 'https://elsewhere.example/notes/1'];
            $without = $fields;
            unset($without[$field]);
            $fields[$field] = ['x'];
            $logBytes = $logAt();
            rft_as_without('Following\'s ' . $field, bts_request($site, '/following/', $browser, $fields), bts_request($site, '/following/', $browser, $without), $log, $logBytes, static fn(array $a, array $b): bool => $a['location'] === $b['location']);
        }
        $settings->execute(['activitypub_enabled', '0']);

        // Admin → Analytics.
        $browser = rft_browser($site, 'owner');
        $token = bts_token(bts_request($site, '/admin/user.php', $browser)['body']);
        $logBytes = $logAt();
        rft_as_without('Admin → Analytics\' range', bts_request($site, '/admin/analytics.php?range[]=x', $browser), bts_request($site, '/admin/analytics.php', $browser), $log, $logBytes);
        foreach ([['analytics_action', ['analytics_action' => 'save_settings']], ['clear_confirmation', ['analytics_action' => 'clear_data']], ['range', ['analytics_action' => 'export_csv']]] as [$field, $fields]) {
            $fields += ['csrf_token' => $token];
            $without = $fields;
            unset($without[$field]);
            $fields[$field] = ['x'];
            $logBytes = $logAt();
            rft_as_without('Admin → Analytics\' ' . $field, bts_request($site, '/admin/analytics.php', $browser, $fields), bts_request($site, '/admin/analytics.php', $browser, $without), $log, $logBytes,
                $field === 'range' ? static fn(array $a, array $b): bool => $a['body'] === $b['body'] : null);
        }

        fwrite(STDOUT, "\n== The sign-in failure a password sent as a list gives is the usual one\n");
        $browser = rft_browser($site, 'visitor');
        $page = bts_request($site, '/admin/login.php', $browser);
        $usual = bts_request($site, '/admin/login.php', $browser, array_merge(bts_form_fields($page['body'], 'name="password"'), ['username' => 'owner', 'password' => 'Not-The-Password-75']));
        bts_check($usual['status'] === 200 && str_contains($usual['body'], RFT_ADMIN_FAILURE), 'A wrong password on the Admin form gives the usual failure (HTTP ' . $usual['status'] . ')');
        bts_check(bts_row($site, 'users', 'username = ?', ['reader'])['status'] === 'active', 'The commenter\'s account is still active');
    } finally {
        foreach (array_reverse($processes) as $process) {
            bts_stop($process);
        }
        bts_site_stop($site);
    }
});

bts_section('The form-token check and the sign-out and autosave readers read their fields as text', static function () use ($source): void {
    // These read request fields for pages of other areas too, so they are
    // checked in a PHP process of their own, with every message shown.
    $script = bts_temp_dir('request-fields-cli') . '/readers.php';
    file_put_contents($script, '<?php' . "\n"
        . '$_POST = ["autosave_key" => ["x"], "sign_out_code" => ["x"]];' . "\n"
        . 'require ' . var_export($source . '/_bonumark_stream/app/functions.php', true) . ";\n"
        . 'bms_clear_submitted_autosave("post.md");' . "\n"
        . 'echo "fragment:[" . bms_signed_out_fragment() . "]\n";' . "\n");
    $output = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 -d log_errors=0 ' . escapeshellarg($script) . ' 2>&1');
    bts_check(preg_match(RFT_PHP_MESSAGE, $output) !== 1, 'Reading the autosave key and the sign-out code sent as lists shows no PHP message' . (preg_match(RFT_PHP_MESSAGE, $output) === 1 ? ' (' . trim(substr($output, 0, 200)) . ')' : ''));
    bts_check(str_contains($output, 'fragment:[]'), 'A sign-out code sent as a list gives no fragment');
});

bts_finish('Request fields as text HTTP regression test');
