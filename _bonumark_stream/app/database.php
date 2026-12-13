<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/publication.php';
require_once __DIR__ . '/activitypub.php';
require_once __DIR__ . '/stream-order.php';
require_once __DIR__ . '/stream-sort-key.php';

function bms_table_prefix(): string
{
    $config = bms_config();
    $prefix = (string)($config['database']['prefix'] ?? 'bms_');
    $prefix = preg_replace('/[^A-Za-z0-9_]/', '', $prefix) ?? 'bms_';
    return $prefix !== '' ? $prefix : 'bms_';
}

function bms_table(string $name): string
{
    $name = preg_replace('/[^A-Za-z0-9_]/', '', $name) ?? '';
    return bms_table_prefix() . $name;
}

function bms_db_config(): array
{
    $config = bms_config();
    $db = $config['database'] ?? [];
    return is_array($db) ? $db : [];
}

function bms_has_database_config(): bool
{
    $db = bms_db_config();
    return !empty($db['name']) && !empty($db['user']) && array_key_exists('password', $db) && !empty($db['host']);
}


function bms_database_compatibility_requirements(): array
{
    return [
        'mysql' => ['label' => 'MySQL', 'minimum' => '8.0.0'],
        'mariadb' => ['label' => 'MariaDB', 'minimum' => '10.6.0'],
    ];
}

function bms_database_server_info_from_version(string $rawVersion): array
{
    $rawVersion = trim($rawVersion);
    $family = str_contains(strtolower($rawVersion), 'mariadb') ? 'mariadb' : 'mysql';
    $version = '';

    if ($family === 'mariadb' && preg_match('/(\d+\.\d+\.\d+)(?=-MariaDB)/i', $rawVersion, $matches) === 1) {
        $version = $matches[1];
    } elseif (preg_match('/\d+\.\d+\.\d+/', $rawVersion, $matches) === 1) {
        $version = $matches[0];
    }

    $requirements = bms_database_compatibility_requirements();
    $requirement = $requirements[$family] ?? ['label' => ucfirst($family), 'minimum' => ''];
    $minimum = (string)($requirement['minimum'] ?? '');
    $label = (string)($requirement['label'] ?? ucfirst($family));
    $supported = $version !== '' && $minimum !== '' && version_compare($version, $minimum, '>=');
    $display = $label . ($version !== '' ? ' ' . $version : ($rawVersion !== '' ? ' ' . $rawVersion : ' unknown version'));

    return [
        'family' => $family,
        'label' => $label,
        'version' => $version,
        'raw_version' => $rawVersion,
        'minimum' => $minimum,
        'supported' => $supported,
        'display' => $display,
        'message' => $supported
            ? $display . ' meets the Bonumark compatibility floor of ' . $label . ' ' . $minimum . '+.'
            : $display . ' is below or could not be matched to the Bonumark compatibility floor of ' . $label . ' ' . $minimum . '+.',
    ];
}

