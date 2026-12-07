<?php
/**
 * Upgrade regression test for migration 0035 (black installed-app colors).
 *
 * Builds a disposable install whose database is complete through 0034 and
 * holds settings, an account and posts, then upgrades it through the
 * owner-run migration helper. Checks that 0035 is the only pending
 * migration, and that for each pair of stored colors it:
 *
 * - rewrites the theme color only while it is the old default #111827, and
 *   the background color only while it is the old default #0f172a, in any
 *   letter case, to #000000;
 * - keeps every other value, such as an owner's own color, and adds no
 *   setting that is missing;
 * - changes nothing else: every other setting and every other table keeps
 *   its definition and every row;
 * - finds nothing to do when the helper runs again.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_upgrade35_ci_* tables are created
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

$source = (string)getenv('BMS_PWA_COLORS_TEST_SOURCE') ?: dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/bms-upgrade35-' . bin2hex(random_bytes(6));
$prefix = 'bms_upgrade35_ci_' . bin2hex(random_bytes(4)) . '_';
$pdo = null;
$checks = 0;
$failures = [];
const BMS_UP35_MIGRATION = '0035_pwa_default_colors';
const BMS_UP35_KEYS = ['pwa_theme_color', 'pwa_background_color'];

function bms_up35_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

/**
 * Every table but the upgrade's own records (the migrations ledger and the
 * upgrade history the helper writes), and every setting but the two colors:
 * its definition and a digest of all its rows.
 *
 * @return array<string,array{definition:string,rows:int,digest:string}>
 */
function bms_up35_snapshot(): array
{
    global $pdo, $prefix;
    $snapshot = [];
    foreach ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $table = substr((string)$table, strlen($prefix));
        if (in_array($table, ['migrations', 'upgrade_history'], true)) {
            continue;
        }
        $definition = (string)$pdo->query('SHOW CREATE TABLE `' . $prefix . $table . '`')->fetchColumn(1);
        $definition = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition) ?? $definition;
        $rows = $pdo->query('SELECT * FROM `' . $prefix . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
        if ($table === 'settings') {
            $rows = array_values(array_filter($rows, static fn(array $row): bool => !in_array($row['setting_key'], BMS_UP35_KEYS, true)));
        }
        $encoded = array_map(static fn(array $row): string => (string)json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $rows);
        sort($encoded);
        $snapshot[$table] = ['definition' => $definition, 'rows' => count($rows), 'digest' => hash('sha256', implode("\n", $encoded))];
    }
    ksort($snapshot);
    return $snapshot;
}

/** The two stored colors; null for a setting that is missing. */
function bms_up35_colors(): array
{
    global $pdo, $prefix;
    $colors = [];
    $statement = $pdo->prepare('SELECT setting_value FROM `' . $prefix . 'settings` WHERE setting_key = ?');
    foreach (BMS_UP35_KEYS as $key) {
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
        $colors[$key] = $value === false ? null : (string)$value;
    }
    return $colors;
}

/** Store the two colors (null removes the setting) and mark 0035 as not run. */
function bms_up35_store(?string $theme, ?string $background): void
{
    global $pdo, $prefix;
    foreach (array_combine(BMS_UP35_KEYS, [$theme, $background]) as $key => $value) {
        $pdo->prepare('DELETE FROM `' . $prefix . 'settings` WHERE setting_key = ?')->execute([$key]);
        if ($value !== null) {
            $pdo->prepare('INSERT INTO `' . $prefix . "settings` (setting_key, setting_value, updated_at) VALUES (?, ?, '2025-01-01 00:00:00')")->execute([$key, $value]);
        }
    }
    $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([BMS_UP35_MIGRATION]);
}

