<?php
/**
 * Scheduled-post federation regression test.
 *
 * A due scheduled Stream Post can be published by server cron
 * (scripts/run-scheduled-tasks.php), by web cron (/api/v1/cron), or by the
 * public-traffic fallback on a front-end request. Those entry points load
 * only the scheduler, so the ActivityPub handler must load what it needs to
 * serialize the post. This test publishes one due post through each entry
 * point with ActivityPub enabled and local fixture followers, and checks that
 * each records exactly one Create, queued once to each accepted inbox, with
 * the post's photo in its content and attachments.
 *
 * Nothing leaves the machine. Delivery is suspended, the documented state in
 * which publications are recorded and queued but no worker claims them.
 *
 * BMS_SCHEDULED_FEDERATION_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit; never an
 * installed site.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_schedfed_ci_* tables are created and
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
        fwrite(STDERR, $required . " is required.\n");
        exit(1);
    }
}

$source = (string)getenv('BMS_SCHEDULED_FEDERATION_TEST_SOURCE') ?: dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/bms-scheduled-federation-' . bin2hex(random_bytes(6));
$prefix = 'bms_schedfed_ci_' . bin2hex(random_bytes(4)) . '_';
$process = null;
$pdo = null;
$base = '';
$checks = 0;
$failures = [];
$cliOutput = '';

function schedfed_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

function schedfed_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

/** @return array{status:int,body:string} */
function schedfed_request(string $path, array $headers = []): array
{
    global $base;
    $headers[] = 'User-Agent: Bonumark Scheduled Federation Regression';
    $headers[] = 'Connection: close';
    // Headers come from the stream; PHP 8.5 deprecates the variable file_get_contents() fills.
    $stream = @fopen($base . $path, 'rb', false, stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60, 'header' => implode("\r\n", $headers)]]));
    $body = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($body === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    preg_match('#^HTTP/\S+\s+(\d{3})#', $responseHeaders[0], $status);
    return ['status' => (int)($status[1] ?? 0), 'body' => $body];
}

function schedfed_setting(string $key, string $value): void
{
    global $pdo, $prefix;
    $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/** Write a scheduled Stream Post whose time has just passed. */
function schedfed_due_post(string $slug, string $mediaPath, int $ownerId): int
{
    global $pdo, $prefix;
    $body = 'A scheduled post published by ' . $slug . ".\n\n![A harbor at dusk](/" . $mediaPath . ')';
    $front = json_encode(['featured_media' => $mediaPath, 'media_gallery' => [$mediaPath]], JSON_UNESCAPED_SLASHES);
    $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'scheduled', 'stream', '', ?, ?, 'Stream', 'stream', ?, UTC_DATE(), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE), ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL)")
        ->execute([$ownerId, ucfirst(str_replace('-', ' ', $slug)), $slug, $body, $front, 'content/scheduled/' . $slug . '.md', hash('sha256', $body)]);
    $postId = (int)$pdo->lastInsertId();
    // The public-traffic fallback runs at most every 30 seconds.
    schedfed_setting('scheduled_tasks_last_run_at', '0');
    return $postId;
}

