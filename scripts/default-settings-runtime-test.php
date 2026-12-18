<?php
/**
 * Default settings, runtime check (Work 60).
 *
 * Installs a disposable site through its own installer, as a browser does,
 * and checks what it stores:
 *
 * - the settings table holds exactly bms_initial_settings(), with the values
 *   entered in the installer, and the rows the migrations store, which a
 *   site with only the migrations run holds;
 * - config.php holds bms_default_config(), with the values entered in the
 *   installer, a random security_salt and the database details;
 * - each setting reads what was stored;
 * - no setting named version: fresh_install_baseline names the version
 *   that installed the site.
 *
 * bms_db_insert_initial_data(), which tests use to set up a site, stores the
 * same settings as the installer. scripts/default-settings-test.php checks
 * the source itself.
 *
 *   BMS_DEFAULT_SETTINGS_TEST_SOURCE  the tree to check; this checkout by default
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_DEFAULT_SETTINGS_TEST_SOURCE') ?: dirname(__DIR__), '/');
const DS_PASSWORD = 'Default-Settings-Owner-60!';
// What the installer is given. base_path and base_url are detected from the request.
const DS_SITE = ['site_name' => 'Default Settings Site', 'site_tagline' => 'Checking what a new site stores', 'timezone' => 'America/Phoenix'];
const DS_OWNER = ['username' => 'owner', 'display_name' => 'Default Settings Owner', 'email' => 'owner@example.test'];
// Times the migrations write, which differ from one run to the next.
const DS_TIMES = ['stream_published_at_utc_cutover'];

/** Install the site through its installer, step by step, as a browser does, and return the setup step's form. */
function ds_install(string $id): string
{
    $root = bts_site($id)['root'];
    $cookies = [];
    $token = static fn(string $html): string => preg_match('/name="install_token" value="([^"]+)"/', $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    $first = bts_request($id, '/install.php', $cookies);
    if (preg_match('/^ \* Setup key: ([A-Za-z0-9-]+)\s*$/m', (string)@file_get_contents($root . '/_bonumark_stream/setup-key.php'), $key) !== 1) {
        throw new RuntimeException('The installer wrote no setup key.');
    }
    bts_request($id, '/install.php?step=key', $cookies, ['install_token' => $token($first['body']), 'setup_key' => $key[1]]);
    $form = bts_request($id, '/install.php?step=database', $cookies);
    $database = bts_request($id, '/install.php?step=database', $cookies, ['install_token' => $token($form['body']), 'db_host' => (string)getenv('BMS_DB_HOST'),
        'db_name' => (string)getenv('BMS_DB_NAME'), 'db_user' => (string)getenv('BMS_DB_USER'), 'db_password' => (string)getenv('BMS_DB_PASS'), 'table_prefix' => bts_site($id)['prefix']]);
    if ($database['status'] !== 302) {
        throw new RuntimeException('The installer refused the database (HTTP ' . $database['status'] . ').');
    }
    $form = bts_request($id, '/install.php?step=setup', $cookies);
    $setup = bts_request($id, '/install.php?step=setup', $cookies, ['install_token' => $token($form['body'])] + DS_SITE + DS_OWNER
        + ['password' => DS_PASSWORD, 'confirm_password' => DS_PASSWORD, 'private_storage_verified' => '1']);
    if ($setup['status'] !== 302 || !is_file($root . '/_bonumark_stream/installed.lock')) {
        throw new RuntimeException('The installer did not install the site (HTTP ' . $setup['status'] . ').');
    }
    return (string)$form['body'];
}

/** The settings rows of the site's tables. */
function ds_rows(string $id): array
{
    $rows = [];
    $stmt = bts_pdo()->query('SELECT setting_key, setting_value FROM `' . bts_site($id)['prefix'] . 'settings`');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(string)$row['setting_key']] = (string)$row['setting_value'];
    }
    ksort($rows);
    return $rows;
}

/** The differences between two sets of settings rows, times the migrations write left out. */
function ds_differences(array $expected, array $actual): array
{
    $differences = [];
    foreach (array_unique(array_merge(array_keys($expected), array_keys($actual))) as $key) {
        if (!array_key_exists($key, $expected)) {
            $differences[] = $key . ': stored, ' . var_export($actual[$key], true) . ', but not expected';
        } elseif (!array_key_exists($key, $actual)) {
            $differences[] = $key . ': not stored, expected ' . var_export($expected[$key], true);
        } elseif (!in_array($key, DS_TIMES, true) && $expected[$key] !== $actual[$key]) {
            $differences[] = $key . ': stored ' . var_export($actual[$key], true) . ', expected ' . var_export($expected[$key], true);
        }
    }
    return $differences;
}

fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . "\nSource: " . $source . "\n");

