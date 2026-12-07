<?php
/**
 * Upgrade regression test for migration 0032 (indexes for the Markdown
 * path lookups).
 *
 * Builds a disposable install whose database is complete through 0031 and
 * holds two thousand Stream Posts, a draft, and a Page, and upgrades it
 * through the owner-run migration helper. It checks that 0032 is the only
 * pending migration, that it adds the two keys and changes no row, that a
 * repeated run and runs after interrupted attempts complete, and that the
 * lookups by Markdown path use the new keys: the one that also accepts a
 * matching slug through an index merge, the others directly.
 *
 * Later migrations are left out of the disposable copy, so 0032 runs alone.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_upgrade32_ci_* tables are created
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
$temporary = sys_get_temp_dir() . '/bms-upgrade32-' . bin2hex(random_bytes(6));
$prefix = 'bms_upgrade32_ci_' . bin2hex(random_bytes(4)) . '_';
$pdo = null;
$checks = 0;
$failures = [];
const BMS_UP32_MIGRATION = '0032_posts_markdown_path_index';

function bms_up32_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

/** The posts table's keys: name => list of "column(prefix length)". */
function bms_up32_keys(): array
{
    global $pdo, $prefix;
    $keys = [];
    foreach ($pdo->query('SHOW INDEX FROM `' . $prefix . 'posts`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $keys[(string)$row['Key_name']][(int)$row['Seq_in_index']] = (string)$row['Column_name'] . ($row['Sub_part'] !== null ? '(' . (int)$row['Sub_part'] . ')' : '');
    }
    return array_map(static function (array $columns): array {
        ksort($columns);
        return array_values($columns);
    }, $keys);
}

function bms_up32_rows(): array
{
    global $pdo, $prefix;
    return $pdo->query('SELECT * FROM `' . $prefix . 'posts` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

function bms_up32_helper(string $root): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.7 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

/** The plan MySQL or MariaDB chooses for $sql: [type, key, Extra]. */
function bms_up32_plan(string $sql, array $parameters): array
{
    global $pdo;
    $explain = $pdo->prepare('EXPLAIN ' . $sql);
    $explain->execute($parameters);
    $row = $explain->fetch(PDO::FETCH_ASSOC) ?: [];
    return [(string)($row['type'] ?? ''), (string)($row['key'] ?? ''), (string)($row['Extra'] ?? '')];
}

function bms_up32_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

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
    // The package under test ends at 0032.
    foreach (array_merge(glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [], glob($temporary . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(BMS_UP32_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    foreach (['media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    $config = [
        'site_name' => 'Upgrade 0032 Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => 'https://upgrade32.example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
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
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    // A database complete through 0031, recorded in the ledger as the
    // installer and earlier upgrades leave it.
    $migrationFiles = glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [];
    sort($migrationFiles);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
    foreach ($migrationFiles as $file) {
        $name = basename($file, '.php');
        if ($name === BMS_UP32_MIGRATION) {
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
    $keysBefore = bms_up32_keys();
    bms_up32_expect(!isset($keysBefore['markdown_path_status']) && !isset($keysBefore['slug_status']) && bms_pending_migration_names($pdo) === [BMS_UP32_MIGRATION], 'The fixture starts complete through 0031 with only 0032 pending');

    // Two thousand posts, so the database plans the lookups as it would on
    // a real archive, a draft, and a Page.
    $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $setting->execute([$key, $value]);
        }
    }
    $pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', 'unused', 'admin', 'active', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    $ownerId = (int)$pdo->lastInsertId();
    for ($start = 0; $start < 2000; $start += 500) {
        $values = [];
        $parameters = [];
        for ($index = $start; $index < $start + 500; $index++) {
            $values[] = "(?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, '2026-02-01', 'x', '2026-02-01 08:00:00', '2026-02-02 08:00:00', '2026-02-01 08:00:00')";
            array_push($parameters, $ownerId, 'Post ' . $index, 'post-' . $index, 'Body ' . $index, 'content/published/post-' . $index . '.md');
        }
        $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES ' . implode(', ', $values))->execute($parameters);
    }
    $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, 'Draft', 'a-draft', 'draft', 'stream', '', 'Draft body', '{}', 'Stream', 'stream', 'content/drafts/a-draft.md', '2026-02-01', 'x', '2026-02-01 08:00:00', '2026-02-02 08:00:00', NULL), (?, 'About', 'about', 'published', 'page', '', 'Page body', '{}', 'Page', 'page', 'content/pages/published/about.md', '2026-02-01', 'x', '2026-02-01 08:00:00', '2026-02-02 08:00:00', '2026-02-01 08:00:00')")
        ->execute([$ownerId, $ownerId]);
    $rowsBefore = bms_up32_rows();

    $run = bms_up32_helper($temporary);
    bms_up32_expect($run['code'] === 0 && str_contains($run['output'], BMS_UP32_MIGRATION), 'The owner-run migration helper applies 0032');
    if ($run['code'] !== 0) {
        fwrite(STDOUT, $run['output'] . "\n");
    }
    bms_up32_expect(bms_pending_migration_names($pdo) === [], 'No migration is pending afterwards');
    $keys = bms_up32_keys();
    bms_up32_expect(($keys['markdown_path_status'] ?? null) === ['markdown_path(190)', 'status'], 'posts has the key markdown_path_status (markdown_path(190), status) (' . json_encode($keys['markdown_path_status'] ?? null) . ')');
    bms_up32_expect(($keys['slug_status'] ?? null) === ['slug', 'status'], 'posts has the key slug_status (slug, status) (' . json_encode($keys['slug_status'] ?? null) . ')');
    bms_up32_expect(array_diff_key($keys, ['markdown_path_status' => true, 'slug_status' => true]) === $keysBefore, 'Every earlier key of posts is unchanged');
    bms_up32_expect(bms_up32_rows() === $rowsBefore, 'No post changes');

    $again = bms_up32_helper($temporary);
    bms_up32_expect($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0'), 'Running the helper again finds nothing to do');

    // An interrupted attempt: both keys were added, but the ledger row was
    // never written. The next run completes and records 0032.
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP32_MIGRATION]);
    $resume = bms_up32_helper($temporary);
    bms_up32_expect($resume['code'] === 0 && bms_pending_migration_names($pdo) === [] && bms_up32_keys() === $keys, 'After an attempt that added both keys, the helper records 0032 without error');
    // An attempt stopped after the first key: the next run adds the second.
    $pdo->exec('ALTER TABLE `' . $prefix . 'posts` DROP KEY `slug_status`');
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP32_MIGRATION]);
    $resume = bms_up32_helper($temporary);
    bms_up32_expect($resume['code'] === 0 && bms_pending_migration_names($pdo) === [] && bms_up32_keys() === $keys, 'After an attempt that added only the first key, the helper adds the second');
    bms_up32_expect(bms_up32_rows() === $rowsBefore, 'Resuming changes no post');

    // The lookups by Markdown path use the keys.
    $pdo->query('ANALYZE TABLE `' . $prefix . 'posts`')->fetchAll();
    $path = 'content/published/post-1234.md';
    $table = '`' . $prefix . 'posts`';
    [$type, $key, $extra] = bms_up32_plan('SELECT * FROM ' . $table . ' WHERE ((markdown_path = ?) OR (slug = ?)) AND status = ? AND post_type = ? LIMIT 1', [$path, 'post-1234', 'published', 'stream']);
    bms_up32_expect($type === 'index_merge' && str_contains($key, 'markdown_path_status'), 'The lookup by path or slug merges markdown_path_status with a slug key (' . $type . ' ' . $key . ')');
    [$type, $key] = bms_up32_plan('SELECT * FROM ' . $table . ' WHERE markdown_path = ? AND status = ? LIMIT 1', [$path, 'published']);
    bms_up32_expect($key === 'markdown_path_status', 'The lookup by path and status uses markdown_path_status (' . $type . ' ' . $key . ')');
    [$type, $key] = bms_up32_plan('SELECT id FROM ' . $table . ' WHERE markdown_path = ? AND status = ? LIMIT 1', [$path, 'published']);
    bms_up32_expect($key === 'markdown_path_status', 'The lookup that deletes by path uses markdown_path_status (' . $type . ' ' . $key . ')');
    // A page lookup filters the post type as well; any key that starts with
    // the path or with the post type and status reads one row or a few.
    [$type, $key] = bms_up32_plan('SELECT * FROM ' . $table . ' WHERE markdown_path = ? AND status = ? AND post_type = ? LIMIT 1', ['content/pages/published/about.md', 'published', 'page']);
    bms_up32_expect($type === 'ref' && $key !== '', 'The Page lookup by path reads by a key (' . $type . ' ' . $key . ')');
    $found = bms_find_post_by_markdown_path('published', 'post-1234.md');
    bms_up32_expect(is_array($found) && (string)$found['slug'] === 'post-1234', 'bms_find_post_by_markdown_path() finds the post');
} catch (Throwable $e) {
    bms_up32_expect(false, 'The 0032 upgrade test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($prefix . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    }
    bms_up32_remove_tree($temporary);
}

fwrite(STDOUT, "\nMigration 0032 upgrade test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
