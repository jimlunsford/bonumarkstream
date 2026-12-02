<?php
/**
 * Refused Admin actions (Work 54): the owner sees why, and nothing is half
 * saved.
 *
 * One refused action on a page of each kind: a settings form (Mail, with a
 * password that cannot be encrypted), content actions (a new Page with a
 * slug in use, a bulk publish of a post that is gone), uploads (Upload
 * Media and the Media picker, with a file type that is not allowed),
 * Navigation (a Page already in the menu), accounts (a username in use, an
 * account that is not there), Upgrade (a ZIP that is not a release, and one
 * with an unsafe path, which must leave nothing in tmp/upgrades/pending/, and
 * which the command-line check must refuse without leaving its precheck
 * folder in the temporary directory) and Places (a coordinate out of range,
 * a missing name).
 * Each must show Bonumark's reason, not "Please try again.", and leave
 * every record as it was. A database error must keep the page's general
 * message, on a form and in a list of results (a bulk media action), and
 * reach the error log with its detail.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_refused_ci_* tables are created and
 * removed. Application files, sessions and the loopback HTTP server are
 * temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
if ((string)getenv('BMS_DB_DANGER_RESET') !== '1') {
    fwrite(STDERR, "Refusing to run without BMS_DB_DANGER_RESET=1.\n");
    exit(1);
}
foreach (['BMS_DB_HOST', 'BMS_DB_NAME', 'BMS_DB_USER'] as $required) {
    if ((string)getenv($required) === '') {
        throw new RuntimeException($required . ' is required.');
    }
}

$source = dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/bms-refused-test-' . bin2hex(random_bytes(6));
$prefix = 'bms_refused_ci_' . bin2hex(random_bytes(5)) . '_';
$process = null;
$pdo = null;
$checks = 0;

function bms_refused_test_expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
    fwrite(STDOUT, 'PASS ' . $label . "\n");
}

/** A request; $form is URL-encoded, or multipart when $files are given. */
function bms_refused_test_request(string $base, string $path, array &$cookies, ?array $form = null, array $files = []): array
{
    $headers = ['User-Agent: Bonumark Refused Actions Regression', 'Connection: close'];
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $options = ['method' => $form === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30];
    if ($form !== null && $files === []) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($form);
    } elseif ($form !== null) {
        $boundary = '----bms-refused-' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($form as $name => $value) {
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        }
        foreach ($files as $name => [$filename, $type, $contents]) {
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . '"; filename="' . $filename . "\"\r\nContent-Type: " . $type . "\r\n\r\n" . $contents . "\r\n";
        }
        $body .= '--' . $boundary . "--\r\n";
        $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
        $options['content'] = $body;
    }
    $options['header'] = implode("\r\n", $headers);
    $stream = @fopen($base . $path, 'rb', false, stream_context_create(['http' => $options]));
    $body = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($body === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    preg_match('/\s(\d{3})\s/', $responseHeaders[0], $status);
    $location = '';
    foreach ($responseHeaders as $header) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match)) {
            $cookies[$match[1]] = $match[2];
        }
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, 9));
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'location' => $location];
}