function bms_database_server_compatibility(PDO $pdo): array
{
    $rawVersion = '';
    try {
        $rawVersion = trim((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
    } catch (Throwable $e) {
        $rawVersion = '';
    }
    if ($rawVersion === '') {
        $value = $pdo->query('SELECT VERSION()')->fetchColumn();
        $rawVersion = trim((string)$value);
    }
    return bms_database_server_info_from_version($rawVersion);
}

function bms_database_require_supported(PDO $pdo): array
{
    $info = bms_database_server_compatibility($pdo);
    if (empty($info['supported'])) {
        throw new RuntimeException((string)$info['message'] . ' Use MySQL 8.0+ or MariaDB 10.6+; for production, prefer a database release still receiving vendor security updates.');
    }
    return $info;
}

/**
 * The PDO DSN for a database configuration. The host and database name go
 * into the DSN as written, so plain hosts, host:port, and [IPv6]:port keep
 * working. A semicolon would start another DSN parameter, so it is refused.
 */
function bms_db_dsn(array $db): string
{
    $host = (string)($db['host'] ?? 'localhost');
    $name = (string)($db['name'] ?? '');
    $charset = (string)($db['charset'] ?? 'utf8mb4');
    if (str_contains($host, ';')) {
        throw new RuntimeException('The database host in _bonumark_stream/config.php contains a semicolon, which Bonumark Stream does not accept. To use another port, write it as host:port, for example 127.0.0.1:3307.');
    }
    if (str_contains($name, ';')) {
        throw new RuntimeException('The database name in _bonumark_stream/config.php contains a semicolon, which Bonumark Stream does not accept.');
    }
    if (str_contains($charset, ';')) {
        throw new RuntimeException('The database charset in _bonumark_stream/config.php contains a semicolon, which Bonumark Stream does not accept.');
    }
    return "mysql:host={$host};dbname={$name};charset={$charset}";
}

/**
 * Validate a database host typed into the installer: a host name, an IPv4
 * address, or an IPv6 address in square brackets, each with an optional
 * :port from 1 to 65535. Returns a plain message, or '' when it is valid.
 */
function bms_database_host_input_error(string $host): string
{
    $message = 'Enter the database host as a name such as localhost or db.example.com, an IPv4 address such as 127.0.0.1, or an IPv6 address in square brackets such as [::1]. Add a port after a colon if you need one, for example 127.0.0.1:3307.';
    if (preg_match('/^\[([0-9A-Fa-f:.]{2,45})\](?::([0-9]{1,5}))?$/D', $host, $match) === 1) {
        if (filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $message;
        }
    } elseif (preg_match('/^([A-Za-z0-9._-]{1,253})(?::([0-9]{1,5}))?$/D', $host, $match) === 1) {
        $name = $match[1];
        $label = '[A-Za-z0-9_](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?';
        $valid = preg_match('/^[0-9.]+$/D', $name) === 1
            ? filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            : preg_match('/^' . $label . '(?:\.' . $label . ')*$/D', $name) === 1;
        if (!$valid) {
            return $message;
        }
    } else {
        return $message;
    }
    $port = (string)($match[2] ?? '');
    if ($port !== '' && ($port[0] === '0' || (int)$port > 65535)) {
        return 'The database port must be a number from 1 to 65535, without leading zeros.';
    }
    return '';
}

/**
 * Validate a database name typed into the installer. Returns a plain
 * message, or '' when it is valid.
 */
function bms_database_name_input_error(string $name): string
{
    if (preg_match('/^[\p{L}\p{N}_$-]{1,64}$/uD', $name) !== 1) {
        return 'The database name can contain only letters, numbers, underscores, hyphens, and dollar signs, and can be up to 64 characters long.';
    }
    return '';
}

function bms_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $db = bms_db_config();
    if (!bms_has_database_config()) {
        throw new RuntimeException('Bonumark Stream is not connected to a database yet. Run the installer.');
    }

    $user = (string)($db['user'] ?? '');
    $pass = (string)($db['password'] ?? '');

    $dsn = bms_db_dsn($db);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // All persisted system timestamps are canonical UTC. This removes any
    // dependence on the MySQL/MariaDB server's own session timezone for NOW().
    $pdo->exec("SET time_zone = '+00:00'");

    return $pdo;
}

function bms_db_test_connection(array $db): array
{
    $host = (string)($db['host'] ?? 'localhost');
    $name = (string)($db['name'] ?? '');
    $user = (string)($db['user'] ?? '');
    $pass = (string)($db['password'] ?? '');

    if ($name === '' || $user === '' || $host === '') {
        throw new RuntimeException('Database host, name, and username are required.');
    }

    $dsn = bms_db_dsn($db);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return bms_database_require_supported($pdo);
}

function bms_db_supports_mysql(): bool
{
    return extension_loaded('pdo') && in_array('mysql', PDO::getAvailableDrivers(), true);
}

/** The settings read in this request, by key, shared by bms_setting() and bms_set_setting(). */
function &bms_setting_cache(): array
{
    static $cache = [];
    return $cache;
}

/** Forget the settings read in this request, so the next read asks the database. */
function bms_setting_forget(): void
{
    $cache = &bms_setting_cache();
    $cache = [];
}

function bms_setting(string $key, mixed $default = null): mixed
{
    $cache = &bms_setting_cache();
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    if (!bms_is_installed() || !bms_has_database_config()) {
        $config = bms_config();
        return $config[$key] ?? $default;
    }

    try {
        $stmt = bms_db()->prepare('SELECT setting_value FROM ' . bms_table('settings') . ' WHERE setting_key = :setting_key LIMIT 1');
        $stmt->execute(['setting_key' => $key]);
        $value = $stmt->fetchColumn();
        if ($value === false) {
            $cache[$key] = $default;
            return $default;
        }
        $cache[$key] = $value;
        return $value;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_setting', $e);
        $config = bms_config();
        return $config[$key] ?? $default;
    }
}

function bms_set_setting(string $key, string $value): void
{
    $recompute = in_array($key, bms_stream_sort_key_settings(), true) && (string)bms_setting($key, '') !== $value;
    $sql = 'INSERT INTO ' . bms_table('settings') . ' (setting_key, setting_value, updated_at) VALUES (:setting_key, :setting_value, NOW()) '
        . 'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()';
    $stmt = bms_db()->prepare($sql);
    $stmt->execute(['setting_key' => $key, 'setting_value' => $value]);
    // A later read in this request returns what was written.
    $cache = &bms_setting_cache();
    $cache[$key] = $value;
    if ($recompute) {
        // The timezone, the published-time cutover, and the indexing
        // policy decide each post's stored place in the Stream order.
        bms_stream_sort_keys_refresh_all();
    }
}

function bms_migration_error_is_idempotent(Throwable $e, string $statement): bool
{
    $message = strtolower($e->getMessage());
    $statement = strtolower($statement);

    $safeMessages = [
        'duplicate column name',
        'duplicate key name',
        'check that column/key exists',
        'already exists',
    ];
    foreach ($safeMessages as $needle) {
        if (str_contains($message, $needle)) {
            return true;
        }
    }

    if (str_contains($statement, 'drop index') && (str_contains($message, 'check that column/key exists') || str_contains($message, "can't drop"))) {
        return true;
    }

    return false;
}

function bms_exec_migration_statement(PDO $pdo, string $statement, string $prefix): void
{
    $sql = str_replace('{{prefix}}', $prefix, $statement);
    if (preg_match('/{{[A-Za-z0-9_]+}}/', $sql, $matches)) {
        throw new RuntimeException('Migration contains an unsupported table placeholder: ' . $matches[0]);
    }
    try {
        $pdo->exec($sql);
    } catch (Throwable $e) {
        if (bms_migration_error_is_idempotent($e, $sql)) {
            return;
        }
        throw $e;
    }
}

/**
 * This release's migrations, as name => file, in the order they run. There
 * are two kinds, in two folders, and the migration ledger records both by
 * name, so a name is used once across the two:
 *
 * - An SQL migration, migrations/NNNN_name.php, returns a list of SQL
 *   statements: the only form the migration runner of every earlier version
 *   accepts. In an upgrade, the upgrader of the version a site runs copies
 *   this release's files and then runs these with its own runner.
 * - A PHP step, migrations/php/NNNN_name.php (bms_migration_step_files()),
 *   returns a closure for work SQL cannot do, such as computing values with
 *   the application's own functions. The runners of earlier versions read
 *   only the top folder and never see it.
 */
function bms_migration_files(): array
{
    $files = [];
    foreach (glob(bms_root_path('migrations/*.php')) ?: [] as $file) {
        $files[basename($file, '.php')] = $file;
    }
    ksort($files, SORT_STRING);
    return $files;
}

/**
 * This release's PHP steps, as name => file, in the order they run. A step
 * runs only in a process that loaded this release's code, after every SQL
 * migration: an upgrader's process loaded the code of the version it
 * replaces, so it leaves them to bms_finish_migration_steps().
 */
function bms_migration_step_files(): array
{
    $files = [];
    foreach (glob(bms_root_path('migrations/php/*.php')) ?: [] as $file) {
        $files[basename($file, '.php')] = $file;
    }
    ksort($files, SORT_STRING);
    return $files;
}

/** The SQL statements of migration $name, read from $file. */
function bms_migration_statements(string $name, string $file): array
{
    $statements = require $file;
    if (!is_array($statements)) {
        throw new RuntimeException('Migration did not return a statement list: ' . $name);
    }
    foreach ($statements as $index => $statement) {
        if (!is_int($index) || !is_string($statement) || trim($statement) === '') {
            throw new RuntimeException('Migration must return a numeric list of SQL statement strings: ' . $name);
        }
    }
    return $statements;
}

/**
 * Run PHP step $name, read from $file, and record it in the ledger. The
 * step is a closure that receives the connection and the table prefix. It
 * runs outside a transaction, so it holds no lock on the rows it has
 * written while it works on the rest, and it is recorded only once it has
 * finished: it must be safe to run again after an interrupted attempt.
 */
function bms_run_migration_step(PDO $pdo, string $prefix, string $name, string $file): void
{
    $step = require $file;
    if (!$step instanceof Closure) {
        throw new RuntimeException('A PHP step must return a closure: ' . $name);
    }
    $step($pdo, $prefix);
    $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (:migration, NOW())')
        ->execute(['migration' => $name]);
}

/**
 * MySQL/MariaDB implicitly commit many DDL statements. Keep the migration
 * runner honest: DDL migrations are resumable, not transactional. A failed
 * migration is never recorded as complete, and its idempotent statements can
 * safely be retried on the next run.
 */
function bms_migration_statement_is_ddl(string $statement): bool
{
    return preg_match('/^\s*(?:ALTER|CREATE|DROP|RENAME|TRUNCATE)\b/i', $statement) === 1;
}

function bms_migration_contains_ddl(array $statements): bool
{
    foreach ($statements as $statement) {
        if (is_string($statement) && bms_migration_statement_is_ddl($statement)) {
            return true;
        }
    }
    return false;
}

function bms_normalize_utc_datetime(string $value): string
{
    $value = trim($value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
        return '';
    }
    try {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Resolve the first UTC-published timestamp without rewriting posts.
 *
 * Valid cutovers are preserved. The legacy 1970 marker is repaired from the
 * earliest known 0.5.23/0.5.24 upgrade, a fresh UTC-era install marker, or the
 * start of a direct pre-0.5.23 upgrade. The last fallback is the current UTC
 * upgrade time, never 1970, so old local values are not silently reclassified.
 */
function bms_resolve_stream_published_at_utc_cutover(array $context): array
{
    $existing = bms_normalize_utc_datetime((string)($context['existing_cutover'] ?? ''));
    if ($existing !== '' && $existing !== '1970-01-01 00:00:00') {
        return ['cutover' => $existing, 'source' => 'preserved'];
    }

    $history = bms_normalize_utc_datetime((string)($context['history_cutover'] ?? ''));
    if ($history !== '') {
        return ['cutover' => $history, 'source' => 'upgrade_history'];
    }

    $freshBaseline = trim((string)($context['fresh_install_baseline'] ?? ''));
    $installedAt = bms_normalize_utc_datetime((string)($context['installed_at'] ?? ''));
    if ($freshBaseline !== '' && version_compare($freshBaseline, '0.5.23', '>=') && $installedAt !== '') {
        return ['cutover' => $installedAt, 'source' => 'fresh_install_lock'];
    }

    $fromVersion = trim((string)($context['from_version'] ?? ''));
    $now = bms_normalize_utc_datetime((string)($context['now'] ?? '')) ?: gmdate('Y-m-d H:i:s');
    if ($fromVersion !== '' && version_compare($fromVersion, '0.5.23', '<')) {
        return ['cutover' => $now, 'source' => 'direct_legacy_upgrade'];
    }

    if ($freshBaseline !== '' && version_compare($freshBaseline, '0.5.23', '<')) {
        return ['cutover' => $now, 'source' => 'legacy_baseline_upgrade'];
    }

    return ['cutover' => $now, 'source' => 'upgrade_time_fallback'];
}

function bms_database_table_exists(PDO $pdo, string $table): bool
{
    // MariaDB does not accept a bound parameter in SHOW TABLES LIKE.
    // Quote the literal explicitly instead of using a native prepared statement.
    $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table));
    return $stmt !== false && (bool)$stmt->fetchColumn();
}

function bms_database_setting_value(PDO $pdo, string $prefix, string $key): string
{
    $stmt = $pdo->prepare('SELECT setting_value FROM `' . $prefix . 'settings` WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute(['setting_key' => $key]);
    $value = $stmt->fetchColumn();
    return $value === false ? '' : (string)$value;
}

function bms_database_set_setting(PDO $pdo, string $prefix, string $key, string $value): void
{
    $stmt = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (:setting_key, :setting_value, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()');
    $stmt->execute(['setting_key' => $key, 'setting_value' => $value]);
}

function bms_prepare_stream_published_at_utc_cutover(PDO $pdo, string $prefix, string $fromVersion = ''): array
{
    $existing = bms_database_setting_value($pdo, $prefix, 'stream_published_at_utc_cutover');
    $history = '';
    $upgradeHistoryTable = $prefix . 'upgrade_history';
    if (bms_database_table_exists($pdo, $upgradeHistoryTable)) {
        $historyStmt = $pdo->query("SELECT DATE_FORMAT(MIN(ran_at), '%Y-%m-%d %H:%i:%s') FROM `{$upgradeHistoryTable}` WHERE status = 'complete' AND to_version IN ('0.5.23', '0.5.24')");
        $history = $historyStmt ? (string)($historyStmt->fetchColumn() ?: '') : '';
    }
    $installedAt = is_file(bms_installed_lock_path()) ? gmdate('Y-m-d H:i:s', (int)filemtime(bms_installed_lock_path())) : '';

    $resolved = bms_resolve_stream_published_at_utc_cutover([
        'existing_cutover' => $existing,
        'history_cutover' => $history,
        'fresh_install_baseline' => bms_database_setting_value($pdo, $prefix, 'fresh_install_baseline'),
        'installed_at' => $installedAt,
        'from_version' => $fromVersion,
        'now' => gmdate('Y-m-d H:i:s'),
    ]);

    if (($resolved['source'] ?? '') === 'preserved') {
        return $resolved;
    }

    bms_database_set_setting($pdo, $prefix, 'stream_published_at_utc_cutover', (string)$resolved['cutover']);
    bms_database_set_setting($pdo, $prefix, 'stream_published_at_utc_cutover_source', (string)$resolved['source']);
    return $resolved;
}

/**
 * A new site's schema: every SQL migration, then every PHP step, each
 * recorded in the ledger. The installer's process runs this release's code.
 */
function bms_install_schema(PDO $pdo, string $prefix): void
{
    $prefix = preg_replace('/[^A-Za-z0-9_]/', '', $prefix) ?: 'bms_';
    // 0001 creates the ledger, and is recorded last.
    $record = static function (string $name) use ($pdo, $prefix): void {
        $pdo->prepare('INSERT IGNORE INTO `' . $prefix . 'migrations` (migration, ran_at) VALUES (:migration, NOW())')
            ->execute(['migration' => $name]);
    };

    foreach (bms_migration_files() as $name => $file) {
        foreach (bms_migration_statements($name, $file) as $statement) {
            bms_exec_migration_statement($pdo, $statement, $prefix);
        }
        if ($name !== '0001_initial_schema') {
            $record($name);
        }
    }
    foreach (bms_migration_step_files() as $name => $file) {
        bms_run_migration_step($pdo, $prefix, $name, $file);
    }
    $record('0001_initial_schema');
}

/** The names the migration ledger records, as name => true. */
function bms_migration_ledger(PDO $pdo, string $prefix): array
{
    $done = [];
    foreach ($pdo->query('SELECT migration FROM `' . $prefix . 'migrations`')->fetchAll() as $row) {
        $name = trim((string)($row['migration'] ?? ''));
        if ($name !== '') {
            $done[$name] = true;
        }
    }
    return $done;
}

/**
 * Return the names of the installed software's migrations, SQL migrations
 * first and then PHP steps, that the database migration ledger does not
 * record. This helper is read-only.
 *
 * @return list<string>
 */
function bms_pending_migration_names(?PDO $pdo = null): array
{
    if (!bms_has_database_config()) {
        return [];
    }

    $pdo = $pdo ?? bms_db();
    $prefix = bms_table_prefix();
    $packageMigrations = array_merge(array_keys(bms_migration_files()), array_keys(bms_migration_step_files()));
    if ($packageMigrations === []) {
        return [];
    }

    if (!bms_database_table_exists($pdo, $prefix . 'migrations')) {
        return $packageMigrations;
    }

    $done = bms_migration_ledger($pdo, $prefix);
    return array_values(array_filter(
        $packageMigrations,
        static fn(string $name): bool => !isset($done[$name])
    ));
}

function bms_record_manual_upgrade_history(string $fromVersion, string $toVersion, array $ran): void
{
    $fromVersion = trim($fromVersion);
    $toVersion = trim($toVersion);
    if ($toVersion === '') {
        return;
    }

    $notes = 'Manual owner-run migration workflow. Migrations: ' . ($ran ? implode(', ', $ran) : 'none');
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('upgrade_history') . ' (from_version, to_version, status, notes, ran_at) VALUES (:from_version, :to_version, :status, :notes, NOW())');
    $stmt->execute([
        'from_version' => $fromVersion,
        'to_version' => $toVersion,
        'status' => 'complete',
        'notes' => $notes,
    ]);
}

/** Another process holds the migration lock. */
final class BmsMigrationLockedException extends RuntimeException
{
}

/**
 * Take the migration lock, which every migration runner since v0.4 takes,
 * and return its handle for bms_migration_unlock(). Throws
 * BmsMigrationLockedException if another process holds it.
 *
 * @return resource
 */
function bms_migration_lock()
{
    $lockPath = bms_root_path('tmp/migration.lock');
    $lockDir = dirname($lockPath);
    if (!is_dir($lockDir)) {
        mkdir($lockDir, 0755, true);
    }
    $lockHandle = fopen($lockPath, 'c');
    if (!$lockHandle) {
        throw new RuntimeException('Could not create migration lock file.');
    }
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new BmsMigrationLockedException('Another migration or upgrade appears to be running. Try again in a moment.');
    }
    return $lockHandle;
}

/** @param resource $lockHandle */
function bms_migration_unlock($lockHandle): void
{
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}

/**
 * Run this release's pending migrations: every SQL migration, in order,
 * then, when $steps is true, every PHP step. Returns the names that ran.
 *
 * The upgrader passes false. Its process loaded the code of the version it
 * replaces before it copied this release's files, so a PHP step would run
 * there with that version's functions; the first request or process that
 * runs this release finishes the steps (bms_finish_migration_steps()).
 */
function bms_run_migrations(string $fromVersion = '', bool $steps = true): array
{
    if (!bms_has_database_config()) {
        return [];
    }

    $lockHandle = bms_migration_lock();
    try {
        $pdo = bms_db();
        $prefix = bms_table_prefix();
        $migrationTable = $prefix . 'migrations';
        $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $migrationTable . '` (migration VARCHAR(120) NOT NULL PRIMARY KEY, ran_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $done = bms_migration_ledger($pdo, $prefix);

        // Repair the old 1970 timestamp marker before migrations run. This is
        // intentionally upgrade-safe and leaves valid current cutovers untouched.
        $cutover = bms_prepare_stream_published_at_utc_cutover($pdo, $prefix, $fromVersion);

        $ran = [];
        foreach (bms_migration_files() as $name => $file) {
            if (isset($done[$name])) {
                continue;
            }

            $statements = bms_migration_statements($name, $file);
            $usesDdl = bms_migration_contains_ddl($statements);
            $startedTransaction = false;
            try {
                // MySQL/MariaDB auto-commit DDL, so only DML-only migrations use
                // transactions. DDL migrations remain idempotent and are marked
                // complete only after every statement has succeeded.
                if (!$usesDdl && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $startedTransaction = true;
                }
                foreach ($statements as $statement) {
                    bms_exec_migration_statement($pdo, $statement, $prefix);
                }
                $stmt = $pdo->prepare('INSERT IGNORE INTO `' . $migrationTable . '` (migration, ran_at) VALUES (:migration, NOW())');
                $stmt->execute(['migration' => $name]);
                if ($startedTransaction && $pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (Throwable $e) {
                if ($startedTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $ran[] = $name;
        }
        if ($steps) {
            foreach (bms_migration_step_files() as $name => $file) {
                if (!isset($done[$name])) {
                    bms_run_migration_step($pdo, $prefix, $name, $file);
                    $ran[] = $name;
                }
            }
        }
        // A changed cutover moves posts published before it. When migration
        // 0033 runs now, every key is empty until its PHP step computes them
        // with the new cutover; otherwise recompute the keys stored before.
        if (($cutover['source'] ?? 'preserved') !== 'preserved' && !in_array('0033_posts_stream_order', $ran, true)) {
            bms_setting_forget();
            bms_stream_sort_keys_refresh_all();
        }
        return $ran;
    } finally {
        bms_migration_unlock($lockHandle);
    }
}

/**
 * Finish the PHP steps an upgrade left pending, in this process, which must
 * run this release's code. Admin calls it for the owner
 * (bms_finish_migration_steps_for_owner()), and so does
 * scripts/run-migrations.php --finish, which the deployment check runs at
 * the end of an upgrade by scripts/deploy-update.php.
 *
 * It runs nothing while an upgrade recovery is recorded or an SQL migration
 * is pending: the upgrade itself has not finished, and resuming it, or
 * scripts/run-migrations.php --run after a database backup, runs those
 * first. It skips a run while another process holds the migration lock.
 * The first call in a request does the work; a later one returns its
 * result. A step that fails is logged.
 *
 * @return array{status:string,ran:list<string>,pending:list<string>,error:?Throwable}
 *   status 'current' (no step pending), 'ran', 'recovery', 'sql_pending',
 *   'busy' or 'failed'; pending lists what the ledger still lacks.
 */
function bms_finish_migration_steps(): array
{
    static $result = null;
    if ($result !== null) {
        return $result;
    }
    $result = ['status' => 'current', 'ran' => [], 'pending' => [], 'error' => null];
    if (!bms_has_database_config()) {
        return $result;
    }
    try {
        $pending = bms_pending_migration_names();
        $steps = array_values(array_intersect($pending, array_keys(bms_migration_step_files())));
        $result['pending'] = $pending;
        if ($steps === []) {
            return $result;
        }
        if (bms_upgrade_recovery_state() !== []) {
            $result['status'] = 'recovery';
            return $result;
        }
        if (count($steps) < count($pending)) {
            $result['status'] = 'sql_pending';
            return $result;
        }
        // A step reads every post: a web request gets the time Admin gives
        // a bulk action.
        if (PHP_SAPI !== 'cli' && function_exists('set_time_limit')) {
            @set_time_limit(240);
        }
        $result['ran'] = bms_run_migrations();
        $result['status'] = 'ran';
        $result['pending'] = bms_pending_migration_names();
    } catch (BmsMigrationLockedException $e) {
        $result['status'] = 'busy';
    } catch (Throwable $e) {
        bms_log_sanitized_exception('migration-steps', $e);
        $result['status'] = 'failed';
        $result['error'] = $e;
        try {
            $result['pending'] = bms_pending_migration_names();
        } catch (Throwable $ignored) {
        }
    }
    return $result;
}


/**
 * Forward-only upgrade recovery state.
 *
 * MySQL/MariaDB DDL auto-commits, so an upgrade that has entered the
 * migration phase must keep compatible software files in place. This
 * marker survives request boundaries and lets the upgrader resume safely.
 */
function bms_upgrade_recovery_marker_path(): string
{
    return bms_root_path('data/upgrade-recovery.json');
}

function bms_upgrade_recovery_state(): array
{
    $path = bms_upgrade_recovery_marker_path();
    if (!is_file($path)) {
        return [];
    }

    $state = json_decode((string)file_get_contents($path), true);
    if (!is_array($state)) {
        return [];
    }

    $status = (string)($state['status'] ?? '');
    if (!in_array($status, ['migration_in_progress', 'recovery_required'], true)) {
        return [];
    }

    return [
        'status' => $status,
        'phase' => (string)($state['phase'] ?? 'database_migration'),
        'from_version' => trim((string)($state['from_version'] ?? '')),
        'to_version' => trim((string)($state['to_version'] ?? '')),
        'backup_path' => trim((string)($state['backup_path'] ?? '')),
        'started_at' => trim((string)($state['started_at'] ?? '')),
        'updated_at' => trim((string)($state['updated_at'] ?? '')),
        'package_sha256' => bms_upgrade_recovery_clean_sha256((string)($state['package_sha256'] ?? '')),
    ];
}

/** A lowercase SHA-256 hex digest, or '' when the value is not one. */
function bms_upgrade_recovery_clean_sha256(string $value): string
{
    $value = strtolower(trim($value));
    return preg_match('/^[a-f0-9]{64}$/', $value) === 1 ? $value : '';
}

function bms_write_upgrade_recovery_state(array $state): void
{
    $status = (string)($state['status'] ?? '');
    if (!in_array($status, ['migration_in_progress', 'recovery_required'], true)) {
        throw new RuntimeException('Upgrade recovery state is invalid.');
    }

    $payload = [
        'status' => $status,
        'phase' => (string)($state['phase'] ?? 'database_migration'),
        'from_version' => trim((string)($state['from_version'] ?? '')),
        'to_version' => trim((string)($state['to_version'] ?? '')),
        'backup_path' => trim((string)($state['backup_path'] ?? '')),
        'started_at' => trim((string)($state['started_at'] ?? gmdate('c'))),
        'updated_at' => gmdate('c'),
        // The release ZIP whose migrations started. Recovery resumes with
        // that exact package unless the owner explicitly accepts another.
        'package_sha256' => bms_upgrade_recovery_clean_sha256((string)($state['package_sha256'] ?? '')),
    ];

    $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Could not encode the upgrade recovery state.');
    }

    bms_write_file(bms_upgrade_recovery_marker_path(), $encoded . "\n");
}

function bms_clear_upgrade_recovery_state(): void
{
    $path = bms_upgrade_recovery_marker_path();
    if (is_file($path) && !@unlink($path)) {
        throw new RuntimeException('Could not clear the completed upgrade recovery marker.');
    }
}

/**
 * The settings a new site starts with: bms_default_settings(), with the
 * values the owner entered in the installer ($site and $admin), and the
 * settings config.php has no default for. install.php stores exactly these,
 * after the migrations; bms_db_insert_initial_data() stores them for tests.
 */
function bms_initial_settings(array $site, array $admin): array
{
    $settings = bms_default_settings();
    foreach (['site_name', 'site_tagline', 'timezone', 'base_path', 'base_url', 'public_path'] as $key) {
        if (isset($site[$key])) {
            $settings[$key] = (string)$site[$key];
        }
    }
    if (isset($admin['display_name'])) {
        $settings['author_name'] = (string)$admin['display_name'];
    }
    $email = (string)($admin['email'] ?? '');
    return array_merge($settings, [
        'site_admin_email' => $email,
        'mail_from_name' => $settings['site_name'],
        'mail_from_email' => $email,
        'default_editor_mode' => 'visual',
        'homepage_mode' => 'stream',
        'homepage_eyebrow' => 'Own your short-form publishing',
        'site_footer_text' => '',
        'primary_navigation_enabled' => '0',
        'primary_navigation' => json_encode([
            ['label' => 'Home', 'url' => '/', 'target' => '_self'],
        ], JSON_UNESCAPED_SLASHES),
        // The version that installed the site.
        'fresh_install_baseline' => bms_version(),
        'version' => bms_version(),
    ]);
}

function bms_db_insert_initial_data(array $site, array $admin): void
{
    $pdo = bms_db();
    foreach (bms_initial_settings($site, $admin) as $key => $value) {
        bms_set_setting($key, (string)$value);
    }
    // From here on settings are read from the database, as after the
    // installer: a test may then change one in the table directly.
    bms_setting_forget();

    $adminEmail = trim((string)$admin['email']);
    $stmt = $pdo->prepare('INSERT INTO ' . bms_table('users') . ' (username, display_name, email, email_normalized, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (:username, :display_name, :email, :email_normalized, :email_verified_at, :password_hash, :role, :status, NOW(), NOW())');
    $stmt->execute([
        'username' => bms_normalize_username((string)$admin['username']),
        'display_name' => trim((string)$admin['display_name']),
        'email' => $adminEmail,
        'email_normalized' => $adminEmail !== '' ? strtolower($adminEmail) : null,
        'email_verified_at' => gmdate('Y-m-d H:i:s'),
        'password_hash' => password_hash((string)$admin['password'], PASSWORD_DEFAULT),
        'role' => 'admin',
        'status' => 'active',
    ]);
}

function bms_current_user_id(): ?int
{
    $id = $_SESSION['bms_user_id'] ?? null;
    return is_numeric($id) ? (int)$id : null;
}


function bms_database_content_enabled(): bool
{
    if (!bms_is_installed() || !bms_has_database_config()) {
        return false;
    }
    try {
        return (string)bms_setting('content_storage_mode', 'database') === 'database';
    } catch (Throwable $e) {
        return true;
    }
}

function bms_content_status_for_section(string $section): string
{
    $section = trim($section, '/');
    if ($section === 'scheduled') {
        return 'scheduled';
    }
    return str_contains($section, 'published') ? 'published' : 'draft';
}

function bms_content_type_for_section(string $section): string
{
    return str_starts_with(trim($section, '/'), 'pages/') ? 'page' : 'stream';
}

function bms_section_for_content(string $postType, string $status): string
{
    $postType = $postType === 'page' ? 'page' : 'stream';
    $status = in_array($status, ['draft', 'published', 'scheduled'], true) ? $status : 'draft';
    if ($postType === 'page') {
        return $status === 'published' ? 'pages/published' : 'pages/drafts';
    }
    if ($status === 'scheduled') {
        return 'scheduled';
    }
    return $status === 'published' ? 'published' : 'drafts';
}

function bms_database_content_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!bms_is_installed() || !bms_has_database_config()) {
        $ready = false;
        return false;
    }
    try {
        $stmt = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('posts') . " LIKE 'content_body'");
        $ready = (bool)$stmt->fetch();
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * True once migration 0030 has added posts.federation_withheld. Only a found
 * column is cached, so a site part way through its upgrade sees the column as
 * soon as the migration adds it.
 */
function bms_posts_federation_withheld_ready(): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!bms_is_installed() || !bms_has_database_config()) {
        return false;
    }
    $stmt = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('posts') . " LIKE 'federation_withheld'");
    $ready = $stmt !== false && (bool)$stmt->fetch();
    return $ready;
}