function bms_up35_helper(string $root): array
{
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run-migrations.php') . ' --run --confirm-backup --from-version=0.8.7 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

function bms_up35_remove_tree(string $path): void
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
    // The package under test ends at 0035.
    foreach (array_merge(glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [], glob($temporary . '/_bonumark_stream/migrations/php/*.php') ?: []) as $later) {
        if (strcmp(substr(basename($later), 0, 4), substr(BMS_UP35_MIGRATION, 0, 4)) > 0) {
            unlink($later);
        }
    }
    foreach (['media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($temporary . '/' . $directory)) {
            mkdir($temporary . '/' . $directory, 0700, true);
        }
    }
    $config = [
        'site_name' => 'Upgrade 0035 Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'America/Phoenix', 'base_url' => 'https://upgrade35.example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'mail_transport' => 'disabled',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($temporary . '/_bonumark_stream/installed.lock');
    require $temporary . '/_bonumark_stream/app/database.php';
    $pdo = bms_db();
    bms_database_require_supported($pdo);
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    // A database complete through 0034, recorded in the ledger as the
    // installer and earlier upgrades leave it.
    $migrationFiles = glob($temporary . '/_bonumark_stream/migrations/*.php') ?: [];
    sort($migrationFiles);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $prefix . 'migrations` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ledger = $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (?, UTC_TIMESTAMP())');
    $found = false;
    foreach ($migrationFiles as $file) {
        $name = basename($file, '.php');
        if ($name === BMS_UP35_MIGRATION) {
            $found = true;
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
    bms_up35_expect($found && bms_pending_migration_names($pdo) === [BMS_UP35_MIGRATION], 'The fixture starts complete through 0034 with only 0035 pending');

    // The site's content: settings, the owner, and a few posts.
    $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $setting->execute([$key, $value]);
        }
    }
    // Unrelated settings that hold the old colors keep them.
    $setting->execute(['homepage_eyebrow', 'Built on #0F172A']);
    $setting->execute(['site_footer_text', 'Colors #111827 and #0f172a']);
    $pdo->exec('INSERT INTO `' . $prefix . "users` (username, display_name, email, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', 'unused', 'admin', 'active', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    $ownerId = (int)$pdo->lastInsertId();
    $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, '2025-01-02', 'x', '2025-01-02 00:00:00', '2025-01-02 00:00:00', '2025-01-02 00:00:00')");
    for ($index = 1; $index <= 3; $index++) {
        $insert->execute([$ownerId, 'Post ' . $index, 'post-' . $index, 'Body with #111827 in it.', 'content/published/post-' . $index . '.md']);
    }
    bms_stream_sort_keys_fill_missing();

    $cases = [
        ['The old defaults', '#111827', '#0f172a', '#000000', '#000000'],
        ['The old defaults in capitals', '#111827', '#0F172A', '#000000', '#000000'],
        ['An own theme color with the old background', '#FF5500', '#0f172a', '#FF5500', '#000000'],
        ['The old theme color with an own background', '#111827', '#fafafa', '#000000', '#fafafa'],
        ['Own colors', '#123456', '#abcdef', '#123456', '#abcdef'],
        ['Each old default as the other setting', '#0f172a', '#111827', '#0f172a', '#111827'],
        ['Missing settings', null, null, null, null],
    ];
    $before = null;
    foreach ($cases as [$label, $theme, $background, $expectedTheme, $expectedBackground]) {
        bms_up35_store($theme, $background);
        $before ??= bms_up35_snapshot();
        $run = bms_up35_helper($temporary);
        $colors = bms_up35_colors();
        $expected = ['pwa_theme_color' => $expectedTheme, 'pwa_background_color' => $expectedBackground];
        bms_up35_expect($run['code'] === 0 && str_contains($run['output'], BMS_UP35_MIGRATION) && bms_pending_migration_names($pdo) === [] && $colors === $expected,
            $label . ' (' . json_encode($theme) . ', ' . json_encode($background) . ') become ' . json_encode($expectedTheme) . ', ' . json_encode($expectedBackground)
            . ($colors === $expected ? '' : ' — found ' . json_encode($colors)) . ($run['code'] === 0 ? '' : ' — helper: ' . $run['output']));
    }

    $after = bms_up35_snapshot();
    $changed = array_keys(array_filter($before ?? [], static fn(array $table, string $name): bool => ($after[$name] ?? null) !== $table, ARRAY_FILTER_USE_BOTH));
    bms_up35_expect($before !== null && $after === $before, 'Every other setting, table, and row is unchanged (' . count($after) . ' tables, ' . array_sum(array_column($after, 'rows')) . ' rows)' . ($changed === [] ? '' : ' — changed: ' . implode(', ', $changed)));

    bms_up35_store('#111827', '#0f172a');
    bms_up35_helper($temporary);
    $again = bms_up35_helper($temporary);
    bms_up35_expect($again['code'] === 0 && str_contains($again['output'], 'Pending migrations: 0') && bms_up35_colors() === ['pwa_theme_color' => '#000000', 'pwa_background_color' => '#000000'], 'Running the helper again finds nothing to do');
} catch (Throwable $e) {
    bms_up35_expect(false, 'The 0035 upgrade test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    }
    bms_up35_remove_tree($temporary);
}

fwrite(STDOUT, "\nMigration 0035 upgrade test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
