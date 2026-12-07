<?php
/**
 * Upgrade regression test for migration 0034 (import previews in the
 * database).
 *
 * Builds a disposable install whose database is complete through 0033 and
 * holds Stream Posts, a Page, tags, media, an account and settings, then
 * upgrades it through the owner-run migration helper. Checks that 0034 is
 * the only pending migration, and:
 *
 * - before it runs, this version refuses to create an import preview, says
 *   why, and writes nothing;
 * - it creates import_previews, import_preview_items and
 *   import_preview_media with their columns and keys, as InnoDB tables in
 *   utf8mb4;
 * - it changes nothing else: every other table keeps its definition and
 *   every row;
 * - afterwards a preview of 120 items is written, found by its token, read
 *   page by page, and removed by the sweep once it is old;
 * - running the helper again finds nothing to do, and the helper completes
 *   0034 after an attempt that stopped with one table created.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_upgrade34_ci_* tables are created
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
$temporary = sys_get_temp_dir() . '/bms-upgrade34-' . bin2hex(random_bytes(6));
$prefix = 'bms_upgrade34_ci_' . bin2hex(random_bytes(4)) . '_';
$pdo = null;
$checks = 0;
$failures = [];
const BMS_UP34_MIGRATION = '0034_import_previews';
const BMS_UP34_TABLES = ['import_previews', 'import_preview_items', 'import_preview_media'];

function bms_up34_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

/** The tables with the fixture's prefix, without it. @return list<string> */
function bms_up34_tables(): array
{
    global $pdo, $prefix;
    $tables = [];
    foreach ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $tables[] = substr((string)$table, strlen($prefix));
    }
    sort($tables);
    return $tables;
}

/**
 * Every table but the new ones and the upgrade's own records (the
 * migrations ledger and the upgrade history the helper writes): its
 * definition and a digest of all its rows.
 *
 * @return array<string,array{definition:string,rows:int,digest:string}>
 */
function bms_up34_snapshot(): array
{
    global $pdo, $prefix;
    $snapshot = [];
    foreach (bms_up34_tables() as $table) {
        if (in_array($table, BMS_UP34_TABLES, true) || in_array($table, ['migrations', 'upgrade_history'], true)) {
            continue;
        }
        $definition = (string)$pdo->query('SHOW CREATE TABLE `' . $prefix . $table . '`')->fetchColumn(1);
        // AUTO_INCREMENT counters are not values of any row.
        $definition = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition) ?? $definition;
        $rows = $pdo->query('SELECT * FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
        $encoded = array_map(static fn(array $row): string => (string)json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $rows);
        sort($encoded);
        $snapshot[$table] = ['definition' => $definition, 'rows' => count($rows), 'digest' => hash('sha256', implode("\n", $encoded))];
    }
    return $snapshot;
}