/**
 * True when this Stream Post is withheld from ActivityPub followers: it was
 * published without reaching them, by an import the owner did not choose to
 * federate (see bms_publication_import()) or while ActivityPub was not
 * recording publications (see bms_activitypub_transition_is_withheld()). A
 * database error is thrown, so a caller deciding whether to federate fails
 * closed.
 */
function bms_post_federation_withheld(int $postId): bool
{
    if ($postId < 1 || !bms_posts_federation_withheld_ready()) {
        return false;
    }
    $stmt = bms_db()->prepare('SELECT federation_withheld FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $postId]);
    return (int)$stmt->fetchColumn() === 1;
}

/** Store whether a Stream Post is withheld from ActivityPub followers. */
function bms_set_post_federation_withheld(int $postId, bool $withheld): void
{
    if ($postId < 1 || !bms_posts_federation_withheld_ready()) {
        return;
    }
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('posts') . " SET federation_withheld = :withheld WHERE id = :id AND post_type = 'stream'");
    $stmt->execute(['withheld' => $withheld ? 1 : 0, 'id' => $postId]);
    bms_stream_sort_key_refresh($postId);
}

function bms_content_front_matter_for_database(array $page): array
{
    $frontMatter = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    foreach (['seo_title','robots','featured_media','media_gallery','stream_created_at','scheduled_at','link_preview_url','link_preview_title','link_preview_description','link_preview_image','link_preview_site_name','location_place_id','location_name','location_category','location_area','location_locality','location_region','location_country','location_display_mode'] as $key) {
        if (array_key_exists($key, $page) && !array_key_exists($key, $frontMatter)) {
            $frontMatter[$key] = $page[$key];
        }
    }
    return $frontMatter;
}

function bms_database_content_raw(array $page): string
{
    return bms_build_markdown_document([
        'title' => (string)($page['title'] ?? 'Untitled'),
        'slug' => (string)($page['slug'] ?? ''),
        'status' => (string)($page['status'] ?? 'draft'),
        'content_type' => (string)($page['content_type'] ?? $page['post_type'] ?? 'stream'),
        'date' => (string)($page['date'] ?? date('Y-m-d')),
        'description' => (string)($page['description'] ?? ''),
        'category' => (string)($page['category'] ?? 'Stream'),
        'tags' => $page['tags'] ?? [],
        'featured_media' => (string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($page['media_gallery'] ?? $page['front_matter']['media_gallery'] ?? [], (string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? '')),
        'stream_created_at' => (string)($page['stream_created_at'] ?? $page['front_matter']['stream_created_at'] ?? ''),
        'scheduled_at' => (string)($page['scheduled_at'] ?? $page['front_matter']['scheduled_at'] ?? ''),
        'seo_title' => (string)($page['seo_title'] ?? $page['front_matter']['seo_title'] ?? ''),
        'robots' => (string)($page['robots'] ?? $page['front_matter']['robots'] ?? ''),
        'link_preview_url' => (string)($page['link_preview_url'] ?? $page['front_matter']['link_preview_url'] ?? ''),
        'link_preview_title' => (string)($page['link_preview_title'] ?? $page['front_matter']['link_preview_title'] ?? ''),
        'link_preview_description' => (string)($page['link_preview_description'] ?? $page['front_matter']['link_preview_description'] ?? ''),
        'link_preview_image' => (string)($page['link_preview_image'] ?? $page['front_matter']['link_preview_image'] ?? ''),
        'link_preview_site_name' => (string)($page['link_preview_site_name'] ?? $page['front_matter']['link_preview_site_name'] ?? ''),
        'location_place_id' => (string)($page['location_place_id'] ?? $page['front_matter']['location_place_id'] ?? ''),
        'location_name' => (string)($page['location_name'] ?? $page['front_matter']['location_name'] ?? ''),
        'location_category' => (string)($page['location_category'] ?? $page['front_matter']['location_category'] ?? ''),
        'location_area' => (string)($page['location_area'] ?? $page['front_matter']['location_area'] ?? ''),
        'location_locality' => (string)($page['location_locality'] ?? $page['front_matter']['location_locality'] ?? ''),
        'location_region' => (string)($page['location_region'] ?? $page['front_matter']['location_region'] ?? ''),
        'location_country' => (string)($page['location_country'] ?? $page['front_matter']['location_country'] ?? ''),
        'location_display_mode' => (string)($page['location_display_mode'] ?? $page['front_matter']['location_display_mode'] ?? ''),
    ], (string)($page['body'] ?? ''));
}

function bms_database_row_to_content_page(array $row): array
{
    $frontMatter = [];
    $encoded = (string)($row['content_front_matter'] ?? '');
    if ($encoded !== '') {
        $decoded = json_decode($encoded, true);
        if (is_array($decoded)) {
            $frontMatter = $decoded;
        }
    }

    $postType = (string)($row['post_type'] ?? 'stream') === 'page' ? 'page' : 'stream';
    $rawStatus = (string)($row['status'] ?? 'draft');
    $status = in_array($rawStatus, ['draft', 'published', 'scheduled'], true) ? $rawStatus : 'draft';
    $section = bms_section_for_content($postType, $status);
    $slug = bms_slugify((string)($row['slug'] ?? ''));
    $filename = basename((string)($row['markdown_path'] ?? ''));
    if ($filename === '' || $filename === '.') {
        $filename = ($slug !== '' ? $slug : 'content-' . (int)($row['id'] ?? 0)) . '.md';
    }
    $body = (string)($row['content_body'] ?? '');
    $path = trim((string)($row['markdown_path'] ?? ''));

    $date = (string)($row['date_published'] ?? '');
    if ($date === '' || $date === '0000-00-00') {
        $date = substr((string)($row['published_at'] ?? $row['created_at'] ?? date('Y-m-d')), 0, 10);
    }
    $streamCreatedAt = (string)($frontMatter['stream_created_at'] ?? ($row['published_at'] ?? $row['created_at'] ?? ''));
    if ($status === 'published' && trim((string)($row['scheduled_at'] ?? '')) !== '') {
        $streamCreatedAt = (string)$row['scheduled_at'];
    } elseif ($status === 'published' && trim((string)($row['published_at'] ?? '')) !== '') {
        $streamCreatedAt = (string)$row['published_at'];
    }

    $page = [
        'post_id' => (int)($row['id'] ?? 0),
        'author_id' => isset($row['author_id']) ? (int)$row['author_id'] : 0,
        'title' => (string)($row['title'] ?? ($postType === 'page' ? 'Untitled Page' : 'Untitled')),
        'slug' => $slug,
        'status' => $status,
        'content_type' => $postType,
        'post_type' => $postType,
        'description' => (string)($row['description'] ?? ''),
        'category' => (string)($row['category'] ?? ($postType === 'page' ? 'Page' : 'Stream')),
        'category_slug' => (string)($row['category_slug'] ?? ($postType === 'page' ? 'page' : 'stream')),
        'date' => $date,
        'created_at' => (string)($row['created_at'] ?? ''),
        'updated_at' => (string)($row['updated_at'] ?? ''),
        'published_at' => (string)($row['published_at'] ?? ''),
        'scheduled_at' => (string)($row['scheduled_at'] ?? $frontMatter['scheduled_at'] ?? ''),
        'content_hash' => (string)($row['content_hash'] ?? ''),
        'is_pinned' => $postType === 'stream' && $status === 'published' && !empty($row['is_pinned']),
        'pinned_at' => $postType === 'stream' && $status === 'published' ? (string)($row['pinned_at'] ?? '') : '',
        'date_published' => (string)($row['date_published'] ?? ''),
        'body' => $body,
        'front_matter' => $frontMatter,
        'featured_media' => (string)($frontMatter['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], (string)($frontMatter['featured_media'] ?? '')),
        'stream_created_at' => $streamCreatedAt,
        'seo_title' => (string)($frontMatter['seo_title'] ?? ''),
        'robots' => (string)($frontMatter['robots'] ?? ''),
        'link_preview_url' => (string)($frontMatter['link_preview_url'] ?? ''),
        'link_preview_title' => (string)($frontMatter['link_preview_title'] ?? ''),
        'link_preview_description' => (string)($frontMatter['link_preview_description'] ?? ''),
        'link_preview_image' => (string)($frontMatter['link_preview_image'] ?? ''),
        'link_preview_site_name' => (string)($frontMatter['link_preview_site_name'] ?? ''),
        'location_place_id' => (string)($frontMatter['location_place_id'] ?? ''),
        'location_name' => (string)($frontMatter['location_name'] ?? ''),
        'location_category' => (string)($frontMatter['location_category'] ?? ''),
        'location_area' => (string)($frontMatter['location_area'] ?? ''),
        'location_locality' => (string)($frontMatter['location_locality'] ?? ''),
        'location_region' => (string)($frontMatter['location_region'] ?? ''),
        'location_country' => (string)($frontMatter['location_country'] ?? ''),
        'location_display_mode' => (string)($frontMatter['location_display_mode'] ?? ''),
        'filename' => $filename,
        'path' => $path !== '' ? bms_root_path($path) : '',
        'markdown_path' => $path,
        'section' => $section,
        'content_status' => $status,
        'content_storage' => 'database',
    ];
    $page['raw'] = bms_database_content_raw($page);
    return $page;
}

function bms_database_slug_exists(string $slug, string $currentSlug = '', string $postType = ''): bool
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return false;
    }
    $slug = bms_slugify($slug);
    $currentSlug = bms_slugify($currentSlug);
    if ($slug === '' || ($currentSlug !== '' && $slug === $currentSlug)) {
        return false;
    }
    try {
        $sql = 'SELECT COUNT(*) FROM ' . bms_table('posts') . ' WHERE slug = :slug';
        $params = ['slug' => $slug];
        if ($postType === 'stream' || $postType === 'page') {
            $sql .= ' AND post_type = :post_type';
            $params['post_type'] = $postType;
        }
        $pdo = bms_db();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ((int)$stmt->fetchColumn() > 0) {
            return true;
        }
        if ($postType !== 'stream' || !bms_database_table_exists($pdo, bms_table('activitypub_permalink_aliases'))) {
            return false;
        }

        $currentPostId = 0;
        if ($currentSlug !== '') {
            $current = $pdo->prepare('SELECT id FROM ' . bms_table('posts') . ' WHERE slug = :slug AND post_type = :post_type LIMIT 1');
            $current->execute(['slug' => $currentSlug, 'post_type' => 'stream']);
            $currentPostId = max(0, (int)($current->fetchColumn() ?: 0));
        }
        $aliasSql = 'SELECT COUNT(*) FROM ' . bms_table('activitypub_permalink_aliases') . ' WHERE slug = :slug';
        $aliasParams = ['slug' => $slug];
        if ($currentPostId > 0) {
            $aliasSql .= ' AND post_id <> :post_id';
            $aliasParams['post_id'] = $currentPostId;
        }
        $alias = $pdo->prepare($aliasSql);
        $alias->execute($aliasParams);
        return (int)$alias->fetchColumn() > 0;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_database_slug_exists', $e);
        return false;
    }
}

function bms_find_database_content_by_slug_status(string $slug, string $status = 'published', string $postType = 'stream'): ?array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
        $stmt->execute(['slug' => bms_slugify($slug), 'status' => in_array($status, ['draft', 'published', 'scheduled'], true) ? $status : 'draft', 'post_type' => $postType === 'page' ? 'page' : 'stream']);
        $row = $stmt->fetch();
        return is_array($row) ? bms_database_row_to_content_page($row) : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_find_database_content_by_slug_status', $e);
        return null;
    }
}

