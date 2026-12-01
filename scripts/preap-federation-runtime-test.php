<?php
/**
 * Regression test for Stream Posts published before ActivityPub was enabled
 * (#74).
 *
 * A disposable install starts with ActivityPub off and local fixture
 * followers: two accepted followers share one inbox, a third has its own, and
 * a fourth is still pending. Nothing leaves the machine. Federation work is
 * only recorded and queued in the database; no delivery worker runs.
 *
 * Every step goes through the real Admin screens over loopback HTTP:
 *
 * - Posts published while ActivityPub is off, then edited (full editor and
 *   Quick edit), unpublished, republished, trashed, and restored after it is
 *   turned on, record no Create, Update, or Delete. So do posts moved to
 *   drafts or to Trash before it was turned on and republished or restored
 *   after, and a post published while ActivityPub was paused.
 * - A draft written while ActivityPub was off federates when it is first
 *   published.
 * - The editor marks a never-federated post and offers "Send to Followers as
 *   New Post", which records exactly one Create for each accepted inbox and
 *   no second one when repeated. The post then federates normally.
 * - A post published while ActivityPub is on federates exactly as before:
 *   Create, Update (editor and Quick edit), Delete when unpublished, Create
 *   when republished, Delete when trashed, and Create when restored.
 * - With ActivityPub off, the editor offers no send action and a forged one
 *   records nothing.
 *
 * BMS_PREAP_FEDERATION_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit; never an installed
 * site. Every check is reported, so a run against an older tree shows what
 * it federates.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_preap_ci_* tables are created and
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

$source = (string)getenv('BMS_PREAP_FEDERATION_TEST_SOURCE') ?: dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/bms-preap-federation-' . bin2hex(random_bytes(6));
$prefix = 'bms_preap_ci_' . bin2hex(random_bytes(4)) . '_';
$process = null;
$pdo = null;
$base = '';
$checks = 0;
$failures = [];
const PREAP_PASSWORD = 'Pre-ActivityPub-Owner-50!';
const PREAP_SEND_LABEL = 'Send to Followers as New Post';
const PREAP_NOTE = 'Not sent to your fediverse followers.';

function preap_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

/** Run one section; an unexpected exception is reported as one failure. */
function preap_section(string $label, callable $callback): void
{
    fwrite(STDOUT, "\n== {$label}\n");
    try {
        $callback();
    } catch (Throwable $e) {
        preap_expect(false, $label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
}

function preap_remove_tree(string $path): void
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
function preap_request(string $path, array &$cookies, ?array $form = null, int $timeout = 60): array
{
    global $base;
    $headers = ['User-Agent: Bonumark Pre-ActivityPub Regression', 'Connection: close'];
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
    preg_match('/\s(\d{3})\s/', $responseHeaders[0], $status);
    $location = '';
    foreach ($responseHeaders as $header) {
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

function preap_token(string $html): string
{
    if (!preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

/** Every named field of the first form that contains $marker, as a browser submits it. */
function preap_form_fields(string $html, string $marker): array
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

function preap_editor_path(string $type, string $file): string
{
    return '/admin/edit.php?type=' . rawurlencode($type) . '&file=' . rawurlencode($file);
}

/** Change a Stream Post's body through the full Admin editor and save it in place. */
function preap_editor_save(array &$cookies, string $type, string $file, string $body): array
{
    $path = preap_editor_path($type, $file);
    $editor = preap_request($path, $cookies);
    if ($editor['status'] !== 200) {
        throw new RuntimeException('The editor did not open for ' . $file . ' (HTTP ' . $editor['status'] . ').');
    }
    $fields = preap_form_fields($editor['body'], 'name="body_markdown"');
    $fields['body_markdown'] = $body;
    $fields['stream_submit_action'] = 'save';
    return preap_request($path, $cookies, $fields);
}

/** Write a Stream Post with the stream composer, published or as a draft. */
function preap_compose(array &$cookies, string $slug, string $body, string $action = 'publish'): array
{
    $composer = preap_request('/admin/stream-composer.php', $cookies);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    return preap_request('/admin/quick-post.php', $cookies, ['csrf_token' => preap_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => $body, 'stream_submit_action' => $action, 'stream_slug' => $slug]);
}

/** Change a published post's body with Quick edit on the public stream. */
function preap_quick_edit(array &$cookies, string $file, string $body): array
{
    $stream = preap_request('/', $cookies);
    return preap_request('/admin/stream-quick-edit.php', $cookies, ['csrf_token' => preap_token($stream['body']), 'file' => $file, 'body' => $body]);
}

/** A CSRF token from an Admin screen that posts to the content actions. */
function preap_admin_token(array &$cookies): string
{
    return preap_token(preap_request('/admin/content.php', $cookies)['body']);
}

function preap_trash_id(int $postId): int
{
    global $pdo, $prefix;
    return (int)$pdo->query('SELECT id FROM `' . $prefix . 'trash` WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
}

function preap_post(string $slug): array
{
    global $pdo, $prefix;
    $stmt = $pdo->prepare('SELECT * FROM `' . $prefix . 'posts` WHERE slug = ? ORDER BY id ASC LIMIT 1');
    $stmt->execute([$slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

/** True only when the post exists and is stored withheld from federation. */
function preap_withheld(string $slug): bool
{
    $post = preap_post($slug);
    return $post !== [] && (int)($post['federation_withheld'] ?? 0) === 1;
}

/** Publication activity recorded for delivery: never the completed observations. */
function preap_events(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, post_id, event_type, status, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' ORDER BY id ASC");
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

function preap_deliveries(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT id, delivery_type, event_id, inbox_url, activity_uri FROM `' . $prefix . 'activitypub_deliveries` ORDER BY id ASC');
    return $rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [];
}

function preap_mark(): array
{
    $events = preap_events();
    $deliveries = preap_deliveries();
    return ['event' => $events === [] ? 0 : (int)end($events)['id'], 'delivery' => $deliveries === [] ? 0 : (int)end($deliveries)['id']];
}

/** @return array{events:list<array<string,mixed>>,deliveries:list<array<string,mixed>>} */
function preap_since(array $mark): array
{
    return [
        'events' => array_values(array_filter(preap_events(), static fn(array $row): bool => (int)$row['id'] > $mark['event'])),
        'deliveries' => array_values(array_filter(preap_deliveries(), static fn(array $row): bool => (int)$row['id'] > $mark['delivery'])),
    ];
}

function preap_nothing_recorded(array $mark, string $label): void
{
    $since = preap_since($mark);
    $types = array_map(static fn(array $row): string => (string)(json_decode((string)$row['payload_json'], true)['type'] ?? $row['event_type']), $since['events']);
    preap_expect($since['events'] === [] && $since['deliveries'] === [], $label . ' (' . count($since['events']) . ' publication activities' . ($types !== [] ? ': ' . implode(', ', $types) : '') . ', ' . count($since['deliveries']) . ' deliveries)');
}

/** Exactly one activity of $type for $postId since $mark, queued once to each accepted inbox. */
function preap_one_activity(array $mark, int $postId, string $type, array $accepted, string $label): void
{
    $since = preap_since($mark);
    $payload = json_decode((string)($since['events'][0]['payload_json'] ?? ''), true);
    $inboxes = array_map(static fn(array $row): string => (string)$row['inbox_url'], $since['deliveries']);
    sort($inboxes);
    $types = array_map(static fn(array $row): string => (string)(json_decode((string)$row['payload_json'], true)['type'] ?? $row['event_type']), $since['events']);
    preap_expect($postId > 0 && count($since['events']) === 1 && (int)$since['events'][0]['post_id'] === $postId
        && (string)($payload['type'] ?? '') === $type && $inboxes === $accepted,
        $label . ' (' . count($since['events']) . ' publication activities' . ($types !== [] ? ': ' . implode(', ', $types) : '') . ', ' . count($since['deliveries']) . ' deliveries)');
}

function preap_set_setting(string $key, string $value): void
{
    global $pdo, $prefix;
    $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/** The editor's send action form, or '' when the editor does not offer it. */
function preap_send_form(string $html): string
{
    return preg_match('#<form id="send-to-followers-action-form".*?</form>#s', $html, $match) === 1 ? $match[0] : '';
}

/** Run a fixture command inside the install's own application code. */
function preap_fixture(string $command, array $arguments = []): array
{
    global $temporary;
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $temporary . '/preap-fixture.php', $command, json_encode($arguments)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temporary);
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

const PREAP_FIXTURE = <<<'PHP'
<?php
// Disposable pre-ActivityPub fixture. Runs only inside a temporary install.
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
                '_bonumark_stream/imports', '_bonumark_stream/content', 'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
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
    file_put_contents($temporary . '/preap-fixture.php', PREAP_FIXTURE);

    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'Pre-ActivityPub Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        // The site starts as most do: ActivityPub off.
        'activitypub_enabled' => '0', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0',
        'pwa_enabled' => '0', 'mail_transport' => 'disabled', 'remote_media_import_enabled' => '0',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');

    $installed = preap_fixture('install', ['password' => PREAP_PASSWORD]);
    preap_fixture('followers');
    $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+00:00'");

    $environment = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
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
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $installed['database'] . "\nSource: " . $source . "\n");

    $owner = [];
    $login = preap_request('/admin/login.php', $owner);
    $signedIn = preap_request('/admin/login.php', $owner, ['csrf_token' => preap_token($login['body']), 'username' => 'owner', 'password' => PREAP_PASSWORD]);
    if ($signedIn['status'] !== 302) {
        throw new RuntimeException('The fixture owner could not sign in.');
    }
    $accepted = ['https://alpha.fixture.test/inbox', 'https://charlie.fixture.test/users/cy/inbox'];
    $before = ['before-edit', 'before-quick', 'before-unpublish', 'before-trash', 'before-drafted', 'before-trashed', 'before-send'];
    preap_expect(preap_events() === [] && preap_deliveries() === [], 'The fixture starts with ActivityPub off, three accepted fixture followers, and no federation work');

    // ------------------------------------------------------------------
    preap_section('Posts written while ActivityPub is off', static function () use (&$owner, $before): void {
        foreach ($before as $slug) {
            preap_compose($owner, $slug, 'Published before ActivityPub was turned on: ' . $slug . '.');
        }
        preap_compose($owner, 'draft-before', 'A draft written before ActivityPub was turned on.', 'draft');
        $published = array_filter($before, static fn(string $slug): bool => (preap_post($slug)['status'] ?? '') === 'published');
        preap_expect(count($published) === count($before) && (preap_post('draft-before')['status'] ?? '') === 'draft', 'The composer publishes seven posts and saves one draft while ActivityPub is off');

        $token = preap_admin_token($owner);
        preap_request('/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'before-drafted.md']);
        preap_request('/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'before-trashed.md']);
        preap_expect((preap_post('before-drafted')['status'] ?? '') === 'draft' && (preap_post('before-trashed')['status'] ?? '') === 'trash', 'Before ActivityPub is turned on, one post moves back to drafts and one to Trash');
        preap_expect(preap_events() === [] && preap_deliveries() === [], 'Nothing is recorded for followers while ActivityPub is off');
        $withheld = array_filter($before, 'preap_withheld');
        preap_expect(count($withheld) === count($before), 'Every post published while ActivityPub is off is stored withheld from federation (' . count($withheld) . ' of ' . count($before) . ')');
        preap_expect(preap_post('draft-before') !== [] && !preap_withheld('draft-before'), 'The draft that was never published is not withheld');

        $editor = preap_request(preap_editor_path('published', 'before-edit.md'), $owner);
        preap_expect($editor['status'] === 200 && !str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) === '' && !str_contains($editor['body'], PREAP_SEND_LABEL), 'With ActivityPub off, the editor shows no federation note and no send action');
    });

    preap_set_setting('activitypub_enabled', '1');

    preap_section('Never-federated posts after ActivityPub is turned on', static function () use (&$owner, $before): void {
        $editor = preap_request(preap_editor_path('published', 'before-edit.md'), $owner);
        preap_expect($editor['status'] === 200 && str_contains($editor['body'], PREAP_NOTE) && str_contains($editor['body'], PREAP_SEND_LABEL) && preap_send_form($editor['body']) !== '', 'The editor marks a post published before ActivityPub as not sent to followers and offers ' . PREAP_SEND_LABEL);

        $mark = preap_mark();
        $saved = preap_editor_save($owner, 'published', 'before-edit.md', 'Published before ActivityPub, then edited in the full editor.');
        preap_expect($saved['status'] === 302 && str_contains((string)(preap_post('before-edit')['content_body'] ?? ''), 'edited in the full editor'), 'The full editor saves an edit to a post published before ActivityPub');
        preap_nothing_recorded($mark, 'Editing it in the full editor records no Create, Update, or Delete');

        $mark = preap_mark();
        $quick = preap_quick_edit($owner, 'before-quick.md', 'Published before ActivityPub, then quick-edited.');
        preap_expect($quick['status'] === 200 && str_contains((string)(preap_post('before-quick')['content_body'] ?? ''), 'quick-edited'), 'Quick edit saves a post published before ActivityPub');
        preap_nothing_recorded($mark, 'Quick edit of it records nothing');

        $token = preap_admin_token($owner);
        $mark = preap_mark();
        preap_request('/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'before-unpublish.md']);
        preap_expect((preap_post('before-unpublish')['status'] ?? '') === 'draft', 'A post published before ActivityPub moves back to drafts');
        preap_nothing_recorded($mark, 'Unpublishing it records no Delete');
        $mark = preap_mark();
        preap_request('/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'before-unpublish.md', 'return' => 'content']);
        preap_expect((preap_post('before-unpublish')['status'] ?? '') === 'published', 'It republishes');
        preap_nothing_recorded($mark, 'Republishing it records no Create');

        $mark = preap_mark();
        preap_request('/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'before-trash.md']);
        preap_expect((preap_post('before-trash')['status'] ?? '') === 'trash', 'A post published before ActivityPub moves to Trash');
        preap_nothing_recorded($mark, 'Trashing it records no Delete');
        $mark = preap_mark();
        preap_request('/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => preap_trash_id((int)(preap_post('before-trash')['id'] ?? 0))]);
        preap_expect((preap_post('before-trash')['status'] ?? '') === 'published', 'It is restored from Trash, published');
        preap_nothing_recorded($mark, 'Restoring it records no Create');

        $mark = preap_mark();
        preap_request('/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => preap_trash_id((int)(preap_post('before-trashed')['id'] ?? 0))]);
        preap_expect((preap_post('before-trashed')['status'] ?? '') === 'published', 'A post trashed before ActivityPub was turned on is restored, published');
        preap_nothing_recorded($mark, 'Restoring it records no Create');

        $mark = preap_mark();
        preap_request('/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'before-drafted.md', 'return' => 'content']);
        preap_expect((preap_post('before-drafted')['status'] ?? '') === 'published', 'A post moved to drafts before ActivityPub was turned on republishes');
        preap_nothing_recorded($mark, 'Republishing it records no Create');

        $editor = preap_request(preap_editor_path('published', 'before-drafted.md'), $owner);
        preap_expect(str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) !== '', 'After republishing, the editor still marks it as not sent and offers the send action');
    });

    preap_section('A draft first published after ActivityPub is turned on', static function () use (&$owner, $accepted): void {
        $token = preap_admin_token($owner);
        $mark = preap_mark();
        preap_request('/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'draft-before.md', 'return' => 'content']);
        preap_expect((preap_post('draft-before')['status'] ?? '') === 'published' && !preap_withheld('draft-before'), 'The draft written while ActivityPub was off publishes');
        preap_one_activity($mark, (int)(preap_post('draft-before')['id'] ?? 0), 'Create', $accepted, 'Its first publication records exactly one Create, queued once to each accepted inbox');
    });

    preap_section('Send to Followers as New Post', static function () use (&$owner, $accepted): void {
        $editor = preap_request(preap_editor_path('published', 'before-send.md'), $owner);
        $form = preap_send_form($editor['body']);
        preap_expect($form !== '' && str_contains($form, 'send-to-followers.php'), 'The editor offers the send action for a post published before ActivityPub');
        $fields = ['csrf_token' => preap_token($editor['body']), 'file' => 'before-send.md'];

        $mark = preap_mark();
        $sent = preap_request('/admin/send-to-followers.php', $owner, $fields);
        preap_expect($sent['status'] === 302 && !preap_withheld('before-send'), 'Sending it as a new post clears its withheld state');
        preap_one_activity($mark, (int)(preap_post('before-send')['id'] ?? 0), 'Create', $accepted, 'Send to Followers as New Post records exactly one Create, queued once to each accepted inbox');

        $after = preap_request(preap_editor_path('published', 'before-send.md'), $owner);
        preap_expect(str_contains($after['body'], 'is queued for your fediverse followers as a new post') && !str_contains($after['body'], PREAP_NOTE) && preap_send_form($after['body']) === '', 'The editor confirms the send and no longer marks the post or offers the action');

        $mark = preap_mark();
        preap_request('/admin/send-to-followers.php', $owner, $fields);
        preap_nothing_recorded($mark, 'Sending it again records nothing');

        $mark = preap_mark();
        preap_editor_save($owner, 'published', 'before-send.md', 'Sent to followers as new, then edited.');
        preap_one_activity($mark, (int)(preap_post('before-send')['id'] ?? 0), 'Update', $accepted, 'After it was sent, editing it records exactly one Update');

        $mark = preap_mark();
        $forged = preap_request('/admin/send-to-followers.php', $owner, ['csrf_token' => preap_token($editor['body']), 'file' => 'draft-before.md']);
        preap_expect($forged['status'] === 302, 'A send request for a post followers already have is answered');
        preap_nothing_recorded($mark, 'Sending a post followers already have records nothing');
    });

    preap_section('A post published while ActivityPub is paused', static function () use (&$owner): void {
        preap_set_setting('activitypub_paused', '1');
        $mark = preap_mark();
        preap_compose($owner, 'while-paused', 'Published while ActivityPub was paused.');
        preap_expect((preap_post('while-paused')['status'] ?? '') === 'published', 'The composer publishes while ActivityPub is paused');
        preap_nothing_recorded($mark, 'Nothing is recorded while paused');
        preap_set_setting('activitypub_paused', '0');
        $mark = preap_mark();
        preap_editor_save($owner, 'published', 'while-paused.md', 'Published while paused, edited after resuming.');
        preap_nothing_recorded($mark, 'Editing it after ActivityPub resumes records no Create');
    });

    preap_section('Posts already federated behave as before', static function () use (&$owner, $accepted): void {
        $mark = preap_mark();
        $posted = preap_compose($owner, 'native-live', 'Published while ActivityPub is on.');
        $id = (int)(preap_post('native-live')['id'] ?? 0);
        preap_expect($posted['status'] === 302 && (preap_post('native-live')['status'] ?? '') === 'published' && !preap_withheld('native-live'), 'The composer publishes a post while ActivityPub is on');
        preap_one_activity($mark, $id, 'Create', $accepted, 'Publishing it records one Create');

        $editor = preap_request(preap_editor_path('published', 'native-live.md'), $owner);
        preap_expect(!str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) === '', 'The editor neither marks a federated post nor offers the send action');

        $mark = preap_mark();
        preap_editor_save($owner, 'published', 'native-live.md', 'Published while ActivityPub is on, then edited.');
        preap_one_activity($mark, $id, 'Update', $accepted, 'Editing it records one Update');
        $mark = preap_mark();
        preap_quick_edit($owner, 'native-live.md', 'Published while ActivityPub is on, then quick-edited.');
        preap_one_activity($mark, $id, 'Update', $accepted, 'Quick edit records one Update');

        $token = preap_admin_token($owner);
        $mark = preap_mark();
        preap_request('/admin/unpublish.php', $owner, ['csrf_token' => $token, 'file' => 'native-live.md']);
        preap_one_activity($mark, $id, 'Delete', $accepted, 'Moving it to drafts records one Delete');
        $mark = preap_mark();
        preap_request('/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'native-live.md', 'return' => 'content']);
        preap_one_activity($mark, $id, 'Create', $accepted, 'Republishing it records one Create');
        $mark = preap_mark();
        preap_request('/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => 'native-live.md']);
        preap_one_activity($mark, $id, 'Delete', $accepted, 'Trashing it records one Delete');
        $mark = preap_mark();
        preap_request('/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => preap_trash_id($id)]);
        preap_expect((preap_post('native-live')['status'] ?? '') === 'published', 'It is restored from Trash, published');
        preap_one_activity($mark, $id, 'Create', $accepted, 'Restoring it records one Create');
    });

    preap_section('ActivityPub turned off again', static function () use (&$owner): void {
        preap_set_setting('activitypub_enabled', '0');
        $editor = preap_request(preap_editor_path('published', 'before-edit.md'), $owner);
        preap_expect($editor['status'] === 200 && !str_contains($editor['body'], PREAP_NOTE) && preap_send_form($editor['body']) === '', 'With ActivityPub off, the editor shows no note and no send action');
        $mark = preap_mark();
        preap_request('/admin/send-to-followers.php', $owner, ['csrf_token' => preap_token($editor['body']), 'file' => 'before-edit.md']);
        preap_nothing_recorded($mark, 'A forged send request while ActivityPub is off records nothing');
        preap_expect(preap_withheld('before-edit'), 'The post stays withheld');
    });

    $ids = [];
    foreach (['before-edit', 'before-quick', 'before-unpublish', 'before-trash', 'before-drafted', 'before-trashed', 'while-paused'] as $slug) {
        $ids[] = (int)(preap_post($slug)['id'] ?? 0);
    }
    $recorded = array_filter(preap_events(), static fn(array $event): bool => in_array((int)$event['post_id'], $ids, true));
    preap_expect($recorded === [], 'No publication activity exists for any post published while ActivityPub was off or paused, except the one sent as new (' . count($recorded) . ' found)');
    // "Nothing recorded" must come from the decision, not from a handler that
    // failed: every publication transition handler ran cleanly.
    $serverLog = (string)@file_get_contents($temporary . '/http.log');
    preap_expect(!str_contains($serverLog, 'publication transition handler') && !str_contains($serverLog, 'PHP Fatal') && !str_contains($serverLog, 'PHP Warning'), 'No publication transition handler failed and no PHP error was logged during the run');
} catch (Throwable $e) {
    preap_expect(false, 'The pre-ActivityPub federation test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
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
    if ((string)getenv('BMS_PREAP_FEDERATION_TEST_KEEP') !== '1') {
        preap_remove_tree($temporary);
    } else {
        fwrite(STDOUT, 'Kept: ' . $temporary . "\n");
    }
}

fwrite(STDOUT, "\nPre-ActivityPub federation test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
