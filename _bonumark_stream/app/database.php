<?php
/**
 * The database: the connection, settings, migrations, the upgrade's
 * recovery state, and a new site's first rows.
 *
 * Pages, posts, revisions and Trash are in the database-*.php files, by
 * topic. This file loads them first, so they are all defined before
 * anything else runs, as when they were all in this file.
 */
// First, so that a page waits while an upgrade puts its files in place.
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database-content.php';
require_once __DIR__ . '/database-content-save.php';
require_once __DIR__ . '/database-posts.php';
require_once __DIR__ . '/database-revisions.php';
require_once __DIR__ . '/database-trash.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/publication.php';
require_once __DIR__ . '/activitypub.php';
require_once __DIR__ . '/stream-order.php';
require_once __DIR__ . '/stream-sort-key.php';
require_once __DIR__ . '/sitemap-edition.php';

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
 * Try what installing and upgrading do to tables, before the installer makes
 * anything: create one, add a column and an index to it, and drop it. DROP
 * goes first, on a table that isn't there: without that right the test table
 * would stay. $db is the connection as the installer keeps it. A
 * RuntimeException says which right is missing.
 */
function bms_database_require_table_rights(PDO $pdo, array $db): void
{
    $table = '`' . (string)$db['prefix'] . 'install_check_' . bin2hex(random_bytes(4)) . '`';
    $made = false;
    $step = '';
    try {
        foreach ([
            'drop' => 'DROP TABLE IF EXISTS ' . $table,
            'create' => 'CREATE TABLE ' . $table . ' (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'alter' => 'ALTER TABLE ' . $table . ' ADD COLUMN `note` VARCHAR(40) NOT NULL DEFAULT \'\'',
            'add an index to' => 'ALTER TABLE ' . $table . ' ADD KEY `note` (`note`)',
        ] as $step => $statement) {
            $pdo->exec($statement);
            $made = $made || $step === 'create';
        }
        $step = 'drop';
        $made = false;
        $pdo->exec('DROP TABLE ' . $table);
    } catch (PDOException $e) {
        bms_log_sanitized_exception('installer-database', $e);
        if ($made) {
            try {
                $pdo->exec('DROP TABLE ' . $table);
            } catch (PDOException $left) {
                bms_log_sanitized_exception('installer-database', $left);
            }
        }
        throw new RuntimeException('The database user could connect, but could not ' . $step . ' a table in this database. In your hosting control panel, give the user all privileges on the database, then try again. Nothing was installed. The exact reason is recorded in the PHP error log.');
    }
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

/** How long a web request waits for an answer of the database before it gives the database up, in seconds. */
const BMS_DATABASE_ANSWER_SECONDS = 30;

/**
 * This request's connection, for bms_db(): pdo, once it is open; refused, the
 * failure that is not tried again; and patient, whether each answer may take
 * as long as it takes. It may on the command line, and in a web request once
 * bms_db_wait_for_long_work() or bms_db_wait_for_change() was called.
 */
function &bms_db_connection(): array
{
    static $connection = ['pdo' => null, 'refused' => null, 'patient' => PHP_SAPI === 'cli'];
    return $connection;
}

/**
 * Let this request wait for the database as long as it takes: a statement of
 * an upgrade, a migration, an export or an import can take minutes on a large
 * site. An open connection can't be told so, and another takes its place, so
 * this is called before the work takes a database lock or begins a
 * transaction. Where the database takes no other, as at its limit of them,
 * the open one goes on, with its limit: it isn't given up for one that may
 * not come.
 */
function bms_db_wait_for_long_work(): void
{
    $connection = &bms_db_connection();
    if ($connection['patient']) {
        return;
    }
    $open = $connection;
    $connection = ['pdo' => null, 'refused' => null, 'patient' => true];
    if (!$open['pdo'] instanceof PDO) {
        return;
    }
    try {
        bms_db();
    } catch (PDOException $e) {
        bms_log_lookup_failure('bms_db_wait_for_long_work', $e, true);
        $connection = $open;
    }
}

/**
 * Let a change to the site take as long as the database needs, from here on
 * (bms_db_wait_for_long_work()). A change that a request gives up on while
 * the database confirms it can be stored all the same, and what comes after
 * it, such as telling followers, would not happen. The database has answered
 * this request before, so one that never answers doesn't hold it here.
 */
function bms_db_wait_for_change(): void
{
    $pdo = bms_db_connection()['pdo'];
    if ($pdo instanceof PDO && !$pdo->inTransaction()) {
        bms_db_wait_for_long_work();
    }
}

/**
 * Open a connection to the database that $db describes. Unless $patient, it is
 * lost once an answer takes BMS_DATABASE_ANSWER_SECONDS, the server's first
 * words included: a database that takes the connection and then says nothing
 * would hold the page for a day. PHP sets the limit as it connects, and a
 * host's own shorter one stays.
 */
function bms_db_open(array $db, bool $patient): PDO
{
    $limit = !$patient && (int)ini_get('mysqlnd.net_read_timeout') > BMS_DATABASE_ANSWER_SECONDS
        ? ini_set('mysqlnd.net_read_timeout', (string)BMS_DATABASE_ANSWER_SECONDS) : false;
    // PHP also warns of some failures, such as a host it can't find. The
    // exception says the same.
    $reporting = error_reporting(error_reporting() & ~E_WARNING);
    try {
        return new PDO(bms_db_dsn($db), (string)($db['user'] ?? ''), (string)($db['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } finally {
        error_reporting($reporting);
        if ($limit !== false) {
            ini_set('mysqlnd.net_read_timeout', $limit);
        }
    }
}

function bms_db(): PDO
{
    $connection = &bms_db_connection();
    if ($connection['pdo'] instanceof PDO) {
        return $connection['pdo'];
    }
    if ($connection['refused'] !== null) {
        throw $connection['refused'];
    }

    $db = bms_db_config();
    if (!bms_has_database_config()) {
        throw new RuntimeException('Bonumark Stream is not connected to a database yet. Run the installer.');
    }

    $began = microtime(true);
    try {
        $pdo = $connection['pdo'] = bms_db_open($db, $connection['patient']);
    } catch (PDOException $e) {
        // A public page tries once (bms_answer_public_route()), and so does
        // any other that waited: a server that doesn't answer can take a
        // minute to say so each time.
        if (is_array($GLOBALS['bms_public_route'] ?? null) || (!$connection['patient'] && microtime(true) - $began >= 1)) {
            $connection['refused'] = $e;
        }
        throw $e;
    }

    // All persisted system timestamps are canonical UTC. This removes any
    // dependence on the MySQL/MariaDB server's own session timezone for NOW().
    // MariaDB 11.6.2 and later also turn innodb_snapshot_isolation off for
    // this connection. It is on by default there, and a save would fail once
    // another one had written a row of it since it began. The other servers
    // read that part as a comment.
    $pdo->exec("SET time_zone = '+00:00' /*M!110602 , SESSION innodb_snapshot_isolation = OFF */");

    return $pdo;
}

function bms_db_test_connection(array $db): array
{
    $host = (string)($db['host'] ?? 'localhost');
    $name = (string)($db['name'] ?? '');
    $user = (string)($db['user'] ?? '');

    if ($name === '' || $user === '' || $host === '') {
        throw new RuntimeException('Database host, name, and username are required.');
    }

    return bms_database_require_supported(bms_db_open($db, PHP_SAPI === 'cli'));
}

function bms_db_supports_mysql(): bool
{
    return extension_loaded('pdo') && in_array('mysql', PDO::getAvailableDrivers(), true);
}

/**
 * Whether PHP has mbstring, which Bonumark Stream requires: the installer
 * refuses to install without it, and System Check reports it.
 */
function bms_php_supports_mbstring(): bool
{
    return extension_loaded('mbstring');
}

/**
 * Why this PHP cannot run Bonumark Stream, for the installer to refuse
 * with, or '' when it can: each extension it requires and lacks, PDO MySQL
 * and mbstring.
 */
function bms_missing_extensions_error(): string
{
    $missing = [];
    if (!bms_db_supports_mysql()) {
        $missing[] = 'The PDO MySQL extension is not enabled on this server. Ask your host to enable pdo_mysql.';
    }
    if (!bms_php_supports_mbstring()) {
        $missing[] = 'The PHP mbstring extension is not enabled on this server. Bonumark Stream requires it. Ask your host to enable mbstring.';
    }
    return implode(' ', $missing);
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

/** Store those of $settings, each named as its field, that the form being sent changed (bms_settings_field_changed()). */
function bms_set_changed_settings(array $settings): void
{
    foreach ($settings as $name => $value) {
        if (bms_settings_field_changed((string)$name)) {
            bms_set_setting((string)$name, (string)$value);
        }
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
 * Open the migration lock file, and make it where there is none. One that
 * another account made, such as an earlier run of a script as root, is
 * opened for reading: a lock can be taken on a file one may only read. Other
 * accounts may read a new one, whatever the umask, so that they can take the
 * lock after this one.
 *
 * @return resource
 */
function bms_open_migration_lock()
{
    $lockPath = bms_root_path('tmp/migration.lock');
    $lockDir = dirname($lockPath);
    if (!is_dir($lockDir)) {
        mkdir($lockDir, 0755, true);
    }
    $new = !file_exists($lockPath);
    $lockHandle = @fopen($lockPath, 'c') ?: @fopen($lockPath, 'r');
    if (!$lockHandle) {
        throw new RuntimeException('Could not open _bonumark_stream/tmp/migration.lock. If another account made it, delete it while no upgrade runs; otherwise check that _bonumark_stream/tmp/ is writable.');
    }
    if ($new) {
        @chmod($lockPath, ((int)@fileperms($lockDir) & 0666) | 0644);
    }
    return $lockHandle;
}

/**
 * Take the migration lock, which every migration runner since v0.4 takes,
 * and an upgrade from before its first change on, and return its handle for
 * bms_migration_unlock(). Throws BmsMigrationLockedException if another
 * process holds it.
 *
 * @return resource
 */
function bms_migration_lock()
{
    $lockHandle = bms_open_migration_lock();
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
        bms_db_wait_for_long_work();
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
 * The upgrader also writes it before it changes the first file
 * (upgrader.php): its phase is then software_copy, and its status
 * copy_in_progress, or recovery_required once it failed.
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
    if (!in_array($status, ['copy_in_progress', 'migration_in_progress', 'recovery_required'], true)) {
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
 * settings config.php has no default for. the installer stores exactly these,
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
        'site_footer_text' => '',
        'primary_navigation_enabled' => '0',
        'primary_navigation' => json_encode([
            ['label' => 'Home', 'url' => '/', 'target' => '_self'],
        ], JSON_UNESCAPED_SLASHES),
        // The version that installed the site.
        'fresh_install_baseline' => bms_version(),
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

/**
 * End this web request when the installed site's database can't be read,
 * before it goes on with the defaults of settings it can't read: Admin's
 * sign-in would show a form nobody can use, and ActivityPub would say that
 * there is no account. What is thrown is answered as the address answers a
 * failure (bms_answer_failure()).
 */
function bms_require_readable_database(): void
{
    if (!bms_is_installed()) {
        return;
    }
    try {
        bms_db()->query('SELECT 1 FROM ' . bms_table('settings') . ' LIMIT 1')->fetchAll();
    } catch (Throwable $e) {
        // A connection that config.php doesn't describe can't be read either.
        $GLOBALS['bms_database_unreadable'] = true;
        throw $e;
    }
}

// Every address but a public page, which asks for itself first
// (bms_check_public_route_database()), reads the database here first.
if (PHP_SAPI !== 'cli' && !array_key_exists('bms_public_route', $GLOBALS)) {
    bms_require_readable_database();
}

// Config is only a bootstrap fallback after installation. The persisted General
// Settings timezone is the runtime source of truth for every normal request.
try {
    bms_apply_site_timezone();
} catch (Throwable $e) {
    // Keep config.php's timezone fallback if settings are unavailable during setup or repair.
}