function bms_find_database_content_by_markdown_path(string $section, string $filename): ?array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return null;
    }
    $section = trim(str_replace('\\', '/', $section), '/');
    $status = bms_content_status_for_section($section);
    $postType = bms_content_type_for_section($section);
    $path = 'content/' . $section . '/' . basename($filename);
    $slug = bms_slugify(pathinfo(basename($filename), PATHINFO_FILENAME));
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE ((markdown_path = :markdown_path) OR (slug = :slug)) AND status = :status AND post_type = :post_type LIMIT 1');
        $stmt->execute(['markdown_path' => $path, 'slug' => $slug, 'status' => $status, 'post_type' => $postType]);
        $row = $stmt->fetch();
        return is_array($row) ? bms_database_row_to_content_page($row) : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_find_database_content_by_markdown_path', $e);
        return null;
    }
}

/**
 * The Stream Post or Page whose posts row has the id $postId, as
 * bms_find_database_content_by_markdown_path() returns one, while the row's
 * status and type are those of one of $sections (drafts, published,
 * scheduled, pages/drafts, pages/published). A row in Trash, or in another
 * section, is not found, as a file in another section is not (Work 65F).
 */
function bms_find_database_content_by_id(int $postId, array $sections): ?array
{
    if ($postId < 1 || !bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_find_database_content_by_id', $e);
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    foreach ($sections as $section) {
        $section = trim(str_replace('\\', '/', (string)$section), '/');
        if (in_array($section, ['drafts', 'published', 'scheduled', 'pages/drafts', 'pages/published'], true)
            && (string)($row['status'] ?? '') === bms_content_status_for_section($section)
            && (string)($row['post_type'] ?? '') === bms_content_type_for_section($section)) {
            return bms_database_row_to_content_page($row);
        }
    }
    return null;
}

/**
 * The post id $input, an Admin request's query ($_GET) or form ($_POST),
 * names in $name; 0 when it names none. A screen reads it from its address,
 * as id, and an action from its form, as post_id, where each read the post's
 * file. A form field is never named id: it would take the place of the
 * form's own id in scripts.
 */
function bms_request_content_id(array $input, string $name = 'id'): int
{
    $value = $input[$name] ?? '';
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,17}$/', trim($value)) !== 1) {
        return 0;
    }
    return (int)trim($value);
}

/**
 * The Stream Post or Page an Admin request names (Work 65F): by its id, in
 * one of $sections, or, from an address or a form made before Admin named
 * content by its id, by $legacySection and $legacyFile, as before. Null when
 * there is none: an unknown id, a row in Trash or in another section, or a
 * file with no row.
 */
function bms_admin_request_content(int $postId, array $sections, string $legacySection, string $legacyFile): ?array
{
    if ($postId > 0) {
        return bms_find_database_content_by_id($postId, $sections);
    }
    $legacyFile = basename($legacyFile);
    if ($legacySection === '' || $legacyFile === '') {
        return null;
    }
    return bms_find_database_content_by_markdown_path($legacySection, $legacyFile);
}

/** The Admin editor of a Stream Post or a Page, by its id; '' without one. */
function bms_admin_content_edit_url(array $page): string
{
    $postId = (int)($page['post_id'] ?? 0);
    if ($postId < 1) {
        return '';
    }
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream');
    return bms_admin_url(($postType === 'page' ? 'page-edit.php' : 'edit.php') . '?id=' . $postId);
}

/**
 * A GET for an Admin screen at an address made before Work 65F, which named
 * a Stream Post or a Page by its section and file, goes to the screen's
 * address by id: $script with $name set to $postId and the rest of the
 * query string kept, less the $legacy names. A GET that names the post by
 * $name is at that address already, and a POST, from a page opened before,
 * is answered where it was sent.
 */
function bms_admin_redirect_to_content_id(string $script, int $postId, array $legacy = ['type', 'file'], string $name = 'id'): void
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' || $postId < 1 || isset($_GET[$name])) {
        return;
    }
    $query = $_GET;
    foreach ($legacy as $legacyName) {
        unset($query[$legacyName]);
    }
    unset($query[$name]);
    bms_redirect(bms_admin_url($script . '?' . http_build_query([$name => $postId] + $query)));
}

function bms_list_database_content_for_section(string $section): array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return [];
    }
    $section = trim(str_replace('\\', '/', $section), '/');
    $status = bms_content_status_for_section($section);
    $postType = bms_content_type_for_section($section);
    try {
        $stmt = bms_db()->prepare("SELECT * FROM " . bms_table('posts') . " WHERE status = :status AND post_type = :post_type ORDER BY CASE WHEN status = 'scheduled' THEN COALESCE(scheduled_at, created_at) ELSE COALESCE(published_at, created_at) END DESC, id DESC");
        $stmt->execute(['status' => $status, 'post_type' => $postType]);
        $rows = $stmt->fetchAll() ?: [];
        return array_map('bms_database_row_to_content_page', $rows);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_list_database_content_for_section', $e);
        return [];
    }
}

function bms_is_pinned_stream_post(array $page): bool
{
    return (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'stream'
        && (string)($page['status'] ?? $page['content_status'] ?? '') === 'published'
        && !empty($page['is_pinned']);
}

function bms_list_pinned_stream_posts(): array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return [];
    }

    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE status = :status AND post_type = :post_type AND is_pinned = 1 ORDER BY pinned_at DESC, id DESC');
        $stmt->execute(['status' => 'published', 'post_type' => 'stream']);
        $rows = $stmt->fetchAll() ?: [];
        return array_map('bms_database_row_to_content_page', $rows);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_list_pinned_stream_posts', $e);
        return [];
    }
}

/**
 * Pin or unpin a published Stream Post: the post $page names when it is
 * given (found by its id, Work 65F), or the one with $filename.
 */
function bms_set_stream_post_pinned_state(string $filename, bool $pinned, ?array $page = null): array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        throw new RuntimeException('Pinned posts are not available until the database upgrade has completed.');
    }

    $filename = basename($page !== null ? (string)($page['filename'] ?? '') : $filename);
    if ($filename === '') {
        throw new RuntimeException('A published stream post is required.');
    }

    $page ??= bms_find_database_content_by_markdown_path('published', $filename);
    if (!is_array($page) || !bms_is_stream_post($page)) {
        throw new RuntimeException('Only published stream posts can be pinned.');
    }

    $postId = (int)($page['post_id'] ?? 0);
    if ($postId < 1) {
        throw new RuntimeException('The published stream post could not be found.');
    }

    $sql = $pinned
        ? 'UPDATE ' . bms_table('posts') . ' SET is_pinned = 1, pinned_at = NOW(), updated_at = NOW() WHERE id = :id AND status = :status AND post_type = :post_type'
        : 'UPDATE ' . bms_table('posts') . ' SET is_pinned = 0, pinned_at = NULL, updated_at = NOW() WHERE id = :id AND status = :status AND post_type = :post_type';
    $stmt = bms_db()->prepare($sql);
    $stmt->execute(['id' => $postId, 'status' => 'published', 'post_type' => 'stream']);
    if ($stmt->rowCount() < 1) {
        throw new RuntimeException('The published stream post could not be updated.');
    }
    bms_stream_sort_key_refresh($postId);

    $page['is_pinned'] = $pinned;
    $page['pinned_at'] = $pinned ? gmdate('Y-m-d H:i:s') : '';
    return $page;
}

function bms_database_content_record_from_page(array $page, string $section, string $filename, ?int $authorId = null): array
{
    $postType = bms_content_type_for_section($section);
    $status = bms_content_status_for_section($section);
    $sectionPath = trim($section, '/');
    $markdownPath = 'content/' . $sectionPath . '/' . basename($filename);
    $htmlPath = null;
    if ($status === 'published') {
        $htmlPath = $postType === 'page'
            ? trim(bms_page_relative_directory_for_page($page), '/') . '/index.html'
            : trim(bms_stream_relative_directory_for_post($page), '/') . '/index.html';
    }
    $frontMatter = bms_content_front_matter_for_database($page);
    $raw = (string)($page['raw'] ?? bms_database_content_raw($page));
    $contentHash = bms_database_content_hash($page);

    return [
        'author_id' => $authorId,
        'title' => (string)($page['title'] ?? ($postType === 'page' ? 'Untitled Page' : 'Untitled')),
        'slug' => (string)($page['slug'] ?? pathinfo($filename, PATHINFO_FILENAME)),
        'status' => $status,
        'post_type' => $postType,
        'description' => (string)($page['description'] ?? ''),
        'content_body' => (string)($page['body'] ?? ''),
        'content_front_matter' => json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'content_source' => 'database',
        'storage_mode' => 'database',
        'category' => $postType === 'page' ? 'Page' : (string)($page['category'] ?? 'Stream'),
        'category_slug' => $postType === 'page' ? 'page' : (string)($page['category_slug'] ?? bms_term_slug((string)($page['category'] ?? 'Stream'))),
        'markdown_path' => $markdownPath,
        'html_path' => $htmlPath,
        'date_published' => (string)($page['date'] ?? date('Y-m-d')),
        'content_hash' => $contentHash,
        'scheduled_at' => $status === 'scheduled' ? (string)($page['scheduled_at'] ?? $frontMatter['scheduled_at'] ?? '') : '',
        'raw' => $raw,
    ];
}

/** The content_hash a content record stores for $page: its body and its front matter. */
function bms_database_content_hash(array $page): string
{
    return hash('sha256', (string)($page['body'] ?? '') . "\n" . json_encode(bms_content_front_matter_for_database($page), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * The Markdown Folders file at the place a Stream Post or Page had before
 * the Admin saved it, once the save is stored ($original is the item as it
 * was before). Markdown Folders imports a file into the item with its slug
 * and status, and Force re-import reads every file again, so a file left at
 * that place could bring its text back over the edit. A file that holds
 * exactly what the item held before the save, such as the file it was
 * imported from, unchanged since, is removed. Any other file, such as one
 * placed there to be imported later, is never deleted: it is moved into a
 * set-aside/ folder beside it, which Markdown Folders does not read, under
 * its own name, or with -2, -3 and so on when that name is taken. Returns
 * the notice that tells the owner what happened to the file, or null when
 * there was none.
 *
 * @return array{message:string,type:string}|null
 */
function bms_markdown_folder_file_after_save(array $original, string $noun): ?array
{
    $path = (string)($original['path'] ?? '');
    if ($path === '' || !is_file($path)) {
        return null;
    }
    $label = bms_site_path_label($path);
    try {
        $file = bms_parse_markdown_file($path);
        $same = $file['encoding_problem'] === '' && hash_equals((string)($original['content_hash'] ?? ''), bms_database_content_hash($file));
    } catch (Throwable $e) {
        $same = false;
    }
    if ($same) {
        if (@unlink($path)) {
            return ['message' => 'Removed the Markdown file ' . $label . ': it held what this ' . $noun . ' held before you saved, so Markdown Folders cannot bring that text back over your edit.', 'type' => 'info'];
        }
        return ['message' => 'The Markdown file ' . $label . ' holds what this ' . $noun . ' held before you saved, and it could not be removed. A Force re-import would bring that text back over your edit: remove the file with FTP or SFTP.', 'type' => 'warning'];
    }
    $folder = dirname($path) . '/set-aside';
    $name = pathinfo($path, PATHINFO_FILENAME);
    $target = $folder . '/' . basename($path);
    for ($number = 2; file_exists($target); $number++) {
        $target = $folder . '/' . $name . '-' . $number . '.md';
    }
    if ((is_dir($folder) || @mkdir($folder, 0755, true)) && @rename($path, $target)) {
        return ['message' => 'The Markdown file ' . $label . ' differed from this ' . $noun . ', so it was kept: it is now ' . bms_site_path_label($target) . ', where Markdown Folders does not import it. To import it, move it back and select Force re-import.', 'type' => 'warning'];
    }
    return ['message' => 'The Markdown file ' . $label . ' differs from this ' . $noun . ' and could not be moved aside, so it was left in place. A Force re-import would import it.', 'type' => 'warning'];
}

function bms_upsert_database_content(array $page, string $section, string $filename, ?int $authorId = null): int
{
    if (!bms_is_installed() || !bms_database_content_columns_ready()) {
        return 0;
    }
    $record = bms_database_content_record_from_page($page, $section, $filename, $authorId);
    $pdo = bms_db();
    $existing = null;
    $requestedPostId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    try {
        if ($requestedPostId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $requestedPostId]);
        } else {
            $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
            $stmt->execute(['slug' => bms_slugify((string)$record['slug']), 'status' => $record['status'], 'post_type' => $record['post_type']]);
        }
        $row = $stmt->fetch();
        $existing = is_array($row) ? $row : null;
    } catch (Throwable $e) {
        $existing = null;
    }
    if ($requestedPostId > 0 && !$existing) {
        throw new RuntimeException('The existing logical post could not be found. Bonumark will not recreate it with a different identity.');
    }
    if ($existing && (string)($existing['post_type'] ?? '') !== (string)$record['post_type']) {
        throw new RuntimeException('The existing post identity belongs to a different content type.');
    }

    if ($authorId === null && $existing) {
        $existingAuthor = (int)($existing['author_id'] ?? 0);
        $record['author_id'] = $existingAuthor > 0 ? $existingAuthor : null;
    } elseif ($record['author_id'] === null && !$existing) {
        $record['author_id'] = bms_current_user_id();
    }

    if ($existing) {
        // Keep this update positional. Some native MySQL/MariaDB PDO drivers have
        // reported HY093 for this long named-parameter statement during post edits.
        // Positional placeholders remove that driver-specific name-resolution path.
        $stmt = $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET author_id = COALESCE(?, author_id), title = ?, slug = ?, status = ?, post_type = ?, description = ?, content_body = ?, content_front_matter = ?, content_source = ?, storage_mode = ?, category = ?, category_slug = ?, markdown_path = ?, html_path = ?, date_published = ?, scheduled_at = ?, content_hash = ?, is_pinned = CASE WHEN ? = 1 THEN is_pinned ELSE 0 END, pinned_at = CASE WHEN ? = 1 THEN pinned_at ELSE NULL END, updated_at = NOW(), published_at = CASE WHEN ? = \'published\' THEN COALESCE(published_at, NOW()) WHEN ? = \'scheduled\' THEN NULL ELSE published_at END WHERE id = ?');
        $pinEligible = ($record['status'] === 'published' && $record['post_type'] === 'stream') ? 1 : 0;
        $stmt->execute([
            $record['author_id'],
            $record['title'],
            bms_slugify((string)$record['slug']),
            $record['status'],
            $record['post_type'],
            $record['description'],
            $record['content_body'],
            $record['content_front_matter'],
            $record['content_source'],
            $record['storage_mode'],
            $record['category'],
            $record['category_slug'],
            $record['markdown_path'],
            $record['html_path'],
            $record['date_published'],
            ($record['scheduled_at'] !== '' ? $record['scheduled_at'] : null),
            $record['content_hash'],
            $pinEligible,
            $pinEligible,
            $record['status'],
            $record['status'],
            (int)$existing['id'],
        ]);
        $postId = (int)$existing['id'];
        $previousSlug = bms_slugify((string)($existing['slug'] ?? ''));
        $currentSlug = bms_slugify((string)$record['slug']);
        if ($record['post_type'] === 'stream' && $previousSlug !== '' && $currentSlug !== '' && $previousSlug !== $currentSlug) {
            $commentSlug = $pdo->prepare('UPDATE ' . bms_table('comments') . ' SET post_slug = :current_slug, updated_at = updated_at WHERE post_id = :post_id');
            $commentSlug->execute(['current_slug' => $currentSlug, 'post_id' => $postId]);
            $likeSlug = $pdo->prepare('UPDATE ' . bms_table('stream_likes') . ' SET post_slug = :current_slug WHERE post_id = :post_id');
            $likeSlug->execute(['current_slug' => $currentSlug, 'post_id' => $postId]);
        }
    } else {
        // A Stream Post an import writes already published, without the
        // owner's choice to federate, is withheld from federation from the
        // moment it exists. Imported drafts and scheduled posts are not: they
        // federate when they are published, like native posts.
        $withheld = bms_publication_import_withholds_federation()
            && $record['status'] === 'published'
            && $record['post_type'] === 'stream'
            && bms_posts_federation_withheld_ready();
        $stmt = $pdo->prepare('INSERT INTO ' . bms_table('posts') . ' (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, is_pinned, pinned_at, content_hash, created_at, updated_at, published_at' . ($withheld ? ', federation_withheld' : '') . ') VALUES (:author_id, :title, :slug, :status, :post_type, :description, :content_body, :content_front_matter, :content_source, :storage_mode, :category, :category_slug, :markdown_path, :html_path, :date_published, :scheduled_at, 0, NULL, :content_hash, NOW(), NOW(), :published_at' . ($withheld ? ', 1' : '') . ')');
        $stmt->execute([
            'author_id' => $record['author_id'], 'title' => $record['title'], 'slug' => bms_slugify((string)$record['slug']), 'status' => $record['status'], 'post_type' => $record['post_type'], 'description' => $record['description'],
            'content_body' => $record['content_body'], 'content_front_matter' => $record['content_front_matter'], 'content_source' => $record['content_source'], 'storage_mode' => $record['storage_mode'],
            'category' => $record['category'], 'category_slug' => $record['category_slug'], 'markdown_path' => $record['markdown_path'], 'html_path' => $record['html_path'], 'date_published' => $record['date_published'], 'scheduled_at' => ($record['scheduled_at'] !== '' ? $record['scheduled_at'] : null), 'content_hash' => $record['content_hash'], 'published_at' => $record['status'] === 'published' ? gmdate('Y-m-d H:i:s') : null,
        ]);
        $postId = (int)$pdo->lastInsertId();
    }
    bms_stream_sort_key_refresh($postId);
    bms_sync_post_terms($postId, $page);
    try {
        $afterStmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $afterStmt->execute(['id' => $postId]);
        $after = $afterStmt->fetch();
        bms_dispatch_publication_transition($existing, is_array($after) ? $after : null, ['source' => 'database_upsert']);
    } catch (Throwable $e) {
        error_log('Bonumark Stream publication transition lookup failed: ' . $e->getMessage());
    }
    return $postId;
}

