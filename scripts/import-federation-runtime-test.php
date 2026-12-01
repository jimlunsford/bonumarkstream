<?php
/**
 * Import federation safety HTTP regression test (#64).
 *
 * A disposable install runs with ActivityPub enabled and local fixture
 * followers: two accepted followers share one inbox, a third has its own, and
 * a fourth is still pending. Nothing leaves the machine. Federation work is
 * only recorded and queued in the database; no delivery worker runs.
 *
 * Every step goes through the real Admin screens over loopback HTTP:
 *
 * - Admin Import of a Bonumark export ZIP and of a Markdown file records no
 *   publication activity and queues no delivery, and marks the Stream Posts
 *   it published withheld. Its drafts and scheduled posts are not withheld.
 * - Editing (full editor and Quick edit), unpublishing, republishing,
 *   trashing, and restoring a post the import published records nothing.
 * - An imported draft the owner publishes later, and an imported scheduled
 *   post that comes due, each record exactly one Create, like native posts.
 * - Admin Import → Markdown Folders queues nothing either.
 * - An import with "Send imported posts to your fediverse followers" records
 *   exactly one Create per published Stream Post, delivered once to each
 *   accepted inbox; its drafts federate when published.
 * - With ActivityPub off, the opt-in is not offered and a forged one is
 *   refused, so turning ActivityPub on later does not federate those posts.
 * - A native post created after the imports federates exactly as before, and
 *   editing it records Update.
 *
 * BMS_IMPORT_FEDERATION_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit; never an installed
 * site. Every check is reported, so a run against an older tree shows what
 * it federates.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_impfed_ci_* tables are created and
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

$source = (string)getenv('BMS_IMPORT_FEDERATION_TEST_SOURCE') ?: dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/bms-import-federation-' . bin2hex(random_bytes(6));
$prefix = 'bms_impfed_ci_' . bin2hex(random_bytes(4)) . '_';
$process = null;
$pdo = null;
$base = '';
$checks = 0;
$failures = [];
const IMPFED_PASSWORD = 'Import-Federation-Owner-49!';

function impfed_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

/** Run one section; an unexpected exception is reported as one failure. */
function impfed_section(string $label, callable $callback): void
{
    fwrite(STDOUT, "\n== {$label}\n");
    try {
        $callback();
    } catch (Throwable $e) {
        impfed_expect(false, $label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
}

function impfed_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

/** @return array{status:int,body:string,location:string} */
function impfed_response(array $headerLines, string $body, array &$cookies): array
{
    preg_match('/\s(\d{3})\s/', $headerLines[0] ?? '', $status);
    $location = '';
    foreach ($headerLines as $header) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match)) {
            if ($match[2] === '' || $match[2] === 'deleted') {
                unset($cookies[$match[1]]);
            } else {
                $cookies[$match[1]] = $match[2];
            }
        }
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, 9));
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'location' => $location];
}

/** @return array{status:int,body:string,location:string} */
function impfed_request(string $path, array &$cookies, ?array $form = null, int $timeout = 60): array
{
    global $base;
    $headers = ['User-Agent: Bonumark Import Federation Regression', 'Connection: close'];
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $options = ['method' => $form === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => $timeout];
    if ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($form);
    }
    $options['header'] = implode("\r\n", $headers);
    // Headers come from the stream; PHP 8.5 deprecates the variable file_get_contents() fills.
    $stream = @fopen($base . $path, 'rb', false, stream_context_create(['http' => $options]));
    $body = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($body === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    return impfed_response($responseHeaders, $body, $cookies);
}