/** Check that the post was published and federated exactly once. */
function schedfed_check(string $label, int $postId, string $mediaPath, array $accepted): void
{
    global $pdo, $prefix, $base;
    $status = (string)$pdo->query('SELECT status FROM `' . $prefix . 'posts` WHERE id = ' . $postId)->fetchColumn();
    schedfed_expect($status === 'published', "{$label}: the due scheduled post is published");
    $events = $pdo->query('SELECT id, event_type, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' AND post_id = " . $postId)->fetchAll(PDO::FETCH_ASSOC);
    $payload = json_decode((string)($events[0]['payload_json'] ?? ''), true);
    schedfed_expect(count($events) === 1 && (string)$events[0]['event_type'] === 'published' && (string)($payload['type'] ?? '') === 'Create', "{$label}: exactly one Create is recorded (" . count($events) . ' found)');
    $mediaUrl = $base . '/' . $mediaPath;
    $content = (string)($payload['object']['content'] ?? '');
    $attachment = is_array($payload['object']['attachment'][0] ?? null) ? $payload['object']['attachment'][0] : [];
    schedfed_expect(str_contains($content, '<img') && str_contains($content, 'src="' . $mediaUrl . '"') && (string)($attachment['url'] ?? '') === $mediaUrl && (string)($attachment['mediaType'] ?? '') === 'image/png' && (int)($attachment['width'] ?? 0) > 0, "{$label}: the Create carries the post's photo in its content and attachments");
    $inboxes = [];
    if ($events !== []) {
        $inboxes = $pdo->query('SELECT inbox_url FROM `' . $prefix . "activitypub_deliveries` WHERE delivery_type = 'publication' AND event_id = " . (int)$events[0]['id'] . ' ORDER BY inbox_url')->fetchAll(PDO::FETCH_COLUMN);
    }
    schedfed_expect($inboxes === $accepted, "{$label}: the Create is queued once to each accepted inbox and never to the pending follower");
}

const SCHEDFED_FIXTURE = <<<'PHP'
<?php
// Disposable scheduled federation fixture. Runs only inside a temporary install.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/_bonumark_stream/app/database.php';
require_once __DIR__ . '/_bonumark_stream/app/media.php';
$pdo = bms_db();
$prefix = bms_table_prefix();
bms_database_require_supported($pdo);
bms_install_schema($pdo, $prefix);
$setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
foreach (bms_config() as $key => $value) {
    if (is_string($value) && $key !== 'mail_sendmail_path') {
        $setting->execute([$key, $value]);
    }
}
$pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', UTC_TIMESTAMP(), 'unused', 'admin', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$ownerId = (int)$pdo->lastInsertId();
// Local fixture followers only. No remote host is ever contacted.
$actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, ?, 'fixture', ?, '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$follower = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
foreach ([
    ['https://alpha.fixture.test/users/ann', 'ann', 'https://alpha.fixture.test/users/ann/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
    ['https://alpha.fixture.test/users/ben', 'ben', 'https://alpha.fixture.test/users/ben/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
    ['https://charlie.fixture.test/users/cy', 'cy', 'https://charlie.fixture.test/users/cy/inbox', null, 'accepted'],
    ['https://delta.fixture.test/users/dee', 'dee', 'https://delta.fixture.test/users/dee/inbox', null, 'pending'],
] as [$uri, $name, $inbox, $shared, $state]) {
    $actor->execute([$uri, $name, ucfirst($name), $inbox, $shared, $uri . '#main-key', $uri]);
    $follower->execute([(int)$pdo->lastInsertId(), $uri, $uri . '#follow', $state]);
}
// One photo in the Media Library for the scheduled posts to use.
$image = imagecreatetruecolor(160, 120);
imagefilledrectangle($image, 0, 0, 160, 120, imagecolorallocate($image, 20, 70, 120));
imagefilledellipse($image, 80, 60, 70, 50, imagecolorallocate($image, 240, 190, 70));
$file = sys_get_temp_dir() . '/bms-schedfed-photo-' . bin2hex(random_bytes(4)) . '.png';
imagepng($image, $file);
unset($image);
$media = bms_media_upload(['name' => 'harbor-at-dusk.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)], 'A harbor at dusk', '', ['uploaded_by' => $ownerId, 'generate_derivatives' => false]);
@unlink($file);
echo json_encode(['owner_id' => $ownerId, 'media_path' => (string)($media['public_path'] ?? ''), 'database' => (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)]);
PHP;

try {
    mkdir($temporary, 0700);
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
        // Never copy an installed checkout's credentials, backups, uploads or
        // generated exports into the disposable HTTP document root.
        return !$file->isLink()
            && !in_array($relative, [
                '.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock',
                '_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups', '_bonumark_stream/import-staging',
                'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $temporary . substr($file->getPathname(), strlen($source));
        $file->isDir() ? mkdir($target, 0700, true) : copy($file->getPathname(), $target);
    }
    foreach (['sessions', 'media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    file_put_contents($temporary . '/schedfed-fixture.php', SCHEDFED_FIXTURE);

    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'Scheduled Federation Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '1', 'scheduled_tasks_heartbeat_enabled' => '0',
        // Delivery suspended: publications are recorded and queued, and no
        // worker claims them, so nothing is sent anywhere.
        'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '1',
        'pwa_enabled' => '0', 'mail_transport' => 'disabled', 'analytics_enabled' => '0',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');

    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($temporary . '/schedfed-fixture.php') . ' 2>&1', $output, $code);
    $installed = json_decode(implode("\n", $output), true);
    unlink($temporary . '/schedfed-fixture.php');
    if ($code !== 0 || !is_array($installed) || (string)($installed['media_path'] ?? '') === '') {
        throw new RuntimeException('The fixture install failed: ' . implode("\n", $output));
    }
    $ownerId = (int)$installed['owner_id'];
    $mediaPath = (string)$installed['media_path'];
    $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+00:00'");
    $cronKey = bin2hex(random_bytes(32));
    schedfed_setting('scheduled_tasks_web_cron_key_hash', password_hash($cronKey, PASSWORD_DEFAULT));
    schedfed_setting('scheduled_tasks_web_cron_enabled', '1');

    $environment = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']);
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $temporary . '/sessions', '-S', $address, '-t', $temporary], [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/http.log', 'a'], 2 => ['file', $temporary . '/http.log', 'a']], $pipes, $temporary, $environment);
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
    if (!$ready) {
        throw new RuntimeException('Isolated loopback server did not start.');
    }
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $installed['database'] . "\nSource: {$source}\n");
    $accepted = ['https://alpha.fixture.test/inbox', 'https://charlie.fixture.test/users/cy/inbox'];

    fwrite(STDOUT, "\n== Server cron\n");
    $postId = schedfed_due_post('server-cron', $mediaPath, $ownerId);
    $run = [];
    $code = 0;
    exec('cd ' . escapeshellarg($temporary) . ' && ' . escapeshellarg(PHP_BINARY) . ' -d log_errors=1 -d error_log=' . escapeshellarg($temporary . '/cron.log') . ' scripts/run-scheduled-tasks.php 2>&1', $run, $code);
    $cliOutput .= implode("\n", $run) . "\n" . (string)@file_get_contents($temporary . '/cron.log');
    $result = json_decode((string)end($run), true);
    schedfed_expect($code === 0 && (int)($result['scheduled_posts_published'] ?? 0) === 1, 'Server cron: scripts/run-scheduled-tasks.php reports one published post');
    schedfed_check('Server cron', $postId, $mediaPath, $accepted);

    fwrite(STDOUT, "\n== Web cron\n");
    $postId = schedfed_due_post('web-cron', $mediaPath, $ownerId);
    // /api/v1/cron is routed to the front controller's web_cron route.
    $response = schedfed_request('/index.php?__bonumark_route=web_cron', ['X-Bonumark-Cron-Key: ' . $cronKey]);
    $result = json_decode($response['body'], true);
    schedfed_expect($response['status'] === 200 && (int)($result['scheduled_posts_published'] ?? 0) === 1, 'Web cron: the cron URL reports one published post (HTTP ' . $response['status'] . ')');
    schedfed_check('Web cron', $postId, $mediaPath, $accepted);

    fwrite(STDOUT, "\n== Public request\n");
    $postId = schedfed_due_post('public-request', $mediaPath, $ownerId);
    $response = schedfed_request('/');
    schedfed_expect($response['status'] === 200, 'Public request: a logged-out visit to Home answers 200');
    schedfed_check('Public request', $postId, $mediaPath, $accepted);

    $logs = $cliOutput . (string)@file_get_contents($temporary . '/http.log');
    schedfed_expect(!str_contains($logs, 'publication transition handler') && !str_contains($logs, 'Call to undefined function'), 'No publication transition handler failed on any entry point');
} catch (Throwable $e) {
    schedfed_expect(false, 'The scheduled federation test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($prefix . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    }
    schedfed_remove_tree($temporary);
}

fwrite(STDOUT, "\nScheduled federation test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