/**
 * Import the private Markdown folders into database records. Like every
 * import, it sends the Stream Posts it publishes to ActivityPub followers only
 * when $federate is true; see bms_publication_import().
 *
 * Each file keeps its own publication time, stored in UTC, read as an
 * uploaded Markdown file is with "Preserve imported dates": see
 * bms_import_markdown_published_instant(). A file that names no time is
 * published at the time of the import, as before. $report['times_approximate']
 * names each file whose time could not be stored exactly on this site,
 * $report['refused'] each file left out with the reason, and
 * $report['converted'] each file converted to UTF-8; see
 * bms_list_import_markdown_files().
 */
function bms_import_markdown_content_to_database(bool $force = false, bool $federate = false, ?array &$report = null): int
{
    $report = ['times_approximate' => [], 'refused' => [], 'converted' => []];
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return 0;
    }
    if (!$force && (string)bms_setting('database_first_import_complete', '0') === '1') {
        return 0;
    }
    require_once __DIR__ . '/importers.php';
    $files = [];
    foreach (array_keys(bms_markdown_folder_sections()) as $section) {
        $notes = [];
        $pages = bms_list_import_markdown_files($section, $notes);
        $report['refused'] += $notes['refused'];
        $report['converted'] += $notes['converted'];
        foreach ($pages as $page) {
            // The date is stored as an uploaded file's is: a date with a
            // time, such as 2024-03-10T08:30:00-05:00, by its day.
            $page['date'] = bms_import_normalize_date((string)($page['date'] ?? ''));
            $files[] = ['section' => $section, 'page' => $page, 'published_at' => bms_import_markdown_published_instant($page)];
        }
    }
    // Let this site read the files' publication times as UTC first; see
    // bms_portability_prepare_publication_cutover().
    $instants = array_values(array_filter(array_column($files, 'published_at')));
    $cutover = $instants !== [] ? bms_portability_prepare_publication_cutover($instants) : '';
    $approximate = [];
    $count = bms_publication_import($federate, static function () use ($files, $cutover, &$approximate): int {
        $count = 0;
        foreach ($files as $file) {
            $page = $file['page'];
            $section = $file['section'];
            $filename = (string)($page['filename'] ?? ((string)($page['slug'] ?? 'content') . '.md'));
            $postId = bms_upsert_database_content($page, $section, $filename, null);
            if ($postId > 0 && $file['published_at'] !== '') {
                $storage = bms_portability_published_at_storage($file['published_at'], $cutover);
                $stmt = bms_db()->prepare('UPDATE ' . bms_table('posts') . ' SET published_at = :published_at WHERE id = :id');
                $stmt->execute(['published_at' => $storage['value'], 'id' => $postId]);
                bms_stream_sort_key_refresh($postId);
                if (!$storage['exact']) {
                    $approximate[] = $section . '/' . $filename;
                }
            }
            $count++;
        }
        return $count;
    });
    $report['times_approximate'] = $approximate;
    bms_set_setting('database_first_import_complete', '1');
    bms_set_setting('content_storage_mode', 'database');
    return $count;
}


function bms_database_content_filename_for_page(array $page): string
{
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    if ($slug === '') {
        $slug = bms_slugify((string)($page['title'] ?? 'content')) ?: 'content-' . date('Ymd-His');
    }
    return $slug . '.md';
}

function bms_database_content_page_for_status(array $page, string $status, string $postType = 'stream'): array
{
    $status = in_array($status, ['draft', 'published', 'scheduled'], true) ? $status : 'draft';
    $postType = $postType === 'page' ? 'page' : 'stream';
    $frontMatter = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $raw = bms_build_markdown_document([
        'title' => (string)($page['title'] ?? ($postType === 'page' ? 'Untitled Page' : 'Untitled')),
        'slug' => (string)($page['slug'] ?? ''),
        'status' => $status,
        'content_type' => $postType,
        'date' => (string)($page['date'] ?? date('Y-m-d')),
        'description' => (string)($page['description'] ?? ''),
        'category' => $postType === 'page' ? 'Page' : (string)($page['category'] ?? 'Stream'),
        'tags' => $page['tags'] ?? [],
        'featured_media' => (string)($page['featured_media'] ?? $frontMatter['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery(
            $page['media_gallery'] ?? $frontMatter['media_gallery'] ?? [],
            (string)($page['featured_media'] ?? $frontMatter['featured_media'] ?? '')
        ),
        'stream_created_at' => (string)($page['stream_created_at'] ?? $frontMatter['stream_created_at'] ?? ''),
        'scheduled_at' => $status === 'scheduled' ? (string)($page['scheduled_at'] ?? $frontMatter['scheduled_at'] ?? '') : '',
        'seo_title' => (string)($page['seo_title'] ?? $frontMatter['seo_title'] ?? ''),
        'robots' => (string)($page['robots'] ?? $frontMatter['robots'] ?? ''),
        'link_preview_url' => (string)($page['link_preview_url'] ?? $frontMatter['link_preview_url'] ?? ''),
        'link_preview_title' => (string)($page['link_preview_title'] ?? $frontMatter['link_preview_title'] ?? ''),
        'link_preview_description' => (string)($page['link_preview_description'] ?? $frontMatter['link_preview_description'] ?? ''),
        'link_preview_image' => (string)($page['link_preview_image'] ?? $frontMatter['link_preview_image'] ?? ''),
        'link_preview_site_name' => (string)($page['link_preview_site_name'] ?? $frontMatter['link_preview_site_name'] ?? ''),
    ], (string)($page['body'] ?? ''));
    $updated = bms_parse_markdown_string($raw);
    $updated['content_type'] = $postType;
    $updated['post_type'] = $postType;
    $updated['status'] = $status;
    $updated['content_status'] = $status;
    $updated['raw'] = $raw;
    if (isset($page['author_id'])) {
        $updated['author_id'] = (int)$page['author_id'];
    }
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    if ($postId > 0) {
        $updated['post_id'] = $postId;
        $updated['id'] = $postId;
    }
    foreach (['created_at', 'updated_at', 'published_at'] as $identityField) {
        if (array_key_exists($identityField, $page)) {
            $updated[$identityField] = $page[$identityField];
        }
    }
    return $updated;
}

/**
 * Whether the revisions table records each revision's post type (migration
 * 0041). Until it does, every revision is a Stream Post's, and a Page's
 * revision is not kept, since it could not be told apart from one.
 */
function bms_revisions_post_type_ready(): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!bms_is_installed() || !bms_has_database_config()) {
        return false;
    }
    try {
        $stmt = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('revisions') . " LIKE 'post_type'");
        $ready = $stmt !== false && (bool)$stmt->fetch();
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * The text of the file under content/revisions/ that a revision's
 * markdown_path names, or null when the path names no file there, the file
 * is missing, or it is larger than $maxBytes. A revision recorded without
 * its text in the database may have it in such a file, which earlier
 * versions kept; every revision kept now holds its text in the database.
 */
function bms_revision_file_text(string $markdownPath, int $maxBytes = 4194304): ?string
{
    $file = bms_revision_file_path($markdownPath, $maxBytes);
    if ($file === null) {
        return null;
    }
    $raw = file_get_contents($file);
    return is_string($raw) ? $raw : null;
}

/**
 * The file bms_revision_file_text() reads for $markdownPath, without reading
 * it: a file under content/revisions/ of at most $maxBytes, or null. The
 * Revisions list uses it to offer Restore only for a revision whose text it
 * can read.
 */
function bms_revision_file_path(string $markdownPath, int $maxBytes = 4194304): ?string
{
    $path = trim(str_replace('\\', '/', $markdownPath));
    if (preg_match('#^content/revisions/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\.md$#D', $path) !== 1 || str_contains($path, '..')) {
        return null;
    }
    $folder = realpath(bms_root_path('content/revisions'));
    $file = realpath(bms_root_path($path));
    if ($folder === false || $file === false || !str_starts_with($file, $folder . DIRECTORY_SEPARATOR) || !is_file($file)) {
        return null;
    }
    $size = filesize($file);
    if ($size === false || $size > $maxBytes) {
        return null;
    }
    return $file;
}

/**
 * $revision with the text of its file under content/revisions/ when the
 * database holds no body for it: early versions kept a revision's text in
 * that file and left the body empty. The file's front matter stands in for
 * front matter the row does not have. Recovery and the Full export read
 * such a revision the same way, through bms_revision_file_text(). A
 * revision with a body, or without such a file, is returned as it is.
 */
