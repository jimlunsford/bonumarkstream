<?php
/**
 * Admin times (Work 54): every Admin screen shows a stored time in the
 * site's timezone, through bms_format_stored_datetime().
 *
 * The database stores times in UTC. Each screen below gets a record stored
 * at 06:45 UTC on July 15, 2026, and is read with the site in
 * America/Phoenix and then in Asia/Kolkata. Each must show the time on the
 * site's clock, named with the site's timezone, and never the stored UTC
 * value. Remote Posting's Last used (stored in UTC) and Expires (stored on
 * the site's clock) must read on the same clock. Upgrade history's Ran must
 * name the time the upgrade's backup folder is named with.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_times_ci_* tables are created and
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
$temporary = sys_get_temp_dir() . '/bms-times-test-' . bin2hex(random_bytes(6));
$prefix = 'bms_times_ci_' . bin2hex(random_bytes(5)) . '_';
$process = null;
$pdo = null;
$checks = 0;

function bms_times_test_expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
    fwrite(STDOUT, 'PASS ' . $label . "\n");
}

function bms_times_test_request(string $base, string $path, array &$cookies, ?array $form = null): array
{
    $headers = ['User-Agent: Bonumark Times Regression', 'Connection: close'];
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $options = ['method' => $form === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20];
    if ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($form);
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

function bms_times_test_token(string $html): string
{
    if (!preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

function bms_times_test_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}

/** The visible text of a page, with tags and attributes removed. */
function bms_times_test_text(string $html): string
{
    $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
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
    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'Times Fixture', 'site_tagline' => 'Times', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'America/Phoenix', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');
    // Answers, inside a web request, the folder name an upgrade backup gets
    // for an instant and the Ran time Admin shows for the same instant.
    file_put_contents($temporary . '/times-probe.php', "<?php\nrequire __DIR__ . '/_bonumark_stream/app/database.php';\n"
        . "\$instant = (int)(\$_GET['t'] ?? 0);\n"
        . "echo json_encode(['folder' => date('Ymd-His', \$instant), 'ran' => bms_format_stored_datetime(gmdate('Y-m-d H:i:s', \$instant))]);\n");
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
    $ownerId = (int)$pdo->lastInsertId();

    // One record per screen, each stored at 06:45 UTC on July 15, 2026.
    $utc = '2026-07-15 06:45:00';
    $expiresLocal = '2031-01-02 23:59:59';
    $run = static function (string $sql, array $params = []) use ($pdo): int {
        $pdo->prepare($sql)->execute($params);
        return (int)$pdo->lastInsertId();
    };
    $run("INSERT INTO `{$prefix}upgrade_history` (from_version, to_version, status, notes, ran_at) VALUES ('0.8.6', '0.8.7', 'complete', 'Times fixture', ?)", [$utc]);
    $revisionId = $run("INSERT INTO `{$prefix}revisions` (slug, title, status, content_body, author_id, created_at) VALUES ('times-fixture', 'Times fixture', 'published', 'A stored revision.', ?, ?)", [$ownerId, $utc]);
    $run("INSERT INTO `{$prefix}mail_test_deliveries` (transport, recipient_to, subject, status, created_at) VALUES ('disabled', 'test@example.test', 'Times fixture', 'failed', ?)", [$utc]);
    $tokenId = $run("INSERT INTO `{$prefix}api_tokens` (token_name, token_prefix, token_hint, token_hash, scopes_json, status, created_by, created_at, updated_at, last_used_at, expires_at) VALUES ('Times fixture token', 'bmsx', 'abcd', ?, '[\"status:read\"]', 'active', ?, ?, ?, ?, ?)",
        [hash('sha256', 'times-fixture-token'), $ownerId, $utc, $utc, $utc, $expiresLocal]);
    $run("INSERT INTO `{$prefix}api_audit_log` (token_id, event, method, route, status_code, success, message, created_at) VALUES (?, 'token_used', 'GET', '/api/status', 200, 1, 'Times fixture', ?)", [$tokenId, $utc]);
    $mediaId = $run("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, width, height, uploaded_by, privacy_status, privacy_checked_at, created_at, updated_at, trashed_at, trashed_by) VALUES ('times-fixture.jpg', 'times-fixture.jpg', 'media/times-fixture.jpg', 'image/jpeg', 10, 1, 1, ?, 'stripped', ?, ?, ?, ?, ?)",
        [$ownerId, $utc, $utc, $utc, $utc, $ownerId]);
    $run("INSERT INTO `{$prefix}trash` (title, slug, original_status, original_filename, trash_filename, deleted_at, deleted_by) VALUES ('Times trash post', 'times-trash-post', 'draft', 'times-trash-post.md', 'times-trash-post.md', ?, ?)", [$utc, $ownerId]);
    $run("INSERT INTO `{$prefix}trash` (title, slug, original_status, original_filename, trash_filename, deleted_at, deleted_by) VALUES ('Times trash page', 'times-trash-page', 'page_draft', 'times-trash-page.md', 'times-trash-page.md', ?, ?)", [$utc, $ownerId]);
    $run("INSERT INTO `{$prefix}comments` (post_slug, user_id, body, status, created_at, updated_at) VALUES ('times-fixture', ?, 'A stored comment.', 'approved', ?, ?)", [$ownerId, $utc, $utc]);
    $run("INSERT INTO `{$prefix}registration_invites` (code_hash, code_hint, label, max_uses, used_count, expires_at, status, created_by, created_at, updated_at) VALUES (?, 'ABCD', 'Times invite', 1, 0, ?, 'active', ?, ?, ?)",
        [hash('sha256', 'times-invite'), $utc, $ownerId, $utc, $utc]);
    $run("INSERT INTO `{$prefix}activitypub_keys` (key_token, algorithm, public_key_pem, private_key_encrypted, status, created_at, retired_at) VALUES (?, 'rsa-sha256', 'fixture', 'fixture', 'retired', ?, ?)", [bin2hex(random_bytes(16)), $utc, $utc]);
    $run("INSERT INTO `{$prefix}activitypub_deliveries` (delivery_type, inbox_url, status, attempt_count, available_at, created_at, updated_at) VALUES ('publication', 'https://remote.example/inbox', 'retry', 1, ?, ?, ?)", [$utc, $utc, $utc]);
    $run("INSERT INTO `{$prefix}activitypub_local_actor_lifecycle` (actor_uri, lifecycle_state, delete_activity_uri, delete_payload_json, retired_at, created_at, updated_at) VALUES (?, 'retired', ?, '{}', ?, ?, ?)", [$base . '/actor', $base . '/actor#delete', $utc, $utc, $utc]);
    $run("INSERT INTO `{$prefix}scheduled_task_runs` (source, status, details, started_at, completed_at) VALUES ('manual', 'completed', 'Times fixture', ?, ?)", [$utc, $utc]);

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
    bms_times_test_expect($ready, 'Isolated loopback server starts');
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    $owner = [];
    $login = bms_times_test_request($base, '/admin/login.php', $owner);
    $login = bms_times_test_request($base, '/admin/login.php', $owner, ['csrf_token' => bms_times_test_token($login['body']), 'username' => 'owner', 'password' => 'disposable-password']);
    bms_times_test_expect($login['status'] === 302, 'Owner signs in through the real login');

    $screens = [
        'Upgrade history: Ran' => ['/admin/upgrade.php', 1],
        'Revisions list' => ['/admin/revisions.php', 1],
        'Revision view' => ['/admin/revisions.php?view=' . $revisionId, 2],
        'Compare Revision' => ['/admin/compare-revision.php?id=' . $revisionId, 1],
        'Mail test deliveries' => ['/admin/mail.php', 1],
        'Remote Posting: Created, Last used and audit time' => ['/admin/remote-posting.php', 3],
        'Media details: Trashed and Checked' => ['/admin/media-edit.php?id=' . $mediaId, 2],
        'Media Library Trash' => ['/admin/media.php?status=trash', 1],
        'Stream post Trash' => ['/admin/content.php?status=trash', 1],
        'Page Trash' => ['/admin/pages.php?status=trash', 1],
        'Comments' => ['/admin/comments.php?status=approved', 1],
        'Invite expiry' => ['/admin/registration.php', 1],
        'ActivityPub: oldest available, delivery, key and retirement times' => ['/admin/activitypub.php', 4],
        'Scheduled task runs' => ['/admin/scheduled-tasks.php', 1],
    ];
    $sites = [
        // Phoenix keeps UTC-7 all year: 06:45 UTC is 11:45 PM the day before.
        'America/Phoenix' => ['Jul 14, 2026 11:45 PM America/Phoenix', '20260714-234500'],
        // Kolkata is UTC+5:30: 06:45 UTC is 12:15 PM the same day.
        'Asia/Kolkata' => ['Jul 15, 2026 12:15 PM Asia/Kolkata', '20260715-121500'],
    ];
    $settingUpdate = $pdo->prepare("UPDATE `{$prefix}settings` SET setting_value = ? WHERE setting_key = 'timezone'");
    foreach ($sites as $zone => [$expected, $folder]) {
        $settingUpdate->execute([$zone]);
        foreach ($screens as $label => [$path, $count]) {
            $response = bms_times_test_request($base, $path, $owner);
            $body = $response['body'];
            $text = bms_times_test_text($body);
            $shown = substr_count($body, htmlspecialchars($expected, ENT_QUOTES, 'UTF-8'));
            bms_times_test_expect($response['status'] === 200 && $shown >= $count, $zone . ': ' . $label . ' shows the time on the site\'s clock (' . $shown . ' of ' . $count . ')');
            bms_times_test_expect(!str_contains($body, '2026-07-15 06:45') && !str_contains($text, 'Jul 15, 2026 6:45 AM') && !str_contains($text, '6:45 AM UTC'), $zone . ': ' . $label . ' never shows the stored UTC time');
        }

        // Remote Posting's Last used (stored in UTC) and Expires (stored on
        // the site's clock, at the end of the chosen day) read on one clock.
        $remote = bms_times_test_text(bms_times_test_request($base, '/admin/remote-posting.php', $owner)['body']);
        $expires = 'Jan 2, 2031 11:59 PM ' . $zone;
        bms_times_test_expect(str_contains($remote, 'Last used: ' . $expected) && str_contains($remote, 'Expires: ' . $expires), $zone . ': Remote Posting shows Last used and Expires on the same clock');

        // Upgrade history's Ran names the time the upgrade's backup folder
        // was named with: inside a web request both read the site's clock.
        $instant = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
        $probe = json_decode(bms_times_test_request($base, '/times-probe.php?t=' . $instant, $owner)['body'], true);
        $folderTime = DateTimeImmutable::createFromFormat('!Ymd-His', (string)($probe['folder'] ?? ''), new DateTimeZone($zone));
        bms_times_test_expect(is_array($probe) && $probe['folder'] === $folder && $probe['ran'] === $expected, $zone . ': an upgrade at this instant is backed up to ' . $folder . ' and Ran shows ' . $expected);
        bms_times_test_expect($folderTime instanceof DateTimeImmutable && $folderTime->format('M j, Y g:i A') . ' ' . $zone === $expected, $zone . ': the backup folder name and Ran show the same wall time');
        $upgrade = bms_times_test_text(bms_times_test_request($base, '/admin/upgrade.php', $owner)['body']);
        bms_times_test_expect(str_contains($upgrade, 'Ran ' . $expected) || str_contains($upgrade, 'Ran' . $expected), $zone . ': Upgrade history shows Ran as ' . $expected);

        // No other Admin screen shows one of these stored times in UTC.
        foreach (['index.php', 'content.php', 'pages.php', 'media.php', 'comments.php?status=all', 'users.php', 'user.php', 'user-edit.php?id=' . $ownerId,
            'settings.php', 'settings-reading.php', 'settings-writing.php', 'site-identity.php', 'security.php', 'tools.php', 'system-check.php',
            'export.php', 'import.php', 'import-markdown.php', 'analytics.php', 'navigation.php', 'theme.php', 'theme-settings.php', 'places.php', 'help.php'] as $other) {
            $response = bms_times_test_request($base, '/admin/' . $other, $owner);
            $text = bms_times_test_text($response['body']);
            bms_times_test_expect(in_array($response['status'], [200, 302], true) && !str_contains($response['body'], '2026-07-15 06:45') && !str_contains($text, 'Jul 15, 2026 6:45 AM'), $zone . ': ' . $other . ' shows no stored time in UTC');
        }
    }

    fwrite(STDOUT, 'Admin times runtime regression passed: ' . $checks . " checks.\n");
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
    bms_times_test_remove_tree($temporary);
}
