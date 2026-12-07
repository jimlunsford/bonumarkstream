<?php
/**
 * Upgrade regression test for migration 0031 (Stream Posts published before
 * ActivityPub was enabled, #74).
 *
 * Builds a disposable install whose database is complete through 0030 and
 * seeds it like a site that has run ActivityPub for months: a post followers
 * have, a federated post since moved to drafts, posts published before
 * ActivityPub was enabled (published, moved back to drafts, and in Trash,
 * one of them without a stored publication time), a post with only
 * observed-era events, a scheduled post the scheduler published without
 * federating, a post an import already withheld, a draft and a scheduled post
 * that were never published, a Page, and a trashed draft. It then upgrades
 * through the owner-run migration helper and checks that:
 *
 * - 0031 is the only pending migration, and afterwards none is;
 * - exactly the never-federated posts that were ever published are withheld;
 * - no other post value and no ActivityPub value changes, and nothing is
 *   queued for followers during the upgrade;
 * - a repeated run, a run after an interrupted attempt, and a run after an
 *   attempt whose update was lost all end in the same state;
 * - afterwards, with ActivityPub on, the withheld posts send nothing when
 *   edited, republished, or restored, a never-published draft and a
 *   federated post moved to drafts send Create when published, a federated
 *   post sends Update when edited, and Send to Followers as New Post sends
 *   one Create.
 *
 * Later migrations are left out of the disposable copy, so 0031 runs alone.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_upgrade31_ci_* tables are created
 * and removed.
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

$source = dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/bms-upgrade31-' . bin2hex(random_bytes(6));
$prefix = 'bms_upgrade31_ci_' . bin2hex(random_bytes(4)) . '_';
$pdo = null;
$checks = 0;
$failures = [];
const BMS_UP31_MIGRATION = '0031_posts_published_before_activitypub';

function bms_up31_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

function bms_up31_columns(string $table): array
{
    global $pdo, $prefix;
    return array_map(static fn(array $row): string => (string)$row['Field'], $pdo->query('SHOW COLUMNS FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC));
}

/** Rows keyed by id, limited to the given columns. */
function bms_up31_rows(string $table, array $columns): array
{
    global $pdo, $prefix;
    $rows = [];
    foreach ($pdo->query('SELECT `' . implode('`, `', $columns) . '` FROM `' . $prefix . $table . '` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int)$row['id']] = $row;
    }
    return $rows;
}

/** @return array<string,int> slug => federation_withheld */
function bms_up31_flags(): array
{
    global $pdo, $prefix;
    $flags = [];
    foreach ($pdo->query('SELECT slug, federation_withheld FROM `' . $prefix . 'posts` ORDER BY slug')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $flags[(string)$row['slug']] = (int)$row['federation_withheld'];
    }
    return $flags;
}

function bms_up31_helper(string $root): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.7 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

/** Run one content action inside the install's own application code. */
function bms_up31_fixture(string $root, string $command, string $slug): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/up31-fixture.php') . ' ' . escapeshellarg($command) . ' ' . escapeshellarg($slug) . ' 2>&1', $output, $code);
    $decoded = json_decode(implode("\n", $output), true);
    if ($code !== 0 || !is_array($decoded)) {
        throw new RuntimeException('Fixture ' . $command . ' ' . $slug . ' failed: ' . implode("\n", $output));
    }
    return $decoded;
}

