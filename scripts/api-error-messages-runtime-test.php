<?php
/**
 * Remote API errors (Work 54): a client gets Bonumark's own reason or the
 * general message, never a database error.
 *
 * Media upload (POST /api/v1/media) and media import (POST
 * /api/v1/media/import) answer a refused file with 422 and Bonumark's
 * reason. When the media table refuses the row (a renamed column), each
 * must answer the API's general 500, with no SQL in the body, and the
 * error log must keep the detail.
 *
 * The import downloads nothing: one line of the temporary application's
 * api.php is replaced so that, while a marker file exists, the "download"
 * is a copy of a local PNG. The URL is a public IP address, which passes
 * the import's safety check without DNS.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_apierr_ci_* tables are created and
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
$temporary = sys_get_temp_dir() . '/bms-apierr-test-' . bin2hex(random_bytes(6));
$prefix = 'bms_apierr_ci_' . bin2hex(random_bytes(5)) . '_';
$process = null;
$pdo = null;
$checks = 0;

function bms_apierr_test_expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
    fwrite(STDOUT, 'PASS ' . $label . "\n");
}

/** A JSON POST with a bearer token. */
function bms_apierr_test_post(string $base, string $path, string $token, array $payload): array
{
    $headers = ['User-Agent: Bonumark API Errors Regression', 'Connection: close', 'Content-Type: application/json', 'Authorization: Bearer ' . $token];
    $context = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30,
        'header' => implode("\r\n", $headers), 'content' => json_encode($payload, JSON_UNESCAPED_SLASHES)]]);
    $stream = @fopen($base . $path, 'rb', false, $context);
    $body = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($body === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    preg_match('/\s(\d{3})\s/', $responseHeaders[0], $status);
    return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'json' => json_decode($body, true)];
}

function bms_apierr_test_remove_tree(string $path): void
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

    // An 8 by 8 PNG, large enough not to be refused as a placeholder.
    $image = imagecreatetruecolor(8, 8);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
    ob_start();
    imagepng($image);
    $png = (string)ob_get_clean();

    // The one fault double, in the temporary application only.
    $apiPath = $temporary . '/_bonumark_stream/app/api.php';
    $apiSource = (string)file_get_contents($apiPath);
    $download = "        \$download = bms_import_download_remote_image(\$url);\n";
    if (substr_count($apiSource, $download) !== 1) {
        throw new RuntimeException('Cannot instrument the media import download.');
    }
    file_put_contents($apiPath, str_replace($download, "        \$download = is_file(dirname(__DIR__) . '/api-download-double.png') ? (static function (): array { \$copy = (string)tempnam(sys_get_temp_dir(), 'bms-api-double-'); copy(dirname(__DIR__) . '/api-download-double.png', \$copy); return ['path' => \$copy, 'mime' => 'image/png', 'size' => (int)filesize(\$copy), 'filename' => 'imported.png']; })() : bms_import_download_remote_image(\$url);\n", $apiSource));

    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'API Errors Fixture', 'site_tagline' => 'API errors', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled',
        'remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');
    require $temporary . '/_bonumark_stream/app/api.php';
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
    $created = bms_api_create_token('API errors probe', ['status:read', 'media:upload'], null, $ownerId);
    $token = (string)($created['plain_token'] ?? '');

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
    bms_apierr_test_expect($ready && strlen($token) > 30, 'Isolated loopback server starts and a media token exists');
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    $upload = static fn(string $name, string $bytes): array => bms_apierr_test_post($base, '/api/v1/media.php', $token, ['filename' => $name, 'content_base64' => base64_encode($bytes), 'alt_text' => 'Probe image']);
    $import = static fn(): array => bms_apierr_test_post($base, '/api/v1/media/import.php', $token, ['image_url' => 'https://1.1.1.1/probe.png', 'alt_text' => 'Probe image']);
    $mediaRows = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn();
    // The body of the API's general 500, with nothing of the database in it.
    $general = static function (array $response, string $label) use ($prefix): void {
        $error = is_array($response['json']['error'] ?? null) ? $response['json']['error'] : [];
        bms_apierr_test_expect($response['status'] === 500 && ($error['code'] ?? '') === 'server_error' && ($error['message'] ?? '') === 'The API request could not be completed.', $label . ': the API answers its general 500');
        bms_apierr_test_expect(!preg_match('/SQLSTATE|Unknown column|refused_unavailable_column|' . preg_quote($prefix, '/') . '/i', $response['body']), $label . ': the body holds no SQL, column or table name');
    };
    $logged = static function (string $label) use ($temporary): void {
        $log = (string)file_get_contents($temporary . '/http.log');
        bms_apierr_test_expect(substr_count($log, 'Bonumark Stream admin error [api]') >= 2 && str_contains($log, 'SQLSTATE') && str_contains($log, "Unknown column 'caption'"), $label . ': the error log keeps the detail of both');
    };

    // Both routes work, and a refused file gets Bonumark's reason.
    $response = $upload('probe.png', $png);
    bms_apierr_test_expect($response['status'] === 201 && !empty($response['json']['ok']), 'Media upload stores a PNG');
    file_put_contents($temporary . '/_bonumark_stream/api-download-double.png', $png);
    $response = $import();
    bms_apierr_test_expect($response['status'] === 201 && !empty($response['json']['ok']), 'Media import stores a PNG through the download double');
    $response = $upload('probe.png', 'This is not an image.');
    bms_apierr_test_expect($response['status'] === 422 && ($response['json']['error']['code'] ?? '') === 'media_upload_invalid' && ($response['json']['error']['message'] ?? '') === 'The uploaded file does not appear to be a valid image.', 'A refused upload answers 422 with Bonumark\'s reason');

    // The media table refuses the row.
    $rows = $mediaRows();
    $pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `caption` TO `refused_unavailable_column`");
    try {
        $uploadResponse = $upload('probe.png', $png);
        $importResponse = $import();
    } finally {
        $pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `refused_unavailable_column` TO `caption`");
    }
    $general($uploadResponse, 'Media upload with a database error');
    $general($importResponse, 'Media import with a database error');
    $logged('A media request with a database error');
    bms_apierr_test_expect($mediaRows() === $rows, 'Neither request stored a media row');

    fwrite(STDOUT, 'Remote API errors runtime regression passed: ' . $checks . " checks.\n");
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
    bms_apierr_test_remove_tree($temporary);
}