/** A new table's columns as name => type, its keys as name => columns, its engine and collation. */
function bms_up34_describe(string $table): array
{
    global $pdo, $prefix;
    $columns = [];
    foreach ($pdo->query('SHOW FULL COLUMNS FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $columns[(string)$column['Field']] = strtolower((string)$column['Type']) . ($column['Collation'] !== null && str_starts_with((string)$column['Collation'], 'ascii') ? ' ascii' : '') . ((string)$column['Null'] === 'YES' ? ' null' : '');
    }
    $keys = [];
    foreach ($pdo->query('SHOW INDEX FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $keys[(string)$row['Key_name']][(int)$row['Seq_in_index']] = (string)$row['Column_name'];
    }
    $keys = array_map(static function (array $columns): array {
        ksort($columns);
        return array_values($columns);
    }, $keys);
    ksort($keys);
    $statement = $pdo->prepare('SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->execute([$prefix . $table]);
    $status = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['columns' => $columns, 'keys' => $keys, 'engine' => (string)($status['ENGINE'] ?? ''), 'collation' => (string)($status['TABLE_COLLATION'] ?? '')];
}

function bms_up34_helper(string $root): array
{
    $output = [];
    $code = 0;
    $started = microtime(true);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.7 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output), 'seconds' => microtime(true) - $started];
}

function bms_up34_remove_tree(string $path): void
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
                '_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups', '_bonumark_stream/import-staging',
                'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt', 'node_modules',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $temporary . substr($file->getPathname(), strlen($source));
        $file->isDir() ? mkdir($target, 0700, true) : copy($file->getPathname(), $target);
    }
    // The package under test ends at 0034.
    foreach (array_merge(glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [], glob($temporary . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(BMS_UP34_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    foreach (['media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    $config = [
        'site_name' => 'Upgrade 0034 Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'America/Phoenix', 'base_url' => 'https://upgrade34.example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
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

    // A database complete through 0033, recorded in the ledger as the
    // installer and earlier upgrades leave it.
    $migrationFiles = glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [];
    sort($migrationFiles);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
    foreach ($migrationFiles as $file) {
        $name = basename($file, '.php');
        if ($name === BMS_UP34_MIGRATION) {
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
    bms_up34_expect(array_intersect(BMS_UP34_TABLES, bms_up34_tables()) === [] && bms_pending_migration_names($pdo) === [BMS_UP34_MIGRATION], 'The fixture starts complete through 0033 with only 0034 pending');

    // The site's content: settings, the owner, posts with tags, a Page, media.
    $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $setting->execute([$key, $value]);
        }
    }
    $setting->execute(['stream_published_at_utc_cutover', '2024-06-01 00:00:00']);
    $pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', 'unused', 'admin', 'active', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    $ownerId = (int)$pdo->lastInsertId();
    $columns = '(author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at)';
    $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` ' . $columns . " VALUES (?, ?, ?, ?, ?, '', ?, ?, 'Stream', 'stream', ?, ?, 'x', ?, ?, ?)");
    for ($index = 1; $index <= 40; $index++) {
        $published = gmdate('Y-m-d H:i:s', strtotime('2025-01-01 00:00:00 UTC') + $index * 86400);
        $insert->execute([$ownerId, 'Post ' . $index, 'post-' . $index, $index % 10 === 0 ? 'draft' : 'published', 'stream', 'Body of post ' . $index . '.', json_encode(['stream_created_at' => substr($published, 0, 10) . ' 08:00:00']), 'content/published/post-' . $index . '.md', substr($published, 0, 10), $published, $published, $index % 10 === 0 ? null : $published]);
    }
    $insert->execute([$ownerId, 'About', 'about', 'published', 'page', 'About this site.', '{}', 'content/pages/published/about.md', '2025-01-01', '2025-01-01 00:00:00', '2025-01-01 00:00:00', '2025-01-01 00:00:00']);
    $pdo->exec('INSERT INTO `' . $prefix . "terms` (name, slug, term_type, created_at, updated_at) VALUES ('Notes', 'notes', 'tag', '2025-01-01 00:00:00', '2025-01-01 00:00:00')");
    $termId = (int)$pdo->lastInsertId();
    $pdo->exec('INSERT INTO `' . $prefix . 'post_terms` (post_id, term_id) SELECT id, ' . $termId . ' FROM `' . $prefix . "posts` WHERE post_type = 'stream' AND MOD(id, 3) = 0");
    $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, created_at, updated_at) VALUES ('photo.jpg', 'IMG_0001.JPG', 'media/2025/01/photo.jpg', 'image/jpeg', 1234, 640, 480, 'A photo', '', ?, ?, 'clean', '', '2025-01-15 10:00:00', '2025-01-15 10:00:00')")
        ->execute([$ownerId, str_repeat('a', 64)]);
    bms_stream_sort_keys_fill_missing();
    $before = bms_up34_snapshot();

    // Before the database update, this version's import code refuses to
    // start a preview and writes nothing.
    require_once $temporary . '/_bonumark_stream/app/importers.php';
    $refused = '';
    try {
        BMS_ImportPreviewWriter::begin('before.json', 'Generic JSON');
    } catch (RuntimeException $e) {
        $refused = $e->getMessage();
    }
    bms_up34_expect(!bms_import_previews_ready() && str_contains($refused, 'Finish the upgrade') && array_intersect(BMS_UP34_TABLES, bms_up34_tables()) === [] && bms_up34_snapshot() === $before, 'Before 0034 runs, Import refuses to create a preview, says to finish the upgrade, and writes nothing');

    $run = bms_up34_helper($temporary);
    bms_up34_expect($run['code'] === 0 && str_contains($run['output'], BMS_UP34_MIGRATION), 'The owner-run migration helper applies 0034 in ' . number_format($run['seconds'], 2) . ' s');
    if ($run['code'] !== 0) {
        fwrite(STDOUT, $run['output'] . "\n");
    }
    bms_up34_expect(bms_pending_migration_names($pdo) === [], 'No migration is pending afterwards');
    $expected = [
        'import_previews' => [
            'columns' => ['id' => 'bigint unsigned', 'token' => 'char(32) ascii', 'user_id' => 'bigint unsigned null', 'format_version' => 'smallint unsigned', 'state' => 'varchar(20) ascii',
                'filename' => 'varchar(255)', 'importer' => 'varchar(100)', 'item_count' => 'int unsigned', 'problem_count' => 'int unsigned', 'media_count' => 'int unsigned', 'next_position' => 'int unsigned',
                'details_json' => 'longtext null', 'restore_json' => 'longtext null', 'progress_json' => 'longtext null', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
            'keys' => ['PRIMARY' => ['id'], 'token' => ['token'], 'updated_at' => ['updated_at'], 'user_id' => ['user_id']],
        ],
        'import_preview_items' => [
            'columns' => ['preview_id' => 'bigint unsigned', 'position' => 'int unsigned', 'content_type' => 'varchar(10) ascii', 'slug' => 'varchar(190) ascii', 'label' => 'varchar(255)',
                'item_json' => 'longtext', 'problems' => 'text null', 'has_problems' => 'tinyint(1)', 'status' => 'varchar(20) ascii null', 'post_id' => 'bigint unsigned null', 'result' => 'text null'],
            'keys' => ['PRIMARY' => ['preview_id', 'position'], 'preview_problems' => ['preview_id', 'has_problems', 'position'], 'preview_slug' => ['preview_id', 'content_type', 'slug'], 'preview_status' => ['preview_id', 'status', 'position']],
        ],
        'import_preview_media' => [
            'columns' => ['preview_id' => 'bigint unsigned', 'position' => 'int unsigned', 'public_path' => 'varchar(255) ascii', 'item_json' => 'longtext', 'status' => 'varchar(20) ascii null', 'restored_path' => 'varchar(255) ascii null'],
            'keys' => ['PRIMARY' => ['preview_id', 'position'], 'preview_path' => ['preview_id', 'public_path']],
        ],
    ];
    foreach ($expected as $table => $shape) {
        $found = bms_up34_describe($table);
        // MySQL 8.0 no longer prints integer display widths; MariaDB does.
        $found['columns'] = array_map(static fn(string $type): string => preg_replace('/^(bigint|int|smallint)\(\d+\)/', '$1', $type) ?? $type, $found['columns']);
        bms_up34_expect($found['columns'] === $shape['columns'] && $found['keys'] === $shape['keys'] && $found['engine'] === 'InnoDB' && $found['collation'] === 'utf8mb4_unicode_ci',
            '0034 creates ' . $table . ' with its ' . count($shape['columns']) . ' columns and ' . count($shape['keys']) . ' keys, InnoDB in utf8mb4' . ($found['columns'] === $shape['columns'] && $found['keys'] === $shape['keys'] ? '' : ' (found ' . json_encode(['columns' => $found['columns'], 'keys' => $found['keys']]) . ')'));
    }
    $after = bms_up34_snapshot();
    $changed = array_keys(array_filter($before, static fn(array $table, string $name): bool => ($after[$name] ?? null) !== $table, ARRAY_FILTER_USE_BOTH));
    bms_up34_expect($after === $before, 'Every other table keeps its definition and every row (' . count($before) . ' tables, ' . array_sum(array_column($before, 'rows')) . ' rows)' . ($changed === [] ? '' : ' — changed: ' . implode(', ', $changed)));

    // A preview after the update: written, found, read page by page, swept.
    $writer = BMS_ImportPreviewWriter::begin('after.json', 'Generic JSON');
    $result = new BMS_ImportResult('Generic JSON', $writer);
    for ($index = 1; $index <= 120; $index++) {
        $result->addItem(bms_import_make_item(['title' => 'Imported ' . $index, 'slug' => 'imported-' . $index, 'body' => 'Imported body ' . $index . '.', 'status' => 'published']));
    }
    $writer->finish($result);
    $preview = bms_import_preview_find($writer->token());
    $pages = [];
    for ($page = 1; $preview !== null && $page <= 3; $page++) {
        $pages[] = array_column(bms_import_preview_items_page($preview, $page)['items'], 'position');
    }
    $positions = array_merge(...$pages);
    bms_up34_expect(bms_import_previews_ready() && $preview !== null && (int)$preview['item_count'] === 120 && $positions === range(1, count($positions)) && count($positions) === min(120, 3 * bms_import_preview_page_size()), 'After the update a preview of 120 items is written, found by its token, and read page by page');
    $pdo->prepare('UPDATE `' . $prefix . "import_previews` SET updated_at = '2000-01-01 00:00:00' WHERE token = ?")->execute([$writer->token()]);
    $swept = bms_import_preview_sweep(time() - 3600);
    $left = (int)$pdo->query('SELECT (SELECT COUNT(*) FROM `' . $prefix . 'import_previews`) + (SELECT COUNT(*) FROM `' . $prefix . 'import_preview_items`)')->fetchColumn();
    bms_up34_expect($swept['removed'] === 1 && $left === 0, 'The sweep removes the preview and its items once it is old');

    $again = bms_up34_helper($temporary);
    bms_up34_expect($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0'), 'Running the helper again finds nothing to do');

    // An attempt that stopped after the first table: the next run completes.
    $pdo->exec('DROP TABLE `' . $prefix . 'import_preview_media`');
    $pdo->exec('DROP TABLE `' . $prefix . 'import_preview_items`');
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP34_MIGRATION]);
    $resume = bms_up34_helper($temporary);
    $complete = true;
    foreach ($expected as $table => $shape) {
        $found = bms_up34_describe($table);
        $complete = $complete && array_keys($found['columns']) === array_keys($shape['columns']) && $found['keys'] === $shape['keys'];
    }
    bms_up34_expect($resume['code'] === 0 && bms_pending_migration_names($pdo) === [] && $complete && bms_up34_snapshot() === $before, 'After an attempt that stopped with one table created, the helper completes 0034 and changes nothing else');
} catch (Throwable $e) {
    bms_up34_expect(false, 'The 0034 upgrade test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    }
    bms_up34_remove_tree($temporary);
}

fwrite(STDOUT, "\nMigration 0034 upgrade test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