function bms_up31_activity_mark(): array
{
    global $pdo, $prefix;
    return [
        'event' => (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM `' . $prefix . 'activitypub_publication_events`')->fetchColumn(),
        'delivery' => (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM `' . $prefix . 'activitypub_deliveries`')->fetchColumn(),
    ];
}

/** Activity types and delivery count recorded since $mark. */
function bms_up31_since(array $mark): array
{
    global $pdo, $prefix;
    $types = [];
    foreach ($pdo->query('SELECT payload_json, event_type FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' AND id > " . (int)$mark['event'] . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $types[] = (string)(json_decode((string)$row['payload_json'], true)['type'] ?? $row['event_type']);
    }
    $deliveries = (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'activitypub_deliveries` WHERE id > ' . (int)$mark['delivery'])->fetchColumn();
    return ['types' => $types, 'deliveries' => $deliveries];
}

/** Run a content action and check exactly what it recorded for the follower. */
function bms_up31_action(string $root, string $command, string $slug, array $expectedTypes, string $label): void
{
    $mark = bms_up31_activity_mark();
    bms_up31_fixture($root, $command, $slug);
    $since = bms_up31_since($mark);
    bms_up31_expect($since['types'] === $expectedTypes && $since['deliveries'] === count($expectedTypes), $label . ' (' . ($since['types'] === [] ? 'nothing' : implode(', ', $since['types'])) . ', ' . $since['deliveries'] . ' deliveries)');
}

function bms_up31_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

const BMS_UP31_FIXTURE = <<<'PHP'
<?php
// Runs inside the disposable install with the upgraded application code.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/_bonumark_stream/app/renderer.php';
$command = (string)($argv[1] ?? '');
$slug = (string)($argv[2] ?? '');
$post = bms_db()->prepare('SELECT id, status FROM ' . bms_table('posts') . ' WHERE slug = :slug LIMIT 1');
$post->execute(['slug' => $slug]);
$row = $post->fetch();
if (!is_array($row)) {
    fwrite(STDERR, "Post not found.\n");
    exit(1);
}
switch ($command) {
    case 'edit':
        $page = bms_find_database_content_by_markdown_path('published', $slug . '.md');
        bms_update_stream_post_body($page, 'Edited after the upgrade: ' . $slug . '.');
        break;
    case 'publish':
        bms_publish_file($slug . '.md');
        break;
    case 'restore':
        $trash = bms_db()->prepare('SELECT id FROM ' . bms_table('trash') . ' WHERE post_id = :post_id ORDER BY id DESC LIMIT 1');
        $trash->execute(['post_id' => (int)$row['id']]);
        bms_restore_trash_item((int)$trash->fetchColumn());
        break;
    case 'send':
        bms_activitypub_send_post_as_new((int)$row['id']);
        break;
    default:
        fwrite(STDERR, "Unknown fixture command.\n");
        exit(2);
}
$after = bms_db()->prepare('SELECT status FROM ' . bms_table('posts') . ' WHERE id = :id');
$after->execute(['id' => (int)$row['id']]);
echo json_encode(['status' => (string)$after->fetchColumn()]);
PHP;

try {
    mkdir($temporary, 0700);
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
        return !$file->isLink()
            && !in_array($relative, [
                '.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock',
                '_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups', '_bonumark_stream/imports',
                'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $temporary . substr($file->getPathname(), strlen($source));
        $file->isDir() ? mkdir($target, 0700, true) : copy($file->getPathname(), $target);
    }
    // The package under test ends at 0031.
    foreach (array_merge(glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [], glob($temporary . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(BMS_UP31_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    foreach (['media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    file_put_contents($temporary . '/up31-fixture.php', BMS_UP31_FIXTURE);
    $config = [
        'site_name' => 'Upgrade 0031 Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => 'https://upgrade31.example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '1', 'pwa_enabled' => '0', 'mail_transport' => 'disabled',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');
    require $temporary . '/_bonumark_stream/app/database.php';
    $pdo = bms_db();
    bms_database_require_supported($pdo);
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    // A database complete through 0030, recorded in the ledger as the
    // installer and earlier upgrades leave it.
    $migrationFiles = glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [];
    sort($migrationFiles);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
    foreach ($migrationFiles as $file) {
        $name = basename($file, '.php');
        if (strcmp($name, BMS_UP31_MIGRATION) >= 0) {
            continue;
        }
        foreach (bms_migration_statements($name, $file) as $statement) {
            bms_exec_migration_statement($pdo, $statement, $prefix);
        }
        $ledger->execute([$name]);
    }
    // The PHP steps, which the runner runs after every SQL migration.
    foreach (bms_migration_step_files() as $name => $file) {
        bms_run_migration_step($pdo, $prefix, $name, $file);
    }
    bms_up31_expect(in_array('federation_withheld', bms_up31_columns('posts'), true) && bms_pending_migration_names($pdo) === [BMS_UP31_MIGRATION], 'The fixture starts complete through 0030 with only 0031 pending');

    // Content as a site that has run ActivityPub for months stores it.
    $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $setting->execute([$key, $value]);
        }
    }
    $setting->execute(['stream_published_at_utc_cutover', '2025-01-01 00:00:00']);
    $pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', 'unused', 'admin', 'active', '2025-01-01 00:00:00', '2025-01-01 00:00:00')");
    $ownerId = (int)$pdo->lastInsertId();
    $post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, scheduled_at, content_hash, is_pinned, pinned_at, created_at, updated_at, published_at, federation_withheld) VALUES (?, ?, ?, ?, ?, '', ?, '{}', ?, ?, ?, '2025-06-01', ?, ?, 0, NULL, '2025-06-01 08:00:00', '2025-06-02 08:00:00', ?, ?)");
    $future = gmdate('Y-m-d H:i:s', time() + 86400 * 30);
    // slug => [status, type, published_at, scheduled_at, withheld before, withheld after]
    $seed = [
        'federated-live' => ['published', 'stream', '2025-09-01 08:00:00', null, 0, 0],
        'federated-unpublished' => ['draft', 'stream', '2025-09-02 08:00:00', null, 0, 0],
        'preap-published' => ['published', 'stream', '2025-03-01 08:00:00', null, 0, 1],
        'preap-draft' => ['draft', 'stream', '2025-03-02 08:00:00', null, 0, 1],
        'preap-trash' => ['trash', 'stream', '2025-03-03 08:00:00', null, 0, 1],
        'legacy-trash' => ['trash', 'stream', null, null, 0, 1],
        'observed-only' => ['published', 'stream', '2025-04-01 08:00:00', null, 0, 1],
        'cron-missed' => ['published', 'stream', '2025-10-01 08:00:00', '2025-10-01 08:00:00', 0, 1],
        'imported-withheld' => ['published', 'stream', '2024-05-01 08:00:00', null, 1, 1],
        'never-published-draft' => ['draft', 'stream', null, null, 0, 0],
        'scheduled-future' => ['scheduled', 'stream', null, $future, 0, 0],
        'trashed-draft' => ['trash', 'stream', null, null, 0, 0],
        'about' => ['published', 'page', '2025-02-01 08:00:00', null, 0, 0],
    ];
    $ids = [];
    $expected = [];
    foreach ($seed as $slug => [$status, $type, $publishedAt, $scheduledAt, $withheld, $after]) {
        $body = 'Seeded post: ' . $slug . '.';
        $section = $type === 'page' ? 'pages/published' : ['published' => 'published', 'draft' => 'drafts', 'scheduled' => 'scheduled', 'trash' => 'trash'][$status];
        $path = 'content/' . $section . '/' . ($status === 'trash' ? '20250701-080000-' . ($slug === 'trashed-draft' ? 'draft' : 'published') . '-' : '') . $slug . '.md';
        $post->execute([$ownerId, ucfirst(str_replace('-', ' ', $slug)), $slug, $status, $type, $body, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream', $path, $scheduledAt, hash('sha256', $body), $publishedAt, $withheld]);
        $ids[$slug] = (int)$pdo->lastInsertId();
        $expected[$slug] = $after;
    }
    ksort($expected);
    $trash = $pdo->prepare('INSERT INTO `' . $prefix . "trash` (post_id, title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'stream', ?, '{}', 'database', ?, ?, ?, '2025-07-01 08:00:00')");
    foreach (['preap-trash' => 'published', 'legacy-trash' => 'published', 'trashed-draft' => 'draft'] as $slug => $originalStatus) {
        $trashFile = '20250701-080000-' . $originalStatus . '-' . $slug . '.md';
        $body = 'Seeded post: ' . $slug . '.';
        $trash->execute([$ids[$slug], ucfirst(str_replace('-', ' ', $slug)), $slug, $originalStatus, $slug . '.md', $trashFile, 'content/trash/' . $trashFile, $body, hash('sha256', $body), $ownerId, $ownerId]);
    }

    // Publication history: a live generation, a retired one, and an
    // observation recorded before delivery existed.
    $object = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_local_objects` (post_id, object_uri, object_type, content_hash, last_object_json, last_human_url, publication_generation, transition_sequence, published_at, updated_at, deleted_at, created_at) VALUES (?, ?, 'Note', ?, ?, ?, 1, ?, '2025-09-01 08:00:00', '2025-09-01 08:00:00', ?, '2025-09-01 08:00:00')");
    $event = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_publication_events` (post_id, publication_generation, object_uri, event_type, activity_uri, source, content_hash, state_json, payload_json, transition_fingerprint, status, created_at, processed_at) VALUES (?, ?, ?, ?, ?, 'database_upsert', '', '{}', ?, ?, ?, '2025-09-01 08:00:00', '2025-09-01 08:00:01')");
    foreach (['federated-live' => null, 'federated-unpublished' => '2025-09-03 08:00:00'] as $slug => $deletedAt) {
        $objectUri = 'https://upgrade31.example.test/activitypub/objects/' . $ids[$slug];
        $object->execute([$ids[$slug], $objectUri, hash('sha256', 'Seeded post: ' . $slug . '.'), json_encode(['id' => $objectUri, 'type' => 'Note']), 'https://upgrade31.example.test/stream/' . $slug . '/', $deletedAt === null ? 1 : 2, $deletedAt]);
        $event->execute([$ids[$slug], 1, $objectUri, 'published', 'https://upgrade31.example.test/activitypub/activities/create/' . $ids[$slug], json_encode(['type' => 'Create', 'object' => ['id' => $objectUri]]), hash('sha256', $slug . 'create'), 'completed']);
        if ($deletedAt !== null) {
            $event->execute([$ids[$slug], 1, $objectUri, 'unpublished', 'https://upgrade31.example.test/activitypub/activities/delete/' . $ids[$slug], json_encode(['type' => 'Delete', 'object' => $objectUri]), hash('sha256', $slug . 'delete'), 'completed']);
        }
    }
    $event->execute([$ids['observed-only'], 0, null, 'published', null, null, hash('sha256', 'observed'), 'observed']);
    $pdo->exec('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES ('https://follower.fixture.test/users/fay', 'Person', 'fay', 'Fay', 'https://follower.fixture.test/users/fay/inbox', NULL, 'https://follower.fixture.test/users/fay#main-key', 'fixture', 'https://follower.fixture.test/users/fay', '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, 'https://follower.fixture.test/users/fay', 'https://follower.fixture.test/follows/1', 0, 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
        ->execute([(int)$pdo->lastInsertId()]);

    $postColumns = array_values(array_diff(bms_up31_columns('posts'), ['federation_withheld']));
    $snapshot = static fn(): array => [
        'posts' => bms_up31_rows('posts', $postColumns),
        'trash' => bms_up31_rows('trash', bms_up31_columns('trash')),
        'local_objects' => bms_up31_rows('activitypub_local_objects', bms_up31_columns('activitypub_local_objects')),
        'events' => bms_up31_rows('activitypub_publication_events', bms_up31_columns('activitypub_publication_events')),
        'deliveries' => bms_up31_rows('activitypub_deliveries', bms_up31_columns('activitypub_deliveries')),
    ];
    $before = $snapshot();
    $flagsBefore = bms_up31_flags();

    $run = bms_up31_helper($temporary);
    bms_up31_expect($run['code'] === 0 && str_contains($run['output'], BMS_UP31_MIGRATION), 'The owner-run migration helper applies 0031');
    if ($run['code'] !== 0) {
        fwrite(STDOUT, $run['output'] . "\n");
    }
    bms_up31_expect(bms_pending_migration_names($pdo) === [], 'No migration is pending afterwards');
    $flags = bms_up31_flags();
    bms_up31_expect($flags === $expected, 'Exactly the never-federated posts that were ever published are withheld: ' . implode(', ', array_keys(array_filter($flags))));
    foreach ($expected as $slug => $value) {
        if (($flags[$slug] ?? -1) !== $value) {
            fwrite(STDOUT, '  ' . $slug . ': expected ' . $value . ', found ' . ($flags[$slug] ?? 'missing') . "\n");
        }
    }
    bms_up31_expect($snapshot() === $before, 'No other post, Trash, or ActivityPub value changes, and nothing is queued for followers during the upgrade');
    bms_up31_expect($before['deliveries'] === [], 'The upgraded site has no delivery queued');

    $again = bms_up31_helper($temporary);
    bms_up31_expect($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0') && bms_up31_flags() === $expected, 'Running the helper again finds nothing to do and changes nothing');

    // An interrupted attempt: the update ran, but the ledger row was never
    // written. The next run completes and records 0031.
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP31_MIGRATION]);
    $resume = bms_up31_helper($temporary);
    bms_up31_expect($resume['code'] === 0 && str_contains($resume['output'], BMS_UP31_MIGRATION) && bms_pending_migration_names($pdo) === [] && bms_up31_flags() === $expected, 'After an interrupted attempt, the helper resumes and ends in the same state');

    // An attempt whose update never committed: the next run applies it.
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP31_MIGRATION]);
    $reset = $pdo->prepare('UPDATE `' . $prefix . 'posts` SET federation_withheld = ? WHERE slug = ?');
    foreach ($flagsBefore as $slug => $value) {
        $reset->execute([$value, $slug]);
    }
    $retry = bms_up31_helper($temporary);
    bms_up31_expect($retry['code'] === 0 && bms_pending_migration_names($pdo) === [] && bms_up31_flags() === $expected && $snapshot() === $before, 'After an attempt whose update was lost, the helper ends in the same state');

    // After the upgrade, with ActivityPub on and one accepted follower.
    bms_up31_action($temporary, 'edit', 'federated-live', ['Update'], 'Editing the post followers have records Update');
    bms_up31_action($temporary, 'edit', 'preap-published', [], 'Editing a post published before ActivityPub records nothing');
    bms_up31_action($temporary, 'edit', 'cron-missed', [], 'Editing a scheduled post that was published without federating records nothing');
    bms_up31_action($temporary, 'publish', 'preap-draft', [], 'Republishing a post moved to drafts before ActivityPub records nothing');
    bms_up31_action($temporary, 'restore', 'preap-trash', [], 'Restoring a post trashed before ActivityPub records nothing');
    bms_up31_action($temporary, 'restore', 'legacy-trash', [], 'Restoring a trashed post without a stored publication time records nothing');
    bms_up31_action($temporary, 'edit', 'imported-withheld', [], 'Editing a post an import withheld records nothing');
    bms_up31_action($temporary, 'publish', 'never-published-draft', ['Create'], 'Publishing a draft that was never published records Create');
    bms_up31_action($temporary, 'publish', 'federated-unpublished', ['Create'], 'Republishing a federated post that was moved to drafts records Create, as before');
    bms_up31_action($temporary, 'send', 'observed-only', ['Create'], 'Send to Followers as New Post records one Create');
    bms_up31_action($temporary, 'edit', 'observed-only', ['Update'], 'After it was sent, editing it records Update');
    $statuses = $pdo->query('SELECT slug, status FROM `' . $prefix . "posts` WHERE slug IN ('preap-draft', 'preap-trash', 'legacy-trash')")->fetchAll(PDO::FETCH_KEY_PAIR);
    ksort($statuses);
    bms_up31_expect($statuses === ['legacy-trash' => 'published', 'preap-draft' => 'published', 'preap-trash' => 'published'], 'The republished and restored posts are published');
} catch (Throwable $e) {
    bms_up31_expect(false, 'The 0031 upgrade test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($prefix . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    }
    bms_up31_remove_tree($temporary);
}

fwrite(STDOUT, "\nMigration 0031 upgrade test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