bts_section('A site installed by its installer', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'install' => false]);
    $setupForm = ds_install($site);
    $installed = ds_rows($site);

    // A second site with only the migrations run: the rows they store.
    $migrations = bts_site_start(['source' => $source]);
    bts_pdo()->exec('DELETE FROM `' . bts_site($migrations)['prefix'] . 'settings`');
    bts_run($migrations, 'bms_install_schema($pdo, $prefix);');
    $migrationRows = ds_rows($migrations);

    $data = bts_run($site, <<<'PHP'
        $config = require bms_config_path();
        $site = $arguments['site'] + ['base_path' => (string)$config['base_path'], 'base_url' => (string)$config['base_url']];
        $initial = array_map('strval', bms_initial_settings($site, $arguments['owner']));
        $reads = [];
        foreach (bms_default_settings() as $key => $value) {
            $reads[$key] = (string)bms_setting_or_config($key);
        }
        bts_out(['initial' => $initial, 'site' => $site, 'config' => $config, 'defaults' => bms_default_config(), 'settings' => bms_default_settings(), 'reads' => $reads, 'version' => bms_version()]);
        PHP, ['site' => DS_SITE, 'owner' => DS_OWNER]);

    $expected = array_merge($migrationRows, $data['initial']);
    ksort($expected);
    $differences = ds_differences($expected, $installed);
    bts_check($differences === [], 'The settings table holds exactly bms_initial_settings() (' . count($data['initial']) . ') and the rows the migrations store ('
        . count(array_diff_key($migrationRows, $data['initial'])) . ' more)' . ($differences === [] ? '' : ":\n    " . implode("\n    ", $differences)));
    $entered = array_intersect_key($installed, array_flip(['site_name', 'site_tagline', 'timezone', 'author_name', 'site_admin_email', 'mail_from_name', 'mail_from_email']));
    bts_check($entered === ['author_name' => DS_OWNER['display_name'], 'mail_from_email' => DS_OWNER['email'], 'mail_from_name' => DS_SITE['site_name'],
        'site_admin_email' => DS_OWNER['email'], 'site_name' => DS_SITE['site_name'], 'site_tagline' => DS_SITE['site_tagline'], 'timezone' => DS_SITE['timezone']],
        'The settings hold the values entered in the installer');
    // Work 69: no version setting, which nothing reads and an upgrade never changed (migration 0044 removes it).
    $baseline = array_intersect_key($installed, array_flip(['fresh_install_baseline', 'version']));
    bts_check($baseline === ['fresh_install_baseline' => $data['version']],
        'The settings hold no version setting, and fresh_install_baseline names the version that installed the site (' . bts_show($baseline) . ')');
    // Work 63: the installer offers the default tagline, and PACKAGE.json names the same one.
    $offered = preg_match('/<input [^>]*name="site_tagline" value="([^"]*)"/', $setupForm, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : null;
    $packageTagline = json_decode((string)@file_get_contents($source . '/_bonumark_stream/PACKAGE.json'), true)['tagline'] ?? null;
    bts_check($offered === $data['settings']['site_tagline'] && $packageTagline === $offered,
        'The installer offers the default tagline, ' . var_export($offered, true) . ', and PACKAGE.json names the same one');
    $fromDefaults = array_diff_key($data['settings'], array_flip(['site_name', 'site_tagline', 'timezone', 'author_name', 'base_path', 'base_url', 'mail_from_name', 'mail_from_email']));
    $differences = ds_differences(array_map('strval', $fromDefaults), array_intersect_key($installed, $fromDefaults));
    bts_check($differences === [], 'The other ' . count($fromDefaults) . ' settings of bms_default_settings() are stored with their defaults' . ($differences === [] ? '' : ":\n    " . implode("\n    ", $differences)));

    // config.php: the defaults, with what the installer was given.
    $config = $data['config'];
    $installerSet = ['version', 'site_name', 'site_tagline', 'author_name', 'timezone', 'base_path', 'base_url', 'public_path', 'security_salt', 'database'];
    $problems = [];
    foreach ($data['defaults'] as $key => $value) {
        if (!array_key_exists($key, $config)) {
            $problems[] = $key . ': not in config.php';
        } elseif (!in_array($key, $installerSet, true) && $config[$key] !== $value) {
            $problems[] = $key . ': ' . var_export($config[$key], true) . ' in config.php, ' . var_export($value, true) . ' by default';
        }
    }
    foreach (array_diff(array_keys($config), array_keys($data['defaults'])) as $key) {
        if ($key !== 'homepage_mode') {
            $problems[] = $key . ': in config.php, not in bms_default_config()';
        }
    }
    foreach (['site_name', 'site_tagline', 'timezone'] as $key) {
        if ($config[$key] !== DS_SITE[$key]) {
            $problems[] = $key . ': ' . var_export($config[$key], true) . ' in config.php, not what the installer was given';
        }
    }
    if (strlen((string)$config['security_salt']) !== 64 || ($config['database']['prefix'] ?? '') !== bts_site($site)['prefix'] || $config['public_path'] !== '') {
        $problems[] = 'security_salt, database or public_path is not what the installer writes';
    }
    bts_check($problems === [], 'config.php holds bms_default_config(), with the values the installer was given' . ($problems === [] ? '' : ":\n    " . implode("\n    ", $problems)));

    $differences = ds_differences(array_intersect_key($installed, $data['reads']), $data['reads']);
    bts_check($differences === [], 'Each of the ' . count($data['reads']) . ' settings reads what was stored' . ($differences === [] ? '' : ":\n    " . implode("\n    ", $differences)));

    // The test helper stores the same settings.
    bts_pdo()->exec('DELETE FROM `' . bts_site($migrations)['prefix'] . 'settings`');
    bts_pdo()->exec('DELETE FROM `' . bts_site($migrations)['prefix'] . 'users`');
    bts_run($migrations, <<<'PHP'
        bms_install_schema($pdo, $prefix);
        bms_db_insert_initial_data($arguments['site'], $arguments['owner']);
        PHP, ['site' => $data['site'], 'owner' => DS_OWNER + ['password' => DS_PASSWORD]]);
    $differences = ds_differences($installed, ds_rows($migrations));
    bts_check($differences === [], 'bms_db_insert_initial_data() stores the same settings as the installer' . ($differences === [] ? '' : ":\n    " . implode("\n    ", $differences)));

    bts_site_stop($migrations);
    bts_site_stop($site);
});

bts_finish('Default settings runtime test');