function bms_refused_test_token(string $html): string
{
    if (!preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

function bms_refused_test_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}

/** Every file under a folder, by relative path. */
function bms_refused_test_files(string $path): array
{
    if (!is_dir($path)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = substr($file->getPathname(), strlen($path) + 1);
    }
    sort($files);
    return $files;
}

try {
    mkdir($temporary, 0700);
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
        // Never copy an installed checkout's credentials, backups, uploads or
        // generated exports into the disposable HTTP document root.
        return !$file->isLink()
            && !in_array($relative, [
                '.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock',
                '_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups',
                'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $temporary . substr($file->getPathname(), strlen($source));
        $file->isDir() ? mkdir($target, 0700, true) : copy($file->getPathname(), $target);
    }
    mkdir($temporary . '/sessions', 0700);
    mkdir($temporary . '/media', 0700);

    // The one fault double, in the temporary application only: the file
    // mail-encrypt-fault makes the next SMTP password fail to encrypt, as
    // OpenSSL failing would, with Bonumark's own message.
    $mailPath = $temporary . '/_bonumark_stream/app/mail.php';
    $mailSource = (string)file_get_contents($mailPath);
    $encrypt = "function bms_mail_encrypt_secret(string \$plain): string\n{\n";
    if (substr_count($mailSource, $encrypt) !== 1) {
        throw new RuntimeException('Cannot instrument SMTP password encryption.');
    }
    file_put_contents($mailPath, str_replace($encrypt, $encrypt . "    if (is_file(dirname(__DIR__) . '/mail-encrypt-fault') && unlink(dirname(__DIR__) . '/mail-encrypt-fault')) {\n        throw new RuntimeException('The SMTP password could not be encrypted.');\n    }\n", $mailSource));

    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'Refused Fixture', 'site_tagline' => 'Refused', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'America/Phoenix', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');
    require $temporary . '/_bonumark_stream/app/database.php';
    $pdo = bms_db();
    bms_database_require_supported($pdo);
    bms_install_schema($pdo, $prefix);
    $insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $insertSetting->execute([$key, $value]);
        }
    }
    $pdo->prepare("INSERT INTO `{$prefix}users` (username,display_name,email,email_verified_at,password_hash,role,status,created_at,updated_at) VALUES ('owner','Owner','owner@example.test',UTC_TIMESTAMP(),?,'admin','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute([password_hash('disposable-password', PASSWORD_DEFAULT)]);

    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $temporary . '/sessions', '-S', $address, '-t', $temporary], [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/http.log', 'a'], 2 => ['file', $temporary . '/http.log', 'a']], $pipes, $temporary);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the isolated PHP HTTP server.');
    }
    fclose($pipes[0]);
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $error, $errorMessage, 0.1);
        if ($socket !== false) {
            fclose($socket);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    bms_refused_test_expect($ready, 'Isolated loopback server starts');
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    $owner = [];
    $login = bms_refused_test_request($base, '/admin/login.php', $owner);
    $login = bms_refused_test_request($base, '/admin/login.php', $owner, ['csrf_token' => bms_refused_test_token($login['body']), 'username' => 'owner', 'password' => 'disposable-password']);
    bms_refused_test_expect($login['status'] === 302, 'Owner signs in through the real login');
    $token = bms_refused_test_token(bms_refused_test_request($base, '/admin/index.php', $owner)['body']);
    $get = static fn(string $path): array => bms_refused_test_request($base, $path, $owner);
    $post = static fn(string $path, array $form, array $files = []): array => bms_refused_test_request($base, $path, $owner, $form + ['csrf_token' => $token], $files);
    $setting = static function (string $key) use ($pdo, $prefix): string {
        $statement = $pdo->prepare("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key = ?");
        $statement->execute([$key]);
        return (string)$statement->fetchColumn();
    };
    $count = static fn(string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}{$table}`")->fetchColumn();
    // Shows, and so clears, the notices a setup step left for the next page.
    $settle = static fn() => $get('/admin/index.php');
    // A refusal is shown as the reason in an error notice, without the
    // general message and without false success.
    $refused = static function (string $html, string $reason, string $success, string $label): void {
        bms_refused_test_expect(str_contains($html, 'class="flash notice error"') && str_contains($html, htmlspecialchars($reason, ENT_QUOTES, 'UTF-8')), $label . ': the owner sees why: ' . $reason);
        bms_refused_test_expect(!str_contains($html, 'Please try again.') && !str_contains($html, $success), $label . ': no general failure and no false success');
    };

    // A settings form: Mail. The new SMTP password cannot be encrypted, so
    // none of the eight other values on the form may be saved.
    $mailKeys = ['mail_transport', 'mail_from_name', 'mail_from_email', 'mail_reply_to', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_username', 'mail_smtp_password'];
    $mailSnapshot = static fn(): array => array_combine($mailKeys, array_map($setting, $mailKeys));
    $mailForm = ['mail_action' => 'save', 'mail_transport' => 'smtp', 'mail_from_name' => 'Refused Sender', 'mail_from_email' => 'sender@example.test', 'mail_reply_to' => 'reply@example.test',
        'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => '2525', 'mail_smtp_encryption' => 'tls', 'mail_smtp_username' => 'refused-user', 'mail_smtp_password' => 'refused-smtp-password'];
    $before = $mailSnapshot();
    file_put_contents($temporary . '/_bonumark_stream/mail-encrypt-fault', 'on');
    $response = $post('/admin/mail.php', $mailForm);
    bms_refused_test_expect($response['status'] === 302 && !is_file($temporary . '/_bonumark_stream/mail-encrypt-fault'), 'Mail: the refused save reached the encryption failure');
    $refused($get('/admin/mail.php')['body'], 'The SMTP password could not be encrypted.', 'Mail settings saved.', 'Mail');
    bms_refused_test_expect($mailSnapshot() === $before, 'Mail: no mail setting changed');
    $post('/admin/mail.php', $mailForm);
    $saved = $mailSnapshot();
    bms_refused_test_expect($saved['mail_smtp_host'] === 'smtp.example.test' && str_starts_with($saved['mail_smtp_password'], 'bms-enc:v1:'), 'Mail: the same form saves once the password can be encrypted');
    $settle();

    // Content: publishing a draft Page whose slug a published Page uses, as
    // records written before each status kept its own slugs can, and a bulk
    // publish of a post that is no longer there.
    $page = ['page_title' => 'Refused Page', 'page_slug' => 'refused-page', 'body_markdown' => 'A page body.', 'page_submit_action' => 'publish'];
    bms_refused_test_expect($post('/admin/page-new.php', $page)['status'] === 302
        && $post('/admin/page-new.php', array_replace($page, ['page_title' => 'Refused Draft', 'page_slug' => 'refused-draft', 'page_submit_action' => 'draft']))['status'] === 302
        && $post('/admin/page-new.php', array_replace($page, ['page_title' => 'Refused Live', 'page_slug' => 'refused-live']))['status'] === 302, 'Content: Pages are created');
    $settle();
    $pdo->exec("UPDATE `{$prefix}posts` SET slug = 'refused-draft', markdown_path = 'content/pages/published/refused-draft.md' WHERE slug = 'refused-live' AND post_type = 'page'");
    $pageRows = static fn(): array => $pdo->query("SELECT * FROM `{$prefix}posts` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $before = $pageRows();
    $posts = $count('posts');
    $response = $post('/admin/page-publish.php', ['file' => 'refused-draft.md']);
    bms_refused_test_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/pages.php'), 'Publish Page: the refused publish returns to Pages');
    $refused($get('/admin/pages.php')['body'], 'A published page already uses this slug.', 'Page published.', 'Publish Page');
    bms_refused_test_expect($pageRows() === $before, 'Publish Page: neither Page changed');
    $response = $post('/admin/content.php?status=draft', ['bulk_action' => 'publish', 'selected' => ['draft|refused-missing.md']]);
    $html = $get('/admin/content.php?status=draft')['body'];
    bms_refused_test_expect($response['status'] === 302 && str_contains($html, 'Nothing changed. 1 selected item could not be changed. Draft or scheduled post not found.'), 'Bulk publish: the owner sees which item failed and why');
    bms_refused_test_expect($count('posts') === $posts && !str_contains($html, 'Select stream posts first'), 'Bulk publish: nothing changed and the notice does not blame the selection');

    // Uploads: a file type Bonumark does not accept, through Upload Media
    // and through the editor's Media picker.
    $mediaFiles = bms_refused_test_files($temporary . '/media');
    $mediaRows = $count('media');
    $upload = ['media_file' => ['refused.exe', 'application/octet-stream', 'MZ not a media file']];
    $response = $post('/admin/media-upload.php', ['alt_text' => '', 'caption' => ''], $upload);
    bms_refused_test_expect($response['status'] === 422, 'Upload Media: the refused upload answers 422');
    bms_refused_test_expect(str_contains($response['body'], 'Media upload failed. Unsupported media type. Allowed formats:') && !str_contains($response['body'], 'Please try again.'), 'Upload Media: the owner sees why');
    $response = $post('/admin/media-picker.php', ['action' => 'upload', 'alt_text' => '', 'caption' => ''], $upload);
    $json = json_decode($response['body'], true);
    bms_refused_test_expect($response['status'] === 400 && is_array($json) && ($json['ok'] ?? true) === false && str_starts_with((string)($json['message'] ?? ''), 'Unsupported media type. Allowed formats:'), 'Media picker: the owner sees why');
    bms_refused_test_expect($count('media') === $mediaRows && bms_refused_test_files($temporary . '/media') === $mediaFiles, 'Uploads: no media record and no file was saved');

    // Navigation: a Page that is already in the menu.
    bms_refused_test_expect($post('/admin/navigation.php', ['nav_action' => 'add_page', 'page_slug' => 'refused-page', 'primary_navigation_enabled' => '1'])['status'] === 302, 'Navigation: the Page is added once');
    $settle();
    $menu = $setting('primary_navigation');
    $response = $post('/admin/navigation.php', ['nav_action' => 'add_page', 'page_slug' => 'refused-page', 'primary_navigation_enabled' => '1']);
    $refused($response['body'], 'That page is already in the menu.', 'Page added to navigation.', 'Navigation');
    bms_refused_test_expect($setting('primary_navigation') === $menu && substr_count($menu, '/refused-page/') === 1, 'Navigation: the menu still has the Page once');

    // Accounts: a username in use, and an account that is not there.
    $users = $pdo->query("SELECT id, username, status FROM `{$prefix}users` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $response = $post('/admin/user-new.php', ['new_commenter_username' => 'owner', 'new_commenter_display_name' => 'Second Owner', 'new_commenter_email' => 'second@example.test', 'new_commenter_password' => 'Kestrel-Harbor-Lantern-48']);
    $refused($response['body'], 'That username is already taken.', 'Commenter account created.', 'Add Commenter');
    $response = $post('/admin/users.php', ['action' => 'approve', 'user_id' => '999999']);
    $refused($get('/admin/users.php')['body'], 'Account was not found.', 'Account status changed', 'Accounts');
    bms_refused_test_expect($pdo->query("SELECT id, username, status FROM `{$prefix}users` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) === $users, 'Accounts: no account was added or changed');

    // Upgrade: a ZIP that is not a Bonumark Stream release.
    $zipPath = $temporary . '/not-a-release.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE);
    $zip->addFromString('readme.txt', 'Not a Bonumark Stream release.');
    $zip->close();
    $upgradeFiles = bms_refused_test_files($temporary . '/_bonumark_stream/tmp');
    $history = $count('upgrade_history');
    $version = (string)file_get_contents($temporary . '/_bonumark_stream/VERSION');
    $response = $post('/admin/upgrade.php', [], ['upgrade_zip' => ['not-a-release.zip', 'application/zip', (string)file_get_contents($zipPath)]]);
    $html = $get('/admin/upgrade.php')['body'];
    bms_refused_test_expect($response['status'] === 302, 'Upgrade: the refused package redirects to Upgrade');
    $refused($html, 'This does not look like a Bonumark Stream release package.', 'Upgrade package checked.', 'Upgrade');
    bms_refused_test_expect(!str_contains($html, 'name="confirm_upgrade"') && $count('upgrade_history') === $history && (string)file_get_contents($temporary . '/_bonumark_stream/VERSION') === $version, 'Upgrade: nothing is staged, run or recorded');
    bms_refused_test_expect(array_values(array_filter(bms_refused_test_files($temporary . '/_bonumark_stream/tmp'), static fn(string $file): bool => str_starts_with($file, 'upgrades/'))) === array_values(array_filter($upgradeFiles, static fn(string $file): bool => str_starts_with($file, 'upgrades/'))), 'Upgrade: the refused package leaves no file behind');

    // Upgrade: a ZIP whose entries the safe extraction refuses. The uploaded
    // ZIP must not stay in pending/, and the precheck folder must go too.
    $zipPath = $temporary . '/unsafe-paths.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE);
    $zip->addFromString('bonumark-stream/VERSION', '9.9.9');
    $zip->addFromString('../escape.txt', 'Outside the precheck folder.');
    $zip->close();
    $response = $post('/admin/upgrade.php', [], ['upgrade_zip' => ['unsafe-paths.zip', 'application/zip', (string)file_get_contents($zipPath)]]);
    $html = $get('/admin/upgrade.php')['body'];
    bms_refused_test_expect($response['status'] === 302, 'Upgrade, unsafe package: the refused package redirects to Upgrade');
    $refused($html, 'Unsafe ZIP package path detected.', 'Upgrade package checked.', 'Upgrade, unsafe package');
    bms_refused_test_expect(is_dir($temporary . '/_bonumark_stream/tmp/upgrades/pending') && bms_refused_test_files($temporary . '/_bonumark_stream/tmp/upgrades/pending') === [], 'Upgrade, unsafe package: nothing is left in pending/');
    bms_refused_test_expect((glob($temporary . '/_bonumark_stream/tmp/upgrades/precheck-*') ?: []) === [] && !is_file($temporary . '/_bonumark_stream/tmp/upgrades/escape.txt'), 'Upgrade, unsafe package: no precheck folder or extracted file is left');
    bms_refused_test_expect(!str_contains($html, 'name="confirm_upgrade"') && $count('upgrade_history') === $history && (string)file_get_contents($temporary . '/_bonumark_stream/VERSION') === $version, 'Upgrade, unsafe package: nothing is staged, run or recorded');

    // The command-line check, scripts/deploy-update.php --check, refuses the
    // same ZIP. It must leave no precheck folder in the temporary directory,
    // here a private one; the ZIP is the owner's own file and stays.
    $cliTemp = $temporary . '/cli-temp';
    mkdir($cliTemp, 0700);
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $cli = proc_open(array_merge([PHP_BINARY, '-d', 'sys_temp_dir=' . $cliTemp, $temporary . '/scripts/deploy-update.php', '--check'], $isRoot ? ['--allow-root'] : [], [$zipPath]), [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/cli.log', 'w'], 2 => ['file', $temporary . '/cli.log', 'a']], $pipes, $temporary);
    if (!is_resource($cli)) {
        throw new RuntimeException('Could not start the command-line check.');
    }
    fclose($pipes[0]);
    $cliCode = proc_close($cli);
    $cliOutput = (string)file_get_contents($temporary . '/cli.log');
    bms_refused_test_expect($cliCode === 1 && str_contains($cliOutput, 'Upgrade precheck failed: Unsafe ZIP package path detected.'), 'Command-line check, unsafe package: refused with the reason');
    bms_refused_test_expect((glob($cliTemp . '/*') ?: []) === [] && is_file($zipPath), 'Command-line check, unsafe package: no precheck folder is left, and the ZIP stays');
    bms_refused_test_expect($count('upgrade_history') === $history && (string)file_get_contents($temporary . '/_bonumark_stream/VERSION') === $version, 'Command-line check, unsafe package: nothing is run or recorded');

    // Places: a coordinate out of range and a missing name are validation
    // messages (InvalidArgumentException), shown like any other refusal; the
    // form keeps what was entered, and the editor's endpoint answers 422.
    $places = $count('places');
    $response = $post('/admin/place-edit.php', ['name' => 'Refused Range', 'category' => 'other', 'latitude' => '95', 'longitude' => '-112.0740', 'default_display_mode' => 'exact']);
    $refused($response['body'], 'The latitude is outside the valid range.', 'Place saved.', 'Place');
    bms_refused_test_expect(str_contains($response['body'], 'value="Refused Range"') && $count('places') === $places, 'Place: no place is saved and the form keeps what was entered');
    $response = $post('/admin/places-save.php', ['name' => '', 'latitude' => '33.4484', 'longitude' => '-112.0740']);
    $json = json_decode($response['body'], true);
    bms_refused_test_expect($response['status'] === 422 && is_array($json) && ($json['ok'] ?? true) === false && ($json['message'] ?? '') === 'Place name is required.' && $count('places') === $places, 'Places in the editor: a refused place answers 422 with the reason and saves nothing');

    // A database error keeps the page's general message; its detail goes to
    // the error log, not to the owner.
    clearstatcache(true, $temporary . '/http.log');
    $logOffset = (int)filesize($temporary . '/http.log');
    $places = $count('places');
    $pdo->exec("ALTER TABLE `{$prefix}places` RENAME COLUMN `locality` TO `refused_unavailable_column`");
    try {
        $response = $post('/admin/place-edit.php', ['name' => 'Refused Place', 'category' => 'other', 'latitude' => '33.4484', 'longitude' => '-112.0740', 'default_display_mode' => 'exact']);
    } finally {
        $pdo->exec("ALTER TABLE `{$prefix}places` RENAME COLUMN `refused_unavailable_column` TO `locality`");
    }
    $log = substr((string)file_get_contents($temporary . '/http.log'), $logOffset);
    bms_refused_test_expect(str_contains($response['body'], 'The place could not be saved. Please try again.') && !str_contains($response['body'], 'SQLSTATE') && !str_contains($response['body'], 'Unknown column') && !str_contains($response['body'], 'refused_unavailable_column'), 'A database error shows the general message, not its detail');
    bms_refused_test_expect(str_contains($log, 'Bonumark Stream admin error [place-edit]') && str_contains($log, 'SQLSTATE') && str_contains($log, 'locality'), 'A database error reaches the error log with its detail');
    bms_refused_test_expect($count('places') === $places, 'A database error saves no place');

    // A result list follows the same rule: a media item that a database
    // error stopped is reported with a general reason, and the error log
    // keeps the detail.
    $ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
    $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, uploaded_by, created_at, updated_at) VALUES ('refused-bulk.png', 'refused-bulk.png', 'media/refused-bulk.png', 'image/png', 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$ownerId]);
    $mediaId = (int)$pdo->lastInsertId();
    clearstatcache(true, $temporary . '/http.log');
    $logOffset = (int)filesize($temporary . '/http.log');
    $pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `trashed_by` TO `refused_unavailable_column`");
    try {
        $response = $post('/admin/media.php', ['bulk_action' => 'trash', 'media_ids' => [$mediaId]]);
    } finally {
        $pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `refused_unavailable_column` TO `trashed_by`");
    }
    $html = $get('/admin/media.php')['body'];
    $log = substr((string)file_get_contents($temporary . '/http.log'), $logOffset);
    bms_refused_test_expect($response['status'] === 302 && str_contains($html, '1 media item(s) could not be processed. An error on this site stopped the change. The server error log has the detail.') && !str_contains($html, 'SQLSTATE') && !str_contains($html, 'Unknown column') && !str_contains($html, 'refused_unavailable_column'), 'A media item a database error stopped is reported with a general reason, not its detail');
    bms_refused_test_expect(str_contains($log, 'Bonumark Stream admin error [media-bulk-action]') && str_contains($log, 'SQLSTATE') && str_contains($log, 'trashed_by'), 'The media database error reaches the error log with its detail');
    bms_refused_test_expect($pdo->query("SELECT trashed_at FROM `{$prefix}media` WHERE id = " . $mediaId)->fetchColumn() === null, 'The media item a database error stopped is not trashed');

    fwrite(STDOUT, 'Refused Admin actions runtime regression passed: ' . $checks . " checks.\n");
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if ($pdo instanceof PDO) {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (str_starts_with((string)$table, $prefix)) {
                $pdo->exec('DROP TABLE `' . str_replace('`', '``', (string)$table) . '`');
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }
    bms_refused_test_remove_tree($temporary);
}
