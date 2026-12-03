<?php
require_once __DIR__ . '/_bonumark_stream/app/database.php';
require_once __DIR__ . '/_bonumark_stream/app/install-key.php';

bms_send_security_headers();

if (bms_is_installed()) {
    bms_redirect(bms_admin_url('login.php'));
}
// The installer keeps its progress in a session. An installed site only
// sends visitors to sign-in, so they get no session here.
bms_start_secure_session();

function bm_install_token(): string
{
    if (empty($_SESSION['bm_install_token'])) {
        $_SESSION['bm_install_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['bm_install_token'];
}

function bm_verify_install_token(): void
{
    $token = (string)($_POST['install_token'] ?? '');
    if ($token === '' || !hash_equals((string)($_SESSION['bm_install_token'] ?? ''), $token)) {
        bm_installer_error_page('Invalid installer request', 'The installer request token was missing or invalid.', 403);
    }
}

function bm_install_url(string $step = ''): string
{
    return bms_url_path('install.php' . ($step ? '?step=' . urlencode($step) : ''));
}


function bm_detect_base_path_from_request(): string
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = rtrim(dirname($script), '/\\');
    if ($dir === '.' || $dir === '/') {
        return '';
    }
    return '/' . trim($dir, '/');
}

function bm_detect_base_url_from_request(): string
{
    return rtrim(bms_install_base_url_from_request(), '/');
}

function bm_valid_timezone(string $timezone): bool
{
    return in_array($timezone, DateTimeZone::listIdentifiers(), true);
}

function bm_timezone_select(string $name, string $label, string $selected = '', string $help = ''): void
{
    $id = 'field_' . preg_replace('/[^a-z0-9_]+/i', '_', $name);
    $zones = DateTimeZone::listIdentifiers();
    sort($zones, SORT_STRING);
    $selected = $selected !== '' && bm_valid_timezone($selected) ? $selected : 'UTC';

    echo '<label for="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</label>';
    echo '<select id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" required>';

    $currentGroup = null;
    foreach ($zones as $zone) {
        $parts = explode('/', $zone, 2);
        $group = count($parts) === 2 ? $parts[0] : 'General';
        if ($group !== $currentGroup) {
            if ($currentGroup !== null) {
                echo '</optgroup>';
            }
            $currentGroup = $group;
            echo '<optgroup label="' . htmlspecialchars($group, ENT_QUOTES, 'UTF-8') . '">';
        }
        echo '<option value="' . htmlspecialchars($zone, ENT_QUOTES, 'UTF-8') . '"' . ($zone === $selected ? ' selected' : '') . '>' . htmlspecialchars($zone, ENT_QUOTES, 'UTF-8') . '</option>';
    }

    if ($currentGroup !== null) {
        echo '</optgroup>';
    }

    echo '</select>';
    if ($help !== '') {
        echo '<p class="field-help">' . htmlspecialchars($help, ENT_QUOTES, 'UTF-8') . '</p>';
    }
}

function bm_readonly_info(string $label, string $value, string $help = ''): void
{
    echo '<div class="readonly-field"><span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span><strong>' . htmlspecialchars($value !== '' ? $value : 'Not detected', ENT_QUOTES, 'UTF-8') . '</strong></div>';
    if ($help !== '') {
        echo '<p class="field-help">' . htmlspecialchars($help, ENT_QUOTES, 'UTF-8') . '</p>';
    }
}

function bm_sanitize_prefix(string $prefix): string
{
    $prefix = preg_replace('/[^A-Za-z0-9_]/', '', $prefix) ?? '';
    return $prefix !== '' ? $prefix : 'bms_';
}

/**
 * One message for every database connection failure. A refused port, an
 * unknown host, a timeout, and a wrong password look the same in the browser,
 * so the installer cannot be used to probe the network. The exact reason is
 * written to the PHP error log for the site owner.
 */
function bm_installer_connection_failure(PDOException $e): RuntimeException
{
    bms_log_sanitized_exception('installer-database', $e);
    return new RuntimeException('Bonumark Stream could not connect to the database with these details. Check the database name, username, password, and host, then try again. The exact reason is recorded in the PHP error log.');
}

function bm_connect(array $db): PDO
{
    $user = (string)($db['user'] ?? '');
    $pass = (string)($db['password'] ?? '');
    $dsn = bms_db_dsn($db);
    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        throw bm_installer_connection_failure($e);
    }
    // Fresh-install schema and seed writes must use the same canonical UTC
    // database session as normal runtime connections.
    $pdo->exec("SET time_zone = '+00:00'");
    bms_database_require_supported($pdo);
    return $pdo;
}