function bms_revision_with_file_text(array $revision): array
{
    if (trim((string)($revision['content_body'] ?? '')) !== '') {
        return $revision;
    }
    $raw = bms_revision_file_text((string)($revision['markdown_path'] ?? ''));
    if ($raw === null) {
        return $revision;
    }
    $parsed = bms_parse_markdown_string($raw);
    $revision['content_body'] = (string)($parsed['body'] ?? '');
    if (trim((string)($revision['content_front_matter'] ?? '')) === '') {
        $revision['content_front_matter'] = (string)json_encode(is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    return $revision;
}

/** The post type of a revision row: 'page' for a Page's, 'stream' for a Stream Post's. */
function bms_revision_post_type(array $revision): string
{
    return (string)($revision['post_type'] ?? 'stream') === 'page' ? 'page' : 'stream';
}

function bms_revision_page_from_row(array $revision): array
{
    $frontMatter = [];
    $encoded = (string)($revision['content_front_matter'] ?? '');
    if ($encoded !== '') {
        $decoded = json_decode($encoded, true);
        if (is_array($decoded)) {
            $frontMatter = $decoded;
        }
    }
    $body = (string)($revision['content_body'] ?? '');
    $postType = bms_revision_post_type($revision);
    $date = substr((string)($revision['created_at'] ?? date('Y-m-d')), 0, 10);
    if ($postType === 'page' && is_string($frontMatter['date'] ?? null) && trim($frontMatter['date']) !== '') {
        // A Page shows its date, which the editor sets: restore it as saved.
        $date = trim($frontMatter['date']);
    }
    return [
        'title' => (string)($revision['title'] ?? 'Restored Revision'),
        'slug' => (string)($revision['slug'] ?? ''),
        'status' => (string)($revision['status'] ?? 'draft'),
        'content_type' => $postType,
        'post_type' => $postType,
        'date' => $date,
        'description' => (string)($frontMatter['description'] ?? ''),
        'category' => $postType === 'page' ? 'Page' : 'Stream',
        'tags' => [],
        'featured_media' => (string)($frontMatter['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], (string)($frontMatter['featured_media'] ?? '')),
        'stream_created_at' => (string)($frontMatter['stream_created_at'] ?? ''),
        'seo_title' => (string)($frontMatter['seo_title'] ?? ''),
        'robots' => (string)($frontMatter['robots'] ?? ''),
        'body' => $body,
        'front_matter' => $frontMatter,
    ];
}

/**
 * The page restoring a revision stores. A title, search title, or meta
 * description that the helpers of v0.8.7 and earlier made from the
 * revision's text, and that the text now gives differently, is made again
 * as saving now makes it: migration 0036's rule, bms_generated_text_changes(),
 * read from the revision's own text and values. A value the owner wrote,
 * and one an import brought, stays. The revision itself is not changed.
 * A revision whose text is only in its file under content/revisions/ is
 * restored with that text (bms_revision_with_file_text()).
 */
function bms_revision_page_for_restore(array $revision): array
{
    $revision = bms_revision_with_file_text($revision);
    $page = bms_revision_page_from_row($revision);
    require_once __DIR__ . '/generated-text-migration.php';
    $changes = bms_generated_text_changes([
        'post_type' => $page['post_type'],
        'title' => $revision['title'] ?? null,
        'description' => $page['front_matter']['description'] ?? null,
        'content_body' => $revision['content_body'] ?? null,
        'content_front_matter' => $revision['content_front_matter'] ?? null,
    ]);
    foreach ($changes as $field => $value) {
        // The front matter keeps a copy of each; it changes with the value
        // where the two are the same, as 0036 changes it.
        if (array_key_exists($field, $page['front_matter']) && $page['front_matter'][$field] === $page[$field]) {
            $page['front_matter'][$field] = $value;
        }
        $page[$field] = $value;
    }
    return $page;
}

/**
 * Keep $page, a Stream Post or a Page as it stands before a change, as a
 * revision: its body and front matter, under its slug, with $status
 * ('published' or 'draft'), its post type, and the id of its post. A
 * Page's revision is kept only once the revisions table records post types
 * (migration 0041). A revision that cannot be kept never blocks the change.
 */
function bms_record_revision_from_page(array $page, string $status = 'published', string $originalFilename = '', ?int $authorId = null): void
{
    if (!bms_is_installed()) {
        return;
    }
    $status = in_array($status, ['draft', 'published'], true) ? $status : 'published';
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    if ($slug === '') {
        return;
    }
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'page' ? 'page' : 'stream';
    $typed = bms_revisions_post_type_ready();
    if ($postType === 'page' && !$typed) {
        return;
    }
    $post = bms_find_post_by_slug_status($slug, $status, $postType) ?: bms_find_post_by_slug_status($slug, 'published', $postType) ?: bms_find_post_by_slug_status($slug, 'draft', $postType);
    $frontMatter = bms_content_front_matter_for_database($page);
    $frontMatterJson = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = (string)($page['body'] ?? '');
    $hash = hash('sha256', $body . "\n" . ($frontMatterJson ?: '{}'));
    $virtualPath = 'content/revisions/' . $slug . '/' . date('Ymd-His') . '-' . $status . '.md';
    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('revisions') . ' (post_id, ' . ($typed ? 'post_type, ' : '') . 'slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (:post_id, ' . ($typed ? ':post_type, ' : '') . ':slug, :title, :status, :original_filename, :markdown_path, :content_body, :content_front_matter, :content_source, :content_hash, :author_id, NOW())');
        $stmt->execute(($typed ? ['post_type' => $postType] : []) + [
            'post_id' => $post['id'] ?? null,
            'slug' => $slug,
            'title' => (string)($page['title'] ?? 'Untitled'),
            'status' => $status,
            'original_filename' => basename($originalFilename),
            'markdown_path' => $virtualPath,
            'content_body' => $body,
            'content_front_matter' => $frontMatterJson ?: '{}',
            'content_source' => 'database',
            'content_hash' => $hash,
            'author_id' => $authorId ?? bms_current_user_id(),
        ]);
    } catch (Throwable $e) {
        if ($postType === 'page') {
            // Without its text a Page's revision restores nothing.
            return;
        }
        try {
            $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('revisions') . ' (post_id, slug, title, status, original_filename, markdown_path, content_hash, author_id, created_at) VALUES (:post_id, :slug, :title, :status, :original_filename, :markdown_path, :content_hash, :author_id, NOW())');
            $stmt->execute([
                'post_id' => $post['id'] ?? null,
                'slug' => $slug,
                'title' => (string)($page['title'] ?? 'Untitled'),
                'status' => $status,
                'original_filename' => basename($originalFilename),
                'markdown_path' => $virtualPath,
                'content_hash' => $hash,
                'author_id' => $authorId ?? bms_current_user_id(),
            ]);
        } catch (Throwable $ignored) {
            // Revision recording should never block a content save.
        }
    }
}

function bms_find_post_by_slug_status(string $slug, string $status, string $postType = 'stream'): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $postType = $postType === 'page' ? 'page' : 'stream';
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
    $stmt->execute(['slug' => bms_slugify($slug), 'status' => $status, 'post_type' => $postType]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_sync_stream_metadata(array $page, string $section, string $filename, ?int $authorId = null): void
{
    if (!bms_is_installed()) {
        return;
    }

    if (bms_database_content_columns_ready()) {
        bms_upsert_database_content($page, $section, $filename, $authorId);
        return;
    }

    $status = $section === 'published' ? 'published' : 'draft';
    $markdownPath = 'content/' . $section . '/' . basename($filename);
    $htmlPath = $status === 'published' ? trim(bms_stream_relative_directory_for_post($page), '/') . '/index.html' : null;
    $contentHash = hash('sha256', (string)($page['raw'] ?? ''));

    $pdo = bms_db();
    $existing = bms_find_post_by_slug_status((string)$page['slug'], $status);

    if ($authorId === null && $existing) {
        $existingAuthorId = (int)($existing['author_id'] ?? 0);
        $authorId = $existingAuthorId > 0 ? $existingAuthorId : null;
    }

    if ($authorId === null) {
        $pathAuthorId = bms_content_author_id_for_file($section, $filename);
        $authorId = $pathAuthorId !== null ? $pathAuthorId : null;
    }

    if ($authorId === null && !$existing) {
        $authorId = bms_current_user_id();
    }

    if ($existing) {
        $stmt = $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET author_id = COALESCE(:author_id, author_id), title = :title, post_type = :post_type, description = :description, category = :category, category_slug = :category_slug, markdown_path = :markdown_path, html_path = :html_path, date_published = :date_published, content_hash = :content_hash, updated_at = NOW(), published_at = CASE WHEN :published_status = \'published\' THEN COALESCE(published_at, NOW()) ELSE published_at END WHERE id = :id');
        $stmt->execute([
            'author_id' => $authorId,
            'title' => (string)$page['title'],
            'post_type' => 'stream',
            'description' => (string)($page['description'] ?? ''),
            'category' => (string)($page['category'] ?? 'Uncategorized'),
            'category_slug' => (string)($page['category_slug'] ?? bms_term_slug((string)($page['category'] ?? 'Uncategorized'))),
            'markdown_path' => $markdownPath,
            'html_path' => $htmlPath,
            'date_published' => (string)($page['date'] ?? date('Y-m-d')),
            'content_hash' => $contentHash,
            'published_status' => $status,
            'id' => (int)$existing['id'],
        ]);
        $postId = (int)$existing['id'];
    } else {
        $stmt = $pdo->prepare('INSERT INTO ' . bms_table('posts') . ' (author_id, title, slug, status, post_type, description, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (:author_id, :title, :slug, :status, :post_type, :description, :category, :category_slug, :markdown_path, :html_path, :date_published, :content_hash, NOW(), NOW(), :published_at)');
        $stmt->execute([
            'author_id' => $authorId,
            'title' => (string)$page['title'],
            'slug' => (string)$page['slug'],
            'status' => $status,
            'post_type' => 'stream',
            'description' => (string)($page['description'] ?? ''),
            'category' => (string)($page['category'] ?? 'Uncategorized'),
            'category_slug' => (string)($page['category_slug'] ?? bms_term_slug((string)($page['category'] ?? 'Uncategorized'))),
            'markdown_path' => $markdownPath,
            'html_path' => $htmlPath,
            'date_published' => (string)($page['date'] ?? date('Y-m-d')),
            'content_hash' => $contentHash,
            'published_at' => $status === 'published' ? gmdate('Y-m-d H:i:s') : null,
        ]);
        $postId = (int)$pdo->lastInsertId();
    }
    bms_stream_sort_key_refresh($postId);

    bms_sync_post_terms($postId, $page);
}


/**
 * The columns of a posts row its content is read from
 * (bms_database_row_to_content_page()): a write conditioned on the row it
 * was planned from compares each of them, byte for byte.
 */
const BMS_POST_CONTENT_COLUMNS = ['title', 'slug', 'status', 'post_type', 'description', 'category', 'date_published', 'published_at', 'created_at', 'scheduled_at', 'content_front_matter', 'content_body'];

/** The post changed after the row a write was planned from was read, so nothing was written. */
final class BmsStreamPostChanged extends RuntimeException
{
}

/**
 * Update only the Markdown body of an existing database-first Stream Post.
 *
 * Front-end Quick edit deliberately leaves title, slug, status, publishing
 * dates, media, Local Places, link previews, SEO data, authorship, pin state,
 * likes, comments, and all other record fields untouched.
 *
 * $options: 'source' names the change for publication handlers ('quick_edit'
 * by default), and 'exact' => true stores $body byte for byte, without the
 * line-ending and whitespace clean-up Quick edit's text gets, as Link
 * recovery does so a restore changes only an address. 'unchanged' is the
 * posts row $body was planned from: the body is then written only while the
 * post still holds exactly what that row held, in every column its content
 * is read from, so an edit saved after the row was read is never written
 * over; otherwise nothing is written and BmsStreamPostChanged is thrown.
 */
function bms_update_stream_post_body(array $page, string $body, array $options = []): array
{
    if ((string)($page['post_type'] ?? $page['content_type'] ?? 'stream') !== 'stream') {
        throw new RuntimeException('Stream post could not be updated.');
    }
    return bms_update_post_body($page, $body, $options);
}

/**
 * bms_update_stream_post_body() for a Stream Post or a Page: Link Recovery
 * and Editor Recovery restore either through it. A Page's change is sent to
 * no publication handler, as a Page's save sends none.
 */
function bms_update_post_body(array $page, string $body, array $options = []): array
{
    if (!bms_is_installed() || !bms_database_content_columns_ready()) {
        throw new RuntimeException('Database-first content is unavailable.');
    }

    $postId = (int)($page['post_id'] ?? 0);
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream');
    $label = $postType === 'page' ? 'Page' : 'Stream post';
    if ($postId < 1 || !in_array($postType, ['stream', 'page'], true)) {
        throw new RuntimeException('Stream post could not be updated.');
    }
    $unchanged = $options['unchanged'] ?? null;
    if ($unchanged !== null && (!is_array($unchanged) || !array_key_exists('content_body', $unchanged) || (int)($unchanged['id'] ?? 0) !== $postId)) {
        throw new InvalidArgumentException('unchanged must be the posts row of this post.');
    }

    $exact = !empty($options['exact']);
    if (!$exact) {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = trim($body);
    }
    if (strlen($body) > 1024 * 1024 * 2) {
        throw new RuntimeException($label . ' text is too large. Keep it under 2 MB.');
    }

    $updated = $page;
    $updated['body'] = $body;
    $updated['raw'] = bms_database_content_raw($updated);
    $frontMatter = is_array($updated['front_matter'] ?? null) ? $updated['front_matter'] : [];
    $encodedFrontMatter = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $contentHash = hash('sha256', $body . "\n" . (is_string($encodedFrontMatter) ? $encodedFrontMatter : ''));

    $sql = 'UPDATE ' . bms_table('posts') . ' SET content_body = :content_body, content_hash = :content_hash, updated_at = NOW() WHERE id = :id AND post_type = :post_type';
    $parameters = [
        'content_body' => $body,
        'content_hash' => $contentHash,
        'id' => $postId,
        'post_type' => $postType,
    ];
    if ($unchanged !== null) {
        foreach (BMS_POST_CONTENT_COLUMNS as $index => $column) {
            if (array_key_exists($column, $unchanged)) {
                $sql .= ' AND CAST(' . $column . ' AS BINARY) <=> CAST(:unchanged_' . $index . ' AS BINARY)';
                $parameters['unchanged_' . $index] = $unchanged[$column] === null ? null : (string)$unchanged[$column];
            }
        }
    }
    $stmt = bms_db()->prepare($sql);
    $stmt->execute($parameters);
    $before = (string)($page['body'] ?? '');
    if ($stmt->rowCount() < 1 && ($exact ? $before : trim($before)) !== $body) {
        if ($unchanged !== null) {
            throw new BmsStreamPostChanged('The post changed after it was read, so nothing was written.');
        }
        throw new RuntimeException($label . ' could not be updated.');
    }
    bms_stream_sort_key_refresh($postId);

    $updated['content_hash'] = $contentHash;
    $updated['updated_at'] = gmdate('Y-m-d H:i:s');
    if ($postType === 'stream') {
        bms_dispatch_publication_transition($page, $updated, ['source' => (string)($options['source'] ?? 'quick_edit')]);
    }
    return $updated;
}


function bms_sync_page_metadata(array $page, string $section, string $filename, ?int $authorId = null): void
{
    if (!bms_is_installed()) {
        return;
    }

    if (bms_database_content_columns_ready()) {
        bms_upsert_database_content($page, $section, $filename, $authorId);
        return;
    }

    $status = str_contains($section, 'published') ? 'published' : 'draft';
    $sectionPath = $status === 'published' ? 'pages/published' : 'pages/drafts';
    $markdownPath = 'content/' . $sectionPath . '/' . basename($filename);
    $htmlPath = $status === 'published' ? trim(bms_page_relative_directory_for_page($page), '/') . '/index.html' : null;
    $contentHash = hash('sha256', (string)($page['raw'] ?? ''));

    $pdo = bms_db();
    $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE markdown_path = :markdown_path AND status = :status AND post_type = :post_type LIMIT 1');
    $stmt->execute(['markdown_path' => $markdownPath, 'status' => $status, 'post_type' => 'page']);
    $existing = $stmt->fetch();
    $existing = is_array($existing) ? $existing : null;

    if ($authorId === null && $existing) {
        $existingAuthorId = (int)($existing['author_id'] ?? 0);
        $authorId = $existingAuthorId > 0 ? $existingAuthorId : null;
    }

    if ($authorId === null) {
        $pathAuthorId = bms_content_author_id_for_file($sectionPath, $filename);
        $authorId = $pathAuthorId !== null ? $pathAuthorId : null;
    }

    if ($authorId === null && !$existing) {
        $authorId = bms_current_user_id();
    }

    if ($existing) {
        $stmt = $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET author_id = COALESCE(:author_id, author_id), title = :title, slug = :slug, post_type = :post_type, description = :description, category = :category, category_slug = :category_slug, markdown_path = :markdown_path, html_path = :html_path, date_published = :date_published, content_hash = :content_hash, updated_at = NOW(), published_at = CASE WHEN :published_status = \'published\' THEN COALESCE(published_at, NOW()) ELSE published_at END WHERE id = :id');
        $stmt->execute([
            'author_id' => $authorId,
            'title' => (string)$page['title'],
            'slug' => (string)$page['slug'],
            'post_type' => 'page',
            'description' => (string)($page['description'] ?? ''),
            'category' => 'Page',
            'category_slug' => 'page',
            'markdown_path' => $markdownPath,
            'html_path' => $htmlPath,
            'date_published' => (string)($page['date'] ?? date('Y-m-d')),
            'content_hash' => $contentHash,
            'published_status' => $status,
            'id' => (int)$existing['id'],
        ]);
        $postId = (int)$existing['id'];
    } else {
        $stmt = $pdo->prepare('INSERT INTO ' . bms_table('posts') . ' (author_id, title, slug, status, post_type, description, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (:author_id, :title, :slug, :status, :post_type, :description, :category, :category_slug, :markdown_path, :html_path, :date_published, :content_hash, NOW(), NOW(), :published_at)');
        $stmt->execute([
            'author_id' => $authorId,
            'title' => (string)$page['title'],
            'slug' => (string)$page['slug'],
            'status' => $status,
            'post_type' => 'page',
            'description' => (string)($page['description'] ?? ''),
            'category' => 'Page',
            'category_slug' => 'page',
            'markdown_path' => $markdownPath,
            'html_path' => $htmlPath,
            'date_published' => (string)($page['date'] ?? date('Y-m-d')),
            'content_hash' => $contentHash,
            'published_at' => $status === 'published' ? gmdate('Y-m-d H:i:s') : null,
        ]);
        $postId = (int)$pdo->lastInsertId();
    }
    bms_stream_sort_key_refresh($postId);

    bms_sync_post_terms($postId, array_replace($page, ['category' => 'Page', 'tags' => []]));
}

