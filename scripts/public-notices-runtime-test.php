<?php
/**
 * Public notices (Work 54): a visitor sees Bonumark's own reason or the
 * general notice, never the text of a PHP or library error.
 *
 * bms_public_safe_exception_notice() is what the account page, the comment
 * form and Following show when an action fails. It must apply the rule Admin
 * uses first (the message of a RuntimeException or an InvalidArgumentException
 * Bonumark throws, or of a Bonumark subclass), then check that message
 * against the patterns of internal detail. A ValueError and a JsonException,
 * raised by PHP itself, must reach it and give the general notice, both when
 * called directly and on the account page's email confirmation link, and the
 * error log must keep their detail.
 *
 * The page's errors come from one fault double: the first line of
 * bms_account_confirm_email_change() in the temporary application raises the
 * error a marker file names, by calling PHP the way that raises it.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_notice_ci_* tables are created and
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
$temporary = sys_get_temp_dir() . '/bms-notice-test-' . bin2hex(random_bytes(6));
$prefix = 'bms_notice_ci_' . bin2hex(random_bytes(5)) . '_';
$process = null;
$pdo = null;
$checks = 0;

function bms_notice_test_expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
    fwrite(STDOUT, 'PASS ' . $label . "\n");
}

function bms_notice_test_get(string $base, string $path): array
{
    $context = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30,
        'header' => "User-Agent: Bonumark Public Notices Regression\r\nConnection: close"]]);
    $stream = @fopen($base . $path, 'rb', false, $context);
    $body = $stream === false ? false : stream_get_contents($stream);
    $headers = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($body === false || !isset($headers[0])) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    preg_match('/\s(\d{3})\s/', $headers[0], $status);
    return ['status' => (int)($status[1] ?? 0), 'body' => $body];
}

function bms_notice_test_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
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

    // The one fault double, in the temporary application only: while the
    // marker file exists, confirming an email change raises the error it
    // names, as PHP raises it.
    $registrationPath = $temporary . '/_bonumark_stream/app/registration.php';
    $registrationSource = (string)file_get_contents($registrationPath);
    $confirm = "function bms_account_confirm_email_change(string \$token): array\n{\n";
    if (substr_count($registrationSource, $confirm) !== 1) {
        throw new RuntimeException('Cannot instrument the email change confirmation.');
    }
    file_put_contents($registrationPath, str_replace($confirm, $confirm . "    \$fault = dirname(__DIR__) . '/public-notice-fault';\n    if (is_file(\$fault)) {\n        \$kind = trim((string)file_get_contents(\$fault));\n        unlink(\$fault);\n        if (\$kind === 'value') {\n            str_repeat('x', -1);\n        }\n        if (\$kind === 'json') {\n            json_decode('{\"notice\":', false, 512, JSON_THROW_ON_ERROR);\n        }\n    }\n", $registrationSource));

    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'Public Notices Fixture', 'site_tagline' => 'Public notices', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');
    require $temporary . '/_bonumark_stream/app/database.php';
    require $temporary . '/_bonumark_stream/app/routes.php';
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

    // The notice itself. A ValueError and a JsonException, raised by PHP,
    // get the general notice; Bonumark's own messages are shown unless they
    // name internal detail.
    $general = 'The request could not be completed. Try again or contact the site admin.';
    try {
        str_repeat('x', -1);
        $valueError = null;
    } catch (ValueError $e) {
        $valueError = $e;
    }
    try {
        json_decode('{"notice":', false, 512, JSON_THROW_ON_ERROR);
        $jsonError = null;
    } catch (JsonException $e) {
        $jsonError = $e;
    }
    bms_notice_test_expect($valueError instanceof ValueError && $jsonError instanceof JsonException, 'PHP raises a ValueError and a JsonException');
    $unitLog = $temporary . '/notice-unit.log';
    $previousLog = ini_set('error_log', $unitLog);
    $notices = [
        'value' => bms_public_safe_exception_notice($valueError),
        'json' => bms_public_safe_exception_notice($jsonError),
        'comment' => bms_public_safe_exception_notice($valueError, 'Comment could not be saved. Check the form and try again.'),
        'database' => bms_public_safe_exception_notice(new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'site.bms_users' doesn't exist")),
        'type' => bms_public_safe_exception_notice(new TypeError('bms_example(): Argument #1 ($id) must be of type int, string given')),
        'own' => bms_public_safe_exception_notice(new RuntimeException('Email confirmation link is invalid or expired.')),
        'validation' => bms_public_safe_exception_notice(new InvalidArgumentException('Enter a valid email address or leave it blank.')),
        'rate' => bms_public_safe_exception_notice(new BmsCommentRateLimitException('You are commenting too quickly. Try again in a minute.', 60)),
        'own_database' => bms_public_safe_exception_notice(new RuntimeException('The database did not answer.')),
        'own_path' => bms_public_safe_exception_notice(new RuntimeException('Could not read /srv/site/data/file.json.')),
    ];
    ini_set('error_log', $previousLog === false ? '' : $previousLog);
    $logged = is_file($unitLog) ? (string)file_get_contents($unitLog) : '';
    bms_notice_test_expect($notices['value'] === $general, 'A ValueError gets the general notice');
    bms_notice_test_expect($notices['json'] === $general, 'A JsonException gets the general notice');
    bms_notice_test_expect($notices['comment'] === 'Comment could not be saved. Check the form and try again.', "A ValueError gets the comment form's own general notice");
    bms_notice_test_expect($notices['database'] === $general && $notices['type'] === $general, 'A database error and a TypeError get the general notice');
    bms_notice_test_expect($notices['own'] === 'Email confirmation link is invalid or expired.' && $notices['validation'] === 'Enter a valid email address or leave it blank.' && $notices['rate'] === 'You are commenting too quickly. Try again in a minute.', "Bonumark's own messages are shown");
    bms_notice_test_expect($notices['own_database'] === $general && $notices['own_path'] === $general, 'A Bonumark message that names internal detail still gets the general notice');
    bms_notice_test_expect(substr_count($logged, 'Bonumark Stream admin error [public-route]') === 5 && str_contains($logged, 'str_repeat(): Argument #2') && str_contains($logged, 'Syntax error') && str_contains($logged, 'public route error: The database did not answer.'), 'The error log keeps the detail of each hidden message');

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
    bms_notice_test_expect($ready, 'Isolated loopback server starts');
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    // The account page's email confirmation link. Bonumark's own reason
    // still reaches the visitor; a ValueError and a JsonException do not.
    $page = bms_notice_test_get($base, '/account.php?action=confirm_email&token=short');
    bms_notice_test_expect($page['status'] === 200 && str_contains($page['body'], 'Email confirmation link is invalid or expired.'), 'The account page shows Bonumark\'s reason for a link it refuses');
    clearstatcache(true, $temporary . '/http.log');
    $logOffset = (int)filesize($temporary . '/http.log');
    foreach (['value' => ['str_repeat', 'Argument #2', 'greater than or equal'], 'json' => ['Syntax error']] as $kind => $details) {
        file_put_contents($temporary . '/_bonumark_stream/public-notice-fault', $kind);
        $page = bms_notice_test_get($base, '/account.php?action=confirm_email&token=' . str_repeat('a', 40));
        $label = $kind === 'value' ? 'A ValueError' : 'A JsonException';
        bms_notice_test_expect(!is_file($temporary . '/_bonumark_stream/public-notice-fault'), $label . ' was raised on the account page');
        $shown = array_filter($details, static fn(string $detail): bool => str_contains($page['body'], $detail));
        bms_notice_test_expect($page['status'] === 200 && str_contains($page['body'], $general) && $shown === [], $label . ' on the account page: the visitor gets the general notice');
    }
    $log = substr((string)file_get_contents($temporary . '/http.log'), $logOffset);
    bms_notice_test_expect(substr_count($log, 'Bonumark Stream admin error [public-route]') === 2 && str_contains($log, 'str_repeat(): Argument #2') && str_contains($log, 'Syntax error'), 'The error log keeps the detail of both');

    fwrite(STDOUT, 'Public notices runtime regression passed: ' . $checks . " checks.\n");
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
    bms_notice_test_remove_tree($temporary);
}