/**
 * The tables of an installed Bonumark Stream site that already exist under
 * $prefix: its settings and users. The installer only creates a new site;
 * run over an installed one it would replace that site's settings and add a
 * second owner.
 *
 * @return list<string>
 */
function bm_existing_site_tables(PDO $pdo, string $prefix): array
{
    $prefix = bm_sanitize_prefix($prefix);
    $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)');
    $stmt->execute([$prefix . 'settings', $prefix . 'users']);
    $tables = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    sort($tables);
    return $tables;
}

/** Refuse to install over the tables of a site that already uses $prefix. */
function bm_refuse_existing_site(PDO $pdo, string $prefix): void
{
    $tables = bm_existing_site_tables($pdo, $prefix);
    if ($tables === []) {
        return;
    }
    throw new RuntimeException('This database already holds Bonumark Stream tables with the prefix ' . bm_sanitize_prefix($prefix) . ': ' . implode(' and ', $tables) . '. '
        . 'The installer only creates a new site, so it stopped and changed nothing. '
        . 'To update an installed site, keep its _bonumark_stream/config.php and follow docs/UPGRADING.md. '
        . 'To bring back a site whose files were lost, restore its _bonumark_stream/config.php and _bonumark_stream/installed.lock from your backup; docs/server/MANUAL-DEPLOYMENT.md lists the files a site keeps. '
        . 'To install a separate site in this database, choose another table prefix. If an earlier install stopped before it finished, delete those tables first.');
}

function bm_write_config(array $db, array $site): void
{
    $config = bms_default_config();
    $config['version'] = bms_version();
    $config['site_name'] = (string)$site['site_name'];
    $config['site_tagline'] = (string)$site['site_tagline'];
    $config['author_name'] = (string)$site['author_name'];
    $config['timezone'] = (string)$site['timezone'];
    $config['base_path'] = (string)$site['base_path'];
    $config['base_url'] = (string)$site['base_url'];
    $config['public_path'] = '';
    $config['homepage_mode'] = 'stream';
    $config['security_salt'] = bin2hex(random_bytes(32));
    $config['database'] = [
        'host' => (string)$db['host'],
        'name' => (string)$db['name'],
        'user' => (string)$db['user'],
        'password' => (string)$db['password'],
        'charset' => 'utf8mb4',
        'prefix' => bm_sanitize_prefix((string)$db['prefix']),
    ];

    $php = "<?php\nreturn " . var_export($config, true) . ";\n";
    bms_write_file(bms_config_path(), $php);
    @chmod(bms_config_path(), 0640);
    bms_config(true);
}