/** Upload one file to Admin → Import and return the preview page. */
function impfed_preview(array &$cookies, string $filename, string $contentType, string $bytes): array
{
    global $base;
    $page = impfed_request('/admin/import.php', $cookies);
    $boundary = 'bms-impfed-' . bin2hex(random_bytes(12));
    $body = '';
    foreach (['csrf_token' => impfed_token($page['body']), 'import_action' => 'preview'] as $key => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
    }
    $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"import_file\"; filename=\"$filename\"\r\nContent-Type: $contentType\r\n\r\n$bytes\r\n--$boundary--\r\n";
    $headers = ['Content-Type: multipart/form-data; boundary=' . $boundary, 'Connection: close', 'Cookie: ' . implode('; ', array_map(static fn($key, $value) => "$key=$value", array_keys($cookies), $cookies))];
    // Headers come from the stream; PHP 8.5 deprecates the variable file_get_contents() fills.
    $stream = @fopen($base . '/admin/import.php', 'rb', false, stream_context_create(['http' => ['method' => 'POST', 'content' => $body, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120]]));
    $result = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($result === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('Import upload failed: ' . $filename);
    }
    impfed_response($responseHeaders, (string)$result, $cookies);
    return impfed_request('/admin/import.php', $cookies);
}

/** Confirm the staged import with the given options. */
function impfed_confirm(array &$cookies, array $preview, array $options): array
{
    if (preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match) !== 1) {
        throw new RuntimeException('The import preview has no confirmation form.');
    }
    return impfed_request('/admin/import.php', $cookies, [
        'csrf_token' => impfed_token($preview['body']),
        'import_action' => 'import',
        'preview_token' => html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'),
    ] + $options, 120);
}

function impfed_token(string $html): string
{
    if (!preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

/** The import confirmation form's federation checkbox, or null when absent. */
function impfed_federate_checkbox(string $html): ?string
{
    return preg_match('/<input[^>]*name="federate"[^>]*>/', $html, $match) === 1 ? $match[0] : null;
}

/** Every named field of the first form that contains $marker, as a browser submits it. */
function impfed_form_fields(string $html, string $marker): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    foreach ($document->getElementsByTagName('form') as $form) {
        if (!str_contains($document->saveHTML($form), $marker)) {
            continue;
        }
        $fields = [];
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('.//input[@name] | .//textarea[@name] | .//select[@name]', $form) as $element) {
            $name = $element->getAttribute('name');
            $tag = strtolower($element->nodeName);
            if ($tag === 'input') {
                $type = strtolower($element->getAttribute('type'));
                if (in_array($type, ['checkbox', 'radio'], true) && !$element->hasAttribute('checked')) {
                    continue;
                }
                if (in_array($type, ['submit', 'button', 'file', 'image', 'reset'], true)) {
                    continue;
                }
                $fields[$name] = $element->getAttribute('value');
            } elseif ($tag === 'textarea') {
                $fields[$name] = $element->textContent;
            } else {
                $selected = '';
                foreach ($element->getElementsByTagName('option') as $index => $option) {
                    if ($index === 0 || $option->hasAttribute('selected')) {
                        $selected = $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent;
                    }
                    if ($option->hasAttribute('selected')) {
                        break;
                    }
                }
                $fields[$name] = $selected;
            }
        }
        return $fields;
    }
    throw new RuntimeException('No form contains ' . $marker . '.');
}

/** Change a Stream Post's body through the full Admin editor and save it in place. */
function impfed_editor_save(array &$cookies, string $type, string $file, string $body): array
{
    $path = '/admin/edit.php?type=' . rawurlencode($type) . '&file=' . rawurlencode($file);
    $editor = impfed_request($path, $cookies);
    if ($editor['status'] !== 200) {
        throw new RuntimeException('The editor did not open for ' . $file . ' (HTTP ' . $editor['status'] . ').');
    }
    $fields = impfed_form_fields($editor['body'], 'name="body_markdown"');
    $fields['body_markdown'] = $body;
    $fields['stream_submit_action'] = 'save';
    return impfed_request($path, $cookies, $fields);
}