function bms_sync_post_terms(int $postId, array $page): void
{
    $pdo = bms_db();
    $delete = $pdo->prepare('DELETE FROM ' . bms_table('post_terms') . ' WHERE post_id = :post_id');
    if ($delete === false || !$delete->execute(['post_id' => $postId])) {
        throw new RuntimeException('Post term associations could not be cleared.');
    }

    $category = trim((string)($page['category'] ?? 'Uncategorized')) ?: 'Uncategorized';
    $categoryId = bms_get_or_create_term('category', $category);
    $stmt = $pdo->prepare('INSERT IGNORE INTO ' . bms_table('post_terms') . ' (post_id, term_id, is_primary) VALUES (:post_id, :term_id, 1)');
    if ($stmt === false || !$stmt->execute(['post_id' => $postId, 'term_id' => $categoryId])) {
        throw new RuntimeException('The category association could not be saved.');
    }

    foreach (($page['tags'] ?? []) as $tag) {
        $tag = trim((string)$tag);
        if ($tag === '') {
            continue;
        }
        $tagId = bms_get_or_create_term('tag', $tag);
        $stmt = $pdo->prepare('INSERT IGNORE INTO ' . bms_table('post_terms') . ' (post_id, term_id, is_primary) VALUES (:post_id, :term_id, 0)');
        if ($stmt === false || !$stmt->execute(['post_id' => $postId, 'term_id' => $tagId])) {
            throw new RuntimeException('A tag association could not be saved.');
        }
    }
}

function bms_get_or_create_term(string $type, string $name): int
{
    $pdo = bms_db();
    $slug = bms_term_slug($name);
    $stmt = $pdo->prepare('SELECT id FROM ' . bms_table('terms') . ' WHERE term_type = :term_type AND slug = :slug LIMIT 1');
    if ($stmt === false || !$stmt->execute(['term_type' => $type, 'slug' => $slug])) {
        throw new RuntimeException('The term could not be looked up.');
    }
    $id = $stmt->fetchColumn();
    if ($id !== false && (int)$id > 0) {
        return (int)$id;
    }
    if ($id !== false || $stmt->errorCode() !== '00000') {
        throw new RuntimeException('The term lookup did not complete.');
    }

    $stmt = $pdo->prepare('INSERT INTO ' . bms_table('terms') . ' (term_type, name, slug, created_at, updated_at) VALUES (:term_type, :name, :slug, NOW(), NOW())');
    if ($stmt === false || !$stmt->execute(['term_type' => $type, 'name' => $name, 'slug' => $slug]) || ($id = (int)$pdo->lastInsertId()) < 1) {
        throw new RuntimeException('The term could not be created.');
    }
    return $id;
}

/** Delete the posts row with $postId and its terms. */
function bms_delete_post_metadata_by_id(int $postId): void
{
    if (!bms_is_installed() || $postId < 1) {
        return;
    }
    bms_db()->prepare('DELETE FROM ' . bms_table('post_terms') . ' WHERE post_id = :post_id')->execute(['post_id' => $postId]);
    bms_db()->prepare('DELETE FROM ' . bms_table('posts') . ' WHERE id = :id')->execute(['id' => $postId]);
}

/**
 * The newest $limit revisions of $postType ('stream' or 'page'), of the
 * Stream Post or Page with $slug when one is given, newest first.
 */
function bms_list_revisions(?string $slug = null, int $limit = 100, string $postType = 'stream'): array
{
    if (!bms_is_installed()) {
        return [];
    }
    $postType = $postType === 'page' ? 'page' : 'stream';
    if ($postType === 'page' && !bms_revisions_post_type_ready()) {
        return [];
    }
    $limit = max(1, min(250, $limit));
    $sql = 'SELECT r.*, u.display_name AS author_name FROM ' . bms_table('revisions') . ' r LEFT JOIN ' . bms_table('users') . ' u ON u.id = r.author_id';
    $conditions = [];
    $params = [];
    if (bms_revisions_post_type_ready()) {
        $conditions[] = 'r.post_type = :post_type';
        $params['post_type'] = $postType;
    }
    if ($slug !== null && trim($slug) !== '') {
        $conditions[] = 'r.slug = :slug';
        $params['slug'] = bms_slugify($slug);
    }
    if ($conditions !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }
    $sql .= ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $limit;
    $stmt = bms_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * The slug and type of the post with $postId, in any status, Trash too: the
 * revisions screen lists a post's revisions by them, as its address by slug
 * did (Work 65F). Null when there is no such post.
 */
function bms_revision_list_post(int $postId): ?array
{
    if ($postId < 1 || !bms_is_installed() || !bms_database_content_columns_ready()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT slug, post_type FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_revision_list_post', $e);
        return null;
    }
    if (!is_array($row) || !in_array((string)($row['post_type'] ?? ''), ['stream', 'page'], true)) {
        return null;
    }
    return ['slug' => bms_slugify((string)$row['slug']), 'post_type' => (string)$row['post_type']];
}

/**
 * The id of a post of $postType with $slug, published first, then a draft,
 * a scheduled post, or one in Trash: the revisions screen's address by id
 * lists the same revisions as its address by slug. 0 when there is none.
 */
function bms_revision_list_post_id(string $slug, string $postType): int
{
    $slug = bms_slugify($slug);
    if ($slug === '' || !bms_is_installed() || !bms_database_content_columns_ready()) {
        return 0;
    }
    try {
        $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('posts') . " WHERE slug = :slug AND post_type = :post_type ORDER BY CASE status WHEN 'published' THEN 0 WHEN 'draft' THEN 1 WHEN 'scheduled' THEN 2 ELSE 3 END, id LIMIT 1");
        $stmt->execute(['slug' => $slug, 'post_type' => $postType === 'page' ? 'page' : 'stream']);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_revision_list_post_id', $e);
        return 0;
    }
}

/** How many revisions the Stream Post or Page ($postType) with $slug has. */
function bms_revision_count_for_slug(string $slug, string $postType = 'stream'): int
{
    if (!bms_is_installed()) {
        return 0;
    }
    $postType = $postType === 'page' ? 'page' : 'stream';
    if (!bms_revisions_post_type_ready()) {
        if ($postType === 'page') {
            return 0;
        }
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('revisions') . ' WHERE slug = :slug');
        $stmt->execute(['slug' => bms_slugify($slug)]);
        return (int)$stmt->fetchColumn();
    }
    $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('revisions') . ' WHERE post_type = :post_type AND slug = :slug');
    $stmt->execute(['post_type' => $postType, 'slug' => bms_slugify($slug)]);
    return (int)$stmt->fetchColumn();
}

function bms_get_revision(int $id): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT r.*, u.display_name AS author_name FROM ' . bms_table('revisions') . ' r LEFT JOIN ' . bms_table('users') . ' u ON u.id = r.author_id WHERE r.id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_restore_revision_as_draft(int $id): array
{
    $revision = bms_get_revision($id);
    if (!$revision) {
        throw new RuntimeException('Revision not found.');
    }
    $page = bms_revision_page_for_restore($revision);
    $postType = bms_revision_post_type($revision);
    $slug = bms_slugify((string)($page['slug'] ?? $revision['slug'] ?? 'restored-revision'));
    $baseSlug = $slug !== '' ? $slug : 'restored-revision';
    $slug = $baseSlug;
    $i = 1;
    while (bms_find_database_content_by_slug_status($slug, 'draft', $postType) || bms_find_database_content_by_slug_status($slug, 'published', $postType)) {
        $slug = $baseSlug . '-revision-' . date('Ymd-His') . ($i > 1 ? '-' . $i : '');
        $i++;
    }

    $page['slug'] = $slug;
    $restored = bms_database_content_page_for_status($page, 'draft', $postType);
    $filename = bms_database_content_filename_for_page($restored);
    if ($postType === 'page') {
        // A Page's revision becomes a new draft Page, inserted beside the
        // Page, never written over another (docs/PAGE-LIFECYCLE.md).
        require_once __DIR__ . '/pages.php';
        bms_insert_new_page($restored, 'pages/drafts', $filename, bms_revision_original_author_id($revision));
    } else {
        bms_sync_stream_metadata($restored, 'drafts', $filename, bms_revision_original_author_id($revision));
    }
    return $restored + ['filename' => $filename];
}

function bms_record_trashed_content(array $page, string $originalStatus, string $originalFilename, string $trashFilename, string $trashPath = ''): void
{
    if (!bms_is_installed()) {
        return;
    }
    $normalizedStatus = in_array($originalStatus, ['published', 'scheduled'], true) ? $originalStatus : 'draft';
    $originalSection = $normalizedStatus === 'published' ? 'published' : ($normalizedStatus === 'scheduled' ? 'scheduled' : 'drafts');
    $originalAuthorId = bms_content_author_id_for_file($originalSection, $originalFilename);
    if ($originalAuthorId === null && (int)($page['author_id'] ?? 0) > 0) {
        $originalAuthorId = (int)$page['author_id'];
    }
    $frontMatter = bms_content_front_matter_for_database($page);
    $frontMatterJson = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = (string)($page['body'] ?? '');
    $hash = hash('sha256', $body . "\n" . ($frontMatterJson ?: '{}'));
    $virtualPath = trim($trashPath) !== ''
        ? str_replace(rtrim(bms_root_path(), '/\\') . '/', '', $trashPath)
        : 'content/trash/' . basename($trashFilename ?: (date('Ymd-His') . '-' . $normalizedStatus . '-' . bms_database_content_filename_for_page($page)));
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);

    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('trash') . ' (post_id, title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at) VALUES (:post_id, :title, :slug, :original_status, :original_filename, :trash_filename, :markdown_path, :post_type, :content_body, :content_front_matter, :content_source, :content_hash, :original_author_id, :deleted_by, NOW())');
        $stmt->execute([
            'post_id' => $postId > 0 ? $postId : null,
            'title' => (string)($page['title'] ?? 'Untitled'),
            'slug' => (string)($page['slug'] ?? bms_slugify((string)($page['title'] ?? 'untitled'))),
            'original_status' => $normalizedStatus,
            'original_filename' => basename($originalFilename),
            'trash_filename' => basename($trashFilename),
            'markdown_path' => $virtualPath,
            'post_type' => 'stream',
            'content_body' => $body,
            'content_front_matter' => $frontMatterJson ?: '{}',
            'content_source' => 'database',
            'content_hash' => $hash,
            'original_author_id' => $originalAuthorId,
            'deleted_by' => bms_current_user_id(),
        ]);
    } catch (Throwable $e) {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('trash') . ' (title, slug, original_status, original_filename, trash_filename, markdown_path, content_hash, original_author_id, deleted_by, deleted_at) VALUES (:title, :slug, :original_status, :original_filename, :trash_filename, :markdown_path, :content_hash, :original_author_id, :deleted_by, NOW())');
        $stmt->execute([
            'title' => (string)($page['title'] ?? 'Untitled'),
            'slug' => (string)($page['slug'] ?? bms_slugify((string)($page['title'] ?? 'untitled'))),
            'original_status' => $normalizedStatus,
            'original_filename' => basename($originalFilename),
            'trash_filename' => basename($trashFilename),
            'markdown_path' => $virtualPath,
            'content_hash' => $hash,
            'original_author_id' => $originalAuthorId,
            'deleted_by' => bms_current_user_id(),
        ]);
    }
}