function bm_seed_database(PDO $pdo, string $prefix, array $site, array $admin): int
{
    $prefix = bm_sanitize_prefix($prefix);
    bms_install_schema($pdo, $prefix);

    $settings = [
        'site_name' => $site['site_name'],
        'site_tagline' => $site['site_tagline'],
        'author_name' => $admin['display_name'],
        'timezone' => $site['timezone'],
        'base_path' => $site['base_path'],
        'base_url' => $site['base_url'],
        'public_path' => '',
        'site_admin_email' => $admin['email'] ?? '',
        'default_editor_mode' => 'visual',
        'default_content_status' => 'draft',
        'homepage_mode' => 'stream',
        'active_public_theme' => 'default',
        'stream_composer_enabled' => '1',
        'stream_posts_per_page' => '20',
        'stream_show_dates' => '1',
        'stream_show_edit_links' => '0',
        'comments_enabled' => '1',
        'comment_registration_enabled' => '0',
        'comments_default_status' => 'approved',
        'registration_mode' => 'disabled',
        'registration_default_role' => 'commenter',
        'registration_require_email_verification' => '1',
        'registration_require_admin_approval' => '0',
        'registration_honeypot_enabled' => '1',
        'media_upload_limit_mb' => '32',
        'homepage_eyebrow' => 'Own your short-form publishing',
        'site_footer_text' => '',
        'show_powered_by' => '1',
        'site_favicon_media_id' => '0',
        'site_favicon_path' => '',
        'pwa_enabled' => '1',
        'pwa_share_target_enabled' => '1',
        'pwa_theme_color' => '#111827',
        'pwa_background_color' => '#0f172a',
        'scheduled_tasks_expected_interval_minutes' => '5',
        'scheduled_tasks_public_traffic_enabled' => '1',
        'scheduled_tasks_heartbeat_enabled' => '1',
        'scheduled_tasks_web_cron_enabled' => '0',
        'analytics_enabled' => '0',
        'analytics_retention_days' => '90',
        'analytics_last_cleanup_date' => '',
        'primary_navigation_enabled' => '0',
        'public_navigation_account_links_enabled' => '1',
        'primary_navigation' => json_encode([
            ['label' => 'Home', 'url' => '/', 'target' => '_self'],
        ], JSON_UNESCAPED_SLASHES),
        'mail_transport' => 'disabled',
        'mail_from_name' => $site['site_name'] ?? 'Bonumark Stream',
        'mail_from_email' => $admin['email'] ?? '',
        'mail_reply_to' => '',
        'mail_smtp_host' => '',
        'mail_smtp_port' => '587',
        'mail_smtp_encryption' => 'tls',
        'mail_smtp_username' => '',
        'mail_smtp_password' => '',
        'content_storage_mode' => 'database',
        'fresh_install_baseline' => bms_version(),
        'version' => bms_version(),
    ];

    $settingStmt = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (:setting_key, :setting_value, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()');
    foreach ($settings as $key => $value) {
        $settingStmt->execute(['setting_key' => $key, 'setting_value' => (string)$value]);
    }

    $username = bms_normalize_username((string)$admin['username']);
    $email = trim((string)$admin['email']);
    $stmt = $pdo->prepare('INSERT INTO `' . $prefix . 'users` (username, display_name, email, email_normalized, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (:username, :display_name, :email, :email_normalized, :email_verified_at, :password_hash, :role, :status, NOW(), NOW())');
    $stmt->execute([
        'username' => $username,
        'display_name' => trim((string)$admin['display_name']),
        'email' => $email,
        'email_normalized' => $email !== '' ? strtolower($email) : null,
        'email_verified_at' => gmdate('Y-m-d H:i:s'),
        'password_hash' => password_hash((string)$admin['password'], PASSWORD_DEFAULT),
        'role' => 'admin',
        'status' => 'active',
    ]);

    return (int)$pdo->lastInsertId();
}

function bm_installer_header(string $title): void
{
    bms_send_security_headers();
    $styleUrl = htmlspecialchars(bms_asset_url('assets/style.css'), ENT_QUOTES, 'UTF-8');
    $adminStyleUrl = htmlspecialchars(bms_asset_url('assets/admin.css'), ENT_QUOTES, 'UTF-8');
    $adminShellStyleUrl = htmlspecialchars(bms_asset_url('assets/admin-shell.css'), ENT_QUOTES, 'UTF-8');
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    // The installer shares the sign-in screen's Admin color tokens.
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $safeTitle . '</title><link rel="stylesheet" href="' . $styleUrl . '"><link rel="stylesheet" href="' . $adminStyleUrl . '"><link rel="stylesheet" href="' . $adminShellStyleUrl . '"></head><body class="bonumark-admin-login"><main class="admin-wrap narrow install-wrap"><p class="eyebrow">Bonumark Stream install</p><h1>' . $safeTitle . '</h1>';
}

function bm_installer_footer(): void
{
    echo '<footer class="admin-footer">Bonumark Stream v' . htmlspecialchars(bms_version(), ENT_QUOTES, 'UTF-8') . '</footer></main></body></html>';
}


function bm_installer_error_page(string $title, string $message, int $status = 400): void
{
    http_response_code($status);
    bm_installer_header($title);
    echo '<section class="panel admin-error-panel"><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p><p><a class="button-link secondary" href="' . htmlspecialchars(bm_install_url(), ENT_QUOTES, 'UTF-8') . '">Return to installer</a></p></section>';
    bm_installer_footer();
    exit;
}

/** True when this browser session entered the current setup key. */
function bm_install_key_verified(string $setupKey): bool
{
    return hash_equals(bms_install_key_fingerprint($setupKey), (string)($_SESSION['bm_install_setup_key'] ?? ''));
}

/** The first installer screen: ask for the setup key and nothing else. */
function bm_installer_key_page(string $error = '', int $status = 200): never
{
    http_response_code($status);
    bm_installer_header('Enter your setup key');
    if ($error !== '') {
        echo '<div class="flash error" role="alert">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    ?>
    <section class="panel">
      <p>Before setup starts, Bonumark Stream checks that you are the person who uploaded it to this server. It has written a one-time setup key to a file there, which only someone with access to the site's files can open.</p>
      <ol>
        <li>Open your hosting file manager or FTP program.</li>
        <li>In the folder where you uploaded Bonumark Stream, open <code>_bonumark_stream/setup-key.php</code>.</li>
        <li>Copy the setup key from that file and paste it below.</li>
      </ol>
      <p class="field-help">Bonumark Stream deletes the file when installation finishes. To get a new key, delete the file and reload this page.</p>
    </section>
    <form method="post" action="<?= htmlspecialchars(bm_install_url('key'), ENT_QUOTES, 'UTF-8') ?>" class="panel settings-form">
      <input type="hidden" name="install_token" value="<?= htmlspecialchars(bm_install_token(), ENT_QUOTES, 'UTF-8') ?>">
      <label for="field_setup_key">Setup key</label>
      <input id="field_setup_key" type="text" name="setup_key" value="" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="field_setup_key_help" required>
      <p class="field-help" id="field_setup_key_help">Six groups of four letters and numbers, like XXXX-XXXX-XXXX-XXXX-XXXX-XXXX. Dashes and spaces are optional.</p>
      <button type="submit">Continue</button>
    </form>
    <?php
    bm_installer_footer();
    exit;
}

function bm_field(string $name, string $label, string $value = '', string $type = 'text', string $help = '', bool $required = true): void
{
    $id = 'field_' . preg_replace('/[^a-z0-9_]+/i', '_', $name);
    echo '<label for="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</label>';
    echo '<input id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '" type="' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '" ' . ($required ? 'required' : '') . '>';
    if ($help !== '') {
        echo '<p class="field-help">' . htmlspecialchars($help, ENT_QUOTES, 'UTF-8') . '</p>';
    }
}

$step = (string)($_GET['step'] ?? 'welcome');
$error = '';

// Setup key gate. Until this browser session enters the key written to
// _bonumark_stream/setup-key.php, no step accepts settings, opens a database
// connection, or makes a network request.
$setupKey = bms_install_key_ensure();
if ($setupKey === null) {
    bm_installer_error_page('Setup key unavailable', 'Bonumark Stream could not create its setup key file in the _bonumark_stream folder. Make sure the PHP process can write to that folder, which will also hold config.php, then reload this page.', 503);
}
if (!bm_install_key_verified($setupKey)) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        bm_installer_key_page();
    }
    bm_verify_install_token();
    if ($step !== 'key') {
        bm_installer_key_page('Enter the setup key before continuing.', 403);
    }
    $outcome = bms_install_key_check((string)($_POST['setup_key'] ?? ''), $setupKey, bms_client_address());
    if ($outcome === 'accepted') {
        session_regenerate_id(true);
        $_SESSION['bm_install_setup_key'] = bms_install_key_fingerprint($setupKey);
        bms_redirect(bm_install_url());
    }
    if ($outcome === 'limited') {
        bm_installer_key_page('Too many wrong setup keys were entered from this network. Wait 15 minutes, or delete _bonumark_stream/setup-key.php and reload this page to get a new key.', 429);
    }
    if ($outcome === 'unavailable') {
        bm_installer_key_page('Bonumark Stream could not record setup key attempts in the _bonumark_stream folder. Make sure the PHP process can write to that folder, then try again.', 503);
    }
    bm_installer_key_page('That setup key is not correct. Copy it again from _bonumark_stream/setup-key.php.', 403);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    bm_verify_install_token();

    if ($step === 'key') {
        bms_redirect(bm_install_url());
    }

    if ($step === 'database') {
        $db = [
            'host' => trim((string)($_POST['db_host'] ?? 'localhost')),
            'name' => trim((string)($_POST['db_name'] ?? '')),
            'user' => trim((string)($_POST['db_user'] ?? '')),
            'password' => (string)($_POST['db_password'] ?? ''),
            'charset' => 'utf8mb4',
            'prefix' => bm_sanitize_prefix((string)($_POST['table_prefix'] ?? 'bms_')),
        ];

        try {
            // The host and name go into the PDO DSN, so only plain forms are
            // accepted, and nothing is connected to until both are valid.
            $inputError = $db['host'] !== '' ? bms_database_host_input_error($db['host']) : '';
            if ($inputError === '' && $db['name'] !== '') {
                $inputError = bms_database_name_input_error($db['name']);
            }
            if ($inputError !== '') {
                throw new RuntimeException($inputError);
            }
            if (!bms_db_supports_mysql()) {
                throw new RuntimeException('The PDO MySQL extension is not enabled on this server. Ask your host to enable pdo_mysql.');
            }
            try {
                $dbInfo = bms_db_test_connection($db);
            } catch (PDOException $e) {
                throw bm_installer_connection_failure($e);
            }
            bm_refuse_existing_site(bm_connect($db), (string)$db['prefix']);
            $_SESSION['bm_install_db'] = $db;
            $_SESSION['bm_install_db_info'] = $dbInfo;
            bms_redirect(bm_install_url('setup'));
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }

    if ($step === 'setup') {
        $db = $_SESSION['bm_install_db'] ?? null;
        if (!is_array($db)) {
            bms_redirect(bm_install_url('database'));
        }

        $site = [
            'site_name' => trim((string)($_POST['site_name'] ?? 'Bonumark Stream')),
            'site_tagline' => trim((string)($_POST['site_tagline'] ?? 'A self-hosted microblog stream for owning short-form publishing.')),
            'author_name' => trim((string)($_POST['display_name'] ?? 'Admin')),
            'timezone' => trim((string)($_POST['timezone'] ?? 'UTC')),
            'base_path' => bm_detect_base_path_from_request(),
            'base_url' => bm_detect_base_url_from_request(),
        ];
        $admin = [
            'username' => bms_normalize_username((string)($_POST['username'] ?? '')),
            'display_name' => trim((string)($_POST['display_name'] ?? 'Admin')),
            'email' => trim((string)($_POST['email'] ?? '')),
            'password' => (string)($_POST['password'] ?? ''),
            'confirm_password' => (string)($_POST['confirm_password'] ?? ''),
        ];

        try {
            if ($site['site_name'] === '') {
                throw new RuntimeException('Site name is required.');
            }
            if ($site['timezone'] === '') {
                $site['timezone'] = 'UTC';
            }
            if (!bm_valid_timezone($site['timezone'])) {
                throw new RuntimeException('Choose a valid timezone.');
            }
            if ($admin['display_name'] === '') {
                throw new RuntimeException('Display name is required.');
            }
            if (strlen($admin['username']) < 3) {
                throw new RuntimeException('Username must be at least 3 characters.');
            }
            if ($admin['email'] !== '' && !filter_var($admin['email'], FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid email address or leave it blank.');
            }
            bms_validate_password_policy($admin['password'], $admin['username'], $admin['email']);
            if ($admin['password'] !== $admin['confirm_password']) {
                throw new RuntimeException('Password and confirmation do not match.');
            }

            $baseUrlForProbe = $site['base_url'] !== '' ? $site['base_url'] : null;
            $probe = bms_probe_private_folder_exposure($baseUrlForProbe);
            if (($probe['status'] ?? '') === 'exposed') {
                throw new RuntimeException($probe['message']);
            }
            if (($probe['status'] ?? '') === 'unknown'
                && (string)($_POST['private_storage_verified'] ?? '') !== '1') {
                throw new RuntimeException('Bonumark could not verify that _bonumark_stream is blocked from direct HTTP access. Verify the server protection independently, then check the private-storage verification box before installing.');
            }

            $runtimeDirectories = bms_ensure_runtime_directories();
            $runtimeFailures = array_values(array_filter(
                $runtimeDirectories,
                static fn(array $directory): bool => empty($directory['writable'])
            ));
            if ($runtimeFailures !== []) {
                $failedPaths = array_map(
                    static fn(array $directory): string => (string)($directory['relative_path'] ?? 'runtime storage'),
                    $runtimeFailures
                );
                throw new RuntimeException('Bonumark Stream could not prepare required runtime storage: ' . implode(', ', $failedPaths) . '. The PHP process must be able to write these paths.');
            }

            $pdo = bm_connect($db);
            // Checked again here, before config.php or any table is
            // written: the tables may have appeared since the database step.
            bm_refuse_existing_site($pdo, (string)$db['prefix']);
            bm_write_config($db, $site);
            $userId = bm_seed_database($pdo, (string)$db['prefix'], $site, $admin);

            bms_write_file(bms_installed_lock_path(), "Installed: " . date('c') . "\nVersion: " . bms_version() . "\n");
            bms_install_key_retire();
            $_SESSION['bms_logged_in'] = true;
            $_SESSION['bms_user_id'] = $userId;
            $_SESSION['bms_session_version'] = 1;
            unset($_SESSION['bm_install_db'], $_SESSION['bm_install_db_info'], $_SESSION['bm_install_setup_key']);
            bms_redirect(bms_admin_url());
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

if ($step === 'welcome') {
    bm_installer_header('Welcome to Bonumark Stream');
    ?>
    <section class="panel">
      <p>Bonumark Stream needs a supported MySQL or MariaDB database before it can publish your stream. This v<?= htmlspecialchars(bms_version(), ENT_QUOTES, 'UTF-8') ?> installer creates a clean empty database-first site.</p>
      <ol>
        <li>Create a database and database user in your hosting control panel.</li>
        <li>Enter the database details.</li>
        <li>Create the site and first admin account.</li>
        <li>Start posting to your own stream.</li>
      </ol>
      <a class="button-link" href="<?= htmlspecialchars(bm_install_url('database'), ENT_QUOTES, 'UTF-8') ?>">Start setup</a>
    </section>
    <section class="panel">
      <h2>Server check</h2>
      <ul class="check-list">
        <li>PHP version: <?= htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8') ?> <?= version_compare(PHP_VERSION, '8.1.0', '>=') ? (version_compare(PHP_VERSION, '8.2.0', '>=') ? 'OK' : 'OK, PHP 8.2+ recommended') : 'needs PHP 8.1+' ?></li>
        <li>PDO MySQL: <?= bms_db_supports_mysql() ? 'available' : 'not available' ?></li>
        <li>Database compatibility: MySQL 8.0+ or MariaDB 10.6+ (use a vendor-supported release in production)</li>
        <?php $webServer = bms_web_server_capability(); ?>
        <li>Web server: <?= htmlspecialchars((string)($webServer['label'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?><?= !empty($webServer['software']) ? ' (' . htmlspecialchars((string)$webServer['software'], ENT_QUOTES, 'UTF-8') . ')' : '' ?></li>
        <li>PHP cURL: <?= function_exists('curl_init') ? 'available for link previews and remote media' : 'optional feature unavailable' ?></li>
        <li>ZipArchive: <?= class_exists('ZipArchive') ? 'available for ZIP management/export features' : 'optional feature unavailable' ?></li>
        <li>Config writable: <?= is_writable(bms_root_path()) ? 'yes' : 'no' ?></li>
        <?php $probe = bms_probe_private_folder_exposure(); ?>
        <li>Private folder exposure: <?= htmlspecialchars($probe['status'] . ' - ' . $probe['message'], ENT_QUOTES, 'UTF-8') ?></li>
      </ul>
    </section>
    <?php
    bm_installer_footer();
    exit;
}

if ($step === 'database') {
    $posted = $_POST ?: [];
    bm_installer_header('Database Connection');
    if ($error) {
        echo '<div class="flash error">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    ?>
    <form method="post" class="panel settings-form">
      <input type="hidden" name="install_token" value="<?= htmlspecialchars(bm_install_token(), ENT_QUOTES, 'UTF-8') ?>">
      <?php bm_field('db_name', 'Database Name', (string)($posted['db_name'] ?? ''), 'text', 'The database you created in cPanel or your server panel.'); ?>
      <?php bm_field('db_user', 'Database Username', (string)($posted['db_user'] ?? ''), 'text', 'The database user that has privileges for this database.'); ?>
      <?php bm_field('db_password', 'Database Password', '', 'password', 'The password for the database user.', false); ?>
      <?php bm_field('db_host', 'Database Host', (string)($posted['db_host'] ?? 'localhost'), 'text', 'Usually localhost on shared hosting. If your host gives you a port, add it after a colon, for example 127.0.0.1:3307.'); ?>
      <?php bm_field('table_prefix', 'Table Prefix', (string)($posted['table_prefix'] ?? 'bms_'), 'text', 'Change this only if multiple Bonumark Stream installs share one database.'); ?>
      <button type="submit">Test database connection</button>
    </form>
    <?php
    bm_installer_footer();
    exit;
}

if ($step === 'setup') {
    if (empty($_SESSION['bm_install_db']) || !is_array($_SESSION['bm_install_db'])) {
        bms_redirect(bm_install_url('database'));
    }
    $posted = $_POST ?: [];
    bm_installer_header('Site Setup');
    if ($error) {
        echo '<div class="flash error">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    ?>
    <form method="post" class="panel settings-form">
      <input type="hidden" name="install_token" value="<?= htmlspecialchars(bm_install_token(), ENT_QUOTES, 'UTF-8') ?>">
      <h2>Site</h2>
      <?php bm_field('site_name', 'Site Name', (string)($posted['site_name'] ?? 'Bonumark Stream')); ?>
      <?php bm_field('site_tagline', 'Tagline', (string)($posted['site_tagline'] ?? 'A self-hosted microblog stream for owning short-form publishing.'), 'text', '', false); ?>
      <?php bm_timezone_select('timezone', 'Timezone', (string)($posted['timezone'] ?? date_default_timezone_get()), 'Choose the timezone Bonumark Stream should use for dates and timestamps.'); ?>
      <?php bm_readonly_info('Detected Site URL', bm_detect_base_url_from_request(), 'Bonumark Stream detects this from the URL used to run the installer so most users do not have to type it manually.'); ?>
      <?php bm_readonly_info('Detected Base Path', bm_detect_base_path_from_request() !== '' ? bm_detect_base_path_from_request() : '/', 'Root installs use /. Subfolder installs are detected automatically.'); ?>
      <?php $dbInfo = is_array($_SESSION['bm_install_db_info'] ?? null) ? $_SESSION['bm_install_db_info'] : []; ?>
      <?php if ($dbInfo): ?>
        <?php bm_readonly_info('Database Server', (string)($dbInfo['display'] ?? 'Supported database'), 'Bonumark compatibility floor: ' . (string)($dbInfo['label'] ?? 'Database') . ' ' . (string)($dbInfo['minimum'] ?? '') . '+.'); ?>
      <?php endif; ?>

      <?php $setupProbe = bms_probe_private_folder_exposure(bm_detect_base_url_from_request()); ?>
      <h2>Private Storage Protection</h2>
      <?php if (($setupProbe['status'] ?? '') === 'protected'): ?>
        <p class="field-help"><strong>Verified:</strong> <?= htmlspecialchars((string)$setupProbe['message'], ENT_QUOTES, 'UTF-8') ?></p>
      <?php elseif (($setupProbe['status'] ?? '') === 'exposed'): ?>
        <div class="flash error"><strong>Installation blocked:</strong> <?= htmlspecialchars((string)$setupProbe['message'], ENT_QUOTES, 'UTF-8') ?> Configure the shipped Apache/LiteSpeed protection or the Nginx example under <code>docs/server/</code> before continuing.</div>
      <?php else: ?>
        <div class="flash warning"><strong>Manual verification required:</strong> <?= htmlspecialchars((string)$setupProbe['message'], ENT_QUOTES, 'UTF-8') ?> Bonumark will not silently treat an inconclusive probe as protected.</div>
        <label class="checkbox-row"><input type="checkbox" name="private_storage_verified" value="1" <?= (string)($posted['private_storage_verified'] ?? '') === '1' ? 'checked' : '' ?> required> I independently verified that <code>/_bonumark_stream/</code> cannot be read over HTTP.</label>
        <p class="field-help">Apache/LiteSpeed installs must process the shipped <code>.htaccess</code> rules. Nginx installs should use the tested example under <code>docs/server/</code>. Other servers need equivalent deny rules.</p>
      <?php endif; ?>

      <h2>Admin Account</h2>
      <?php bm_field('username', 'Username', (string)($posted['username'] ?? '')); ?>
      <?php bm_field('display_name', 'Display Name', (string)($posted['display_name'] ?? ''), 'text', 'Shown inside the admin and used as the default public author name.'); ?>
      <?php bm_field('email', 'Email', (string)($posted['email'] ?? ''), 'text', 'Optional for now, useful for future recovery features.', false); ?>
      <?php bm_field('password', 'Password', '', 'password', 'Minimum 12 characters. Use a strong password or a long passphrase.'); ?>
      <?php bm_field('confirm_password', 'Confirm Password', '', 'password'); ?>
      <button type="submit">Install Bonumark Stream</button>
    </form>
    <?php
    bm_installer_footer();
    exit;
}

bms_redirect(bm_install_url());