function impfed_post(string $slug): array
{
    global $pdo, $prefix;
    $stmt = $pdo->prepare('SELECT * FROM `' . $prefix . 'posts` WHERE slug = ? ORDER BY id ASC LIMIT 1');
    $stmt->execute([$slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

/** Publication activity recorded for delivery: never the completed observations. */
function impfed_events(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, post_id, event_type, status, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' ORDER BY id ASC");
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

function impfed_deliveries(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, delivery_type, event_id, inbox_url, activity_uri FROM `' . $prefix . 'activitypub_deliveries` ORDER BY id ASC');
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

/** Federation work recorded after a snapshot taken with impfed_mark(). */
function impfed_mark(): array
{
    $events = impfed_events();
    $deliveries = impfed_deliveries();
    return ['event' => $events === [] ? 0 : (int)end($events)['id'], 'delivery' => $deliveries === [] ? 0 : (int)end($deliveries)['id']];
}

/** @return array{events:list<array<string,mixed>>,deliveries:list<array<string,mixed>>} */
function impfed_since(array $mark): array
{
    return [
        'events' => array_values(array_filter(impfed_events(), static fn(array $row): bool => (int)$row['id'] > $mark['event'])),
        'deliveries' => array_values(array_filter(impfed_deliveries(), static fn(array $row): bool => (int)$row['id'] > $mark['delivery'])),
    ];
}

function impfed_nothing_recorded(array $mark, string $label): void
{
    $since = impfed_since($mark);
    impfed_expect($since['events'] === [] && $since['deliveries'] === [], $label . ' (' . count($since['events']) . ' publication activities, ' . count($since['deliveries']) . ' deliveries)');
}

/** Exactly one Create for $postId since $mark, queued once to each accepted inbox. */
function impfed_one_create(array $mark, int $postId, array $accepted, string $label): void
{
    $since = impfed_since($mark);
    $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
    $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
    sort($inboxes);
    impfed_expect($postId > 0 && count($since['events']) === 1 && (int)$since['events'][0]['post_id'] === $postId
        && (string)$since['events'][0]['event_type'] === 'published' && (string)($payload['type'] ?? '') === 'Create'
        && $inboxes === $accepted, $label . ' (' . count($since['events']) . ' publication activities, ' . count($since['deliveries']) . ' deliveries)');
}

/** True only when the post exists and is stored withheld from federation. */
function impfed_withheld(string $slug): bool
{
    $post = impfed_post($slug);
    return $post !== [] && (int)($post['federation_withheld'] ?? 0) === 1;
}

function impfed_set_setting(string $key, string $value): void
{
    global $pdo, $prefix;
    $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/** Run a fixture command inside the install's own application code. */
function impfed_fixture(string $command, array $arguments = []): array
{
    global $temporary;
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $temporary . '/impfed-fixture.php', $command, json_encode($arguments)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temporary);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the fixture command ' . $command . '.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $decoded = json_decode((string)$output, true);
    if ($status !== 0 || !is_array($decoded)) {
        throw new RuntimeException('Fixture command ' . $command . ' failed: ' . trim((string)$errors . ' ' . (string)$output));
    }
    return $decoded;
}

const IMPFED_FIXTURE = <<<'PHP'
<?php
// Disposable import federation fixture. Runs only inside a temporary install.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/_bonumark_stream/app/database.php';
bms_apply_site_timezone();
$arguments = json_decode((string)($argv[2] ?? '[]'), true) ?: [];
$pdo = bms_db();
$prefix = bms_table_prefix();

switch ((string)($argv[1] ?? '')) {
    case 'install':
        bms_database_require_supported($pdo);
        bms_install_schema($pdo, $prefix);
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach (bms_config() as $key => $value) {
            if (is_string($value) && $key !== 'mail_sendmail_path') {
                $insert->execute([$key, $value]);
            }
        }
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', UTC_TIMESTAMP(), ?, 'admin', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        echo json_encode(['owner_id' => (int)$pdo->lastInsertId(), 'database' => (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)]);
        break;

    case 'followers':
        // Local fixture followers only. No remote host is ever contacted.
        $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, ?, 'fixture', ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $follower = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $fixtures = [
            ['https://alpha.fixture.test/users/ann', 'ann', 'https://alpha.fixture.test/users/ann/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
            ['https://alpha.fixture.test/users/ben', 'ben', 'https://alpha.fixture.test/users/ben/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
            ['https://charlie.fixture.test/users/cy', 'cy', 'https://charlie.fixture.test/users/cy/inbox', null, 'accepted'],
            ['https://delta.fixture.test/users/dee', 'dee', 'https://delta.fixture.test/users/dee/inbox', null, 'pending'],
        ];
        foreach ($fixtures as [$uri, $name, $inbox, $shared, $state]) {
            $document = json_encode(['id' => $uri, 'type' => 'Person', 'inbox' => $inbox] + ($shared !== null ? ['endpoints' => ['sharedInbox' => $shared]] : []), JSON_UNESCAPED_SLASHES);
            $actor->execute([$uri, $name, ucfirst($name), $inbox, $shared, $uri . '#main-key', $uri, $document]);
            $follower->execute([(int)$pdo->lastInsertId(), $uri, $uri . '#follow', $state]);
        }
        echo json_encode(['followers' => count($fixtures)]);
        break;

    case 'seed-export-source':
        // Content written straight to the database, as another site holds it.
        // Nothing is dispatched, so nothing here is federated.
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, '', ?, '{}', ?, ?, ?, NULL, '2025-03-01', ?, ?, '2025-03-01 09:00:00', '2025-03-01 09:00:00', ?)");
        $future = gmdate('Y-m-d H:i:s', time() + 86400 * 30);
        foreach ([
            ['Exported first', 'export-published-one', 'published', 'stream', 'An older post from the exporting site.', null, '2025-03-01 09:00:00'],
            ['Exported second', 'export-published-two', 'published', 'stream', 'Another older post from the exporting site.', null, '2025-03-02 09:00:00'],
            ['Exported draft', 'export-draft', 'draft', 'stream', 'A draft from the exporting site.', null, null],
            ['Exported scheduled', 'export-scheduled', 'scheduled', 'stream', 'A scheduled post from the exporting site.', $future, null],
            ['Exported page', 'export-page', 'published', 'page', 'A page from the exporting site.', null, '2025-03-01 09:00:00'],
        ] as [$title, $slug, $status, $type, $body, $scheduledAt, $publishedAt]) {
            $section = $type === 'page' ? 'pages/' . ($status === 'published' ? 'published' : 'drafts') : ($status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts'));
            $insert->execute([$owner, $title, $slug, $status, $type, $body, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream', 'content/' . $section . '/' . $slug . '.md', $scheduledAt, hash('sha256', $body), $publishedAt]);
        }
        echo json_encode(['seeded' => 5]);
        break;

    case 'remove-export-source':
        $pdo->exec('DELETE FROM `' . $prefix . "post_terms` WHERE post_id IN (SELECT id FROM `" . $prefix . "posts` WHERE slug LIKE 'export-%')");
        $removed = $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE slug LIKE 'export-%'");
        echo json_encode(['removed' => (int)$removed]);
        break;

    default:
        fwrite(STDERR, "Unknown fixture command.\n");
        exit(2);
}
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
                '_bonumark_stream/content', 'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $temporary . substr($file->getPathname(), strlen($source));
        $file->isDir() ? mkdir($target, 0700, true) : copy($file->getPathname(), $target);
    }
    foreach (['sessions', 'media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups', '_bonumark_stream/content/published'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    file_put_contents($temporary . '/impfed-fixture.php', IMPFED_FIXTURE);

    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'Import Federation Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0',
        'pwa_enabled' => '0', 'mail_transport' => 'disabled', 'remote_media_import_enabled' => '0',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');

    $installed = impfed_fixture('install', ['password' => IMPFED_PASSWORD]);
    impfed_fixture('followers');
    $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+00:00'");

    $environment = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $temporary . '/sessions', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-S', $address, '-t', $temporary], [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/http.log', 'a'], 2 => ['file', $temporary . '/http.log', 'a']], $pipes, $temporary, $environment);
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
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $installed['database'] . "\nSource: " . $source . "\n");

    $owner = [];
    $login = impfed_request('/admin/login.php', $owner);
    $signedIn = impfed_request('/admin/login.php', $owner, ['csrf_token' => impfed_token($login['body']), 'username' => 'owner', 'password' => IMPFED_PASSWORD]);
    if ($signedIn['status'] !== 302) {
        throw new RuntimeException('The fixture owner could not sign in.');
    }
    $accepted = ['https://alpha.fixture.test/inbox', 'https://charlie.fixture.test/users/cy/inbox'];
    impfed_expect(impfed_events() === [] && impfed_deliveries() === [], 'The fixture starts with ActivityPub enabled, three accepted fixture followers, and no federation work');

    // ------------------------------------------------------------------
    impfed_section('Bonumark export import', static function () use (&$owner): void {
        impfed_fixture('seed-export-source');
        $exportForm = impfed_request('/admin/export.php', $owner);
        $export = impfed_request('/admin/export.php', $owner, ['csrf_token' => impfed_token($exportForm['body']), 'export_kind' => 'full'], 120);
        impfed_expect($export['status'] === 200 && str_starts_with($export['body'], "PK"), 'A Full Bonumark export downloads from Admin → Export');
        impfed_fixture('remove-export-source');

        $mark = impfed_mark();
        $preview = impfed_preview($owner, 'bonumark-export.zip', 'application/zip', $export['body']);
        $checkbox = impfed_federate_checkbox($preview['body']);
        impfed_expect($checkbox !== null && !str_contains($checkbox, 'checked'), 'With ActivityPub on, the import offers "Send imported posts to your fediverse followers", unchecked');
        $result = impfed_confirm($owner, $preview, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        impfed_expect($result['status'] === 302, 'Admin Import accepts the Bonumark export');
        impfed_expect((impfed_post('export-published-one')['status'] ?? '') === 'published' && (impfed_post('export-published-two')['status'] ?? '') === 'published'
            && (impfed_post('export-draft')['status'] ?? '') === 'draft' && (impfed_post('export-scheduled')['status'] ?? '') === 'scheduled'
            && (impfed_post('export-page')['status'] ?? '') === 'published', 'The export restores published, draft, and scheduled Stream Posts and a published Page');
        impfed_nothing_recorded($mark, 'Importing a Bonumark export queues no publication activity and no delivery');
        impfed_expect(impfed_withheld('export-published-one') && impfed_withheld('export-published-two'), 'The Stream Posts the import published are stored withheld from federation');
        impfed_expect(impfed_post('export-draft') !== [] && !impfed_withheld('export-draft') && impfed_post('export-scheduled') !== [] && !impfed_withheld('export-scheduled'), 'The imported draft and scheduled post are not withheld');
    });

    impfed_section('Markdown file import', static function () use (&$owner): void {
        $markdown = "---\ntitle: Imported Markdown\nslug: markdown-import\nstatus: published\ndate: 2024-06-01\n---\n\nA post that lived in a Markdown file.\n";
        $mark = impfed_mark();
        $preview = impfed_preview($owner, 'markdown-import.md', 'text/markdown', $markdown);
        $result = impfed_confirm($owner, $preview, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        impfed_expect($result['status'] === 302 && (impfed_post('markdown-import')['status'] ?? '') === 'published', 'Admin Import publishes the Markdown file');
        impfed_nothing_recorded($mark, 'Importing a Markdown file queues no publication activity and no delivery');
        impfed_expect(impfed_withheld('markdown-import'), 'The imported Markdown post is stored withheld from federation');
    });

    impfed_section('Later changes to imported posts', static function () use (&$owner, $accepted): void {
        $mark = impfed_mark();
        $saved = impfed_editor_save($owner, 'published', 'export-published-one.md', 'An older post, edited after the import.');
        impfed_expect($saved['status'] === 302 && str_contains((string)(impfed_post('export-published-one')['content_body'] ?? ''), 'edited after the import'), 'The full editor saves an edit to an imported published post');
        impfed_nothing_recorded($mark, 'Editing a never-federated imported post records no Create, Update, or Delete');

        $mark = impfed_mark();
        $stream = impfed_request('/', $owner);
        $quick = impfed_request('/admin/stream-quick-edit.php', $owner, ['csrf_token' => impfed_token($stream['body']), 'file' => 'markdown-import.md', 'body' => 'A Markdown post, quick-edited.']);
        impfed_expect($quick['status'] === 200 && str_contains((string)(impfed_post('markdown-import')['content_body'] ?? ''), 'quick-edited'), 'Quick edit saves an imported post');
        impfed_nothing_recorded($mark, 'Quick edit of an imported post records nothing');

        $token = impfed_token(impfed_request('/admin/content.php', $owner)['body']);
        $mark = impfed_mark();
        impfed_request('/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'export-draft.md', 'return' => 'content']);
        impfed_expect((impfed_post('export-draft')['status'] ?? '') === 'published', 'An imported draft publishes');
        impfed_one_create($mark, (int)(impfed_post('export-draft')['id'] ?? 0), $accepted, 'Publishing an imported draft records exactly one Create, like a native post');

        $mark = impfed_mark();
        impfed_request('/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'export-published-two.md']);
        impfed_expect((impfed_post('export-published-two')['status'] ?? '') === 'draft', 'An imported post moves back to drafts');
        impfed_nothing_recorded($mark, 'Unpublishing an imported post records no Delete');
        $mark = impfed_mark();
        impfed_request('/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'export-published-two.md', 'return' => 'content']);
        impfed_expect((impfed_post('export-published-two')['status'] ?? '') === 'published', 'The imported post republishes');
        impfed_nothing_recorded($mark, 'Republishing an imported post records no Create');

        $mark = impfed_mark();
        impfed_request('/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'export-published-one.md']);
        impfed_expect((impfed_post('export-published-one')['status'] ?? '') === 'trash', 'An imported post moves to Trash');
        impfed_nothing_recorded($mark, 'Trashing an imported post records no Delete');
        $trashId = (int)$GLOBALS['pdo']->query('SELECT id FROM `' . $GLOBALS['prefix'] . "trash` WHERE post_id = " . (int)(impfed_post('export-published-one')['id'] ?? 0) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $mark = impfed_mark();
        impfed_request('/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => $trashId]);
        impfed_expect(in_array((string)(impfed_post('export-published-one')['status'] ?? ''), ['draft', 'published'], true), 'The imported post is restored from Trash');
        impfed_nothing_recorded($mark, 'Restoring an imported post records nothing');

        // Admin → Scheduled Tasks → Run now publishes the post once it is due.
        $GLOBALS['pdo']->prepare('UPDATE `' . $GLOBALS['prefix'] . "posts` SET scheduled_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE slug = 'export-scheduled' AND status = 'scheduled'")->execute();
        $tasks = impfed_request('/admin/scheduled-tasks.php', $owner);
        $mark = impfed_mark();
        impfed_request('/admin/scheduled-tasks.php', $owner, ['csrf_token' => impfed_token($tasks['body']), 'scheduled_tasks_action' => 'run_now']);
        impfed_expect((impfed_post('export-scheduled')['status'] ?? '') === 'published', 'A scheduled imported post publishes when it comes due');
        impfed_one_create($mark, (int)(impfed_post('export-scheduled')['id'] ?? 0), $accepted, 'A scheduled imported post that comes due records exactly one Create, like a native post');
    });

    impfed_section('Markdown Folders import', static function () use (&$owner): void {
        global $temporary;
        file_put_contents($temporary . '/_bonumark_stream/content/published/folder-import.md', "---\ntitle: Folder import\nslug: folder-import\nstatus: published\ndate: 2023-01-01\n---\n\nA post from the private Markdown folders.\n");
        $page = impfed_request('/admin/import-markdown.php', $owner);
        $checkbox = impfed_federate_checkbox($page['body']);
        impfed_expect($checkbox !== null && !str_contains($checkbox, 'checked'), 'Markdown Folders offers the same opt-in, unchecked');
        $mark = impfed_mark();
        impfed_request('/admin/import-markdown.php', $owner, ['csrf_token' => impfed_token($page['body']), 'force_import' => '1']);
        impfed_expect((impfed_post('folder-import')['status'] ?? '') === 'published', 'Markdown Folders imports the published file');
        impfed_nothing_recorded($mark, 'Markdown Folders import queues no publication activity and no delivery');
        impfed_expect(impfed_withheld('folder-import'), 'The folder-imported post is stored withheld from federation');
    });

    impfed_section('Opt-in import', static function () use (&$owner, $accepted): void {
        $json = json_encode(['posts' => [
            ['title' => 'Shared one', 'slug' => 'shared-one', 'body' => 'Imported and shared with followers.', 'status' => 'published', 'date' => '2024-02-01'],
            ['title' => 'Shared two', 'slug' => 'shared-two', 'body' => 'Also imported and shared.', 'status' => 'published', 'date' => '2024-02-02'],
            ['title' => 'Shared draft', 'slug' => 'shared-draft', 'body' => 'An imported draft, shared when published.', 'status' => 'draft', 'date' => '2024-02-03'],
        ]], JSON_UNESCAPED_SLASHES);
        $mark = impfed_mark();
        $preview = impfed_preview($owner, 'shared.json', 'application/json', (string)$json);
        $result = impfed_confirm($owner, $preview, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0', 'federate' => '1']);
        impfed_expect($result['status'] === 302 && (impfed_post('shared-one')['status'] ?? '') === 'published' && (impfed_post('shared-draft')['status'] ?? '') === 'draft', 'The opt-in import writes two published posts and a draft');
        $since = impfed_since($mark);
        $created = [];
        foreach ($since['events'] as $event) {
            $payload = json_decode((string)$event['payload_json'], true);
            $created[(int)$event['post_id']] = [(string)$event['event_type'], (string)($payload['type'] ?? ''), (string)($payload['object']['url'] ?? '')];
        }
        $expected = [
            (int)(impfed_post('shared-one')['id'] ?? 0) => ['published', 'Create', $GLOBALS['base'] . '/stream/shared-one/'],
            (int)(impfed_post('shared-two')['id'] ?? 0) => ['published', 'Create', $GLOBALS['base'] . '/stream/shared-two/'],
        ];
        ksort($created);
        ksort($expected);
        impfed_expect(count($since['events']) === 2 && $created === $expected, 'Opting in records exactly one Create per published imported Stream Post, and none for the draft');
        $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
        sort($inboxes);
        $expectedInboxes = array_merge($accepted, $accepted);
        sort($expectedInboxes);
        impfed_expect($inboxes === $expectedInboxes && count(array_unique(array_map(static fn(array $row): string => $row['event_id'] . ' ' . $row['inbox_url'], $since['deliveries']))) === 4, 'Each Create is queued once to each accepted inbox and never to the pending follower');
        impfed_expect(!impfed_withheld('shared-one') && !impfed_withheld('shared-draft'), 'Opted-in posts are not withheld');

        $mark = impfed_mark();
        $token = impfed_token(impfed_request('/admin/content.php', $owner)['body']);
        impfed_request('/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'shared-draft.md', 'return' => 'content']);
        $since = impfed_since($mark);
        impfed_expect(count($since['events']) === 1 && (string)$since['events'][0]['event_type'] === 'published' && count($since['deliveries']) === 2, 'A draft from an opted-in import federates when it is published');
    });

    impfed_section('ActivityPub off during an import', static function () use (&$owner): void {
        impfed_set_setting('activitypub_enabled', '0');
        $markdown = "---\ntitle: Quiet import\nslug: quiet-import\nstatus: published\n---\n\nImported while ActivityPub was off.\n";
        $preview = impfed_preview($owner, 'quiet-import.md', 'text/markdown', $markdown);
        impfed_expect(impfed_federate_checkbox($preview['body']) === null, 'With ActivityPub off, the import does not offer the opt-in');
        $mark = impfed_mark();
        impfed_confirm($owner, $preview, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0', 'federate' => '1']);
        impfed_expect(impfed_withheld('quiet-import'), 'A forged opt-in while ActivityPub is off is refused: the post is withheld');
        impfed_set_setting('activitypub_enabled', '1');
        impfed_editor_save($owner, 'published', 'quiet-import.md', 'Edited after ActivityPub was turned on.');
        impfed_nothing_recorded($mark, 'Turning ActivityPub on later and editing that post records nothing');
    });

    impfed_section('Native posts after the imports', static function () use (&$owner, $accepted): void {
        $composer = impfed_request('/admin/stream-composer.php', $owner);
        $mark = impfed_mark();
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        $posted = impfed_request('/admin/quick-post.php', $owner, ['csrf_token' => impfed_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => 'A native post written after the imports.', 'stream_submit_action' => 'publish', 'stream_slug' => 'native-after-import']);
        $native = impfed_post('native-after-import');
        impfed_expect($posted['status'] === 302 && ($native['status'] ?? '') === 'published' && !impfed_withheld('native-after-import'), 'The composer publishes a native post');
        $since = impfed_since($mark);
        $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
        $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
        sort($inboxes);
        impfed_expect(count($since['events']) === 1 && (string)($payload['type'] ?? '') === 'Create' && (int)$since['events'][0]['post_id'] === (int)($native['id'] ?? -1) && $inboxes === $accepted, 'A native post federates exactly as before: one Create, queued once to each accepted inbox');

        $mark = impfed_mark();
        impfed_editor_save($owner, 'published', 'native-after-import.md', 'A native post written after the imports, then edited.');
        $since = impfed_since($mark);
        $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
        impfed_expect(count($since['events']) === 1 && (string)($payload['type'] ?? '') === 'Update' && count($since['deliveries']) === 2, 'Editing the native post records Update, so the editor path is live');
    });

    impfed_section('Markdown Folders refresh of a federated post', static function () use (&$owner, $accepted): void {
        global $temporary;
        // The folder file shares the native post's slug, so the import
        // refreshes that post instead of creating one.
        $write = static function (string $body) use ($temporary): void {
            file_put_contents($temporary . '/_bonumark_stream/content/published/native-after-import.md', "---\ntitle: Native after import\nslug: native-after-import\nstatus: published\n---\n\n" . $body . "\n");
        };
        $write('Refreshed from the private folders without the opt-in.');
        $page = impfed_request('/admin/import-markdown.php', $owner);
        $mark = impfed_mark();
        impfed_request('/admin/import-markdown.php', $owner, ['csrf_token' => impfed_token($page['body']), 'force_import' => '1']);
        impfed_expect(str_contains((string)(impfed_post('native-after-import')['content_body'] ?? ''), 'without the opt-in'), 'Markdown Folders refreshes the federated native post');
        impfed_nothing_recorded($mark, 'Without the opt-in, refreshing a post followers already have records no Update');
        impfed_expect(!impfed_withheld('native-after-import'), 'The refreshed native post is not withheld');

        $write('Refreshed from the private folders with the opt-in.');
        $page = impfed_request('/admin/import-markdown.php', $owner);
        $mark = impfed_mark();
        impfed_request('/admin/import-markdown.php', $owner, ['csrf_token' => impfed_token($page['body']), 'force_import' => '1', 'federate' => '1']);
        $since = impfed_since($mark);
        $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
        $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
        sort($inboxes);
        impfed_expect(count($since['events']) === 1 && (string)($payload['type'] ?? '') === 'Update' && $inboxes === $accepted, 'With the opt-in, refreshing it records one Update for each accepted inbox');
    });

    $events = impfed_events();
    $imported = array_filter($events, static function (array $event): bool {
        $post = $GLOBALS['pdo']->query('SELECT slug FROM `' . $GLOBALS['prefix'] . 'posts` WHERE id = ' . (int)$event['post_id'])->fetchColumn();
        return is_string($post) && preg_match('/^(export-published-|markdown-import|folder-import|quiet-import)/', $post) === 1;
    });
    impfed_expect($imported === [], 'No publication activity exists for any Stream Post an import published without the opt-in (' . count($imported) . ' found)');
    // "Nothing recorded" must come from the decision, not from a handler that
    // failed: every publication transition handler ran cleanly.
    $serverLog = (string)@file_get_contents($temporary . '/http.log');
    impfed_expect(!str_contains($serverLog, 'publication transition handler') && !str_contains($serverLog, 'transition lookup failed'), 'No publication transition handler failed during the run');
} catch (Throwable $e) {
    impfed_expect(false, 'The import federation test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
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
    if (getenv('BMS_IMPORT_FEDERATION_KEEP') !== '1') {
        impfed_remove_tree($temporary);
    } else {
        fwrite(STDOUT, 'Kept ' . $temporary . "\n");
    }
}

fwrite(STDOUT, "\nImport federation test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