function bms_trash_row_to_content_page(array $row, string $postType = 'stream'): array
{
    $frontMatter = [];
    $encoded = (string)($row['content_front_matter'] ?? '');
    if ($encoded !== '') {
        $decoded = json_decode($encoded, true);
        if (is_array($decoded)) {
            $frontMatter = $decoded;
        }
    }
    $body = (string)($row['content_body'] ?? '');
    $postType = $postType === 'page' ? 'page' : 'stream';
    return [
        'title' => (string)($row['title'] ?? ($postType === 'page' ? 'Untitled Page' : 'Untitled')),
        'slug' => (string)($row['slug'] ?? ''),
        'status' => (string)($row['original_status'] ?? 'draft'),
        'content_type' => $postType,
        'post_type' => $postType,
        'date' => substr((string)($row['deleted_at'] ?? date('Y-m-d')), 0, 10),
        'description' => (string)($frontMatter['description'] ?? ''),
        'category' => $postType === 'page' ? 'Page' : 'Stream',
        'tags' => [],
        'body' => $body,
        'front_matter' => $frontMatter,
        'featured_media' => (string)($frontMatter['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], (string)($frontMatter['featured_media'] ?? '')),
        'stream_created_at' => (string)($frontMatter['stream_created_at'] ?? ''),
        'seo_title' => (string)($frontMatter['seo_title'] ?? ''),
        'robots' => (string)($frontMatter['robots'] ?? ''),
    ];
}

function bms_list_trash_items(): array
{
    if (!bms_is_installed()) {
        return [];
    }
    try {
        $stmt = bms_db()->query('SELECT t.*, u.display_name AS deleted_by_name FROM ' . bms_table('trash') . ' t LEFT JOIN ' . bms_table('users') . ' u ON u.id = t.deleted_by WHERE t.original_status NOT IN (\'page_draft\', \'page_published\') ORDER BY t.deleted_at DESC, t.id DESC');
        $rows = $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_list_trash_items', $e);
        return [];
    }

    return array_map('bms_trash_list_item', $rows);
}

/** One Trash row as Admin -> Content lists it. */
function bms_trash_list_item(array $row): array
{
    $parsed = bms_trash_row_to_content_page($row, 'stream');
    return array_replace($parsed, [
        'trash_id' => (int)$row['id'],
        'title' => (string)($parsed['title'] ?? $row['title'] ?? 'Untitled'),
        'slug' => (string)($parsed['slug'] ?? $row['slug'] ?? ''),
        'filename' => (string)$row['trash_filename'],
        'original_filename' => (string)$row['original_filename'],
        'original_status' => (string)$row['original_status'],
        'content_status' => 'trash',
        'section' => 'trash',
        'path' => bms_root_path((string)($row['markdown_path'] ?? '')),
        'deleted_at' => (string)$row['deleted_at'],
        'author_id' => (int)($row['original_author_id'] ?? 0),
        'original_author_id' => (int)($row['original_author_id'] ?? 0),
        'deleted_by' => (int)($row['deleted_by'] ?? 0),
        'deleted_by_name' => (string)($row['deleted_by_name'] ?? ''),
        'date' => (string)($parsed['date'] ?? substr((string)$row['deleted_at'], 0, 10)),
        'category' => 'Stream',
        'tags' => [],
        'content_storage' => 'database-trash',
    ]);
}

/**
 * The Stream Post Trash filter of bms_list_trash_items(), with the Admin ->
 * Content search over the fields that list searches: title, front matter
 * description, body, and slug.
 *
 * @return array{where:string,params:array<string,mixed>}
 */
function bms_trash_query_filters(string $adminSearch): array
{
    $where = "t.original_status NOT IN ('page_draft', 'page_published')";
    $params = [];
    if ($adminSearch !== '') {
        $description = 'CASE WHEN JSON_VALID(t.content_front_matter) = 1 AND JSON_TYPE(JSON_EXTRACT(t.content_front_matter, \'$.description\')) = \'STRING\''
            . ' THEN JSON_UNQUOTE(JSON_EXTRACT(t.content_front_matter, \'$.description\')) ELSE \'\' END';
        $where .= ' AND ' . bms_admin_content_search_sql("CONCAT(t.title, ' ', " . $description . ", ' ', COALESCE(t.content_body, ''), ' ', t.slug)");
        $params['bms_admin_search'] = bms_stream_like_escape(strtolower($adminSearch));
    }
    return ['where' => $where, 'params' => $params];
}

/** How many Stream Posts are in Trash, as bms_list_trash_items() lists them. */
function bms_trash_count(string $adminSearch = ''): int
{
    if (!bms_is_installed()) {
        return 0;
    }
    try {
        $filters = bms_trash_query_filters($adminSearch);
        $statement = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('trash') . ' t WHERE ' . $filters['where']);
        $statement->execute($filters['params']);
        return max(0, (int)$statement->fetchColumn());
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_trash_count', $e);
        return 0;
    }
}

/**
 * One page of Trash as Admin -> Content lists it: latest deletion first, or
 * earliest first, items deleted at the same moment by newest id either way,
 * as the list sorted them. A page past the last shows the last page.
 *
 * @return array{total:int,page:int,total_pages:int,items:list<array>}
 */
function bms_trash_query_page(string $adminSearch, bool $oldestFirst, int $perPage, int $pageNumber): array
{
    $perPage = max(1, $perPage);
    $total = bms_trash_count($adminSearch);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $pageNumber = min($totalPages, max(1, $pageNumber));
    $items = [];
    if ($total > 0) {
        try {
            $filters = bms_trash_query_filters($adminSearch);
            $statement = bms_db()->prepare('SELECT t.*, u.display_name AS deleted_by_name FROM ' . bms_table('trash') . ' t LEFT JOIN ' . bms_table('users') . ' u ON u.id = t.deleted_by WHERE ' . $filters['where']
                . ' ORDER BY t.deleted_at ' . ($oldestFirst ? 'ASC' : 'DESC') . ', t.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($pageNumber - 1) * $perPage));
            $statement->execute($filters['params']);
            $items = array_map('bms_trash_list_item', $statement->fetchAll() ?: []);
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_trash_query_page', $e);
            $items = [];
        }
    }
    return ['total' => $total, 'page' => $pageNumber, 'total_pages' => $totalPages, 'items' => $items];
}

function bms_get_trash_item(int $id): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('trash') . ' WHERE id = :id AND original_status NOT IN (\'page_draft\', \'page_published\') LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_restore_trash_item(int $id): array
{
    $item = bms_get_trash_item($id);
    if (!$item) {
        throw new RuntimeException('Trash item not found.');
    }
    $page = bms_trash_row_to_content_page($item, 'stream');
    $originalStatus = (string)($item['original_status'] ?? 'draft');
    $status = in_array($originalStatus, ['published', 'scheduled'], true) ? $originalStatus : 'draft';
    $section = $status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts');
    $restored = bms_database_content_page_for_status($page, $status, 'stream');
    $filename = basename((string)($item['original_filename'] ?: bms_database_content_filename_for_page($restored)));
    $slug = bms_slugify((string)($restored['slug'] ?? pathinfo($filename, PATHINFO_FILENAME)));
    $linkedPostId = (int)($item['post_id'] ?? 0);
    $conflict = bms_find_database_content_by_slug_status($slug, $status, 'stream');
    if ($conflict && (int)($conflict['post_id'] ?? $conflict['id'] ?? 0) !== $linkedPostId) {
        throw new RuntimeException('A ' . ($status === 'published' ? 'published stream post' : ($status === 'scheduled' ? 'scheduled stream post' : 'draft')) . ' already uses this slug. Rename or remove it first.');
    }
    if ($linkedPostId > 0) {
        $linked = bms_db()->prepare('SELECT id, status, post_type FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $linked->execute(['id' => $linkedPostId]);
        $linkedRow = $linked->fetch();
        if (!is_array($linkedRow) || (string)($linkedRow['status'] ?? '') !== 'trash' || (string)($linkedRow['post_type'] ?? '') !== 'stream') {
            throw new RuntimeException('The trashed post identity is unavailable or no longer in Trash.');
        }
        $restored['post_id'] = $linkedPostId;
        $restored['id'] = $linkedPostId;
    }
    $originalAuthorId = (int)($item['original_author_id'] ?? 0);
    $pdo = bms_db();
    $pdo->beginTransaction();
    try {
        bms_sync_stream_metadata($restored, $section, $filename, $originalAuthorId > 0 ? $originalAuthorId : null);
        $pdo->prepare('DELETE FROM ' . bms_table('trash') . ' WHERE id = :id')->execute(['id' => $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $restored + ['filename' => $filename, 'restored_status' => $status];
}

function bms_delete_trash_item_permanently(int $id): ?array
{
    $item = bms_get_trash_item($id);
    if (!$item) {
        return null;
    }
    $path = bms_root_path((string)($item['markdown_path'] ?? ''));
    if (is_file($path)) {
        @unlink($path);
    }
    $postId = (int)($item['post_id'] ?? 0);
    if ($postId > 0) {
        $pdo = bms_db();
        bms_activitypub_ensure_tombstone_before_permanent_delete($postId);
        $pdo->prepare('DELETE FROM ' . bms_table('post_terms') . ' WHERE post_id = :post_id')->execute(['post_id' => $postId]);
        $pdo->prepare("DELETE FROM " . bms_table('posts') . " WHERE id = :id AND status = 'trash'")->execute(['id' => $postId]);
    }
    bms_db()->prepare('DELETE FROM ' . bms_table('trash') . ' WHERE id = :id')->execute(['id' => $id]);
    return $item;
}

function bms_empty_trash(): int
{
    $items = bms_list_trash_items();
    $count = 0;
    foreach ($items as $item) {
        $id = (int)($item['trash_id'] ?? 0);
        if ($id > 0) {
            bms_delete_trash_item_permanently($id);
            $count++;
        }
    }
    return $count;
}

function bms_find_post_by_markdown_path(string $section, string $filename): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $section = trim(str_replace('\\', '/', $section), '/');
    if (!in_array($section, ['published', 'drafts', 'scheduled', 'pages/published', 'pages/drafts'], true)) {
        $section = $section === 'published' ? 'published' : 'drafts';
    }
    $status = trim($section, '/') === 'scheduled' ? 'scheduled' : (str_contains($section, 'published') ? 'published' : 'draft');
    $path = 'content/' . $section . '/' . basename($filename);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE markdown_path = :markdown_path AND status = :status LIMIT 1');
    $stmt->execute(['markdown_path' => $path, 'status' => $status]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_content_author_id_for_file(string $section, string $filename): ?int
{
    try {
        $post = bms_find_post_by_markdown_path($section, $filename);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_content_author_id_for_file', $e);
        return null;
    }
    $authorId = (int)($post['author_id'] ?? 0);
    return $authorId > 0 ? $authorId : null;
}

function bms_post_author_id_by_id(int $postId): ?int
{
    if ($postId < 1 || !bms_is_installed()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT author_id FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $authorId = (int)$stmt->fetchColumn();
        return $authorId > 0 ? $authorId : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_post_author_id_by_id', $e);
        return null;
    }
}

function bms_revision_original_author_id(array $revision): ?int
{
    $postAuthorId = bms_post_author_id_by_id((int)($revision['post_id'] ?? 0));
    if ($postAuthorId !== null) {
        return $postAuthorId;
    }
    $revisionAuthorId = (int)($revision['author_id'] ?? 0);
    return $revisionAuthorId > 0 ? $revisionAuthorId : null;
}

function bms_content_subject_for_file(string $section, string $filename, array $page = []): array
{
    $section = trim(str_replace('\\', '/', $section), '/');
    if (!in_array($section, ['published', 'drafts', 'scheduled', 'pages/published', 'pages/drafts'], true)) {
        $section = $section === 'published' ? 'published' : 'drafts';
    }
    $post = null;
    try {
        $post = bms_find_post_by_markdown_path($section, $filename);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_content_subject_for_file', $e);
        $post = null;
    }
    return array_replace($page, [
        'author_id' => (int)($post['author_id'] ?? 0),
        'post_id' => (int)($post['id'] ?? 0),
        'section' => $section,
        'filename' => basename($filename),
    ]);
}



function bms_save_autosave(string $draftKey, array $fields, string $markdown): void
{
    if (!bms_is_installed()) {
        return;
    }
    $draftKey = substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64);
    $userId = bms_current_user_id();
    $title = trim((string)($fields['title'] ?? ''));
    $slug = bms_slugify((string)($fields['slug'] ?? $title ?: 'autosave'));
    $section = (string)($fields['section'] ?? 'drafts');
    $section = $section === 'published' ? 'published' : 'drafts';
    $filename = basename((string)($fields['filename'] ?? ''));
    $fieldsJson = json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $sql = 'INSERT INTO ' . bms_table('autosaves') . ' (user_id, draft_key, title, slug, section, filename, markdown, fields_json, created_at, updated_at) '
        . 'VALUES (:user_id, :draft_key, :title, :slug, :section, :filename, :markdown, :fields_json, NOW(), NOW()) '
        . 'ON DUPLICATE KEY UPDATE title = VALUES(title), slug = VALUES(slug), section = VALUES(section), filename = VALUES(filename), markdown = VALUES(markdown), fields_json = VALUES(fields_json), updated_at = NOW()';
    $stmt = bms_db()->prepare($sql);
    $stmt->execute([
        'user_id' => $userId,
        'draft_key' => $draftKey,
        'title' => $title,
        'slug' => $slug,
        'section' => $section,
        'filename' => $filename,
        'markdown' => $markdown,
        'fields_json' => $fieldsJson ?: '{}',
    ]);
}

function bms_get_autosave(string $draftKey): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $draftKey = substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('autosaves') . ' WHERE draft_key = :draft_key AND user_id = :user_id LIMIT 1');
    $stmt->execute(['draft_key' => $draftKey, 'user_id' => bms_current_user_id()]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        return null;
    }
    $fields = json_decode((string)($row['fields_json'] ?? '{}'), true);
    if (!is_array($fields)) {
        $fields = [];
    }
    $row['fields'] = $fields;
    return $row;
}

function bms_delete_autosave(string $draftKey): void
{
    if (!bms_is_installed()) {
        return;
    }
    $draftKey = substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64);
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('autosaves') . ' WHERE draft_key = :draft_key AND user_id = :user_id');
    $stmt->execute(['draft_key' => $draftKey, 'user_id' => bms_current_user_id()]);
}

function bms_restore_revision_over_current(int $id): array
{
    $revision = bms_get_revision($id);
    if (!$revision) {
        throw new RuntimeException('Revision not found.');
    }
    $revisionPage = bms_revision_page_for_restore($revision);
    $slug = bms_slugify((string)($revision['slug'] ?? $revisionPage['slug'] ?? 'restored-revision'));
    $targetStatus = (string)($revision['status'] ?? '') === 'published' ? 'published' : 'draft';
    if (bms_revision_post_type($revision) === 'page') {
        return bms_restore_page_revision_over_current($revision, $revisionPage, $slug, $targetStatus);
    }
    $section = $targetStatus === 'published' ? 'published' : 'drafts';
    $filename = basename((string)($revision['original_filename'] ?: ($slug . '.md')));
    $currentPage = bms_find_database_content_by_markdown_path($section, $filename) ?: bms_find_database_content_by_slug_status($slug, $targetStatus, 'stream');
    $targetAuthorId = null;
    if ($currentPage) {
        $targetAuthorId = (int)($currentPage['author_id'] ?? 0) ?: null;
        if (function_exists('bms_require_content_file_access')) {
            bms_require_content_file_access($section, $filename, 'edit_content', $currentPage);
        }
        bms_record_revision_from_page($currentPage, $targetStatus, $filename, $targetAuthorId);
    }
    $restored = bms_database_content_page_for_status(array_replace($revisionPage, ['slug' => $slug]), $targetStatus, 'stream');
    if ($currentPage) {
        $restored['post_id'] = (int)($currentPage['post_id'] ?? $currentPage['id'] ?? 0);
        $restored['id'] = $restored['post_id'];
    }
    $filename = bms_database_content_filename_for_page($restored);
    bms_sync_stream_metadata($restored, $section, $filename, $targetAuthorId ?? bms_revision_original_author_id($revision));
    return $restored + ['filename' => $filename, 'restored_status' => $targetStatus];
}

/**
 * bms_restore_revision_over_current() for a Page's revision: the Page with
 * the revision's file name, or its slug, in the revision's status gets the
 * revision's title, slug, date, descriptions, robots setting, and body, and
 * keeps its other values. bms_update_existing_page() keeps the Page as it
 * stood as a revision first, in the same transaction, and writes nothing
 * when the Page changed after it was read. With no such Page, the revision
 * becomes a new Page in that status.
 */
function bms_restore_page_revision_over_current(array $revision, array $revisionPage, string $slug, string $targetStatus): array
{
    require_once __DIR__ . '/pages.php';
    $section = $targetStatus === 'published' ? 'pages/published' : 'pages/drafts';
    $filename = basename((string)($revision['original_filename'] ?: ($slug . '.md')));
    $currentPage = bms_find_database_content_by_markdown_path($section, $filename) ?: bms_find_database_content_by_slug_status($slug, $targetStatus, 'page');
    $restored = bms_database_content_page_for_status(array_replace($revisionPage, ['slug' => $slug]), $targetStatus, 'page');
    $restoredFilename = bms_database_content_filename_for_page($restored);
    if ($currentPage) {
        bms_require_content_file_access($section, $filename, 'edit_content', $currentPage);
        bms_update_existing_page($currentPage, $restored, $section, $restoredFilename, true);
    } else {
        bms_insert_new_page($restored, $section, $restoredFilename, bms_revision_original_author_id($revision));
    }
    return $restored + ['filename' => $restoredFilename, 'restored_status' => $targetStatus];
}

// Config is only a bootstrap fallback after installation. The persisted General
// Settings timezone is the runtime source of truth for every normal request.
try {
    bms_apply_site_timezone();
} catch (Throwable $e) {
    // Keep config.php's timezone fallback if settings are unavailable during setup or repair.
}
