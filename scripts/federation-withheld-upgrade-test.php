<?php
/**
 * Upgrade regression test for migration 0030 (imported posts withheld from
 * federation).
 *
 * Builds a disposable install whose database is complete through 0029, seeds
 * it the way v0.8.7 stores content with ActivityPub on (a federated native
 * post with its live publication generation, a native draft, a Page, and a
 * post an earlier version imported), and upgrades it through the owner-run
 * migration helper. It checks that 0030 is the only pending migration, that
 * no existing value changes, that every existing post is not withheld, that a
 * repeated run and a run after an interrupted attempt both complete, and that
 * an existing federated post still sends Update after the upgrade.
 *
 * Later migrations are left out of the disposable copy, so 0030 runs alone.
 * scripts/federation-history-upgrade-test.php covers 0031.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_upgrade30_ci_* tables are created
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
$temporary = sys_get_temp_dir() . '/bms-upgrade30-' . bin2hex(random_bytes(6));
$prefix = 'bms_upgrade30_ci_' . bin2hex(random_bytes(4)) . '_';
$pdo = null;
$checks = 0;
$failures = [];
const BMS_UP30_MIGRATION = '0030_imported_posts_federation_withheld';

function bms_up30_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

function bms_up30_columns(string $table): array
{
    global $pdo, $prefix;
    return array_map(static fn(array $row): string => (string)$row['Field'], $pdo->query('SHOW COLUMNS FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC));
}

/** Rows keyed by id, limited to the given columns. */
function bms_up30_rows(string $table, array $columns): array
{
    global $pdo, $prefix;
    $rows = [];
    foreach ($pdo->query('SELECT `' . implode('`, `', $columns) . '` FROM `' . $prefix . $table . '` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int)$row['id']] = $row;
    }
    return $rows;
}

function bms_up30_helper(string $root): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.7 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

function bms_up30_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

const BMS_UP30_FIXTURE = <<<'PHP'
<?php
// Runs inside the disposable install with the upgraded application code.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/_bonumark_stream/app/renderer.php';
$page = bms_find_database_content_by_markdown_path('published', 'native-federated.md');
if (!is_array($page)) {
    fwrite(STDERR, "The federated native post is missing.\n");
    exit(1);
}
bms_update_stream_post_body($page, 'A native post, edited after the upgrade.');
echo json_encode(['ok' => true]);
PHP;

try {
    mkdir($temporary, 0700);
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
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
    // The package under test ends at 0030.
    foreach (array_merge(glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [], glob($temporary . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(BMS_UP30_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    foreach (['media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    file_put_contents($temporary . '/up30-fixture.php', BMS_UP30_FIXTURE);
    $config = [
        'site_name' => 'Upgrade 0030 Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => 'https://upgrade30.example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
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

    // A database complete through 0029, recorded in the ledger as the
    // installer and earlier upgrades leave it.
    $migrationFiles = glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [];
    sort($migrationFiles);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
    foreach ($migrationFiles as $file) {
        $name = basename($file, '.php');
        if ($name === BMS_UP30_MIGRATION) {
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
    bms_up30_expect(!in_array('federation_withheld', bms_up30_columns('posts'), true) && bms_pending_migration_names($pdo) === [BMS_UP30_MIGRATION], 'The fixture starts complete through 0029 with only 0030 pending');

    // Content as v0.8.7 stores it, with ActivityPub on.
    $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $setting->execute([$key, $value]);
        }
    }
    $setting->execute(['stream_published_at_utc_cutover', '2025-01-01 00:00:00']);
    $pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', 'unused', 'admin', 'active', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    $ownerId = (int)$pdo->lastInsertId();
    $post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, is_pinned, pinned_at, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, '', ?, '{}', ?, ?, ?, '2026-02-01', ?, ?, ?, '2026-02-01 08:00:00', '2026-02-02 08:00:00', ?)");
    $seed = [
        ['Native federated', 'native-federated', 'published', 'stream', 'A native post that followers have.', 'content/published/native-federated.md', 1, '2026-02-03 00:00:00', '2026-02-01 08:00:00'],
        ['Native draft', 'native-draft', 'draft', 'stream', 'A native draft.', 'content/drafts/native-draft.md', 0, null, null],
        ['About', 'about', 'published', 'page', 'A page.', 'content/pages/published/about.md', 0, null, '2026-02-01 08:00:00'],
        ['Imported earlier', 'imported-earlier', 'published', 'stream', 'A post an earlier version imported.', 'content/published/imported-earlier.md', 0, null, '2024-05-01 08:00:00'],
    ];
    $ids = [];
    foreach ($seed as [$title, $slug, $status, $type, $body, $path, $pinned, $pinnedAt, $publishedAt]) {
        $post->execute([$ownerId, $title, $slug, $status, $type, $body, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream', $path, hash('sha256', $body), $pinned, $pinnedAt, $publishedAt]);
        $ids[$slug] = (int)$pdo->lastInsertId();
    }
    // The native post's live publication generation and one accepted follower.
    $objectUri = 'https://upgrade30.example.test/activitypub/objects/' . $ids['native-federated'];
    $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_local_objects` (post_id, object_uri, object_type, content_hash, last_object_json, last_human_url, publication_generation, transition_sequence, published_at, updated_at, deleted_at, created_at) VALUES (?, ?, 'Note', ?, ?, 'https://upgrade30.example.test/stream/native-federated/', 1, 1, '2026-02-01 08:00:00', '2026-02-01 08:00:00', NULL, '2026-02-01 08:00:00')")
        ->execute([$ids['native-federated'], $objectUri, hash('sha256', 'A native post that followers have.'), json_encode(['id' => $objectUri, 'type' => 'Note'])]);
    $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_publication_events` (post_id, publication_generation, object_uri, event_type, activity_uri, source, content_hash, state_json, payload_json, transition_fingerprint, status, created_at, processed_at) VALUES (?, 1, ?, 'published', ?, 'database_upsert', '', '{}', ?, ?, 'completed', '2026-02-01 08:00:00', '2026-02-01 08:00:01')")
        ->execute([$ids['native-federated'], $objectUri, 'https://upgrade30.example.test/activitypub/activities/create/' . $ids['native-federated'], json_encode(['type' => 'Create', 'object' => ['id' => $objectUri]]), hash('sha256', 'seed')]);
    $pdo->exec('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES ('https://follower.fixture.test/users/fay', 'Person', 'fay', 'Fay', 'https://follower.fixture.test/users/fay/inbox', NULL, 'https://follower.fixture.test/users/fay#main-key', 'fixture', 'https://follower.fixture.test/users/fay', '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, 'https://follower.fixture.test/users/fay', 'https://follower.fixture.test/follows/1', 0, 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
        ->execute([(int)$pdo->lastInsertId()]);

    $postColumns = bms_up30_columns('posts');
    $before = [
        'posts' => bms_up30_rows('posts', $postColumns),
        'local_objects' => bms_up30_rows('activitypub_local_objects', bms_up30_columns('activitypub_local_objects')),
        'events' => bms_up30_rows('activitypub_publication_events', bms_up30_columns('activitypub_publication_events')),
    ];

    $run = bms_up30_helper($temporary);
    bms_up30_expect($run['code'] === 0 && str_contains($run['output'], BMS_UP30_MIGRATION), 'The owner-run migration helper applies 0030');
    if ($run['code'] !== 0) {
        fwrite(STDOUT, $run['output'] . "\n");
    }
    bms_up30_expect(bms_pending_migration_names($pdo) === [], 'No migration is pending afterwards');
    $column = $pdo->query('SHOW COLUMNS FROM `' . $prefix . "posts` LIKE 'federation_withheld'")->fetch(PDO::FETCH_ASSOC);
    bms_up30_expect(is_array($column) && stripos((string)$column['Type'], 'tinyint') === 0 && (string)$column['Null'] === 'NO' && (string)$column['Default'] === '0', 'posts.federation_withheld exists as NOT NULL DEFAULT 0');
    $after = [
        'posts' => bms_up30_rows('posts', $postColumns),
        'local_objects' => bms_up30_rows('activitypub_local_objects', bms_up30_columns('activitypub_local_objects')),
        'events' => bms_up30_rows('activitypub_publication_events', bms_up30_columns('activitypub_publication_events')),
    ];
    bms_up30_expect($after === $before, 'Every existing post and ActivityPub publication value is unchanged');
    $withheld = $pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'posts` WHERE federation_withheld <> 0')->fetchColumn();
    bms_up30_expect((int)$withheld === 0, 'No existing post is withheld, including a post an earlier version imported');

    $again = bms_up30_helper($temporary);
    bms_up30_expect($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0'), 'Running the helper again finds nothing to do');

    // An interrupted attempt: the column was added, but the ledger row was
    // never written. The next run completes and records 0030.
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP30_MIGRATION]);
    bms_up30_expect(bms_pending_migration_names($pdo) === [BMS_UP30_MIGRATION] && in_array('federation_withheld', bms_up30_columns('posts'), true), 'An interrupted attempt leaves the column with 0030 still pending');
    $resume = bms_up30_helper($temporary);
    bms_up30_expect($resume['code'] === 0 && str_contains($resume['output'], BMS_UP30_MIGRATION) && bms_pending_migration_names($pdo) === [], 'The helper resumes and records 0030 without error');
    bms_up30_expect(bms_up30_rows('posts', $postColumns) === $before['posts'], 'Resuming changes no existing post');

    // After the upgrade a federated native post still federates.
    $fixture = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($temporary . '/up30-fixture.php') . ' 2>&1', $fixture, $code);
    $events = $pdo->query('SELECT event_type, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $payload = is_array($events) ? json_decode((string)$events['payload_json'], true) : [];
    $deliveries = (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . "activitypub_deliveries` WHERE delivery_type = 'publication'")->fetchColumn();
    bms_up30_expect($code === 0 && is_array($events) && (string)$events['event_type'] === 'updated' && (string)($payload['type'] ?? '') === 'Update' && $deliveries === 1, 'Editing the federated native post after the upgrade records Update for its follower');
} catch (Throwable $e) {
    bms_up30_expect(false, 'The 0030 upgrade test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($prefix . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    }
    bms_up30_remove_tree($temporary);
}

fwrite(STDOUT, "\nMigration 0030 upgrade test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
