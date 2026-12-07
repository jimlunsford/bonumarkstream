<?php
/**
 * Upgrade regression test for migration 0033 (each post's place in the
 * Stream order, stored on its row).
 *
 * Builds a disposable install in America/New_York whose database is
 * complete through 0032, with a published-time cutover, and holds ordinary
 * Stream Posts plus posts that exercise every rule of the order: published
 * before the cutover at times a daylight saving change skips or repeats,
 * scheduled times only in the front matter, ISO 8601 and date-only front
 * matter, zero dates an older server stored, missing and folder paths, the
 * same file name in two folders, file names with bytes above 0x7F, drafts,
 * scheduled posts, Trash, and Pages. It upgrades the site through the
 * owner-run migration helper and checks that 0033 and its PHP step,
 * migrations/php/0033_posts_stream_order_fill.php, are the only pending
 * migrations and that together they:
 *
 * - adds the four columns and the keys stream_order and stream_order_all;
 * - stores for every post the place PHP computes: sort_time is
 *   bms_stream_sort_timestamp() of its row, and the rest what
 *   bms_stream_sort_key() gives;
 * - changes no other value;
 * - keeps every post exactly where it was: the database's order of the
 *   stored keys equals bms_sort_stream_posts() over the lists as they were
 *   read before Work 52, for Home, each Admin -> Content tab, and All;
 * - finds nothing to do when run again, and completes after an attempt
 *   that stopped part way, in its SQL or in its PHP step, filling only the
 *   posts that had no key;
 * - rebuilds a posts table an older server created as COMPACT as DYNAMIC
 *   before it adds the keys;
 * - leaves the Stream in order when only its SQL has run, as the runner of
 *   an earlier version runs it in an upgrade: a list fills every post's
 *   place before it reads, and scripts/run-migrations.php --finish then
 *   runs the PHP step, which finds nothing left to fill.
 *
 * BMS_STREAM_ORDER_UPGRADE_POSTS sets the number of ordinary posts (2,000
 * by default); the helper's run time is printed. Later migrations are left
 * out of the disposable copy, so 0033 runs alone. Uses BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires BMS_DB_DANGER_RESET=1.
 * Only random bms_upgrade33_ci_* tables are created and removed.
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
$temporary = sys_get_temp_dir() . '/bms-upgrade33-' . bin2hex(random_bytes(6));
$prefix = 'bms_upgrade33_ci_' . bin2hex(random_bytes(4)) . '_';
$ordinary = max(100, (int)(getenv('BMS_STREAM_ORDER_UPGRADE_POSTS') ?: 2000));
$pdo = null;
$checks = 0;
$failures = [];
const BMS_UP33_MIGRATION = '0033_posts_stream_order';
const BMS_UP33_STEP = '0033_posts_stream_order_fill';
const BMS_UP33_COLUMNS = ['sort_time', 'sort_file', 'sort_tie', 'in_sitemap'];

function bms_up33_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

/** The posts table's keys: name => list of columns. */
function bms_up33_keys(): array
{
    global $pdo, $prefix;
    $keys = [];
    foreach ($pdo->query('SHOW INDEX FROM `' . $prefix . 'posts`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $keys[(string)$row['Key_name']][(int)$row['Seq_in_index']] = (string)$row['Column_name'];
    }
    return array_map(static function (array $columns): array {
        ksort($columns);
        return array_values($columns);
    }, $keys);
}

/** Every row, without the key columns. */
function bms_up33_rows(): array
{
    global $pdo, $prefix;
    $rows = $pdo->query('SELECT * FROM `' . $prefix . 'posts` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn(array $row): array => array_diff_key($row, array_flip(BMS_UP33_COLUMNS)), $rows);
}

function bms_up33_row_format(): string
{
    global $pdo, $prefix;
    $statement = $pdo->prepare('SELECT ROW_FORMAT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->execute([$prefix . 'posts']);
    return strtolower((string)$statement->fetchColumn());
}

/** The posts whose stored key differs from the one PHP computes, or is missing. */
function bms_up33_wrong_keys(): array
{
    global $pdo, $prefix;
    $table = '`' . $prefix . 'posts`';
    $stored = [];
    foreach ($pdo->query('SELECT id, sort_time, sort_file, sort_tie, in_sitemap FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stored[(int)$row['id']] = $row;
    }
    $wrong = [];
    foreach ($pdo->query(bms_stream_sort_key_select($table) . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $have = $stored[(int)$row['id']];
        $key = bms_stream_sort_key($row);
        $time = bms_stream_sort_timestamp(bms_database_row_to_content_page($row));
        if ($have['sort_time'] === null || (int)$have['sort_time'] !== $time || (string)$have['sort_file'] !== $key[1] || (int)$have['sort_tie'] !== $key[2] || (int)$have['in_sitemap'] !== $key[3]) {
            $wrong[] = (string)$row['slug'];
        }
    }
    return $wrong;
}

/**
 * Whether ordering by the stored keys gives each list's order from before
 * Work 52: bms_list_content_records() per status, labeled and sorted with
 * bms_sort_stream_posts(), the All tab running drafts, scheduled, then
 * published posts. Returns the lists that differ.
 */
function bms_up33_orders_differ(): array
{
    global $pdo, $prefix;
    $lists = ['Home' => [['published'], false], 'All' => [['draft', 'scheduled', 'published'], true], 'Drafts' => [['draft'], true], 'Scheduled' => [['scheduled'], true], 'Published' => [['published'], true]];
    $differ = [];
    foreach ($lists as $name => [$statuses, $label]) {
        $records = [];
        foreach ($statuses as $status) {
            foreach (bms_list_content_records($status === 'draft' ? 'drafts' : $status) as $record) {
                if ($label) {
                    $record['content_status'] = $status;
                }
                $records[] = $record;
            }
        }
        $before = array_map(static fn(array $record): int => (int)$record['post_id'], bms_sort_stream_posts(bms_filter_stream_posts($records)));
        $in = implode(', ', array_map(static fn(string $status): string => $pdo->quote($status), $statuses));
        $after = array_map('intval', $pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE post_type = 'stream' AND status IN (" . $in . ') ORDER BY sort_time DESC, sort_file DESC, sort_tie DESC, id DESC')->fetchAll(PDO::FETCH_COLUMN));
        if ($before !== $after) {
            $differ[] = $name;
        }
    }
    return $differ;
}

function bms_up33_helper(string $root): array
{
    $output = [];
    $code = 0;
    $started = microtime(true);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.7 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output), 'seconds' => microtime(true) - $started];
}

/** scripts/run-migrations.php with $arguments, in a new process. */
function bms_up33_tool(string $root, string $arguments): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' ' . $arguments . ' 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

/** Run 0033's SQL statements alone and record it, as the runner of an earlier version does. */
function bms_up33_sql_only(string $root): void
{
    global $pdo, $prefix;
    foreach (bms_migration_statements(BMS_UP33_MIGRATION, $root . '/_bonumark_stream/migrations/' . BMS_UP33_MIGRATION . '.php') as $statement) {
        if (!is_string($statement)) {
            throw new RuntimeException('Migration must return a numeric list of SQL statement strings: ' . BMS_UP33_MIGRATION);
        }
        bms_exec_migration_statement($pdo, $statement, $prefix);
    }
    $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())')->execute([BMS_UP33_MIGRATION]);
}

/** Remove what 0033 added, as before the upgrade. */
function bms_up33_undo(): void
{
    global $pdo, $prefix;
    foreach (['stream_order', 'stream_order_all'] as $key) {
        if (isset(bms_up33_keys()[$key])) {
            $pdo->exec('ALTER TABLE `' . $prefix . 'posts` DROP KEY `' . $key . '`');
        }
    }
    foreach (BMS_UP33_COLUMNS as $column) {
        $pdo->exec('ALTER TABLE `' . $prefix . 'posts` DROP COLUMN `' . $column . '`');
    }
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration IN (?, ?)')->execute([BMS_UP33_MIGRATION, BMS_UP33_STEP]);
}

function bms_up33_remove_tree(string $path): void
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
    // The package under test ends at 0033.
    foreach (array_merge(glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [], glob($temporary . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(BMS_UP33_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    foreach (['media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    $config = [
        'site_name' => 'Upgrade 0033 Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'America/New_York', 'base_url' => 'https://upgrade33.example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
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

    // A database complete through 0032, recorded in the ledger as the
    // installer and earlier upgrades leave it.
    $migrationFiles = glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [];
    sort($migrationFiles);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
    foreach ($migrationFiles as $file) {
        $name = basename($file, '.php');
        if ($name === BMS_UP33_MIGRATION) {
            continue;
        }
        foreach (bms_migration_statements($name, $file) as $statement) {
            bms_exec_migration_statement($pdo, $statement, $prefix);
        }
        $ledger->execute([$name]);
    }
    $keysBefore = bms_up33_keys();
    bms_up33_expect(!isset($keysBefore['stream_order']) && bms_pending_migration_names($pdo) === [BMS_UP33_MIGRATION, BMS_UP33_STEP], 'The fixture starts complete through 0032 with only 0033 and its PHP step pending');

    $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $setting->execute([$key, $value]);
        }
    }
    $setting->execute(['stream_published_at_utc_cutover', '2024-06-01 00:00:00']);
    $pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', 'unused', 'admin', 'active', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    $ownerId = (int)$pdo->lastInsertId();

    // Ordinary posts with bodies of about 1.6 KB, published a few hours
    // apart across the cutover.
    $columns = '(author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at)';
    for ($start = 0; $start < $ordinary; $start += 500) {
        $values = [];
        $parameters = [];
        for ($index = $start; $index < min($ordinary, $start + 500); $index++) {
            $published = gmdate('Y-m-d H:i:s', strtotime('2023-06-01 00:00:00 UTC') + $index * 7919);
            $values[] = "(?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, ?, NULL, 'x', ?, ?, ?)";
            array_push($parameters, $ownerId, 'Post ' . $index, 'post-' . $index, 'Post number ' . $index . ' keeps a few notes. ' . str_repeat('A sentence that fills out an ordinary archived post. ', 30), 'content/published/post-' . $index . '.md', substr($published, 0, 10), $published, $published, $published);
        }
        $pdo->prepare('INSERT INTO `' . $prefix . 'posts` ' . $columns . ' VALUES ' . implode(', ', $values))->execute($parameters);
    }
    // Posts for every rule of the order, written as an older server might have.
    $pdo->exec("SET SESSION sql_mode = ''");
    $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` ' . $columns . " VALUES (?, ?, ?, ?, ?, '', ?, ?, 'Stream', 'stream', ?, ?, ?, 'x', ?, '2024-07-01 00:00:00', ?)");
    $special = [
        // slug => [status, post_type, front matter, markdown_path, date_published, scheduled_at, created_at, published_at]
        'gap' => ['published', 'stream', [], 'content/published/gap.md', '2024-03-10', null, '2024-03-01 00:00:00', '2024-03-10 02:30:00'],
        'overlap' => ['published', 'stream', [], 'content/published/overlap.md', '2023-11-05', null, '2023-11-01 00:00:00', '2023-11-05 01:30:00'],
        'overlap-twin' => ['published', 'stream', [], 'content/published/overlap.md', '2023-11-05', null, '2023-11-02 00:00:00', '2023-11-05 01:30:00'],
        'iso-scheduled' => ['published', 'stream', ['scheduled_at' => '2024-06-06T10:00:00Z'], 'content/published/iso-scheduled.md', '2024-06-02', null, '2024-05-01 00:00:00', '2024-06-02 00:00:00'],
        'zero-published' => ['published', 'stream', [], 'content/published/zero-published.md', null, null, '2024-01-01 00:00:00', '0000-00-00 00:00:00'],
        'no-path' => ['published', 'stream', [], null, '2024-06-05', null, '2024-05-01 00:00:00', '2024-06-05 09:00:00'],
        'folder-path' => ['published', 'stream', [], 'content/published/', '2024-06-05', null, '2024-05-01 00:00:00', '2024-06-05 09:00:00'],
        'cafe-accent' => ['published', 'stream', [], 'content/published/café.md', '2024-06-05', null, '2024-05-01 00:00:00', '2024-06-05 09:00:00'],
        'cafe-plain' => ['published', 'stream', [], 'content/published/cafe.md', '2024-06-05', null, '2024-05-01 00:00:00', '2024-06-05 09:00:00'],
        // A file name of 203 characters, 403 bytes.
        'long-name' => ['published', 'stream', [], 'content/a/' . str_repeat('é', 200) . '.md', '2024-06-05', null, '2024-05-01 00:00:00', '2024-06-05 09:00:00'],
        'dup-imported' => ['published', 'stream', [], 'content/imported/dup.md', '2024-06-04', null, '2024-05-02 00:00:00', '2024-06-04 09:00:00'],
        'dup-published' => ['published', 'stream', [], 'content/published/dup.md', '2024-06-04', null, '2024-05-01 00:00:00', '2024-06-04 09:00:00'],
        'draft-iso' => ['draft', 'stream', ['stream_created_at' => '2024-06-05T10:00:00'], 'content/drafts/draft-iso.md', '2024-06-05', null, '2024-05-01 00:00:00', null],
        'draft-date' => ['draft', 'stream', ['stream_created_at' => '2024-06-04'], 'content/drafts/draft-date.md', '2024-06-04', null, '2024-05-01 00:00:00', null],
        'draft-empty' => ['draft', 'stream', ['stream_created_at' => ''], 'content/drafts/draft-empty.md', '2024-02-02', null, '2024-03-03 03:03:03', null],
        'draft-zero' => ['draft', 'stream', [], 'content/drafts/draft-zero.md', null, null, '0000-00-00 00:00:00', null],
        'sched-front' => ['scheduled', 'stream', ['scheduled_at' => '2030-01-03 10:00:00'], 'content/scheduled/sched-front.md', '2030-01-03', null, '2024-05-01 00:00:00', null],
        'sched-column' => ['scheduled', 'stream', ['scheduled_at' => '2030-01-02 10:00:00'], 'content/scheduled/sched-column.md', '2030-01-02', '2030-01-02 10:00:00', '2024-05-01 00:00:00', null],
        'cross-draft' => ['draft', 'stream', ['stream_created_at' => '2024-06-09 09:00:00'], 'content/x/cross.md', '2024-06-09', null, '2024-05-01 00:00:00', null],
        'cross-published' => ['published', 'stream', [], 'content/x/cross.md', '2024-06-09', null, '2024-05-01 00:00:00', '2024-06-09 13:00:00'],
        'in-trash' => ['trash', 'stream', [], 'content/trash/in-trash.md', '2024-06-01', null, '2024-05-01 00:00:00', '2024-06-01 00:00:00'],
        'about' => ['published', 'page', [], 'content/pages/published/about.md', '2024-05-05', null, '2024-05-05 00:00:00', '2024-05-05 00:00:00'],
    ];
    foreach ($special as $slug => [$status, $type, $front, $path, $date, $scheduled, $created, $published]) {
        $insert->execute([$ownerId, ucfirst($slug), $slug, $status, $type, 'Body of ' . $slug . '.', json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $path, $date, $scheduled, $created, $published]);
    }
    $pdo->exec('SET SESSION sql_mode = DEFAULT');
    $total = (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'posts`')->fetchColumn();
    $rowsBefore = bms_up33_rows();

    $run = bms_up33_helper($temporary);
    bms_up33_expect($run['code'] === 0 && str_contains($run['output'], BMS_UP33_MIGRATION) && str_contains($run['output'], BMS_UP33_STEP), 'The owner-run migration helper applies 0033 and its PHP step to ' . number_format($total) . ' posts in ' . number_format($run['seconds'], 2) . ' s');
    if ($run['code'] !== 0) {
        fwrite(STDOUT, $run['output'] . "\n");
    }
    bms_up33_expect(bms_pending_migration_names($pdo) === [], 'No migration is pending afterwards');
    $keys = bms_up33_keys();
    bms_up33_expect(($keys['stream_order'] ?? null) === ['post_type', 'status', 'sort_time', 'sort_file', 'sort_tie', 'id', 'in_sitemap'], 'posts has the key stream_order (' . json_encode($keys['stream_order'] ?? null) . ')');
    bms_up33_expect(($keys['stream_order_all'] ?? null) === ['post_type', 'sort_time', 'sort_file', 'sort_tie', 'id', 'status'], 'posts has the key stream_order_all (' . json_encode($keys['stream_order_all'] ?? null) . ')');
    bms_up33_expect(array_diff_key($keys, ['stream_order' => true, 'stream_order_all' => true]) === $keysBefore, 'Every earlier key of posts is unchanged');
    $wrong = bms_up33_wrong_keys();
    bms_up33_expect($wrong === [], 'Every post stores the place PHP computes for it' . ($wrong === [] ? '' : ' (not ' . implode(', ', array_slice($wrong, 0, 8)) . ')'));
    bms_up33_expect(bms_up33_rows() === $rowsBefore, 'No other value of any post changes');
    $differ = bms_up33_orders_differ();
    bms_up33_expect($differ === [], 'Every list orders its posts by the stored keys exactly as before Work 52' . ($differ === [] ? '' : ' (not ' . implode(', ', $differ) . ')'));

    $again = bms_up33_helper($temporary);
    bms_up33_expect($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0'), 'Running the helper again finds nothing to do');

    // An attempt whose SQL stopped after the columns, before the keys, while
    // lists filled some posts: the next run adds the keys and its PHP step
    // fills only the rest.
    $keptSql = static fn(): array => $pdo->query('SELECT id, sort_time, sort_file, sort_tie, in_sitemap FROM `' . $prefix . 'posts` WHERE MOD(id, 2) = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $pdo->exec('ALTER TABLE `' . $prefix . 'posts` DROP KEY `stream_order`');
    $pdo->exec('ALTER TABLE `' . $prefix . 'posts` DROP KEY `stream_order_all`');
    $pdo->exec('UPDATE `' . $prefix . 'posts` SET sort_time = NULL, sort_file = NULL, sort_tie = NULL, in_sitemap = NULL WHERE MOD(id, 2) = 0');
    $kept = $keptSql();
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration IN (?, ?)')->execute([BMS_UP33_MIGRATION, BMS_UP33_STEP]);
    $resume = bms_up33_helper($temporary);
    bms_up33_expect($resume['code'] === 0 && bms_pending_migration_names($pdo) === [] && bms_up33_keys() === $keys, 'After an attempt whose SQL stopped part way, the helper completes 0033 and its PHP step');
    bms_up33_expect(bms_up33_wrong_keys() === [] && bms_up33_rows() === $rowsBefore, 'Resuming fills the posts that had no key, as PHP computes them, and changes nothing else');
    bms_up33_expect($keptSql() === $kept, 'Resuming leaves the keys already stored as they were');

    // An attempt that stopped part way through the PHP step, after the SQL
    // was recorded: the next run fills only the posts that have no key.
    $pdo->exec('UPDATE `' . $prefix . 'posts` SET sort_time = NULL, sort_file = NULL, sort_tie = NULL, in_sitemap = NULL WHERE MOD(id, 2) = 0');
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP33_STEP]);
    bms_up33_expect(bms_pending_migration_names($pdo) === [BMS_UP33_STEP], 'An attempt that stopped in the PHP step leaves only the step pending');
    $resume = bms_up33_helper($temporary);
    bms_up33_expect($resume['code'] === 0 && bms_pending_migration_names($pdo) === [] && bms_up33_keys() === $keys && bms_up33_wrong_keys() === [] && bms_up33_rows() === $rowsBefore && $keptSql() === $kept,
        'The helper resumes the PHP step, fills only the posts that had no key, and changes nothing else');

    // A posts table an older server created as COMPACT.
    bms_up33_undo();
    $pdo->exec("SET SESSION sql_mode = ''");
    $pdo->exec('ALTER TABLE `' . $prefix . 'posts` ROW_FORMAT=COMPACT');
    $pdo->exec('SET SESSION sql_mode = DEFAULT');
    bms_up33_expect(bms_up33_row_format() === 'compact', 'The fixture table is COMPACT, with 0033 pending again');
    $compact = bms_up33_helper($temporary);
    bms_up33_expect($compact['code'] === 0 && bms_pending_migration_names($pdo) === [] && bms_up33_row_format() === 'dynamic' && bms_up33_keys() === $keys, 'The helper rebuilds the COMPACT table as DYNAMIC and adds the keys');
    bms_up33_expect(bms_up33_wrong_keys() === [] && bms_up33_rows() === $rowsBefore && bms_up33_orders_differ() === [], 'Every post of the rebuilt table stores its place, and no other value changes');

    // An upgrade by an earlier version: its runner runs 0033's SQL and
    // cannot see the PHP step, which waits for this release's code. Until
    // the step runs, a list fills every post's place before it reads.
    bms_up33_undo();
    bms_up33_sql_only($temporary);
    bms_up33_expect(bms_pending_migration_names($pdo) === [BMS_UP33_STEP] && bms_up33_keys() === $keys
        && (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'posts` WHERE sort_time IS NOT NULL')->fetchColumn() === 0,
        'An earlier runner adds the columns and the keys, and leaves the PHP step pending with no place stored');
    $list = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require $argv[1]; foreach (bms_stream_query_page(["statuses" => ["published"]], 5)["pages"] as $page) { echo (string)$page["slug"], "\n"; }')
        . ' ' . escapeshellarg($temporary . '/_bonumark_stream/app/database.php') . ' 2>&1', $list, $code);
    bms_up33_expect($code === 0 && count($list) === 5 && bms_up33_wrong_keys() === [] && bms_up33_orders_differ() === [] && bms_up33_rows() === $rowsBefore,
        'The first list read fills the place of every post, and every list is in order, before the PHP step runs (Home starts ' . implode(', ', array_slice($list, 0, 3)) . ')');
    // A list still filling holds the fill lock: the step waits for it, so
    // no fill is writing when the steps after it change the posts.
    $lock = bms_stream_sort_keys_lock($pdo, $prefix);
    bms_up33_expect((int)$pdo->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn() === 1, 'The test holds the fill lock, as a list that is filling does');
    $waiting = proc_open([PHP_BINARY, $temporary . '/scripts/run-migrations.php', '--finish'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temporary);
    fclose($pipes[0]);
    usleep(2500000);
    $held = proc_get_status($waiting)['running'] && bms_pending_migration_names($pdo) === [BMS_UP33_STEP];
    $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($waiting);
    bms_up33_expect($held, 'While the lock is held, the PHP step waits and is not recorded');
    bms_up33_expect($code === 0 && str_contains($output, BMS_UP33_STEP) && bms_pending_migration_names($pdo) === [] && bms_up33_wrong_keys() === [] && bms_up33_rows() === $rowsBefore,
        'Once it is released, run-migrations.php --finish runs the PHP step, which finds nothing left to fill' . ($code === 0 ? '' : ': ' . $output));
} catch (Throwable $e) {
    bms_up33_expect(false, 'The 0033 upgrade test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($prefix . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    }
    bms_up33_remove_tree($temporary);
}

fwrite(STDOUT, "\nMigration 0033 upgrade test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
